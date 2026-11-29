<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;

/** Argon2id password hashing with transparent rehash on login when parameters change. */
final class PasswordHasher
{
    private static ?string $dummyHash = null;

    public static function hash(string $password): string
    {
        return password_hash($password, self::algorithm(), self::options());
    }

    public static function verify(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, self::algorithm(), self::options());
    }

    /** A real hash to verify against when the user does not exist, equalising login timing. */
    public static function dummyHash(): string
    {
        return self::$dummyHash ??= self::hash(bin2hex(random_bytes(16)));
    }

    private static function algorithm(): string
    {
        if (Config::appEnv() === 'testing') {
            return PASSWORD_BCRYPT;
        }
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    /** @return array<string, int> */
    private static function options(): array
    {
        if (Config::appEnv() === 'testing') {
            return ['cost' => 4]; // fast hashes keep the test suite quick; never used outside APP_ENV=testing
        }
        if (self::algorithm() === PASSWORD_BCRYPT) {
            return ['cost' => 12];
        }
        return ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1];
    }
}
