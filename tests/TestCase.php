<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Config;
use Throwable;

abstract class TestCase
{
    public function setUp(): void
    {
    }

    public function tearDown(): void
    {
        Config::reset();
    }

    protected function skip(string $reason): never
    {
        throw new SkippedTest($reason);
    }

    protected function fail(string $message): never
    {
        throw new AssertionFailed($message);
    }

    protected function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            $this->fail(trim($message . ' Expected ' . self::export($expected) . ', got ' . self::export($actual)));
        }
    }

    protected function assertTrue(mixed $value, string $message = 'Expected true'): void
    {
        $this->assertSame(true, $value, $message);
    }

    protected function assertFalse(mixed $value, string $message = 'Expected false'): void
    {
        $this->assertSame(false, $value, $message);
    }

    protected function assertNull(mixed $value, string $message = ''): void
    {
        $this->assertSame(null, $value, $message);
    }

    /** @param array<mixed> $haystack */
    protected function assertContains(mixed $needle, array $haystack, string $message = ''): void
    {
        if (!in_array($needle, $haystack, true)) {
            $this->fail(trim($message . ' ' . self::export($needle) . ' not found in ' . self::export($haystack)));
        }
    }

    protected function assertStringContains(string $needle, string $haystack): void
    {
        if (!str_contains($haystack, $needle)) {
            $this->fail('Failed asserting that ' . self::export($haystack) . ' contains ' . self::export($needle));
        }
    }

    /** @param array<mixed>|\Countable $value */
    protected function assertCount(int $expected, array|\Countable $value, string $message = ''): void
    {
        $this->assertSame($expected, count($value), $message ?: 'Unexpected count.');
    }

    /**
     * @template T of Throwable
     * @param class-string<T> $class
     * @return T
     */
    protected function assertThrows(string $class, callable $fn, ?string $messageContains = null): Throwable
    {
        try {
            $fn();
        } catch (Throwable $e) {
            if (!$e instanceof $class) {
                $this->fail("Expected {$class}, got " . $e::class . ': ' . $e->getMessage());
            }
            if ($messageContains !== null) {
                $this->assertStringContains($messageContains, $e->getMessage());
            }
            return $e;
        }
        $this->fail("Expected {$class} to be thrown");
    }

    private static function export(mixed $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return $json === false ? var_export($value, true) : (strlen($json) > 400 ? substr($json, 0, 400) . '…' : $json);
    }
}
