<?php

require_once __DIR__ . '/../app/Services/PayrollDevelopmentDefaults.php';
require_once __DIR__ . '/../app/Services/PayrollWorkPolicyCalculator.php';

function assertPayrollWork(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$calculator = new PayrollWorkPolicyCalculator();
$policy = PayrollDevelopmentDefaults::settings();
assertPayrollWork(
    $calculator->undertimeMinutes(7.5, 30, 480) === 0,
    'Late minutes already represented in worked hours should not be deducted twice.'
);
assertPayrollWork(
    $calculator->undertimeMinutes(7, 30, 480) === 30,
    'Unworked minutes beyond recorded lateness should be treated as undertime.'
);
assertPayrollWork(
    $calculator->undertimeMinutes(8, 0, 480) === 0,
    'A full scheduled workday should have no undertime deduction.'
);
assertPayrollWork(
    $calculator->classifyDay(true, 'Special Working') === 'ordinary',
    'A special working day should use ordinary-day rates.'
);
assertPayrollWork(
    $calculator->classifyDay(false, 'Regular') === 'regular_holiday_on_rest_day',
    'A regular holiday on a rest day should use the configured combined premium.'
);
assertPayrollWork(
    $calculator->classifyDay(false, 'Special Non-Working') === 'special_day_on_rest_day',
    'A special non-working day on a rest day should use its configured combined premium.'
);
$salaryTerms = [
    ['status' => 'Approved', 'effective_from' => '2026-01-01', 'effective_to' => '2026-01-14', 'monthly_base_salary' => '1000'],
    ['status' => 'Approved', 'effective_from' => '2026-01-15', 'effective_to' => null, 'monthly_base_salary' => '1100'],
];
$firstCutoffPay = $calculator->proratedBasePay(
    $salaryTerms,
    new DateTimeImmutable('2026-01-01'),
    new DateTimeImmutable('2026-01-15'),
    $policy['work']['workdays']
);
$secondCutoffPay = $calculator->proratedBasePay(
    $salaryTerms,
    new DateTimeImmutable('2026-01-16'),
    new DateTimeImmutable('2026-01-31'),
    $policy['work']['workdays']
);
assertPayrollWork($firstCutoffPay === '504.55', 'The cutoff containing an effective-date change should prorate across scheduled workdays.');
assertPayrollWork($secondCutoffPay === '550.00', 'The later cutoff should use the new salary for each scheduled workday.');
assertPayrollWork(
    $calculator->proratedBasePay(
        $salaryTerms,
        new DateTimeImmutable('2026-01-01'),
        new DateTimeImmutable('2026-01-31'),
        $policy['work']['workdays']
    ) === '1054.55',
    'Both cutoffs should together pay the old salary before the effective date and the new salary from that date.'
);

$holiday = $calculator->calculateDay([
    'monthly_base_salary' => '1000',
    'day_class' => 'regular_holiday',
    'regular_hours' => '8',
    'monthly_paid' => true,
    'scheduled_day' => true,
    'attendance_source_id' => 'attendance-fixture',
], $policy);
assertPayrollWork($holiday['daily_rate'] === '45.45', 'Daily rate should annualize monthly salary over the configured divisor.');
assertPayrollWork($holiday['hourly_rate'] === '5.68', 'Hourly rate should divide the daily rate by eight hours.');
assertPayrollWork($holiday['lines'][0]['amount'] === '45.45', 'Monthly-paid employees should receive only the regular holiday premium on a scheduled day.');
assertPayrollWork($holiday['lines'][0]['source_id'] === 'attendance-fixture', 'Work lines should retain their attendance source ID.');

$workday = $calculator->calculateDay([
    'monthly_base_salary' => '1000',
    'day_class' => 'ordinary',
    'regular_hours' => '8',
    'overtime_hours' => '2',
    'overtime_approved' => true,
    'overtime_eligible' => true,
    'monthly_paid' => true,
    'scheduled_day' => true,
    'late_minutes' => '30',
    'undertime_minutes' => '15',
    'night_regular_hours' => '0.5',
    'night_overtime_hours' => '1',
    'attendance_source_id' => 'attendance-fixture',
    'overtime_source_id' => 'overtime-fixture',
], $policy);
$linesByCode = [];
foreach ($workday['lines'] as $line) {
    $linesByCode[$line['item_code']] = $line;
}
assertPayrollWork(!isset($linesByCode['WORK_ORDINARY']), 'Monthly salary should already include scheduled ordinary hours.');
assertPayrollWork($linesByCode['OVERTIME_ORDINARY']['amount'] === '14.20', 'Approved overtime should use the configured ordinary-day multiplier.');
assertPayrollWork($linesByCode['LATE_UNDERTIME']['amount'] === '4.26', 'Late and undertime should be deducted by actual minutes without offsetting overtime.');
assertPayrollWork($linesByCode['NIGHT_DIFFERENTIAL']['source_type'] === 'Attendance', 'Night differential should retain its attendance source.');

assertPayrollWork(
    $calculator->nightHours('2026-01-01 21:00:00', '2026-01-02 06:30:00') === 8.0,
    'Night hours should be derived across midnight for the 10 PM to 6 AM window.'
);
$nightOvertime = $calculator->calculateDay([
    'monthly_base_salary' => '1000',
    'day_class' => 'ordinary',
    'regular_hours' => '1',
    'overtime_hours' => '1',
    'overtime_approved' => true,
    'overtime_eligible' => true,
    'time_in' => '2026-01-01 21:00:00',
    'time_out' => '2026-01-01 23:00:00',
    'overtime_time_in' => '2026-01-01 22:00:00',
    'overtime_time_out' => '2026-01-01 23:00:00',
    'attendance_source_id' => 'attendance-fixture',
    'overtime_source_id' => 'overtime-fixture',
], $policy);
$nightLine = array_values(array_filter(
    $nightOvertime['lines'],
    static fn (array $line): bool => $line['item_code'] === 'NIGHT_DIFFERENTIAL'
))[0];
assertPayrollWork($nightLine['amount'] === '0.71', 'Night overtime should receive the night premium on its applicable overtime rate.');

$absence = $calculator->calculateDay([
    'monthly_base_salary' => '1000',
    'day_class' => 'ordinary',
    'absence_days' => '1',
    'absence_source_id' => 42,
    'absence_confirmed_by' => 9,
    'prepared_by' => 5,
], $policy);
assertPayrollWork($absence['lines'][0]['amount'] === '45.45', 'An absence should deduct one daily rate.');
assertPayrollWork($absence['lines'][0]['source_type'] === 'Absence', 'Confirmed absence deductions should retain their reviewed source type.');
assertPayrollWork($absence['lines'][0]['source_id'] === '42', 'Confirmed absence deductions should retain the absence flag ID.');

try {
    $calculator->calculateDay([
        'monthly_base_salary' => '1000',
        'day_class' => 'ordinary',
        'absence_days' => '1',
        'absence_source_id' => 42,
        'attendance_source_id' => 'attendance-fixture',
    ], $policy);
    throw new RuntimeException('An unresolved absence flag should not create a deduction.');
} catch (DomainException) {
}

try {
    $calculator->calculateDay([
        'monthly_base_salary' => '1000',
        'day_class' => 'ordinary',
        'overtime_hours' => '1',
        'overtime_eligible' => true,
        'overtime_approved' => false,
        'overtime_source_id' => 'overtime-fixture',
    ], $policy);
    throw new RuntimeException('Unapproved overtime should be rejected.');
} catch (DomainException) {
}

try {
    $calculator->calculateDay([
        'monthly_base_salary' => '1000',
        'day_class' => 'ordinary',
        'regular_hours' => '1',
        'manual' => true,
        'requested_by' => 5,
        'approved_by' => 5,
        'reason' => 'Synthetic manual entry test',
        'manual_source_id' => 'manual-fixture',
    ], $policy);
    throw new RuntimeException('Manual payroll entries should require a second-person approver.');
} catch (DomainException) {
}

fwrite(STDOUT, "Payroll work policy calculator tests passed.\n");
