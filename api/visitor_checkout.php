<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * API: Visitor Check-Out
 * Updates visitor status from BINNEN to VERTROKKEN (aanmeldscherm, knop Check Out).
 * Alleen POST vanaf deze website, ingelogd, met bezoekersregistratie in de licentie.
 */

header('Content-Type: application/json');

require_once __DIR__ . '/../includes/session_boot.php';
pd_session_start();
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/license_check.php';
require_once __DIR__ . '/../includes/request_guard.php';
require_once __DIR__ . '/../includes/visitor_helper.php';

pd_require_post_same_origin();

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Niet ingelogd']);
    exit;
}
if (!pd_visitor_available($db)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Bezoekersregistratie is niet beschikbaar']);
    exit;
}

try {
    $input = json_decode(file_get_contents('php://input'), true);

    if (!is_array($input) || !isset($input['visitor_id'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Visitor ID ontbreekt']);
        exit;
    }

    $visitorId = (int)$input['visitor_id'];

    $stmt = $db->prepare("
        UPDATE visitors
        SET status = 'VERTROKKEN',
            checked_out_at = NOW()
        WHERE id = ?
          AND status = 'BINNEN'
    ");
    $stmt->execute([$visitorId]);

    if ($stmt->rowCount() === 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Bezoeker niet gevonden of al uitgecheckt']);
        exit;
    }

    echo json_encode([
        'success' => true,
        'message' => 'Bezoeker succesvol uitgecheckt',
        'visitor_id' => $visitorId,
        'status' => 'VERTROKKEN',
        'timestamp' => date('Y-m-d H:i:s')
    ]);

} catch (Throwable $e) {
    error_log('visitor_checkout.php error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Er ging iets mis. Probeer het opnieuw.']);
}
