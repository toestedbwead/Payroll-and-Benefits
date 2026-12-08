<?php

$_SESSION = [
    'user' => ['id' => 1, 'role' => 'admin', 'name' => 'Payroll Admin', 'email' => 'payroll@example.invalid'],
    'csrf_token' => str_repeat('a', 64),
];
$currentPage = 'payroll';
$employeeResult = [
    'id' => 42,
    'employee_id' => 3,
    'employee_code_snapshot' => 'EMP-100',
    'employee_name_snapshot' => 'Example Employee',
    'gross_pay' => '25000.00',
    'taxable_pay' => '24000.00',
    'employee_contributions' => '2000.00',
    'withholding_tax' => '500.00',
    'other_deductions' => '100.00',
    'reimbursements' => '123.45',
    'net_pay' => '22523.45',
    'employer_contributions' => '2000.00',
    'snapshot' => [
        'name' => 'Example Employee',
        'employee_code' => 'EMP-100',
        'department' => 'Engineering',
        'days_worked' => 10,
        'monthly_base_salary' => '50000.00',
        'salary_source' => 'Approved compensation · Cycle A',
    ],
    'lines' => [
        ['item_type' => 'Earning', 'item_code' => 'BASIC_PAY', 'description' => 'Semi-monthly basic pay', 'amount' => '25000.00'],
        ['item_type' => 'Reimbursement', 'item_code' => 'BUSINESS_REIMBURSEMENT', 'description' => 'Approved claim · Transportation', 'amount' => '123.45'],
        ['item_type' => 'Contribution', 'item_code' => 'SSS', 'description' => 'SSS employee contribution', 'amount' => '1250.00'],
        ['item_type' => 'Tax', 'item_code' => 'WITHHOLDING_TAX', 'description' => 'Withholding tax', 'amount' => '500.00'],
        ['item_type' => 'Deduction', 'item_code' => 'HMO_DEPENDENT', 'description' => 'HMO dependent premium · Dependent', 'amount' => '100.00'],
        ['item_type' => 'Employer Contribution', 'item_code' => 'SSS_EMPLOYER', 'description' => 'SSS employer contribution', 'amount' => '2000.00'],
    ],
];
$payrollPageData = [
    'isEmployee' => false,
    'flash' => ['type' => 'success', 'message' => 'The draft payroll calculation is ready.'],
    'runs' => [],
    'suggestedMonth' => '2026-12',
    'canCalculate' => true,
    'organization' => [
        'name' => 'Priority Handling Inc',
        'address' => '123 Payroll Street',
        'city' => 'Manila',
        'province' => 'Metro Manila',
        'postal_code' => '1000',
        'business_location' => 'Philippines',
        'tax_id' => '',
    ],
    'runDetail' => [
        'id' => 10,
        'status' => 'Calculated',
        'can_recalculate' => 1,
        'period_start' => '2026-12-01',
        'period_end' => '2026-12-15',
        'pay_date' => '2026-12-15',
        'employees' => [$employeeResult],
        'totals_snapshot' => [
            'gross_pay' => '25000.00',
            'employee_contributions' => '2000.00',
            'withholding_tax' => '500.00',
            'other_deductions' => '100.00',
            'net_pay' => '22523.45',
        ],
    ],
];

ob_start();
require __DIR__ . '/../app/Views/pages/payroll.php';
$html = ob_get_clean();

$checks = [
    'payslip uses the requested itemized earnings layout' => str_contains($html, 'Itemized earnings'),
    'cutoff is labeled with its month and date range' => str_contains($html, 'First cutoff · December 1–15, 2026'),
    'company address is included on the payslip' => str_contains($html, '123 Payroll Street')
        && str_contains($html, 'Manila, Metro Manila'),
    'approved claim description and amount are visible' => str_contains($html, 'Approved claim · Transportation')
        && str_contains($html, '₱123.45'),
    'HMO deduction appears in employee deductions' => str_contains($html, 'HMO dependent premium')
        && str_contains($html, '₱100.00'),
    'draft status is explicit' => str_contains($html, 'Draft · Not official'),
    'monthly salary and attendance deductions are disclosed' => str_contains($html, 'All employees are paid monthly')
        && str_contains($html, 'Supervisor-confirmed unpaid absences, late minutes, and undertime')
        && str_contains($html, 'missing attendance alone is not treated as an absence'),
    'calculated drafts can be refreshed' => str_contains($html, 'Refresh draft')
        && str_contains($html, 'recalculate_draft'),
    'success notices render as auto-dismiss toasts' => str_contains($html, 'data-auto-dismiss-toast'),
    'large payroll intro banner is removed' => !str_contains($html, 'Draft payroll calculations are available'),
    'multi-tab payroll results are removed' => !str_contains($html, 'data-payroll-tab'),
];

foreach ($checks as $description => $passed) {
    echo ($passed ? 'PASS' : 'FAIL') . ': ' . $description . PHP_EOL;
}

if (in_array(false, $checks, true)) {
    exit(1);
}
