<?php

declare(strict_types=1);

/*
 * Application bootstrap: PSR-4 autoloading for the App\ namespace and
 * process-wide defaults. Every entry point (HTTP, CLI scripts, tests)
 * requires this file first.
 */

if (PHP_VERSION_ID < 80300) {
    fwrite(STDERR, "HirePulse requires PHP 8.3 or newer.\n");
    exit(1);
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');
