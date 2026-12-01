<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;

/**
 * Kaplan–Meier product-limit estimator with Greenwood variance and log-log 95% confidence bands.
 *
 * Observations are [time, eventObserved]: eventObserved = true when the event happened at `time`
 * (a position was filled), false when the subject was censored at `time` (still open, or closed
 * without the event). At tied times, events are counted before censorings, so a subject censored
 * at t is still at risk at t.
 *
 *   S(t)   = Π_{t_i <= t} (1 - d_i / n_i)
 *   Var    = S(t)^2 · Σ_{t_i <= t} d_i / (n_i (n_i - d_i))       (Greenwood)
 *   95% CI = S(t)^exp(±1.96 · sqrt(Σ…) / |ln S(t)|)               (log-log, stays inside [0, 1])
 */
final class KaplanMeier
{
    private const Z95 = 1.959963984540054;

    /**
     * @param list<array{0: float|int, 1: bool}> $observations
     * @return array{n: int, events: int, censored: int, steps: list<array{t: float, at_risk: int, events: int, censored: int, survival: float, std_err: float|null, ci_low: float|null, ci_high: float|null}>}
     */
    public static function estimate(array $observations): array
    {
        $groups = [];
        foreach ($observations as [$time, $event]) {
            if (!is_finite((float) $time) || $time < 0) {
                throw new InvalidArgumentException('Survival times must be finite and non-negative');
            }
            $key = sprintf('%.6f', (float) $time);
            $groups[$key] ??= ['events' => 0, 'censored' => 0];
            $groups[$key][$event ? 'events' : 'censored']++;
        }
        uksort($groups, static fn (string $a, string $b): int => (float) $a <=> (float) $b);

        $n = count($observations);
        $atRisk = $n;
        $survival = 1.0;
        $greenwood = 0.0;
        $steps = [];
        $events = 0;
        foreach ($groups as $time => $g) {
            $d = $g['events'];
            if ($d > 0) {
                $survival *= 1 - $d / $atRisk;
                $greenwood = $atRisk > $d ? $greenwood + $d / ($atRisk * ($atRisk - $d)) : INF;
                $events += $d;
            }
            [$low, $high] = self::band($survival, $greenwood);
            $steps[] = [
                't' => (float) $time,
                'at_risk' => $atRisk,
                'events' => $d,
                'censored' => $g['censored'],
                'survival' => $survival,
                'std_err' => is_finite($greenwood) ? $survival * sqrt($greenwood) : null,
                'ci_low' => $low,
                'ci_high' => $high,
            ];
            $atRisk -= $d + $g['censored'];
        }

        return ['n' => $n, 'events' => $events, 'censored' => $n - $events, 'steps' => $steps];
    }

    /**
     * S(t) from an estimate's steps (right-continuous step function; 1 before the first event).
     *
     * @param list<array<string, mixed>> $steps
     */
    public static function survivalAt(array $steps, float $t, string $key = 'survival'): ?float
    {
        $value = $key === 'survival' ? 1.0 : null;
        foreach ($steps as $step) {
            if ($step['t'] > $t) {
                break;
            }
            $value = $step[$key];
        }
        return $value;
    }

    /**
     * First time at which the curve (or one of its confidence bands) drops to `level` or below,
     * e.g. level 0.5 gives the median. Null when the curve never gets that low (not reached).
     *
     * @param list<array<string, mixed>> $steps
     */
    public static function timeTo(array $steps, float $level, string $key = 'survival'): ?float
    {
        foreach ($steps as $step) {
            if ($step['events'] > 0 && $step[$key] !== null && $step[$key] <= $level + 1e-12) {
                return $step['t'];
            }
        }
        return null;
    }

    /**
     * Probability that a subject still event-free at time t experiences the event within `horizon`:
     * 1 - S(t + horizon) / S(t). Null when S(t) is 0 (no information).
     *
     * @param list<array<string, mixed>> $steps
     */
    public static function conditionalProbability(array $steps, float $t, float $horizon): ?float
    {
        $at = self::survivalAt($steps, $t);
        if ($at === null || $at <= 0.0) {
            return null;
        }
        return 1 - self::survivalAt($steps, $t + $horizon) / $at;
    }

    /**
     * Median additional time for a subject still event-free at time t: the smallest u such that
     * S(t + u) / S(t) <= 0.5. Null when the curve does not fall that far (not estimable).
     *
     * @param list<array<string, mixed>> $steps
     */
    public static function medianRemaining(array $steps, float $t): ?float
    {
        $at = self::survivalAt($steps, $t);
        if ($at === null || $at <= 0.0) {
            return null;
        }
        foreach ($steps as $step) {
            if ($step['t'] > $t && $step['events'] > 0 && $step['survival'] / $at <= 0.5 + 1e-12) {
                return $step['t'] - $t;
            }
        }
        return null;
    }

    /** @return array{0: float|null, 1: float|null} log-log 95% band */
    private static function band(float $survival, float $greenwood): array
    {
        if ($survival >= 1.0) {
            return [1.0, 1.0];
        }
        if ($survival <= 0.0 || !is_finite($greenwood)) {
            return [0.0, $survival <= 0.0 ? 0.0 : null];
        }
        $c = self::Z95 * sqrt($greenwood) / abs(log($survival));
        return [$survival ** exp($c), $survival ** exp(-$c)];
    }
}
