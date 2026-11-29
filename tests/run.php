<?php

declare(strict_types=1);

/*
 * Dependency-free test runner.
 *
 *   php tests/run.php                 run every suite
 *   php tests/run.php Validator       run tests whose Class::method contains "Validator"
 *
 * Integration tests need a disposable MySQL database: APP_ENV=testing and a DB_NAME
 * ending in "_test" (the suite drops and recreates every table). Without DB_NAME they are skipped.
 */

require __DIR__ . '/../app/bootstrap.php';

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Tests\\')) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, 6)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

use App\Core\Logger;
use Tests\SkippedTest;

Logger::setEnabled(getenv('TEST_VERBOSE') === '1');
$filter = $argv[1] ?? null;

$files = array_merge(glob(__DIR__ . '/Unit/*Test.php') ?: [], glob(__DIR__ . '/Integration/*Test.php') ?: []);
$passed = $failed = $skipped = 0;
$failures = [];
$skipReasons = [];
$start = microtime(true);

foreach ($files as $file) {
    $suite = basename(dirname($file));
    $class = 'Tests\\' . $suite . '\\' . basename($file, '.php');
    $reflection = new ReflectionClass($class);
    if ($reflection->isAbstract()) {
        continue;
    }
    foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if (!str_starts_with($method->name, 'test')) {
            continue;
        }
        $name = $reflection->getShortName() . '::' . $method->name;
        if ($filter !== null && !str_contains($name, $filter)) {
            continue;
        }
        $test = new $class();
        try {
            $test->setUp();
            $test->{$method->name}();
            $passed++;
            echo '.';
        } catch (SkippedTest $e) {
            $skipped++;
            $skipReasons[$e->getMessage()] = true;
            echo 'S';
        } catch (Throwable $e) {
            $failed++;
            $failures[] = [$name, $e];
            echo 'F';
        } finally {
            try {
                $test->tearDown();
            } catch (Throwable $e) {
                $failed++;
                $failures[] = [$name . ' (tearDown)', $e];
            }
        }
    }
}

echo PHP_EOL . PHP_EOL;
foreach ($failures as $i => [$name, $e]) {
    printf("%d) %s\n   %s: %s\n   at %s:%d\n\n", $i + 1, $name, $e::class, $e->getMessage(), $e->getFile(), $e->getLine());
}
foreach (array_keys($skipReasons) as $reason) {
    echo "Skipped: {$reason}" . PHP_EOL;
}
printf(
    "%s — %d passed, %d failed, %d skipped in %.2fs\n",
    $failed === 0 ? 'OK' : 'FAILURES',
    $passed,
    $failed,
    $skipped,
    microtime(true) - $start,
);
if ($passed + $failed === 0) {
    echo "No tests were executed.\n";
    exit(1);
}
exit($failed === 0 ? 0 : 1);
