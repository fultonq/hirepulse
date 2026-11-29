<?php

declare(strict_types=1);

namespace App\Core;

/** Minimal session abstraction so security logic is testable without PHP's global session state. */
abstract class Session
{
    abstract public function get(string $key, mixed $default = null): mixed;

    abstract public function set(string $key, mixed $value): void;

    abstract public function remove(string $key): void;

    /** Issue a new session identifier, invalidating the old one (session fixation defence). */
    abstract public function regenerate(): void;

    /** Clear all data and invalidate the session identifier and cookie. */
    abstract public function destroy(): void;
}
