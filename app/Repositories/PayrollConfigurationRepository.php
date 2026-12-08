<?php

require_once __DIR__ . '/../Services/PayrollDevelopmentDefaults.php';
require_once __DIR__ . '/../Services/PayrollProductionReadiness.php';

final class PayrollConfigurationRepository
{
    public function __construct(private PDO $connection)
    {
    }

    public function ensureDevelopmentDefaults(int $actorId): void
    {
        if ($actorId < 1) {
            throw new InvalidArgumentException('A valid settings actor is required.');
        }

        $this->connection->beginTransaction();
        try {
            $groupId = $this->ensureDefaultGroup($actorId);
            $this->ensurePolicyVersion($groupId, $actorId);
            $this->ensureWorkSchedule($groupId, $actorId);
            $this->ensureEarningTypes($actorId);
            $this->ensureRateVersions($actorId);
            $this->ensureHolidayCalendars($actorId);
            $this->connection->commit();
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    public function getDevelopmentConfiguration(): array
    {
        $group = $this->connection->query(
            "SELECT id, group_name, cycle_type, day_divisor, is_active
             FROM payroll_groups WHERE group_name = 'Default' ORDER BY id LIMIT 1"
        )->fetch();
        $rates = $this->connection->query(
            "SELECT v.id, v.rate_kind, v.version_number, v.effective_from, v.effective_to,
                    v.status, v.issuance_reference, v.approved_by, v.approved_at, r.rule_definition
             FROM payroll_rate_versions v
             LEFT JOIN payroll_rate_rules r
               ON r.rate_version_id = v.id AND r.rule_key = 'rules'
             ORDER BY v.rate_kind, v.version_number"
        )->fetchAll();
        foreach ($rates as &$rate) {
            $decoded = json_decode((string) ($rate['rule_definition'] ?? ''), true);
            $rate['rules'] = is_array($decoded) ? $decoded : [];
            unset($rate['rule_definition']);
        }
        unset($rate);

        $schedules = $this->connection->query(
            "SELECT id, pay_group_id, schedule_name, version_number, effective_from,
                    effective_to, workdays_json, hours_per_day, daily_rate_divisor,
                    overtime_eligible_by_default, status, source_reference, approved_by, approved_at
             FROM payroll_work_schedules
             ORDER BY pay_group_id, schedule_name, version_number"
        )->fetchAll();
        foreach ($schedules as &$schedule) {
            $days = json_decode((string) $schedule['workdays_json'], true);
            $schedule['workdays'] = is_array($days) ? $days : [];
            unset($schedule['workdays_json']);
        }
        unset($schedule);

        $earningTypeVersions = $this->connection->query(
            'SELECT id, item_code, version_number, effective_from, effective_to, display_name,
                    taxable, exemption_type, exemption_cap, include_in_sss_base,
                    include_in_philhealth_base, include_in_pagibig_base, is_active,
                    classification_status, source_reference, approved_by, approved_at
             FROM payroll_earning_type_versions
             ORDER BY item_code, effective_from, version_number'
        )->fetchAll();
        foreach ($earningTypeVersions as &$earningType) {
            foreach (['taxable', 'include_in_sss_base', 'include_in_philhealth_base', 'include_in_pagibig_base', 'is_active'] as $flag) {
                if ($earningType[$flag] !== null) {
                    $earningType[$flag] = filter_var($earningType[$flag], FILTER_VALIDATE_BOOLEAN);
                }
            }
        }
        unset($earningType);
        $earningTypes = $this->latestApplicableEarningTypes($earningTypeVersions, date('Y-m-d'));
        $holidayCalendars = $this->connection->query(
            'SELECT id, calendar_year, version_number, effective_from, effective_to, status,
                    source_reference, approved_by, approved_at
             FROM payroll_holiday_calendar_versions
             ORDER BY calendar_year DESC, version_number DESC'
        )->fetchAll();
        $holidayRows = $this->connection->query(
            'SELECT calendar_version_id, holiday_date, holiday_name, holiday_type, is_banking_day
             FROM payroll_holidays ORDER BY holiday_date, holiday_name'
        )->fetchAll();
        $holidaysByCalendar = [];
        foreach ($holidayRows as $holiday) {
            $holidaysByCalendar[(int) $holiday['calendar_version_id']][] = $holiday;
        }
        foreach ($holidayCalendars as &$calendar) {
            $calendar['holidays'] = $holidaysByCalendar[(int) $calendar['id']] ?? [];
        }
        unset($calendar);
        $policyStatement = $this->connection->prepare(
            'SELECT policy_json, status, version_number, effective_from, policy_reference,
                    approved_by, approved_at
             FROM payroll_group_policy_versions
             WHERE pay_group_id = :group_id
             ORDER BY version_number DESC'
        );
        $policy = null;
        $policies = [];
        if ($group !== false) {
            $policyStatement->execute(['group_id' => (int) $group['id']]);
            foreach ($policyStatement->fetchAll() as $policyRow) {
                $decodedPolicy = json_decode((string) $policyRow['policy_json'], true);
                $policyRow['policy'] = is_array($decodedPolicy) ? $decodedPolicy : [];
                unset($policyRow['policy_json']);
                $policies[] = $policyRow;
            }
            $policy = $policies[0] ?? null;
        }

        return [
            'defaultGroup' => $group === false ? null : $group,
            'rates' => $rates,
            'schedules' => $schedules,
            'earningTypes' => $earningTypes,
            'earningTypeVersions' => $earningTypeVersions,
            'holidayCalendars' => $holidayCalendars,
            'policyVersion' => $policy,
            'policyVersions' => $policies,
            'defaults' => PayrollDevelopmentDefaults::settings(),
            'draftCalculationRates' => PayrollDevelopmentDefaults::rates(),
            'productionReadiness' => PayrollProductionReadiness::assess([
                'rates' => $rates,
                'schedules' => $schedules,
                'earningTypes' => $earningTypes,
                'earningTypeVersions' => $earningTypeVersions,
                'holidayCalendars' => $holidayCalendars,
                'policyVersion' => $policy,
                'policyVersions' => $policies,
            ], date('Y-m-d')),
        ];
    }

    public function getDevelopmentRates(): array
    {
        $configuration = $this->getDevelopmentConfiguration();
        $rates = [];
        foreach ($configuration['rates'] as $rate) {
            $kind = (string) $rate['rate_kind'];
            $rules = $rate['rules'];
            if (in_array($kind, ['sss', 'philhealth', 'pagibig'], true)) {
                $rates[$kind] = $rules;
            } elseif ($kind === 'tax_semi_monthly') {
                $rates['tax']['Semi-Monthly'] = $rules;
            } elseif ($kind === 'tax_monthly') {
                $rates['tax']['Monthly'] = $rules;
            } elseif ($kind === 'tax_annual') {
                $rates['tax']['Annual'] = $rules;
                $rates['tax']['annual_benefit_exemption_cap'] = $rules['annual_benefit_exemption_cap'] ?? '90000';
                $rates['tax_annual']['rules'] = $rules;
            }
        }
        return $rates;
    }

    public function assertProductionReady(string $effectiveDate, int $unconvertedRecords = 0): void
    {
        PayrollProductionReadiness::assertReady($this->getDevelopmentConfiguration(), $effectiveDate, $unconvertedRecords);
    }

    public function assertPeriodProductionReady(string $effectiveDate, string $periodStart, string $periodEnd): void
    {
        require_once __DIR__ . '/PayrollSourceConversionRepository.php';
        $unconverted = (new PayrollSourceConversionRepository($this->connection))
            ->countUnconvertedRecords($periodStart, $periodEnd);
        $this->assertProductionReady($effectiveDate, $unconverted);
    }

    public function savePolicyDraft(array $policy, int $actorId): void
    {
        $this->validatePolicy($policy);
        $group = $this->connection->query(
            "SELECT id FROM payroll_groups WHERE group_name = 'Default' ORDER BY id LIMIT 1"
        )->fetchColumn();
        if ($group === false) {
            throw new RuntimeException('The default pay group has not been initialized.');
        }
        $groupId = (int) $group;

        $this->connection->beginTransaction();
        try {
            $nextVersion = $this->nextVersion(
                'SELECT COALESCE(MAX(version_number), 0) + 1
                 FROM payroll_group_policy_versions WHERE pay_group_id = :group_id',
                ['group_id' => $groupId]
            );
            $policyInsert = $this->connection->prepare(
                "INSERT INTO payroll_group_policy_versions
                    (pay_group_id, version_number, effective_from, status, policy_json,
                     policy_reference, created_by)
                 VALUES (:group_id, :version, :effective_from, 'Draft', :policy_json,
                         'Development policy draft; company approval required before live payroll', :created_by)"
            );
            $policyInsert->execute([
                'group_id' => $groupId,
                'version' => $nextVersion,
                'effective_from' => $policy['effective_from'],
                'policy_json' => json_encode($policy, JSON_THROW_ON_ERROR),
                'created_by' => $actorId,
            ]);

            $work = $policy['work'];
            $scheduleVersion = $this->nextVersion(
                'SELECT COALESCE(MAX(version_number), 0) + 1
                 FROM payroll_work_schedules
                 WHERE pay_group_id = :group_id AND schedule_name = :schedule_name',
                ['group_id' => $groupId, 'schedule_name' => 'Standard weekday']
            );
            $scheduleInsert = $this->connection->prepare(
                "INSERT INTO payroll_work_schedules
                    (pay_group_id, schedule_name, version_number, effective_from, workdays_json,
                     hours_per_day, daily_rate_divisor, overtime_eligible_by_default, status,
                     source_reference, created_by)
                 VALUES (:group_id, 'Standard weekday', :version, :effective_from, :workdays_json,
                         :hours_per_day, :daily_rate_divisor, :overtime_eligible, 'Draft',
                         'Development policy draft; company approval required before live payroll', :created_by)"
            );
            $scheduleInsert->execute([
                'group_id' => $groupId,
                'version' => $scheduleVersion,
                'effective_from' => $policy['effective_from'],
                'workdays_json' => json_encode($work['workdays'], JSON_THROW_ON_ERROR),
                'hours_per_day' => $work['hours_per_day'],
                'daily_rate_divisor' => $work['daily_rate_divisor'],
                'overtime_eligible' => $work['overtime_eligible_by_default'] ? 1 : 0,
                'created_by' => $actorId,
            ]);
            $this->connection->prepare(
                "UPDATE payroll_groups SET cycle_type = :cycle_type, day_divisor = :day_divisor
                 WHERE id = :group_id"
            )->execute([
                'cycle_type' => $policy['frequency'] === 'monthly' ? 'Monthly' : 'Semi-Monthly',
                'day_divisor' => $work['daily_rate_divisor'],
                'group_id' => $groupId,
            ]);
            $this->saveEarningTypes(
                $policy['earnings'],
                $actorId,
                $policy['effective_from'],
                'User-provided development defaults; approval required before live payroll'
            );
            $this->connection->commit();
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    public function saveRateDraft(string $kind, string $effectiveFrom, string $reference, array $rules, int $actorId): void
    {
        $defaults = PayrollDevelopmentDefaults::rates();
        if (!isset($defaults[$kind])) {
            throw new InvalidArgumentException('Choose a supported statutory rate table.');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $effectiveFrom)
            || !checkdate((int) substr($effectiveFrom, 5, 2), (int) substr($effectiveFrom, 8, 2), (int) substr($effectiveFrom, 0, 4))
        ) {
            throw new InvalidArgumentException('Enter a valid effective date.');
        }
        if (trim($reference) === '' || strlen($reference) > 255) {
            throw new InvalidArgumentException('Enter a source reference for this rate table.');
        }
        $this->validateRateRules($kind, $rules);

        $this->connection->beginTransaction();
        try {
            $version = $this->nextVersion(
                'SELECT COALESCE(MAX(version_number), 0) + 1
                 FROM payroll_rate_versions WHERE rate_kind = :rate_kind',
                ['rate_kind' => $kind]
            );
            $rateId = $this->insertAndGetId(
                "INSERT INTO payroll_rate_versions
                    (rate_kind, version_number, effective_from, status, issuance_reference, created_by)
                 VALUES (:rate_kind, :version, :effective_from, 'Draft', :reference, :created_by)",
                [
                    'rate_kind' => $kind,
                    'version' => $version,
                    'effective_from' => $effectiveFrom,
                    'reference' => $reference,
                    'created_by' => $actorId,
                ]
            );
            $insertRule = $this->connection->prepare(
                'INSERT INTO payroll_rate_rules (rate_version_id, rule_key, rule_definition)
                 VALUES (:rate_version_id, \'rules\', :rule_definition)'
            );
            $insertRule->execute([
                'rate_version_id' => $rateId,
                'rule_definition' => json_encode($rules, JSON_THROW_ON_ERROR),
            ]);
            $this->connection->commit();
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    public function saveHolidayCalendarDraft(
        int $year,
        string $effectiveFrom,
        string $reference,
        array $holidays,
        int $actorId
    ): void {
        if ($year < 2020 || $year > 2100 || !$this->isValidDate($effectiveFrom)
            || (int) substr($effectiveFrom, 0, 4) !== $year
        ) {
            throw new InvalidArgumentException('Enter a valid holiday calendar year and effective date.');
        }
        if (trim($reference) === '' || strlen($reference) > 255 || $holidays === []) {
            throw new InvalidArgumentException('A source reference and at least one holiday are required.');
        }
        foreach ($holidays as $holiday) {
            if (!is_array($holiday)
                || !is_string($holiday['date'] ?? null)
                || !$this->isValidDate($holiday['date'])
                || (int) substr($holiday['date'], 0, 4) !== $year
                || !is_string($holiday['name'] ?? null)
                || trim($holiday['name']) === ''
                || strlen($holiday['name']) > 160
                || !in_array($holiday['type'] ?? null, ['Regular', 'Special Non-Working', 'Special Working'], true)
                || !is_bool($holiday['is_banking_day'] ?? null)
            ) {
                throw new InvalidArgumentException('Each holiday needs a date, name, classification, and banking-day flag.');
            }
        }

        $this->connection->beginTransaction();
        try {
            $version = $this->nextVersion(
                'SELECT COALESCE(MAX(version_number), 0) + 1
                 FROM payroll_holiday_calendar_versions WHERE calendar_year = :calendar_year',
                ['calendar_year' => $year]
            );
            $calendarId = $this->insertAndGetId(
                "INSERT INTO payroll_holiday_calendar_versions
                    (calendar_year, version_number, effective_from, status, source_reference, created_by)
                 VALUES (:calendar_year, :version, :effective_from, 'Draft', :source_reference, :created_by)",
                [
                    'calendar_year' => $year,
                    'version' => $version,
                    'effective_from' => $effectiveFrom,
                    'source_reference' => $reference,
                    'created_by' => $actorId,
                ]
            );
            $insertHoliday = $this->connection->prepare(
                'INSERT INTO payroll_holidays
                    (calendar_version_id, holiday_date, holiday_name, holiday_type, is_banking_day)
                 VALUES (:calendar_id, :holiday_date, :holiday_name, :holiday_type, :is_banking_day)'
            );
            foreach ($holidays as $holiday) {
                $insertHoliday->execute([
                    'calendar_id' => $calendarId,
                    'holiday_date' => $holiday['date'],
                    'holiday_name' => trim($holiday['name']),
                    'holiday_type' => $holiday['type'],
                    'is_banking_day' => $holiday['is_banking_day'] ? 1 : 0,
                ]);
            }
            $this->connection->commit();
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    private function ensureDefaultGroup(int $actorId): int
    {
        $existing = $this->connection->prepare(
            "SELECT id FROM payroll_groups WHERE group_name = 'Default' ORDER BY id LIMIT 1"
        );
        $existing->execute();
        $id = $existing->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }

        $dayDivisor = PayrollDevelopmentDefaults::settings()['work']['daily_rate_divisor'];
        $id = $this->insertAndGetId(
            "INSERT INTO payroll_groups (group_name, cycle_type, day_divisor, created_by)
             VALUES ('Default', 'Semi-Monthly', :day_divisor, :created_by)",
            ['day_divisor' => $dayDivisor, 'created_by' => $actorId]
        );
        return (int) $id;
    }

    private function ensurePolicyVersion(int $groupId, int $actorId): void
    {
        $find = $this->connection->prepare(
            'SELECT 1 FROM payroll_group_policy_versions
             WHERE pay_group_id = :group_id AND version_number = 1'
        );
        $find->execute(['group_id' => $groupId]);
        if ($find->fetchColumn() !== false) {
            return;
        }

        $statement = $this->connection->prepare(
            "INSERT INTO payroll_group_policy_versions
                (pay_group_id, version_number, effective_from, status, policy_json,
                 policy_reference, created_by)
             VALUES (:group_id, 1, '2026-01-01', 'Draft', :policy_json, :policy_reference, :created_by)"
        );
        $statement->execute([
            'group_id' => $groupId,
            'policy_json' => json_encode(PayrollDevelopmentDefaults::settings(), JSON_THROW_ON_ERROR),
            'policy_reference' => 'Development defaults; company approval required before live payroll',
            'created_by' => $actorId,
        ]);
    }

    private function ensureWorkSchedule(int $groupId, int $actorId): void
    {
        $find = $this->connection->prepare(
            "SELECT 1 FROM payroll_work_schedules
             WHERE pay_group_id = :group_id AND schedule_name = 'Standard weekday' AND version_number = 1"
        );
        $find->execute(['group_id' => $groupId]);
        if ($find->fetchColumn() !== false) {
            return;
        }

        $work = PayrollDevelopmentDefaults::settings()['work'];
        $statement = $this->connection->prepare(
            "INSERT INTO payroll_work_schedules
                (pay_group_id, schedule_name, version_number, effective_from, workdays_json,
                 hours_per_day, daily_rate_divisor, overtime_eligible_by_default, status,
                 source_reference, created_by)
             VALUES
                (:group_id, 'Standard weekday', 1, '2026-01-01', :workdays_json,
                 :hours_per_day, :daily_rate_divisor, 1, 'Draft', :source_reference, :created_by)"
        );
        $statement->execute([
            'group_id' => $groupId,
            'workdays_json' => json_encode($work['workdays'], JSON_THROW_ON_ERROR),
            'hours_per_day' => $work['hours_per_day'],
            'daily_rate_divisor' => $work['daily_rate_divisor'],
            'source_reference' => 'Development defaults; company approval required before live payroll',
            'created_by' => $actorId,
        ]);
    }

    private function ensureEarningTypes(int $actorId): void
    {
        $defaults = PayrollDevelopmentDefaults::settings();
        $this->saveEarningTypes(
            $defaults['earnings'],
            $actorId,
            $defaults['effective_from'],
            'User-provided development defaults; approval required before live payroll'
        );
    }

    private function ensureRateVersions(int $actorId): void
    {
        $defaults = PayrollDevelopmentDefaults::rateVersions();
        $find = $this->connection->prepare(
            'SELECT id FROM payroll_rate_versions
             WHERE rate_kind = :rate_kind AND effective_from = :effective_from
             ORDER BY version_number LIMIT 1'
        );
        $ruleInsert = $this->connection->prepare(
            'INSERT INTO payroll_rate_rules (rate_version_id, rule_key, rule_definition)
             VALUES (:rate_version_id, \'rules\', :rule_definition)'
        );

        foreach ($defaults as $definition) {
            $kind = $definition['rate_kind'];
            $find->execute([
                'rate_kind' => $kind,
                'effective_from' => $definition['effective_from'],
            ]);
            if ($find->fetchColumn() !== false) {
                continue;
            }
            $version = $this->nextVersion(
                'SELECT COALESCE(MAX(version_number), 0) + 1
                 FROM payroll_rate_versions WHERE rate_kind = :rate_kind',
                ['rate_kind' => $kind]
            );
            $versionId = $this->insertAndGetId(
                "INSERT INTO payroll_rate_versions
                    (rate_kind, version_number, effective_from, status, issuance_reference, created_by)
                 VALUES (:rate_kind, :version, :effective_from, 'Draft', :issuance_reference, :created_by)",
                [
                    'rate_kind' => $kind,
                    'version' => $version,
                    'effective_from' => $definition['effective_from'],
                    'issuance_reference' => $definition['issuance_reference'],
                    'created_by' => $actorId,
                ]
            );
            $ruleInsert->execute([
                'rate_version_id' => $versionId,
                'rule_definition' => json_encode($definition['rules'], JSON_THROW_ON_ERROR),
            ]);
        }
    }

    private function ensureHolidayCalendars(int $actorId): void
    {
        $find = $this->connection->prepare(
            'SELECT id FROM payroll_holiday_calendar_versions
             WHERE calendar_year = :calendar_year AND version_number = 1'
        );
        foreach (PayrollDevelopmentDefaults::holidayCalendars() as $calendar) {
            $find->execute(['calendar_year' => $calendar['calendar_year']]);
            if ($find->fetchColumn() !== false) {
                continue;
            }
            $calendarId = $this->insertAndGetId(
                "INSERT INTO payroll_holiday_calendar_versions
                    (calendar_year, version_number, effective_from, status, source_reference, created_by)
                 VALUES (:calendar_year, 1, :effective_from, 'Draft', :source_reference, :created_by)",
                [
                    'calendar_year' => $calendar['calendar_year'],
                    'effective_from' => $calendar['effective_from'],
                    'source_reference' => $calendar['source_reference'],
                    'created_by' => $actorId,
                ]
            );
            $insertHoliday = $this->connection->prepare(
                'INSERT INTO payroll_holidays
                    (calendar_version_id, holiday_date, holiday_name, holiday_type, is_banking_day)
                 VALUES (:calendar_id, :holiday_date, :holiday_name, :holiday_type, :is_banking_day)'
            );
            foreach ($calendar['holidays'] as $holiday) {
                $insertHoliday->execute([
                    'calendar_id' => $calendarId,
                    'holiday_date' => $holiday['date'],
                    'holiday_name' => $holiday['name'],
                    'holiday_type' => $holiday['type'],
                    'is_banking_day' => $holiday['is_banking_day'] ? 1 : 0,
                ]);
            }
        }
    }

    private function saveEarningTypes(
        array $earnings,
        int $actorId,
        string $effectiveFrom,
        string $sourceReference
    ): void {
        if (!$this->isValidDate($effectiveFrom)) {
            throw new InvalidArgumentException('Enter a valid earning classification effective date.');
        }

        $driver = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME);
        $find = $this->connection->prepare(
            'SELECT display_name, taxable, exemption_type, exemption_cap,
                    include_in_sss_base, include_in_philhealth_base, include_in_pagibig_base,
                    source_reference
             FROM payroll_earning_type_versions
             WHERE item_code = :item_code AND effective_from = :effective_from
             ORDER BY version_number DESC LIMIT 1'
        );
        $insert = $this->connection->prepare(
            "INSERT INTO payroll_earning_type_versions
                (item_code, version_number, effective_from, display_name, taxable,
                 exemption_type, exemption_cap, include_in_sss_base, include_in_philhealth_base,
                 include_in_pagibig_base, is_active, classification_status, source_reference,
                 created_by, updated_by)
             VALUES
                (:item_code, :version, :effective_from, :display_name, :taxable,
                 :exemption_type, :exemption_cap, :include_in_sss_base, :include_in_philhealth_base,
                 :include_in_pagibig_base, 1, 'Draft', :source_reference, :created_by, :updated_by)"
        );

        foreach ($earnings as $code => $earning) {
            if (!is_string($code) || !preg_match('/^[A-Z][A-Z0-9_]{1,79}$/', $code) || !is_array($earning)) {
                throw new InvalidArgumentException('Each earning type needs a valid uppercase code and configuration.');
            }
            $displayName = $earning['display_name'] ?? ucwords(strtolower(str_replace('_', ' ', $code)));
            if (!is_string($displayName) || trim($displayName) === '' || strlen($displayName) > 120) {
                throw new InvalidArgumentException('Each earning type needs a display name.');
            }
            if (!is_bool($earning['taxable'] ?? null)) {
                throw new InvalidArgumentException('Each earning type must be classified as taxable or non-taxable.');
            }
            foreach (['sss', 'philhealth', 'pagibig'] as $contribution) {
                if (!is_bool($earning[$contribution] ?? null)) {
                    throw new InvalidArgumentException('Each earning type needs all contribution-base classifications.');
                }
            }

            $values = [
                'item_code' => $code,
                'effective_from' => $effectiveFrom,
                'display_name' => trim($displayName),
                'taxable' => $earning['taxable'],
                'exemption_type' => $earning['exemption_type'] ?? null,
                'exemption_cap' => $earning['exemption_cap'] ?? null,
                'include_in_sss_base' => $earning['sss'],
                'include_in_philhealth_base' => $earning['philhealth'],
                'include_in_pagibig_base' => $earning['pagibig'],
            ];
            $find->execute([
                'item_code' => $code,
                'effective_from' => $effectiveFrom,
            ]);
            $existing = $find->fetch();
            if ($existing !== false
                && $existing['display_name'] === $values['display_name']
                && (bool) $existing['taxable'] === $values['taxable']
                && $existing['exemption_type'] === $values['exemption_type']
                && (($existing['exemption_cap'] === null && $values['exemption_cap'] === null)
                    || ($existing['exemption_cap'] !== null && $values['exemption_cap'] !== null
                        && (float) $existing['exemption_cap'] === (float) $values['exemption_cap']))
                && (bool) $existing['include_in_sss_base'] === $values['include_in_sss_base']
                && (bool) $existing['include_in_philhealth_base'] === $values['include_in_philhealth_base']
                && (bool) $existing['include_in_pagibig_base'] === $values['include_in_pagibig_base']
                && $existing['source_reference'] === $sourceReference
            ) {
                continue;
            }

            $version = $this->nextVersion(
                'SELECT COALESCE(MAX(version_number), 0) + 1
                 FROM payroll_earning_type_versions WHERE item_code = :item_code',
                ['item_code' => $code]
            );
            $insert->execute([
                'item_code' => $code,
                'version' => $version,
                'effective_from' => $effectiveFrom,
                'display_name' => $values['display_name'],
                'taxable' => $driver === 'pgsql' ? $values['taxable'] : ($values['taxable'] ? 1 : 0),
                'exemption_type' => $values['exemption_type'],
                'exemption_cap' => $values['exemption_cap'],
                'include_in_sss_base' => $driver === 'pgsql' ? $values['include_in_sss_base'] : ($values['include_in_sss_base'] ? 1 : 0),
                'include_in_philhealth_base' => $driver === 'pgsql' ? $values['include_in_philhealth_base'] : ($values['include_in_philhealth_base'] ? 1 : 0),
                'include_in_pagibig_base' => $driver === 'pgsql' ? $values['include_in_pagibig_base'] : ($values['include_in_pagibig_base'] ? 1 : 0),
                'source_reference' => $sourceReference,
                'created_by' => $actorId,
                'updated_by' => $actorId,
            ]);
        }
    }

    private function latestApplicableEarningTypes(array $versions, string $effectiveDate): array
    {
        $latestByCode = [];
        foreach ($versions as $version) {
            if ($version['effective_from'] > $effectiveDate
                || ($version['effective_to'] !== null && $version['effective_to'] < $effectiveDate)
            ) {
                continue;
            }
            $code = (string) $version['item_code'];
            $current = $latestByCode[$code] ?? null;
            if ($current === null
                || $version['effective_from'] > $current['effective_from']
                || ($version['effective_from'] === $current['effective_from']
                    && (int) $version['version_number'] > (int) $current['version_number'])
            ) {
                $latestByCode[$code] = $version;
            }
        }
        return array_values($latestByCode);
    }

    private function validatePolicy(array $policy): void
        {
            if (!in_array($policy['frequency'] ?? null, ['semi_monthly', 'monthly'], true)) {
                throw new InvalidArgumentException('Payroll frequency must be semi-monthly or monthly.');
            }
            if (($policy['currency'] ?? null) !== 'PHP') {
                throw new InvalidArgumentException('Payroll currency must be PHP.');
            }
            if ($policy['frequency'] === 'monthly'
                && (!is_string($policy['schedules']['monthly_legal_approval_reference'] ?? null)
                    || trim($policy['schedules']['monthly_legal_approval_reference']) === '')
            ) {
                throw new InvalidArgumentException('Monthly payroll requires a Legal approval reference.');
            }
            $effectiveFrom = $policy['effective_from'] ?? null;
            if (!is_string($effectiveFrom)
                || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $effectiveFrom)
                || !checkdate((int) substr($effectiveFrom, 5, 2), (int) substr($effectiveFrom, 8, 2), (int) substr($effectiveFrom, 0, 4))
            ) {
                throw new InvalidArgumentException('Enter a valid policy effective date.');
            }
            $work = $policy['work'] ?? null;
            if (!is_array($work)
                || !is_array($work['workdays'] ?? null)
                || $work['workdays'] === []
                || !is_numeric($work['hours_per_day'] ?? null)
                || (float) $work['hours_per_day'] <= 0
                || !is_numeric($work['daily_rate_divisor'] ?? null)
                || (float) $work['daily_rate_divisor'] <= 0
                || !is_array($work['overtime_rates'] ?? null)
            ) {
                throw new InvalidArgumentException('The work schedule and overtime rate configuration is incomplete.');
            }
            $validDays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
            foreach ($work['workdays'] as $day) {
                if (!is_string($day) || !in_array($day, $validDays, true)) {
                    throw new InvalidArgumentException('Choose valid workdays.');
                }
            }
            if (!is_array($policy['earnings'] ?? null)) {
                throw new InvalidArgumentException('Earning type classifications are required.');
            }
        }

    private function validateRateRules(string $kind, array $rules): void
        {
            $rulesJson = json_encode($rules, JSON_THROW_ON_ERROR);
            if (strlen($rulesJson) > 100000) {
                throw new InvalidArgumentException('The rate configuration is too large.');
            }

            if (str_starts_with($kind, 'tax_')) {
                if (!is_array($rules['brackets'] ?? null) || $rules['brackets'] === []) {
                    throw new InvalidArgumentException('Tax rules must contain at least one bracket.');
                }
                foreach ($rules['brackets'] as $bracket) {
                    if (!is_array($bracket) || !is_numeric($bracket['from'] ?? null)
                        || !is_numeric($bracket['rate'] ?? null)
                        || !is_numeric($bracket['fixed'] ?? null)
                    ) {
                        throw new InvalidArgumentException('Every tax bracket needs a lower bound, fixed amount, and rate.');
                    }
                }
                return;
            }
            if ($kind === 'sss') {
                foreach (['monthly_compensation', 'employee_rate', 'employer_rate', 'booster_threshold', 'ec_brackets'] as $key) {
                    if (!array_key_exists($key, $rules)) {
                        throw new InvalidArgumentException('The SSS rules are incomplete.');
                    }
                }
                return;
            }
            $required = match ($kind) {
                'philhealth' => ['salary_floor', 'salary_ceiling', 'contribution_rate', 'employee_share_percent', 'employer_share_percent'],
                'pagibig' => ['salary_cap', 'employee_low_salary_threshold', 'employee_low_rate', 'employee_rate', 'employer_rate'],
                default => [],
            };
            foreach ($required as $key) {
                if (!is_numeric($rules[$key] ?? null)) {
                    throw new InvalidArgumentException('The ' . strtoupper($kind) . ' rules are incomplete.');
                }
            }
        }

    private function isValidDate(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1
            && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }

    private function nextVersion(string $sql, array $parameters): int
    {
        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);
        return (int) $statement->fetchColumn();
    }

    private function insertAndGetId(string $sql, array $parameters): int
    {
        if ($this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $statement = $this->connection->prepare($sql . ' RETURNING id');
            $statement->execute($parameters);
            return (int) $statement->fetchColumn();
        }
        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);
        return (int) $this->connection->lastInsertId();
    }
}
