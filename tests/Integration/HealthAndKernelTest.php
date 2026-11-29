<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Config;
use App\Core\Database;
use Tests\IntegrationTestCase;

final class HealthAndKernelTest extends IntegrationTestCase
{
    public function testHealthzIsDependencyFree(): void
    {
        $response = $this->call('GET', '/healthz');
        $this->assertSame(200, $response->status);
        $this->assertSame(['status' => 'ok'], $this->body($response));
        $this->assertSame([], $this->session->data, 'Probes must not create sessions');
    }

    public function testReadyzChecksDatabase(): void
    {
        $response = $this->call('GET', '/readyz');
        $this->assertSame(200, $response->status);
        $this->assertSame('ok', $this->body($response)['checks']['database']);
    }

    public function testReadyzReturns503WhenDatabaseUnavailable(): void
    {
        $saved = Database::connection();
        Database::setConnection(null);
        Config::set('DB_PORT', '1');
        Config::set('DB_CONNECT_TIMEOUT', '1');
        try {
            $response = $this->call('GET', '/readyz');
            $this->assertSame(503, $response->status);
            $this->assertSame('unavailable', $this->body($response)['status']);
            $this->assertSame(200, $this->call('GET', '/healthz')->status, 'Liveness must not depend on the database');
        } finally {
            Database::setConnection($saved);
        }
    }

    public function testUnknownRouteAndMethod(): void
    {
        $this->assertSame(404, $this->call('GET', '/api/nope')->status);
        $response = $this->call('PUT', '/api/departments');
        $this->assertSame(405, $response->status);
        $this->assertSame('GET, POST', $response->headers['Allow']);
    }

    public function testResponsesCarrySecurityHeadersAndRequestId(): void
    {
        $response = $this->call('GET', '/api/departments', null, ['x-request-id' => 'abcdef12-3456']);
        $this->assertSame(401, $response->status);
        $this->assertSame('abcdef12-3456', $response->headers['X-Request-Id']);
        $this->assertSame('no-store', $response->headers['Cache-Control']);
        $this->assertSame('DENY', $response->headers['X-Frame-Options']);
        $generated = $this->call('GET', '/healthz', null, ['x-request-id' => '<script>'])->headers['X-Request-Id'];
        $this->assertSame(1, preg_match('/^[a-f0-9]{16}$/', $generated), 'Unsafe request ids are replaced');
    }

    public function testMalformedJsonAndWrongContentType(): void
    {
        $this->loginAs('admin');
        $response = $this->app->handle(new \App\Core\Request(
            'POST', '/api/departments', [],
            ['host' => 'hirepulse.test', 'content-type' => 'application/json', 'x-csrf-token' => $this->session->get('csrf_token')],
            '{"name":', '203.0.113.10', $this->session,
        ));
        $this->assertSame(400, $response->status);
        $form = $this->call('POST', '/api/departments', ['name' => 'x'], ['content-type' => 'application/x-www-form-urlencoded']);
        $this->assertSame(415, $form->status);
    }
}
