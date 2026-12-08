<?php

final class ExternalPayrollSourceRepository
{
    public function __construct(private PDO $connection)
    {
    }

    public function employeeActivity(string $employeeCode): array
    {
        $attendance = $this->employeeRows(
            'payroll_attendance_records',
            $employeeCode,
            'SELECT a.attendance_date, a.time_in, a.time_out, a.hours_worked,
                    a.overtime_hours, a.late_minutes, a.status
             FROM payroll_attendance_records a
             WHERE ' . $this->employeeCodeFilter('a') . '
             ORDER BY a.attendance_date DESC, a.source_updated_at DESC, a.id DESC'
        );
        $leave = $this->employeeRows(
            'payroll_leave_imports',
            $employeeCode,
            'SELECT i.source_leave_id, i.leave_type, i.leave_status, i.start_date, i.end_date,
                    i.quantities_json, i.source_updated_at
             FROM payroll_leave_imports i
             WHERE ' . $this->employeeCodeFilter('i') . '
               AND ' . $this->latestVersionCondition('payroll_leave_imports', 'i', 'source_leave_id') . '
             ORDER BY i.start_date DESC, i.source_updated_at DESC'
        );
        foreach ($leave['records'] as &$record) {
            $quantities = json_decode((string) $record['quantities_json'], true);
            $record['total_days'] = is_array($quantities) ? ($quantities['total_days'] ?? null) : null;
            unset($record['quantities_json']);
        }
        unset($record);

        $overtime = $this->employeeRows(
            'payroll_overtime_imports',
            $employeeCode,
            'SELECT i.source_overtime_id, i.overtime_date, i.start_time, i.end_time,
                    i.total_hours, i.overtime_status, i.source_updated_at
             FROM payroll_overtime_imports i
             WHERE ' . $this->employeeCodeFilter('i') . '
               AND ' . $this->latestVersionCondition('payroll_overtime_imports', 'i', 'source_overtime_id') . '
             ORDER BY i.overtime_date DESC, i.source_updated_at DESC'
        );

        return [
            'attendance' => $attendance,
            'leave' => $leave,
            'overtime' => $overtime,
        ];
    }

    public function countCurrentClaims(): int
    {
        return (int) $this->connection->query(
            'SELECT COUNT(*)
             FROM payroll_claim_imports i
             WHERE ' . $this->latestVersionCondition('payroll_claim_imports', 'i', 'source_claim_id')
        )->fetchColumn();
    }

    public function listCurrentClaims(int $limit = 50, int $offset = 0): array
    {
        $employeeJoin = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'e.employee_code = i.employee_code COLLATE utf8mb4_general_ci'
            : 'e.employee_code = i.employee_code';
        $statement = $this->connection->prepare(
            'SELECT i.source_claim_id, i.source_request_number, i.employee_code,
                    i.request_type, i.claim_category, i.claim_status, i.claim_date, i.amount,
                    i.has_proof, i.proof_count, i.source_updated_at,
                    e.first_name, e.last_name
             FROM payroll_claim_imports i
             LEFT JOIN employees e ON ' . $employeeJoin . '
             WHERE ' . $this->latestVersionCondition('payroll_claim_imports', 'i', 'source_claim_id') . '
             ORDER BY i.claim_date DESC, i.source_updated_at DESC, i.id DESC
             LIMIT :limit OFFSET :offset'
        );
        $statement->bindValue(':limit', max(1, min($limit, 200)), PDO::PARAM_INT);
        $statement->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll();
    }

    public function claimCategorySummary(): array
    {
        $statement = $this->connection->query(
            "SELECT COALESCE(NULLIF(TRIM(i.claim_category), ''), 'Uncategorized') AS claim_category,
                    COUNT(*) AS record_count,
                    SUM(CASE WHEN LOWER(i.claim_status) = 'approved' THEN 1 ELSE 0 END) AS approved_count,
                    SUM(CASE WHEN i.amount IS NULL THEN 1 ELSE 0 END) AS missing_amount_count,
                    SUM(CASE WHEN i.amount IS NOT NULL THEN i.amount ELSE 0 END) AS known_amount_total
             FROM payroll_claim_imports i
             WHERE " . $this->latestVersionCondition('payroll_claim_imports', 'i', 'source_claim_id') . '
             GROUP BY COALESCE(NULLIF(TRIM(i.claim_category), \'\'), \'Uncategorized\')
             ORDER BY claim_category'
        );

        return $statement->fetchAll();
    }

    private function employeeRows(string $table, string $employeeCode, string $sql): array
    {
        $countStatement = $this->connection->prepare(
            'SELECT COUNT(*)
             FROM ' . $table . ' i
             WHERE ' . $this->employeeCodeFilter('i')
             . ($table === 'payroll_attendance_records'
                 ? ''
                 : ' AND ' . $this->latestVersionCondition($table, 'i', $table === 'payroll_leave_imports' ? 'source_leave_id' : 'source_overtime_id'))
        );
        $countStatement->execute(['employee_code' => $employeeCode]);
        $count = (int) $countStatement->fetchColumn();

        $statement = $this->connection->prepare($sql . ' LIMIT 20');
        $statement->execute(['employee_code' => $employeeCode]);

        return [
            'count' => $count,
            'records' => $statement->fetchAll(),
        ];
    }

    private function employeeCodeFilter(string $alias): string
    {
        $collation = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? ' = (CONVERT(:employee_code USING utf8mb4) COLLATE utf8mb4_unicode_ci)'
            : '';

        return $collation !== ''
            ? $alias . '.employee_code' . $collation
            : $alias . '.employee_code = :employee_code';
    }

    private function latestVersionCondition(string $table, string $alias, string $sourceIdColumn): string
    {
        return 'NOT EXISTS (
            SELECT 1
            FROM ' . $table . ' newer
            WHERE newer.' . $sourceIdColumn . ' = ' . $alias . '.' . $sourceIdColumn . '
              AND (
                    newer.source_updated_at > ' . $alias . '.source_updated_at
                    OR (
                        newer.source_updated_at = ' . $alias . '.source_updated_at
                        AND newer.id > ' . $alias . '.id
                    )
              )
        )';
    }
}
