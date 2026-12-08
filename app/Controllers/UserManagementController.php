<?php

require_once __DIR__ . '/../Repositories/UserRepository.php';
require_once __DIR__ . '/../Repositories/EmployeeRepository.php';
require_once __DIR__ . '/../Repositories/ExternalPayrollSourceRepository.php';
require_once __DIR__ . '/../Services/RoleAccess.php';
require_once __DIR__ . '/../Services/ExternalEmployeeSyncService.php';

final class UserManagementController
{
    public static function employeeActivity(): never
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

        $user = $_SESSION['user'] ?? [];
        if (!is_array($user) || ($user['role'] ?? null) !== 'superadmin') {
            self::jsonResponse(403, ['success' => false, 'error' => 'You are not allowed to view employee activity.']);
        }

        $employeeId = filter_var($_GET['employee_id'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($employeeId === false) {
            self::jsonResponse(400, ['success' => false, 'error' => 'Choose a valid employee.']);
        }

        try {
            $connection = getDatabaseConnection();
            $statement = $connection->prepare(
                'SELECT id, employee_code, first_name, last_name
                 FROM employees
                 WHERE id = :employee_id'
            );
            $statement->execute(['employee_id' => $employeeId]);
            $employee = $statement->fetch();
            if (!is_array($employee)) {
                self::jsonResponse(404, ['success' => false, 'error' => 'Employee record not found.']);
            }

            $activity = (new ExternalPayrollSourceRepository($connection))
                ->employeeActivity((string) $employee['employee_code']);
            self::jsonResponse(200, [
                'success' => true,
                'employee' => [
                    'id' => (int) $employee['id'],
                    'employee_code' => (string) $employee['employee_code'],
                    'name' => trim((string) $employee['first_name'] . ' ' . (string) $employee['last_name']),
                ],
                'activity' => $activity,
            ]);
        } catch (PDOException $exception) {
            error_log('Employee activity load database error: ' . $exception->getMessage());
            self::jsonResponse(503, [
                'success' => false,
                'error' => 'Employee activity could not be loaded. Confirm payroll migrations 013 and 014 are applied.',
            ]);
        }
    }

    public static function handleRequest(): array
    {
        $user = $_SESSION['user'] ?? [];
        if (!is_array($user) || ($user['role'] ?? null) !== 'superadmin') {
            http_response_code(403);
            return [
                'accounts' => [],
                'employees' => [],
                'departments' => [],
                'activeEmployees' => [],
                'employeeLinkAvailable' => false,
                'loadError' => false,
                'flash' => ['type' => 'error', 'message' => 'Only superadmins can manage user accounts and employee records.'],
            ];
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            self::processAction($user);
        }

        $flash = $_SESSION['users_flash'] ?? null;
        unset($_SESSION['users_flash']);

        try {
            $repository = new UserRepository();
            $employeeRepository = new EmployeeRepository();
            $employeeLinkAvailable = $repository->hasEmployeeLinkColumn();
            return [
                'accounts' => $repository->listAccounts(),
                'employees' => $employeeLinkAvailable ? $repository->listEmployees() : [],
                'allEmployees' => $employeeRepository->listEmployees(),
                'employeeRecords' => $employeeRepository->listEmployees(),
                'departments' => $employeeRepository->listDepartments(),
                'departmentRecords' => $employeeRepository->listDepartmentSummary(),
                'activeEmployees' => $employeeRepository->listActiveEmployees(),
                'employeeLinkAvailable' => $employeeLinkAvailable,
                'activeTab' => in_array($_GET['tab'] ?? null, ['employees', 'departments'], true)
                    ? $_GET['tab']
                    : 'users',
                'loadError' => false,
                'flash' => is_array($flash) ? $flash : null,
            ];
        } catch (PDOException $exception) {
            error_log('User management load database error: ' . $exception->getMessage());
        } catch (RuntimeException $exception) {
            error_log('User management load error: ' . $exception->getMessage());
        }

        return [
            'accounts' => [],
            'employees' => [],
            'allEmployees' => [],
            'employeeRecords' => [],
            'departments' => [],
            'departmentRecords' => [],
            'activeEmployees' => [],
            'activeTab' => 'users',
            'employeeLinkAvailable' => false,
            'loadError' => true,
            'flash' => is_array($flash)
                ? $flash
                : ['type' => 'error', 'message' => 'User and employee records could not be loaded. Check the database connection.'],
        ];
    }

    private static function processAction(array $actor): never
    {
        self::validateCsrfToken();

        $actorId = filter_var($actor['id'] ?? null, FILTER_VALIDATE_INT);
        if ($actorId === false || $actorId === null || $actorId < 1) {
            self::redirect('Your session is invalid. Sign in again.', 'error');
        }

        $action = $_POST['action'] ?? null;
        if (!is_string($action)) {
            self::redirect('Choose a valid user action.', 'error');
        }
        $returnToEmployees = in_array($action, ['create_employee', 'update_employee', 'delete_employee', 'sync_external_employees'], true);

        try {
            $repository = new UserRepository();
            if ($action === 'sync_external_employees') {
                $syncResult = (new ExternalEmployeeSyncService())->sync();
                self::redirectToEmployees(
                    sprintf(
                        'Core HR sync complete: %d employee record(s) updated; %d local record(s) marked inactive.',
                        $syncResult['upserted'],
                        $syncResult['inactive']
                    )
                );
            }

            if ($action === 'create_user') {
                $name = self::requiredString('name', 120);
                $email = strtolower(self::requiredString('email', 254));
                if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    throw new InvalidArgumentException('Enter a valid email address.');
                }

                $password = $_POST['password'] ?? null;
                if (!is_string($password) || strlen($password) < 12 || strlen($password) > 1024) {
                    throw new InvalidArgumentException('Use a password between 12 and 1024 characters.');
                }

                $role = self::role();
                $employeeId = self::optionalEmployeeId(RoleAccess::roleRequiresEmployeeLink($role));
                $repository->createAccount(
                    $name,
                    $email,
                    password_hash($password, PASSWORD_DEFAULT),
                    $role,
                    $employeeId
                );
                self::redirect('User account created.', 'success');
            }

            if ($action === 'update_user') {
                $userId = self::positiveInteger('user_id');
                $name = self::requiredString('name', 120);
                $email = strtolower(self::requiredString('email', 254));
                if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    throw new InvalidArgumentException('Enter a valid email address.');
                }
                $role = self::role();
                $requiresEmployee = RoleAccess::roleRequiresEmployeeLink($role);
                $activeInput = $_POST['is_active'] ?? null;
                if (!is_string($activeInput) || !in_array($activeInput, ['0', '1'], true)) {
                    throw new InvalidArgumentException('Choose a valid account status.');
                }

                $employeeId = self::optionalEmployeeId($requiresEmployee);
                $repository->updateAccount(
                    $userId,
                    $name,
                    $email,
                    $role,
                    $activeInput === '1',
                    $employeeId,
                    $actorId
                );
                if ($userId === $actorId && is_array($_SESSION['user'] ?? null)) {
                    $_SESSION['user']['name'] = $name;
                    $_SESSION['user']['email'] = $email;
                }
                self::redirect('User account updated.', 'success');
            }

            if ($action === 'delete_user') {
                $userId = self::positiveInteger('user_id');
                $repository->deactivateAccount($userId, $actorId);
                self::redirect('User account deactivated. Historical records were retained.', 'success');
            }

            $employeeRepository = new EmployeeRepository();
            if ($action === 'create_employee') {
                $employeeRepository->save(null, self::employeeInput());
                self::redirectToEmployees('Employee created.');
            }

            if ($action === 'update_employee') {
                $employeeId = self::positiveInteger('employee_id');
                $employeeRepository->save($employeeId, self::employeeInput());
                self::redirectToEmployees('Employee updated.');
            }

            if ($action === 'delete_employee') {
                $employeeId = self::positiveInteger('employee_id');
                $employeeRepository->deactivate($employeeId, $actorId);
                self::redirectToEmployees('Employee marked inactive. Related records were retained.');
            }

            throw new InvalidArgumentException('Choose a valid user or employee action.');
        } catch (InvalidArgumentException | DomainException $exception) {
            if ($returnToEmployees) {
                self::redirectToEmployees($exception->getMessage(), 'error');
            }
            self::redirect($exception->getMessage(), 'error');
        } catch (RuntimeException $exception) {
            error_log('External employee sync error: ' . $exception->getMessage());
            if ($returnToEmployees) {
                self::redirectToEmployees('The Core HR employee sync failed: ' . $exception->getMessage(), 'error');
            }
            self::redirect('The Core HR employee sync failed: ' . $exception->getMessage(), 'error');
        } catch (PDOException $exception) {
            error_log('User management save database error: ' . $exception->getMessage());
            if ($returnToEmployees) {
                self::redirectToEmployees('The employee could not be saved. Check the employee details and database connection.', 'error');
            }
            self::redirect('The account could not be saved. Check for a duplicate email or manager assignment.', 'error');
        }
    }

    private static function validateCsrfToken(): void
    {
        $postedToken = $_POST['csrf_token'] ?? null;
        $sessionToken = $_SESSION['csrf_token'] ?? null;
        if (
            !is_string($postedToken)
            || !is_string($sessionToken)
            || !hash_equals($sessionToken, $postedToken)
        ) {
            http_response_code(403);
            exit('Invalid or expired user-management request. Refresh the page and try again.');
        }
    }

    private static function jsonResponse(int $status, array $payload): never
    {
        http_response_code($status);
        echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        exit;
    }

    private static function requiredString(string $field, int $maxLength): string
    {
        $value = $_POST[$field] ?? null;
        if (!is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > $maxLength) {
            throw new InvalidArgumentException('Enter a valid ' . str_replace('_', ' ', $field) . '.');
        }

        return trim($value);
    }

    private static function role(): string
    {
        $role = $_POST['role'] ?? null;
        if (!is_string($role) || !RoleAccess::isSupportedRole($role)) {
            throw new InvalidArgumentException('Choose a supported account role.');
        }

        return $role;
    }

    private static function optionalEmployeeId(bool $required): ?int
    {
        $value = $_POST['employee_id'] ?? '';
        if ($value === '' && !$required) {
            return null;
        }

        $employeeId = filter_var($value, FILTER_VALIDATE_INT);
        if ($employeeId === false || $employeeId === null || $employeeId < 1) {
            throw new InvalidArgumentException(
                $required
                    ? 'Choose an active employee to link to this manager account.'
                    : 'Choose a valid employee to link to this user account.'
            );
        }

        return $employeeId;
    }

    private static function employeeInput(): array
    {
        $firstName = self::requiredString('first_name', 100);
        $lastName = self::requiredString('last_name', 100);
        $department = self::requiredString('department', 100);
        $employmentType = self::choice('employment_type', ['Full-time', 'Part-time', 'Contractual']);
        $jobTier = self::choice('job_tier', ['Entry-Level', 'Supervisory', 'Executive']);
        $employmentStatus = self::choice('employment_status', ['Active', 'Inactive']);
        $regularizationStatus = self::optionalChoice(
            'regularization_status',
            ['Regularized', 'Probationary']
        );

        $managerInput = $_POST['manager_id'] ?? '';
        $managerId = null;
        if ($managerInput !== '') {
            $managerId = filter_var($managerInput, FILTER_VALIDATE_INT);
            if ($managerId === false || $managerId === null || $managerId < 1) {
                throw new InvalidArgumentException('Choose a valid reporting manager.');
            }
        }

        $dateHired = $_POST['date_hired'] ?? '';
        if (!is_string($dateHired)) {
            throw new InvalidArgumentException('Enter a valid hire date.');
        }
        $dateHired = trim($dateHired);
        if ($dateHired !== '') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateHired);
            $dateErrors = DateTimeImmutable::getLastErrors();
            if (
                $date === false
                || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
                || $date->format('Y-m-d') !== $dateHired
            ) {
                throw new InvalidArgumentException('Enter a valid hire date.');
            }
        }

        return [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'department' => $department,
            'employment_type' => $employmentType,
            'job_tier' => $jobTier,
            'employment_status' => $employmentStatus,
            'regularization_status' => $regularizationStatus,
            'manager_id' => $managerId,
            'date_hired' => $dateHired === '' ? null : $dateHired,
        ];
    }

    private static function choice(string $field, array $allowed): string
    {
        $value = $_POST[$field] ?? null;
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new InvalidArgumentException('Choose a valid ' . str_replace('_', ' ', $field) . '.');
        }

        return $value;
    }

    private static function optionalChoice(string $field, array $allowed): ?string
    {
        $value = $_POST[$field] ?? '';
        if (!is_string($value) || ($value !== '' && !in_array($value, $allowed, true))) {
            throw new InvalidArgumentException('Choose a valid ' . str_replace('_', ' ', $field) . '.');
        }

        return $value === '' ? null : $value;
    }

    private static function positiveInteger(string $field): int
    {
        $value = filter_var($_POST[$field] ?? null, FILTER_VALIDATE_INT);
        if ($value === false || $value === null || $value < 1) {
            $label = $field === 'employee_id' ? 'employee' : 'user account';
            throw new InvalidArgumentException('Choose a valid ' . $label . '.');
        }

        return $value;
    }

    private static function redirect(string $message, string $type): never
    {
        $_SESSION['users_flash'] = ['type' => $type, 'message' => $message];
        header('Location: index.php?page=users');
        exit;
    }

    private static function redirectToEmployees(string $message, string $type = 'success'): never
    {
        $_SESSION['users_flash'] = ['type' => $type, 'message' => $message];
        header('Location: index.php?page=users&tab=employees');
        exit;
    }
}
