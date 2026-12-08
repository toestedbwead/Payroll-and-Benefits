<?php

require_once __DIR__ . '/../app/Repositories/UserRepository.php';
require_once __DIR__ . '/../app/Repositories/EmployeeRepository.php';

function assertUserManagement(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectUserManagementDomainException(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (DomainException) {
        return;
    }

    throw new RuntimeException($message);
}

$connection = new PDO('sqlite::memory:');
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$connection->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$connection->exec(
    'CREATE TABLE users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        email TEXT NOT NULL UNIQUE,
        password_hash TEXT NOT NULL,
        role TEXT NOT NULL,
        employee_id INTEGER UNIQUE,
        is_active INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )'
);
$connection->exec(
    'CREATE TABLE departments (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        department_name TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT \'Active\'
    )'
);
$connection->exec(
    'CREATE TABLE employees (
        id INTEGER PRIMARY KEY,
        employee_code TEXT NOT NULL UNIQUE,
        first_name TEXT NOT NULL,
        last_name TEXT NOT NULL,
        department TEXT NOT NULL,
        department_id INTEGER,
        employment_type TEXT,
        job_tier TEXT,
        employment_status TEXT NOT NULL,
        regularization_status TEXT,
        manager_id INTEGER,
        date_hired TEXT
    )'
);
$connection->exec("INSERT INTO departments (department_name) VALUES ('Operations')");
$connection->exec(
    "INSERT INTO employees
        (id, employee_code, first_name, last_name, department, employment_status) VALUES
        (12, 'MGR-12', 'Jose', 'Trinidad', 'Operations', 'Active'),
        (13, 'OLD-13', 'Inactive', 'Employee', 'Operations', 'Inactive')"
);

$repository = new UserRepository($connection);
$employeeRepository = new EmployeeRepository($connection);
assertUserManagement($repository->hasEmployeeLinkColumn(), 'Employee-link migration should be detected.');
assertUserManagement($employeeRepository->listDepartments()[0]['department_name'] === 'Operations', 'Active departments should be available.');
$departmentSummary = $employeeRepository->listDepartmentSummary();
assertUserManagement(
    count($departmentSummary) === 1
        && $departmentSummary[0]['department_name'] === 'Operations'
        && (int) $departmentSummary[0]['employee_count'] === 2
        && (int) $departmentSummary[0]['active_employee_count'] === 1,
    'Department summary should count employee records and active employees from their employee department values.'
);

$ownerEmployeeId = $employeeRepository->save(null, [
    'first_name' => 'System',
    'last_name' => 'Owner',
    'department' => 'Operations',
    'employment_type' => 'Full-time',
    'job_tier' => 'Executive',
    'employment_status' => 'Active',
    'regularization_status' => 'Regularized',
    'manager_id' => null,
    'date_hired' => '2020-01-15',
]);
$generatedCodeStatement = $connection->prepare('SELECT employee_code FROM employees WHERE id = :id');
$generatedCodeStatement->execute(['id' => $ownerEmployeeId]);
$ownerGeneratedCode = (string) $generatedCodeStatement->fetchColumn();
assertUserManagement(
    $ownerGeneratedCode === 'EMP-' . str_pad((string) $ownerEmployeeId, 6, '0', STR_PAD_LEFT),
    'New employee codes must be generated from the employee ID.'
);
$repository->createAccount('System Owner', 'owner@example.test', password_hash('secure-test-pass', PASSWORD_DEFAULT), 'superadmin', null);
$ownerId = (int) $connection->lastInsertId();
$repository->createAccount('HR Admin', 'hr@example.test', password_hash('secure-test-pass', PASSWORD_DEFAULT), 'admin', null);
$adminId = (int) $connection->lastInsertId();
$repository->createAccount('Jose Trinidad', 'jose@example.test', password_hash('secure-test-pass', PASSWORD_DEFAULT), 'manager', 12);
$managerId = (int) $connection->lastInsertId();
$repository->createAccount('Linked Admin', 'linked@example.test', password_hash('secure-test-pass', PASSWORD_DEFAULT), 'admin', $ownerEmployeeId);
$linkedAdminId = (int) $connection->lastInsertId();

$connection->exec(
    "INSERT INTO employees
        (id, employee_code, first_name, last_name, department, employment_status) VALUES
        (20, 'EMP-000021', 'Legacy', 'Employee', 'Operations', 'Inactive')"
);
$reportInput = [
    'first_name' => 'Direct',
    'last_name' => 'Report',
    'department' => 'Operations',
    'employment_type' => 'Full-time',
    'job_tier' => 'Entry-Level',
    'employment_status' => 'Active',
    'regularization_status' => null,
    'manager_id' => 12,
    'date_hired' => null,
];
$reportId = $employeeRepository->save(null, $reportInput);
assertUserManagement($reportId > 13, 'Employee creation should return the new employee ID.');
$activeEmployeeIds = array_map(
    static fn (array $manager): int => (int) $manager['id'],
    $employeeRepository->listActiveEmployees()
);
sort($activeEmployeeIds);
assertUserManagement(
    count($employeeRepository->listEmployees()) === 5
        && $activeEmployeeIds === [12, $ownerEmployeeId, $reportId],
    'All active employees should be offered as reporting managers regardless of user-account role.'
);
$generatedCodeStatement->execute(['id' => $reportId]);
assertUserManagement(
    (string) $generatedCodeStatement->fetchColumn() === 'EMP-000022',
    'Generated codes must advance when a legacy employee already uses the next code.'
);
$employeeRepository->save(
    $reportId,
    array_replace($reportInput, ['manager_id' => $ownerEmployeeId])
);
$employeeRepository->save($reportId, $reportInput);
expectUserManagementDomainException(
    static fn () => $employeeRepository->save(12, [
        'first_name' => 'Jose',
        'last_name' => 'Trinidad',
        'department' => 'Operations',
        'employment_type' => 'Full-time',
        'job_tier' => 'Supervisory',
        'employment_status' => 'Active',
        'regularization_status' => 'Regularized',
        'manager_id' => $reportId,
        'date_hired' => null,
    ]),
    'An employee cannot be assigned to a direct or indirect report.'
);
$employeeRepository->save($ownerEmployeeId, [
    'first_name' => 'System',
    'last_name' => 'Owner Edited',
    'department' => 'Operations',
    'employment_type' => 'Full-time',
    'job_tier' => 'Executive',
    'employment_status' => 'Active',
    'regularization_status' => 'Regularized',
    'manager_id' => null,
    'date_hired' => '2020-01-15',
]);
$generatedCodeStatement->execute(['id' => $ownerEmployeeId]);
assertUserManagement(
    (string) $generatedCodeStatement->fetchColumn() === $ownerGeneratedCode,
    'Editing an employee must not change its generated employee code.'
);
$employeeAccount = $connection->prepare('SELECT employee_id FROM users WHERE id = :id');
$employeeAccount->execute(['id' => $linkedAdminId]);
assertUserManagement(
    (int) $employeeAccount->fetchColumn() === $ownerEmployeeId,
    'Non-manager user accounts may also be linked to employee records.'
);

assertUserManagement(count($repository->listAccounts()) === 4, 'All accounts should be listed.');
assertUserManagement(
    !array_key_exists('password_hash', $repository->listAccounts()[0]),
    'User listings must never expose password hashes.'
);
assertUserManagement(count($repository->listEmployees()) === 1, 'Only active unlinked employees should be offered for new account linking.');
assertUserManagement(count($repository->listEmployeesWithStatus()) === 5, 'The account list should retain inactive employee context.');
$managerAccount = array_values(array_filter(
    $repository->listAccounts(),
    static fn (array $account): bool => $account['email'] === 'jose@example.test'
))[0];
assertUserManagement(
    (int) $managerAccount['employee_id'] === 12,
    'Manager accounts should retain their linked employee ID.'
);

$selfServiceEmployeeId = $employeeRepository->save(null, [
    'first_name' => 'Self Service',
    'last_name' => 'Employee',
    'department' => 'Operations',
    'employment_type' => 'Full-time',
    'job_tier' => 'Entry-Level',
    'employment_status' => 'Active',
    'regularization_status' => 'Regularized',
    'manager_id' => null,
    'date_hired' => '2024-01-15',
]);
$selfServiceUserId = $repository->createAccount(
    'Self Service Employee',
    'employee@example.test',
    password_hash('secure-test-pass', PASSWORD_DEFAULT),
    'employee',
    $selfServiceEmployeeId
);
$selfServiceLink = $connection->prepare('SELECT employee_id FROM users WHERE id = :id');
$selfServiceLink->execute(['id' => $selfServiceUserId]);
assertUserManagement(
    (int) $selfServiceLink->fetchColumn() === $selfServiceEmployeeId,
    'Employee accounts must retain their employee identity link.'
);
expectUserManagementDomainException(
    static fn () => $repository->createAccount(
        'Unlinked Employee',
        'unlinked-employee@example.test',
        'hash',
        'employee',
        null
    ),
    'Employee accounts must not be created without an employee identity link.'
);

expectUserManagementDomainException(
    static fn () => $repository->createAccount('Inactive Manager', 'inactive@example.test', 'hash', 'manager', 13),
    'Inactive employees must not be linked to manager accounts.'
);
expectUserManagementDomainException(
    static fn () => $repository->updateAccount(
        $ownerId,
        'System Owner',
        'owner@example.test',
        'admin',
        true,
        null,
        $ownerId
    ),
    'A superadmin must not remove their own active access.'
);
expectUserManagementDomainException(
    static fn () => $repository->updateAccount(
        $ownerId,
        'System Owner',
        'owner@example.test',
        'admin',
        true,
        null,
        $adminId
    ),
    'The last active superadmin must not be demoted.'
);

$connection->exec("UPDATE employees SET employment_status = 'Inactive' WHERE id = 12");
$repository->updateAccount($managerId, 'Jose Trinidad', 'jose@example.test', 'manager', false, 12, $adminId);
expectUserManagementDomainException(
    static fn () => $repository->updateAccount(
        $managerId,
        'Jose Trinidad',
        'jose@example.test',
        'manager',
        true,
        12,
        $adminId
    ),
    'An inactive employee must not retain an active manager account.'
);
$connection->exec("UPDATE employees SET employment_status = 'Active' WHERE id = 12");
$activeEmployeeIds = array_map(
    static fn (array $employee): int => (int) $employee['id'],
    $employeeRepository->listActiveEmployees()
);
assertUserManagement(
    in_array(12, $activeEmployeeIds, true),
    'An employee remains eligible as a reporting manager independently of their user account.'
);

$repository->createAccount('Second Owner', 'owner2@example.test', password_hash('secure-test-pass', PASSWORD_DEFAULT), 'superadmin', null);
$secondOwnerId = (int) $connection->lastInsertId();
$repository->updateAccount($ownerId, 'System Owner Updated', 'owner-updated@example.test', 'admin', true, null, $secondOwnerId);
expectUserManagementDomainException(
    static fn () => $repository->deactivateAccount($secondOwnerId, $adminId),
    'The last active superadmin must not be deleted.'
);
$repository->deactivateAccount($adminId, $secondOwnerId);
$adminStatus = $connection->prepare('SELECT is_active FROM users WHERE id = :id');
$adminStatus->execute(['id' => $adminId]);
assertUserManagement((int) $adminStatus->fetchColumn() === 0, 'Delete must deactivate rather than physically remove accounts.');
expectUserManagementDomainException(
    static fn () => $repository->deactivateAccount($secondOwnerId, $secondOwnerId),
    'A superadmin must not delete their own account.'
);
$accountStatement = $connection->prepare('SELECT name, email, role, employee_id FROM users WHERE id = :id');
$accountStatement->execute(['id' => $ownerId]);
$ownerAfterUpdate = $accountStatement->fetch();
assertUserManagement(
    $ownerAfterUpdate['name'] === 'System Owner Updated'
        && $ownerAfterUpdate['email'] === 'owner-updated@example.test'
        && $ownerAfterUpdate['role'] === 'admin',
    'User edits must save account name, email, and role.'
);
$accountStatement->execute(['id' => $managerId]);
assertUserManagement(
    $accountStatement->fetch()['role'] === 'manager',
    'Updating another account must not alter unrelated users.'
);

$repository->updateAccount($managerId, 'Jose Trinidad', 'jose@example.test', 'admin', true, null, $secondOwnerId);
$accountStatement->execute(['id' => $managerId]);
$managerAfterUpdate = $accountStatement->fetch();
assertUserManagement(
    $managerAfterUpdate['role'] === 'admin' && $managerAfterUpdate['employee_id'] === null,
    'Changing a manager to another role must remove the employee link.'
);

$repository->createAccount('Deactivate Me', 'deactivate@example.test', password_hash('secure-test-pass', PASSWORD_DEFAULT), 'manager', $reportId);
$deactivateManagerId = (int) $connection->lastInsertId();
$employeeRepository->save($reportId, [
    'first_name' => 'Direct',
    'last_name' => 'Report',
    'department' => 'Operations',
    'employment_type' => 'Full-time',
    'job_tier' => 'Entry-Level',
    'employment_status' => 'Inactive',
    'regularization_status' => null,
    'manager_id' => 12,
    'date_hired' => null,
]);
$managerStatus = $connection->prepare('SELECT is_active FROM users WHERE id = :id');
$managerStatus->execute(['id' => $deactivateManagerId]);
assertUserManagement((int) $managerStatus->fetchColumn() === 0, 'Editing an employee to inactive should disable their linked manager login.');
$employeeRepository->deactivate($reportId, $secondOwnerId);
$deactivatedEmployee = $connection->prepare('SELECT employment_status FROM employees WHERE id = :id');
$deactivatedEmployee->execute(['id' => $reportId]);
assertUserManagement($deactivatedEmployee->fetchColumn() === 'Inactive', 'Employee delete should mark the employee inactive.');
$managerStatus->execute(['id' => $deactivateManagerId]);
assertUserManagement((int) $managerStatus->fetchColumn() === 0, 'Deactivating a manager employee should disable the linked manager login.');

$connectionWithoutEmployeeLink = new PDO('sqlite::memory:');
$connectionWithoutEmployeeLink->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$connectionWithoutEmployeeLink->exec(
    'CREATE TABLE users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        email TEXT NOT NULL UNIQUE,
        password_hash TEXT NOT NULL,
        role TEXT NOT NULL,
        is_active INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )'
);
$repositoryWithoutEmployeeLink = new UserRepository($connectionWithoutEmployeeLink);
assertUserManagement(
    !$repositoryWithoutEmployeeLink->hasEmployeeLinkColumn(),
    'Installations without the manager-link migration should be detected.'
);
expectUserManagementDomainException(
    static fn () => $repositoryWithoutEmployeeLink->createAccount('Manager', 'manager@example.test', 'hash', 'manager', 12),
    'Manager creation must explain that the employee-link migration is required.'
);

$connection->beginTransaction();
$rolledBackEmployeeId = $employeeRepository->save(null, [
    'first_name' => 'Transaction',
    'last_name' => 'Check',
    'department' => 'Operations',
    'employment_type' => 'Full-time',
    'job_tier' => 'Entry-Level',
    'employment_status' => 'Active',
    'regularization_status' => null,
    'manager_id' => null,
    'date_hired' => null,
]);
$connection->rollBack();
$rolledBackEmployee = $connection->prepare('SELECT 1 FROM employees WHERE id = :id');
$rolledBackEmployee->execute(['id' => $rolledBackEmployeeId]);
assertUserManagement(
    $rolledBackEmployee->fetchColumn() === false,
    'Employee code generation must remain inside a caller-owned transaction.'
);

fwrite(STDOUT, "User management tests passed.\n");
