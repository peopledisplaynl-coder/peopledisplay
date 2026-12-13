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
require_once __DIR__ . '/../../includes/employee_csv.php';

// Iedere rol die ook de medewerkersbeheerpagina mag gebruiken (zelfde set als
// requireAdmin() in admin/auth_helper.php) mag ook medewerkers exporteren.
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? 'user', ['admin', 'superadmin', 'employee_manager', 'user_manager'])) {
    die('Unauthorized');
}

try {
    // Birthday column exists once the migrations have run
    $hasBirthday = (bool)$db->query("SHOW COLUMNS FROM employees LIKE 'verjaardag'")->fetch();

    // Alle actieve medewerkers, met alle kolommen die de import ook kan lezen
    $employees = $db->query("
        SELECT employee_id, voornaam, achternaam, naam, functie, afdeling, locatie, bhv,
               email, telefoon, foto_url, notities, status" . ($hasBirthday ? ", verjaardag" : "") . "
        FROM employees
        WHERE actief = 1
        ORDER BY achternaam, voornaam
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Puntkomma is wat Nederlandse Excel verwacht (met komma komt alles in één kolom). De import
    // herkent komma, puntkomma en tab zelf.
    $delimiter = ($_GET['scheiding'] ?? '') === 'komma' ? ',' : ';';

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="medewerkers_export_' . date('Y-m-d_His') . '.csv"');
    header('X-Content-Type-Options: nosniff');

    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF"); // BOM zodat Excel de UTF-8 tekens goed toont

    fputcsv($output, PD_CSV_EXPORT_COLUMNS, $delimiter, '"', '');
    foreach ($employees as $emp) {
        $emp['verjaardag'] = pd_birthday_display($emp['verjaardag'] ?? null);
        $line = [];
        foreach (PD_CSV_EXPORT_COLUMNS as $col) {
            $line[] = pd_csv_safe_cell($emp[$col] ?? '');
        }
        fputcsv($output, $line, $delimiter, '"', '');
    }

    fclose($output);
    exit;

} catch (Throwable $e) {
    error_log('export_employees_csv: ' . $e->getMessage());
    die('Export mislukt');
}
