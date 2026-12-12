<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * PeopleDisplay License Activation
 * Accessible WITHOUT a valid license — exempt from license_check.php
 * File: /activate_license.php
 */

declare(strict_types=1);

// Load session + DB + license functions
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/license.php';
// Do NOT include license_check.php here — this page is the exempt entry point

$error   = '';
$success = '';
$continuityKeyToShow = null; // set after a fresh activation on a continuity-eligible tier

// ── Reason messages from redirect ────────────────────────────
$reason = htmlspecialchars($_GET['reason'] ?? '');
$reasonMessages = [
    'not_activated'         => 'Geen actieve licentie gevonden. Voer uw licentiecode in om te activeren.',
    'expired'               => 'Uw licentie is verlopen. Neem contact op voor verlenging.',
    'revoked'               => 'Deze licentie is ingetrokken. Neem contact op met support.',
    'domain_mismatch'       => 'Deze licentie is geregistreerd voor een ander domein: <strong>' . htmlspecialchars($_GET['registered'] ?? 'onbekend') . '</strong> — activeer opnieuw met uw licentiecode, of vul hieronder uw continuity-sleutel in.',
    'invalid'               => 'Ongeldige licentie. Activeer opnieuw.',
    'starter_limit_exceeded'=> 'U heeft de gratis Starter limieten overschreden (max 10 medewerkers, 1 locatie, 3 gebruikers). Activeer een licentiecode om door te gaan, of verwijder overtollige records om binnen de Starter limieten te blijven.',
];
if ($reason !== '' && isset($reasonMessages[$reason])) {
    $error = $reasonMessages[$reason];
}

// ── Handle deactivation ───────────────────────────────────────
// 2.23.1: alleen via POST vanaf deze website en alleen voor een beheerder (was: een link
// die elke ingelogde gebruiker kon openen, ook vanaf een andere website).
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'deactivate') {
    $pdOwnHost = preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? '');
    $pdFromHost = '';
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $pdKey) {
        if (!empty($_SERVER[$pdKey])) { $pdFromHost = (string)parse_url($_SERVER[$pdKey], PHP_URL_HOST); break; }
    }
    $pdSameSite = ($pdFromHost === '' || strcasecmp($pdFromHost, $pdOwnHost) === 0);
    if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'] ?? '', ['admin', 'superadmin'], true)) {
        $error = 'U moet ingelogd zijn als beheerder om de licentie te deactiveren.';
    } elseif (!$pdSameSite) {
        $error = 'Verzoek niet toegestaan.';
    } else {
        deactivateLicense();
        header('Location: activate_license.php?reason=not_activated');
        exit;
    }
}

// ── Handle activation form submission ────────────────────────
$activationResult = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['license_key'])) {
    $licenseKey      = strtoupper(trim($_POST['license_key']));
    $activationResult = activateLicense($licenseKey);

    if ($activationResult['success']) {
        $info    = getLicenseInfo();
        $tierName = $info['tier_name'] ?? $activationResult['tier'];
        $success  = 'Licentie succesvol geactiveerd! Pakket: <strong>' . htmlspecialchars($tierName) . '</strong>';
        $error    = ''; // clear any prior error

        if (!empty($activationResult['continuity_key'])) {
            // Show the continuity key once — don't auto-redirect, give the customer
            // time to copy it before moving on.
            $continuityKeyToShow = $activationResult['continuity_key'];
        } else {
            header('Refresh: 2; url=admin/dashboard.php');
        }
    } else {
        $error = htmlspecialchars($activationResult['error']);
    }
}

// ── Handle continuity key redemption ─────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['continuity_key']) && trim($_POST['continuity_key']) !== '') {
    $continuityResult = redeemContinuityKey(trim($_POST['continuity_key']));
    if ($continuityResult['success']) {
        $success = 'Continuity-sleutel geaccepteerd. Deze licentie werkt voortaan op elk domein, zonder herkoppeling nodig.';
        $error   = '';
    } else {
        $error = htmlspecialchars($continuityResult['error']);
    }
}

// ── Current license state ────────────────────────────────────
$currentLicense    = getLicenseInfo();
$alreadyActivated  = $currentLicense
    && !empty($currentLicense['license_key'])
    && $currentLicense['license_status'] === 'active';

// Show the "I have a continuity key" form whenever there's a license on file
// (any status) that's on an eligible tier and not yet unlocked.
$showContinuityForm = $currentLicense
    && !empty($currentLicense['license_key'])
    && empty($currentLicense['continuity_unlocked'])
    && isContinuityEligibleTier($currentLicense['license_tier'] ?? '');
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Licentie Activeren — PeopleDisplay</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .container {
            background: #fff;
            border-radius: 12px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.25);
            width: 100%;
            max-width: 500px;
            padding: 40px;
        }

        /* Header */
        .logo {
            text-align: center;
            margin-bottom: 32px;
        }
        .logo h1 {
            color: #667eea;
            font-size: 26px;
            margin-bottom: 4px;
        }
        .logo p { color: #718096; font-size: 14px; }

        /* Alerts */
        .alert {
            padding: 14px 16px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-size: 14px;
            line-height: 1.5;
        }
        .alert-error   { background: #fff5f5; border-left: 4px solid #f56565; color: #742a2a; }
        .alert-success { background: #f0fff4; border-left: 4px solid #48bb78; color: #22543d; }
        .alert-info    { background: #ebf8ff; border-left: 4px solid #4299e1; color: #2a4365; }

        /* Form */
        .form-group { margin-bottom: 20px; }

        label {
            display: block;
            margin-bottom: 6px;
            color: #4a5568;
            font-weight: 600;
            font-size: 14px;
        }

        input[type="text"] {
            width: 100%;
            padding: 12px 14px;
            border: 2px solid #e2e8f0;
            border-radius: 8px;
            font-size: 16px;
            font-family: 'Courier New', 'Consolas', monospace;
            text-transform: uppercase;
            letter-spacing: 2px;
            transition: border-color 0.2s;
        }
        input[type="text"]:focus  { outline: none; border-color: #667eea; }
        input[type="text"].valid   { border-color: #48bb78; }
        input[type="text"].invalid { border-color: #f56565; }

        .form-hint { font-size: 12px; color: #a0aec0; margin-top: 5px; }

        /* Buttons */
        .btn {
            display: block;
            width: 100%;
            padding: 13px;
            background: #667eea;
            color: #fff;
            border: none;
            border-radius: 8px;
            font-size: 15px;
            font-weight: 700;
            cursor: pointer;
            text-align: center;
            text-decoration: none;
            transition: background 0.2s;
        }
        .btn:hover    { background: #5a67d8; }
        .btn:disabled { background: #cbd5e0; cursor: not-allowed; }
        .btn-green    { background: #48bb78; }
        .btn-green:hover { background: #38a169; }

        /* Current license panel */
        .license-panel {
            background: #f7fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 20px;
            margin-top: 20px;
        }
        .license-panel h3 {
            color: #2d3748;
            margin-bottom: 16px;
            font-size: 16px;
        }
        .detail-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 8px 0;
            border-bottom: 1px solid #e2e8f0;
            font-size: 14px;
        }
        .detail-row:last-child { border-bottom: none; }
        .detail-row .label     { color: #718096; }
        .detail-row .value     { font-weight: 600; color: #2d3748; }

        .badge-active  { background: #c6f6d5; color: #22543d; padding: 2px 10px; border-radius: 20px; font-size: 12px; font-weight: 700; }
        .badge-expired { background: #fed7d7; color: #742a2a; padding: 2px 10px; border-radius: 20px; font-size: 12px; font-weight: 700; }

        .deactivate-link {
            display: block;
            text-align: center;
            margin-top: 14px;
            color: #f56565;
            font-size: 13px;
            text-decoration: none;
        }
        .deactivate-link:hover { text-decoration: underline; }
        button.deactivate-link { background: none; border: 0; cursor: pointer; font-family: inherit; width: 100%; padding: 0; }

        /* Footer */
        .footer {
            text-align: center;
            margin-top: 28px;
            padding-top: 20px;
            border-top: 1px solid #e2e8f0;
            font-size: 13px;
            color: #a0aec0;
        }
        .footer a { color: #667eea; text-decoration: none; }
        .footer a:hover { text-decoration: underline; }
    </style>
</head>
<body>
<div class="container">

    <div class="logo">
        <h1>🔐 PeopleDisplay</h1>
        <p>Licentie Activatie</p>
    </div>

    <?php if ($error !== ''): ?>
    <div class="alert alert-error"><?= $error ?></div>
    <?php endif; ?>

    <?php if ($success !== ''): ?>
    <div class="alert alert-success">
        <?= $success ?><br>
        <?php if ($continuityKeyToShow === null): ?>
        <small>U wordt automatisch doorgestuurd naar het dashboard&hellip;</small>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($continuityKeyToShow !== null): ?>
    <div class="license-panel" style="border-color:#9ae6b4; background:#f0fff4;">
        <h3>Uw continuity-sleutel</h3>
        <p style="font-size:13px; color:#276749; margin-bottom:14px; line-height:1.6;">
            Bewaar deze sleutel op een veilige plek (bijv. wachtwoordmanager). Hiermee kunt u
            deze licentie op een later moment blijven gebruiken op een ander domein of bij een
            andere hosting-partij &mdash; ook als peopledisplay.nl dan niet meer bereikbaar is.
            U hoeft hem nu nergens voor in te vullen.
        </p>
        <div style="font-family:'Courier New',Consolas,monospace; font-size:18px; font-weight:700; letter-spacing:1px; text-align:center; background:#fff; border:2px dashed #48bb78; border-radius:8px; padding:16px; color:#22543d; word-break:break-all;">
            <?= htmlspecialchars($continuityKeyToShow) ?>
        </div>
    </div>
    <a href="admin/dashboard.php" class="btn btn-green" style="margin-top:20px; display:block;">
        Ik heb de sleutel bewaard — naar dashboard &rarr;
    </a>
    <?php endif; ?>

    <?php if ($continuityKeyToShow === null): ?>
    <?php if (!$alreadyActivated && $success === ''): ?>

        <!-- ── Activation form ── -->
        <form method="POST" id="activationForm">
            <div class="form-group">
                <label for="license_key">Licentiecode</label>
                <input
                    type="text"
                    id="license_key"
                    name="license_key"
                    placeholder="PDIS-XXXX-XXXX-XXXX"
                    maxlength="19"
                    autocomplete="off"
                    spellcheck="false"
                    required
                >
                <div class="form-hint">Formaat: PDIS-XXXX-XXXX-XXXX &mdash; ontvangen via e-mail na aankoop</div>
            </div>

            <button type="submit" class="btn" id="submitBtn" disabled>
                Activeer Licentie
            </button>
        </form>

        <?php if ($reason !== 'starter_limit_exceeded'): ?>
        <div style="margin-top:20px; padding:16px; background:#f0fff4; border:1px solid #9ae6b4; border-radius:8px; text-align:center;">
            <p style="font-size:14px; color:#276749; margin-bottom:10px;">
                <strong>Geen licentiecode?</strong><br>
                De Starter versie is gratis voor max 10 medewerkers, 1 locatie en 3 gebruikers.
            </p>
            <a href="admin/dashboard.php" class="btn btn-green" style="display:inline-block; width:auto; padding:10px 24px;">
                Doorgaan als Starter (gratis) &rarr;
            </a>
        </div>
        <?php endif; ?>

        <div class="footer">
            <p>Meer capaciteit nodig? <a href="https://peopledisplay.nl/prijzen" target="_blank">Bekijk de pakketten</a></p>
            <p style="margin-top:8px">Vragen? <a href="mailto:support@peopledisplay.nl">support@peopledisplay.nl</a></p>
        </div>

    <?php else: ?>

        <!-- ── Already activated: show info ── -->
        <?php $pdDomainMismatch = ($currentLicense['license_domain'] ?? '') !== getCurrentDomain() && empty($currentLicense['continuity_unlocked']); ?>
        <div class="alert <?= $pdDomainMismatch ? 'alert-error' : 'alert-info' ?>">
            <?php if ($pdDomainMismatch): ?>
                Deze licentie staat geregistreerd op een ander domein dan waar u nu bent
                (<strong><?= htmlspecialchars(getCurrentDomain()) ?></strong>). Vul hieronder uw
                licentiecode of continuity-sleutel opnieuw in om te herkoppelen.
            <?php else: ?>
                Er is al een actieve licentie op dit domein.
            <?php endif; ?>
        </div>

        <div class="license-panel">
            <h3>Huidige Licentie</h3>

            <div class="detail-row">
                <span class="label">Pakket</span>
                <span class="value"><?= htmlspecialchars($currentLicense['tier_name'] ?? '—') ?></span>
            </div>
            <div class="detail-row">
                <span class="label">Licentiecode</span>
                <span class="value"><?= htmlspecialchars($currentLicense['license_key'] ?? '—') ?></span>
            </div>
            <div class="detail-row">
                <span class="label">Geregistreerd domein</span>
                <span class="value"><?= htmlspecialchars($currentLicense['license_domain'] ?? '—') ?></span>
            </div>
            <?php if (!empty($currentLicense['continuity_unlocked'])): ?>
            <div class="detail-row">
                <span class="label">Continuity</span>
                <span class="value"><span class="badge-active">Ontgrendeld — werkt op elk domein</span></span>
            </div>
            <?php endif; ?>
            <div class="detail-row">
                <span class="label">Status</span>
                <span class="value">
                    <?php if (($currentLicense['license_status'] ?? '') === 'active'): ?>
                        <span class="badge-active">Actief</span>
                    <?php else: ?>
                        <span class="badge-expired"><?= htmlspecialchars(ucfirst($currentLicense['license_status'] ?? 'onbekend')) ?></span>
                    <?php endif; ?>
                </span>
            </div>
            <div class="detail-row">
                <span class="label">Geactiveerd op</span>
                <span class="value">
                    <?php
                    $at = $currentLicense['license_activated_at'] ?? '';
                    echo $at ? date('d-m-Y H:i', strtotime($at)) : '—';
                    ?>
                </span>
            </div>
            <?php if (!empty($currentLicense['license_expires_at'])): ?>
            <div class="detail-row">
                <span class="label">Vervalt op</span>
                <span class="value"><?= date('d-m-Y', strtotime($currentLicense['license_expires_at'])) ?></span>
            </div>
            <?php endif; ?>
        </div>

        <a href="admin/dashboard.php" class="btn btn-green" style="margin-top:20px">
            Naar Dashboard &rarr;
        </a>

        <?php if (isset($_SESSION['user_id']) && in_array($_SESSION['role'] ?? '', ['admin', 'superadmin'], true)): ?>
        <form method="post" action="activate_license.php" style="margin:0"
              onsubmit="return confirm('Weet u zeker dat u de licentie wilt deactiveren?\nDe software werkt niet meer totdat een nieuwe licentie wordt geactiveerd.');">
            <input type="hidden" name="action" value="deactivate">
            <button type="submit" class="deactivate-link">
                Deactiveer licentie (voor overdracht naar ander domein)
            </button>
        </form>
        <?php endif; ?>

    <?php endif; ?>
    <?php endif; // continuityKeyToShow === null ?>

    <?php if ($continuityKeyToShow === null && $showContinuityForm): ?>
    <div class="license-panel" style="margin-top:20px;">
        <h3>Ik heb al een continuity-sleutel</h3>
        <p style="font-size:13px; color:#718096; margin-bottom:14px;">
            Domein of hosting gewijzigd, of is peopledisplay.nl niet bereikbaar? Vul hier de
            continuity-sleutel in die u bij activering heeft ontvangen &mdash; de licentie werkt
            daarna blijvend op dit domein, zonder verdere herkoppeling.
        </p>
        <form method="POST">
            <div class="form-group" style="margin-bottom:14px;">
                <input
                    type="text"
                    name="continuity_key"
                    placeholder="PDEC-XXXX-XXXX-XXXX-XXXX"
                    autocomplete="off"
                    spellcheck="false"
                    style="text-transform:uppercase;"
                    required
                >
            </div>
            <button type="submit" class="btn" style="background:#48bb78;">Continuity-sleutel inwisselen</button>
        </form>
    </div>
    <?php endif; ?>

</div>

<script>
(function () {
    const input     = document.getElementById('license_key');
    const submitBtn = document.getElementById('submitBtn');
    if (!input) return;

    input.addEventListener('input', function (e) {
        // Strip everything except A-Z 0-9
        let raw = e.target.value.toUpperCase().replace(/[^A-Z0-9]/g, '');

        // Re-insert dashes at positions 4, 8, 12
        let formatted = '';
        for (let i = 0; i < raw.length && i < 16; i++) {
            if (i === 4 || i === 8 || i === 12) formatted += '-';
            formatted += raw[i];
        }

        e.target.value = formatted;

        const valid = /^PDIS-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/.test(formatted);

        input.classList.toggle('valid',   valid);
        input.classList.toggle('invalid', formatted.length === 19 && !valid);

        if (submitBtn) submitBtn.disabled = !valid;
    });
})();
</script>
</body>
</html>
