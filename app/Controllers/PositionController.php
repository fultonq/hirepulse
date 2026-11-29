<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Request;
use App\Core\ValidationException;
use App\Services\Validator;

final class PositionController extends CrudController
{
    public const STATUSES = ['draft', 'open', 'on_hold', 'closed'];

    protected function table(): string
    {
        return 'positions';
    }

    protected function entity(): string
    {
        return 'position';
    }

    protected function fields(): array
    {
        return ['department_id', 'title', 'status', 'headcount', 'location', 'description', 'hiring_manager_id'];
    }

    protected function from(): string
    {
        return 'positions p JOIN departments d ON d.id = p.department_id '
            . 'LEFT JOIN users u ON u.id = p.hiring_manager_id';
    }

    protected function idColumn(): string
    {
        return 'p.id';
    }

    protected function selectList(): string
    {
        return 'p.id, p.department_id, d.name AS department_name, p.title, p.status, p.headcount, p.location, '
            . 'p.description, p.hiring_manager_id, u.display_name AS hiring_manager_name, p.created_at, p.updated_at, '
            . '(SELECT COUNT(*) FROM candidates c WHERE c.position_id = p.id) AS candidate_count, '
            . "(SELECT COUNT(*) FROM candidates c WHERE c.position_id = p.id AND c.current_stage = 'hired') AS hired_count";
    }

    protected function filters(Request $request): array
    {
        $where = [];
        $params = [];
        $departmentId = $request->queryInt('department_id', 0, 0, PHP_INT_MAX);
        if ($departmentId > 0) {
            $where[] = 'p.department_id = :department_id';
            $params['department_id'] = $departmentId;
        }
        $status = $request->queryString('status', 20);
        if ($status !== null) {
            $where[] = 'p.status = :status';
            $params['status'] = Validator::enum($status, 'status', self::STATUSES);
        }
        $q = $request->queryString('q');
        if ($q !== null) {
            $where[] = 'p.title LIKE :q';
            $params['q'] = self::like($q);
        }
        return [$where, $params];
    }

    protected function validate(array $input, ?array $existing, Request $request): array
    {
        $data = [];
        if (self::wants($input, 'department_id', $existing)) {
            $data['department_id'] = Validator::int($input['department_id'] ?? null, 'department_id', 1, PHP_INT_MAX);
        }
        if (self::wants($input, 'title', $existing)) {
            $data['title'] = Validator::text($input['title'] ?? null, 'title', 160);
        }
        if (self::wants($input, 'status', $existing)) {
            $data['status'] = Validator::enum($input['status'] ?? ($existing === null ? 'draft' : null), 'status', self::STATUSES);
        }
        if (self::wants($input, 'headcount', $existing)) {
            $data['headcount'] = Validator::int($input['headcount'] ?? ($existing === null ? 1 : null), 'headcount', 1, 500);
        }
        if (self::wants($input, 'location', $existing)) {
            $data['location'] = Validator::optionalText($input['location'] ?? null, 'location', 120);
        }
        if (self::wants($input, 'description', $existing)) {
            $data['description'] = Validator::optionalText($input['description'] ?? null, 'description', 10000);
        }
        if (self::wants($input, 'hiring_manager_id', $existing)) {
            $managerId = Validator::int($input['hiring_manager_id'] ?? null, 'hiring_manager_id', 1, PHP_INT_MAX, false);
            if ($managerId !== null) {
                $stmt = Database::connection()->prepare(
                    "SELECT 1 FROM users WHERE id = :id AND is_active = 1 AND role IN ('admin','recruiter','hiring_manager')"
                );
                $stmt->execute(['id' => $managerId]);
                if ($stmt->fetchColumn() === false) {
                    throw new ValidationException('hiring_manager_id', 'hiring_manager_id must reference an active hiring manager, recruiter or admin');
                }
            }
            $data['hiring_manager_id'] = $managerId;
        }
        return $data;
    }

    protected function present(array $row): array
    {
        $row['candidate_count'] = (int) $row['candidate_count'];
        $row['hired_count'] = (int) $row['hired_count'];
        return $row;
    }
}
