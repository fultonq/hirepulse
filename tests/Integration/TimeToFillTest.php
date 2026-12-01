<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database;
use Tests\IntegrationTestCase;

final class TimeToFillTest extends IntegrationTestCase
{
    // Whole-number floats decode from JSON as int (15.0 -> 15); expectations are written accordingly.

    /**
     * 2024 fixture (all times 12:00 UTC):
     *   Engineer (Eng)  opened 01-01, first app 01-05, hired 04-04  -> fill 94 d; stages 10/20/40/20, posting 4
     *   Seller (Sales)  opened 02-01, first app 02-03, hired 02-20  -> fill 19 d; stages 2/5/5/5,    posting 2
     *   Seller (Sales)  opened 03-01, first app 03-02, hired 03-31  -> fill 30 d; stages 2/5/5/17,   posting 1
     *   Old open role (Eng) opened 100 days ago, one candidate stalled in screening for 20 days.
     */
    private function fixture(): array
    {
        $db = Database::connection();
        $eng = $this->createDepartment('Engineering');
        $sales = $this->createDepartment('Sales');
        $position = static function (int $dept, string $title, string $opened, string $status = 'closed') use ($db): int {
            $db->prepare('INSERT INTO positions (department_id, title, status, headcount, created_at) VALUES (:d, :t, :s, 1, :c)')
                ->execute(['d' => $dept, 't' => $title, 's' => $status, 'c' => "{$opened} 12:00:00"]);
            return (int) $db->lastInsertId();
        };
        $a = $position($eng, 'Engineer', '2024-01-01');
        $b = $position($sales, 'Seller', '2024-02-01');
        $c = $position($sales, 'Seller', '2024-03-01');
        $this->candidateWithPath($a, 'Referral', [['applied', '2024-01-05'], ['screening', '2024-01-15'], ['interview', '2024-02-04'], ['offer', '2024-03-15'], ['hired', '2024-04-04']]);
        $this->candidateWithPath($b, 'LinkedIn', [['applied', '2024-02-03'], ['screening', '2024-02-05'], ['interview', '2024-02-10'], ['offer', '2024-02-15'], ['hired', '2024-02-20']]);
        $this->candidateWithPath($c, 'LinkedIn', [['applied', '2024-03-02'], ['screening', '2024-03-04'], ['interview', '2024-03-09'], ['offer', '2024-03-14'], ['hired', '2024-03-31']]);
        // A rejected applicant must not affect hire-based stage timings.
        $this->candidateWithPath($a, 'Job board', [['applied', '2024-01-06'], ['rejected', '2024-03-30']]);

        $db->exec("INSERT INTO positions (department_id, title, status, headcount, created_at) VALUES ({$eng}, 'Old open role', 'open', 1, UTC_TIMESTAMP() - INTERVAL 100 DAY)");
        $old = (int) $db->lastInsertId();
        $db->exec(
            'INSERT INTO candidates (position_id, first_name, last_name, email, current_stage, stage_entered_at, created_at) '
            . "VALUES ({$old}, 'Stalled', 'Candidate', 'stalled@example.test', 'screening', UTC_TIMESTAMP() - INTERVAL 20 DAY, UTC_TIMESTAMP() - INTERVAL 30 DAY)"
        );
        return ['eng' => $eng, 'sales' => $sales];
    }

    public function testSlowFillsDepartmentsAndPositionTypes(): void
    {
        $this->fixture();
        $this->loginAs('viewer');
        $response = $this->call('GET', '/api/reports/time-to-fill?period=year:2024');
        $this->assertSame(200, $response->status, $response->body);
        $d = $this->body($response)['data'];

        $this->assertSame(['long_days' => 90, 'type_days' => 30, 'stall_days' => 14], $d['thresholds']);
        $s = $d['summary'];
        $this->assertSame(3, $s['positions_filled']);
        $this->assertSame(1, $s['filled_over_long'], 'Only the 94-day fill is 90 days or more');
        $this->assertSame(1, $s['open_over_long'], 'The role open for 100 days counts as taking 90+ days');
        $this->assertSame(1, $s['departments_avg_over_long']);
        $this->assertSame(1, $s['types_avg_over_type_days'], 'Seller averages 24.5 days; exactly 30 is not "more than 30"');

        $slow = $d['slow_positions'];
        $this->assertSame(2, $d['slow_positions_total']);
        $this->assertSame(['open', 'filled'], array_column($slow, 'state'));
        $this->assertSame('Engineer', $slow[1]['title']);
        $this->assertSame(94, $slow[1]['days']);
        $this->assertSame('interview', $slow[1]['slowest_stage']);
        $this->assertSame('hr_manager', $slow[1]['slowest_owner']);
        $this->assertSame('Old open role', $slow[0]['title']);

        $departments = array_column($d['departments'], null, 'name');
        $this->assertSame(94, $departments['Engineering']['avg']);
        $this->assertTrue($departments['Engineering']['avg_over_long']);
        $this->assertSame(1, $departments['Engineering']['over_long']);
        $this->assertSame(1, $departments['Engineering']['open_over_long']);
        $this->assertSame(24.5, $departments['Sales']['avg']);
        $this->assertFalse($departments['Sales']['avg_over_long']);
        $this->assertSame('offer', $departments['Sales']['slowest_stage'], 'Sales loses most time between offer and hire (5 and 17 days)');
        $this->assertSame('hr', $departments['Sales']['slowest_owner']);

        $types = array_column($d['position_types'], null, 'title');
        $this->assertSame('Engineer', $d['position_types'][0]['title'], 'Slowest type first');
        $this->assertTrue($types['Engineer']['avg_over_type_days']);
        $this->assertSame(0, $types['Seller']['over_type_days']);
        $this->assertSame(['Sales'], $types['Seller']['departments']);
    }

    public function testStageBottlenecksAreAttributedToOwners(): void
    {
        $this->fixture();
        $this->loginAs('viewer');
        $d = $this->body($this->call('GET', '/api/reports/time-to-fill?period=year:2024'))['data'];

        $stages = array_column($d['stages'], null, 'stage');
        $this->assertSame(2.3, $stages['posting']['avg']);      // (4 + 2 + 1) / 3
        $this->assertSame(4.7, $stages['applied']['avg']);      // (10 + 2 + 2) / 3
        $this->assertSame(10, $stages['screening']['avg']);     // (20 + 5 + 5) / 3
        $this->assertSame(16.7, $stages['interview']['avg']);   // (40 + 5 + 5) / 3
        $this->assertSame(14, $stages['offer']['avg']);         // (20 + 5 + 17) / 3
        $this->assertSame(5, $stages['interview']['median']);
        $this->assertSame(3, $stages['applied']['count'], 'Only hires are decomposed');
        $this->assertSame('hrmis', $stages['posting']['owner']);

        $this->assertSame('interview', $d['summary']['bottleneck']['slowest_stage']);
        $this->assertSame(3, $d['summary']['hires_analysed']);
        $this->assertSame(45.4, $d['summary']['avg_days_to_hire']); // 4.7 + 10 + 16.7 + 14

        $owners = array_column($d['owners'], null, 'owner');
        $this->assertSame(2.3, $owners['hrmis']['avg_days']);
        $this->assertSame(18.7, $owners['hr']['avg_days']);
        $this->assertSame(26.7, $owners['hr_manager']['avg_days']);
        $this->assertSame(1, $owners['hr_manager']['stalled'], 'The candidate stuck in screening waits on the HR manager');

        $stalled = array_column($d['stalled'], null, 'stage');
        $this->assertSame(1, $stalled['screening']['count']);
        $this->assertSame(20, $stalled['screening']['oldest_days']);
        $this->assertSame(0, $stalled['applied']['count']);
    }

    public function testThresholdsFiltersAndAccess(): void
    {
        $ids = $this->fixture();
        $this->loginAs('viewer');
        $lower = $this->body($this->call('GET', '/api/reports/time-to-fill?period=year:2024&long_days=20&type_days=20'))['data'];
        $this->assertSame(2, $lower['summary']['filled_over_long'], '94 and 30 days are both >= 20');
        $this->assertSame(2, $lower['summary']['types_avg_over_type_days']);

        $sales = $this->body($this->call('GET', "/api/reports/time-to-fill?period=year:2024&department_id={$ids['sales']}"))['data'];
        $this->assertSame(2, $sales['summary']['positions_filled']);
        $this->assertSame(0, $sales['summary']['open_over_long']);
        $this->assertCount(1, $sales['departments']);
        $this->assertSame(0, $sales['summary']['stalled_candidates']);

        // Out-of-range thresholds are clamped (like paging limits); non-numeric ones are rejected.
        $clamped = $this->body($this->call('GET', '/api/reports/time-to-fill?long_days=0&type_days=99999'))['data'];
        $this->assertSame(['long_days' => 1, 'type_days' => 1000, 'stall_days' => 14], $clamped['thresholds']);
        $this->assertSame(422, $this->call('GET', '/api/reports/time-to-fill?long_days=ninety')->status);
        $this->assertSame(422, $this->call('GET', '/api/reports/time-to-fill?period=bogus')->status);
        $body = $this->call('GET', '/api/reports/time-to-fill?period=all')->body;
        $this->assertFalse(str_contains($body, '@example.test'), 'No candidate PII');
        $this->assertSame(401, $this->call('GET', '/api/reports/time-to-fill', null, [], true, new \App\Core\ArraySession())->status);
    }

    public function testKaplanMeierCountsOpenPositionsAsCensored(): void
    {
        $this->fixture();
        $this->loginAs('viewer');

        // 2024 cohort: fills at 19, 30 and 94 days, nothing censored: S = 2/3, 1/3, 0 -> median 30.
        $y2024 = $this->body($this->call('GET', '/api/reports/time-to-fill?period=year:2024'))['data']['survival'];
        $this->assertSame(3, $y2024['positions']);
        $this->assertSame(0, $y2024['censored_open']);
        $this->assertSame(30, $y2024['median_days']);

        // All time adds the role open for 100 days, censored (not dropped):
        // day 19: 4 at risk -> S = .75; day 30: 3 at risk -> S = .5; day 94: 2 at risk -> S = .25.
        $all = $this->body($this->call('GET', '/api/reports/time-to-fill?period=all'))['data']['survival'];
        $this->assertSame(4, $all['positions']);
        $this->assertSame(3, $all['filled']);
        $this->assertSame(1, $all['censored_open']);
        $this->assertSame(30, $all['median_days']);
        $at = array_column($all['at'], null, 'day');
        $this->assertSame(0.5, $at[30]['filled']);
        $this->assertSame(0.5, $at[90]['filled']);
        $this->assertSame(0.75, $at[120]['filled']);
        $this->assertSame(2, $at[90]['at_risk'], 'After day 90: the 94-day fill and the open role remain at risk');
        // The naive figures ignore the open role entirely: median of 19, 30, 94 and their mean.
        $this->assertSame(30, $all['filled_only_median_days']);
        $this->assertSame(47.7, $all['filled_only_avg_days']);
        $this->assertCount(4, $all['curve'], 'One curve point per distinct time: 19, 30, 94 and the censoring at ~100');
        $this->assertSame(1, end($all['curve'])['censored'], 'The last curve point is the censored open role');
    }

    public function testNoForecastBeyondObservedData(): void
    {
        $this->fixture();
        $this->loginAs('viewer');
        $forecasts = $this->body($this->call('GET', '/api/reports/time-to-fill?period=all'))['data']['survival']['open_position_forecasts'];
        $this->assertCount(1, $forecasts);
        // Open 100 days, but no position on record ever filled after day 94: no estimate, not "0%".
        $this->assertSame('Old open role', $forecasts[0]['title']);
        $this->assertNull($forecasts[0]['fill_within_30_days']);
        $this->assertNull($forecasts[0]['median_days_remaining']);
        $this->assertSame('insufficient_data', $forecasts[0]['basis']);
    }

    public function testCancelledPositionsAreCensoredAtClosing(): void
    {
        $this->fixture();
        $eng = (int) Database::connection()->query("SELECT id FROM departments WHERE name = 'Engineering'")->fetchColumn();
        // Cancelled after 40 days, never filled.
        Database::connection()->exec(
            "INSERT INTO positions (department_id, title, status, headcount, created_at, updated_at) "
            . "VALUES ({$eng}, 'Cancelled role', 'closed', 1, '2024-05-01 12:00:00', '2024-06-10 12:00:00')"
        );
        $this->loginAs('viewer');
        $sv = $this->body($this->call('GET', '/api/reports/time-to-fill?period=year:2024'))['data']['survival'];
        $this->assertSame(4, $sv['positions']);
        $this->assertSame(1, $sv['censored_closed_unfilled']);
        $this->assertSame(0, $sv['censored_open']);
        // Fills at 19 and 30 (S = .75, .5), censoring at 40, last fill at 94 with 1 at risk (S = 0).
        $at = array_column($sv['at'], null, 'day');
        $this->assertSame(0.5, $at[60]['filled']);
        $this->assertSame(1, $at[120]['filled']);
        $censoredPoint = array_values(array_filter($sv['curve'], static fn (array $p): bool => $p['censored'] > 0));
        $this->assertSame(40, $censoredPoint[0]['t']);
    }
}
