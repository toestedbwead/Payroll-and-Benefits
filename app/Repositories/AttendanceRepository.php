<?php

final class AttendanceRepository
{
    public function __construct(private PDO $connection)
    {
    }

    public function listRecords(array $filters, int $limit, int $offset): array
    {
        [$where, $parameters] = $this->buildFilters($filters);
        $collation = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? ' COLLATE utf8mb4_general_ci'
            : '';
        $statement = $this->connection->prepare(
            'SELECT a.employee_code, a.attendance_date, a.time_in, a.time_out,
                    a.hours_worked, a.overtime_hours, a.late_minutes, a.status,
                    e.first_name, e.last_name
             FROM payroll_attendance_records a
             LEFT JOIN employees e ON e.employee_code = a.employee_code' . $collation . '
             WHERE ' . $where . '
             ORDER BY a.attendance_date DESC, a.source_updated_at DESC, a.id DESC
             LIMIT :limit OFFSET :offset'
        );
        foreach ($parameters as $name => $value) {
            $statement->bindValue($name, $value, PDO::PARAM_STR);
        }
        $statement->bindValue(':limit', max(1, min($limit, 200)), PDO::PARAM_INT);
        $statement->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    public function countRecords(array $filters): int
    {
        [$where, $parameters] = $this->buildFilters($filters);
        $statement = $this->connection->prepare(
            'SELECT COUNT(*)
             FROM payroll_attendance_records a
             WHERE ' . $where
        );
        foreach ($parameters as $name => $value) {
            $statement->bindValue($name, $value, PDO::PARAM_STR);
        }
        $statement->execute();

        return (int) $statement->fetchColumn();
    }

    public function latestSyncBatch(): ?array
    {
        $batch = $this->connection->query(
            'SELECT id, date_from, date_to, source_count, inserted_count, updated_count,
                    unmatched_employee_codes, synced_at
             FROM payroll_attendance_sync_batches
             ORDER BY id DESC
             LIMIT 1'
        )->fetch();
        if (!is_array($batch)) {
            return null;
        }

        $unmatchedCodes = json_decode((string) $batch['unmatched_employee_codes'], true);
        $batch['unmatched_employee_codes'] = is_array($unmatchedCodes) ? $unmatchedCodes : [];

        return $batch;
    }

    private function buildFilters(array $filters): array
    {
        $conditions = [];
        $parameters = [];
        if (is_string($filters['from'] ?? null) && $filters['from'] !== '') {
            $conditions[] = 'a.attendance_date >= :date_from';
            $parameters[':date_from'] = $filters['from'];
        }
        if (is_string($filters['to'] ?? null) && $filters['to'] !== '') {
            $conditions[] = 'a.attendance_date <= :date_to';
            $parameters[':date_to'] = $filters['to'];
        }
        if (is_string($filters['employee_code'] ?? null) && $filters['employee_code'] !== '') {
            $conditions[] = 'a.employee_code = :employee_code';
            $parameters[':employee_code'] = $filters['employee_code'];
        }

        return [$conditions === [] ? '1 = 1' : implode(' AND ', $conditions), $parameters];
    }
}
