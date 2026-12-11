<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * includes/session_boot.php (2.18.5)
 *
 * Eén plek om de sessie te starten. Alle pagina's en API's roepen pd_session_start() aan in plaats
 * van zelf session_start(), zodat de sessiecookie overal hetzelfde wordt gezet:
 *   - Secure (bij HTTPS), HttpOnly en SameSite=Lax
 *   - zonder Domain-attribuut (een cookie met en zonder Domain met dezelfde naam zijn voor de
 *     browser twee cookies, en PHP leest de oudste: dat gaf in 2.18.3 een lege medewerkerskaart)
 *   - 30 dagen geldig als er een "Blijf ingelogd"-cookie is, en dan ook een sessiebestand dat zo lang
 *     bewaard blijft (gc_maxlifetime)
 * Eerder startten veel scripts de sessie zelf, vóór includes/db.php. Daardoor kreeg de cookie
 * alleen de standaardinstellingen van de server en miste de sessie de 30 dagen.
 */

require_once __DIR__ . '/environment.php';

if (!defined('PD_REMEMBER_ME_SECONDS')) {
    define('PD_REMEMBER_ME_SECONDS', 30 * 24 * 60 * 60);
}

if (!function_exists('pd_session_start')) {
    function pd_session_start(): void
    {
        if (session_status() !== PHP_SESSION_NONE) {
            return;
        }
        $remember = !empty($_COOKIE['remember_selector']) && !empty($_COOKIE['remember_token']);
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        session_set_cookie_params([
            'lifetime' => $remember ? PD_REMEMBER_ME_SECONDS : 0,
            'path'     => '/',
            'secure'   => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        if ($remember) {
            @ini_set('session.gc_maxlifetime', (string)PD_REMEMBER_ME_SECONDS);
        }
        session_start();
    }
}
