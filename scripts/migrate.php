<?php

declare(strict_types=1);

/*
 * Apply pending database migrations.
 *   php scripts/migrate.php            apply pending migrations
 *   php scripts/migrate.php --status   list applied / pending migrations without changing anything
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require __DIR__ . '/../app/bootstrap.php';

use App\Core\Database;
use App\Core\Migrator;

try {
    $db = Database::connection();
    $migrator = new Migrator($db, __DIR__ . '/../database/migrations');

    if (in_array('--status', $argv, true)) {
        $applied = [];
        try {
            foreach ($db->query('SELECT version, applied_at FROM schema_migrations') as $row) {
                $applied[$row['version']] = $row['applied_at'];
            }
        } catch (PDOException) {
            // schema_migrations does not exist yet: everything is pending.
        }
        foreach ($migrator->files() as $file) {
            $version = basename($file, '.sql');
            printf("%-40s %s\n", $version, isset($applied[$version]) ? 'applied ' . $applied[$version] : 'PENDING');
        }
        exit(0);
    }

    $migrator->run(static function (string $line): void {
        fwrite(STDOUT, $line . PHP_EOL);
    });
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
