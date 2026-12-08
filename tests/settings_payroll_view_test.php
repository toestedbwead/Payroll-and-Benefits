<?php

require_once __DIR__ . '/../app/Services/PayrollDevelopmentDefaults.php';

$_SESSION = [
    'user' => ['id' => 1, 'role' => 'admin', 'name' => 'Settings Admin', 'email' => 'settings@example.invalid'],
    'csrf_token' => str_repeat('b', 64),
];
$currentPage = 'settings';
$settingsSection = 'payroll';
$settingsReturnPage = 'payroll';
$settingsPageData = [
    'canManage' => true,
    'loadError' => false,
    'flash' => null,
    'organization' => [],
    'payroll' => ['currency' => 'PHP', 'frequency' => 'semi_monthly'],
    'compensation' => [],
    'claimsThresholds' => [],
    'workLocations' => [],
    'payrollConfigurationError' => 'Apply the required migrations before saving policy versions.',
    'payrollConfiguration' => [
        'defaultGroup' => null,
        'rates' => [],
        'schedules' => [],
        'earningTypes' => [],
        'holidayCalendars' => [],
        'policyVersion' => null,
        'policyVersions' => [],
        'defaults' => PayrollDevelopmentDefaults::settings(),
        'draftCalculationRates' => PayrollDevelopmentDefaults::rates(),
        'productionReadiness' => [
            'ready' => false,
            'blockers' => ['Database-backed payroll settings are unavailable.'],
        ],
    ],
];
$hmoPageData = [];
$compensationSettingsPageData = [];

ob_start();
require __DIR__ . '/../app/Views/pages/hmo_settings.php';
$html = ob_get_clean();

$checks = [
    'built-in draft rates remain visible if the policy schema is unavailable' => str_contains($html, 'Saving settings is temporarily unavailable')
        && str_contains($html, 'Employee 5.00% · Employer 10.00%')
        && str_contains($html, 'Employee 2.50%'),
    'work and overtime policy is displayed' => str_contains($html, '22 workdays/month · 8 hours/day')
        && str_contains($html, 'Ordinary: 1.25×'),
    'tax brackets and cutoff labels are visible' => str_contains($html, 'Withholding tax · semi-monthly')
        && str_contains($html, '>First cutoff<')
        && str_contains($html, '1st–15th of each month'),
    'technical JSON editors and blocker lists are not shown' => !str_contains($html, 'Versioned pay and work policy')
        && !str_contains($html, 'name="policy_json"')
        && !str_contains($html, 'name="rules_json"')
        && !str_contains($html, 'name="holidays_json"')
        && !str_contains($html, 'Production readiness: Blocked'),
    'payroll settings cannot be submitted while configuration is read-only' => str_contains($html, 'disabled class="rounded-lg bg-blue-600'),
    'organization details are linked from payroll settings' => str_contains($html, 'Edit payslip company details'),
];

foreach ($checks as $description => $passed) {
    echo ($passed ? 'PASS' : 'FAIL') . ': ' . $description . PHP_EOL;
}

if (in_array(false, $checks, true)) {
    exit(1);
}

$settingsSection = 'organization';
$settingsPageData['organization'] = [
    'name' => 'Payroll Test Company',
    'business_location' => 'Philippines',
    'address' => '123 Payroll Street',
    'city' => 'Manila',
    'province' => 'Metro Manila',
    'postal_code' => '1000',
    'tax_id' => '',
    'email' => '',
    'phone' => '',
    'date_format' => 'Y-m-d',
];
ob_start();
require __DIR__ . '/../app/Views/pages/hmo_settings.php';
$organizationHtml = ob_get_clean();
$organizationChecks = [
    'organization profile supports company address fields for the payslip' => str_contains($organizationHtml, 'name="address"')
        && str_contains($organizationHtml, 'name="city"')
        && str_contains($organizationHtml, 'name="province"')
        && str_contains($organizationHtml, 'name="postal_code"'),
];

foreach ($organizationChecks as $description => $passed) {
    echo ($passed ? 'PASS' : 'FAIL') . ': ' . $description . PHP_EOL;
}

if (in_array(false, $organizationChecks, true)) {
    exit(1);
}
