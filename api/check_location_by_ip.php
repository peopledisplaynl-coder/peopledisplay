<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * WiFi-inchecken: bij welke locatie hoort deze verbinding, en wat is de status van de medewerker?
 * /api/check_location_by_ip.php?employee_id=E001
 *
 * Sinds 2.22.0:
 * - Het IP-adres stelt de server zelf vast (REMOTE_ADDR). Een meegestuurd ?ip= wordt genegeerd,
 *   zodat een telefoon niet kan doen alsof hij op kantoor is.
 * - Alleen voor ingelogde gebruikers.
 * - Geeft in één antwoord ook de status van de medewerker terug, zodat de app niet drie keer
 *   per minuut hoeft te vragen.
 *
 * Antwoord: found (true/false), unknown (true als de server het niet kan beoordelen: de app moet
 * dan niets doen), location, checkin_location (waar de medewerker zou inchecken), employee.
 */

header('Content-Type: application/json');
header('Cache-Control: no-store');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/wifi_helper.php';

if (!requireAuth()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Niet ingelogd']);
    exit;
}
require_once __DIR__ . '/../includes/edition.php';
pd_block_if_only_infoscreen($db, true);

try {
    $ip = pd_wifi_client_ip();
    if ($ip === '') {
        echo json_encode(['success' => true, 'found' => false, 'unknown' => true, 'reason' => 'no_ip']);
        exit;
    }

    // De medewerker (voor de status en de thuislocatie); mag ontbreken
    $employee = null;
    $employeeId = (string)($_GET['employee_id'] ?? '');
    if ($employeeId !== '' && strlen($employeeId) <= 50) {
        $st = $db->prepare("SELECT employee_id, naam, functie, status, locatie, home_locatie, allow_manual_location_change, visible_locations,
                                   CASE WHEN sub_status_until IS NOT NULL AND sub_status_until < NOW() THEN NULL ELSE sub_status END AS sub_status
                            FROM employees WHERE employee_id = ? AND actief = 1 LIMIT 1");
        $st->execute([$employeeId]);
        $employee = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    $employeeOut = $employee ? [
        'employee_id' => $employee['employee_id'],
        'naam' => $employee['naam'],
        'functie' => $employee['functie'],
        'status' => $employee['status'],
        'sub_status' => $employee['sub_status'],
        'locatie' => $employee['locatie'],
    ] : null;

    $rows = pd_wifi_load_locations($db);
    $matches = pd_wifi_find_locations($rows, $ip);

    if (!$matches) {
        // Past het IP-adres nergens: dan weten we alleen dat de telefoon "ergens anders" is als er
        // voor deze soort adres (IPv4 of IPv6) iets is ingesteld. Anders kan de server er niets over zeggen.
        $family = pd_wifi_family($ip);
        $unknown = !$rows || !pd_wifi_family_configured($rows, $family);
        echo json_encode([
            'success' => true,
            'found' => false,
            'unknown' => $unknown,
            'reason' => $unknown ? 'not_configured_for_ipv' . $family : null,
            'employee' => $employeeOut,
        ]);
        exit;
    }

    $loc = pd_wifi_choose($matches, $employee['home_locatie'] ?? ($employee['locatie'] ?? null));
    $checkin = $employee ? pd_wifi_checkin_location($employee, $loc['location_name'], $loc['id'] ?? null) : $loc['location_name'];

    echo json_encode([
        'success' => true,
        'found' => true,
        'unknown' => false,
        'location' => [
            'id' => (int)$loc['id'],
            'name' => $loc['location_name'],
            'code' => $loc['location_code'],
        ],
        'checkin_location' => $checkin,
        'match_type' => $loc['match_type'],
        'employee' => $employeeOut,
    ]);
} catch (Throwable $e) {
    error_log('check_location_by_ip.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Er ging iets mis. Probeer het later opnieuw.']);
}
