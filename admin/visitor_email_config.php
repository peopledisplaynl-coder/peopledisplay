<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
// /admin/visitor_email_config.php
// Admin interface voor bezoeker email instellingen

require_once '../includes/db.php';
require_once 'auth_helper.php';
requireAdmin();
requireAdminFeature('manage_visitors');

require_once '../includes/visitor_helper.php';

// De kolommen voor de privacyverklaring staan ook in includes/migrations.php; hier nog een keer,
// zodat deze pagina ook werkt als het dashboard na de update nog niet is geopend.
foreach (['privacy_org_name' => 'VARCHAR(150) DEFAULT NULL', 'privacy_org_address' => 'VARCHAR(255) DEFAULT NULL',
          'privacy_contact_email' => 'VARCHAR(255) DEFAULT NULL', 'privacy_contact_phone' => 'VARCHAR(50) DEFAULT NULL'] as $col => $def) {
    try {
        if (!$db->query("SHOW COLUMNS FROM `config` LIKE '$col'")->fetch()) {
            $db->exec("ALTER TABLE `config` ADD COLUMN `$col` $def");
        }
    } catch (PDOException $e) { error_log('visitor_email_config.php: ' . $e->getMessage()); }
}

// Melding na opslaan (de pagina wordt na het opslaan opnieuw geladen)
if (!empty($_SESSION['pd_vec_flash'])) {
    $success = (string)$_SESSION['pd_vec_flash'];
    unset($_SESSION['pd_vec_flash']);
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fallback_email = trim((string)($_POST['fallback_email'] ?? ''));
    $org_name    = pd_visitor_clean($_POST['privacy_org_name'] ?? '', 150);
    $org_address = trim(mb_substr(preg_replace('/[^\P{C}\n]+/u', ' ', str_replace("\r", '', (string)($_POST['privacy_org_address'] ?? ''))), 0, 255));
    $org_email   = pd_visitor_clean($_POST['privacy_contact_email'] ?? '', 255);
    $org_phone   = pd_visitor_clean($_POST['privacy_contact_phone'] ?? '', 50);

    if (!pd_visitor_csrf_ok($_POST['csrf'] ?? '')) {
        $error = "De pagina was verlopen. Probeer het opnieuw.";
    } elseif ($fallback_email !== '' && !filter_var($fallback_email, FILTER_VALIDATE_EMAIL)) {
        $error = "Ongeldig fallback email adres";
    } elseif ($org_email !== '' && !filter_var($org_email, FILTER_VALIDATE_EMAIL)) {
        $error = "Ongeldig e-mailadres voor de privacyverklaring";
    } elseif ($org_phone !== '' && !preg_match('/^[0-9+()\-\s\/.]{5,50}$/', $org_phone)) {
        $error = "Ongeldig telefoonnummer voor de privacyverklaring";
    } else {
        try {
            $stmt = $db->prepare("UPDATE config SET visitor_notification_fallback_email = ?,
                    privacy_org_name = ?, privacy_org_address = ?, privacy_contact_email = ?, privacy_contact_phone = ?
                WHERE id = 1");
            $stmt->execute([$fallback_email ?: null, $org_name ?: null, $org_address ?: null, $org_email ?: null, $org_phone ?: null]);
            $_SESSION['pd_vec_flash'] = "Instellingen opgeslagen!";
            header('Location: visitor_email_config.php');
            exit;
        } catch (PDOException $e) {
            error_log('visitor_email_config.php: ' . $e->getMessage());
            $error = "De instellingen konden niet worden opgeslagen.";
        }
    }
    $org = ['name' => $org_name, 'address' => $org_address, 'email' => $org_email, 'phone' => $org_phone];
} else {
    $org = null;
}

// Load current config
try {
    $stmt = $db->query("SELECT visitor_notification_fallback_email FROM config WHERE id = 1");
    $config = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!isset($fallback_email)) $fallback_email = $config['visitor_notification_fallback_email'] ?? '';
} catch (PDOException $e) {
    error_log('visitor_email_config.php: ' . $e->getMessage());
    $error = "Kon configuratie niet laden.";
    $fallback_email = '';
}
if ($org === null) $org = pd_visitor_org($db);
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bezoeker Email Instellingen</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            padding: 20px;
        }
        .container {
            max-width: 800px;
            margin: 0 auto;
            background: white;
            border-radius: 12px;
            padding: 30px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.2);
        }
        h1 {
            color: #333;
            margin-bottom: 10px;
            font-size: 28px;
        }
        .subtitle {
            color: #666;
            margin-bottom: 30px;
            font-size: 14px;
        }
        .info-box {
            background: #e3f2fd;
            border-left: 4px solid #2196f3;
            padding: 15px;
            margin-bottom: 25px;
            border-radius: 4px;
        }
        .info-box h3 {
            color: #1976d2;
            margin-bottom: 8px;
            font-size: 16px;
        }
        .info-box ul {
            margin-left: 20px;
            color: #555;
        }
        .info-box li {
            margin: 5px 0;
        }
        .form-group {
            margin-bottom: 25px;
        }
        label {
            display: block;
            margin-bottom: 8px;
            font-weight: 600;
            color: #333;
        }
        input[type="email"], input[type="text"], textarea {
            width: 100%;
            padding: 12px;
            border: 2px solid #ddd;
            border-radius: 6px;
            font-size: 15px;
            transition: border-color 0.3s;
        }
        input[type="email"]:focus, input[type="text"]:focus, textarea:focus {
            outline: none;
            border-color: #667eea;
        }
        textarea { font-family: inherit; resize: vertical; }
        h2 { color: #333; font-size: 20px; margin: 35px 0 10px; padding-top: 25px; border-top: 1px solid #eee; }
        .warn-box { background: #fff3cd; border-left: 4px solid #ffb300; color: #5c4400; padding: 12px 15px; border-radius: 4px; margin-bottom: 20px; font-size: 14px; line-height: 1.55; }
        .help-text {
            font-size: 13px;
            color: #666;
            margin-top: 5px;
        }
        .btn-group {
            display: flex;
            gap: 10px;
            margin-top: 30px;
        }
        button {
            padding: 12px 30px;
            border: none;
            border-radius: 6px;
            font-size: 15px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s;
        }
        .btn-primary {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
        }
        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 20px rgba(102, 126, 234, 0.4);
        }
        .btn-secondary {
            background: #e0e0e0;
            color: #333;
        }
        .btn-secondary:hover {
            background: #d0d0d0;
        }
        .alert {
            padding: 15px;
            border-radius: 6px;
            margin-bottom: 20px;
            font-weight: 500;
        }
        .alert-success {
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }
        .alert-error {
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }
        .back-link {
            display: inline-block;
            margin-bottom: 20px;
            color: white;
            text-decoration: none;
            font-weight: 600;
        }
        .back-link:hover {
            text-decoration: underline;
        }
    </style>
</head>
<body>
    <a href="dashboard.php" class="back-link">← Terug naar Dashboard</a>
    
    <div class="container">
        <h1>📧 Bezoeker Email Instellingen</h1>
        <p class="subtitle">Email notificaties en privacyverklaring voor bezoekers</p>
        
        <?php if (isset($success)): ?>
            <div class="alert alert-success">✅ <?= htmlspecialchars($success) ?></div>
        <?php endif; ?>
        
        <?php if (isset($error)): ?>
            <div class="alert alert-error">❌ <?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        
        <div class="info-box">
            <h3>📬 Hoe werkt het?</h3>
            <ul>
                <li><strong>Bezoeker meldt zich aan</strong> → Medewerker krijgt email</li>
                <li><strong>Medewerker heeft geen email?</strong> → Fallback email ontvangt het</li>
                <li><strong>Bij check-in</strong> → Ook email notificatie</li>
            </ul>
        </div>
        
        <form method="POST">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars(pd_visitor_csrf_token()) ?>">
            <div class="form-group">
                <label for="fallback_email">
                    Fallback Email Adres
                </label>
                <input 
                    type="email" 
                    id="fallback_email" 
                    name="fallback_email" 
                    value="<?= htmlspecialchars($fallback_email) ?>"
                    placeholder="receptie@jouwbedrijf.nl"
                >
                <div class="help-text">
                    Dit email adres ontvangt notificaties wanneer de betreffende medewerker geen email adres heeft ingevuld.
                    Laat leeg om geen fallback te gebruiken.
                </div>
            </div>
            
            <h2>🔒 Privacyverklaring</h2>
            <p class="help-text" style="margin-bottom:15px;">
                Bezoekers lezen de <a href="../privacy.php" target="_blank">privacyverklaring</a> bij het inchecken. Deze gegevens staan daar als
                de organisatie die verantwoordelijk is voor de verwerking, en onder Contact. Ze zijn per installatie anders;
                PeopleDisplay is alleen de software en niet verantwoordelijk voor uw verwerking van persoonsgegevens.
                Laat de tekst zo nodig controleren door uw functionaris gegevensbescherming of juridisch adviseur.
            </p>
            <?php if (!pd_visitor_org_complete($org)): ?>
                <div class="warn-box">⚠️ Nog niet volledig ingevuld: vul minimaal de organisatienaam en een e-mailadres of telefoonnummer in. Tot die tijd tonen bezoekers geen contactgegevens.</div>
            <?php endif; ?>

            <div class="form-group">
                <label for="privacy_org_name">Naam van de organisatie</label>
                <input type="text" id="privacy_org_name" name="privacy_org_name" maxlength="150"
                       value="<?= htmlspecialchars($org['name']) ?>" placeholder="Bijvoorbeeld: Stichting Voorbeeld">
            </div>
            <div class="form-group">
                <label for="privacy_org_address">Adres (optioneel)</label>
                <textarea id="privacy_org_address" name="privacy_org_address" rows="2" maxlength="255"
                          placeholder="Straat 1&#10;1234 AB Plaats"><?= htmlspecialchars($org['address']) ?></textarea>
            </div>
            <div class="form-group">
                <label for="privacy_contact_email">E-mailadres voor privacyvragen</label>
                <input type="email" id="privacy_contact_email" name="privacy_contact_email" maxlength="255"
                       value="<?= htmlspecialchars($org['email']) ?>" placeholder="privacy@jouworganisatie.nl">
            </div>
            <div class="form-group">
                <label for="privacy_contact_phone">Telefoonnummer (optioneel)</label>
                <input type="text" id="privacy_contact_phone" name="privacy_contact_phone" maxlength="50"
                       value="<?= htmlspecialchars($org['phone']) ?>" placeholder="013 123 45 67">
                <div class="help-text">De organisatienaam staat ook als afzender onder de e-mails aan bezoekers.</div>
            </div>

            <div class="btn-group">
                <button type="submit" class="btn-primary">
                    💾 Opslaan
                </button>
                <button type="button" class="btn-secondary" onclick="location.href='dashboard.php'">
                    Annuleren
                </button>
            </div>
        </form>
    </div>
</body>
</html>
