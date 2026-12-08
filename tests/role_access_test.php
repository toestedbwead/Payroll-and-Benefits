<?php

require_once __DIR__ . '/../app/Services/RoleAccess.php';

function assertRoleAccess(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

assertRoleAccess(RoleAccess::isSupportedRole('superadmin'), 'Superadmin must be a supported role.');
assertRoleAccess(RoleAccess::isSupportedRole('admin'), 'Admin must be a supported role.');
assertRoleAccess(RoleAccess::isSupportedRole('manager'), 'Manager must be a supported role.');
assertRoleAccess(RoleAccess::isSupportedRole('payroll_officer'), 'Payroll officers must be a supported role.');
assertRoleAccess(RoleAccess::isSupportedRole('finance_approver'), 'Finance approvers must be a supported role.');
assertRoleAccess(RoleAccess::isSupportedRole('employee'), 'Employees must be a supported role.');
assertRoleAccess(RoleAccess::isSupportedRole('internal_auditor'), 'Internal auditors must be a supported role.');
assertRoleAccess(!RoleAccess::isSupportedRole('hr_manager'), 'Legacy HR manager must be migrated to admin.');
assertRoleAccess(RoleAccess::homePage('superadmin') === 'superadmin_dashboard', 'Superadmin needs a separate home page.');
assertRoleAccess(RoleAccess::homePage('admin') === 'admin_dashboard', 'Admin needs a separate home page.');
assertRoleAccess(RoleAccess::homePage('manager') === 'manager_dashboard', 'Manager needs a separate home page.');
assertRoleAccess(
    RoleAccess::canAccessPage('manager', 'compensation'),
    'Managers must retain access to team compensation review.'
);
assertRoleAccess(
    RoleAccess::canAccessPage('manager', 'manager_dashboard'),
    'Managers must access their own workspace.'
);
assertRoleAccess(
    !RoleAccess::canAccessPage('manager', 'payroll'),
    'Managers must not access payroll pages.'
);
assertRoleAccess(
    !RoleAccess::canAccessPage('manager', 'admin_dashboard'),
    'Managers must not access HR dashboards.'
);
assertRoleAccess(
    RoleAccess::canAccessPage('payroll_officer', 'payroll')
        && RoleAccess::canAccessPage('finance_approver', 'payroll')
        && RoleAccess::canAccessPage('internal_auditor', 'payroll'),
    'Payroll roles must access the payroll workspace.'
);
assertRoleAccess(
    !RoleAccess::canAccessPage('superadmin', 'attendance')
        && !RoleAccess::canAccessPage('admin', 'attendance')
        && !RoleAccess::canAccessPage('payroll_officer', 'attendance')
        && !RoleAccess::canAccessPage('finance_approver', 'attendance')
        && !RoleAccess::canAccessPage('internal_auditor', 'attendance')
        && !RoleAccess::canAccessPage('employee', 'attendance')
        && !RoleAccess::canAccessPage('manager', 'attendance'),
    'Attendance must no longer be exposed as a standalone page.'
);
assertRoleAccess(
    RoleAccess::canAccessPage('employee', 'payroll')
        && !RoleAccess::canAccessPage('employee', 'claims'),
    'Employees must be restricted to the payroll workspace.'
);
assertRoleAccess(
    !RoleAccess::canApprovePayroll('payroll_officer')
        && RoleAccess::canApprovePayroll('finance_approver'),
    'Only finance approvers may approve payroll runs.'
);
assertRoleAccess(
    RoleAccess::roleRequiresEmployeeLink('employee')
        && !RoleAccess::roleRequiresEmployeeLink('payroll_officer'),
    'Only user roles representing an employee identity should require employee links.'
);
assertRoleAccess(
    RoleAccess::canAccessPage('admin', 'claims')
        && RoleAccess::canAccessPage('superadmin', 'claims'),
    'Admin and superadmin must share current HR module access.'
);
assertRoleAccess(
    RoleAccess::canAccessPage('superadmin', 'users')
        && !RoleAccess::canAccessPage('admin', 'users')
        && !RoleAccess::canAccessPage('manager', 'users'),
    'Only superadmins must access user management.'
);
assertRoleAccess(
    !RoleAccess::canAccessPage('admin', 'superadmin_dashboard')
        && !RoleAccess::canAccessPage('superadmin', 'admin_dashboard'),
    'Admin and superadmin must have separate dashboard routes.'
);

fwrite(STDOUT, "Role access tests passed.\n");
