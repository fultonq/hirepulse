<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\JsonResponse;
use App\Core\Request;
use App\Core\Response;
use App\Services\ReportPeriod;
use DateTimeImmutable;
use DateTimeZone;

/**
 * GET /api/reports/analytics?period=ytd|last12|all|year:YYYY&department_id=N
 *
 * Hiring KPIs for a period (with the comparison period), monthly and yearly trends,
 * the stage funnel, and breakdowns by department, position and source.
 * Aggregates only: no candidate PII leaves this endpoint.
 *
 * Definitions:
 *   application      a candidate record, dated by created_at
 *   hire             a stage event into "hired", dated by that event
 *   time to hire     application -> hire, in days
 *   offer acceptance hires / (hires + offers that ended in rejected or withdrawn)
 *   position filled  the date of the hire that reached the position's headcount
 *   time to fill     position opened (created_at) -> filled, in days
 */
final class AnalyticsController
{
    private const TERMINAL = "('hired','rejected','withdrawn')";

    private string $dept = '';
    /** @var array<string, int> */
    private array $deptParam = [];

    public function analytics(Request $request): Response
    {
        $period = ReportPeriod::resolve($request->queryString('period', 20));
        $departmentId = $request->queryInt('department_id', 0, 0, PHP_INT_MAX);
        if ($departmentId > 0) {
            $this->dept = ' AND p.department_id = :dept';
            $this->deptParam = ['dept' => $departmentId];
        }

        $from = ReportPeriod::sql($period->from);
        $to = ReportPeriod::sql($period->to);
        $current = $this->kpis($from, $to);
        $previous = $period->previousFrom === null
            ? null
            : $this->kpis(ReportPeriod::sql($period->previousFrom), ReportPeriod::sql($period->previousTo));

        $kpis = [];
        foreach ($current as $name => $value) {
            $kpis[$name] = ['value' => $value, 'previous' => $previous[$name] ?? null];
        }
        $kpis['open_positions'] = ['value' => $this->scalar(
            "SELECT COUNT(*) FROM positions p WHERE p.status = 'open'{$this->dept}",
        ), 'previous' => null];
        $kpis['active_candidates'] = ['value' => $this->scalar(
            'SELECT COUNT(*) FROM candidates c JOIN positions p ON p.id = c.position_id '
            . 'WHERE c.current_stage NOT IN ' . self::TERMINAL . $this->dept,
        ), 'previous' => null];

        $monthly = $this->monthly();

        return JsonResponse::make(['data' => [
            'period' => $period->toArray(),
            'department_id' => $departmentId ?: null,
            'kpis' => $kpis,
            'monthly' => $monthly,
            'yearly' => $this->yearly($monthly),
            'funnel' => $this->funnel($from, $to),
            'departments' => $this->departments($from, $to),
            'positions' => $this->positions($from, $to),
            'sources' => $this->sources($from, $to),
        ]]);
    }

    /** @return array<string, int|float|null> */
    private function kpis(string $from, string $to): array
    {
        $range = ['from' => $from, 'to' => $to];
        $applications = $this->scalar(
            'SELECT COUNT(*) FROM candidates c JOIN positions p ON p.id = c.position_id '
            . "WHERE c.created_at >= :from AND c.created_at < :to{$this->dept}",
            $range,
        );
        $hires = $this->row(
            'SELECT COUNT(*) AS n, AVG(TIMESTAMPDIFF(HOUR, c.created_at, e.entered_at)) / 24 AS days '
            . 'FROM stage_events e JOIN candidates c ON c.id = e.candidate_id JOIN positions p ON p.id = c.position_id '
            . "WHERE e.to_stage = 'hired' AND e.entered_at >= :from AND e.entered_at < :to{$this->dept}",
            $range,
        );
        $declines = $this->scalar(
            'SELECT COUNT(*) FROM stage_events e JOIN candidates c ON c.id = e.candidate_id '
            . 'JOIN positions p ON p.id = c.position_id '
            . "WHERE e.from_stage = 'offer' AND e.to_stage IN ('rejected','withdrawn') "
            . "AND e.entered_at >= :from AND e.entered_at < :to{$this->dept}",
            $range,
        );
        $filled = $this->row(
            'SELECT COUNT(*) AS n, AVG(TIMESTAMPDIFF(HOUR, opened_at, filled_at)) / 24 AS days FROM ('
            . $this->filledPositionsSql() . ') f WHERE f.filled_at >= :from AND f.filled_at < :to',
            $range,
        );

        $hireCount = (int) $hires['n'];
        return [
            'applications' => $applications,
            'hires' => $hireCount,
            'avg_days_to_hire' => self::round($hires['days']),
            'offer_acceptance_rate' => self::ratio($hireCount, $hireCount + $declines),
            'hires_per_100_applications' => $applications === 0 ? null : round($hireCount / $applications * 100, 1),
            'positions_filled' => (int) $filled['n'],
            'avg_days_to_fill' => self::round($filled['days']),
        ];
    }

    /**
     * Every month from the first application to now (zero-filled).
     *
     * @return list<array{month: string, applications: int, hires: int, avg_days_to_hire: float|null}>
     */
    private function monthly(): array
    {
        $apps = $this->keyed(
            "SELECT DATE_FORMAT(c.created_at, '%Y-%m') AS k, COUNT(*) AS n "
            . "FROM candidates c JOIN positions p ON p.id = c.position_id WHERE 1 = 1{$this->dept} "
            . "GROUP BY DATE_FORMAT(c.created_at, '%Y-%m')",
        );
        $hires = [];
        foreach ($this->rows(
            "SELECT DATE_FORMAT(e.entered_at, '%Y-%m') AS k, COUNT(*) AS n, "
            . 'AVG(TIMESTAMPDIFF(HOUR, c.created_at, e.entered_at)) / 24 AS days '
            . 'FROM stage_events e JOIN candidates c ON c.id = e.candidate_id JOIN positions p ON p.id = c.position_id '
            . "WHERE e.to_stage = 'hired'{$this->dept} GROUP BY DATE_FORMAT(e.entered_at, '%Y-%m')",
        ) as $row) {
            $hires[$row['k']] = $row;
        }

        $keys = array_merge(array_keys($apps), array_keys($hires));
        if ($keys === []) {
            return [];
        }
        $utc = new DateTimeZone('UTC');
        $cursor = new DateTimeImmutable(min($keys) . '-01', $utc);
        $end = new DateTimeImmutable((new DateTimeImmutable('now', $utc))->format('Y-m') . '-01', $utc);
        $lastData = new DateTimeImmutable(max($keys) . '-01', $utc);
        if ($lastData > $end) {
            $end = $lastData;
        }

        $series = [];
        for (; $cursor <= $end; $cursor = $cursor->modify('+1 month')) {
            $k = $cursor->format('Y-m');
            $series[] = [
                'month' => $k,
                'applications' => (int) ($apps[$k] ?? 0),
                'hires' => (int) ($hires[$k]['n'] ?? 0),
                'avg_days_to_hire' => isset($hires[$k]) ? self::round($hires[$k]['days']) : null,
            ];
        }
        return $series;
    }

    /**
     * @param list<array{month: string, applications: int, hires: int, avg_days_to_hire: float|null}> $monthly
     * @return list<array<string, int|float|null>>
     */
    private function yearly(array $monthly): array
    {
        $years = [];
        foreach ($monthly as $m) {
            $y = (int) substr($m['month'], 0, 4);
            $years[$y] ??= ['applications' => 0, 'hires' => 0, 'months' => 0];
            $years[$y]['applications'] += $m['applications'];
            $years[$y]['hires'] += $m['hires'];
            $years[$y]['months']++;
        }
        $daysToHire = $this->keyed(
            'SELECT YEAR(e.entered_at) AS k, AVG(TIMESTAMPDIFF(HOUR, c.created_at, e.entered_at)) / 24 AS n '
            . 'FROM stage_events e JOIN candidates c ON c.id = e.candidate_id JOIN positions p ON p.id = c.position_id '
            . "WHERE e.to_stage = 'hired'{$this->dept} GROUP BY YEAR(e.entered_at)",
        );
        $declines = $this->keyed(
            'SELECT YEAR(e.entered_at) AS k, COUNT(*) AS n FROM stage_events e '
            . 'JOIN candidates c ON c.id = e.candidate_id JOIN positions p ON p.id = c.position_id '
            . "WHERE e.from_stage = 'offer' AND e.to_stage IN ('rejected','withdrawn'){$this->dept} "
            . 'GROUP BY YEAR(e.entered_at)',
        );
        $opened = $this->keyed(
            "SELECT YEAR(p.created_at) AS k, COUNT(*) AS n FROM positions p WHERE 1 = 1{$this->dept} GROUP BY YEAR(p.created_at)",
        );
        $filled = [];
        foreach ($this->rows(
            'SELECT YEAR(filled_at) AS k, COUNT(*) AS n, AVG(TIMESTAMPDIFF(HOUR, opened_at, filled_at)) / 24 AS days FROM ('
            . $this->filledPositionsSql() . ') f GROUP BY YEAR(filled_at)',
        ) as $row) {
            $filled[(int) $row['k']] = $row;
        }

        $out = [];
        foreach ($years as $y => $t) {
            $out[] = [
                'year' => $y,
                'complete' => $y < (int) gmdate('Y'),
                'applications' => $t['applications'],
                'hires' => $t['hires'],
                'avg_days_to_hire' => self::round($daysToHire[$y] ?? null),
                'offer_acceptance_rate' => self::ratio($t['hires'], $t['hires'] + (int) ($declines[$y] ?? 0)),
                'hires_per_100_applications' => $t['applications'] === 0 ? null : round($t['hires'] / $t['applications'] * 100, 1),
                'positions_opened' => (int) ($opened[$y] ?? 0),
                'positions_filled' => (int) ($filled[$y]['n'] ?? 0),
                'avg_days_to_fill' => self::round($filled[$y]['days'] ?? null),
            ];
        }
        return $out;
    }

    /**
     * Of the candidates who applied in the period, how many ever reached each stage.
     *
     * @return list<array{stage: string, reached: int, rate_from_previous: float|null, rate_from_applied: float|null}>
     */
    private function funnel(string $from, string $to): array
    {
        $range = ['from' => $from, 'to' => $to];
        $applied = $this->scalar(
            'SELECT COUNT(*) FROM candidates c JOIN positions p ON p.id = c.position_id '
            . "WHERE c.created_at >= :from AND c.created_at < :to{$this->dept}",
            $range,
        );
        $reached = $this->keyed(
            'SELECT e.to_stage AS k, COUNT(DISTINCT e.candidate_id) AS n FROM stage_events e '
            . 'JOIN candidates c ON c.id = e.candidate_id JOIN positions p ON p.id = c.position_id '
            . "WHERE c.created_at >= :from AND c.created_at < :to{$this->dept} "
            . "AND e.to_stage IN ('screening','interview','offer','hired') GROUP BY e.to_stage",
            $range,
        );
        $out = [];
        $prev = null;
        foreach (['applied', 'screening', 'interview', 'offer', 'hired'] as $stage) {
            $n = $stage === 'applied' ? $applied : (int) ($reached[$stage] ?? 0);
            $out[] = [
                'stage' => $stage,
                'reached' => $n,
                'rate_from_previous' => $prev === null ? null : self::ratio($n, $prev),
                'rate_from_applied' => self::ratio($n, $applied),
            ];
            $prev = $n;
        }
        return $out;
    }

    /** @return list<array<string, int|float|string|null>> */
    private function departments(string $from, string $to): array
    {
        $range = ['from' => $from, 'to' => $to];
        $apps = $this->keyed(
            'SELECT p.department_id AS k, COUNT(*) AS n FROM candidates c JOIN positions p ON p.id = c.position_id '
            . "WHERE c.created_at >= :from AND c.created_at < :to{$this->dept} GROUP BY p.department_id",
            $range,
        );
        $hires = [];
        foreach ($this->rows(
            'SELECT p.department_id AS k, COUNT(*) AS n, AVG(TIMESTAMPDIFF(HOUR, c.created_at, e.entered_at)) / 24 AS days '
            . 'FROM stage_events e JOIN candidates c ON c.id = e.candidate_id JOIN positions p ON p.id = c.position_id '
            . "WHERE e.to_stage = 'hired' AND e.entered_at >= :from AND e.entered_at < :to{$this->dept} "
            . 'GROUP BY p.department_id',
            $range,
        ) as $row) {
            $hires[(int) $row['k']] = $row;
        }
        $declines = $this->keyed(
            'SELECT p.department_id AS k, COUNT(*) AS n FROM stage_events e '
            . 'JOIN candidates c ON c.id = e.candidate_id JOIN positions p ON p.id = c.position_id '
            . "WHERE e.from_stage = 'offer' AND e.to_stage IN ('rejected','withdrawn') "
            . "AND e.entered_at >= :from AND e.entered_at < :to{$this->dept} GROUP BY p.department_id",
            $range,
        );
        $open = $this->keyed(
            "SELECT p.department_id AS k, COUNT(*) AS n FROM positions p WHERE p.status = 'open'{$this->dept} GROUP BY p.department_id",
        );
        $active = $this->keyed(
            'SELECT p.department_id AS k, COUNT(*) AS n FROM candidates c JOIN positions p ON p.id = c.position_id '
            . 'WHERE c.current_stage NOT IN ' . self::TERMINAL . "{$this->dept} GROUP BY p.department_id",
        );
        $deptWhere = $this->deptParam === [] ? '' : ' WHERE d.id = :dept';
        $out = [];
        foreach ($this->rows("SELECT d.id, d.name FROM departments d{$deptWhere} ORDER BY d.name") as $d) {
            $id = (int) $d['id'];
            $a = (int) ($apps[$id] ?? 0);
            $h = (int) ($hires[$id]['n'] ?? 0);
            $out[] = [
                'id' => $id,
                'name' => $d['name'],
                'applications' => $a,
                'hires' => $h,
                'hires_per_100_applications' => $a === 0 ? null : round($h / $a * 100, 1),
                'avg_days_to_hire' => self::round($hires[$id]['days'] ?? null),
                'offer_acceptance_rate' => self::ratio($h, $h + (int) ($declines[$id] ?? 0)),
                'open_positions' => (int) ($open[$id] ?? 0),
                'active_candidates' => (int) ($active[$id] ?? 0),
            ];
        }
        return $out;
    }

    /**
     * Positions that were open at any point during the period: open ones first (newest),
     * then those filled or closed (most recently filled first).
     *
     * @return array{total: int, items: list<array<string, int|float|string|null>>}
     */
    private function positions(string $from, string $to): array
    {
        $sql = 'SELECT p.id, p.title, d.name AS department, p.status, p.headcount, p.created_at AS opened_at, '
            . 'f.filled_at, '
            . "(SELECT COUNT(*) FROM candidates c WHERE c.position_id = p.id) AS applicants, "
            . "(SELECT COUNT(*) FROM candidates c WHERE c.position_id = p.id AND c.current_stage = 'hired') AS hired, "
            . "(SELECT COUNT(*) FROM candidates c WHERE c.position_id = p.id AND c.current_stage NOT IN " . self::TERMINAL . ') AS in_pipeline, '
            . "(SELECT COUNT(*) FROM candidates c WHERE c.position_id = p.id AND c.created_at >= :from1 AND c.created_at < :to1) AS applicants_in_period "
            . 'FROM positions p JOIN departments d ON d.id = p.department_id '
            // The outer query applies the department filter; a placeholder may appear only once.
            . 'LEFT JOIN (' . $this->filledPositionsSql(false) . ') f ON f.position_id = p.id '
            . "WHERE p.created_at < :to2 AND (f.filled_at IS NULL OR f.filled_at >= :from2) AND p.status <> 'draft'{$this->dept} "
            . "ORDER BY (p.status = 'open') DESC, COALESCE(f.filled_at, p.created_at) DESC";
        $rows = $this->rows($sql, ['from1' => $from, 'to1' => $to, 'from2' => $from, 'to2' => $to]);

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $items = [];
        foreach (array_slice($rows, 0, 60) as $r) {
            $opened = new DateTimeImmutable((string) $r['opened_at'], new DateTimeZone('UTC'));
            $filledAt = $r['filled_at'] === null ? null : new DateTimeImmutable((string) $r['filled_at'], new DateTimeZone('UTC'));
            $items[] = [
                'id' => (int) $r['id'],
                'title' => $r['title'],
                'department' => $r['department'],
                'status' => $r['status'],
                'headcount' => (int) $r['headcount'],
                'hired' => (int) $r['hired'],
                'applicants' => (int) $r['applicants'],
                'applicants_in_period' => (int) $r['applicants_in_period'],
                'in_pipeline' => (int) $r['in_pipeline'],
                'opened_at' => $r['opened_at'],
                'filled_at' => $r['filled_at'],
                'days_to_fill' => $filledAt === null ? null : round(($filledAt->getTimestamp() - $opened->getTimestamp()) / 86400, 1),
                'days_open' => $filledAt === null && $r['status'] === 'open'
                    ? (int) floor(($now->getTimestamp() - $opened->getTimestamp()) / 86400) : null,
            ];
        }
        return ['total' => count($rows), 'items' => $items];
    }

    /** @return list<array{source: string, applications: int, hires: int, hires_per_100_applications: float|null}> */
    private function sources(string $from, string $to): array
    {
        $range = ['from' => $from, 'to' => $to];
        $apps = $this->keyed(
            "SELECT COALESCE(c.source, 'Unknown') AS k, COUNT(*) AS n FROM candidates c JOIN positions p ON p.id = c.position_id "
            . "WHERE c.created_at >= :from AND c.created_at < :to{$this->dept} GROUP BY COALESCE(c.source, 'Unknown')",
            $range,
        );
        $hires = $this->keyed(
            "SELECT COALESCE(c.source, 'Unknown') AS k, COUNT(*) AS n FROM stage_events e "
            . 'JOIN candidates c ON c.id = e.candidate_id JOIN positions p ON p.id = c.position_id '
            . "WHERE e.to_stage = 'hired' AND e.entered_at >= :from AND e.entered_at < :to{$this->dept} "
            . "GROUP BY COALESCE(c.source, 'Unknown')",
            $range,
        );
        $out = [];
        foreach (array_unique([...array_keys($apps), ...array_keys($hires)]) as $source) {
            $a = (int) ($apps[$source] ?? 0);
            $h = (int) ($hires[$source] ?? 0);
            $out[] = [
                'source' => (string) $source,
                'applications' => $a,
                'hires' => $h,
                'hires_per_100_applications' => $a === 0 ? null : round($h / $a * 100, 1),
            ];
        }
        usort($out, static fn (array $x, array $y): int => [$y['hires'], $y['applications']] <=> [$x['hires'], $x['applications']]);
        return $out;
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
