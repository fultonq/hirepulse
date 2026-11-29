<?php

declare(strict_types=1);

/*
 * Break-glass administrator provisioning (requires shell access to the app container).
 * Use it to create the first administrator; afterwards create users in the UI, where
 * elevated roles require approval by a second administrator.
 *
 *   php scripts/create-admin.php --username=jdoe --email=jdoe@example.com --name="Jane Doe"
 *
 * The password is read from the HIREPULSE_ADMIN_PASSWORD environment variable if set,
 * otherwise prompted for (twice) without echo. It must satisfy the password policy.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require __DIR__ . '/../app/bootstrap.php';

use App\Core\Database;
use App\Core\HttpException;
use App\Services\AuditLogger;
use App\Services\PasswordHasher;
use App\Services\Validator;

function prompt_hidden(string $label): string
{
    fwrite(STDOUT, $label);
    // shell_exec is disabled in the production image's php.ini; input is then echoed,
    // so prefer HIREPULSE_ADMIN_PASSWORD there (e.g. `read -s` in the calling shell).
    $tty = stream_isatty(STDIN) && function_exists('shell_exec');
    if ($tty) {
        shell_exec('stty -echo');
    }
    $value = rtrim((string) fgets(STDIN), "\r\n");
    if ($tty) {
        shell_exec('stty echo');
        fwrite(STDOUT, PHP_EOL);
    }
    return $value;
}

try {
    $options = getopt('', ['username:', 'email:', 'name:']);
    $username = Validator::username($options['username'] ?? null);
    $email = Validator::email($options['email'] ?? null);
    $name = Validator::text($options['name'] ?? $username, 'name', 120);

    $password = getenv('HIREPULSE_ADMIN_PASSWORD');
    if ($password === false || $password === '') {
        $password = prompt_hidden('Password: ');
        if (!hash_equals($password, prompt_hidden('Confirm password: '))) {
            throw new RuntimeException('Passwords do not match');
        }
    }
    Validator::password($password, [$username, $email]);

    $db = Database::connection();
    $db->beginTransaction();
    $db->prepare(
        "INSERT INTO users (username, display_name, email, password_hash, role, must_change_password, password_changed_at) "
        . "VALUES (:u, :n, :e, :h, 'admin', 0, UTC_TIMESTAMP())"
    )->execute(['u' => $username, 'n' => $name, 'e' => $email, 'h' => PasswordHasher::hash($password)]);
    $id = (int) $db->lastInsertId();
    AuditLogger::record('user.bootstrap_admin', 'user', $id, ['via' => 'cli']);
    $db->commit();

    fwrite(STDOUT, "Administrator '{$username}' created (id {$id})." . PHP_EOL);
    exit(0);
} catch (HttpException $e) {
    fwrite(STDERR, 'Invalid input: ' . $e->getMessage() . PHP_EOL);
    exit(2);
} catch (PDOException $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    $duplicate = (int) ($e->errorInfo[1] ?? 0) === 1062;
    fwrite(STDERR, ($duplicate ? 'A user with that username or email already exists' : 'Database error: ' . $e->getMessage()) . PHP_EOL);
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
