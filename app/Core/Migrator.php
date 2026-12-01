<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Versioned SQL migration runner.
 *
 * - Applies database/migrations/*.sql in natural filename order, once each.
 * - Serialised with a MySQL advisory lock so concurrent deploys cannot race.
 * - Records a SHA-256 checksum and refuses to run if an applied file was edited.
 * - MySQL DDL commits implicitly, so a transaction cannot make a migration atomic:
 *   migrations are written to be idempotent (IF NOT EXISTS) and re-runnable instead,
 *   and are executed one statement at a time so failures name the exact statement.
 *   "Duplicate column/key name" errors are treated as already applied, which makes
 *   ALTER TABLE ... ADD COLUMN / ADD INDEX statements re-runnable too.
 */
final class Migrator
{
    private const LOCK_NAME = 'hirepulse_schema_migrations';

    /** MySQL errors meaning a statement's effect already exists: 1060 duplicate column, 1061 duplicate key name. */
    private const ALREADY_APPLIED_ERRORS = [1060, 1061];

    public function __construct(private readonly PDO $db, private readonly string $directory)
    {
    }

    /**
     * @param callable(string): void|null $output
     * @return list<string> Versions applied by this run.
     */
    public function run(?callable $output = null): array
    {
        $output ??= static function (string $line): void {
        };

        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations ('
            . 'version VARCHAR(191) NOT NULL PRIMARY KEY, '
            . 'checksum CHAR(64) NOT NULL, '
            . 'applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci'
        );

        $lock = $this->db->query("SELECT GET_LOCK('" . self::LOCK_NAME . "', 60)")->fetchColumn();
        if ((int) $lock !== 1) {
            throw new RuntimeException('Another migration run holds the schema lock; aborting');
        }

        try {
            $applied = [];
            foreach ($this->db->query('SELECT version, checksum FROM schema_migrations') as $row) {
                $applied[$row['version']] = $row['checksum'];
            }

            $ran = [];
            foreach ($this->files() as $file) {
                $version = basename($file, '.sql');
                $sql = (string) file_get_contents($file);
                $checksum = hash('sha256', $sql);

                if (isset($applied[$version])) {
                    if (!hash_equals($applied[$version], $checksum)) {
                        throw new RuntimeException(
                            "Migration {$version} was modified after it was applied; add a new migration instead"
                        );
                    }
                    continue;
                }

                foreach (self::splitStatements($sql) as $index => $statement) {
                    try {
                        $this->db->exec($statement);
                    } catch (PDOException $e) {
                        // Re-running a partially applied migration: the object already exists.
                        if (in_array((int) ($e->errorInfo[1] ?? 0), self::ALREADY_APPLIED_ERRORS, true)) {
                            continue;
                        }
                        throw new RuntimeException(
                            "Migration {$version} failed at statement #" . ($index + 1) . ': ' . $e->getMessage(),
                            0,
                            $e,
                        );
                    } catch (Throwable $e) {
                        throw new RuntimeException(
                            "Migration {$version} failed at statement #" . ($index + 1) . ': ' . $e->getMessage(),
                            0,
                            $e,
                        );
                    }
                }

                $this->db->prepare('INSERT INTO schema_migrations (version, checksum) VALUES (:v, :c)')
                    ->execute(['v' => $version, 'c' => $checksum]);
                $ran[] = $version;
                $output("Applied {$version}");
            }

            if ($ran === []) {
                $output('Schema is up to date');
            }
            return $ran;
        } finally {
            $this->db->query("SELECT RELEASE_LOCK('" . self::LOCK_NAME . "')");
        }
    }

    /** @return list<string> */
    public function files(): array
    {
        $files = glob(rtrim($this->directory, '/') . '/*.sql') ?: [];
        natsort($files);
        return array_values($files);
    }

    /**
     * Split a migration into statements on semicolons that end a line.
     * Full-line "--" comments are removed. Migrations must not contain
     * semicolons at the end of a line inside string literals or routines.
     *
     * @return list<string>
     */
    public static function splitStatements(string $sql): array
    {
        $lines = preg_split('/\R/', $sql) ?: [];
        $lines = array_filter($lines, static fn (string $l): bool => !str_starts_with(ltrim($l), '--'));
        $parts = preg_split('/;\s*(?:\n|$)/', implode("\n", $lines)) ?: [];
        return array_values(array_filter(array_map('trim', $parts), static fn (string $s): bool => $s !== ''));
    }
}
