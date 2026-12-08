-- Apply once after 016_payroll_absence_and_holiday_types_mysql_migration.sql.
-- Preserve existing earning classifications as history before adding effective-dated versions.

CREATE TABLE payroll_earning_type_versions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    item_code VARCHAR(80) NOT NULL,
    version_number INT UNSIGNED NOT NULL,
    effective_from DATE NOT NULL,
    effective_to DATE DEFAULT NULL,
    display_name VARCHAR(120) NOT NULL,
    taxable TINYINT(1) NOT NULL,
    exemption_type VARCHAR(80) DEFAULT NULL,
    exemption_cap DECIMAL(14,2) DEFAULT NULL,
    include_in_sss_base TINYINT(1) DEFAULT NULL,
    include_in_philhealth_base TINYINT(1) DEFAULT NULL,
    include_in_pagibig_base TINYINT(1) DEFAULT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    classification_status VARCHAR(20) NOT NULL DEFAULT 'Draft',
    source_reference VARCHAR(255) NOT NULL,
    approved_by BIGINT UNSIGNED DEFAULT NULL,
    approved_at TIMESTAMP NULL DEFAULT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    updated_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY payroll_earning_type_version (item_code, version_number),
    KEY payroll_earning_type_effective (item_code, effective_from, effective_to, version_number),
    CONSTRAINT payroll_earning_version_dates_chk CHECK (effective_to IS NULL OR effective_from <= effective_to),
    CONSTRAINT payroll_earning_version_cap_chk CHECK (exemption_cap IS NULL OR exemption_cap >= 0),
    CONSTRAINT payroll_earning_version_status_chk CHECK (classification_status IN ('Draft', 'Approved')),
    CONSTRAINT payroll_earning_version_creator_fk FOREIGN KEY (created_by) REFERENCES users (id),
    CONSTRAINT payroll_earning_version_updater_fk FOREIGN KEY (updated_by) REFERENCES users (id),
    CONSTRAINT payroll_earning_version_approver_fk FOREIGN KEY (approved_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO payroll_earning_type_versions
    (item_code, version_number, effective_from, display_name, taxable, exemption_type, exemption_cap,
     include_in_sss_base, include_in_philhealth_base, include_in_pagibig_base, is_active,
     classification_status, source_reference, approved_by, approved_at, created_by, updated_by)
SELECT item_code, 1, '2026-01-01', display_name, taxable, exemption_type, exemption_cap,
       include_in_sss_base, include_in_philhealth_base, include_in_pagibig_base, is_active,
       classification_status,
       'Migrated from unversioned earning classification, effective date inferred from development defaults',
       approved_by, approved_at, created_by, updated_by
FROM payroll_earning_types;
