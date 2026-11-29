<?php

declare(strict_types=1);

namespace App\Core;

use SessionHandlerInterface;
use SessionUpdateTimestampHandlerInterface;

/**
 * MySQL-backed session storage so the application containers stay stateless and
 * read-only, and sessions survive restarts and work across replicas.
 *
 * Session identifiers are stored only as SHA-256 hashes: a database leak does not
 * reveal usable session cookies.
 */
final class DbSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    public function __construct(private readonly int $lifetime)
    {
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        $stmt = Database::connection()->prepare(
            'SELECT data FROM sessions WHERE id_hash = :id AND expires_at > :now'
        );
        $stmt->execute(['id' => self::hash($id), 'now' => time()]);
        $data = $stmt->fetchColumn();
        return is_string($data) ? $data : '';
    }

    public function write(string $id, string $data): bool
    {
        $stmt = Database::connection()->prepare(
            'INSERT INTO sessions (id_hash, data, expires_at) VALUES (:id, :data, :expires) AS new '
            . 'ON DUPLICATE KEY UPDATE data = new.data, expires_at = new.expires_at'
        );
        return $stmt->execute(['id' => self::hash($id), 'data' => $data, 'expires' => time() + $this->lifetime]);
    }

    public function destroy(string $id): bool
    {
        $stmt = Database::connection()->prepare('DELETE FROM sessions WHERE id_hash = :id');
        return $stmt->execute(['id' => self::hash($id)]);
    }

    public function gc(int $max_lifetime): int|false
    {
        $stmt = Database::connection()->prepare('DELETE FROM sessions WHERE expires_at <= :now');
        $stmt->execute(['now' => time()]);
        return $stmt->rowCount();
    }

    /** With session.use_strict_mode, unknown identifiers supplied by a client are rejected. */
    public function validateId(string $id): bool
    {
        $stmt = Database::connection()->prepare(
            'SELECT 1 FROM sessions WHERE id_hash = :id AND expires_at > :now'
        );
        $stmt->execute(['id' => self::hash($id), 'now' => time()]);
        return $stmt->fetchColumn() !== false;
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        $stmt = Database::connection()->prepare('UPDATE sessions SET expires_at = :expires WHERE id_hash = :id');
        return $stmt->execute(['id' => self::hash($id), 'expires' => time() + $this->lifetime]);
    }

    private static function hash(string $id): string
    {
        return hash('sha256', $id);
    }
}
