<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * BESTANDSNAAM: visitor_checkin.php
 * LOCATIE:      api/
 *
 * Visitor check-in / check-out API (aanmeldscherm, knoppen bij Verwachte bezoekers).
 *   checkin:  AANGEMELD (of, bij een meerdaags bezoek, een eerdere dag vertrokken) → BINNEN
 *   checkout: BINNEN → VERTROKKEN
 * Alleen POST vanaf deze website, ingelogd, met bezoekersregistratie in de licentie.
 */

header('Content-Type: application/json');

require_once __DIR__ . '/../includes/session_boot.php';
pd_session_start();
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/license_check.php';
require_once __DIR__ . '/../includes/request_guard.php';
require_once __DIR__ . '/../includes/email_helper.php'; // laadt ook visitor_helper.php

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
        throw new InvalidArgumentException('Visitor ID ontbreekt');
    }

    $visitor_id = (int)$input['visitor_id'];
    $action = $input['action'] ?? 'checkin';

    if ($action === 'checkin') {
        $stmt = $db->prepare("
            UPDATE visitors
            SET status = 'BINNEN',
                checked_in_at = NOW(),
                checked_out_at = NULL
            WHERE id = ?
              AND " . PD_VISITOR_CAN_CHECKIN_SQL . "
              AND " . PD_VISITOR_TODAY_SQL . "
        ");
        $stmt->execute([$visitor_id]);

        if ($stmt->rowCount() === 0) {
            throw new InvalidArgumentException('Bezoeker niet gevonden, al ingecheckt of niet verwacht vandaag');
        }

        // De contactpersoon krijgt een melding, zoals bij inchecken via de e-maillink.
        // Een mislukte mail mag het inchecken niet tegenhouden.
        try {
            sendEmployeeNotification($db, $visitor_id, 'checkin');
        } catch (Throwable $e) {
            error_log('visitor_checkin.php notification: ' . $e->getMessage());
        }

        echo json_encode([
            'success' => true,
            'message' => 'Bezoeker succesvol ingecheckt',
            'visitor_id' => $visitor_id,
            'status' => 'BINNEN',
            'timestamp' => date('Y-m-d H:i:s')
        ]);

    } elseif ($action === 'checkout') {
        $stmt = $db->prepare("
            UPDATE visitors
            SET status = 'VERTROKKEN',
                checked_out_at = NOW()
            WHERE id = ?
              AND status = 'BINNEN'
        ");
        $stmt->execute([$visitor_id]);

        if ($stmt->rowCount() === 0) {
            throw new InvalidArgumentException('Bezoeker niet gevonden of al uitgecheckt');
        }

        echo json_encode([
            'success' => true,
            'message' => 'Bezoeker succesvol uitgecheckt',
            'visitor_id' => $visitor_id,
            'status' => 'VERTROKKEN',
            'timestamp' => date('Y-m-d H:i:s')
        ]);

    } else {
        throw new InvalidArgumentException('Ongeldige actie');
    }

} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => pd_public_error($e)]);
} catch (Throwable $e) {
    error_log('visitor_checkin.php error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Er ging iets mis. Probeer het opnieuw.']);
}
