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
 * BESTANDSNAAM: import_employees_csv.php
 * LOCATIE:      /admin/api/import_employees_csv.php
 * BESCHRIJVING: Medewerkers importeren uit CSV (2.24.1)
 *
 * Regels:
 *  - Een rij hoort bij een bestaande medewerker via de kolom employee_id; staat die niet in het
 *    bestand of is hij onbekend, dan via voornaam + achternaam (alleen als die naam maar één keer
 *    bij een actieve medewerker voorkomt).
 *  - Alleen kolommen die in het bestand staan worden aangepast, en een lege cel laat de bestaande
 *    waarde staan. Status, actief en alles wat niet in het bestand staat blijft ongemoeid.
 *  - Met dry_run=1 wordt niets opgeslagen: je krijgt alleen te zien wat er zou veranderen.
 *  - Het echte import loopt in één transactie.
 * ═══════════════════════════════════════════════════════════════════
 */

require_once __DIR__ . '/../../includes/session_boot.php';
pd_session_start();
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/request_guard.php';
require_once __DIR__ . '/../../includes/birthday.php';
require_once __DIR__ . '/../../includes/audit_helper.php';
require_once __DIR__ . '/../../includes/license_check.php';
require_once __DIR__ . '/../../includes/employee_csv.php';

header('Content-Type: application/json');
pd_require_post_same_origin();

// Iedere rol die ook de medewerkersbeheerpagina mag gebruiken (zelfde set als
// requireAdmin() in admin/auth_helper.php) mag ook medewerkers importeren.
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? 'user', ['admin', 'superadmin', 'employee_manager', 'user_manager'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$dryRun = ($_POST['dry_run'] ?? '') === '1';
$inTransaction = false;

try {
    if (!isset($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Geen bestand geüpload of upload fout');
    }
    $file = $_FILES['csv_file'];
    if (strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'csv') {
        throw new RuntimeException('Alleen CSV bestanden toegestaan');
    }

    $csv = pd_csv_read_file($file['tmp_name']);
    $headers = $csv['headers'];
    $hasId = in_array('employee_id', $headers, true);
    $hasNames = in_array('voornaam', $headers, true) && in_array('achternaam', $headers, true);
    if (!$hasId && !$hasNames) {
        throw new RuntimeException('Het bestand heeft geen kolom employee_id en ook niet de kolommen voornaam en achternaam. Zonder die kolommen weet PeopleDisplay niet welke medewerker bij een rij hoort.');
    }

    $hasBirthdayCol = (bool)$db->query("SHOW COLUMNS FROM employees LIKE 'verjaardag'")->fetch();

    // Ruimte voor nieuwe medewerkers volgens de licentie
    $limits = getTierLimits();
    $activeCount = (int)$db->query("SELECT COUNT(*) FROM employees WHERE actief = 1")->fetchColumn();
    $freeSlots = max(0, (int)$limits['max_employees'] - $activeCount);

    $find = $db->prepare("SELECT * FROM employees WHERE employee_id = ? LIMIT 1");
    $findByName = $db->prepare("SELECT * FROM employees WHERE naam = ? AND actief = 1");
    $idTaken = $db->prepare("SELECT COUNT(*) FROM employees WHERE employee_id = ?");

    if (!$dryRun) {
        $db->beginTransaction();
        $inTransaction = true;
    }

    $new = 0;
    $updated = 0;
    $unchanged = 0;
    $skipped = 0;
    $errors = [];
    $preview = [];
    $seenIds = [];
    $rowNum = 1; // de header is regel 1

    foreach ($csv['rows'] as $row) {
        $rowNum++;
        $cells = [];
        foreach (array_keys(PD_CSV_IMPORT_FIELDS) as $f) {
            $cells[$f] = pd_csv_cell($headers, $row, $f);
        }
        $fileId = pd_csv_cell($headers, $row, 'employee_id') ?? '';
        $voornaam = $cells['voornaam'] ?? '';
        $achternaam = $cells['achternaam'] ?? '';

        // 1. Welke medewerker is dit?
        $existing = null;
        if ($fileId !== '') {
            $find->execute([$fileId]);
            $existing = $find->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$existing && $voornaam !== '' && $achternaam !== '') {
            $findByName->execute([$voornaam . ' ' . $achternaam]);
            $matches = $findByName->fetchAll(PDO::FETCH_ASSOC);
            if (count($matches) > 1) {
                $skipped++;
                $errors[] = "Rij $rowNum: er zijn " . count($matches) . " actieve medewerkers met de naam $voornaam $achternaam; gebruik de kolom employee_id";
                continue;
            }
            $existing = $matches[0] ?? null;
        }

        if (isset($seenIds[$existing['id'] ?? 0])) {
            $skipped++;
            $errors[] = "Rij $rowNum: dezelfde medewerker staat eerder in het bestand (" . $existing['naam'] . ')';
            continue;
        }

        if ($existing) {
            $seenIds[$existing['id']] = true;
            // 2. Wat verandert er?
            $problems = [];
            $changes = pd_csv_diff($existing, $cells, $problems);
            foreach ($problems as $p) {
                $errors[] = "Rij $rowNum (" . $existing['naam'] . "): $p, deze waarde is overgeslagen";
            }
            if (!$changes) {
                $unchanged++;
                continue;
            }

            if (count($preview) < 15) {
                $parts = [];
                foreach ($changes as $f => [$old, $newVal]) {
                    $parts[] = PD_CSV_IMPORT_FIELDS[$f] . ': ' . ($old === '' ? '(leeg)' : $old) . ' → ' . $newVal;
                }
                $preview[] = $existing['naam'] . ' — ' . implode('; ', $parts);
            }
            $updated++;
            if ($dryRun) {
                continue;
            }

            // 3. Opslaan: alleen de gewijzigde kolommen (kolomnamen komen uit PD_CSV_IMPORT_FIELDS, nooit uit het bestand)
            $set = [];
            $args = [];
            foreach ($changes as $f => [$old, $newVal]) {
                if ($f === 'verjaardag' && !$hasBirthdayCol) {
                    continue;
                }
                $set[] = "`$f` = ?";
                $args[] = $newVal;
            }
            if (isset($changes['voornaam']) || isset($changes['achternaam'])) {
                $set[] = '`naam` = ?';
                $args[] = ($changes['voornaam'][1] ?? $existing['voornaam']) . ' ' . ($changes['achternaam'][1] ?? $existing['achternaam']);
            }
            if ($set) {
                $args[] = $existing['id'];
                $db->prepare('UPDATE employees SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($args);
            }
            $labels = [];
            foreach (array_keys($changes) as $f) {
                $labels[] = PD_CSV_IMPORT_FIELDS[$f];
            }
            // E-mail en telefoon: alleen dat ze veranderd zijn, niet de waarde (zoals bij handmatig bewerken)
            pd_audit($db, (string)$existing['employee_id'], 'UPDATE', 'csv-import', null, 'bijgewerkt via CSV: ' . implode(', ', $labels));
            continue;
        }

        // Nieuwe medewerker
        if ($voornaam === '' || $achternaam === '') {
            $skipped++;
            $errors[] = "Rij $rowNum: " . ($fileId !== '' ? "employee_id $fileId is onbekend en " : '') . 'voornaam en achternaam ontbreken, dus er kan geen medewerker worden aangemaakt';
            continue;
        }
        if ($new >= $freeSlots) {
            $skipped++;
            $errors[] = "Rij $rowNum: $voornaam $achternaam niet aangemaakt, de licentielimiet voor medewerkers is bereikt";
            continue;
        }
        $problems = [];
        $values = pd_csv_diff(['voornaam' => '', 'achternaam' => ''], $cells, $problems);
        foreach ($problems as $p) {
            $errors[] = "Rij $rowNum ($voornaam $achternaam): $p, deze waarde is overgeslagen";
        }
        $get = fn(string $f, string $default = '') => $values[$f][1] ?? $default;

        $employeeId = $fileId;
        if ($employeeId !== '') {
            $idTaken->execute([$employeeId]);
            if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/', $employeeId) || (int)$idTaken->fetchColumn() > 0 || isset($seenIds['new:' . $employeeId])) {
                $employeeId = '';
            }
        }
        if ($employeeId === '') {
            $employeeId = 'EMP' . time() . random_int(100, 999) . random_int(10, 99);
        }
        $seenIds['new:' . $employeeId] = true;
        $new++;
        if (count($preview) < 15) {
            $preview[] = "$voornaam $achternaam — nieuwe medewerker";
        }
        if ($dryRun) {
            continue;
        }

        $cols = ['employee_id' => $employeeId, 'naam' => "$voornaam $achternaam", 'voornaam' => $voornaam, 'achternaam' => $achternaam,
            'functie' => $get('functie'), 'afdeling' => $get('afdeling'), 'locatie' => $get('locatie'), 'home_locatie' => $get('locatie'),
            'bhv' => $get('bhv', 'Nee'), 'email' => $get('email'), 'telefoon' => $get('telefoon'),
            'foto_url' => $get('foto_url'), 'notities' => $get('notities'), 'status' => 'OUT', 'actief' => 1];
        if ($hasBirthdayCol && $get('verjaardag') !== '') {
            $cols['verjaardag'] = $get('verjaardag');
        }
        $db->prepare('INSERT INTO employees (`' . implode('`, `', array_keys($cols)) . '`) VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')
           ->execute(array_values($cols));
        pd_audit($db, $employeeId, 'INSERT', 'csv-import', null, "$voornaam $achternaam (" . $get('afdeling') . ', ' . $get('locatie') . ') aangemaakt via CSV');
    }

    if ($inTransaction) {
        $db->commit();
        $inTransaction = false;
    }

    $total = count($csv['rows']);
    $response = [
        'success'   => true,
        'dry_run'   => $dryRun,
        'new'       => $new,
        'updated'   => $updated,
        'unchanged' => $unchanged,
        'skipped'   => $skipped,
        'total_rows' => $total,
        'columns'   => array_values(array_filter($headers)),
        'ignored_columns' => $csv['unknown'],
        'preview'   => $preview,
        'more_changes' => max(0, ($new + $updated) - count($preview)),
        'errors'    => array_slice($errors, 0, 15),
        'more_errors' => max(0, count($errors) - 15),
    ];
    $response['message'] = ($dryRun ? 'Controle klaar, er is nog niets opgeslagen: ' : 'Import voltooid: ')
        . "$updated bijgewerkt, $new nieuw, $unchanged ongewijzigd, $skipped overgeslagen";
    echo json_encode($response);

} catch (Throwable $e) {
    if ($inTransaction && $db->inTransaction()) {
        $db->rollBack();
    }
    $msg = $e instanceof RuntimeException ? $e->getMessage() : pd_public_error($e);
    echo json_encode(['success' => false, 'error' => $msg]);
}
