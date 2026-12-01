<?php

declare(strict_types=1);

namespace App\Controllers\Concerns;

use App\Core\Database;
use App\Core\Request;

/**
 * Shared plumbing for reporting controllers: the department filter, the filled-positions
 * derivation, and small query helpers that bind only the placeholders a statement uses.
 */
trait ReportQueries
{
    private const TERMINAL = "('hired','rejected','withdrawn')";

    /** SQL fragment " AND p.department_id = :dept" when a department filter is active. */
    private string $dept = '';
    /** @var array<string, int> */
    private array $deptParam = [];

    private function scopeDepartment(Request $request): int
    {
        $departmentId = $request->queryInt('department_id', 0, 0, PHP_INT_MAX);
        if ($departmentId > 0) {
            $this->dept = ' AND p.department_id = :dept';
            $this->deptParam = ['dept' => $departmentId];
        }
        return $departmentId;
    }

    /** Positions that reached their headcount, with the date of the hire that filled them. */
    private function filledPositionsSql(bool $departmentFilter = true): string
    {
        $dept = $departmentFilter ? $this->dept : '';
        return 'SELECT x.position_id, x.opened_at, x.filled_at FROM ('
            . 'SELECT p.id AS position_id, p.created_at AS opened_at, p.headcount, e.entered_at AS filled_at, '
            . 'ROW_NUMBER() OVER (PARTITION BY p.id ORDER BY e.entered_at, e.id) AS rn '
            . 'FROM positions p JOIN candidates c ON c.position_id = p.id '
            . "JOIN stage_events e ON e.candidate_id = c.id AND e.to_stage = 'hired' "
            . "WHERE 1 = 1{$dept}"
            . ') x WHERE x.rn = x.headcount';
    }

    // ------------------------------------------------------------------ query helpers

    /** @param array<string, mixed> $params @return list<array<string, mixed>> */
    private function rows(string $sql, array $params = []): array
    {
        $params += $this->deptParam;
        // Native prepared statements reject unused parameters: bind only the placeholders present.
        $bound = array_filter(
            $params,
            static fn (string $k): bool => preg_match('/:' . preg_quote($k, '/') . '\b/', $sql) === 1,
            ARRAY_FILTER_USE_KEY,
        );
        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($bound);
        return $stmt->fetchAll();
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    private function row(string $sql, array $params = []): array
    {
        return $this->rows($sql, $params)[0] ?? [];
    }

    /** @param array<string, mixed> $params */
    private function scalar(string $sql, array $params = []): int
    {
        $row = $this->row($sql, $params);
        return (int) (reset($row) ?: 0);
    }

    /** @param array<string, mixed> $params @return array<int|string, mixed> k => n */
    private function keyed(string $sql, array $params = []): array
    {
        $out = [];
        foreach ($this->rows($sql, $params) as $row) {
            $out[$row['k']] = $row['n'];
        }
        return $out;
    }

    private static function round(mixed $value): ?float
    {
        return $value === null || $value === false ? null : round((float) $value, 1);
    }

    private static function ratio(int $numerator, int $denominator): ?float
    {
        return $denominator === 0 ? null : round($numerator / $denominator, 3);
    }
}
