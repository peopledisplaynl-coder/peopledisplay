<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * BESTANDSNAAM: get_visitors_inside.php
 * LOCATIE: /api/get_visitors_inside.php
 * BESCHRIJVING: Get visitors with status BINNEN (checked in)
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
    // Get visitors currently inside (BINNEN status)
    // Include multi-day visitors within their date range
    $stmt = $db->prepare("
        SELECT 
            id,
            voornaam,
            achternaam,
            bedrijf,
            locatie,
            tijd,
            status,
            checked_in_at,
            bezoek_datum,
            is_multi_day,
            start_date,
            end_date,
            created_at
        FROM visitors
        WHERE status = 'BINNEN'
        AND " . PD_VISITOR_TODAY_SQL . "
        ORDER BY checked_in_at ASC, tijd ASC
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
            'status' => $v['status'],
            'checked_in_at' => $v['checked_in_at'], // shown as check-in time on the screen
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
    error_log('get_visitors_inside.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Bezoekers konden niet worden geladen'
    ]);
}
