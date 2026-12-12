<?php
// tests/visitor_test.php
// Tests for the visitor rules in includes/visitor_helper.php: dates and times, who may check in
// when, the checks on the public registration form, the mail base URL and the CSRF code.
// No database, no network. Run: php tests/visitor_test.php

declare(strict_types=1);

require __DIR__ . '/../includes/visitor_helper.php';

$failures = 0;
$count = 0;
function check(bool $ok, string $what): void
{
    global $failures, $count;
    $count++;
    if (!$ok) {
        $failures++;
        fwrite(STDERR, "FAIL: $what\n");
    }
}
function eq($actual, $expected, string $what): void
{
    check($actual === $expected, $what . ' - got ' . var_export($actual, true) . ', expected ' . var_export($expected, true));
}

/** A database that says "yes, that location and that employee exist" to every question. */
class PdVisitorFakeStmt
{
    public function execute($p = null): bool { return true; }
    public function fetchColumn() { return 1; }
}
class PdVisitorFakeDb extends PDO
{
    public function __construct() {}
    #[\ReturnTypeWillChange]
    public function prepare($query, $options = []) { return new PdVisitorFakeStmt(); }
}
$db = new PdVisitorFakeDb();

$today = date('Y-m-d');
$day = fn(int $n): string => date('Y-m-d', strtotime("$n days"));

// ── Tekst ───────────────────────────────────────────────────────────────
eq(pd_visitor_clean("Jan\r\nBcc: x@evil.nl", 100), 'Jan Bcc: x@evil.nl', 'line breaks become a space');
eq(mb_strlen(pd_visitor_clean(str_repeat('é', 300), 100)), 100, 'cut at the maximum, counted in characters');
eq(pd_visitor_time_text('09:30:00'), '09:30', 'time without seconds');
eq(pd_visitor_time_text(null), '', 'no time');
eq(pd_visitor_date($today), $today, 'valid date');
eq(pd_visitor_date('2026-02-30'), null, 'impossible date refused');
eq(pd_visitor_date('garbage'), null, 'garbage date refused');
eq(pd_visitor_date_text(['is_multi_day' => 0, 'bezoek_datum' => '2026-12-12']), '12-12-2026', 'single day text');
eq(pd_visitor_date_text(['is_multi_day' => 1, 'start_date' => '2026-12-12', 'end_date' => '2026-12-14', 'bezoek_datum' => '2026-12-01']),
    '12-12-2026 t/m 14-12-2026', 'period text');

// ── Mag deze bezoeker nu inchecken? ─────────────────────────────────────
$single = fn(string $date, string $status, ?string $out = null) =>
    ['is_multi_day' => 0, 'bezoek_datum' => $date, 'status' => $status, 'checked_out_at' => $out];
$multi = fn(string $from, string $to, string $status, ?string $out = null) =>
    ['is_multi_day' => 1, 'bezoek_datum' => $from, 'start_date' => $from, 'end_date' => $to, 'status' => $status, 'checked_out_at' => $out];

eq(pd_visitor_checkin_state($single($today, 'AANGEMELD'))[0], true, 'registered for today may check in');
eq(pd_visitor_checkin_state($single($day(1), 'AANGEMELD'))[0], false, 'not before the day of the visit');
eq(pd_visitor_checkin_state($single($day(-1), 'AANGEMELD'))[0], false, 'not after the day of the visit');
eq(pd_visitor_checkin_state($single($today, 'BINNEN'))[0], false, 'already inside');
eq(pd_visitor_checkin_state($single($today, 'VERTROKKEN', $today . ' 10:00:00'))[0], false, 'single day visitor who left may not come back in');
eq(pd_visitor_checkin_state($single($today, 'GEANNULEERD'))[0], false, 'cancelled visit');
eq(pd_visitor_checkin_state($multi($day(-1), $day(1), 'AANGEMELD'))[0], true, 'multi-day, first check-in');
eq(pd_visitor_checkin_state($multi($day(-1), $day(1), 'VERTROKKEN', $day(-1) . ' 16:00:00'))[0], true, 'multi-day: left yesterday, may check in again today');
eq(pd_visitor_checkin_state($multi($day(-1), $day(1), 'VERTROKKEN', $today . ' 08:00:00'))[0], false, 'multi-day: left today, not again today');
eq(pd_visitor_checkin_state($multi($day(-3), $day(-1), 'VERTROKKEN', $day(-2) . ' 16:00:00'))[0], false, 'multi-day: visit is over');

// ── Aanmeldformulier ────────────────────────────────────────────────────
$good = ['voornaam' => 'Anna', 'achternaam' => 'de Vries', 'email' => 'anna@example.org', 'telefoon' => '+31 6 12345678',
    'bedrijf' => 'Voorbeeld BV', 'contactpersoon' => 'Bram Jansen', 'locatie' => 'Hoofdgebouw', 'bezoek_datum' => $day(1), 'tijd' => '09:30'];
$r = pd_visitor_validate_registration($db, $good);
eq($r['errors'], [], 'a good registration passes');
eq($r['data']['tijd'], '09:30:00', 'time kept');
eq($r['data']['bezoek_datum'], $day(1), 'date kept');

$bad = fn(array $change) => pd_visitor_validate_registration($db, array_merge($good, $change))['errors'];
check(count($bad(['voornaam' => ''])) === 1, 'first name is required');
check(count($bad(['email' => 'geen-adres'])) === 1, 'invalid e-mail address refused');
check(count($bad(['telefoon' => 'bel mij maar'])) === 1, 'invalid telephone number refused');
check(count($bad(['bezoek_datum' => '2001-01-01'])) === 1, 'date in the past refused');
check(count($bad(['bezoek_datum' => 'garbage'])) === 1, 'garbage date refused');
check(count($bad(['bezoek_datum' => $day(400)])) === 1, 'more than a year ahead refused');
eq(pd_visitor_validate_registration($db, array_merge($good, ['tijd' => '25:99']))['data']['tijd'], null, 'invalid time is dropped, not an error');
eq(mb_strlen(pd_visitor_validate_registration($db, array_merge($good, ['voornaam' => str_repeat('x', 300)]))['data']['voornaam']), 100, 'long name cut at 100');

$m = pd_visitor_validate_registration($db, array_merge($good, ['is_multi_day' => '1', 'start_date' => $day(2), 'end_date' => $day(4)]));
eq($m['errors'], [], 'multi-day passes');
eq($m['data']['bezoek_datum'], $day(2), 'multi-day: the visit date is the first day');
eq([$m['data']['start_date'], $m['data']['end_date']], [$day(2), $day(4)], 'multi-day: period kept');
check(count($bad(['is_multi_day' => '1', 'start_date' => $day(4), 'end_date' => $day(2)])) === 1, 'end before start refused');
check(count($bad(['is_multi_day' => '1', 'start_date' => $day(-2), 'end_date' => $day(2)])) === 1, 'start in the past refused');
check(count($bad(['is_multi_day' => '1', 'start_date' => $day(1), 'end_date' => $day(60)])) === 1, 'longer than 32 days refused');

// ── Links in e-mails ────────────────────────────────────────────────────
$_SERVER['SCRIPT_NAME'] = '/visitor_register.php';
$_SERVER['HTTP_HOST'] = 'prikklok.example.nl';
unset($_SERVER['HTTPS']);
eq(pd_visitor_base_url(), 'https://prikklok.example.nl', 'real domain: https');
$_SERVER['HTTP_HOST'] = 'localhost:8080';
eq(pd_visitor_base_url(), 'http://localhost:8080', 'local development: http');
$_SERVER['HTTP_HOST'] = "evil.example/\r\nBcc: x";
check(strpos(pd_visitor_base_url(), "\n") === false && strpos(pd_visitor_base_url(), 'evil') === false, 'strange Host header is not used');
$_SERVER['HTTP_HOST'] = 'prikklok.example.nl';
$_SERVER['SCRIPT_NAME'] = '/peopledisplay/visitor_register.php';
eq(pd_visitor_base_url(), 'https://prikklok.example.nl/peopledisplay', 'installation in a subfolder');

// ── CSRF-code ───────────────────────────────────────────────────────────
$_SESSION = [];
$t = pd_visitor_csrf_token();
check(strlen($t) === 32 && pd_visitor_csrf_ok($t), 'CSRF code accepted');
check(!pd_visitor_csrf_ok('x' . substr($t, 1)) && !pd_visitor_csrf_ok(null) && !pd_visitor_csrf_ok(''), 'wrong CSRF code refused');

// ── Mails aan bezoekers: knop, tekstversie, meerdaags, veilig ─────────────
$mailBase = [
    'sender' => 'Stichting <Test>', 'greeting' => 'Beste Jan,', 'intro' => 'U bent geregistreerd.',
    'rows' => ['Naam' => 'Jan <b>Jansen</b>'], 'heading' => 'Bij aankomst',
    'button' => ['label' => 'Inchecken', 'url' => 'https://demo.example.nl/visitor_checkin.php?token=abc123&x=1', 'hint' => 'Klik op de knop.'],
];
[$html, $text] = pd_email_render($mailBase);
check(strpos($html, '<a href="https://demo.example.nl/visitor_checkin.php?token=abc123&amp;x=1"') !== false, 'mail: the button links to the check-in URL (escaped)');
check(strpos($html, '>Inchecken</a>') !== false, 'mail: the button has its label');
check(strpos($html, '<b>Jansen') === false && strpos($html, '&lt;b&gt;Jansen') !== false, 'mail: values are HTML-escaped');
check(strpos($html, 'Stichting &lt;Test&gt;') !== false, 'mail: sender name is HTML-escaped');
check(strpos($text, "Inchecken: https://demo.example.nl/visitor_checkin.php?token=abc123&x=1") !== false, 'mail: the text version still has the full link');
check(strpos($text, '<a ') === false, 'mail: no HTML in the text version');
check(strpos($html, 'Werkt de knop niet?') !== false, 'mail: the link is also shown below the button');
[$html2, $text2] = pd_email_render($mailBase + ['notice' => ['title' => 'Uw bezoek duurt meerdere dagen', 'text' => "Elke dag opnieuw inchecken.\nTot en met 14-12-2026.", 'link' => ['Inchecken', 'https://x.nl/c']]]);
check(strpos($html2, 'Uw bezoek duurt meerdere dagen') !== false && strpos($html2, '#fff3cd') !== false, 'mail: the notice box is shown');
check(strpos($text2, 'Elke dag opnieuw inchecken.') !== false && strpos($text2, '*** Uw bezoek duurt meerdere dagen ***') !== false, 'mail: the notice is in the text version');

// ── Gegevens voor de privacyverklaring ────────────────────────────────────
check(!pd_visitor_org_complete(['name' => '', 'address' => '', 'email' => '', 'phone' => '']), 'privacy: empty data is not complete');
check(!pd_visitor_org_complete(['name' => 'Org', 'address' => '', 'email' => '', 'phone' => '']), 'privacy: a name alone is not complete');
check(pd_visitor_org_complete(['name' => 'Org', 'address' => '', 'email' => 'a@b.nl', 'phone' => '']), 'privacy: name + e-mail is complete');
check(pd_visitor_org_complete(['name' => 'Org', 'address' => '', 'email' => '', 'phone' => '012']), 'privacy: name + phone is complete');

echo ($count - $failures) . "/$count visitor checks passed\n";
exit($failures ? 1 : 0);
