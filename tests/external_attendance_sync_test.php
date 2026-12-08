<?php

require_once __DIR__ . '/../app/Services/ExternalAttendanceSyncService.php';

function assertAttendanceSync(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$connection = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$connection->exec(
    'CREATE TABLE employees (employee_code TEXT NOT NULL);
     CREATE TABLE payroll_attendance_records (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        source_record_id TEXT NOT NULL UNIQUE,
        employee_code TEXT NOT NULL,
        attendance_date TEXT NOT NULL,
        time_in TEXT,
        time_out TEXT,
        hours_worked NUMERIC,
        overtime_hours NUMERIC NOT NULL,
        late_minutes INTEGER NOT NULL,
        status TEXT NOT NULL,
        source_created_at TEXT,
        source_updated_at TEXT NOT NULL,
        source_payload TEXT NOT NULL,
        last_synced_at TEXT DEFAULT CURRENT_TIMESTAMP
     );
     CREATE TABLE payroll_attendance_sync_batches (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        date_from TEXT NOT NULL,
        date_to TEXT NOT NULL,
        source_count INTEGER NOT NULL,
        inserted_count INTEGER NOT NULL,
        updated_count INTEGER NOT NULL,
        unmatched_employee_codes TEXT NOT NULL,
        response_hash TEXT NOT NULL,
        synced_by INTEGER,
        synced_at TEXT DEFAULT CURRENT_TIMESTAMP
     );
     INSERT INTO employees (employee_code) VALUES
        (\'EMP-2026-2064\'), (\'EMP-2026-2796\');'
);

$payload = [
    'success' => true,
    'source' => 'local',
    'from' => '2026-12-04',
    'to' => '2026-12-04',
    'count' => 3,
    'records' => [
        [
            'id' => 3,
            'employee_id' => 14,
            'employee_code' => 'EMP-2026-2064',
            'full_name' => 'Isabel Baturi',
            'attendance_date' => '2026-12-04',
            'time_in' => '2026-12-04 08:13:30',
            'time_out' => '2026-12-04 08:13:39',
            'hours_worked' => 0,
            'overtime_hours' => 0,
            'late_minutes' => 0,
            'status' => 'present',
            'created_at' => '2026-12-04 08:13:30',
            'updated_at' => '2026-12-04 08:13:39',
        ],
        [
            'id' => 4,
            'employee_id' => 15,
            'employee_code' => 'EMP-2026-2796',
            'full_name' => 'Mary Ann Baturi',
            'attendance_date' => '2026-12-04',
            'time_in' => '2026-12-04 09:11:39',
            'time_out' => '2026-12-04 10:15:00',
            'hours_worked' => 1.05,
            'overtime_hours' => 0,
            'late_minutes' => 0,
            'status' => 'present',
            'created_at' => '2026-12-04 09:11:39',
            'updated_at' => '2026-12-04 10:15:00',
        ],
        [
            'id' => 2,
            'employee_id' => 12,
            'employee_code' => 'EMP-2026-0073',
            'full_name' => 'Stephen Kyle Viray',
            'attendance_date' => '2026-12-04',
            'time_in' => '2026-12-04 07:58:39',
            'time_out' => '2026-12-04 08:13:37',
            'hours_worked' => 0.23,
            'overtime_hours' => 0,
            'late_minutes' => 0,
            'status' => 'present',
            'created_at' => '2026-12-04 07:58:39',
            'updated_at' => '2026-12-04 08:13:37',
        ],
    ],
];

putenv('PAYROLL_ATTENDANCE_API_URL=https://attendance.example.test/api/attendance_api.php');
putenv('PAYROLL_ATTENDANCE_API_KEY=test-key-not-a-secret');
$service = new ExternalAttendanceSyncService(
    $connection,
    static function (string $url, string $apiKey, string $from, string $to) use (&$payload): array {
        assertAttendanceSync(
            $url === 'https://attendance.example.test/api/attendance_api.php'
                && $apiKey === 'test-key-not-a-secret'
                && $from === '2026-12-04'
                && $to === '2026-12-04',
            'Attendance sync must send the configured endpoint and requested date range.'
        );
        return $payload;
    }
);

$first = $service->sync('2026-12-04', '2026-12-04', 1);
assertAttendanceSync($first['inserted'] === 3, 'All complete source records should be imported idempotently.');
assertAttendanceSync(
    $first['unmatched_employee_codes'] === ['EMP-2026-0073'],
    'Unmatched source employee codes must be reported without mapping source numeric IDs.'
);
$savedHours = $connection->query(
    "SELECT hours_worked FROM payroll_attendance_records WHERE source_record_id = '4'"
)->fetchColumn();
assertAttendanceSync((string) $savedHours === '1.05', 'Decimal-hour values must be preserved as hours, not minutes.');
$savedPayload = json_decode(
    (string) $connection->query(
        "SELECT source_payload FROM payroll_attendance_records WHERE source_record_id = '4'"
    )->fetchColumn(),
    true
);
assertAttendanceSync(
    is_array($savedPayload)
        && !array_key_exists('full_name', $savedPayload)
        && !array_key_exists('employee_id', $savedPayload),
    'The attendance snapshot must not retain redundant names or foreign numeric employee IDs.'
);

$same = $service->sync('2026-12-04', '2026-12-04', 1);
assertAttendanceSync($same['inserted'] === 0 && $same['updated'] === 0, 'Re-importing an unchanged response must be idempotent.');

$payload['records'][0]['hours_worked'] = 7.5;
$payload['records'][0]['updated_at'] = '2026-12-04 12:00:00';
$updated = $service->sync('2026-12-04', '2026-12-04', 1);
assertAttendanceSync($updated['updated'] === 1, 'A newer source version should update the imported attendance record.');
assertAttendanceSync(
    (string) $connection->query(
        "SELECT hours_worked FROM payroll_attendance_records WHERE source_record_id = '3'"
    )->fetchColumn() === '7.5',
    'The latest source hours must be persisted.'
);

$payload['records'][0]['hours_worked'] = 0.23;
$payload['records'][0]['updated_at'] = '2026-12-04 08:13:39';
$stale = $service->sync('2026-12-04', '2026-12-04', 1);
assertAttendanceSync($stale['updated'] === 0, 'Older source versions must not overwrite newer attendance data.');
assertAttendanceSync(
    (string) $connection->query(
        "SELECT hours_worked FROM payroll_attendance_records WHERE source_record_id = '3'"
    )->fetchColumn() === '7.5',
    'Stale source data must leave the latest hours intact.'
);

$payload['count'] = 4;
try {
    $service->sync('2026-12-04', '2026-12-04', 1);
    throw new RuntimeException('An inconsistent response count must be rejected.');
} catch (RuntimeException $exception) {
    assertAttendanceSync(
        str_contains($exception->getMessage(), 'inconsistent'),
        'The importer should report an inconsistent response rather than silently accepting it.'
    );
}
assertAttendanceSync(
    (int) $connection->query('SELECT COUNT(*) FROM payroll_attendance_sync_batches')->fetchColumn() === 4,
    'Invalid responses must not create successful sync batches.'
);

fwrite(STDOUT, "External attendance sync tests passed.\n");
