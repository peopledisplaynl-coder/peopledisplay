<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
// ============================================
// GET ONLINE USERS API
// ============================================
// File: admin/api/get_online_users.php
// Install location: /admin/api/get_online_users.php
// ============================================

require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/session_tracker.php';
require_once __DIR__ . '/../auth_helper.php';

header('Content-Type: application/json');

// Require admin access, with the right to manage users (2.23.0)
requireAdmin();
if (!hasAdminFeature('manage_users') || !in_array($_SESSION['role'] ?? '', ['admin', 'superadmin'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Geen toegang']);
    exit;
}

try {
    $tracker = new SessionTracker($db);
    
    // Oude regels opruimen (sinds 2.23.0 wordt niemand meer uitgelogd door deze pagina)
    $tracker->cleanupExpiredSessions();
    
    // Get all active sessions
    $sessions = $tracker->getActiveSessions();
    
    // Get total count
    $total_count = $tracker->getActiveSessionCount();
    
    // Count by status
    $status_counts = [
        'online' => 0,
        'idle' => 0,
        'away' => 0
    ];
    
    foreach ($sessions as $session) {
        if (isset($status_counts[$session['status']])) {
            $status_counts[$session['status']]++;
        }
    }
    
    echo json_encode([
        'success' => true,
        'sessions' => $sessions,
        'total_count' => $total_count,
        'status_counts' => $status_counts,
        'timestamp' => date('Y-m-d H:i:s')
    ]);
    
} catch (Throwable $e) {
    error_log('get_online_users.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Gegevens laden is niet gelukt'
    ]);
}
