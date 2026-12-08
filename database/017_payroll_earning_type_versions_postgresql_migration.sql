-- Apply once after 016_payroll_absence_and_holiday_types_postgresql_migration.sql.
-- Preserve existing earning classifications as history before adding effective-dated versions.

CREATE TABLE payroll_earning_type_versions (
    id BIGSERIAL PRIMARY KEY,
    item_code VARCHAR(80) NOT NULL,
    version_number INTEGER NOT NULL,
    effective_from DATE NOT NULL,
    effective_to DATE DEFAULT NULL,
    display_name VARCHAR(120) NOT NULL,
    taxable BOOLEAN NOT NULL,
    exemption_type VARCHAR(80) DEFAULT NULL,
    exemption_cap NUMERIC(14,2) DEFAULT NULL,
    include_in_sss_base BOOLEAN DEFAULT NULL,
    include_in_philhealth_base BOOLEAN DEFAULT NULL,
    include_in_pagibig_base BOOLEAN DEFAULT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    classification_status VARCHAR(20) NOT NULL DEFAULT 'Draft',
    source_reference VARCHAR(255) NOT NULL,
    approved_by BIGINT DEFAULT NULL,
    approved_at TIMESTAMP NULL DEFAULT NULL,
    created_by BIGINT NOT NULL,
    updated_by BIGINT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (item_code, version_number),
    CONSTRAINT payroll_earning_version_dates_chk CHECK (effective_to IS NULL OR effective_from <= effective_to),
    CONSTRAINT payroll_earning_version_cap_chk CHECK (exemption_cap IS NULL OR exemption_cap >= 0),
    CONSTRAINT payroll_earning_version_status_chk CHECK (classification_status IN ('Draft', 'Approved')),
    CONSTRAINT payroll_earning_version_creator_fk FOREIGN KEY (created_by) REFERENCES users (id),
    CONSTRAINT payroll_earning_version_updater_fk FOREIGN KEY (updated_by) REFERENCES users (id),
    CONSTRAINT payroll_earning_version_approver_fk FOREIGN KEY (approved_by) REFERENCES users (id)
);

CREATE INDEX payroll_earning_type_effective
    ON payroll_earning_type_versions (item_code, effective_from, effective_to, version_number);

INSERT INTO payroll_earning_type_versions
    (item_code, version_number, effective_from, display_name, taxable, exemption_type, exemption_cap,
     include_in_sss_base, include_in_philhealth_base, include_in_pagibig_base, is_active,
     classification_status, source_reference, approved_by, approved_at, created_by, updated_by)
SELECT item_code, 1, DATE '2026-01-01', display_name, taxable, exemption_type, exemption_cap,
       include_in_sss_base, include_in_philhealth_base, include_in_pagibig_base, is_active,
       classification_status,
       'Migrated from unversioned earning classification, effective date inferred from development defaults',
       approved_by, approved_at, created_by, updated_by
FROM payroll_earning_types;
