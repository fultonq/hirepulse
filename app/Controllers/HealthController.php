<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\JsonResponse;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use Throwable;

final class HealthController
{
    /** GET /healthz — liveness. Dependency-free: answers as long as PHP can serve requests. */
    public function healthz(Request $request): Response
    {
        return JsonResponse::make(['status' => 'ok']);
    }

    /** GET /readyz — readiness. 503 when the database is unreachable so load balancers stop routing here. */
    public function readyz(Request $request): Response
    {
        try {
            $ok = (int) Database::connection()->query('SELECT 1')->fetchColumn() === 1;
        } catch (Throwable $e) {
            // Drop a broken connection so the next probe reconnects instead of reusing it.
            Database::setConnection(null);
            Logger::warning('Readiness check failed', ['exception' => $e::class]);
            $ok = false;
        }
        return $ok
            ? JsonResponse::make(['status' => 'ready', 'checks' => ['database' => 'ok']])
            : JsonResponse::make(['status' => 'unavailable', 'checks' => ['database' => 'failed']], 503);
    }
}
