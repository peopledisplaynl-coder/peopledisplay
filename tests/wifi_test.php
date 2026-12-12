<?php
// tests/wifi_test.php
// Tests for the WiFi check-in helpers (includes/wifi_helper.php): IPv4/IPv6, networks (CIDR),
// ranges, choosing a location and the rule for checking in on another location.
// No database, no network. Run: php tests/wifi_test.php  (also part of npm test)

declare(strict_types=1);

require __DIR__ . '/../includes/wifi_helper.php';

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
    check($actual === $expected, $what . ' — got ' . var_export($actual, true) . ', expected ' . var_export($expected, true));
}

// ── normalising ──────────────────────────────────────────────────────────
eq(pd_wifi_normalize_ip(' 203.0.113.10 '), '203.0.113.10', 'ipv4 trimmed');
eq(pd_wifi_normalize_ip('::ffff:203.0.113.10'), '203.0.113.10', 'ipv4-mapped ipv6 becomes ipv4');
eq(pd_wifi_normalize_ip('2001:DB8:0:0:0:0:0:1'), '2001:db8::1', 'ipv6 shortened and lower case');
eq(pd_wifi_normalize_ip('999.1.1.1'), '', 'invalid ipv4');
eq(pd_wifi_normalize_ip('abc'), '', 'text is no ip');
eq(pd_wifi_normalize_ip(''), '', 'empty');
eq(pd_wifi_normalize_ip(null), '', 'null');
eq(pd_wifi_family('1.2.3.4'), 4, 'family 4');
eq(pd_wifi_family('2001:db8::1'), 6, 'family 6');
eq(pd_wifi_family('nope'), 0, 'family 0');

// ── client ip comes from the server, never from the request ──────────────
$_GET['ip'] = '9.9.9.9';
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
eq(pd_wifi_client_ip(), '203.0.113.10', 'client ip = REMOTE_ADDR, ?ip= ignored');
$_SERVER['REMOTE_ADDR'] = '::ffff:203.0.113.11';
eq(pd_wifi_client_ip(), '203.0.113.11', 'client ip mapped');
unset($_SERVER['REMOTE_ADDR']);
eq(pd_wifi_client_ip(), '', 'no REMOTE_ADDR gives empty');

// ── networks ─────────────────────────────────────────────────────────────
eq(pd_wifi_normalize_network('203.0.113.77/24'), '203.0.113.0/24', 'cidr keeps only the network part');
eq(pd_wifi_normalize_network('2001:db8:1:2:aaaa::5/64'), '2001:db8:1:2::/64', 'ipv6 cidr');
eq(pd_wifi_normalize_network('203.0.113.10'), '203.0.113.10', 'single address stays');
foreach (['1.2.3.4/33', '1.2.3.4/', '1.2.3.4/-1', '1.2.3.4/a', '2001:db8::/129', 'x/24', '1.2.3/24', str_repeat('1', 50)] as $bad) {
    eq(pd_wifi_normalize_network($bad), null, "invalid network: $bad");
}
check(pd_wifi_in_network('203.0.113.200', '203.0.113.0/24'), 'ipv4 in /24');
check(!pd_wifi_in_network('203.0.114.1', '203.0.113.0/24'), 'ipv4 outside /24');
check(pd_wifi_in_network('10.1.2.3', '10.0.0.0/8'), 'ipv4 in /8');
check(pd_wifi_in_network('203.0.113.10', '203.0.113.10'), 'exact ipv4');
check(!pd_wifi_in_network('203.0.113.11', '203.0.113.10'), 'other exact ipv4');
check(pd_wifi_in_network('203.0.113.5', '203.0.113.4/30'), '/30 includes .5');
check(!pd_wifi_in_network('203.0.113.8', '203.0.113.4/30'), '/30 excludes .8');
check(pd_wifi_in_network('2001:db8:1:2:dead:beef::1', '2001:db8:1:2::/64'), 'ipv6 in /64');
check(!pd_wifi_in_network('2001:db8:1:3::1', '2001:db8:1:2::/64'), 'ipv6 outside /64');
check(!pd_wifi_in_network('2001:db8::1', '203.0.113.0/24'), 'ipv6 never in an ipv4 network');
check(!pd_wifi_in_network('203.0.113.1', '2001:db8::/32'), 'ipv4 never in an ipv6 network');
check(pd_wifi_in_network('1.2.3.4', '0.0.0.0/0'), '/0 matches everything of its family');

// ── ranges ───────────────────────────────────────────────────────────────
check(pd_wifi_in_range('203.0.113.10', '203.0.113.5', '203.0.113.20'), 'in range');
check(pd_wifi_in_range('203.0.113.5', '203.0.113.5', '203.0.113.20'), 'range start included');
check(pd_wifi_in_range('203.0.113.20', '203.0.113.5', '203.0.113.20'), 'range end included');
check(!pd_wifi_in_range('203.0.113.21', '203.0.113.5', '203.0.113.20'), 'above range');
check(!pd_wifi_in_range('203.0.113.4', '203.0.113.5', '203.0.113.20'), 'below range');
check(pd_wifi_in_range('203.0.113.100', '203.0.113.9', '203.0.113.200'), 'range compared as numbers, not text');
check(!pd_wifi_in_range('2001:db8::5', '203.0.113.1', '203.0.113.20'), 'mixed families never match');
check(pd_wifi_in_range('2001:db8::5', '2001:db8::1', '2001:db8::ff'), 'ipv6 range');
check(!pd_wifi_in_range('203.0.113.10', '', '203.0.113.20'), 'half a range matches nothing');

// ── finding locations ────────────────────────────────────────────────────
$rows = [
    ['id' => 1, 'location_name' => 'Hoofdgebouw', 'location_code' => 'HG', 'primary_ip' => '203.0.113.10', 'backup_ip' => '', 'ip_range_start' => null, 'ip_range_end' => null, 'sort_order' => 2],
    ['id' => 2, 'location_name' => 'Paviljoen',   'location_code' => 'PA', 'primary_ip' => '203.0.113.0/24', 'backup_ip' => '2001:db8:1:2::/64', 'ip_range_start' => null, 'ip_range_end' => null, 'sort_order' => 1],
    ['id' => 3, 'location_name' => 'Noord',       'location_code' => 'NO', 'primary_ip' => '', 'backup_ip' => '', 'ip_range_start' => '198.51.100.1', 'ip_range_end' => '198.51.100.50', 'sort_order' => 3],
    ['id' => 4, 'location_name' => 'Zuid',        'location_code' => 'ZU', 'primary_ip' => '198.51.100.0/24', 'backup_ip' => '', 'ip_range_start' => null, 'ip_range_end' => null, 'sort_order' => 3],
];
$m = pd_wifi_find_locations($rows, '203.0.113.10');
eq(array_column($m, 'location_name'), ['Hoofdgebouw', 'Paviljoen'], 'exact address beats the network');
eq($m[0]['match_type'], 'primary', 'match type primary');
eq($m[1]['match_type'], 'network', 'match type network');
eq(array_column(pd_wifi_find_locations($rows, '203.0.113.99'), 'location_name'), ['Paviljoen'], 'only the network matches');
eq(array_column(pd_wifi_find_locations($rows, '198.51.100.7'), 'location_name'), ['Zuid', 'Noord'], 'network beats range');
eq(pd_wifi_find_locations($rows, '198.51.100.7')[1]['match_type'], 'range', 'match type range');
eq(array_column(pd_wifi_find_locations($rows, '2001:db8:1:2:1:2:3:4'), 'location_name'), ['Paviljoen'], 'ipv6 network via backup field');
eq(pd_wifi_find_locations($rows, '192.0.2.1'), [], 'unknown address matches nothing');
eq(pd_wifi_find_locations($rows, 'rubbish'), [], 'invalid address matches nothing');
eq(pd_wifi_find_locations($rows, ''), [], 'empty address matches nothing');
// Equal quality: sort order decides, then id (never chance)
$tie = [
    ['id' => 9, 'location_name' => 'B', 'primary_ip' => '10.0.0.0/24', 'sort_order' => 1],
    ['id' => 5, 'location_name' => 'A', 'primary_ip' => '10.0.0.0/24', 'sort_order' => 1],
    ['id' => 7, 'location_name' => 'C', 'primary_ip' => '10.0.0.0/24', 'sort_order' => 0],
];
eq(array_column(pd_wifi_find_locations($tie, '10.0.0.5'), 'location_name'), ['C', 'A', 'B'], 'tie: sort order then id');
// A more specific network wins over a wider one
$nets = [
    ['id' => 1, 'location_name' => 'Wide', 'primary_ip' => '10.0.0.0/16', 'sort_order' => 0],
    ['id' => 2, 'location_name' => 'Narrow', 'primary_ip' => '10.0.0.0/24', 'sort_order' => 1],
];
eq(array_column(pd_wifi_find_locations($nets, '10.0.0.5'), 'location_name'), ['Narrow', 'Wide'], 'narrower network first');

// ── is anything configured for this kind of address? ─────────────────────
check(pd_wifi_family_configured($rows, 4), 'ipv4 configured');
check(pd_wifi_family_configured($rows, 6), 'ipv6 configured');
check(!pd_wifi_family_configured([$rows[0], $rows[2]], 6), 'ipv6 not configured when only ipv4 is entered');
check(!pd_wifi_family_configured([], 4), 'nothing configured');
check(!pd_wifi_family_configured([['primary_ip' => 'kapot', 'backup_ip' => '']], 4), 'broken value does not count');

// ── choosing ─────────────────────────────────────────────────────────────
eq(pd_wifi_choose([], 'Hoofdgebouw'), null, 'choose: nothing');
eq(pd_wifi_choose($m, 'Paviljoen')['location_name'], 'Paviljoen', 'choose: home location preferred');
eq(pd_wifi_choose($m, 'Elders')['location_name'], 'Hoofdgebouw', 'choose: best match otherwise');
eq(pd_wifi_choose($m, null)['location_name'], 'Hoofdgebouw', 'choose: no home location');

// ── checking in on another location ──────────────────────────────────────
$emp = fn(array $x = []) => $x + ['home_locatie' => 'Hoofdgebouw', 'locatie' => 'Hoofdgebouw', 'allow_manual_location_change' => 0, 'visible_locations' => null];
eq(pd_wifi_checkin_location($emp(), 'Hoofdgebouw'), 'Hoofdgebouw', 'own location');
eq(pd_wifi_checkin_location($emp(), 'Paviljoen'), 'Hoofdgebouw', 'other location, not allowed: stays on own location');
eq(pd_wifi_checkin_location($emp(['allow_manual_location_change' => 1]), 'Paviljoen'), 'Hoofdgebouw', 'allowed to switch but no visible locations');
eq(pd_wifi_checkin_location($emp(['allow_manual_location_change' => 1, 'visible_locations' => '["ALL"]']), 'Paviljoen'), 'Paviljoen', 'allowed, all locations (json text)');
eq(pd_wifi_checkin_location($emp(['allow_manual_location_change' => 1, 'visible_locations' => ['ALL']]), 'Paviljoen'), 'Paviljoen', 'allowed, all locations (array)');
eq(pd_wifi_checkin_location($emp(['allow_manual_location_change' => 1, 'visible_locations' => '["Paviljoen"]']), 'Paviljoen'), 'Paviljoen', 'allowed for that location');
eq(pd_wifi_checkin_location($emp(['allow_manual_location_change' => 1, 'visible_locations' => '["Noord"]']), 'Paviljoen'), 'Hoofdgebouw', 'allowed for another location only');
// The form under Medewerkers stores location ids, not names (2.23.0)
eq(pd_wifi_checkin_location($emp(['allow_manual_location_change' => 1, 'visible_locations' => '[2,3]']), 'Paviljoen', 2), 'Paviljoen', 'allowed by location id');
eq(pd_wifi_checkin_location($emp(['allow_manual_location_change' => 1, 'visible_locations' => '["2"]']), 'Paviljoen', 2), 'Paviljoen', 'allowed by location id as text');
eq(pd_wifi_checkin_location($emp(['allow_manual_location_change' => 1, 'visible_locations' => '[3,4]']), 'Paviljoen', 2), 'Hoofdgebouw', 'ids of other locations only');
eq(pd_wifi_checkin_location($emp(['allow_manual_location_change' => 1, 'visible_locations' => '[2]']), 'Paviljoen'), 'Hoofdgebouw', 'id list without a known id: own location');
eq(pd_wifi_checkin_location($emp(['allow_manual_location_change' => 0, 'visible_locations' => '["ALL"]']), 'Paviljoen'), 'Hoofdgebouw', 'visible locations without the switch right');
eq(pd_wifi_checkin_location($emp(['allow_manual_location_change' => 1, 'visible_locations' => 'kapot']), 'Paviljoen'), 'Hoofdgebouw', 'broken json: own location');
eq(pd_wifi_checkin_location($emp(['home_locatie' => '', 'locatie' => 'Noord']), 'Paviljoen'), 'Noord', 'no home location: current location counts as own');
eq(pd_wifi_checkin_location($emp(['home_locatie' => '', 'locatie' => '']), 'Paviljoen'), 'Paviljoen', 'no location at all: wifi location');

// ── suggestion for the admin ─────────────────────────────────────────────
eq(pd_wifi_suggest_network('203.0.113.10'), '203.0.113.10', 'suggest ipv4 as is');
eq(pd_wifi_suggest_network('2001:db8:1:2:aaaa:bbbb:cccc:dddd'), '2001:db8:1:2::/64', 'suggest /64 for ipv6');
eq(pd_wifi_suggest_network(''), '', 'suggest nothing without ip');

echo ($failures ? "FAILED: $failures of $count checks\n" : "OK: $count wifi checks passed\n");
exit($failures ? 1 : 0);
