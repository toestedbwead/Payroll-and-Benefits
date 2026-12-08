<?php

final class PayrollWorkPolicyCalculator
{
    public function undertimeMinutes(float $hoursWorked, int $lateMinutes, int $scheduledMinutes): int
    {
        if (!is_finite($hoursWorked) || $hoursWorked < 0 || $lateMinutes < 0 || $scheduledMinutes < 1) {
            throw new InvalidArgumentException('Attendance hours and scheduled minutes must be valid non-negative values.');
        }

        $workedMinutes = (int) round($hoursWorked * 60);
        return max(0, $scheduledMinutes - min($scheduledMinutes, $workedMinutes) - min($scheduledMinutes, $lateMinutes));
    }

    public function classifyDay(bool $scheduledDay, ?string $holidayType = null): string
    {
        return match ($holidayType) {
            null, 'Special Working' => $scheduledDay ? 'ordinary' : 'rest_day',
            'Regular' => $scheduledDay ? 'regular_holiday' : 'regular_holiday_on_rest_day',
            'Special Non-Working' => $scheduledDay ? 'special_non_working_day' : 'special_day_on_rest_day',
            default => throw new InvalidArgumentException('Choose a supported holiday classification.'),
        };
    }

    public function proratedBasePay(
        array $salaryTerms,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
        array $workdays
    ): string {
        if ($periodStart > $periodEnd || $workdays === []) {
            throw new InvalidArgumentException('A valid pay period and work schedule are required.');
        }

        $weekdayNumbers = [
            'Monday' => 1,
            'Tuesday' => 2,
            'Wednesday' => 3,
            'Thursday' => 4,
            'Friday' => 5,
            'Saturday' => 6,
            'Sunday' => 7,
        ];
        $allowedDays = [];
        foreach ($workdays as $workday) {
            if (!is_string($workday) || !isset($weekdayNumbers[$workday])) {
                throw new InvalidArgumentException('Choose valid workdays.');
            }
            $allowedDays[] = $weekdayNumbers[$workday];
        }
        $amount = 0.0;
        for ($date = $periodStart; $date <= $periodEnd; $date = $date->modify('+1 day')) {
            if (!in_array((int) $date->format('N'), $allowedDays, true)) {
                continue;
            }

            $matchingTerms = [];
            foreach ($salaryTerms as $term) {
                if (!is_array($term) || ($term['status'] ?? null) !== 'Approved') {
                    continue;
                }
                $effectiveFrom = $term['effective_from'] ?? null;
                $effectiveTo = $term['effective_to'] ?? null;
                if (is_string($effectiveFrom)
                    && $effectiveFrom <= $date->format('Y-m-d')
                    && ($effectiveTo === null || $effectiveTo === '' || (is_string($effectiveTo) && $effectiveTo >= $date->format('Y-m-d')))
                ) {
                    $matchingTerms[] = $term;
                }
            }
            if (count($matchingTerms) !== 1) {
                throw new DomainException('Every scheduled workday must have exactly one approved effective salary term.');
            }

            $salary = $this->positiveNumber($matchingTerms[0]['monthly_base_salary'] ?? null, 'Monthly base salary');
            $monthStart = $date->modify('first day of this month');
            $monthEnd = $date->modify('last day of this month');
            $scheduledDays = 0;
            for ($day = $monthStart; $day <= $monthEnd; $day = $day->modify('+1 day')) {
                if (in_array((int) $day->format('N'), $allowedDays, true)) {
                    $scheduledDays++;
                }
            }
            if ($scheduledDays < 1) {
                throw new DomainException('The schedule has no workdays in the salary month.');
            }
            $amount += $salary / $scheduledDays;
        }

        return number_format(round($amount, 2), 2, '.', '');
    }

    public function calculateDay(array $input, array $policy): array
    {
        $work = $policy['work'] ?? null;
        if (!is_array($work)) {
            throw new InvalidArgumentException('A work policy is required.');
        }
        $monthlySalary = $this->positiveNumber($input['monthly_base_salary'] ?? null, 'Monthly base salary');
        $divisor = $this->positiveNumber($work['daily_rate_divisor'] ?? null, 'Daily-rate divisor');
        $hoursPerDay = $this->positiveNumber($work['hours_per_day'] ?? null, 'Scheduled hours per day');
        $dayClass = $input['day_class'] ?? 'ordinary';
        $classRates = $work['overtime_rates'][$dayClass] ?? null;
        if (!is_array($classRates)) {
            throw new InvalidArgumentException('Choose a configured workday classification.');
        }

        $regularHours = $this->nonNegativeNumber($input['regular_hours'] ?? 0, 'Regular hours');
        $overtimeHours = $this->nonNegativeNumber($input['overtime_hours'] ?? 0, 'Overtime hours');
        $lateMinutes = $this->nonNegativeNumber($input['late_minutes'] ?? 0, 'Late minutes');
        $undertimeMinutes = $this->nonNegativeNumber($input['undertime_minutes'] ?? 0, 'Undertime minutes');
        $absenceDays = $this->nonNegativeNumber($input['absence_days'] ?? 0, 'Absence days');
        $unpaidLeaveDays = $this->nonNegativeNumber($input['unpaid_leave_days'] ?? 0, 'Unpaid leave days');
        $nightRegularHours = 0.0;
        $nightOvertimeHours = 0.0;
        if (is_string($input['time_in'] ?? null) && is_string($input['time_out'] ?? null)) {
            $totalNightHours = $this->nightHours($input['time_in'], $input['time_out']);
            if (is_string($input['overtime_time_in'] ?? null) && is_string($input['overtime_time_out'] ?? null)) {
                $nightOvertimeHours = $this->nightHours($input['overtime_time_in'], $input['overtime_time_out']);
            } elseif ($overtimeHours > 0 && $totalNightHours > 0) {
                throw new DomainException('Overtime start and end times are required to classify night hours.');
            }
            $nightRegularHours = max(0, $totalNightHours - $nightOvertimeHours);
        }
        if (array_key_exists('night_regular_hours', $input)) {
            $nightRegularHours = $this->nonNegativeNumber($input['night_regular_hours'], 'Regular night hours');
        }
        if (array_key_exists('night_overtime_hours', $input)) {
            $nightOvertimeHours = $this->nonNegativeNumber($input['night_overtime_hours'], 'Overtime night hours');
        }
        $monthlyPaid = ($input['monthly_paid'] ?? false) === true;
        $scheduledDay = ($input['scheduled_day'] ?? false) === true;
        $overtimeEligible = ($input['overtime_eligible'] ?? $work['overtime_eligible_by_default'] ?? false) === true;
        $overtimeApproved = ($input['overtime_approved'] ?? false) === true;
        $manual = ($input['manual'] ?? false) === true;

        if ($overtimeHours > 0 && (!$overtimeEligible || !$overtimeApproved)) {
            throw new DomainException('Overtime must be eligible and approved before it can be paid.');
        }
        if ($absenceDays > 0
            && ($absenceDays !== 1.0
                || !is_numeric($input['absence_source_id'] ?? null)
                || (int) $input['absence_source_id'] < 1
                || !is_numeric($input['absence_confirmed_by'] ?? null)
                || (int) $input['absence_confirmed_by'] < 1
                || (isset($input['prepared_by']) && (int) $input['prepared_by'] === (int) $input['absence_confirmed_by']))
        ) {
            throw new DomainException('An absence deduction requires a supervisor-confirmed absence flag for that workday.');
        }
        if ($manual) {
            $requester = filter_var($input['requested_by'] ?? null, FILTER_VALIDATE_INT);
            $approver = filter_var($input['approved_by'] ?? null, FILTER_VALIDATE_INT);
            if ($requester === false || $requester === null || $requester < 1
                || $approver === false || $approver === null || $approver < 1
                || $requester === $approver
            ) {
                throw new DomainException('Manual payroll entries require a reason and approval by a different person.');
            }
            if (!is_string($input['reason'] ?? null) || trim($input['reason']) === '') {
                throw new DomainException('Manual payroll entries require a reason.');
            }
        }

        $dailyRate = $monthlySalary * 12 / $divisor;
        $hourlyRate = $dailyRate / $hoursPerDay;
        $regularRate = $this->percentage($classRates['regular'] ?? null, 'Regular-day multiplier');
        $overtimeRate = $this->percentage($classRates['overtime'] ?? null, 'Overtime multiplier');
        $billableRegularHours = min($regularHours, $hoursPerDay);
        $lines = [];

        $regularMultiplier = $monthlyPaid && $scheduledDay
            ? max(0.0, $regularRate - 100.0)
            : $regularRate;
        $regularPay = $billableRegularHours * $hourlyRate * $regularMultiplier / 100;
        if ($regularPay > 0) {
            $lines[] = $this->line(
                'Earning',
                'WORK_' . strtoupper($dayClass),
                'Regular hours',
                $regularPay,
                $this->sourceType($manual, 'Attendance'),
                $input['manual_source_id'] ?? $input['attendance_source_id'] ?? null
            );
        }

        $overtimePay = $overtimeHours * $hourlyRate * $overtimeRate / 100;
        if ($overtimePay > 0) {
            $lines[] = $this->line(
                'Earning',
                'OVERTIME_' . strtoupper($dayClass),
                'Approved overtime',
                $overtimePay,
                $this->sourceType($manual, 'Overtime'),
                $input['manual_source_id'] ?? $input['overtime_source_id'] ?? null
            );
        }

        $nightRate = $this->percentage($work['night_differential_percent'] ?? null, 'Night differential');
        $nightPay = (
            $nightRegularHours * $hourlyRate * $regularRate / 100
            + $nightOvertimeHours * $hourlyRate * $overtimeRate / 100
        ) * $nightRate / 100;
        if ($nightPay > 0) {
            $lines[] = $this->line(
                'Earning',
                'NIGHT_DIFFERENTIAL',
                'Night differential',
                $nightPay,
                $this->sourceType($manual, 'Attendance'),
                $input['manual_source_id'] ?? $input['attendance_source_id'] ?? null
            );
        }

        $absenceDeduction = $dailyRate * $absenceDays;
        if ($absenceDeduction > 0) {
            $lines[] = $this->line(
                'Deduction',
                'ABSENCE',
                'Absence',
                $absenceDeduction,
                $this->sourceType($manual, 'Absence'),
                $input['manual_source_id'] ?? $input['absence_source_id']
            );
        }
        $leaveDeduction = $dailyRate * $unpaidLeaveDays;
        if ($leaveDeduction > 0) {
            $lines[] = $this->line(
                'Deduction',
                'UNPAID_LEAVE',
                'Unpaid leave',
                $leaveDeduction,
                $this->sourceType($manual, 'Leave'),
                $input['manual_source_id'] ?? $input['leave_source_id'] ?? null
            );
        }
        $minuteDeduction = ($lateMinutes + $undertimeMinutes) * $hourlyRate / 60;
        if ($minuteDeduction > 0) {
            $lines[] = $this->line(
                'Deduction',
                'LATE_UNDERTIME',
                'Late and undertime minutes',
                $minuteDeduction,
                $this->sourceType($manual, 'Attendance'),
                $input['manual_source_id'] ?? $input['attendance_source_id'] ?? null
            );
        }

        return [
            'daily_rate' => number_format(round($dailyRate, 2), 2, '.', ''),
            'hourly_rate' => number_format(round($hourlyRate, 2), 2, '.', ''),
            'lines' => $lines,
        ];
    }

    public function nightHours(string $timeIn, string $timeOut): float
    {
        try {
            $start = new DateTimeImmutable($timeIn);
            $end = new DateTimeImmutable($timeOut);
        } catch (Throwable $exception) {
            throw new InvalidArgumentException('Valid attendance time-in and time-out values are required.', 0, $exception);
        }
        if ($end <= $start) {
            $end = $end->modify('+1 day');
        }

        $seconds = 0;
        for ($date = $start->setTime(0, 0); $date <= $end; $date = $date->modify('+1 day')) {
            $nightStart = $date->setTime(22, 0);
            $nightEnd = $date->modify('+1 day')->setTime(6, 0);
            $overlapStart = $start > $nightStart ? $start : $nightStart;
            $overlapEnd = $end < $nightEnd ? $end : $nightEnd;
            if ($overlapEnd > $overlapStart) {
                $seconds += $overlapEnd->getTimestamp() - $overlapStart->getTimestamp();
            }
        }

        return round($seconds / 3600, 2);
    }

    private function line(string $type, string $code, string $description, float $amount, string $sourceType, mixed $sourceId): array
    {
        if ($sourceId !== null && !is_string($sourceId) && !is_int($sourceId)) {
            throw new InvalidArgumentException('Payroll line source IDs must be strings or integers.');
        }
        if ($sourceId === null || trim((string) $sourceId) === '') {
            throw new DomainException('Every calculated payroll line must have a source record ID.');
        }
        return [
            'item_type' => $type,
            'item_code' => $code,
            'description' => $description,
            'amount' => number_format(round($amount, 2), 2, '.', ''),
            'taxable' => $type === 'Earning',
            'taxable_amount' => $type === 'Earning' ? number_format(round($amount, 2), 2, '.', '') : '0.00',
            'source_type' => $sourceType,
            'source_id' => $sourceId === null ? null : (string) $sourceId,
        ];
    }

    private function sourceType(bool $manual, string $sourceType): string
    {
        return $manual ? 'Manual' : $sourceType;
    }

    private function positiveNumber(mixed $value, string $label): float
    {
        if (!is_numeric($value) || (float) $value <= 0) {
            throw new InvalidArgumentException($label . ' must be a positive number.');
        }
        return (float) $value;
    }

    private function nonNegativeNumber(mixed $value, string $label): float
    {
        if (!is_numeric($value) || (float) $value < 0) {
            throw new InvalidArgumentException($label . ' must be a non-negative number.');
        }
        return (float) $value;
    }

    private function percentage(mixed $value, string $label): float
    {
        if (!is_numeric($value) || (float) $value < 0) {
            throw new InvalidArgumentException($label . ' must be a non-negative percentage.');
        }
        return (float) $value;
    }
}
