<?php
// tests/audit_test.php
// Tests for the parts of the audit log and the online-users tracker that need no database:
// browser/device detection from the user agent and the text shortening of audit values.
// Run: php tests/audit_test.php  (also part of npm test)

declare(strict_types=1);

require __DIR__ . '/../includes/audit_helper.php';
require __DIR__ . '/../includes/session_tracker.php';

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

// ── browser ──────────────────────────────────────────────────────────────
$ua = [
    'chrome'  => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
    'edge'    => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36 Edg/126.0.0.0',
    'firefox' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:127.0) Gecko/20100101 Firefox/127.0',
    'safari'  => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15',
    'iphone'  => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1',
    'ipad'    => 'Mozilla/5.0 (iPad; CPU OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1',
    'a_phone' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Mobile Safari/537.36',
    'a_tab'   => 'Mozilla/5.0 (Linux; Android 14; SM-X710) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
    'opera'   => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36 OPR/111.0.0.0',
    'ios_chrome' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/126.0.6478.153 Mobile/15E148 Safari/604.1',
];
eq(SessionTracker::parseBrowser($ua['chrome']), 'Chrome', 'chrome');
eq(SessionTracker::parseBrowser($ua['edge']), 'Edge', 'edge is not reported as chrome');
eq(SessionTracker::parseBrowser($ua['firefox']), 'Firefox', 'firefox');
eq(SessionTracker::parseBrowser($ua['safari']), 'Safari', 'safari');
eq(SessionTracker::parseBrowser($ua['iphone']), 'Safari', 'iphone safari');
eq(SessionTracker::parseBrowser($ua['opera']), 'Opera', 'opera is not reported as chrome');
eq(SessionTracker::parseBrowser($ua['ios_chrome']), 'Chrome', 'chrome on ios');
eq(SessionTracker::parseBrowser(''), 'Unknown', 'empty user agent');
eq(SessionTracker::parseBrowser('curl/8.0'), 'Unknown', 'other client');

// ── device ───────────────────────────────────────────────────────────────
eq(SessionTracker::parseDevice($ua['chrome']), 'Desktop', 'desktop');
eq(SessionTracker::parseDevice($ua['iphone']), 'Mobile', 'iphone');
eq(SessionTracker::parseDevice($ua['ipad']), 'Tablet', 'ipad says Mobile too, but is a tablet');
eq(SessionTracker::parseDevice($ua['a_phone']), 'Mobile', 'android phone');
eq(SessionTracker::parseDevice($ua['a_tab']), 'Tablet', 'android tablet (no Mobile in the user agent)');
eq(SessionTracker::parseDevice(''), 'Desktop', 'empty user agent');

// ── audit values ─────────────────────────────────────────────────────────
eq(pd_audit_text(null), null, 'null stays null');
eq(pd_audit_text(true), '1', 'true');
eq(pd_audit_text(false), '0', 'false');
eq(pd_audit_text(5), '5', 'number');
eq(pd_audit_text(['ALL']), '["ALL"]', 'array as json');
eq(mb_strlen((string)pd_audit_text(str_repeat('é', 800))), 500, 'long text is cut to 500 characters');
eq(pd_audit_text(str_repeat('a', 500)), str_repeat('a', 500), '500 characters stay as they are');

// ── retention numbers ────────────────────────────────────────────────────
eq(PD_AUDIT_KEEP_STATUS_DAYS, 90, 'status changes are kept 90 days');
eq(PD_AUDIT_KEEP_OTHER_DAYS, 730, 'other changes are kept 2 years');
eq(PD_SESSIONS_KEEP_DAYS, 30, 'sessions are kept 30 days');

echo ($failures ? "FAILED: $failures of $count checks\n" : "OK: $count audit checks passed\n");
exit($failures ? 1 : 0);
