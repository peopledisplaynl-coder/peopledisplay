<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * Demo start page (2.24.8)
 *
 * demo_start.php             → choice page with four cards (works well on a phone)
 * demo_start.php?rol=...     → logs in directly as the fixed demo account of that card
 *                              (rol = medewerker | infoscherm | redacteur | beheerder)
 *
 * Only works when the server is in demo mode (PD_DEMO_MODE in admin/db_config.php); on every
 * other installation this file answers 404 and does nothing. No tokens are used: the accounts
 * are fixed below and are looked up by name, so the golden master of the demo needs no extra data.
 *
 * Other account names can be set in admin/db_config.php without touching this file:
 *     $PD_DEMO_ACCOUNTS = ['beheerder' => 'demo_admin', 'redacteur' => 'medewerker5'];
 */

require_once __DIR__ . '/includes/db.php';

if (!function_exists('pd_demo_mode') || !pd_demo_mode()) {
    http_response_code(404);
    exit('Not found');
}

/** The four cards: key => [account, title, text, where to go afterwards, must the account be an admin?]. */
function pd_demo_cards(): array
{
    $accounts = [
        'medewerker' => 'medewerker2',
        'infoscherm' => 'medewerker8',
        'redacteur'  => 'medewerker5',
        'beheerder'  => 'demo_admin',
    ];
    global $PD_DEMO_ACCOUNTS;
    if (isset($PD_DEMO_ACCOUNTS) && is_array($PD_DEMO_ACCOUNTS)) {
        foreach ($PD_DEMO_ACCOUNTS as $key => $name) {
            if (isset($accounts[$key]) && is_string($name) && $name !== '') {
                $accounts[$key] = $name;
            }
        }
    }
    return [
        'medewerker' => [
            'account' => $accounts['medewerker'],
            'title'   => 'Medewerker',
            'text'    => 'Zo melden medewerkers zich aan en af op de telefoon of tablet.',
            'go'      => 'frontpage.php',
            'admin'   => false,
            'icon'    => '👤',
        ],
        'infoscherm' => [
            'account' => $accounts['infoscherm'],
            'title'   => 'Infoscherm',
            'text'    => 'Het scherm voor de gang of de personeelskamer: berichten, nieuws, weer en agenda.',
            'go'      => 'infoscherm.php',
            'admin'   => false,
            'icon'    => '📺',
        ],
        'redacteur' => [
            'account' => $accounts['redacteur'],
            'title'   => 'Redacteur',
            'text'    => 'Berichten plaatsen en afspeellijsten maken voor het infoscherm.',
            'go'      => 'admin/infoscreen_manage.php',
            'admin'   => false,
            'icon'    => '✏️',
        ],
        'beheerder' => [
            'account' => $accounts['beheerder'],
            'title'   => 'Beheerder',
            'text'    => 'Alles instellen: medewerkers, locaties, afdelingen, schermen en meer.',
            'go'      => 'admin/dashboard.php',
            'admin'   => true,
            'icon'    => '⚙️',
        ],
    ];
}

/** At most $max starts per $window seconds per IP address (counter file in the temp folder). */
function pd_demo_rate_ok(int $max = 20, int $window = 600): bool
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $file = rtrim(sys_get_temp_dir(), '/\\') . '/pd_demo_start_' . hash('sha256', $ip) . '.json';
    $now = time();
    $times = [];
    if (is_file($file)) {
        $data = json_decode((string)@file_get_contents($file), true);
        if (is_array($data)) {
            foreach ($data as $t) {
                if (is_int($t) && $t > $now - $window) {
                    $times[] = $t;
                }
            }
        }
    }
    if (count($times) >= $max) {
        return false;
    }
    $times[] = $now;
    @file_put_contents($file, json_encode($times), LOCK_EX);
    return true;
}

function pd_demo_page(string $title, string $body, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $t = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="nl"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex">'
        . '<title>' . $t . '</title><style>'
        . '*{box-sizing:border-box}body{margin:0;min-height:100vh;background:#f3f6fb;color:#0a1f5c;'
        . 'font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif}'
        . '.w{max-width:720px;margin:0 auto;padding:28px 18px 40px}'
        . 'h1{font-size:26px;margin:0 0 6px}p.lead{margin:0 0 22px;color:#33415c;line-height:1.5}'
        . '.g{display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:14px}'
        . 'a.k{display:block;background:#fff;border-radius:16px;padding:20px;text-decoration:none;color:inherit;'
        . 'box-shadow:0 4px 16px rgba(10,31,92,.10);border:2px solid transparent;min-height:132px}'
        . 'a.k:hover,a.k:focus{border-color:#1e4fc2;outline:none}'
        . '.i{font-size:30px;line-height:1}.n{font-size:19px;font-weight:700;margin:10px 0 4px}'
        . '.x{color:#33415c;line-height:1.45;font-size:15px}'
        . '.go{display:inline-block;margin-top:10px;color:#1e4fc2;font-weight:700;font-size:15px}'
        . '.f{margin-top:22px;font-size:13px;color:#5a6785;line-height:1.5}'
        . '.m{background:#fff;border-radius:16px;padding:26px;box-shadow:0 4px 16px rgba(10,31,92,.10)}'
        . '.b{display:inline-block;margin-top:12px;padding:11px 20px;border-radius:10px;background:#1e4fc2;color:#fff;'
        . 'text-decoration:none;font-weight:700}.y{height:5px;width:56px;background:#ffd046;border-radius:3px;margin:0 0 14px}'
        . '</style></head><body><div class="w">' . $body . '</div></body></html>';
    exit;
}

$cards = pd_demo_cards();
$rol = (string)($_GET['rol'] ?? '');

// ── Choice page ─────────────────────────────────────────────────────────
if ($rol === '') {
    $html = '<div class="y"></div><h1>Probeer PeopleDisplay</h1>'
        . '<p class="lead">Kies hoe je PeopleDisplay wilt zien. Je hoeft niet in te loggen: één tik en je bent binnen.</p><div class="g">';
    foreach ($cards as $key => $c) {
        $html .= '<a class="k" href="demo_start.php?rol=' . rawurlencode($key) . '">'
            . '<div class="i">' . $c['icon'] . '</div>'
            . '<div class="n">' . htmlspecialchars($c['title'], ENT_QUOTES, 'UTF-8') . '</div>'
            . '<div class="x">' . htmlspecialchars($c['text'], ENT_QUOTES, 'UTF-8') . '</div>'
            . '<span class="go">Openen &rsaquo;</span></a>';
    }
    $html .= '</div><p class="f">Dit is een demo met verzonnen gegevens. Alles wordt elk uur hersteld. '
        . 'Sommige acties (zoals e-mail versturen, bestanden uploaden en wachtwoorden wijzigen) staan uit.</p>';
    pd_demo_page('PeopleDisplay demo', $html);
}

// ── Direct login ────────────────────────────────────────────────────────
if (!isset($cards[$rol])) {
    header('Location: demo_start.php');
    exit;
}

if (!pd_demo_rate_ok()) {
    pd_demo_page('Even wachten', '<div class="m"><h1>Even wachten</h1><p class="lead">Er zijn net veel demo\'s gestart vanaf dit adres. Probeer het over een paar minuten opnieuw.</p>'
        . '<a class="b" href="demo_start.php">Terug</a></div>', 429);
}

$card = $cards[$rol];
$stmt = $db->prepare('SELECT id, username, display_name, role, active FROM users WHERE username = ? LIMIT 1');
$stmt->execute([$card['account']]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

// Safety: the Beheerder card is an admin, never a superadmin; the other cards are never an admin at all.
$isAdminRole = $user && $user['role'] === 'admin';
$roleOk = $user && $user['role'] !== 'superadmin' && ($card['admin'] ? $isAdminRole : !$isAdminRole);
if (!$user || !$user['active'] || !$roleOk) {
    error_log('demo_start: account "' . $card['account'] . '" voor kaart "' . $rol . '" ontbreekt, staat uit of heeft de verkeerde rol');
    pd_demo_page('Demo tijdelijk niet beschikbaar', '<div class="m"><h1>Deze demo is er tijdelijk niet</h1>'
        . '<p class="lead">De demo wordt elk uur hersteld. Probeer het over een minuutje nog eens.</p>'
        . '<a class="b" href="demo_start.php">Terug</a></div>', 503);
}

// Same steps as kiosk_login.php (a demo visitor is a "kiosk session": no forced password change, no 2FA).
require_once __DIR__ . '/includes/security.php';
session_regenerate_id(true);
$_SESSION['user_id'] = $user['id'];
$_SESSION['username'] = $user['username'];
$_SESSION['display_name'] = $user['display_name'];
$_SESSION['role'] = $user['role'];
$_SESSION['kiosk_login'] = true;
$_SESSION['demo_login'] = $rol;
unset($_SESSION['must_change_password']);

try {
    $db->prepare('UPDATE users SET last_login = NOW() WHERE id = ?')->execute([$user['id']]);
} catch (Exception $e) {
    error_log('demo_start: last_login update failed: ' . $e->getMessage());
}

try {
    require_once __DIR__ . '/includes/session_tracker.php';
    $tracker = new SessionTracker($db);
    $tracker->startSession($user['id']);
} catch (Exception $e) {
    error_log('demo_start: session tracking failed: ' . $e->getMessage());
}

header('Location: ' . $card['go']);
exit;
