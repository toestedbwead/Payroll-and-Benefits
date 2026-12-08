<?php

require_once __DIR__ . '/../app/Services/PayrollDevelopmentDefaults.php';
require_once __DIR__ . '/../app/Services/PayrollProductionReadiness.php';
require_once __DIR__ . '/../app/Services/PayrollCalculationEngine.php';

function assertPolicyDefault(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$defaults = PayrollDevelopmentDefaults::settings();
assertPolicyDefault($defaults['currency'] === 'PHP', 'PHP must be the configured development currency.');
assertPolicyDefault($defaults['frequency'] === 'semi_monthly', 'Semi-monthly must be the development default.');
assertPolicyDefault(count($defaults['schedules']['semi_monthly']) === 2, 'Semi-monthly must define two cutoffs.');
assertPolicyDefault($defaults['schedules']['semi_monthly'][0]['cutoff_start'] === 'previous:26', 'First cutoff must start on the prior month 26th.');
assertPolicyDefault($defaults['schedules']['semi_monthly'][1]['payday'] === 'last', 'Second semi-monthly payday must be month-end.');
assertPolicyDefault($defaults['work']['standard_workdays_per_month'] === '22', 'Draft payroll must use 22 standard workdays per month.');
assertPolicyDefault($defaults['work']['daily_rate_divisor'] === '264', 'The draft calculation divisor must match 22 workdays across 12 months.');
assertPolicyDefault($defaults['work']['overtime_rates']['regular_holiday_on_rest_day']['overtime'] === '338', 'Holiday overtime default must be retained.');
assertPolicyDefault($defaults['earnings']['COMMISSION']['taxable'] === true, 'Commission must default to taxable.');
assertPolicyDefault($defaults['earnings']['COMMISSION']['sss'] === true, 'Commission must be included in the SSS base.');
assertPolicyDefault($defaults['earnings']['COMMISSION']['philhealth'] === false, 'Commission must be excluded from the PhilHealth base.');
assertPolicyDefault($defaults['earnings']['COMMISSION']['pagibig'] === true, 'Commission must be included in the Pag-IBIG base.');
assertPolicyDefault($defaults['earnings']['REGULAR_CASH_ALLOWANCE']['sss'] === true, 'Regular cash allowance must be included in the SSS base.');
assertPolicyDefault($defaults['earnings']['REGULAR_CASH_ALLOWANCE']['philhealth'] === false, 'Regular cash allowance must be excluded from the PhilHealth base.');
assertPolicyDefault($defaults['earnings']['REGULAR_CASH_ALLOWANCE']['pagibig'] === true, 'Regular cash allowance must be included in the Pag-IBIG base.');
assertPolicyDefault($defaults['earnings']['BUSINESS_REIMBURSEMENT']['sss'] === false, 'Business reimbursement must be excluded from the SSS base.');
assertPolicyDefault($defaults['earnings']['BUSINESS_REIMBURSEMENT']['philhealth'] === false, 'Business reimbursement must be excluded from the PhilHealth base.');
assertPolicyDefault($defaults['earnings']['BUSINESS_REIMBURSEMENT']['pagibig'] === false, 'Business reimbursement must be excluded from the Pag-IBIG base.');
assertPolicyDefault($defaults['claims']['include_in_payroll'] === true, 'Approved claims must be payable through payroll.');
assertPolicyDefault($defaults['claims']['idempotency_source'] === 'source_claim_id', 'Claims must be keyed by source claim ID.');
assertPolicyDefault($defaults['claims']['category_mappings'] === [], 'Claim categories must not be assigned an unverified payroll treatment.');

$rateVersions = PayrollDevelopmentDefaults::rateVersions();
assertPolicyDefault(
    count(array_filter($rateVersions, static fn (array $version): bool => $version['rate_kind'] === 'philhealth' && $version['effective_from'] === '2026-01-01')) === 1,
    'PhilHealth must have a separate 2026 effective draft.'
);
$holidayCalendars = PayrollDevelopmentDefaults::holidayCalendars();
assertPolicyDefault(count($holidayCalendars[0]['holidays']) === 21, 'The 2026 calendar should contain all supplied dates.');
assertPolicyDefault(count($holidayCalendars[1]['holidays']) === 20, 'The provisional 2027 calendar should omit unset Eid dates.');
assertPolicyDefault(
    count(array_filter($holidayCalendars[0]['holidays'], static fn (array $holiday): bool => $holiday['type'] === 'Special Working')) === 1,
    'The 2026 calendar should classify EDSA as a special working day.'
);

$rates = PayrollDevelopmentDefaults::rates();
assertPolicyDefault($rates['sss']['effective_from'] === '2025-01-01', 'SSS development rate start date must be recorded.');
assertPolicyDefault(str_contains($rates['philhealth']['issuance_reference'], 'verify for 2026 onward'), 'PhilHealth 2026 verification warning must be retained.');
assertPolicyDefault($rates['tax_annual']['rules']['annual_benefit_exemption_cap'] === '90000', 'The annual exempt-benefits cap must be set.');

$draftConfiguration = [
    'rates' => array_map(
        static fn (string $kind): array => ['rate_kind' => $kind, 'status' => 'Draft', 'effective_from' => '2025-01-01'],
        ['sss', 'philhealth', 'pagibig', 'tax_semi_monthly', 'tax_monthly', 'tax_annual']
    ),
    'policyVersion' => [
        'status' => 'Draft',
        'effective_from' => '2026-01-01',
        'policy' => PayrollDevelopmentDefaults::settings(),
    ],
    'schedules' => [['status' => 'Draft', 'effective_from' => '2026-01-01']],
    'holidayCalendars' => [],
    'earningTypes' => [[
        'item_code' => 'COMMISSION',
        'version_number' => 1,
        'effective_from' => '2026-01-01',
        'is_active' => true,
        'classification_status' => 'Draft',
        'source_reference' => 'Development test draft',
        'taxable' => true,
        'include_in_sss_base' => null,
        'include_in_philhealth_base' => null,
        'include_in_pagibig_base' => null,
    ]],
];
$draftReadiness = PayrollProductionReadiness::assess($draftConfiguration, '2026-12-05');
assertPolicyDefault(!$draftReadiness['ready'], 'Development drafts must block production payroll.');
assertPolicyDefault(count($draftReadiness['blockers']) >= 9, 'All unapproved prerequisites must be reported.');
assertPolicyDefault(
    in_array('No claim categories have approved payroll earning mappings.', $draftReadiness['blockers'], true),
    'Unclassified claim categories must block production payroll.'
);
try {
    (new PayrollCalculationEngine())->calculateProduction([], [], $draftConfiguration, '2026-12-05');
    throw new RuntimeException('Production calculation should be blocked by development drafts.');
} catch (DomainException) {
}

$approvedConfiguration = $draftConfiguration;
foreach ($approvedConfiguration['rates'] as &$rate) {
    $rate['status'] = 'Approved';
    $rate['approved_by'] = 1;
    $rate['approved_at'] = '2026-01-01 09:00:00';
}
unset($rate);
$approvedConfiguration['policyVersion']['status'] = 'Approved';
$approvedConfiguration['policyVersion']['approved_by'] = 1;
$approvedConfiguration['policyVersion']['approved_at'] = '2026-01-01 09:00:00';
$approvedConfiguration['policyVersion']['policy']['claims']['include_in_payroll'] = false;
$approvedConfiguration['policyVersion']['policy']['claims']['category_mappings'] = [
    'Medical' => 'MEDICAL',
    'Transportation' => 'TRANSPORTATION',
    'Official Business' => 'OFFICIAL_BUSINESS',
    'Miscellaneous' => 'MISC',
];
$approvedConfiguration['schedules'][0]['status'] = 'Approved';
$approvedConfiguration['schedules'][0]['approved_by'] = 1;
$approvedConfiguration['schedules'][0]['approved_at'] = '2026-01-01 09:00:00';
$approvedConfiguration['holidayCalendars'][] = [
    'calendar_year' => 2026,
    'status' => 'Approved',
    'approved_by' => 1,
    'approved_at' => '2026-01-01 09:00:00',
    'effective_from' => '2026-01-01',
    'holidays' => [['holiday_date' => '2026-01-01']],
];
$approvedConfiguration['earningTypes'][0]['classification_status'] = 'Approved';
$approvedConfiguration['earningTypes'][0]['approved_by'] = 1;
$approvedConfiguration['earningTypes'][0]['approved_at'] = '2026-01-01 09:00:00';
$approvedConfiguration['earningTypes'][0]['include_in_sss_base'] = false;
$approvedConfiguration['earningTypes'][0]['include_in_philhealth_base'] = false;
$approvedConfiguration['earningTypes'][0]['include_in_pagibig_base'] = false;
assertPolicyDefault(
    PayrollProductionReadiness::assess($approvedConfiguration, '2026-12-05')['ready'],
    'Fully approved effective configuration should pass readiness.'
);
$missingApprovalMetadata = $approvedConfiguration;
unset($missingApprovalMetadata['rates'][0]['approved_by']);
assertPolicyDefault(
    !PayrollProductionReadiness::assess($missingApprovalMetadata, '2026-12-05')['ready'],
    'An approved status without an approver must not pass readiness.'
);
$draftRateReplacement = $approvedConfiguration;
$draftRateReplacement['rates'][] = [
    'rate_kind' => 'sss',
    'version_number' => 2,
    'effective_from' => '2026-01-01',
    'status' => 'Draft',
];
assertPolicyDefault(
    !PayrollProductionReadiness::assess($draftRateReplacement, '2026-12-05')['ready'],
    'A newer effective Draft rate must supersede and block an older approved rate.'
);
$draftEarningReplacement = $approvedConfiguration;
$draftEarningReplacement['earningTypeVersions'] = [
    $approvedConfiguration['earningTypes'][0],
    array_merge($approvedConfiguration['earningTypes'][0], [
        'version_number' => 2,
        'classification_status' => 'Draft',
        'approved_by' => null,
        'approved_at' => null,
    ]),
];
assertPolicyDefault(
    !PayrollProductionReadiness::assess($draftEarningReplacement, '2026-12-05')['ready'],
    'A newer effective Draft earning classification must supersede and block an older approved one.'
);
assertPolicyDefault(
    !PayrollProductionReadiness::assess($approvedConfiguration, '2026-12-05', 1)['ready'],
    'Any unconverted source record must block production payroll.'
);

fwrite(STDOUT, "Payroll policy defaults tests passed.\n");
