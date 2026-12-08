<?php

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../Repositories/SettingsRepository.php';
require_once __DIR__ . '/../Services/PayrollDraftRunService.php';
require_once __DIR__ . '/../Services/RoleAccess.php';

final class PayrollController
{
    public static function handleRequest(): array
    {
        $user = $_SESSION['user'] ?? [];
        $role = is_array($user) && is_string($user['role'] ?? null) ? $user['role'] : '';
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            self::processPost(is_array($user) ? $user : []);
        }

        $flash = $_SESSION['payroll_flash'] ?? null;
        unset($_SESSION['payroll_flash']);

        if ($role !== 'employee'
            && $role !== 'internal_auditor'
            && !RoleAccess::canManagePayroll($role)
        ) {
            http_response_code(403);
            exit('Your account is not allowed to manage payroll.');
        }

        try {
            $connection = getDatabaseConnection();
            if ($role === 'employee') {
                return self::employeePageData($connection, $user, $flash);
            }

            $runService = new PayrollDraftRunService($connection);
            $organization = [
                'name' => 'Priority Handling Inc',
                'business_location' => 'Philippines',
                'address' => '',
                'city' => '',
                'province' => '',
                'postal_code' => '',
                'tax_id' => '',
            ];
            try {
                $organization = (new SettingsRepository($connection))->get('organization', $organization);
            } catch (PDOException $exception) {
                error_log('Payroll organization details could not be loaded: ' . $exception->getMessage());
            }
            $runs = $connection->query(
                'SELECT r.id, r.run_type, r.status, r.created_at, p.period_start, p.period_end,
                        p.pay_date, g.group_name,
                        (SELECT COUNT(*) FROM payroll_employee_results er WHERE er.payroll_run_id = r.id) AS employee_count,
                        (SELECT COUNT(*) FROM payroll_employee_results er
                         INNER JOIN payroll_payments payment ON payment.employee_result_id = er.id
                         WHERE er.payroll_run_id = r.id AND payment.status = \'Transferred/Paid\') AS paid_count
                 FROM payroll_runs r
                 INNER JOIN payroll_periods p ON p.id = r.payroll_period_id
                 INNER JOIN payroll_groups g ON g.id = p.pay_group_id
                 ORDER BY p.pay_date DESC, r.id DESC
                 LIMIT 20'
            )->fetchAll();
            $requestedRunId = filter_var($_GET['run_id'] ?? null, FILTER_VALIDATE_INT);
            $runDetail = null;
            if ($requestedRunId !== false && $requestedRunId !== null && $requestedRunId > 0) {
                $runDetail = $runService->getRun((int) $requestedRunId);
                if ($runDetail === null) {
                    $flash = ['type' => 'error', 'message' => 'The selected payroll run could not be found.'];
                }
            } elseif (isset($_GET['run_id'])) {
                $flash = ['type' => 'error', 'message' => 'Choose a valid payroll run.'];
            }

            return [
                'isEmployee' => false,
                'runs' => $runs,
                'runDetail' => $runDetail,
                'organization' => $organization,
                'suggestedMonth' => $runService->suggestedMonth(),
                'canCalculate' => RoleAccess::canManagePayroll($role),
                'payslips' => [],
                'migrationRequired' => false,
                'loadError' => false,
                'flash' => is_array($flash) ? $flash : null,
            ];
        } catch (PDOException $exception) {
            error_log('Payroll page database error: ' . $exception->getMessage());
            $migrationRequired = str_contains(strtolower($exception->getMessage()), 'payroll_');
            return [
                'isEmployee' => $role === 'employee',
                'runs' => [],
                'runDetail' => null,
                'suggestedMonth' => date('Y-m'),
                'canCalculate' => false,
                'payslips' => [],
                'migrationRequired' => $migrationRequired,
                'loadError' => !$migrationRequired,
                'flash' => is_array($flash) ? $flash : [
                    'type' => 'error',
                    'message' => $migrationRequired
                        ? 'Apply the payroll database migration before using this module.'
                        : 'Payroll data could not be loaded. Check the database connection.',
                ],
            ];
        } catch (RuntimeException $exception) {
            error_log('Payroll page configuration error: ' . $exception->getMessage());
            return [
                'isEmployee' => $role === 'employee',
                'runs' => [],
                'runDetail' => null,
                'suggestedMonth' => date('Y-m'),
                'canCalculate' => false,
                'payslips' => [],
                'migrationRequired' => false,
                'loadError' => true,
                'flash' => is_array($flash) ? $flash : [
                    'type' => 'error',
                    'message' => 'Payroll data could not be loaded. Check the database configuration.',
                ],
            ];
        }
    }

    private static function processPost(array $user): void
    {
        $role = is_string($user['role'] ?? null) ? $user['role'] : '';
        if (!RoleAccess::canManagePayroll($role)) {
            http_response_code(403);
            exit('Your account is not allowed to calculate payroll.');
        }

        $postedToken = $_POST['csrf_token'] ?? null;
        $sessionToken = $_SESSION['csrf_token'] ?? null;
        if (!is_string($postedToken)
            || !is_string($sessionToken)
            || !hash_equals($sessionToken, $postedToken)
        ) {
            http_response_code(403);
            exit('The security token is invalid. Refresh the page and try again.');
        }
        $action = $_POST['action'] ?? null;
        if (!in_array($action, ['calculate_draft', 'recalculate_draft'], true)) {
            http_response_code(400);
            exit('Choose a supported payroll action.');
        }

        $actorId = filter_var($user['id'] ?? null, FILTER_VALIDATE_INT);
        if ($actorId === false || $actorId === null) {
            $_SESSION['payroll_flash'] = ['type' => 'error', 'message' => 'A valid payroll user is required.'];
            self::redirectToPayroll();
        }

        try {
            $runService = new PayrollDraftRunService(getDatabaseConnection());
            if ($action === 'calculate_draft') {
                $month = $_POST['payroll_month'] ?? null;
                $cutoff = filter_var($_POST['cutoff'] ?? null, FILTER_VALIDATE_INT);
                if (!is_string($month) || $cutoff === false) {
                    $_SESSION['payroll_flash'] = ['type' => 'error', 'message' => 'Enter a payroll month and cutoff.'];
                    self::redirectToPayroll();
                }
                $runId = $runService->createDraftRun($month, (int) $cutoff, (int) $actorId);
            } else {
                $runId = filter_var($_POST['run_id'] ?? null, FILTER_VALIDATE_INT);
                if ($runId === false || $runId === null || $runId < 1) {
                    $_SESSION['payroll_flash'] = ['type' => 'error', 'message' => 'Choose a valid payroll run to refresh.'];
                    self::redirectToPayroll();
                }
                $runId = $runService->recalculateDraftRun((int) $runId, (int) $actorId);
                $_SESSION['payroll_flash'] = [
                    'type' => 'success',
                    'message' => 'The draft payroll was refreshed from the latest approved records.',
                ];
                header('Location: index.php?page=payroll&run_id=' . $runId);
                exit;
            }
            $_SESSION['payroll_flash'] = [
                'type' => 'success',
                'message' => 'The draft payroll calculation is ready. No payment or payslip was created.',
            ];
            header('Location: index.php?page=payroll&run_id=' . $runId);
            exit;
        } catch (InvalidArgumentException | DomainException $exception) {
            $_SESSION['payroll_flash'] = ['type' => 'error', 'message' => $exception->getMessage()];
        } catch (PDOException $exception) {
            error_log('Payroll draft calculation database error: ' . $exception->getMessage());
            $_SESSION['payroll_flash'] = [
                'type' => 'error',
                'message' => 'The draft payroll calculation could not be saved. Check the payroll database and try again.',
            ];
        } catch (Throwable $exception) {
            error_log('Payroll draft calculation failed: ' . $exception->getMessage());
            $_SESSION['payroll_flash'] = [
                'type' => 'error',
                'message' => 'The draft payroll calculation failed. Check the application log for details.',
            ];
        }
        self::redirectToPayroll();
    }

    private static function redirectToPayroll(): void
    {
        header('Location: index.php?page=payroll');
        exit;
    }

    private static function employeePageData(PDO $connection, array $user, mixed $flash): array
    {
        $employeeId = filter_var($user['employee_id'] ?? null, FILTER_VALIDATE_INT);
        if ($employeeId === false || $employeeId === null || $employeeId < 1) {
            return [
                'isEmployee' => true,
                'runs' => [],
                'payslips' => [],
                'migrationRequired' => false,
                'loadError' => false,
                'flash' => ['type' => 'error', 'message' => 'Your account is not linked to an employee record. Contact Payroll.'],
            ];
        }

        $statement = $connection->prepare(
            'SELECT ps.id, p.period_start, p.period_end, p.pay_date,
                    er.gross_pay, er.taxable_pay, er.employee_contributions,
                    er.withholding_tax, er.other_deductions, er.reimbursements, er.net_pay,
                    (er.employee_contributions + er.withholding_tax + er.other_deductions) AS total_deductions,
                    ps.released_at
             FROM payroll_payslips ps
             INNER JOIN payroll_employee_results er ON er.id = ps.employee_result_id
             INNER JOIN payroll_runs r ON r.id = er.payroll_run_id
             INNER JOIN payroll_periods p ON p.id = r.payroll_period_id
             INNER JOIN payroll_payments payment ON payment.employee_result_id = er.id
             WHERE er.employee_id = :employee_id
               AND ps.released_at IS NOT NULL
               AND payment.status = \'Transferred/Paid\'
               AND r.status = \'Disbursed\'
             ORDER BY p.pay_date DESC, ps.id DESC'
        );
        $statement->execute(['employee_id' => $employeeId]);
        $payslips = $statement->fetchAll();
        $actorId = filter_var($user['id'] ?? null, FILTER_VALIDATE_INT);
        if ($actorId === false || $actorId === null || $actorId < 1) {
            throw new RuntimeException('The employee session has no valid user ID.');
        }
        $audit = $connection->prepare(
            'INSERT INTO payroll_audit_logs
                (actor_id, actor_type, action, entity_type, entity_id, reason)
             VALUES
                (:actor_id, \'User\', \'Viewed Payslips\', \'Employee Payslip List\', :entity_id, \'Employee self-service\')'
        );
        $audit->execute([
            'actor_id' => $actorId,
            'entity_id' => (string) $employeeId,
        ]);

        return [
            'isEmployee' => true,
            'runs' => [],
            'payslips' => $payslips,
            'migrationRequired' => false,
            'loadError' => false,
            'flash' => is_array($flash) ? $flash : null,
        ];
    }

}
