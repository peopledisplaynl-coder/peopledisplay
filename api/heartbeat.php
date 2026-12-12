<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * BESTANDSNAAM: heartbeat.php
 * UPLOAD NAAR:  /api/heartbeat.php
 *
 * Periodieke ping vanuit de browser om sessie actief te houden
 * Wordt aangeroepen via JavaScript setInterval
 */

header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache');

require_once __DIR__ . '/../includes/session_boot.php';
pd_session_start();
// 2.18.5: db.php eerst, voor het automatisch inloggen met "Blijf ingelogd" (daar zit het in)
require_once __DIR__ . '/../includes/db.php';

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'reason' => 'not_logged_in']);
    exit;
}


// 2.23.0: geen controle meer of de tabel bestaat bij elke ping (dat was elke minuut een extra vraag per
// gebruiker); de tabel zit in de installatie. Ontbreekt hij toch (oude installatie), dan maken we hem
// één keer aan en proberen we het opnieuw.
require_once __DIR__ . '/../includes/session_tracker.php';

function pd_heartbeat_create_table(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS `user_sessions` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `user_id` int(11) NOT NULL,
        `session_id` varchar(255) NOT NULL,
        `ip_address` varchar(45) DEFAULT NULL,
        `user_agent` text DEFAULT NULL,
        `browser` varchar(100) DEFAULT NULL,
        `device` varchar(100) DEFAULT NULL,
        `page_url` varchar(500) DEFAULT NULL,
        `login_time` datetime NOT NULL DEFAULT current_timestamp(),
        `last_activity` datetime NOT NULL DEFAULT current_timestamp(),
        `is_active` tinyint(1) NOT NULL DEFAULT 1,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_session_id` (`session_id`),
        KEY `idx_user_id` (`user_id`),
        KEY `idx_last_activity` (`last_activity`),
        KEY `idx_is_active` (`is_active`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

try {
    $session_id = session_id();
    $user_id = (int)$_SESSION['user_id'];
    $page_url = isset($_SERVER['HTTP_REFERER']) ? mb_substr((string)$_SERVER['HTTP_REFERER'], 0, 500) : null;
    $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown'), 0, 500);
    $browser = SessionTracker::parseBrowser($ua);
    $device = SessionTracker::parseDevice($ua);
    // Alleen REMOTE_ADDR: X-Forwarded-For en Client-IP kan iedereen zelf meesturen
    $ip = mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? 'Unknown'), 0, 45);

    // Een sessie die is uitgelogd (door de gebruiker of door een beheerder) wordt niet opnieuw "actief":
    // is_active blijft zoals het is, en de activiteitstijd wordt alleen voor een actieve sessie bijgewerkt.
    $sql = "
        INSERT INTO user_sessions (user_id, session_id, ip_address, user_agent, browser, device, page_url, login_time, last_activity, is_active)
        VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), 1)
        ON DUPLICATE KEY UPDATE
            last_activity = IF(is_active = 1, NOW(), last_activity),
            page_url = IF(is_active = 1, VALUES(page_url), page_url)
    ";
    $params = [$user_id, $session_id, $ip, $ua, $browser, $device, $page_url];
    try {
        $db->prepare($sql)->execute($params);
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S02') throw $e;      // alleen "tabel bestaat niet" afvangen
        pd_heartbeat_create_table($db);
        $db->prepare($sql)->execute($params);
    }

    echo json_encode([
        'success' => true,
        'user_id' => $user_id,
        'timestamp' => date('Y-m-d H:i:s')
    ]);

} catch (Throwable $e) {
    error_log('heartbeat.php: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Er ging iets mis']);
}
