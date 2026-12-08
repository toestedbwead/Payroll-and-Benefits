<?php

require_once __DIR__ . '/../app/Services/ExternalPayrollSourceSyncService.php';

function assertPayrollSourceSync(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$connection = new PDO('sqlite::memory:');
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$connection->exec('CREATE TABLE employees (employee_code TEXT NOT NULL)');
$connection->exec(
    'CREATE TABLE payroll_leave_imports (
        source_leave_id TEXT NOT NULL, source_version TEXT NOT NULL, employee_code TEXT NOT NULL,
        leave_status TEXT NOT NULL, leave_type TEXT NOT NULL, start_date TEXT NOT NULL, end_date TEXT NOT NULL,
        quantities_json TEXT NOT NULL, source_updated_at TEXT NOT NULL,
        UNIQUE (source_leave_id, source_version)
    )'
);
$connection->exec(
    'CREATE TABLE payroll_overtime_imports (
        source_overtime_id TEXT NOT NULL, source_version TEXT NOT NULL, employee_code TEXT NOT NULL,
        overtime_date TEXT NOT NULL, start_time TEXT, end_time TEXT, total_hours TEXT NOT NULL,
        overtime_status TEXT NOT NULL, source_updated_at TEXT NOT NULL,
        UNIQUE (source_overtime_id, source_version)
    )'
);
$connection->exec(
    'CREATE TABLE payroll_claim_imports (
        source_claim_id TEXT NOT NULL, source_version TEXT NOT NULL, source_request_number TEXT,
        employee_code TEXT NOT NULL, request_type TEXT NOT NULL, claim_category TEXT, claim_status TEXT NOT NULL,
        claim_date TEXT, amount TEXT, amount_path TEXT, has_proof INTEGER NOT NULL, proof_count INTEGER NOT NULL,
        source_created_at TEXT, source_updated_at TEXT NOT NULL,
        UNIQUE (source_claim_id, source_version)
    )'
);
$connection->exec(
    'CREATE TABLE payroll_source_sync_batches (
        source_type TEXT NOT NULL, date_from TEXT, date_to TEXT, source_count INTEGER NOT NULL,
        inserted_count INTEGER NOT NULL, updated_count INTEGER NOT NULL, unmatched_employee_codes TEXT NOT NULL,
        response_hash TEXT NOT NULL, synced_by INTEGER
    )'
);
$connection->exec("INSERT INTO employees (employee_code) VALUES ('EMP-2026-2796')");

$responses = [
    'leave' => [
        'success' => true,
        'mode' => 'leave',
        'summary' => ['returned' => 1, 'limit' => 500, 'offset' => 0],
        'next_since' => '2026-12-04T11:16:58+00:00',
        'leave' => [[
            'id' => 3,
            'leave_type' => 'sick',
            'start_date' => '2026-12-04',
            'end_date' => '2026-12-05',
            'total_days' => '2.0',
            'status' => 'approved',
            'reason' => 'Personal details should not be stored.',
            'employee_code' => 'EMP-2026-2796',
            'full_name' => 'Sample Employee',
            'updated_at' => '2026-12-04 10:23:26',
        ]],
    ],
    'overtime' => [
        'success' => true,
        'mode' => 'overtime',
        'summary' => ['returned' => 1, 'limit' => 500, 'offset' => 0],
        'next_since' => '2026-12-04T11:17:55+00:00',
        'overtime' => [[
            'id' => 2,
            'date' => '2026-12-04',
            'start_time' => '12:00:00',
            'end_time' => '15:00:00',
            'total_hours' => '3.00',
            'status' => 'approved',
            'employee_code' => 'EMP-2026-2796',
            'full_name' => 'Sample Employee',
            'updated_at' => '2026-12-04 10:23:24',
        ]],
    ],
    'claims' => [
        'success' => true,
        'mode' => 'claims',
        'summary' => ['returned' => 1, 'limit' => 500, 'offset' => 0],
        'next_since' => '2026-12-04T11:18:00+00:00',
        'data' => [[
            'id' => 9,
            'request_number' => 'REQ-9',
            'request_type' => 'reimbursement',
            'status' => 'approved',
            'claim_date' => '2026-12-04',
            'claim_category' => 'medical',
            'request_data' => ['amount' => '1250.00'],
            'has_proof' => true,
            'proof_count' => 1,
            'employee_code' => 'EMP-2026-2796',
            'full_name' => 'Sample Employee',
            'email' => 'sample@example.test',
            'updated_at' => '2026-12-04 10:23:30',
            'created_at' => '2026-12-04 10:00:00',
        ]],
    ],
];

$requestOverride = static function (string $url, array $headers, array $query) use ($responses): array {
    $source = str_contains($url, 'leave.php')
        ? 'leave'
        : (str_contains($url, 'overtime.php') ? 'overtime' : 'claims');
    assertPayrollSourceSync(
        in_array('X-API-KEY: test-core-key', $headers, true)
            || in_array('X-API-KEY: test-claims-token', $headers, true),
        'The source-specific configured authentication header must be used.'
    );
    assertPayrollSourceSync($query['limit'] === 500 && $query['offset'] === 0, 'Imports must use bounded pagination.');
    if ($source === 'overtime') {
        assertPayrollSourceSync($query['from'] === '2026-12-01' && $query['to'] === '2026-12-31', 'Overtime imports must be date-bounded.');
    }
    if ($source === 'claims') {
        assertPayrollSourceSync($query['mode'] === 'claims', 'Claims must use the claims API mode.');
        assertPayrollSourceSync(
            in_array('X-API-KEY: test-claims-token', $headers, true),
            'Claims must use the API documented X-API-KEY authentication header.'
        );
    }
    return $responses[$source];
};

putenv('CORE_HR_API_KEY=test-core-key');
putenv('PAYROLL_CLAIMS_API_TOKEN=test-claims-token');
putenv('PAYROLL_CLAIMS_AMOUNT_PATH=amount');
$service = new ExternalPayrollSourceSyncService($connection, $requestOverride);

$leave = $service->sync('leave', '2026-12-01', '2026-12-31', 7);
assertPayrollSourceSync($leave['inserted'] === 1, 'Approved leave should be imported as a new version.');
assertPayrollSourceSync(
    json_decode((string) $connection->query('SELECT quantities_json FROM payroll_leave_imports')->fetchColumn(), true)
        === ['total_days' => '2.00'],
    'Leave quantities should preserve API day totals for configured pay treatment.'
);

$overtime = $service->sync('overtime', '2026-12-01', '2026-12-31', 7);
assertPayrollSourceSync($overtime['inserted'] === 1, 'Approved overtime should be staged.');
assertPayrollSourceSync(
    (string) $connection->query('SELECT total_hours FROM payroll_overtime_imports')->fetchColumn() === '3.00',
    'Approved overtime hours should be preserved.'
);

$claims = $service->sync('claims', '2026-12-01', '2026-12-31', 7);
assertPayrollSourceSync($claims['inserted'] === 1, 'Claims should be staged as a new source version.');
assertPayrollSourceSync(
    (string) $connection->query('SELECT amount FROM payroll_claim_imports')->fetchColumn() === '1250.00',
    'The configurable amount path should extract the claim amount.'
);
assertPayrollSourceSync(
    (int) $connection->query('SELECT COUNT(*) FROM payroll_source_sync_batches')->fetchColumn() === 3,
    'Each feed synchronization should create an audit batch.'
);

$responses['claims']['data'][0]['updated_at'] = '2026-12-04 10:23:29';
$staleService = new ExternalPayrollSourceSyncService(
    $connection,
    static function (string $url, array $headers, array $query) use (&$responses): array {
        return $responses['claims'];
    }
);
$stale = $staleService->sync('claims', '2026-12-01', '2026-12-31', 7);
assertPayrollSourceSync($stale['inserted'] === 0 && $stale['updated'] === 0, 'Older source versions must not be re-imported.');
assertPayrollSourceSync(
    (int) $connection->query('SELECT COUNT(*) FROM payroll_claim_imports')->fetchColumn() === 1,
    'Stale claims must not create duplicate historical versions.'
);

fwrite(STDOUT, "External payroll source sync tests passed.\n");
