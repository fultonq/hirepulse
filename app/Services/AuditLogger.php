<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Request;

/**
 * Append-only audit trail of security-relevant and data-changing actions.
 *
 * Call inside the same transaction as the mutation so the audit row and the
 * change commit (or roll back) together. Metadata must never contain candidate
 * PII: record identifiers, field names and state transitions only.
 */
final class AuditLogger
{
    /** @param array<string, mixed> $metadata */
    public static function record(
        string $action,
        string $entityType,
        ?int $entityId = null,
        array $metadata = [],
        ?Request $request = null,
        ?int $actorId = null,
    ): void {
        $actorId ??= $request?->userId();
        $stmt = Database::connection()->prepare(
            'INSERT INTO audit_log (actor_id, action, entity_type, entity_id, metadata, ip, request_id) '
            . 'VALUES (:actor, :action, :entity_type, :entity_id, :metadata, :ip, :request_id)'
        );
        $stmt->execute([
            'actor' => $actorId,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'metadata' => $metadata === [] ? null : json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'ip' => $request?->ip,
            'request_id' => $request?->attributes['request_id'] ?? null,
        ]);
    }
}
