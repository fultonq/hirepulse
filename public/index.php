<?php

declare(strict_types=1);

/*
 * Front controller for /api/*, /healthz and /readyz.
 *
 * In production nginx serves the static UI and forwards only those paths here.
 * For local development the same file works as a router for PHP's built-in server:
 *   php -S 127.0.0.1:8000 -t public public/index.php
 */

require __DIR__ . '/../app/bootstrap.php';

use App\Core\App;
use App\Core\Config;
use App\Core\DbSessionHandler;
use App\Core\JsonResponse;
use App\Core\Logger;
use App\Core\NativeSession;
use App\Core\Request;
use App\Middleware\Security;

if (PHP_SAPI === 'cli-server') {
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if ($path === '/' || $path === '/index.html') {
        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; "
            . "connect-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
        readfile(__DIR__ . '/index.html');
        return true;
    }
    $file = realpath(__DIR__ . $path);
    if ($file !== false && str_starts_with($file, __DIR__ . '/assets/') && is_file($file)) {
        return false; // let the built-in server stream static assets
    }
}

try {
    $idle = Security::idleTimeout();
    $session = new NativeSession(
        new DbSessionHandler($idle),
        Config::bool('SESSION_SECURE_COOKIE', true),
        $idle,
    );
    $request = Request::fromGlobals($session);
    $response = App::create()->handle($request);
} catch (Throwable $e) {
    // Configuration/bootstrap failures: never leak details to the client.
    Logger::error('Bootstrap failure', ['exception' => $e::class, 'message' => $e->getMessage()]);
    $response = JsonResponse::error(500, 'An unexpected error occurred', 'internal_error');
    Security::applyHeaders($response);
}

$response->send();
