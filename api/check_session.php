<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * Filename: check_session.php
 * Location: /api/check_session.php
 * 
 * Simple session validity checker
 * Returns JSON: {"valid": true/false}
 */

header('Content-Type: application/json');
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

require_once __DIR__ . '/../includes/session_boot.php';
pd_session_start();
// 2.18.5: db.php eerst, voor het automatisch inloggen met "Blijf ingelogd" (daar zit het in)
require_once __DIR__ . '/../includes/db.php';

$valid = isset($_SESSION['user_id']) && !empty($_SESSION['user_id']);

echo json_encode([
    'valid' => $valid,
    'user_id' => $valid ? $_SESSION['user_id'] : null
]);
