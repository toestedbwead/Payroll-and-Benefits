<?php

final class PayrollSourceConversionRepository
{
    public function __construct(private PDO $connection)
    {
    }

    public function countUnconvertedRecords(string $periodStart, string $periodEnd): int
    {
        if (!$this->isValidDate($periodStart) || !$this->isValidDate($periodEnd) || $periodStart > $periodEnd) {
            throw new InvalidArgumentException('Choose a valid payroll period for source conversion checks.');
        }

        $count = 0;
        $count += $this->countPending(
            "SELECT a.source_record_id AS source_id
             FROM payroll_attendance_records a
             WHERE a.attendance_date BETWEEN :period_start AND :period_end",
            'Attendance',
            ['period_start' => $periodStart, 'period_end' => $periodEnd]
        );
        $count += $this->countPending(
            "SELECT l.source_leave_id AS source_id
             FROM payroll_leave_imports l
             WHERE l.start_date <= :period_end AND l.end_date >= :period_start
               AND LOWER(l.leave_status) = 'approved'
               AND " . $this->latestVersionCondition('payroll_leave_imports', 'l', 'source_leave_id'),
            'Leave',
            ['period_start' => $periodStart, 'period_end' => $periodEnd]
        );
        $count += $this->countPending(
            "SELECT o.source_overtime_id AS source_id
             FROM payroll_overtime_imports o
             WHERE o.overtime_date BETWEEN :period_start AND :period_end
               AND LOWER(o.overtime_status) = 'approved'
               AND " . $this->latestVersionCondition('payroll_overtime_imports', 'o', 'source_overtime_id'),
            'Overtime',
            ['period_start' => $periodStart, 'period_end' => $periodEnd]
        );
        $count += $this->countPending(
            "SELECT c.source_claim_id AS source_id
             FROM payroll_claim_imports c
             WHERE c.claim_date BETWEEN :period_start AND :period_end
               AND LOWER(c.claim_status) = 'approved'
               AND " . $this->latestVersionCondition('payroll_claim_imports', 'c', 'source_claim_id'),
            'Claim',
            ['period_start' => $periodStart, 'period_end' => $periodEnd]
        );
        $count += $this->countPending(
            "SELECT f.id AS source_id
             FROM payroll_absence_flags f
             WHERE f.scheduled_work_date BETWEEN :period_start AND :period_end
               AND f.status = 'Confirmed'",
            'Absence',
            ['period_start' => $periodStart, 'period_end' => $periodEnd]
        );
        $pendingAbsences = $this->connection->prepare(
            "SELECT COUNT(*)
             FROM payroll_absence_flags
             WHERE scheduled_work_date BETWEEN :period_start AND :period_end
               AND status = 'Pending'"
        );
        $pendingAbsences->execute([
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
        ]);
        $count += (int) $pendingAbsences->fetchColumn();

        $count += $this->countUnmatchedAttendanceCodes();

        return $count;
    }

    private function countUnmatchedAttendanceCodes(): int
    {
        $unmatched = $this->connection->query(
            'SELECT unmatched_employee_codes
             FROM payroll_attendance_sync_batches
             ORDER BY id DESC
             LIMIT 1'
        )->fetchColumn();
        if (!is_string($unmatched) || $unmatched === '') {
            return 0;
        }
        $codes = json_decode($unmatched, true);
        if (!is_array($codes)) {
            throw new RuntimeException('The latest attendance import has invalid unmatched-code data.');
        }
        $codes = array_filter($codes, static fn (mixed $code): bool => is_string($code) && trim($code) !== '');
        return count(array_unique($codes));
    }

    private function countPending(string $sourceQuery, string $sourceType, array $parameters): int
    {
        $statement = $this->connection->prepare(
            'SELECT COUNT(*)
             FROM (' . $sourceQuery . ') source_rows
             WHERE NOT EXISTS (
                 SELECT 1 FROM payroll_source_conversions conversion
                 WHERE conversion.source_type = :source_type
                   AND conversion.source_id = source_rows.source_id
                   AND conversion.conversion_status IN (\'Converted\', \'Excluded\')
             )'
        );
        $statement->execute(['source_type' => $sourceType] + $parameters);
        return (int) $statement->fetchColumn();
    }

    private function latestVersionCondition(string $table, string $alias, string $idColumn): string
    {
        return 'NOT EXISTS (
            SELECT 1 FROM ' . $table . ' newer
            WHERE newer.' . $idColumn . ' = ' . $alias . '.' . $idColumn . '
              AND (newer.source_updated_at > ' . $alias . '.source_updated_at
                   OR (newer.source_updated_at = ' . $alias . '.source_updated_at AND newer.id > ' . $alias . '.id))
        )';
    }

    private function isValidDate(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1
            && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }
}
