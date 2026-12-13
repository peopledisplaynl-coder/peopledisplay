<?php
// tests/csv_test.php
// Tests for the CSV helpers of the employee export/import (includes/employee_csv.php): no database needed.
// Run: php tests/csv_test.php  (also part of npm test)

declare(strict_types=1);

require __DIR__ . '/../includes/birthday.php';
require __DIR__ . '/../includes/employee_csv.php';

$failures = 0;
function check(bool $ok, string $what): void
{
    global $failures;
    if (!$ok) {
        $failures++;
        fwrite(STDERR, "FAIL: $what\n");
    }
}
function eq($actual, $expected, string $what): void
{
    check($actual === $expected, $what . ' — got ' . var_export($actual, true) . ', expected ' . var_export($expected, true));
}

// ── reading: delimiter, BOM, encoding, header names ─────────────────────
$semi = pd_csv_parse("\xEF\xBB\xBFEmployee_ID;Voornaam;E-mail;Onbekend\nE1;Jan;j@x.nl;x\n\nE2;Piet;p@x.nl;y\n");
eq($semi['delimiter'], ';', 'semicolon detected');
eq($semi['headers'], ['employee_id', 'voornaam', 'email', ''], 'BOM is removed and header names are normalised');
eq($semi['unknown'], ['Onbekend'], 'unknown column is reported');
eq(count($semi['rows']), 2, 'empty lines are skipped');

$comma = pd_csv_parse("employee_id,email\r\nE1,a@x.nl\r\n");
eq($comma['delimiter'], ',', 'comma detected');
eq(pd_csv_cell($comma['headers'], $comma['rows'][0], 'email'), 'a@x.nl', 'CRLF files are read');
eq(pd_csv_cell($comma['headers'], $comma['rows'][0], 'telefoon'), null, 'a column that is not in the file gives null');

$tab = pd_csv_parse("voornaam\tachternaam\nJan\tJansen\n");
eq($tab['delimiter'], "\t", 'tab detected');

$ansi = pd_csv_parse(mb_convert_encoding("voornaam;achternaam\nZoë;Müller\n", 'Windows-1252', 'UTF-8'));
eq($ansi['rows'][0][0], 'Zoë', 'Windows-1252 (Excel "CSV") is converted to UTF-8');
eq($ansi['rows'][0][1], 'Müller', 'Windows-1252 umlaut');

$quoted = pd_csv_parse("voornaam;notities\nJan;\"regel 1; met puntkomma\"\"\"\n");
eq($quoted['rows'][0][1], 'regel 1; met puntkomma"', 'quoted fields with the delimiter and quotes');

foreach (["", "   \n"] as $empty) {
    $threw = false;
    try { pd_csv_parse($empty); } catch (RuntimeException $e) { $threw = true; }
    check($threw, 'an empty file is refused');
}

// ── formula safety of the export, undone by the import ───────────────────
eq(pd_csv_safe_cell('=SUM(A1)'), "'=SUM(A1)", 'cell starting with = gets an apostrophe');
eq(pd_csv_safe_cell('@x'), "'@x", 'cell starting with @ gets an apostrophe');
eq(pd_csv_safe_cell('+31 6 12345678'), '+31 6 12345678', 'a phone number with + is left alone');
eq(pd_csv_unsafe_cell("'=SUM(A1)"), '=SUM(A1)', 'import removes that apostrophe again');
eq(pd_csv_unsafe_cell("'t Hart"), "'t Hart", 'a name that starts with an apostrophe stays as it is');

// ── what changes for an existing employee ────────────────────────────────
$current = ['voornaam' => 'Jan', 'achternaam' => 'Jansen', 'functie' => 'Leraar', 'afdeling' => 'Onderwijs', 'locatie' => 'Hoofd',
    'bhv' => 'Nee', 'email' => 'jan@oud.nl', 'telefoon' => '0612345678', 'verjaardag' => '03-14', 'foto_url' => '/a.png', 'notities' => ''];

$p = [];
eq(pd_csv_diff($current, ['email' => 'jan@nieuw.nl'], $p), ['email' => ['jan@oud.nl', 'jan@nieuw.nl']], 'only the e-mail changes');
eq($p, [], 'no problems');

$p = [];
eq(pd_csv_diff($current, ['functie' => null, 'afdeling' => null, 'email' => 'jan@nieuw.nl'], $p), ['email' => ['jan@oud.nl', 'jan@nieuw.nl']], 'columns that are not in the file are left alone');

$p = [];
eq(pd_csv_diff($current, ['functie' => '', 'afdeling' => '', 'email' => '', 'telefoon' => ''], $p), [], 'an empty cell keeps the current value (nothing is wiped)');

$p = [];
eq(pd_csv_diff($current, ['email' => 'jan@oud.nl', 'functie' => 'Leraar'], $p), [], 'identical values are not a change');

$p = [];
eq(pd_csv_diff($current, ['email' => 'geen-adres'], $p), [], 'an invalid e-mail address is not imported');
check(count($p) === 1 && str_contains($p[0], 'geen-adres'), 'and is reported');

$p = [];
eq(pd_csv_diff($current, ['bhv' => 'ja'], $p)['bhv'] ?? null, ['Nee', 'Ja'], 'bhv: ja → Ja');
$p = [];
eq(pd_csv_diff($current, ['bhv' => 'misschien'], $p), [], 'unknown bhv value is ignored');
check(count($p) === 1, 'and reported');

$p = [];
eq(pd_csv_diff($current, ['verjaardag' => '15-mrt'], $p)['verjaardag'] ?? null, ['03-14', '03-15'], 'Excel date text 15-mrt is read as 15 March');
$p = [];
eq(pd_csv_diff($current, ['verjaardag' => '14-03'], $p), [], 'same birthday in dd-mm: no change');
$p = [];
eq(pd_csv_diff($current, ['verjaardag' => '31-02'], $p), [], 'an impossible date is refused');
check(count($p) === 1, 'and reported');

$p = [];
eq(pd_csv_diff($current, ['functie' => str_repeat('x', 151)], $p), [], 'a value that is too long is refused');
check(count($p) === 1, 'and reported');

// status and actief can never be changed by the import
foreach (array_keys(PD_CSV_IMPORT_FIELDS) as $f) {
    check(!in_array($f, ['status', 'actief', 'employee_id', 'naam'], true), "$f is not an importable field");
}
check(in_array('email', PD_CSV_EXPORT_COLUMNS, true) && in_array('telefoon', PD_CSV_EXPORT_COLUMNS, true), 'the export has e-mail and phone');

echo $failures ? "\n✗ $failures csv check(s) failed\n" : "✓ csv checks passed\n";
exit($failures ? 1 : 0);
