<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\JsonResponse;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Services\AuditLogger;
use App\Services\PasswordHasher;
use App\Services\Rbac;
use App\Services\Validator;
use PDO;

/**
 * Administrator provisioning. New accounts always start as "viewer" with a
 * temporary password they must change; any higher role is requested here and
 * only takes effect after a second administrator approves it.
 */
final class UserController
{
    private const COLUMNS = 'u.id, u.username, u.display_name, u.email, u.role, u.is_active, u.must_change_password, '
        . 'u.last_login_at, u.created_at, u.updated_at, '
        . "(SELECT r.requested_role FROM role_requests r WHERE r.user_id = u.id AND r.status = 'pending') AS pending_role";

    public function index(Request $request): Response
    {
        $limit = $request->queryInt('limit', 50, 1, 200);
        $offset = $request->queryInt('offset', 0, 0, 10_000_000);
        $where = [];
        $params = [];
        $q = $request->queryString('q');
        if ($q !== null) {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $where[] = '(u.username LIKE :q1 OR u.display_name LIKE :q2 OR u.email LIKE :q3)';
            $params += ['q1' => $like, 'q2' => $like, 'q3' => $like];
        }
        $role = $request->queryString('role', 20);
        if ($role !== null) {
            $where[] = 'u.role = :role';
            $params['role'] = Validator::enum($role, 'role', Rbac::ROLES);
        }
        $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);

        $db = Database::connection();
        $count = $db->prepare("SELECT COUNT(*) FROM users u{$whereSql}");
        $count->execute($params);
        $rows = $db->prepare('SELECT ' . self::COLUMNS . " FROM users u{$whereSql} ORDER BY u.username LIMIT {$limit} OFFSET {$offset}");
        $rows->execute($params);

        return JsonResponse::make([
            'data' => array_map([self::class, 'present'], $rows->fetchAll()),
            'meta' => ['total' => (int) $count->fetchColumn(), 'limit' => $limit, 'offset' => $offset],
        ]);
    }

    /** @param array<string, int> $params */
    public function show(Request $request, array $params): Response
    {
        return JsonResponse::make(['data' => self::present(self::find($params['id']))]);
    }

    /** POST /api/users {"username","display_name","email","role","temporary_password"} */
    public function store(Request $request): Response
    {
        $input = $request->json();
        Validator::onlyKeys($input, ['username', 'display_name', 'email', 'role', 'temporary_password']);
        $username = Validator::username($input['username'] ?? null);
        $displayName = Validator::text($input['display_name'] ?? null, 'display_name', 120);
        $email = Validator::email($input['email'] ?? null);
        $role = Validator::enum($input['role'] ?? 'viewer', 'role', Rbac::ROLES);
        $password = Validator::password($input['temporary_password'] ?? null, [$username, $email], 'temporary_password');

        $id = Database::transaction(function (PDO $db) use ($request, $username, $displayName, $email, $role, $password): int {
            $db->prepare(
                "INSERT INTO users (username, display_name, email, password_hash, role, must_change_password) "
                . "VALUES (:u, :n, :e, :h, 'viewer', 1)"
            )->execute(['u' => $username, 'n' => $displayName, 'e' => $email, 'h' => PasswordHasher::hash($password)]);
            $id = (int) $db->lastInsertId();
            AuditLogger::record('user.create', 'user', $id, ['role' => 'viewer', 'requested_role' => $role], $request);

            if ($role !== 'viewer') {
                $db->prepare(
                    "INSERT INTO role_requests (user_id, requested_role, previous_role, reason, requested_by) "
                    . "VALUES (:user, :role, 'viewer', :reason, :by)"
                )->execute(['user' => $id, 'role' => $role, 'reason' => 'Initial role at account creation', 'by' => $request->userId()]);
                AuditLogger::record('role.request', 'role_request', (int) $db->lastInsertId(), [
                    'user_id' => $id, 'from' => 'viewer', 'to' => $role,
                ], $request);
            }
            return $id;
        });

        return JsonResponse::make(['data' => self::present(self::find($id))], 201);
    }

    /** PATCH /api/users/{id} {"display_name","email","is_active"} — roles change only via role requests. */
    public function update(Request $request, array $params): Response
    {
        $input = $request->json();
        Validator::onlyKeys($input, ['display_name', 'email', 'is_active']);
        if ($input === []) {
            throw new ValidationException('body', 'No fields to update');
        }
        $targetId = $params['id'];

        Database::transaction(function (PDO $db) use ($request, $input, $targetId): void {
            $user = self::find($targetId, true);
            $changes = [];
            if (array_key_exists('display_name', $input)) {
                $changes['display_name'] = Validator::text($input['display_name'], 'display_name', 120);
            }
            if (array_key_exists('email', $input)) {
                $changes['email'] = Validator::email($input['email']);
            }
            if (array_key_exists('is_active', $input)) {
                $active = Validator::bool($input['is_active'], 'is_active');
                if (!$active && $targetId === $request->userId()) {
                    throw new HttpException(409, 'You cannot deactivate your own account', 'self_deactivation');
                }
                if (!$active && $user['role'] === 'admin' && (int) $user['is_active'] === 1 && self::activeAdminCount($db) <= 1) {
                    throw new HttpException(409, 'The last active administrator cannot be deactivated', 'last_admin');
                }
                $changes['is_active'] = $active ? 1 : 0;
            }
            $changes = array_filter($changes, static fn (mixed $v, string $k): bool => $user[$k] !== $v, ARRAY_FILTER_USE_BOTH);
            if ($changes === []) {
                return;
            }

            $sql = implode(', ', array_map(static fn (string $c): string => "{$c} = :{$c}", array_keys($changes)));
            if (isset($changes['is_active']) && $changes['is_active'] === 0) {
                $sql .= ', session_version = session_version + 1'; // revoke all sessions immediately
            }
            $db->prepare("UPDATE users SET {$sql} WHERE id = :id")->execute($changes + ['id' => $targetId]);

            AuditLogger::record('user.update', 'user', $targetId, ['fields' => array_keys($changes)], $request);
            if (isset($changes['is_active'])) {
                AuditLogger::record($changes['is_active'] === 1 ? 'user.activate' : 'user.deactivate', 'user', $targetId, [], $request);
            }
        });

        return $this->show($request, $params);
    }

    /** POST /api/users/{id}/password {"temporary_password"} — admin reset; user must change it at next sign-in. */
    public function resetPassword(Request $request, array $params): Response
    {
        $input = $request->json();
        Validator::onlyKeys($input, ['temporary_password']);
        if ($params['id'] === $request->userId()) {
            throw new HttpException(409, 'Use the change-password form to change your own password', 'self_reset');
        }
        $user = self::find($params['id']);
        $password = Validator::password($input['temporary_password'] ?? null, [$user['username'], $user['email']], 'temporary_password');

        Database::transaction(function (PDO $db) use ($request, $params, $password): void {
            $db->prepare(
                'UPDATE users SET password_hash = :h, must_change_password = 1, password_changed_at = UTC_TIMESTAMP(), '
                . 'session_version = session_version + 1 WHERE id = :id'
            )->execute(['h' => PasswordHasher::hash($password), 'id' => $params['id']]);
            AuditLogger::record('user.password_reset', 'user', $params['id'], [], $request);
        });

        return JsonResponse::noContent();
    }

    public static function activeAdminCount(PDO $db): int
    {
        return (int) $db->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1 FOR UPDATE")->fetchColumn();
    }

    /** @return array<string, mixed> */
    private static function find(int $id, bool $forUpdate = false): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::COLUMNS . ' FROM users u WHERE u.id = :id' . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new HttpException(404, 'User not found', 'not_found');
        }
        return $row;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function present(array $row): array
    {
        $row['is_active'] = (int) $row['is_active'] === 1;
        $row['must_change_password'] = (int) $row['must_change_password'] === 1;
        return $row;
    }
}
