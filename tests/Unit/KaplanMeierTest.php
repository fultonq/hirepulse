<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\KaplanMeier;
use Tests\TestCase;

final class KaplanMeierTest extends TestCase
{
    /**
     * Gehan (1965) 6-MP leukaemia remission data, the standard Kaplan–Meier teaching example.
     * Published estimates: S(6)=.857 (SE .076), S(7)=.807 (.087), S(10)=.753 (.096), S(13)=.690 (.107),
     * S(16)=.627 (.114), S(22)=.538 (.128), S(23)=.448 (.135); median 23.
     */
    private function gehan(): array
    {
        $events = [6, 6, 6, 7, 10, 13, 16, 22, 23];
        $censored = [6, 9, 10, 11, 17, 19, 20, 25, 32, 32, 34, 35];
        return [...array_map(static fn (int $t): array => [$t, true], $events),
            ...array_map(static fn (int $t): array => [$t, false], $censored)];
    }

    public function testMatchesPublishedEstimatesForGehanData(): void
    {
        $km = KaplanMeier::estimate($this->gehan());
        $this->assertSame(21, $km['n']);
        $this->assertSame(9, $km['events']);
        $this->assertSame(12, $km['censored']);

        $expected = [6 => [0.857, 0.076], 7 => [0.807, 0.087], 10 => [0.753, 0.096], 13 => [0.690, 0.107],
            16 => [0.627, 0.114], 22 => [0.538, 0.128], 23 => [0.448, 0.135]];
        $byTime = array_column($km['steps'], null, 't');
        foreach ($expected as $t => [$s, $se]) {
            $this->assertSame($s, round($byTime[(float) $t]['survival'], 3), "S({$t})");
            $this->assertSame($se, round($byTime[(float) $t]['std_err'], 3), "SE({$t})");
        }
        $this->assertSame(23.0, KaplanMeier::timeTo($km['steps'], 0.5), 'Median survival');
        $this->assertNull(KaplanMeier::timeTo($km['steps'], 0.25), 'Curve never reaches 25%');
    }

    public function testTiesCountEventsBeforeCensoringAndRiskSetsShrink(): void
    {
        $steps = array_column(KaplanMeier::estimate($this->gehan())['steps'], null, 't');
        // At t=6: 21 at risk, 3 events and 1 censoring; the censored subject is still at risk at 6.
        $this->assertSame(21, $steps[6.0]['at_risk']);
        $this->assertSame(3, $steps[6.0]['events']);
        $this->assertSame(1, $steps[6.0]['censored']);
        $this->assertSame(17, $steps[7.0]['at_risk']);
        // Censoring-only times keep the survival value but are reported (for tick marks).
        $this->assertSame(0, $steps[9.0]['events']);
        $this->assertSame($steps[7.0]['survival'], $steps[9.0]['survival']);
    }

    public function testLogLogConfidenceBand(): void
    {
        $steps = array_column(KaplanMeier::estimate($this->gehan())['steps'], null, 't');
        // Log-log 95% CI at t=6 (as reported by R survfit, conf.type = "log-log"): 0.620 - 0.952.
        $this->assertSame(0.620, round($steps[6.0]['ci_low'], 3));
        $this->assertSame(0.952, round($steps[6.0]['ci_high'], 3));
        foreach ($steps as $s) {
            $this->assertTrue($s['ci_low'] <= $s['survival'] && $s['survival'] <= $s['ci_high'], 'Band contains the estimate');
            $this->assertTrue($s['ci_low'] >= 0 && $s['ci_high'] <= 1, 'Band stays within [0, 1]');
        }
    }

    public function testWithoutCensoringEqualsEmpiricalSurvival(): void
    {
        $km = KaplanMeier::estimate([[10, true], [20, true], [30, true], [40, true]]);
        $this->assertSame([0.75, 0.5, 0.25, 0.0], array_map(static fn (array $s): float => round($s['survival'], 10), $km['steps']));
        $this->assertSame(20.0, KaplanMeier::timeTo($km['steps'], 0.5));
        $this->assertSame(0.0, KaplanMeier::survivalAt($km['steps'], 45));
        $this->assertSame(1.0, KaplanMeier::survivalAt($km['steps'], 5));
        $this->assertSame(0.75, KaplanMeier::survivalAt($km['steps'], 15));
    }

    public function testAllCensoredMeansNoEventsAndNoMedian(): void
    {
        $km = KaplanMeier::estimate([[5, false], [8, false]]);
        $this->assertSame(0, $km['events']);
        $this->assertSame(1.0, KaplanMeier::survivalAt($km['steps'], 100));
        $this->assertNull(KaplanMeier::timeTo($km['steps'], 0.5));
        $this->assertSame([], KaplanMeier::estimate([])['steps']);
    }

    public function testConditionalProbabilityAndMedianRemaining(): void
    {
        $steps = KaplanMeier::estimate([[10, true], [20, true], [30, true], [40, true]])['steps'];
        // Still open at day 15 (S = .75): filled by day 35 with probability 1 - S(35)/S(15) = 1 - .25/.75.
        $this->assertSame(0.6667, round(KaplanMeier::conditionalProbability($steps, 15, 20), 4));
        // Remaining median from day 15: S(t)/S(15) <= .5 first at t=30 -> 15 more days.
        $this->assertSame(15.0, KaplanMeier::medianRemaining($steps, 15));
        $this->assertNull(KaplanMeier::conditionalProbability($steps, 50, 10), 'No information once S = 0');
        $this->assertThrows(\InvalidArgumentException::class, fn () => KaplanMeier::estimate([[-1, true]]));
    }
}
