<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Services\Validator;

final class DepartmentController extends CrudController
{
    protected function table(): string
    {
        return 'departments';
    }

    protected function entity(): string
    {
        return 'department';
    }

    protected function fields(): array
    {
        return ['name', 'description'];
    }

    protected function selectList(): string
    {
        return 'd.id, d.name, d.description, d.created_at, d.updated_at, '
            . "(SELECT COUNT(*) FROM positions p WHERE p.department_id = d.id AND p.status = 'open') AS open_positions";
    }

    protected function from(): string
    {
        return 'departments d';
    }

    protected function idColumn(): string
    {
        return 'd.id';
    }

    protected function orderBy(): string
    {
        return 'd.name ASC';
    }

    protected function filters(Request $request): array
    {
        $q = $request->queryString('q');
        return $q === null ? [[], []] : [['d.name LIKE :q'], ['q' => self::like($q)]];
    }

    protected function validate(array $input, ?array $existing, Request $request): array
    {
        $data = [];
        if (self::wants($input, 'name', $existing)) {
            $data['name'] = Validator::text($input['name'] ?? null, 'name', 120);
        }
        if (self::wants($input, 'description', $existing)) {
            $data['description'] = Validator::optionalText($input['description'] ?? null, 'description', 2000);
        }
        return $data;
    }

    protected function present(array $row): array
    {
        $row['open_positions'] = (int) $row['open_positions'];
        return $row;
    }
}
