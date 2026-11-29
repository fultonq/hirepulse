<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\JsonResponse;
use App\Core\Request;
use App\Core\Response;
use App\Services\StageMachine;

/** Aggregate pipeline metrics. Contains counts only, never candidate PII. */
final class ReportController
{
    public function pipeline(Request $request): Response
    {
        $db = Database::connection();
        $positionId = $request->queryInt('position_id', 0, 0, PHP_INT_MAX);
        $departmentId = $request->queryInt('department_id', 0, 0, PHP_INT_MAX);

        $where = [];
        $params = [];
        if ($positionId > 0) {
            $where[] = 'c.position_id = :position_id';
            $params['position_id'] = $positionId;
        }
        if ($departmentId > 0) {
            $where[] = 'p.department_id = :department_id';
            $params['department_id'] = $departmentId;
        }
        $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $from = ' FROM candidates c JOIN positions p ON p.id = c.position_id';

        $stages = array_fill_keys(StageMachine::STAGES, 0);
        $stmt = $db->prepare('SELECT c.current_stage AS stage, COUNT(*) AS total' . $from . $whereSql . ' GROUP BY c.current_stage');
        $stmt->execute($params);
        foreach ($stmt->fetchAll() as $row) {
            $stages[$row['stage']] = (int) $row['total'];
        }

        $hireWhere = ($whereSql === '' ? ' WHERE ' : $whereSql . ' AND ') . "c.current_stage = 'hired'";
        $stmt = $db->prepare(
            'SELECT AVG(TIMESTAMPDIFF(HOUR, c.created_at, c.stage_entered_at)) / 24 AS days' . $from . $hireWhere
        );
        $stmt->execute($params);
        $timeToHire = $stmt->fetchColumn();

        $recentWhere = ($whereSql === '' ? ' WHERE ' : $whereSql . ' AND ') . 'c.created_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY';
        $stmt = $db->prepare('SELECT COUNT(*)' . $from . $recentWhere);
        $stmt->execute($params);
        $recent = (int) $stmt->fetchColumn();

        $positions = array_fill_keys(PositionController::STATUSES, 0);
        foreach ($db->query('SELECT status, COUNT(*) AS total FROM positions GROUP BY status') as $row) {
            $positions[$row['status']] = (int) $row['total'];
        }

        $departments = $db->query(
            "SELECT d.id, d.name, "
            . "COUNT(DISTINCT CASE WHEN p.status = 'open' THEN p.id END) AS open_positions, "
            . "COUNT(CASE WHEN c.current_stage NOT IN ('hired','rejected','withdrawn') THEN c.id END) AS active_candidates, "
            . "COUNT(CASE WHEN c.current_stage = 'hired' THEN c.id END) AS hires "
            . 'FROM departments d LEFT JOIN positions p ON p.department_id = d.id '
            . 'LEFT JOIN candidates c ON c.position_id = p.id GROUP BY d.id, d.name ORDER BY d.name'
        )->fetchAll();

        $active = array_sum(array_diff_key($stages, array_flip(['hired', 'rejected', 'withdrawn'])));
        $closed = $stages['hired'] + $stages['rejected'] + $stages['withdrawn'];

        return JsonResponse::make(['data' => [
            'stages' => $stages,
            'active_candidates' => $active,
            'applications_last_30_days' => $recent,
            'avg_days_to_hire' => $timeToHire === null || $timeToHire === false ? null : round((float) $timeToHire, 1),
            'hire_rate' => $closed === 0 ? null : round($stages['hired'] / $closed, 3),
            'positions' => $positions,
            'departments' => array_map(static fn (array $d): array => [
                'id' => (int) $d['id'],
                'name' => $d['name'],
                'open_positions' => (int) $d['open_positions'],
                'active_candidates' => (int) $d['active_candidates'],
                'hires' => (int) $d['hires'],
            ], $departments),
        ]]);
    }
}
