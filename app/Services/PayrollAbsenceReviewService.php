<?php

final class PayrollAbsenceReviewService
{
    public function candidateDates(
        string $periodStart,
        string $periodEnd,
        array $workdays,
        array $attendanceDates,
        array $approvedLeaveRanges,
        array $applicableHolidayDates
    ): array {
        if (!$this->isValidDate($periodStart) || !$this->isValidDate($periodEnd) || $periodStart > $periodEnd) {
            throw new InvalidArgumentException('Choose a valid date range for absence review.');
        }

        $weekdayNumbers = [
            'Monday' => 1,
            'Tuesday' => 2,
            'Wednesday' => 3,
            'Thursday' => 4,
            'Friday' => 5,
            'Saturday' => 6,
            'Sunday' => 7,
        ];
        $scheduledDays = [];
        foreach ($workdays as $workday) {
            if (!is_string($workday) || !isset($weekdayNumbers[$workday])) {
                throw new InvalidArgumentException('Choose valid scheduled workdays.');
            }
            $scheduledDays[] = $weekdayNumbers[$workday];
        }
        if ($scheduledDays === []) {
            throw new InvalidArgumentException('At least one scheduled workday is required.');
        }

        $attendance = $this->dateSet($attendanceDates, 'attendance');
        $holidays = $this->dateSet($applicableHolidayDates, 'holiday');
        foreach ($approvedLeaveRanges as $range) {
            if (!is_array($range)
                || !$this->isValidDate($range['start_date'] ?? null)
                || !$this->isValidDate($range['end_date'] ?? null)
                || $range['start_date'] > $range['end_date']
            ) {
                throw new InvalidArgumentException('Approved leave ranges must have valid ordered dates.');
            }
        }

        $candidates = [];
        $start = new DateTimeImmutable($periodStart);
        $end = new DateTimeImmutable($periodEnd);
        for ($date = $start; $date <= $end; $date = $date->modify('+1 day')) {
            $day = $date->format('Y-m-d');
            if (!in_array((int) $date->format('N'), $scheduledDays, true)
                || isset($attendance[$day])
                || isset($holidays[$day])
                || $this->hasApprovedLeave($day, $approvedLeaveRanges)
            ) {
                continue;
            }
            $candidates[] = $day;
        }

        return $candidates;
    }

    private function hasApprovedLeave(string $date, array $approvedLeaveRanges): bool
    {
        foreach ($approvedLeaveRanges as $range) {
            if ($range['start_date'] <= $date && $range['end_date'] >= $date) {
                return true;
            }
        }
        return false;
    }

    private function dateSet(array $dates, string $label): array
    {
        $set = [];
        foreach ($dates as $date) {
            if (!is_string($date) || !$this->isValidDate($date)) {
                throw new InvalidArgumentException('Every ' . $label . ' date must be valid.');
            }
            $set[$date] = true;
        }
        return $set;
    }

    private function isValidDate(mixed $date): bool
    {
        return is_string($date)
            && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1
            && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }
}
