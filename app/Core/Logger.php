<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Structured JSON-lines logger writing to stderr (collected by the container runtime).
 * Callers must never pass candidate PII in the context.
 */
final class Logger
{
    /** @var resource|null */
    private static $stream = null;
    private static bool $enabled = true;

    public static function setEnabled(bool $enabled): void
    {
        self::$enabled = $enabled;
    }

    /** @param array<string, mixed> $context */
    public static function info(string $message, array $context = []): void
    {
        self::log('info', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function warning(string $message, array $context = []): void
    {
        self::log('warning', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function error(string $message, array $context = []): void
    {
        self::log('error', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function log(string $level, string $message, array $context = []): void
    {
        if (!self::$enabled) {
            return;
        }
        $line = json_encode(
            ['ts' => gmdate('Y-m-d\TH:i:s\Z'), 'level' => $level, 'msg' => $message] + $context,
            JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR,
        );
        self::$stream ??= fopen('php://stderr', 'ab') ?: null;
        if (self::$stream !== null && $line !== false) {
            fwrite(self::$stream, $line . "\n");
        }
    }
}
