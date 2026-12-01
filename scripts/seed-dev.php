<?php

declare(strict_types=1);

/*
 * Generate realistic, fictitious hiring history for development and demos.
 *
 *   php scripts/seed-dev.php [--years=3] [--reset] [--seed=N]
 *
 *   --years  full calendar years of history before the current year (1-10, default 3),
 *            so the default covers e.g. 2023, 2024, 2025 and 2026 to date
 *   --reset  delete existing departments, positions, candidates, stage history and
 *            templates first (user accounts and the audit log are kept)
 *   --seed   random seed; the same seed and date produce the same data (default 20261130)
 *
 * The simulation follows the pipeline rules (every stage change is a legal transition with
 * a dated stage event) and models a growing company: more requisitions and applicants each
 * year, a faster process (shorter time to hire) and improving offer acceptance, seasonal
 * hiring peaks, a warm-up quarter so the first year starts with pipelines already in flight,
 * department-specific hiring pace and stage bottlenecks (e.g. long engineering interview loops,
 * slow offer paperwork in finance, an HR review backlog for high-volume roles), requisition
 * posting delays, a share
 * of hard-to-fill requisitions that stay open for months,
 * positions that close when their headcount is filled, a few cancelled or
 * on-hold requisitions, and source quality differences (referrals convert best).
 *
 * Refuses to run unless APP_ENV is "development" or "testing". Creates no user accounts.
 * Every name is fictitious and every email uses the reserved example.test domain.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require __DIR__ . '/../app/bootstrap.php';

use App\Core\Config;
use App\Core\Database;

if (!in_array(Config::appEnv(), ['development', 'testing'], true)) {
    fwrite(STDERR, 'Refusing to seed: APP_ENV must be "development" or "testing" (current: ' . Config::appEnv() . ')' . PHP_EOL);
    exit(1);
}

$opts = getopt('', ['years:', 'reset', 'seed:']);
$years = max(1, min(10, (int) ($opts['years'] ?? 3)));
$reset = array_key_exists('reset', $opts);
mt_srand((int) ($opts['seed'] ?? 20261130));

$db = Database::connection();
if (!$reset && (int) $db->query('SELECT COUNT(*) FROM departments')->fetchColumn() > 0) {
    fwrite(STDOUT, 'Database already contains data; skipping. Use --reset to replace it.' . PHP_EOL);
    exit(0);
}

// ------------------------------------------------------------------ helpers

function rnd(): float
{
    return mt_rand() / mt_getrandmax();
}

function between(float $min, float $max): float
{
    return $min + rnd() * ($max - $min);
}

/** @param array<array-key, float|int> $weights */
function pick(array $weights): int|string
{
    $r = rnd() * array_sum($weights);
    foreach ($weights as $key => $w) {
        if (($r -= $w) <= 0) {
            return $key;
        }
    }
    return array_key_last($weights);
}

/** A timestamp moved to a random time within business hours on the same day. */
function workHours(int $ts): int
{
    return strtotime(gmdate('Y-m-d', $ts) . ' 00:00:00 UTC') + (int) between(9 * 3600, 17.5 * 3600);
}

function dt(int $ts): string
{
    return gmdate('Y-m-d H:i:s', $ts);
}

// ------------------------------------------------------------------ catalogue

$departments = [
    'Engineering' => [
        'stage_pace' => ['screening' => 1.2, 'interview' => 1.6], // take-home tasks, multi-round technical loops
        'pace' => 1.35,
        'desc' => 'Platform, product engineering, data and reliability.',
        'reqs' => 9, 'apps' => 40,
        'roles' => ['Software Engineer' => 5, 'Senior Software Engineer' => 4, 'Staff Engineer' => 1,
            'Site Reliability Engineer' => 2, 'Data Engineer' => 2, 'QA Engineer' => 1, 'Engineering Manager' => 1],
    ],
    'Product & Design' => [
        'stage_pace' => ['screening' => 1.1, 'interview' => 1.4], // portfolio reviews
        'pace' => 1.25,
        'desc' => 'Product management, design and user research.',
        'reqs' => 3, 'apps' => 34,
        'roles' => ['Product Manager' => 3, 'Senior Product Manager' => 1, 'Product Designer' => 2, 'UX Researcher' => 1],
    ],
    'Sales' => [
        'stage_pace' => ['screening' => 0.8, 'interview' => 0.8, 'offer' => 0.9], // fast, high-tempo process
        'pace' => 0.95,
        'desc' => 'New business, sales development and solutions engineering.',
        'reqs' => 7, 'apps' => 30,
        'roles' => ['Account Executive' => 5, 'Sales Development Representative' => 5, 'Solutions Engineer' => 2, 'Sales Manager' => 1],
    ],
    'Customer Success' => [
        'stage_pace' => ['applied' => 2.6, 'interview' => 0.8, 'offer' => 0.9], // high application volume backs up HR review
        'pace' => 0.9,
        'desc' => 'Onboarding, account management and support.',
        'reqs' => 5, 'apps' => 28,
        'roles' => ['Customer Success Manager' => 4, 'Support Specialist' => 5, 'Implementation Consultant' => 2],
    ],
    'Marketing' => [
        'stage_pace' => ['screening' => 2.0, 'interview' => 0.9], // hiring managers slow to schedule interviews
        'pace' => 1.05,
        'desc' => 'Brand, content, growth and product marketing.',
        'reqs' => 3, 'apps' => 36,
        'roles' => ['Content Marketing Manager' => 2, 'Growth Marketing Manager' => 2, 'Product Marketing Manager' => 2, 'Marketing Designer' => 1],
    ],
    'Finance & People' => [
        'stage_pace' => ['interview' => 0.9, 'offer' => 3.2], // slow offer paperwork, background checks and HRMIS onboarding
        'pace' => 1.15,
        'desc' => 'Finance, accounting, people operations and talent acquisition.',
        'reqs' => 2, 'apps' => 26,
        'roles' => ['Financial Analyst' => 3, 'Accountant' => 2, 'People Operations Partner' => 2, 'Recruiter' => 2],
    ],
];
$locations = ['Remote' => 5, 'Austin, TX' => 2, 'New York, NY' => 2, 'Chicago, IL' => 1, 'Denver, CO' => 1];
// Source => [share of applicants, relative chance of being hired]
$sources = [
    'Careers site' => [30, 1.0], 'LinkedIn' => [26, 1.0], 'Job board' => [20, 0.6],
    'Referral' => [11, 3.0], 'Agency' => [8, 1.8], 'University' => [5, 0.8],
];
$sourceShare = array_map(static fn (array $s): int => $s[0], $sources);
$seasonality = [1 => 1.4, 2 => 1.3, 3 => 1.2, 4 => 1.0, 5 => 0.9, 6 => 0.8, 7 => 0.7, 8 => 0.9, 9 => 1.25, 10 => 1.1, 11 => 0.8, 12 => 0.45];
$firstNames = ['Avery', 'Jordan', 'Sam', 'Riley', 'Morgan', 'Casey', 'Taylor', 'Quinn', 'Drew', 'Jamie', 'Alex', 'Cameron',
    'Dakota', 'Emerson', 'Finley', 'Harper', 'Hayden', 'Jesse', 'Kai', 'Logan', 'Marley', 'Noel', 'Parker', 'Reese',
    'Rowan', 'Sage', 'Skyler', 'Tatum', 'Blake', 'Charlie', 'Devon', 'Elliot', 'Frankie', 'Gray', 'Indy', 'Jules',
    'Kendall', 'Lane', 'Micah', 'Nico', 'Oakley', 'Peyton', 'Remy', 'Shay', 'Toby', 'Wren'];
$lastNames = ['Stone', 'Reyes', 'Okafor', 'Chen', 'Patel', 'Novak', 'Haddad', 'Larsen', 'Silva', 'Kowalski', 'Nguyen',
    'Garcia', 'Kim', 'Müller', 'Rossi', 'Dubois', 'Ivanova', 'Tanaka', 'Mensah', 'Ahmed', 'Johansson', 'Kaur',
    'Lopez', "O'Brien", 'Nakamura', 'Adeyemi', 'Fischer', 'Moreau', 'Costa', 'Ramirez', 'Hughes', 'Bianchi',
    'Petrov', 'Singh', 'Walsh', 'Yilmaz', 'Andersen', 'Byrne', 'Cruz', 'Dlamini', 'Ellis', 'Ferreira'];

// ------------------------------------------------------------------ simulate

$now = time();
$currentYear = (int) gmdate('Y', $now);
$firstYear = $currentYear - $years;
$historyStart = strtotime("{$firstYear}-01-01 00:00:00 UTC");
$day = 86400;
// Warm-up: requisitions opened in Oct-Dec of the year before the recorded history, so pipelines
// are already full on 1 January instead of starting from zero. Their earlier applicants are not
// recorded (they predate the history), and hires are only drawn from recorded applicants.
$warmUpSeasonality = [10 => 1.1, 11 => 0.8, 12 => 0.45];

$stats = [];
$db->beginTransaction();
try {
    if ($reset) {
        foreach (['stage_events', 'candidates', 'positions', 'departments', 'templates'] as $table) {
            $db->exec("DELETE FROM {$table}");
        }
    }

    $insertDept = $db->prepare('INSERT INTO departments (name, description, created_at) VALUES (:n, :d, :c)');
    $insertPos = $db->prepare(
        'INSERT INTO positions (department_id, title, status, headcount, location, description, created_at, updated_at) '
        . 'VALUES (:d, :t, :s, :h, :l, :desc, :c, :u)'
    );
    $insertCand = $db->prepare(
        'INSERT INTO candidates (position_id, first_name, last_name, email, phone, source, current_stage, '
        . 'stage_entered_at, created_at, updated_at) VALUES (:p, :f, :l, :e, :ph, :s, :st, :se, :c, :u)'
    );
    $insertEvent = $db->prepare(
        'INSERT INTO stage_events (candidate_id, from_stage, to_stage, note, entered_at) VALUES (:c, :f, :t, :n, :at)'
    );

    $candidateNo = 0;
    foreach ($departments as $deptName => $cfg) {
        $insertDept->execute(['n' => $deptName, 'd' => $cfg['desc'], 'c' => dt(strtotime(($firstYear - 1) . '-10-01 UTC'))]);
        $deptId = (int) $db->lastInsertId();

        for ($year = $firstYear - 1; $year <= $currentYear; $year++) {
            $warmUp = $year < $firstYear;
            $i = max(0, $year - $firstYear);               // 0 = oldest year
            $growth = 1.22 ** $i;                          // headcount plan grows ~22% a year
            $speed = max(0.68, 1 - 0.085 * $i) * $cfg['pace']; // process gets faster; specialist roles take longer
            $declineRate = max(0.08, 0.24 - 0.045 * $i);   // offer acceptance improves
            $applicantBoost = 1 + 0.12 * $i;               // employer brand attracts more applicants
            $reqCount = (int) round($cfg['reqs'] * $growth * between(0.85, 1.15) * ($warmUp ? 0.25 : 1));

            for ($r = 0; $r < $reqCount; $r++) {
                $month = (int) pick($warmUp ? $warmUpSeasonality : $seasonality);
                $opened = workHours(strtotime(sprintf('%d-%02d-01 UTC', $year, $month)) + (int) between(0, 27) * $day);
                if ($opened > $now - 2 * $day) {
                    continue; // not opened yet
                }
                $title = (string) pick($cfg['roles']);
                $headcount = (int) pick([1 => 70, 2 => 22, 3 => 8]);
                $cancelled = $opened < $now - 150 * $day && rnd() < 0.05;
                // Hard-to-fill requisitions (senior/specialist): slower process, applicants trickle in.
                $hard = rnd() < 0.12;
                $reqSpeed = $speed * ($hard ? 1.9 : 1.0);
                $sp = $cfg['stage_pace'] + ['applied' => 1.0, 'screening' => 1.0, 'interview' => 1.0, 'offer' => 1.0];
                // Requisition approval / publishing delay before applications can arrive (improves over time).
                $postingDelay = (rnd() < 0.18 ? between(6, 20) : between(0.3, 3)) * max(0.55, 1 - 0.12 * $i);
                $arrivalMean = $hard ? 32 : 17;

                // Applications arrive mostly in the first weeks after the posting opens.
                $applicantCount = max(6, (int) round($cfg['apps'] * $applicantBoost * $headcount ** 0.75 * between(0.65, 1.35)));
                $applications = [];
                for ($a = 0; $a < $applicantCount; $a++) {
                    $applied = workHours($opened + (int) (($postingDelay + min($hard ? 140 : 80, -log(max(1e-6, rnd())) * $arrivalMean)) * $day));
                    if ($applied <= $now && $applied >= $historyStart) {
                        $applications[] = ['applied' => $applied, 'source' => (string) pick($sourceShare)];
                    }
                }
                usort($applications, static fn (array $x, array $y): int => $x['applied'] <=> $y['applied']);
                if ($applications === []) {
                    continue;
                }

                // Pick hires (weighted by source quality) and declined offers from the earlier applicants.
                $outcome = array_fill(0, count($applications), 'other');
                if (!$cancelled) {
                    $poolSize = max(1, (int) ceil(count($applications) * 0.75));
                    $pool = [];
                    for ($k = 0; $k < $poolSize; $k++) {
                        $pool[$k] = $sources[$applications[$k]['source']][1];
                    }
                    for ($h = 0; $h < $headcount && $pool !== []; $h++) {
                        $k = (int) pick($pool);
                        unset($pool[$k]);
                        $outcome[$k] = 'hire';
                        if ($pool !== [] && rnd() < $declineRate / (1 - $declineRate)) {
                            $d = (int) pick($pool);
                            unset($pool[$d]);
                            $outcome[$d] = 'decline';
                        }
                    }
                }

                // Build each candidate's dated path through the pipeline.
                $paths = [];
                $hireTimes = [];
                foreach ($applications as $k => $app) {
                    $t = $app['applied'];
                    $events = [[null, 'applied', $t, null]];
                    $advance = static function (string $from, string $to, float $minDays, float $maxDays, ?string $note = null)
                        use (&$events, &$t, $reqSpeed, $day): void {
                        $t = workHours($t + (int) (between($minDays, $maxDays) * $reqSpeed * $day));
                        $events[] = [$from, $to, $t, $note];
                    };
                    if ($outcome[$k] === 'hire' || $outcome[$k] === 'decline') {
                        $advance('applied', 'screening', 3 * $sp['applied'], 12 * $sp['applied']);
                        $advance('screening', 'interview', 7 * $sp['screening'], 21 * $sp['screening']);
                        $advance('interview', 'offer', 10 * $sp['interview'], 28 * $sp['interview']);
                        if ($outcome[$k] === 'hire') {
                            $advance('offer', 'hired', 3 * $sp['offer'], 10 * $sp['offer'], 'Offer accepted');
                            $hireTimes[] = $t;
                        } else {
                            rnd() < 0.7
                                ? $advance('offer', 'withdrawn', 3, 10, 'Offer declined')
                                : $advance('offer', 'rejected', 3, 10, 'Offer rescinded');
                        }
                    } else {
                        $depth = rnd() < 0.36 ? (rnd() < 0.40 ? 2 : 1) : 0; // 0 applied, 1 screening, 2 interview
                        $stages = ['applied', 'screening', 'interview'];
                        if ($depth >= 1) {
                            $advance('applied', 'screening', 2 * $sp['applied'], 9 * $sp['applied']);
                        }
                        if ($depth >= 2) {
                            $advance('screening', 'interview', 5 * $sp['screening'], 14 * $sp['screening']);
                        }
                        $end = rnd() < 0.14 ? 'withdrawn' : 'rejected';
                        $advance($stages[$depth], $end, 2, 12);
                    }
                    $paths[$k] = $events;
                }

                // The position fills when its last hire lands; everyone still in process is then closed out.
                sort($hireTimes);
                $filledAt = !$cancelled && count($hireTimes) >= $headcount ? $hireTimes[$headcount - 1] : null;
                $closeOutAt = $cancelled ? $opened + (int) between(30, 70) * $day : $filledAt;
                $closeNote = $cancelled ? 'Requisition cancelled' : 'Position filled';

                if ($filledAt !== null && $filledAt <= $now) {
                    $status = 'closed';
                } elseif ($cancelled) {
                    $status = 'closed';
                } else {
                    $status = rnd() < 0.08 ? 'on_hold' : 'open';
                }

                $insertPos->execute([
                    'd' => $deptId, 't' => $title, 's' => $status, 'h' => $headcount,
                    'l' => (string) pick($locations),
                    'desc' => "We're hiring a {$title} to join our {$deptName} team. (Demo data.)",
                    'c' => dt($opened),
                    'u' => dt(min($now, $closeOutAt ?? $now)),
                ]);
                $positionId = (int) $db->lastInsertId();
                if (!$warmUp) {
                    $stats[$year]['positions'] = ($stats[$year]['positions'] ?? 0) + 1;
                }

                foreach ($applications as $k => $app) {
                    // Postings come down once filled or cancelled.
                    if ($closeOutAt !== null && $app['applied'] > $closeOutAt && $outcome[$k] !== 'hire') {
                        continue;
                    }
                    $events = $paths[$k];
                    if ($closeOutAt !== null && $outcome[$k] !== 'hire') {
                        $last = end($events);
                        $terminal = in_array($last[1], ['rejected', 'withdrawn', 'hired'], true);
                        if (!$terminal || $last[2] > $closeOutAt) {
                            $events = array_values(array_filter($events, static fn (array $e): bool => $e[2] <= $closeOutAt
                                && !in_array($e[1], ['rejected', 'withdrawn'], true)));
                            $previous = end($events);
                            $events[] = [$previous[1], 'rejected', max($previous[2] + 3600, workHours($closeOutAt + (int) between(0, 3) * $day)), $closeNote];
                        }
                    }
                    // Nothing after "now": candidates mid-process stay in their current stage.
                    $events = array_values(array_filter($events, static fn (array $e): bool => $e[2] <= $now));
                    $last = end($events);

                    $candidateNo++;
                    $first = $firstNames[mt_rand(0, count($firstNames) - 1)];
                    $lastName = $lastNames[mt_rand(0, count($lastNames) - 1)];
                    $local = strtolower(preg_replace('/[^a-z]/i', '', $first) . '.' . preg_replace('/[^a-z]/i', '', iconv('UTF-8', 'ASCII//TRANSLIT', $lastName) ?: 'x'));
                    $insertCand->execute([
                        'p' => $positionId, 'f' => $first, 'l' => $lastName,
                        'e' => "{$local}.{$candidateNo}@example.test",
                        'ph' => rnd() < 0.7 ? sprintf('+1 555 01%02d %04d', mt_rand(0, 99), mt_rand(0, 9999)) : null,
                        's' => $app['source'], 'st' => $last[1], 'se' => dt($last[2]),
                        'c' => dt($app['applied']), 'u' => dt($last[2]),
                    ]);
                    $candidateId = (int) $db->lastInsertId();
                    foreach ($events as [$from, $to, $at, $note]) {
                        $insertEvent->execute(['c' => $candidateId, 'f' => $from, 't' => $to, 'n' => $note, 'at' => dt($at)]);
                    }
                    $appliedYear = (int) gmdate('Y', $app['applied']);
                    $stats[$appliedYear]['applications'] = ($stats[$appliedYear]['applications'] ?? 0) + 1;
                    if ($last[1] === 'hired') {
                        $hireYear = (int) gmdate('Y', $last[2]);
                        $stats[$hireYear]['hires'] = ($stats[$hireYear]['hires'] ?? 0) + 1;
                    }
                }
            }
        }

        // A couple of upcoming requisitions still being drafted.
        if (rnd() < 0.6) {
            $insertPos->execute([
                'd' => $deptId, 't' => (string) pick($cfg['roles']), 's' => 'draft', 'h' => 1,
                'l' => (string) pick($locations), 'desc' => 'Draft requisition. (Demo data.)',
                'c' => dt($now - (int) between(1, 10) * $day), 'u' => dt($now),
            ]);
        }
    }

    $insertTemplate = $db->prepare('INSERT INTO templates (name, category, subject, body) VALUES (:n, :c, :s, :b)');
    $templates = [
        ['Application received', 'outreach', 'Thanks for applying to {{position}}',
            "Hi {{first_name}},\n\nThanks for applying for the {{position}} role. Our team is reviewing applications and will be in touch within a week.\n\nBest regards,\n{{sender}}"],
        ['Interview invitation', 'interview', 'Interview for {{position}}',
            "Hi {{first_name}},\n\nWe'd like to invite you to interview for {{position}}. Please choose a time that suits you: {{scheduling_link}}\n\nBest regards,\n{{sender}}"],
        ['Offer letter cover note', 'offer', 'Your offer from HirePulse Demo Co.',
            "Hi {{first_name}},\n\nWe're delighted to offer you the {{position}} role. Your offer letter is attached; it's valid for seven days.\n\nWelcome aboard,\n{{sender}}"],
        ['Position filled', 'rejection', 'Update on your application for {{position}}',
            "Hi {{first_name}},\n\nThank you for your interest in {{position}}. The position has now been filled. We'll keep your details on file for future openings.\n\nBest regards,\n{{sender}}"],
        ['After interview: not progressing', 'rejection', 'Your application for {{position}}',
            "Hi {{first_name}},\n\nThank you for taking the time to interview with us. After careful consideration we won't be moving forward this time.\n\nBest regards,\n{{sender}}"],
    ];
    foreach ($templates as [$n, $c, $s, $b]) {
        $insertTemplate->execute(['n' => $n, 'c' => $c, 's' => $s, 'b' => $b]);
    }

    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    fwrite(STDERR, 'Seeding failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

ksort($stats);
fwrite(STDOUT, sprintf("Seeded %d departments and %d candidates (%d-%d):\n", count($departments), $candidateNo, $firstYear, $currentYear));
foreach ($stats as $year => $s) {
    fwrite(STDOUT, sprintf("  %d  positions opened %3d  applications %5d  hires %4d\n",
        $year, $s['positions'] ?? 0, $s['applications'] ?? 0, $s['hires'] ?? 0));
}
