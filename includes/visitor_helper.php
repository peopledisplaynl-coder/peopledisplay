<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * BESTANDSNAAM: visitor_helper.php (nieuw in 2.21.0)
 * LOCATIE: /includes/visitor_helper.php
 * BESCHRIJVING: Gedeelde regels voor bezoekers, zodat het registratieformulier, de links in de
 *               e-mails, het aanmeldscherm, het beheer en de cronjobs hetzelfde denken over
 *               "wanneer is een bezoek aan de gang" en "mag deze bezoeker nu inchecken".
 *
 * Status van een bezoeker:
 *   AANGEMELD   - verwacht (of, bij een meerdaags bezoek, een volgende dag verwacht)
 *   BINNEN      - ingecheckt
 *   VERTROKKEN  - uitgecheckt. Bij een meerdaags bezoek geldt dat voor die dag: de volgende dag
 *                 staat de bezoeker weer bij de verwachte bezoekers, tot en met de einddatum.
 *   GEANNULEERD - niet doorgegaan
 * Bewaartermijn: 7 dagen na de (laatste) bezoekdag (cron/cron_auto_delete.php).
 */

const PD_VISITOR_RETENTION_DAYS = 7;

/** SQL: het bezoek is vandaag aan de gang (één dag, of vandaag binnen de periode van een meerdaags bezoek). */
const PD_VISITOR_TODAY_SQL = "((is_multi_day = 0 AND DATE(bezoek_datum) = CURDATE())
        OR (is_multi_day = 1 AND CURDATE() BETWEEN DATE(start_date) AND DATE(end_date)))";

/**
 * SQL: de bezoeker mag nu inchecken. Verwacht (AANGEMELD), of bij een meerdaags bezoek: eerder
 * vertrokken en dat was niet vandaag. Gebruik samen met PD_VISITOR_TODAY_SQL.
 */
const PD_VISITOR_CAN_CHECKIN_SQL = "(status = 'AANGEMELD'
        OR (is_multi_day = 1 AND status = 'VERTROKKEN' AND (checked_out_at IS NULL OR DATE(checked_out_at) < CURDATE())))";

/** Eerste en laatste bezoekdag (Y-m-d) van een bezoekersrij. */
function pd_visitor_days(array $v): array
{
    if (!empty($v['is_multi_day']) && !empty($v['start_date']) && !empty($v['end_date'])) {
        return [substr((string)$v['start_date'], 0, 10), substr((string)$v['end_date'], 0, 10)];
    }
    $d = substr((string)($v['bezoek_datum'] ?? ''), 0, 10);
    return [$d, $d];
}

/** Leesbare datum of periode: "12-12-2026" of "12-12-2026 t/m 14-12-2026". */
function pd_visitor_date_text(array $v): string
{
    [$a, $b] = pd_visitor_days($v);
    $fa = $a ? date('d-m-Y', strtotime($a)) : '';
    $fb = $b ? date('d-m-Y', strtotime($b)) : '';
    return ($a === $b || $fb === '') ? $fa : $fa . ' t/m ' . $fb;
}

/** Tijd zonder seconden ("09:30"), leeg als er geen tijd is. */
function pd_visitor_time_text($t): string
{
    $t = (string)$t;
    return preg_match('/^(\d{1,2}):(\d{2})/', $t, $m) ? sprintf('%02d:%s', $m[1], $m[2]) : '';
}

/**
 * Mag deze bezoeker nu inchecken? [bool, reden]. De reden is bedoeld voor de bezoeker zelf.
 */
function pd_visitor_checkin_state(array $v): array
{
    $today = date('Y-m-d');
    $status = (string)($v['status'] ?? '');
    [$from, $to] = pd_visitor_days($v);

    if ($status === 'GEANNULEERD') {
        return [false, 'Dit bezoek is geannuleerd.'];
    }
    if ($status === 'BINNEN') {
        return [false, 'U bent al ingecheckt.'];
    }
    if ($today < $from) {
        return [false, 'U kunt pas inchecken op de dag van uw bezoek (' . date('d-m-Y', strtotime($from)) . ').'];
    }
    if ($today > $to) {
        return [false, 'Uw bezoek was op ' . pd_visitor_date_text($v) . ' en is voorbij.'];
    }
    if ($status === 'VERTROKKEN') {
        $left = substr((string)($v['checked_out_at'] ?? ''), 0, 10);
        if (!empty($v['is_multi_day']) && $left !== $today) {
            return [true, ''];
        }
        return [false, 'U bent al vertrokken.'];
    }
    return [true, '']; // AANGEMELD
}

/** Maakt een tekst veilig voor een database-veld en een e-mail: geen stuurtekens (ook geen regeleinden), ingekort. */
function pd_visitor_clean($value, int $max): string
{
    $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$value);
    $s = trim((string)$s);
    return mb_substr($s, 0, $max);
}

/** Geldige datum (Y-m-d) of null. */
function pd_visitor_date($value): ?string
{
    $value = trim((string)$value);
    $d = DateTime::createFromFormat('!Y-m-d', $value);
    return ($d && $d->format('Y-m-d') === $value) ? $value : null;
}

/**
 * Controleert en schoont een aanmelding van het openbare formulier.
 * Geeft ['errors' => [...], 'data' => [...]]; bij fouten is 'data' niet bruikbaar.
 */
function pd_visitor_validate_registration(PDO $db, array $in): array
{
    $err = [];
    $today = date('Y-m-d');
    $max = date('Y-m-d', strtotime('+1 year'));

    $d = [
        'voornaam'       => pd_visitor_clean($in['voornaam'] ?? '', 100),
        'achternaam'     => pd_visitor_clean($in['achternaam'] ?? '', 100),
        'email'          => pd_visitor_clean($in['email'] ?? '', 255),
        'telefoon'       => pd_visitor_clean($in['telefoon'] ?? '', 50),
        'bedrijf'        => pd_visitor_clean($in['bedrijf'] ?? '', 255),
        'contactpersoon' => pd_visitor_clean($in['contactpersoon'] ?? '', 150),
        'locatie'        => pd_visitor_clean($in['locatie'] ?? '', 100),
    ];

    if ($d['voornaam'] === '' || $d['achternaam'] === '' || $d['email'] === '' || $d['contactpersoon'] === '' || $d['locatie'] === '') {
        $err[] = 'Vul alle verplichte velden in.';
    }
    if ($d['email'] !== '' && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) {
        $err[] = 'Vul een geldig e-mailadres in.';
    }
    if ($d['telefoon'] !== '' && !preg_match('/^[0-9+().\/\- ]{5,50}$/', $d['telefoon'])) {
        $err[] = 'Vul een geldig telefoonnummer in, of laat het veld leeg.';
    }

    // Locatie en contactpersoon moeten bestaan (het formulier biedt alleen die aan)
    if ($d['locatie'] !== '') {
        $st = $db->prepare("SELECT COUNT(*) FROM locations WHERE location_name = ? AND active = 1");
        $st->execute([$d['locatie']]);
        if (!(int)$st->fetchColumn()) {
            $err[] = 'Kies een locatie uit de lijst.';
        } elseif ($d['contactpersoon'] !== '') {
            $st = $db->prepare("SELECT COUNT(*) FROM employees
                                WHERE locatie = ? AND actief = 1
                                  AND CONCAT(TRIM(Voornaam), ' ', TRIM(Achternaam)) = ?");
            $st->execute([$d['locatie'], $d['contactpersoon']]);
            if (!(int)$st->fetchColumn()) {
                $err[] = 'Kies een contactpersoon uit de lijst.';
            }
        }
    }

    // Datum(s) en tijd
    $multi = !empty($in['is_multi_day']);
    $d['is_multi_day'] = $multi ? 1 : 0;
    $d['start_date'] = null;
    $d['end_date'] = null;
    if ($multi) {
        $start = pd_visitor_date($in['start_date'] ?? '');
        $end = pd_visitor_date($in['end_date'] ?? '');
        if (!$start || !$end) {
            $err[] = 'Vul een geldige start- en einddatum in.';
        } elseif ($start < $today) {
            $err[] = 'De startdatum mag niet in het verleden liggen.';
        } elseif ($end < $start) {
            $err[] = 'De einddatum moet op of na de startdatum liggen.';
        } elseif ($end > $max || (strtotime($end) - strtotime($start)) > 31 * 86400) {
            $err[] = 'Een meerdaags bezoek kan maximaal 32 dagen duren en maximaal een jaar vooruit.';
        } else {
            $d['start_date'] = $start;
            $d['end_date'] = $end;
        }
        $d['bezoek_datum'] = $start ?: $today; // de eerste bezoekdag
    } else {
        $date = pd_visitor_date($in['bezoek_datum'] ?? '');
        if (!$date) {
            $err[] = 'Vul een geldige bezoekdatum in.';
        } elseif ($date < $today) {
            $err[] = 'De bezoekdatum mag niet in het verleden liggen.';
        } elseif ($date > $max) {
            $err[] = 'De bezoekdatum mag maximaal een jaar vooruit liggen.';
        }
        $d['bezoek_datum'] = $date ?: $today;
    }
    $time = trim((string)($in['tijd'] ?? ''));
    $d['tijd'] = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) ? $time . ':00' : null;

    return ['errors' => array_values(array_unique($err)), 'data' => $d];
}

/**
 * Begrenzing voor het openbare formulier (geen extra tabel nodig, de aanmeldingen zelf zijn de teller):
 * maximaal 5 aanmeldingen per e-mailadres per 24 uur en maximaal 200 per uur voor de hele installatie.
 * Geeft een melding voor de bezoeker, of null als het mag.
 */
function pd_visitor_throttle(PDO $db, string $email): ?string
{
    $st = $db->prepare("SELECT COUNT(*) FROM visitors WHERE email = ? AND created_at > (NOW() - INTERVAL 24 HOUR)");
    $st->execute([$email]);
    if ((int)$st->fetchColumn() >= 5) {
        return 'Er zijn voor dit e-mailadres al meerdere aanmeldingen gedaan. Neem contact op met uw contactpersoon.';
    }
    $n = (int)$db->query("SELECT COUNT(*) FROM visitors WHERE created_at > (NOW() - INTERVAL 1 HOUR)")->fetchColumn();
    if ($n >= 200) {
        return 'Er zijn op dit moment te veel aanmeldingen. Probeer het over een uur opnieuw.';
    }
    return null;
}

/**
 * Gegevens van de organisatie die verantwoordelijk is voor de verwerking (privacyverklaring, e-mails).
 * Per installatie in te vullen bij Bezoeker Emails (config.privacy_*). Ontbrekende kolom of waarde = leeg.
 * @return array{name:string,address:string,email:string,phone:string}
 */
function pd_visitor_org(PDO $db): array
{
    static $cache = [];
    $key = spl_object_id($db);
    if (isset($cache[$key])) return $cache[$key];
    $org = ['name' => '', 'address' => '', 'email' => '', 'phone' => ''];
    try {
        $row = $db->query("SELECT privacy_org_name, privacy_org_address, privacy_contact_email, privacy_contact_phone FROM config WHERE id = 1")
                  ->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $org['name']    = trim((string)($row['privacy_org_name'] ?? ''));
            $org['address'] = trim((string)($row['privacy_org_address'] ?? ''));
            $org['email']   = trim((string)($row['privacy_contact_email'] ?? ''));
            $org['phone']   = trim((string)($row['privacy_contact_phone'] ?? ''));
        }
    } catch (\Throwable $e) { /* kolommen nog niet aangemaakt: de beheerder ziet een melding */ }
    return $cache[$key] = $org;
}

/** Zijn de gegevens voor de privacyverklaring ingevuld? Minimaal organisatie én een e-mailadres of telefoonnummer. */
function pd_visitor_org_complete(array $org): bool
{
    return $org['name'] !== '' && ($org['email'] !== '' || $org['phone'] !== '');
}

/** Naam waaronder e-mails aan bezoekers worden ondertekend. */
function pd_visitor_sender_name(PDO $db): string
{
    $o = pd_visitor_org($db);
    return $o['name'] !== '' ? $o['name'] : 'PeopleDisplay';
}

/**
 * Bouwt een mail aan een bezoeker: één HTML-versie (met een echte knop) en één tekstversie met dezelfde inhoud.
 *
 * $m: greeting, intro, rows [label => waarde], heading, button [label, url, hint], notice [title, text, link [label, url]],
 *     after, sender. Alles wordt hier veilig gemaakt voor HTML; geef dus gewone tekst mee.
 * @return array{0:string,1:string} [html, tekst]
 */
function pd_email_render(array $m): array
{
    $e = static function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); };
    $sender = (string)($m['sender'] ?? 'PeopleDisplay');

    // ── tekstversie ──
    $t = ($m['greeting'] ?? '') . "\n\n" . ($m['intro'] ?? '') . "\n";
    if (!empty($m['rows'])) {
        $t .= "\n";
        foreach ($m['rows'] as $label => $value) $t .= "{$label}: {$value}\n";
    }
    if (!empty($m['button'])) {
        $b = $m['button'];
        $t .= "\n" . ($m['heading'] ?? '') . "\n" . str_repeat('-', 24) . "\n"
            . ($b['hint'] ?? '') . "\n{$b['label']}: {$b['url']}\n";
    }
    if (!empty($m['notice'])) {
        $n = $m['notice'];
        $t .= "\n*** {$n['title']} ***\n{$n['text']}\n";
        if (!empty($n['link'])) $t .= "{$n['link'][0]}: {$n['link'][1]}\n";
    }
    if (!empty($m['after'])) $t .= "\n{$m['after']}\n";
    $t .= "\nMet vriendelijke groet,\n{$sender}\n";

    // ── HTML-versie (tabellen en inline stijlen: werkt in elk mailprogramma) ──
    $h = '<!DOCTYPE html><html lang="nl"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"></head>'
       . '<body style="margin:0;padding:0;background:#f2f4f8;font-family:Arial,Helvetica,sans-serif;color:#333333;">'
       . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f2f4f8;"><tr><td align="center" style="padding:24px 12px;">'
       . '<table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#ffffff;border-radius:10px;overflow:hidden;">'
       . '<tr><td style="background:#667eea;color:#ffffff;padding:18px 28px;font-size:18px;font-weight:bold;">' . $e($sender) . '</td></tr>'
       . '<tr><td style="padding:28px;font-size:15px;line-height:1.6;">'
       . '<p style="margin:0 0 14px;">' . $e($m['greeting'] ?? '') . '</p>'
       . '<p style="margin:0 0 18px;">' . $e($m['intro'] ?? '') . '</p>';

    if (!empty($m['rows'])) {
        $h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f8f9fa;border-radius:8px;margin:0 0 22px;"><tr><td style="padding:12px 16px;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;">';
        foreach ($m['rows'] as $label => $value) {
            $h .= '<tr><td style="padding:4px 0;color:#6c757d;width:38%;vertical-align:top;">' . $e($label) . '</td>'
                . '<td style="padding:4px 0;font-weight:bold;vertical-align:top;">' . $e($value) . '</td></tr>';
        }
        $h .= '</table></td></tr></table>';
    }

    if (!empty($m['button'])) {
        $b = $m['button'];
        $h .= '<p style="margin:0 0 6px;font-size:16px;font-weight:bold;">' . $e($m['heading'] ?? '') . '</p>'
            . '<p style="margin:0 0 14px;color:#555555;font-size:14px;">' . $e($b['hint'] ?? '') . '</p>'
            . '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 10px;"><tr>'
            . '<td align="center" bgcolor="#4CAF50" style="border-radius:8px;">'
            . '<a href="' . $e($b['url']) . '" target="_blank" style="display:inline-block;padding:15px 34px;font-size:16px;font-weight:bold;color:#ffffff;text-decoration:none;border-radius:8px;background:#4CAF50;">'
            . $e($b['label']) . '</a></td></tr></table>'
            . '<p style="margin:0 0 22px;font-size:12px;color:#888888;word-break:break-all;">Werkt de knop niet? Kopieer dan deze link in uw browser:<br>'
            . '<a href="' . $e($b['url']) . '" style="color:#888888;">' . $e($b['url']) . '</a></p>';
    }

    if (!empty($m['notice'])) {
        $n = $m['notice'];
        $h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 22px;"><tr>'
            . '<td style="background:#fff3cd;border-left:4px solid #ffb300;border-radius:4px;padding:14px 16px;font-size:14px;line-height:1.55;color:#5c4400;">'
            . '<strong style="font-size:15px;">' . $e($n['title']) . '</strong><br>' . nl2br($e($n['text']), false);
        if (!empty($n['link'])) {
            $h .= '<br><a href="' . $e($n['link'][1]) . '" style="color:#5c4400;font-weight:bold;">' . $e($n['link'][0]) . '</a>';
        }
        $h .= '</td></tr></table>';
    }

    if (!empty($m['after'])) {
        $h .= '<p style="margin:0 0 18px;color:#555555;font-size:14px;">' . nl2br($e($m['after']), false) . '</p>';
    }
    $h .= '<p style="margin:0;">Met vriendelijke groet,<br>' . $e($sender) . '</p>'
        . '</td></tr></table></td></tr></table></body></html>';

    return [$h, $t];
}

/** Is bezoekersregistratie beschikbaar (licentie én uitvoering)? Voor openbare pagina's, zonder doorverwijzing naar de beheerder. */
function pd_visitor_available(?PDO $db = null): bool
{
    if (function_exists('hasFeature') && !hasFeature('visitor_management')) return false;
    try {
        require_once __DIR__ . '/edition.php';
        if (pd_infoscreen_only($db)) return false;
    } catch (\Throwable $e) { /* geen uitvoering bekend: gewoon doorgaan */ }
    return true;
}

/** Basis-URL van deze installatie voor links in e-mails (zonder slash aan het eind). */
function pd_visitor_base_url(): string
{
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    if (!preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?(:\d{1,5})?$/', $host)) {
        $host = strtolower((string)($_SERVER['SERVER_NAME'] ?? 'localhost'));
        if (!preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host)) $host = 'localhost';
    }
    $bare = preg_replace('/:\d+$/', '', $host);
    $local = $bare === 'localhost' || preg_match('/^\d{1,3}(\.\d{1,3}){3}$/', $bare) || preg_match('/\.(test|localhost)$/', $bare);
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    $scheme = ($secure || !$local) ? 'https' : 'http';
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    $dir = preg_replace('#/(admin|api|cron)$#', '', $dir);
    return $scheme . '://' . $host . $dir;
}

/** Eenmalige code voor formulieren in het beheer (CSRF), in de sessie. */
function pd_visitor_csrf_token(): string
{
    if (empty($_SESSION['pd_vis_csrf'])) {
        $_SESSION['pd_vis_csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['pd_vis_csrf'];
}

function pd_visitor_csrf_ok($token): bool
{
    return is_string($token) && !empty($_SESSION['pd_vis_csrf']) && hash_equals($_SESSION['pd_vis_csrf'], $token);
}
