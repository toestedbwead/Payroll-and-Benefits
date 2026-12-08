<?php

require_once __DIR__ . '/PayrollProductionReadiness.php';

final class PayrollCalculationEngine
{
    private const SCALE = 10000;

    public function calculateProduction(
        array $input,
        array $rates,
        array $configuration,
        string $effectiveDate,
        int $unconvertedRecords = 0
    ): array {
        PayrollProductionReadiness::assertReady($configuration, $effectiveDate, $unconvertedRecords);
        return $this->calculate($input, $rates);
    }

    public function calculate(array $input, array $rates): array
    {
        $cycleType = $input['cycle_type'] ?? null;
        if (!in_array($cycleType, ['Semi-Monthly', 'Monthly'], true)) {
            throw new InvalidArgumentException('Choose a supported payroll cycle.');
        }

        $runNumber = $input['semi_monthly_run_number'] ?? null;
        if ($cycleType === 'Semi-Monthly' && !in_array($runNumber, [1, 2], true)) {
            throw new InvalidArgumentException('A semi-monthly run must be the first or second run of the month.');
        }

        $taxRules = $this->taxRulesForCycle($rates, $cycleType);
        foreach (['sss', 'philhealth', 'pagibig'] as $requiredRate) {
            if (!isset($rates[$requiredRate]) || !is_array($rates[$requiredRate])) {
                throw new DomainException('An approved ' . strtoupper($requiredRate) . ' rate table is required.');
            }
        }

        $lines = [];
        $earningsInput = $this->applyTaxExemptions($input['earnings'] ?? [], $input, $taxRules);
        $earnings = $this->appendInputLines($lines, $earningsInput, 'Earning');
        $reimbursements = $this->appendInputLines($lines, $input['reimbursements'] ?? [], 'Reimbursement');
        $otherDeductions = $this->appendInputLines($lines, $input['other_deductions'] ?? [], 'Deduction');
        $monthlyBases = $input['monthly_bases'] ?? [];

        $contributions = [];
        $employerContributions = [];
        $this->calculateSss($lines, $contributions, $employerContributions, $monthlyBases, $rates['sss'], $input, $cycleType);
        $this->calculatePhilHealth($lines, $contributions, $employerContributions, $monthlyBases, $rates['philhealth'], $input, $cycleType);
        $this->calculatePagIbig($lines, $contributions, $employerContributions, $monthlyBases, $rates['pagibig'], $input, $cycleType);

        $grossCents = $this->sumLineCents($lines, ['Earning']);
        $taxableEarningsCents = $this->sumTaxableEarningsCents($lines);
        $employeeContributionsCents = array_sum($contributions);
        $taxableDeductionsCents = $this->sumTaxableReducingDeductions($input['other_deductions'] ?? []);
        $taxablePayCents = max(
            0,
            $taxableEarningsCents - $employeeContributionsCents - $taxableDeductionsCents
        );
        $taxCents = $this->calculateTax($taxablePayCents, $taxRules);
        $lines[] = $this->line('Tax', 'WITHHOLDING_TAX', 'Withholding tax', $taxCents, false);

        $reimbursementCents = $this->sumLineCents($lines, ['Reimbursement']);
        $otherDeductionCents = $this->sumLineCents($lines, ['Deduction']);
        $employerContributionCents = array_sum($employerContributions);
        $netBeforeFloorCents = $grossCents
            - $employeeContributionsCents
            - $taxCents
            - $otherDeductionCents
            + $reimbursementCents;
        $netCents = max(0, $netBeforeFloorCents);
        $negativeBalanceCents = max(0, -$netBeforeFloorCents);

        return [
            'currency_code' => 'PHP',
            'gross_pay' => $this->formatCents($grossCents),
            'taxable_pay' => $this->formatCents($taxablePayCents),
            'employee_contributions' => $this->formatCents($employeeContributionsCents),
            'withholding_tax' => $this->formatCents($taxCents),
            'other_deductions' => $this->formatCents($otherDeductionCents),
            'reimbursements' => $this->formatCents($reimbursementCents),
            'net_pay' => $this->formatCents($netCents),
            'employer_contributions' => $this->formatCents($employerContributionCents),
            'negative_net_balance' => $this->formatCents($negativeBalanceCents),
            'requires_balance_carry_forward' => $negativeBalanceCents > 0,
            'lines' => $lines,
        ];
    }

    public function calculateAnnualTaxAdjustment(array $input, array $rates): array
    {
        $taxRules = $rates['tax']['Annual'] ?? $rates['tax']['annual'] ?? $rates['tax_annual']['rules'] ?? null;
        if (!is_array($taxRules)) {
            throw new DomainException('An approved annual withholding tax table is required.');
        }
        $annualTaxableEarnings = $this->amount($input['annual_taxable_earnings'] ?? null, 'Annual taxable earnings');
        $annualBenefits = $this->amount($input['annual_exempt_benefits'] ?? '0', 'Annual benefits subject to exemption');
        $employeeContributions = $this->amount($input['annual_employee_contributions'] ?? null, 'Annual employee contributions');
        $priorWithholding = $this->amount($input['prior_withholding_tax'] ?? null, 'Prior withholding tax');
        $benefitCap = $this->amount($taxRules['annual_benefit_exemption_cap'] ?? '90000', 'Annual benefits exemption cap');
        $exemptBenefits = min(max(0, $annualBenefits), max(0, $benefitCap));
        $taxableIncome = max(0, $annualTaxableEarnings - $exemptBenefits - $employeeContributions);
        $calculatedTaxCents = $this->calculateTax($this->toCents($taxableIncome), $taxRules);
        $priorWithholdingCents = $this->toCents($priorWithholding);
        $adjustmentCents = $calculatedTaxCents - $priorWithholdingCents;

        return [
            'annual_taxable_income' => $this->formatCents($this->toCents($taxableIncome)),
            'exempt_benefits' => $this->formatCents($this->toCents($exemptBenefits)),
            'annual_tax' => $this->formatCents($calculatedTaxCents),
            'prior_withholding_tax' => $this->formatCents($priorWithholdingCents),
            'tax_adjustment' => $this->formatCents($adjustmentCents),
        ];
    }

    public function monthlyContributionBases(array $input): array
    {
        $basicSalary = $this->amount($input['monthly_base_salary'] ?? null, 'Monthly base salary');
        if ($basicSalary < 0) {
            throw new InvalidArgumentException('Monthly base salary cannot be negative.');
        }
        $sss = $basicSalary;
        $pagibig = $basicSalary;
        $components = $input['monthly_earnings'] ?? [];
        if (!is_array($components)) {
            throw new InvalidArgumentException('Monthly earning classifications must be a list.');
        }
        foreach ($components as $component) {
            if (!is_array($component) || !is_string($component['code'] ?? null)) {
                throw new InvalidArgumentException('Each monthly earning needs a configured type.');
            }
            foreach (['include_in_sss_base', 'include_in_philhealth_base', 'include_in_pagibig_base'] as $classification) {
                if (!is_bool($component[$classification] ?? null)) {
                    throw new DomainException('Earning type ' . $component['code'] . ' is not classified for contribution bases.');
                }
            }
            $amount = $this->amount($component['monthly_amount'] ?? null, 'Monthly earning amount');
            if ($amount < 0) {
                throw new InvalidArgumentException('Monthly earning amounts cannot be negative.');
            }
            if ($component['include_in_sss_base']) {
                $sss += $amount;
            }
            if ($component['include_in_pagibig_base']) {
                $pagibig += $amount;
            }
        }

        return [
            'sss' => $this->formatUnits($sss),
            'philhealth' => $this->formatUnits($basicSalary),
            'pagibig' => $this->formatUnits($pagibig),
        ];
    }

    private function calculateSss(
        array &$lines,
        array &$employeeTotals,
        array &$employerTotals,
        array $bases,
        array $rules,
        array $input,
        string $cycleType
    ): void {
        $basis = $this->amount($bases['sss'] ?? null, 'SSS monthly basis');
        if (isset($rules['monthly_compensation']) && is_array($rules['monthly_compensation'])) {
            $formula = $rules['monthly_compensation'];
            $minimum = $this->amount($formula['minimum_msc'] ?? null, 'SSS minimum MSC');
            $maximum = $this->amount($formula['maximum_msc'] ?? null, 'SSS maximum MSC');
            $increment = $this->amount($formula['rounding_increment'] ?? null, 'SSS MSC increment');
            $offset = $this->amount($formula['rounding_offset'] ?? null, 'SSS MSC rounding offset');
            if ($increment < 1) {
                throw new DomainException('The SSS MSC rounding increment must be positive.');
            }
            $credit = min($maximum, max($minimum, intdiv($basis + $offset, $increment) * $increment));
        } else {
            $bracket = $this->findBracket($basis, $rules['brackets'] ?? [], 'SSS salary credit');
            $credit = $this->amount($bracket['salary_credit'] ?? null, 'SSS salary credit');
        }
        $boosterThreshold = $this->amount($rules['booster_threshold'] ?? '0', 'SSS booster threshold');
        $regularCredit = min($credit, $boosterThreshold);
        $boosterCredit = max(0, $credit - $boosterThreshold);

        $this->appendContributionPair(
            $lines,
            $employeeTotals,
            $employerTotals,
            'SSS',
            'SSS',
            $regularCredit,
            $this->amount($rules['employee_rate'] ?? null, 'SSS employee rate'),
            $this->amount($rules['employer_rate'] ?? null, 'SSS employer rate'),
            $input,
            $cycleType
        );
        if ($boosterCredit > 0) {
            $this->appendContributionPair(
                $lines,
                $employeeTotals,
                $employerTotals,
                'SSS_PENSION_BOOSTER',
                'SSS Pension Booster',
                $boosterCredit,
                $this->amount($rules['employee_rate'] ?? null, 'SSS employee rate'),
                $this->amount($rules['employer_rate'] ?? null, 'SSS employer rate'),
                $input,
                $cycleType
            );
        }

        $ecBracket = $this->findBracket($credit, $rules['ec_brackets'] ?? [], 'SSS EC');
        $ecMonthly = $this->amount($ecBracket['amount'] ?? null, 'SSS EC amount');
        $ecCents = $this->periodContributionCents($this->toCents($ecMonthly), 'SSS_EC', $input, $cycleType);
        $lines[] = $this->line('Employer Contribution', 'SSS_EC', 'SSS Employment Compensation', $ecCents, false);
        $employerTotals[] = $ecCents;
    }

    private function calculatePhilHealth(
        array &$lines,
        array &$employeeTotals,
        array &$employerTotals,
        array $bases,
        array $rules,
        array $input,
        string $cycleType
    ): void {
        $basis = $this->amount($bases['philhealth'] ?? null, 'PhilHealth monthly basis');
        $floor = $this->amount($rules['salary_floor'] ?? null, 'PhilHealth salary floor');
        $ceiling = $this->amount($rules['salary_ceiling'] ?? null, 'PhilHealth salary ceiling');
        $contributionBasis = min($ceiling, max($floor, $basis));
        $monthlyTotal = $this->toCents(
            $this->percentage($contributionBasis, $this->amount($rules['contribution_rate'] ?? null, 'PhilHealth rate'))
        );
        $employeeShare = $this->amount($rules['employee_share_percent'] ?? null, 'PhilHealth employee share');
        $employerShare = $this->amount($rules['employer_share_percent'] ?? null, 'PhilHealth employer share');
        $this->appendContributionPair(
            $lines,
            $employeeTotals,
            $employerTotals,
            'PHILHEALTH',
            'PhilHealth',
            $monthlyTotal,
            $employeeShare,
            $employerShare,
            $input,
            $cycleType,
            true
        );
    }

    private function calculatePagIbig(
        array &$lines,
        array &$employeeTotals,
        array &$employerTotals,
        array $bases,
        array $rules,
        array $input,
        string $cycleType
    ): void {
        $basis = $this->amount($bases['pagibig'] ?? null, 'Pag-IBIG monthly basis');
        $salaryCap = $this->amount($rules['salary_cap'] ?? null, 'Pag-IBIG salary cap');
        $fundSalary = min($basis, $salaryCap);
        $lowSalaryThreshold = $this->amount($rules['employee_low_salary_threshold'] ?? null, 'Pag-IBIG low salary threshold');
        $employeeRate = $basis <= $lowSalaryThreshold
            ? $this->amount($rules['employee_low_rate'] ?? null, 'Pag-IBIG low employee rate')
            : $this->amount($rules['employee_rate'] ?? null, 'Pag-IBIG employee rate');
        $this->appendContributionPair(
            $lines,
            $employeeTotals,
            $employerTotals,
            'PAGIBIG',
            'Pag-IBIG',
            $fundSalary,
            $employeeRate,
            $this->amount($rules['employer_rate'] ?? null, 'Pag-IBIG employer rate'),
            $input,
            $cycleType
        );
    }

    private function appendContributionPair(
        array &$lines,
        array &$employeeTotals,
        array &$employerTotals,
        string $code,
        string $description,
        int $monthlyBasisOrCents,
        int $employeeRate,
        int $employerRate,
        array $input,
        string $cycleType,
        bool $basisIsCents = false
    ): void {
        $basisCents = $basisIsCents ? $monthlyBasisOrCents : null;
        $employeeMonthly = $basisIsCents
            ? $this->toCents($this->percentage($this->fromCents($basisCents), $employeeRate))
            : $this->toCents($this->percentage($monthlyBasisOrCents, $employeeRate));
        $employerMonthly = $basisIsCents
            ? $this->toCents($this->percentage($this->fromCents($basisCents), $employerRate))
            : $this->toCents($this->percentage($monthlyBasisOrCents, $employerRate));

        $employeeCents = $this->periodContributionCents($employeeMonthly, $code, $input, $cycleType);
        $employerCode = $code . '_EMPLOYER';
        $employerCents = $this->periodContributionCents($employerMonthly, $employerCode, $input, $cycleType);
        $lines[] = $this->line('Contribution', $code, $description, $employeeCents, false);
        $lines[] = $this->line('Employer Contribution', $employerCode, $description . ' employer share', $employerCents, false);
        $employeeTotals[] = $employeeCents;
        $employerTotals[] = $employerCents;
    }

    private function periodContributionCents(int $monthlyCents, string $code, array $input, string $cycleType): int
    {
        if ($cycleType === 'Monthly') {
            return $monthlyCents;
        }

        $runNumber = $input['semi_monthly_run_number'];
        if ($runNumber === 1) {
            return $this->divideHalfUp($monthlyCents, 2);
        }

        $prior = $input['prior_month_contributions'][$code] ?? null;
        return $monthlyCents - $this->toCents($this->amount($prior ?? '0', 'Prior contribution'));
    }

    private function calculateTax(int $taxableCents, array $rules): int
    {
        $bracket = $this->findBracket($this->fromCents($taxableCents), $rules['brackets'] ?? [], 'withholding tax');
        $thresholdCents = $this->toCents($this->amount($bracket['from'] ?? null, 'Tax bracket lower bound'));
        $fixedCents = $this->toCents($this->amount($bracket['fixed'] ?? '0', 'Tax bracket fixed amount'));
        $rate = $this->amount($bracket['rate'] ?? null, 'Tax bracket rate');
        $excessCents = max(0, $taxableCents - $thresholdCents);
        $variableCents = $this->toCents($this->percentage($this->fromCents($excessCents), $rate));

        return $fixedCents + $variableCents;
    }

    private function appendInputLines(array &$lines, mixed $items, string $type): int
    {
        if (!is_array($items)) {
            throw new InvalidArgumentException('Payroll line items must be a list.');
        }

        $total = 0;
        foreach ($items as $item) {
            if (!is_array($item) || !is_string($item['code'] ?? null) || trim($item['code']) === '') {
                throw new InvalidArgumentException('Each payroll line item requires a code.');
            }
            $amount = $this->amount($item['amount'] ?? null, 'Payroll line amount');
            $cents = $this->toCents($amount);
            $taxable = $type === 'Earning' && ($item['taxable'] ?? false) === true;
            $taxableAmount = $type === 'Earning'
                ? $this->amount($item['taxable_amount'] ?? ($taxable ? $item['amount'] : '0'), 'Taxable line amount')
                : 0;
            if ($taxableAmount < 0 || $taxableAmount > $amount) {
                throw new InvalidArgumentException('Taxable earning amounts must be between zero and the earning amount.');
            }
            $lines[] = $this->line(
                $type,
                trim($item['code']),
                is_string($item['description'] ?? null) ? trim($item['description']) : trim($item['code']),
                $cents,
                $taxableAmount > 0,
                $item['source_type'] ?? null,
                $item['source_id'] ?? null,
                $this->toCents($taxableAmount)
            );
            $total += $cents;
        }

        return $total;
    }

    private function findBracket(int $value, mixed $brackets, string $label): array
    {
        if (!is_array($brackets) || $brackets === []) {
            throw new DomainException('The approved ' . $label . ' rate table is empty.');
        }

        foreach ($brackets as $bracket) {
            if (!is_array($bracket)) {
                continue;
            }
            $from = $this->amount($bracket['from'] ?? null, $label . ' lower bound');
            $to = ($bracket['to'] ?? null) === null || ($bracket['to'] ?? '') === ''
                ? null
                : $this->amount($bracket['to'], $label . ' upper bound');
            if ($value >= $from && ($to === null || $value < $to)) {
                return $bracket;
            }
        }

        throw new DomainException('The approved ' . $label . ' rate table does not cover the supplied basis.');
    }

    private function line(
        string $type,
        string $code,
        string $description,
        int $amountCents,
        bool $taxable,
        mixed $sourceType = null,
        mixed $sourceId = null,
        ?int $taxableAmountCents = null
    ): array {
        return [
            'item_type' => $type,
            'item_code' => $code,
            'description' => $description,
            'amount' => $this->formatCents($amountCents),
            'taxable' => $taxable,
            'taxable_amount' => $this->formatCents($taxableAmountCents ?? ($taxable ? $amountCents : 0)),
            'source_type' => is_string($sourceType) ? $sourceType : null,
            'source_id' => is_string($sourceId) || is_int($sourceId) ? (string) $sourceId : null,
        ];
    }

    private function sumLineCents(array $lines, array $types): int
    {
        $total = 0;
        foreach ($lines as $line) {
            if (in_array($line['item_type'], $types, true)) {
                $total += $this->toCents($this->amount($line['amount'], 'Calculated line amount'));
            }
        }
        return $total;
    }

    private function sumTaxableEarningsCents(array $lines): int
    {
        $total = 0;
        foreach ($lines as $line) {
            if ($line['item_type'] === 'Earning' && $line['taxable']) {
                $total += $this->toCents($this->amount($line['taxable_amount'] ?? $line['amount'], 'Calculated taxable earning'));
            }
        }
        return $total;
    }

    private function sumTaxableReducingDeductions(mixed $items): int
    {
        if (!is_array($items)) {
            throw new InvalidArgumentException('Payroll line items must be a list.');
        }

        $total = 0;
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('Each payroll line item must be an object.');
            }
            if (array_key_exists('reduces_taxable_compensation', $item)
                && !is_bool($item['reduces_taxable_compensation'])
            ) {
                throw new InvalidArgumentException('Taxable-compensation deduction flags must be boolean.');
            }
            if (($item['reduces_taxable_compensation'] ?? false) === true) {
                $amount = $this->amount($item['amount'] ?? null, 'Taxable compensation deduction');
                if ($amount < 0) {
                    throw new InvalidArgumentException('Taxable compensation deductions cannot be negative.');
                }
                $total += $this->toCents($amount);
            }
        }
        return $total;
    }

    private function amount(mixed $value, string $label): int
    {
        if (!is_string($value) && !is_int($value)) {
            throw new InvalidArgumentException($label . ' must be a decimal string or integer.');
        }
        $text = trim((string) $value);
        if (!preg_match('/^-?\d+(?:\.\d{1,4})?$/', $text)) {
            throw new InvalidArgumentException($label . ' must have at most four decimal places.');
        }

        $negative = str_starts_with($text, '-');
        if ($negative) {
            $text = substr($text, 1);
        }
        [$whole, $fraction] = array_pad(explode('.', $text, 2), 2, '');
        $fraction = str_pad($fraction, 4, '0');
        $units = ((int) $whole * self::SCALE) + (int) $fraction;
        return $negative ? -$units : $units;
    }

    private function percentage(int $amountUnits, int $percentageUnits): int
    {
        return $this->divideHalfUp($amountUnits * $percentageUnits, 100 * self::SCALE);
    }

    private function toCents(int $amountUnits): int
    {
        return $this->divideHalfUp($amountUnits, 100);
    }

    private function fromCents(int $cents): int
    {
        return $cents * 100;
    }

    private function divideHalfUp(int $numerator, int $denominator): int
    {
        if ($denominator < 1) {
            throw new InvalidArgumentException('A positive divisor is required.');
        }
        $sign = $numerator < 0 ? -1 : 1;
        $absolute = abs($numerator);
        return $sign * intdiv($absolute + intdiv($denominator, 2), $denominator);
    }

    private function formatCents(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $absolute = abs($cents);
        return $sign . intdiv($absolute, 100) . '.' . str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }

    private function formatUnits(int $units): string
    {
        $sign = $units < 0 ? '-' : '';
        $absolute = abs($units);
        return $sign . intdiv($absolute, self::SCALE) . '.' . str_pad((string) ($absolute % self::SCALE), 4, '0', STR_PAD_LEFT);
    }

    private function taxRulesForCycle(array $rates, string $cycleType): array
    {
        $kind = $cycleType === 'Monthly' ? 'tax_monthly' : 'tax_semi_monthly';
        $rules = $rates[$kind]['rules'] ?? $rates[$kind] ?? null;
        if (!is_array($rules)) {
            $tax = $rates['tax'] ?? null;
            if (is_array($tax)) {
                $rules = $tax[$cycleType] ?? null;
                if (!is_array($rules) && is_array($tax['brackets'] ?? null)) {
                    $rules = ['brackets' => $tax['brackets']];
                }
            }
        }
        if (!is_array($rules) || !is_array($rules['brackets'] ?? null)) {
            throw new DomainException('An approved ' . strtolower($cycleType) . ' withholding tax table is required.');
        }
        $annualBenefitCap = $rates['tax']['annual_benefit_exemption_cap'] ?? null;
        if ($annualBenefitCap !== null && !array_key_exists('annual_benefit_exemption_cap', $rules)) {
            $rules['annual_benefit_exemption_cap'] = $annualBenefitCap;
        }
        return $rules;
    }

    private function applyTaxExemptions(mixed $items, array $input, array $taxRules): array
    {
        if (!is_array($items)) {
            throw new InvalidArgumentException('Payroll line items must be a list.');
        }
        $benefitCap = $taxRules['annual_benefit_exemption_cap'] ?? '0';
        $remainingBenefitExemption = max(
            0,
            $this->amount($benefitCap, 'Annual benefits exemption cap')
                - $this->amount($input['prior_year_to_date_exempt_benefits'] ?? '0', 'Prior exempt benefits')
        );
        foreach ($items as &$item) {
            if (!is_array($item) || (!is_string($item['amount'] ?? null) && !is_int($item['amount'] ?? null))) {
                continue;
            }
            $amount = max(0, $this->amount($item['amount'], 'Payroll earning'));
            $taxableAmount = ($item['taxable'] ?? false) === true ? $amount : 0;
            if ($taxableAmount > 0 && ($item['exemption_category'] ?? null) === '13th_month_and_other_benefits') {
                $exempt = min($taxableAmount, $remainingBenefitExemption);
                $taxableAmount -= $exempt;
                $remainingBenefitExemption -= $exempt;
            }
            if ($taxableAmount > 0 && array_key_exists('exemption_cap', $item) && $item['exemption_cap'] !== null) {
                $cap = $this->amount($item['exemption_cap'], 'Earning exemption cap');
                $used = $this->amount($item['exemption_used_year_to_date'] ?? '0', 'Prior earning exemption');
                $taxableAmount -= min($taxableAmount, max(0, $cap - $used));
            }
            $item['taxable_amount'] = $this->formatUnits($taxableAmount);
        }
        unset($item);
        return $items;
    }
}
