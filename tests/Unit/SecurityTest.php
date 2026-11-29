<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\ArraySession;
use App\Core\Config;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Middleware\Security;
use Tests\TestCase;

final class SecurityTest extends TestCase
{
    private function request(string $method, array $headers = [], ?ArraySession $session = null, string $body = ''): Request
    {
        return new Request($method, '/api/x', [], $headers + ['host' => 'app.test'], $body, '127.0.0.1', $session ?? new ArraySession());
    }

    public function testCsrfAcceptsMatchingToken(): void
    {
        $session = new ArraySession();
        $token = Security::csrfToken($session);
        $this->assertSame(64, strlen($token));
        $this->assertSame($token, Security::csrfToken($session), 'Token must be stable within a session');
        Security::requireCsrf($this->request('POST', ['x-csrf-token' => $token], $session));
    }

    public function testCsrfRejectsMissingOrWrongToken(): void
    {
        $session = new ArraySession();
        Security::csrfToken($session);
        $e = $this->assertThrows(HttpException::class, fn () => Security::requireCsrf($this->request('POST', [], $session)));
        $this->assertSame(403, $e->status);
        $this->assertThrows(HttpException::class, fn () => Security::requireCsrf($this->request('DELETE', ['x-csrf-token' => str_repeat('a', 64)], $session)));
        // A session without a token never validates, even against an empty header.
        $this->assertThrows(HttpException::class, fn () => Security::requireCsrf($this->request('POST', ['x-csrf-token' => ''])));
    }

    public function testCsrfIgnoresSafeMethods(): void
    {
        Security::requireCsrf($this->request('GET'));
        Security::requireCsrf($this->request('HEAD'));
        $this->assertTrue(true);
    }

    public function testCsrfRejectsForeignOrigin(): void
    {
        $session = new ArraySession();
        $token = Security::csrfToken($session);
        $this->assertThrows(
            HttpException::class,
            fn () => Security::requireCsrf($this->request('POST', ['x-csrf-token' => $token, 'origin' => 'https://evil.test'], $session)),
            'Cross-origin',
        );
        Security::requireCsrf($this->request('POST', ['x-csrf-token' => $token, 'origin' => 'https://app.test'], $session));
        Security::requireCsrf($this->request('POST', ['x-csrf-token' => $token, 'origin' => 'https://app.test:443'], $session));
        Config::set('APP_URL', 'https://hire.example.com');
        Security::requireCsrf($this->request('POST', ['x-csrf-token' => $token, 'origin' => 'https://hire.example.com'], $session));
    }

    public function testRequireJsonRejectsFormBodies(): void
    {
        $e = $this->assertThrows(
            HttpException::class,
            fn () => Security::requireJson($this->request('POST', ['content-type' => 'application/x-www-form-urlencoded'], null, 'a=b')),
        );
        $this->assertSame(415, $e->status);
        Security::requireJson($this->request('POST', ['content-type' => 'application/json; charset=utf-8'], null, '{}'));
        Security::requireJson($this->request('POST')); // empty body
    }

    public function testActiveSessionUpdatesLastSeen(): void
    {
        $session = new ArraySession();
        $session->data = ['user_id' => 1, 'authenticated_at' => 1000, 'last_seen' => 1000];
        Security::enforceSessionPolicy($this->request('GET', [], $session), 1000 + 1799);
        $this->assertSame(2799, $session->get('last_seen'));
        $this->assertSame(1, $session->get('user_id'));
    }

    public function testIdleTimeoutExpiresSessionAfterThirtyMinutes(): void
    {
        $session = new ArraySession();
        $session->data = ['user_id' => 1, 'authenticated_at' => 1000, 'last_seen' => 1000];
        $request = $this->request('GET', [], $session);
        Security::enforceSessionPolicy($request, 1000 + 1801);
        $this->assertNull($session->get('user_id'));
        $this->assertSame(1, $session->destructions);
        $this->assertTrue($request->attributes['session_expired']);
        $e = $this->assertThrows(HttpException::class, fn () => Security::requireAuth($request));
        $this->assertSame('session_expired', $e->errorCode);
    }

    public function testAbsoluteTimeoutExpiresActiveSessionAfterEightHours(): void
    {
        $session = new ArraySession();
        $now = 100000;
        $session->data = ['user_id' => 1, 'authenticated_at' => $now - 28801, 'last_seen' => $now - 10];
        Security::enforceSessionPolicy($this->request('GET', [], $session), $now);
        $this->assertNull($session->get('user_id'));
    }

    public function testSessionMissingTimestampsIsExpired(): void
    {
        $session = new ArraySession();
        $session->data = ['user_id' => 1];
        Security::enforceSessionPolicy($this->request('GET', [], $session), 5000);
        $this->assertNull($session->get('user_id'));
    }

    public function testTimeoutsAreConfigurable(): void
    {
        Config::set('SESSION_IDLE_SECONDS', '600');
        Config::set('SESSION_ABSOLUTE_SECONDS', '3600');
        $this->assertSame(600, Security::idleTimeout());
        $this->assertSame(3600, Security::absoluteTimeout());
        Config::set('SESSION_IDLE_SECONDS', '5');
        $this->assertSame(60, Security::idleTimeout(), 'Idle timeout has a sane floor');
    }

    public function testAnonymousSessionIsUntouched(): void
    {
        $session = new ArraySession();
        Security::enforceSessionPolicy($this->request('GET', [], $session), 5000);
        $this->assertSame([], $session->data);
    }

    public function testSecurityHeaders(): void
    {
        Config::set('APP_ENV', 'production');
        $response = new Response(200);
        Security::applyHeaders($response);
        $this->assertStringContains("default-src 'none'", $response->headers['Content-Security-Policy']);
        $this->assertStringContains("frame-ancestors 'none'", $response->headers['Content-Security-Policy']);
        $this->assertSame('nosniff', $response->headers['X-Content-Type-Options']);
        $this->assertSame('no-store', $response->headers['Cache-Control']);
        $this->assertStringContains('max-age=31536000', $response->headers['Strict-Transport-Security']);

        Config::set('APP_ENV', 'development');
        $dev = new Response(200);
        Security::applyHeaders($dev);
        $this->assertFalse(isset($dev->headers['Strict-Transport-Security']));
    }
}
