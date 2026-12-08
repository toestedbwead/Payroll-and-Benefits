<?php

require_once __DIR__ . '/PayrollCalculationEngine.php';
require_once __DIR__ . '/PayrollDevelopmentDefaults.php';
require_once __DIR__ . '/PayrollWorkPolicyCalculator.php';

final class PayrollDraftRunService
{
    private PDO $connection;
    private PayrollCalculationEngine $engine;
    private PayrollWorkPolicyCalculator $workPolicyCalculator;

    public function __construct(
        PDO $connection,
        ?PayrollCalculationEngine $engine = null,
        ?PayrollWorkPolicyCalculator $workPolicyCalculator = null
    ) {
        $this->connection = $connection;
        $this->engine = $engine ?? new PayrollCalculationEngine();
        $this->workPolicyCalculator = $workPolicyCalculator ?? new PayrollWorkPolicyCalculator();
    }

    public function createDraftRun(string $month, int $cutoff, int $actorId): int
    {
        return $this->calculateDraftRun($month, $cutoff, $actorId, false);
    }

    public function recalculateDraftRun(int $runId, int $actorId): int
    {
        if ($runId < 1 || $actorId < 1) {
            throw new InvalidArgumentException('A valid payroll run and payroll user are required to recalculate a draft.');
        }

        $statement = $this->connection->prepare(
            'SELECT p.period_start, p.period_end
             FROM payroll_runs r
             INNER JOIN payroll_periods p ON p.id = r.payroll_period_id
             WHERE r.id = :run_id'
        );
        $statement->execute(['run_id' => $runId]);
        $period = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($period)) {
            throw new DomainException('The selected payroll run could not be found.');
        }

        $start = (string) $period['period_start'];
        $end = (string) $period['period_end'];
        $month = substr($start, 0, 7);
        $cutoff = (int) substr($start, 8, 2) === 1 ? 1 : 2;
        $monthStart = new DateTimeImmutable($month . '-01');
        $expectedStart = $cutoff === 1 ? $monthStart : $monthStart->setDate(
            (int) $monthStart->format('Y'),
            (int) $monthStart->format('m'),
            16
        );
        $expectedEnd = $cutoff === 1
            ? $monthStart->setDate((int) $monthStart->format('Y'), (int) $monthStart->format('m'), 15)
            : $monthStart->modify('last day of this month');
        if ($start !== $expectedStart->format('Y-m-d') || $end !== $expectedEnd->format('Y-m-d')) {
            throw new DomainException('Only a standard first or second semi-monthly cutoff can be recalculated.');
        }

        return $this->calculateDraftRun($month, $cutoff, $actorId, true, $runId);
    }

    private function calculateDraftRun(
        string $month,
        int $cutoff,
        int $actorId,
        bool $recalculate,
        ?int $expectedRunId = null
    ): int {
        if (!preg_match('/^\d{4}-\d{2}$/', $month)
            || !checkdate((int) substr($month, 5, 2), 1, (int) substr($month, 0, 4))
        ) {
            throw new InvalidArgumentException('Choose a valid payroll month.');
        }
        if (!in_array($cutoff, [1, 2], true)) {
            throw new InvalidArgumentException('Choose the first or second semi-monthly cutoff.');
        }
        if ($actorId < 1) {
            throw new InvalidArgumentException('A valid payroll user is required to calculate a draft run.');
        }

        $monthStart = new DateTimeImmutable($month . '-01');
        $periodStart = $cutoff === 1 ? $monthStart : $monthStart->setDate(
            (int) $monthStart->format('Y'),
            (int) $monthStart->format('m'),
            16
        );
        $periodEnd = $cutoff === 1
            ? $monthStart->setDate((int) $monthStart->format('Y'), (int) $monthStart->format('m'), 15)
            : $monthStart->modify('last day of this month');
        $periodStartText = $periodStart->format('Y-m-d');
        $periodEndText = $periodEnd->format('Y-m-d');
        $payDate = $cutoff === 1
            ? $periodStart->setDate((int) $periodStart->format('Y'), (int) $periodStart->format('m'), 15)->format('Y-m-d')
            : $periodEndText;

        $ownsTransaction = !$this->connection->inTransaction();
        if ($ownsTransaction) {
            $this->connection->beginTransaction();
        }

        try {
            $groupId = $this->connection->query(
                "SELECT id FROM payroll_groups WHERE group_name = 'Default' AND is_active = 1 ORDER BY id LIMIT 1"
            )->fetchColumn();
            if ($groupId === false) {
                throw new RuntimeException('The Default payroll group is not configured.');
            }
            $groupId = (int) $groupId;

            $periodStatement = $this->connection->prepare(
                'SELECT id FROM payroll_periods
                 WHERE pay_group_id = :group_id AND period_start = :period_start AND period_end = :period_end
                 LIMIT 1'
            );
            $periodStatement->execute([
                'group_id' => $groupId,
                'period_start' => $periodStartText,
                'period_end' => $periodEndText,
            ]);
            $periodId = $periodStatement->fetchColumn();
            if ($periodId === false) {
                $periodInsert = $this->connection->prepare(
                    "INSERT INTO payroll_periods
                        (pay_group_id, period_start, period_end, cutoff_start, cutoff_end, pay_date, cycle_type, created_by)
                     VALUES
                        (:group_id, :period_start, :period_end, :cutoff_start, :cutoff_end, :pay_date, 'Semi-Monthly', :created_by)"
                );
                $periodInsert->execute([
                    'group_id' => $groupId,
                    'period_start' => $periodStartText,
                    'period_end' => $periodEndText,
                    'cutoff_start' => $periodStartText,
                    'cutoff_end' => $periodEndText,
                    'pay_date' => $payDate,
                    'created_by' => $actorId,
                ]);
                $periodId = (int) $this->connection->lastInsertId();
            } else {
                $periodId = (int) $periodId;
            }

            $existingRun = $this->connection->prepare(
                "SELECT id, status, calculation_version FROM payroll_runs
                 WHERE payroll_period_id = :period_id AND run_type = 'Regular' AND run_sequence = 0
                 LIMIT 1 FOR UPDATE"
            );
            $existingRun->execute(['period_id' => $periodId]);
            $existingRun = $existingRun->fetch(PDO::FETCH_ASSOC);
            $previousSnapshot = null;
            if ($existingRun !== false) {
                if ($existingRun['status'] !== 'Calculated'
                    || $existingRun['calculation_version'] !== 'draft-calculation-v1'
                    || ($expectedRunId !== null && (int) $existingRun['id'] !== $expectedRunId)
                ) {
                    throw new DomainException(
                        'This cutoff is not an eligible calculated draft and cannot be refreshed.'
                    );
                }
                if (!$recalculate) {
                    if ($ownsTransaction) {
                        $this->connection->commit();
                    }
                    return (int) $existingRun['id'];
                }
                $runId = (int) $existingRun['id'];
                $this->assertDraftRunCanBeRecalculated($runId);
                $previousRun = $this->connection->prepare(
                    'SELECT input_snapshot, totals_snapshot FROM payroll_runs WHERE id = :run_id'
                );
                $previousRun->execute(['run_id' => $runId]);
                $previousValues = $previousRun->fetch(PDO::FETCH_ASSOC);
                if (is_array($previousValues)) {
                    $previousSnapshot = [
                        'input_snapshot' => $this->decodeSnapshot($previousValues['input_snapshot'] ?? null),
                        'totals_snapshot' => $this->decodeSnapshot($previousValues['totals_snapshot'] ?? null),
                    ];
                }
                $this->clearDraftRunResults($runId);
            } elseif ($recalculate) {
                throw new DomainException('The selected payroll run could not be found for recalculation.');
            } else {
                $runInsert = $this->connection->prepare(
                    "INSERT INTO payroll_runs
                        (payroll_period_id, run_type, run_sequence, status, created_by, calculation_version)
                     VALUES (:period_id, 'Regular', 0, 'Draft', :created_by, 'draft-calculation-v1')"
                );
                $runInsert->execute(['period_id' => $periodId, 'created_by' => $actorId]);
                $runId = (int) $this->connection->lastInsertId();
            }

            $employeeQuery = $this->connection->query(
                "SELECT id, employee_code, first_name, last_name, department, current_salary
                 FROM employees
                 WHERE employment_status = 'Active' AND current_salary > 0
                 ORDER BY last_name, first_name, id"
            );
            $employees = $employeeQuery->fetchAll(PDO::FETCH_ASSOC);
            if ($employees === []) {
                throw new DomainException('There are no active employees with a current salary to calculate.');
            }

            $settings = PayrollDevelopmentDefaults::settings();
            $rates = $this->developmentRates();
            $workPolicy = $settings['work'];
            $workdaysPerMonth = (int) $workPolicy['standard_workdays_per_month'];
            $workPolicy['daily_rate_divisor'] = (string) ($workdaysPerMonth * 12);
            $workPolicyContext = ['work' => $workPolicy];
            $holidayTypes = $this->holidayTypes((int) $monthStart->format('Y'));
            $totals = $this->emptyTotals();
            $snapshotEmployees = [];
            $inputEmployees = [];

            foreach ($employees as $employee) {
                $salaryTerms = $this->salaryForPeriod($employee, $periodStartText, $periodEndText);
                $salary = $salaryTerms['amount'];
                $salaryText = $this->money($salary);
                $monthlyContributionSalary = $salaryTerms['prorate_month_by_workdays']
                    ? $this->workPolicyCalculator->proratedBasePay(
                        $salaryTerms['effective_terms'],
                        $monthStart,
                        $monthStart->modify('last day of this month'),
                        $workPolicy['workdays']
                    )
                    : $salaryText;
                $monthlyBases = $this->engine->monthlyContributionBases([
                    'monthly_base_salary' => $monthlyContributionSalary,
                    'monthly_earnings' => [],
                ]);
                $attendance = $this->attendanceForEmployee($employee['employee_code'], $periodStartText, $periodEndText);
                $leave = $this->approvedLeaveForEmployee($employee['employee_code'], $periodStartText, $periodEndText);
                $overtime = $this->approvedOvertimeForEmployee($employee['employee_code'], $periodStartText, $periodEndText);
                $absences = $this->confirmedAbsencesForEmployee(
                    (int) $employee['id'],
                    $periodStartText,
                    $periodEndText
                );
                $claims = $this->approvedClaimsForEmployee(
                    (int) $employee['id'],
                    $periodStartText,
                    $periodEndText
                );

                $earnings = [[
                    'code' => 'BASIC_PAY',
                    'description' => 'Semi-monthly basic pay · ' . $salaryTerms['source']
                        . ($salaryTerms['prorate_month_by_workdays'] ? ' · prorated by scheduled workdays' : ''),
                    'amount' => $salaryTerms['prorate_month_by_workdays']
                        ? $this->workPolicyCalculator->proratedBasePay(
                            $salaryTerms['effective_terms'],
                            $periodStart,
                            $periodEnd,
                            $workPolicy['workdays']
                        )
                        : $this->money($salary / 2),
                    'taxable' => true,
                ]];
                $reimbursements = [];
                $otherDeductions = [];
                $sourceRecords = ['Attendance' => [], 'Leave' => [], 'Overtime' => [], 'Absence' => [], 'Claim' => []];
                $attendanceDates = [];
                $lateMinutesPerDay = (int) ($workPolicy['hours_per_day'] * 60);

                foreach ($attendance as $record) {
                    $hoursWorked = (float) ($record['hours_worked'] ?? 0);
                    if ($hoursWorked <= 0) {
                        continue;
                    }

                    $date = (string) $record['attendance_date'];
                    $scheduled = $this->isScheduledDay($date, $workPolicy['workdays']);
                    $dayClass = $this->workPolicyCalculator->classifyDay(
                        $scheduled,
                        $holidayTypes[$date] ?? null
                    );
                    $salaryForDay = $this->money($this->salaryForDate($salaryTerms['effective_terms'], $date));
                    $dayResult = $this->workPolicyCalculator->calculateDay([
                        'monthly_base_salary' => $salaryForDay,
                        'day_class' => $dayClass,
                        'regular_hours' => (string) $hoursWorked,
                        'overtime_hours' => '0',
                        'late_minutes' => $scheduled ? (string) ($record['late_minutes'] ?? 0) : '0',
                        'undertime_minutes' => $scheduled
                            ? (string) $this->workPolicyCalculator->undertimeMinutes(
                                $hoursWorked,
                                (int) ($record['late_minutes'] ?? 0),
                                $lateMinutesPerDay
                            )
                            : '0',
                        'scheduled_day' => $scheduled,
                        'monthly_paid' => true,
                        'overtime_eligible' => true,
                        'overtime_approved' => true,
                        'time_in' => $record['time_in'] ?: null,
                        'time_out' => $record['time_out'] ?: null,
                        'attendance_source_id' => (string) $record['source_record_id'],
                    ], $workPolicyContext);
                    $this->appendWorkPolicyLines($dayResult['lines'], $earnings, $otherDeductions);
                    $sourceRecords['Attendance'][] = [
                        'id' => (string) $record['source_record_id'],
                        'date' => $date,
                    ];
                    $attendanceDates[$date] = true;
                }

                foreach ($absences as $record) {
                    $date = (string) $record['scheduled_work_date'];
                    if (!$this->isScheduledDay($date, $workPolicy['workdays'])
                        || isset($attendanceDates[$date])
                        || $this->dateFallsWithinApprovedLeave($date, $leave)
                    ) {
                        throw new DomainException(
                            'A confirmed absence conflicts with the schedule, attendance, or approved leave. Review it before recalculating payroll.'
                        );
                    }
                    $salaryForDay = $this->money($this->salaryForDate($salaryTerms['effective_terms'], $date));
                    $dayResult = $this->workPolicyCalculator->calculateDay([
                        'monthly_base_salary' => $salaryForDay,
                        'day_class' => $this->workPolicyCalculator->classifyDay(
                            true,
                            $holidayTypes[$date] ?? null
                        ),
                        'regular_hours' => '0',
                        'absence_days' => '1',
                        'absence_source_id' => (int) $record['id'],
                        'absence_confirmed_by' => (int) $record['reviewed_by'],
                        'prepared_by' => $actorId,
                    ], $workPolicyContext);
                    $this->appendWorkPolicyLines($dayResult['lines'], $earnings, $otherDeductions);
                    $sourceRecords['Absence'][] = [
                        'id' => (string) $record['id'],
                        'date' => $date,
                    ];
                }

                foreach ($leave as $record) {
                    $startDate = (string) $record['start_date'];
                    $endDate = (string) $record['end_date'];
                    if ($startDate < $periodStartText || $endDate > $periodEndText) {
                        throw new DomainException(
                            'An approved leave request crosses a cutoff boundary. Split or review it before calculating this run.'
                        );
                    }
                    $quantity = json_decode((string) $record['quantities_json'], true);
                    $days = is_array($quantity) && is_numeric($quantity['total_days'] ?? null)
                        ? (float) $quantity['total_days']
                        : 0.0;
                    if ($days <= 0) {
                        throw new DomainException('An approved leave request has no valid day quantity.');
                    }
                    if (str_contains(strtolower((string) $record['leave_type']), 'unpaid')) {
                        $amount = $salaryTerms['prorate_month_by_workdays']
                            ? $this->proratedLeaveDeduction(
                                $salaryTerms['effective_terms'],
                                $startDate,
                                $endDate,
                                $days,
                                $workPolicy['workdays']
                            )
                            : $this->money(($salary / $workdaysPerMonth) * $days);
                        $otherDeductions[] = [
                            'code' => 'UNPAID_LEAVE',
                            'description' => 'Unpaid leave (' . $this->quantity($days) . ' day(s))',
                            'amount' => $amount,
                            'reduces_taxable_compensation' => true,
                            'source_type' => 'Leave',
                            'source_id' => (string) $record['source_leave_id'],
                        ];
                    }
                    $sourceRecords['Leave'][] = [
                        'id' => (string) $record['source_leave_id'],
                        'date' => $startDate,
                    ];
                }

                foreach ($overtime as $record) {
                    if ((float) $record['total_hours'] <= 0) {
                        continue;
                    }
                    $date = (string) $record['overtime_date'];
                    $scheduled = $this->isScheduledDay($date, $workPolicy['workdays']);
                    $dayClass = $this->workPolicyCalculator->classifyDay(
                        $scheduled,
                        $holidayTypes[$date] ?? null
                    );
                    $salaryForDay = $this->money($this->salaryForDate($salaryTerms['effective_terms'], $date));
                    $overtimeInput = [
                        'monthly_base_salary' => $salaryForDay,
                        'day_class' => $dayClass,
                        'regular_hours' => '0',
                        'overtime_hours' => (string) $record['total_hours'],
                        'scheduled_day' => $scheduled,
                        'monthly_paid' => true,
                        'overtime_eligible' => true,
                        'overtime_approved' => true,
                        'overtime_source_id' => (string) $record['source_overtime_id'],
                    ];
                    if (is_string($record['start_time']) && is_string($record['end_time'])) {
                        $overtimeInput['time_in'] = $date . ' ' . $record['start_time'];
                        $overtimeInput['time_out'] = $date . ' ' . $record['end_time'];
                        $overtimeInput['overtime_time_in'] = $date . ' ' . $record['start_time'];
                        $overtimeInput['overtime_time_out'] = $date . ' ' . $record['end_time'];
                    }
                    $dayResult = $this->workPolicyCalculator->calculateDay($overtimeInput, $workPolicyContext);
                    $this->appendWorkPolicyLines($dayResult['lines'], $earnings, $otherDeductions);
                    $sourceRecords['Overtime'][] = [
                        'id' => (string) $record['source_overtime_id'],
                        'date' => $date,
                    ];
                }

                foreach ($claims as $record) {
                    $amount = $this->money((float) $record['claim_amount']);
                    if ((float) $amount <= 0) {
                        continue;
                    }
                    $reimbursements[] = [
                        'code' => 'BUSINESS_REIMBURSEMENT',
                        'description' => 'Approved claim · ' . (string) $record['expense_type'],
                        'amount' => $amount,
                        'source_type' => 'Claim',
                        'source_id' => (string) $record['id'],
                    ];
                    $sourceRecords['Claim'][] = [
                        'id' => (string) $record['id'],
                        'date' => (string) $record['expense_date'],
                        'amount' => $amount,
                    ];
                }

                foreach ($this->hmoDeductionsForEmployee(
                    (int) $employee['id'],
                    $monthStart->format('Y-m-01')
                ) as $record) {
                    $monthlyAmountCents = $this->toCents((string) $record['monthly_amount']);
                    $firstCutoffCents = (int) round($monthlyAmountCents / 2, 0, PHP_ROUND_HALF_UP);
                    $cutoffAmountCents = $cutoff === 1
                        ? $firstCutoffCents
                        : $monthlyAmountCents - $firstCutoffCents;
                    if ($cutoffAmountCents <= 0) {
                        continue;
                    }
                    $dependentId = (int) $record['dependent_id'];
                    $deductionId = $record['deduction_id'] === null
                        ? $dependentId . ':' . $monthStart->format('Y-m')
                        : (string) $record['deduction_id'];
                    $otherDeductions[] = [
                        'code' => 'HMO_DEPENDENT',
                        'description' => 'HMO dependent premium · ' . (string) $record['dependent_name'],
                        'amount' => $this->fromCents($cutoffAmountCents),
                        'source_type' => 'HMO',
                        'source_id' => $deductionId,
                    ];
                }

                $priorContributions = $cutoff === 2
                    ? $this->firstCutoffContributions($groupId, $monthStart, $employee, $monthlyBases, $rates)
                    : [];
                $calculated = $this->engine->calculate([
                    'cycle_type' => 'Semi-Monthly',
                    'semi_monthly_run_number' => $cutoff,
                    'monthly_bases' => $monthlyBases,
                    'earnings' => $earnings,
                    'reimbursements' => $reimbursements,
                    'other_deductions' => $otherDeductions,
                    'prior_month_contributions' => $priorContributions,
                ], $rates);

                $employeeSnapshot = $this->employeeSnapshot(
                    $employee,
                    $salary,
                    $salaryTerms['source'],
                    count($attendanceDates),
                    $sourceRecords,
                    $calculated
                );
                $resultId = $this->saveEmployeeResult($runId, $employee, $calculated, $employeeSnapshot);
                $this->reserveClaims($sourceRecords['Claim'], $resultId);
                $this->convertSources($sourceRecords, (int) $employee['id'], $runId, $resultId, $actorId);

                $snapshotEmployees[] = $employeeSnapshot;
                $inputEmployees[] = [
                    'employee_id' => (int) $employee['id'],
                    'employee_code' => (string) $employee['employee_code'],
                    'monthly_base_salary' => $salaryText,
                    'salary_source' => $employeeSnapshot['salary_source'],
                    'effective_salary_terms' => $salaryTerms['effective_terms'],
                    'basic_pay_prorated_by_workdays' => $salaryTerms['prorate_month_by_workdays'],
                    'days_worked' => count($attendanceDates),
                    'sources' => $sourceRecords,
                ];
                $this->addToTotals($totals, $calculated);
                $totals['employee_count']++;
            }
            foreach ([
                'gross_pay',
                'taxable_pay',
                'employee_contributions',
                'withholding_tax',
                'other_deductions',
                'reimbursements',
                'net_pay',
                'employer_contributions',
            ] as $key) {
                $totals[$key] = $this->fromCents((int) $totals[$key]);
            }

            $inputSnapshot = [
                'mode' => 'Draft',
                'policy_source' => 'PayrollDevelopmentDefaults',
                'currency' => 'PHP',
                'frequency' => 'Semi-Monthly',
                'month' => $month,
                'cutoff' => $cutoff,
                'period_start' => $periodStartText,
                'period_end' => $periodEndText,
                'workdays_per_month' => $workdaysPerMonth,
                'hours_per_day' => $workPolicy['hours_per_day'],
                'employees' => $inputEmployees,
            ];
            $this->connection->prepare(
                "UPDATE payroll_runs
                 SET status = 'Calculated', input_snapshot = :input_snapshot,
                     totals_snapshot = :totals_snapshot, calculated_at = CURRENT_TIMESTAMP
                 WHERE id = :run_id"
            )->execute([
                'input_snapshot' => json_encode($inputSnapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'totals_snapshot' => json_encode($totals, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'run_id' => $runId,
            ]);
            $this->connection->prepare(
                "INSERT INTO payroll_audit_logs
                    (actor_id, actor_type, action, entity_type, entity_id, old_values, new_values, reason)
                 VALUES
                    (:actor_id, 'User', :action, 'Payroll Run', :entity_id, :old_values, :new_values, :reason)"
            )->execute([
                'actor_id' => $actorId,
                'action' => $recalculate ? 'Draft payroll recalculated' : 'Draft payroll calculated',
                'entity_id' => (string) $runId,
                'old_values' => $previousSnapshot === null
                    ? null
                    : json_encode($previousSnapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'new_values' => json_encode([
                    'period_start' => $periodStartText,
                    'period_end' => $periodEndText,
                    'employee_count' => count($snapshotEmployees),
                    'totals' => $totals,
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'reason' => $recalculate
                    ? 'Unissued draft refreshed from current approved payroll inputs'
                    : 'Draft-only calculation using development payroll defaults',
            ]);

            if ($ownsTransaction) {
                $this->connection->commit();
            }
            return $runId;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    public function getRun(int $runId): ?array
    {
        if ($runId < 1) {
            return null;
        }
        $runStatement = $this->connection->prepare(
            'SELECT r.id, r.status, r.run_type, r.calculation_version, r.created_at, r.calculated_at,
                    r.input_snapshot, r.totals_snapshot, p.period_start, p.period_end,
                    p.pay_date, g.group_name,
                    CASE WHEN r.status = \'Calculated\'
                               AND r.calculation_version = \'draft-calculation-v1\'
                               AND NOT EXISTS (
                                   SELECT 1 FROM payroll_employee_results er
                                   INNER JOIN payroll_payments payment ON payment.employee_result_id = er.id
                                   WHERE er.payroll_run_id = r.id
                               )
                               AND NOT EXISTS (
                                   SELECT 1 FROM payroll_employee_results er
                                   INNER JOIN payroll_payslips ps ON ps.employee_result_id = er.id
                                   WHERE er.payroll_run_id = r.id
                               )
                         THEN 1 ELSE 0 END AS can_recalculate
             FROM payroll_runs r
             INNER JOIN payroll_periods p ON p.id = r.payroll_period_id
             INNER JOIN payroll_groups g ON g.id = p.pay_group_id
             WHERE r.id = :run_id'
        );
        $runStatement->execute(['run_id' => $runId]);
        $run = $runStatement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($run)) {
            return null;
        }

        $run['input_snapshot'] = $this->decodeSnapshot($run['input_snapshot'] ?? null);
        $run['totals_snapshot'] = $this->decodeSnapshot($run['totals_snapshot'] ?? null);
        $results = $this->connection->prepare(
            'SELECT id, employee_id, employee_code_snapshot, employee_name_snapshot,
                    gross_pay, taxable_pay, employee_contributions, withholding_tax,
                    other_deductions, reimbursements, net_pay, employer_contributions,
                    result_snapshot
             FROM payroll_employee_results
             WHERE payroll_run_id = :run_id
             ORDER BY employee_name_snapshot, employee_id'
        );
        $results->execute(['run_id' => $runId]);
        $run['employees'] = [];
        $lineQuery = $this->connection->prepare(
            'SELECT item_type, item_code, description, amount, taxable, taxable_amount, source_type
             FROM payroll_line_items
             WHERE employee_result_id = :result_id
             ORDER BY id'
        );
        foreach ($results->fetchAll(PDO::FETCH_ASSOC) as $result) {
            $result['snapshot'] = $this->decodeSnapshot($result['result_snapshot'] ?? null);
            unset($result['result_snapshot']);
            $lineQuery->execute(['result_id' => (int) $result['id']]);
            $result['lines'] = $lineQuery->fetchAll(PDO::FETCH_ASSOC);
            $run['employees'][] = $result;
        }

        return $run;
    }

    private function assertDraftRunCanBeRecalculated(int $runId): void
    {
        $payments = $this->connection->prepare(
            'SELECT COUNT(*)
             FROM payroll_payments payment
             INNER JOIN payroll_employee_results er ON er.id = payment.employee_result_id
             WHERE er.payroll_run_id = :run_id'
        );
        $payments->execute(['run_id' => $runId]);
        $payslips = $this->connection->prepare(
            'SELECT COUNT(*)
             FROM payroll_payslips ps
             INNER JOIN payroll_employee_results er ON er.id = ps.employee_result_id
             WHERE er.payroll_run_id = :run_id'
        );
        $payslips->execute(['run_id' => $runId]);
        if ((int) $payments->fetchColumn() > 0 || (int) $payslips->fetchColumn() > 0) {
            throw new DomainException('A payroll run with payment or payslip records cannot be recalculated.');
        }
    }

    private function clearDraftRunResults(int $runId): void
    {
        $this->connection->prepare(
            "UPDATE payroll_source_conversions
             SET conversion_status = 'Pending', payroll_run_id = NULL, employee_result_id = NULL,
                 converted_by = NULL, converted_at = NULL
             WHERE payroll_run_id = :run_id AND conversion_status = 'Converted'"
        )->execute(['run_id' => $runId]);
        $this->connection->prepare(
            'DELETE FROM payroll_claim_reservations
             WHERE employee_result_id IN (
                 SELECT id FROM payroll_employee_results WHERE payroll_run_id = :run_id
             )'
        )->execute(['run_id' => $runId]);
        $this->connection->prepare(
            'DELETE FROM payroll_line_items
             WHERE employee_result_id IN (
                 SELECT id FROM payroll_employee_results WHERE payroll_run_id = :run_id
             )'
        )->execute(['run_id' => $runId]);
        $this->connection->prepare(
            'DELETE FROM payroll_employee_results WHERE payroll_run_id = :run_id'
        )->execute(['run_id' => $runId]);
        $this->connection->prepare(
            "UPDATE payroll_runs
             SET status = 'Draft', input_snapshot = NULL, totals_snapshot = NULL, calculated_at = NULL
             WHERE id = :run_id"
        )->execute(['run_id' => $runId]);
    }

    public function suggestedMonth(): string
    {
        $latestAttendance = $this->connection->query(
            'SELECT MAX(attendance_date) FROM payroll_attendance_records'
        )->fetchColumn();
        if (is_string($latestAttendance) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $latestAttendance)) {
            return substr($latestAttendance, 0, 7);
        }
        return date('Y-m');
    }

    private function salaryForPeriod(array $employee, string $periodStart, string $periodEnd): array
    {
        $statement = $this->connection->prepare(
            "SELECT monthly_base_salary, effective_from, effective_to
             FROM employee_pay_terms
             WHERE employee_id = :employee_id AND status = 'Approved'
               AND effective_from <= :period_end
               AND (effective_to IS NULL OR effective_to >= :period_start)
             ORDER BY effective_from"
        );
        $statement->execute([
            'employee_id' => (int) $employee['id'],
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
        ]);
        $terms = $statement->fetchAll(PDO::FETCH_ASSOC);
        if (count($terms) > 1) {
            throw new DomainException('Overlapping approved pay terms need review before calculating this employee.');
        }

        $term = $terms[0] ?? null;
        if ($term !== null
            && ($term['effective_from'] > $periodStart
                || ($term['effective_to'] !== null && $term['effective_to'] < $periodEnd))) {
            throw new DomainException('Approved pay terms do not cover the full cutoff period.');
        }
        $employeeSalary = filter_var($employee['current_salary'], FILTER_VALIDATE_FLOAT);
        if ($employeeSalary === false || $employeeSalary <= 0) {
            throw new DomainException('An employee has no positive salary available for a draft calculation.');
        }

        $monthStart = substr($periodStart, 0, 7) . '-01';
        $monthEnd = (new DateTimeImmutable($monthStart))->modify('last day of this month')->format('Y-m-d');
        $baselineSalary = $term === null ? (float) $employeeSalary : (float) $term['monthly_base_salary'];
        $baselineSource = $term === null
            ? 'Current employee salary (draft basis)'
            : 'Approved pay term';
        $termsEffectiveFrom = $term === null ? null : (string) $term['effective_from'];
        $compensations = $this->approvedCompensationsForEmployee((int) $employee['id']);
        $monthlyCompensations = [];

        foreach ($compensations as $compensation) {
            $effectiveDate = $compensation['effective_from'];
            if ($termsEffectiveFrom !== null && $effectiveDate < $termsEffectiveFrom) {
                continue;
            }
            if ($termsEffectiveFrom !== null && $effectiveDate === $termsEffectiveFrom) {
                if ($this->money((float) $term['monthly_base_salary']) !== $this->money($compensation['amount'])) {
                    throw new DomainException(
                        'Approved pay terms and compensation have different salaries for the same effective date.'
                    );
                }
                $baselineSource = $compensation['source'];
                continue;
            }
            if ($effectiveDate <= $monthStart) {
                $baselineSalary = $compensation['amount'];
                $baselineSource = $compensation['source'];
                continue;
            }
            if ($effectiveDate <= $monthEnd) {
                $monthlyCompensations[] = $compensation;
            }
        }

        $effectiveTerms = [[
            'status' => 'Approved',
            'effective_from' => $monthStart,
            'effective_to' => null,
            'monthly_base_salary' => $this->money($baselineSalary),
            'source' => $baselineSource,
        ]];
        foreach ($monthlyCompensations as $compensation) {
            $lastIndex = count($effectiveTerms) - 1;
            $effectiveTerms[$lastIndex]['effective_to'] = (new DateTimeImmutable($compensation['effective_from']))
                ->modify('-1 day')
                ->format('Y-m-d');
            $effectiveTerms[] = [
                'status' => 'Approved',
                'effective_from' => $compensation['effective_from'],
                'effective_to' => null,
                'monthly_base_salary' => $this->money($compensation['amount']),
                'source' => $compensation['source'],
            ];
        }

        $periodSalaryTerm = $this->effectiveSalaryTermForDate($effectiveTerms, $periodEnd);
        $hasMidCutoffChange = false;
        foreach ($monthlyCompensations as $compensation) {
            $effectiveDay = (int) substr($compensation['effective_from'], 8, 2);
            if (!in_array($effectiveDay, [1, 16], true)) {
                $hasMidCutoffChange = true;
                break;
            }
        }

        return [
            'amount' => (float) $periodSalaryTerm['monthly_base_salary'],
            'source' => (string) $periodSalaryTerm['source'],
            'effective_terms' => $effectiveTerms,
            'prorate_month_by_workdays' => $hasMidCutoffChange,
        ];
    }

    private function approvedCompensationsForEmployee(int $employeeId): array
    {
        $statement = $this->connection->prepare(
            "SELECT c.cycle_name, c.effective_date, r.final_new_salary
             FROM compensation_recommendations r
             INNER JOIN compensation_cycles c ON c.id = r.cycle_id
             WHERE r.employee_id = :employee_id AND r.status = 'Approved'
               AND c.status IN ('Approved', 'Locked', 'Published')
             ORDER BY c.effective_date, c.id"
        );
        $statement->execute(['employee_id' => $employeeId]);
        $compensations = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $compensation) {
            if (!is_numeric($compensation['final_new_salary']) || (float) $compensation['final_new_salary'] <= 0) {
                throw new DomainException('An approved compensation recommendation has no valid final salary.');
            }
            $record = [
                'amount' => (float) $compensation['final_new_salary'],
                'effective_from' => (string) $compensation['effective_date'],
                'source' => 'Approved compensation · ' . (string) $compensation['cycle_name'],
            ];
            $lastIndex = count($compensations) - 1;
            if ($lastIndex >= 0 && $compensations[$lastIndex]['effective_from'] === $record['effective_from']) {
                if ($this->money($compensations[$lastIndex]['amount']) !== $this->money($record['amount'])) {
                    throw new DomainException('Approved compensation changes have different salaries for the same effective date.');
                }
                $compensations[$lastIndex] = $record;
                continue;
            }
            $compensations[] = $record;
        }
        return $compensations;
    }

    private function effectiveSalaryTermForDate(array $salaryTerms, string $date): array
    {
        $matchingTerms = [];
        foreach ($salaryTerms as $term) {
            if ($term['effective_from'] <= $date
                && ($term['effective_to'] === null || $term['effective_to'] >= $date)) {
                $matchingTerms[] = $term;
            }
        }
        if (count($matchingTerms) !== 1) {
            throw new DomainException('Every payroll date must have exactly one approved effective salary term.');
        }
        return $matchingTerms[0];
    }

    private function salaryForDate(array $salaryTerms, string $date): float
    {
        $term = $this->effectiveSalaryTermForDate($salaryTerms, $date);
        return (float) $term['monthly_base_salary'];
    }

    private function proratedLeaveDeduction(
        array $salaryTerms,
        string $startDate,
        string $endDate,
        float $leaveDays,
        array $workdays
    ): string {
        $start = new DateTimeImmutable($startDate);
        $end = new DateTimeImmutable($endDate);
        $scheduledDays = 0;
        for ($date = $start; $date <= $end; $date = $date->modify('+1 day')) {
            if ($this->isScheduledDay($date->format('Y-m-d'), $workdays)) {
                $scheduledDays++;
            }
        }
        if ($scheduledDays < 1) {
            throw new DomainException('An unpaid leave deduction must include at least one scheduled workday.');
        }
        $periodPay = (float) $this->workPolicyCalculator->proratedBasePay(
            $salaryTerms,
            $start,
            $end,
            $workdays
        );
        return $this->money(($periodPay / $scheduledDays) * $leaveDays);
    }

    private function attendanceForEmployee(string $employeeCode, string $from, string $to): array
    {
        $statement = $this->connection->prepare(
            'SELECT a.source_record_id, a.attendance_date, a.time_in, a.time_out,
                    a.hours_worked, a.late_minutes, a.status
             FROM payroll_attendance_records a
             WHERE ' . $this->employeeCodeFilter('a') . '
               AND a.attendance_date BETWEEN :period_start AND :period_end
             ORDER BY a.attendance_date, a.id'
        );
        $statement->execute([
            'employee_code' => $employeeCode,
            'period_start' => $from,
            'period_end' => $to,
        ]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function approvedLeaveForEmployee(string $employeeCode, string $from, string $to): array
    {
        $statement = $this->connection->prepare(
            "SELECT l.source_leave_id, l.leave_type, l.start_date, l.end_date, l.quantities_json
             FROM payroll_leave_imports l
             WHERE " . $this->employeeCodeFilter('l') . "
               AND l.start_date <= :period_end AND l.end_date >= :period_start
               AND LOWER(l.leave_status) = 'approved'
               AND " . $this->latestVersionCondition('payroll_leave_imports', 'l', 'source_leave_id') . '
             ORDER BY l.start_date, l.id'
        );
        $statement->execute([
            'employee_code' => $employeeCode,
            'period_start' => $from,
            'period_end' => $to,
        ]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function approvedOvertimeForEmployee(string $employeeCode, string $from, string $to): array
    {
        $statement = $this->connection->prepare(
            "SELECT o.source_overtime_id, o.overtime_date, o.start_time, o.end_time, o.total_hours
             FROM payroll_overtime_imports o
             WHERE " . $this->employeeCodeFilter('o') . "
               AND o.overtime_date BETWEEN :period_start AND :period_end
               AND LOWER(o.overtime_status) = 'approved'
               AND " . $this->latestVersionCondition('payroll_overtime_imports', 'o', 'source_overtime_id') . '
             ORDER BY o.overtime_date, o.id'
        );
        $statement->execute([
            'employee_code' => $employeeCode,
            'period_start' => $from,
            'period_end' => $to,
        ]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function confirmedAbsencesForEmployee(int $employeeId, string $from, string $to): array
    {
        $statement = $this->connection->prepare(
            "SELECT id, scheduled_work_date, reviewed_by
             FROM payroll_absence_flags
             WHERE employee_id = :employee_id
               AND scheduled_work_date BETWEEN :period_start AND :period_end
               AND status = 'Confirmed'
             ORDER BY scheduled_work_date, id"
        );
        $statement->execute([
            'employee_id' => $employeeId,
            'period_start' => $from,
            'period_end' => $to,
        ]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function dateFallsWithinApprovedLeave(string $date, array $leave): bool
    {
        foreach ($leave as $record) {
            if ((string) $record['start_date'] <= $date && (string) $record['end_date'] >= $date) {
                return true;
            }
        }
        return false;
    }

    private function approvedClaimsForEmployee(int $employeeId, string $from, string $to): array
    {
        $statement = $this->connection->prepare(
            "SELECT c.id, c.expense_type, c.claim_amount, c.expense_date
             FROM claims c
             WHERE c.employee_id = :employee_id AND LOWER(c.status) = 'approved'
               AND c.expense_date BETWEEN :period_start AND :period_end
               AND NOT EXISTS (
                    SELECT 1 FROM payroll_claim_reservations reservation
                    WHERE reservation.claim_id = c.id
               )
             ORDER BY c.expense_date, c.id"
        );
        $statement->execute([
            'employee_id' => $employeeId,
            'period_start' => $from,
            'period_end' => $to,
        ]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function hmoDeductionsForEmployee(int $employeeId, string $monthStart): array
    {
        $monthEnd = (new DateTimeImmutable($monthStart))->modify('last day of this month')->format('Y-m-d');
        $statement = $this->connection->prepare(
            "SELECT d.id AS dependent_id, d.dependent_name,
                    q.id AS deduction_id,
                    COALESCE(q.amount, d.monthly_deduction_amount) AS monthly_amount
             FROM hmo_dependents d
             INNER JOIN employee_hmo_enrollment h ON h.id = d.employee_hmo_id
             LEFT JOIN hmo_payroll_deductions q
               ON q.dependent_id = d.id AND q.payroll_month = :payroll_month
             WHERE h.employee_id = :employee_id
               AND d.is_active = 1 AND d.monthly_deduction_amount > 0
               AND h.enrollment_status = 'Active'
               AND h.effectivity_date <= :month_end
               AND (h.terminated_at IS NULL OR h.terminated_at >= :month_start)
               AND (q.id IS NULL OR q.status = 'Queued')
             ORDER BY d.id"
        );
        $statement->execute([
            'employee_id' => $employeeId,
            'payroll_month' => $monthStart,
            'month_end' => $monthEnd,
            'month_start' => $monthStart,
        ]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private function firstCutoffContributions(
        int $groupId,
        DateTimeImmutable $monthStart,
        array $employee,
        array $monthlyBases,
        array $rates
    ): array {
        $firstStart = $monthStart->modify('first day of this month')->format('Y-m-d');
        $firstEnd = $monthStart->setDate(
            (int) $monthStart->format('Y'),
            (int) $monthStart->format('m'),
            15
        )->format('Y-m-d');
        $period = $this->connection->prepare(
            'SELECT id FROM payroll_periods
             WHERE pay_group_id = :group_id AND period_start = :period_start AND period_end = :period_end
             LIMIT 1'
        );
        $period->execute([
            'group_id' => $groupId,
            'period_start' => $firstStart,
            'period_end' => $firstEnd,
        ]);
        $periodId = $period->fetchColumn();
        if ($periodId !== false) {
            $run = $this->connection->prepare(
                "SELECT id, status FROM payroll_runs
                 WHERE payroll_period_id = :period_id AND run_type = 'Regular' AND run_sequence = 0
                 LIMIT 1"
            );
            $run->execute(['period_id' => (int) $periodId]);
            $priorRun = $run->fetch(PDO::FETCH_ASSOC);
            if (is_array($priorRun)) {
                if ($priorRun['status'] !== 'Calculated') {
                    throw new DomainException('The first cutoff run exists but is not calculated. Complete or void it before calculating the second cutoff.');
                }
                $result = $this->connection->prepare(
                    'SELECT id FROM payroll_employee_results
                     WHERE payroll_run_id = :run_id AND employee_id = :employee_id'
                );
                $result->execute([
                    'run_id' => (int) $priorRun['id'],
                    'employee_id' => (int) $employee['id'],
                ]);
                $resultId = $result->fetchColumn();
                if ($resultId === false) {
                    throw new DomainException('The first cutoff does not contain this employee, so the second cutoff cannot true-up contributions.');
                }
                $lines = $this->connection->prepare(
                    "SELECT item_code, amount
                     FROM payroll_line_items
                     WHERE employee_result_id = :result_id
                       AND item_type IN ('Contribution', 'Employer Contribution')"
                );
                $lines->execute(['result_id' => (int) $resultId]);
                $contributions = [];
                foreach ($lines->fetchAll(PDO::FETCH_ASSOC) as $line) {
                    $contributions[(string) $line['item_code']] = (string) $line['amount'];
                }
                return $contributions;
            }
        }

        $preview = $this->engine->calculate([
            'cycle_type' => 'Semi-Monthly',
            'semi_monthly_run_number' => 1,
            'monthly_bases' => $monthlyBases,
            'earnings' => [],
            'reimbursements' => [],
            'other_deductions' => [],
        ], $rates);
        $contributions = [];
        foreach ($preview['lines'] as $line) {
            if (in_array($line['item_type'], ['Contribution', 'Employer Contribution'], true)) {
                $contributions[(string) $line['item_code']] = (string) $line['amount'];
            }
        }
        return $contributions;
    }

    private function appendWorkPolicyLines(array $lines, array &$earnings, array &$deductions): void
    {
        foreach ($lines as $line) {
            $item = [
                'code' => (string) $line['item_code'],
                'description' => (string) $line['description'],
                'amount' => (string) $line['amount'],
                'source_type' => $line['source_type'] ?? null,
                'source_id' => $line['source_id'] ?? null,
            ];
            if (($line['item_type'] ?? null) === 'Earning') {
                $item['taxable'] = (bool) ($line['taxable'] ?? true);
                $item['taxable_amount'] = (string) ($line['taxable_amount'] ?? $line['amount']);
                $earnings[] = $item;
            } elseif (($line['item_type'] ?? null) === 'Deduction') {
                if (in_array($item['code'], ['LATE_UNDERTIME', 'ABSENCE', 'UNPAID_LEAVE'], true)) {
                    $item['reduces_taxable_compensation'] = true;
                }
                $deductions[] = $item;
            }
        }
    }

    private function saveEmployeeResult(int $runId, array $employee, array $calculated, array $snapshot): int
    {
        $statement = $this->connection->prepare(
            'INSERT INTO payroll_employee_results
                (payroll_run_id, employee_id, employee_code_snapshot, employee_name_snapshot,
                 currency_code, gross_pay, taxable_pay, employee_contributions, withholding_tax,
                 other_deductions, reimbursements, net_pay, employer_contributions, result_snapshot)
             VALUES
                (:run_id, :employee_id, :employee_code, :employee_name, \'PHP\', :gross_pay,
                 :taxable_pay, :employee_contributions, :withholding_tax, :other_deductions,
                 :reimbursements, :net_pay, :employer_contributions, :result_snapshot)'
        );
        $statement->execute([
            'run_id' => $runId,
            'employee_id' => (int) $employee['id'],
            'employee_code' => (string) $employee['employee_code'],
            'employee_name' => trim((string) $employee['first_name'] . ' ' . (string) $employee['last_name']),
            'gross_pay' => $calculated['gross_pay'],
            'taxable_pay' => $calculated['taxable_pay'],
            'employee_contributions' => $calculated['employee_contributions'],
            'withholding_tax' => $calculated['withholding_tax'],
            'other_deductions' => $calculated['other_deductions'],
            'reimbursements' => $calculated['reimbursements'],
            'net_pay' => $calculated['net_pay'],
            'employer_contributions' => $calculated['employer_contributions'],
            'result_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
        $resultId = (int) $this->connection->lastInsertId();

        $lineInsert = $this->connection->prepare(
            'INSERT INTO payroll_line_items
                (employee_result_id, item_type, item_code, description, amount, taxable,
                 taxable_amount, source_type, source_id)
             VALUES
                (:result_id, :item_type, :item_code, :description, :amount, :taxable,
                 :taxable_amount, :source_type, :source_id)'
        );
        foreach ($calculated['lines'] as $line) {
            $lineInsert->execute([
                'result_id' => $resultId,
                'item_type' => $line['item_type'],
                'item_code' => $line['item_code'],
                'description' => $line['description'],
                'amount' => $line['amount'],
                'taxable' => ($line['taxable'] ?? false) ? 1 : 0,
                'taxable_amount' => $line['taxable_amount'] ?? '0.00',
                'source_type' => $line['source_type'] ?? null,
                'source_id' => $line['source_id'] ?? null,
            ]);
        }
        return $resultId;
    }

    private function employeeSnapshot(
        array $employee,
        float $salary,
        string $salarySource,
        int $daysWorked,
        array $sourceRecords,
        array $calculated
    ): array {
        $linesByCode = [];
        foreach ($calculated['lines'] as $line) {
            $linesByCode[(string) $line['item_code']] = $line;
        }
        $sss = $this->lineAmount($linesByCode, ['SSS', 'SSS_PENSION_BOOSTER']);
        $philhealth = $this->lineAmount($linesByCode, ['PHILHEALTH']);
        $pagibig = $this->lineAmount($linesByCode, ['PAGIBIG']);
        $totalDeductions = $this->money(
            (float) $calculated['employee_contributions']
            + (float) $calculated['withholding_tax']
            + (float) $calculated['other_deductions']
        );
        return [
            'employee_id' => (int) $employee['id'],
            'employee_code' => (string) $employee['employee_code'],
            'name' => trim((string) $employee['first_name'] . ' ' . (string) $employee['last_name']),
            'department' => (string) $employee['department'],
            'monthly_base_salary' => $this->money($salary),
            'salary_source' => $salarySource,
            'days_worked' => $daysWorked,
            'gross_pay' => $calculated['gross_pay'],
            'reimbursements' => $calculated['reimbursements'],
            'sss_employee' => $sss,
            'philhealth_employee' => $philhealth,
            'pagibig_employee' => $pagibig,
            'employee_contributions' => $calculated['employee_contributions'],
            'taxable_pay' => $calculated['taxable_pay'],
            'withholding_tax' => $calculated['withholding_tax'],
            'other_deductions' => $calculated['other_deductions'],
            'total_deductions' => $totalDeductions,
            'net_pay' => $calculated['net_pay'],
            'employer_contributions' => $calculated['employer_contributions'],
            'source_records' => $sourceRecords,
            'lines' => $calculated['lines'],
        ];
    }

    private function convertSources(
        array $sourceRecords,
        int $employeeId,
        int $runId,
        int $resultId,
        int $actorId
    ): void {
        foreach ($sourceRecords as $sourceType => $records) {
            foreach ($records as $record) {
                $find = $this->connection->prepare(
                    'SELECT id, conversion_status, payroll_run_id
                     FROM payroll_source_conversions
                     WHERE source_type = :source_type AND source_id = :source_id
                     LIMIT 1'
                );
                $find->execute([
                    'source_type' => $sourceType,
                    'source_id' => $record['id'],
                ]);
                $existing = $find->fetch(PDO::FETCH_ASSOC);
                if (is_array($existing)) {
                    if ($existing['conversion_status'] === 'Converted') {
                        throw new DomainException('A source record has already been used in another payroll run.');
                    }
                    if ($existing['conversion_status'] === 'Excluded') {
                        throw new DomainException('A source record excluded from payroll cannot be included in this run.');
                    }
                    $this->connection->prepare(
                        "UPDATE payroll_source_conversions
                         SET employee_id = :employee_id, work_date = :work_date, conversion_status = 'Converted',
                             payroll_run_id = :run_id, employee_result_id = :result_id,
                             converted_by = :actor_id, converted_at = CURRENT_TIMESTAMP
                         WHERE id = :conversion_id"
                    )->execute([
                        'employee_id' => $employeeId,
                        'work_date' => $record['date'],
                        'run_id' => $runId,
                        'result_id' => $resultId,
                        'actor_id' => $actorId,
                        'conversion_id' => (int) $existing['id'],
                    ]);
                    continue;
                }

                $this->connection->prepare(
                    "INSERT INTO payroll_source_conversions
                        (source_type, source_id, employee_id, work_date, conversion_status,
                         payroll_run_id, employee_result_id, converted_by, converted_at)
                     VALUES
                        (:source_type, :source_id, :employee_id, :work_date, 'Converted',
                         :run_id, :result_id, :actor_id, CURRENT_TIMESTAMP)"
                )->execute([
                    'source_type' => $sourceType,
                    'source_id' => $record['id'],
                    'employee_id' => $employeeId,
                    'work_date' => $record['date'],
                    'run_id' => $runId,
                    'result_id' => $resultId,
                    'actor_id' => $actorId,
                ]);
            }
        }
    }

    private function reserveClaims(array $claims, int $resultId): void
    {
        if ($claims === []) {
            return;
        }
        $statement = $this->connection->prepare(
            "INSERT INTO payroll_claim_reservations (claim_id, employee_result_id, amount, status)
             VALUES (:claim_id, :result_id, :amount, 'Reserved')"
        );
        foreach ($claims as $claim) {
            $statement->execute([
                'claim_id' => (int) $claim['id'],
                'result_id' => $resultId,
                'amount' => $claim['amount'],
            ]);
        }
    }

    private function holidayTypes(int $year): array
    {
        $types = [];
        foreach (PayrollDevelopmentDefaults::holidayCalendars() as $calendar) {
            if ((int) ($calendar['calendar_year'] ?? 0) !== $year) {
                continue;
            }
            foreach ($calendar['holidays'] as $holiday) {
                $types[(string) $holiday['date']] = (string) $holiday['type'];
            }
            return $types;
        }
        return $types;
    }

    private function isScheduledDay(string $date, array $workdays): bool
    {
        $day = (new DateTimeImmutable($date))->format('l');
        return in_array($day, $workdays, true);
    }

    private function developmentRates(): array
    {
        $definitions = PayrollDevelopmentDefaults::rates();
        return [
            'sss' => $definitions['sss']['rules'],
            'philhealth' => $definitions['philhealth']['rules'],
            'pagibig' => $definitions['pagibig']['rules'],
            'tax' => [
                'Semi-Monthly' => $definitions['tax_semi_monthly']['rules'],
                'Monthly' => $definitions['tax_monthly']['rules'],
                'Annual' => $definitions['tax_annual']['rules'],
                'annual_benefit_exemption_cap' => '90000',
            ],
        ];
    }

    private function addToTotals(array &$totals, array $calculated): void
    {
        foreach ([
            'gross_pay',
            'taxable_pay',
            'employee_contributions',
            'withholding_tax',
            'other_deductions',
            'reimbursements',
            'net_pay',
            'employer_contributions',
        ] as $key) {
            $totals[$key] += $this->toCents($calculated[$key]);
        }
    }

    private function emptyTotals(): array
    {
        return [
            'currency_code' => 'PHP',
            'employee_count' => 0,
            'gross_pay' => 0,
            'taxable_pay' => 0,
            'employee_contributions' => 0,
            'withholding_tax' => 0,
            'other_deductions' => 0,
            'reimbursements' => 0,
            'net_pay' => 0,
            'employer_contributions' => 0,
        ];
    }

    private function lineAmount(array $lines, array $codes): string
    {
        $cents = 0;
        foreach ($codes as $code) {
            if (isset($lines[$code])) {
                $cents += $this->toCents((string) $lines[$code]['amount']);
            }
        }
        return $this->fromCents($cents);
    }

    private function money(float $amount): string
    {
        return number_format(round($amount + 0.000000001, 2), 2, '.', '');
    }

    private function quantity(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private function toCents(string $amount): int
    {
        return (int) round((float) $amount * 100, 0, PHP_ROUND_HALF_UP);
    }

    private function fromCents(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private function decodeSnapshot(mixed $json): array
    {
        if (!is_string($json) || $json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('The payroll run contains an invalid saved snapshot.');
        }
        return $decoded;
    }

    private function employeeCodeFilter(string $alias): string
    {
        return $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? $alias . '.employee_code = (CONVERT(:employee_code USING utf8mb4) COLLATE utf8mb4_unicode_ci)'
            : $alias . '.employee_code = :employee_code';
    }

    private function latestVersionCondition(string $table, string $alias, string $sourceIdColumn): string
    {
        return 'NOT EXISTS (
            SELECT 1
            FROM ' . $table . ' newer
            WHERE newer.' . $sourceIdColumn . ' = ' . $alias . '.' . $sourceIdColumn . '
              AND (newer.source_updated_at > ' . $alias . '.source_updated_at
                   OR (newer.source_updated_at = ' . $alias . '.source_updated_at AND newer.id > ' . $alias . '.id))
        )';
    }
}
