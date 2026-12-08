-- One-time role-name migration.
-- Existing HR managers retain their current access under the new `admin` role.
-- Review any other legacy roles before deploying the application role allowlist.

UPDATE users
SET role = 'admin'
WHERE role = 'hr_manager';

SELECT role, COUNT(*) AS account_count
FROM users
GROUP BY role
ORDER BY role;
