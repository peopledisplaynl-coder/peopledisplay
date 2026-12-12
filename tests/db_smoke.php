<?php
/**
 * tests/db_smoke.php
 *
 * Optional database check, run on a developer machine with PHP + a disposable
 * MySQL/MariaDB server (never against a real PeopleDisplay database):
 *
 *   PD_TEST_DSN="mysql:host=127.0.0.1;port=3307" PD_TEST_USER=pd PD_TEST_PASS=pd php tests/db_smoke.php
 *
 * It imports install.sql the way BOTH installers do (install.php and the install/
 * wizard each split the file differently), checks the two results are identical,
 * then runs includes/migrations.php on top and checks a fresh install needs no
 * schema changes. Pass an older schema file as argument to also check that the
 * migrations bring that up to the same schema:
 *
 *   php tests/db_smoke.php path/to/old_install.sql
 *
 * Uses throw-away databases pd_smoke_*; drops them afterwards.
 */

declare(strict_types=1);

$dsn  = getenv('PD_TEST_DSN') ?: '';
$user = getenv('PD_TEST_USER') ?: '';
$pass = getenv('PD_TEST_PASS') ?: '';
if ($dsn === '') {
    fwrite(STDERR, "PD_TEST_DSN not set — skipped.\n");
    exit(0);
}

$root = dirname(__DIR__);
$server = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$failures = 0;

function check(bool $ok, string $label): void
{
    global $failures;
    echo ($ok ? '  ✓ ' : '  ✗ ') . $label . "\n";
    if (!$ok) $failures++;
}

function freshDb(PDO $server, string $dsn, string $user, string $pass, string $name): PDO
{
    $server->exec("DROP DATABASE IF EXISTS `$name`");
    $server->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    return new PDO("$dsn;dbname=$name;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

/** Same splitting as install.php (root installer). */
function importLikeInstallPhp(PDO $pdo, string $sql): void
{
    $sql = preg_replace('/--.*$/m', '', $sql);
    $sql = preg_replace('#/\*.*?\*/#s', '', $sql);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        if ($stmt !== '') $pdo->exec($stmt);
    }
}

/** Same splitting as install/steps/step3.php (wizard). */
function importLikeWizard(PDO $pdo, string $sql): void
{
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $current = '';
    $inString = false;
    $stringChar = '';
    for ($i = 0; $i < strlen($sql); $i++) {
        $char = $sql[$i];
        if (!$inString && ($char === '"' || $char === "'")) {
            $inString = true;
            $stringChar = $char;
        } elseif ($inString && $char === $stringChar && $sql[$i - 1] !== '\\') {
            $inString = false;
        }
        $current .= $char;
        if (!$inString && $char === ';') {
            $stmt = trim($current);
            $withoutComments = preg_replace('/\/\*.*?\*\//s', '', preg_replace('/--[^\n]*\n/', '', $stmt));
            if (trim($withoutComments) !== ';' && trim($withoutComments) !== '') {
                $pdo->exec($stmt);
            }
            $current = '';
        }
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
}

/** table => [column => type], for comparing schemas. */
function schemaOf(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        foreach ($pdo->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $out[$t][$c['Field']] = strtolower($c['Type']) . ($c['Null'] === 'NO' ? ' not null' : '');
        }
    }
    ksort($out);
    return $out;
}

function runMigrations(PDO $db, string $root): array
{
    $_SESSION = ['role' => 'superadmin', 'user_id' => null];
    $pd_migrations_changes = [];
    $pd_migrations_status = '';
    include $root . '/includes/migrations.php';
    return [$pd_migrations_status, $pd_migrations_changes];
}

$sql = file_get_contents($root . '/install.sql');

echo "Fresh install via install.php splitting\n";
$a = freshDb($server, $dsn, $user, $pass, 'pd_smoke_a');
importLikeInstallPhp($a, $sql);
$schemaA = schemaOf($a);
preg_match('/-- Tables created: (\d+)/', $sql, $m);
check(count($schemaA) === (int)$m[1], count($schemaA) . ' tables created (expected ' . $m[1] . ')');

echo "Fresh install via wizard splitting (install/sql/install.sql)\n";
$b = freshDb($server, $dsn, $user, $pass, 'pd_smoke_b');
importLikeWizard($b, file_get_contents($root . '/install/sql/install.sql'));
check(schemaOf($b) === $schemaA, 'wizard produces exactly the same schema as install.php');

echo "Migrations on a fresh install\n";
[$status, $changes] = runMigrations($a, $root);
check(!str_contains($status, 'fout'), "migrations ran without error ($status)");
$schemaChanges = array_filter($changes, fn($c) => str_starts_with($c, 'Added'));
check($schemaChanges === [], 'fresh install already has every migrated column/table'
    . ($schemaChanges ? ': ' . implode('; ', $schemaChanges) : ''));
check(schemaOf($a) === $schemaA, 'schema unchanged after migrations');
[, $changes2] = runMigrations($a, $root);
check(array_filter($changes2, fn($c) => str_starts_with($c, 'Added')) === [], 'migrations are idempotent (second run changes nothing)');

echo "Password reset (2.24.0) on the migrated fresh install\n";
require_once $root . '/includes/password_reset.php';
$_SERVER['HTTP_HOST'] = 'unit.test';
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$sent = [];
$GLOBALS['pd_reset_mailer'] = function ($to, $subject, $m) use (&$sent) { $sent[] = [$to, $subject, $m]; return true; };
check(pd_reset_ensure_schema($a), 'tables password_resets and pd_trusted_hosts are created on demand');
check(pd_reset_ensure_schema($a), 'creating them again is harmless');
$a->exec("INSERT INTO users (username, password_hash, role, active, email) VALUES
  ('anna', '" . password_hash('Oud-wachtwoord-1', PASSWORD_DEFAULT) . "', 'user', 1, 'anna@example.test'),
  ('zonder', 'x', 'user', 1, NULL), ('uit', 'x', 'user', 0, 'uit@example.test'),
  ('bob', 'x', 'user', 1, 'gedeeld@example.test'), ('bea', 'x', 'user', 1, 'gedeeld@example.test')");
$anna = (int)$a->query("SELECT id FROM users WHERE username='anna'")->fetchColumn();
check(!pd_reset_host_trusted($a), 'an unknown domain name is not trusted (host-header poisoning)');
check(!pd_reset_available($a), 'so the feature is not available there');
$_SESSION = ['role' => 'admin', 'user_id' => $anna];
pd_trusted_host_learn($a);
$_SESSION = [];
check(pd_reset_host_trusted($a) && pd_reset_available($a), 'a domain name an admin used is trusted afterwards');
$_SERVER['HTTP_HOST'] = 'evil.example';
check(!pd_reset_host_trusted($a), 'another domain name stays untrusted');
$_SERVER['HTTP_HOST'] = 'unit.test';

check(count(pd_reset_find_accounts($a, 'anna')) === 1, 'find by username');
check(count(pd_reset_find_accounts($a, 'gedeeld@example.test')) === 2, 'find by e-mail address (shared address finds both accounts)');
check(pd_reset_find_accounts($a, 'zonder') === [] && pd_reset_find_accounts($a, 'uit') === [] && pd_reset_find_accounts($a, 'bestaatniet') === [], 'no account without e-mail, inactive or unknown');

pd_reset_request($a, 'bestaatniet');
pd_reset_request($a, 'zonder');
check($sent === [] && (int)$a->query('SELECT COUNT(*) FROM password_resets')->fetchColumn() === 0, 'unknown, mail-less and inactive accounts: no mail, no row');
pd_reset_request($a, 'anna');
check(count($sent) === 1 && $sent[0][0] === 'anna@example.test', 'one mail to the address of the account');
preg_match('/token=([0-9a-f]{64})/', json_encode($sent[0][2]), $tm);
$token = $tm[1] ?? '';
check(strlen($token) === 64, 'the mail holds a 64-character link');
$stored = $a->query('SELECT token_hash FROM password_resets')->fetchColumn();
check($stored === hash('sha256', $token) && $stored !== $token, 'only the hash of the token is stored');
check(pd_reset_find($a, 'abc') === null && pd_reset_find($a, str_repeat('0', 64)) === null, 'malformed and unknown tokens are refused');
$reset = pd_reset_find($a, $token);
check($reset !== null && (int)$reset['user_id'] === $anna, 'the right link finds the account');

$a->exec("INSERT INTO user_sessions (user_id, session_id, ip_address, is_active, last_activity) VALUES ($anna, 'sess-anna', '203.0.113.9', 1, NOW())");
pd_reset_apply($a, $reset, 'Nieuw-wachtwoord-2');
check(password_verify('Nieuw-wachtwoord-2', (string)$a->query("SELECT password_hash FROM users WHERE id=$anna")->fetchColumn()), 'the new password is set');
check((int)$a->query("SELECT is_active FROM user_sessions WHERE session_id='sess-anna'")->fetchColumn() === 0, 'every session of the account is ended');
check(pd_reset_find($a, $token) === null, 'the link works once');
$second = false;
try { pd_reset_apply($a, $reset, 'Weer-een-ander-3'); } catch (RuntimeException $e) { $second = true; }
check($second, 'applying the same link a second time is refused');
check(count($sent) === 2 && str_contains($sent[1][1], 'gewijzigd'), 'a confirmation mail was sent');
check((int)$a->query("SELECT COUNT(*) FROM employee_audit WHERE employee_id='USER_$anna' AND field_changed LIKE 'wachtwoord vergeten%'")->fetchColumn() >= 2, 'request and reset are in the audit log');

$sent = [];
for ($i = 0; $i < 5; $i++) pd_reset_request($a, 'anna');
check((int)$a->query("SELECT COUNT(*) FROM password_resets WHERE user_id=$anna")->fetchColumn() === PD_RESET_MAX_PER_USER_HOUR, 'at most ' . PD_RESET_MAX_PER_USER_HOUR . ' links per account per hour');
$a->exec("UPDATE password_resets SET expires_at = NOW() - INTERVAL 1 MINUTE");
preg_match('/token=([0-9a-f]{64})/', json_encode(end($sent)[2]), $tm2);
check(pd_reset_find($a, $tm2[1] ?? '') === null, 'an expired link is refused');
unset($GLOBALS['pd_reset_mailer']);

if (isset($argv[1])) {
    echo "Older schema ({$argv[1]}) + migrations\n";
    $c = freshDb($server, $dsn, $user, $pass, 'pd_smoke_c');
    importLikeWizard($c, file_get_contents($argv[1]));
    [$status, $changes] = runMigrations($c, $root);
    check(!str_contains($status, 'fout'), "migrations ran without error ($status)");
    echo '    applied: ' . implode('; ', array_filter($changes, fn($x) => str_starts_with($x, 'Added'))) . "\n";
    $after = schemaOf($c);
    $missing = [];
    foreach ($schemaA as $t => $cols) {
        foreach ($cols as $col => $type) {
            if (!isset($after[$t][$col])) $missing[] = "$t.$col";
        }
    }
    check($missing === [], 'upgraded schema has every column of a fresh install' . ($missing ? ': ' . implode(', ', $missing) : ''));
    $server->exec('DROP DATABASE IF EXISTS `pd_smoke_c`');
}

$server->exec('DROP DATABASE IF EXISTS `pd_smoke_a`');
$server->exec('DROP DATABASE IF EXISTS `pd_smoke_b`');

echo $failures ? "\n✗ $failures check(s) failed\n" : "\n✓ database checks passed\n";
exit($failures ? 1 : 0);
