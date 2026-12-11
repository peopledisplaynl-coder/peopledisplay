<?php
// tests/badge_pdf_test.php
// Tests for the badge PDF (includes/badge_pdf.php): options, logo check, names and initials,
// photo loading (no path tricks, no private addresses) and the PDF itself for every
// template, code type and paper layout. No database, no network. Run: php tests/badge_pdf_test.php

declare(strict_types=1);

require __DIR__ . '/../includes/badge_pdf.php';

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

// ── Opties ───────────────────────────────────────────────────────────────
$o = pd_badge_normalize_options(['template' => 'evil', 'code_type' => 'x', 'accent' => 'red', 'layout' => 'x']);
eq($o['template'], 'professional', 'unknown template falls back');
eq($o['code_type'], 'qr', 'unknown code type falls back');
eq($o['accent'], '', 'invalid accent colour is dropped');
eq($o['layout'], 'grid', 'unknown layout falls back');
$o = pd_badge_normalize_options(['template' => 'emergency', 'code_type' => 'both', 'accent' => '#A1b2C3', 'layout' => 'single',
    'back' => ['enabled' => true, 'title' => str_repeat('a', 100), 'text' => "x\x00y\nz" . str_repeat('b', 300)]]);
eq($o['template'], 'emergency', 'template kept');
eq($o['accent'], '#A1b2C3', 'valid accent kept');
eq(mb_strlen($o['back_title']), 60, 'back title cut at 60');
check(mb_strlen($o['back_text']) === 240 && strpos($o['back_text'], "\x00") === false && strpos($o['back_text'], "\n") !== false, 'back text cleaned and cut at 240');
check($o['back'] === true, 'back enabled');

// ── Logo uit data-URL ───────────────────────────────────────────────────
// Test images are embedded, so this test does not need the GD extension (it is not always enabled for php-cli)
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAABQAAAAKCAIAAAA7N+mxAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAF0lEQVQoz2M8YWPDQC5gYqAAjGoeGZoBEu8BVGjCGrMAAAAASUVORK5CYII=');
$jpg = base64_decode('/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2ODApLCBxdWFsaXR5ID0gNjAK/9sAQwANCQoLCggNCwoLDg4NDxMgFRMSEhMnHB4XIC4pMTAuKS0sMzpKPjM2RjcsLUBXQUZMTlJTUjI+WmFaUGBKUVJP/9sAQwEODg4TERMmFRUmTzUtNU9PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09PT09P/8AAEQgAFAAoAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8Aq0UUV7p5QUUUUAFFFFABRRRQAUUUUAFFFFAH/9k=');
check(pd_badge_logo_from_data_url('data:image/png;base64,' . base64_encode($png)) === $png, 'PNG logo accepted');
check(pd_badge_logo_from_data_url('data:image/png;base64,' . base64_encode('<?php echo 1;')) === null, 'non-image logo refused');
check(pd_badge_logo_from_data_url('data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg"/>')) === null, 'SVG logo refused');
check(pd_badge_logo_from_data_url('data:image/png;base64,' . base64_encode(str_repeat('A', 1700000))) === null, 'oversized logo refused');
check(pd_badge_logo_from_data_url('https://example.com/x.png') === null, 'URL instead of data refused');
check(pd_badge_logo_from_data_url(null) === null, 'null logo');

// ── Kleur, naam, initialen ──────────────────────────────────────────────
eq(pd_badge_on_accent([255, 213, 0]), [17, 24, 39], 'dark text on yellow');
eq(pd_badge_on_accent([76, 99, 210]), [255, 255, 255], 'white text on blue');
eq(pd_badge_accent('emergency', '#00ff00'), [220, 38, 38], 'emergency is always red');
eq(pd_badge_accent('professional', '#00ff00'), [0, 255, 0], 'custom accent');
eq(pd_badge_accent('colorful', ''), [224, 80, 154], 'default accent');
eq(pd_badge_name(['voornaam' => 'Anna', 'achternaam' => 'de Vries', 'naam' => 'X']), 'Anna de Vries', 'name from first and last name');
eq(pd_badge_name(['voornaam' => '', 'achternaam' => '', 'naam' => 'Jan Jansen']), 'Jan Jansen', 'name fallback');
eq(pd_badge_initials(['voornaam' => 'Anna', 'achternaam' => 'de Vries', 'naam' => '']), 'AV', 'initials skip "de"');
eq(pd_badge_initials(['voornaam' => 'Jan', 'achternaam' => 'van der Berg', 'naam' => '']), 'JB', 'initials skip "van der"');
eq(pd_badge_initials(['voornaam' => '', 'achternaam' => '', 'naam' => 'Jan Jansen']), 'JJ', 'initials from name');
eq(pd_badge_initials(['voornaam' => 'Łukasz', 'achternaam' => 'Żak', 'naam' => '']), 'ŁŻ', 'initials with non-Latin-1 letters');
check(pd_badge_is_bhv(['bhv' => ' Ja ']) && !pd_badge_is_bhv(['bhv' => 'Nee']) && !pd_badge_is_bhv([]), 'BHV detection');
eq(pd_badge_font('Anna'), 'helvetica', 'Latin-1 text uses Helvetica');
eq(pd_badge_font('Łukasz'), 'dejavusanscondensed', 'other letters use DejaVu');

// ── Foto's: geen padtrucs, geen privéadressen ───────────────────────────
$root = dirname(__DIR__);
check(pd_badge_load_photo('../../../../etc/passwd', $root) === null, 'path traversal gives nothing');
check(pd_badge_load_photo('/images/../includes/version.php', $root) === null, 'a non-image inside the app gives nothing');
check(pd_badge_load_photo('http://127.0.0.1/x.jpg', $root) === null, 'private address is not fetched');
check(pd_badge_load_photo('', $root) === null, 'empty URL');
$tmp = sys_get_temp_dir() . '/pdbadge_' . getmypid();
mkdir($tmp . '/images', 0777, true);
file_put_contents($tmp . '/images/p.jpg', $jpg);
$ph = pd_badge_load_photo('https://elders.example/images/p.jpg', $tmp);
check(is_array($ph) && $ph['kind'] === 'img' && $ph['w'] === 40 && $ph['h'] === 20, 'own file on disk is used for a path under /images/');
unlink($tmp . '/images/p.jpg'); rmdir($tmp . '/images'); rmdir($tmp);

// ── De PDF zelf ─────────────────────────────────────────────────────────
$emps = [];
for ($i = 1; $i <= 12; $i++) {
    $emps[] = ['id' => $i, 'employee_id' => 'E' . str_pad((string)$i, 3, '0', STR_PAD_LEFT), 'naam' => "Medewerker $i",
        'voornaam' => 'Medewerker', 'achternaam' => (string)$i, 'functie' => 'Functie ' . $i, 'afdeling' => 'Afdeling', 'locatie' => 'Locatie',
        'foto_url' => '', 'bhv' => $i % 2 ? 'Ja' : 'Nee'];
}
$emps[0]['naam'] = 'Zofia Łukasiewicz-Wiśniewska van der Berg-Oosterhuis';
$emps[0]['voornaam'] = 'Zofia';
$emps[0]['achternaam'] = 'Łukasiewicz-Wiśniewska van der Berg-Oosterhuis';
$emps[1]['employee_id'] = 'EEN-HEEL-LANG-MEDEWERKERNUMMER-12345';
$tcpdf = $root . '/tcpdf/tcpdf.php';
$pages = static function (string $pdfBytes): int {
    return preg_match_all('~/Type\s*/Page(?![a-zA-Z])~', $pdfBytes);
};
foreach (PD_BADGE_TEMPLATES as $tpl) {
    foreach (['qr', 'barcode', 'both'] as $code) {
        $opts = pd_badge_normalize_options(['template' => $tpl, 'code_type' => $code, 'show_afdeling' => true, 'show_id' => true]);
        $pdf = pd_badge_build_pdf($emps, $opts, $png, $root, $tcpdf);
        $bytes = $pdf->Output('x.pdf', 'S');
        check(strncmp($bytes, '%PDF', 4) === 0, "$tpl/$code PDF is made");
        eq($pages($bytes), 2, "$tpl/$code: 12 badges on 2 A4 pages");
    }
}
$opts = pd_badge_normalize_options(['template' => 'colorful', 'back' => ['enabled' => true, 'title' => 'Titel', 'text' => 'Tekst'], 'layout' => 'grid']);
eq($pages(pd_badge_build_pdf($emps, $opts, null, $root, $tcpdf)->Output('x.pdf', 'S')), 4, '12 badges with back: 4 pages');
$opts = pd_badge_normalize_options(['template' => 'minimalist', 'layout' => 'single', 'back' => ['enabled' => true, 'title' => 'T', 'text' => 'x']]);
eq($pages(pd_badge_build_pdf(array_slice($emps, 0, 3), $opts, $png, $root, $tcpdf)->Output('x.pdf', 'S')), 6, '3 single badges with back: 6 pages');
$opts = pd_badge_normalize_options(['template' => 'emergency', 'layout' => 'single']);
eq($pages(pd_badge_build_pdf(array_slice($emps, 0, 3), $opts, null, $root, $tcpdf)->Output('x.pdf', 'S')), 3, '3 single badges: 3 pages');

echo ($count - $failures) . "/$count badge checks passed\n";
exit($failures ? 1 : 0);
