<?php

require_once __DIR__ . '/../../config/database.php';

class UserRepository
{
    private ?PDO $connection;

    public function __construct(?PDO $connection = null)
    {
        $this->connection = $connection;
    }

    private function db(): PDO
    {
        return $this->connection ?? getDatabaseConnection();
    }

    public function findActiveByEmail(string $email): ?array
    {
        $employeeLink = $this->hasEmployeeLinkColumn() ? ', employee_id' : ', NULL AS employee_id';
        $statement = $this->db()->prepare(
            'SELECT id, name, email, password_hash, role'
            . $employeeLink
            . '
             FROM users
             WHERE email = :email AND is_active = 1
             LIMIT 1'
        );
        $statement->execute(['email' => $email]);

        $user = $statement->fetch();

        return $user === false ? null : $user;
    }

    public function updatePasswordHash(int $userId, string $passwordHash): void
    {
        $statement = $this->db()->prepare(
            'UPDATE users SET password_hash = :password_hash WHERE id = :id'
        );
        $statement->execute([
            'password_hash' => $passwordHash,
            'id' => $userId,
        ]);
    }

    public function hasEmployeeLinkColumn(): bool
    {
        $driver = $this->db()->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            foreach ($this->db()->query('PRAGMA table_info(users)')->fetchAll() as $column) {
                if (($column['name'] ?? null) === 'employee_id') {
                    return true;
                }
            }
            return false;
        }

        $tableSchema = $driver === 'pgsql' ? 'current_schema()' : 'DATABASE()';
        $statement = $this->db()->prepare(
            'SELECT 1 FROM information_schema.columns
             WHERE table_schema = ' . $tableSchema . '
               AND table_name = :table_name
               AND column_name = :column_name'
        );
        $statement->execute(['table_name' => 'users', 'column_name' => 'employee_id']);
        return $statement->fetchColumn() !== false;
    }

    public function listAccounts(): array
    {
        $employeeLink = $this->hasEmployeeLinkColumn() ? ', u.employee_id' : ', NULL AS employee_id';
        $statement = $this->db()->query(
            'SELECT u.id, u.name, u.email, u.role, u.is_active, u.created_at'
            . $employeeLink
            . ' FROM users u ORDER BY u.name, u.id'
        );
        return $statement->fetchAll();
    }

    public function listEmployees(): array
    {
        if (!$this->hasEmployeeLinkColumn()) {
            return [];
        }
        return $this->db()->query(
            "SELECT e.id, e.employee_code, e.first_name, e.last_name, e.employment_status
             FROM employees e
             WHERE e.employment_status = 'Active'
               AND NOT EXISTS (
                   SELECT 1 FROM users u WHERE u.employee_id = e.id
               )
             ORDER BY e.last_name, e.first_name, e.id"
        )->fetchAll();
    }

    public function listEmployeesWithStatus(): array
    {
        if (!$this->hasEmployeeLinkColumn()) {
            return [];
        }
        return $this->db()->query(
            'SELECT e.id, e.employee_code, e.first_name, e.last_name, e.employment_status
             FROM employees e
             ORDER BY e.last_name, e.first_name, e.id'
        )->fetchAll();
    }

    public function createAccount(
        string $name,
        string $email,
        string $passwordHash,
        string $role,
        ?int $employeeId
    ): int {
        $hasEmployeeLink = $this->hasEmployeeLinkColumn();
        $requiresEmployeeLink = in_array($role, ['manager', 'employee'], true);
        if ($requiresEmployeeLink && !$hasEmployeeLink) {
            throw new DomainException('Manager and employee accounts require the employee-link migration.');
        }
        if ($requiresEmployeeLink) {
            $this->assertActiveLinkedEmployee($employeeId, $role);
        }
        $sql = $hasEmployeeLink
            ? 'INSERT INTO users (name, email, password_hash, role, is_active, employee_id)
               VALUES (:name, :email, :password_hash, :role, 1, :employee_id)'
            : 'INSERT INTO users (name, email, password_hash, role, is_active)
               VALUES (:name, :email, :password_hash, :role, 1)';
        $statement = $this->db()->prepare($sql);
        $parameters = [
            'name' => $name,
            'email' => $email,
            'password_hash' => $passwordHash,
            'role' => $role,
        ];
        if ($hasEmployeeLink) {
            $parameters['employee_id'] = $employeeId;
        }
        $statement->execute($parameters);
        return (int) $this->db()->lastInsertId();
    }

    public function updateAccount(
        int $userId,
        string $name,
        string $email,
        string $role,
        bool $isActive,
        ?int $employeeId,
        int $actorUserId
    ): void {
        $target = $this->db()->prepare('SELECT role, is_active FROM users WHERE id = :id');
        $target->execute(['id' => $userId]);
        $targetData = $target->fetch();
        if (!is_array($targetData)) {
            throw new DomainException('That user account no longer exists.');
        }
        $targetRole = (string) $targetData['role'];
        $targetWasActive = (int) $targetData['is_active'] === 1;

        if ($userId === $actorUserId) {
            if ($targetRole === 'superadmin' && ($role !== 'superadmin' || !$isActive)) {
                throw new DomainException('A superadmin must not remove their own active access.');
            }
        }

        if ($targetRole === 'superadmin' && $targetWasActive
            && ($role !== 'superadmin' || !$isActive)) {
            $activeSuperadmins = (int) $this->db()->query(
                "SELECT COUNT(*) FROM users WHERE role = 'superadmin' AND is_active = 1"
            )->fetchColumn();
            if ($activeSuperadmins <= 1) {
                throw new DomainException('The last active superadmin must not be demoted or deactivated.');
            }
        }

        $requiresEmployeeLink = in_array($role, ['manager', 'employee'], true);
        if ($requiresEmployeeLink && !$this->hasEmployeeLinkColumn()) {
            throw new DomainException('Manager and employee accounts require the employee-link migration.');
        }
        if ($requiresEmployeeLink && $isActive) {
            $this->assertActiveLinkedEmployee($employeeId, $role);
        } elseif ($requiresEmployeeLink) {
            if ($employeeId === null) {
                throw new DomainException('Choose an employee to link to this account.');
            }
        } else {
            $employeeId = null;
        }

        $employeeAssignment = $this->hasEmployeeLinkColumn()
            ? ', employee_id = :employee_id'
            : '';
        $statement = $this->db()->prepare(
            'UPDATE users SET name = :name, email = :email, role = :role,
             is_active = :is_active' . $employeeAssignment . ' WHERE id = :id'
        );
        $parameters = [
            'name' => $name,
            'email' => $email,
            'role' => $role,
            'is_active' => $isActive ? 1 : 0,
            'id' => $userId,
        ];
        if ($this->hasEmployeeLinkColumn()) {
            $parameters['employee_id'] = $employeeId;
        }
        $statement->execute($parameters);
    }

    public function deactivateAccount(int $userId, int $actorUserId): void
    {
        if ($userId === $actorUserId) {
            throw new DomainException('You cannot deactivate your own account.');
        }
        $statement = $this->db()->prepare('SELECT role, is_active FROM users WHERE id = :id');
        $statement->execute(['id' => $userId]);
        $target = $statement->fetch();
        if (!is_array($target)) {
            throw new DomainException('That user account no longer exists.');
        }
        if ((string) $target['role'] === 'superadmin' && (int) $target['is_active'] === 1) {
            $activeSuperadmins = (int) $this->db()->query(
                "SELECT COUNT(*) FROM users WHERE role = 'superadmin' AND is_active = 1"
            )->fetchColumn();
            if ($activeSuperadmins <= 1) {
                throw new DomainException('The last active superadmin must not be deleted.');
            }
        }
        $statement = $this->db()->prepare('UPDATE users SET is_active = 0 WHERE id = :id');
        $statement->execute(['id' => $userId]);
    }

    private function assertActiveLinkedEmployee(?int $employeeId, string $role): void
    {
        $roleLabel = $role === 'employee' ? 'employee' : 'manager';
        if ($employeeId === null) {
            throw new DomainException('Choose an active employee to link to this ' . $roleLabel . ' account.');
        }
        $statement = $this->db()->prepare(
            "SELECT 1 FROM employees WHERE id = :id AND employment_status = 'Active'"
        );
        $statement->execute(['id' => $employeeId]);
        if ($statement->fetchColumn() === false) {
            throw new DomainException('Inactive employees must not be linked to ' . $roleLabel . ' accounts.');
        }
    }
}
