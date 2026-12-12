<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * Get single employee by ID
 * /api/get_employee.php?id=EMP123
 * 
 * VERSIE: 2.1 - Verlopen sub-status wordt getoond als leeg, zonder te schrijven
 */

header('Content-Type: application/json');
require_once __DIR__ . '/../includes/db.php';

// Beveiliging: alleen voor ingelogde gebruikers (gewone inlog of kiosk-inlog)
header('Content-Type: application/json');
if (!requireAuth()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Niet ingelogd']);
    exit;
}

// 2.19.0: een gebruiker met "Alleen infoscherm" krijgt geen medewerkergegevens
require_once __DIR__ . '/../includes/edition.php';
pd_block_if_only_infoscreen($db, true);

$employee_id = $_GET['id'] ?? '';

if (empty($employee_id)) {
    echo json_encode(['success' => false, 'error' => 'No employee ID provided']);
    exit;
}

// 2.22.0: deze aanroep schrijft niets meer. De app roept hem elke paar tientallen seconden aan en
// elke aanroep gaf een UPDATE voor alle medewerkers. Verlopen subknoppen worden bij de gewone
// medewerkerslijst opgeruimd (admin/api/employees_api.php); hier tonen we ze alleen als verlopen.

try {
    $stmt = $db->prepare("
        SELECT 
            employee_id,
            naam,
            functie,
            afdeling,
            locatie,
            foto_url,
            bhv,
            status,
            CASE WHEN sub_status_until IS NOT NULL AND sub_status_until < NOW() THEN NULL ELSE sub_status END AS sub_status,
            CASE WHEN sub_status_until IS NOT NULL AND sub_status_until < NOW() THEN NULL ELSE sub_status_until END AS sub_status_until
        FROM employees
        WHERE employee_id = ? AND actief = 1
        LIMIT 1
    ");
    
    $stmt->execute([$employee_id]);
    $employee = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($employee) {
        echo json_encode([
            'success' => true,
            'employee' => $employee
        ]);
    } else {
        echo json_encode([
            'success' => false,
            'error' => 'Employee not found'
        ]);
    }
    
} catch (Exception $e) {
    error_log('get_employee.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Er ging iets mis. Probeer het later opnieuw.'
    ]);
}
