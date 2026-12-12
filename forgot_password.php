<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * Wachtwoord vergeten (2.24.0): vraag een link aan om een nieuw wachtwoord te kiezen.
 * Het antwoord is altijd hetzelfde, ook als het account niet bestaat. Zie includes/password_reset.php.
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/password_reset.php';

if (isset($_SESSION['user_id'])) {
    header('Location: ' . pd_post_login_target($db, (int)$_SESSION['user_id'], $_SESSION['role'] ?? 'user'));
    exit;
}

$available = pd_reset_available($db);
$done = false;
$error = '';

if ($available && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!pd_reset_same_origin() || !pd_reset_csrf_ok()) {
        $error = 'De pagina is verlopen. Probeer het opnieuw.';
    } else {
        pd_reset_request($db, (string)($_POST['identifier'] ?? ''));
        usleep(random_int(250000, 500000)); // ongeveer even snel, of het account nu bestaat of niet
        pd_reset_purge($db);
        $done = true;
    }
}

pd_reset_page_start('Wachtwoord vergeten', $available && !$done ? 'Vul je gebruikersnaam of e-mailadres in. Je krijgt een e-mail met een link om een nieuw wachtwoord te kiezen.' : '');

if (!$available): ?>
        <div class="msg-error">Wachtwoord vergeten is op deze installatie niet beschikbaar. Vraag de beheerder om een nieuw wachtwoord voor je in te stellen.</div>
<?php elseif ($done): ?>
        <div class="msg-ok">Staat er een account met deze gegevens in PeopleDisplay, en is daar een e-mailadres bij ingevuld? Dan is er nu een e-mail naar dat adres gestuurd met een link om een nieuw wachtwoord te kiezen. De link werkt één keer en is <?= (int)PD_RESET_TTL_MINUTES ?> minuten geldig. Zie je niets, kijk dan ook in je ongewenste e-mail.</div>
<?php else: ?>
<?php if ($error): ?>
        <div class="msg-error">⚠️ <?= htmlspecialchars($error) ?></div>
<?php endif; ?>
        <form method="POST" action="forgot_password.php">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(pd_reset_csrf_token()) ?>">
            <div class="form-group">
                <label for="identifier">Gebruikersnaam of e-mailadres</label>
                <input type="text" id="identifier" name="identifier" required autofocus maxlength="255" autocomplete="username">
            </div>
            <button type="submit" class="btn">Stuur me een link</button>
        </form>
<?php endif;

pd_reset_page_end();
