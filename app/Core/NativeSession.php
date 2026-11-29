<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;
use SessionHandlerInterface;

/**
 * PHP native session with hardened cookie settings, started lazily:
 * no session (and no database row) is created until something is written,
 * and reads without a session cookie never start one.
 */
final class NativeSession extends Session
{
    private bool $started = false;

    public function __construct(
        private readonly SessionHandlerInterface $handler,
        private readonly bool $secureCookie,
        private readonly int $idleLifetime,
    ) {
    }

    public function name(): string
    {
        // The __Host- prefix pins the cookie to this exact host, path=/ and HTTPS.
        return $this->secureCookie ? '__Host-hirepulse' : 'hirepulse';
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if (!$this->started && !isset($_COOKIE[$this->name()])) {
            return $default;
        }
        $this->start();
        return $_SESSION[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->start();
        $_SESSION[$key] = $value;
    }

    public function remove(string $key): void
    {
        if (!$this->started && !isset($_COOKIE[$this->name()])) {
            return;
        }
        $this->start();
        unset($_SESSION[$key]);
    }

    public function regenerate(): void
    {
        $this->start();
        if (!session_regenerate_id(true)) {
            throw new RuntimeException('Unable to regenerate session identifier');
        }
    }

    public function destroy(): void
    {
        if (!$this->started && !isset($_COOKIE[$this->name()])) {
            return;
        }
        $this->start();
        $_SESSION = [];
        session_destroy();
        $this->started = false;
        setcookie($this->name(), '', $this->cookieOptions() + ['expires' => 1]);
        unset($_COOKIE[$this->name()]);
    }

    private function start(): void
    {
        if ($this->started) {
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $this->started = true;
            return;
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_cookies', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cache_limiter', '');
        ini_set('session.lazy_write', '1');
        ini_set('session.gc_maxlifetime', (string) $this->idleLifetime);
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');

        session_name($this->name());
        session_set_cookie_params($this->cookieOptions() + ['lifetime' => 0]);
        session_set_save_handler($this->handler, true);

        if (!session_start()) {
            throw new RuntimeException('Unable to start session');
        }
        $this->started = true;
    }

    /** @return array{path: string, domain: string, secure: bool, httponly: bool, samesite: string} */
    private function cookieOptions(): array
    {
        return [
            'path' => '/',
            'domain' => '',
            'secure' => $this->secureCookie,
            'httponly' => true,
            'samesite' => 'Strict',
        ];
    }
}
