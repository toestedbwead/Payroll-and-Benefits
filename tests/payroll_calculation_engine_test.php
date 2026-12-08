<?php

require_once __DIR__ . '/../app/Services/PayrollCalculationEngine.php';
require_once __DIR__ . '/../app/Services/PayrollDevelopmentDefaults.php';

function assertPayroll(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$rates = [
    'sss' => [
        'brackets' => [
            ['from' => '0', 'to' => '5250', 'salary_credit' => '5000'],
            ['from' => '5250', 'to' => '34750', 'salary_credit' => '30000'],
            ['from' => '34750', 'to' => null, 'salary_credit' => '35000'],
        ],
        'employee_rate' => '5',
        'employer_rate' => '10',
        'booster_threshold' => '20000',
        'ec_brackets' => [
            ['from' => '0', 'to' => '15000', 'amount' => '10'],
            ['from' => '15000', 'to' => null, 'amount' => '30'],
        ],
    ],
    'philhealth' => [
        'salary_floor' => '10000',
        'salary_ceiling' => '100000',
        'contribution_rate' => '5',
        'employee_share_percent' => '50',
        'employer_share_percent' => '50',
    ],
    'pagibig' => [
        'salary_cap' => '10000',
        'employee_low_salary_threshold' => '1500',
        'employee_low_rate' => '1',
        'employee_rate' => '2',
        'employer_rate' => '2',
    ],
    'tax' => [
        'brackets' => [
            ['from' => '0', 'to' => '10417', 'fixed' => '0', 'rate' => '0'],
            ['from' => '10417', 'to' => '16667', 'fixed' => '0', 'rate' => '15'],
            ['from' => '16667', 'to' => '33333', 'fixed' => '937.50', 'rate' => '20'],
            ['from' => '33333', 'to' => '83333', 'fixed' => '4270.70', 'rate' => '25'],
            ['from' => '83333', 'to' => '333333', 'fixed' => '16770.70', 'rate' => '30'],
            ['from' => '333333', 'to' => null, 'fixed' => '91770.70', 'rate' => '35'],
        ],
    ],
];

$engine = new PayrollCalculationEngine();
$input = [
    'cycle_type' => 'Semi-Monthly',
    'semi_monthly_run_number' => 1,
    'monthly_bases' => [
        'sss' => '30000',
        'philhealth' => '30000',
        'pagibig' => '30000',
    ],
    'earnings' => [
        ['code' => 'BASIC', 'description' => 'Basic pay', 'amount' => '15000', 'taxable' => true],
    ],
    'reimbursements' => [],
    'other_deductions' => [],
];

$result = $engine->calculate($input, $rates);
assertPayroll($result['gross_pay'] === '15000.00', 'Semi-monthly gross pay should be retained.');
assertPayroll($result['employee_contributions'] === '1225.00', 'Employee contributions should be split across runs.');
assertPayroll($result['taxable_pay'] === '13775.00', 'Taxable pay should subtract employee contributions.');
assertPayroll($result['withholding_tax'] === '503.70', 'Semi-monthly withholding tax should match the configured bracket.');
assertPayroll($result['net_pay'] === '13271.30', 'Employer contributions must not reduce employee net pay.');
assertPayroll($result['employer_contributions'] === '1990.00', 'Employer contributions should include EC separately.');

$unpaidLeaveInput = $input;
$unpaidLeaveInput['cycle_type'] = 'Semi-Monthly';
$unpaidLeaveInput['semi_monthly_run_number'] = 1;
$unpaidLeaveInput['monthly_bases'] = [
    'sss' => '30000',
    'philhealth' => '30000',
    'pagibig' => '30000',
];
$unpaidLeaveInput['earnings'] = [
    ['code' => 'BASIC', 'description' => 'Basic pay', 'amount' => '15000', 'taxable' => true],
];
$unpaidLeaveInput['other_deductions'] = [[
    'code' => 'UNPAID_LEAVE',
    'description' => 'Unpaid leave',
    'amount' => '1000',
    'reduces_taxable_compensation' => true,
]];
$unpaidLeaveResult = $engine->calculate($unpaidLeaveInput, $rates);
assertPayroll($unpaidLeaveResult['taxable_pay'] === '12775.00', 'Unpaid leave should reduce taxable compensation before withholding tax.');
assertPayroll($unpaidLeaveResult['other_deductions'] === '1000.00', 'Unpaid leave should remain visible as an itemized deduction.');
assertPayroll($unpaidLeaveResult['net_pay'] === '12421.30', 'Unpaid leave should reduce net pay exactly once.');

$hmoDeductionInput = $input;
$hmoDeductionInput['other_deductions'] = [[
    'code' => 'HMO_DEPENDENT',
    'description' => 'HMO dependent premium',
    'amount' => '500',
    'source_type' => 'HMO',
    'source_id' => 'dependent:2026-12',
]];
$hmoDeductionResult = $engine->calculate($hmoDeductionInput, $rates);
assertPayroll($hmoDeductionResult['taxable_pay'] === $result['taxable_pay'], 'An employee-paid HMO deduction should not reduce taxable compensation.');
assertPayroll($hmoDeductionResult['other_deductions'] === '500.00', 'The HMO premium should remain itemized as an employee deduction.');
assertPayroll(
    $hmoDeductionResult['net_pay'] === number_format((float) $result['net_pay'] - 500, 2, '.', ''),
    'The HMO premium should reduce net pay exactly once.'
);

$secondRunInput = $input;
$secondRunInput['cycle_type'] = 'Semi-Monthly';
$secondRunInput['semi_monthly_run_number'] = 2;
$secondRunInput['monthly_bases'] = [
    'sss' => '30000',
    'philhealth' => '30000',
    'pagibig' => '30000',
];
$secondRunInput['earnings'][0]['amount'] = '15000';
$secondRunInput['other_deductions'] = [];
$secondRunInput['prior_month_contributions'] = [
    'SSS' => '500.00',
    'SSS_PENSION_BOOSTER' => '250.00',
    'SSS_EC' => '15.00',
    'SSS_EMPLOYER' => '1000.00',
    'SSS_PENSION_BOOSTER_EMPLOYER' => '500.00',
    'PHILHEALTH' => '375.00',
    'PHILHEALTH_EMPLOYER' => '375.00',
    'PAGIBIG' => '100.00',
    'PAGIBIG_EMPLOYER' => '100.00',
];
$secondRunResult = $engine->calculate($secondRunInput, $rates);
assertPayroll($secondRunResult['employee_contributions'] === '1225.00', 'The second run must true-up to the monthly employee contribution total.');
assertPayroll($secondRunResult['employer_contributions'] === '1990.00', 'The second run must true-up employer shares and EC.');

$input['monthly_bases'] = [
    'sss' => '120000',
    'philhealth' => '120000',
    'pagibig' => '120000',
];
$input['earnings'][0]['amount'] = '60000';
$result = $engine->calculate($input, $rates);
assertPayroll($result['employee_contributions'] === '2225.00', 'Contribution caps should apply to high monthly bases.');
assertPayroll($result['taxable_pay'] === '57775.00', 'High-pay taxable amount should be correct.');
assertPayroll($result['withholding_tax'] === '10381.20', 'High-pay tax should follow the configured bracket.');
assertPayroll($result['net_pay'] === '47393.80', 'High-pay net amount should be correct.');
assertPayroll($result['employer_contributions'] === '3115.00', 'High-pay employer costs should be separate from net.');

$input['cycle_type'] = 'Monthly';
$input['earnings'][0]['amount'] = '1000';
$input['monthly_bases'] = ['sss' => '1000', 'philhealth' => '1000', 'pagibig' => '1000'];
$input['other_deductions'] = [
    ['code' => 'LOAN', 'description' => 'Loan', 'amount' => '2000'],
];
$result = $engine->calculate($input, $rates);
assertPayroll($result['net_pay'] === '0.00', 'Net pay must not become negative.');
assertPayroll($result['requires_balance_carry_forward'], 'A negative balance must be flagged for carry-forward.');
assertPayroll($result['negative_net_balance'] !== '0.00', 'The unpaid balance must be reported.');

try {
    $engine->calculate($input, ['sss' => []]);
    throw new RuntimeException('Missing approved rate tables must block calculation.');
} catch (DomainException) {
}

$basisResult = $engine->monthlyContributionBases([
    'monthly_base_salary' => '1000',
    'monthly_earnings' => [
        [
            'code' => 'ALLOWANCE',
            'monthly_amount' => '200',
            'include_in_sss_base' => true,
            'include_in_philhealth_base' => false,
            'include_in_pagibig_base' => true,
        ],
    ],
]);
assertPayroll($basisResult === [
    'sss' => '1200.0000',
    'philhealth' => '1000.0000',
    'pagibig' => '1200.0000',
], 'Contribution bases should use the configured earning inclusion flags and basic salary-only PhilHealth basis.');

$benefitRates = $rates;
$benefitRates['tax']['annual_benefit_exemption_cap'] = '90000';
$benefitInput = [
    'cycle_type' => 'Semi-Monthly',
    'semi_monthly_run_number' => 1,
    'monthly_bases' => ['sss' => '0', 'philhealth' => '0', 'pagibig' => '0'],
    'earnings' => [[
        'code' => 'THIRTEENTH_MONTH',
        'description' => 'Synthetic 13th-month benefit',
        'amount' => '100000',
        'taxable' => true,
        'exemption_category' => '13th_month_and_other_benefits',
    ]],
    'prior_year_to_date_exempt_benefits' => '50000',
    'reimbursements' => [],
    'other_deductions' => [],
];
$benefitResult = $engine->calculate($benefitInput, $benefitRates);
assertPayroll($benefitResult['lines'][0]['taxable_amount'] === '60000.00', 'The annual 90,000 benefit exemption should account for prior year-to-date exempt benefits.');
assertPayroll($benefitResult['taxable_pay'] === '59750.00', 'Employee contributions must still be deducted after applying the annual benefits exemption.');

$developmentRateDefinitions = PayrollDevelopmentDefaults::rates();
$developmentRates = [
    'sss' => $developmentRateDefinitions['sss']['rules'],
    'philhealth' => $developmentRateDefinitions['philhealth']['rules'],
    'pagibig' => $developmentRateDefinitions['pagibig']['rules'],
    'tax' => [
        'Semi-Monthly' => $developmentRateDefinitions['tax_semi_monthly']['rules'],
        'Monthly' => $developmentRateDefinitions['tax_monthly']['rules'],
        'Annual' => $developmentRateDefinitions['tax_annual']['rules'],
    ],
];
$sssFormulaResult = $engine->calculate([
    'cycle_type' => 'Monthly',
    'monthly_bases' => ['sss' => '20500', 'philhealth' => '10000', 'pagibig' => '1500'],
    'earnings' => [],
    'reimbursements' => [],
    'other_deductions' => [],
], $developmentRates);
$sssLines = [];
foreach ($sssFormulaResult['lines'] as $line) {
    $sssLines[$line['item_code']] = $line;
}
assertPayroll($sssLines['SSS']['amount'] === '1000.00', 'The SSS regular contribution should use the capped regular MSC portion.');
assertPayroll($sssLines['SSS_PENSION_BOOSTER']['amount'] === '25.00', 'The SSS Booster contribution should be stored separately.');
assertPayroll($sssLines['SSS_EC']['amount'] === '30.00', 'Employer EC should use the MSC threshold.');
assertPayroll($sssLines['PHILHEALTH']['amount'] === '250.00', 'PhilHealth should use the employee half-share.');
assertPayroll($sssLines['PAGIBIG']['amount'] === '15.00', 'Pag-IBIG should use the low-salary employee rate.');

$annualAdjustment = $engine->calculateAnnualTaxAdjustment([
    'annual_taxable_earnings' => '300000',
    'annual_employee_contributions' => '0',
    'prior_withholding_tax' => '1000',
], $developmentRates);
assertPayroll($annualAdjustment['annual_tax'] === '7500.00', 'Annual tax should use the annual bracket schedule.');
assertPayroll($annualAdjustment['tax_adjustment'] === '6500.00', 'Year-end tax adjustment should true up prior withholding.');
$annualBenefitsAdjustment = $engine->calculateAnnualTaxAdjustment([
    'annual_taxable_earnings' => '400000',
    'annual_exempt_benefits' => '100000',
    'annual_employee_contributions' => '0',
    'prior_withholding_tax' => '0',
], $developmentRates);
assertPayroll($annualBenefitsAdjustment['exempt_benefits'] === '90000.00', 'Annual 13th-month and other-benefit exemptions must share the 90,000 cap.');
assertPayroll($annualBenefitsAdjustment['annual_taxable_income'] === '310000.00', 'Annualized taxable income should subtract the capped benefit exemption.');

fwrite(STDOUT, "Payroll calculation engine tests passed.\n");
