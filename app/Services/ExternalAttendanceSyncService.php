<?php

require_once __DIR__ . '/../../config/database.php';

final class ExternalAttendanceSyncService
{
    private PDO $connection;
    private ?Closure $requestOverride;

    public function __construct(?PDO $connection = null, ?callable $requestOverride = null)
    {
        $this->connection = $connection ?? getDatabaseConnection();
        $this->requestOverride = $requestOverride === null ? null : Closure::fromCallable($requestOverride);
    }

    public function sync(string $from, string $to, ?int $actorId = null): array
    {
        $this->validateDateRange($from, $to);
        $url = getenv('PAYROLL_ATTENDANCE_API_URL')
            ?: 'https://ukki-8a3a48.subhub.tr/api/attendance_api.php';
        $apiKey = getenv('PAYROLL_ATTENDANCE_API_KEY');
        if (!is_string($apiKey) || trim($apiKey) === '') {
            throw new RuntimeException('PAYROLL_ATTENDANCE_API_KEY is not configured.');
        }

        $this->validateEndpoint($url);
        $payload = $this->requestOverride === null
            ? $this->fetch($url, $apiKey, $from, $to)
            : ($this->requestOverride)($url, $apiKey, $from, $to);
        $records = $this->validatePayload($payload, $from, $to);

        $knownCodes = array_fill_keys(
            $this->connection->query('SELECT employee_code FROM employees')->fetchAll(PDO::FETCH_COLUMN),
            true
        );
        $unmatchedCodes = [];
        foreach ($records as $record) {
            if (!isset($knownCodes[$record['employee_code']])) {
                $unmatchedCodes[$record['employee_code']] = true;
            }
        }
        $unmatchedCodes = array_keys($unmatchedCodes);

        $ownsTransaction = !$this->connection->inTransaction();
        if ($ownsTransaction) {
            $this->connection->beginTransaction();
        }

        $inserted = 0;
        $updated = 0;
        try {
            $existingStatement = $this->connection->prepare(
                'SELECT source_updated_at FROM payroll_attendance_records WHERE source_record_id = :source_record_id'
            );
            $upsert = $this->upsertStatement();
            foreach ($records as $record) {
                $existingStatement->execute(['source_record_id' => $record['source_record_id']]);
                $existingUpdatedAt = $existingStatement->fetchColumn();
                if (
                    is_string($existingUpdatedAt)
                    && $existingUpdatedAt >= $record['source_updated_at']
                ) {
                    continue;
                }

                $upsert->execute($record);
                if ($existingUpdatedAt === false) {
                    $inserted++;
                } else {
                    $updated++;
                }
            }

            $responseHash = hash(
                'sha256',
                json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            );
            $batch = $this->connection->prepare(
                'INSERT INTO payroll_attendance_sync_batches
                    (date_from, date_to, source_count, inserted_count, updated_count,
                     unmatched_employee_codes, response_hash, synced_by)
                 VALUES
                    (:date_from, :date_to, :source_count, :inserted_count, :updated_count,
                     :unmatched_employee_codes, :response_hash, :synced_by)'
            );
            $batch->execute([
                'date_from' => $from,
                'date_to' => $to,
                'source_count' => count($records),
                'inserted_count' => $inserted,
                'updated_count' => $updated,
                'unmatched_employee_codes' => json_encode($unmatchedCodes, JSON_THROW_ON_ERROR),
                'response_hash' => $responseHash,
                'synced_by' => $actorId,
            ]);

            if ($ownsTransaction) {
                $this->connection->commit();
            }
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }

        return [
            'date_from' => $from,
            'date_to' => $to,
            'source_count' => count($records),
            'inserted' => $inserted,
            'updated' => $updated,
            'unmatched_employee_codes' => $unmatchedCodes,
        ];
    }

    private function fetch(string $url, string $apiKey, string $from, string $to): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The cURL extension is required for attendance synchronization.');
        }

        $separator = str_contains($url, '?') ? '&' : '?';
        $requestUrl = $url . $separator . http_build_query([
            'action' => 'list',
            'from' => $from,
            'to' => $to,
        ]);
        $handle = curl_init($requestUrl);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'X-API-KEY: ' . $apiKey,
            ],
        ]);
        $body = curl_exec($handle);
        $httpCode = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $curlError = curl_error($handle);
        curl_close($handle);

        if (!is_string($body) || $body === '') {
            throw new RuntimeException($curlError !== '' ? 'Attendance API request failed: ' . $curlError : 'Attendance API returned an empty response.');
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            throw new RuntimeException('Attendance API returned HTTP ' . $httpCode . '.');
        }

        try {
            $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Attendance API returned invalid JSON.', 0, $exception);
        }
        if (!is_array($payload)) {
            throw new RuntimeException('Attendance API returned an invalid response.');
        }

        return $payload;
    }

    private function validatePayload(mixed $payload, string $from, string $to): array
    {
        if (
            !is_array($payload)
            || ($payload['success'] ?? false) !== true
            || ($payload['source'] ?? null) !== 'local'
            || ($payload['from'] ?? null) !== $from
            || ($payload['to'] ?? null) !== $to
            || !is_array($payload['records'] ?? null)
        ) {
            throw new RuntimeException('Attendance API returned an unsuccessful or unexpected date-range response.');
        }

        $reportedCount = filter_var($payload['count'] ?? null, FILTER_VALIDATE_INT);
        $records = $payload['records'];
        if (
            $reportedCount === false
            || $reportedCount !== count($records)
            || $reportedCount > 20000
            || !array_is_list($records)
        ) {
            throw new RuntimeException('Attendance API returned an inconsistent or oversized record list.');
        }

        $validated = [];
        $seenIds = [];
        foreach ($records as $record) {
            if (!is_array($record)) {
                throw new RuntimeException('Attendance API returned an invalid attendance record.');
            }
            $sourceId = filter_var($record['id'] ?? null, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1],
            ]);
            $employeeCode = $record['employee_code'] ?? null;
            $date = $record['attendance_date'] ?? null;
            $status = $record['status'] ?? null;
            if (
                $sourceId === false
                || !is_string($employeeCode)
                || trim($employeeCode) === ''
                || strlen(trim($employeeCode)) > 80
                || !is_string($date)
                || $date < $from
                || $date > $to
                || !$this->isDate($date)
                || !is_string($status)
                || trim($status) === ''
                || strlen(trim($status)) > 40
            ) {
                throw new RuntimeException('Attendance API returned a record with invalid identity, date, or status.');
            }
            $sourceId = (string) $sourceId;
            if (isset($seenIds[$sourceId])) {
                throw new RuntimeException('Attendance API returned a duplicate source record ID.');
            }
            $seenIds[$sourceId] = true;

            $updatedAt = $this->dateTime($record['updated_at'] ?? null, 'updated_at');
            $createdAt = $this->dateTime($record['created_at'] ?? null, 'created_at', true);
            $timeIn = $this->dateTime($record['time_in'] ?? null, 'time_in', true);
            $timeOut = $this->dateTime($record['time_out'] ?? null, 'time_out', true);
            $hoursWorked = $this->decimalHours($record['hours_worked'] ?? null, 'hours_worked');
            $overtimeHours = $this->decimalHours($record['overtime_hours'] ?? 0, 'overtime_hours');
            $lateMinutes = filter_var($record['late_minutes'] ?? 0, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 0],
            ]);
            if ($lateMinutes === false) {
                throw new RuntimeException('Attendance API returned invalid late minutes.');
            }

            $normalized = [
                'source_record_id' => $sourceId,
                'employee_code' => trim($employeeCode),
                'attendance_date' => $date,
                'time_in' => $timeIn,
                'time_out' => $timeOut,
                'hours_worked' => $hoursWorked,
                'overtime_hours' => $overtimeHours,
                'late_minutes' => $lateMinutes,
                'status' => trim($status),
                'source_created_at' => $createdAt,
                'source_updated_at' => $updatedAt,
            ];
            $validated[] = [
                ...$normalized,
                'source_payload' => json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ];
        }

        return $validated;
    }

    private function upsertStatement(): PDOStatement
    {
        $columns = 'source_record_id, employee_code, attendance_date, time_in, time_out,
                    hours_worked, overtime_hours, late_minutes, status, source_created_at,
                    source_updated_at, source_payload';
        $values = ':source_record_id, :employee_code, :attendance_date, :time_in, :time_out,
                   :hours_worked, :overtime_hours, :late_minutes, :status, :source_created_at,
                   :source_updated_at, :source_payload';
        if ($this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            return $this->connection->prepare(
                'INSERT INTO payroll_attendance_records (' . $columns . ')
                 VALUES (' . $values . ')
                 ON DUPLICATE KEY UPDATE
                    employee_code = VALUES(employee_code),
                    attendance_date = VALUES(attendance_date),
                    time_in = VALUES(time_in),
                    time_out = VALUES(time_out),
                    hours_worked = VALUES(hours_worked),
                    overtime_hours = VALUES(overtime_hours),
                    late_minutes = VALUES(late_minutes),
                    status = VALUES(status),
                    source_created_at = VALUES(source_created_at),
                    source_updated_at = VALUES(source_updated_at),
                    source_payload = VALUES(source_payload)'
            );
        }

        return $this->connection->prepare(
            'INSERT INTO payroll_attendance_records (' . $columns . ')
             VALUES (' . $values . ')
             ON CONFLICT (source_record_id) DO UPDATE SET
                employee_code = EXCLUDED.employee_code,
                attendance_date = EXCLUDED.attendance_date,
                time_in = EXCLUDED.time_in,
                time_out = EXCLUDED.time_out,
                hours_worked = EXCLUDED.hours_worked,
                overtime_hours = EXCLUDED.overtime_hours,
                late_minutes = EXCLUDED.late_minutes,
                status = EXCLUDED.status,
                source_created_at = EXCLUDED.source_created_at,
                source_updated_at = EXCLUDED.source_updated_at,
                source_payload = EXCLUDED.source_payload,
                last_synced_at = CURRENT_TIMESTAMP'
        );
    }

    private function validateDateRange(string $from, string $to): void
    {
        if (!$this->isDate($from) || !$this->isDate($to) || $from > $to) {
            throw new InvalidArgumentException('Enter a valid attendance date range.');
        }
        if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 93) {
            throw new InvalidArgumentException('Attendance synchronization is limited to 94 days per request.');
        }
    }

    private function validateEndpoint(string $url): void
    {
        $parts = parse_url($url);
        if (
            !is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || !isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            throw new InvalidArgumentException('Attendance API URL must be an HTTPS endpoint without embedded credentials.');
        }
    }

    private function isDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = DateTimeImmutable::getLastErrors();
        return $date !== false
            && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
            && $date->format('Y-m-d') === $value;
    }

    private function dateTime(mixed $value, string $field, bool $nullable = false): ?string
    {
        if ($value === null || $value === '') {
            if ($nullable) {
                return null;
            }
            throw new RuntimeException('Attendance API record is missing ' . $field . '.');
        }
        if (!is_string($value)) {
            throw new RuntimeException('Attendance API returned invalid ' . $field . '.');
        }
        $dateTime = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $dateTime === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $dateTime->format('Y-m-d H:i:s') !== $value
        ) {
            throw new RuntimeException('Attendance API returned invalid ' . $field . '.');
        }
        return $value;
    }

    private function decimalHours(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            if ($field === 'hours_worked') {
                return null;
            }
            throw new RuntimeException('Attendance API returned invalid ' . $field . '.');
        }
        if (!is_int($value) && !is_float($value) && !is_string($value)) {
            throw new RuntimeException('Attendance API returned invalid ' . $field . '.');
        }
        if (!is_numeric($value) || !is_finite((float) $value) || (float) $value < 0 || (float) $value > 48) {
            throw new RuntimeException('Attendance API returned out-of-range ' . $field . '.');
        }
        return number_format((float) $value, 2, '.', '');
    }
}
