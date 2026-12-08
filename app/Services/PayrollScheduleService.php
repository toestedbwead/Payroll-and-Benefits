<?php

require_once __DIR__ . '/PayrollDevelopmentDefaults.php';

final class PayrollScheduleService
{
    public function periods(
        string $cycleType,
        int $year,
        int $month,
        array $nonBankingDays = [],
        ?array $scheduleRules = null
    ): array
    {
        if (!in_array($cycleType, ['Semi-Monthly', 'Monthly'], true) || !checkdate($month, 1, $year)) {
            throw new InvalidArgumentException('Choose a supported payroll cycle and month.');
        }

        $monthStart = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
        $monthEnd = $monthStart->modify('last day of this month');
        $nonBanking = array_fill_keys($nonBankingDays, true);
        $scheduleRules ??= PayrollDevelopmentDefaults::settings()['schedules'];
        if ($cycleType === 'Monthly'
            && ($scheduleRules['monthly_requires_legal_approval'] ?? false)
            && (!is_string($scheduleRules['monthly_legal_approval_reference'] ?? null)
                || trim($scheduleRules['monthly_legal_approval_reference']) === '')
        ) {
            throw new DomainException('Monthly payroll requires a Legal approval reference.');
        }
        $cycleKey = $cycleType === 'Monthly' ? 'monthly' : 'semi_monthly';
        $cycleDefinitions = $scheduleRules[$cycleKey] ?? null;
        if (!is_array($cycleDefinitions) || $cycleDefinitions === []) {
            throw new DomainException('The selected payroll cycle has no period schedule configured.');
        }

        $definitions = [];
        foreach ($cycleDefinitions as $definition) {
            if (!is_array($definition)) {
                throw new DomainException('A payroll period schedule is invalid.');
            }
            $period = [
                'period_start' => $this->resolveDate($definition['period_start'] ?? null, $monthStart),
                'period_end' => $this->resolveDate($definition['period_end'] ?? null, $monthStart),
                'cutoff_start' => $this->resolveDate($definition['cutoff_start'] ?? null, $monthStart),
                'cutoff_end' => $this->resolveDate($definition['cutoff_end'] ?? null, $monthStart),
                'pay_date' => $this->resolveDate($definition['payday'] ?? null, $monthStart),
            ];
            if ($period['period_start'] > $period['period_end'] || $period['cutoff_start'] > $period['cutoff_end']) {
                throw new DomainException('Payroll period and cutoff ranges must be ordered.');
            }
            $definitions[] = $period;
        }

        return array_map(function (array $period) use ($nonBanking, $scheduleRules): array {
            $payDate = $period['pay_date'];
            if (($scheduleRules['pay_on_preceding_banking_day'] ?? true) === true) {
                $payDate = $this->precedingBankingDay($payDate, $nonBanking);
            }
            return [
                'period_start' => $period['period_start']->format('Y-m-d'),
                'period_end' => $period['period_end']->format('Y-m-d'),
                'cutoff_start' => $period['cutoff_start']->format('Y-m-d'),
                'cutoff_end' => $period['cutoff_end']->format('Y-m-d'),
                'pay_date' => $payDate->format('Y-m-d'),
            ];
        }, $definitions);
    }

    private function resolveDate(mixed $token, DateTimeImmutable $monthStart): DateTimeImmutable
    {
        if (!is_string($token)) {
            throw new DomainException('Payroll schedule dates must be strings.');
        }
        $monthEnd = $monthStart->modify('last day of this month');
        if ($token === 'last') {
            return $monthEnd;
        }
        if (preg_match('/^previous:(\d{1,2})$/', $token, $matches) === 1) {
            $previousStart = $monthStart->modify('-1 month');
            $day = (int) $matches[1];
            if ($day < 1 || $day > (int) $previousStart->modify('last day of this month')->format('j')) {
                throw new DomainException('A prior-month cutoff day is invalid.');
            }
            return $previousStart->setDate(
                (int) $previousStart->format('Y'),
                (int) $previousStart->format('n'),
                $day
            );
        }
        if (preg_match('/^\d{1,2}$/', $token) !== 1) {
            throw new DomainException('A payroll schedule date token is invalid.');
        }
        $day = (int) $token;
        $maximum = (int) $monthEnd->format('j');
        if ($day < 1 || $day > $maximum) {
            throw new DomainException('A payroll schedule day is outside the month.');
        }
        return $monthStart->setDate(
            (int) $monthStart->format('Y'),
            (int) $monthStart->format('n'),
            $day
        );
    }

    private function precedingBankingDay(DateTimeImmutable $date, array $nonBankingDays): DateTimeImmutable
    {
        for ($daysBack = 0; $daysBack <= 14; $daysBack++) {
            $candidate = $date->modify('-' . $daysBack . ' days');
            $weekday = (int) $candidate->format('N');
            if ($weekday < 6 && !isset($nonBankingDays[$candidate->format('Y-m-d')])) {
                return $candidate;
            }
        }

        throw new DomainException('No banking day was found in the preceding two weeks.');
    }
}
