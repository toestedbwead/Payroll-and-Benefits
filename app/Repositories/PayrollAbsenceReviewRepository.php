<?php

require_once __DIR__ . '/../Services/PayrollAbsenceReviewService.php';

final class PayrollAbsenceReviewRepository
{
    public function __construct(private PDO $connection)
    {
    }

    public function flagPotentialAbsences(
        int $employeeId,
        string $periodStart,
        string $periodEnd,
        array $workdays,
        array $attendanceDates,
        array $approvedLeaveRanges,
        array $applicableHolidayDates,
        array $evidenceByDate,
        int $createdBy
    ): array {
        if ($employeeId < 1 || $createdBy < 1) {
            throw new InvalidArgumentException('A valid employee and payroll actor are required.');
        }
        $candidates = (new PayrollAbsenceReviewService())->candidateDates(
            $periodStart,
            $periodEnd,
            $workdays,
            $attendanceDates,
            $approvedLeaveRanges,
            $applicableHolidayDates
        );
        $driver = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'mysql'
            ? 'INSERT INTO payroll_absence_flags
                (employee_id, scheduled_work_date, status, evidence_snapshot, created_by)
               VALUES (:employee_id, :work_date, \'Pending\', :evidence_snapshot, :created_by)
               ON DUPLICATE KEY UPDATE id = id'
            : 'INSERT INTO payroll_absence_flags
                (employee_id, scheduled_work_date, status, evidence_snapshot, created_by)
               VALUES (:employee_id, :work_date, \'Pending\', :evidence_snapshot, :created_by)
               ON CONFLICT (employee_id, scheduled_work_date) DO NOTHING';
        $insert = $this->connection->prepare($sql);
        foreach ($candidates as $date) {
            $evidence = $evidenceByDate[$date] ?? [
                'attendance_found' => false,
                'approved_leave_found' => false,
                'applicable_holiday_found' => false,
            ];
            if (!is_array($evidence)) {
                throw new InvalidArgumentException('Absence evidence must be a structured object keyed by date.');
            }
            $insert->execute([
                'employee_id' => $employeeId,
                'work_date' => $date,
                'evidence_snapshot' => json_encode($evidence, JSON_THROW_ON_ERROR),
                'created_by' => $createdBy,
            ]);
        }

        return $candidates;
    }

    public function resolve(int $flagId, int $supervisorUserId, string $decision, string $note = ''): void
    {
        if ($flagId < 1 || $supervisorUserId < 1 || !in_array($decision, ['Confirmed', 'Dismissed'], true)) {
            throw new InvalidArgumentException('Choose a valid absence flag decision.');
        }
        if ($decision === 'Dismissed' && trim($note) === '') {
            throw new InvalidArgumentException('A reason is required when dismissing a possible absence.');
        }
        if (strlen($note) > 500) {
            throw new InvalidArgumentException('The absence review note is too long.');
        }

        $supervisor = $this->connection->prepare(
            "SELECT 1
             FROM payroll_absence_flags f
             INNER JOIN employees e ON e.id = f.employee_id
             INNER JOIN users u ON u.employee_id = e.manager_id
             WHERE f.id = :flag_id
               AND f.status = 'Pending'
               AND f.created_by <> u.id
               AND u.id = :supervisor_id
               AND u.role = 'manager'
               AND u.is_active = 1"
        );
        $supervisor->execute([
            'flag_id' => $flagId,
            'supervisor_id' => $supervisorUserId,
        ]);
        if ($supervisor->fetchColumn() === false) {
            throw new DomainException('Only the employee’s active, separate supervisor may resolve this pending absence flag.');
        }

        $update = $this->connection->prepare(
            'UPDATE payroll_absence_flags
             SET status = :status, reviewed_by = :reviewed_by, reviewed_at = CURRENT_TIMESTAMP,
                 review_note = :review_note
             WHERE id = :flag_id AND status = \'Pending\''
        );
        $update->execute([
            'status' => $decision,
            'reviewed_by' => $supervisorUserId,
            'review_note' => trim($note) === '' ? null : trim($note),
            'flag_id' => $flagId,
        ]);
        if ($update->rowCount() !== 1) {
            throw new DomainException('The absence flag was already resolved or is no longer available.');
        }
    }
}
