<?php

final class PayrollProductionReadiness
{
    private const REQUIRED_RATE_KINDS = [
        'sss',
        'philhealth',
        'pagibig',
        'tax_semi_monthly',
        'tax_monthly',
        'tax_annual',
    ];

    public static function assess(array $configuration, string $effectiveDate, int $unconvertedRecords = 0): array
    {
        $blockers = [];
        foreach (self::REQUIRED_RATE_KINDS as $kind) {
            $applicable = [];
            foreach ($configuration['rates'] ?? [] as $rate) {
                if (($rate['rate_kind'] ?? null) === $kind
                    && self::isEffective($rate, $effectiveDate)
                ) {
                    $applicable[] = $rate;
                }
            }
            usort($applicable, static function (array $left, array $right): int {
                $dateComparison = strcmp((string) ($right['effective_from'] ?? ''), (string) ($left['effective_from'] ?? ''));
                return $dateComparison !== 0
                    ? $dateComparison
                    : ((int) ($right['version_number'] ?? 0) <=> (int) ($left['version_number'] ?? 0));
            });
            if ($applicable === [] || !self::isApproved($applicable[0])) {
                $blockers[] = 'No approved, effective ' . strtoupper(str_replace('_', ' ', $kind)) . ' table.';
            }
        }

        $applicablePolicies = array_values(array_filter(
            $configuration['policyVersions'] ?? [$configuration['policyVersion'] ?? []],
            static fn (mixed $policy): bool => is_array($policy) && self::isEffective($policy, $effectiveDate)
        ));
        usort($applicablePolicies, static function (array $left, array $right): int {
            $dateComparison = strcmp((string) ($right['effective_from'] ?? ''), (string) ($left['effective_from'] ?? ''));
            return $dateComparison !== 0
                ? $dateComparison
                : ((int) ($right['version_number'] ?? 0) <=> (int) ($left['version_number'] ?? 0));
        });
        $policy = $applicablePolicies[0] ?? null;
        if (!is_array($policy) || !self::isApproved($policy)) {
            $blockers[] = 'No approved, effective payroll policy.';
        } else {
            $policyData = $policy['policy'] ?? [];
            if (($policyData['currency'] ?? null) !== 'PHP'
                || !in_array($policyData['frequency'] ?? null, ['semi_monthly', 'monthly'], true)
            ) {
                $blockers[] = 'The approved payroll policy has an unsupported currency or cycle.';
            }
            if (($policyData['frequency'] ?? null) === 'monthly'
                && (!is_string($policyData['schedules']['monthly_legal_approval_reference'] ?? null)
                    || trim($policyData['schedules']['monthly_legal_approval_reference']) === '')
            ) {
                $blockers[] = 'Monthly payroll has no Legal approval reference.';
            }
        }
        $claimPolicy = $policy['policy']['claims'] ?? null;
        if (!is_array($claimPolicy)
            || !is_bool($claimPolicy['include_in_payroll'] ?? null)
            || !is_array($claimPolicy['category_mappings'] ?? null)
        ) {
            $blockers[] = 'Claims payroll treatment is unconfigured.';
        } else {
            if ($claimPolicy['category_mappings'] === []) {
                $blockers[] = 'No claim categories have approved payroll earning mappings.';
            }
            foreach ($claimPolicy['category_mappings'] as $category => $earningCode) {
                if (!is_string($earningCode) || trim($earningCode) === '') {
                    $blockers[] = 'Claim category ' . (string) $category . ' has no payroll mapping.';
                }
            }
        }

        $schedulesByGroup = [];
        foreach ($configuration['schedules'] ?? [] as $schedule) {
            if (self::isEffective($schedule, $effectiveDate)) {
                $key = (string) ($schedule['pay_group_id'] ?? '') . ':' . (string) ($schedule['schedule_name'] ?? '');
                $schedulesByGroup[$key][] = $schedule;
            }
        }
        if ($schedulesByGroup === []) {
            $blockers[] = 'No approved, effective work schedule.';
        } else {
            foreach ($schedulesByGroup as $versions) {
                usort($versions, static function (array $left, array $right): int {
                    $dateComparison = strcmp((string) ($right['effective_from'] ?? ''), (string) ($left['effective_from'] ?? ''));
                    return $dateComparison !== 0
                        ? $dateComparison
                        : ((int) ($right['version_number'] ?? 0) <=> (int) ($left['version_number'] ?? 0));
                });
                if (!self::isApproved($versions[0])) {
                    $blockers[] = 'A work schedule version is not approved.';
                }
            }
        }

        $holidayCalendars = $configuration['holidayCalendars'] ?? [];
        $year = (int) substr($effectiveDate, 0, 4);
        $applicableCalendars = [];
        foreach ($holidayCalendars as $calendar) {
            if ((int) ($calendar['calendar_year'] ?? 0) === $year
                && self::isEffective($calendar, $effectiveDate)
            ) {
                $applicableCalendars[] = $calendar;
            }
        }
        usort($applicableCalendars, static function (array $left, array $right): int {
            return (int) ($right['version_number'] ?? 0) <=> (int) ($left['version_number'] ?? 0);
        });
        $selectedCalendar = $applicableCalendars[0] ?? null;
        if (!is_array($selectedCalendar)
            || ($selectedCalendar['status'] ?? null) !== 'Approved'
            || !self::isApproved($selectedCalendar)
            || !is_array($selectedCalendar['holidays'] ?? null)
            || $selectedCalendar['holidays'] === []
        ) {
            $blockers[] = 'No approved holiday calendar for the payroll year.';
        }

        $earningVersions = $configuration['earningTypeVersions'] ?? $configuration['earningTypes'] ?? [];
        $versionsByCode = [];
        foreach ($earningVersions as $earningType) {
            if (is_array($earningType)
                && self::isEffective($earningType, $effectiveDate)
            ) {
                $versionsByCode[(string) ($earningType['item_code'] ?? '')][] = $earningType;
            }
        }
        $activeEarningTypeCount = 0;
        foreach ($versionsByCode as $versions) {
            usort($versions, static function (array $left, array $right): int {
                $dateComparison = strcmp((string) ($right['effective_from'] ?? ''), (string) ($left['effective_from'] ?? ''));
                return $dateComparison !== 0
                    ? $dateComparison
                    : ((int) ($right['version_number'] ?? 0) <=> (int) ($left['version_number'] ?? 0));
            });
            $earningType = $versions[0];
            if ((int) ($earningType['is_active'] ?? 0) !== 1) {
                continue;
            }
            $activeEarningTypeCount++;
            if (($earningType['classification_status'] ?? null) !== 'Approved'
                || !self::hasApprovalMetadata($earningType)
                || !is_string($earningType['source_reference'] ?? null)
                || trim($earningType['source_reference']) === ''
                || !is_bool($earningType['taxable'] ?? null)
                || !is_bool($earningType['include_in_sss_base'] ?? null)
                || !is_bool($earningType['include_in_philhealth_base'] ?? null)
                || !is_bool($earningType['include_in_pagibig_base'] ?? null)
            ) {
                $blockers[] = 'Earning type ' . (string) ($earningType['item_code'] ?? '(unknown)') . ' is unclassified or unapproved.';
            }
        }
        if ($activeEarningTypeCount === 0) {
            $blockers[] = 'No active earning types have been configured.';
        }

        if ($unconvertedRecords > 0) {
            $blockers[] = $unconvertedRecords . ' source record(s) remain unconverted.';
        }

        return [
            'ready' => $blockers === [],
            'blockers' => $blockers,
        ];
    }

    public static function assertReady(array $configuration, string $effectiveDate, int $unconvertedRecords = 0): void
    {
        $assessment = self::assess($configuration, $effectiveDate, $unconvertedRecords);
        if (!$assessment['ready']) {
            throw new DomainException('Production payroll is blocked: ' . implode(' ', $assessment['blockers']));
        }
    }

    private static function isEffective(array $version, string $date): bool
    {
        $from = $version['effective_from'] ?? null;
        $to = $version['effective_to'] ?? null;
        return is_string($from)
            && $from <= $date
            && ($to === null || $to === '' || (is_string($to) && $to >= $date));
    }

    private static function isApproved(array $version): bool
    {
        return ($version['status'] ?? null) === 'Approved' && self::hasApprovalMetadata($version);
    }

    private static function hasApprovalMetadata(array $version): bool
    {
        return filter_var($version['approved_by'] ?? null, FILTER_VALIDATE_INT) !== false
            && (int) ($version['approved_by'] ?? 0) > 0
            && is_string($version['approved_at'] ?? null)
            && trim($version['approved_at']) !== '';
    }
}
