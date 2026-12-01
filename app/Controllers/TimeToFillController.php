<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\ReportQueries;
use App\Core\JsonResponse;
use App\Core\Request;
use App\Core\Response;
use App\Services\KaplanMeier;
use App\Services\ReportPeriod;

/**
 * GET /api/reports/time-to-fill?period=...&department_id=N&long_days=90&type_days=30&stall_days=14
 *
 * Slow fills and where the time goes:
 *   - positions that took (or have been open for) long_days or more
 *   - departments and position types (job titles) by time to fill, against the thresholds
 *   - the time-to-hire of the period's hires decomposed into the stage waits, each attributed to the
 *     owner of the next action (HR, HR manager, HRMIS), plus the posting lag before the first application
 *   - candidates stalled in a stage right now
 *   - Kaplan–Meier time-to-fill for positions opened in the period, counting still-open positions
 *     (and ones closed unfilled) as censored instead of leaving them out
 *
 * Attribution model: time a candidate spends *in* a stage is time spent waiting for the owner of the
 * step that moves them on. The mapping lives in STAGES and can be adapted to an organisation's process.
 * Aggregates only: no candidate PII.
 */
final class TimeToFillController
{
    use ReportQueries;

    public const OWNERS = [
        'hrmis' => 'HRMIS (posting & workflow)',
        'hr' => 'HR (recruiters)',
        'hr_manager' => 'HR manager / hiring manager',
    ];

    public const STAGES = [
        'posting' => ['owner' => 'hrmis', 'label' => 'Posting', 'description' => 'Position opened until the first application arrives (requisition published and distributed)'],
        'applied' => ['owner' => 'hr', 'label' => 'Application review', 'description' => 'Applied until moved to screening'],
        'screening' => ['owner' => 'hr_manager', 'label' => 'Shortlist & scheduling', 'description' => 'Screening until moved to interview'],
        'interview' => ['owner' => 'hr_manager', 'label' => 'Decision & offer approval', 'description' => 'Interview until an offer is made'],
        'offer' => ['owner' => 'hr', 'label' => 'Offer to hire', 'description' => 'Offer until the hire is recorded'],
    ];

    public function timeToFill(Request $request): Response
    {
        $period = ReportPeriod::resolve($request->queryString('period', 20));
        $departmentId = $this->scopeDepartment($request);
        $longDays = $request->queryInt('long_days', 90, 1, 1000);
        $typeDays = $request->queryInt('type_days', 30, 1, 1000);
        $stallDays = $request->queryInt('stall_days', 14, 1, 365);
        $from = ReportPeriod::sql($period->from);
        $to = ReportPeriod::sql($period->to);

        $filled = $this->filledInPeriod($from, $to);
        $open = $this->openPositions();
        $stageRows = $this->hireStageDurations($from, $to);
        $posting = $this->postingLag($from, $to);

        // ---- stage decomposition (per candidate, loops summed), overall and per department / position
        $perCandidate = [];
        foreach ($stageRows as $r) {
            $key = $r['candidate_id'] . '|' . $r['stage'];
            $perCandidate[$key] ??= ['stage' => $r['stage'], 'department_id' => (int) $r['department_id'],
                'position_id' => (int) $r['position_id'], 'days' => 0.0];
            $perCandidate[$key]['days'] += (float) $r['hours'] / 24;
        }
        $byStage = ['posting' => array_map(static fn (array $p): float => (float) $p['days'], $posting)];
        $byDeptStage = [];
        $byPositionStage = [];
        foreach ($posting as $p) {
            $byDeptStage[(int) $p['department_id']]['posting'][] = (float) $p['days'];
            $byPositionStage[(int) $p['id']]['posting'][] = (float) $p['days'];
        }
        foreach ($perCandidate as $c) {
            $byStage[$c['stage']][] = $c['days'];
            $byDeptStage[$c['department_id']][$c['stage']][] = $c['days'];
            $byPositionStage[$c['position_id']][$c['stage']][] = $c['days'];
        }

        $stages = [];
        foreach (self::STAGES as $key => $meta) {
            $stats = self::stats($byStage[$key] ?? []);
            $stages[] = ['stage' => $key, 'owner' => $meta['owner'], 'owner_label' => self::OWNERS[$meta['owner']],
                'label' => $meta['label'], 'description' => $meta['description']] + $stats;
        }
        $totalAvg = array_sum(array_map(static fn (array $s): float => (float) ($s['avg'] ?? 0), $stages));
        foreach ($stages as &$s) {
            $s['share'] = $totalAvg > 0 && $s['avg'] !== null ? round($s['avg'] / $totalAvg, 3) : null;
        }
        unset($s);
        $bottleneck = self::slowest(array_column($stages, 'avg', 'stage'));

        // ---- stalled candidates right now
        $stalled = [];
        foreach ($this->rows(
            'SELECT c.current_stage AS stage, COUNT(*) AS n, '
            . 'AVG(TIMESTAMPDIFF(HOUR, c.stage_entered_at, UTC_TIMESTAMP())) / 24 AS avg_days, '
            . 'MAX(TIMESTAMPDIFF(HOUR, c.stage_entered_at, UTC_TIMESTAMP())) / 24 AS oldest_days '
            . 'FROM candidates c JOIN positions p ON p.id = c.position_id '
            . 'WHERE c.current_stage NOT IN ' . self::TERMINAL
            . " AND c.stage_entered_at < UTC_TIMESTAMP() - INTERVAL {$stallDays} DAY{$this->dept} "
            . 'GROUP BY c.current_stage',
        ) as $r) {
            $stalled[$r['stage']] = $r;
        }
        $activeTotal = $this->scalar(
            'SELECT COUNT(*) FROM candidates c JOIN positions p ON p.id = c.position_id '
            . 'WHERE c.current_stage NOT IN ' . self::TERMINAL . $this->dept,
        );
        $stalledOut = [];
        foreach (['applied', 'screening', 'interview', 'offer'] as $stage) {
            $r = $stalled[$stage] ?? null;
            $stalledOut[] = [
                'stage' => $stage,
                'owner' => self::STAGES[$stage]['owner'],
                'owner_label' => self::OWNERS[self::STAGES[$stage]['owner']],
                'label' => self::STAGES[$stage]['label'],
                'count' => (int) ($r['n'] ?? 0),
                'avg_days' => self::round($r['avg_days'] ?? null),
                'oldest_days' => self::round($r['oldest_days'] ?? null),
            ];
        }

        // ---- owners: sum of their stages' average waits, plus stalled candidates waiting on them
        $owners = [];
        foreach (self::OWNERS as $key => $label) {
            $owners[$key] = ['owner' => $key, 'label' => $label, 'avg_days' => 0.0, 'stalled' => 0, 'stages' => []];
        }
        foreach ($stages as $s) {
            $owners[$s['owner']]['avg_days'] += (float) ($s['avg'] ?? 0);
            $owners[$s['owner']]['stages'][] = $s['label'];
        }
        foreach ($stalledOut as $s) {
            $owners[$s['owner']]['stalled'] += $s['count'];
        }
        foreach ($owners as &$o) {
            $o['avg_days'] = round($o['avg_days'], 1);
            $o['share'] = $totalAvg > 0 ? round($o['avg_days'] / $totalAvg, 3) : null;
        }
        unset($o);

        // ---- slow positions (filled in >= long_days, or open that long)
        $slow = [];
        foreach ($filled as $f) {
            if ($f['days'] >= $longDays) {
                $slowest = self::slowest(array_map([self::class, 'avg'], $byPositionStage[$f['id']] ?? []));
                $slow[] = ['state' => 'filled', 'days' => $f['days']] + self::positionFields($f) + self::stageFields($slowest);
            }
        }
        foreach ($open as $o) {
            if ($o['days_open'] >= $longDays) {
                $slow[] = ['state' => 'open', 'days' => $o['days_open'], 'status' => $o['status'],
                    'in_process' => $o['in_process'], 'hired' => $o['hired']] + self::positionFields($o)
                    + self::stageFields(null);
            }
        }
        usort($slow, static fn (array $a, array $b): int => $b['days'] <=> $a['days']);

        // ---- departments
        $departments = [];
        foreach ($this->rows('SELECT d.id, d.name FROM departments d' . ($departmentId > 0 ? ' WHERE d.id = :dept' : '') . ' ORDER BY d.name') as $d) {
            $id = (int) $d['id'];
            $days = array_column(array_filter($filled, static fn (array $f): bool => $f['department_id'] === $id), 'days');
            $openLong = count(array_filter($open, static fn (array $o): bool => $o['department_id'] === $id && $o['days_open'] >= $longDays));
            $stageAvgs = [];
            foreach (array_keys(self::STAGES) as $stage) {
                $stageAvgs[$stage] = self::avg($byDeptStage[$id][$stage] ?? []);
            }
            $stats = self::stats($days);
            $slowest = self::slowest($stageAvgs);
            $departments[] = ['id' => $id, 'name' => $d['name']] + $stats + [
                'over_long' => count(array_filter($days, static fn (float $v): bool => $v >= $longDays)),
                'open_over_long' => $openLong,
                'avg_over_long' => $stats['avg'] !== null && $stats['avg'] >= $longDays,
                'stage_avg_days' => $stageAvgs,
            ] + self::stageFields($slowest);
        }
        usort($departments, static fn (array $a, array $b): int => ($b['avg'] ?? -1) <=> ($a['avg'] ?? -1));

        // ---- position types (job titles)
        $types = [];
        foreach ($filled as $f) {
            $types[$f['title']]['days'][] = $f['days'];
            $types[$f['title']]['departments'][$f['department']] = true;
        }
        $positionTypes = [];
        foreach ($types as $title => $t) {
            $stats = self::stats($t['days']);
            $positionTypes[] = ['title' => $title, 'departments' => array_keys($t['departments'])] + $stats + [
                'over_type_days' => count(array_filter($t['days'], static fn (float $v): bool => $v > $typeDays)),
                'avg_over_type_days' => $stats['avg'] !== null && $stats['avg'] > $typeDays,
            ];
        }
        usort($positionTypes, static fn (array $a, array $b): int => $b['avg'] <=> $a['avg']);

        $allDays = array_column($filled, 'days');
        return JsonResponse::make(['data' => [
            'period' => $period->toArray(),
            'department_id' => $departmentId ?: null,
            'thresholds' => ['long_days' => $longDays, 'type_days' => $typeDays, 'stall_days' => $stallDays],
            'summary' => [
                'positions_filled' => count($filled),
                'avg_days_to_fill' => self::avg($allDays),
                'median_days_to_fill' => self::stats($allDays)['median'],
                'filled_over_long' => count(array_filter($allDays, static fn (float $v): bool => $v >= $longDays)),
                'open_over_long' => count(array_filter($open, static fn (array $o): bool => $o['days_open'] >= $longDays)),
                'departments_avg_over_long' => count(array_filter($departments, static fn (array $d): bool => $d['avg_over_long'])),
                'types_avg_over_type_days' => count(array_filter($positionTypes, static fn (array $t): bool => $t['avg_over_type_days'])),
                'types_with_fills' => count($positionTypes),
                'hires_analysed' => count(array_unique(array_column($stageRows, 'candidate_id'))),
                'avg_days_to_hire' => round(array_sum(array_map(static fn (array $s): float => $s['stage'] === 'posting' ? 0.0 : (float) ($s['avg'] ?? 0), $stages)), 1),
                'bottleneck' => self::stageFields($bottleneck),
                'active_candidates' => $activeTotal,
                'stalled_candidates' => array_sum(array_column($stalledOut, 'count')),
            ],
            'stages' => $stages,
            'owners' => array_values($owners),
            'stalled' => $stalledOut,
            'departments' => $departments,
            'position_types' => $positionTypes,
            'slow_positions' => array_slice($slow, 0, 100),
            'slow_positions_total' => count($slow),
            'survival' => $this->survival($from, $to, $open),
        ]]);
    }

    /** Reference points reported for "share filled within N days". */
    private const SURVIVAL_DAYS = [30, 60, 90, 120];
    /** Department curves need enough positions to mean anything; otherwise the overall curve is used. */
    private const MIN_DEPARTMENT_POSITIONS = 10;
    /** A forecast at age t needs at least this many positions observed still open at t (and a later fill). */
    private const MIN_AT_RISK_FOR_FORECAST = 5;

    /**
     * Kaplan–Meier analysis of positions opened in the period (cohort), followed until today:
     *   event    = filled (the hire that reached headcount), at fill date - opening date
     *   censored = still open / on hold (at today), or closed without filling (at its last update).
     * Treating cancellations as censored assumes they would otherwise have filled like the rest;
     * strictly they are a competing outcome, so they are counted and reported separately.
     *
     * @param list<array<string, mixed>> $open Currently open positions (for per-position forecasts)
     * @return array<string, mixed>
     */
    private function survival(string $from, string $to, array $open): array
    {
        ['observations' => $observations, 'by_department' => $byDept, 'counts' => $counts, 'filled_days' => $filledDays]
            = $this->survivalObservations($from, $to);
        $km = KaplanMeier::estimate($observations);
        $steps = $km['steps'];
        $quantile = static fn (array $st, float $level, string $key = 'survival'): ?float
            => ($v = KaplanMeier::timeTo($st, $level, $key)) === null ? null : round($v, 1);

        $at = [];
        foreach (self::SURVIVAL_DAYS as $day) {
            $s = KaplanMeier::survivalAt($steps, $day);
            $low = KaplanMeier::survivalAt($steps, $day, 'ci_low');
            $high = KaplanMeier::survivalAt($steps, $day, 'ci_high');
            $at[] = [
                'day' => $day,
                'still_open' => round($s, 3),
                'filled' => round(1 - $s, 3),
                // Bands on "filled" are the mirror image of the bands on "still open".
                'filled_ci_low' => $high === null ? null : round(1 - $high, 3),
                'filled_ci_high' => $low === null ? null : round(1 - $low, 3),
                'at_risk' => self::atRisk($steps, $day, $km['n']),
            ];
        }

        $departments = [];
        foreach ($byDept as $id => $dept) {
            $dk = KaplanMeier::estimate($dept['obs']);
            $departments[] = [
                'id' => $id,
                'name' => $dept['name'],
                'positions' => $dk['n'],
                'filled' => $dk['events'],
                'censored' => $dk['censored'],
                'median_days' => $quantile($dk['steps'], 0.5),
                'filled_by_60' => round(1 - KaplanMeier::survivalAt($dk['steps'], 60), 3),
                'filled_by_90' => round(1 - KaplanMeier::survivalAt($dk['steps'], 90), 3),
                'reliable' => $dk['n'] >= self::MIN_DEPARTMENT_POSITIONS,
            ];
        }
        usort($departments, static fn (array $a, array $b): int => ($b['median_days'] ?? INF) <=> ($a['median_days'] ?? INF));

        // Forecasts for currently open positions use all positions on record (not just this period's
        // cohort): the department's curve when it rests on enough positions, otherwise the overall one.
        $history = $this->survivalObservations(null, null);
        $historyAll = KaplanMeier::estimate($history['observations']);
        $historyDept = array_map(static fn (array $d): array => KaplanMeier::estimate($d['obs']), $history['by_department']);
        $forecasts = [];
        foreach ($open as $o) {
            $curve = $historyDept[$o['department_id']] ?? null;
            $basis = $curve !== null && $curve['n'] >= self::MIN_DEPARTMENT_POSITIONS ? 'department' : 'all';
            $use = $basis === 'department' ? $curve : $historyAll;
            $t = (float) $o['days_open'];
            // No forecast past the observed data: too few positions were ever still open this long,
            // or none filled after this age (a flat tail would otherwise read as "0% chance").
            $laterFill = array_filter($use['steps'], static fn (array $st): bool => $st['t'] > $t && $st['events'] > 0) !== [];
            $estimable = $laterFill && self::atRisk($use['steps'], $t, $use['n']) >= self::MIN_AT_RISK_FOR_FORECAST;
            $p30 = $estimable ? KaplanMeier::conditionalProbability($use['steps'], $t, 30) : null;
            $remaining = $estimable ? KaplanMeier::medianRemaining($use['steps'], $t) : null;
            $forecasts[] = [
                'id' => $o['id'], 'title' => $o['title'], 'department' => $o['department'], 'status' => $o['status'],
                'days_open' => $o['days_open'], 'in_process' => $o['in_process'],
                'fill_within_30_days' => $p30 === null ? null : round($p30, 3),
                'median_days_remaining' => $remaining === null ? null : round($remaining, 1),
                'basis' => $estimable ? $basis : 'insufficient_data',
            ];
        }
        usort($forecasts, static fn (array $a, array $b): int => $b['days_open'] <=> $a['days_open']);

        return [
            'cohort' => 'Positions opened in the period, followed until today',
            'positions' => $km['n'],
            'filled' => $counts['filled'],
            'censored_open' => $counts['open'],
            'censored_closed_unfilled' => $counts['closed_unfilled'],
            'median_days' => $quantile($steps, 0.5),
            // The median's 95% CI: where the lower and upper bands cross 50%.
            'median_ci_low' => $quantile($steps, 0.5, 'ci_low'),
            'median_ci_high' => $quantile($steps, 0.5, 'ci_high'),
            'days_to_75_filled' => $quantile($steps, 0.25),
            'days_to_90_filled' => $quantile($steps, 0.10),
            'filled_only_avg_days' => $filledDays === [] ? null : round(array_sum($filledDays) / count($filledDays), 1),
            'filled_only_median_days' => $filledDays === [] ? null : self::stats($filledDays)['median'],
            'at' => $at,
            'curve' => array_map(static fn (array $s): array => [
                't' => round($s['t'], 2),
                'at_risk' => $s['at_risk'],
                'events' => $s['events'],
                'censored' => $s['censored'],
                'still_open' => round($s['survival'], 4),
                'ci_low' => $s['ci_low'] === null ? null : round($s['ci_low'], 4),
                'ci_high' => $s['ci_high'] === null ? null : round($s['ci_high'], 4),
            ], $steps),
            'departments' => $departments,
            'open_position_forecasts' => $forecasts,
        ];
    }

    /**
     * Survival observations [days, filled?] for non-draft positions opened in [from, to) (all when null).
     *
     * @return array{observations: list<array{0: float, 1: bool}>, by_department: array<int, array{name: string, obs: list<array{0: float, 1: bool}>}>, counts: array<string, int>, filled_days: list<float>}
     */
    private function survivalObservations(?string $from, ?string $to): array
    {
        $range = $from === null ? '' : ' AND p.created_at >= :from AND p.created_at < :to';
        $rows = $this->rows(
            'SELECT p.id, p.department_id, d.name AS department, p.status, p.created_at, p.updated_at, f.filled_at '
            . 'FROM positions p JOIN departments d ON d.id = p.department_id '
            // The outer query applies the department filter; a placeholder may appear only once.
            . 'LEFT JOIN (' . $this->filledPositionsSql(false) . ') f ON f.position_id = p.id '
            . "WHERE p.status <> 'draft'{$range}{$this->dept}",
            $from === null ? [] : ['from' => $from, 'to' => $to],
        );

        $now = time();
        $observations = [];
        $byDept = [];
        $counts = ['filled' => 0, 'open' => 0, 'closed_unfilled' => 0];
        $filledDays = [];
        foreach ($rows as $r) {
            $opened = strtotime((string) $r['created_at'] . ' UTC');
            if ($r['filled_at'] !== null && strtotime((string) $r['filled_at'] . ' UTC') <= $now) {
                $days = (strtotime((string) $r['filled_at'] . ' UTC') - $opened) / 86400;
                $observation = [max(0.0, $days), true];
                $counts['filled']++;
                $filledDays[] = $days;
            } elseif (in_array($r['status'], ['open', 'on_hold'], true)) {
                $observation = [max(0.0, ($now - $opened) / 86400), false];
                $counts['open']++;
            } else {
                $closed = min($now, strtotime((string) $r['updated_at'] . ' UTC'));
                $observation = [max(0.0, ($closed - $opened) / 86400), false];
                $counts['closed_unfilled']++;
            }
            $observations[] = $observation;
            $byDept[(int) $r['department_id']]['name'] = $r['department'];
            $byDept[(int) $r['department_id']]['obs'][] = $observation;
        }
        return ['observations' => $observations, 'by_department' => $byDept, 'counts' => $counts, 'filled_days' => $filledDays];
    }

    /** @param list<array<string, mixed>> $steps Number still at risk just after day $t. */
    private static function atRisk(array $steps, float $t, int $n): int
    {
        $remaining = $n;
        foreach ($steps as $step) {
            if ($step['t'] > $t) {
                break;
            }
            $remaining = $step['at_risk'] - $step['events'] - $step['censored'];
        }
        return $remaining;
    }

    /** @return list<array<string, mixed>> Positions whose headcount was reached in the period. */
    private function filledInPeriod(string $from, string $to): array
    {
        $rows = $this->rows(
            'SELECT p.id, p.title, p.department_id, d.name AS department, p.headcount, f.opened_at, f.filled_at, '
            . 'TIMESTAMPDIFF(HOUR, f.opened_at, f.filled_at) / 24 AS days '
            . 'FROM (' . $this->filledPositionsSql(false) . ') f JOIN positions p ON p.id = f.position_id '
            . 'JOIN departments d ON d.id = p.department_id '
            . "WHERE f.filled_at >= :from AND f.filled_at < :to{$this->dept}",
            ['from' => $from, 'to' => $to],
        );
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'title' => $r['title'], 'department_id' => (int) $r['department_id'],
            'department' => $r['department'], 'headcount' => (int) $r['headcount'],
            'opened_at' => $r['opened_at'], 'filled_at' => $r['filled_at'], 'days' => round((float) $r['days'], 1),
        ], $rows);
    }

    /** @return list<array<string, mixed>> Positions currently open or on hold. */
    private function openPositions(): array
    {
        $rows = $this->rows(
            'SELECT p.id, p.title, p.department_id, d.name AS department, p.status, p.headcount, p.created_at AS opened_at, '
            . 'TIMESTAMPDIFF(HOUR, p.created_at, UTC_TIMESTAMP()) / 24 AS days_open, '
            . '(SELECT COUNT(*) FROM candidates c WHERE c.position_id = p.id AND c.current_stage NOT IN ' . self::TERMINAL . ') AS in_process, '
            . "(SELECT COUNT(*) FROM candidates c WHERE c.position_id = p.id AND c.current_stage = 'hired') AS hired "
            . "FROM positions p JOIN departments d ON d.id = p.department_id WHERE p.status IN ('open','on_hold'){$this->dept}",
        );
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'title' => $r['title'], 'department_id' => (int) $r['department_id'],
            'department' => $r['department'], 'status' => $r['status'], 'headcount' => (int) $r['headcount'],
            'opened_at' => $r['opened_at'], 'filled_at' => null, 'days_open' => round((float) $r['days_open'], 1),
            'in_process' => (int) $r['in_process'], 'hired' => (int) $r['hired'],
        ], $rows);
    }

    /**
     * Time spent in each stage by candidates hired in the period (one row per stay in a stage).
     *
     * @return list<array<string, mixed>>
     */
    private function hireStageDurations(string $from, string $to): array
    {
        return $this->rows(
            'SELECT x.candidate_id, x.position_id, x.department_id, x.stage, x.hours FROM ('
            . 'SELECT e.candidate_id, c.position_id, p.department_id, e.to_stage AS stage, '
            . 'TIMESTAMPDIFF(HOUR, e.entered_at, LEAD(e.entered_at) OVER (PARTITION BY e.candidate_id ORDER BY e.entered_at, e.id)) AS hours '
            . 'FROM stage_events e JOIN candidates c ON c.id = e.candidate_id JOIN positions p ON p.id = c.position_id '
            . 'WHERE e.candidate_id IN (SELECT h.candidate_id FROM stage_events h '
            . "WHERE h.to_stage = 'hired' AND h.entered_at >= :from AND h.entered_at < :to){$this->dept}"
            . ") x WHERE x.hours IS NOT NULL AND x.stage IN ('applied','screening','interview','offer')",
            ['from' => $from, 'to' => $to],
        );
    }

    /** @return list<array{id: int, department_id: int, days: float}> Days from opening to first application. */
    private function postingLag(string $from, string $to): array
    {
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'department_id' => (int) $r['department_id'], 'days' => max(0.0, (float) $r['days']),
        ], $this->rows(
            'SELECT p.id, p.department_id, TIMESTAMPDIFF(HOUR, p.created_at, MIN(c.created_at)) / 24 AS days '
            . 'FROM positions p JOIN candidates c ON c.position_id = p.id '
            . "WHERE p.created_at >= :from AND p.created_at < :to{$this->dept} "
            . 'GROUP BY p.id, p.department_id, p.created_at',
            ['from' => $from, 'to' => $to],
        ));
    }

    /** @param array<string, mixed> $p @return array<string, mixed> */
    private static function positionFields(array $p): array
    {
        return ['id' => $p['id'], 'title' => $p['title'], 'department' => $p['department'],
            'headcount' => $p['headcount'], 'opened_at' => $p['opened_at'], 'filled_at' => $p['filled_at']];
    }

    /** @param array{0: string, 1: float}|null $slowest @return array<string, mixed> */
    private static function stageFields(?array $slowest): array
    {
        if ($slowest === null) {
            return ['slowest_stage' => null, 'slowest_stage_label' => null, 'slowest_owner' => null, 'slowest_owner_label' => null, 'slowest_days' => null];
        }
        [$stage, $days] = $slowest;
        $owner = self::STAGES[$stage]['owner'];
        return ['slowest_stage' => $stage, 'slowest_stage_label' => self::STAGES[$stage]['label'],
            'slowest_owner' => $owner, 'slowest_owner_label' => self::OWNERS[$owner], 'slowest_days' => round($days, 1)];
    }

    /** @param array<string, float|null> $avgs @return array{0: string, 1: float}|null */
    private static function slowest(array $avgs): ?array
    {
        $avgs = array_filter($avgs, static fn (mixed $v): bool => $v !== null);
        if ($avgs === []) {
            return null;
        }
        arsort($avgs);
        return [(string) array_key_first($avgs), (float) reset($avgs)];
    }

    /** @param list<float> $values */
    private static function avg(array $values): ?float
    {
        return $values === [] ? null : round(array_sum($values) / count($values), 1);
    }

    /**
     * @param list<float> $values
     * @return array{count: int, avg: float|null, median: float|null, p90: float|null, max: float|null}
     */
    private static function stats(array $values): array
    {
        if ($values === []) {
            return ['count' => 0, 'avg' => null, 'median' => null, 'p90' => null, 'max' => null];
        }
        sort($values);
        $n = count($values);
        $pct = static function (float $q) use ($values, $n): float {
            $pos = ($n - 1) * $q;
            $lo = (int) floor($pos);
            $hi = (int) ceil($pos);
            return $values[$lo] + ($values[$hi] - $values[$lo]) * ($pos - $lo);
        };
        return [
            'count' => $n,
            'avg' => round(array_sum($values) / $n, 1),
            'median' => round($pct(0.5), 1),
            'p90' => round($pct(0.9), 1),
            'max' => round((float) end($values), 1),
        ];
    }
}
