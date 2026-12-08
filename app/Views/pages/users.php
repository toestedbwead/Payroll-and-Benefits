<?php
require_once __DIR__ . '/../partials/view_guard.php';
require_once __DIR__ . '/../../Services/RoleAccess.php';
preventDirectViewAccess(__FILE__);

$data = is_array($usersPageData ?? null) ? $usersPageData : [];
$accounts = is_array($data['accounts'] ?? null) ? $data['accounts'] : [];
$employees = is_array($data['employees'] ?? null) ? $data['employees'] : [];
$allEmployees = is_array($data['allEmployees'] ?? null) ? $data['allEmployees'] : [];
$employeeRecords = is_array($data['employeeRecords'] ?? null) ? $data['employeeRecords'] : [];
$departmentRecords = is_array($data['departmentRecords'] ?? null) ? $data['departmentRecords'] : [];
$departments = is_array($data['departments'] ?? null) ? $data['departments'] : [];
$activeEmployees = is_array($data['activeEmployees'] ?? null) ? $data['activeEmployees'] : [];
$activeTab = in_array($data['activeTab'] ?? null, ['users', 'employees', 'departments'], true)
    ? $data['activeTab']
    : 'users';
$employeeLinkAvailable = ($data['employeeLinkAvailable'] ?? false) === true;
$flash = is_array($data['flash'] ?? null) ? $data['flash'] : null;
$currentUserId = filter_var($_SESSION['user']['id'] ?? null, FILTER_VALIDATE_INT);
$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$supportedRoles = RoleAccess::roles();
$csrfToken = isset($_SESSION['csrf_token']) && is_string($_SESSION['csrf_token'])
    ? $_SESSION['csrf_token']
    : '';
$employeeById = [];
foreach ($allEmployees as $employee) {
    $employeeById[(int) $employee['id']] = $employee;
}
$accountIdByEmployeeId = [];
foreach ($accounts as $account) {
    $linkedEmployeeId = filter_var($account['employee_id'] ?? null, FILTER_VALIDATE_INT);
    if ($linkedEmployeeId !== false && $linkedEmployeeId !== null) {
        $accountIdByEmployeeId[$linkedEmployeeId] = (int) $account['id'];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>USERS | Payroll &amp; Benefits</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gray-100 font-sans antialiased">
    <div class="flex h-screen flex-col overflow-hidden">
        <?php require __DIR__ . '/../partials/workspace_header.php'; ?>
        <div class="flex min-h-0 flex-1 overflow-hidden">
            <?php require __DIR__ . '/../partials/sidebar.php'; ?>
            <main class="flex min-w-0 flex-1 flex-col overflow-hidden">
                <div class="mx-auto w-full max-w-7xl flex-1 space-y-6 overflow-y-auto p-5 sm:p-8">
                    <div class="flex flex-wrap items-end justify-between gap-4">
                        <div>
                            <h1 class="text-2xl font-bold text-gray-900">USERS</h1>
                            <p class="mt-1 text-sm text-gray-500"><?= match ($activeTab) {
                                'employees' => 'Employee records are synchronized from Core HR and use its employee codes.',
                                'departments' => 'Departments are listed from the department values assigned to Core HR employees.',
                                default => 'Manage system accounts, roles, and access.',
                            } ?></p>
                        </div>
                        <?php if (!($data['loadError'] ?? false)): ?>
                            <div class="flex items-center gap-2">
                                <?php if (in_array($activeTab, ['employees', 'departments'], true)): ?>
                                    <form method="post" action="index.php?page=users&amp;tab=<?= rawurlencode($activeTab) ?>">
                                        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                                        <input type="hidden" name="action" value="sync_external_employees">
                                        <button type="submit" class="inline-flex items-center gap-2 rounded-lg border border-blue-200 bg-blue-50 px-4 py-2.5 text-sm font-semibold text-blue-700 hover:bg-blue-100">
                                            <i class="bi bi-arrow-repeat" aria-hidden="true"></i>Sync Core HR
                                        </button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($activeTab !== 'departments'): ?>
                                    <button id="<?= $activeTab === 'employees' ? 'openCreateEmployee' : 'openCreateUser' ?>" type="button" class="inline-flex items-center gap-2 rounded-lg bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800">
                                        <i class="bi bi-person-plus" aria-hidden="true"></i><?= $activeTab === 'employees' ? 'Add employee' : 'Add user' ?>
                                    </button>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if ($flash !== null): ?>
                        <?php $notice = $flash; require __DIR__ . '/../partials/flash_notice.php'; ?>
                    <?php endif; ?>

                    <?php if ($data['loadError'] ?? false): ?>
                        <div role="alert" class="rounded-xl border border-rose-200 bg-rose-50 p-5 text-sm text-rose-800">
                            User accounts could not be loaded. Check the database connection and try again.
                        </div>
                    <?php else: ?>
                        <?php if (!$employeeLinkAvailable): ?>
                            <div role="status" class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                                Linking user accounts to employees is unavailable until <code>008_compensation_workflow_migration.sql</code> has been applied.
                            </div>
                        <?php endif; ?>

                        <nav class="flex gap-2 border-b border-gray-200" aria-label="User management sections">
                            <a href="index.php?page=users&amp;tab=users" aria-current="<?= $activeTab === 'users' ? 'page' : 'false' ?>"
                               class="border-b-2 px-4 py-3 text-sm font-semibold <?= $activeTab === 'users' ? 'border-blue-600 text-blue-700' : 'border-transparent text-gray-500 hover:text-gray-800' ?>">User accounts</a>
                            <a href="index.php?page=users&amp;tab=employees" aria-current="<?= $activeTab === 'employees' ? 'page' : 'false' ?>"
                               class="border-b-2 px-4 py-3 text-sm font-semibold <?= $activeTab === 'employees' ? 'border-blue-600 text-blue-700' : 'border-transparent text-gray-500 hover:text-gray-800' ?>">Employees</a>
                            <a href="index.php?page=users&amp;tab=departments" aria-current="<?= $activeTab === 'departments' ? 'page' : 'false' ?>"
                               class="border-b-2 px-4 py-3 text-sm font-semibold <?= $activeTab === 'departments' ? 'border-blue-600 text-blue-700' : 'border-transparent text-gray-500 hover:text-gray-800' ?>">Departments</a>
                        </nav>

                        <?php if ($activeTab === 'users'): ?>
                        <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm">
                            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-5 py-4 sm:px-7">
                                <div>
                                    <h2 class="text-lg font-semibold text-gray-900">User accounts</h2>
                                    <p class="mt-1 text-sm text-gray-500"><?= count($accounts) ?> account<?= count($accounts) === 1 ? '' : 's' ?> · passwords are never displayed</p>
                                </div>
                            </div>
                            <p class="border-b border-gray-100 px-5 py-3 text-sm text-gray-600 sm:px-7">
                                To give an employee sign-in access, create an account and link their employee record. Managers must be linked to an active employee.
                            </p>
                            <?php if ($accounts === []): ?>
                                <p class="p-6 text-sm text-gray-500">No user accounts were found.</p>
                            <?php else: ?>
                                <div class="overflow-x-auto">
                                    <table class="w-full min-w-[980px] text-left text-sm">
                                        <thead class="bg-gray-50 text-xs uppercase tracking-wide text-gray-500">
                                            <tr>
                                                <th scope="col" class="px-5 py-3 font-semibold">Name</th>
                                                <th scope="col" class="px-5 py-3 font-semibold">Email</th>
                                                <th scope="col" class="px-5 py-3 font-semibold">Role</th>
                                                <th scope="col" class="px-5 py-3 font-semibold">Employee</th>
                                                <th scope="col" class="px-5 py-3 font-semibold">Status</th>
                                                <th scope="col" class="px-5 py-3 font-semibold">Created</th>
                                                <th scope="col" class="px-5 py-3 font-semibold">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-100">
                                            <?php foreach ($accounts as $account): ?>
                                                <?php
                                                $accountId = (int) $account['id'];
                                                $isCurrentUser = $currentUserId !== false
                                                    && $currentUserId !== null
                                                    && $accountId === $currentUserId;
                                                $accountRole = is_string($account['role'] ?? null) ? $account['role'] : '';
                                                $employeeId = filter_var($account['employee_id'] ?? null, FILTER_VALIDATE_INT);
                                                $linkedEmployee = $employeeId !== false && $employeeId !== null
                                                    ? ($employeeById[$employeeId] ?? null)
                                                    : null;
                                                $linkedEmployeeName = is_array($linkedEmployee)
                                                    ? trim((string) $linkedEmployee['first_name'] . ' ' . (string) $linkedEmployee['last_name'])
                                                    : '';
                                                ?>
                                                <tr class="align-middle">
                                                    <td class="whitespace-nowrap px-5 py-4 font-medium text-gray-900">
                                                        <?= $escape((string) $account['name']) ?>
                                                        <?php if ($isCurrentUser): ?><span class="ml-1 text-xs font-normal text-blue-600">(you)</span><?php endif; ?>
                                                    </td>
                                                    <td class="whitespace-nowrap px-5 py-4 text-gray-600"><?= $escape((string) $account['email']) ?></td>
                                                    <td class="whitespace-nowrap px-5 py-4 text-gray-700"><?= $escape(RoleAccess::roleLabel($accountRole)) ?></td>
                                                    <td class="px-5 py-4 text-gray-600">
                                                        <?php if ($linkedEmployeeName !== ''): ?>
                                                            <span><?= $escape($linkedEmployeeName) ?></span>
                                                            <span class="text-xs text-gray-400">#<?= (int) $employeeId ?></span>
                                                            <?php if (($linkedEmployee['employment_status'] ?? null) !== 'Active'): ?>
                                                                <span class="text-xs text-amber-700">(inactive)</span>
                                                            <?php endif; ?>
                                                        <?php elseif ($employeeId !== false && $employeeId !== null): ?>
                                                            <span>Employee #<?= (int) $employeeId ?></span>
                                                        <?php else: ?>
                                                            <span class="text-gray-400">—</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="whitespace-nowrap px-5 py-4">
                                                        <?php if ((int) $account['is_active'] === 1): ?>
                                                            <span class="inline-flex rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-700">Active</span>
                                                        <?php else: ?>
                                                            <span class="inline-flex rounded-full bg-gray-100 px-2.5 py-1 text-xs font-medium text-gray-600">Inactive</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="whitespace-nowrap px-5 py-4 text-gray-500"><?= $escape((string) ($account['created_at'] ?? '—')) ?></td>
                                                    <td class="whitespace-nowrap px-5 py-4">
                                                        <div class="flex items-center gap-2">
                                                            <button type="button"
                                                                    class="edit-user-button inline-flex items-center gap-1.5 rounded-lg border border-gray-300 px-3 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                                                                    data-user-id="<?= $accountId ?>"
                                                                    data-user-name="<?= $escape((string) $account['name']) ?>"
                                                                    data-user-email="<?= $escape((string) $account['email']) ?>"
                                                                    data-user-role="<?= $escape($accountRole) ?>"
                                                                    data-user-active="<?= (int) $account['is_active'] === 1 ? '1' : '0' ?>"
                                                                    data-user-employee="<?= $employeeId !== false && $employeeId !== null ? (int) $employeeId : '' ?>"
                                                                    data-user-self="<?= $isCurrentUser ? '1' : '0' ?>">
                                                                <i class="bi bi-pencil" aria-hidden="true"></i>Edit
                                                            </button>
                                                            <button type="button"
                                                                    class="delete-user-button inline-flex items-center gap-1.5 rounded-lg border border-rose-200 px-3 py-2 text-xs font-semibold text-rose-700 hover:bg-rose-50 disabled:cursor-not-allowed disabled:opacity-40"
                                                                    data-user-id="<?= $accountId ?>"
                                                                    data-user-name="<?= $escape((string) $account['name']) ?>"
                                                                    <?= $isCurrentUser ? 'disabled title="You cannot delete your own account."' : '' ?>>
                                                                <i class="bi bi-trash3" aria-hidden="true"></i>Delete
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </section>
                        <?php elseif ($activeTab === 'employees'): ?>
                        <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm">
                            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-5 py-4 sm:px-7">
                                <div>
                                    <h2 class="text-lg font-semibold text-gray-900">Employee directory</h2>
                                    <p class="mt-1 text-sm text-gray-500"><?= count($employeeRecords) ?> employee record<?= count($employeeRecords) === 1 ? '' : 's' ?> · salary, grade, and performance data are managed in Compensation Planning</p>
                                </div>
                            </div>
                            <?php if ($employeeRecords === []): ?>
                                <p class="p-6 text-sm text-gray-500">No employee records were found. Add an employee to create the first record.</p>
                            <?php else: ?>
                                <div class="overflow-x-auto">
                                    <table class="w-full min-w-[1100px] text-left text-sm">
                                        <thead class="bg-gray-50 text-xs uppercase tracking-wide text-gray-500">
                                            <tr>
                                                <th scope="col" class="px-5 py-3 font-semibold">Employee</th>
                                                <th scope="col" class="px-5 py-3 font-semibold">Department</th>
                                                <th scope="col" class="px-5 py-3 font-semibold">Employment</th>
                                                <th scope="col" class="px-5 py-3 font-semibold">Job tier</th>
                                                <th scope="col" class="px-5 py-3 font-semibold">Manager</th>
                                                <th scope="col" class="px-5 py-3 font-semibold">Hire date</th>
                                                <th scope="col" class="px-5 py-3 font-semibold">Status</th>
                                                <th scope="col" class="px-5 py-3 font-semibold">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-100">
                                            <?php foreach ($employeeRecords as $employee): ?>
                                                <?php
                                                $employeeId = (int) $employee['id'];
                                                $employeeName = trim((string) $employee['first_name'] . ' ' . (string) $employee['last_name']);
                                                $employeeIsActive = ($employee['employment_status'] ?? null) === 'Active';
                                                $managerName = trim((string) ($employee['manager_first_name'] ?? '') . ' ' . (string) ($employee['manager_last_name'] ?? ''));
                                                ?>
                                                <tr class="align-middle">
                                                    <td class="whitespace-nowrap px-5 py-4">
                                                        <div class="font-medium text-gray-900"><?= $escape($employeeName) ?></div>
                                                        <div class="mt-1 text-xs text-gray-500"><?= $escape((string) $employee['employee_code']) ?> · ID <?= $employeeId ?></div>
                                                        <?php if (!empty($employee['external_email'])): ?>
                                                            <div class="mt-1 text-xs text-gray-500"><?= $escape((string) $employee['external_email']) ?></div>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="whitespace-nowrap px-5 py-4 text-gray-600">
                                                        <?= $escape((string) ($employee['department_name'] ?? $employee['department'])) ?>
                                                        <?php if (!empty($employee['external_position'])): ?>
                                                            <span class="block max-w-56 truncate text-xs text-gray-400"><?= $escape((string) $employee['external_position']) ?></span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="whitespace-nowrap px-5 py-4 text-gray-600">
                                                        <?= $escape((string) ($employee['employment_type'] ?? '—')) ?>
                                                        <?php if (!empty($employee['regularization_status'])): ?>
                                                            <span class="block text-xs text-gray-400"><?= $escape((string) $employee['regularization_status']) ?></span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="whitespace-nowrap px-5 py-4 text-gray-600"><?= $escape((string) ($employee['job_tier'] ?? '—')) ?></td>
                                                    <td class="whitespace-nowrap px-5 py-4 text-gray-600"><?= $managerName !== '' ? $escape($managerName) : '—' ?></td>
                                                    <td class="whitespace-nowrap px-5 py-4 text-gray-500"><?= $escape((string) ($employee['date_hired'] ?? '—')) ?></td>
                                                    <td class="whitespace-nowrap px-5 py-4">
                                                        <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-medium <?= $employeeIsActive ? 'bg-emerald-50 text-emerald-700' : 'bg-gray-100 text-gray-600' ?>">
                                                            <?= $employeeIsActive ? 'Active' : 'Inactive' ?>
                                                        </span>
                                                    </td>
                                                    <td class="whitespace-nowrap px-5 py-4">
                                                        <div class="flex items-center gap-2">
                                                            <button type="button"
                                                                    class="employee-activity-button inline-flex items-center gap-1.5 rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-xs font-semibold text-blue-700 hover:bg-blue-100"
                                                                    data-employee-id="<?= $employeeId ?>"
                                                                    data-employee-name="<?= $escape($employeeName) ?>"
                                                                    data-employee-code="<?= $escape((string) $employee['employee_code']) ?>">
                                                                <i class="bi bi-clock-history" aria-hidden="true"></i>View activity
                                                            </button>
                                                            <button type="button"
                                                                    class="edit-employee-button inline-flex items-center gap-1.5 rounded-lg border border-gray-300 px-3 py-2 text-xs font-semibold text-gray-700 hover:bg-gray-50"
                                                                    data-employee-id="<?= $employeeId ?>"
                                                                    data-employee-code="<?= $escape((string) $employee['employee_code']) ?>"
                                                                    data-first-name="<?= $escape((string) $employee['first_name']) ?>"
                                                                    data-last-name="<?= $escape((string) $employee['last_name']) ?>"
                                                                    data-department="<?= $escape((string) $employee['department']) ?>"
                                                                    data-employment-type="<?= $escape((string) ($employee['employment_type'] ?? 'Full-time')) ?>"
                                                                    data-job-tier="<?= $escape((string) ($employee['job_tier'] ?? 'Entry-Level')) ?>"
                                                                    data-employment-status="<?= $escape((string) ($employee['employment_status'] ?? 'Inactive')) ?>"
                                                                    data-regularization-status="<?= $escape((string) ($employee['regularization_status'] ?? '')) ?>"
                                                                    data-manager-id="<?= $employee['manager_id'] === null ? '' : (int) $employee['manager_id'] ?>"
                                                                    data-date-hired="<?= $escape((string) ($employee['date_hired'] ?? '')) ?>">
                                                                <i class="bi bi-pencil" aria-hidden="true"></i>Edit
                                                            </button>
                                                            <button type="button"
                                                                    class="delete-employee-button inline-flex items-center gap-1.5 rounded-lg border border-rose-200 px-3 py-2 text-xs font-semibold text-rose-700 hover:bg-rose-50 disabled:cursor-not-allowed disabled:opacity-40"
                                                                    data-employee-id="<?= $employeeId ?>"
                                                                    data-employee-name="<?= $escape($employeeName) ?>"
                                                                    <?= $employeeIsActive ? '' : 'disabled title="Employee is already inactive."' ?>>
                                                                <i class="bi bi-person-dash" aria-hidden="true"></i>Deactivate
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </section>
                        <?php else: ?>
                        <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm">
                            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-5 py-4 sm:px-7">
                                <div>
                                    <h2 class="text-lg font-semibold text-gray-900">Departments from Core HR</h2>
                                    <p class="mt-1 text-sm text-gray-500"><?= count($departmentRecords) ?> department<?= count($departmentRecords) === 1 ? '' : 's' ?> · based on employee records</p>
                                </div>
                            </div>
                            <?php if ($departmentRecords === []): ?>
                                <p class="p-6 text-sm text-gray-500">No department values were found in the employee records.</p>
                            <?php else: ?>
                                <div class="overflow-x-auto">
                                    <table class="w-full min-w-[560px] text-left text-sm">
                                        <thead class="bg-gray-50 text-xs uppercase tracking-wide text-gray-500">
                                            <tr>
                                                <th scope="col" class="px-5 py-3 font-semibold">Department</th>
                                                <th scope="col" class="px-5 py-3 font-semibold">Employees</th>
                                                <th scope="col" class="px-5 py-3 font-semibold">Active employees</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-100">
                                            <?php foreach ($departmentRecords as $department): ?>
                                                <tr>
                                                    <td class="px-5 py-4 font-medium text-gray-900"><?= $escape((string) $department['department_name']) ?></td>
                                                    <td class="px-5 py-4 text-gray-600"><?= (int) $department['employee_count'] ?></td>
                                                    <td class="px-5 py-4 text-gray-600"><?= (int) $department['active_employee_count'] ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </section>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </main>
        </div>
    </div>

    <dialog id="createUserDialog" aria-labelledby="createUserTitle" class="m-auto max-h-[90vh] w-[min(42rem,calc(100vw-2rem))] max-w-none overflow-y-auto rounded-2xl border border-gray-200 p-0 shadow-2xl backdrop:bg-slate-950/40">
        <div class="p-5 sm:p-7">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h2 id="createUserTitle" class="text-xl font-semibold text-gray-900">Add user</h2>
                    <p class="mt-1 text-sm text-gray-500">New passwords must be at least 12 characters and are stored as hashes.</p>
                </div>
                <button type="button" data-close-dialog="createUserDialog" aria-label="Close" class="rounded-lg p-2 text-gray-400 hover:bg-gray-100 hover:text-gray-700">
                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                </button>
            </div>
            <form method="post" action="index.php?page=users" class="mt-6 space-y-4">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                <input type="hidden" name="action" value="create_user">
                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="text-sm font-medium text-gray-700">
                        Full name
                        <input name="name" maxlength="120" required autocomplete="name" class="mt-1.5 block w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm">
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        Email
                        <input name="email" type="email" maxlength="254" required autocomplete="email" class="mt-1.5 block w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm">
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        Role
                        <select id="createUserRole" name="role" required class="mt-1.5 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm">
                            <?php foreach ($supportedRoles as $role): ?>
                                <option value="<?= $escape($role) ?>" <?= $role === 'admin' ? 'selected' : '' ?> <?= RoleAccess::roleRequiresEmployeeLink($role) && !$employeeLinkAvailable ? 'disabled' : '' ?>>
                                    <?= $escape(RoleAccess::roleLabel($role)) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label id="createEmployeeField" class="text-sm font-medium text-gray-700 sm:col-span-2">
                        Link an employee <span class="font-normal text-gray-400">(required for managers and employee accounts)</span>
                        <select id="createEmployeeId" name="employee_id" <?= $employeeLinkAvailable ? '' : 'disabled' ?> class="mt-1.5 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm">
                            <option value="">No employee link</option>
                            <?php foreach ($employees as $employee): ?>
                                <?php $employeeName = trim((string) $employee['first_name'] . ' ' . (string) $employee['last_name']); ?>
                                <option value="<?= (int) $employee['id'] ?>">
                                    #<?= (int) $employee['id'] ?> · <?= $escape($employeeName) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label id="createPasswordField" class="text-sm font-medium text-gray-700 sm:col-span-2">
                        Initial password
                        <input name="password" type="password" minlength="12" maxlength="1024" required autocomplete="new-password" class="mt-1.5 block w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm">
                    </label>
                </div>
                <div class="flex justify-end gap-3 border-t border-gray-100 pt-5">
                    <button type="button" data-close-dialog="createUserDialog" class="rounded-lg border border-gray-300 px-4 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50">Cancel</button>
                    <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800">Create user</button>
                </div>
            </form>
        </div>
    </dialog>

    <dialog id="editUserDialog" aria-labelledby="editUserTitle" class="m-auto max-h-[90vh] w-[min(42rem,calc(100vw-2rem))] max-w-none overflow-y-auto rounded-2xl border border-gray-200 p-0 shadow-2xl backdrop:bg-slate-950/40">
        <div class="p-5 sm:p-7">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h2 id="editUserTitle" class="text-xl font-semibold text-gray-900">Edit user</h2>
                    <p class="mt-1 text-sm text-gray-500">Update account details, access role, employee link, or status.</p>
                </div>
                <button type="button" data-close-dialog="editUserDialog" aria-label="Close" class="rounded-lg p-2 text-gray-400 hover:bg-gray-100 hover:text-gray-700">
                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                </button>
            </div>
            <form id="editUserForm" method="post" action="index.php?page=users" class="mt-6 space-y-4">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                <input type="hidden" name="action" value="update_user">
                <input type="hidden" id="editUserId" name="user_id">
                <input type="hidden" id="lockedRole" name="role" disabled>
                <input type="hidden" id="lockedStatus" name="is_active" disabled>
                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="text-sm font-medium text-gray-700">
                        Full name
                        <input id="editUserName" name="name" maxlength="120" required class="mt-1.5 block w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm">
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        Email
                        <input id="editUserEmail" name="email" type="email" maxlength="254" required class="mt-1.5 block w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm">
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        Role
                        <select id="editUserRole" name="role" required class="mt-1.5 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm">
                            <option value="" disabled>Choose role</option>
                            <?php foreach ($supportedRoles as $role): ?>
                                <option value="<?= $escape($role) ?>" <?= RoleAccess::roleRequiresEmployeeLink($role) && !$employeeLinkAvailable ? 'disabled' : '' ?>><?= $escape(RoleAccess::roleLabel($role)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        Status
                        <select id="editUserStatus" name="is_active" required class="mt-1.5 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm">
                            <option value="1">Active</option>
                            <option value="0">Inactive</option>
                        </select>
                    </label>
                    <label id="editEmployeeField" class="text-sm font-medium text-gray-700 sm:col-span-2">
                        Linked employee <span class="font-normal text-gray-400">(required for managers and employee accounts)</span>
                        <select id="editUserEmployeeId" name="employee_id" <?= $employeeLinkAvailable ? '' : 'disabled' ?> class="mt-1.5 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm">
                            <option value="">No employee link</option>
                            <?php foreach ($allEmployees as $employee): ?>
                                <?php $employeeName = trim((string) $employee['first_name'] . ' ' . (string) $employee['last_name']); ?>
                                <?php $linkedAccountId = $accountIdByEmployeeId[(int) $employee['id']] ?? ''; ?>
                                <option value="<?= (int) $employee['id'] ?>" data-active="<?= ($employee['employment_status'] ?? null) === 'Active' ? '1' : '0' ?>" data-linked-user-id="<?= $linkedAccountId ?>">
                                    #<?= (int) $employee['id'] ?> · <?= $escape($employeeName) ?><?= ($employee['employment_status'] ?? null) === 'Active' ? '' : ' (Inactive)' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                </div>
                <p id="selfEditNotice" class="hidden rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">Your own role and active status cannot be changed here.</p>
                <div class="flex justify-end gap-3 border-t border-gray-100 pt-5">
                    <button type="button" data-close-dialog="editUserDialog" class="rounded-lg border border-gray-300 px-4 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50">Cancel</button>
                    <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800">Review changes</button>
                </div>
            </form>
        </div>
    </dialog>

    <dialog id="saveChangesDialog" aria-labelledby="saveChangesTitle" class="m-auto w-[min(28rem,calc(100vw-2rem))] max-w-none rounded-2xl border border-gray-200 p-0 shadow-2xl backdrop:bg-slate-950/40">
        <div class="p-6">
            <h2 id="saveChangesTitle" class="text-lg font-semibold text-gray-900">Save these changes?</h2>
            <p class="mt-2 text-sm leading-6 text-gray-600">The account or employee details will be updated. Marking an employee inactive also deactivates their linked manager login.</p>
            <div class="mt-6 flex justify-end gap-3">
                <button id="cancelSaveChanges" type="button" class="rounded-lg border border-gray-300 px-4 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50">Go back</button>
                <button id="confirmSaveChanges" type="button" class="rounded-lg bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800">Save changes</button>
            </div>
        </div>
    </dialog>

    <dialog id="deleteUserDialog" aria-labelledby="deleteUserTitle" class="m-auto w-[min(28rem,calc(100vw-2rem))] max-w-none rounded-2xl border border-gray-200 p-0 shadow-2xl backdrop:bg-slate-950/40">
        <div class="p-6">
            <div class="flex items-start gap-3">
                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-rose-50 text-rose-600">
                    <i class="bi bi-trash3" aria-hidden="true"></i>
                </span>
                <div>
                    <h2 id="deleteUserTitle" class="text-lg font-semibold text-gray-900">Delete user?</h2>
                    <p class="mt-2 text-sm leading-6 text-gray-600">
                        <span id="deleteUserName" class="font-semibold text-gray-900"></span> will be deactivated and can no longer sign in. Existing historical records will be retained.
                    </p>
                </div>
            </div>
            <form id="deleteUserForm" method="post" action="index.php?page=users" class="mt-6 flex justify-end gap-3">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                <input type="hidden" name="action" value="delete_user">
                <input type="hidden" id="deleteUserId" name="user_id">
                <button type="button" data-close-dialog="deleteUserDialog" class="rounded-lg border border-gray-300 px-4 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50">Cancel</button>
                <button type="submit" class="rounded-lg bg-rose-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-rose-700">Delete user</button>
            </form>
        </div>
    </dialog>

    <dialog id="createEmployeeDialog" aria-labelledby="createEmployeeTitle" class="m-auto max-h-[90vh] w-[min(48rem,calc(100vw-2rem))] max-w-none overflow-y-auto rounded-2xl border border-gray-200 p-0 shadow-2xl backdrop:bg-slate-950/40">
        <div class="p-5 sm:p-7">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h2 id="createEmployeeTitle" class="text-xl font-semibold text-gray-900">Add employee</h2>
                    <p class="mt-1 text-sm text-gray-500">Enter employee master data. Compensation details can be added in Compensation Planning.</p>
                </div>
                <button type="button" data-close-dialog="createEmployeeDialog" aria-label="Close" class="rounded-lg p-2 text-gray-400 hover:bg-gray-100 hover:text-gray-700">
                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                </button>
            </div>
            <form method="post" action="index.php?page=users&amp;tab=employees" class="mt-6 space-y-4">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                <input type="hidden" name="action" value="create_employee">
                <div class="grid gap-4 sm:grid-cols-2">
                    <p class="rounded-lg bg-gray-50 px-3 py-2.5 text-sm text-gray-600 sm:col-span-2">
                        Employee code is generated automatically after saving (for example, <span class="font-semibold text-gray-800">EMP-000009</span>).
                    </p>
                    <label class="text-sm font-medium text-gray-700">
                        Department
                        <input name="department" list="employeeDepartmentOptions" maxlength="100" required class="mt-1.5 block w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm">
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        First name
                        <input name="first_name" maxlength="100" required autocomplete="given-name" class="mt-1.5 block w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm">
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        Last name
                        <input name="last_name" maxlength="100" required autocomplete="family-name" class="mt-1.5 block w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm">
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        Employment type
                        <select name="employment_type" required class="mt-1.5 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm">
                            <?php foreach (['Full-time', 'Part-time', 'Contractual'] as $type): ?><option value="<?= $escape($type) ?>"><?= $escape($type) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        Job tier
                        <select name="job_tier" required class="mt-1.5 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm">
                            <?php foreach (['Entry-Level', 'Supervisory', 'Executive'] as $tier): ?><option value="<?= $escape($tier) ?>"><?= $escape($tier) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        Regularization
                        <select name="regularization_status" class="mt-1.5 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm">
                            <option value="">Not set</option>
                            <?php foreach (['Regularized', 'Probationary'] as $status): ?><option value="<?= $escape($status) ?>"><?= $escape($status) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        Reporting manager
                        <span class="font-normal text-gray-400">(active employees)</span>
                        <select name="manager_id" class="mt-1.5 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm">
                            <option value="">No manager assigned</option>
                            <?php foreach ($activeEmployees as $manager): ?>
                                <?php $managerName = trim((string) $manager['first_name'] . ' ' . (string) $manager['last_name']); ?>
                                <option value="<?= (int) $manager['id'] ?>"><?= $escape($managerName) ?> · <?= $escape((string) $manager['employee_code']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        Hire date
                        <input name="date_hired" type="date" class="mt-1.5 block w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm">
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        Employment status
                        <select name="employment_status" required class="mt-1.5 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm">
                            <option value="Active" selected>Active</option>
                            <option value="Inactive">Inactive</option>
                        </select>
                    </label>
                </div>
                <datalist id="employeeDepartmentOptions">
                    <?php foreach ($departments as $department): ?><option value="<?= $escape((string) $department['department_name']) ?>"><?php endforeach; ?>
                </datalist>
                <div class="flex justify-end gap-3 border-t border-gray-100 pt-5">
                    <button type="button" data-close-dialog="createEmployeeDialog" class="rounded-lg border border-gray-300 px-4 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50">Cancel</button>
                    <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800">Create employee</button>
                </div>
            </form>
        </div>
    </dialog>

    <dialog id="editEmployeeDialog" aria-labelledby="editEmployeeTitle" class="m-auto max-h-[90vh] w-[min(48rem,calc(100vw-2rem))] max-w-none overflow-y-auto rounded-2xl border border-gray-200 p-0 shadow-2xl backdrop:bg-slate-950/40">
        <div class="p-5 sm:p-7">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <h2 id="editEmployeeTitle" class="text-xl font-semibold text-gray-900">Edit employee</h2>
                    <p class="mt-1 text-sm text-gray-500">Update employee details. Inactive employee records can be reactivated here.</p>
                </div>
                <button type="button" data-close-dialog="editEmployeeDialog" aria-label="Close" class="rounded-lg p-2 text-gray-400 hover:bg-gray-100 hover:text-gray-700">
                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                </button>
            </div>
            <form id="editEmployeeForm" method="post" action="index.php?page=users&amp;tab=employees" class="mt-6 space-y-4">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                <input type="hidden" name="action" value="update_employee">
                <input type="hidden" id="editEmployeeRecordId" name="employee_id">
                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="text-sm font-medium text-gray-700">
                        Employee code <span class="font-normal text-gray-400">(system generated)</span>
                        <input id="editEmployeeCode" readonly class="mt-1.5 block w-full rounded-lg border border-gray-300 bg-gray-50 px-3 py-2.5 text-sm text-gray-500">
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        Department
                        <input id="editEmployeeDepartment" name="department" list="employeeDepartmentOptions" maxlength="100" required class="mt-1.5 block w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm">
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        First name
                        <input id="editEmployeeFirstName" name="first_name" maxlength="100" required class="mt-1.5 block w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm">
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        Last name
                        <input id="editEmployeeLastName" name="last_name" maxlength="100" required class="mt-1.5 block w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm">
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        Employment type
                        <select id="editEmployeeType" name="employment_type" required class="mt-1.5 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm">
                            <?php foreach (['Full-time', 'Part-time', 'Contractual'] as $type): ?><option value="<?= $escape($type) ?>"><?= $escape($type) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        Job tier
                        <select id="editEmployeeTier" name="job_tier" required class="mt-1.5 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm">
                            <?php foreach (['Entry-Level', 'Supervisory', 'Executive'] as $tier): ?><option value="<?= $escape($tier) ?>"><?= $escape($tier) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        Regularization
                        <select id="editEmployeeRegularization" name="regularization_status" class="mt-1.5 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm">
                            <option value="">Not set</option>
                            <?php foreach (['Regularized', 'Probationary'] as $status): ?><option value="<?= $escape($status) ?>"><?= $escape($status) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        Reporting manager
                        <span class="font-normal text-gray-400">(active employees)</span>
                        <select id="editEmployeeManager" class="mt-1.5 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm">
                            <option value="" disabled>Select a Manager account</option>
                            <option value="__none__">No manager assigned</option>
                            <?php foreach ($activeEmployees as $manager): ?>
                                <?php $managerName = trim((string) $manager['first_name'] . ' ' . (string) $manager['last_name']); ?>
                                <option value="<?= (int) $manager['id'] ?>"><?= $escape($managerName) ?> · <?= $escape((string) $manager['employee_code']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <input type="hidden" id="editEmployeeManagerId" name="manager_id">
                    <label class="text-sm font-medium text-gray-700">
                        Hire date
                        <input id="editEmployeeHireDate" name="date_hired" type="date" class="mt-1.5 block w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm">
                    </label>
                    <label class="text-sm font-medium text-gray-700">
                        Employment status
                        <select id="editEmployeeStatus" name="employment_status" required class="mt-1.5 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2.5 text-sm">
                            <option value="Active">Active</option>
                            <option value="Inactive">Inactive</option>
                        </select>
                    </label>
                </div>
                <div class="flex justify-end gap-3 border-t border-gray-100 pt-5">
                    <button type="button" data-close-dialog="editEmployeeDialog" class="rounded-lg border border-gray-300 px-4 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50">Cancel</button>
                    <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800">Review changes</button>
                </div>
            </form>
        </div>
    </dialog>

    <dialog id="employeeActivityDialog" aria-labelledby="employeeActivityTitle" class="m-auto max-h-[90vh] w-[min(76rem,calc(100vw-2rem))] max-w-none overflow-hidden rounded-2xl border border-gray-200 p-0 shadow-2xl backdrop:bg-slate-950/40">
        <div class="flex max-h-[90vh] flex-col">
            <header class="flex items-start justify-between gap-4 border-b border-gray-100 p-5 sm:p-7">
                <div>
                    <h2 id="employeeActivityTitle" class="text-xl font-semibold text-gray-900">Employee activity</h2>
                    <p id="employeeActivityIdentity" class="mt-1 text-sm text-gray-500"></p>
                    <p class="mt-1 text-xs text-gray-400">Read-only imported history. Attendance, leave, and overtime appear here only after their source data has been synced.</p>
                </div>
                <button type="button" data-close-dialog="employeeActivityDialog" aria-label="Close" class="rounded-lg p-2 text-gray-400 hover:bg-gray-100 hover:text-gray-700">
                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                </button>
            </header>
            <div class="min-h-0 flex-1 overflow-y-auto p-5 sm:p-7">
                <p id="employeeActivityLoading" role="status" class="text-sm text-gray-500">Loading employee activity…</p>
                <p id="employeeActivityError" role="alert" class="hidden rounded-lg border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800"></p>
                <div id="employeeActivityContent" class="hidden space-y-6">
                    <?php foreach ([
                        'attendance' => ['Attendance', 'attendance'],
                        'leave' => ['Leave history', 'leave'],
                        'overtime' => ['Overtime', 'overtime'],
                    ] as $activityKey => [$activityTitle, $activityId]): ?>
                        <section class="overflow-hidden rounded-xl border border-gray-200">
                            <div class="border-b border-gray-100 bg-gray-50 px-4 py-3">
                                <h3 class="font-semibold text-gray-900"><?= $escape($activityTitle) ?> <span id="employee<?= ucfirst($activityId) ?>Count" class="ml-1 text-xs font-normal text-gray-500"></span></h3>
                            </div>
                            <div id="employee<?= ucfirst($activityId) ?>Records" class="overflow-x-auto"></div>
                        </section>
                    <?php endforeach; ?>
                </div>
            </div>
            <footer class="flex justify-end border-t border-gray-100 p-4 sm:px-7">
                <button type="button" data-close-dialog="employeeActivityDialog" class="rounded-lg border border-gray-300 px-4 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50">Close</button>
            </footer>
        </div>
    </dialog>

    <dialog id="deleteEmployeeDialog" aria-labelledby="deleteEmployeeTitle" class="m-auto w-[min(30rem,calc(100vw-2rem))] max-w-none rounded-2xl border border-gray-200 p-0 shadow-2xl backdrop:bg-slate-950/40">
        <div class="p-6">
            <div class="flex items-start gap-3">
                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-amber-50 text-amber-700">
                    <i class="bi bi-person-dash" aria-hidden="true"></i>
                </span>
                <div>
                    <h2 id="deleteEmployeeTitle" class="text-lg font-semibold text-gray-900">Deactivate employee?</h2>
                    <p class="mt-2 text-sm leading-6 text-gray-600">
                        <span id="deleteEmployeeName" class="font-semibold text-gray-900"></span> will be marked inactive. Any linked manager login will also be deactivated; employee and historical records will be retained.
                    </p>
                </div>
            </div>
            <form id="deleteEmployeeForm" method="post" action="index.php?page=users&amp;tab=employees" class="mt-6 flex justify-end gap-3">
                <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
                <input type="hidden" name="action" value="delete_employee">
                <input type="hidden" id="deleteEmployeeId" name="employee_id">
                <button type="button" data-close-dialog="deleteEmployeeDialog" class="rounded-lg border border-gray-300 px-4 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50">Cancel</button>
                <button type="submit" class="rounded-lg bg-rose-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-rose-700">Deactivate employee</button>
            </form>
        </div>
    </dialog>

    <script>
        const createUserDialog = document.getElementById('createUserDialog');
        const editUserDialog = document.getElementById('editUserDialog');
        const saveChangesDialog = document.getElementById('saveChangesDialog');
        const deleteUserDialog = document.getElementById('deleteUserDialog');
        const editUserForm = document.getElementById('editUserForm');
        const editEmployeeForm = document.getElementById('editEmployeeForm');
        const createRole = document.getElementById('createUserRole');
        const createEmployee = document.getElementById('createEmployeeId');
        const editRole = document.getElementById('editUserRole');
        const editStatus = document.getElementById('editUserStatus');
        const editUserEmployee = document.getElementById('editUserEmployeeId');

        document.getElementById('openCreateUser')?.addEventListener('click', () => createUserDialog.showModal());
        document.getElementById('openCreateEmployee')?.addEventListener('click', () => {
            document.getElementById('createEmployeeDialog').showModal();
        });

        const updateCreateEmployeeField = () => {
            createEmployee.required = ['manager', 'employee'].includes(createRole.value);
        };
        createRole.addEventListener('change', updateCreateEmployeeField);
        updateCreateEmployeeField();

        document.querySelectorAll('[data-close-dialog]').forEach((button) => {
            button.addEventListener('click', () => {
                document.getElementById(button.dataset.closeDialog)?.close();
            });
        });

        document.querySelectorAll('.edit-user-button').forEach((button) => {
            button.addEventListener('click', () => {
                const isSelf = button.dataset.userSelf === '1';
                document.getElementById('editUserId').value = button.dataset.userId;
                document.getElementById('editUserName').value = button.dataset.userName;
                document.getElementById('editUserEmail').value = button.dataset.userEmail;
                editRole.value = button.dataset.userRole;
                editStatus.value = button.dataset.userActive;
                editUserEmployee.value = button.dataset.userEmployee;

                Array.from(editUserEmployee.options).forEach((option) => {
                    option.disabled = option.value !== ''
                        && (
                            (option.dataset.active !== '1' && option.value !== button.dataset.userEmployee)
                            || (option.dataset.linkedUserId
                                && option.dataset.linkedUserId !== button.dataset.userId)
                        );
                });
                updateEditEmployeeField();

                editRole.disabled = isSelf;
                editStatus.disabled = isSelf;
                document.getElementById('lockedRole').disabled = !isSelf;
                document.getElementById('lockedStatus').disabled = !isSelf;
                document.getElementById('lockedRole').value = button.dataset.userRole;
                document.getElementById('lockedStatus').value = button.dataset.userActive;
                document.getElementById('selfEditNotice').classList.toggle('hidden', !isSelf);
                editUserDialog.showModal();
            });
        });

        const updateEditEmployeeField = () => {
            editUserEmployee.required = ['manager', 'employee'].includes(editRole.value);
        };
        editRole.addEventListener('change', () => {
            updateEditEmployeeField();
        });

        let pendingSaveForm = null;
        const requestSaveConfirmation = (form, event) => {
            event.preventDefault();
            pendingSaveForm = form;
            saveChangesDialog.showModal();
        };
        editUserForm.addEventListener('submit', (event) => requestSaveConfirmation(editUserForm, event));
        editEmployeeForm.addEventListener('submit', (event) => requestSaveConfirmation(editEmployeeForm, event));

        document.getElementById('cancelSaveChanges').addEventListener('click', () => saveChangesDialog.close());
        document.getElementById('confirmSaveChanges').addEventListener('click', () => {
            saveChangesDialog.close();
            pendingSaveForm?.submit();
            pendingSaveForm = null;
        });

        document.querySelectorAll('.delete-user-button:not(:disabled)').forEach((button) => {
            button.addEventListener('click', () => {
                document.getElementById('deleteUserId').value = button.dataset.userId;
                document.getElementById('deleteUserName').textContent = button.dataset.userName;
                deleteUserDialog.showModal();
            });
        });

        const editEmployeeManager = document.getElementById('editEmployeeManager');
        document.querySelectorAll('.edit-employee-button').forEach((button) => {
            button.addEventListener('click', () => {
                document.getElementById('editEmployeeRecordId').value = button.dataset.employeeId;
                document.getElementById('editEmployeeCode').value = button.dataset.employeeCode;
                document.getElementById('editEmployeeFirstName').value = button.dataset.firstName;
                document.getElementById('editEmployeeLastName').value = button.dataset.lastName;
                document.getElementById('editEmployeeDepartment').value = button.dataset.department;
                document.getElementById('editEmployeeType').value = button.dataset.employmentType;
                document.getElementById('editEmployeeTier').value = button.dataset.jobTier;
                document.getElementById('editEmployeeRegularization').value = button.dataset.regularizationStatus;
                document.getElementById('editEmployeeStatus').value = button.dataset.employmentStatus;
                document.getElementById('editEmployeeHireDate').value = button.dataset.dateHired;
                const currentManagerId = button.dataset.managerId;
                const currentManagerOption = Array.from(editEmployeeManager.options)
                    .find((option) => option.value === currentManagerId);
                const managerSelection = document.getElementById('editEmployeeManagerId');
                if (currentManagerId === '') {
                    editEmployeeManager.value = '__none__';
                    editEmployeeManager.required = false;
                    managerSelection.value = '';
                } else if (currentManagerOption) {
                    editEmployeeManager.value = currentManagerId;
                    editEmployeeManager.required = false;
                    managerSelection.value = currentManagerId;
                } else {
                    editEmployeeManager.value = '';
                    editEmployeeManager.required = true;
                    managerSelection.value = '';
                }
                document.getElementById('editEmployeeDialog').showModal();
            });
        });

        const employeeActivityDialog = document.getElementById('employeeActivityDialog');
        const employeeActivityLoading = document.getElementById('employeeActivityLoading');
        const employeeActivityError = document.getElementById('employeeActivityError');
        const employeeActivityContent = document.getElementById('employeeActivityContent');
        let employeeActivityRequest = 0;
        const activityColumns = {
            attendance: [
                ['attendance_date', 'Date'],
                ['time_in', 'Time in'],
                ['time_out', 'Time out'],
                ['hours_worked', 'Hours'],
                ['overtime_hours', 'Overtime'],
                ['late_minutes', 'Late minutes'],
                ['status', 'Status'],
            ],
            leave: [
                ['leave_type', 'Type'],
                ['start_date', 'From'],
                ['end_date', 'To'],
                ['total_days', 'Days'],
                ['leave_status', 'Status'],
                ['source_updated_at', 'Last updated'],
            ],
            overtime: [
                ['overtime_date', 'Date'],
                ['start_time', 'Start'],
                ['end_time', 'End'],
                ['total_hours', 'Hours'],
                ['overtime_status', 'Status'],
                ['source_updated_at', 'Last updated'],
            ],
        };
        const renderActivityTable = (containerId, rows, columns, emptyMessage) => {
            const container = document.getElementById(containerId);
            container.replaceChildren();
            if (rows.length === 0) {
                const empty = document.createElement('p');
                empty.className = 'px-4 py-5 text-sm text-gray-500';
                empty.textContent = emptyMessage;
                container.append(empty);
                return;
            }

            const table = document.createElement('table');
            table.className = 'min-w-full divide-y divide-gray-100 text-left text-xs';
            const head = document.createElement('thead');
            head.className = 'bg-white text-[10px] uppercase tracking-wide text-gray-500';
            const headerRow = document.createElement('tr');
            columns.forEach(([, label]) => {
                const cell = document.createElement('th');
                cell.className = 'whitespace-nowrap px-3 py-2 font-semibold';
                cell.textContent = label;
                headerRow.append(cell);
            });
            head.append(headerRow);
            table.append(head);

            const body = document.createElement('tbody');
            body.className = 'divide-y divide-gray-100';
            rows.forEach((row) => {
                const tr = document.createElement('tr');
                columns.forEach(([key]) => {
                    const cell = document.createElement('td');
                    cell.className = 'whitespace-nowrap px-3 py-2.5 text-gray-700';
                    const value = row[key];
                    if (value === null || value === undefined || value === '') {
                        cell.textContent = '—';
                    } else if (['hours_worked', 'overtime_hours', 'total_hours', 'total_days'].includes(key)) {
                        cell.textContent = Number(value).toFixed(2);
                    } else {
                        cell.textContent = String(value);
                    }
                    tr.append(cell);
                });
                body.append(tr);
            });
            table.append(body);
            const wrapper = document.createElement('div');
            wrapper.className = 'overflow-x-auto';
            wrapper.append(table);
            container.append(wrapper);
        };

        document.querySelectorAll('.employee-activity-button').forEach((button) => {
            button.addEventListener('click', async () => {
                const requestId = ++employeeActivityRequest;
                document.getElementById('employeeActivityTitle').textContent = button.dataset.employeeName;
                document.getElementById('employeeActivityIdentity').textContent = button.dataset.employeeCode;
                employeeActivityLoading.classList.remove('hidden');
                employeeActivityError.classList.add('hidden');
                employeeActivityContent.classList.add('hidden');
                employeeActivityDialog.showModal();

                try {
                    const query = new URLSearchParams({
                        page: 'users',
                        action: 'employee_activity',
                        employee_id: button.dataset.employeeId,
                    });
                    const response = await fetch(`index.php?${query}`, {
                        headers: { Accept: 'application/json' },
                        credentials: 'same-origin',
                    });
                    const payload = await response.json();
                    if (!response.ok || payload.success !== true) {
                        throw new Error(payload.error || 'Employee activity could not be loaded.');
                    }
                    if (requestId !== employeeActivityRequest) return;

                    const sections = [
                        ['attendance', 'employeeAttendanceCount', 'employeeAttendanceRecords', 'No synced attendance records for this employee.'],
                        ['leave', 'employeeLeaveCount', 'employeeLeaveRecords', 'No imported leave records for this employee.'],
                        ['overtime', 'employeeOvertimeCount', 'employeeOvertimeRecords', 'No imported overtime records for this employee.'],
                    ];
                    sections.forEach(([key, countId, recordsId, emptyMessage]) => {
                        const activity = payload.activity[key];
                        document.getElementById(countId).textContent =
                            `(showing ${activity.records.length} of ${activity.count})`;
                        renderActivityTable(recordsId, activity.records, activityColumns[key], emptyMessage);
                    });

                    employeeActivityLoading.classList.add('hidden');
                    employeeActivityContent.classList.remove('hidden');
                } catch (error) {
                    if (requestId !== employeeActivityRequest) return;
                    employeeActivityLoading.classList.add('hidden');
                    employeeActivityError.textContent = error instanceof Error
                        ? error.message
                        : 'Employee activity could not be loaded.';
                    employeeActivityError.classList.remove('hidden');
                }
            });
        });

        editEmployeeManager.addEventListener('change', () => {
            document.getElementById('editEmployeeManagerId').value =
                editEmployeeManager.value === '__none__' ? '' : editEmployeeManager.value;
        });

        document.querySelectorAll('.delete-employee-button:not(:disabled)').forEach((button) => {
            button.addEventListener('click', () => {
                document.getElementById('deleteEmployeeId').value = button.dataset.employeeId;
                document.getElementById('deleteEmployeeName').textContent = button.dataset.employeeName;
                document.getElementById('deleteEmployeeDialog').showModal();
            });
        });

        [
            createUserDialog,
            editUserDialog,
            saveChangesDialog,
            deleteUserDialog,
            document.getElementById('createEmployeeDialog'),
            document.getElementById('editEmployeeDialog'),
            employeeActivityDialog,
            document.getElementById('deleteEmployeeDialog'),
        ].forEach((dialog) => {
            dialog.addEventListener('click', (event) => {
                if (event.target === dialog) {
                    dialog.close();
                }
            });
        });
    </script>
    <?php require __DIR__ . '/../partials/workspace_scripts.php'; ?>
</body>
</html>
