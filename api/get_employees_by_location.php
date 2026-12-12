<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * BESTANDSNAAM: get_employees_by_location.php
 * LOCATIE: /api/get_employees_by_location.php
 * VERSIE: 2.2 - Voornaam + Achternaam + Sub-status expiry check
 */

header('Content-Type: application/json');

require_once __DIR__ . '/../includes/db.php';

$locatie = $_GET['locatie'] ?? '';

if (empty($locatie)) {
    echo json_encode([
        'success' => false,
        'error' => 'Geen locatie opgegeven'
    ]);
    exit;
}

// Dit is een openbaar eindpunt (bezoekersformulier): het geeft alleen namen terug en schrijft niets weg.
// (Tot 2.20 zette elke aanroep ook verlopen sub-statussen terug; dat doen de andere API's en de cron al.)

try {
    // Get employees for this location
    $stmt = $db->prepare("
        SELECT 
            employee_id,
            CONCAT(TRIM(Voornaam), ' ', TRIM(Achternaam)) as naam,
            functie
        FROM employees
        WHERE locatie = ?
        AND actief = 1
        ORDER BY Voornaam, Achternaam
    ");
    
    $stmt->execute([$locatie]);
    $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Filter out empty names
    $employees = array_filter($employees, function($emp) {
        return !empty(trim($emp['naam']));
    });
    
    echo json_encode([
        'success' => true,
        'count' => count($employees),
        'employees' => array_values($employees),
        'expired_reset' => $reset_count // ℹ️ Info voor debugging
    ]);
    
} catch (Exception $e) {
    error_log('get_employees_by_location: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Kon medewerkers niet laden'
    ]);
}
