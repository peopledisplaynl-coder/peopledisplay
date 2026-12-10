<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
declare(strict_types=1);

// Environment detection (cross-platform session path, dev mode, etc.)
require_once __DIR__ . '/environment.php';

// Extend session lifetime when a "remember me" cookie is present.
// This ensures the PHP session cookie stays alive for the same period as the remember token.
define('PD_REMEMBER_ME_SECONDS', 30 * 24 * 60 * 60);
$rememberCookiePresent = !empty($_COOKIE['remember_selector']) && !empty($_COOKIE['remember_token']);

if (session_status() === PHP_SESSION_NONE) {
    if ($rememberCookiePresent) {
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        session_set_cookie_params([
            'lifetime' => PD_REMEMBER_ME_SECONDS,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        @ini_set('session.gc_maxlifetime', (string)PD_REMEMBER_ME_SECONDS);
    } else {
        // Gewone sessie: cookie alleen via HTTPS (als de site HTTPS gebruikt), niet leesbaar
        // voor scripts en niet meesturen bij verzoeken vanaf andere websites.
        $pdHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $pdHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    session_start();
}

$cfg = __DIR__ . '/../admin/db_config.php';
if (!file_exists($cfg)) exit('DB config not found. Run install.php first.');
include $cfg;
if (!isset($DB_HOST, $DB_NAME, $DB_USER, $DB_PASS)) exit('DB config incomplete');

// Create PDO connection
$dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $DB_HOST, $DB_NAME);
try {
    $db = new PDO($dsn, $DB_USER, $DB_PASS, [
        PDO::ATTR_ERRMODE          => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (PDOException $e) {
    error_log('DB error: ' . $e->getMessage());
    http_response_code(500);
    exit(pd_is_development() ? 'DB error: ' . $e->getMessage() : 'DB error');
}

// Auto-login via "remember me" (only if not already logged in).
// This must run after $db is created and after the helper has been loaded.
require_once __DIR__ . '/auth.php';
if (!isset($_SESSION['user_id'])
    && !empty($_COOKIE['remember_selector'])
    && !empty($_COOKIE['remember_token'])
    && function_exists('pd_try_remember_me_login')
) {
    pd_try_remember_me_login($db);
}

// If a remember-me session is active, refresh the cookie expiration on every request.
// 2.18.4: dit staat nu NA het automatisch inloggen (zodat het de definitieve sessie-ID vernieuwt) en
// zonder Domain-attribuut. Een cookie mét Domain en een zonder Domain met dezelfde naam zijn voor de
// browser twee verschillende cookies; beide werden meegestuurd en PHP las de oudste (verlopen) sessie.
// Gevolg: pagina's die db.php eerst laden werkten, scripts die zelf eerder de sessie starten
// (zoals get-config.php) gaven 401 en de medewerkerskaart bleef leeg tot "Overzicht en terug".
if (!headers_sent() && (!empty($_SESSION['remember_me']) || $rememberCookiePresent)) {
    $pdSecureC = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    setcookie(session_name(), session_id(), [
        'expires'  => time() + PD_REMEMBER_ME_SECONDS,
        'path'     => '/',
        'secure'   => $pdSecureC,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    // Eenmalig per toestel de oude cookie mét Domain-attribuut wissen (marker pd_sc).
    if (empty($_COOKIE['pd_sc'])) {
        $pdHostC = explode(':', (string)($_SERVER['HTTP_HOST'] ?? ''))[0];
        if ($pdHostC !== '') {
            setcookie(session_name(), '', [
                'expires'  => time() - 86400,
                'path'     => '/',
                'domain'   => $pdHostC,
                'secure'   => $pdSecureC,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        setcookie('pd_sc', '1', [
            'expires'  => time() + PD_REMEMBER_ME_SECONDS,
            'path'     => '/',
            'secure'   => $pdSecureC,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    unset($pdSecureC, $pdHostC);
}

// ✅ Run graceful schema migrations on admin pages.
// This ensures that new tables/columns (like user_groups/group_id) exist
// even if the dashboard hasn't been visited yet.
$MIGRATIONS_PATH = __DIR__ . '/migrations.php';
if (file_exists($MIGRATIONS_PATH)) {
    require_once $MIGRATIONS_PATH;
}

define('DB_HOST', $DB_HOST);
define('DB_NAME', $DB_NAME);
define('DB_USER', $DB_USER);
define('DB_PASS', $DB_PASS);
define('DB_PREFIX', '');

// BASE_PATH: empty for root installs, '/subdir' for subdirectory installs
if (!defined('BASE_PATH')) {
    define('BASE_PATH', pd_detect_base_path());
}

// Beveiliging (2.2.0): verplichte wachtwoordwijziging afdwingen voor ingelogde gebruikers.
// Staat helemaal onderaan, zodat BASE_PATH en de database al bekend zijn.
$pdSecurityFile = __DIR__ . '/security.php';
if (is_file($pdSecurityFile)) {
    require_once $pdSecurityFile;
    pd_enforce_password_change($db);
    // Tweestapsverificatie (2.3.0): als 2FA verplicht is en het uitstel voorbij, eerst instellen
    $pdTwofaFile = __DIR__ . '/twofa.php';
    if (is_file($pdTwofaFile)) {
        require_once $pdTwofaFile;
        pd_enforce_2fa_setup($db);
    }
    unset($pdTwofaFile);
}
unset($pdSecurityFile);
