<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * Wachtwoord vergeten (2.24.0).
 *
 * - Een gebruiker vraagt een link aan met de gebruikersnaam of het e-mailadres. Het antwoord is altijd
 *   hetzelfde, ook als het account niet bestaat of geen e-mailadres heeft.
 * - De link bevat een willekeurig token van 256 bit. In de database staat alleen de SHA-256 van het
 *   token, de link werkt één keer en is PD_RESET_TTL_MINUTES minuten geldig. Een nieuwe aanvraag maakt
 *   de vorige link ongeldig.
 * - Aanvragen per account en per IP-adres zijn beperkt.
 * - De link verwijst alleen naar een domeinnaam die een Admin of SuperAdmin al eens heeft gebruikt
 *   (tabel pd_trusted_hosts). Zo kan niemand met een vervalste Host-header een link naar een andere
 *   website laten mailen.
 * - Een nieuw wachtwoord logt het account overal uit. Twee-staps-verificatie blijft gewoon gelden.
 */

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/audit_helper.php';

const PD_RESET_TTL_MINUTES = 60;
const PD_RESET_MAX_PER_USER_HOUR = 3;
const PD_RESET_MAX_PER_IP_HOUR = 10;
const PD_RESET_KEEP_DAYS = 7;

/** Maakt de tabellen aan (bij het eerste gebruik). */
function pd_reset_ensure_schema(PDO $db): bool
{
    static $done = null;
    if ($done !== null) {
        return $done;
    }
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS `password_resets` (
            `id`           int(11)     NOT NULL AUTO_INCREMENT,
            `user_id`      int(11)     NOT NULL,
            `token_hash`   char(64)    NOT NULL,
            `created_at`   datetime    NOT NULL DEFAULT current_timestamp(),
            `expires_at`   datetime    NOT NULL,
            `used_at`      datetime    DEFAULT NULL,
            `requested_ip` varchar(45) DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_token_hash` (`token_hash`),
            KEY `idx_user_time` (`user_id`, `created_at`),
            KEY `idx_ip_time` (`requested_ip`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->exec("CREATE TABLE IF NOT EXISTS `pd_trusted_hosts` (
            `host`       varchar(255) NOT NULL,
            `first_seen` datetime     NOT NULL DEFAULT current_timestamp(),
            `last_seen`  datetime     NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`host`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $done = true;
    } catch (Throwable $e) {
        error_log('pd_reset_ensure_schema: ' . $e->getMessage());
        $done = false;
    }
    return $done;
}

/** De domeinnaam van dit verzoek, in kleine letters, of '' als die er vreemd uitziet. */
function pd_reset_current_host(): string
{
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    return preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?(:\d{1,5})?$/', $host) ? $host : '';
}

/**
 * Onthoud de domeinnaam waarmee een Admin of SuperAdmin is ingelogd. Alleen dit soort domeinnamen
 * komen in links in e-mails te staan. Wordt aangeroepen vanuit requireAdmin().
 */
function pd_trusted_host_learn(PDO $db): void
{
    $host = pd_reset_current_host();
    if ($host === '' || !in_array($_SESSION['role'] ?? '', ['admin', 'superadmin'], true)) {
        return;
    }
    if (($_SESSION['pd_host_learned'] ?? '') === $host) {
        return;
    }
    if (!pd_reset_ensure_schema($db)) {
        return;
    }
    try {
        $db->prepare("INSERT INTO pd_trusted_hosts (host) VALUES (?) ON DUPLICATE KEY UPDATE last_seen = NOW()")
           ->execute([$host]);
        $_SESSION['pd_host_learned'] = $host;
    } catch (Throwable $e) {
        error_log('pd_trusted_host_learn: ' . $e->getMessage());
    }
}

/** Is de domeinnaam van dit verzoek er een die we voor links in e-mails vertrouwen? */
function pd_reset_host_trusted(PDO $db): bool
{
    $host = pd_reset_current_host();
    if ($host === '') {
        return false;
    }
    // Een lokale ontwikkelomgeving heeft nog geen beheerder gezien. Alleen deze twee namen: een link naar
    // localhost wijst op de computer van de ontvanger zelf, dus daarmee is niets te stelen
    // (pd_is_development() is hier te ruim: dat herkent ook elke naam die op .dev of .local eindigt).
    if (preg_match('/^(localhost|127\.0\.0\.1)(:\d{1,5})?$/', $host)) {
        return true;
    }
    if (!pd_reset_ensure_schema($db)) {
        return false;
    }
    try {
        $st = $db->prepare("SELECT 1 FROM pd_trusted_hosts WHERE host = ?");
        $st->execute([$host]);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Laad de mailfuncties. email_functions.php zet zijn instellingen in de variabelen van de plek waar het
 * wordt geladen, en sendEmail() zoekt ze globaal: vanuit een functie moeten we ze dus zelf globaal maken.
 */
function pd_reset_load_mail(): bool
{
    // email_functions.php zet zijn instellingen met gewone toewijzingen en controleert ze meteen bij het laden.
    // Binden we de namen eerst aan de globale variabelen, dan landen ze ook echt als globaal (en geeft de
    // controle bij het laden geen meldingen), ook al wordt het bestand vanuit deze functie ingelezen.
    global $EMAIL_CONFIG, $EMAIL_LOG, $EMAIL_ERRORS;
    if (!function_exists('sendEmail')) {
        require_once __DIR__ . '/email_functions.php';
    }
    require_once __DIR__ . '/email_helper.php';
    return function_exists('sendEmail') && is_array($GLOBALS['EMAIL_CONFIG'] ?? null);
}

/** De link in de mail. De domeinnaam is hier al als vertrouwd gecontroleerd (pd_reset_available). */
function pd_reset_link(string $token): string
{
    if (isset($GLOBALS['pd_reset_mailer'])) {
        return 'https://' . pd_reset_current_host() . '/password_reset.php?token=' . $token;
    }
    pd_reset_load_mail();
    return pd_visitor_base_url() . '/password_reset.php?token=' . $token;
}

/**
 * Verstuur een mail aan een gebruiker. Een test kan $GLOBALS['pd_reset_mailer'] (callable) zetten om de mail
 * af te vangen in plaats van te versturen.
 */
function pd_reset_send(PDO $db, string $to, string $subject, array $m): bool
{
    if (isset($GLOBALS['pd_reset_mailer']) && is_callable($GLOBALS['pd_reset_mailer'])) {
        return (bool)call_user_func($GLOBALS['pd_reset_mailer'], $to, $subject, $m);
    }
    pd_reset_load_mail();
    $m['sender'] = pd_visitor_sender_name($db);
    return pd_email_send_visitor($to, $subject, $m);
}

/** Kan deze installatie een wachtwoord-vergeten-mail versturen? (mail ingesteld en vertrouwde domeinnaam) */
function pd_reset_available(PDO $db): bool
{
    if (isset($GLOBALS['pd_reset_mailer'])) {
        return pd_reset_host_trusted($db);
    }
    try {
        if (!pd_reset_load_mail()) {
            return false;
        }
        $cfg = $GLOBALS['EMAIL_CONFIG'];
        if (!empty($cfg['test_mode']) || validateEmailConfig()) {
            return false;
        }
    } catch (Throwable $e) {
        return false;
    }
    return pd_reset_host_trusted($db);
}

/** Zoek de accounts bij wat iemand intikt: eerst de gebruikersnaam, anders het e-mailadres. */
function pd_reset_find_accounts(PDO $db, string $identifier): array
{
    $st = $db->prepare("SELECT id, username, display_name, email FROM users
        WHERE active = 1 AND deleted_at IS NULL AND email IS NOT NULL AND email <> ''
          AND (username = ? OR email = ?) ORDER BY id LIMIT 5");
    $st->execute([$identifier, $identifier]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        if (strcasecmp((string)$r['username'], $identifier) === 0) {
            return [$r];
        }
    }
    return $rows;
}

/**
 * Handel een aanvraag af. Doet niets zichtbaars: de aanroeper laat altijd dezelfde melding zien.
 */
function pd_reset_request(PDO $db, string $identifier): void
{
    $identifier = trim(mb_substr($identifier, 0, 255));
    if ($identifier === '' || !pd_reset_ensure_schema($db) || !pd_reset_available($db)) {
        return;
    }
    try {
        $ip = pd_client_ip();
        $st = $db->prepare("SELECT COUNT(*) FROM password_resets WHERE requested_ip = ? AND created_at > (NOW() - INTERVAL 1 HOUR)");
        $st->execute([$ip]);
        if ((int)$st->fetchColumn() >= PD_RESET_MAX_PER_IP_HOUR) {
            return;
        }

        foreach (pd_reset_find_accounts($db, $identifier) as $user) {
            if (!filter_var($user['email'], FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $st = $db->prepare("SELECT COUNT(*) FROM password_resets WHERE user_id = ? AND created_at > (NOW() - INTERVAL 1 HOUR)");
            $st->execute([(int)$user['id']]);
            if ((int)$st->fetchColumn() >= PD_RESET_MAX_PER_USER_HOUR) {
                continue;
            }

            // Eerdere links van dit account vervallen
            $db->prepare("UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL")
               ->execute([(int)$user['id']]);

            $token = bin2hex(random_bytes(32));
            $db->prepare("INSERT INTO password_resets (user_id, token_hash, expires_at, requested_ip)
                          VALUES (?, ?, DATE_ADD(NOW(), INTERVAL " . (int)PD_RESET_TTL_MINUTES . " MINUTE), ?)")
               ->execute([(int)$user['id'], hash('sha256', $token), $ip]);

            $url = pd_reset_link($token);
            $sender = isset($GLOBALS['pd_reset_mailer']) ? 'PeopleDisplay' : pd_visitor_sender_name($db);
            $name = trim((string)($user['display_name'] ?? '')) !== '' ? $user['display_name'] : $user['username'];
            $sent = pd_reset_send($db, $user['email'], 'Nieuw wachtwoord kiezen - ' . $sender, [
                'greeting' => "Beste {$name},",
                'intro'    => "Er is een nieuw wachtwoord aangevraagd voor je account '{$user['username']}' bij {$sender}.",
                'heading'  => 'Nieuw wachtwoord kiezen',
                'button'   => [
                    'label' => 'Nieuw wachtwoord kiezen',
                    'url'   => $url,
                    'hint'  => 'De link werkt één keer en is ' . PD_RESET_TTL_MINUTES . ' minuten geldig.',
                ],
                'notice'   => [
                    'title' => 'Heb je dit niet zelf aangevraagd?',
                    'text'  => "Dan hoef je niets te doen: je wachtwoord blijft zoals het is. Klik dan niet op de knop.\n"
                             . 'Krijg je dit vaker, laat het dan de beheerder weten.',
                ],
                'after'    => 'Werkt de knop niet? Kopieer dan deze link in de adresbalk van je browser: ' . $url,
            ]);
            if ($sent) {
                pd_audit($db, 'USER_' . (int)$user['id'], 'UPDATE', 'wachtwoord vergeten', null, 'link per e-mail aangevraagd', null);
            } else {
                error_log('pd_reset_request: mail naar gebruiker ' . (int)$user['id'] . ' kon niet worden verstuurd');
                $db->prepare("UPDATE password_resets SET used_at = NOW() WHERE token_hash = ?")->execute([hash('sha256', $token)]);
            }
        }
    } catch (Throwable $e) {
        error_log('pd_reset_request: ' . $e->getMessage());
    }
}

/** Geldige, nog niet gebruikte reset bij dit token, met de gegevens van het account; anders null. */
function pd_reset_find(PDO $db, string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token) || !pd_reset_ensure_schema($db)) {
        return null;
    }
    $st = $db->prepare("SELECT r.id AS reset_id, u.id AS user_id, u.username, u.display_name, u.email
        FROM password_resets r JOIN users u ON u.id = r.user_id
        WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at > NOW()
          AND u.active = 1 AND u.deleted_at IS NULL");
    $st->execute([hash('sha256', $token)]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Stel het nieuwe wachtwoord in. De aanroeper heeft het wachtwoord al tegen het beleid gecontroleerd.
 *
 * @throws RuntimeException als de link intussen is gebruikt of verlopen
 */
function pd_reset_apply(PDO $db, array $reset, string $newPassword): void
{
    $userId = (int)$reset['user_id'];
    $db->beginTransaction();
    try {
        // Eerst de link in beslag nemen: slaagt dit niet, dan was hij al gebruikt of verlopen
        $st = $db->prepare("UPDATE password_resets SET used_at = NOW() WHERE id = ? AND used_at IS NULL AND expires_at > NOW()");
        $st->execute([(int)$reset['reset_id']]);
        if ($st->rowCount() !== 1) {
            throw new RuntimeException('link ongeldig');
        }
        $db->prepare("UPDATE users SET password_hash = ? WHERE id = ?")
           ->execute([password_hash($newPassword, PASSWORD_DEFAULT), $userId]);
        $db->prepare("UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL")->execute([$userId]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    // Vlag 'moet wijzigen' uit, "ingelogd blijven" en vertrouwde 2FA-apparaten weg
    pd_password_changed($db, $userId, true);

    // Overal uitloggen: de controle bij elke pagina ziet dat de sessie niet meer actief is
    try {
        $db->prepare("UPDATE user_sessions SET is_active = 0 WHERE user_id = ?")->execute([$userId]);
    } catch (Throwable $e) {
        error_log('pd_reset_apply sessions: ' . $e->getMessage());
    }
    // Wie zich buitensloot met foute pogingen kan nu weer inloggen: deze stap kon alleen met de mailbox
    try {
        $db->prepare("DELETE FROM login_attempts WHERE username = ? AND success = 0")->execute([(string)$reset['username']]);
    } catch (Throwable $e) {
        // tabel kan ontbreken
    }
    pd_audit($db, 'USER_' . $userId, 'UPDATE', 'wachtwoord vergeten', null, 'nieuw wachtwoord ingesteld met de link uit de e-mail; overal uitgelogd', $userId);

    // Bericht aan de gebruiker, zodat een onverwachte wijziging opvalt
    try {
        $sender = isset($GLOBALS['pd_reset_mailer']) ? 'PeopleDisplay' : (pd_reset_load_mail() ? pd_visitor_sender_name($db) : 'PeopleDisplay');
        $name = trim((string)($reset['display_name'] ?? '')) !== '' ? $reset['display_name'] : $reset['username'];
        pd_reset_send($db, $reset['email'], 'Je wachtwoord is gewijzigd - ' . $sender, [
            'greeting' => "Beste {$name},",
            'intro'    => "Het wachtwoord van je account '{$reset['username']}' bij {$sender} is zojuist opnieuw ingesteld. Je bent op alle apparaten uitgelogd.",
            'notice'   => [
                'title' => 'Was jij dit niet?',
                'text'  => 'Neem dan direct contact op met de beheerder.',
            ],
        ]);
    } catch (Throwable $e) {
        error_log('pd_reset_apply mail: ' . $e->getMessage());
    }
}

/** Oude aanvragen opruimen (af en toe, bij gebruik van de pagina's). */
function pd_reset_purge(PDO $db): void
{
    try {
        if (random_int(1, 20) === 1 && pd_reset_ensure_schema($db)) {
            $db->prepare("DELETE FROM password_resets WHERE created_at < (NOW() - INTERVAL " . (int)PD_RESET_KEEP_DAYS . " DAY)")->execute();
        }
    } catch (Throwable $e) {
        // niet belangrijk
    }
}

/**
 * Mag dit formulier vanaf deze website komen? (Origin of Referer, als de browser die meestuurt)
 * The reset pages send "Referrer-Policy: no-referrer"; Chrome and Edge then send "Origin: null"
 * on a same-site POST. "null" carries no host, so it counts as "not sent" (the CSRF token still
 * has to match); otherwise every reset request would be refused.
 */
function pd_reset_same_origin(): bool
{
    $ownHost = preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $key) {
        $value = $_SERVER[$key] ?? '';
        if ($value === '' || strcasecmp($value, 'null') === 0) {
            continue;
        }
        $host = parse_url($value, PHP_URL_HOST);
        return $host && strcasecmp($host, $ownHost) === 0;
    }
    return true;
}

function pd_reset_csrf_token(): string
{
    if (empty($_SESSION['pd_reset_csrf'])) {
        $_SESSION['pd_reset_csrf'] = bin2hex(random_bytes(24));
    }
    return $_SESSION['pd_reset_csrf'];
}

function pd_reset_csrf_ok(): bool
{
    $sent = (string)($_POST['csrf'] ?? '');
    return $sent !== '' && !empty($_SESSION['pd_reset_csrf']) && hash_equals($_SESSION['pd_reset_csrf'], $sent);
}

/** Opmaak van de twee pagina's: dezelfde als het inlogscherm. */
function pd_reset_page_start(string $title, string $subtitle = ''): void
{
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: DENY');
    ?><!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title><?= htmlspecialchars($title) ?> - PeopleDisplay</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); min-height: 100vh; display: flex; justify-content: center; align-items: center; padding: 20px; }
        .box { background: white; border-radius: 16px; box-shadow: 0 10px 40px rgba(0,0,0,0.2); padding: 40px; width: 100%; max-width: 420px; }
        .head { text-align: center; margin-bottom: 26px; }
        .head h1 { font-size: 26px; color: #2d3748; margin-bottom: 8px; }
        .head p { color: #718096; font-size: 14px; line-height: 1.5; }
        .form-group { margin-bottom: 18px; }
        .form-group label { display: block; font-weight: 600; color: #2d3748; margin-bottom: 8px; font-size: 14px; }
        .form-group input { width: 100%; padding: 12px 16px; border: 2px solid #e2e8f0; border-radius: 8px; font-size: 15px; }
        .form-group input:focus { outline: none; border-color: #667eea; }
        .hint { font-size: 12px; color: #718096; margin-top: 6px; }
        .msg-error { background: #fed7d7; color: #c53030; padding: 12px 16px; border-radius: 8px; margin-bottom: 20px; font-size: 14px; border-left: 4px solid #c53030; }
        .msg-ok { background: #c6f6d5; color: #22543d; padding: 12px 16px; border-radius: 8px; margin-bottom: 20px; font-size: 14px; border-left: 4px solid #48bb78; line-height: 1.5; }
        .btn { width: 100%; padding: 14px; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; border: none; border-radius: 8px; font-size: 16px; font-weight: 600; cursor: pointer; }
        .btn:hover { box-shadow: 0 6px 20px rgba(102,126,234,0.4); }
        .back { text-align: center; margin-top: 22px; font-size: 14px; }
        .back a { color: #667eea; text-decoration: none; }
        .back a:hover { text-decoration: underline; }
        @media (max-width: 480px) { .box { padding: 30px 20px; } }
    </style>
</head>
<body>
    <div class="box">
        <div class="head">
            <h1>🔐 <?= htmlspecialchars($title) ?></h1>
            <?php if ($subtitle !== ''): ?><p><?= htmlspecialchars($subtitle) ?></p><?php endif; ?>
        </div>
<?php
}

function pd_reset_page_end(): void
{
    ?>
        <div class="back"><a href="login.php">&larr; Terug naar inloggen</a></div>
    </div>
</body>
</html>
<?php
}
