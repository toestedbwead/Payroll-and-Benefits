<?php

final class RoleAccess
{
    private const ROLES = [
        'superadmin',
        'admin',
        'manager',
        'payroll_officer',
        'finance_approver',
        'employee',
        'internal_auditor',
    ];
    private const HR_ROLES = ['superadmin', 'admin'];
    private const PAYROLL_ROLES = [
        'payroll_officer',
        'finance_approver',
        'employee',
        'internal_auditor',
    ];

    private const HR_PAGES = [
        'payroll',
        'compensation',
        'claims',
        'benefits',
        'settings',
        'hmo_settings',
        'analytics',
        'claim_receipt',
        'benefits_export',
        'benefits_birth_certificate',
        'benefits_employee_search',
    ];

    public static function isSupportedRole(mixed $role): bool
    {
        return is_string($role) && in_array($role, self::ROLES, true);
    }

    public static function roles(): array
    {
        return self::ROLES;
    }

    public static function canManageHr(mixed $role): bool
    {
        return is_string($role) && in_array($role, self::HR_ROLES, true);
    }

    public static function isManager(mixed $role): bool
    {
        return $role === 'manager';
    }

    public static function roleRequiresEmployeeLink(mixed $role): bool
    {
        return is_string($role) && in_array($role, ['manager', 'employee'], true);
    }

    public static function canManagePayroll(mixed $role): bool
    {
        return is_string($role) && in_array($role, ['superadmin', 'admin', 'payroll_officer', 'finance_approver'], true);
    }

    public static function canApprovePayroll(mixed $role): bool
    {
        return $role === 'finance_approver';
    }

    public static function roleLabel(string $role): string
    {
        return ucwords(str_replace('_', ' ', $role));
    }

    public static function homePage(mixed $role): ?string
    {
        return match ($role) {
            'superadmin' => 'superadmin_dashboard',
            'admin' => 'admin_dashboard',
            'manager' => 'manager_dashboard',
            'payroll_officer', 'finance_approver', 'employee', 'internal_auditor' => 'payroll',
            default => null,
        };
    }

    public static function canAccessPage(mixed $role, string $page): bool
    {
        if ($role === 'superadmin') {
            return in_array($page, ['superadmin_dashboard', 'users', ...self::HR_PAGES], true);
        }
        if ($role === 'admin') {
            return in_array($page, ['admin_dashboard', ...self::HR_PAGES], true);
        }
        if ($role === 'manager') {
            return in_array($page, ['manager_dashboard', 'compensation'], true);
        }
        if (is_string($role) && in_array($role, ['payroll_officer', 'finance_approver', 'internal_auditor'], true)) {
            return $page === 'payroll';
        }
        if (is_string($role) && in_array($role, self::PAYROLL_ROLES, true)) {
            return $page === 'payroll';
        }

        return false;
    }
}
