<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * Hulpfuncties voor de CSV export en import van medewerkers (2.24.1).
 *
 * Alles hier werkt zonder database, zodat het los te testen is (tests/csv_test.php).
 * De import zelf staat in admin/api/import_employees_csv.php.
 */

/** Kolommen van de export, in deze volgorde. */
const PD_CSV_EXPORT_COLUMNS = [
    'employee_id', 'voornaam', 'achternaam', 'naam', 'functie', 'afdeling', 'locatie', 'bhv',
    'email', 'telefoon', 'verjaardag', 'foto_url', 'notities', 'status',
];

/**
 * Kolommen die de import mag wijzigen, met de naam in het logboek.
 * (naam wordt afgeleid van voornaam + achternaam; status en actief wijzigt de import nooit.)
 */
const PD_CSV_IMPORT_FIELDS = [
    'voornaam'   => 'voornaam',
    'achternaam' => 'achternaam',
    'functie'    => 'functie',
    'afdeling'   => 'afdeling',
    'locatie'    => 'locatie',
    'bhv'        => 'bhv',
    'email'      => 'e-mailadres',
    'telefoon'   => 'telefoonnummer',
    'verjaardag' => 'verjaardag',
    'foto_url'   => 'foto',
    'notities'   => 'notities',
];

/** Maximale lengte per kolom (zoals in de database). */
const PD_CSV_MAX_LENGTH = ['voornaam' => 100, 'achternaam' => 100, 'functie' => 150, 'afdeling' => 150, 'locatie' => 100, 'email' => 255, 'telefoon' => 50, 'foto_url' => 500];

const PD_CSV_MAX_BYTES = 5242880; // 5 MB
const PD_CSV_MAX_ROWS  = 5000;

/** Andere schrijfwijzen van kolomnamen die we herkennen (alles in kleine letters). */
function pd_csv_header_aliases(): array
{
    return [
        'employee_id' => 'employee_id', 'employeeid' => 'employee_id', 'medewerker_id' => 'employee_id', 'medewerkerid' => 'employee_id',
        'voornaam' => 'voornaam', 'first_name' => 'voornaam', 'firstname' => 'voornaam',
        'achternaam' => 'achternaam', 'last_name' => 'achternaam', 'lastname' => 'achternaam',
        'naam' => 'naam', 'functie' => 'functie', 'afdeling' => 'afdeling', 'locatie' => 'locatie',
        'bhv' => 'bhv',
        'email' => 'email', 'e-mail' => 'email', 'e_mail' => 'email', 'e-mailadres' => 'email', 'emailadres' => 'email', 'mail' => 'email',
        'telefoon' => 'telefoon', 'tel' => 'telefoon', 'telefoonnummer' => 'telefoon', 'phone' => 'telefoon',
        'verjaardag' => 'verjaardag', 'foto_url' => 'foto_url', 'foto' => 'foto_url',
        'notities' => 'notities', 'notitie' => 'notities', 'status' => 'status',
    ];
}

/** Tekst die met = of @ begint zou Excel als formule uitvoeren: zet er dan een apostrof voor (de import haalt die weer weg). */
function pd_csv_safe_cell($value): string
{
    $v = (string)$value;
    if ($v !== '' && strpbrk($v[0], "=@\t\r") !== false) {
        return "'" . $v;
    }
    return $v;
}

/** Het omgekeerde van pd_csv_safe_cell(). */
function pd_csv_unsafe_cell(string $v): string
{
    if (strlen($v) > 1 && $v[0] === "'" && strpbrk($v[1], "=@\t\r") !== false) {
        return substr($v, 1);
    }
    return $v;
}

/**
 * Lees een CSV-bestand: herkent komma, puntkomma of tab, haalt een BOM weg en zet Windows-1252
 * (de "CSV" van Excel) om naar UTF-8.
 *
 * @return array{headers: string[], rows: array<int, string[]>, delimiter: string, unknown: string[]}
 * @throws RuntimeException met een Nederlandse melding
 */
function pd_csv_read_file(string $path): array
{
    $size = @filesize($path);
    if ($size === false || $size === 0) {
        throw new RuntimeException('Leeg bestand of geen header');
    }
    if ($size > PD_CSV_MAX_BYTES) {
        throw new RuntimeException('Het bestand is te groot (maximaal 5 MB)');
    }
    $content = (string)file_get_contents($path);
    return pd_csv_parse($content);
}

function pd_csv_parse(string $content): array
{
    if (strncmp($content, "\xEF\xBB\xBF", 3) === 0) {
        $content = substr($content, 3);
    }
    if (!mb_check_encoding($content, 'UTF-8')) {
        $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    }
    $content = str_replace(["\r\n", "\r"], "\n", $content);
    if (trim($content) === '') {
        throw new RuntimeException('Leeg bestand of geen header');
    }

    // Scheidingsteken: het teken dat het vaakst in de eerste regel staat
    $firstLine = strtok($content, "\n");
    $best = ',';
    $bestCount = -1;
    foreach ([',', ';', "\t"] as $d) {
        $n = substr_count((string)$firstLine, $d);
        if ($n > $bestCount) {
            $bestCount = $n;
            $best = $d;
        }
    }

    $h = fopen('php://temp', 'r+');
    fwrite($h, $content);
    rewind($h);
    $header = fgetcsv($h, 0, $best, '"', '');
    if (!$header || $header === [null]) {
        fclose($h);
        throw new RuntimeException('Leeg bestand of geen header');
    }

    $aliases = pd_csv_header_aliases();
    $headers = [];
    $unknown = [];
    foreach ($header as $i => $name) {
        $key = strtolower(trim((string)$name));
        if (isset($aliases[$key]) && !in_array($aliases[$key], $headers, true)) {
            $headers[$i] = $aliases[$key];
        } else {
            $headers[$i] = '';
            if ($key !== '') {
                $unknown[] = trim((string)$name);
            }
        }
    }

    $rows = [];
    while (($row = fgetcsv($h, 0, $best, '"', '')) !== false) {
        if ($row === [null] || implode('', array_map('trim', array_map('strval', $row))) === '') {
            continue; // lege regel
        }
        $rows[] = $row;
        if (count($rows) > PD_CSV_MAX_ROWS) {
            fclose($h);
            throw new RuntimeException('Te veel rijen (maximaal ' . PD_CSV_MAX_ROWS . ' per bestand)');
        }
    }
    fclose($h);

    return ['headers' => $headers, 'rows' => $rows, 'delimiter' => $best, 'unknown' => $unknown];
}

/** Waarde van een kolom in een rij ('' als de kolom niet in het bestand staat). */
function pd_csv_cell(array $headers, array $row, string $col): ?string
{
    $i = array_search($col, $headers, true);
    if ($i === false) {
        return null; // kolom niet aanwezig
    }
    return pd_csv_unsafe_cell(trim((string)($row[$i] ?? '')));
}

/**
 * Excel maakt van "14-03" een datum en bewaart die als "14-mrt" of "14-mar". Zet zo'n tekst terug naar dag-maand.
 */
function pd_csv_birthday_input(string $v): string
{
    static $months = ['jan' => 1, 'feb' => 2, 'mrt' => 3, 'mar' => 3, 'apr' => 4, 'mei' => 5, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'aug' => 8, 'sep' => 9, 'okt' => 10, 'oct' => 10, 'nov' => 11, 'dec' => 12];
    if (preg_match('/^(\d{1,2})[-\/. ]([A-Za-z]{3,9})\.?(?:[-\/. ]\d{2,4})?$/', trim($v), $m)) {
        $key = strtolower(substr($m[2], 0, 3));
        if (isset($months[$key])) {
            return $m[1] . '-' . $months[$key];
        }
    }
    return $v;
}

/** Ja/Nee uit allerlei schrijfwijzen; null als het niet te herkennen is. */
function pd_csv_bhv(string $v): ?string
{
    $v = strtolower(trim($v));
    if (in_array($v, ['ja', 'j', 'yes', 'y', '1', 'true', 'waar'], true)) return 'Ja';
    if (in_array($v, ['nee', 'n', 'no', '0', 'false', 'onwaar'], true)) return 'Nee';
    return null;
}

/**
 * Bepaal wat er voor één bestaande medewerker verandert.
 * Alleen kolommen die in het bestand staan en niet leeg zijn tellen mee; een lege cel laat de waarde staan.
 *
 * @param array $current  rij uit employees
 * @param array $cells    veld => waarde uit het bestand (null = kolom niet in het bestand)
 * @param array $problems wordt aangevuld met meldingen over ongeldige waarden
 * @return array veld => [oud, nieuw]
 */
function pd_csv_diff(array $current, array $cells, array &$problems): array
{
    $changes = [];
    foreach (array_keys(PD_CSV_IMPORT_FIELDS) as $field) {
        $new = $cells[$field] ?? null;
        if ($new === null || $new === '') {
            continue;
        }
        if (isset(PD_CSV_MAX_LENGTH[$field]) && mb_strlen($new) > PD_CSV_MAX_LENGTH[$field]) {
            $problems[] = PD_CSV_IMPORT_FIELDS[$field] . ' is te lang (maximaal ' . PD_CSV_MAX_LENGTH[$field] . ' tekens)';
            continue;
        }
        if ($field === 'bhv') {
            $b = pd_csv_bhv($new);
            if ($b === null) {
                $problems[] = "bhv \"$new\" niet herkend (gebruik Ja of Nee)";
                continue;
            }
            $new = $b;
        } elseif ($field === 'email') {
            if (!filter_var($new, FILTER_VALIDATE_EMAIL) || strlen($new) > 255) {
                $problems[] = "e-mailadres \"$new\" is niet geldig";
                continue;
            }
        } elseif ($field === 'verjaardag') {
            $n = pd_birthday_normalize(pd_csv_birthday_input($new));
            if ($n === null || $n === '') {
                $problems[] = "verjaardag \"$new\" niet herkend (gebruik dag-maand, bijv. 14-03)";
                continue;
            }
            $new = $n; // opgeslagen als mm-dd
        }
        $old = (string)($current[$field] ?? '');
        if ($old !== $new) {
            $changes[$field] = [$old, $new];
        }
    }
    return $changes;
}
