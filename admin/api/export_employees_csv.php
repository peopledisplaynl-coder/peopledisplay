<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * ═══════════════════════════════════════════════════════════════════
 * BESTANDSNAAM: export_employees_csv.php
 * LOCATIE:      /admin/api/export_employees_csv.php
 * BESCHRIJVING: Export employees to CSV
 * ═══════════════════════════════════════════════════════════════════
 */

require_once __DIR__ . '/../../includes/session_boot.php';
pd_session_start();
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/birthday.php';

// Iedere rol die ook de medewerkersbeheerpagina mag gebruiken (zelfde set als
// requireAdmin() in admin/auth_helper.php) mag ook medewerkers exporteren.
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? 'user', ['admin', 'superadmin', 'employee_manager', 'user_manager'])) {
    die('Unauthorized');
}

try {
    // Birthday column exists once the migrations have run
    $hasBirthday = (bool)$db->query("SHOW COLUMNS FROM employees LIKE 'verjaardag'")->fetch();

    // Get all active employees
    $stmt = $db->query("
        SELECT 
            employee_id,
            voornaam,
            achternaam,
            naam,
            functie,
            afdeling,
            locatie,
            bhv,
            foto_url,
            notities,
            status" . ($hasBirthday ? ", verjaardag" : "") . "
        FROM employees
        WHERE actief = 1
        ORDER BY achternaam, voornaam
    ");
    
    $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Set headers for CSV download
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="employees_export_' . date('Y-m-d_His') . '.csv"');
    
    // Open output stream
    $output = fopen('php://output', 'w');
    
    // Add BOM for Excel UTF-8 compatibility
    fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));
    
    // CSV Headers
    fputcsv($output, [
        'employee_id',
        'voornaam',
        'achternaam',
        'naam',
        'functie',
        'afdeling',
        'locatie',
        'bhv',
        'foto_url',
        'notities',
        'status',
        'verjaardag'
    ], ',', '"', '\\');
    
    // Write data
    foreach ($employees as $emp) {
        fputcsv($output, [
            $emp['employee_id'],
            $emp['voornaam'],
            $emp['achternaam'],
            $emp['naam'],
            $emp['functie'],
            $emp['afdeling'],
            $emp['locatie'],
            $emp['bhv'],
            $emp['foto_url'],
            $emp['notities'],
            $emp['status'],
            pd_birthday_display($emp['verjaardag'] ?? null)
        ], ',', '"', '\\');
    }
    
    fclose($output);
    exit;
    
} catch (Exception $e) {
    die('Export failed: ' . $e->getMessage());
}
