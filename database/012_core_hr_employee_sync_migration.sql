-- Adds Core HR source fields and makes the external employee code authoritative.

ALTER TABLE employees
    ADD COLUMN external_internal_id BIGINT UNSIGNED DEFAULT NULL AFTER employee_code,
    ADD COLUMN external_email VARCHAR(254) DEFAULT NULL AFTER external_internal_id,
    ADD COLUMN external_phone VARCHAR(30) DEFAULT NULL AFTER external_email,
    ADD COLUMN external_position VARCHAR(150) DEFAULT NULL AFTER external_phone,
    ADD COLUMN external_updated_at DATETIME DEFAULT NULL AFTER external_position,
    ADD COLUMN external_synced_at DATETIME DEFAULT NULL AFTER external_updated_at,
    ADD UNIQUE KEY employees_external_internal_id (external_internal_id);
