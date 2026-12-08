<?php

require_once __DIR__ . '/../app/Services/PayrollAbsenceReviewService.php';

function assertAbsenceReview(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$service = new PayrollAbsenceReviewService();
$candidates = $service->candidateDates(
    '2026-04-01',
    '2026-04-08',
    ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'],
    ['2026-04-01', '2026-04-06'],
    [['start_date' => '2026-04-02', 'end_date' => '2026-04-03']],
    ['2026-04-07']
);
assertAbsenceReview(
    $candidates === ['2026-04-08'],
    'Only scheduled weekdays without attendance, approved leave, or a holiday should be flagged.'
);

try {
    $service->candidateDates(
        '2026-04-07',
        '2026-04-01',
        ['Monday'],
        [],
        [],
        []
    );
    throw new RuntimeException('An inverted absence review range should be rejected.');
} catch (InvalidArgumentException) {
}

fwrite(STDOUT, "Payroll absence review tests passed.\n");
