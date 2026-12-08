-- Apply once after 015_payroll_policy_mysql_migration.sql.
-- Adds special-working holidays and supervisor-reviewed absence candidates.

ALTER TABLE payroll_holidays
    DROP CONSTRAINT payroll_holiday_type_chk,
    ADD CONSTRAINT payroll_holiday_type_chk
        CHECK (holiday_type IN ('Regular', 'Special Non-Working', 'Special Working'));

ALTER TABLE payroll_source_conversions
    DROP CONSTRAINT payroll_source_conversion_type_chk,
    ADD CONSTRAINT payroll_source_conversion_type_chk
        CHECK (source_type IN ('Attendance', 'Leave', 'Overtime', 'Claim', 'Absence', 'Manual'));

CREATE TABLE payroll_absence_flags (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    employee_id INT NOT NULL,
    scheduled_work_date DATE NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Pending',
    evidence_snapshot LONGTEXT NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_by BIGINT UNSIGNED DEFAULT NULL,
    reviewed_at TIMESTAMP NULL DEFAULT NULL,
    review_note VARCHAR(500) DEFAULT NULL,
    UNIQUE KEY payroll_absence_employee_date (employee_id, scheduled_work_date),
    KEY payroll_absence_review_queue (status, scheduled_work_date),
    CONSTRAINT payroll_absence_status_chk CHECK (status IN ('Pending', 'Confirmed', 'Dismissed')),
    CONSTRAINT payroll_absence_review_fields_chk CHECK (
        (status = 'Pending' AND reviewed_by IS NULL AND reviewed_at IS NULL)
        OR (status <> 'Pending' AND reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL)
    ),
    CONSTRAINT payroll_absence_employee_fk FOREIGN KEY (employee_id) REFERENCES employees (id),
    CONSTRAINT payroll_absence_creator_fk FOREIGN KEY (created_by) REFERENCES users (id),
    CONSTRAINT payroll_absence_reviewer_fk FOREIGN KEY (reviewed_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
