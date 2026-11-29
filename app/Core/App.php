<?php

declare(strict_types=1);

namespace App\Core;

use App\Middleware\Security;
use PDOException;
use Throwable;

/**
 * HTTP kernel: routes a Request through the security pipeline to a controller
 * and converts every outcome, including failures, into a Response.
 */
final class App
{
    public function __construct(private readonly Router $router)
    {
    }

    public static function create(): self
    {
        $router = new Router();
        (require __DIR__ . '/../routes.php')($router);
        return new self($router);
    }

    public function router(): Router
    {
        return $this->router;
    }

    public function handle(Request $request): Response
    {
        $started = hrtime(true);
        $requestId = self::requestId($request);
        $request->attributes['request_id'] = $requestId;

        try {
            [$route, $params] = $this->router->match($request->method, $request->path);
            $options = $route['options'];

            if ($options['session']) {
                Security::enforceSessionPolicy($request);
                if ($request->isUnsafe()) {
                    Security::requireJson($request);
                    Security::requireCsrf($request);
                }
            }

            if ($options['auth']) {
                $user = Security::requireAuth($request);
                if ($user['must_change_password'] && !$options['allow_pending_password']) {
                    throw new HttpException(
                        403,
                        'You must change your password before continuing',
                        'password_change_required',
                    );
                }
                if ($options['permission'] !== null) {
                    Security::requirePermission($user, $options['permission']);
                }
            }

            [$class, $method] = $route['handler'];
            $response = (new $class())->{$method}($request, $params);
        } catch (HttpException $e) {
            $response = JsonResponse::error($e->status, $e->getMessage(), $e->errorCode, $e->details);
            foreach ($e->headers as $name => $value) {
                $response->headers[$name] = $value;
            }
        } catch (PDOException $e) {
            $response = self::databaseError($e, $requestId);
        } catch (Throwable $e) {
            Logger::error('Unhandled exception', [
                'request_id' => $requestId,
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'at' => $e->getFile() . ':' . $e->getLine(),
            ]);
            $response = JsonResponse::error(500, 'An unexpected error occurred', 'internal_error');
        }

        if ($request->method === 'HEAD') {
            $response->body = '';
        }
        $response->headers['X-Request-Id'] = $requestId;
        Security::applyHeaders($response);

        // Access log: the query string is deliberately omitted (search terms can contain PII).
        Logger::info('request', [
            'request_id' => $requestId,
            'method' => $request->method,
            'path' => $request->path,
            'status' => $response->status,
            'duration_ms' => round((hrtime(true) - $started) / 1e6, 1),
            'user_id' => $request->userId(),
        ]);

        return $response;
    }

    private static function requestId(Request $request): string
    {
        $incoming = $request->header('x-request-id');
        if ($incoming !== null && preg_match('/^[A-Za-z0-9-]{8,64}$/', $incoming) === 1) {
            return $incoming;
        }
        return bin2hex(random_bytes(8));
    }

    /** Map integrity violations to client errors; anything else is logged without values (which may hold PII). */
    private static function databaseError(PDOException $e, string $requestId): Response
    {
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        return match ($driverCode) {
            1062 => JsonResponse::error(409, 'A record with the same unique value already exists', 'duplicate'),
            1451 => JsonResponse::error(409, 'This record is still referenced by other records', 'in_use'),
            1452 => JsonResponse::error(422, 'A referenced record does not exist', 'invalid_reference'),
            default => (static function () use ($e, $requestId, $driverCode): Response {
                $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                Logger::error('Database error', [
                    'request_id' => $requestId,
                    'sqlstate' => $sqlState,
                    'driver_code' => $driverCode,
                    'at' => $e->getFile() . ':' . $e->getLine(),
                ]);
                // Connection loss, lock timeouts and deadlocks are transient: tell clients to retry.
                $transient = str_starts_with($sqlState, '08')
                    || in_array($driverCode, [1040, 1205, 1213, 2002, 2003, 2006, 2013], true);
                if ($transient) {
                    return JsonResponse::error(503, 'The service is temporarily unavailable', 'database_unavailable')
                        ->withHeader('Retry-After', '5');
                }
                return JsonResponse::error(500, 'An unexpected error occurred', 'internal_error');
            })(),
        };
    }
}
