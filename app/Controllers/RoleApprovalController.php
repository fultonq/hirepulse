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
use App\Services\Rbac;
use App\Services\Validator;
use PDO;

/**
 * Four-eyes role changes: one administrator requests, a different administrator
 * (who is also not the affected user) approves. Requesters may cancel their own requests.
 */
final class RoleApprovalController
{
    private const SELECT = 'SELECT r.id, r.user_id, t.username, t.display_name, r.previous_role, r.requested_role, '
        . 'r.status, r.reason, r.requested_by, rb.display_name AS requested_by_name, r.decided_by, '
        . 'db.display_name AS decided_by_name, r.decided_at, r.created_at '
        . 'FROM role_requests r JOIN users t ON t.id = r.user_id '
        . 'LEFT JOIN users rb ON rb.id = r.requested_by LEFT JOIN users db ON db.id = r.decided_by';

    public function index(Request $request): Response
    {
        $status = $request->queryString('status', 20);
        $limit = $request->queryInt('limit', 50, 1, 200);
        $offset = $request->queryInt('offset', 0, 0, 10_000_000);
        $params = [];
        $where = '';
        if ($status !== null) {
            $where = ' WHERE r.status = :status';
            $params['status'] = Validator::enum($status, 'status', ['pending', 'approved', 'rejected', 'cancelled']);
        }
        $stmt = Database::connection()->prepare(self::SELECT . $where . " ORDER BY r.id DESC LIMIT {$limit} OFFSET {$offset}");
        $stmt->execute($params);
        return JsonResponse::make(['data' => $stmt->fetchAll()]);
    }

    /** POST /api/role-requests {"user_id", "role", "reason"} */
    public function store(Request $request): Response
    {
        $input = $request->json();
        Validator::onlyKeys($input, ['user_id', 'role', 'reason']);
        $userId = Validator::int($input['user_id'] ?? null, 'user_id', 1, PHP_INT_MAX);
        $role = Validator::enum($input['role'] ?? null, 'role', Rbac::ROLES);
        $reason = Validator::optionalText($input['reason'] ?? null, 'reason', 500);

        $id = Database::transaction(function (PDO $db) use ($request, $userId, $role, $reason): int {
            $stmt = $db->prepare('SELECT role, is_active FROM users WHERE id = :id FOR UPDATE');
            $stmt->execute(['id' => $userId]);
            $target = $stmt->fetch();
            if ($target === false) {
                throw new ValidationException('user_id', 'user_id does not reference an existing user');
            }
            if ((int) $target['is_active'] !== 1) {
                throw new HttpException(409, 'Role changes cannot be requested for inactive users', 'inactive_user');
            }
            if ($target['role'] === $role) {
                throw new HttpException(409, "The user already has the {$role} role", 'no_change');
            }
            // The unique pending_user_id index rejects a second pending request (mapped to 409).
            $db->prepare(
                'INSERT INTO role_requests (user_id, requested_role, previous_role, reason, requested_by) '
                . 'VALUES (:user, :role, :previous, :reason, :by)'
            )->execute([
                'user' => $userId, 'role' => $role, 'previous' => $target['role'],
                'reason' => $reason, 'by' => $request->userId(),
            ]);
            $id = (int) $db->lastInsertId();
            AuditLogger::record('role.request', 'role_request', $id, [
                'user_id' => $userId, 'from' => $target['role'], 'to' => $role,
            ], $request);
            return $id;
        });

        return JsonResponse::make(['data' => self::find($id)], 201);
    }

    /** POST /api/role-requests/{id}/approve */
    public function approve(Request $request, array $params): Response
    {
        $approverId = (int) $request->userId();

        Database::transaction(function (PDO $db) use ($request, $params, $approverId): void {
            $req = self::lockPending($db, $params['id']);
            if ((int) $req['requested_by'] === $approverId) {
                throw new HttpException(403, 'A role change must be approved by a different administrator', 'four_eyes_required');
            }
            if ((int) $req['user_id'] === $approverId) {
                throw new HttpException(403, 'You cannot approve a change to your own role', 'four_eyes_required');
            }

            $stmt = $db->prepare('SELECT role, is_active FROM users WHERE id = :id FOR UPDATE');
            $stmt->execute(['id' => $req['user_id']]);
            $target = $stmt->fetch();
            if ((int) $target['is_active'] !== 1) {
                throw new HttpException(409, 'The user is no longer active', 'inactive_user');
            }
            if ($target['role'] === 'admin' && $req['requested_role'] !== 'admin'
                && UserController::activeAdminCount($db) <= 1) {
                throw new HttpException(409, 'The last active administrator cannot be demoted', 'last_admin');
            }

            $db->prepare('UPDATE users SET role = :role WHERE id = :id')
                ->execute(['role' => $req['requested_role'], 'id' => $req['user_id']]);
            $db->prepare(
                "UPDATE role_requests SET status = 'approved', previous_role = :previous, decided_by = :by, "
                . 'decided_at = UTC_TIMESTAMP() WHERE id = :id'
            )->execute(['previous' => $target['role'], 'by' => $approverId, 'id' => $params['id']]);
            AuditLogger::record('role.approve', 'role_request', $params['id'], [
                'user_id' => (int) $req['user_id'], 'from' => $target['role'], 'to' => $req['requested_role'],
            ], $request);
            AuditLogger::record('user.role_change', 'user', (int) $req['user_id'], [
                'from' => $target['role'], 'to' => $req['requested_role'], 'role_request_id' => $params['id'],
            ], $request);
        });

        return JsonResponse::make(['data' => self::find($params['id'])]);
    }

    /** POST /api/role-requests/{id}/reject — rejects, or cancels when called by the original requester. */
    public function reject(Request $request, array $params): Response
    {
        $actorId = (int) $request->userId();

        Database::transaction(function (PDO $db) use ($request, $params, $actorId): void {
            $req = self::lockPending($db, $params['id']);
            $status = (int) $req['requested_by'] === $actorId ? 'cancelled' : 'rejected';
            $db->prepare(
                'UPDATE role_requests SET status = :status, decided_by = :by, decided_at = UTC_TIMESTAMP() WHERE id = :id'
            )->execute(['status' => $status, 'by' => $actorId, 'id' => $params['id']]);
            AuditLogger::record($status === 'cancelled' ? 'role.cancel' : 'role.reject', 'role_request', $params['id'], [
                'user_id' => (int) $req['user_id'], 'to' => $req['requested_role'],
            ], $request);
        });

        return JsonResponse::make(['data' => self::find($params['id'])]);
    }

    /** @return array<string, mixed> */
    private static function lockPending(PDO $db, int $id): array
    {
        $stmt = $db->prepare('SELECT id, user_id, requested_role, status, requested_by FROM role_requests WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $id]);
        $req = $stmt->fetch();
        if ($req === false) {
            throw new HttpException(404, 'Role request not found', 'not_found');
        }
        if ($req['status'] !== 'pending') {
            throw new HttpException(409, "This request has already been {$req['status']}", 'already_decided');
        }
        return $req;
    }

    /** @return array<string, mixed> */
    private static function find(int $id): array
    {
        $stmt = Database::connection()->prepare(self::SELECT . ' WHERE r.id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: throw new HttpException(404, 'Role request not found', 'not_found');
    }
}
