<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database;
use App\Core\Migrator;
use App\Services\StageMachine;
use Tests\IntegrationTestCase;

final class AnalyticsTest extends IntegrationTestCase
{
    // Note: JSON encodes whole floats without a fraction (15.0 -> 15), so whole-number values decode as int.

    /**
     * Insert a candidate with an explicit dated path. $path is a list of [stage, 'Y-m-d'].
     */
    private function candidate(int $positionId, string $source, array $path): void
    {
        static $n = 0;
        $n++;
        $db = Database::connection();
        [$lastStage, $lastDate] = end($path);
        $db->prepare(
            'INSERT INTO candidates (position_id, first_name, last_name, email, source, current_stage, stage_entered_at, created_at) '
            . 'VALUES (:p, :f, :l, :e, :s, :st, :se, :c)'
        )->execute([
            'p' => $positionId, 'f' => 'Test', 'l' => "Person{$n}", 'e' => "person{$n}@example.test", 's' => $source,
            'st' => $lastStage, 'se' => "{$lastDate} 12:00:00", 'c' => "{$path[0][1]} 12:00:00",
        ]);
        $id = (int) $db->lastInsertId();
        $from = null;
        foreach ($path as [$stage, $date]) {
            $db->prepare('INSERT INTO stage_events (candidate_id, from_stage, to_stage, entered_at) VALUES (:c, :f, :t, :at)')
                ->execute(['c' => $id, 'f' => $from, 't' => $stage, 'at' => "{$date} 12:00:00"]);
            $from = $stage;
        }
    }

    /** 2024: one hire (30 days), one declined offer, two rejections. 2025: two hires (10 and 20 days). */
    private function fixture(): array
    {
        $eng = $this->createDepartment('Engineering');
        $sales = $this->createDepartment('Sales');
        $db = Database::connection();
        $db->exec("INSERT INTO positions (department_id, title, status, headcount, created_at) VALUES ({$eng}, 'Engineer', 'closed', 1, '2024-01-01 12:00:00')");
        $engPos = (int) $db->lastInsertId();
        $db->exec("INSERT INTO positions (department_id, title, status, headcount, created_at) VALUES ({$sales}, 'Seller', 'closed', 2, '2025-01-01 12:00:00')");
        $salesPos = (int) $db->lastInsertId();
        $db->exec("INSERT INTO positions (department_id, title, status, headcount, created_at) VALUES ({$sales}, 'Open role', 'open', 1, '2025-06-01 12:00:00')");

        $this->candidate($engPos, 'Referral', [['applied', '2024-01-10'], ['screening', '2024-01-15'], ['interview', '2024-01-20'], ['offer', '2024-01-30'], ['hired', '2024-02-09']]);
        $this->candidate($engPos, 'LinkedIn', [['applied', '2024-01-11'], ['screening', '2024-01-15'], ['interview', '2024-01-20'], ['offer', '2024-01-25'], ['withdrawn', '2024-01-28']]);
        $this->candidate($engPos, 'LinkedIn', [['applied', '2024-01-12'], ['screening', '2024-01-16'], ['rejected', '2024-01-18']]);
        $this->candidate($engPos, 'Job board', [['applied', '2024-01-13'], ['rejected', '2024-01-14']]);
        $this->candidate($salesPos, 'Referral', [['applied', '2025-03-01'], ['screening', '2025-03-03'], ['interview', '2025-03-05'], ['offer', '2025-03-08'], ['hired', '2025-03-11']]);
        $this->candidate($salesPos, 'Agency', [['applied', '2025-03-01'], ['screening', '2025-03-05'], ['interview', '2025-03-10'], ['offer', '2025-03-15'], ['hired', '2025-03-21']]);
        return ['eng' => $eng, 'sales' => $sales];
    }

    public function testKpisForAYearAgainstThePreviousYear(): void
    {
        $this->fixture();
        $this->loginAs('viewer');
        $response = $this->call('GET', '/api/reports/analytics?period=year:2025');
        $this->assertSame(200, $response->status, $response->body);
        $d = $this->body($response)['data'];

        $this->assertSame('2025', $d['period']['label']);
        $k = $d['kpis'];
        $this->assertSame(['value' => 2, 'previous' => 4], $k['applications']);
        $this->assertSame(['value' => 2, 'previous' => 1], $k['hires']);
        $this->assertSame(['value' => 15, 'previous' => 30], $k['avg_days_to_hire']);
        $this->assertSame(['value' => 1, 'previous' => 0.5], $k['offer_acceptance_rate'], 'One of two 2024 offers was declined');
        $this->assertSame(['value' => 100, 'previous' => 25], $k['hires_per_100_applications']);
        // Engineering (headcount 1) filled 2024-02-09: 39 days. Sales (headcount 2) filled by its 2nd hire 2025-03-21: 79 days.
        $this->assertSame(['value' => 1, 'previous' => 1], $k['positions_filled']);
        $this->assertSame(['value' => 79, 'previous' => 39], $k['avg_days_to_fill']);
        $this->assertSame(1, $k['open_positions']['value']);
        $this->assertSame(0, $k['active_candidates']['value']);
    }

    public function testFunnelBreakdownsAndTrends(): void
    {
        $ids = $this->fixture();
        $this->loginAs('viewer');
        $d = $this->body($this->call('GET', '/api/reports/analytics?period=year:2024'))['data'];

        $funnel = array_column($d['funnel'], 'reached', 'stage');
        $this->assertSame(['applied' => 4, 'screening' => 3, 'interview' => 2, 'offer' => 2, 'hired' => 1], $funnel);
        $this->assertSame(0.75, $d['funnel'][1]['rate_from_previous']);

        $departments = array_column($d['departments'], null, 'name');
        $this->assertSame(4, $departments['Engineering']['applications']);
        $this->assertSame(1, $departments['Engineering']['hires']);
        $this->assertSame(0.5, $departments['Engineering']['offer_acceptance_rate']);
        $this->assertSame(0, $departments['Sales']['applications']);
        $this->assertSame(1, $departments['Sales']['open_positions']);

        $sources = array_column($d['sources'], null, 'source');
        $this->assertSame(1, $sources['Referral']['hires']);
        $this->assertSame(2, $sources['LinkedIn']['applications']);
        $this->assertSame('Referral', $d['sources'][0]['source'], 'Sources are ranked by hires');

        $yearly = array_column($d['yearly'], null, 'year');
        $this->assertSame(4, $yearly[2024]['applications']);
        $this->assertSame(2, $yearly[2025]['hires']);
        $this->assertSame(1, $yearly[2025]['positions_filled']);
        $this->assertSame(2, $yearly[2025]['positions_opened']);

        $months = array_column($d['monthly'], null, 'month');
        $this->assertSame('2024-01', $d['monthly'][0]['month']);
        $this->assertSame(4, $months['2024-01']['applications']);
        $this->assertSame(1, $months['2024-02']['hires']);
        $this->assertSame(0, $months['2024-06']['applications'], 'Months without activity are zero-filled');

        $titles = array_column($d['positions']['items'], 'title');
        $this->assertSame(['Engineer'], $titles, 'Only positions open during 2024 are listed');
        $this->assertSame(39, $d['positions']['items'][0]['days_to_fill']);

        // Department filter scopes everything.
        $sales = $this->body($this->call('GET', "/api/reports/analytics?period=all&department_id={$ids['sales']}"))['data'];
        $this->assertSame(2, $sales['kpis']['hires']['value']);
        $this->assertNull($sales['kpis']['hires']['previous'], 'All time has no comparison period');
        $this->assertCount(1, $sales['departments']);
        $this->assertSame(['Open role', 'Seller'], array_column($sales['positions']['items'], 'title'), 'Open positions are listed first');
    }

    public function testValidationAndAccess(): void
    {
        $this->loginAs('viewer');
        $this->assertSame(422, $this->call('GET', '/api/reports/analytics?period=forever')->status);
        $this->assertSame(422, $this->call('GET', '/api/reports/analytics?department_id=abc')->status);
        $empty = $this->body($this->call('GET', '/api/reports/analytics'))['data'];
        $this->assertSame([], $empty['monthly']);
        $this->assertNull($empty['kpis']['avg_days_to_hire']['value']);
        $this->assertSame(401, $this->call('GET', '/api/reports/analytics', null, [], true, new \App\Core\ArraySession())->status);
    }

    public function testResponseContainsNoCandidatePii(): void
    {
        $this->fixture();
        $this->loginAs('viewer');
        $body = $this->call('GET', '/api/reports/analytics?period=all')->body;
        $this->assertFalse(str_contains($body, '@example.test'), 'No candidate emails');
        $this->assertFalse(str_contains($body, 'Person'), 'No candidate names');
    }

    public function testPartiallyAppliedIndexMigrationCanBeRerun(): void
    {
        $db = Database::connection();
        // Simulate a crash after the indexes were created but before the version was recorded.
        $db->exec("DELETE FROM schema_migrations WHERE version = '002_analytics_indexes'");
        $applied = (new Migrator($db, __DIR__ . '/../../database/migrations'))->run();
        $this->assertSame(['002_analytics_indexes'], $applied);
    }

    public function testDemoDataGeneratorProducesValidHistory(): void
    {
        $env = 'APP_ENV=testing ' . implode(' ', array_map(
            static fn (string $k): string => $k . '=' . escapeshellarg((string) \App\Core\Config::get($k, '')),
            ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS'],
        ));
        exec("{$env} " . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../../scripts/seed-dev.php') . ' --reset --years=1 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));

        $db = Database::connection();
        $this->assertSame(6, (int) $db->query('SELECT COUNT(*) FROM departments')->fetchColumn());
        $this->assertTrue((int) $db->query('SELECT COUNT(*) FROM candidates')->fetchColumn() > 500);
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM stage_events WHERE entered_at > UTC_TIMESTAMP()')->fetchColumn());

        $events = [];
        foreach ($db->query('SELECT candidate_id, from_stage, to_stage FROM stage_events ORDER BY candidate_id, entered_at, id') as $e) {
            $events[$e['candidate_id']][] = $e;
        }
        foreach ($db->query('SELECT id, current_stage FROM candidates') as $c) {
            $path = $events[$c['id']];
            $this->assertSame('applied', $path[0]['to_stage']);
            for ($i = 1; $i < count($path); $i++) {
                $this->assertTrue(StageMachine::canTransition($path[$i]['from_stage'], $path[$i]['to_stage']), 'Illegal transition');
            }
            $this->assertSame($c['current_stage'], end($path)['to_stage']);
        }
        $overfilled = (int) $db->query(
            "SELECT COUNT(*) FROM positions p WHERE (SELECT COUNT(*) FROM candidates c WHERE c.position_id = p.id AND c.current_stage = 'hired') > p.headcount"
        )->fetchColumn();
        $this->assertSame(0, $overfilled);
    }
}
