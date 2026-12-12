<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * BESTANDSNAAM: visitor_register.php
 * LOCATIE: /visitor_register.php (ROOT)
 * VERSIE: 2.1 - Contactpersoon dropdown per locatie
 */

require_once __DIR__ . '/includes/session_boot.php';
pd_session_start();
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/license_check.php';
require_once __DIR__ . '/includes/email_helper.php'; // laadt ook includes/visitor_helper.php

$message = '';
$error = '';
$available = pd_visitor_available($db);

// Melding na het opslaan staat in de sessie: na de redirect zie je hem één keer, en vernieuwen
// van de pagina verstuurt het formulier niet nog een keer.
if (!empty($_SESSION['pd_visitor_flash'])) {
    $flash = $_SESSION['pd_visitor_flash'];
    unset($_SESSION['pd_visitor_flash']);
    if (($flash['type'] ?? '') === 'success') $message = (string)($flash['text'] ?? '');
}

// Get locations from database
$locations = $available
    ? $db->query("SELECT location_name FROM locations WHERE active = 1 ORDER BY location_name")->fetchAll(PDO::FETCH_COLUMN)
    : [];

if ($available && $_SERVER['REQUEST_METHOD'] === 'POST') {
    // Tegen formulierrobots: een verborgen veld dat een mens leeg laat, en een minimale invultijd
    $shownAt = (int)($_SESSION['pd_visitor_form_at'] ?? 0);
    $tooFast = $shownAt > 0 && (time() - $shownAt) < 3;
    if (!empty($_POST['website']) || $tooFast) {
        $error = $tooFast ? 'Even geduld, probeer het over een paar seconden opnieuw.' : 'De aanmelding kon niet worden verwerkt.';
    } else {
        $check = pd_visitor_validate_registration($db, $_POST);
        $d = $check['data'];
        if ($check['errors']) {
            $error = implode(' ', $check['errors']);
        } elseif (($limit = pd_visitor_throttle($db, $d['email'])) !== null) {
            $error = $limit;
        } else {
            try {
                // Dezelfde aanmelding binnen 10 minuten (dubbel geklikt): niet nog een keer opslaan of mailen
                $dup = $db->prepare("SELECT COUNT(*) FROM visitors
                                     WHERE email = ? AND locatie = ? AND contactpersoon = ? AND bezoek_datum = ?
                                       AND created_at > (NOW() - INTERVAL 10 MINUTE)");
                $dup->execute([$d['email'], $d['locatie'], $d['contactpersoon'], $d['bezoek_datum']]);
                $sent = true;
                if (!(int)$dup->fetchColumn()) {
                    $checkinToken = generateSecureToken();
                    $checkoutToken = generateSecureToken();
                    // De link werkt tot de dag na het (laatste) bezoek, met minimaal 30 dagen
                    $lastDay = $d['end_date'] ?: $d['bezoek_datum'];
                    $tokensValidUntil = date('Y-m-d H:i:s', max(strtotime('+30 days'), strtotime($lastDay . ' +2 days')));

                    $stmt = $db->prepare("
                        INSERT INTO visitors (
                            voornaam, achternaam, email, telefoon, bedrijf,
                            contactpersoon, locatie, bezoek_datum, tijd, status,
                            is_multi_day, start_date, end_date,
                            checkin_token, checkout_token, tokens_valid_until,
                            created_at
                        ) VALUES (
                            ?, ?, ?, ?, ?,
                            ?, ?, ?, ?, 'AANGEMELD',
                            ?, ?, ?,
                            ?, ?, ?,
                            NOW()
                        )
                    ");
                    $stmt->execute([
                        $d['voornaam'], $d['achternaam'], $d['email'], $d['telefoon'], $d['bedrijf'],
                        $d['contactpersoon'], $d['locatie'], $d['bezoek_datum'], $d['tijd'],
                        $d['is_multi_day'], $d['start_date'], $d['end_date'],
                        $checkinToken, $checkoutToken, $tokensValidUntil
                    ]);
                    $visitorId = $db->lastInsertId();

                    // Mails: een mislukte mail mag de aanmelding niet stuk maken, maar de bezoeker hoort het wel
                    $sent = sendRegistrationEmail($db, $visitorId);
                    sendEmployeeNotification($db, $visitorId, 'registration');
                }

                $_SESSION['pd_visitor_flash'] = ['type' => 'success', 'text' => $sent
                    ? 'Registratie succesvol! U ontvangt een bevestigingsmail met een knop om in te checken.'
                        . (!empty($d['is_multi_day']) ? ' Omdat uw bezoek meerdere dagen duurt, checkt u elke dag opnieuw in en uit met die knop. Bewaar de e-mail tot het einde van uw bezoek.' : '')
                    : 'Uw registratie is opgeslagen, maar de bevestigingsmail kon niet worden verstuurd. Neem contact op met uw contactpersoon.'];
                unset($_SESSION['pd_visitor_form_at']);
                header('Location: ' . strtok($_SERVER['REQUEST_URI'] ?? 'visitor_register.php', '?'));
                exit;
            } catch (PDOException $e) {
                error_log('visitor_register.php: ' . $e->getMessage());
                $error = 'Er ging iets mis bij het opslaan van uw aanmelding. Probeer het later opnieuw.';
            }
        }
    }
}
if ($available && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $_SESSION['pd_visitor_form_at'] = time();
}
$todayStr = date('Y-m-d');
$preContact = (string)($_POST['contactpersoon'] ?? '');
$isMulti = !empty($_POST['is_multi_day']);
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bezoeker Registreren - PeopleDisplay</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: Arial, sans-serif; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); min-height: 100vh; padding: 20px; }
        .container { max-width: 700px; margin: 0 auto; background: white; padding: 40px; border-radius: 12px; box-shadow: 0 10px 40px rgba(0,0,0,0.2); }
        h1 { color: #333; margin-bottom: 10px; text-align: center; }
        .subtitle { text-align: center; color: #666; margin-bottom: 30px; }
        .success { background: #d4edda; color: #155724; padding: 15px; border-radius: 6px; margin-bottom: 20px; border: 1px solid #c3e6cb; }
        .error { background: #f8d7da; color: #721c24; padding: 15px; border-radius: 6px; margin-bottom: 20px; border: 1px solid #f5c6cb; }
        .form-group { margin-bottom: 20px; }
        label { display: block; margin-bottom: 6px; font-weight: bold; color: #555; }
        label .required { color: #e74c3c; }
        input[type="text"], input[type="email"], input[type="tel"], input[type="date"], input[type="time"], select {
            width: 100%; padding: 12px; border: 1px solid #ddd; border-radius: 6px; font-size: 14px; transition: border 0.3s;
        }
        input:focus, select:focus { outline: none; border-color: #667eea; box-shadow: 0 0 0 3px rgba(102,126,234,0.1); }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; }
        button { width: 100%; padding: 15px; background: #667eea; color: white; border: none; border-radius: 6px; font-size: 16px; font-weight: bold; cursor: pointer; transition: all 0.3s; }
        button:hover { background: #5568d3; transform: translateY(-2px); box-shadow: 0 4px 12px rgba(102,126,234,0.4); }
        .checkbox-group { display: flex; align-items: center; gap: 10px; padding: 15px; background: #f8f9fa; border-radius: 6px; }
        .checkbox-group input[type="checkbox"] { width: 20px; height: 20px; cursor: pointer; }
        .checkbox-group label { margin: 0; font-weight: normal; cursor: pointer; }
        .multi-day-fields { display: none; margin-top: 15px; padding: 15px; background: #fff3cd; border-radius: 6px; }
        .multi-day-fields.active { display: block; }
        #single-day-fields, #multi-day-fields { margin-top: 15px; }
        .privacy-link { text-align: center; margin-top: 15px; font-size: 13px; }
        .privacy-link a { color: #667eea; text-decoration: none; }
        .privacy-link a:hover { text-decoration: underline; }
        .loading { color: #666; font-style: italic; }
        @media (max-width: 600px) {
            .form-row { grid-template-columns: 1fr; }
            .container { padding: 20px; }
        }
    </style>
</head>
<body>
    <div class="container">
        <h1>📋 Bezoeker Registreren</h1>
        <p class="subtitle">Vul onderstaand formulier in om uzelf te registreren als bezoeker</p>
        
        <?php if ($message): ?>
            <div class="success">✅ <?= htmlspecialchars($message) ?></div>
        <?php endif; ?>
        
        <?php if ($error): ?>
            <div class="error">❌ <?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        
        <?php if (!$available): ?>
            <div class="error">Bezoekersregistratie is op dit moment niet beschikbaar.</div>
        <?php else: ?>
        <form method="POST" autocomplete="on">
            <div style="position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden" aria-hidden="true">
                <label>Website (laat leeg) <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label>Voornaam <span class="required">*</span></label>
                    <input type="text" name="voornaam" required maxlength="100" autocomplete="given-name" value="<?= htmlspecialchars($_POST['voornaam'] ?? '') ?>">
                </div>
                
                <div class="form-group">
                    <label>Achternaam <span class="required">*</span></label>
                    <input type="text" name="achternaam" required maxlength="100" autocomplete="family-name" value="<?= htmlspecialchars($_POST['achternaam'] ?? '') ?>">
                </div>
            </div>
            
            <div class="form-row">
                <div class="form-group">
                    <label>E-mailadres <span class="required">*</span></label>
                    <input type="email" name="email" required maxlength="255" autocomplete="email" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
                </div>
                
                <div class="form-group">
                    <label>Telefoonnummer</label>
                    <input type="tel" name="telefoon" maxlength="50" autocomplete="tel" value="<?= htmlspecialchars($_POST['telefoon'] ?? '') ?>">
                </div>
            </div>
            
            <div class="form-group">
                <label>Bedrijf</label>
                <input type="text" name="bedrijf" maxlength="255" autocomplete="organization" value="<?= htmlspecialchars($_POST['bedrijf'] ?? '') ?>">
            </div>
            
            <!-- STAP 1: LOCATIE EERST -->
            <div class="form-group">
                <label>Locatie <span class="required">*</span></label>
                <select name="locatie" id="locatie-select" required onchange="loadContactPersons()">
                    <option value="">-- Selecteer locatie --</option>
                    <?php foreach ($locations as $loc): ?>
                        <option value="<?= htmlspecialchars($loc) ?>" <?= (isset($_POST['locatie']) && $_POST['locatie'] === $loc) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($loc) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            
            <!-- STAP 2: CONTACTPERSOON DROPDOWN (dynamisch geladen) -->
            <div class="form-group">
                <label>Contactpersoon / Medewerker <span class="required">*</span></label>
                <select name="contactpersoon" id="contactpersoon-select" required disabled>
                    <option value="">-- Selecteer eerst een locatie --</option>
                </select>
            </div>
            
            <div class="checkbox-group">
                <input type="checkbox" name="is_multi_day" id="is_multi_day" onchange="toggleMultiDay()" <?= $isMulti ? 'checked' : '' ?>>
                <label for="is_multi_day">📅 Dit is een bezoek over meerdere dagen</label>
            </div>
            
            <div id="multi-day-fields" class="multi-day-fields">
                <p style="margin-bottom:12px;font-size:14px;color:#5c4400;line-height:1.5;"><strong>Let op:</strong> bij een bezoek over meerdere dagen checkt u <strong>elke dag opnieuw</strong> in en uit. Gebruik daarvoor elke dag dezelfde knop 'Inchecken' in de bevestigingsmail die u straks ontvangt.</p>
                <div class="form-row">
                    <div class="form-group">
                        <label>Startdatum</label>
                        <input type="date" name="start_date" min="<?= $todayStr ?>" value="<?= htmlspecialchars($_POST['start_date'] ?? date('Y-m-d')) ?>">
                    </div>
                    
                    <div class="form-group">
                        <label>Einddatum</label>
                        <input type="date" name="end_date" min="<?= $todayStr ?>" value="<?= htmlspecialchars($_POST['end_date'] ?? date('Y-m-d')) ?>">
                    </div>
                </div>
            </div>
            
            <div id="single-day-fields">
                <div class="form-row">
                    <div class="form-group">
                        <label>Bezoekdatum <span class="required">*</span></label>
                        <input type="date" name="bezoek_datum" required min="<?= $todayStr ?>" value="<?= htmlspecialchars($_POST['bezoek_datum'] ?? date('Y-m-d')) ?>">
                    </div>
                    
                    <div class="form-group">
                        <label>Verwachte tijd</label>
                        <input type="time" name="tijd" value="<?= htmlspecialchars($_POST['tijd'] ?? date('H:i')) ?>">
                    </div>
                </div>
            </div>
            
            <button type="submit">Registreren</button>
            
            <div class="privacy-link">
                Door te registreren gaat u akkoord met onze <a href="privacy.php" target="_blank">privacyverklaring</a>
            </div>
        </form>
        <?php endif; ?>
    </div>
    
    <script>
        const PRESELECTED_CONTACT = <?= json_encode($preContact, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        // Toggle multi-day fields
        function toggleMultiDay() {
            const checkbox = document.getElementById('is_multi_day');
            const multiDayFields = document.getElementById('multi-day-fields');
            const singleDayFields = document.getElementById('single-day-fields');
            
            const on = checkbox.checked;
            multiDayFields.classList.toggle('active', on);
            singleDayFields.style.display = on ? 'none' : 'block';
            // Velden die je niet ziet worden niet verstuurd en niet gecontroleerd
            multiDayFields.querySelectorAll('input').forEach(i => { i.disabled = !on; i.required = on; });
            singleDayFields.querySelectorAll('input').forEach(i => { i.disabled = on; if (i.name === 'bezoek_datum') i.required = !on; });
        }
        
        // Load contact persons based on selected location
        async function loadContactPersons() {
            const locatieSelect = document.getElementById('locatie-select');
            const contactSelect = document.getElementById('contactpersoon-select');
            const selectedLocatie = locatieSelect.value;
            
            // Reset dropdown
            contactSelect.innerHTML = '<option value="">-- Laden... --</option>';
            contactSelect.disabled = true;
            
            if (!selectedLocatie) {
                contactSelect.innerHTML = '<option value="">-- Selecteer eerst een locatie --</option>';
                return;
            }
            
            try {
                // Fetch employees for this location
                const response = await fetch('api/get_employees_by_location.php?locatie=' + encodeURIComponent(selectedLocatie));
                const data = await response.json();
                
                if (data.success && data.employees && data.employees.length > 0) {
                    contactSelect.innerHTML = '<option value="">-- Selecteer medewerker --</option>';
                    
                    data.employees.forEach(emp => {
                        const option = document.createElement('option');
                        option.value = emp.naam;
                        option.textContent = emp.naam + (emp.functie ? ' (' + emp.functie + ')' : '');
                        if (emp.naam === PRESELECTED_CONTACT) option.selected = true;
                        contactSelect.appendChild(option);
                    });
                    
                    contactSelect.disabled = false;
                } else {
                    contactSelect.innerHTML = '<option value="">Geen medewerkers gevonden op deze locatie</option>';
                }
            } catch (error) {
                console.error('Error loading employees:', error);
                contactSelect.innerHTML = '<option value="">Fout bij laden medewerkers</option>';
            }
        }
        
        // Initialize on load
        toggleMultiDay();
        
        // If location already selected (after form submit error), load employees
        if (document.getElementById('locatie-select').value) {
            loadContactPersons();
        }
    </script>
</body>
</html>
