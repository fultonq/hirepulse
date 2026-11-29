<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Config;
use App\Core\Migrator;
use App\Core\Request;
use App\Core\HttpException;
use App\Services\Rbac;
use App\Services\StageMachine;
use Tests\TestCase;

final class DomainTest extends TestCase
{
    public function testRbacMatrix(): void
    {
        $this->assertTrue(Rbac::can('admin', 'audit.read'));
        $this->assertTrue(Rbac::can('admin', 'roles.approve'));
        $this->assertTrue(Rbac::can('recruiter', 'candidates.write'));
        $this->assertFalse(Rbac::can('recruiter', 'departments.write'));
        $this->assertFalse(Rbac::can('recruiter', 'users.write'));
        $this->assertTrue(Rbac::can('hiring_manager', 'candidates.advance'));
        $this->assertFalse(Rbac::can('hiring_manager', 'candidates.write'));
        $this->assertFalse(Rbac::can('viewer', 'candidates.read'), 'Viewers must not see candidate PII');
        $this->assertTrue(Rbac::can('viewer', 'reports.read'));
        $this->assertFalse(Rbac::can('superuser', 'reports.read'));
        $this->assertSame([], Rbac::permissions('nobody'));
    }

    public function testStageTransitions(): void
    {
        $this->assertTrue(StageMachine::canTransition('applied', 'screening'));
        $this->assertTrue(StageMachine::canTransition('offer', 'hired'));
        $this->assertTrue(StageMachine::canTransition('rejected', 'applied'));
        $this->assertFalse(StageMachine::canTransition('applied', 'hired'));
        $this->assertFalse(StageMachine::canTransition('hired', 'rejected'), 'Hires are final');
        $this->assertFalse(StageMachine::canTransition('bogus', 'applied'));
        foreach (StageMachine::transitions() as $from => $targets) {
            $this->assertContains($from, StageMachine::STAGES);
            foreach ($targets as $to) {
                $this->assertContains($to, StageMachine::STAGES);
            }
        }
    }

    public function testMigrationSplitter(): void
    {
        $sql = "-- comment; with semicolon\nCREATE TABLE a (id INT);\n\nCREATE TABLE b (\n  id INT\n);\n-- trailing\n";
        $this->assertSame(['CREATE TABLE a (id INT)', "CREATE TABLE b (\n  id INT\n)"], Migrator::splitStatements($sql));
    }

    public function testMigrationsAreOrderedAndIdempotent(): void
    {
        $dir = __DIR__ . '/../../database/migrations';
        $files = array_map('basename', (new Migrator(new \PDO('sqlite::memory:'), $dir))->files());
        $this->assertTrue($files !== [], 'At least one migration must exist');
        foreach ($files as $file) {
            $this->assertSame(1, preg_match('/^\d{3}_[a-z0-9_]+\.sql$/', $file), "Bad migration name {$file}");
            foreach (Migrator::splitStatements((string) file_get_contents("{$dir}/{$file}")) as $statement) {
                if (preg_match('/^CREATE\s+TABLE/i', $statement) === 1) {
                    $this->assertSame(1, preg_match('/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS/i', $statement), "Non-idempotent: {$statement}");
                }
                $this->assertSame(0, preg_match('/^CREATE\s+(UNIQUE\s+)?INDEX/i', $statement), 'Standalone CREATE INDEX is not re-runnable on MySQL; declare indexes inside CREATE TABLE');
            }
        }
    }

    public function testConfigReadsSecretFiles(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'hp');
        file_put_contents($file, "s3cret-value\n");
        putenv("HP_TEST_SECRET_FILE={$file}");
        putenv('HP_TEST_SECRET=ignored');
        try {
            $this->assertSame('s3cret-value', Config::get('HP_TEST_SECRET'));
        } finally {
            putenv('HP_TEST_SECRET_FILE');
            putenv('HP_TEST_SECRET');
            unlink($file);
        }
        $this->assertSame('fallback', Config::get('HP_TEST_UNSET', 'fallback'));
        Config::set('HP_INT', 'abc');
        $this->assertThrows(\RuntimeException::class, fn () => Config::int('HP_INT', 1));
    }

    public function testDefaultsToProduction(): void
    {
        Config::set('APP_ENV', null);
        $this->assertTrue(Config::isProduction(), 'Unset APP_ENV must be treated as production');
    }

    public function testRequestJsonParsing(): void
    {
        $this->assertSame(['a' => 1], (new Request('POST', '/', [], [], '{"a":1}'))->json());
        $this->assertSame([], (new Request('POST', '/', [], [], ''))->json());
        $e = $this->assertThrows(HttpException::class, fn () => (new Request('POST', '/', [], [], '{bad'))->json());
        $this->assertSame(400, $e->status);
        $this->assertThrows(HttpException::class, fn () => (new Request('POST', '/', [], [], '[1,2]'))->json(), 'object');
        $big = new Request('POST', '/', [], [], str_repeat(' ', Request::MAX_BODY_BYTES + 1));
        $this->assertSame(413, $this->assertThrows(HttpException::class, fn () => $big->json())->status);
        $this->assertSame(200, (new Request('GET', '/', ['limit' => '999']))->queryInt('limit', 50, 1, 200));
        $this->assertThrows(HttpException::class, fn () => (new Request('GET', '/', ['limit' => '-1']))->queryInt('limit', 50, 1, 200));
    }
}
