<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Small exact-match router. Path placeholders ({id}, {name}) match positive integers only,
 * which keeps every identifier reaching a controller numeric.
 *
 * Route options:
 *   auth                   bool         require an authenticated user (default true)
 *   permission             string|null  RBAC permission required (default null)
 *   session                bool         route participates in sessions/CSRF (default true)
 *   allow_pending_password bool         reachable while a password change is required (default false)
 */
final class Router
{
    private const DEFAULTS = [
        'auth' => true,
        'permission' => null,
        'session' => true,
        'allow_pending_password' => false,
    ];

    /** @var list<array{method: string, pattern: string, regex: string, handler: array{0: class-string, 1: string}, options: array<string, mixed>}> */
    private array $routes = [];

    /**
     * @param array{0: class-string, 1: string} $handler
     * @param array<string, mixed>              $options
     */
    public function add(string $method, string $pattern, array $handler, array $options = []): void
    {
        $unknown = array_diff_key($options, self::DEFAULTS);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unknown route option(s): ' . implode(', ', array_keys($unknown)));
        }
        $regex = '#^' . preg_replace('/\\\\\{(\w+)\\\\\}/', '(?P<$1>[1-9][0-9]{0,18})', preg_quote($pattern, '#')) . '$#';
        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $pattern,
            'regex' => $regex,
            'handler' => $handler,
            'options' => $options + self::DEFAULTS,
        ];
    }

    /** @param array{0: class-string, 1: string} $handler @param array<string, mixed> $options */
    public function get(string $pattern, array $handler, array $options = []): void
    {
        $this->add('GET', $pattern, $handler, $options);
    }

    /** @param array{0: class-string, 1: string} $handler @param array<string, mixed> $options */
    public function post(string $pattern, array $handler, array $options = []): void
    {
        $this->add('POST', $pattern, $handler, $options);
    }

    /** @param array{0: class-string, 1: string} $handler @param array<string, mixed> $options */
    public function patch(string $pattern, array $handler, array $options = []): void
    {
        $this->add('PATCH', $pattern, $handler, $options);
    }

    /** @param array{0: class-string, 1: string} $handler @param array<string, mixed> $options */
    public function delete(string $pattern, array $handler, array $options = []): void
    {
        $this->add('DELETE', $pattern, $handler, $options);
    }

    /**
     * @return array{0: array{method: string, pattern: string, regex: string, handler: array{0: class-string, 1: string}, options: array<string, mixed>}, 1: array<string, int>}
     */
    public function match(string $method, string $path): array
    {
        $allowed = [];
        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path, $matches) !== 1) {
                continue;
            }
            if ($route['method'] === $method || ($method === 'HEAD' && $route['method'] === 'GET')) {
                $params = [];
                foreach ($matches as $key => $value) {
                    if (is_string($key)) {
                        $params[$key] = (int) $value;
                    }
                }
                return [$route, $params];
            }
            $allowed[] = $route['method'];
        }

        if ($allowed !== []) {
            throw new HttpException(405, 'Method not allowed', 'method_not_allowed', [], [
                'Allow' => implode(', ', array_values(array_unique($allowed))),
            ]);
        }
        throw new HttpException(404, 'Resource not found', 'not_found');
    }

    /** @return list<array{method: string, pattern: string, regex: string, handler: array{0: class-string, 1: string}, options: array<string, mixed>}> */
    public function routes(): array
    {
        return $this->routes;
    }
}
