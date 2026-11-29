<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\ValidationException;

/**
 * Input validation. Every method either returns a normalised value or throws a
 * ValidationException (HTTP 422) naming the offending field; callers never need
 * to check return codes, and validation never terminates the process.
 */
final class Validator
{
    public const PASSWORD_MIN = 14;
    public const PASSWORD_MAX = 128;

    /**
     * Password policy: 14-128 characters (Unicode-aware), at least one upper-case
     * letter, one lower-case letter and one digit, no long single-character runs,
     * and must not contain the account's username or email local part.
     *
     * @param list<string|null> $personalValues Values the password must not contain.
     */
    public static function password(mixed $password, array $personalValues = [], string $field = 'password'): string
    {
        if (!is_string($password) || !mb_check_encoding($password, 'UTF-8')) {
            throw new ValidationException($field, 'Password must be a valid string');
        }
        $length = mb_strlen($password, 'UTF-8');
        if ($length < self::PASSWORD_MIN || $length > self::PASSWORD_MAX) {
            throw new ValidationException(
                $field,
                'Password must be ' . self::PASSWORD_MIN . ' to ' . self::PASSWORD_MAX . ' characters',
            );
        }
        if (preg_match('/\p{Lu}/u', $password) !== 1
            || preg_match('/\p{Ll}/u', $password) !== 1
            || preg_match('/\p{Nd}/u', $password) !== 1) {
            throw new ValidationException($field, 'Password must include upper-case, lower-case, and a number');
        }
        if (preg_match('/(.)\1{4,}/u', $password) === 1) {
            throw new ValidationException($field, 'Password must not contain a character repeated five or more times in a row');
        }
        foreach ($personalValues as $value) {
            if (!is_string($value)) {
                continue;
            }
            $value = str_contains($value, '@') ? strstr($value, '@', true) : $value;
            if ($value !== false && mb_strlen($value) >= 3 && mb_stripos($password, $value) !== false) {
                throw new ValidationException($field, 'Password must not contain your username or email address');
            }
        }
        return $password;
    }

    /** Required (or optional) single-line or multi-line text, trimmed, length-limited, no control characters. */
    public static function text(mixed $value, string $field, int $max = 255, bool $required = true): string
    {
        if ($value !== null && !is_string($value) && !is_int($value) && !is_float($value)) {
            throw new ValidationException($field, "{$field} must be a string");
        }
        $v = trim((string) ($value ?? ''));
        if (!mb_check_encoding($v, 'UTF-8')) {
            throw new ValidationException($field, "{$field} contains invalid characters");
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $v) === 1) {
            throw new ValidationException($field, "{$field} contains invalid control characters");
        }
        if ($required && $v === '') {
            throw new ValidationException($field, "{$field} is required");
        }
        if (mb_strlen($v) > $max) {
            throw new ValidationException($field, "{$field} must be at most {$max} characters");
        }
        return $v;
    }

    /** Optional text: returns null for missing/blank values. */
    public static function optionalText(mixed $value, string $field, int $max = 255): ?string
    {
        $v = self::text($value, $field, $max, false);
        return $v === '' ? null : $v;
    }

    public static function email(mixed $value, string $field = 'email', bool $required = true): ?string
    {
        $v = self::text($value, $field, 254, $required);
        if ($v === '') {
            return null;
        }
        if (filter_var($v, FILTER_VALIDATE_EMAIL) === false) {
            throw new ValidationException($field, "{$field} must be a valid email address");
        }
        return mb_strtolower($v);
    }

    public static function int(mixed $value, string $field, int $min, int $max, bool $required = true): ?int
    {
        if ($value === null || $value === '') {
            if ($required) {
                throw new ValidationException($field, "{$field} is required");
            }
            return null;
        }
        if (is_int($value)) {
            $int = $value;
        } elseif (is_string($value) && preg_match('/^-?\d{1,18}$/', $value) === 1) {
            $int = (int) $value;
        } else {
            throw new ValidationException($field, "{$field} must be an integer");
        }
        if ($int < $min || $int > $max) {
            throw new ValidationException($field, "{$field} must be between {$min} and {$max}");
        }
        return $int;
    }

    /** @param list<string> $allowed */
    public static function enum(mixed $value, string $field, array $allowed, bool $required = true): ?string
    {
        if ($value === null || $value === '') {
            if ($required) {
                throw new ValidationException($field, "{$field} is required");
            }
            return null;
        }
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            throw new ValidationException($field, "{$field} must be one of: " . implode(', ', $allowed));
        }
        return $value;
    }

    public static function bool(mixed $value, string $field): bool
    {
        if (!is_bool($value)) {
            throw new ValidationException($field, "{$field} must be true or false");
        }
        return $value;
    }

    public static function username(mixed $value): string
    {
        $v = mb_strtolower(self::text($value, 'username', 64));
        if (preg_match('/^[a-z0-9][a-z0-9._-]{2,63}$/', $v) !== 1) {
            throw new ValidationException(
                'username',
                'username must be 3-64 characters using lower-case letters, digits, dot, underscore or hyphen',
            );
        }
        return $v;
    }

    public static function phone(mixed $value, string $field = 'phone'): ?string
    {
        $v = self::optionalText($value, $field, 32);
        if ($v !== null && preg_match('/^\+?[0-9 ().\-]{5,32}$/', $v) !== 1) {
            throw new ValidationException($field, "{$field} must be a valid phone number");
        }
        return $v;
    }

    /**
     * Reject keys the endpoint does not accept, so client mistakes surface instead of being ignored.
     *
     * @param array<string, mixed> $input
     * @param list<string>         $allowed
     */
    public static function onlyKeys(array $input, array $allowed): void
    {
        $unknown = array_diff(array_keys($input), $allowed);
        if ($unknown !== []) {
            $field = (string) reset($unknown);
            throw new ValidationException($field, "Unknown field: {$field}");
        }
    }
}
