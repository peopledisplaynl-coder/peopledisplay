<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * BESTANDSNAAM: get_todays_visitors.php
 * LOCATIE: /api/get_todays_visitors.php
 * BESCHRIJVING: Get today's visitors + multi-day visitors
 * VERSIE: 2.0 - Multi-day support
 */

require_once __DIR__ . '/../includes/session_boot.php';
pd_session_start();
header('Content-Type: application/json');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/visitor_helper.php';

// Beveiliging: alleen voor ingelogde gebruikers (gewone inlog of kiosk-inlog)
header('Content-Type: application/json');
if (!requireAuth()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Niet ingelogd']);
    exit;
}

try {
    // Verwacht vandaag: aangemeld en vandaag aan de beurt, of binnen. Bij een meerdaags bezoek staat
    // iemand die gisteren is vertrokken vandaag weer als verwacht (hij checkt elke dag opnieuw in).
    $stmt = $db->prepare("
        SELECT 
            id,
            voornaam,
            achternaam,
            bedrijf,
            locatie,
            tijd,
            status,
            bezoek_datum,
            is_multi_day,
            start_date,
            end_date,
            created_at
        FROM visitors
        WHERE " . PD_VISITOR_TODAY_SQL . "
        AND (status = 'BINNEN' OR " . PD_VISITOR_CAN_CHECKIN_SQL . ")
        ORDER BY 
            CASE WHEN status = 'BINNEN' THEN 1 ELSE 2 END,
            tijd ASC
    ");
    
    $stmt->execute();
    $visitors = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Format output
    $formatted = array_map(function($v) {
        return [
            'id' => $v['id'],
            'naam' => $v['voornaam'] . ' ' . $v['achternaam'],
            'bedrijf' => $v['bedrijf'] ?: '-',
            'locatie' => $v['locatie'],
            'tijd' => pd_visitor_time_text($v['tijd']),
            'status' => $v['status'] === 'BINNEN' ? 'BINNEN' : 'AANGEMELD', // ook een meerdaagse bezoeker die gisteren vertrok
            'is_multi_day' => (bool)$v['is_multi_day'],
            'date_display' => pd_visitor_date_text($v)
        ];
    }, $visitors);
    
    echo json_encode([
        'success' => true,
        'count' => count($formatted),
        'visitors' => $formatted
    ]);
    
} catch (Exception $e) {
    error_log('get_todays_visitors.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Bezoekers konden niet worden geladen'
    ]);
}
