<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * Demo mode (2.24.8)
 *
 * Meant for the public demo (demo.peopledisplay.nl), where anyone can log in with one tap
 * (see demo_start.php). It switches off everything that could be abused or that would lock
 * other visitors out. On every other installation it does nothing at all:
 *
 *   The mode is ON only when admin/db_config.php of that server contains
 *       if (!defined('PD_DEMO_MODE')) define('PD_DEMO_MODE', true);
 *   That file is never part of a delivery, a backup restore or a deploy, so a customer
 *   installation can not end up in demo mode by accident.
 *
 * What is blocked (one list, pd_demo_rules(); the checks in tests/ keep it in step with the code):
 *   - sending e-mail (sendEmail() pretends, email-proxy.php says no),
 *   - uploading files (photos, media, logos), except the CSV import,
 *   - passwords, accounts, roles, 2FA, kiosk tokens, licence, backup, cron key and e-mail settings,
 *   - adding feeds, calendars and keys to the infoscreen (the server would fetch any address),
 *   - the list of who is online (IP addresses of other visitors); the audit log shows masked IPs.
 *
 * Loaded by includes/db.php, so every page and API passes the gate before it does any work.
 */

declare(strict_types=1);

/** True only on the demo server (see the file header). */
function pd_demo_mode(): bool
{
    return defined('PD_DEMO_MODE') && PD_DEMO_MODE === true;
}

/** The rules. Paths are relative to the installation folder. Values are the message shown to the visitor. */
function pd_demo_rules(): array
{
    $general = 'Dit is niet beschikbaar in de demo.';
    return [
        // Blocked for every request (GET too): pages and APIs that only exist for the owner of a server.
        'all' => [
            'admin/backup.php'                     => 'Back-ups maken is niet beschikbaar in de demo.',
            'admin/cron_manage.php'                => $general,
            'admin/kiosk_tokens_manage.php'        => 'Kiosk-tokens zijn niet beschikbaar in de demo.',
            'admin/api/kiosk_token_actions.php'    => 'Kiosk-tokens zijn niet beschikbaar in de demo.',
            'admin/tokens_manage.php'              => $general,
            'admin/online_users.php'               => 'Wie er online is, is niet te zien in de demo (privacy van andere bezoekers).',
            'admin/api/get_online_users.php'       => 'Wie er online is, is niet te zien in de demo (privacy van andere bezoekers).',
            'admin/api/force_logout_user.php'      => $general,
        ],
        // Blocked for POST (looking is fine, changing is not).
        'post' => [
            'admin/users_manage.php'               => 'Gebruikers en wachtwoorden wijzigen is niet beschikbaar in de demo.',
            'admin/api/user_features.php'          => 'Gebruikers en rechten wijzigen is niet beschikbaar in de demo.',
            'admin/feature_keys_manage.php'        => 'Functies en rechten wijzigen is niet beschikbaar in de demo.',
            'admin/change_password.php'            => 'Wachtwoorden wijzigen is niet beschikbaar in de demo.',
            'admin/api/change_password.php'        => 'Wachtwoorden wijzigen is niet beschikbaar in de demo.',
            'admin/api/update_profile.php'         => 'Een profiel wijzigen is niet beschikbaar in de demo.',
            'user/profile.php'                     => 'Een profiel wijzigen is niet beschikbaar in de demo.',
            'twofa_setup.php'                      => 'Tweestapsverificatie instellen is niet beschikbaar in de demo.',
            'admin/license_management.php'         => 'Licenties wijzigen is niet beschikbaar in de demo.',
            'activate_license.php'                 => 'Licenties wijzigen is niet beschikbaar in de demo.',
            'admin/visitor_email_config.php'       => 'E-mailinstellingen wijzigen is niet beschikbaar in de demo.',
            'email-proxy.php'                      => 'E-mail versturen is niet beschikbaar in de demo.',
            'forgot_password.php'                  => 'Een wachtwoord herstellen is niet beschikbaar in de demo.',
            'password_reset.php'                   => 'Een wachtwoord herstellen is niet beschikbaar in de demo.',
        ],
        // Blocked for POST with one of these actions.
        'actions' => [
            'admin/infoscreen_manage.php' => [
                'actions'  => ['save_source', 'fetch_source', 'create_key', 'new_api_key', 'toggle_key', 'delete_key', 'save_teams_token'],
                'message'  => 'Nieuwsbronnen, agenda\'s, weerbronnen en sleutels wijzigen is niet beschikbaar in de demo.',
            ],
        ],
        // Scripts that may receive a file upload in the demo (data only, nothing is stored on disk).
        'files_ok' => [
            'admin/api/import_employees_csv.php',
        ],
        'files_message' => 'Bestanden uploaden is niet beschikbaar in de demo.',
    ];
}

/** Path of the running script relative to the installation folder ('' when unknown). */
function pd_demo_script(?string $scriptFilename = null): string
{
    $file = $scriptFilename ?? (string)($_SERVER['SCRIPT_FILENAME'] ?? '');
    if ($file === '') {
        return '';
    }
    $real = realpath($file);
    $root = realpath(dirname(__DIR__));
    if ($real === false || $root === false) {
        return '';
    }
    $real = str_replace('\\', '/', $real);
    $root = rtrim(str_replace('\\', '/', $root), '/') . '/';
    return strpos($real, $root) === 0 ? substr($real, strlen($root)) : '';
}

/** True when the request carries at least one file the visitor picked. */
function pd_demo_has_upload(array $files): bool
{
    foreach ($files as $entry) {
        if (!is_array($entry) || !array_key_exists('name', $entry)) {
            continue;
        }
        $names = [];
        if (is_array($entry['name'])) {
            array_walk_recursive($entry['name'], static function ($v) use (&$names) { $names[] = $v; });
        } else {
            $names = [$entry['name']];
        }
        foreach ($names as $name) {
            if (is_string($name) && $name !== '') {
                return true;
            }
        }
    }
    return false;
}

/**
 * The decision, free of side effects (so it can be tested): the message to show when the request
 * must be refused, or null when it may go on.
 */
function pd_demo_decide(string $rel, string $method, array $post, array $files): ?string
{
    $rules = pd_demo_rules();
    $isPost = strtoupper($method) === 'POST';

    if (isset($rules['all'][$rel])) {
        return $rules['all'][$rel];
    }
    if ($isPost && isset($rules['post'][$rel])) {
        return $rules['post'][$rel];
    }
    if ($isPost && isset($rules['actions'][$rel])) {
        $action = (string)($post['action'] ?? '');
        if (in_array($action, $rules['actions'][$rel]['actions'], true)) {
            return $rules['actions'][$rel]['message'];
        }
    }
    if (pd_demo_has_upload($files) && !in_array($rel, $rules['files_ok'], true)) {
        return $rules['files_message'];
    }
    return null;
}

/** Does this request expect JSON (fetch/XHR or an API script) instead of a page? */
function pd_demo_wants_json(string $rel): bool
{
    if (strpos($rel, 'api/') !== false || $rel === 'email-proxy.php') {
        return true;
    }
    $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
    if (strpos($accept, 'application/json') !== false) {
        return true;
    }
    if (strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
        return true;
    }
    // Browsers mark fetch()/XHR requests with Sec-Fetch-Dest: empty; form posts and links say "document".
    return strtolower((string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '')) === 'empty';
}

/** Refuse the request with a clear message and stop. */
function pd_demo_block(string $message, string $rel): void
{
    if (!headers_sent()) {
        header('X-PD-Demo: blocked');
        header('Cache-Control: no-store');
    }
    if (pd_demo_wants_json($rel)) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['success' => false, 'ok' => false, 'demo' => true, 'message' => $message, 'error' => $message], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
    }
    $msg = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="nl"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>Niet beschikbaar in de demo</title>'
        . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
        . 'background:#f3f6fb;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#0a1f5c}'
        . '.c{max-width:440px;margin:24px;padding:32px;background:#fff;border-radius:16px;'
        . 'box-shadow:0 6px 24px rgba(10,31,92,.12);text-align:center}'
        . 'h1{font-size:20px;margin:0 0 10px}p{margin:0 0 20px;line-height:1.5;color:#33415c}'
        . 'a{display:inline-block;padding:10px 20px;border-radius:10px;background:#1e4fc2;color:#fff;text-decoration:none;font-weight:600}</style>'
        . '</head><body><div class="c"><h1>Niet beschikbaar in de demo</h1><p>' . $msg . '</p>'
        . '<a href="javascript:history.back()">Terug</a></div></body></html>';
    exit;
}

/** The gate. Called by includes/db.php; does nothing outside the demo and on the command line. */
function pd_demo_gate(): void
{
    if (!pd_demo_mode() || PHP_SAPI === 'cli') {
        return;
    }
    $rel = pd_demo_script();
    if ($rel === '') {
        return;
    }
    $message = pd_demo_decide($rel, (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'), $_POST, $_FILES);
    if ($message !== null) {
        pd_demo_block($message, $rel);
    }
}

/** Mask the end of an IP address (other visitors may not see each other's address). */
function pd_demo_ip(?string $ip): string
{
    $ip = (string)$ip;
    if (!pd_demo_mode() || $ip === '') {
        return $ip;
    }
    if (strpos($ip, ':') !== false) {
        $parts = explode(':', $ip);
        return implode(':', array_slice($parts, 0, 2)) . ':…';
    }
    $parts = explode('.', $ip);
    return count($parts) === 4 ? $parts[0] . '.' . $parts[1] . '.x.x' : $ip;
}

/** The small bar at the bottom of every page: this is a demo, and the way back to the choice page. */
function pd_demo_inject_banner(string $html, string $rel): string
{
    $pos = strripos($html, '</body>');
    if ($pos === false) {
        return $html;
    }
    $back = str_repeat('../', substr_count($rel, '/')) . 'demo_start.php';
    $bar = '<div id="pd-demo-bar" style="position:fixed;right:12px;bottom:12px;z-index:2147483000;'
        . 'background:#0a1f5c;color:#fff;font:12px/1.3 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;'
        . 'padding:7px 12px;border-radius:999px;box-shadow:0 2px 10px rgba(0,0,0,.3);opacity:.93">'
        . 'Demo &middot; wordt elk uur hersteld &middot; '
        . '<a href="' . htmlspecialchars($back, ENT_QUOTES, 'UTF-8') . '" style="color:#ffd046;font-weight:600;text-decoration:none">andere rol</a></div>';
    return substr($html, 0, $pos) . $bar . substr($html, $pos);
}

/** Output filter that adds the bar to HTML pages (JSON, PDF, CSV and so on are left alone). */
function pd_demo_banner_filter(string $buffer): string
{
    if (stripos($buffer, '</body>') === false) {
        return $buffer;
    }
    foreach (headers_list() as $header) {
        if (stripos($header, 'content-type:') === 0 && stripos($header, 'text/html') === false) {
            return $buffer;
        }
    }
    return pd_demo_inject_banner($buffer, pd_demo_script());
}

/** Start the output filter. Not on the pairing page of a screen, and not for the choice page (it has its own text). */
function pd_demo_banner_boot(): void
{
    if (!pd_demo_mode() || PHP_SAPI === 'cli') {
        return;
    }
    $rel = pd_demo_script();
    if ($rel === '' || in_array($rel, ['scherm.php', 'demo_start.php', 'kiosk_login.php'], true)) {
        return;
    }
    ob_start('pd_demo_banner_filter');
}
