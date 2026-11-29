<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Environment-backed configuration.
 *
 * Every key may alternatively be supplied as KEY_FILE pointing at a file
 * (Docker/Kubernetes secrets), which takes precedence over KEY.
 */
final class Config
{
    /** @var array<string, string|null> */
    private static array $overrides = [];

    public static function get(string $key, ?string $default = null): ?string
    {
        if (array_key_exists($key, self::$overrides)) {
            return self::$overrides[$key] ?? $default;
        }

        $file = self::env($key . '_FILE');
        if ($file !== null && $file !== '') {
            $contents = is_readable($file) ? file_get_contents($file) : false;
            if ($contents === false) {
                throw new RuntimeException("Unable to read secret file configured by {$key}_FILE");
            }
            return rtrim($contents, "\r\n");
        }

        $value = self::env($key);
        return ($value === null || $value === '') ? $default : $value;
    }

    public static function require(string $key): string
    {
        $value = self::get($key);
        if ($value === null) {
            throw new RuntimeException("Missing required configuration value: {$key}");
        }
        return $value;
    }

    public static function int(string $key, int $default): int
    {
        $value = self::get($key);
        if ($value === null) {
            return $default;
        }
        if (preg_match('/^-?\d{1,18}$/', $value) !== 1) {
            throw new RuntimeException("Configuration value {$key} must be an integer");
        }
        return (int) $value;
    }

    public static function bool(string $key, bool $default): bool
    {
        $value = self::get($key);
        if ($value === null) {
            return $default;
        }
        return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }

    /** Secure by default: anything unset is treated as production. */
    public static function appEnv(): string
    {
        return strtolower(self::get('APP_ENV', 'production') ?? 'production');
    }

    public static function isProduction(): bool
    {
        return self::appEnv() === 'production';
    }

    /** Test helper: override a key for the current process. */
    public static function set(string $key, ?string $value): void
    {
        self::$overrides[$key] = $value;
    }

    public static function reset(): void
    {
        self::$overrides = [];
    }

    private static function env(string $key): ?string
    {
        $value = getenv($key);
        if ($value === false) {
            $value = $_ENV[$key] ?? null;
        }
        return is_string($value) ? $value : null;
    }
}
