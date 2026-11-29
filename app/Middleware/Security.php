<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\Rbac;

/**
 * Server-side security controls: response headers, session expiry, CSRF,
 * authentication and RBAC. None of these may be delegated to the client.
 */
final class Security
{
    public const CSRF_HEADER = 'X-CSRF-Token';

    /** Session policy: 30 minutes idle, 8 hours absolute (overridable via environment). */
    public static function idleTimeout(): int
    {
        return max(60, Config::int('SESSION_IDLE_SECONDS', 1800));
    }

    public static function absoluteTimeout(): int
    {
        return max(self::idleTimeout(), Config::int('SESSION_ABSOLUTE_SECONDS', 28800));
    }

    public static function applyHeaders(Response $response): void
    {
        $headers = [
            // API responses are data, never documents: forbid everything.
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Cache-Control' => 'no-store',
        ];
        if (Config::isProduction()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }
        foreach ($headers as $name => $value) {
            $response->headers[$name] ??= $value;
        }
    }

    /**
     * Expire authenticated sessions after the idle or absolute limit and refresh
     * last_seen on every request. Expired sessions are destroyed; the request then
     * continues anonymously and protected routes answer 401 session_expired.
     */
    public static function enforceSessionPolicy(Request $request, ?int $now = null): void
    {
        $session = $request->session;
        if ($session->get('user_id') === null) {
            return;
        }

        $now ??= time();
        $authenticatedAt = (int) $session->get('authenticated_at', 0);
        $lastSeen = (int) $session->get('last_seen', 0);

        $expired = $authenticatedAt <= 0
            || $lastSeen <= 0
            || ($now - $lastSeen) > self::idleTimeout()
            || ($now - $authenticatedAt) > self::absoluteTimeout();

        if ($expired) {
            $session->destroy();
            $request->attributes['session_expired'] = true;
            return;
        }

        $session->set('last_seen', $now);
    }

    public static function csrfToken(Session $session): string
    {
        $token = $session->get('csrf_token');
        if (!is_string($token) || strlen($token) !== 64) {
            $token = bin2hex(random_bytes(32));
            $session->set('csrf_token', $token);
        }
        return $token;
    }

    /** Synchronizer-token CSRF check (constant-time) plus Origin verification for unsafe methods. */
    public static function requireCsrf(Request $request): void
    {
        if (!$request->isUnsafe()) {
            return;
        }

        $origin = $request->header('origin');
        if ($origin !== null && !self::isAllowedOrigin($origin, $request->header('host'))) {
            throw new HttpException(403, 'Cross-origin request rejected', 'csrf_failed');
        }

        $expected = $request->session->get('csrf_token');
        $provided = $request->header(self::CSRF_HEADER);
        if (!is_string($expected) || $expected === '' || !is_string($provided) || !hash_equals($expected, $provided)) {
            throw new HttpException(403, 'Missing or invalid CSRF token', 'csrf_failed');
        }
    }

    /** Unsafe requests with a body must be JSON; this also blocks HTML-form based CSRF. */
    public static function requireJson(Request $request): void
    {
        if ($request->body === '') {
            return;
        }
        $type = strtolower(trim($request->header('content-type') ?? ''));
        if (!str_starts_with($type, 'application/json')) {
            throw new HttpException(415, 'Content-Type must be application/json', 'unsupported_media_type');
        }
    }

    /**
     * Load the authenticated user fresh from the database on every request so that
     * deactivation, role changes and session revocation take effect immediately.
     *
     * @return array{id: int, username: string, display_name: string, email: string, role: string, is_active: bool, must_change_password: bool}
     */
    public static function requireAuth(Request $request): array
    {
        if (isset($request->attributes['user'])) {
            return $request->attributes['user'];
        }

        $userId = $request->session->get('user_id');
        if (!is_int($userId)) {
            if (!empty($request->attributes['session_expired'])) {
                throw new HttpException(401, 'Your session has expired. Please sign in again.', 'session_expired');
            }
            throw new HttpException(401, 'Authentication required', 'unauthenticated');
        }

        $stmt = Database::connection()->prepare(
            'SELECT id, username, display_name, email, role, is_active, must_change_password, session_version '
            . 'FROM users WHERE id = :id'
        );
        $stmt->execute(['id' => $userId]);
        $row = $stmt->fetch();

        if ($row === false || (int) $row['is_active'] !== 1) {
            $request->session->destroy();
            throw new HttpException(401, 'Authentication required', 'unauthenticated');
        }
        if ((int) $row['session_version'] !== (int) $request->session->get('session_version', 0)) {
            $request->session->destroy();
            throw new HttpException(401, 'Your session was revoked. Please sign in again.', 'session_revoked');
        }

        $user = [
            'id' => (int) $row['id'],
            'username' => (string) $row['username'],
            'display_name' => (string) $row['display_name'],
            'email' => (string) $row['email'],
            'role' => (string) $row['role'],
            'is_active' => true,
            'must_change_password' => (int) $row['must_change_password'] === 1,
        ];
        $request->attributes['user'] = $user;
        return $user;
    }

    /** @param array{role: string} $user */
    public static function requirePermission(array $user, string $permission): void
    {
        if (!Rbac::can($user['role'], $permission)) {
            throw new HttpException(403, 'You do not have permission to perform this action', 'forbidden');
        }
    }

    private static function isAllowedOrigin(string $origin, ?string $host): bool
    {
        $configured = Config::get('APP_URL');
        if ($configured !== null && self::normaliseOrigin($configured) === self::normaliseOrigin($origin)) {
            return true;
        }
        if ($host === null) {
            return false;
        }
        $parts = parse_url($origin);
        if (!is_array($parts) || !isset($parts['host'])) {
            return false;
        }
        $originHost = strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
        return self::stripDefaultPort($originHost) === self::stripDefaultPort(strtolower($host));
    }

    private static function normaliseOrigin(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        return strtolower($parts['scheme'] . '://' . $parts['host']) . $port;
    }

    private static function stripDefaultPort(string $host): string
    {
        return (string) preg_replace('/:(80|443)$/', '', $host);
    }
}
