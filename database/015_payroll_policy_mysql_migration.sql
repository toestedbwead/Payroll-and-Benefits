-- Apply once after 014_payroll_sources_mysql_migration.sql.
-- Adds configurable schedules, holidays, earning classifications, and source conversion tracking.

CREATE TABLE payroll_work_schedules (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    pay_group_id BIGINT UNSIGNED NOT NULL,
    schedule_name VARCHAR(120) NOT NULL,
    version_number INT UNSIGNED NOT NULL,
    effective_from DATE NOT NULL,
    effective_to DATE DEFAULT NULL,
    workdays_json LONGTEXT NOT NULL,
    hours_per_day DECIMAL(6,2) NOT NULL,
    daily_rate_divisor DECIMAL(8,4) NOT NULL,
    overtime_eligible_by_default TINYINT(1) NOT NULL DEFAULT 1,
    status VARCHAR(20) NOT NULL DEFAULT 'Draft',
    source_reference VARCHAR(255) NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    approved_at TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY payroll_schedule_version (pay_group_id, schedule_name, version_number),
    KEY payroll_schedule_effective (pay_group_id, status, effective_from, effective_to),
    CONSTRAINT payroll_schedule_dates_chk CHECK (effective_to IS NULL OR effective_from <= effective_to),
    CONSTRAINT payroll_schedule_hours_chk CHECK (hours_per_day > 0 AND daily_rate_divisor > 0),
    CONSTRAINT payroll_schedule_status_chk CHECK (status IN ('Draft', 'Approved', 'Archived')),
    CONSTRAINT payroll_schedule_group_fk FOREIGN KEY (pay_group_id) REFERENCES payroll_groups (id),
    CONSTRAINT payroll_schedule_creator_fk FOREIGN KEY (created_by) REFERENCES users (id),
    CONSTRAINT payroll_schedule_approver_fk FOREIGN KEY (approved_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_holiday_calendar_versions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    calendar_year SMALLINT UNSIGNED NOT NULL,
    version_number INT UNSIGNED NOT NULL,
    effective_from DATE NOT NULL,
    effective_to DATE DEFAULT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Draft',
    source_reference VARCHAR(255) NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    approved_at TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY payroll_holiday_version (calendar_year, version_number),
    KEY payroll_holiday_calendar_effective (status, effective_from, effective_to),
    CONSTRAINT payroll_holiday_version_dates_chk CHECK (effective_to IS NULL OR effective_from <= effective_to),
    CONSTRAINT payroll_holiday_version_status_chk CHECK (status IN ('Draft', 'Approved', 'Archived')),
    CONSTRAINT payroll_holiday_version_creator_fk FOREIGN KEY (created_by) REFERENCES users (id),
    CONSTRAINT payroll_holiday_version_approver_fk FOREIGN KEY (approved_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_holidays (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    calendar_version_id BIGINT UNSIGNED NOT NULL,
    holiday_date DATE NOT NULL,
    holiday_name VARCHAR(160) NOT NULL,
    holiday_type VARCHAR(32) NOT NULL,
    is_banking_day TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE KEY payroll_holiday_date_unique (calendar_version_id, holiday_date, holiday_type),
    CONSTRAINT payroll_holiday_type_chk CHECK (holiday_type IN ('Regular', 'Special Non-Working', 'Special Working')),
    CONSTRAINT payroll_holiday_calendar_fk FOREIGN KEY (calendar_version_id)
        REFERENCES payroll_holiday_calendar_versions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_earning_types (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    item_code VARCHAR(80) NOT NULL,
    display_name VARCHAR(120) NOT NULL,
    taxable TINYINT(1) NOT NULL,
    exemption_type VARCHAR(80) DEFAULT NULL,
    exemption_cap DECIMAL(14,2) DEFAULT NULL,
    include_in_sss_base TINYINT(1) DEFAULT NULL,
    include_in_philhealth_base TINYINT(1) DEFAULT NULL,
    include_in_pagibig_base TINYINT(1) DEFAULT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    classification_status VARCHAR(20) NOT NULL DEFAULT 'Draft',
    approved_by BIGINT UNSIGNED DEFAULT NULL,
    approved_at TIMESTAMP NULL DEFAULT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    updated_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY payroll_earning_type_code (item_code),
    CONSTRAINT payroll_earning_exemption_cap_chk CHECK (exemption_cap IS NULL OR exemption_cap >= 0),
    CONSTRAINT payroll_earning_classification_status_chk CHECK (classification_status IN ('Draft', 'Approved')),
    CONSTRAINT payroll_earning_creator_fk FOREIGN KEY (created_by) REFERENCES users (id),
    CONSTRAINT payroll_earning_updater_fk FOREIGN KEY (updated_by) REFERENCES users (id),
    CONSTRAINT payroll_earning_approver_fk FOREIGN KEY (approved_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE employee_payroll_settings (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id INT NOT NULL,
    effective_from DATE NOT NULL,
    effective_to DATE DEFAULT NULL,
    overtime_eligible TINYINT(1) NOT NULL,
    work_schedule_id BIGINT UNSIGNED DEFAULT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY employee_payroll_setting_version (employee_id, effective_from),
    KEY employee_payroll_setting_effective (employee_id, effective_from, effective_to),
    CONSTRAINT employee_payroll_setting_dates_chk CHECK (effective_to IS NULL OR effective_from <= effective_to),
    CONSTRAINT employee_payroll_setting_employee_fk FOREIGN KEY (employee_id) REFERENCES employees (id),
    CONSTRAINT employee_payroll_setting_schedule_fk FOREIGN KEY (work_schedule_id) REFERENCES payroll_work_schedules (id),
    CONSTRAINT employee_payroll_setting_creator_fk FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_source_conversions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_type VARCHAR(24) NOT NULL,
    source_id VARCHAR(120) NOT NULL,
    employee_id INT NOT NULL,
    work_date DATE NOT NULL,
    conversion_status VARCHAR(20) NOT NULL DEFAULT 'Pending',
    payroll_run_id BIGINT UNSIGNED DEFAULT NULL,
    employee_result_id BIGINT UNSIGNED DEFAULT NULL,
    converted_by BIGINT UNSIGNED DEFAULT NULL,
    converted_at TIMESTAMP NULL DEFAULT NULL,
    reason VARCHAR(500) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY payroll_source_conversion_unique (source_type, source_id),
    KEY payroll_source_conversion_employee_date (employee_id, work_date, conversion_status),
    CONSTRAINT payroll_source_conversion_type_chk CHECK (source_type IN ('Attendance', 'Leave', 'Overtime', 'Claim', 'Manual')),
    CONSTRAINT payroll_source_conversion_status_chk CHECK (conversion_status IN ('Pending', 'Converted', 'Excluded')),
    CONSTRAINT payroll_source_conversion_excluded_reason_chk CHECK (
        conversion_status <> 'Excluded' OR (reason IS NOT NULL AND TRIM(reason) <> '')
    ),
    CONSTRAINT payroll_source_conversion_converted_fields_chk CHECK (
        conversion_status <> 'Converted'
        OR (payroll_run_id IS NOT NULL AND employee_result_id IS NOT NULL
            AND converted_by IS NOT NULL AND converted_at IS NOT NULL)
    ),
    CONSTRAINT payroll_source_conversion_employee_fk FOREIGN KEY (employee_id) REFERENCES employees (id),
    CONSTRAINT payroll_source_conversion_run_fk FOREIGN KEY (payroll_run_id) REFERENCES payroll_runs (id),
    CONSTRAINT payroll_source_conversion_result_fk FOREIGN KEY (employee_result_id) REFERENCES payroll_employee_results (id),
    CONSTRAINT payroll_source_conversion_actor_fk FOREIGN KEY (converted_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE payroll_line_items
    ADD COLUMN taxable_amount DECIMAL(14,2) DEFAULT NULL AFTER taxable;
