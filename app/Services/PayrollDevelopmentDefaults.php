<?php

final class PayrollDevelopmentDefaults
{
    public static function settings(): array
    {
        return [
            'currency' => 'PHP',
            'frequency' => 'semi_monthly',
            'effective_from' => '2026-01-01',
            'schedules' => [
                'semi_monthly' => [
                    ['period_start' => '01', 'period_end' => '15', 'cutoff_start' => 'previous:26', 'cutoff_end' => '10', 'payday' => '15'],
                    ['period_start' => '16', 'period_end' => 'last', 'cutoff_start' => '11', 'cutoff_end' => '25', 'payday' => 'last'],
                ],
                'monthly' => [
                    ['period_start' => '01', 'period_end' => 'last', 'cutoff_start' => 'previous:26', 'cutoff_end' => '25', 'payday' => 'last'],
                ],
                'pay_on_preceding_banking_day' => true,
                'monthly_requires_legal_approval' => true,
                'monthly_legal_approval_reference' => null,
            ],
            'work' => [
                'workdays' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'],
                'standard_workdays_per_month' => '22',
                'hours_per_day' => '8',
                'daily_rate_divisor' => '264',
                'daily_rate_formula' => 'monthly_base_salary * 12 / daily_rate_divisor',
                'hourly_rate_formula' => 'daily_rate / hours_per_day',
                'absence_daily_rate_multiplier' => '1',
                'unpaid_leave_daily_rate_multiplier' => '1',
                'per_minute_rate_divisor' => '480',
                'overtime_must_be_approved' => true,
                'overtime_eligible_by_default' => true,
                'overtime_rates' => [
                    'ordinary' => ['regular' => '100', 'overtime' => '125'],
                    'rest_day' => ['regular' => '130', 'overtime' => '169'],
                    'special_non_working_day' => ['regular' => '130', 'overtime' => '169'],
                    'special_day_on_rest_day' => ['regular' => '150', 'overtime' => '195'],
                    'regular_holiday' => ['regular' => '200', 'overtime' => '260'],
                    'regular_holiday_on_rest_day' => ['regular' => '260', 'overtime' => '338'],
                ],
                'monthly_paid_regular_holiday_scheduled_premium_percent' => '100',
                'night_differential_percent' => '10',
                'night_start' => '22:00',
                'night_end' => '06:00',
                'offset_undertimes_with_overtime' => false,
            ],
            'earnings' => [
                'COMMISSION' => ['display_name' => 'Commission', 'taxable' => true, 'exemption_type' => null, 'exemption_cap' => null, 'sss' => true, 'philhealth' => false, 'pagibig' => true],
                'REGULAR_CASH_ALLOWANCE' => ['display_name' => 'Regular cash allowance', 'taxable' => true, 'exemption_type' => null, 'exemption_cap' => null, 'sss' => true, 'philhealth' => false, 'pagibig' => true],
                'BUSINESS_REIMBURSEMENT' => ['display_name' => 'Substantiated business reimbursement', 'taxable' => false, 'exemption_type' => 'substantiated_business_reimbursement', 'exemption_cap' => null, 'sss' => false, 'philhealth' => false, 'pagibig' => false],
            ],
            'claims' => [
                'eligible_statuses' => ['Approved'],
                'include_in_payroll' => true,
                'payment_method' => 'payroll',
                'idempotency_source' => 'source_claim_id',
                'requires_substantiation_for_reimbursement' => true,
                'category_mappings' => [],
            ],
            'tax' => [
                '13th_month_and_other_benefits_annual_exemption_cap' => '90000',
                'deduct_employee_contributions_before_tax' => true,
            ],
        ];
    }

    public static function rates(): array
    {
        return [
            'sss' => [
                'effective_from' => '2025-01-01',
                'issuance_reference' => 'DEVELOPMENT DEFAULT - verify SSS Circular 2024-006; company approval required',
                'rules' => [
                    'monthly_compensation' => [
                        'minimum_msc' => '5000',
                        'maximum_msc' => '35000',
                        'rounding_increment' => '500',
                        'rounding_offset' => '250',
                    ],
                    'employee_rate' => '5',
                    'employer_rate' => '10',
                    'booster_threshold' => '20000',
                    'ec_brackets' => [
                        ['from' => '0', 'to' => '15000', 'amount' => '10'],
                        ['from' => '15000', 'to' => null, 'amount' => '30'],
                    ],
                ],
            ],
            'philhealth' => [
                'effective_from' => '2025-01-01',
                'issuance_reference' => 'DEVELOPMENT DEFAULT - PhilHealth Advisory 2025-0002; verify for 2026 onward; company approval required',
                'rules' => [
                    'salary_floor' => '10000',
                    'salary_ceiling' => '100000',
                    'contribution_rate' => '5',
                    'employee_share_percent' => '50',
                    'employer_share_percent' => '50',
                    'basis' => 'monthly_basic_salary_only',
                ],
            ],
            'pagibig' => [
                'effective_from' => '2024-02-01',
                'issuance_reference' => 'DEVELOPMENT DEFAULT - HDMF Circular 460; company approval required',
                'rules' => [
                    'salary_cap' => '10000',
                    'employee_low_salary_threshold' => '1500',
                    'employee_low_rate' => '1',
                    'employee_rate' => '2',
                    'employer_rate' => '2',
                ],
            ],
            'tax_semi_monthly' => [
                'effective_from' => '2023-01-01',
                'issuance_reference' => 'DEVELOPMENT DEFAULT - RR 11-2018 Annex E; company approval required',
                'rules' => [
                    'annual_benefit_exemption_cap' => '90000',
                    'brackets' => [
                        ['from' => '0', 'to' => '10417', 'fixed' => '0', 'rate' => '0'],
                        ['from' => '10417', 'to' => '16667', 'fixed' => '0', 'rate' => '15'],
                        ['from' => '16667', 'to' => '33333', 'fixed' => '937.50', 'rate' => '20'],
                        ['from' => '33333', 'to' => '83333', 'fixed' => '4270.70', 'rate' => '25'],
                        ['from' => '83333', 'to' => '333333', 'fixed' => '16770.70', 'rate' => '30'],
                        ['from' => '333333', 'to' => null, 'fixed' => '91770.70', 'rate' => '35'],
                    ],
                ],
            ],
            'tax_monthly' => [
                'effective_from' => '2023-01-01',
                'issuance_reference' => 'DEVELOPMENT DEFAULT - RR 11-2018 Annex E; company approval required',
                'rules' => [
                    'annual_benefit_exemption_cap' => '90000',
                    'brackets' => [
                        ['from' => '0', 'to' => '20833', 'fixed' => '0', 'rate' => '0'],
                        ['from' => '20833', 'to' => '33333', 'fixed' => '0', 'rate' => '15'],
                        ['from' => '33333', 'to' => '66667', 'fixed' => '1875', 'rate' => '20'],
                        ['from' => '66667', 'to' => '166667', 'fixed' => '8541.80', 'rate' => '25'],
                        ['from' => '166667', 'to' => '666667', 'fixed' => '33541.80', 'rate' => '30'],
                        ['from' => '666667', 'to' => null, 'fixed' => '183541.80', 'rate' => '35'],
                    ],
                ],
            ],
            'tax_annual' => [
                'effective_from' => '2023-01-01',
                'issuance_reference' => 'DEVELOPMENT DEFAULT - RR 11-2018 Annex E; company approval required',
                'rules' => [
                    'annual_benefit_exemption_cap' => '90000',
                    'brackets' => [
                        ['from' => '0', 'to' => '250000', 'fixed' => '0', 'rate' => '0'],
                        ['from' => '250000', 'to' => '400000', 'fixed' => '0', 'rate' => '15'],
                        ['from' => '400000', 'to' => '800000', 'fixed' => '22500', 'rate' => '20'],
                        ['from' => '800000', 'to' => '2000000', 'fixed' => '102500', 'rate' => '25'],
                        ['from' => '2000000', 'to' => '8000000', 'fixed' => '402500', 'rate' => '30'],
                        ['from' => '8000000', 'to' => null, 'fixed' => '2202500', 'rate' => '35'],
                    ],
                ],
            ],
        ];
    }

    public static function rateVersions(): array
    {
        $versions = [];
        foreach (self::rates() as $kind => $definition) {
            $versions[] = ['rate_kind' => $kind] + $definition;
        }

        $versions[] = [
            'rate_kind' => 'philhealth',
            'effective_from' => '2026-01-01',
            'issuance_reference' => 'PhilHealth Advisory 2025-0002; 2026 onward unverified until Finance attaches the applicable issuance',
            'rules' => self::rates()['philhealth']['rules'],
        ];

        return $versions;
    }

    public static function holidayCalendars(): array
    {
        return [
            [
                'calendar_year' => 2026,
                'effective_from' => '2026-01-01',
                'source_reference' => 'Proclamation 1006; Eid dates from Proclamations 1189 and 1264. Banking-day flags are assumptions pending BSP and payroll-bank confirmation; local holidays excluded.',
                'holidays' => self::holidayRows(2026, [
                    ['01-01', 'New Year', 'Regular', false],
                    ['02-17', 'Chinese New Year', 'Special Non-Working', false],
                    ['02-25', 'EDSA', 'Special Working', true],
                    ['03-20', "Eid'l Fitr", 'Regular', false],
                    ['04-02', 'Maundy Thursday', 'Regular', false],
                    ['04-03', 'Good Friday', 'Regular', false],
                    ['04-04', 'Black Saturday', 'Special Non-Working', false],
                    ['04-09', 'Araw ng Kagitingan', 'Regular', false],
                    ['05-01', 'Labor Day', 'Regular', false],
                    ['05-27', "Eid'l Adha", 'Regular', false],
                    ['06-12', 'Independence Day', 'Regular', false],
                    ['08-21', 'Ninoy Aquino Day', 'Special Non-Working', false],
                    ['08-31', 'National Heroes Day', 'Regular', false],
                    ['11-01', 'All Saints Day', 'Special Non-Working', false],
                    ['11-02', 'All Souls Day', 'Special Non-Working', false],
                    ['11-30', 'Bonifacio Day', 'Regular', false],
                    ['12-08', 'Immaculate Conception', 'Special Non-Working', false],
                    ['12-24', 'Christmas Eve', 'Special Non-Working', false],
                    ['12-25', 'Christmas Day', 'Regular', false],
                    ['12-30', 'Rizal Day', 'Regular', false],
                    ['12-31', 'Last Day of the Year', 'Special Non-Working', false],
                ]),
            ],
            [
                'calendar_year' => 2027,
                'effective_from' => '2027-01-01',
                'source_reference' => 'Proclamation 1427 (verify); 2027 Eid dates not yet set. Banking-day flags are assumptions pending BSP and payroll-bank confirmation; local holidays excluded.',
                'holidays' => self::holidayRows(2027, [
                    ['01-01', 'New Year', 'Regular', false],
                    ['01-23', 'Special Working Day (RA 11014)', 'Special Working', true],
                    ['02-06', 'Chinese New Year', 'Special Non-Working', false],
                    ['02-25', 'EDSA', 'Special Working', true],
                    ['03-25', 'Maundy Thursday', 'Regular', false],
                    ['03-26', 'Good Friday', 'Regular', false],
                    ['03-27', 'Black Saturday', 'Special Non-Working', false],
                    ['04-09', 'Araw ng Kagitingan', 'Regular', false],
                    ['05-01', 'Labor Day', 'Regular', false],
                    ['06-12', 'Independence Day', 'Regular', false],
                    ['08-21', 'Ninoy Aquino Day', 'Special Non-Working', false],
                    ['08-30', 'National Heroes Day', 'Regular', false],
                    ['11-01', 'All Saints Day', 'Special Non-Working', false],
                    ['11-02', 'All Souls Day', 'Special Non-Working', false],
                    ['11-30', 'Bonifacio Day', 'Regular', false],
                    ['12-08', 'Immaculate Conception', 'Special Non-Working', false],
                    ['12-24', 'Christmas Eve', 'Special Non-Working', false],
                    ['12-25', 'Christmas Day', 'Regular', false],
                    ['12-30', 'Rizal Day', 'Regular', false],
                    ['12-31', 'Last Day of the Year', 'Special Non-Working', false],
                ]),
            ],
        ];
    }

    private static function holidayRows(int $year, array $holidays): array
    {
        return array_map(
            static fn (array $holiday): array => [
                'date' => $year . '-' . $holiday[0],
                'name' => $holiday[1],
                'type' => $holiday[2],
                'is_banking_day' => $holiday[3],
            ],
            $holidays
        );
    }
}
