<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\App;
use App\Core\HttpException;
use App\Core\Router;
use Tests\TestCase;

final class RouterTest extends TestCase
{
    public function testMatchesParametersAsIntegers(): void
    {
        $router = new Router();
        $router->post('/api/candidates/{id}/stage', ['C', 'stage'], ['permission' => 'candidates.advance']);
        [$route, $params] = $router->match('POST', '/api/candidates/42/stage');
        $this->assertSame(['id' => 42], $params);
        $this->assertSame('candidates.advance', $route['options']['permission']);
        $this->assertTrue($route['options']['auth'], 'Routes require authentication by default');
    }

    public function testRejectsNonNumericAndZeroIds(): void
    {
        $router = new Router();
        $router->get('/api/x/{id}', ['C', 'show']);
        foreach (['/api/x/abc', '/api/x/0', '/api/x/1;2', '/api/x/-1', '/api/x/1/extra'] as $path) {
            $e = $this->assertThrows(HttpException::class, fn () => $router->match('GET', $path));
            $this->assertSame(404, $e->status, $path);
        }
    }

    public function testMethodNotAllowedListsAllowedMethods(): void
    {
        $router = new Router();
        $router->get('/api/x', ['C', 'index']);
        $router->post('/api/x', ['C', 'store']);
        $e = $this->assertThrows(HttpException::class, fn () => $router->match('PUT', '/api/x'));
        $this->assertSame(405, $e->status);
        $this->assertSame('GET, POST', $e->headers['Allow']);
    }

    public function testHeadFallsBackToGet(): void
    {
        $router = new Router();
        $router->get('/healthz', ['H', 'healthz'], ['auth' => false]);
        [$route] = $router->match('HEAD', '/healthz');
        $this->assertSame('GET', $route['method']);
    }

    public function testUnknownOptionIsRejected(): void
    {
        $this->assertThrows(\InvalidArgumentException::class, fn () => (new Router())->get('/x', ['C', 'm'], ['permision' => 'typo']));
    }

    public function testEveryApplicationRouteIsProtected(): void
    {
        $public = ['GET /healthz', 'GET /readyz', 'GET /api/session', 'POST /api/login'];
        $selfService = ['POST /api/logout', 'GET /api/me', 'POST /api/me/password', 'GET /api/meta'];
        foreach (App::create()->router()->routes() as $route) {
            $key = $route['method'] . ' ' . $route['pattern'];
            if (in_array($key, $public, true)) {
                $this->assertFalse($route['options']['auth'], "{$key} should be public");
                continue;
            }
            $this->assertTrue($route['options']['auth'], "{$key} must require authentication");
            if (!in_array($key, $selfService, true)) {
                $this->assertTrue(is_string($route['options']['permission']), "{$key} must declare a permission");
            }
            [$class, $method] = $route['handler'];
            $this->assertTrue(method_exists($class, $method), "{$key} handler {$class}::{$method} must exist");
        }
    }
}
