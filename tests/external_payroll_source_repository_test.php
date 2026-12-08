<?php

require_once __DIR__ . '/../app/Repositories/ExternalPayrollSourceRepository.php';

function assertExternalPayrollSourceRepository(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$connection = new PDO('sqlite::memory:');
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$connection->exec('CREATE TABLE employees (employee_code TEXT NOT NULL, first_name TEXT, last_name TEXT)');
$connection->exec(
    'CREATE TABLE payroll_attendance_records (
        id INTEGER PRIMARY KEY, employee_code TEXT NOT NULL, attendance_date TEXT NOT NULL,
        time_in TEXT, time_out TEXT, hours_worked TEXT, overtime_hours TEXT, late_minutes INTEGER,
        status TEXT NOT NULL, source_updated_at TEXT NOT NULL
    )'
);
$connection->exec(
    'CREATE TABLE payroll_leave_imports (
        id INTEGER PRIMARY KEY, source_leave_id TEXT NOT NULL, employee_code TEXT NOT NULL,
        leave_type TEXT NOT NULL, leave_status TEXT NOT NULL, start_date TEXT NOT NULL, end_date TEXT NOT NULL,
        quantities_json TEXT, source_updated_at TEXT NOT NULL
    )'
);
$connection->exec(
    'CREATE TABLE payroll_overtime_imports (
        id INTEGER PRIMARY KEY, source_overtime_id TEXT NOT NULL, employee_code TEXT NOT NULL,
        overtime_date TEXT NOT NULL, start_time TEXT, end_time TEXT, total_hours TEXT,
        overtime_status TEXT NOT NULL, source_updated_at TEXT NOT NULL
    )'
);
$connection->exec(
    'CREATE TABLE payroll_claim_imports (
        id INTEGER PRIMARY KEY, source_claim_id TEXT NOT NULL, source_request_number TEXT,
        employee_code TEXT NOT NULL, request_type TEXT NOT NULL, claim_category TEXT, claim_status TEXT NOT NULL,
        claim_date TEXT, amount TEXT, has_proof INTEGER NOT NULL, proof_count INTEGER NOT NULL,
        source_updated_at TEXT NOT NULL
    )'
);

$connection->exec("INSERT INTO employees VALUES ('EMP-1', 'Ari', 'Employee')");
$connection->exec("INSERT INTO employees VALUES ('EMP-2', 'Other', 'Employee')");
$connection->exec(
    "INSERT INTO payroll_attendance_records VALUES
        (1, 'EMP-1', '2026-12-01', '08:00', '17:00', '8.00', '0.00', 0, 'present', '2026-12-01 17:00:00'),
        (2, 'EMP-1', '2026-12-02', '08:00', '17:00', '8.00', '0.00', 0, 'present', '2026-12-02 17:00:00'),
        (3, 'EMP-2', '2026-12-02', '08:00', '17:00', '8.00', '0.00', 0, 'present', '2026-12-02 17:00:00')"
);
$connection->exec(
    "INSERT INTO payroll_leave_imports VALUES
        (1, 'LEAVE-1', 'EMP-1', 'sick', 'pending', '2026-12-01', '2026-12-01', '{\"total_days\":\"1.00\"}', '2026-12-01 09:00:00'),
        (2, 'LEAVE-1', 'EMP-1', 'sick', 'approved', '2026-12-01', '2026-12-01', '{\"total_days\":\"1.00\"}', '2026-12-02 09:00:00'),
        (3, 'LEAVE-2', 'EMP-2', 'vacation', 'approved', '2026-12-02', '2026-12-02', '{\"total_days\":\"1.00\"}', '2026-12-02 09:00:00')"
);
$connection->exec(
    "INSERT INTO payroll_overtime_imports VALUES
        (1, 'OT-1', 'EMP-1', '2026-12-01', '17:00', '19:00', '2.00', 'pending', '2026-12-01 20:00:00'),
        (2, 'OT-1', 'EMP-1', '2026-12-01', '17:00', '19:00', '2.00', 'approved', '2026-12-02 20:00:00')"
);
$connection->exec(
    "INSERT INTO payroll_claim_imports VALUES
        (1, 'CLAIM-1', 'REQ-1', 'EMP-1', 'reimbursement', 'Medical', 'pending', '2026-12-01', '50.00', 1, 1, '2026-12-01 10:00:00'),
        (2, 'CLAIM-1', 'REQ-1', 'EMP-1', 'reimbursement', 'Medical', 'approved', '2026-12-01', '50.00', 1, 1, '2026-12-02 10:00:00'),
        (3, 'CLAIM-2', 'REQ-2', 'EMP-1', 'reimbursement', '', 'pending', '2026-12-02', NULL, 0, 0, '2026-12-02 10:00:00')"
);

$repository = new ExternalPayrollSourceRepository($connection);
$activity = $repository->employeeActivity('EMP-1');
assertExternalPayrollSourceRepository($activity['attendance']['count'] === 2, 'Attendance totals should be scoped to the requested employee.');
assertExternalPayrollSourceRepository(count($activity['attendance']['records']) === 2, 'Recent attendance should be returned.');
assertExternalPayrollSourceRepository($activity['leave']['count'] === 1, 'Leave totals should include only the latest source version.');
assertExternalPayrollSourceRepository($activity['leave']['records'][0]['leave_status'] === 'approved', 'The latest leave version should be displayed.');
assertExternalPayrollSourceRepository($activity['leave']['records'][0]['total_days'] === '1.00', 'Leave day totals should be decoded for display.');
assertExternalPayrollSourceRepository($activity['overtime']['count'] === 1, 'Overtime totals should include only the latest source version.');
assertExternalPayrollSourceRepository($activity['overtime']['records'][0]['overtime_status'] === 'approved', 'The latest overtime version should be displayed.');

$categories = $repository->claimCategorySummary();
assertExternalPayrollSourceRepository(count($categories) === 2, 'Category totals should include current claims only.');
assertExternalPayrollSourceRepository($categories[0]['claim_category'] === 'Medical', 'Claim categories should be ordered by name.');
assertExternalPayrollSourceRepository((int) $categories[0]['record_count'] === 1, 'Claim category counts should exclude old source versions.');
assertExternalPayrollSourceRepository((float) $categories[0]['known_amount_total'] === 50.0, 'Claim category totals should sum known amounts.');
assertExternalPayrollSourceRepository((int) $categories[1]['missing_amount_count'] === 1, 'Missing claim amounts should be counted.');
assertExternalPayrollSourceRepository($repository->countCurrentClaims() === 2, 'The current claim total should exclude older source versions.');
$claims = $repository->listCurrentClaims(50, 0);
assertExternalPayrollSourceRepository(count($claims) === 2, 'Current claim listing should return the latest claim versions.');
assertExternalPayrollSourceRepository($claims[0]['first_name'] === 'Ari', 'Imported claims should be joined to their local employee.');

fwrite(STDOUT, "External payroll source repository tests passed.\n");
