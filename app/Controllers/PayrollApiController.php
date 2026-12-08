<?php

require_once __DIR__ . '/../Services/PayrollPayslipTokenVerifier.php';
require_once __DIR__ . '/../../config/database.php';

final class PayrollApiController
{
    public static function handleRequest(): never
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            self::respond(405, ['success' => false, 'error' => 'Method not allowed.']);
        }

        $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (!is_string($authorization) || !preg_match('/^Bearer\s+([^\s]+)$/i', $authorization, $matches)) {
            self::respond(401, ['success' => false, 'error' => 'A signed employee access token is required.']);
        }

        try {
            $employeeCode = (new PayrollPayslipTokenVerifier())->verify($matches[1]);
        } catch (InvalidArgumentException $exception) {
            self::respond(401, ['success' => false, 'error' => $exception->getMessage()]);
        } catch (RuntimeException $exception) {
            error_log('Payroll payslip token configuration error: ' . $exception->getMessage());
            self::respond(503, ['success' => false, 'error' => 'Payslip access is temporarily unavailable.']);
        }

        $action = $_GET['action'] ?? null;
        if (!is_string($action) || !in_array($action, ['payslips', 'payslip'], true)) {
            self::respond(404, ['success' => false, 'error' => 'Unknown payroll API action.']);
        }

        try {
            $connection = getDatabaseConnection();
            if ($action === 'payslips') {
                $statement = $connection->prepare(
                    'SELECT ps.id, pp.period_start, pp.period_end, pp.pay_date,
                            er.employee_code_snapshot, er.employee_name_snapshot,
                            er.gross_pay, er.taxable_pay, er.employee_contributions,
                            er.withholding_tax, er.other_deductions, er.reimbursements,
                            er.net_pay, er.employer_contributions, ps.released_at
                     FROM payroll_payslips ps
                     INNER JOIN payroll_employee_results er ON er.id = ps.employee_result_id
                     INNER JOIN payroll_runs pr ON pr.id = er.payroll_run_id
                     INNER JOIN payroll_periods pp ON pp.id = pr.payroll_period_id
                     INNER JOIN payroll_payments payment ON payment.employee_result_id = er.id
                     WHERE er.employee_code_snapshot = :employee_code
                       AND ps.released_at IS NOT NULL
                       AND payment.status = \'Transferred/Paid\'
                       AND pr.status = \'Disbursed\'
                     ORDER BY pp.pay_date DESC, ps.id DESC'
                );
                $statement->execute(['employee_code' => $employeeCode]);
                $payslips = $statement->fetchAll();
                self::recordAccess($connection, 'List Payslips', $employeeCode);
                self::respond(200, ['success' => true, 'payslips' => $payslips]);
            }

            $payslipId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
            if ($payslipId === false || $payslipId === null || $payslipId < 1) {
                self::respond(400, ['success' => false, 'error' => 'A valid payslip ID is required.']);
            }

            $statement = $connection->prepare(
                'SELECT ps.id, ps.payslip_snapshot, ps.content_hash, ps.released_at
                 FROM payroll_payslips ps
                 INNER JOIN payroll_employee_results er ON er.id = ps.employee_result_id
                 INNER JOIN payroll_runs pr ON pr.id = er.payroll_run_id
                 INNER JOIN payroll_payments payment ON payment.employee_result_id = er.id
                 WHERE ps.id = :payslip_id
                   AND er.employee_code_snapshot = :employee_code
                   AND ps.released_at IS NOT NULL
                   AND payment.status = \'Transferred/Paid\'
                   AND pr.status = \'Disbursed\''
            );
            $statement->execute([
                'payslip_id' => $payslipId,
                'employee_code' => $employeeCode,
            ]);
            $payslip = $statement->fetch();
            if (!is_array($payslip)) {
                self::respond(404, ['success' => false, 'error' => 'Payslip not found.']);
            }
            self::recordAccess($connection, 'Read Payslip', (string) $payslipId, $employeeCode);

            $snapshotJson = (string) $payslip['payslip_snapshot'];
            if (!hash_equals((string) $payslip['content_hash'], hash('sha256', $snapshotJson))) {
                error_log('Payroll payslip integrity check failed for payslip ID ' . $payslipId . '.');
                self::respond(500, ['success' => false, 'error' => 'The payslip could not be loaded.']);
            }

            try {
                $snapshot = json_decode($snapshotJson, true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                error_log('Payroll payslip snapshot decode error: ' . $exception->getMessage());
                self::respond(500, ['success' => false, 'error' => 'The payslip could not be loaded.']);
            }
            if (!is_array($snapshot)) {
                self::respond(500, ['success' => false, 'error' => 'The payslip could not be loaded.']);
            }

            self::respond(200, [
                'success' => true,
                'payslip' => [
                    'id' => (int) $payslip['id'],
                    'released_at' => $payslip['released_at'],
                    'details' => $snapshot,
                ],
            ]);
        } catch (PDOException $exception) {
            error_log('Payroll payslip API database error: ' . $exception->getMessage());
            self::respond(503, ['success' => false, 'error' => 'Payslip access is temporarily unavailable.']);
        } catch (RuntimeException $exception) {
            error_log('Payroll payslip API configuration error: ' . $exception->getMessage());
            self::respond(503, ['success' => false, 'error' => 'Payslip access is temporarily unavailable.']);
        }
    }

    private static function recordAccess(PDO $connection, string $action, string $entityId, ?string $employeeCode = null): void
    {
        $statement = $connection->prepare(
            'INSERT INTO payroll_audit_logs
                (actor_id, actor_type, action, entity_type, entity_id, new_values, reason)
             VALUES
                (NULL, \'Employee API\', :action, \'Payslip\', :entity_id, :new_values, \'Signed employee token\')'
        );
        $statement->execute([
            'action' => $action,
            'entity_id' => $entityId,
            'new_values' => $employeeCode === null
                ? null
                : json_encode(['employee_code' => $employeeCode], JSON_THROW_ON_ERROR),
        ]);
    }

    private static function respond(int $status, array $payload): never
    {
        http_response_code($status);
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}
