<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * Update Employee Status (WiFi Auto Check-in)
 * /api/update_employee_status.php   POST {"employee_id": "...", "status": "IN" | "OUT"}
 *
 * Sinds 2.22.0:
 * - Inchecken (IN) kan alleen als de server zelf ziet dat de verbinding bij een locatie hoort
 *   (zelfde controle als check_location_by_ip.php). Op welke locatie de medewerker wordt ingecheckt,
 *   bepaalt de server: de eigen locatie, of de WiFi-locatie als de medewerker daar mag wisselen.
 *   Een meegestuurde locatie wordt genegeerd.
 * - Uitchecken (OUT) werkt precies als gewoon uitchecken: subknop weg en de locatie terug naar de
 *   thuislocatie (voorheen bleven de subknop en de bezochte locatie staan).
 * - Alleen IN of OUT; geen databasetekst meer in foutmeldingen.
 */

header('Content-Type: application/json');
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/request_guard.php';
require_once __DIR__ . '/../includes/wifi_helper.php';

// Beveiliging: alleen voor ingelogde gebruikers (gewone inlog of kiosk-inlog)
if (!requireAuth()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Niet ingelogd']);
    exit;
}

// 2.19.0: een gebruiker met "Alleen infoscherm" krijgt geen medewerkergegevens
require_once __DIR__ . '/../includes/edition.php';
pd_block_if_only_infoscreen($db, true);

// Beveiliging: wijzigen mag alleen via POST vanaf de eigen website
pd_require_post_same_origin();

$data = json_decode((string)file_get_contents('php://input'), true);
$data = is_array($data) ? $data : [];

$employee_id = trim((string)($data['employee_id'] ?? ''));
$status = strtoupper(trim((string)($data['status'] ?? '')));

if ($employee_id === '' || strlen($employee_id) > 50 || !in_array($status, ['IN', 'OUT'], true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Ongeldige gegevens']);
    exit;
}

try {
    $st = $db->prepare("SELECT employee_id, status, sub_status, locatie, home_locatie, allow_manual_location_change, visible_locations
                        FROM employees WHERE employee_id = ? AND actief = 1 LIMIT 1");
    $st->execute([$employee_id]);
    $emp = $st->fetch(PDO::FETCH_ASSOC);
    if (!$emp) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Medewerker niet gevonden']);
        exit;
    }

    $oldStatus = (string)$emp['status'];
    $newLocatie = (string)$emp['locatie'];

    if ($status === 'IN') {
        // Staat al op IN: niets aanpassen (de subknop, bijvoorbeeld THUISWERKEN, blijft dan staan)
        if ($oldStatus === 'IN') {
            echo json_encode(['success' => true, 'unchanged' => true, 'employee_id' => $employee_id, 'status' => 'IN', 'locatie' => $emp['locatie']]);
            exit;
        }
        // De server moet zelf zien dat de verbinding bij een locatie hoort
        $ip = pd_wifi_client_ip();
        $matches = $ip !== '' ? pd_wifi_find_locations(pd_wifi_load_locations($db), $ip) : [];
        $loc = pd_wifi_choose($matches, $emp['home_locatie'] ?? $emp['locatie']);
        if (!$loc) {
            http_response_code(403);
            echo json_encode(['success' => false, 'code' => 'not_on_location', 'error' => 'Je bent niet verbonden met het netwerk van een locatie.']);
            exit;
        }
        $newLocatie = pd_wifi_checkin_location($emp, $loc['location_name']);
        $upd = $db->prepare("UPDATE employees SET status = 'IN', sub_status = NULL, sub_status_until = NULL, locatie = ?, tijdstip = NOW()
                             WHERE employee_id = ? AND actief = 1");
        $upd->execute([$newLocatie, $employee_id]);
    } else {
        if ($oldStatus === 'OUT') {
            echo json_encode(['success' => true, 'unchanged' => true, 'employee_id' => $employee_id, 'status' => 'OUT', 'locatie' => $emp['locatie']]);
            exit;
        }
        // Net als gewoon uitchecken (admin/api/employees_api.php): subknop weg, locatie terug naar de thuislocatie
        $newLocatie = trim((string)$emp['home_locatie']) !== '' ? (string)$emp['home_locatie'] : (string)$emp['locatie'];
        $upd = $db->prepare("UPDATE employees SET status = 'OUT', sub_status = NULL, sub_status_until = NULL,
                                    locatie = COALESCE(home_locatie, locatie), tijdstip = NOW()
                             WHERE employee_id = ? AND actief = 1");
        $upd->execute([$employee_id]);
    }

    // Audit log
    try {
        $auditStmt = $db->prepare("INSERT INTO employee_audit (employee_id, action, field_changed, old_value, new_value, changed_by, ip_address, user_agent) VALUES (?, 'STATUS_CHANGE', 'status', ?, ?, NULL, ?, ?)");
        $auditStmt->execute([
            $employee_id,
            $oldStatus,
            $status . ' (WiFi auto' . ($status === 'IN' ? ', ' . $newLocatie : '') . ')',
            $_SERVER['REMOTE_ADDR'] ?? null,
            substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null,
        ]);
    } catch (Throwable $ae) {
        error_log('Audit log failed: ' . $ae->getMessage());
    }

    echo json_encode([
        'success' => true,
        'employee_id' => $employee_id,
        'status' => $status,
        'locatie' => $newLocatie,
        'timestamp' => date('Y-m-d H:i:s'),
    ]);
} catch (Throwable $e) {
    error_log('update_employee_status.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Er ging iets mis. Probeer het later opnieuw.']);
}
