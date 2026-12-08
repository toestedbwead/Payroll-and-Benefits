<?php

require_once __DIR__ . '/../../config/database.php';

final class ExternalEmployeeSyncService
{
    private PDO $connection;

    public function __construct(?PDO $connection = null)
    {
        $this->connection = $connection ?? getDatabaseConnection();
    }

    public function sync(): array
    {
        $baseUrl = getenv('CORE_HR_API_URL') ?: 'https://recruitment-onboarding-hr1-freight.hostforgeplatforms.com/api/api-core-hr-employees.php';
        $apiKey = getenv('CORE_HR_API_KEY');
        if (!is_string($apiKey) || trim($apiKey) === '') {
            throw new RuntimeException('CORE_HR_API_KEY is not configured.');
        }

        $employees = [];
        $offset = 0;
        $limit = 500;

        do {
            $separator = str_contains($baseUrl, '?') ? '&' : '?';
            $url = $baseUrl . $separator . http_build_query([
                'mode' => 'employees',
                'limit' => $limit,
                'offset' => $offset,
            ]);
            $payload = $this->getJson($url, $apiKey);
            if (($payload['success'] ?? false) !== true) {
                throw new RuntimeException((string) ($payload['error'] ?? 'The Core HR API returned an unsuccessful response.'));
            }

            $page = $payload['employees'] ?? null;
            $summary = $payload['summary'] ?? null;
            $reportedCount = is_array($summary)
                ? filter_var($summary['returned'] ?? null, FILTER_VALIDATE_INT)
                : false;
            if (!is_array($page) || $reportedCount === false || $reportedCount !== count($page)) {
                throw new RuntimeException('The Core HR API returned an invalid employee page.');
            }
            foreach ($page as $employee) {
                if (!is_array($employee) || !is_string($employee['employee_code'] ?? null)
                    || trim($employee['employee_code']) === '') {
                    throw new RuntimeException('The Core HR API returned an employee without a valid employee code.');
                }
                $employees[] = $employee;
            }

            $returned = count($page);
            $offset += $returned;
            if ($returned < $limit) {
                break;
            }
        } while ($returned > 0);

        if ($employees === []) {
            throw new RuntimeException('The Core HR API returned no employees; local employee records were not changed.');
        }

        $upserted = 0;
        $inactive = 0;
        $activeCodes = [];
        $ownsTransaction = !$this->connection->inTransaction();
        if ($ownsTransaction) {
            $this->connection->beginTransaction();
        }

        try {
            foreach ($employees as $employee) {
                $employeeCode = trim((string) ($employee['employee_code'] ?? ''));
                $activeCodes[] = $employeeCode;

                $employeeStatus = strtolower(trim((string) ($employee['employee_status'] ?? '')));
                $isActive = !in_array($employeeStatus, ['terminated', 'resigned'], true);
                $employmentStatus = $isActive ? 'Active' : 'Inactive';

                $department = trim((string) ($employee['department'] ?? ''));
                if ($department === '') {
                    $department = 'Unassigned';
                }

                $departmentId = $this->findOrCreateDepartment($department);
                $employmentStatusExternal = strtolower(trim((string) ($employee['employment_status'] ?? '')));
                $employmentType = $employmentStatusExternal === 'contractual' ? 'Contractual' : 'Full-time';
                $regularizationStatus = $employmentStatusExternal === 'regular'
                    ? 'Regularized'
                    : ($employmentStatusExternal === 'probationary' ? 'Probationary' : null);

                $firstName = trim((string) ($employee['first_name'] ?? ''));
                $lastName = trim((string) ($employee['last_name'] ?? ''));
                if ($firstName === '' && $lastName === '') {
                    $fullName = trim((string) ($employee['full_name'] ?? ''));
                    $nameParts = preg_split('/\s+/', $fullName, 2) ?: [];
                    $firstName = $nameParts[0] ?? '';
                    $lastName = $nameParts[1] ?? '';
                }

                $externalInternalId = filter_var($employee['internal_id'] ?? null, FILTER_VALIDATE_INT);
                $hireDate = $this->validDate($employee['hire_date'] ?? null);
                $externalUpdatedAt = $this->validDateTime($employee['updated_at'] ?? null);
                $email = trim((string) ($employee['email'] ?? ''));
                $phone = trim((string) ($employee['phone'] ?? ''));
                $position = trim((string) ($employee['position'] ?? ''));

                $existing = $this->connection->prepare('SELECT id FROM employees WHERE employee_code = :employee_code LIMIT 1');
                $existing->execute(['employee_code' => $employeeCode]);
                $existingId = $existing->fetchColumn();

                if ($existingId !== false) {
                    $statement = $this->connection->prepare(
                        'UPDATE employees SET
                            external_internal_id = :external_internal_id,
                            first_name = :first_name,
                            last_name = :last_name,
                            department = :department,
                            department_id = :department_id,
                            employment_type = :employment_type,
                            employment_status = :employment_status,
                            regularization_status = :regularization_status,
                            date_hired = :date_hired,
                            external_email = :external_email,
                            external_phone = :external_phone,
                            external_position = :external_position,
                            external_updated_at = :external_updated_at,
                            external_synced_at = UTC_TIMESTAMP()
                         WHERE id = :id'
                    );
                    $statement->execute([
                        'external_internal_id' => $externalInternalId === false ? null : (int) $externalInternalId,
                        'first_name' => $firstName,
                        'last_name' => $lastName,
                        'department' => $department,
                        'department_id' => $departmentId,
                        'employment_type' => $employmentType,
                        'employment_status' => $employmentStatus,
                        'regularization_status' => $regularizationStatus,
                        'date_hired' => $hireDate,
                        'external_email' => $email !== '' ? $email : null,
                        'external_phone' => $phone !== '' ? $phone : null,
                        'external_position' => $position !== '' ? $position : null,
                        'external_updated_at' => $externalUpdatedAt,
                        'id' => (int) $existingId,
                    ]);
                } else {
                    $statement = $this->connection->prepare(
                        'INSERT INTO employees (
                            employee_code, external_internal_id, first_name, last_name, department, department_id,
                            employment_type, job_tier, employment_status, regularization_status, date_hired,
                            external_email, external_phone, external_position, external_updated_at, external_synced_at
                         ) VALUES (
                            :employee_code, :external_internal_id, :first_name, :last_name, :department, :department_id,
                            :employment_type, :job_tier, :employment_status, :regularization_status, :date_hired,
                            :external_email, :external_phone, :external_position, :external_updated_at, UTC_TIMESTAMP()
                         )'
                    );
                    $statement->execute([
                        'employee_code' => $employeeCode,
                        'external_internal_id' => $externalInternalId === false ? null : (int) $externalInternalId,
                        'first_name' => $firstName,
                        'last_name' => $lastName,
                        'department' => $department,
                        'department_id' => $departmentId,
                        'employment_type' => $employmentType,
                        'job_tier' => 'Entry-Level',
                        'employment_status' => $employmentStatus,
                        'regularization_status' => $regularizationStatus,
                        'date_hired' => $hireDate,
                        'external_email' => $email !== '' ? $email : null,
                        'external_phone' => $phone !== '' ? $phone : null,
                        'external_position' => $position !== '' ? $position : null,
                        'external_updated_at' => $externalUpdatedAt,
                    ]);
                }

                $upserted++;
            }

            $placeholders = implode(',', array_fill(0, count($activeCodes), '?'));
            $inactiveStatement = $this->connection->prepare(
                "UPDATE employees SET employment_status = 'Inactive'
                 WHERE employment_status = 'Active'
                   AND employee_code NOT IN ($placeholders)"
            );
            $inactiveStatement->execute($activeCodes);
            $inactive = $inactiveStatement->rowCount();

            $this->connection->exec(
                "UPDATE users u
                 INNER JOIN employees e ON e.id = u.employee_id
                 SET u.is_active = 0
                 WHERE u.role = 'manager' AND e.employment_status = 'Inactive'"
            );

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
            'upserted' => $upserted,
            'inactive' => $inactive,
            'returned' => count($employees),
        ];
    }

    private function getJson(string $url, string $apiKey): array
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTPHEADER => [
                    'Accept: application/json',
                    'X-API-KEY: ' . $apiKey,
                ],
            ]);
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);
            if (!is_string($body) || $body === '') {
                throw new RuntimeException($curlError !== '' ? 'Core HR API request failed: ' . $curlError : 'Core HR API returned an empty response.');
            }
            if ($status < 200 || $status >= 300) {
                throw new RuntimeException('Core HR API returned HTTP ' . $status . '.');
            }
        } else {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => "Accept: application/json\r\nX-API-KEY: " . $apiKey . "\r\n",
                    'timeout' => 30,
                ],
            ]);
            $body = @file_get_contents($url, false, $context);
            if (!is_string($body)) {
                throw new RuntimeException('Core HR API request failed.');
            }
        }

        try {
            $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Core HR API returned invalid JSON.', 0, $exception);
        }

        return is_array($payload) ? $payload : [];
    }

    private function findOrCreateDepartment(string $departmentName): ?int
    {
        $statement = $this->connection->prepare(
            'INSERT IGNORE INTO departments (department_name, status) VALUES (:department_name, :status)'
        );
        $statement->execute(['department_name' => $departmentName, 'status' => 'Active']);

        $find = $this->connection->prepare(
            'SELECT id FROM departments WHERE department_name = :department_name LIMIT 1'
        );
        $find->execute(['department_name' => $departmentName]);
        $id = $find->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    private function validDate(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', trim($value));
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }
        return $date->format('Y-m-d');
    }

    private function validDateTime(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $timestamp = strtotime(trim($value));
        return $timestamp === false ? null : date('Y-m-d H:i:s', $timestamp);
    }
}
