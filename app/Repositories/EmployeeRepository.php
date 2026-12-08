<?php

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/UserRepository.php';

final class EmployeeRepository
{
    private PDO $connection;
    private ?bool $hasDepartmentIdColumn = null;
    private ?bool $hasDepartmentsTable = null;
    private ?bool $hasUserEmployeeLinkColumn = null;
    private ?bool $hasExternalSyncColumns = null;

    public function __construct(?PDO $connection = null)
    {
        $this->connection = $connection ?? getDatabaseConnection();
    }

    public function listEmployees(): array
    {
        $departmentId = $this->hasDepartmentIdColumn() ? 'e.department_id' : 'NULL AS department_id';
        $externalColumns = $this->hasExternalSyncColumns()
            ? 'e.external_internal_id, e.external_email, e.external_phone,
               e.external_position, e.external_updated_at, e.external_synced_at,'
            : 'NULL AS external_internal_id, NULL AS external_email, NULL AS external_phone,
               NULL AS external_position, NULL AS external_updated_at, NULL AS external_synced_at,';
        $departmentName = $this->hasDepartmentIdColumn() && $this->hasDepartmentsTable()
            ? 'COALESCE(d.department_name, e.department) AS department_name'
            : 'e.department AS department_name';
        $departmentJoin = $this->hasDepartmentIdColumn() && $this->hasDepartmentsTable()
            ? 'LEFT JOIN departments d ON d.id = e.department_id'
            : '';
        $statement = $this->connection->query(
            'SELECT e.id, e.employee_code, e.first_name, e.last_name, e.department,
                    ' . $departmentName . ', ' . $departmentId . ',
                    e.employment_type, e.job_tier, e.employment_status,
                    e.regularization_status, e.manager_id, e.date_hired,
                    ' . $externalColumns . '
                    manager.first_name AS manager_first_name,
                    manager.last_name AS manager_last_name
             FROM employees e
             ' . $departmentJoin . '
             LEFT JOIN employees manager ON manager.id = e.manager_id
             ORDER BY e.last_name, e.first_name, e.id'
        );

        return $statement->fetchAll();
    }

    public function listDepartments(): array
    {
        if (!$this->hasDepartmentsTable()) {
            return [];
        }

        return $this->connection->query(
            "SELECT id, department_name
             FROM departments
             WHERE status = 'Active'
             ORDER BY department_name"
        )->fetchAll();
    }

    public function listDepartmentSummary(): array
    {
        return $this->connection->query(
            "SELECT TRIM(department) AS department_name,
                    COUNT(*) AS employee_count,
                    SUM(CASE WHEN employment_status = 'Active' THEN 1 ELSE 0 END) AS active_employee_count
             FROM employees
             WHERE TRIM(department) <> ''
             GROUP BY TRIM(department)
             ORDER BY LOWER(TRIM(department)), TRIM(department)"
        )->fetchAll();
    }

    public function listActiveEmployees(?int $exceptEmployeeId = null): array
    {
        $sql = "SELECT id, employee_code, first_name, last_name
                FROM employees
                WHERE employment_status = 'Active'";
        $parameters = [];
        if ($exceptEmployeeId !== null) {
            $sql .= ' AND id <> :employee_id';
            $parameters['employee_id'] = $exceptEmployeeId;
        }
        $sql .= ' ORDER BY last_name, first_name, id';
        $statement = $this->connection->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchAll();
    }

    public function save(?int $employeeId, array $input): int
    {
        $managerId = $input['manager_id'];
        if ($managerId !== null) {
            if ($employeeId !== null && $managerId === $employeeId) {
                throw new DomainException('An employee cannot be their own manager.');
            }
            $this->assertActiveEmployee($managerId);
            if ($employeeId !== null && $this->managerWouldCreateCycle($employeeId, $managerId)) {
                throw new DomainException('Choose a manager who is not a direct or indirect report of this employee.');
            }
        }

        $departmentId = $this->findDepartmentId($input['department']);
        $departmentIdSql = $this->hasDepartmentIdColumn() ? 'department_id, ' : '';
        $departmentIdValue = $this->hasDepartmentIdColumn() ? ':department_id, ' : '';
        if ($employeeId === null) {
            $ownsTransaction = !$this->connection->inTransaction();
            if ($ownsTransaction) {
                $this->connection->beginTransaction();
            }

            $returning = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
                ? ' RETURNING id'
                : '';
            try {
                $statement = $this->connection->prepare(
                    'INSERT INTO employees (
                        employee_code, first_name, last_name, department, ' . $departmentIdSql . '
                        employment_type, job_tier, employment_status, regularization_status, manager_id, date_hired
                     ) VALUES (
                        :temporary_employee_code, :first_name, :last_name, :department, ' . $departmentIdValue . '
                        :employment_type, :job_tier, :employment_status, :regularization_status, :manager_id, :date_hired
                     )' . $returning
                );
                $parameters = [
                    'temporary_employee_code' => 'NEW-' . bin2hex(random_bytes(16)),
                    'first_name' => $input['first_name'],
                    'last_name' => $input['last_name'],
                    'department' => $input['department'],
                    'employment_type' => $input['employment_type'],
                    'job_tier' => $input['job_tier'],
                    'employment_status' => $input['employment_status'],
                    'regularization_status' => $input['regularization_status'],
                    'manager_id' => $managerId,
                    'date_hired' => $input['date_hired'],
                ];
                if ($this->hasDepartmentIdColumn()) {
                    $parameters['department_id'] = $departmentId;
                }

                $statement->execute($parameters);
                $newEmployeeId = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
                    ? (int) $statement->fetchColumn()
                    : (int) $this->connection->lastInsertId();
                $this->assignGeneratedEmployeeCode($newEmployeeId);
                if ($ownsTransaction) {
                    $this->connection->commit();
                }

                return $newEmployeeId;
            } catch (Throwable $exception) {
                if ($ownsTransaction && $this->connection->inTransaction()) {
                    $this->connection->rollBack();
                }
                throw $exception;
            }
        } else {
            $departmentIdUpdate = $this->hasDepartmentIdColumn() ? ', department_id = :department_id' : '';
            $statement = $this->connection->prepare(
                'UPDATE employees SET
                    first_name = :first_name,
                    last_name = :last_name,
                    department = :department' . $departmentIdUpdate . ',
                    employment_type = :employment_type,
                    job_tier = :job_tier,
                    employment_status = :employment_status,
                    regularization_status = :regularization_status,
                    manager_id = :manager_id,
                    date_hired = :date_hired
                 WHERE id = :id'
            );
        }

        $parameters = [
            'first_name' => $input['first_name'],
            'last_name' => $input['last_name'],
            'department' => $input['department'],
            'employment_type' => $input['employment_type'],
            'job_tier' => $input['job_tier'],
            'employment_status' => $input['employment_status'],
            'regularization_status' => $input['regularization_status'],
            'manager_id' => $managerId,
            'date_hired' => $input['date_hired'],
        ];
        if ($this->hasDepartmentIdColumn()) {
            $parameters['department_id'] = $departmentId;
        }
        if ($employeeId !== null) {
            $parameters['id'] = $employeeId;
        }
        $deactivateManagerLogin = $employeeId !== null
            && $input['employment_status'] === 'Inactive'
            && $this->hasUserEmployeeLinkColumn();
        if ($deactivateManagerLogin) {
            $this->connection->beginTransaction();
        }

        try {
            $statement->execute($parameters);
            if ($deactivateManagerLogin) {
                $deactivateManager = $this->connection->prepare(
                    "UPDATE users SET is_active = 0
                     WHERE employee_id = :employee_id AND role = 'manager' AND is_active = 1"
                );
                $deactivateManager->execute(['employee_id' => $employeeId]);
                $this->connection->commit();
            }
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }

        if ($employeeId !== null) {
            if ($statement->rowCount() === 0 && !$this->employeeExists($employeeId)) {
                throw new DomainException('That employee no longer exists.');
            }
            return $employeeId;
        }

        return (int) $this->connection->lastInsertId();
    }

    public function deactivate(int $employeeId, int $actorUserId): void
    {
        $this->connection->beginTransaction();
        try {
            $forUpdate = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
                ? ''
                : ' FOR UPDATE';
            $statement = $this->connection->prepare(
                'SELECT id FROM employees WHERE id = :id' . $forUpdate
            );
            $statement->execute(['id' => $employeeId]);
            if ($statement->fetchColumn() === false) {
                throw new DomainException('That employee no longer exists.');
            }

            if ($this->hasUserEmployeeLinkColumn()) {
                $linkedAccount = $this->connection->prepare(
                    "SELECT id FROM users
                     WHERE employee_id = :employee_id AND role = 'manager' AND is_active = 1"
                );
                $linkedAccount->execute(['employee_id' => $employeeId]);
                $linkedManagerId = $linkedAccount->fetchColumn();
                if ($linkedManagerId !== false && (int) $linkedManagerId === $actorUserId) {
                    throw new DomainException('You cannot deactivate your own linked employee record.');
                }
            }

            $updateEmployee = $this->connection->prepare(
                "UPDATE employees SET employment_status = 'Inactive' WHERE id = :id"
            );
            $updateEmployee->execute(['id' => $employeeId]);

            if ($this->hasUserEmployeeLinkColumn()) {
                $deactivateManagerAccount = $this->connection->prepare(
                    "UPDATE users SET is_active = 0
                     WHERE employee_id = :employee_id AND role = 'manager' AND is_active = 1"
                );
                $deactivateManagerAccount->execute(['employee_id' => $employeeId]);
            }
            $this->connection->commit();
        } catch (Throwable $exception) {
            if ($this->connection->inTransaction()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    private function findDepartmentId(string $departmentName): ?int
    {
        if (!$this->hasDepartmentsTable() || !$this->hasDepartmentIdColumn()) {
            return null;
        }

        $statement = $this->connection->prepare(
            "SELECT id FROM departments
             WHERE department_name = :department_name AND status = 'Active'
             LIMIT 1"
        );
        $statement->execute(['department_name' => $departmentName]);
        $departmentId = $statement->fetchColumn();

        return $departmentId === false ? null : (int) $departmentId;
    }

    private function assignGeneratedEmployeeCode(int $employeeId): string
    {
        $check = $this->connection->prepare(
            'SELECT 1 FROM employees WHERE employee_code = :employee_code AND id <> :id'
        );
        $update = $this->connection->prepare(
            'UPDATE employees SET employee_code = :employee_code WHERE id = :id'
        );

        for ($sequence = $employeeId; $sequence < $employeeId + 1000000; $sequence++) {
            $employeeCode = 'EMP-' . str_pad((string) $sequence, 6, '0', STR_PAD_LEFT);
            $check->execute(['employee_code' => $employeeCode, 'id' => $employeeId]);
            if ($check->fetchColumn() !== false) {
                continue;
            }

            $update->execute(['employee_code' => $employeeCode, 'id' => $employeeId]);
            return $employeeCode;
        }

        throw new RuntimeException('An employee code could not be generated. Contact your system administrator.');
    }

    private function assertActiveEmployee(int $employeeId): void
    {
        $statement = $this->connection->prepare(
            "SELECT 1 FROM employees WHERE id = :id AND employment_status = 'Active'"
        );
        $statement->execute(['id' => $employeeId]);
        if ($statement->fetchColumn() === false) {
            throw new DomainException('The selected manager must be an active employee.');
        }
    }

    private function managerWouldCreateCycle(int $employeeId, int $managerId): bool
    {
        $visited = [];
        $currentId = $managerId;
        while ($currentId !== null) {
            if ($currentId === $employeeId || isset($visited[$currentId])) {
                return true;
            }
            $visited[$currentId] = true;
            $statement = $this->connection->prepare(
                'SELECT manager_id FROM employees WHERE id = :id'
            );
            $statement->execute(['id' => $currentId]);
            $nextManagerId = $statement->fetchColumn();
            if ($nextManagerId === false || $nextManagerId === null) {
                return false;
            }
            $currentId = (int) $nextManagerId;
        }

        return false;
    }

    private function employeeExists(int $employeeId): bool
    {
        $statement = $this->connection->prepare(
            'SELECT 1 FROM employees WHERE id = :id'
        );
        $statement->execute(['id' => $employeeId]);

        return $statement->fetchColumn() !== false;
    }

    private function hasExternalSyncColumns(): bool
    {
        if ($this->hasExternalSyncColumns !== null) {
            return $this->hasExternalSyncColumns;
        }

        $driver = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            foreach ($this->connection->query('PRAGMA table_info(employees)')->fetchAll() as $column) {
                if (($column['name'] ?? null) === 'external_internal_id') {
                    return $this->hasExternalSyncColumns = true;
                }
            }
            return $this->hasExternalSyncColumns = false;
        }

        $tableSchema = $driver === 'pgsql' ? 'current_schema()' : 'DATABASE()';
        $statement = $this->connection->prepare(
            'SELECT 1 FROM information_schema.columns
             WHERE table_schema = ' . $tableSchema . '
               AND table_name = :table_name
               AND column_name = :column_name'
        );
        $statement->execute(['table_name' => 'employees', 'column_name' => 'external_internal_id']);
        return $this->hasExternalSyncColumns = $statement->fetchColumn() !== false;
    }

    private function hasDepartmentIdColumn(): bool
    {
        if ($this->hasDepartmentIdColumn !== null) {
            return $this->hasDepartmentIdColumn;
        }

        $driver = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            foreach ($this->connection->query('PRAGMA table_info(employees)')->fetchAll() as $column) {
                if (($column['name'] ?? null) === 'department_id') {
                    return $this->hasDepartmentIdColumn = true;
                }
            }
            return $this->hasDepartmentIdColumn = false;
        }

        $tableSchema = $driver === 'pgsql' ? 'current_schema()' : 'DATABASE()';
        $statement = $this->connection->prepare(
            'SELECT 1 FROM information_schema.columns
             WHERE table_schema = ' . $tableSchema . '
               AND table_name = :table_name
               AND column_name = :column_name'
        );
        $statement->execute(['table_name' => 'employees', 'column_name' => 'department_id']);

        return $this->hasDepartmentIdColumn = $statement->fetchColumn() !== false;
    }

    private function hasDepartmentsTable(): bool
    {
        if ($this->hasDepartmentsTable !== null) {
            return $this->hasDepartmentsTable;
        }

        $driver = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $statement = $this->connection->prepare(
                "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :table_name"
            );
        } else {
            $tableSchema = $driver === 'pgsql' ? 'current_schema()' : 'DATABASE()';
            $statement = $this->connection->prepare(
                'SELECT 1 FROM information_schema.tables
                 WHERE table_schema = ' . $tableSchema . ' AND table_name = :table_name'
            );
        }
        $statement->execute(['table_name' => 'departments']);

        return $this->hasDepartmentsTable = $statement->fetchColumn() !== false;
    }

    private function hasUserEmployeeLinkColumn(): bool
    {
        if ($this->hasUserEmployeeLinkColumn === null) {
            $users = new UserRepository($this->connection);
            $this->hasUserEmployeeLinkColumn = $users->hasEmployeeLinkColumn();
        }

        return $this->hasUserEmployeeLinkColumn;
    }
}
