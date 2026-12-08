-- Apply once after the employee, user, claims, and HMO tables exist.
-- No statutory rate rows are seeded; rates require an approved, effective-dated version.

CREATE TABLE payroll_groups (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    group_name VARCHAR(120) NOT NULL,
    cycle_type VARCHAR(20) NOT NULL,
    day_divisor DECIMAL(8,4) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY payroll_group_name (group_name),
    CONSTRAINT payroll_group_cycle_chk CHECK (cycle_type IN ('Semi-Monthly', 'Monthly')),
    CONSTRAINT payroll_group_divisor_chk CHECK (day_divisor > 0),
    CONSTRAINT payroll_group_creator_fk FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_periods (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    pay_group_id BIGINT UNSIGNED NOT NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    cutoff_start DATE NOT NULL,
    cutoff_end DATE NOT NULL,
    pay_date DATE NOT NULL,
    cycle_type VARCHAR(20) NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY payroll_period_unique (pay_group_id, period_start, period_end),
    KEY payroll_period_pay_date (pay_date),
    CONSTRAINT payroll_period_dates_chk CHECK (period_start <= period_end AND cutoff_start <= cutoff_end),
    CONSTRAINT payroll_period_cycle_chk CHECK (cycle_type IN ('Semi-Monthly', 'Monthly')),
    CONSTRAINT payroll_period_group_fk FOREIGN KEY (pay_group_id) REFERENCES payroll_groups (id),
    CONSTRAINT payroll_period_creator_fk FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE employee_pay_terms (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id INT NOT NULL,
    monthly_base_salary DECIMAL(14,4) NOT NULL,
    allowances_json LONGTEXT NOT NULL,
    effective_from DATE NOT NULL,
    effective_to DATE DEFAULT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Draft',
    created_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    approved_at TIMESTAMP NULL DEFAULT NULL,
    KEY employee_pay_terms_dates (employee_id, effective_from, effective_to, status),
    CONSTRAINT employee_pay_terms_salary_chk CHECK (monthly_base_salary >= 0),
    CONSTRAINT employee_pay_terms_dates_chk CHECK (effective_to IS NULL OR effective_from <= effective_to),
    CONSTRAINT employee_pay_terms_status_chk CHECK (status IN ('Draft', 'Approved', 'Superseded')),
    CONSTRAINT employee_pay_terms_employee_fk FOREIGN KEY (employee_id) REFERENCES employees (id),
    CONSTRAINT employee_pay_terms_creator_fk FOREIGN KEY (created_by) REFERENCES users (id),
    CONSTRAINT employee_pay_terms_approver_fk FOREIGN KEY (approved_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_rate_versions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    rate_kind VARCHAR(30) NOT NULL,
    version_number INT UNSIGNED NOT NULL,
    effective_from DATE NOT NULL,
    effective_to DATE DEFAULT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Draft',
    issuance_reference VARCHAR(255) NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    approved_at TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY payroll_rate_version_unique (rate_kind, version_number),
    KEY payroll_rate_effective (rate_kind, status, effective_from, effective_to),
    CONSTRAINT payroll_rate_status_chk CHECK (status IN ('Draft', 'Approved', 'Archived')),
    CONSTRAINT payroll_rate_dates_chk CHECK (effective_to IS NULL OR effective_from <= effective_to),
    CONSTRAINT payroll_rate_creator_fk FOREIGN KEY (created_by) REFERENCES users (id),
    CONSTRAINT payroll_rate_approver_fk FOREIGN KEY (approved_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_rate_rules (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    rate_version_id BIGINT UNSIGNED NOT NULL,
    rule_key VARCHAR(80) NOT NULL,
    rule_definition LONGTEXT NOT NULL,
    UNIQUE KEY payroll_rate_rule_unique (rate_version_id, rule_key),
    CONSTRAINT payroll_rate_rule_version_fk FOREIGN KEY (rate_version_id)
        REFERENCES payroll_rate_versions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_runs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    payroll_period_id BIGINT UNSIGNED NOT NULL,
    run_type VARCHAR(20) NOT NULL DEFAULT 'Regular',
    run_sequence INT UNSIGNED NOT NULL DEFAULT 0,
    correction_of BIGINT UNSIGNED DEFAULT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'Draft',
    created_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED DEFAULT NULL,
    calculation_version VARCHAR(40) DEFAULT NULL,
    input_snapshot LONGTEXT DEFAULT NULL,
    totals_snapshot LONGTEXT DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    calculated_at TIMESTAMP NULL DEFAULT NULL,
    approved_at TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY payroll_run_sequence_unique (payroll_period_id, run_type, run_sequence),
    KEY payroll_run_state (status, created_at),
    CONSTRAINT payroll_run_type_chk CHECK (run_type IN ('Regular', 'Correction', 'Final Pay', '13th Month')),
    CONSTRAINT payroll_run_sequence_chk CHECK (
        (run_type = 'Regular' AND run_sequence = 0)
        OR (run_type <> 'Regular' AND run_sequence >= 0)
    ),
    CONSTRAINT payroll_run_status_chk CHECK (status IN (
        'Draft', 'Calculated', 'Under Review', 'Approved for Disbursement',
        'Disbursing', 'Partially Paid', 'Disbursed', 'Voided'
    )),
    CONSTRAINT payroll_run_period_fk FOREIGN KEY (payroll_period_id) REFERENCES payroll_periods (id),
    CONSTRAINT payroll_run_correction_fk FOREIGN KEY (correction_of) REFERENCES payroll_runs (id),
    CONSTRAINT payroll_run_creator_fk FOREIGN KEY (created_by) REFERENCES users (id),
    CONSTRAINT payroll_run_approver_fk FOREIGN KEY (approved_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_employee_results (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    payroll_run_id BIGINT UNSIGNED NOT NULL,
    employee_id INT NOT NULL,
    employee_code_snapshot VARCHAR(80) NOT NULL,
    employee_name_snapshot VARCHAR(200) NOT NULL,
    currency_code CHAR(3) NOT NULL DEFAULT 'PHP',
    gross_pay DECIMAL(14,2) NOT NULL,
    taxable_pay DECIMAL(14,2) NOT NULL,
    employee_contributions DECIMAL(14,2) NOT NULL,
    withholding_tax DECIMAL(14,2) NOT NULL,
    other_deductions DECIMAL(14,2) NOT NULL,
    reimbursements DECIMAL(14,2) NOT NULL,
    net_pay DECIMAL(14,2) NOT NULL,
    employer_contributions DECIMAL(14,2) NOT NULL,
    result_snapshot LONGTEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY payroll_result_employee_unique (payroll_run_id, employee_id),
    KEY payroll_result_employee_code (employee_code_snapshot),
    CONSTRAINT payroll_result_run_fk FOREIGN KEY (payroll_run_id) REFERENCES payroll_runs (id),
    CONSTRAINT payroll_result_employee_fk FOREIGN KEY (employee_id) REFERENCES employees (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_line_items (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_result_id BIGINT UNSIGNED NOT NULL,
    item_type VARCHAR(32) NOT NULL,
    item_code VARCHAR(80) NOT NULL,
    description VARCHAR(255) NOT NULL,
    amount DECIMAL(14,2) NOT NULL,
    taxable TINYINT(1) NOT NULL DEFAULT 0,
    source_type VARCHAR(40) DEFAULT NULL,
    source_id VARCHAR(120) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY payroll_line_result_type (employee_result_id, item_type),
    CONSTRAINT payroll_line_type_chk CHECK (item_type IN (
        'Earning', 'Contribution', 'Tax', 'Deduction', 'Reimbursement', 'Employer Contribution'
    )),
    CONSTRAINT payroll_line_result_fk FOREIGN KEY (employee_result_id)
        REFERENCES payroll_employee_results (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_adjustments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    payroll_run_id BIGINT UNSIGNED NOT NULL,
    employee_id INT NOT NULL,
    item_type VARCHAR(32) NOT NULL,
    item_code VARCHAR(80) NOT NULL,
    amount DECIMAL(14,2) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    attachment_path VARCHAR(500) DEFAULT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Pending',
    requested_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    approved_at TIMESTAMP NULL DEFAULT NULL,
    KEY payroll_adjustment_run_status (payroll_run_id, status),
    CONSTRAINT payroll_adjustment_status_chk CHECK (status IN ('Pending', 'Approved', 'Rejected')),
    CONSTRAINT payroll_adjustment_run_fk FOREIGN KEY (payroll_run_id) REFERENCES payroll_runs (id),
    CONSTRAINT payroll_adjustment_employee_fk FOREIGN KEY (employee_id) REFERENCES employees (id),
    CONSTRAINT payroll_adjustment_requester_fk FOREIGN KEY (requested_by) REFERENCES users (id),
    CONSTRAINT payroll_adjustment_approver_fk FOREIGN KEY (approved_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_claim_reservations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    claim_id INT NOT NULL,
    employee_result_id BIGINT UNSIGNED NOT NULL,
    amount DECIMAL(14,2) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Reserved',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY payroll_claim_once (claim_id),
    CONSTRAINT payroll_claim_reservation_status_chk CHECK (status IN ('Reserved', 'Paid', 'Voided')),
    CONSTRAINT payroll_claim_result_fk FOREIGN KEY (employee_result_id)
        REFERENCES payroll_employee_results (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_payments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_result_id BIGINT UNSIGNED NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Pending',
    amount DECIMAL(14,2) NOT NULL,
    idempotency_key VARCHAR(120) NOT NULL,
    attempt_number INT UNSIGNED NOT NULL DEFAULT 0,
    bank_reference VARCHAR(160) DEFAULT NULL,
    failure_reason VARCHAR(500) DEFAULT NULL,
    confirmed_at TIMESTAMP NULL DEFAULT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY payroll_payment_result_unique (employee_result_id),
    UNIQUE KEY payroll_payment_idempotency_unique (idempotency_key),
    CONSTRAINT payroll_payment_status_chk CHECK (status IN (
        'Pending', 'Processing', 'Transferred/Paid', 'Failed', 'Cancelled'
    )),
    CONSTRAINT payroll_payment_result_fk FOREIGN KEY (employee_result_id)
        REFERENCES payroll_employee_results (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_payslips (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_result_id BIGINT UNSIGNED NOT NULL,
    payslip_snapshot LONGTEXT NOT NULL,
    content_hash CHAR(64) NOT NULL,
    released_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY payroll_payslip_result_unique (employee_result_id),
    CONSTRAINT payroll_payslip_result_fk FOREIGN KEY (employee_result_id)
        REFERENCES payroll_employee_results (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_approvals (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    payroll_run_id BIGINT UNSIGNED NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    decision VARCHAR(20) NOT NULL,
    reason VARCHAR(500) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY payroll_approval_run_date (payroll_run_id, created_at),
    CONSTRAINT payroll_approval_decision_chk CHECK (decision IN ('Submitted', 'Approved', 'Returned', 'Voided')),
    CONSTRAINT payroll_approval_run_fk FOREIGN KEY (payroll_run_id) REFERENCES payroll_runs (id),
    CONSTRAINT payroll_approval_actor_fk FOREIGN KEY (actor_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_id BIGINT UNSIGNED DEFAULT NULL,
    actor_type VARCHAR(20) NOT NULL DEFAULT 'User',
    action VARCHAR(100) NOT NULL,
    entity_type VARCHAR(60) NOT NULL,
    entity_id VARCHAR(120) DEFAULT NULL,
    old_values LONGTEXT DEFAULT NULL,
    new_values LONGTEXT DEFAULT NULL,
    reason VARCHAR(500) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY payroll_audit_entity_date (entity_type, entity_id, created_at),
    CONSTRAINT payroll_audit_actor_fk FOREIGN KEY (actor_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_leave_imports (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_leave_id VARCHAR(120) NOT NULL,
    source_version VARCHAR(120) NOT NULL,
    employee_code VARCHAR(80) NOT NULL,
    leave_status VARCHAR(30) NOT NULL,
    leave_type VARCHAR(80) NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    quantities_json LONGTEXT NOT NULL,
    source_updated_at DATETIME NOT NULL,
    imported_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY payroll_leave_source_version (source_leave_id, source_version),
    KEY payroll_leave_employee_dates (employee_code, start_date, end_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_attendance_sync_batches (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    date_from DATE NOT NULL,
    date_to DATE NOT NULL,
    source_count INT UNSIGNED NOT NULL,
    inserted_count INT UNSIGNED NOT NULL,
    updated_count INT UNSIGNED NOT NULL,
    unmatched_employee_codes LONGTEXT NOT NULL,
    response_hash CHAR(64) NOT NULL,
    synced_by BIGINT UNSIGNED DEFAULT NULL,
    synced_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT payroll_attendance_batch_dates_chk CHECK (date_from <= date_to),
    CONSTRAINT payroll_attendance_batch_user_fk FOREIGN KEY (synced_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payroll_attendance_records (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_record_id VARCHAR(120) NOT NULL,
    employee_code VARCHAR(80) NOT NULL,
    attendance_date DATE NOT NULL,
    time_in DATETIME DEFAULT NULL,
    time_out DATETIME DEFAULT NULL,
    hours_worked DECIMAL(8,2) DEFAULT NULL,
    overtime_hours DECIMAL(8,2) NOT NULL DEFAULT 0,
    late_minutes INT UNSIGNED NOT NULL DEFAULT 0,
    status VARCHAR(40) NOT NULL,
    source_created_at DATETIME DEFAULT NULL,
    source_updated_at DATETIME NOT NULL,
    source_payload LONGTEXT NOT NULL,
    last_synced_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY payroll_attendance_source_record (source_record_id),
    KEY payroll_attendance_employee_date (employee_code, attendance_date),
    KEY payroll_attendance_date_status (attendance_date, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
