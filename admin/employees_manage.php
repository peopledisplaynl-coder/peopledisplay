<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
// 🔄 CACHE BUSTER - Force reload (if opcache is available)
if (function_exists('opcache_invalidate')) {
    opcache_invalidate(__FILE__, true);
}
/**
 * BESTANDSNAAM: employees_manage.php
 * LOCATIE: /admin/employees_manage.php
 * VERSIE: 2.4 - Afdelingen fix + Cache buster
 */

require_once __DIR__ . '/../includes/session_boot.php';
pd_session_start();
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/license_check.php';
require_once __DIR__ . '/../includes/birthday.php';
require_once __DIR__ . '/../includes/audit_helper.php';
require_once __DIR__ . '/../includes/media.php';
require_once 'auth_helper.php';
requireAdmin();

$message = '';
if (!empty($_SESSION['pd_flash'])) {
    $message = $_SESSION['pd_flash'];
    unset($_SESSION['pd_flash']);
}
$error      = '';
$limitAlert = null;

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    
    if ($action === 'create') {
        // Check license limit before proceeding with creation
        if (!canAddEmployee()) {
            $limits = getTierLimits();
            $limitAlert = getLimitExceededMessage('employees', $limits['max_employees']);
        } else {
        $employee_id = 'EMP' . time() . rand(100, 999);
        $voornaam = trim($_POST['voornaam']);
        $achternaam = trim($_POST['achternaam']);
        $email = trim($_POST['email'] ?? '');
        $telefoon = trim($_POST['telefoon'] ?? '');
        $functie = trim($_POST['functie'] ?? '');
        $bhv = isset($_POST['bhv']) ? 'Ja' : 'Nee';
        $afdeling = trim($_POST['afdeling']);
        $locatie = trim($_POST['locatie']);
        $foto_url = trim($_POST['foto_url'] ?? '');
        $notities = trim($_POST['notities'] ?? '');
        
        // Create display naam from voornaam + achternaam
$naam = trim($voornaam . ' ' . $achternaam);
        
        if (empty($voornaam) || empty($achternaam) || empty($afdeling) || empty($locatie)) {
            $error = 'Vul alle verplichte velden in';
        } else {
            try {
               // 🆕 Process visible_locations
$visible_locations = [];
if (isset($_POST['visible_all_locations']) && $_POST['visible_all_locations'] == '1') {
    $visible_locations = ['ALL'];
} elseif (isset($_POST['visible_locations']) && is_array($_POST['visible_locations'])) {
    $visible_locations = array_map('intval', $_POST['visible_locations']);
}
$visible_locations_json = json_encode($visible_locations);

// 🆕 Process allow_manual_location_change
$allow_manual_location_change = isset($_POST['allow_manual_location_change']) && $_POST['allow_manual_location_change'] == '1' ? 1 : 0;

$stmt = $db->prepare("
    INSERT INTO employees (
        employee_id, naam, voornaam, achternaam, 
        email, telefoon, functie, bhv, afdeling, locatie, home_locatie,
        foto_url, notities, status, actief, visible_locations, allow_manual_location_change
    ) VALUES (
        ?, ?, ?, ?,
        ?, ?, ?, ?, ?, ?, ?,
        ?, ?, 'OUT', 1, ?, ?
    )
");

$stmt->execute([
    $employee_id, $naam, $voornaam, $achternaam,
    $email, $telefoon, $functie, $bhv, $afdeling, $locatie, $locatie,
    $foto_url, $notities, $visible_locations_json, $allow_manual_location_change
]);
                $bdayOk = pd_birthday_save($db, (int)$db->lastInsertId(), $_POST['verjaardag'] ?? '');
                pd_audit($db, $employee_id, 'INSERT', 'medewerker', null, $naam . ' (' . $afdeling . ', ' . $locatie . ')');

                $_SESSION['pd_flash'] = "Medewerker succesvol toegevoegd!"
                    . ($bdayOk ? '' : ' (Verjaardag niet opgeslagen: gebruik dag-maand, bijv. 14-03.)');
                header('Location: employees_manage.php?t=' . time());
                exit;
            } catch (PDOException $e) {
                $error = "Fout bij toevoegen: " . pd_public_error($e);
            }
        }
        } // end canAddEmployee check
    }

    if ($action === 'update') {
        $id = $_POST['id'];
        $voornaam = trim($_POST['voornaam']);
        $achternaam = trim($_POST['achternaam']);
        $email = trim($_POST['email'] ?? '');
        $telefoon = trim($_POST['telefoon'] ?? '');
        $functie = trim($_POST['functie'] ?? '');
        $bhv = isset($_POST['bhv']) ? 'Ja' : 'Nee';
        $afdeling = trim($_POST['afdeling']);
        $locatie = trim($_POST['locatie']);
        $foto_url = trim($_POST['foto_url'] ?? '');
        $notities = trim($_POST['notities'] ?? '');
        
        // Update display naam
$naam = trim($voornaam . ' ' . $achternaam);
        
        if (empty($voornaam) || empty($achternaam) || empty($afdeling) || empty($locatie)) {
            $error = 'Vul alle verplichte velden in';
        } else {
            try {
                // 🆕 Process visible_locations
$visible_locations = [];
if (isset($_POST['visible_all_locations']) && $_POST['visible_all_locations'] == '1') {
    $visible_locations = ['ALL'];
} elseif (isset($_POST['visible_locations']) && is_array($_POST['visible_locations'])) {
    $visible_locations = array_map('intval', $_POST['visible_locations']);
}
$visible_locations_json = json_encode($visible_locations);

// 🆕 Process allow_manual_location_change
$allow_manual_location_change = isset($_POST['allow_manual_location_change']) && $_POST['allow_manual_location_change'] == '1' ? 1 : 0;

// The photo before this change: removed below when nothing uses it any more (2.12.0)
$oldPhotoStmt = $db->prepare("SELECT * FROM employees WHERE id = ?");
$oldPhotoStmt->execute([$id]);
$auditOldRow = $oldPhotoStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$oldPhoto = (string)($auditOldRow['foto_url'] ?? '');

$stmt = $db->prepare("
    UPDATE employees SET
        naam = ?, voornaam = ?, achternaam = ?,
        email = ?, telefoon = ?, functie = ?,
        bhv = ?, afdeling = ?, locatie = ?, home_locatie = ?,
        foto_url = ?, notities = ?, visible_locations = ?, allow_manual_location_change = ?
    WHERE id = ?
");

$stmt->execute([
    $naam, $voornaam, $achternaam,
    $email, $telefoon, $functie,
    $bhv, $afdeling, $locatie, $locatie,
    $foto_url, $notities, $visible_locations_json, $allow_manual_location_change, $id
]);
                if ($oldPhoto !== $foto_url) pd_media_forget($db, dirname(__DIR__), $oldPhoto);
                // Audit log (2.23.0): per gewijzigd veld één regel (e-mail en telefoon: alleen dat ze veranderd zijn)
                if ($auditOldRow) {
                    pd_audit_diff($db, (string)$auditOldRow['employee_id'], $auditOldRow, [
                        'naam' => $naam, 'afdeling' => $afdeling, 'locatie' => $locatie, 'home_locatie' => $locatie,
                        'functie' => $functie, 'bhv' => $bhv, 'foto_url' => $foto_url, 'notities' => $notities,
                        'visible_locations' => $visible_locations_json,
                        'allow_manual_location_change' => $allow_manual_location_change,
                    ], ['naam' => 'naam', 'afdeling' => 'afdeling', 'locatie' => 'locatie', 'home_locatie' => 'thuislocatie',
                        'functie' => 'functie', 'bhv' => 'bhv', 'foto_url' => 'foto', 'notities' => 'notities',
                        'visible_locations' => 'zichtbare locaties', 'allow_manual_location_change' => 'locatie wisselen toegestaan']);
                    foreach (['email' => 'e-mailadres', 'telefoon' => 'telefoonnummer'] as $col => $label) {
                        if ((string)($auditOldRow[$col] ?? '') !== (string)$$col) {
                            pd_audit($db, (string)$auditOldRow['employee_id'], 'UPDATE', $label, null, 'gewijzigd');
                        }
                    }
                }
                $bdayOk = pd_birthday_save($db, (int)$id, $_POST['verjaardag'] ?? '');

                $_SESSION['pd_flash'] = "Medewerker bijgewerkt!"
                    . ($bdayOk ? '' : ' (Verjaardag niet opgeslagen: gebruik dag-maand, bijv. 14-03.)');
                header('Location: employees_manage.php?t=' . time());
                exit;
            } catch (PDOException $e) {
                $error = "Fout bij bijwerken: " . pd_public_error($e);
            }
        }
    }
    
    if ($action === 'restore') {
        $id = $_POST['id'];
        try {
            $empStmt = $db->prepare("SELECT employee_id, naam FROM employees WHERE id = ?");
            $empStmt->execute([$id]);
            $empInfo = $empStmt->fetch(PDO::FETCH_ASSOC);

            $stmt = $db->prepare("UPDATE employees SET actief = 1 WHERE id = ?");
            $stmt->execute([$id]);

            // Audit log
            if ($empInfo) {
                $auditStmt = $db->prepare("INSERT INTO employee_audit (employee_id, action, field_changed, old_value, new_value, changed_by, ip_address, user_agent) VALUES (?, 'UPDATE', 'actief', '0', '1', ?, ?, ?)");
                $auditStmt->execute([
                    $empInfo['employee_id'],
                    $_SESSION['user_id'] ?? null,
                    $_SERVER['REMOTE_ADDR'] ?? null,
                    $_SERVER['HTTP_USER_AGENT'] ?? null
                ]);
            }

            $_SESSION['pd_flash'] = "Medewerker hersteld!";
            header('Location: employees_manage.php?inactive=1&t=' . time());
            exit;
        } catch (PDOException $e) {
            $error = "Fout bij herstellen: " . pd_public_error($e);
        }
    }

    if ($action === 'delete') {
        $id = $_POST['id'];
        
        try {
            // Haal medewerker info op voor audit log
            $empStmt = $db->prepare("SELECT employee_id, naam FROM employees WHERE id = ?");
            $empStmt->execute([$id]);
            $empInfo = $empStmt->fetch(PDO::FETCH_ASSOC);

            $stmt = $db->prepare("UPDATE employees SET actief = 0 WHERE id = ?");
            $stmt->execute([$id]);

            // Audit log
            if ($empInfo) {
                $auditStmt = $db->prepare("INSERT INTO employee_audit (employee_id, action, field_changed, old_value, new_value, changed_by, ip_address, user_agent) VALUES (?, 'DELETE', 'actief', '1', '0', ?, ?, ?)");
                $auditStmt->execute([
                    $empInfo['employee_id'],
                    $_SESSION['user_id'] ?? null,
                    $_SERVER['REMOTE_ADDR'] ?? null,
                    $_SERVER['HTTP_USER_AGENT'] ?? null
                ]);
            }
            
            $_SESSION['pd_flash'] = "Medewerker verwijderd (soft delete)";
            header('Location: employees_manage.php?t=' . time());
            exit;
        } catch (PDOException $e) {
            $error = "Fout bij verwijderen: " . pd_public_error($e);
        }
    }
}

// Get all employees — inclusief inactieven als filter aan staat
$showInactive = isset($_GET['inactive']) && $_GET['inactive'] === '1';
$activeFilter = $showInactive ? '' : 'WHERE actief = 1';
$employees = $db->query("
    SELECT * FROM employees 
    $activeFilter
    ORDER BY Voornaam, Achternaam
")->fetchAll(PDO::FETCH_ASSOC);

// Get locations for dropdown
$locations = $db->query("
    SELECT location_name FROM locations WHERE active = 1 ORDER BY location_name
")->fetchAll(PDO::FETCH_COLUMN);

// 🔧 AFDELINGEN: Gebruik ALLEEN afdelingen tabel (zoals frontend!)
$afdelingen = $db->query("
    SELECT afdeling_name 
    FROM afdelingen 
    WHERE active = 1 
    ORDER BY sort_order ASC, afdeling_name ASC
")->fetchAll(PDO::FETCH_COLUMN);
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Medewerkers Beheren - PeopleDisplay</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: Arial, sans-serif; background: #f5f7fa; padding: 20px; }
        .container { max-width: 1400px; margin: 0 auto; }
        h1 { color: #2c3e50; margin-bottom: 20px; }
        .back-link { display: inline-block; margin-bottom: 20px; color: #3498db; text-decoration: none; }
        .back-link:hover { text-decoration: underline; }
        .success { background: #d4edda; color: #155724; padding: 15px; border-radius: 6px; margin-bottom: 20px; }
        .error { background: #f8d7da; color: #721c24; padding: 15px; border-radius: 6px; margin-bottom: 20px; }
        .card { background: white; padding: 25px; border-radius: 8px; box-shadow: 0 2px 8px rgba(0,0,0,0.1); margin-bottom: 20px; }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; margin-bottom: 15px; }
        .form-group { margin-bottom: 15px; }
        label { display: block; margin-bottom: 6px; font-weight: bold; color: #555; }
        label .required { color: #e74c3c; }
        input, select, textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 6px; font-size: 14px; }
        .checkbox-group { display: flex; align-items: center; gap: 10px; padding: 10px 0; }
        .checkbox-group input[type="checkbox"] { width: 20px; height: 20px; cursor: pointer; }
        .checkbox-group label { margin: 0; font-weight: normal; cursor: pointer; }
        button { padding: 10px 20px; border: none; border-radius: 6px; font-weight: bold; cursor: pointer; transition: all 0.3s; }
        .btn-primary { background: #3498db; color: white; }
        .btn-primary:hover { background: #2980b9; }
        .btn-success { background: #27ae60; color: white; }
        .btn-success:hover { background: #229954; }
        .btn-danger { background: #e74c3c; color: white; font-size: 12px; padding: 6px 12px; }
        .btn-danger:hover { background: #c0392b; }
        .btn-warning { background: #f39c12; color: white; }
        .btn-warning:hover { background: #e67e22; }
        
        /* CSV Toolbar */
        .csv-toolbar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; padding: 15px; background: white; border-radius: 8px; box-shadow: 0 2px 8px rgba(0,0,0,0.1); }
        .csv-toolbar h2 { margin: 0; color: #2c3e50; }
        .csv-buttons { display: flex; gap: 10px; }
        .csv-buttons button { font-size: 14px; }
        
        /* Import Modal */
        .modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1000; justify-content: center; align-items: center; }
        .modal.active { display: flex; }
        .modal-content { background: white; padding: 30px; border-radius: 8px; max-width: 600px; width: 90%; box-shadow: 0 4px 20px rgba(0,0,0,0.3); }
        .modal-content h2 { margin-bottom: 20px; color: #2c3e50; }
        .modal-buttons { display: flex; gap: 10px; margin-top: 20px; justify-content: flex-end; }
        .file-input-wrapper { border: 2px dashed #3498db; padding: 30px; text-align: center; border-radius: 6px; margin: 20px 0; cursor: pointer; transition: all 0.3s; }
        .file-input-wrapper:hover { background: #ecf0f1; }
        .file-input-wrapper input[type="file"] { display: none; }
        .file-chosen { margin-top: 10px; color: #27ae60; font-weight: bold; }
        
        table { width: 100%; border-collapse: collapse; margin-top: 20px; }
        th, td { padding: 12px; text-align: left; border-bottom: 1px solid #ddd; }
        th { background: #3498db; color: white; }
        tr:hover { background: #f8f9fa; }
        /* Compacte medewerkerslijst (2.24.1): kleine rijen, één regel per medewerker, knoppen naast elkaar */
        #employees-table > thead > tr > th { padding: 8px 8px; font-size: 13px; }
        #employees-table > tbody > tr[data-employee-id] > td { padding: 4px 8px; font-size: 13px; vertical-align: middle; line-height: 1.3; }
        #employees-table > tbody > tr[data-employee-id] > td:first-child { white-space: nowrap; }
        #employees-table .emp-func { display: inline; color: #777; font-size: 11px; margin: 0 0 0 4px; }
        #employees-table .badge-bhv { white-space: nowrap; }
        #employees-table .emp-photo { width: 28px !important; height: 28px !important; border-width: 2px; }
        #employees-table .emp-photo-none { width: 28px !important; height: 28px !important; font-size: 13px !important; }
        #employees-table .emp-id { font-family: 'Courier New', monospace; font-size: 11px; background: #f0f0f0; padding: 2px 6px; border-radius: 4px; display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; }
        #employees-table .emp-id button { padding: 1px 5px !important; font-size: 10px !important; }
        #employees-table .emp-actions { display: flex; gap: 6px; align-items: center; white-space: nowrap; }
        #employees-table .emp-actions form { margin: 0; display: inline; }
        #employees-table .emp-actions button { font-size: 12px !important; padding: 4px 10px !important; margin: 0 !important; white-space: nowrap; }
        #employees-table .badge { padding: 2px 6px; font-size: 11px; }
        .badge { display: inline-block; padding: 4px 8px; border-radius: 4px; font-size: 12px; }
        .badge-bhv { background: #e74c3c; color: white; }
        .badge-email { background: #27ae60; color: white; }
        .badge-no-email { background: #95a5a6; color: white; }
        small { display: block; color: #666; font-size: 12px; margin-top: 4px; }
        
        /* INLINE ADD FORM STYLING */
        .inline-add-container { margin-bottom: 20px; }
        
        .toggle-add-btn {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 15px 30px;
            font-size: 16px;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            box-shadow: 0 4px 15px rgba(102, 126, 234, 0.3);
            transition: all 0.3s;
            width: 100%;
            text-align: left;
            font-weight: 600;
        }
        
        .toggle-add-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(102, 126, 234, 0.4);
        }
        
        .inline-add-form {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            padding: 25px;
            border-radius: 8px;
            margin-top: 15px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
        }
        
        .inline-form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            margin-bottom: 20px;
        }
        
        .form-field label {
            display: block;
            margin-bottom: 5px;
            font-weight: 600;
            color: white;
            font-size: 13px;
        }
        
        .form-field input,
        .form-field select {
            width: 100%;
            padding: 10px;
            border: 2px solid rgba(255,255,255,0.3);
            border-radius: 6px;
            font-size: 14px;
            background: rgba(255,255,255,0.95);
            transition: all 0.2s;
        }
        
        .form-field input:focus,
        .form-field select:focus {
            outline: none;
            border-color: white;
            background: white;
            box-shadow: 0 0 0 3px rgba(255,255,255,0.2);
        }
        
        .inline-form-actions {
            display: flex;
            gap: 10px;
            justify-content: flex-end;
        }
        
        .inline-form-actions button {
            padding: 12px 24px;
            font-size: 14px;
            font-weight: 600;
        }
        
        .btn-secondary {
            background: rgba(255,255,255,0.2);
            color: white;
            border: 2px solid white;
        }
        
        .btn-secondary:hover {
            background: rgba(255,255,255,0.3);
        }

        .license-limit-alert {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 25px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            gap: 20px;
            margin: 20px 0;
            box-shadow: 0 8px 20px rgba(102, 126, 234, 0.3);
        }
        .license-limit-alert .alert-icon { font-size: 48px; opacity: 0.9; }
        .license-limit-alert .alert-content { flex: 1; }
        .license-limit-alert .alert-content h3 { margin: 0 0 10px 0; font-size: 20px; }
        .license-limit-alert .alert-content p { margin: 5px 0; opacity: 0.95; }
        .license-limit-alert .alert-actions { flex-shrink: 0; }
        .btn-upgrade {
            background: white;
            color: #667eea;
            padding: 12px 30px;
            border-radius: 8px;
            text-decoration: none;
            font-weight: 600;
            white-space: nowrap;
            transition: transform 0.2s;
            display: inline-block;
        }
        .btn-upgrade:hover { transform: scale(1.05); box-shadow: 0 4px 12px rgba(0,0,0,0.2); }

        /* 🆕 MODERNE TOOLBAR — CSV-acties links (secundair), Toevoegen rechts (primair) */
        .page-toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 20px;
        }
        .toolbar-csv-group {
            display: flex;
            align-items: center;
            gap: 10px;
            background: white;
            padding: 10px 16px;
            border-radius: 8px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }
        .toolbar-csv-group .toolbar-label {
            font-size: 12px;
            font-weight: 700;
            color: #8795a1;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-right: 2px;
        }
        .btn-csv-sm {
            background: #f1f3f5;
            color: #495057;
            border: 1px solid #dee2e6;
            padding: 8px 14px;
            font-size: 13px;
            font-weight: 600;
            border-radius: 6px;
        }
        .btn-csv-sm:hover { background: #e9ecef; }

        .btn-add-primary {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 14px 28px;
            font-size: 15px;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            box-shadow: 0 4px 15px rgba(102, 126, 234, 0.35);
            transition: all 0.2s;
            font-weight: 700;
            white-space: nowrap;
        }
        .btn-add-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(102, 126, 234, 0.45);
        }

        /* 🆕 MODERNE BLOKKEN in het toevoegformulier */
        .inline-add-form {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            padding: 20px;
            border-radius: 8px;
            margin-top: 15px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
            max-width: 1100px;
        }
        /* 🆕 CSS Grid met benoemde gebieden: Basisgegevens staat links en
           beslaat de volle hoogte; Organisatie + Foto staan rechtsboven naast
           elkaar; Zichtbaarheid (en in het bewerkformulier ook Opmerkingen)
           vult de rechterkolom daaronder op — in plaats van over de VOLLE
           breedte (incl. onder Basisgegevens) te gaan, wat lege ruimte gaf
           naast de kortere blokken. */
        .form-blocks {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            grid-template-areas:
                "basis org   foto"
                "basis zicht zicht";
            gap: 15px;
            margin-bottom: 18px;
        }
        .form-blocks.form-blocks-edit {
            grid-template-areas:
                "basis org   foto"
                "basis zicht zicht"
                "basis opm   opm";
        }
        @media (max-width: 820px) {
            .form-blocks {
                grid-template-columns: repeat(2, 1fr);
                grid-template-areas:
                    "basis basis"
                    "org   foto"
                    "zicht zicht";
            }
            .form-blocks.form-blocks-edit {
                grid-template-areas:
                    "basis basis"
                    "org   foto"
                    "zicht zicht"
                    "opm   opm";
            }
        }
        @media (max-width: 560px) {
            .form-blocks,
            .form-blocks.form-blocks-edit {
                grid-template-columns: 1fr;
                grid-template-areas:
                    "basis"
                    "org"
                    "foto"
                    "zicht"
                    "opm";
            }
        }
        .form-blocks .block-basis { grid-area: basis; }
        .form-blocks .block-org { grid-area: org; }
        .form-blocks .block-foto { grid-area: foto; }
        .form-blocks .block-zicht { grid-area: zicht; }
        .form-blocks .block-opm { grid-area: opm; }
        .form-block {
            background: rgba(255,255,255,0.08);
            border: 1px solid rgba(255,255,255,0.18);
            border-radius: 10px;
            padding: 16px;
            margin-bottom: 15px;
        }
        .form-blocks .form-block { margin-bottom: 0; }
        .form-block.form-block-full { grid-column: 1 / -1; }
        .form-block-title {
            color: white;
            font-size: 13px;
            font-weight: 700;
            margin-bottom: 12px;
            opacity: 0.9;
            letter-spacing: 0.3px;
        }
        .form-block-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(140px, 180px));
            gap: 10px;
        }
        .form-block-grid .form-field-wide { grid-column: 1 / -1; }
        .form-field input[type="text"],
        .form-field input[type="email"],
        .form-field input[type="tel"],
        .form-field select {
            width: 100%;
        }
        /* Checkbox-velden (BHV'er e.d.) mogen nooit de volle 100%/150px breedte
           van hun form-field erven — anders worden het reuzenvinkjes. */
        .form-field input[type="checkbox"] { width: 16px; max-width: 16px; height: 16px; }

        /* Lichte (witte) variant van dezelfde moderne blokken — gebruikt in het
           bewerkformulier, dat op een licht rijtje i.p.v. het paarse verloop staat */
        .form-block-light {
            background: #f8f9fa;
            border: 1px solid #e2e5e9;
            border-radius: 10px;
            padding: 16px;
            margin-bottom: 15px;
        }
        .form-blocks .form-block-light { margin-bottom: 0; }
        .form-block-light.form-block-full { grid-column: 1 / -1; }
        .form-block-light .form-block-title {
            color: #2c3e50;
            opacity: 1;
        }
        .form-block-light .form-field label { color: #555; }
        .form-block-light .form-field input,
        .form-block-light .form-field select { background: white; border: 1px solid #ddd; }
        .inline-edit-form { max-width: 1100px; }

        /* 🆕 FILTER TOOLBAR — compacte, responsive grid i.p.v. losse selects die
           door de universele input/select/textarea{width:100%} regel hierboven
           elk een volle rij innamen. */
        .filter-toolbar-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
            gap: 12px;
            align-items: center;
        }
        .filter-toolbar-grid input,
        .filter-toolbar-grid select {
            width: 100%;
            padding: 10px;
            border: 2px solid #ddd;
            border-radius: 6px;
        }
        .filter-toolbar-bottom {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            margin-top: 12px;
        }

        /* 🆕 FOTO UPLOAD WIDGET (toevoegen + bewerken) */
        .photo-upload-widget {
            display: flex;
            align-items: center;
            gap: 14px;
        }
        .photo-upload-preview {
            width: 60px;
            height: 60px;
            border-radius: 50%;
            background: rgba(255,255,255,0.15);
            border: 2px dashed rgba(255,255,255,0.4);
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            flex-shrink: 0;
            font-size: 22px;
        }
        .photo-upload-preview img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        .photo-upload-controls { display: flex; flex-direction: column; gap: 6px; width: 170px; }
        .btn-upload-photo {
            display: inline-block;
            background: rgba(255,255,255,0.95);
            color: #4a4a4a;
            padding: 8px 14px;
            border-radius: 6px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            text-align: center;
            transition: all 0.2s;
        }
        .btn-upload-photo:hover { background: white; }
        .photo-status { font-size: 11px; color: rgba(255,255,255,0.85); min-height: 14px; }
        .photo-url-fallback {
            width: 100%;
            padding: 6px 8px;
            border: 1px solid rgba(255,255,255,0.3);
            border-radius: 5px;
            font-size: 11px;
            background: rgba(255,255,255,0.9);
        }
        /* Variant van de upload-widget binnen de (lichte) bewerk-rij */
        .form-group .photo-upload-preview { border-color: #ced4da; background: #f1f3f5; color: #adb5bd; }
        .form-group .photo-status { color: #6c757d; }
        .form-group .btn-upload-photo { background: #e9ecef; color: #495057; }
        .form-group .btn-upload-photo:hover { background: #dee2e6; }
        .form-group .photo-url-fallback { background: white; border: 1px solid #ced4da; color: #495057; }
    </style>
</head>
<body>
    <div class="container">
        <a href="dashboard.php" class="back-link">← Terug naar Dashboard</a>
        
        <h1>👥 Medewerkers Beheren</h1>
        
        <?php if ($message): ?>
            <div class="success">✅ <?= htmlspecialchars($message) ?></div>
        <?php endif; ?>
        
        <?php if ($limitAlert): ?>
            <div class="license-limit-alert">
                <div class="alert-icon"><?= $limitAlert['icon'] ?></div>
                <div class="alert-content">
                    <h3><?= $limitAlert['title'] ?></h3>
                    <p><?= $limitAlert['message'] ?></p>
                    <p><?= $limitAlert['upgradeMessage'] ?></p>
                </div>
                <div class="alert-actions">
                    <a href="license_management.php" class="btn-upgrade">Upgrade Pakket</a>
                </div>
            </div>
        <?php elseif ($error): ?>
            <div class="error">❌ <?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        
        <!-- 🆕 MODERNE TOOLBAR: CSV-acties (secundair, links) + Toevoegen (primair, rechts) -->
        <div class="page-toolbar">
            <div class="toolbar-csv-group">
                <span class="toolbar-label">📊 CSV</span>
                <button onclick="exportCSV()" class="btn-csv-sm">📥 Export</button>
                <button onclick="openImportModal()" class="btn-csv-sm">📤 Import</button>
            </div>
            <button onclick="toggleAddForm()" class="btn-add-primary" id="toggleBtn">
                ➕ Nieuwe Medewerker Toevoegen
            </button>
        </div>

        <!-- COMPACT INLINE ADD FORM — in moderne blokken, alleen essentiële velden -->
        <div class="inline-add-container">
            <div id="inlineAddForm" class="inline-add-form" style="display: none;">
                <form method="POST">
                    <input type="hidden" name="action" value="create">
                    <input type="hidden" name="foto_url" id="add_foto_url" value="">

                    <div class="form-blocks">
                        <div class="form-block block-basis">
                            <div class="form-block-title">👤 Basisgegevens</div>
                            <div class="form-block-grid">
                                <div class="form-field">
                                    <label>Voornaam *</label>
                                    <input type="text" name="voornaam" required placeholder="Jan">
                                </div>
                                <div class="form-field">
                                    <label>Achternaam *</label>
                                    <input type="text" name="achternaam" required placeholder="Jansen">
                                </div>
                                <div class="form-field">
                                    <label>Email</label>
                                    <input type="email" name="email" placeholder="jan@bedrijf.nl">
                                </div>
                                <div class="form-field">
                                    <label>Telefoon</label>
                                    <input type="tel" name="telefoon" placeholder="+31 6 12345678">
                                </div>
                                <div class="form-field">
                                    <label>Verjaardag <small style="font-weight:normal;color:#718096;">(dag-maand, optioneel)</small></label>
                                    <input type="text" name="verjaardag" placeholder="14-03" maxlength="10" title="Dag en maand, bijvoorbeeld 14-03. Alleen invullen als de medewerker op het infoscherm 'Vandaag jarig' wil staan.">
                                </div>
                                <div class="form-field">
                                    <label>Functie</label>
                                    <input type="text" name="functie" placeholder="Pedagogisch medewerker">
                                </div>
                                <div class="form-field">
                                    <label style="display: block; margin-bottom: 8px;">
                                        <input type="checkbox" name="bhv" style="margin-right: 5px;">
                                        BHV'er
                                    </label>
                                </div>
                            </div>
                        </div>

                        <div class="form-block block-org">
                            <div class="form-block-title">🏢 Organisatie</div>
                            <div class="form-block-grid">
                                <div class="form-field">
                                    <label>Afdeling *</label>
                                    <select name="afdeling" required>
                                        <option value="">Selecteer afdeling</option>
                                        <?php foreach ($afdelingen as $afd): ?>
                                            <option value="<?= htmlspecialchars($afd) ?>"><?= htmlspecialchars($afd) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="form-field">
                                    <label>Locatie *</label>
                                    <select name="locatie" required>
                                        <option value="">Selecteer locatie</option>
                                        <?php foreach ($locations as $loc): ?>
                                            <option value="<?= htmlspecialchars($loc) ?>"><?= htmlspecialchars($loc) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                        </div>

                        <div class="form-block block-foto">
                            <div class="form-block-title">📷 Foto (optioneel)</div>
                            <div class="photo-upload-widget">
                                <div class="photo-upload-preview" id="add_photo_preview">
                                    <img id="add_photo_preview_img" style="display:none;" alt="">
                                    <span id="add_photo_placeholder">📷</span>
                                </div>
                                <div class="photo-upload-controls">
                                    <label class="btn-upload-photo">
                                        📤 Foto kiezen
                                        <input type="file" accept="image/*" style="display:none" onchange="uploadEmployeePhoto(this, 'add')">
                                    </label>
                                    <input type="text" class="photo-url-fallback" placeholder="of plak een foto-URL" id="add_foto_url_text" oninput="document.getElementById('add_foto_url').value = this.value;">
                                    <span id="add_photo_status" class="photo-status"></span>
                                </div>
                            </div>
                        </div>

                        <div class="form-block block-zicht">
                            <div class="form-block-title">🌍 Zichtbaarheid op locaties</div>
                            <p style="color: rgba(255,255,255,0.8); font-size: 12px; margin: 0 0 12px 0;">
                                Bepaal op welke locaties deze medewerker zijn/haar kaart moet verschijnen
                            </p>

                            <div style="background: rgba(255,255,255,0.1); padding: 15px; border-radius: 8px; margin-bottom: 15px; border: 2px solid rgba(255,255,255,0.2); max-width: 420px;">
                                <label style="display: flex; align-items: center; gap: 10px; cursor: pointer; font-size: 14px;">
                                    <input
                                        type="checkbox"
                                        id="visible_all_locations"
                                        name="visible_all_locations"
                                        value="1"
                                        onchange="toggleLocationCheckboxes(this); toggleManualLocationOption(this);"
                                        style="width: 20px; height: 20px; cursor: pointer;"
                                    >
                                    <span style="font-weight: 600;">
                                        🌐 Zichtbaar op ALLE locaties
                                    </span>
                                </label>
                                <p style="color: rgba(255,255,255,0.7); font-size: 11px; margin: 5px 0 0 30px;">
                                    Kaart verschijnt overal, ongeacht huidige locatie
                                </p>

                                <!-- 🆕 MANUAL LOCATION CHANGE OPTION -->
                                <div id="manual-location-option" style="display: none; margin-top: 12px; margin-left: 30px; padding: 10px; background: rgba(255,255,255,0.05); border-radius: 6px;">
                                    <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; font-size: 13px;">
                                        <input
                                            type="checkbox"
                                            id="allow_manual_location_change"
                                            name="allow_manual_location_change"
                                            value="1"
                                            style="width: 18px; height: 18px; cursor: pointer;"
                                        >
                                        <span style="font-weight: 500;">
                                            📍 Mag handmatig locatie kiezen bij check-in
                                        </span>
                                    </label>
                                    <p style="color: rgba(255,255,255,0.6); font-size: 10px; margin: 4px 0 0 26px;">
                                        Toont 📍 knop op kaart voor check-in op andere locatie
                                    </p>
                                </div>
                            </div>

                            <div id="specific-locations" style="display: none;">
                                <p style="font-weight: 600; margin-bottom: 10px; font-size: 13px;">
                                    Of selecteer specifieke locaties:
                                </p>
                                <div id="locations-checkboxes" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 10px;">
                                    <!-- Wordt gevuld via JavaScript -->
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="inline-form-actions">
                        <button type="submit" class="btn-success">✓ Opslaan</button>
                        <button type="button" onclick="toggleAddForm()" class="btn-secondary">Annuleren</button>
                    </div>
                </form>
            </div>
        </div>

        
        <!-- FILTER TOOLBAR -->
        <div class="filter-toolbar" style="background: white; padding: 15px 20px; border-radius: 8px; margin-bottom: 20px; box-shadow: 0 2px 8px rgba(0,0,0,0.1);">
            <div class="filter-toolbar-grid">
                <input type="text" id="search-input" placeholder="🔎 Zoeken...">
                <select id="filter-locatie"><option value="">📍 Alle locaties</option></select>
                <select id="filter-afdeling">
                    <option value="">🏢 Alle afdelingen</option>
                    <?php foreach ($afdelingen as $afd): ?>
                        <option value="<?= htmlspecialchars($afd) ?>"><?= htmlspecialchars($afd) ?></option>
                    <?php endforeach; ?>
                </select>
                <select id="filter-bhv"><option value="">🚨 BHV</option><option value="Ja">Alleen BHV</option><option value="Nee">Geen BHV</option></select>
                <select id="filter-foto"><option value="">📷 Foto</option><option value="heeft">Heeft foto</option><option value="geen">Geen foto</option></select>
            </div>
            <div class="filter-toolbar-bottom">
                <div style="display: flex; align-items: center; gap: 8px; padding: 8px 12px; background: #fff3cd; border: 2px solid #ffc107; border-radius: 6px; cursor: pointer;" onclick="toggleInactive()">
                    <input type="checkbox" id="show-inactive" <?= $showInactive ? 'checked' : '' ?> onclick="event.stopPropagation(); toggleInactive()" style="cursor:pointer; width:18px; height:18px;">
                    <label for="show-inactive" style="cursor:pointer; font-weight:600; color:#856404; white-space:nowrap;">👁 Toon inactief</label>
                </div>
                <div style="display: flex; gap: 10px;">
                    <div style="padding: 8px 15px; background: #e8f5e9; border: 2px solid #4caf50; border-radius: 6px; font-weight: bold; color: #2e7d32;"><span id="filtered-count">0</span> / <span id="total-count">0</span></div>
                    <button type="button" id="reset-filters-btn" style="background: #6c757d; color: white; border: none; padding: 8px 16px; border-radius: 6px; cursor: pointer; font-weight: 600;">🔄</button>
                </div>
            </div>
        </div>
        
        <!-- EMPLOYEES TABLE -->
        <div class="card">
            <h2 style="margin-bottom: 20px;">📋 Medewerkers Lijst (<?= count($employees) ?>)</h2>
            
            <table id="employees-table">
                <thead>
                    <tr>
                        <th class="sortable" data-sort="voornaam" style="cursor: pointer;">Voornaam <span class="sort-indicator">⇅</span></th>
                        <th class="sortable" data-sort="achternaam" style="cursor: pointer;">Achternaam <span class="sort-indicator">⇅</span></th>
                        <th class="sortable" data-sort="employee_id" style="cursor: pointer; min-width: 160px;">Employee ID 🆔 <span class="sort-indicator">⇅</span></th>
                        <th style="width: 60px; text-align: center;">📷</th>
                        <th class="sortable" data-sort="email" style="cursor: pointer;">Email <span class="sort-indicator">⇅</span></th>
                        <th>Telefoon</th>
                        <th class="sortable" data-sort="afdeling" style="cursor: pointer;">Afdeling <span class="sort-indicator">⇅</span></th>
                        <th class="sortable" data-sort="locatie" style="cursor: pointer;">Locatie <span class="sort-indicator">⇅</span></th>
                        <th>BHV</th>
                        <th>Acties</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($employees as $emp): ?>
                        <tr data-employee-id="<?= $emp['id'] ?>" style="<?= !$emp['actief'] ? 'opacity:0.6;background:#fff8f8;' : '' ?>">
                            <td>
                                <strong><?= htmlspecialchars($emp['voornaam'] ?: '') ?></strong>
                                <?php if ($emp['functie']): ?>
                                    <small class="emp-func"><?= htmlspecialchars($emp['functie']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <strong><?= htmlspecialchars($emp['achternaam'] ?: '') ?></strong>
                            </td>
                            <td>
                                <div class="emp-id">
                                    <span class="employee-id-value"><?= htmlspecialchars($emp['employee_id']) ?></span>
                                    <button onclick="copyEmployeeId('<?= htmlspecialchars($emp['employee_id']) ?>', this); event.stopPropagation();" title="Kopieer ID" style="background: #007bff; color: white; border: none; padding: 3px 8px; border-radius: 4px; cursor: pointer; font-size: 11px;">📋</button>
                                </div>
                            </td>
                            <td style="text-align: center;">
                                <?php 
                                $fotoUrl = $emp['foto_url'] ?? '';
                                $heeftFoto = !empty($fotoUrl) && !str_contains($fotoUrl, 'default') && !str_contains($fotoUrl, 'no-photo');
                                ?>
                                <?php if ($heeftFoto): ?>
                                    <img src="<?= htmlspecialchars($fotoUrl) ?>" alt="" class="emp-photo" style="border-radius: 50%; object-fit: cover; border: 2px solid #4caf50; cursor: pointer;" onclick="window.open('<?= htmlspecialchars($fotoUrl) ?>', '_blank')">
                                <?php else: ?>
                                    <div class="emp-photo-none" style="border-radius: 50%; background: #f44336; display: flex; align-items: center; justify-content: center; color: white; font-weight: bold; margin: 0 auto;">✗</div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($emp['email']): ?>
                                    <a href="mailto:<?= htmlspecialchars($emp['email']) ?>" style="color: #007bff;">
                                        <?= htmlspecialchars($emp['email']) ?>
                                    </a>
                                <?php else: ?>
                                    <span style="color: #999;">-</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($emp['telefoon']): ?>
                                    <a href="tel:<?= htmlspecialchars($emp['telefoon']) ?>" style="color: #28a745;">
                                        📞 <?= htmlspecialchars($emp['telefoon']) ?>
                                    </a>
                                <?php else: ?>
                                    <span style="color: #999;">-</span>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($emp['afdeling'] ?: '-') ?></td>
                            <td><?= htmlspecialchars($emp['locatie'] ?: '-') ?></td>
                            <td>
                                <?php if ($emp['bhv'] === 'Ja'): ?>
                                    <span class="badge badge-bhv">🚨 BHV</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="emp-actions">
                                <?php if ($emp['actief']): ?>
                                <button onclick="editEmployee(<?= $emp['id'] ?>)" class="btn-primary">✏️ Bewerken</button>
                                <form method="POST" style="display: inline;" onsubmit="return confirm('Medewerker verwijderen?')">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= $emp['id'] ?>">
                                    <button type="submit" class="btn-danger">🗑️ Verwijderen</button>
                                </form>
                                <?php else: ?>
                                <span style="color:#999;font-size:12px;margin-right:8px;">⚠️ Inactief</span>
                                <form method="POST" style="display: inline;" onsubmit="return confirm('Medewerker herstellen?')">
                                    <input type="hidden" name="action" value="restore">
                                    <input type="hidden" name="id" value="<?= $emp['id'] ?>">
                                    <button type="submit" class="btn-primary" style="background:#28a745;border-color:#28a745;">♻️ Herstellen</button>
                                </form>
                                <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        
                        <!-- HIDDEN EDIT FORM — zelfde compacte moderne blokken als het toevoegformulier,
                             maar lichtgethemed (.form-block-light) zodat 'ie past in de witte tabelrij -->
                        <tr id="edit-form-<?= $emp['id'] ?>" style="display: none;">
                            <td colspan="10" style="background: #f8f9fa; padding: 20px;">
                                <form method="POST" class="inline-edit-form">
                                    <input type="hidden" name="action" value="update">
                                    <input type="hidden" name="id" value="<?= $emp['id'] ?>">

                                    <div class="form-blocks form-blocks-edit">
                                        <div class="form-block-light block-basis">
                                            <div class="form-block-title">👤 Basisgegevens</div>
                                            <div class="form-block-grid">
                                                <div class="form-field">
                                                    <label>Voornaam *</label>
                                                    <input type="text" name="voornaam" value="<?= htmlspecialchars($emp['voornaam'] ?? '') ?>" required>
                                                </div>
                                                <div class="form-field">
                                                    <label>Achternaam *</label>
                                                    <input type="text" name="achternaam" value="<?= htmlspecialchars($emp['achternaam'] ?? '') ?>" required>
                                                </div>
                                                <div class="form-field">
                                                    <label>Email</label>
                                                    <input type="email" name="email" value="<?= htmlspecialchars($emp['email'] ?? '') ?>">
                                                </div>
                                                <div class="form-field">
                                                    <label>Telefoon</label>
                                                    <input type="tel" name="telefoon" value="<?= htmlspecialchars($emp['telefoon'] ?? '') ?>">
                                                </div>
                                                <div class="form-field">
                                                    <label>Verjaardag <small style="font-weight:normal;color:#718096;">(dag-maand, optioneel)</small></label>
                                                    <input type="text" name="verjaardag" value="<?= htmlspecialchars(pd_birthday_display($emp['verjaardag'] ?? null)) ?>" placeholder="14-03" maxlength="10" title="Dag en maand, bijvoorbeeld 14-03. Leeg laten = niet tonen op het infoscherm.">
                                                </div>
                                                <div class="form-field">
                                                    <label>Functie</label>
                                                    <input type="text" name="functie" value="<?= htmlspecialchars($emp['functie'] ?? '') ?>">
                                                </div>
                                                <div class="form-field">
                                                    <label style="display: block; margin-bottom: 8px;">
                                                        <input type="checkbox" name="bhv" id="bhv-edit-<?= $emp['id'] ?>" <?= $emp['bhv'] === 'Ja' ? 'checked' : '' ?> style="margin-right: 5px;">
                                                        BHV'er
                                                    </label>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="form-block-light block-org">
                                            <div class="form-block-title">🏢 Organisatie</div>
                                            <div class="form-block-grid">
                                                <div class="form-field">
                                                    <label>Afdeling *</label>
                                                    <select name="afdeling" required>
                                                        <?php foreach ($afdelingen as $afd): ?>
                                                            <option value="<?= htmlspecialchars($afd) ?>" <?= $emp['afdeling'] === $afd ? 'selected' : '' ?>>
                                                                <?= htmlspecialchars($afd) ?>
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </div>
                                                <div class="form-field">
                                                    <label>Locatie *</label>
                                                    <select name="locatie" required>
                                                        <?php foreach ($locations as $loc): ?>
                                                            <option value="<?= htmlspecialchars($loc) ?>" <?= $emp['locatie'] === $loc ? 'selected' : '' ?>>
                                                                <?= htmlspecialchars($loc) ?>
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="form-block-light block-foto">
                                            <div class="form-block-title">📷 Foto</div>
                                            <input type="hidden" name="foto_url" id="edit<?= $emp['id'] ?>_foto_url" value="<?= htmlspecialchars($emp['foto_url'] ?? '') ?>">
                                            <div class="photo-upload-widget">
                                                <div class="photo-upload-preview" id="edit<?= $emp['id'] ?>_photo_preview">
                                                    <img id="edit<?= $emp['id'] ?>_photo_preview_img" src="<?= $heeftFoto ? htmlspecialchars($fotoUrl) : '' ?>" style="display:<?= $heeftFoto ? 'block' : 'none' ?>;" alt="">
                                                    <span id="edit<?= $emp['id'] ?>_photo_placeholder" style="display:<?= $heeftFoto ? 'none' : 'inline' ?>;">📷</span>
                                                </div>
                                                <div class="photo-upload-controls">
                                                    <label class="btn-upload-photo">
                                                        📤 Andere foto kiezen
                                                        <input type="file" accept="image/*" style="display:none" onchange="uploadEmployeePhoto(this, 'edit<?= $emp['id'] ?>')">
                                                    </label>
                                                    <input type="text" class="photo-url-fallback" placeholder="of plak een foto-URL" id="edit<?= $emp['id'] ?>_foto_url_text" value="<?= htmlspecialchars($emp['foto_url'] ?? '') ?>" oninput="document.getElementById('edit<?= $emp['id'] ?>_foto_url').value = this.value;">
                                                    <span id="edit<?= $emp['id'] ?>_photo_status" class="photo-status"></span>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- 🆕 MULTI-LOCATION ZICHTBAARHEID (EDIT FORM) -->
                                        <div class="form-block-light block-zicht">
                                            <div class="form-block-title">🌍 Zichtbaarheid op locaties</div>
                                            <p style="color: #6c757d; font-size: 12px; margin: 0 0 12px 0;">
                                                Bepaal op welke locaties deze medewerker zijn/haar kaart moet verschijnen
                                            </p>

                                            <?php
                                            $visLocs = json_decode($emp['visible_locations'] ?? '["ALL"]', true);
                                            $isAllVisible = in_array('ALL', $visLocs);
                                            ?>

                                            <div style="background: white; padding: 15px; border-radius: 8px; margin-bottom: 15px; border: 2px solid #e9ecef; max-width: 420px;">
                                                <label style="display: flex; align-items: center; gap: 10px; cursor: pointer; font-size: 14px;">
                                                    <input
                                                        type="checkbox"
                                                        id="visible_all_locations_<?= $emp['id'] ?>"
                                                        name="visible_all_locations"
                                                        value="1"
                                                        onchange="toggleLocationCheckboxesEdit(this, <?= $emp['id'] ?>); toggleManualLocationOptionEdit(this, <?= $emp['id'] ?>);"
                                                        style="width: 20px; height: 20px; cursor: pointer;"
                                                        <?= $isAllVisible ? 'checked' : '' ?>
                                                    >
                                                    <span style="font-weight: 600; color: #2c3e50;">
                                                        🌐 Zichtbaar op ALLE locaties
                                                    </span>
                                                </label>
                                                <p style="color: #6c757d; font-size: 11px; margin: 5px 0 0 30px;">
                                                    Kaart verschijnt overal, ongeacht huidige locatie
                                                </p>

                                                <!-- 🆕 MANUAL LOCATION CHANGE OPTION (EDIT) -->
                                                <div id="manual-location-option-<?= $emp['id'] ?>" style="display: <?= $isAllVisible ? 'block' : 'none' ?>; margin-top: 12px; margin-left: 30px; padding: 10px; background: #f8f9fa; border-radius: 6px;">
                                                    <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; font-size: 13px;">
                                                        <input
                                                            type="checkbox"
                                                            id="allow_manual_location_change_<?= $emp['id'] ?>"
                                                            name="allow_manual_location_change"
                                                            value="1"
                                                            style="width: 18px; height: 18px; cursor: pointer;"
                                                            <?= ($emp['allow_manual_location_change'] ?? 0) == 1 ? 'checked' : '' ?>
                                                        >
                                                        <span style="font-weight: 500; color: #495057;">
                                                            📍 Mag handmatig locatie kiezen bij check-in
                                                        </span>
                                                    </label>
                                                    <p style="color: #6c757d; font-size: 10px; margin: 4px 0 0 26px;">
                                                        Toont 📍 knop op kaart voor check-in op andere locatie
                                                    </p>
                                                </div>
                                            </div>

                                            <div id="specific-locations-<?= $emp['id'] ?>" style="display: <?= $isAllVisible ? 'none' : 'block' ?>;">
                                                <p style="font-weight: 600; margin-bottom: 10px; font-size: 13px; color: #2c3e50;">
                                                    Of selecteer specifieke locaties:
                                                </p>
                                                <div class="locations-checkboxes-edit" data-employee-id="<?= $emp['id'] ?>" data-visible-locations='<?= htmlspecialchars(json_encode($visLocs)) ?>' style="display: grid; grid-template-columns: repeat(auto-fill, 180px); gap: 10px;">
                                                    <!-- Wordt gevuld via JavaScript -->
                                                </div>
                                            </div>
                                        </div>

                                        <div class="form-block-light block-opm">
                                            <div class="form-block-title">📝 Opmerkingen</div>
                                            <textarea name="notities" rows="3" style="width: 100%; max-width: 500px; box-sizing: border-box;"><?= htmlspecialchars($emp['notities'] ?? '') ?></textarea>
                                        </div>
                                    </div>

                                    <div class="inline-form-actions" style="justify-content: flex-start; margin-top: 15px;">
                                        <button type="submit" class="btn-success">✓ Opslaan</button>
                                        <button type="button" onclick="cancelEdit(<?= $emp['id'] ?>)" class="btn-danger">✕ Annuleren</button>
                                    </div>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <!-- CSV importeren: eerst controleren, dan pas opslaan -->
    <div class="modal" id="importModal">
        <div class="modal-content" style="max-width: 720px; max-height: 90vh; overflow-y: auto;">
            <h2>📤 Medewerkers importeren (CSV)</h2>
            <p>Kies een CSV-bestand, bijvoorbeeld een export die je in Excel hebt aangepast. PeopleDisplay laat eerst zien wat er zou veranderen; er wordt pas iets opgeslagen als je dat bevestigt.</p>
            <ul style="margin: 10px 0 0 20px; font-size: 14px; color: #555; line-height: 1.6;">
                <li>Een rij hoort bij een medewerker via de kolom <strong>employee_id</strong> (of anders via voornaam + achternaam).</li>
                <li>Alleen de kolommen die in je bestand staan worden aangepast. Een lege cel laat de huidige waarde staan.</li>
                <li>Status en actief/inactief wijzigt een import nooit.</li>
            </ul>

            <div class="file-input-wrapper" onclick="document.getElementById('csvFile').click()">
                <p>📁 Klik hier om een CSV bestand te selecteren</p>
                <input type="file" id="csvFile" accept=".csv">
                <p class="file-chosen" id="fileChosen"></p>
            </div>

            <div id="importResult" style="margin-top: 20px;"></div>

            <div class="modal-buttons">
                <button type="button" onclick="closeImportModal()" class="btn-danger">Sluiten</button>
                <button type="button" id="importCheckBtn" onclick="uploadCSV(true)" class="btn-primary">🔍 Controleren</button>
                <button type="button" id="importApplyBtn" onclick="uploadCSV(false)" class="btn-success" style="display:none;">✓ Importeren</button>
            </div>
        </div>
    </div>

    <script>
        // 🆕 Medewerkersfoto uploaden + comprimeren (gebruikt bij zowel het
        // toevoegformulier (prefix 'add') als elk bewerkformulier (prefix 'edit<id>'))
        async function uploadEmployeePhoto(input, prefix) {
            const file = input.files[0];
            if (!file) return;

            const statusEl    = document.getElementById(prefix + '_photo_status');
            const hiddenInput = document.getElementById(prefix + '_foto_url');
            const textInput   = document.getElementById(prefix + '_foto_url_text');
            const previewImg  = document.getElementById(prefix + '_photo_preview_img');
            const placeholder = document.getElementById(prefix + '_photo_placeholder');

            if (statusEl) { statusEl.textContent = '⏳ Uploaden...'; statusEl.style.color = ''; }

            const formData = new FormData();
            formData.append('photo', file);

            try {
                const response = await fetch('api/upload_employee_photo.php', {
                    method: 'POST',
                    body: formData
                });
                const data = await response.json();

                if (data.success) {
                    if (hiddenInput) hiddenInput.value = data.url;
                    if (textInput) textInput.value = data.url;
                    if (previewImg) {
                        previewImg.src = data.url;
                        previewImg.style.display = 'block';
                    }
                    if (placeholder) placeholder.style.display = 'none';
                    if (statusEl) {
                        statusEl.textContent = '✓ Foto geüpload' + (data.compressed ? ' en gecomprimeerd' : '');
                        statusEl.style.color = '#8fd19e';
                    }
                } else {
                    if (statusEl) {
                        statusEl.textContent = '❌ ' + (data.error || 'Upload mislukt');
                        statusEl.style.color = '#ff8a80';
                    }
                }
            } catch (error) {
                if (statusEl) {
                    statusEl.textContent = '❌ Fout bij uploaden';
                    statusEl.style.color = '#ff8a80';
                }
                console.error('Photo upload error:', error);
            }

            // Zelfde input opnieuw kunnen gebruiken voor een volgende selectie
            input.value = '';
        }

        // Toggle inline add form
        function toggleAddForm() {
            const form = document.getElementById('inlineAddForm');
            const btn = document.getElementById('toggleBtn');
            
            if (form.style.display === 'none') {
                form.style.display = 'block';
                btn.textContent = '✕ Annuleren';
                btn.style.background = 'linear-gradient(135deg, #e74c3c 0%, #c0392b 100%)';
            } else {
                form.style.display = 'none';
                btn.textContent = '➕ Nieuwe Medewerker Toevoegen';
                btn.style.background = 'linear-gradient(135deg, #667eea 0%, #764ba2 100%)';
            }
        }
        
        function editEmployee(id) {
            const form = document.getElementById('edit-form-' + id);
            form.style.display = form.style.display === 'none' ? 'table-row' : 'none';
        }
        
        function cancelEdit(id) {
            document.getElementById('edit-form-' + id).style.display = 'none';
        }
        
        // CSV Export (puntkomma-gescheiden, zodat Nederlandse Excel de kolommen goed toont)
        function exportCSV() {
            window.location.href = 'api/export_employees_csv.php';
        }

        // CSV Import Modal
        function csvEsc(t) {
            return String(t).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
        }

        function openImportModal() {
            document.getElementById('importModal').classList.add('active');
            resetImportModal();
        }

        function resetImportModal() {
            document.getElementById('importResult').innerHTML = '';
            document.getElementById('fileChosen').textContent = '';
            document.getElementById('csvFile').value = '';
            document.getElementById('importApplyBtn').style.display = 'none';
            document.getElementById('importCheckBtn').style.display = '';
        }

        function closeImportModal() {
            document.getElementById('importModal').classList.remove('active');
        }

        // Een ander bestand kiezen start opnieuw met controleren
        document.getElementById('csvFile').addEventListener('change', function(e) {
            const fileName = e.target.files[0]?.name || '';
            document.getElementById('fileChosen').textContent = fileName ? '✓ ' + fileName : '';
            document.getElementById('importResult').innerHTML = '';
            document.getElementById('importApplyBtn').style.display = 'none';
            document.getElementById('importCheckBtn').style.display = '';
        });

        // Upload CSV: dryRun = true controleert alleen, false slaat op
        async function uploadCSV(dryRun) {
            const fileInput = document.getElementById('csvFile');
            const resultDiv = document.getElementById('importResult');

            if (!fileInput.files[0]) {
                resultDiv.innerHTML = '<div class="error">❌ Selecteer eerst een CSV bestand</div>';
                return;
            }

            const formData = new FormData();
            formData.append('csv_file', fileInput.files[0]);
            formData.append('dry_run', dryRun ? '1' : '0');

            resultDiv.innerHTML = '<p>⏳ ' + (dryRun ? 'Bezig met controleren...' : 'Bezig met importeren...') + '</p>';
            document.getElementById('importApplyBtn').style.display = 'none';

            try {
                const response = await fetch('api/import_employees_csv.php', { method: 'POST', body: formData });
                const data = await response.json();

                if (!data.success) {
                    resultDiv.innerHTML = '<div class="error">❌ ' + csvEsc(data.error || 'Import mislukt') + '</div>';
                    return;
                }

                let html = '<div class="' + (dryRun ? '' : 'success') + '" style="padding:12px;border-radius:6px;' + (dryRun ? 'background:#eef6ff;border:1px solid #b6d4fe;' : '') + '">';
                html += '<h3 style="margin-bottom:8px;">' + (dryRun ? '🔍 ' : '✅ ') + csvEsc(data.message) + '</h3>';
                html += '<ul style="margin-left:20px;line-height:1.6;">';
                html += '<li>Bijgewerkt: <strong>' + data.updated + '</strong></li>';
                html += '<li>Nieuw: <strong>' + data.new + '</strong></li>';
                html += '<li>Ongewijzigd: ' + data.unchanged + '</li>';
                html += '<li>Overgeslagen: ' + data.skipped + '</li>';
                html += '<li>Kolommen die worden gebruikt: ' + csvEsc((data.columns || []).join(', ')) + '</li>';
                if (data.ignored_columns && data.ignored_columns.length) {
                    html += '<li>Genegeerde kolommen: ' + csvEsc(data.ignored_columns.join(', ')) + '</li>';
                }
                html += '</ul>';

                if (data.preview && data.preview.length) {
                    html += '<h4 style="margin-top:12px;">' + (dryRun ? 'Dit gaat er veranderen' : 'Voorbeeld van de wijzigingen') + (data.more_changes ? ' (eerste ' + data.preview.length + ')' : '') + ':</h4><ul style="margin-left:20px;font-size:13px;line-height:1.5;">';
                    data.preview.forEach(t => { html += '<li>' + csvEsc(t) + '</li>'; });
                    html += '</ul>';
                    if (data.more_changes) html += '<p style="font-size:13px;color:#666;">... en nog ' + data.more_changes + ' andere.</p>';
                }
                if (data.errors && data.errors.length) {
                    html += '<h4 style="margin-top:12px;color:#c0392b;">Let op:</h4><ul style="margin-left:20px;font-size:13px;line-height:1.5;">';
                    data.errors.forEach(t => { html += '<li>' + csvEsc(t) + '</li>'; });
                    if (data.more_errors) html += '<li>... en nog ' + data.more_errors + ' meldingen</li>';
                    html += '</ul>';
                }

                if (dryRun) {
                    if (data.updated + data.new > 0) {
                        html += '<p style="margin-top:12px;">Klopt dit? Klik dan op <strong>Importeren</strong>.</p>';
                    } else {
                        html += '<p style="margin-top:12px;">Er is niets te importeren.</p>';
                    }
                } else {
                    html += '<p style="margin-top: 15px;"><button type="button" onclick="location.reload()" class="btn-success">Pagina vernieuwen</button></p>';
                }
                html += '</div>';
                resultDiv.innerHTML = html;

                if (dryRun && (data.updated + data.new) > 0) {
                    document.getElementById('importApplyBtn').style.display = '';
                } else if (!dryRun) {
                    document.getElementById('importCheckBtn').style.display = 'none';
                }
            } catch (error) {
                resultDiv.innerHTML = '<div class="error">❌ Fout bij importeren: ' + csvEsc(error.message) + '</div>';
            }
        }
    </script>
	<script>
// 🆕 MULTI-LOCATION JAVASCRIPT

// Laad beschikbare locaties
async function loadAvailableLocations() {
    try {
        const response = await fetch('/api/get_all_locations.php');
        const data = await response.json();
        
        if (data.success && data.locations) {
            const container = document.getElementById('locations-checkboxes');
            if (!container) return;
            
            container.innerHTML = '';
            
            data.locations.forEach(location => {
                const div = document.createElement('div');
                div.style.cssText = 'background: rgba(255,255,255,0.95); padding: 10px; border-radius: 6px; border: 2px solid rgba(255,255,255,0.3);';
                div.innerHTML = `
                    <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                        <input 
                            type="checkbox" 
                            name="visible_locations[]" 
                            value="${location.id}"
                            class="location-checkbox"
                            style="width: 18px; height: 18px; cursor: pointer;"
                        >
                        <span style="font-size: 13px; color: #2c3e50; font-weight: 500;">
                            ${location.location_name}
                        </span>
                    </label>
                `;
                container.appendChild(div);
            });
        }
    } catch (error) {
        console.error('Error loading locations:', error);
    }
}

// Toggle tussen "ALL" en specifieke locaties (voor add form)
function toggleLocationCheckboxes(checkbox) {
    const specificDiv = document.getElementById('specific-locations');
    const locationCheckboxes = document.querySelectorAll('.location-checkbox');
    
    if (checkbox.checked) {
        // "ALL" is aangevinkt
        specificDiv.style.display = 'none';
        locationCheckboxes.forEach(cb => {
            cb.checked = false;
            cb.disabled = true;
        });
    } else {
        // "ALL" is uitgevinkt
        specificDiv.style.display = 'block';
        locationCheckboxes.forEach(cb => {
            cb.disabled = false;
        });
    }
}

// 🆕 Toggle manual location change option (CREATE form)
function toggleManualLocationOption(checkbox) {
    const manualDiv = document.getElementById('manual-location-option');
    if (manualDiv) {
        manualDiv.style.display = checkbox.checked ? 'block' : 'none';
        // Als uitgezet, uncheck de manual location checkbox
        if (!checkbox.checked) {
            const manualCheckbox = document.getElementById('allow_manual_location_change');
            if (manualCheckbox) manualCheckbox.checked = false;
        }
    }
}

// 🆕 Toggle voor edit forms (per employee)
function toggleLocationCheckboxesEdit(checkbox, employeeId) {
    const specificDiv = document.getElementById('specific-locations-' + employeeId);
    const locationCheckboxes = document.querySelectorAll('.location-checkbox-' + employeeId);
    
    if (checkbox.checked) {
        // "ALL" is aangevinkt
        specificDiv.style.display = 'none';
        locationCheckboxes.forEach(cb => {
            cb.checked = false;
            cb.disabled = true;
        });
    } else {
        // "ALL" is uitgevinkt
        specificDiv.style.display = 'block';
        locationCheckboxes.forEach(cb => {
            cb.disabled = false;
        });
    }
}

// 🆕 Toggle manual location change option (EDIT form)
function toggleManualLocationOptionEdit(checkbox, employeeId) {
    const manualDiv = document.getElementById('manual-location-option-' + employeeId);
    if (manualDiv) {
        manualDiv.style.display = checkbox.checked ? 'block' : 'none';
        // Als uitgezet, uncheck de manual location checkbox
        if (!checkbox.checked) {
            const manualCheckbox = document.getElementById('allow_manual_location_change_' + employeeId);
            if (manualCheckbox) manualCheckbox.checked = false;
        }
    }
}


// 🆕 Load locations voor edit form
async function loadLocationsForEditForm(employeeId) {
    try {
        const response = await fetch('/api/get_all_locations.php');
        const data = await response.json();
        
        if (data.success && data.locations) {
            const container = document.querySelector(`.locations-checkboxes-edit[data-employee-id="${employeeId}"]`);
            if (!container) return;
            
            // Get visible_locations from data attribute
            const visibleLocsStr = container.getAttribute('data-visible-locations');
            let visibleLocs = [];
            try {
                visibleLocs = JSON.parse(visibleLocsStr || '["ALL"]');
            } catch (e) {
                visibleLocs = ['ALL'];
            }
            
            const isAllVisible = visibleLocs.includes('ALL');
            const allCheckbox = document.getElementById('visible_all_locations_' + employeeId);
            
            container.innerHTML = '';
            
            data.locations.forEach(location => {
                const isChecked = !isAllVisible && (
                    visibleLocs.includes(String(location.id)) || 
                    visibleLocs.includes(parseInt(location.id))
                );
                
                const div = document.createElement('div');
                div.style.cssText = 'background: white; padding: 10px; border-radius: 6px; border: 2px solid #e9ecef;';
                div.innerHTML = `
                    <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                        <input 
                            type="checkbox" 
                            name="visible_locations[]" 
                            value="${location.id}"
                            class="location-checkbox location-checkbox-${employeeId}"
                            style="width: 18px; height: 18px; cursor: pointer;"
                            ${isChecked ? 'checked' : ''}
                            ${allCheckbox && allCheckbox.checked ? 'disabled' : ''}
                        >
                        <span style="font-size: 13px; color: #2c3e50; font-weight: 500;">
                            ${location.location_name}
                        </span>
                    </label>
                `;
                container.appendChild(div);
            });
        }
    } catch (error) {
        console.error('Error loading locations for edit form:', error);
    }
}

// Load locations when form is shown
const originalToggleAddForm = window.toggleAddForm;
window.toggleAddForm = function() {
    if (originalToggleAddForm) originalToggleAddForm();
    // Wait for form to be visible
    setTimeout(loadAvailableLocations, 100);
};

// 🆕 Override editEmployee to load locations
const originalEditEmployee = window.editEmployee;
window.editEmployee = function(id) {
    // Call original function
    if (originalEditEmployee) {
        originalEditEmployee(id);
    } else {
        // Fallback if original doesn't exist
        const editRow = document.getElementById('edit-form-' + id);
        const dataRow = editRow ? editRow.previousElementSibling : null;
        if (editRow) {
            editRow.style.display = editRow.style.display === 'none' ? '' : 'none';
        }
        if (dataRow) {
            dataRow.style.display = dataRow.style.display === 'none' ? '' : 'none';
        }
    }
    
    // Load locations for this edit form
    setTimeout(() => {
        loadLocationsForEditForm(id);
    }, 100);
};

// Load on page load
document.addEventListener('DOMContentLoaded', () => {
    loadAvailableLocations();
});

// 📋 COPY EMPLOYEE ID FUNCTION
function copyEmployeeId(employeeId, button) {
    const tempInput = document.createElement('input');
    tempInput.value = employeeId;
    document.body.appendChild(tempInput);
    
    tempInput.select();
    tempInput.setSelectionRange(0, 99999);
    
    try {
        document.execCommand('copy');
        
        const originalText = button.textContent;
        button.textContent = '✓';
        button.style.background = '#28a745';
        
        setTimeout(() => {
            button.textContent = originalText;
            button.style.background = '#007bff';
        }, 2000);
        
    } catch (err) {
        console.error('Copy failed:', err);
        alert('Kopiëren mislukt. Selecteer en kopieer handmatig.');
    }
    
    document.body.removeChild(tempInput);
}
(function(){
  let a=[],f=[],s={field:'voornaam',direction:'asc'};
  const STORE='pd_emp_filters';

  function saveFilters(){
    localStorage.setItem(STORE,JSON.stringify({
      search:document.getElementById('search-input').value,
      locatie:document.getElementById('filter-locatie').value,
      afdeling:document.getElementById('filter-afdeling').value,
      bhv:document.getElementById('filter-bhv').value,
      foto:document.getElementById('filter-foto').value,
      sort:s
    }));
    updateFilterBar();
  }

  function loadFilters(){
    try{
      const saved=JSON.parse(localStorage.getItem(STORE));
      if(!saved)return;
      if(saved.search)document.getElementById('search-input').value=saved.search;
      if(saved.locatie)document.getElementById('filter-locatie').value=saved.locatie;
      if(saved.afdeling)document.getElementById('filter-afdeling').value=saved.afdeling;
      if(saved.bhv)document.getElementById('filter-bhv').value=saved.bhv;
      if(saved.foto)document.getElementById('filter-foto').value=saved.foto;
      if(saved.sort)s=saved.sort;
    }catch(e){}
  }

  function updateFilterBar(){
    const bar=document.querySelector('.filter-toolbar');
    if(!bar)return;
    const hasFilter=
      document.getElementById('search-input').value||
      document.getElementById('filter-locatie').value||
      document.getElementById('filter-afdeling').value||
      document.getElementById('filter-bhv').value||
      document.getElementById('filter-foto').value;
    bar.style.borderLeft=hasFilter?'4px solid #27ae60':'4px solid transparent';
    bar.style.background=hasFilter?'#f0fff4':'white';
  }

  function init(){
    const t=document.getElementById('employees-table');
    if(!t){console.error('Table not found');return}
    load();pop();loadFilters();listen();headers();updateInd();apply();
  }

  function load(){const r=document.querySelectorAll('#employees-table tbody tr[data-employee-id]');a=Array.from(r).map(row=>{const c=row.querySelectorAll('td');const img=c[3]?.querySelector('img');let e=c[4]?.textContent?.trim()||'';const l=c[4]?.querySelector('a');if(l)e=l.textContent.trim();return{row:row,id:row.getAttribute('data-employee-id'),voornaam:c[0]?.textContent?.trim().split('\n')[0]||'',achternaam:c[1]?.textContent?.trim()||'',heeftFoto:img!==null,email:e,telefoon:c[5]?.textContent?.replace('📞','').trim()||'',afdeling:c[6]?.textContent?.trim()||'',locatie:c[7]?.textContent?.trim()||'',bhv:c[8]?.textContent?.includes('BHV')?'Ja':'Nee'}});console.log('Loaded '+a.length+' employees');}

  function pop(){const locs=[...new Set(a.map(e=>e.locatie).filter(Boolean))].sort();const sel=document.getElementById('filter-locatie');locs.forEach(l=>{const o=document.createElement('option');o.value=l;o.textContent=l;sel.appendChild(o)});console.log('Filters populated: '+locs.length+' locations');}

  function listen(){
    let t;
    document.getElementById('search-input').addEventListener('input',()=>{clearTimeout(t);t=setTimeout(()=>{apply();saveFilters();},300);});
    document.getElementById('filter-locatie').addEventListener('change',()=>{apply();saveFilters();});
    document.getElementById('filter-afdeling').addEventListener('change',()=>{apply();saveFilters();});
    document.getElementById('filter-bhv').addEventListener('change',()=>{apply();saveFilters();});
    document.getElementById('filter-foto').addEventListener('change',()=>{apply();saveFilters();});
    document.getElementById('reset-filters-btn').addEventListener('click',reset);
  }

  function headers(){document.querySelectorAll('#employees-table th.sortable').forEach(h=>{h.addEventListener('click',function(){const field=this.getAttribute('data-sort');if(s.field===field){s.direction=s.direction==='asc'?'desc':'asc'}else{s.field=field;s.direction='asc'}updateInd();apply();saveFilters();});});}

  function updateInd(){document.querySelectorAll('#employees-table th.sortable').forEach(h=>{const ind=h.querySelector('.sort-indicator');const field=h.getAttribute('data-sort');if(field===s.field){ind.textContent=s.direction==='asc'?'▲':'▼';ind.style.color='#007bff';h.style.background='#e3f2fd'}else{ind.textContent='⇅';ind.style.color='#999';h.style.background=''}});}

  function apply(){f=[...a];const sr=document.getElementById('search-input').value.toLowerCase().trim();if(sr)f=f.filter(e=>e.voornaam.toLowerCase().includes(sr)||e.achternaam.toLowerCase().includes(sr)||e.email.toLowerCase().includes(sr)||e.telefoon.includes(sr));const loc=document.getElementById('filter-locatie').value;if(loc)f=f.filter(e=>e.locatie===loc);const afd=document.getElementById('filter-afdeling').value;if(afd)f=f.filter(e=>e.afdeling===afd);const bhv=document.getElementById('filter-bhv').value;if(bhv)f=f.filter(e=>e.bhv===bhv);const foto=document.getElementById('filter-foto').value;if(foto==='heeft')f=f.filter(e=>e.heeftFoto);else if(foto==='geen')f=f.filter(e=>!e.heeftFoto);f.sort((x,y)=>{const av=(x[s.field]||'').toString().toLowerCase();const bv=(y[s.field]||'').toString().toLowerCase();return s.direction==='asc'?av.localeCompare(bv):bv.localeCompare(av)});display();counter();updateFilterBar();}

  function display(){const tbody=document.querySelector('#employees-table tbody');a.forEach(e=>{e.row.style.display='none';const form=document.getElementById('edit-form-'+e.id);if(form)form.style.display='none'});f.forEach(e=>{e.row.style.display='';tbody.appendChild(e.row);const form=document.getElementById('edit-form-'+e.id);if(form)tbody.appendChild(form)});}

  function counter(){document.getElementById('filtered-count').textContent=f.length;document.getElementById('total-count').textContent=a.length;}

  function reset(){
    document.getElementById('search-input').value='';
    document.getElementById('filter-locatie').value='';
    document.getElementById('filter-afdeling').value='';
    document.getElementById('filter-bhv').value='';
    document.getElementById('filter-foto').value='';
    s={field:'voornaam',direction:'asc'};
    localStorage.removeItem(STORE);
    updateInd();apply();updateFilterBar();
  }

  if(document.readyState==='loading'){document.addEventListener('DOMContentLoaded',init)}else{init()}
})();
</script>

<script>
function toggleInactive() {
    const cb = document.getElementById('show-inactive');
    const url = new URL(window.location.href);
    if (cb.checked) {
        url.searchParams.set('inactive', '1');
    } else {
        url.searchParams.delete('inactive');
    }
    window.location.href = url.toString();
}
</script>

</body>
</html>
