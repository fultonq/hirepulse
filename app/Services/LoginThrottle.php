<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;

/**
 * Database-backed brute-force protection shared by all application replicas:
 * limits failed sign-ins per account and per client IP within a sliding window.
 */
final class LoginThrottle
{
    public static function windowSeconds(): int
    {
        return max(60, Config::int('LOGIN_WINDOW_SECONDS', 900));
    }

    public static function check(string $username, string $ip): void
    {
        $window = self::windowSeconds();
        $db = Database::connection();

        $perUser = $db->prepare(
            "SELECT COUNT(*) FROM login_attempts WHERE username = :u AND succeeded = 0 "
            . "AND attempted_at > UTC_TIMESTAMP() - INTERVAL {$window} SECOND"
        );
        $perUser->execute(['u' => $username]);

        $perIp = $db->prepare(
            "SELECT COUNT(*) FROM login_attempts WHERE ip = :ip AND succeeded = 0 "
            . "AND attempted_at > UTC_TIMESTAMP() - INTERVAL {$window} SECOND"
        );
        $perIp->execute(['ip' => $ip]);

        if ((int) $perUser->fetchColumn() >= Config::int('LOGIN_MAX_FAILURES_PER_USER', 5)
            || (int) $perIp->fetchColumn() >= Config::int('LOGIN_MAX_FAILURES_PER_IP', 25)) {
            throw new HttpException(
                429,
                'Too many failed sign-in attempts. Please try again later.',
                'rate_limited',
                [],
                ['Retry-After' => (string) $window],
            );
        }
    }

    public static function recordFailure(string $username, string $ip): void
    {
        Database::connection()
            ->prepare('INSERT INTO login_attempts (username, ip, succeeded) VALUES (:u, :ip, 0)')
            ->execute(['u' => mb_substr($username, 0, 254), 'ip' => $ip]);

        if (random_int(1, 50) === 1) {
            Database::connection()->exec(
                'DELETE FROM login_attempts WHERE attempted_at < UTC_TIMESTAMP() - INTERVAL 1 DAY'
            );
        }
    }

    public static function recordSuccess(string $username, string $ip): void
    {
        $db = Database::connection();
        $db->prepare('DELETE FROM login_attempts WHERE username = :u AND succeeded = 0')->execute(['u' => $username]);
        $db->prepare('INSERT INTO login_attempts (username, ip, succeeded) VALUES (:u, :ip, 1)')
            ->execute(['u' => $username, 'ip' => $ip]);
    }
}
