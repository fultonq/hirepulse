<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Role-based access control. Roles are cumulative; viewers deliberately have no
 * access to candidate records (PII) and see aggregate reports only.
 */
final class Rbac
{
    public const ROLES = ['admin', 'recruiter', 'hiring_manager', 'viewer'];

    private const VIEWER = [
        'departments.read',
        'positions.read',
        'templates.read',
        'reports.read',
    ];

    private const HIRING_MANAGER = [
        ...self::VIEWER,
        'candidates.read',
        'candidates.advance',
    ];

    private const RECRUITER = [
        ...self::HIRING_MANAGER,
        'candidates.write',
        'candidates.delete',
        'positions.write',
        'templates.write',
    ];

    private const ADMIN = [
        ...self::RECRUITER,
        'departments.write',
        'users.read',
        'users.write',
        'roles.request',
        'roles.approve',
        'audit.read',
    ];

    private const MATRIX = [
        'admin' => self::ADMIN,
        'recruiter' => self::RECRUITER,
        'hiring_manager' => self::HIRING_MANAGER,
        'viewer' => self::VIEWER,
    ];

    public static function can(string $role, string $permission): bool
    {
        return in_array($permission, self::MATRIX[$role] ?? [], true);
    }

    /** @return list<string> */
    public static function permissions(string $role): array
    {
        return self::MATRIX[$role] ?? [];
    }
}
