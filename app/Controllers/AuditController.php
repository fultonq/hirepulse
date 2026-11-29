<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\JsonResponse;
use App\Core\Request;
use App\Core\Response;

/** Read-only access to the audit trail (administrators). */
final class AuditController
{
    public function index(Request $request): Response
    {
        $limit = $request->queryInt('limit', 100, 1, 500);
        $offset = $request->queryInt('offset', 0, 0, 10_000_000);
        $where = [];
        $params = [];

        foreach (['entity_type' => 64, 'action' => 64] as $key => $max) {
            $value = $request->queryString($key, $max);
            if ($value !== null) {
                $where[] = "a.{$key} = :{$key}";
                $params[$key] = $value;
            }
        }
        foreach (['entity_id', 'actor_id'] as $key) {
            $value = $request->queryInt($key, 0, 0, PHP_INT_MAX);
            if ($value > 0) {
                $where[] = "a.{$key} = :{$key}";
                $params[$key] = $value;
            }
        }
        $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);

        $db = Database::connection();
        $count = $db->prepare("SELECT COUNT(*) FROM audit_log a{$whereSql}");
        $count->execute($params);
        $stmt = $db->prepare(
            'SELECT a.id, a.actor_id, u.username AS actor_username, a.action, a.entity_type, a.entity_id, '
            . 'a.metadata, a.ip, a.request_id, a.created_at '
            . "FROM audit_log a LEFT JOIN users u ON u.id = a.actor_id{$whereSql} "
            . "ORDER BY a.id DESC LIMIT {$limit} OFFSET {$offset}"
        );
        $stmt->execute($params);

        $rows = array_map(static function (array $row): array {
            $row['metadata'] = $row['metadata'] === null ? null : json_decode((string) $row['metadata'], true);
            return $row;
        }, $stmt->fetchAll());

        return JsonResponse::make([
            'data' => $rows,
            'meta' => ['total' => (int) $count->fetchColumn(), 'limit' => $limit, 'offset' => $offset],
        ]);
    }
}
