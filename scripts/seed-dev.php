<?php

declare(strict_types=1);

/*
 * Load fictitious demo data for local development and demos.
 * Refuses to run unless APP_ENV is "development" or "testing" - never seed production.
 * Creates no user accounts; use scripts/create-admin.php for that.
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

$db = Database::connection();
if ((int) $db->query('SELECT COUNT(*) FROM departments')->fetchColumn() > 0) {
    fwrite(STDOUT, 'Database already contains data; skipping seed.' . PHP_EOL);
    exit(0);
}

$departments = [
    'Engineering' => [['Senior Backend Engineer', 'open', 2], ['Frontend Engineer', 'open', 1], ['Engineering Manager', 'draft', 1]],
    'Product' => [['Product Manager', 'open', 1]],
    'People' => [['Talent Partner', 'on_hold', 1]],
];
$stages = ['applied', 'screening', 'interview', 'offer', 'hired', 'rejected'];
$names = [['Avery', 'Stone'], ['Jordan', 'Reyes'], ['Sam', 'Okafor'], ['Riley', 'Chen'], ['Morgan', 'Patel'],
    ['Casey', 'Novak'], ['Taylor', 'Haddad'], ['Quinn', 'Larsen'], ['Drew', 'Silva'], ['Jamie', 'Kowalski']];

$db->beginTransaction();
$n = 0;
foreach ($departments as $department => $positions) {
    $db->prepare('INSERT INTO departments (name, description) VALUES (:n, :d)')
        ->execute(['n' => $department, 'd' => "{$department} team (demo data)"]);
    $departmentId = (int) $db->lastInsertId();
    foreach ($positions as [$title, $status, $headcount]) {
        $db->prepare('INSERT INTO positions (department_id, title, status, headcount, location) VALUES (:d, :t, :s, :h, :l)')
            ->execute(['d' => $departmentId, 't' => $title, 's' => $status, 'h' => $headcount, 'l' => 'Remote']);
        $positionId = (int) $db->lastInsertId();
        if ($status !== 'open') {
            continue;
        }
        for ($i = 0; $i < 4; $i++, $n++) {
            [$first, $last] = $names[$n % count($names)];
            $stage = $stages[$n % count($stages)];
            $db->prepare(
                'INSERT INTO candidates (position_id, first_name, last_name, email, source, current_stage) '
                . 'VALUES (:p, :f, :l, :e, :s, :st)'
            )->execute([
                'p' => $positionId, 'f' => $first, 'l' => $last,
                'e' => strtolower("{$first}.{$last}.{$n}@example.test"), 's' => 'Demo', 'st' => $stage,
            ]);
            $db->prepare('INSERT INTO stage_events (candidate_id, from_stage, to_stage) VALUES (:c, NULL, :s)')
                ->execute(['c' => (int) $db->lastInsertId(), 's' => $stage]);
        }
    }
}
$db->prepare('INSERT INTO templates (name, category, subject, body) VALUES (:n, :c, :s, :b)')->execute([
    'n' => 'Interview invitation', 'c' => 'interview', 's' => 'Interview for {{position}}',
    'b' => "Hi {{first_name}},\n\nThanks for applying for {{position}}. We'd like to schedule an interview.\n\nBest regards,\n{{sender}}",
]);
$db->commit();

fwrite(STDOUT, "Seeded demo data ({$n} candidates)." . PHP_EOL);
