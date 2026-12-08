<?php

require_once __DIR__ . '/../../config/database.php';

final class ExternalPayrollSourceSyncService
{
    private PDO $connection;
    private ?Closure $requestOverride;

    public function __construct(?PDO $connection = null, ?callable $requestOverride = null)
    {
        $this->connection = $connection ?? getDatabaseConnection();
        $this->requestOverride = $requestOverride === null ? null : Closure::fromCallable($requestOverride);
    }

    public function sync(string $source, string $from, string $to, ?int $actorId): array
    {
        $this->validateDateRange($from, $to);
        if ($actorId !== null && $actorId < 1) {
            throw new InvalidArgumentException('A valid payroll user is required for source synchronization.');
        }

        $configuration = $this->sourceConfiguration($source);
        $this->validateEndpoint($configuration['url']);
        $pages = $this->fetchPages($source, $configuration, $from, $to);
        $records = $this->validateRecords($source, $pages, $from, $to);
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

        $ownsTransaction = !$this->connection->inTransaction();
        if ($ownsTransaction) {
            $this->connection->beginTransaction();
        }

        $inserted = 0;
        $updated = 0;
        try {
            foreach ($records as $record) {
                $table = $this->tableFor($source);
                $sourceIdColumn = $this->sourceIdColumnFor($source);
                $existing = $this->connection->prepare(
                    'SELECT MAX(source_updated_at) FROM ' . $table . ' WHERE ' . $sourceIdColumn . ' = :source_id'
                );
                $existing->execute(['source_id' => $record['source_id']]);
                $latestVersion = $existing->fetchColumn();
                if (is_string($latestVersion) && $latestVersion > $record['source_updated_at']) {
                    continue;
                }

                $versionExists = $this->connection->prepare(
                    'SELECT 1 FROM ' . $table . '
                     WHERE ' . $sourceIdColumn . ' = :source_id AND source_version = :source_version'
                );
                $versionExists->execute([
                    'source_id' => $record['source_id'],
                    'source_version' => $record['source_version'],
                ]);
                if ($versionExists->fetchColumn() !== false) {
                    continue;
                }

                $this->insertRecord($source, $record);
                if ($latestVersion === false || $latestVersion === null) {
                    $inserted++;
                } else {
                    $updated++;
                }
            }

            $responseHash = hash_init('sha256');
            foreach ($pages as $payload) {
                hash_update($responseHash, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            }
            $batch = $this->connection->prepare(
                'INSERT INTO payroll_source_sync_batches
                    (source_type, date_from, date_to, source_count, inserted_count, updated_count,
                     unmatched_employee_codes, response_hash, synced_by)
                 VALUES
                    (:source_type, :date_from, :date_to, :source_count, :inserted_count, :updated_count,
                     :unmatched_employee_codes, :response_hash, :synced_by)'
            );
            $batch->execute([
                'source_type' => $source,
                'date_from' => $from,
                'date_to' => $to,
                'source_count' => count($records),
                'inserted_count' => $inserted,
                'updated_count' => $updated,
                'unmatched_employee_codes' => json_encode(array_keys($unmatchedCodes), JSON_THROW_ON_ERROR),
                'response_hash' => hash_final($responseHash),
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
            'source_type' => $source,
            'date_from' => $from,
            'date_to' => $to,
            'source_count' => count($records),
            'inserted' => $inserted,
            'updated' => $updated,
            'unmatched_employee_codes' => array_keys($unmatchedCodes),
            'claims_missing_amount' => $source === 'claims'
                ? count(array_filter($records, static fn (array $record): bool => $record['amount'] === null))
                : 0,
        ];
    }

    private function sourceConfiguration(string $source): array
    {
        if ($source === 'leave') {
            return [
                'url' => getenv('PAYROLL_LEAVE_API_URL')
                    ?: 'https://recruitment-onboarding-hr1-freight.hostforgeplatforms.com/api/api-payroll-leave.php',
                'headers' => $this->apiKeyHeaders(),
                'rows_key' => 'leave',
            ];
        }
        if ($source === 'overtime') {
            return [
                'url' => getenv('PAYROLL_OVERTIME_API_URL')
                    ?: 'https://recruitment-onboarding-hr1-freight.hostforgeplatforms.com/api/api-payroll-overtime.php',
                'headers' => $this->apiKeyHeaders(),
                'rows_key' => 'overtime',
            ];
        }
        if ($source === 'claims') {
            $token = getenv('PAYROLL_CLAIMS_API_TOKEN');
            if (!is_string($token) || trim($token) === '') {
                throw new RuntimeException('PAYROLL_CLAIMS_API_TOKEN is not configured.');
            }
            return [
                'url' => getenv('PAYROLL_CLAIMS_API_URL')
                    ?: 'https://recruitment-onboarding-hr1-freight.hostforgeplatforms.com/api/api-core-hr-claims.php',
                'headers' => [
                    'Accept: application/json',
                    'X-API-KEY: ' . trim($token),
                ],
                'rows_key' => 'data',
            ];
        }

        throw new InvalidArgumentException('Choose a supported payroll source.');
    }

    private function apiKeyHeaders(): array
    {
        $apiKey = getenv('CORE_HR_API_KEY');
        if (!is_string($apiKey) || trim($apiKey) === '') {
            throw new RuntimeException('CORE_HR_API_KEY is not configured.');
        }

        return ['Accept: application/json', 'X-API-KEY: ' . trim($apiKey)];
    }

    private function fetchPages(string $source, array $configuration, string $from, string $to): array
    {
        $pages = [];
        $allRecords = 0;
        $limit = 500;
        for ($offset = 0; ; $offset += $limit) {
            $query = ['limit' => $limit, 'offset' => $offset];
            if ($source === 'overtime') {
                $query['from'] = $from;
                $query['to'] = $to;
            } elseif ($source === 'claims') {
                $query['mode'] = 'claims';
            }

            $payload = $this->requestOverride === null
                ? $this->fetch($configuration['url'], $configuration['headers'], $query)
                : ($this->requestOverride)($configuration['url'], $configuration['headers'], $query);
            if (!is_array($payload) || ($payload['success'] ?? false) !== true) {
                throw new RuntimeException('The ' . $source . ' API returned an unsuccessful response.');
            }

            $expectedMode = $source === 'claims' ? 'claims' : $source;
            $rows = $payload[$configuration['rows_key']] ?? null;
            $summary = $payload['summary'] ?? null;
            $reportedCount = is_array($summary)
                ? filter_var($summary['returned'] ?? null, FILTER_VALIDATE_INT)
                : false;
            $reportedOffset = is_array($summary)
                ? filter_var($summary['offset'] ?? null, FILTER_VALIDATE_INT)
                : false;
            if (
                ($payload['mode'] ?? null) !== $expectedMode
                || !is_array($rows)
                || !array_is_list($rows)
                || $reportedCount === false
                || $reportedCount !== count($rows)
                || $reportedOffset === false
                || $reportedOffset !== $offset
            ) {
                throw new RuntimeException('The ' . $source . ' API returned an invalid page.');
            }

            $pages[] = $payload;
            $allRecords += count($rows);
            if ($allRecords > 50000) {
                throw new RuntimeException('The ' . $source . ' API returned too many records for one synchronization.');
            }
            if (count($rows) < $limit) {
                break;
            }
        }

        return $pages;
    }

    private function fetch(string $url, array $headers, array $query): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The cURL extension is required for payroll source synchronization.');
        }

        $separator = str_contains($url, '?') ? '&' : '?';
        $handle = curl_init($url . $separator . http_build_query($query));
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $body = curl_exec($handle);
        $httpCode = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $curlError = curl_error($handle);
        curl_close($handle);

        if (!is_string($body) || $body === '') {
            throw new RuntimeException($curlError !== '' ? 'Payroll source API request failed: ' . $curlError : 'Payroll source API returned an empty response.');
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            throw new RuntimeException('Payroll source API returned HTTP ' . $httpCode . '.');
        }
        try {
            $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Payroll source API returned invalid JSON.', 0, $exception);
        }
        if (!is_array($payload)) {
            throw new RuntimeException('Payroll source API returned an invalid response.');
        }

        return $payload;
    }

    private function validateRecords(string $source, array $pages, string $from, string $to): array
    {
        $rowsKey = ['leave' => 'leave', 'overtime' => 'overtime', 'claims' => 'data'][$source];
        $validated = [];
        $seenIds = [];
        foreach ($pages as $page) {
            foreach ($page[$rowsKey] as $row) {
                if (!is_array($row)) {
                    throw new RuntimeException('The ' . $source . ' API returned an invalid record.');
                }
                $id = filter_var($row['id'] ?? null, FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 1],
                ]);
                $employeeCode = $row['employee_code'] ?? null;
                $updatedAt = $this->dateTime($row['updated_at'] ?? null, 'updated_at');
                if (
                    $id === false
                    || !is_string($employeeCode)
                    || trim($employeeCode) === ''
                    || strlen(trim($employeeCode)) > 80
                ) {
                    throw new RuntimeException('The ' . $source . ' API returned a record with invalid identity.');
                }
                $id = (string) $id;
                if (isset($seenIds[$id])) {
                    throw new RuntimeException('The ' . $source . ' API returned a duplicate record ID.');
                }
                $seenIds[$id] = true;

                if ($source === 'leave') {
                    $record = $this->validateLeave($row, $id, trim($employeeCode), $updatedAt);
                } elseif ($source === 'overtime') {
                    $record = $this->validateOvertime($row, $id, trim($employeeCode), $updatedAt, $from, $to);
                } else {
                    $record = $this->validateClaim($row, $id, trim($employeeCode), $updatedAt);
                }
                if ($source === 'leave' && ($record['start_date'] > $to || $record['end_date'] < $from)) {
                    continue;
                }
                if (
                    $source === 'claims'
                    && ($record['claim_date'] === null || $record['claim_date'] < $from || $record['claim_date'] > $to)
                ) {
                    continue;
                }
                $validated[] = $record;
            }
        }

        return $validated;
    }

    private function validateLeave(array $row, string $id, string $employeeCode, string $updatedAt): array
    {
        $type = $this->requiredText($row['leave_type'] ?? null, 'leave_type', 80);
        $status = $this->requiredText($row['status'] ?? null, 'status', 30);
        $start = $this->date($row['start_date'] ?? null, 'start_date');
        $end = $this->date($row['end_date'] ?? null, 'end_date');
        $days = $this->decimal($row['total_days'] ?? null, 'total_days', 0, 366);
        if ($start > $end || $days <= 0) {
            throw new RuntimeException('The leave API returned an invalid date span or day quantity.');
        }
        $version = $this->sourceVersion($updatedAt);

        return [
            'source_id' => $id,
            'source_version' => $version,
            'employee_code' => $employeeCode,
            'leave_status' => $status,
            'leave_type' => $type,
            'start_date' => $start,
            'end_date' => $end,
            'quantities_json' => json_encode(['total_days' => $days], JSON_THROW_ON_ERROR),
            'source_updated_at' => $updatedAt,
        ];
    }

    private function validateOvertime(
        array $row,
        string $id,
        string $employeeCode,
        string $updatedAt,
        string $from,
        string $to
    ): array {
        $date = $this->date($row['date'] ?? null, 'date');
        if ($date < $from || $date > $to) {
            throw new RuntimeException('The overtime API returned a record outside the requested period.');
        }
        $status = $this->requiredText($row['status'] ?? null, 'status', 30);
        $hours = $this->decimal($row['total_hours'] ?? null, 'total_hours', 0, 24);

        return [
            'source_id' => $id,
            'source_version' => $this->sourceVersion($updatedAt),
            'employee_code' => $employeeCode,
            'overtime_date' => $date,
            'start_time' => $this->time($row['start_time'] ?? null, 'start_time'),
            'end_time' => $this->time($row['end_time'] ?? null, 'end_time'),
            'total_hours' => $hours,
            'overtime_status' => $status,
            'source_updated_at' => $updatedAt,
        ];
    }

    private function validateClaim(array $row, string $id, string $employeeCode, string $updatedAt): array
    {
        $requestType = $this->requiredText($row['request_type'] ?? null, 'request_type', 40);
        $status = $this->requiredText($row['status'] ?? null, 'status', 30);
        $claimDate = ($row['claim_date'] ?? null) === null || $row['claim_date'] === ''
            ? null
            : $this->date($row['claim_date'], 'claim_date');
        $amountPath = getenv('PAYROLL_CLAIMS_AMOUNT_PATH');
        $amountPath = is_string($amountPath) && trim($amountPath) !== '' ? trim($amountPath) : null;
        $amount = $amountPath === null ? null : $this->claimAmount($row['request_data'] ?? null, $amountPath);
        $sourceCreatedAt = ($row['created_at'] ?? null) === null || $row['created_at'] === ''
            ? null
            : $this->dateTime($row['created_at'], 'created_at');
        $proofCount = filter_var($row['proof_count'] ?? 0, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0, 'max_range' => 10000],
        ]);
        if ($proofCount === false) {
            throw new RuntimeException('The claims API returned an invalid proof count.');
        }
        $hasProof = filter_var($row['has_proof'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($hasProof === null) {
            throw new RuntimeException('The claims API returned an invalid proof indicator.');
        }

        return [
            'source_id' => $id,
            'source_version' => $this->sourceVersion($updatedAt),
            'source_request_number' => $this->optionalText($row['request_number'] ?? null, 120),
            'employee_code' => $employeeCode,
            'request_type' => $requestType,
            'claim_category' => $this->optionalText($row['claim_category'] ?? null, 80),
            'claim_status' => $status,
            'claim_date' => $claimDate,
            'amount' => $amount,
            'amount_path' => $amountPath,
            'has_proof' => $hasProof ? 1 : 0,
            'proof_count' => $proofCount,
            'source_created_at' => $sourceCreatedAt,
            'source_updated_at' => $updatedAt,
        ];
    }

    private function claimAmount(mixed $requestData, string $path): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_.]+$/', $path)) {
            throw new RuntimeException('PAYROLL_CLAIMS_AMOUNT_PATH must be a dotted field path.');
        }
        $value = $requestData;
        foreach (explode('.', $path) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return null;
            }
            $value = $value[$part];
        }
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return null;
        }

        return $this->decimal($value, 'claim amount', 0, 100000000);
    }

    private function insertRecord(string $source, array $record): void
    {
        if ($source === 'leave') {
            $statement = $this->connection->prepare(
                'INSERT INTO payroll_leave_imports
                    (source_leave_id, source_version, employee_code, leave_status, leave_type,
                     start_date, end_date, quantities_json, source_updated_at)
                 VALUES
                    (:source_id, :source_version, :employee_code, :leave_status, :leave_type,
                     :start_date, :end_date, :quantities_json, :source_updated_at)'
            );
        } elseif ($source === 'overtime') {
            $statement = $this->connection->prepare(
                'INSERT INTO payroll_overtime_imports
                    (source_overtime_id, source_version, employee_code, overtime_date,
                     start_time, end_time, total_hours, overtime_status, source_updated_at)
                 VALUES
                    (:source_id, :source_version, :employee_code, :overtime_date,
                     :start_time, :end_time, :total_hours, :overtime_status, :source_updated_at)'
            );
        } else {
            $statement = $this->connection->prepare(
                'INSERT INTO payroll_claim_imports
                    (source_claim_id, source_version, source_request_number, employee_code, request_type,
                     claim_category, claim_status, claim_date, amount, amount_path, has_proof, proof_count,
                     source_created_at, source_updated_at)
                 VALUES
                    (:source_id, :source_version, :source_request_number, :employee_code, :request_type,
                     :claim_category, :claim_status, :claim_date, :amount, :amount_path, :has_proof, :proof_count,
                     :source_created_at, :source_updated_at)'
            );
        }

        $statement->execute($record);
    }

    private function tableFor(string $source): string
    {
        return [
            'leave' => 'payroll_leave_imports',
            'overtime' => 'payroll_overtime_imports',
            'claims' => 'payroll_claim_imports',
        ][$source];
    }

    private function sourceIdColumnFor(string $source): string
    {
        return [
            'leave' => 'source_leave_id',
            'overtime' => 'source_overtime_id',
            'claims' => 'source_claim_id',
        ][$source];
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
            throw new InvalidArgumentException('Payroll source API URL must be HTTPS without embedded credentials.');
        }
    }

    private function validateDateRange(string $from, string $to): void
    {
        $this->date($from, 'from');
        $this->date($to, 'to');
        if ($from > $to) {
            throw new InvalidArgumentException('Choose a valid payroll source date range.');
        }
        if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 93) {
            throw new InvalidArgumentException('Payroll source synchronization is limited to 94 days per request.');
        }
    }

    private function date(mixed $value, string $field): string
    {
        if (!is_string($value)) {
            throw new RuntimeException('The payroll source API returned an invalid ' . $field . '.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $date === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d') !== $value
        ) {
            throw new RuntimeException('The payroll source API returned an invalid ' . $field . '.');
        }
        return $value;
    }

    private function dateTime(mixed $value, string $field): string
    {
        if (!is_string($value)) {
            throw new RuntimeException('The payroll source API returned an invalid ' . $field . '.');
        }
        $timestamp = strtotime($value);
        if ($timestamp === false) {
            throw new RuntimeException('The payroll source API returned an invalid ' . $field . '.');
        }
        return gmdate('Y-m-d H:i:s', $timestamp);
    }

    private function time(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $value)) {
            throw new RuntimeException('The overtime API returned an invalid ' . $field . '.');
        }
        return strlen($value) === 5 ? $value . ':00' : $value;
    }

    private function requiredText(mixed $value, string $field, int $maxLength): string
    {
        if (!is_string($value) || trim($value) === '' || strlen(trim($value)) > $maxLength) {
            throw new RuntimeException('The payroll source API returned an invalid ' . $field . '.');
        }
        return trim($value);
    }

    private function optionalText(mixed $value, int $maxLength): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || strlen(trim($value)) > $maxLength) {
            throw new RuntimeException('The claims API returned an invalid text field.');
        }
        return trim($value) === '' ? null : trim($value);
    }

    private function decimal(mixed $value, string $field, float $minimum, float $maximum): string
    {
        if (
            (!is_string($value) && !is_int($value) && !is_float($value))
            || !is_numeric($value)
            || !is_finite((float) $value)
            || (float) $value < $minimum
            || (float) $value > $maximum
        ) {
            throw new RuntimeException('The payroll source API returned an out-of-range ' . $field . '.');
        }
        return number_format((float) $value, 2, '.', '');
    }

    private function sourceVersion(string $updatedAt): string
    {
        return $updatedAt;
    }
}
