<?php

require_once __DIR__ . '/../app/Services/PayrollScheduleService.php';
require_once __DIR__ . '/../app/Services/PayrollDevelopmentDefaults.php';

function assertPayrollSchedule(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$service = new PayrollScheduleService();
$semiMonthly = $service->periods('Semi-Monthly', 2026, 1, ['2026-01-30']);
assertPayrollSchedule(count($semiMonthly) === 2, 'Semi-monthly should create two pay periods.');
assertPayrollSchedule(
    $semiMonthly[0] === [
        'period_start' => '2026-01-01',
        'period_end' => '2026-01-15',
        'cutoff_start' => '2025-12-26',
        'cutoff_end' => '2026-01-10',
        'pay_date' => '2026-01-15',
    ],
    'First semi-monthly period and cutoff dates should match the configured cycle.'
);
assertPayrollSchedule($semiMonthly[1]['cutoff_start'] === '2026-01-11', 'Second cutoff should start on the 11th.');
assertPayrollSchedule($semiMonthly[1]['cutoff_end'] === '2026-01-25', 'Second cutoff should end on the 25th.');
assertPayrollSchedule($semiMonthly[1]['pay_date'] === '2026-01-29', 'A weekend payday and prior banking holiday should move to the preceding banking day.');

$monthlyRules = PayrollDevelopmentDefaults::settings()['schedules'];
$monthlyRules['monthly_legal_approval_reference'] = 'SYNTHETIC-LEGAL-APPROVAL';
$monthly = $service->periods('Monthly', 2026, 12, [], $monthlyRules);
assertPayrollSchedule($monthly[0]['period_start'] === '2026-12-01', 'Monthly periods should begin on the first.');
assertPayrollSchedule($monthly[0]['period_end'] === '2026-12-31', 'Monthly periods should end on the last calendar day.');
assertPayrollSchedule($monthly[0]['cutoff_start'] === '2026-11-26', 'Monthly cutoff should begin on the prior month 26th.');
assertPayrollSchedule($monthly[0]['cutoff_end'] === '2026-12-25', 'Monthly cutoff should end on the 25th.');
assertPayrollSchedule($monthly[0]['pay_date'] === '2026-12-31', 'A banking-day month-end payday should remain unchanged.');

try {
    $service->periods('Monthly', 2026, 12);
    throw new RuntimeException('Monthly scheduling should require a Legal approval reference.');
} catch (DomainException) {
}

fwrite(STDOUT, "Payroll schedule service tests passed.\n");
