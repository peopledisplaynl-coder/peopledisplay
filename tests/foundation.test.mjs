// tests/foundation.test.mjs
// Project checks that catch the mistakes that cost the most time before:
// version numbers out of step, a schema change in migrations.php that never made it
// into install.sql, two installers with different schemas, secrets in the repository,
// and the deploy script picking up files that must stay off a server.
//
// Run: npm test   (Node only; the PHP syntax check runs when PHP is installed)

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, existsSync, mkdtempSync, rmSync, readdirSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { spawnSync } from 'node:child_process';
import { ROOT, filesForProfile, isExcluded, PROTECTED, DEV_ONLY } from '../scripts/lib/files.mjs';
import { expectedChangelog } from '../scripts/changelog.mjs';

const hasPhp = spawnSync('php', ['-v']).status === 0;

const read = (p) => readFileSync(join(ROOT, p), 'utf8').replace(/\r\n/g, '\n');

// ── Versions ───────────────────────────────────────────────────────────
test('version.json and includes/version.php carry the same version', () => {
  const json = JSON.parse(read('version.json'));
  const php = read('includes/version.php');
  const constant = (name) => php.match(new RegExp(`define\\('${name}',\\s*'([^']+)'\\)`))?.[1];
  assert.match(json.version, /^\d+\.\d+\.\d+$/);
  assert.equal(constant('PD_CURRENT_VERSION'), json.version, 'PD_CURRENT_VERSION ≠ version.json');
  assert.equal(constant('PEOPLEDISPLAY_VERSION'), json.version, 'PEOPLEDISPLAY_VERSION ≠ version.json');
});

test('version.json changelog starts with the current version and has no duplicates', () => {
  const json = JSON.parse(read('version.json'));
  assert.equal(json.changelog[0].version, json.version);
  const versions = json.changelog.map((e) => e.version);
  assert.equal(new Set(versions).size, versions.length, 'duplicate version in changelog');
  for (const e of json.changelog) {
    assert.match(e.date, /^\d{4}-\d{2}-\d{2}$/, `bad date for ${e.version}`);
    assert.ok(e.changes.length > 0, `no changes listed for ${e.version}`);
  }
});

test('CHANGELOG.md is generated from version.json (npm run changelog)', () => {
  assert.equal(read('CHANGELOG.md'), expectedChangelog());
});

test('installer shows the version from includes/version.php, not a hard-coded number', () => {
  for (const f of ['install/index.php', ...[1, 2, 3, 4, 5, 6].map((n) => `install/steps/step${n}.php`)]) {
    if (!existsSync(join(ROOT, f))) continue;
    assert.doesNotMatch(read(f), /PeopleDisplay v\d+\.\d+\.\d+|INSTALLER_VERSION',\s*'\d/, `${f} contains a hard-coded version`);
  }
});

// ── Database schema ────────────────────────────────────────────────────
function tablesIn(sql) {
  const tables = {};
  for (const m of sql.matchAll(/CREATE TABLE(?: IF NOT EXISTS)?\s+`?(\w+)`?\s*\(([\s\S]*?)\)\s*ENGINE/gi)) {
    tables[m[1]] = m[2];
  }
  return tables;
}

test('install wizard uses an exact copy of install.sql (npm run sync-sql)', () => {
  assert.equal(read('install/sql/install.sql'), read('install.sql'));
});

test('install.sql has no semicolon in a comment (the install wizard splits on every ;)', () => {
  const bad = read('install.sql').split('\n').filter((l) => /^\s*--.*;/.test(l));
  assert.deepEqual(bad, [], 'remove the semicolon from these comment lines');
});

test('install.sql table count comment matches its CREATE TABLE statements', () => {
  const sql = read('install.sql');
  const count = Object.keys(tablesIn(sql)).length;
  assert.equal(Number(sql.match(/-- Tables created: (\d+)/)?.[1]), count);
  assert.equal(Number(sql.match(/-- Tables: (\d+)/)?.[1]), count);
});

test('every table and column that migrations.php adds also exists in install.sql', () => {
  // includes/security.php, includes/twofa.php en includes/infoscreen.php maken hun eigen tabellen/kolommen aan (de migraties draaien alleen voor beheerders)
  const migrations = read('includes/migrations.php') + '\n' + read('includes/security.php') + '\n' + read('includes/twofa.php') + '\n' + read('includes/infoscreen.php');
  const tables = tablesIn(read('install.sql'));

  for (const m of migrations.matchAll(/CREATE TABLE IF NOT EXISTS `(\w+)`/g)) {
    assert.ok(tables[m[1]], `table ${m[1]} is created in migrations.php but missing from install.sql`);
  }

  // Column arrays: $empCols → employees, $configCols → config
  const arrays = { empCols: 'employees', configCols: 'config' };
  for (const [variable, table] of Object.entries(arrays)) {
    const block = migrations.match(new RegExp(`\\$${variable}\\s*=\\s*\\[([\\s\\S]*?)\\];`))?.[1];
    assert.ok(block, `$${variable} not found in migrations.php`);
    for (const col of block.matchAll(/'(\w+)'\s*=>/g)) {
      assert.match(tables[table], new RegExp('`' + col[1] + '`'), `${table}.${col[1]} is added in migrations.php but missing from install.sql`);
    }
  }

  // Direct ALTER TABLE ... ADD COLUMN `x`
  for (const m of migrations.matchAll(/ALTER TABLE `(\w+)` ADD COLUMN `(\w+)`/g)) {
    assert.match(tables[m[1]], new RegExp('`' + m[2] + '`'), `${m[1]}.${m[2]} missing from install.sql`);
  }

  // ENUMs that migrations widen must already be complete in install.sql
  for (const m of migrations.matchAll(/ALTER TABLE `(\w+)` MODIFY `(\w+)` ENUM\(([^)]*)\)/g)) {
    const def = tables[m[1]].match(new RegExp('`' + m[2] + '`\\s+enum\\(([^)]*)\\)', 'i'))?.[1];
    assert.ok(def, `${m[1]}.${m[2]} enum not found in install.sql`);
    const norm = (s) => s.replace(/\s/g, '').toLowerCase();
    assert.equal(norm(def), norm(m[3]), `${m[1]}.${m[2]} enum differs between migrations.php and install.sql`);
  }
});

// ── Secrets ────────────────────────────────────────────────────────────
test('no secrets or real config files in anything that can be uploaded', () => {
  const patterns = [
    [/ghp_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{30,}/, 'GitHub token'],
    [/-----BEGIN [A-Z ]*PRIVATE KEY-----/, 'private key'],
    [/sk_live_[A-Za-z0-9]{10,}/, 'live API key'],
  ];
  for (const f of filesForProfile('golden')) {
    if (f.startsWith('tcpdf/') || /\.(png|jpe?g|gif|ico|webp|docx|pdf|zip|ttf|woff2?|z)$/i.test(f)) continue;
    const text = readFileSync(join(ROOT, f), 'latin1');
    for (const [re, what] of patterns) assert.doesNotMatch(text, re, `${what} found in ${f}`);
  }
  for (const f of ['includes/config.json', 'includes/db_config.php', 'admin/db_config.php', 'deploy.config.json']) {
    const tracked = spawnSync('git', ['ls-files', '--error-unmatch', f], { cwd: ROOT }).status === 0;
    assert.ok(!tracked, `${f} must not be in git`);
  }
});

// ── Deploy selection ───────────────────────────────────────────────────
test('deploy never uploads server config, customer data or developer files', () => {
  for (const profile of ['site', 'golden']) {
    const files = filesForProfile(profile);
    for (const f of files) {
      assert.ok(!isExcluded(f, PROTECTED), `${profile}: protected file ${f} selected`);
      assert.ok(!isExcluded(f, DEV_ONLY), `${profile}: developer file ${f} selected`);
    }
  }
  const site = filesForProfile('site');
  for (const f of ['install.php', 'install.sql', 'includes/config.php', '.htaccess']) {
    assert.ok(!site.includes(f), `site deploy must skip ${f}`);
  }
  assert.ok(!site.some((f) => f.startsWith('install/')), 'site deploy must skip the install wizard');
  assert.ok(site.includes('index.php') && site.includes('includes/version.php'));

  const golden = filesForProfile('golden');
  assert.ok(golden.includes('install.sql') && golden.some((f) => f.startsWith('install/')), 'golden master needs the installers');
});

test('installation ZIP for new customers contains the installers and no config or developer files', () => {
  const release = filesForProfile('release');
  for (const f of ['install.php', 'install.sql', 'install/index.php', 'index.php', 'includes/version.php', 'LICENSE']) {
    assert.ok(release.includes(f), `release ZIP must contain ${f}`);
  }
  for (const f of release) {
    assert.ok(!isExcluded(f, PROTECTED) && !isExcluded(f, DEV_ONLY), `release ZIP must not contain ${f}`);
  }
  for (const f of ['includes/config.php', 'config.example.php', 'website/download.php', '.github/workflows/release.yml']) {
    assert.ok(!release.includes(f), `release ZIP must not contain ${f}`);
  }
});

test('release build refuses a tag that does not match version.json', () => {
  const version = JSON.parse(read('version.json')).version;
  const wrong = spawnSync(process.execPath, [join(ROOT, 'scripts', 'build-release.mjs'), '--tag=v0.0.0'], { encoding: 'utf8' });
  assert.notEqual(wrong.status, 0, 'a wrong tag must fail');
  assert.match(wrong.stderr, new RegExp(version.replace(/\./g, '\\.')));
});

// ── Security ───────────────────────────────────────────────────────────
test('no temporary helper scripts, debug scripts or files from the obsolete list ship in the product', () => {
  const files = filesForProfile('golden');
  const bad = files.filter((f) => /(^|\/)(reset_password|[^/]*_debug)\.php$/.test(f));
  assert.deepEqual(bad, [], `temporary or debug scripts in the product: ${bad.join(', ')}`);

  const list = read('includes/obsolete_files.php');
  const obsolete = [...list.matchAll(/^\s*'([^']+\.(?:php|js))',\s*(?:\/\/.*)?$/gm)].map((m) => m[1]);
  assert.ok(obsolete.length > 5, 'could not read the obsolete list');
  const stillThere = obsolete.filter((f) => existsSync(join(ROOT, f)));
  assert.deepEqual(stillThere, [], `files on the obsolete list still exist: ${stillThere.join(', ')}`);
});

test('every API script checks the login, except the few that are public on purpose', () => {
  const PUBLIC_ON_PURPOSE = [
    'api/app-version.php',               // only the version number
    'api/get_employees_by_location.php', // visitor form: names only, no e-mail addresses
    'admin/api/changelog.php',           // public version history
    'api/infoscreen_push.php',           // infoscreen Berichten-API: own key per connection (checked below)
    'api/infoscreen_teams.php',          // Teams outgoing webhook: HMAC signature (checked below)
    'api/screen_pair.php',               // pairing status of this browser's own device cookie only (checked below)
  ];
  const isApi = (f) => /^(api|admin\/api)\/[^/]+\.php$/.test(f);
  const hasCheck = (text) => /requireAuth\(|requireAdmin\(|\$_SESSION\[\s*['"](user_id|role)['"]\s*\]/.test(text);
  const missing = filesForProfile('golden')
    .filter(isApi)
    .filter((f) => !PUBLIC_ON_PURPOSE.includes(f))
    .filter((f) => !hasCheck(read(f)));
  assert.deepEqual(missing, [], `API without login check (add requireAuth(), or list it as public on purpose): ${missing.join(', ')}`);
});

test('email-proxy.php requires a login, POST and the same site', () => {
  const t = read('email-proxy.php');
  assert.match(t, /\$_SESSION\['user_id'\]/, 'email-proxy.php must require a login');
  assert.match(t, /REQUEST_METHOD/, 'email-proxy.php must only accept POST');
  assert.match(t, /HTTP_ORIGIN/, 'email-proxy.php must check the Origin header');
});

test('changing an employee status needs POST from the same site, and app.js no longer changes it through the URL', () => {
  for (const f of ['admin/api/employees_api.php', 'api/update_employee_status.php']) {
    assert.match(read(f), /pd_require_post_same_origin\(\)/, `${f} must call pd_require_post_same_origin()`);
  }
  assert.doesNotMatch(read('app.js'), /action=updatestatus&id=/, 'app.js still changes the status with a GET URL');
  assert.match(read('app.js'), /method:\s*'POST'/, 'app.js should POST the status change');
});

test('get_employees_by_location.php (public) does not return e-mail addresses', () => {
  assert.doesNotMatch(read('api/get_employees_by_location.php'), /^\s*email\b/m);
});

test('BHV print page has no preset example e-mail recipient', () => {
  assert.doesNotMatch(read('bhv-print/bhv-print.html'), /@email\.com/i);
});

test('location list is loaded even when the building menu is absent (own-card mode)', () => {
  const app = read('app.js');
  const start = app.indexOf('async function renderBuildings');
  const body = app.slice(start, start + 6000);
  const setList = body.indexOf('window.__allLocations = [...orderedLocs]');
  const earlyReturn = body.indexOf('if(!menu) return;');
  assert.ok(setList > -1 && earlyReturn > -1, 'renderBuildings structure changed');
  assert.ok(setList < earlyReturn, 'window.__allLocations must be set before the menu check');
});

test('login checks the block list before the password and records every attempt', () => {
  const login = read('login.php');
  assert.match(login, /pd_login_wait_seconds\(/, 'login.php must check for a block before verifying the password');
  assert.match(login, /pd_login_record\(/, 'login.php must record login attempts');
  assert.ok(login.indexOf('pd_login_wait_seconds(') < login.indexOf('password_verify('), 'block check must come before password_verify');
  assert.match(login, /pd_complete_login\(/, 'login.php must finish the login through pd_complete_login');
  assert.match(read('includes/security.php'), /function pd_complete_login[\s\S]*pd_login_start_session\(/, 'pd_complete_login must start the session through pd_login_start_session (new session id)');
  assert.doesNotMatch(login, /pd_login_start_session\(/, 'login.php must not start the session itself: with 2FA the login is only complete after the code');
  assert.doesNotMatch(login, /Onverwachte fout: ' \. \$e->getMessage/, 'login.php must not show internal error messages');
});

test('user management does not write a debug log with the submitted form (passwords)', () => {
  const um = read('admin/users_manage.php');
  assert.doesNotMatch(um, /users_manage_debug/);
  assert.doesNotMatch(um, /json_encode\(\$_POST\)/);
  assert.match(read('includes/obsolete_files.php'), /'users_manage_debug\.log'/, 'old debug log must be removed by the cleanup list');
});

test('every place that sets a password in the app uses the password policy', () => {
  for (const f of ['admin/users_manage.php', 'admin/change_password.php', 'admin/api/change_password.php',
                   'user/profile.php', 'force_password_change.php']) {
    assert.match(read(f), /pd_password_policy_error\(/, `${f} must check the password policy`);
  }
});

test('forced password change is enforced centrally from includes/db.php', () => {
  assert.match(read('includes/db.php'), /pd_enforce_password_change\(/);
  assert.match(read('includes/security.php'), /function pd_enforce_password_change/);
  assert.ok(existsSync(join(ROOT, 'force_password_change.php')), 'force_password_change.php must exist');
  assert.match(read('kiosk_login.php'), /\$_SESSION\['kiosk_login'\] = true/, 'kiosk sessions must be marked so they are exempt');
});

// ── Two-factor authentication (2.3.0) ──────────────────────────────────
test('2FA: login only becomes a session after the code, and the password step does not reset the failure counter', () => {
  const login = read('login.php');
  assert.match(login, /pd_2fa_challenge_needed\(/);
  assert.match(login, /pd_2fa_set_pending\(/);
  assert.ok(login.indexOf('pd_2fa_challenge_needed(') < login.indexOf('= pd_complete_login('), '2FA check must come before the login is completed');
  assert.match(login, /'pw_ok_2fa'/, 'the password step of a 2FA login must not count as a successful login');
  const sec = read('includes/security.php');
  assert.match(sec, /NOT IN \('blocked', 'pw_ok_2fa'\)/, 'the block counter must ignore the password step of a 2FA login');
  const page = read('login_2fa.php');
  assert.match(page, /pd_login_wait_seconds\(/, 'login_2fa.php must check the block list');
  assert.match(page, /pd_2fa_verify_user_code\(/);
  assert.match(page, /'bad_2fa'/, 'wrong codes must be recorded');
  assert.ok(page.indexOf('pd_login_wait_seconds(') < page.indexOf('pd_2fa_verify_user_code('), 'block check before verifying the code');
  assert.doesNotMatch(page, /\$_SESSION\['user_id'\]\s*=/, 'login_2fa.php must not set the user in the session itself');
});

test('2FA: remember-me never bypasses 2FA, and 2FA setup is enforced centrally from includes/db.php', () => {
  assert.match(read('includes/auth.php'), /pd_2fa_challenge_needed\(/, 'remember-me login must check 2FA');
  assert.match(read('includes/db.php'), /pd_enforce_2fa_setup\(/);
  assert.match(read('includes/twofa.php'), /function pd_enforce_2fa_setup/);
  assert.match(read('includes/twofa.php'), /kiosk_login/, 'kiosk sessions must be exempt');
  assert.match(read('includes/twofa.php'), /FROM kiosk_tokens/, 'kiosk/tablet accounts must never be required to use 2FA');
  assert.match(read('twofa_setup.php'), /empty\(\$_SESSION\['user_id'\]\)/, 'twofa_setup.php needs a login');
  assert.match(read('twofa_setup.php'), /pd_2fa_csrf_ok\(\)/, 'twofa_setup.php must check the CSRF token');
  assert.match(read('force_password_change.php'), /pd_post_login_target\(/, 'after a forced password change the user must get the 2FA invitation (same destination as after login)');
  assert.match(read('includes/twofa.php'), /pd_2fa_invited_at/, 'a reminder for 2FA must be limited to once per 24 hours per session');
});

test('2FA: secrets are encrypted, recovery codes are hashed, and the key file stays on the server', () => {
  const t = read('includes/twofa.php');
  assert.match(t, /aes-256-gcm/);
  assert.match(t, /pd_2fa_encrypt\(\$secretB32\)/, 'the secret must be stored encrypted');
  assert.match(t, /pd_2fa_recovery_hash\(\$raw\)/, 'recovery codes must be stored as a hash');
  assert.ok(PROTECTED.includes('data/'), 'data/ (with twofa_key.php) must be protected from deploy');
  assert.ok(PROTECTED.includes('twofa_uit.txt'));
  assert.match(read('.gitignore'), /^\/data\/$/m, 'data/ must be in .gitignore');
  assert.equal(isExcluded('data/twofa_key.php', [...DEV_ONLY, ...PROTECTED]), true, 'the key file must never ship in a ZIP');
});

test('2FA: the setup page works on a phone (open-in-app link, copy key) and verifies the key that was shown', () => {
  const t = read('twofa_setup.php');
  assert.match(t, /href="<\?= \$h\(\$otpauth\) \?>"/, 'phone users need an otpauth:// link to open their authenticator app');
  assert.match(t, /pdCopyKey/, 'phone users need a button to copy the key');
  assert.match(t, /\(pointer: coarse\)/, 'the phone layout must also apply to touch devices');
  assert.match(t, /pd_2fa_setup_token_read\(/, 'the key that was shown (hidden field) must be what the code is checked against');
  assert.match(t, /no-store/, 'the setup page contains a secret and must not be cached');
});

test('2FA: user management can require it per user and per role, and reset it', () => {
  const um = read('admin/users_manage.php');
  for (const needle of ["'bulk_twofa'", "'reset_2fa'", 'twofa_required', 'pd_2fa_disable(']) {
    assert.ok(um.includes(needle), `users_manage.php must contain ${needle}`);
  }
  assert.match(um, /NOT EXISTS \(SELECT 1 FROM kiosk_tokens/, 'bulk 2FA must skip kiosk accounts');
});

test('2FA: TOTP matches the RFC 6238 test vectors, codes work once, secrets round-trip', { skip: hasPhp ? false : 'PHP not installed on this computer' }, () => {
  const keyDir = mkdtempSync(join(tmpdir(), 'pd2fa-'));
  const script = `<?php
    define('DB_PASS','x'); define('DB_NAME','y'); define('DB_USER','z');
    define('PD_2FA_KEY_DIR', ${JSON.stringify(keyDir)});
    require ${JSON.stringify(join(ROOT, 'includes', 'twofa.php'))};
    $secret = pd_base32_encode('12345678901234567890');
    $vec = [59=>'94287082', 1111111109=>'07081804', 1111111111=>'14050471', 1234567890=>'89005924', 2000000000=>'69279037', 20000000000=>'65353130'];
    foreach ($vec as $t=>$exp) { if (pd_totp_code($secret, intdiv($t,30), 8) !== $exp) { echo "RFC fout bij $t"; exit(1); } }
    $s = pd_2fa_generate_secret(); $now = 1700000000; $c = intdiv($now,30);
    if (pd_totp_verify($s, pd_totp_code($s,$c), 0, $now) !== $c) { echo 'goede code geweigerd'; exit(1); }
    if (pd_totp_verify($s, pd_totp_code($s,$c), $c, $now) !== null) { echo 'replay toegestaan'; exit(1); }
    if (pd_totp_verify($s, pd_totp_code($s,$c-2), 0, $now) !== null) { echo 'te oude code toegestaan'; exit(1); }
    if (pd_totp_verify($s, '12345', 0, $now) !== null) { echo 'korte code toegestaan'; exit(1); }
    if (pd_base32_decode($s) === '' || strlen(pd_base32_decode($s)) !== 20) { echo 'base32'; exit(1); }
    $enc = pd_2fa_encrypt($s);
    if (strpos($enc, $s) !== false || pd_2fa_decrypt($enc) !== $s) { echo 'versleuteling'; exit(1); }
    if (pd_2fa_decrypt('v2:AAAA') !== null) { echo 'ontsleutelen van rommel'; exit(1); }
    echo 'OK';`;
  // het sleutelbestand komt in een tijdelijke map, niet in de repository
  const r = spawnSync('php', ['-r', script.replace(/^<\?php/, '')], { encoding: 'utf8', cwd: ROOT });
  const keyCreated = existsSync(join(keyDir, 'twofa_key.php'));
  rmSync(keyDir, { recursive: true, force: true });
  assert.equal(r.stdout.trim(), 'OK', r.stdout + r.stderr);
  assert.ok(keyCreated, 'the key file must be created automatically');
  assert.equal(existsSync(join(ROOT, 'data', 'twofa_key.php')), false, 'the test must not leave a key file in the repository');
});

// ── Infoscherm ─────────────────────────────────────────────────────────
test('infoscreen: feed and weather parsers, URL guard (tests/infoscreen_test.php)', { skip: hasPhp ? false : 'PHP not installed on this computer' }, () => {
  const r = spawnSync('php', [join(ROOT, 'tests', 'infoscreen_test.php')], { encoding: 'utf8', cwd: ROOT });
  assert.equal(r.status, 0, r.stdout + r.stderr);
});

test('infoscreen: the Berichten-API needs a key and the Teams endpoint a valid HMAC signature, both rate-limited', () => {
  const push = read('api/infoscreen_push.php');
  assert.match(push, /pd_is_api_find_key\(\$db, pd_is_api_request_key\(\)\)/);
  assert.match(push, /if \(!\$keyRow\) \{[\s\S]*?401/);
  assert.match(push, /pd_is_api_rate_ok/);
  const teams = read('api/infoscreen_teams.php');
  assert.match(teams, /if \(!pd_is_teams_verify\(\$secret, \$raw, \$auth\)\) \{\s*pd_teams_reply\(401/);
  assert.match(teams, /pd_is_api_rate_ok/);
  const lib = read('includes/infoscreen_api.php');
  assert.match(lib, /hash_equals\(\$expected, \$m\[1\]\)/, 'HMAC compared in constant time');
  assert.match(lib, /hash\('sha256', \$key\)/, 'only the hash of an API key is stored');
  assert.ok(existsSync(join(ROOT, 'api', '.htaccess')), 'api/.htaccess passes the Authorization header to PHP');
});

test('infoscreen: API and pages need a login, the cron script only runs from the command line', () => {
  assert.match(read('api/infoscreen_data.php'), /empty\(\$_SESSION\['user_id'\]\)/);
  assert.match(read('infoscherm.php'), /isset\(\$_SESSION\['user_id'\]\)/);
  // 2.10.0: login + infoscreen rights of this user (no admin role needed, no other admin rights)
  assert.match(read('admin/infoscreen_manage.php'), /requireLogin\(\);[\s\S]*?\$scope = pd_infoscreen_scope\(\$db, \(int\)\$_SESSION\['user_id'\]\);\s*\$isAdminRole[\s\S]*?if \(\$scope === null\)/);
  assert.match(read('admin/infoscreen_manage.php'), /pd_infoscreen_csrf_ok/);
  assert.match(read('cron/cron_infoscreen.php'), /php_sapi_name\(\) !== 'cli'/);
});

test('infoscreen: the slides continue where the screen stopped, or in random order (2.10.1)', () => {
  const page = read('infoscherm.php');
  assert.match(page, /const POS_KEY = CACHE_KEY \+ '_pos'/);
  assert.match(page, /savePos\(item\);/);
  assert.match(page, /s\.slide_order === 'random'/);
});

test('infoscreen: long messages are made smaller to fit, the forms show a character counter', () => {
  assert.match(read('infoscherm.php'), /function fitText\(/);
  assert.match(read('infoscherm.php'), /var\(--fit\)/);
  assert.match(read('admin/infoscreen_manage.php'), /pd_infoscreen_text_counter_js\(\)/);
});

test('infoscreen website source: the preview needs the infoscreen right News and a CSRF token', () => {
  const api = read('admin/api/infoscreen_web_preview.php');
  assert.match(api, /pd_infoscreen_scope_can\(pd_infoscreen_scope\(\$db, \(int\)\$_SESSION\['user_id'\]\), 'news'\)/);
  assert.match(api, /pd_infoscreen_csrf_ok/);
  assert.match(read('includes/infoscreen_web.php'), /pd_infoscreen_http_get\(/); // SSRF-guarded fetch only
  assert.doesNotMatch(read('includes/infoscreen_web.php'), /curl_init|file_get_contents\(\s*\$url/);
});

test('cron: no shared key in the code, every web cron entry checks the installation key', () => {
  const files = ['cron_endpoint.php', 'cron/cleanup_tokens_cron.php', 'cron/daily_reset_cron.php',
    'cron/cron_auto_checkout.php', 'cron/cron_auto_delete.php', 'cron/cron_reset_expired_sub_status.php'];
  for (const f of files) {
    assert.match(read(f), /pd_cron_require_key\(/, `${f} must call pd_cron_require_key()`);
    assert.doesNotMatch(read(f), /INZ8U56BCZ/, `${f} still contains the old shared key`);
  }
  assert.match(read('admin/cron_manage.php'), /requireAdmin\(\);\s*requireAdminFeature\('manage_system_config'\)/);
  assert.match(read('admin/cron_manage.php'), /pd_infoscreen_csrf_ok/);
});

test('infoscreen rights (2.10.0): every action checks the right and the own locations', () => {
  const page = read('admin/infoscreen_manage.php');
  for (const [action, right] of [['save_message', 'messages'], ['toggle_message', 'messages'], ['delete_message', 'messages'],
    ['save_brand', 'branding'], ['save_settings', 'display'], ['save_screens', 'screens'],
    ['create_key', 'connections'], ['save_teams_token', 'connections'], ['new_api_key', 'connections'], ['toggle_key', 'connections'], ['delete_key', 'connections']]) {
    assert.match(page, new RegExp(`case '${action}':[\\s\\S]{0,200}?\\$need\\('${right}'`), `${action} must check the right ${right}`);
  }
  for (const action of ['fetch_source', 'toggle_source', 'delete_source']) {
    assert.match(page, new RegExp(`case '${action}':\\s*\\n\\s*(\\$source = )?\\$loadSource\\(`), `${action} must load the source through the scope check`);
  }
  assert.match(page, /pd_infoscreen_locs_from_post\(\$pickable, \$scope\['all'\]\)/);
  assert.match(page, /isset\(\$allowedScreens\[\(int\)\$userId\]\)/);
  const rights = read('includes/infoscreen_rights.php');
  assert.match(rights, /if \(\$orgWide\) \$rights\[\$k\] = false;/); // Weergave and Koppelingen only with all locations
  assert.match(read('api/infoscreen_data.php'), /pd_infoscreen_scope_sees_screen\(\$scope, \$asLocs\)/);
  assert.match(read('admin/users_manage.php'), /pd_infoscreen_rights_from_post\(\$_POST\)/);
  assert.doesNotMatch(read('admin/users_manage.php'), /'manage_infoscreen'/);
  assert.match(read('infoscherm_berichten.php'), /Location: admin\/infoscreen_manage\.php/);
});

// ── PHP syntax ─────────────────────────────────────────────────────────
test('all PHP files have valid syntax', { skip: hasPhp ? false : 'PHP not installed on this computer' }, () => {
  const r = spawnSync(process.execPath, [join(ROOT, 'scripts', 'lint.mjs')], { encoding: 'utf8' });
  assert.equal(r.status, 0, r.stdout + r.stderr);
});

// ── Manuals ────────────────────────────────────────────────────────────
test('manuals: every screenshot exists, and Dutch and English use the same ones', () => {
  const pairs = [
    ['docs/nl/gebruikershandleiding.md', 'docs/en/user-guide.md'],
    ['docs/nl/beheerdershandleiding.md', 'docs/en/admin-guide.md'],
    ['docs/nl/installatiehandleiding.md', 'docs/en/installation-guide.md'],
    ['docs/nl/redacteurshandleiding.md', 'docs/en/editor-guide.md'],
  ];
  const images = (f) => [...read(f).matchAll(/!\[[^\]]*\]\(\.\.\/images\/([^)]+)\)/g)].map((m) => m[1]);
  for (const [nl, en] of pairs) {
    for (const img of images(nl)) assert.ok(existsSync(join(ROOT, 'docs', 'images', img)), `${nl}: missing docs/images/${img}`);
    assert.deepEqual(images(en), images(nl), `${en} and ${nl} should show the same screenshots in the same order`);
  }
});

test('screens as devices (2.11.0): pairing cookie, device API and management', () => {
  const pair = read('api/screen_pair.php');
  assert.match(pair, /pd_dev_current\(|pd_dev_token_from_cookie\(/, 'screen_pair.php only reads the own device cookie');
  assert.doesNotMatch(pair, /\$_GET\[|\$_POST\[/, 'screen_pair.php takes no input: nobody can ask about another device');
  const dev = read('includes/infoscreen_devices.php');
  assert.match(dev, /hash\('sha256'/, 'device tokens are stored hashed');
  assert.match(dev, /'httponly'\s*=>\s*true/, 'device cookie is httponly');
  const api = read('api/infoscreen_data.php');
  assert.match(api, /pd_dev_active\(\$db\)/, 'the screen data API accepts a paired device');
  assert.match(api, /pd_infoscreen_scope_can\(\$scope, 'screens'\)[\s\S]*sees_screen/, 'device preview needs the right Schermen within the own locations');
  const manage = read('admin/infoscreen_manage.php');
  for (const action of ['pair_device', 'update_device', 'save_devices']) {
    assert.match(manage, new RegExp(`case '${action}':[\\s\\S]{0,200}\\$need\\('screens'`), `${action} needs the right Schermen`);
  }
  assert.match(manage, /\$loadDevice = function[\s\S]*pd_infoscreen_scope_sees_screen/, 'devices outside the own locations cannot be changed');
  assert.ok(existsSync(join(ROOT, 'scherm.php')), 'scherm.php exists');
  assert.match(read('install.sql'), /CREATE TABLE IF NOT EXISTS `infoscreen_devices`/);
});

test('edition (2.11.0): installer choice, SuperAdmin switch, existing installs stay full', () => {
  assert.match(read('includes/migrations.php'), /'edition'\s*=>\s*"VARCHAR\(20\) NOT NULL DEFAULT 'full'/);
  assert.match(read('install.sql'), /`edition`\s+varchar\(20\)\s+NOT NULL DEFAULT 'full'/);
  assert.match(read('install.php'), /name="edition" value="infoscreen"/);
  assert.match(read('install.php'), /UPDATE config SET edition = \?/);
  const cfg = read('admin/config_manage.php');
  assert.match(cfg, /\$isSuperAdmin && pd_infoscreen_csrf_ok/, 'only a SuperAdmin with a valid form token changes the edition');
  for (const f of ['admin/dashboard.php', 'frontpage.php', 'index.php', 'includes/security.php']) {
    assert.match(read(f), /pd_infoscreen_only\(\$db\)/, `${f} knows the edition`);
  }
});

test('media (2.12.0): only unused files are removed, within the user\'s scope, after confirmation', () => {
  const page = read('admin/media_manage.php');
  assert.match(page, /pd_infoscreen_csrf_ok/, 'actions need the form token');
  assert.match(page, /\$byPath = array_column\(\$visible/, 'only files this user may see can be removed');
  assert.match(page, /if \(!\$scope\['settings'\]\)/, 'only the SuperAdmin changes the limits');
  assert.match(page, /confirm\(/, 'removing asks for confirmation');
  const lib = read('includes/media.php');
  assert.match(lib, /function pd_media_delete[\s\S]*?\$item\['removable'\][\s\S]*?pd_media_usage\(\$db\)/, 'checks again that nothing uses the file right before deleting');
  assert.match(lib, /str_contains\(\$path, '\.\.'\)/, 'no path traversal');
  for (const f of ['includes/infoscreen.php', 'includes/infoscreen_branding.php', 'includes/infoscreen_api.php']) {
    assert.match(read(f), /pd_media_check_quota\(/, `${f} checks the storage limit before storing`);
  }
  assert.match(read('user/profile.php'), /finfo\(FILEINFO_MIME_TYPE\)/, 'profile photos are checked by content');
  assert.match(read('user/profile.php'), /pd_media_forget\(/, 'a replaced profile photo is removed');
  assert.match(read('admin/employees_manage.php'), /pd_media_forget\(\$db, dirname\(__DIR__\), \$oldPhoto\)/, 'a replaced staff photo is removed');
  assert.ok(!existsSync(join(ROOT, 'admin/api/upload_profile_photo.php')), 'old profile photo API removed');
  assert.ok(!existsSync(join(ROOT, 'admin/api/delete_profile_photo.php')), 'old profile photo API removed');
  const obsolete = read('includes/obsolete_files.php');
  assert.match(obsolete, /'admin\/api\/delete_profile_photo\.php'/, 'and removed from existing servers');
  assert.match(read('install.sql'), /CREATE TABLE IF NOT EXISTS `media`/);
  assert.match(read('install.sql'), /CREATE TABLE IF NOT EXISTS `media_quotas`/);
});

test('posters, video and schedule (2.13.0)', () => {
  const lib = read('includes/infoscreen.php');
  assert.match(lib, /youtube-nocookie\.com\/embed/, 'YouTube without tracking cookies');
  assert.match(lib, /function pd_infoscreen_store_video[\s\S]*?finfo[\s\S]*?pd_media_check_quota/, 'uploaded videos are checked by content and against the storage limit');
  assert.match(lib, /Require all granted[\s\S]*mp4/, 'the video folder gets its own .htaccess (uploads only allows images)');
  assert.match(read('admin/backup.php'), /BACKUP_ROOT \. '\/uploads\/media'/, 'videos stay out of the backup');
  const api = read('api/infoscreen_data.php');
  assert.match(api, /\$_GET\['msg'\][\s\S]*?pd_infoscreen_scope_can\(\$scopeMsg, 'messages'\)/, 'previewing one message needs the right Berichten');
  assert.match(read('infoscherm.php'), /function onNow\(m\)/, 'the screen checks the schedule itself');
  assert.match(read('install.sql'), /`video_url`\s+varchar\(500\)/);
  assert.match(read('install.sql'), /`time_from`\s+time/);
});

test('playlists, parts per screen, QR code and opening hours (2.14.0)', () => {
  const manage = read('admin/infoscreen_manage.php');
  for (const action of ['save_playlist', 'delete_playlist', 'save_hours']) {
    assert.match(manage, new RegExp(`case '${action}':[\\s\\S]{0,120}\\$need\\('(messages|screens)'`), `${action} needs a right`);
  }
  assert.match(manage, /\$loadPlaylist = function[\s\S]*?\$canItem/, 'a playlist of other locations cannot be changed');
  assert.match(manage, /Only messages this user can see/, 'a playlist only gets messages this user can see');
  assert.match(manage, /\$visiblePlaylistIds/, 'a screen can only be set to a playlist this user can see');
  assert.match(read('admin/users_manage.php'), /infoscreenPlaylist/, 'saving a user keeps the playlist of the screen');
  const lib = read('includes/infoscreen.php');
  assert.match(lib, /TCPDF2DBarcode\(\$url, 'QRCODE,M'\)/, 'QR codes are made on the server');
  assert.match(read('infoscherm.php'), /\^data:image\\\/svg\\\+xml;base64,/, 'the screen only shows a QR image made by the server');
  assert.match(read('infoscherm.php'), /!EMBED && !PREVIEW && !!data && !openNow\(data\.hours\)/, 'the quiet clock never covers the check-in kiosk or a preview');
  for (const t of ['infoscreen_playlists', 'infoscreen_playlist_items', 'infoscreen_hours']) {
    assert.match(read('install.sql'), new RegExp('CREATE TABLE IF NOT EXISTS `' + t + '`'));
  }
});

test('user management: filters never leave an edit row hidden, the edit form handles errors and keeps Save in view', () => {
  const um = read('admin/users_manage.php');
  // Filter via a class on BOTH rows; an inline display:none on the edit row was never reset ("pencil does nothing")
  assert.match(um, /classList\.toggle\('is-filtered'/, 'filters must hide rows with a class on both the user row and its edit row');
  assert.doesNotMatch(um, /editRow\.style\.display/, 'never set an inline display on the edit row: the pencil stops working after a filter');
  assert.match(um, /tr\.is-filtered \{ display: none !important/);
  // Failure while loading the form must be recoverable without reloading the page
  assert.match(um, /async function loadEditForm/);
  assert.match(um, /Opnieuw proberen/);
  assert.match(um, /AbortController/, 'a hanging request must time out');
  // Saved filters are applied at start, and the first sort is ascending
  assert.match(um, /sortTable\('display_name', 'asc'\);\s*applyFilters\(\);/);
  // Compact edit form: the Save bar stays in view; the table must not clip it (no overflow:hidden on the container)
  assert.match(um, /\.edit-header \{\s*position: sticky;/);
  assert.doesNotMatch(um, /\.users-table-container \{[^}]*overflow: hidden/, 'overflow:hidden on the table container breaks the sticky Save bar');
  // Phone layout: cards instead of a table that is wider than the screen
  assert.match(um, /max-width: 800px/);
  assert.match(um, /id="sort-select"/);
  // Text from the database is escaped before it goes into the edit form
  assert.match(um, /value="\$\{esc\(user\.display_name/);
});

test('start-up (2.18.2): one failed request never leaves the screen empty, and the refresh timer always runs', () => {
  const app = readFileSync(join(ROOT, 'app.js'), 'utf8');
  assert.match(app, /function pdInit\(attempt\)/, 'start-up is a function that can be retried');
  assert.match(app, /const retryDelays = \[1500, 4000, 10000\]/, 'start-up is retried a few times');
  assert.match(app, /pdInit\(0\);/, 'start-up is started');
  assert.match(app, /function pdStartAutoRefresh\(\)/, 'one place starts the 30-second refresh');
  assert.ok((app.match(/pdStartAutoRefresh\(\);/g) || []).length >= 2, 'refresh starts after success and after a failed start-up');
  assert.doesNotMatch(app, /setInterval\(\(\) => \{\s*console\.log\('🔄 Auto-refreshing employees\.\.\.'\);\s*fetchEmployees\(\);\s*\}, 30000\);\s*\}\);\s*\}\)/, 'the refresh timer is no longer only inside the success path');
  assert.match(app, /resume without user features/, 'resuming a page that never finished starting reloads it');
  assert.match(app, /Gegevens worden geladen/, 'an empty list says it is loading');
});

test('start-up (2.18.3): requests have a time limit, the list is checked by a watchdog, and there is a diagnostic log', () => {
  const app = readFileSync(join(ROOT, 'app.js'), 'utf8');
  assert.match(app, /function pdFetch\(url, opts, ms\)/, 'fetch with a time limit exists');
  for (const piece of ['get-user-features.php\', {}', 'get-config.php", {}', 'action=getemployees", { cache: "no-store" }', 'get_locations_ordered.php\', {}', 'get_sorted_filters.php\', {}']) {
    assert.ok(app.includes('pdFetch(') && new RegExp('pdFetch\\([^\\n]*' + piece.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).test(app), 'start-up request uses pdFetch: ' + piece);
  }
  assert.match(app, /function pdWatchdog\(\)/, 'watchdog for an empty list');
  assert.match(app, /lijst bleef leeg na/, 'watchdog reloads once when the list stays empty');
  assert.match(app, /const pdLog = \(function\(\)/, 'diagnostic log');
  assert.match(app, /pdDiagPanel/, 'diagnostic panel (five taps on the footer text)');
});

// ── Sessiecookie (2.18.4) ──────────────────────────────────────────────
test('session cookie (2.18.4): no Domain attribute, refreshed after the remember-me login, get-config.php loads db.php before its login check', () => {
  const db = read('includes/db.php');
  assert.ok(!/'domain'\s*=>\s*explode/.test(db.replace(/'domain'\s*=>\s*\$pdHostC/g, '')), 'db.php must not set the session cookie with a Domain attribute');
  const iLogin = db.indexOf('pd_try_remember_me_login($db);');
  const iRefresh = db.indexOf("setcookie(session_name(), session_id()");
  assert.ok(iLogin > 0 && iRefresh > iLogin, 'the cookie refresh must come after the remember-me login');
  assert.ok(db.includes("'pd_sc'"), 'the legacy Domain cookie must be cleaned once (marker pd_sc)');
  const cfg = read('admin/get-config.php');
  assert.ok(cfg.indexOf("includes/db.php") > 0 && cfg.indexOf("includes/db.php") < cfg.indexOf("$_SESSION['user_id']"), 'get-config.php: db.php before the login check');
});

// ── Sessie op één plek (2.18.5) ────────────────────────────────────────
test('session start (2.18.5): scripts use pd_session_start(), db.php loads before the login check, the app handles an invalid session', () => {
  assert.ok(existsSync(join(ROOT, 'includes/session_boot.php')), 'includes/session_boot.php ontbreekt');
  const boot = read('includes/session_boot.php');
  assert.ok(!/'domain'/.test(boot), 'session_boot.php must not set a Domain attribute');
  assert.ok(/'httponly'\s*=>\s*true/.test(boot) && /'samesite'\s*=>\s*'Lax'/.test(boot), 'cookie must be HttpOnly + SameSite=Lax');
  // scripts that must log in again with "Blijf ingelogd" before they check the session
  for (const f of ['admin/get-config.php', 'api/check_session.php', 'api/heartbeat.php', 'api/get_user_presentation.php',
                   'admin/api/afdelingen_api.php', 'admin/feature_keys_manage.php']) {
    const s = read(f);
    const iDb = s.indexOf('includes/db.php');
    const iAuth = s.indexOf("$_SESSION['user_id']");
    assert.ok(iDb > 0 && (iAuth < 0 || iDb < iAuth), `${f}: db.php must load before the login check`);
    assert.ok(!/^\s*session_start\(\);/m.test(s), `${f}: use pd_session_start()`);
  }
  assert.ok(!/^\s*session_start\(\);/m.test(read('index.php')), 'index.php: use pd_session_start()');
  const app = read('app.js');
  assert.ok(app.includes('sessie niet geldig'), 'app.js: invalid session handled');
  assert.ok(app.includes('Gegevens worden geladen/.test'), 'app.js: watchdog sees the loading message as empty');
});

// ── Alleen infoscherm per gebruiker (2.19.0) ───────────────────────────
test('only infoscreen per user (2.19.0): helper, guarded pages and APIs, form, save', () => {
  const ed = read('includes/edition.php');
  assert.ok(ed.includes('function pd_user_only_infoscreen') && ed.includes('function pd_block_if_only_infoscreen'), 'helpers ontbreken');
  assert.ok(/\$row\['role'\]\s*===\s*'user'/.test(ed), 'only for the role user');
  for (const f of ['index.php', 'overzicht.php', 'scan.php', 'inuitbord.php']) {
    assert.ok(read(f).includes('pd_block_if_only_infoscreen($db);'), `${f}: guard ontbreekt`);
  }
  for (const f of ['admin/api/employees_api.php', 'admin/api/inuitbord-api.php',
                   'api/get_all_employees.php', 'api/get_employee.php', 'api/update_employee_status.php', 'api/update_sub_status_until.php']) {
    assert.ok(read(f).includes('pd_block_if_only_infoscreen($db, true);'), `${f}: JSON-guard ontbreekt`);
  }
  assert.ok(read('includes/security.php').includes('pd_user_only_infoscreen($db, $userId)'), 'login target');
  assert.ok(read('frontpage.php').includes('pd_user_only_infoscreen($db'), 'frontpage hides tiles');
  const um = read('admin/users_manage.php');
  assert.ok(um.includes("name=\"only_infoscreen\"") && um.includes("'onlyInfoscreen' => $onlyInfoscreen"), 'users_manage: form + save');
});

// ── Badge generator (2.20.0) ─────────────────────────────────────────────
test('badges: PDF tests (tests/badge_pdf_test.php)', { skip: hasPhp ? false : 'PHP not installed on this computer' }, () => {
  const r = spawnSync('php', [join(ROOT, 'tests', 'badge_pdf_test.php')], { encoding: 'utf8', cwd: ROOT });
  assert.equal(r.status, 0, r.stdout + r.stderr);
});

test('badges: one design in the browser and the PDF, no external scripts, API needs the right and a same-origin POST', () => {
  const php = read('includes/badge_pdf.php');
  const js = read('admin/badge_render.js');
  // Same measurements on both sides
  assert.match(js, /var W = 85\.6, H = 54;/);
  assert.match(php, /const PD_BADGE_W = 85\.6;/);
  assert.match(php, /const PD_BADGE_H = 54\.0;/);
  assert.match(js, /FOOTER_Y = 39;/);
  assert.match(php, /const PD_BADGE_FOOTER_Y = 39\.0;/);
  for (const [tpl, hex] of [['professional', '#4C63D2'], ['colorful', '#E0509A'], ['minimalist', '#111111'], ['emergency', '#DC2626']]) {
    assert.ok(js.includes(`${tpl}: '${hex}'`), `browser: default accent of ${tpl}`);
    assert.ok(php.includes(`'${tpl}'     => '${hex}'`) || php.includes(`'${tpl}'    => '${hex}'`) || php.includes(`'${tpl}' => '${hex}'`)
      || new RegExp(`'${tpl}'\\s*=>\\s*'${hex}'`).test(php), `PDF: default accent of ${tpl}`);
  }
  // The page loads its scripts from this server, not from a CDN
  const page = read('admin/badges_generate.php');
  assert.ok(!/<(?:script|link)[^>]*https?:\/\//i.test(page) && !/fetch\(['"`]https?:/.test(page), 'badges_generate.php must not load anything from another server');
  for (const f of ['qrcode-generator.js', 'JsBarcode.code128.min.js', 'jszip.min.js']) {
    assert.ok(page.includes(`vendor/${f}`) && existsSync(join(ROOT, 'admin', 'vendor', f)), `vendor/${f}`);
  }
  assert.ok(existsSync(join(ROOT, 'admin/vendor/LICENSES.txt')), 'licence notes for the vendored scripts');
  assert.ok(page.includes("requireAdminFeature('manage_badges')") && page.includes('pd_infoscreen_only($db)'), 'page: right and edition');
  assert.ok(page.includes('JSON_HEX_TAG'), 'employee data in the page is embedded safely');
  // The API
  const api = read('api/generate_badges.php');
  assert.ok(api.includes('pd_require_post_same_origin()'), 'API: POST from this site only');
  assert.ok(api.includes("hasAdminFeature('manage_badges')") && api.includes('pd_infoscreen_only($db)'), 'API: right and edition');
  assert.ok(api.includes('PD_BADGE_MAX'), 'API: limit on the number of badges');
  assert.ok(!/badge_generation\.log|file_put_contents/.test(api), 'API writes no log or logo files in a web folder');
  // The old page and API are gone and removed from servers
  const obsolete = read('includes/obsolete_files.php');
  for (const f of ['admin/badges_manage.php', 'api/generate_badge_png.php', 'api/badge_generation.log']) {
    assert.ok(obsolete.includes(`'${f}'`), `${f} on the obsolete list`);
  }
  assert.ok(!existsSync(join(ROOT, 'admin/badges_manage.php')) && !existsSync(join(ROOT, 'api/generate_badge_png.php')), 'old files deleted');
  assert.ok(!read('docs/tools/screenshots.mjs').includes('badges_manage.php'), 'screenshot of the real page');
});

test('audit log (2.20.0): employee_audit has created_at, so no script inserts a changed_at column (badge scan failed on it)', () => {
  const install = read('install.sql');
  const table = install.match(/CREATE TABLE IF NOT EXISTS `employee_audit` \(([\s\S]*?)\) ENGINE/)[1];
  assert.ok(table.includes('`created_at`') && !table.includes('`changed_at`'));
  for (const f of ['api/process_scan.php', 'admin/api/bulk_actions_api.php', 'admin/api/force_logout_user.php', 'cron_endpoint.php', 'cron/daily_reset_cron.php', 'admin/api/inuitbord-api.php']) {
    const src = read(f);
    for (const m of src.matchAll(/INSERT INTO employee_audit[\s\S]*?VALUES/g)) {
      assert.ok(!m[0].includes('changed_at'), `${f} writes a column that does not exist (changed_at)`);
    }
  }
});

test('visitors (2.21.0): PHP tests (tests/visitor_test.php)', { skip: hasPhp ? false : 'PHP not installed on this computer' }, () => {
  const r = spawnSync('php', ['tests/visitor_test.php'], { cwd: ROOT, encoding: 'utf8' });
  assert.equal(r.status, 0, (r.stdout || '') + (r.stderr || ''));
});

test('visitors (2.21.0): one set of rules, no invalid status, tidy API, safe public pages', () => {
  const sql = read('install.sql');
  assert.match(sql, /`status`\s+enum\('AANGEMELD','BINNEN','VERTROKKEN','GEANNULEERD'\)/);
  const emailLog = sql.match(/CREATE TABLE IF NOT EXISTS `email_log` \(([\s\S]*?)\) ENGINE/)[1];

  // Every status written to visitors is one the column knows (bulk "Bezoekers Reset" wrote 'UIT' until 2.21.0)
  const files = ['api/visitor_checkin.php', 'api/visitor_checkout.php', 'visitor_checkin.php', 'visitor_checkout.php',
    'admin/api/bulk_actions_api.php', 'cron/cron_auto_checkout.php', 'admin/visitors_manage.php'];
  for (const f of files) {
    for (const m of read(f).matchAll(/UPDATE visitors[\s\S]*?SET status = '([A-Z]+)'/g)) {
      assert.ok(['AANGEMELD', 'BINNEN', 'VERTROKKEN', 'GEANNULEERD'].includes(m[1]), `${f} writes visitors.status = ${m[1]}`);
    }
  }

  // Check-in and check-out record the time, and the public pages use the shared rules
  assert.match(read('visitor_checkin.php'), /checked_in_at = NOW\(\)/);
  assert.match(read('visitor_checkout.php'), /checked_out_at = NOW\(\)/);
  assert.match(read('cron/cron_auto_checkout.php'), /checked_out_at = NOW\(\)/);
  assert.match(read('visitor_checkin.php'), /pd_visitor_checkin_state\(/);
  assert.match(read('visitor_register.php'), /pd_visitor_validate_registration\(/);
  assert.match(read('visitor_register.php'), /pd_visitor_throttle\(/);

  // Check-out through the link changes nothing on a plain GET (link scanners open mail links)
  const out = read('visitor_checkout.php');
  assert.match(out, /REQUEST_METHOD'\] === 'POST'/);
  assert.match(out, /<form method="POST">/);

  // The two screen APIs: same-site POST only, login, feature, no wildcard CORS, no database text in the answer
  for (const f of ['api/visitor_checkin.php', 'api/visitor_checkout.php']) {
    const t = read(f);
    assert.match(t, /pd_require_post_same_origin\(\)/, f);
    assert.match(t, /pd_visitor_available\(/, f);
    assert.doesNotMatch(t, /Access-Control-Allow-Origin/, f);
    const unexpected = t.slice(t.lastIndexOf('catch (Throwable'));   // anything but our own checks (InvalidArgumentException)
    assert.doesNotMatch(unexpected, /'error'\s*=>\s*\$e->getMessage\(\)/, `${f} must not hand exception text to the browser`);
  }

  // Retention is counted from the visit, not from the registration
  const del = read('cron/cron_auto_delete.php');
  assert.match(del, /GREATEST\(DATE\(bezoek_datum\)/);
  assert.doesNotMatch(del, /DELETE FROM visitors\s+WHERE created_at/);

  // The fallback address from Bezoeker Emails is really used
  assert.match(read('includes/email_helper.php'), /visitor_notification_fallback_email/);

  // email_log: the INSERT only names columns the table has, and no message text is kept
  const ins = read('includes/email_functions.php').match(/INSERT INTO email_log\s*\(([^)]*)\)/)[1];
  for (const col of ins.split(',').map((c) => c.trim())) {
    assert.ok(emailLog.includes('`' + col + '`'), `email_log has no column ${col}`);
  }

  // The admin page: CSRF code, no exception text, nothing hidden by the Alleen-infoscherm edition
  const adm = read('admin/visitors_manage.php');
  assert.match(adm, /pd_visitor_csrf_ok\(/);
  assert.match(adm, /pd_infoscreen_only\(/);

  // The public employee list no longer writes, and does not hide people in a meeting (OVERLEG)
  const emp = read('api/get_employees_by_location.php');
  assert.doesNotMatch(emp, /UPDATE employees/);
  assert.doesNotMatch(emp, /status IN \('IN', 'OUT'\)/);

  // app.js does not read "YYYY-MM-DD HH:MM:SS" with new Date() (Invalid Date on iPad/iPhone)
  assert.doesNotMatch(read('app.js'), /new Date\(visitor\.checked_in_at\)/);

  // Mail subjects are one line and MIME-encoded
  const mail = read('includes/email_functions.php');
  assert.match(mail, /mb_encode_mimeheader\(/);
});

test('visitors (2.21.1): mail buttons, multi-day notice, own organisation in the privacy statement', () => {
  // The four privacy columns exist in both install scripts and in the migration, under the same names
  const cols = ['privacy_org_name', 'privacy_org_address', 'privacy_contact_email', 'privacy_contact_phone'];
  for (const f of ['install.sql', 'install/sql/install.sql', 'includes/migrations.php', 'admin/visitor_email_config.php']) {
    for (const c of cols) assert.ok(read(f).includes(c), `${f} lacks ${c}`);
  }
  // privacy.php shows the organisation's own details and no example data
  const priv = read('privacy.php');
  assert.doesNotMatch(priv, /uwbedrijf|123 4567/);
  assert.match(priv, /pd_visitor_org\(/);
  assert.match(priv, /PeopleDisplay is alleen de software/);
  // The mails to visitors have a button and a text version, and say what multi-day means
  const mail = read('includes/email_helper.php');
  assert.match(mail, /pd_email_send_visitor\(/);
  assert.doesNotMatch(mail, /Klik op deze link/);
  assert.match(mail, /Uw bezoek duurt meerdere dagen/);
  assert.match(read('includes/email_functions.php'), /multipart\/alternative/);
  assert.match(read('includes/email_functions.php'), /AltBody/);
  // The pages after checking in and out explain the multi-day rule
  assert.match(read('visitor_checkin.php'), /Bezoek over meerdere dagen/);
  assert.match(read('visitor_checkout.php'), /Bezoek over meerdere dagen/);
  assert.match(read('visitor_register.php'), /elke dag opnieuw/);
});

// ── WiFi check-in (2.22.0) ──────────────────────────────────────────────
test('wifi (2.22.0): PHP tests (tests/wifi_test.php)', { skip: hasPhp ? false : 'PHP not installed on this computer' }, () => {
  const r = spawnSync('php', ['tests/wifi_test.php'], { cwd: ROOT, encoding: 'utf8' });
  assert.equal(r.status, 0, (r.stdout || '') + (r.stderr || ''));
});

test('wifi (2.22.0): the server decides the IP address and the location, not the phone', () => {
  const check = read('api/check_location_by_ip.php');
  assert.match(check, /requireAuth\(/, 'check_location_by_ip.php must require a login');
  assert.match(check, /pd_wifi_client_ip\(\)/, 'the IP address must come from the server');
  assert.doesNotMatch(check, /\$_(GET|POST|REQUEST)\[\s*['"]ip['"]\s*\]/, 'the IP address must not be taken from the request');
  const js = read('wifi-auto-checkin.js');
  assert.doesNotMatch(js, /ipify/i, 'no public IP lookup through a third party');
  assert.doesNotMatch(js, /check_location_by_ip\.php\?ip=/, 'the phone must not send an IP address');
});

test('wifi (2.22.0): check-in and check-out are validated on the server', () => {
  const t = read('api/update_employee_status.php');
  assert.match(t, /pd_require_post_same_origin\(\)/);
  assert.match(t, /requireAuth\(/);
  assert.match(t, /not_on_location/, 'checking in must require a matching location');
  assert.match(t, /pd_wifi_find_locations\(/, 'the location must be found on the server');
  assert.match(t, /sub_status\s*=\s*NULL/, 'a check-in/check-out must clear the sub status like the normal buttons');
  assert.match(t, /COALESCE\(home_locatie/, 'checking out returns to the home location');
  assert.doesNotMatch(t, /json_encode\([^;]*getMessage\(\)/, 'no database text in the answer');
});

test('wifi (2.22.0): get_employee.php only reads', () => {
  const t = read('api/get_employee.php');
  assert.doesNotMatch(t, /\bUPDATE\s+employees\b/i, 'get_employee.php must not write to the database');
  assert.doesNotMatch(t, /resetExpiredSubStatuses/);
});

test('wifi (2.22.0): locations are validated on the server', () => {
  const t = read('admin/locations_manage.php');
  assert.match(t, /pd_require_post_same_origin\(\)/);
  assert.match(t, /pd_loc_ip_fields\(/);
  assert.doesNotMatch(t, /test_ip/, 'the old test button is gone, the page shows your IP address instead');
});

test('wifi (2.22.0): the app has no test or mock code and builds popups without HTML strings', () => {
  const js = read('wifi-auto-checkin.js');
  assert.doesNotMatch(js, /mockEmployee/);
  assert.doesNotMatch(js, /\bTEST\b|testCheckIn|testGrace/);
  assert.doesNotMatch(js, /innerHTML/, 'names must go in with textContent');
  assert.match(js, /PD_LINKED_EMPLOYEE_ID/, 'accounts linked in the admin must work too');
  assert.match(js, /AbortController/, 'a request must have a time limit');
});

// ── Audit log and online users (2.23.0) ─────────────────────────────────
test('audit (2.23.0): PHP tests (tests/audit_test.php)', { skip: hasPhp ? false : 'PHP not installed on this computer' }, () => {
  const r = spawnSync('php', ['tests/audit_test.php'], { cwd: ROOT, encoding: 'utf8' });
  assert.equal(r.status, 0, (r.stdout || '') + (r.stderr || ''));
});

test('audit (2.23.0): every place that changes people, users, locations or departments writes to the audit log', () => {
  const need = {
    'admin/api/employees_api.php': /pd_audit_status_change\(/,
    'api/update_employee_status.php': /pd_audit\(/,
    'api/update_sub_status_until.php': /pd_audit_status_change\(/,
    'admin/employees_manage.php': /pd_audit\(\$db, \$employee_id, 'INSERT'[\s\S]*pd_audit_diff\(/,
    'admin/api/import_employees_csv.php': /pd_audit\(/,
    'admin/users_manage.php': /pd_audit\(\$db, 'USER_' \. \(int\)\$db->lastInsertId\(\), 'INSERT'[\s\S]*'DELETE', 'gebruiker'/,
    'admin/locations_manage.php': /'INSERT', 'locatie'[\s\S]*pd_audit_diff[\s\S]*'DELETE', 'locatie'/,
    'admin/afdelingen_manage.php': /'INSERT', 'afdeling'[\s\S]*'UPDATE', 'naam'[\s\S]*'DELETE', 'afdeling'/,
    'admin/api/force_logout_user.php': /'FORCE_LOGOUT'/,
    'includes/security.php': /pd_audit\(\$db, 'USER_' \. \$userId, 'UPDATE', 'wachtwoord'/,
  };
  for (const [file, re] of Object.entries(need)) assert.match(read(file), re, `${file} must write to the audit log`);
});

test('audit (2.23.0): wifi check-in logs who did it, and the log is cleaned up', () => {
  assert.doesNotMatch(read('api/update_employee_status.php'), /INSERT INTO employee_audit/, 'use pd_audit() so changed_by is the logged-in user');
  const h = read('includes/audit_helper.php');
  assert.match(h, /PD_AUDIT_KEEP_STATUS_DAYS', 90/);
  assert.match(h, /PD_AUDIT_KEEP_OTHER_DAYS', 730/);
  assert.match(read('cron/cron_auto_delete.php'), /pd_audit_purge\(/, 'the daily cron cleans up the audit log');
  assert.match(read('includes/migrations.php'), /old_value = \?/, 'the migration row is logged once per version, not on every dashboard visit');
});

test('audit (2.23.0): the audit page shows names, source and can export', () => {
  const t = read('admin/audit_log.php');
  assert.match(t, /requireAdminFeature\('view_audit_log'\)/);
  assert.match(t, /USER_\(\\d\+\)/, 'USER_<id> must be shown with the name of the user');
  assert.match(t, /export'\] \?\? ''\) === 'csv'/, 'CSV export');
  assert.match(t, /'=\+-@'/, 'CSV export must neutralise spreadsheet formulas');
  assert.doesNotMatch(t, /Employee Audit Log/, 'Dutch title');
});

test('online users (2.23.0): IP address only from REMOTE_ADDR, output escaped, nobody logged out by looking at the list', () => {
  for (const f of ['includes/session_tracker.php', 'api/heartbeat.php']) {
    const t = read(f);
    assert.doesNotMatch(t, /HTTP_X_FORWARDED_FOR|HTTP_CLIENT_IP/, `${f} must not trust IP headers the visitor can set`);
    assert.match(t, /REMOTE_ADDR/);
  }
  const hb = read('api/heartbeat.php');
  const dup = hb.slice(hb.indexOf('ON DUPLICATE KEY UPDATE'));
  assert.doesNotMatch(dup.slice(0, 300), /(^|\n)\s*is_active\s*=\s*1/, 'the heartbeat must not make a logged-out session active again');
  assert.doesNotMatch(hb, /getMessage\(\)\s*\]/, 'no error text in the heartbeat answer');
  const tr = read('includes/session_tracker.php');
  assert.doesNotMatch(tr.slice(tr.indexOf('function cleanupExpiredSessions')).slice(0, 700), /SET is_active = 0/, 'cleaning up must not log people out');
  const page = read('admin/online_users.php');
  assert.match(page, /requireAdminFeature\('manage_users'\)/);
  assert.doesNotMatch(page, /onclick="forceLogout/, 'no onclick with text from the database');
  assert.match(page, /escapeHtml\(session\.ip_address\)/);
  assert.match(page, /escapeHtml\(session\.browser\)/);
  assert.match(read('api/check_session_status.php') + read('includes/logout_checker.php'), /is_active/);
});

test('online users (2.23.0): forcing a logout needs POST from the same site, the right to manage users and a role not above your own', () => {
  const t = read('admin/api/force_logout_user.php');
  assert.match(t, /pd_require_post_same_origin\(\)/);
  assert.match(t, /hasAdminFeature\('manage_users'\)/);
  assert.match(t, /pd_role_rank\(/);
  assert.match(read('admin/api/get_online_users.php'), /hasAdminFeature\('manage_users'\)/);
  assert.match(read('admin/dashboard.php'), /if \(\$canManageUsers\): \?>\s*<a href="online_users\.php"/);
});

test('users (2.23.0): deleting a user is a POST from the same site, never a link', () => {
  const t = read('admin/users_manage.php');
  assert.doesNotMatch(t, /\$_GET\['action'\] === 'delete_user'/, 'delete_user must not work with a GET link');
  assert.match(t, /\$_POST\['action'\] \?\? ''\) === 'delete_user'[\s\S]*pd_require_post_same_origin\(\)/);
  assert.doesNotMatch(t, /\?action=delete_user&user_id=/);
});

// ── 2.23.1: toegangscontrole ─────────────────────────────────────────────────

const allPhp = () => filesForProfile('golden').filter((f) => f.endsWith('.php') && !/^(tcpdf|node_modules|admin\/vendor)\//.test(f));

test('access (2.23.1): requireAdmin() exists exactly once, in admin/auth_helper.php (a second version that only returned false made admin pages public)', () => {
  const defs = allPhp().filter((f) => /function\s+requireAdmin\s*\(/.test(read(f)));
  assert.deepEqual(defs, ['admin/auth_helper.php']);
  const body = read('admin/auth_helper.php');
  const fn = body.slice(body.indexOf('function requireAdmin'), body.indexOf('function requireSuperAdmin'));
  assert.match(fn, /requireLogin\(\)/);
  assert.match(fn, /pd_auth_deny\(403/);
  assert.match(body, /function pd_auth_deny/);
});

test('access (2.23.1): every file that calls requireAdmin() loads admin/auth_helper.php, and the admin APIs answer JSON, not a redirect', () => {
  for (const f of allPhp()) {
    const s = read(f);
    if (!/^\s*requireAdmin\(\);/m.test(s)) continue;
    if (f === 'admin/auth_helper.php') continue;
    assert.match(s, /auth_helper\.php/, `${f} calls requireAdmin() without loading auth_helper.php`);
  }
  assert.match(read('admin/auth_helper.php'), /strpos\(\$script, '\/api\/'\) !== false/);
});

test('access (2.23.1): the admin heartbeat uses REMOTE_ADDR only and never makes a logged-out session active again', () => {
  const s = read('admin/auth_helper.php');
  assert.doesNotMatch(s, /HTTP_X_FORWARDED_FOR/);
  const dup = s.slice(s.indexOf('ON DUPLICATE KEY UPDATE'), s.indexOf('ON DUPLICATE KEY UPDATE') + 260);
  assert.doesNotMatch(dup, /is_active\s*=\s*1\s*"/);
  assert.match(dup, /IF\(is_active = 1/);
});

test('access (2.23.1): dead and unprotected files are gone and are removed from existing servers', () => {
  const gone = ['admin/api/check_button_names_api.php', 'admin/api/save_user_button_names.php', 'admin/api/save_locations_order.php',
    'admin/api/user_delete.php', 'admin/api/users_create.php', 'admin/api/users_delete.php', 'admin/api/users_password.php',
    'admin/api/users_update.php', 'admin/api/employee_add.php', 'admin/api/employee_delete.php', 'admin/api/employee_update.php',
    'admin/api/update_status.php', 'admin/create-backup.php', 'admin/delete-backup.php', 'admin/restore-backup.php',
    'admin/list-backups.php', 'admin/backup-download.php', 'admin/download-al-backups.php', 'admin/config.php',
    'admin/employees_edit.php', 'admin/employees_delete.php'];
  const obsolete = read('includes/obsolete_files.php');
  for (const f of gone) {
    assert.ok(!existsSync(join(ROOT, f)), `${f} must be removed from the product`);
    assert.ok(obsolete.includes(`'${f}'`), `${f} must be on the obsolete list`);
  }
  assert.match(obsolete, /PD_OBSOLETE_FILES_VERSION = '2\.24\.2'/, 'the version of the list must change, or servers will not run the cleanup again');
});

test('access (2.23.1): nothing changes data with a GET link: group delete and license deactivation are POST from the same site', () => {
  const um = read('admin/users_manage.php');
  assert.doesNotMatch(um, /\$_GET\['action'\] === 'delete_group'/);
  assert.match(um, /\$_POST\['action'\] \?\? ''\) === 'delete_group'[\s\S]*pd_require_post_same_origin\(\)/);
  assert.doesNotMatch(um, /fetch\(`\?action=delete_group/);
  const lic = read('activate_license.php');
  assert.doesNotMatch(lic, /\$_GET\['action'\] === 'deactivate'/);
  assert.doesNotMatch(lic, /href="activate_license\.php\?action=deactivate"/);
  assert.match(lic, /\$_POST\['action'\] \?\? ''\) === 'deactivate'/);
  assert.match(lic, /in_array\(\$_SESSION\['role'\] \?\? '', \['admin', 'superadmin'\]/);
  assert.match(read('admin/api/kiosk_token_actions.php'), /pd_require_post_same_origin\(\)/);
  assert.match(read('api/update_sub_status_until.php'), /pd_require_post_same_origin\(\)/);
  const bulk = read('admin/api/bulk_actions_api.php');
  assert.match(bulk, /hasAdminFeature\('manage_bulk_actions'\)/);
  assert.match(bulk, /pd_require_post_same_origin\(\)/);
});

test('errors (2.23.1): no endpoint sends the text of an exception to the visitor; pd_public_error() keeps database details in the log', () => {
  const env = read('includes/environment.php');
  assert.match(env, /function pd_public_error\(Throwable \$e/);
  assert.match(env, /instanceof PDOException/);
  const skip = new Set(['cron_endpoint.php', 'includes/db.php', 'admin/api/infoscreen_web_preview.php', 'api/infoscreen_push.php']);
  const bad = [];
  for (const f of allPhp()) {
    if (skip.has(f) || /^(cron\/|install|restore|includes\/(email|session_tracker|obsolete|wifi|audit|security|migrations))/.test(f) || f === 'install.php' || f === 'restore.php') continue;
    read(f).split('\n').forEach((line, i) => {
      if (/getMessage\(\)/.test(line) && !/error_log|logEmail|pd_audit|^\s*(\/\/|\*)/.test(line) && /(echo|json_encode|'error'|'message'|\$error|\$message|\$errors)/.test(line)) {
        bad.push(`${f}:${i + 1}`);
      }
    });
  }
  assert.deepEqual(bad, [], `these lines still show an exception text: ${bad.join(', ')}`);
  assert.doesNotMatch(read('admin/users_manage.php'), /'debug' => \[/, 'no debug block in the answer of save_user');
});

// ── 2.23.2: rechten van Medewerker Beheerder en Gebruiker Beheerder ──────────

test('roles (2.23.2): Medewerker Beheerder and Gebruiker Beheerder only get what the manual says, not "everything" because no rights are stored', () => {
  const a = read('admin/auth_helper.php');
  const fn = a.slice(a.indexOf('function hasAdminFeature'), a.indexOf('function requireAdminFeature'));
  assert.match(fn, /\$role === 'employee_manager'\) return in_array\(\$feature, \['manage_badges', 'manage_bulk_actions'\]/);
  assert.match(fn, /\$role === 'user_manager'\) return in_array\(\$feature, \['manage_badges', 'manage_bulk_actions', 'manage_users'\]/);
  assert.match(fn, /if \(\$role !== 'admin'\) return false;/);
  assert.match(fn, /fail closed/);
  assert.match(a, /function pd_can_manage_role/);
  assert.equal((a.match(/function pd_role_rank/g) || []).length, 1);
  assert.ok(!/function pd_role_rank/.test(read('admin/api/force_logout_user.php')), 'one definition of pd_role_rank');
});

test('roles (2.23.2): you cannot create, change, delete or reset 2FA for a user above your own role, and cannot give a role above your own', () => {
  const um = read('admin/users_manage.php');
  assert.ok((um.match(/pd_can_manage_role\(\$currentRole/g) || []).length >= 6, 'save, create, reset 2FA, delete and both bulk actions');
  assert.doesNotMatch(um, /!\$isSuperAdmin && \$(targetUser\['role'\]|role) === 'superadmin'/, 'the old superadmin-only checks must be replaced by the rank check');
  for (const f of ['admin/online_users.php', 'admin/api/get_online_users.php', 'admin/api/force_logout_user.php']) {
    assert.match(read(f), /\['admin', 'superadmin'\], true\)/, `${f}: online users only for Admin and SuperAdmin`);
  }
});

// ── 2.24.0: wachtwoord vergeten ──────────────────────────────────────────────

test('password reset (2.24.0): the files ship with the product and the login page links to them only when the feature can work', () => {
  const golden = filesForProfile('golden');
  for (const f of ['forgot_password.php', 'password_reset.php', 'includes/password_reset.php']) {
    assert.ok(golden.includes(f), `${f} must be in the product`);
  }
  const login = read('login.php');
  assert.match(login, /if \(pd_reset_available\(\$db\)\)[\s\S]{0,200}forgot_password\.php/, 'link only when pd_reset_available()');
});

test('password reset (2.24.0): the token is random, stored only as a hash, single use, expires, and the link host is not taken from the request', () => {
  const lib = read('includes/password_reset.php');
  assert.match(lib, /PD_RESET_TTL_MINUTES\s*=\s*60/);
  assert.match(lib, /bin2hex\(random_bytes\(32\)\)/);
  assert.match(lib, /hash\('sha256'/);
  assert.match(lib, /used_at IS NULL AND expires_at > NOW\(\)/, 'claiming the link is one atomic UPDATE');
  assert.match(lib, /PD_RESET_MAX_PER_USER_HOUR/);
  assert.match(lib, /PD_RESET_MAX_PER_IP_HOUR/);
  // The domain name in the mail may only come from a host an admin used before, never from pd_is_development()
  const trusted = lib.slice(lib.indexOf('function pd_reset_host_trusted'), lib.indexOf('function pd_reset_load_mail'));
  assert.doesNotMatch(trusted.replace(/\/\/.*$|^\s*\*.*$|\/\*\*?/gm, ''), /pd_is_development\(/);
  assert.match(trusted, /pd_trusted_hosts/);
  const learn = lib.slice(lib.indexOf('function pd_trusted_host_learn'), lib.indexOf('function pd_reset_host_trusted'));
  assert.match(learn, /\['admin', 'superadmin'\]/, 'only admin sessions teach a domain name');
  assert.match(read('admin/auth_helper.php'), /pd_trusted_host_learn/);
  assert.match(read('includes/security.php'), /pd_trusted_host_learn/);
});

test('password reset (2.24.0): a reset ends all sessions and trusted devices, keeps 2FA, and the pages answer neutrally and check origin + CSRF', () => {
  const lib = read('includes/password_reset.php');
  const apply = lib.slice(lib.indexOf('function pd_reset_apply'), lib.indexOf('function pd_reset_purge'));
  assert.match(apply, /pd_password_changed\(\$db, \$userId, true\)/);
  assert.match(apply, /UPDATE user_sessions SET is_active = 0/);
  assert.match(apply, /pd_audit\(/);
  assert.doesNotMatch(apply, /UPDATE users SET[^;]*twofa/i, 'the reset does not switch 2FA off');
  const forgot = read('forgot_password.php');
  assert.match(forgot, /pd_reset_same_origin\(\)/);
  assert.match(forgot, /pd_reset_csrf_ok\(\)/);
  assert.match(forgot, /pd_reset_request\(/);
  const page = read('password_reset.php');
  assert.match(page, /pd_reset_same_origin\(\)/);
  assert.match(page, /pd_reset_csrf_ok\(\)/);
  assert.match(page, /pd_password_policy_error/);
  assert.match(page, /header\('Location:/, 'the token is removed from the address bar');
  assert.match(lib, /Referrer-Policy: no-referrer/);
});

test('password reset (2.24.6): Origin "null" (no-referrer pages in Chrome/Edge) is not refused, a foreign host still is', { skip: hasPhp ? false : 'PHP not installed on this computer' }, () => {
  const lib = read('includes/password_reset.php');
  const fn = lib.slice(lib.indexOf('function pd_reset_same_origin'), lib.indexOf('function pd_reset_csrf_token'));
  const code = fn + `
    $cases = [
      ['null', '', true], ['NULL', '', true], ['', '', true],
      ['http://demo.test', '', true], ['https://evil.example', '', false],
      ['null', 'https://demo.test/forgot_password.php', true], ['null', 'https://evil.example/x', false],
    ];
    foreach ($cases as [$o, $r, $want]) {
      $_SERVER = ['HTTP_HOST' => 'demo.test:8080'];
      if ($o !== '') $_SERVER['HTTP_ORIGIN'] = $o;
      if ($r !== '') $_SERVER['HTTP_REFERER'] = $r;
      if (pd_reset_same_origin() !== $want) { fwrite(STDERR, "origin=$o referer=$r expected " . var_export($want, true)); exit(1); }
    }
    echo 'ok';`;
  const r = spawnSync('php', ['-r', code], { cwd: ROOT, encoding: 'utf8' });
  assert.equal(r.status, 0, (r.stdout || '') + (r.stderr || ''));
  assert.match(lib, /strcasecmp\(\$value, 'null'\) === 0/);
});

// ── 2.24.1: CSV export/import van medewerkers, compacte lijst, e-maildomein vervangen ─────────────

test('csv (2.24.1): PHP tests (tests/csv_test.php)', { skip: hasPhp ? false : 'PHP not installed on this computer' }, () => {
  const r = spawnSync('php', ['tests/csv_test.php'], { cwd: ROOT, encoding: 'utf8' });
  assert.equal(r.status, 0, (r.stdout || '') + (r.stderr || ''));
});

test('csv (2.24.1): the export has every column the import can read, and uses the separator Dutch Excel expects', () => {
  const lib = read('includes/employee_csv.php');
  for (const col of ['employee_id', 'email', 'telefoon', 'verjaardag', 'foto_url', 'notities']) {
    assert.match(lib.slice(lib.indexOf('PD_CSV_EXPORT_COLUMNS'), lib.indexOf(']', lib.indexOf('PD_CSV_EXPORT_COLUMNS'))), new RegExp(`'${col}'`));
  }
  const ex = read('admin/api/export_employees_csv.php');
  assert.match(ex, /\$delimiter = .*';'/, 'semicolon by default');
  assert.match(ex, /PD_CSV_EXPORT_COLUMNS/);
  assert.match(ex, /email,\s*telefoon/);
  assert.match(ex, /pd_csv_safe_cell/);
});

test('csv (2.24.1): the import matches on employee_id, only changes columns in the file, never touches status/actief, and has a check step', () => {
  const im = read('admin/api/import_employees_csv.php');
  assert.match(im, /pd_require_post_same_origin\(\)/, 'same-origin check');
  assert.match(im, /\$dryRun = \(\$_POST\['dry_run'\] \?\? ''\) === '1'/);
  assert.match(im, /SELECT \* FROM employees WHERE employee_id = \?/, 'match on employee_id first');
  assert.match(im, /beginTransaction\(\)[\s\S]*commit\(\)/, 'one transaction');
  assert.match(im, /getTierLimits\(\)/, 'the licence limit applies to new employees');
  assert.match(im, /pd_csv_diff\(/);
  // The UPDATE only lists the changed columns, and no status/actief anywhere in a statement
  assert.doesNotMatch(im, /SET[^;]*\bstatus\b\s*=\s*\?[^;]*WHERE/i, 'an update never sets status');
  assert.doesNotMatch(im, /\bactief\s*=\s*\?/i, 'an update never sets actief');
  assert.match(im, /implode\(', ', \$set\)/);
  // Column names in SQL come from constants, never from the file
  assert.match(im, /PD_CSV_IMPORT_FIELDS/);
});

test('csv (2.24.1): the import window exists on the page and its script uses the ids that are in the HTML', () => {
  const page = read('admin/employees_manage.php');
  for (const id of ['importModal', 'csvFile', 'fileChosen', 'importResult', 'importCheckBtn', 'importApplyBtn']) {
    assert.match(page, new RegExp(`id="${id}"`), `element #${id} is missing from the page`);
    assert.match(page, new RegExp(`getElementById\\('${id}'\\)`), `${id} is not used by the script`);
  }
  assert.match(page, /formData\.append\('dry_run'/);
  assert.match(page, /uploadCSV\(true\)/);
  assert.match(page, /uploadCSV\(false\)/);
});

test('employees page (2.24.1): compact rows, function next to the name, buttons side by side', () => {
  const page = read('admin/employees_manage.php');
  assert.match(page, /#employees-table > tbody > tr\[data-employee-id\] > td \{ padding: 4px 8px/);
  assert.match(page, /class="emp-actions"/);
  assert.match(page, /\.emp-actions \{ display: flex/);
  assert.match(page, /class="emp-func"/);
});

test('users page (2.24.1): replacing the domain of e-mail addresses checks first, respects roles, and is logged', () => {
  const um = read('admin/users_manage.php');
  const h = um.slice(um.indexOf("'bulk_email_domain') {"), um.indexOf("// Delete user"));
  assert.ok(h.length > 500, 'handler not found');
  assert.match(h, /pd_require_post_same_origin\(\)/);
  assert.match(h, /\$dryRun = \(\$_POST\['dry_run'\] \?\? '1'\) !== '0'/, 'default is check only');
  assert.match(h, /pd_can_manage_role\(\$currentRole/, 'no accounts above your own role');
  assert.match(h, /LOWER\(email\) LIKE \?/);
  assert.match(h, /beginTransaction\(\)[\s\S]*commit\(\)/);
  assert.match(h, /pd_audit\(\$db, 'USER_'/);
  for (const id of ['emaildomain-modal', 'ed-old', 'ed-new', 'ed-result', 'ed-check-btn', 'ed-apply-btn']) {
    assert.match(um, new RegExp(`id="${id}"`), `#${id} missing`);
  }
});

test('password reset (2.24.1): the mail files are loaded so that their settings become global without warnings', () => {
  const lib = read('includes/password_reset.php');
  const fn = lib.slice(lib.indexOf('function pd_reset_load_mail'), lib.indexOf('function pd_reset_link'));
  assert.match(fn, /global \$EMAIL_CONFIG, \$EMAIL_LOG, \$EMAIL_ERRORS;/);
});

// ── 2.24.2: kiosk tokens, back-up, sub status, remember tokens ──────────
test('kiosk tokens (2.24.2): the API needs the right, filters on role, logs, and shows no PHP errors', () => {
  const api = read('admin/api/kiosk_token_actions.php');
  assert.doesNotMatch(api, /ini_set\('display_errors', 1\)/, 'errors must not be shown to the visitor');
  assert.match(api, /hasAdminFeature\('manage_kiosk_tokens'\)/, 'same right as the page');
  assert.match(api, /hasFeature\('kiosk_mode'\)/, 'licence feature');
  assert.match(api, /pd_can_manage_role\(\$actorRole, \$targetRole\)/, 'never above your own role');
  // every action that touches a token goes through the owner check
  for (const a of ['delete', 'toggle_status', 'update']) {
    const block = api.slice(api.indexOf(`case '${a}':`), api.indexOf('break;', api.indexOf(`case '${a}':`)));
    assert.match(block, /\$pdTokenOwner\(\$token_id\)/, `${a} must check the owner's role`);
  }
  const create = api.slice(api.indexOf("case 'create':"), api.indexOf("case 'delete':"));
  assert.match(create, /\$mayManage\(\(string\)\$user\['role'\]\)/, 'create checks the role of the target account');
  assert.match(create, /pd_audit\(\$db, 'USER_'/);
  // lists never contain tokens or users of a higher role
  assert.match(api, /array_filter\(\$stmt->fetchAll\(PDO::FETCH_ASSOC\), function \(\$t\)/);
  assert.match(api, /array_filter\(\$stmt->fetchAll\(PDO::FETCH_ASSOC\), function \(\$u\)/);
  // the token value must never end up in the audit log
  assert.doesNotMatch(api, /pd_audit\([^;]*\$token\b[^_]/, 'do not log the token value');
});

test('auth (2.24.2): requireAdminFeature answers JSON for API scripts instead of a redirect', () => {
  const a = read('admin/auth_helper.php');
  const fn = a.slice(a.indexOf('function requireAdminFeature'));
  assert.match(fn.slice(0, 400), /pd_auth_deny\(403, 'dashboard\.php\?error=no_permission'\)/);
});

test('licence page (2.24.2): deactivating is a POST form, not a link', () => {
  const p = read('admin/license_management.php');
  assert.doesNotMatch(p, /activate_license\.php\?action=deactivate/);
  assert.match(p, /<form method="post" action="\.\.\/activate_license\.php"[\s\S]{0,300}name="action" value="deactivate"/);
});

test('back-up (2.24.2): same origin, audit, streamed dump, cleanup, correct restore text', () => {
  const b = read('admin/backup.php');
  assert.match(b, /HTTP_ORIGIN', 'HTTP_REFERER'/);
  assert.match(b, /REQUEST_METHOD'\] \?\? ''\) !== 'POST'/);
  assert.match(b, /pd_audit\(\$db, 'BACKUP'/);
  assert.doesNotMatch(b, /fetchAll\(PDO::FETCH_ASSOC\);\s*\n\s*if \(empty\(\$rows\)\)/, 'no whole tables in memory');
  assert.match(b, /function writeSqlDump/);
  assert.match(b, /register_shutdown_function/);
  assert.match(b, /random_bytes\(8\)/, 'unpredictable temp names');
  assert.doesNotMatch(b, /db\.php\.example|session_config\.php/, 'files that do not exist');
  assert.match(b, /restore\.php/);
  assert.match(b, /admin\/db_config\.php/);
});

test('sub status (2.24.2): the end date is validated; the automatic reset is logged; the settings are logged', () => {
  const api = read('api/update_sub_status_until.php');
  assert.match(api, /createFromFormat\('!' \. \$fmt, \$until\)/);
  assert.match(api, /http_response_code\(400\)/);
  assert.doesNotMatch(api, /error_log\("📝/, 'no debug lines in the log');
  const cron = read('cron/cron_reset_expired_sub_status.php');
  assert.match(cron, /pd_audit_status_change\(\$db, \(string\)\$emp\['employee_id'\], \$auditOld, \$auditAfter, null\)/);
  const s = read('admin/substatus_date_settings.php');
  assert.match(s, /HTTP_ORIGIN', 'HTTP_REFERER'/);
  assert.match(s, /pd_audit\(\$db, 'SUBSTATUS'/);
  assert.doesNotMatch(s, /echo \$config\['button\d_name'\];/, 'button names are escaped');
});

test('remember tokens page (2.24.2): same origin and audit for every delete', () => {
  const t = read('admin/tokens_manage.php');
  assert.match(t, /HTTP_ORIGIN', 'HTTP_REFERER'/);
  assert.equal((t.match(/pd_audit\(/g) || []).length, 4);
});

test('update installer (2.24.2): removed and on the obsolete list', () => {
  assert.ok(!existsSync(join(ROOT, 'admin/update_install.php')));
  const o = read('includes/obsolete_files.php');
  assert.match(o, /'admin\/update_install\.php'/);
  assert.match(o, /PD_OBSOLETE_FILES_VERSION = '2\.24\.2'/);
});

test('overview (2.24.3): visitors who are inside are shown, escaped, and filtered with the search and location', () => {
  const js = read('overzicht.js');
  assert.match(js, /\/api\/get_visitors_inside\.php/);
  assert.match(js, /function renderVisitorsGroup/);
  assert.match(js, /let html = renderVisitorsGroup\(\);/);
  assert.match(js, /filteredEmployees\.length === 0 && filteredVisitors\.length === 0/, 'only visitors must not show "niemand aanwezig"');
  const g = js.slice(js.indexOf('function renderVisitorsGroup'), js.indexOf('// === RENDER OVERVIEW ==='));
  for (const f of ['v.naam', 'v.locatie', 'sinds']) assert.match(g, new RegExp(`esc\\(.*${f.replace('.', '\\.')}`), `${f} must be escaped`);
  assert.doesNotMatch(g, /\$\{v\.(naam|bedrijf|locatie)\}/, 'no raw visitor text in HTML');
  assert.match(js, /employeeOnlyFilter/);
  assert.match(read('overzicht.php'), /id="count-visitors"/);
});

test('service worker (2.24.4): scripts and styles are fetched network-first, and the old cache is replaced', () => {
  const sw = read('service-worker.js');
  assert.match(sw, /CACHE_VERSION = 'peopledisplay-v2\.24\.4'/, 'bump the cache version when the caching rules change');
  const i = sw.indexOf('/\\.(js|css)$/.test(url.pathname)');
  assert.ok(i > 0, 'js/css rule missing');
  const block = sw.slice(i, i + 700);
  assert.match(block, /fetch\(request\)\.then/);
  assert.match(block, /caches\.match\(request\)/, 'offline fallback');
  assert.ok(i < sw.indexOf('Statische assets (iconen, manifest)'), 'the rule must come before the cache-first rule');
});

test('cache busting (2.24.5): scripts and styles of the pages carry the version number', () => {
  const ov = read('overzicht.php');
  assert.match(ov, /overzicht\.js\?v=<\?= urlencode\(PD_CURRENT_VERSION\) \?>/);
  assert.match(ov, /overzicht-style\.css\?v=<\?= urlencode\(PD_CURRENT_VERSION\) \?>/);
  assert.match(ov, /includes\/version\.php/, 'the version must be defined on this page');
  assert.match(read('index.php'), /index-refresh\.js\?v=/);
  assert.match(read('admin/badges_generate.php'), /badge_render\.js\?v=/);
  assert.match(read('admin/badges_generate.php'), /includes\/version\.php/);
});

test('user edit form (2.24.6): get_user also returns twofa_enabled and has_kiosk_token (the "2FA resetten" button depends on it)', () => {
  const um = read('admin/users_manage.php');
  const start = um.indexOf("$_GET['action'] === 'get_user'");
  const end = um.indexOf("// Save user (AJAX)");
  assert.ok(start > 0 && end > start, 'get_user block found');
  const block = um.slice(start, end);
  assert.match(block, /AS twofa_enabled/, 'get_user must return twofa_enabled');
  assert.match(block, /AS has_kiosk_token/, 'get_user must return has_kiosk_token');
  assert.match(um, /Number\(user\.twofa_enabled\) > 0 \?[^\n]*resetTwofa\(/, 'the edit form shows the reset button when 2FA is on');
});

test('fix update (2.24.7): weather row has no stray "?>", pairing code stays on one line, storage limit accepts any whole MB, sub-status counters are never empty', () => {
  const is = read('admin/infoscreen_manage.php');
  assert.doesNotMatch(is, /pd_infoscreen_weather_now\(\$wx\);\s*\?>\s*\?>/, 'a stray "?>" printed a literal "?>" before the temperature');

  const sc = read('scherm.php');
  const code = sc.match(/\.code \{[^}]*\}/);
  assert.ok(code, '.code rule found');
  assert.match(code[0], /white-space:\s*nowrap/, 'the pairing code must not wrap over two lines');
  assert.doesNotMatch(code[0], /clamp\(60px, 18vmin, 260px\)/, 'the old size made the code wrap at 1920x1080');

  const mm = read('admin/media_manage.php');
  const q = mm.match(/<input type="number" name="quota_default"[^>]*>/);
  assert.ok(q, 'quota_default input found');
  assert.doesNotMatch(q[0], /step="10"/, 'step 10 with a default of 1024 blocked saving in the browser');
  assert.match(q[0], /step="1"/);

  const ss = read('admin/substatus_date_settings.php');
  assert.match(ss, /COALESCE\(SUM\(CASE WHEN sub_status_until > NOW\(\) THEN 1 ELSE 0 END\), 0\) as active/, 'active counter is 0, not NULL');
  assert.match(ss, /COALESCE\(SUM\(CASE WHEN sub_status_until <= NOW\(\) THEN 1 ELSE 0 END\), 0\) as expired/, 'expired counter is 0, not NULL');
});

// ── 2.24.8: demostand + keuzepagina voor de demo ─────────────────────────────────────────────────

test('demo (2.24.8): PHP tests (tests/demo_test.php)', { skip: hasPhp ? false : 'PHP not installed on this computer' }, () => {
  const r = spawnSync('php', ['tests/demo_test.php'], { cwd: ROOT, encoding: 'utf8' });
  assert.equal(r.status, 0, (r.stdout || '') + (r.stderr || ''));
});

test('demo (2.24.8): demo mode can only be switched on from admin/db_config.php, never by a file in the delivery', () => {
  const lib = read('includes/demo_mode.php');
  assert.match(lib, /defined\('PD_DEMO_MODE'\) && PD_DEMO_MODE === true/, 'fail-closed check missing');
  // Nothing that ships may define the constant (a define in the delivery would put every customer in demo mode)
  for (const f of ['includes/db.php', 'includes/demo_mode.php', 'demo_start.php', 'includes/email_functions.php', 'install.sql']) {
    const code = read(f).split('\n').filter((l) => !/^\s*(\*|\/\/|\/\*|--)/.test(l)).join('\n');
    assert.doesNotMatch(code, /define\(\s*'PD_DEMO_MODE'/, `${f} must not define PD_DEMO_MODE`);
  }
  assert.ok(!existsSync(join(ROOT, 'admin/db_config.php')), 'admin/db_config.php must not be in the repository');
});

test('demo (2.24.8): includes/db.php runs the gate right after the configuration is loaded, before any query', () => {
  const db = read('includes/db.php');
  const cfg = db.indexOf('include $cfg;');
  const gate = db.indexOf('pd_demo_gate();');
  const pdo = db.indexOf('new PDO');
  assert.ok(cfg > 0 && gate > cfg, 'gate must come after include $cfg');
  assert.ok(pdo > gate, 'gate must come before the database connection');
});

test('demo (2.24.8): every blocked script exists and loads includes/db.php (otherwise the gate never runs)', () => {
  const lib = read('includes/demo_mode.php');
  const scripts = [...lib.matchAll(/^\s+'((?:[a-z_]+\/)*[a-z_\-]+\.php)'\s+=>/gm)].map((m) => m[1]);
  assert.ok(scripts.length >= 20, `expected the whole rule list, found ${scripts.length}`);
  for (const s of new Set(scripts)) {
    assert.ok(existsSync(join(ROOT, s)), `${s} is in the demo rules but does not exist`);
    assert.match(read(s), /includes\/db\.php/, `${s} does not load includes/db.php`);
  }
});

test('demo (2.24.8): the central mail function sends nothing in demo mode, and every sender goes through it', () => {
  const mail = read('includes/email_functions.php');
  const fn = mail.slice(mail.indexOf('function sendEmail'));
  assert.match(fn.slice(0, 1800), /PD_DEMO_MODE/, 'sendEmail() has no demo guard near the top');
  const send = fn.search(/(^|[^\w>:])mail\(|new PHPMailer|fsockopen|stream_socket_client|curl_init/m);
  assert.ok(send > 0 && fn.indexOf('PD_DEMO_MODE') < send, 'demo guard must come before the first real sending call');
  // No other file may send mail on its own (that would bypass the guard)
  // Plain Node (no grep: this test also runs on Windows)
  const walk = (dir) => readdirSync(join(ROOT, dir), { withFileTypes: true }).flatMap((e) => {
    const rel = dir ? `${dir}/${e.name}` : e.name;
    if (e.isDirectory()) return ['vendor', 'node_modules', 'tests', '.git', '.deploy-state'].includes(e.name) ? [] : walk(rel);
    return e.name.endsWith('.php') ? [rel] : [];
  });
  const sender = /(^|[^_a-zA-Z>:])mail\(|PHPMailer/;
  const others = walk('').filter((f) => !/(^|\/)email_functions\.php$|(^|\/)email_config\.php$|^install\//.test(f) && f !== 'install.php' && sender.test(read(f)));
  assert.deepEqual(others, [], `files that send mail without sendEmail(): ${others.join(', ')}`);
});

test('demo (2.24.8): demo_start.php answers 404 outside the demo and never uses tokens or passwords', () => {
  const src = read('demo_start.php');
  const check = src.indexOf('pd_demo_mode()');
  assert.ok(check > 0 && check < src.indexOf('$_GET'), 'demo check must come before anything is read from the request');
  assert.match(src, /http_response_code\(404\)/);
  assert.doesNotMatch(src, /password_verify|kiosk_tokens/, 'demo_start.php must not use passwords or kiosk tokens');
  assert.match(src, /'superadmin'/, 'a superadmin must be refused as demo account');
});

test('demo (2.24.8): audit log masks IP addresses in the demo (screen and CSV)', () => {
  const src = read('admin/audit_log.php');
  assert.equal((src.match(/pd_demo_ip\(/g) || []).length, 2);
});
