<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\JsonResponse;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Middleware\Security;
use App\Services\AuditLogger;
use App\Services\LoginThrottle;
use App\Services\PasswordHasher;
use App\Services\Rbac;
use App\Services\Validator;

/** Authentication and the signed-in user's own account. */
final class AdminController
{
    /** GET /api/session — CSRF token for the browser plus the current user, if any. Never 401s. */
    public function session(Request $request): Response
    {
        $user = null;
        if (is_int($request->session->get('user_id'))) {
            try {
                $user = Security::requireAuth($request);
            } catch (HttpException) {
                $user = null;
            }
        }
        return JsonResponse::make([
            'csrf_token' => Security::csrfToken($request->session),
            'user' => $user === null ? null : self::present($user),
            'session' => [
                'idle_timeout_seconds' => Security::idleTimeout(),
                'absolute_timeout_seconds' => Security::absoluteTimeout(),
            ],
        ]);
    }

    /** POST /api/login {"username": "...", "password": "..."} (username or email accepted). */
    public function login(Request $request): Response
    {
        $input = $request->json();
        Validator::onlyKeys($input, ['username', 'password']);
        $login = mb_strtolower(Validator::text($input['username'] ?? null, 'username', 254));
        $password = $input['password'] ?? null;
        if (!is_string($password) || $password === '' || strlen($password) > 1024) {
            throw new ValidationException('password', 'password is required');
        }

        LoginThrottle::check($login, $request->ip);

        $stmt = Database::connection()->prepare(
            'SELECT id, username, display_name, email, role, password_hash, is_active, must_change_password, session_version '
            . 'FROM users WHERE username = :u OR email = :e LIMIT 1'
        );
        $stmt->execute(['u' => $login, 'e' => $login]);
        $row = $stmt->fetch();

        // Always run a full hash verification so response timing does not reveal whether the account exists.
        $valid = PasswordHasher::verify($password, $row === false ? PasswordHasher::dummyHash() : (string) $row['password_hash']);

        if ($row === false || !$valid || (int) $row['is_active'] !== 1) {
            LoginThrottle::recordFailure($login, $request->ip);
            $reason = $row === false ? 'unknown_account' : (!$valid ? 'bad_password' : 'inactive_account');
            AuditLogger::record('auth.login_failed', 'user', $row === false ? null : (int) $row['id'], ['reason' => $reason], $request);
            throw new HttpException(401, 'Invalid username or password', 'invalid_credentials');
        }

        $userId = (int) $row['id'];
        if (PasswordHasher::needsRehash((string) $row['password_hash'])) {
            Database::connection()->prepare('UPDATE users SET password_hash = :h WHERE id = :id')
                ->execute(['h' => PasswordHasher::hash($password), 'id' => $userId]);
        }
        LoginThrottle::recordSuccess($login, $request->ip);

        // Session fixation defence: new identifier first, then the authenticated state.
        $session = $request->session;
        $session->regenerate();
        $now = time();
        $session->set('user_id', $userId);
        $session->set('authenticated_at', $now);
        $session->set('last_seen', $now);
        $session->set('session_version', (int) $row['session_version']);
        $csrf = bin2hex(random_bytes(32));
        $session->set('csrf_token', $csrf);

        Database::connection()->prepare('UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = :id')
            ->execute(['id' => $userId]);
        AuditLogger::record('auth.login', 'user', $userId, [], $request, $userId);

        $user = Security::requireAuth($request);
        return JsonResponse::make(['user' => self::present($user), 'csrf_token' => $csrf]);
    }

    /** POST /api/logout */
    public function logout(Request $request): Response
    {
        AuditLogger::record('auth.logout', 'user', $request->userId(), [], $request);
        $request->session->destroy();
        return JsonResponse::noContent();
    }

    /** GET /api/me */
    public function me(Request $request): Response
    {
        return JsonResponse::make(['user' => self::present(Security::requireAuth($request))]);
    }

    /** POST /api/me/password {"current_password": "...", "new_password": "..."} */
    public function changePassword(Request $request): Response
    {
        $input = $request->json();
        Validator::onlyKeys($input, ['current_password', 'new_password']);
        $user = Security::requireAuth($request);
        $current = $input['current_password'] ?? null;
        if (!is_string($current) || $current === '' || strlen($current) > 1024) {
            throw new ValidationException('current_password', 'current_password is required');
        }
        $new = Validator::password($input['new_password'] ?? null, [$user['username'], $user['email']], 'new_password');

        $db = Database::connection();
        $stmt = $db->prepare('SELECT password_hash, session_version FROM users WHERE id = :id');
        $stmt->execute(['id' => $user['id']]);
        $row = $stmt->fetch();

        LoginThrottle::check($user['username'], $request->ip);
        if (!PasswordHasher::verify($current, (string) $row['password_hash'])) {
            LoginThrottle::recordFailure($user['username'], $request->ip);
            throw new ValidationException('current_password', 'Current password is incorrect');
        }
        if (PasswordHasher::verify($new, (string) $row['password_hash'])) {
            throw new ValidationException('new_password', 'New password must be different from the current password');
        }

        $version = (int) $row['session_version'] + 1;
        Database::transaction(function () use ($db, $new, $version, $user, $request): void {
            // Bumping session_version signs the user out of every other session.
            $db->prepare(
                'UPDATE users SET password_hash = :h, must_change_password = 0, password_changed_at = UTC_TIMESTAMP(), '
                . 'session_version = :v WHERE id = :id'
            )->execute(['h' => PasswordHasher::hash($new), 'v' => $version, 'id' => $user['id']]);
            AuditLogger::record('user.password_change', 'user', $user['id'], [], $request);
        });

        $request->session->regenerate();
        $request->session->set('session_version', $version);
        $csrf = bin2hex(random_bytes(32));
        $request->session->set('csrf_token', $csrf);
        unset($request->attributes['user']);

        return JsonResponse::make(['user' => self::present(Security::requireAuth($request)), 'csrf_token' => $csrf]);
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function present(array $user): array
    {
        return [
            'id' => $user['id'],
            'username' => $user['username'],
            'display_name' => $user['display_name'],
            'email' => $user['email'],
            'role' => $user['role'],
            'must_change_password' => $user['must_change_password'],
            'permissions' => Rbac::permissions($user['role']),
        ];
    }
}
