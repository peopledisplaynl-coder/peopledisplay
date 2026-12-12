<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * ═══════════════════════════════════════════════════════════
 * EMAIL HELPER - VISITOR EMAIL FUNCTIES
 * ═══════════════════════════════════════════════════════════
 * LOCATIE: /includes/email_helper.php
 * 
 * VERSIE: 2.0 - Gebruikt centralized email_functions.php
 * 
 * Bevat helper functies voor visitor emails:
 * - sendRegistrationEmail()
 * - sendCheckoutEmail()
 * - sendEmployeeNotification()
 * ═══════════════════════════════════════════════════════════
 */

// Load dependencies
require_once __DIR__ . '/email_functions.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/visitor_helper.php';

/**
 * Generate secure token
 */
function generateSecureToken($length = 32) {
    return bin2hex(random_bytes($length));
}

/** Haalt een bezoeker op, of null. */
function pd_email_visitor($db, $visitorId) {
    $stmt = $db->prepare("SELECT * FROM visitors WHERE id = ?");
    $stmt->execute([$visitorId]);
    $visitor = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$visitor) {
        logEmailError("Visitor not found: ID {$visitorId}");
        return null;
    }
    return $visitor;
}

/** Zet een vlag (bijv. registration_email_sent) als de mail is verstuurd. */
function pd_email_mark($db, $visitorId, $column, $sent) {
    if (!$sent || !in_array($column, ['registration_email_sent', 'checkin_email_sent', 'checkout_email_sent'], true)) return;
    try {
        $db->prepare("UPDATE visitors SET {$column} = 1 WHERE id = ?")->execute([$visitorId]);
    } catch (Exception $e) { /* vlag is alleen informatief */ }
}

/** Verstuurt een bezoekersmail als HTML met tekstversie. */
function pd_email_send_visitor($to, $subject, array $m): bool
{
    [$html, $text] = pd_email_render($m);
    return sendEmail($to, $subject, $html, ['html' => true, 'text' => $text]);
}

/**
 * ═══════════════════════════════════════════════════════════
 * SEND REGISTRATION EMAIL TO VISITOR
 * ═══════════════════════════════════════════════════════════
 *
 * Sent when visitor registers via visitor_register.php
 * Contains a check-in button. Returns true when the mail was sent.
 */
function sendRegistrationEmail($db, $visitorId) {
    $visitor = pd_email_visitor($db, $visitorId);
    if (!$visitor) return false;

    $checkinUrl = pd_visitor_base_url() . '/visitor_checkin.php?token=' . $visitor['checkin_token'];
    $dateText = pd_visitor_date_text($visitor);
    $timeText = pd_visitor_time_text($visitor['tijd']);
    $multi = !empty($visitor['is_multi_day']);
    [, $lastDay] = pd_visitor_days($visitor);
    $lastText = $lastDay ? date('d-m-Y', strtotime($lastDay)) : $dateText;

    $rows = ['Naam' => trim("{$visitor['voornaam']} {$visitor['achternaam']}")];
    if (trim((string)$visitor['bedrijf']) !== '') $rows['Bedrijf'] = $visitor['bedrijf'];
    $rows['Locatie'] = $visitor['locatie'];
    $rows[$multi ? 'Periode' : 'Datum'] = $dateText;
    if ($timeText !== '') $rows['Verwachte tijd'] = $timeText;
    $rows['Contactpersoon'] = $visitor['contactpersoon'];

    $m = [
        'sender'   => pd_visitor_sender_name($db),
        'greeting' => "Beste {$visitor['voornaam']},",
        'intro'    => "U bent geregistreerd als bezoeker bij {$visitor['locatie']}.",
        'rows'     => $rows,
        'heading'  => 'Bij aankomst',
        'button'   => [
            'label' => 'Inchecken',
            'url'   => $checkinUrl,
            'hint'  => 'Klik op de knop als u aankomt. U wordt gevraagd akkoord te gaan met de privacyverklaring.',
        ],
    ];
    if ($multi) {
        $m['notice'] = [
            'title' => 'Uw bezoek duurt meerdere dagen',
            'text'  => "U bent verwacht van {$dateText}. U moet elke dag opnieuw inchecken en uitchecken.\n"
                     . "Gebruik elke dag opnieuw de knop 'Inchecken' in deze e-mail: dezelfde knop blijft werken tot en met {$lastText}. "
                     . "Bewaar deze e-mail dus tot het einde van uw bezoek.\n"
                     . "Na elke check-in krijgt u een nieuwe e-mail met de knop om weer uit te checken.",
        ];
    } else {
        $m['after'] = 'Inchecken kan alleen op de dag van uw bezoek.';
    }

    $sent = pd_email_send_visitor($visitor['email'], 'Bevestiging bezoekersregistratie - ' . $visitor['locatie'], $m);
    pd_email_mark($db, $visitorId, 'registration_email_sent', $sent);
    return $sent;
}

/**
 * ═══════════════════════════════════════════════════════════
 * SEND CHECKOUT EMAIL WITH BUTTON
 * ═══════════════════════════════════════════════════════════
 *
 * Sent when visitor checks in. Contains the check-out button (the page asks for a confirmation).
 */
function sendCheckoutEmail($db, $visitorId) {
    $visitor = pd_email_visitor($db, $visitorId);
    if (!$visitor) return false;

    $base = pd_visitor_base_url();
    $checkoutUrl = $base . '/visitor_checkout.php?token=' . $visitor['checkout_token'];
    $multi = !empty($visitor['is_multi_day']);
    [, $lastDay] = pd_visitor_days($visitor);

    $m = [
        'sender'   => pd_visitor_sender_name($db),
        'greeting' => "Beste {$visitor['voornaam']},",
        'intro'    => "Bedankt voor het inchecken bij {$visitor['locatie']}.",
        'heading'  => 'Wanneer u vertrekt',
        'button'   => [
            'label' => 'Uitchecken',
            'url'   => $checkoutUrl,
            'hint'  => 'Klik op de knop en bevestig dat u vertrekt. Zo houden wij een actueel overzicht van wie er in het gebouw is.',
        ],
    ];
    if ($multi && $lastDay && $lastDay > date('Y-m-d')) {
        $m['notice'] = [
            'title' => 'Komt u morgen weer?',
            'text'  => 'Uw bezoek duurt tot en met ' . date('d-m-Y', strtotime($lastDay)) . '. Check de volgende dag opnieuw in met de knop '
                     . "'Inchecken' in uw bevestigingsmail, of met de link hieronder. U krijgt dan weer een nieuwe e-mail om uit te checken.",
            'link'  => ['Inchecken voor de volgende dag', $base . '/visitor_checkin.php?token=' . $visitor['checkin_token']],
        ];
    }

    $sent = pd_email_send_visitor($visitor['email'], 'Uitchecken - ' . $visitor['locatie'], $m);
    pd_email_mark($db, $visitorId, 'checkout_email_sent', $sent);
    return $sent;
}

/**
 * ═══════════════════════════════════════════════════════════
 * NOTIFY EMPLOYEE ABOUT VISITOR
 * ═══════════════════════════════════════════════════════════
 *
 * Goes to the contact person. Without an e-mail address for that person, the fallback address
 * from Bezoeker Emails (config.visitor_notification_fallback_email) receives it.
 *
 * @param object $db         Database connection
 * @param int    $visitorId  Visitor ID
 * @param string $type       'registration' or 'checkin'
 * @return bool              True when a mail was sent
 */
function sendEmployeeNotification($db, $visitorId, $type) {
    if (!in_array($type, ['registration', 'checkin'], true)) {
        logEmailError("Unknown notification type: {$type}");
        return false;
    }
    $visitor = pd_email_visitor($db, $visitorId);
    if (!$visitor) return false;

    // The contact person is chosen from a list with "Voornaam Achternaam"; naam is the older field
    $stmt = $db->prepare("
        SELECT CONCAT(TRIM(Voornaam), ' ', TRIM(Achternaam)) AS naam, email FROM employees
        WHERE locatie = ?
          AND (naam = ? OR CONCAT(TRIM(Voornaam), ' ', TRIM(Achternaam)) = ?)
          AND email IS NOT NULL AND email != ''
          AND actief = 1
        LIMIT 1
    ");
    $stmt->execute([$visitor['locatie'], $visitor['contactpersoon'], $visitor['contactpersoon']]);
    $employee = $stmt->fetch(PDO::FETCH_ASSOC);

    $recipient = $employee['email'] ?? '';
    $recipientName = $employee['naam'] ?? $visitor['contactpersoon'];
    $viaFallback = false;

    if ($recipient === '') {
        try {
            $fb = $db->query("SELECT visitor_notification_fallback_email FROM config WHERE id = 1")->fetchColumn();
        } catch (Exception $e) {
            $fb = '';
        }
        if (is_string($fb) && filter_var($fb, FILTER_VALIDATE_EMAIL)) {
            $recipient = $fb;
            $viaFallback = true;
        }
    }
    if ($recipient === '') {
        logEmail("No email found for employee: {$visitor['contactpersoon']} at {$visitor['locatie']} (and no fallback address)");
        return false;
    }

    $dateText = pd_visitor_date_text($visitor);
    $timeText = pd_visitor_time_text($visitor['tijd']);
    $greeting = $viaFallback ? 'Beste collega' : "Beste {$recipientName}";
    $forWhom = $viaFallback ? "Er is een bezoeker voor {$visitor['contactpersoon']} (geen e-mailadres bekend)" : 'Er is een bezoeker voor u';
    $name = "{$visitor['voornaam']} {$visitor['achternaam']}";
    $sig = pd_visitor_sender_name($db);
    $multiNote = !empty($visitor['is_multi_day'])
        ? "Dit is een bezoek over meerdere dagen: de bezoeker checkt elke dag opnieuw in en u krijgt elke dag een melding.\n\n"
        : '';

    if ($type === 'registration') {
        $subject = "Bezoeker aangemeld - {$name} op {$dateText}";
        $message = "{$greeting},

{$forWhom} aangemeld:

Bezoeker Gegevens:
━━━━━━━━━━━━━━━━
Naam: {$name}
Bedrijf: {$visitor['bedrijf']}
Email: {$visitor['email']}
Telefoon: {$visitor['telefoon']}

Bezoek Details:
━━━━━━━━━━━━━━━━
Datum: {$dateText}
" . ($timeText !== '' ? "Verwachte tijd: {$timeText}\n" : '') . "Locatie: {$visitor['locatie']}

De bezoeker zal zich bij aankomst inchecken via de knop in de e-mail.
U ontvangt dan een notificatie.

{$multiNote}Met vriendelijke groet,
{$sig}
";
    } else {
        $subject = "Bezoeker gearriveerd - {$name}";
        $message = "{$greeting},

" . ($viaFallback ? "De bezoeker van {$visitor['contactpersoon']} is gearriveerd" : 'Uw bezoeker is gearriveerd') . " en heeft ingecheckt:

Bezoeker:
━━━━━━━━━━━━━━━━
Naam: {$name}
Bedrijf: {$visitor['bedrijf']}
Email: {$visitor['email']}

Check-in:
━━━━━━━━━━━━━━━━
Tijd: " . date('H:i') . "
Locatie: {$visitor['locatie']}

Met vriendelijke groet,
{$sig}
";
    }

    return sendEmail($recipient, $subject, $message);
}

/**
 * ═══════════════════════════════════════════════════════════
 * HELPER: Get visitor full name
 * ═══════════════════════════════════════════════════════════
 */
function getVisitorFullName($visitor) {
    return trim($visitor['voornaam'] . ' ' . $visitor['achternaam']);
}

/**
 * ═══════════════════════════════════════════════════════════
 * HELPER: Format visitor date range
 * ═══════════════════════════════════════════════════════════
 */
function getVisitorDateRange($visitor) {
    return pd_visitor_date_text($visitor);
}
