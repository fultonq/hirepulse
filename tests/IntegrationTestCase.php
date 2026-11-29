<?php

declare(strict_types=1);

namespace Tests;

use App\Core\App;
use App\Core\ArraySession;
use App\Core\Config;
use App\Core\Database;
use App\Core\Migrator;
use App\Core\Request;
use App\Core\Response;
use App\Middleware\Security;
use App\Services\PasswordHasher;

/**
 * Drives the real HTTP kernel against a real MySQL database. Each test starts
 * from empty tables; the schema is rebuilt from the migrations once per run.
 */
abstract class IntegrationTestCase extends TestCase
{
    public const PASSWORD = 'Correct-Horse-Battery-9';

    private static bool $schemaReady = false;
    private static int $userSeq = 0;

    protected App $app;
    protected ArraySession $session;

    public function setUp(): void
    {
        $name = Config::get('DB_NAME');
        if ($name === null) {
            $this->skip('integration tests need DB_HOST/DB_NAME/DB_USER/DB_PASS (see README)');
        }
        if (Config::appEnv() !== 'testing' || !str_ends_with($name, '_test')) {
            $this->fail('Refusing to run integration tests: set APP_ENV=testing and use a DB_NAME ending in "_test"');
        }

        $db = Database::connection();
        if (!self::$schemaReady) {
            $db->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($db->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $table) {
                $db->exec("DROP TABLE `{$table}`");
            }
            $db->exec('SET FOREIGN_KEY_CHECKS = 1');
            (new Migrator($db, __DIR__ . '/../database/migrations'))->run();
            self::$schemaReady = true;
        } else {
            $db->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($db->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $table) {
                if ($table !== 'schema_migrations') {
                    $db->exec("TRUNCATE TABLE `{$table}`");
                }
            }
            $db->exec('SET FOREIGN_KEY_CHECKS = 1');
        }

        $this->app = App::create();
        $this->session = new ArraySession();
    }

    /** @param array<string, mixed>|null $body @param array<string, string> $headers */
    protected function call(
        string $method,
        string $uri,
        ?array $body = null,
        array $headers = [],
        bool $withCsrf = true,
        ?ArraySession $session = null,
    ): Response {
        $session ??= $this->session;
        $headers = array_change_key_case($headers) + ['host' => 'hirepulse.test'];
        $raw = $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR);
        if ($raw !== '') {
            $headers['content-type'] ??= 'application/json';
        }
        if ($withCsrf && !in_array($method, ['GET', 'HEAD'], true)) {
            $headers['x-csrf-token'] ??= Security::csrfToken($session);
        }
        $path = (string) parse_url($uri, PHP_URL_PATH);
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

        return $this->app->handle(new Request($method, $path, $query, $headers, $raw, '203.0.113.10', $session));
    }

    /** @param array<string, mixed> $overrides @return array<string, mixed> */
    protected function createUser(string $role = 'admin', array $overrides = []): array
    {
        self::$userSeq++;
        $user = $overrides + [
            'username' => "{$role}" . self::$userSeq,
            'display_name' => ucfirst($role) . ' ' . self::$userSeq,
            'email' => "{$role}" . self::$userSeq . '@example.test',
            'role' => $role,
            'is_active' => 1,
            'must_change_password' => 0,
        ];
        Database::connection()->prepare(
            'INSERT INTO users (username, display_name, email, password_hash, role, is_active, must_change_password) '
            . 'VALUES (:username, :display_name, :email, :hash, :role, :is_active, :must_change_password)'
        )->execute([
            'username' => $user['username'], 'display_name' => $user['display_name'], 'email' => $user['email'],
            'hash' => PasswordHasher::hash(self::PASSWORD), 'role' => $user['role'],
            'is_active' => $user['is_active'], 'must_change_password' => $user['must_change_password'],
        ]);
        $user['id'] = (int) Database::connection()->lastInsertId();
        return $user;
    }

    /** @return array<string, mixed> The created user. */
    protected function loginAs(string $role = 'admin', ?ArraySession $session = null): array
    {
        $user = $this->createUser($role);
        $this->login($user, $session);
        return $user;
    }

    /** @param array<string, mixed> $user */
    protected function login(array $user, ?ArraySession $session = null): void
    {
        $response = $this->call('POST', '/api/login', ['username' => $user['username'], 'password' => self::PASSWORD], [], true, $session);
        $this->assertSame(200, $response->status, 'Login failed: ' . $response->body);
    }

    /** @return array<string, mixed> */
    protected function body(Response $response): array
    {
        return (array) $response->json();
    }

    /** @return list<array<string, mixed>> */
    protected function auditRows(string $action): array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM audit_log WHERE action = :a ORDER BY id');
        $stmt->execute(['a' => $action]);
        return $stmt->fetchAll();
    }

    protected function createDepartment(string $name = 'Engineering'): int
    {
        Database::connection()->prepare('INSERT INTO departments (name) VALUES (:n)')->execute(['n' => $name]);
        return (int) Database::connection()->lastInsertId();
    }

    protected function createPosition(int $departmentId, string $status = 'open', ?int $managerId = null): int
    {
        Database::connection()->prepare(
            'INSERT INTO positions (department_id, title, status, hiring_manager_id) VALUES (:d, :t, :s, :m)'
        )->execute(['d' => $departmentId, 't' => 'Engineer', 's' => $status, 'm' => $managerId]);
        return (int) Database::connection()->lastInsertId();
    }
}
