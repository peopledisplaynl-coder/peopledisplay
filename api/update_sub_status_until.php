<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * ============================================================
 * File: api/update_sub_status_until.php
 * Location: /api/update_sub_status_until.php
 * 
 * VERSION: 2.1 - FIXED PARAMETER NAME + EXPIRY SUPPORT
 * LAST UPDATED: 2026-01-24
 * 
 * FIX: Changed until_date to until (matches app.js)
 * ============================================================
 */

require_once __DIR__ . '/../includes/session_boot.php';
pd_session_start();
header('Content-Type: application/json');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/audit_helper.php';

// Check authentication
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

// 2.23.1: wijzigen alleen via POST vanaf de eigen website
require_once __DIR__ . '/../includes/request_guard.php';
pd_require_post_same_origin();

// 2.19.0: een gebruiker met "Alleen infoscherm" krijgt geen medewerkergegevens
require_once __DIR__ . '/../includes/edition.php';
pd_block_if_only_infoscreen($db, true);

// Get parameters
$employee_id = $_POST['employee_id'] ?? null;
$button_number = $_POST['button_number'] ?? null;
$until = trim((string)($_POST['until'] ?? ''));  // app.js stuurt "until" (sinds 2.1)

if (!$employee_id || !$button_number) {
    echo json_encode(['success' => false, 'error' => 'Missing employee_id or button_number']);
    exit;
}

// Map button NUMBER to LABEL (database waarde)
$label_map = [
    '1' => 'BUTTON1',  // Button 1 → BUTTON1 (roze)
    '2' => 'BUTTON2',  // Button 2 → BUTTON2 (paars)
    '3' => 'BUTTON3'   // Button 3 → BUTTON3 (groen)
];

if (!isset($label_map[$button_number])) {
    echo json_encode(['success' => false, 'error' => 'Invalid button_number: ' . $button_number]);
    exit;
}

// Database label (BUTTON1/2/3)
$sub_status_label = $label_map[$button_number];

// 2.24.2: de einddatum moet een echte datum met tijd zijn ("2026-12-24 17:30:00"; tijd zonder seconden of
// alleen een datum mag ook). Voorheen werd alles doorgegeven aan de database: een lege of onzinnige waarde
// gaf een databasefout of een nul-datum waardoor de status direct weer verliep.
$untilDt = false;
foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $fmt) {
    $dt = DateTime::createFromFormat('!' . $fmt, $until);
    $err = DateTime::getLastErrors();
    if ($dt !== false && (!$err || ($err['warning_count'] === 0 && $err['error_count'] === 0))) {
        $untilDt = $dt;
        if ($fmt === 'Y-m-d') {
            $untilDt->setTime(23, 59, 0);   // alleen een datum = tot het einde van die dag
        }
        break;
    }
}
if ($untilDt === false) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Ongeldige einddatum. Kies een datum en tijd.']);
    exit;
}
// Een uur marge voor verschil tussen de klok van het apparaat en de server; niet meer dan 2 jaar vooruit
$nowTs = time();
if ($untilDt->getTimestamp() < $nowTs - 3600 || $untilDt->getTimestamp() > $nowTs + 2 * 365 * 86400) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'De einddatum moet in de toekomst liggen (maximaal 2 jaar vooruit).']);
    exit;
}
$until = $untilDt->format('Y-m-d H:i:s');

try {
    // 2.23.0: stand van vóór de wijziging, voor de audit log
    $auditOld = pd_audit_employee_state($db, (string)$employee_id);

    // Update employee met sub_status EN sub_status_until
    $stmt = $db->prepare("
        UPDATE employees 
        SET 
            status = 'IN',
            sub_status = ?,
            sub_status_type = ?,
            sub_status_until = ?,
            tijdstip = NOW(),
            updated_at = NOW()
        WHERE employee_id = ?
          AND actief = 1
    ");
    
    $stmt->execute([
        $sub_status_label,  // BUTTON1/2/3
        $button_number,     // 1/2/3
        $until,            // 2026-01-24 17:00:00
        $employee_id
    ]);
    
    $rows_affected = $stmt->rowCount();
    
    if ($rows_affected > 0) {
        $auditAfter = pd_audit_employee_state($db, (string)$employee_id);
        if ($auditAfter) pd_audit_status_change($db, (string)$employee_id, $auditOld, $auditAfter);
        echo json_encode([
            'success' => true,
            'employee_id' => $employee_id,
            'sub_status' => $sub_status_label,
            'sub_status_until' => $until,
            'button_number' => $button_number,
            'rows_affected' => $rows_affected
        ]);
    } else {
        echo json_encode([
            'success' => false,
            'error' => 'No rows updated - employee not found: ' . $employee_id
        ]);
    }
    
} catch (PDOException $e) {
    error_log('Database error in update_sub_status_until: ' . $e->getMessage());
    echo json_encode([
        'success' => false,
        'error' => 'Database error: ' . pd_public_error($e)
    ]);
}
