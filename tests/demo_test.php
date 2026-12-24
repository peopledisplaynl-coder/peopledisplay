<?php
// tests/demo_test.php
// Tests for the demo mode (includes/demo_mode.php): no database needed.
// Run: php tests/demo_test.php  (also part of npm test)

declare(strict_types=1);

require __DIR__ . '/../includes/demo_mode.php';

$failures = 0;
function check(bool $ok, string $what): void
{
    global $failures;
    if (!$ok) {
        $failures++;
        fwrite(STDERR, "FAIL: $what\n");
    }
}

// Not defined → nothing is blocked and nothing is masked (a normal installation).
check(!pd_demo_mode(), 'demo mode is off when PD_DEMO_MODE is not defined');
check(pd_demo_ip('203.0.113.7') === '203.0.113.7', 'IP address is left alone outside the demo');
pd_demo_gate();   // must not exit
check(true, 'gate does nothing outside the demo');

define('PD_DEMO_MODE', true);
check(pd_demo_mode(), 'demo mode is on when PD_DEMO_MODE is true');

$rules = pd_demo_rules();
// Every "all" and "post" rule is blocked for the right method, with a message.
foreach ($rules['all'] as $script => $msg) {
    check(pd_demo_decide($script, 'GET', [], []) === $msg, "$script blocked for GET");
    check(pd_demo_decide($script, 'POST', [], []) === $msg, "$script blocked for POST");
}
foreach ($rules['post'] as $script => $msg) {
    check(pd_demo_decide($script, 'GET', [], []) === null, "$script may be viewed (GET)");
    check(pd_demo_decide($script, 'POST', [], []) === $msg, "$script blocked for POST");
}

// Actions on the infoscreen page.
foreach ($rules['actions']['admin/infoscreen_manage.php']['actions'] as $action) {
    check(pd_demo_decide('admin/infoscreen_manage.php', 'POST', ['action' => $action], []) !== null, "infoscreen action $action blocked");
    check(pd_demo_decide('admin/infoscreen_manage.php', 'GET', ['action' => $action], []) === null, "infoscreen action $action: GET is fine");
}
foreach (['save_message', 'save_playlist', 'toggle_message', 'delete_message', 'save_brand', 'save_screens'] as $action) {
    check(pd_demo_decide('admin/infoscreen_manage.php', 'POST', ['action' => $action], []) === null, "infoscreen action $action is allowed");
}

// Normal work stays possible.
foreach (['admin/employees_manage.php', 'admin/locations_manage.php', 'frontpage.php', 'admin/api/bulk_actions_api.php', 'admin/dashboard.php'] as $script) {
    check(pd_demo_decide($script, 'POST', ['action' => 'save'], []) === null, "$script is allowed");
}

// Uploads: any picked file is refused, except the CSV import; an empty file field is not an upload.
$file = ['photo' => ['name' => 'foto.jpg', 'tmp_name' => '/tmp/x', 'error' => 0, 'size' => 3]];
$none = ['photo' => ['name' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0]];
$multi = ['photos' => ['name' => ['', 'b.jpg'], 'tmp_name' => ['', '/tmp/y'], 'error' => [4, 0], 'size' => [0, 5]]];
check(pd_demo_decide('admin/api/upload_employee_photo.php', 'POST', [], $file) === $rules['files_message'], 'photo upload blocked');
check(pd_demo_decide('admin/media_manage.php', 'POST', [], $file) === $rules['files_message'], 'media upload blocked');
check(pd_demo_decide('admin/api/upload_employee_photo.php', 'POST', [], $none) === null, 'empty file field is no upload');
check(pd_demo_decide('admin/infoscreen_manage.php', 'POST', ['action' => 'save_message'], $multi) === $rules['files_message'], 'multi-file upload blocked');
foreach ($rules['files_ok'] as $script) {
    check(pd_demo_decide($script, 'POST', [], $file) === null, "$script may receive a file");
}

// IP addresses are masked for other visitors' privacy.
check(pd_demo_ip('203.0.113.7') === '203.0.x.x', 'IPv4 masked');
check(pd_demo_ip('2001:db8:85a3::8a2e:370:7334') === '2001:db8:…', 'IPv6 masked');
check(pd_demo_ip('') === '', 'empty IP stays empty');
check(pd_demo_ip(null) === '', 'null IP becomes empty');

// Banner.
$page = pd_demo_inject_banner('<html><body><p>x</p></body></html>', 'admin/dashboard.php');
check(substr_count($page, 'pd-demo-bar') === 1, 'banner added once');
check(strpos($page, 'href="../demo_start.php"') !== false, 'banner link is relative to the page');
check(strpos($page, '</div></body>') !== false, 'banner sits before </body>');
check(pd_demo_inject_banner('{"a":1}', 'x.php') === '{"a":1}', 'non-HTML is left alone');

if ($failures > 0) {
    fwrite(STDERR, "$failures check(s) failed\n");
    exit(1);
}
echo "demo_test: ok\n";
