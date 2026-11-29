<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\ArraySession;
use App\Core\Database;
use Tests\IntegrationTestCase;

final class AuthTest extends IntegrationTestCase
{
    public function testSessionEndpointIssuesCsrfToken(): void
    {
        $body = $this->body($this->call('GET', '/api/session'));
        $this->assertSame(64, strlen($body['csrf_token']));
        $this->assertNull($body['user']);
        $this->assertSame(1800, $body['session']['idle_timeout_seconds']);
        $this->assertSame(28800, $body['session']['absolute_timeout_seconds']);
    }

    public function testLoginEstablishesSessionAfterRegeneration(): void
    {
        $user = $this->createUser('recruiter');
        $before = time();
        $response = $this->call('POST', '/api/login', ['username' => $user['username'], 'password' => self::PASSWORD]);
        $this->assertSame(200, $response->status, $response->body);
        $body = $this->body($response);

        $this->assertSame(1, $this->session->regenerations, 'Session id must be regenerated on login');
        $this->assertSame($user['id'], $this->session->get('user_id'));
        $this->assertTrue($this->session->get('authenticated_at') >= $before);
        $this->assertSame($this->session->get('authenticated_at'), $this->session->get('last_seen'));
        $this->assertSame($body['csrf_token'], $this->session->get('csrf_token'), 'CSRF token is rotated on login');
        $this->assertSame('recruiter', $body['user']['role']);
        $this->assertContains('candidates.write', $body['user']['permissions']);
        $this->assertCount(1, $this->auditRows('auth.login'));
        $this->assertSame(200, $this->call('GET', '/api/me')->status);
    }

    public function testLoginAcceptsEmailCaseInsensitively(): void
    {
        $user = $this->createUser('viewer');
        $response = $this->call('POST', '/api/login', ['username' => strtoupper($user['email']), 'password' => self::PASSWORD]);
        $this->assertSame(200, $response->status);
    }

    public function testLoginRequiresCsrfToken(): void
    {
        $user = $this->createUser('viewer');
        $response = $this->call('POST', '/api/login', ['username' => $user['username'], 'password' => self::PASSWORD], [], false);
        $this->assertSame(403, $response->status);
        $this->assertSame('csrf_failed', $this->body($response)['code']);
    }

    public function testFailedLoginIsGenericAndAudited(): void
    {
        $user = $this->createUser('viewer');
        $bad = $this->call('POST', '/api/login', ['username' => $user['username'], 'password' => 'Wrong-Password-123']);
        $unknown = $this->call('POST', '/api/login', ['username' => 'ghost', 'password' => 'Wrong-Password-123']);
        $this->assertSame(401, $bad->status);
        $this->assertSame(401, $unknown->status);
        $this->assertSame($this->body($bad)['error'], $this->body($unknown)['error'], 'No account enumeration');
        $rows = $this->auditRows('auth.login_failed');
        $this->assertCount(2, $rows);
        $this->assertSame('bad_password', json_decode($rows[0]['metadata'], true)['reason']);
        $this->assertNull($this->session->get('user_id'));
    }

    public function testInactiveUserCannotLogIn(): void
    {
        $user = $this->createUser('viewer', ['is_active' => 0]);
        $this->assertSame(401, $this->call('POST', '/api/login', ['username' => $user['username'], 'password' => self::PASSWORD])->status);
    }

    public function testBruteForceIsThrottled(): void
    {
        $user = $this->createUser('viewer');
        for ($i = 0; $i < 5; $i++) {
            $this->call('POST', '/api/login', ['username' => $user['username'], 'password' => 'Wrong-Password-123']);
        }
        $response = $this->call('POST', '/api/login', ['username' => $user['username'], 'password' => self::PASSWORD]);
        $this->assertSame(429, $response->status, 'Even the right password is refused while locked out');
        $this->assertSame('900', $response->headers['Retry-After']);
    }

    public function testLogoutDestroysSession(): void
    {
        $this->loginAs('viewer');
        $this->assertSame(204, $this->call('POST', '/api/logout')->status);
        $this->assertSame(401, $this->call('GET', '/api/me')->status);
        $this->assertCount(1, $this->auditRows('auth.logout'));
    }

    public function testIdleSessionExpiresWithSessionExpiredCode(): void
    {
        $this->loginAs('viewer');
        $this->session->set('last_seen', time() - 1801);
        $response = $this->call('GET', '/api/me');
        $this->assertSame(401, $response->status);
        $this->assertSame('session_expired', $this->body($response)['code']);
    }

    public function testAbsoluteSessionLifetimeIsEnforced(): void
    {
        $this->loginAs('viewer');
        $this->session->set('authenticated_at', time() - 28801);
        $this->assertSame('session_expired', $this->body($this->call('GET', '/api/me'))['code']);
    }

    public function testRequestsRefreshLastSeen(): void
    {
        $this->loginAs('viewer');
        $this->session->set('last_seen', time() - 600);
        $this->call('GET', '/api/me');
        $this->assertTrue($this->session->get('last_seen') >= time() - 1);
    }

    public function testDeactivationTakesEffectImmediately(): void
    {
        $user = $this->loginAs('recruiter');
        Database::connection()->prepare('UPDATE users SET is_active = 0 WHERE id = :id')->execute(['id' => $user['id']]);
        $this->assertSame(401, $this->call('GET', '/api/me')->status);
    }

    public function testMustChangePasswordGatesTheApi(): void
    {
        $user = $this->createUser('recruiter', ['must_change_password' => 1]);
        $this->login($user);
        $blocked = $this->call('GET', '/api/departments');
        $this->assertSame(403, $blocked->status);
        $this->assertSame('password_change_required', $this->body($blocked)['code']);
        $this->assertSame(200, $this->call('GET', '/api/me')->status);

        $changed = $this->call('POST', '/api/me/password', ['current_password' => self::PASSWORD, 'new_password' => 'Brand-New-Secret-42']);
        $this->assertSame(200, $changed->status, $changed->body);
        $this->assertFalse($this->body($changed)['user']['must_change_password']);
        $this->assertSame(200, $this->call('GET', '/api/departments')->status);
        $this->assertCount(1, $this->auditRows('user.password_change'));
    }

    public function testPasswordChangeEnforcesPolicyAndCurrentPassword(): void
    {
        $this->loginAs('recruiter');
        $weak = $this->call('POST', '/api/me/password', ['current_password' => self::PASSWORD, 'new_password' => 'short']);
        $this->assertSame(422, $weak->status);
        $this->assertSame('new_password', $this->body($weak)['details']['field']);
        $wrong = $this->call('POST', '/api/me/password', ['current_password' => 'Not-The-Password-1', 'new_password' => 'Brand-New-Secret-42']);
        $this->assertSame('current_password', $this->body($wrong)['details']['field']);
        $same = $this->call('POST', '/api/me/password', ['current_password' => self::PASSWORD, 'new_password' => self::PASSWORD]);
        $this->assertSame(422, $same->status);
    }

    public function testPasswordChangeRevokesOtherSessions(): void
    {
        $user = $this->createUser('recruiter');
        $other = new ArraySession();
        $this->login($user);
        $this->login($user, $other);

        $this->call('POST', '/api/me/password', ['current_password' => self::PASSWORD, 'new_password' => 'Brand-New-Secret-42']);
        $this->assertSame(200, $this->call('GET', '/api/me')->status, 'Current session survives');
        $revoked = $this->call('GET', '/api/me', null, [], true, $other);
        $this->assertSame(401, $revoked->status);
        $this->assertSame('session_revoked', $this->body($revoked)['code']);
    }

    public function testLegacyHashIsUpgradedOnLogin(): void
    {
        $user = $this->createUser('viewer');
        $legacy = password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 5]);
        Database::connection()->prepare('UPDATE users SET password_hash = :h WHERE id = :id')->execute(['h' => $legacy, 'id' => $user['id']]);
        $this->login($user);
        $hash = Database::connection()->query("SELECT password_hash FROM users WHERE id = {$user['id']}")->fetchColumn();
        $this->assertTrue($hash !== $legacy, 'Hash should be rehashed with current parameters');
        $this->assertTrue(password_verify(self::PASSWORD, $hash));
    }
}
