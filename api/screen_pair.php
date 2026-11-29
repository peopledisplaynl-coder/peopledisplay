<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * screen_pair.php
 * Upload naar: /api/screen_pair.php
 *
 * Pairing status of the screen device in this browser (2.11.0), asked by scherm.php every
 * few seconds: {"status": "pending"|"active"|"expired"|"none"}. Uses only the device cookie;
 * it never reveals or accepts a pairing code.
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/infoscreen.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$device = pd_dev_current($db);
$status = 'none';
if ($device) {
    $status = $device['status'] === 'active' ? 'active'
        : (strtotime((string)$device['pair_expires_at']) > time() ? 'pending' : 'expired');
}
echo json_encode(['status' => $status]);
