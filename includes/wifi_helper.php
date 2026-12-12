<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * WiFi-inchecken (2.22.0): welk IP-adres hoort bij welke locatie, en mag een medewerker daar inchecken?
 *
 * Het IP-adres wordt altijd door de server vastgesteld (REMOTE_ADDR), nooit door de telefoon opgegeven.
 * Een locatie kan bestaan uit een IP-adres (primair en reserve), een netwerk (82.1.2.0/24 of
 * 2001:db8:1:2::/64) en een bereik (begin en eind). IPv4 en IPv6 worden allebei ondersteund.
 *
 * Alle functies hier werken op gewone waarden en rijen, zodat ze zonder database getest kunnen worden
 * (tests/wifi_test.php).
 */

/** Genormaliseerd IP-adres ("::ffff:1.2.3.4" wordt "1.2.3.4"), of '' als het geen geldig adres is. */
function pd_wifi_normalize_ip($ip): string
{
    $ip = trim((string)$ip);
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) return '';
    $bin = @inet_pton($ip);
    if ($bin === false) return '';
    if (strlen($bin) === 16 && strncmp($bin, "\0\0\0\0\0\0\0\0\0\0\xff\xff", 12) === 0) {
        $bin = substr($bin, 12); // IPv4 in IPv6-vorm
    }
    $text = @inet_ntop($bin);
    return $text === false ? '' : $text;
}

/** Het IP-adres van deze aanvraag, zoals de server het ziet. */
function pd_wifi_client_ip(): string
{
    return pd_wifi_normalize_ip($_SERVER['REMOTE_ADDR'] ?? '');
}

/** 4 of 6, of 0 voor een ongeldig adres. */
function pd_wifi_family(string $ip): int
{
    $ip = pd_wifi_normalize_ip($ip);
    if ($ip === '') return 0;
    return strpos($ip, ':') === false ? 4 : 6;
}

/**
 * Leest een IP-adres of netwerk ("1.2.3.4", "1.2.3.0/24", "2001:db8::/64").
 * @return array{bin:string,bits:int,cidr:bool,text:string,family:int}|null
 */
function pd_wifi_parse_network($value): ?array
{
    $value = trim((string)$value);
    if ($value === '' || strlen($value) > 45) return null;
    $prefix = null;
    if (strpos($value, '/') !== false) {
        [$addr, $p] = explode('/', $value, 2);
        if ($p === '' || !ctype_digit($p)) return null;
        $prefix = (int)$p;
    } else {
        $addr = $value;
    }
    $ip = pd_wifi_normalize_ip($addr);
    if ($ip === '') return null;
    $bin = inet_pton($ip);
    $family = strlen($bin) === 4 ? 4 : 6;
    $max = $family === 4 ? 32 : 128;
    if ($prefix === null) {
        return ['bin' => $bin, 'bits' => $max, 'cidr' => false, 'text' => $ip, 'family' => $family];
    }
    if ($prefix < 0 || $prefix > $max) return null;
    // Een netwerk bewaren we met alleen het netwerkdeel, zodat 1.2.3.77/24 gewoon 1.2.3.0/24 is
    $masked = pd_wifi_mask($bin, $prefix);
    return ['bin' => $masked, 'bits' => $prefix, 'cidr' => true, 'text' => inet_ntop($masked) . '/' . $prefix, 'family' => $family];
}

/** Zet de bits na het voorvoegsel op nul. */
function pd_wifi_mask(string $bin, int $bits): string
{
    $out = '';
    $len = strlen($bin);
    for ($i = 0; $i < $len; $i++) {
        $left = $bits - $i * 8;
        if ($left >= 8) $mask = 0xFF;
        elseif ($left <= 0) $mask = 0x00;
        else $mask = (0xFF << (8 - $left)) & 0xFF;
        $out .= chr(ord($bin[$i]) & $mask);
    }
    return $out;
}

/** Genormaliseerde tekst van een IP-adres of netwerk, of null als het niet klopt. */
function pd_wifi_normalize_network($value): ?string
{
    $n = pd_wifi_parse_network($value);
    return $n === null ? null : $n['text'];
}

/** Zit dit IP-adres in dit adres of netwerk? */
function pd_wifi_in_network($ip, $network): bool
{
    $ip = pd_wifi_normalize_ip($ip);
    $net = pd_wifi_parse_network($network);
    if ($ip === '' || $net === null) return false;
    $bin = inet_pton($ip);
    if (strlen($bin) !== strlen($net['bin'])) return false;
    return pd_wifi_mask($bin, $net['bits']) === $net['bin'];
}

/** Ligt dit IP-adres tussen begin en eind (allebei meegerekend, zelfde soort adres)? */
function pd_wifi_in_range($ip, $start, $end): bool
{
    $ip = pd_wifi_normalize_ip($ip);
    $s = pd_wifi_normalize_ip($start);
    $e = pd_wifi_normalize_ip($end);
    if ($ip === '' || $s === '' || $e === '') return false;
    $b = inet_pton($ip);
    $bs = inet_pton($s);
    $be = inet_pton($e);
    if (strlen($b) !== strlen($bs) || strlen($b) !== strlen($be)) return false;
    return strcmp($b, $bs) >= 0 && strcmp($b, $be) <= 0;
}

/**
 * Hoe past dit IP-adres bij deze locatie? Geeft [soort, gewicht] of null.
 * Een exact adres telt zwaarder dan een netwerk, en een netwerk zwaarder dan een bereik.
 * @return array{0:string,1:int}|null
 */
function pd_wifi_location_match(array $loc, string $ip): ?array
{
    foreach (['primary_ip' => 'primary', 'backup_ip' => 'backup'] as $col => $kind) {
        $v = trim((string)($loc[$col] ?? ''));
        if ($v === '') continue;
        $n = pd_wifi_parse_network($v);
        if ($n !== null && pd_wifi_in_network($ip, $v)) {
            return $n['cidr'] ? ['network', 500 + $n['bits']] : [$kind, 1000];
        }
    }
    $start = trim((string)($loc['ip_range_start'] ?? ''));
    $end = trim((string)($loc['ip_range_end'] ?? ''));
    if ($start !== '' && $end !== '' && pd_wifi_in_range($ip, $start, $end)) {
        return ['range', 0];
    }
    return null;
}

/**
 * Alle locaties (rijen uit de tabel locations) waar dit IP-adres bij past, de beste eerst.
 * Bij gelijke kwaliteit beslist de volgorde van de locaties, daarna het id: nooit meer toeval.
 * @return array<int,array>  elke rij uitgebreid met match_type
 */
function pd_wifi_find_locations(array $rows, string $ip): array
{
    $ip = pd_wifi_normalize_ip($ip);
    if ($ip === '') return [];
    $found = [];
    foreach ($rows as $row) {
        $m = pd_wifi_location_match($row, $ip);
        if ($m === null) continue;
        $row['match_type'] = $m[0];
        $row['_weight'] = $m[1];
        $found[] = $row;
    }
    usort($found, static function ($a, $b) {
        return [$b['_weight'], (int)($a['sort_order'] ?? 0), (int)($a['id'] ?? 0)]
           <=> [$a['_weight'], (int)($b['sort_order'] ?? 0), (int)($b['id'] ?? 0)];
    });
    foreach ($found as &$f) unset($f['_weight']);
    return $found;
}

/**
 * Is er voor deze soort adres (4 of 6) wel iets ingesteld? Zo niet, dan kan de server niet zeggen
 * of de telefoon op een locatie zit, en moet de app niets doen (zeker niet uitchecken).
 */
function pd_wifi_family_configured(array $rows, int $family): bool
{
    foreach ($rows as $row) {
        foreach (['primary_ip', 'backup_ip', 'ip_range_start', 'ip_range_end'] as $col) {
            $v = trim((string)($row[$col] ?? ''));
            if ($v === '') continue;
            $n = pd_wifi_parse_network($v);
            if ($n !== null && $n['family'] === $family) return true;
        }
    }
    return false;
}

/** Locaties waar WiFi-inchecken aan staat. */
function pd_wifi_load_locations(PDO $db): array
{
    $stmt = $db->query("SELECT id, location_name, location_code, primary_ip, backup_ip, ip_range_start, ip_range_end, sort_order
                        FROM locations WHERE active = 1 AND auto_checkin_enabled = 1
                        ORDER BY sort_order ASC, id ASC");
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Bij meerdere passende locaties: liever de thuislocatie van de medewerker, anders de beste. */
function pd_wifi_choose(array $matches, ?string $homeLocatie): ?array
{
    if (!$matches) return null;
    $home = trim((string)$homeLocatie);
    if ($home !== '') {
        foreach ($matches as $m) {
            if (($m['location_name'] ?? '') === $home) return $m;
        }
    }
    return $matches[0];
}

/**
 * Op welke locatie wordt de medewerker ingecheckt als de telefoon op het WiFi van $wifiLocation zit?
 * Op de eigen (thuis)locatie altijd. Op een andere locatie alleen als de beheerder dat voor deze
 * medewerker heeft toegestaan (handmatig van locatie wisselen, alle locaties of die ene; de lijst bevat
 * locatie-id's of namen); anders
 * wordt hij op zijn eigen locatie ingecheckt.
 */
function pd_wifi_checkin_location(array $employee, string $wifiLocation, $wifiLocationId = null): string
{
    $home = trim((string)($employee['home_locatie'] ?? ''));
    $current = trim((string)($employee['locatie'] ?? ''));
    $own = $home !== '' ? $home : $current;
    if ($own === '' || $own === $wifiLocation) return $wifiLocation;

    if ((int)($employee['allow_manual_location_change'] ?? 0) === 1) {
        $vis = $employee['visible_locations'] ?? null;
        if (is_string($vis)) $vis = json_decode($vis, true);
        if (is_array($vis)) {
            if (in_array('ALL', $vis, true)) return $wifiLocation;
            // Het formulier bij Medewerkers bewaart de id's van de locaties (2.23.0: id's en namen werken allebei)
            foreach ($vis as $v) {
                if ((string)$v === $wifiLocation) return $wifiLocation;
                if ($wifiLocationId !== null && (string)$v === (string)$wifiLocationId) return $wifiLocation;
            }
        }
    }
    return $own;
}

/** Voorstel voor wat je bij Locaties invult: een IPv4-adres, of het /64-netwerk van een IPv6-adres. */
function pd_wifi_suggest_network(string $ip): string
{
    $ip = pd_wifi_normalize_ip($ip);
    if ($ip === '') return '';
    if (pd_wifi_family($ip) === 4) return $ip;
    $n = pd_wifi_parse_network($ip . '/64');
    return $n ? $n['text'] : '';
}
