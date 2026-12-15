<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * scherm.php
 * Upload naar: /scherm.php
 *
 * Start page for a screen device (2.11.0): open this address once in the browser of the TV,
 * stick or mini-PC. An unpaired screen shows a pairing code; once someone enters that code
 * under Infoscherm › Schermen, the screen opens the infoscreen by itself. A paired screen
 * goes straight to the infoscreen. No login and no password on the screen.
 */

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex');

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/version.php';
require_once __DIR__ . '/includes/infoscreen.php';

pd_infoscreen_ensure_schema($db);

if (pd_dev_active($db)) {
    header('Location: infoscherm.php');
    exit;
}

$error = '';
$device = null;
try {
    $device = pd_dev_start($db, (string)($_SERVER['REMOTE_ADDR'] ?? ''), (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
} catch (RuntimeException $e) {
    $error = pd_public_error($e);
} catch (\Throwable $e) {
    error_log('scherm.php: ' . $e->getMessage());
    $error = 'Er ging iets mis. Het scherm probeert het over een minuut opnieuw.';
}
$code = $device ? pd_dev_format_code((string)$device['pair_code']) : '';
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/scherm.php')), '/');
$adminUrl = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? '') . $base . '/admin/infoscreen_manage.php?tab=schermen';
?><!DOCTYPE html>
<html lang="nl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Scherm koppelen — PeopleDisplay</title>
<link rel="icon" href="favicon.ico">
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
html, body { height: 100%; }
body { font-family: "Segoe UI", system-ui, -apple-system, Roboto, Arial, sans-serif; background: linear-gradient(135deg, #0b1f3a, #143a6b);
    color: #fff; display: flex; align-items: center; justify-content: center; text-align: center; padding: 4vmin; cursor: none; }
.box { max-width: 1100px; }
h1 { font-size: clamp(22px, 4.5vmin, 60px); font-weight: 700; margin-bottom: 3vmin; opacity: .92; }
.code { white-space: nowrap; font-size: clamp(48px, 13vmin, 200px); font-weight: 800; letter-spacing: .08em; font-variant-numeric: tabular-nums;
    background: rgba(255,255,255,.1); border: .5vmin solid rgba(255,255,255,.25); border-radius: 3vmin; padding: 1vmin 5vmin; display: inline-block; }
.steps { margin-top: 4vmin; font-size: clamp(14px, 2.6vmin, 36px); line-height: 1.6; opacity: .88; }
.steps code { background: rgba(255,255,255,.12); padding: .1em .4em; border-radius: .3em; font-size: .9em; word-break: break-all; }
.wait { margin-top: 3vmin; font-size: clamp(12px, 2vmin, 28px); opacity: .65; }
.err { font-size: clamp(16px, 3vmin, 40px); background: rgba(220,38,38,.25); border: 2px solid rgba(248,113,113,.6); padding: 2vmin 3vmin; border-radius: 2vmin; }
.foot { position: fixed; bottom: 2vmin; left: 0; right: 0; font-size: clamp(10px, 1.5vmin, 18px); opacity: .45; }
</style>
</head>
<body>
<div class="box">
<?php if ($error): ?>
    <div class="err"><?= htmlspecialchars($error) ?></div>
<?php else: ?>
    <h1>📺 Dit scherm koppelen</h1>
    <div class="code" id="code"><?= htmlspecialchars($code) ?></div>
    <div class="steps">
        Log op een computer of telefoon in bij PeopleDisplay en ga naar<br>
        <strong>Infoscherm › Schermen › Scherm koppelen</strong> en vul deze code in.<br>
        <code><?= htmlspecialchars($adminUrl) ?></code>
    </div>
    <div class="wait" id="wait">Wachten op koppeling… de code is <?= PD_DEV_CODE_MINUTES ?> minuten geldig en vernieuwt zichzelf.</div>
<?php endif; ?>
</div>
<div class="foot">PeopleDisplay <?= htmlspecialchars(PD_CURRENT_VERSION) ?></div>
<script>
(function () {
    // Ask every 5 seconds whether the screen has been paired; a new code after it expires
    const hasCode = <?= json_encode((bool)$device) ?>;
    async function check() {
        try {
            const r = await fetch('api/screen_pair.php?action=status', { credentials: 'same-origin', cache: 'no-store' });
            const d = await r.json();
            if (d.status === 'active') { location.replace('infoscherm.php'); return; }
            if (d.status !== 'pending') { location.reload(); return; }
        } catch (e) { /* offline: try again */ }
        setTimeout(check, 5000);
    }
    if (hasCode) setTimeout(check, 5000); else setTimeout(() => location.reload(), 60000);
    // Keep the display awake where the browser allows it
    try { if ('wakeLock' in navigator) navigator.wakeLock.request('screen').catch(() => {}); } catch (e) { /* not allowed */ }
})();
</script>
</body>
</html>
