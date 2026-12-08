-- Apply once after 013_payroll_mysql_migration.sql.
-- Adds configurable pay-group policies and staged leave, overtime, and claims imports.

CREATE TABLE payroll_group_policy_versions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    pay_group_id BIGINT UNSIGNED NOT NULL,
    version_number INT UNSIGNED NOT NULL,
    effective_from DATE NOT NULL,
    effective_to DATE DEFAULT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Draft',
    policy_json LONGTEXT NOT NULL,
    policy_reference VARCHAR(255) NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    approved_at TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY payroll_group_policy_version (pay_group_id, version_number),
    KEY payroll_group_policy_effective (pay_group_id, status, effective_from, effective_to),
    CONSTRAINT payroll_group_policy_status_chk CHECK (status IN ('Draft', 'Approved', 'Archived')),
    CONSTRAINT payroll_group_policy_dates_chk CHECK (effective_to IS NULL OR effective_from <= effective_to),
    CONSTRAINT payroll_group_policy_group_fk FOREIGN KEY (pay_group_id) REFERENCES payroll_groups (id),
    CONSTRAINT payroll_group_policy_creator_fk FOREIGN KEY (created_by) REFERENCES users (id),
    CONSTRAINT payroll_group_policy_approver_fk FOREIGN KEY (approved_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_overtime_imports (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_overtime_id VARCHAR(120) NOT NULL,
    source_version VARCHAR(120) NOT NULL,
    employee_code VARCHAR(80) NOT NULL,
    overtime_date DATE NOT NULL,
    start_time TIME DEFAULT NULL,
    end_time TIME DEFAULT NULL,
    total_hours DECIMAL(8,2) NOT NULL,
    overtime_status VARCHAR(30) NOT NULL,
    source_updated_at DATETIME NOT NULL,
    imported_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY payroll_overtime_source_version (source_overtime_id, source_version),
    KEY payroll_overtime_employee_date (employee_code, overtime_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_claim_imports (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_claim_id VARCHAR(120) NOT NULL,
    source_version VARCHAR(120) NOT NULL,
    source_request_number VARCHAR(120) DEFAULT NULL,
    employee_code VARCHAR(80) NOT NULL,
    request_type VARCHAR(40) NOT NULL,
    claim_category VARCHAR(80) DEFAULT NULL,
    claim_status VARCHAR(30) NOT NULL,
    claim_date DATE DEFAULT NULL,
    amount DECIMAL(14,2) DEFAULT NULL,
    amount_path VARCHAR(255) DEFAULT NULL,
    has_proof TINYINT(1) NOT NULL DEFAULT 0,
    proof_count INT UNSIGNED NOT NULL DEFAULT 0,
    source_created_at DATETIME DEFAULT NULL,
    source_updated_at DATETIME NOT NULL,
    imported_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY payroll_claim_source_version (source_claim_id, source_version),
    KEY payroll_claim_employee_date (employee_code, claim_date, claim_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_source_sync_batches (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_type VARCHAR(20) NOT NULL,
    date_from DATE DEFAULT NULL,
    date_to DATE DEFAULT NULL,
    source_count INT UNSIGNED NOT NULL,
    inserted_count INT UNSIGNED NOT NULL,
    updated_count INT UNSIGNED NOT NULL,
    unmatched_employee_codes LONGTEXT NOT NULL,
    response_hash CHAR(64) NOT NULL,
    synced_by BIGINT UNSIGNED DEFAULT NULL,
    synced_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT payroll_source_batch_type_chk CHECK (source_type IN ('leave', 'overtime', 'claims')),
    CONSTRAINT payroll_source_batch_dates_chk CHECK (date_from IS NULL OR date_to IS NULL OR date_from <= date_to),
    CONSTRAINT payroll_source_batch_user_fk FOREIGN KEY (synced_by) REFERENCES users (id),
    KEY payroll_source_batch_recent (source_type, synced_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
