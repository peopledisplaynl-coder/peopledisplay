<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * Nieuw wachtwoord kiezen met de link uit de e-mail (2.24.0). Zie includes/password_reset.php.
 *
 * De link bevat het token; zodra hij klopt, bewaren we het token in de sessie en sturen we door naar
 * deze pagina zonder token in de adresbalk, zodat het niet in de browsergeschiedenis of bij een
 * volgende website terechtkomt.
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/password_reset.php';

header('Referrer-Policy: no-referrer');

// Stap 1: de link uit de e-mail
if (isset($_GET['token'])) {
    $reset = pd_reset_find($db, (string)$_GET['token']);
    if ($reset) {
        $_SESSION['pd_reset_token'] = (string)$_GET['token'];
    } else {
        unset($_SESSION['pd_reset_token']);
        $_SESSION['pd_reset_invalid'] = 1;
    }
    header('Location: password_reset.php');
    exit;
}

$reset = isset($_SESSION['pd_reset_token']) ? pd_reset_find($db, (string)$_SESSION['pd_reset_token']) : null;
$error = '';
$done = false;

// Stap 3: nieuw wachtwoord opslaan
if ($reset && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $new = (string)($_POST['new_password'] ?? '');
    $again = (string)($_POST['new_password2'] ?? '');
    if (!pd_reset_same_origin() || !pd_reset_csrf_ok()) {
        $error = 'De pagina is verlopen. Open de link uit de e-mail nog eens.';
    } elseif ($new !== $again) {
        $error = 'De twee wachtwoorden zijn niet hetzelfde.';
    } elseif (($policy = pd_password_policy_error($new)) !== null) {
        $error = $policy;
    } elseif (strcasecmp($new, (string)$reset['username']) === 0) {
        $error = 'Kies een wachtwoord dat niet gelijk is aan je gebruikersnaam.';
    } else {
        try {
            pd_reset_apply($db, $reset, $new);
            unset($_SESSION['pd_reset_token'], $_SESSION['pd_reset_csrf']);
            $done = true;
        } catch (RuntimeException $e) {
            $reset = null; // intussen gebruikt of verlopen
        } catch (Throwable $e) {
            error_log('password_reset.php: ' . $e->getMessage());
            $error = 'Er ging iets mis. Probeer het opnieuw of neem contact op met de beheerder.';
        }
    }
}

if ($done) {
    pd_reset_page_start('Wachtwoord gewijzigd');
    ?>
        <div class="msg-ok">Je nieuwe wachtwoord is ingesteld. Je bent op alle apparaten uitgelogd. Log nu in met je nieuwe wachtwoord. Staat tweestapsverificatie aan voor je account, dan vraagt PeopleDisplay daarna nog steeds om de code uit je app.</div>
<?php
    pd_reset_page_end();
    exit;
}

if (!$reset) {
    $explicit = !empty($_SESSION['pd_reset_invalid']);
    unset($_SESSION['pd_reset_invalid']);
    pd_reset_page_start('Link werkt niet');
    ?>
        <div class="msg-error">Deze link werkt niet (meer). Een link kan maar één keer worden gebruikt en is <?= (int)PD_RESET_TTL_MINUTES ?> minuten geldig. Heb je intussen een nieuwe aangevraagd, dan werkt alleen de nieuwste.</div>
        <div class="back"><a href="forgot_password.php">Een nieuwe link aanvragen</a></div>
<?php
    pd_reset_page_end();
    exit;
}

pd_reset_page_start('Nieuw wachtwoord', 'Kies een nieuw wachtwoord voor ' . $reset['username'] . '.');
?>
<?php if ($error): ?>
        <div class="msg-error">⚠️ <?= htmlspecialchars($error) ?></div>
<?php endif; ?>
        <form method="POST" action="password_reset.php" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(pd_reset_csrf_token()) ?>">
            <div class="form-group">
                <label for="new_password">Nieuw wachtwoord</label>
                <input type="password" id="new_password" name="new_password" required autofocus autocomplete="new-password" minlength="<?= (int)PD_MIN_PASSWORD_LENGTH ?>">
                <div class="hint">Minimaal <?= (int)PD_MIN_PASSWORD_LENGTH ?> tekens. Een zin van drie of vier woorden is sterk en makkelijk te onthouden.</div>
            </div>
            <div class="form-group">
                <label for="new_password2">Nieuw wachtwoord nog eens</label>
                <input type="password" id="new_password2" name="new_password2" required autocomplete="new-password" minlength="<?= (int)PD_MIN_PASSWORD_LENGTH ?>">
            </div>
            <button type="submit" class="btn">Wachtwoord instellen</button>
        </form>
<?php
pd_reset_page_end();
