<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * BESTANDSNAAM: visitor_checkout.php
 * LOCATIE: /visitor_checkout.php (ROOT)
 */

require_once __DIR__ . '/includes/session_boot.php';
pd_session_start();
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/license_check.php';
require_once __DIR__ . '/includes/visitor_helper.php';

$token = (string)($_GET['token'] ?? '');
$message = '';
$error = '';
$visitor = null;   // gevonden bezoeker die nog moet bevestigen
$multiNote = '';   // uitleg bij een bezoek over meerdere dagen

if (!pd_visitor_available($db)) {
    $error = 'Bezoekersregistratie is op dit moment niet beschikbaar.';
} elseif ($token === '' || !preg_match('/^[a-f0-9]{16,128}$/', $token)) {
    $error = 'Ongeldige check-out link';
} else {
    $stmt = $db->prepare("
        SELECT * FROM visitors 
        WHERE checkout_token = ? 
        AND (tokens_valid_until IS NULL OR tokens_valid_until > NOW())
    ");
    $stmt->execute([$token]);
    $found = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$found) {
        $error = 'Check-out link is ongeldig of verlopen';
    } elseif ($found['status'] === 'VERTROKKEN') {
        $error = 'U bent al uitgecheckt';
    } elseif ($found['status'] !== 'BINNEN') {
        $error = 'U bent nog niet ingecheckt, dus uitchecken is niet nodig.';
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // Uitchecken gebeurt pas na een klik (POST): programma's die een link in een mail vooraf
        // openen (virusscanners, voorbeeldweergave) checken niemand meer uit.
        $stmt = $db->prepare("UPDATE visitors SET status = 'VERTROKKEN', checked_out_at = NOW() WHERE id = ? AND status = 'BINNEN'");
        $stmt->execute([$found['id']]);
        $message = $stmt->rowCount() > 0
            ? 'U bent succesvol uitgecheckt. Bedankt voor uw bezoek!'
            : 'U bent al uitgecheckt.';
        // Bezoek over meerdere dagen: de volgende dag weer inchecken met dezelfde knop
        [, $lastDay] = pd_visitor_days($found);
        if (!empty($found['is_multi_day']) && $lastDay && $lastDay > date('Y-m-d')) {
            $multiNote = 'Uw bezoek duurt tot en met ' . date('d-m-Y', strtotime($lastDay)) . '. Tot de volgende dag! Check dan opnieuw in met de knop \'Inchecken\' in uw bevestigingsmail en check aan het einde van de dag weer uit.';
        }
    } else {
        $visitor = $found; // eerst om bevestiging vragen
    }
}
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Uitchecken - PeopleDisplay</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: Arial, sans-serif; background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%); min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px; }
        .container { background: white; padding: 40px; border-radius: 12px; box-shadow: 0 10px 40px rgba(0,0,0,0.2); max-width: 500px; width: 100%; text-align: center; }
        h1 { color: #333; margin-bottom: 20px; }
        .success { background: #d4edda; color: #155724; padding: 20px; border-radius: 6px; margin: 20px 0; font-size: 18px; }
        .error { background: #f8d7da; color: #721c24; padding: 20px; border-radius: 6px; margin: 20px 0; }
        .icon { font-size: 60px; margin: 20px 0; }
        p { font-size: 16px; color: #666; margin: 15px 0; line-height: 1.6; }
        button { width: 100%; padding: 15px; background: #f5576c; color: white; border: none; border-radius: 6px; font-size: 16px; font-weight: bold; cursor: pointer; margin-top: 10px; }
        button:hover { background: #e0445a; }
        .multi-note { background: #fff3cd; border-left: 4px solid #ffb300; color: #5c4400; padding: 14px 16px; border-radius: 4px; margin: 20px 0; font-size: 14px; line-height: 1.55; text-align: left; }
    </style>
</head>
<body>
    <div class="container">
        <?php if ($error): ?>
            <div class="icon">❌</div>
            <h1>Check-out niet mogelijk</h1>
            <div class="error"><?= htmlspecialchars($error) ?></div>
        <?php elseif ($visitor): ?>
            <div class="icon">👋</div>
            <h1>Vertrekt u?</h1>
            <p>Hallo <?= htmlspecialchars($visitor['voornaam']) ?>, bevestig dat u het gebouw (<?= htmlspecialchars($visitor['locatie']) ?>) verlaat.</p>
            <form method="POST">
                <button type="submit">✓ Ja, ik vertrek</button>
            </form>
        <?php else: ?>
            <div class="icon">✅</div>
            <h1>Tot ziens!</h1>
            <div class="success"><?= htmlspecialchars($message) ?></div>
            <?php if ($multiNote !== ''): ?>
                <div class="multi-note"><strong>Bezoek over meerdere dagen</strong><br><?= htmlspecialchars($multiNote) ?></div>
            <?php endif; ?>
            <p>U kunt deze pagina nu sluiten.</p>
        <?php endif; ?>
    </div>
</body>
</html>
