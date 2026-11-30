<?php
/**
 * infoscreen_devices.php
 * Upload naar: /includes/infoscreen_devices.php
 *
 * Screens as devices (2.11.0): a TV, stick or mini-PC opens scherm.php and shows a pairing
 * code; someone with the infoscreen right Schermen enters that code under Infoscherm ›
 * Schermen. The device then shows the infoscreen without a user account or password.
 *
 * The device keeps a random secret in an httpOnly cookie (only its SHA-256 is stored).
 * A pairing code is 6 characters, valid for 15 minutes, and only works once.
 * Unpairing deletes the row: the device shows a new code at its next refresh.
 */

const PD_DEV_COOKIE = 'pd_screen';
const PD_DEV_CODE_CHARS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no 0/O, 1/I
const PD_DEV_CODE_MINUTES = 15;
const PD_DEV_PENDING_PER_IP = 20;         // new codes per IP address per hour
const PD_DEV_ONLINE_MINUTES = 12;         // seen within this time = online (screens fetch every 2-5 minutes)

function pd_dev_schema(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS `infoscreen_devices` (
        `id`              int(11)      NOT NULL AUTO_INCREMENT,
        `name`            varchar(100) DEFAULT NULL,
        `token_hash`      char(64)     NOT NULL COMMENT 'SHA-256 van het geheim in de cookie van het scherm',
        `status`          varchar(10)  NOT NULL DEFAULT 'pending' COMMENT 'pending = wacht op koppelcode, active = gekoppeld',
        `pair_code`       varchar(8)   DEFAULT NULL,
        `pair_expires_at` datetime     DEFAULT NULL,
        `locations`       text         DEFAULT NULL COMMENT 'JSON-lijst van locaties, NULL = alle locaties',
        `brand`           varchar(100) DEFAULT NULL COMMENT 'NULL = automatisch, leeg = organisatie, anders een locatie',
        `parts`           text         DEFAULT NULL COMMENT 'JSON: birthdays/bhv on/off per scherm',
        `created_ip`      varchar(45)  DEFAULT NULL,
        `paired_by`       int(11)      DEFAULT NULL,
        `paired_at`       datetime     DEFAULT NULL,
        `last_seen_at`    datetime     DEFAULT NULL,
        `last_ip`         varchar(45)  DEFAULT NULL,
        `user_agent`      varchar(255) DEFAULT NULL,
        `created_at`      datetime     NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_token` (`token_hash`),
        KEY `idx_pair_code` (`pair_code`),
        KEY `idx_status` (`status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function pd_dev_new_code(): string
{
    $code = '';
    for ($i = 0; $i < 6; $i++) {
        $code .= PD_DEV_CODE_CHARS[random_int(0, strlen(PD_DEV_CODE_CHARS) - 1)];
    }
    return $code;
}

/** "abc 123", "ABC-123" → "ABC123" */
function pd_dev_clean_code(?string $code): string
{
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$code));
}

function pd_dev_format_code(string $code): string
{
    return substr($code, 0, 3) . '-' . substr($code, 3);
}

function pd_dev_token_from_cookie(): ?string
{
    $t = $_COOKIE[PD_DEV_COOKIE] ?? '';
    return is_string($t) && preg_match('/^[a-f0-9]{64}$/', $t) ? $t : null;
}

function pd_dev_set_cookie(string $token): void
{
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    setcookie(PD_DEV_COOKIE, $token, ['expires' => time() + 5 * 365 * 86400, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    $_COOKIE[PD_DEV_COOKIE] = $token;
}

/** The device row for this browser (any status), or null. */
function pd_dev_current(PDO $db): ?array
{
    $token = pd_dev_token_from_cookie();
    if ($token === null) return null;
    try {
        $stmt = $db->prepare("SELECT * FROM infoscreen_devices WHERE token_hash = ?");
        $stmt->execute([hash('sha256', $token)]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (\Throwable $e) {
        return null;
    }
}

/** The paired device for this browser, or null. */
function pd_dev_active(PDO $db): ?array
{
    $d = pd_dev_current($db);
    return $d && $d['status'] === 'active' ? $d : null;
}

/**
 * A new pairing code for this browser (scherm.php). Re-uses a still valid code.
 * Returns the device row, or throws RuntimeException when too many codes were asked.
 */
function pd_dev_start(PDO $db, string $ip, string $ua): array
{
    pd_dev_schema($db);
    $db->exec("DELETE FROM infoscreen_devices WHERE status = 'pending' AND pair_expires_at < NOW() - INTERVAL 1 DAY");
    $current = pd_dev_current($db);
    if ($current && $current['status'] === 'pending' && strtotime((string)$current['pair_expires_at']) > time()) {
        return $current;
    }
    $stmt = $db->prepare("SELECT COUNT(*) FROM infoscreen_devices WHERE created_ip = ? AND created_at > NOW() - INTERVAL 1 HOUR");
    $stmt->execute([$ip]);
    if ((int)$stmt->fetchColumn() >= PD_DEV_PENDING_PER_IP) {
        throw new RuntimeException('Te veel koppelcodes aangevraagd. Probeer het over een uur opnieuw.');
    }
    // A pending code: unique among the codes that are still valid
    do {
        $code = pd_dev_new_code();
        $stmt = $db->prepare("SELECT COUNT(*) FROM infoscreen_devices WHERE pair_code = ? AND status = 'pending'");
        $stmt->execute([$code]);
    } while ((int)$stmt->fetchColumn() > 0);

    $token = bin2hex(random_bytes(32));
    if ($current && $current['status'] === 'pending') {
        $db->prepare("UPDATE infoscreen_devices SET pair_code = ?, pair_expires_at = NOW() + INTERVAL " . PD_DEV_CODE_MINUTES . " MINUTE, token_hash = ? WHERE id = ?")
           ->execute([$code, hash('sha256', $token), $current['id']]);
    } else {
        $db->prepare("INSERT INTO infoscreen_devices (token_hash, status, pair_code, pair_expires_at, created_ip, user_agent)
                      VALUES (?, 'pending', ?, NOW() + INTERVAL " . PD_DEV_CODE_MINUTES . " MINUTE, ?, ?)")
           ->execute([hash('sha256', $token), $code, $ip, mb_substr($ua, 0, 255)]);
    }
    pd_dev_set_cookie($token);
    return pd_dev_current($db);
}

/**
 * Pair the device with this code. Returns the device id, or null when the code is unknown
 * or expired. $locationsJson: NULL = all locations.
 */
function pd_dev_pair(PDO $db, string $code, string $name, ?string $locationsJson, int $userId): ?int
{
    $code = pd_dev_clean_code($code);
    if (strlen($code) !== 6) return null;
    $stmt = $db->prepare("SELECT id FROM infoscreen_devices WHERE pair_code = ? AND status = 'pending' AND pair_expires_at >= NOW()");
    $stmt->execute([$code]);
    $id = $stmt->fetchColumn();
    if (!$id) return null;
    $db->prepare("UPDATE infoscreen_devices SET status = 'active', pair_code = NULL, pair_expires_at = NULL, name = ?, locations = ?,
                  paired_by = ?, paired_at = NOW() WHERE id = ? AND status = 'pending'")
       ->execute([mb_substr($name, 0, 100), $locationsJson, $userId ?: null, $id]);
    return (int)$id;
}

/** Remember when a device last fetched its data (at most once a minute). */
function pd_dev_touch(PDO $db, array $device, string $ip, string $ua): void
{
    if ($device['last_seen_at'] && strtotime($device['last_seen_at']) > time() - 60) return;
    $db->prepare("UPDATE infoscreen_devices SET last_seen_at = NOW(), last_ip = ?, user_agent = ? WHERE id = ?")
       ->execute([$ip, mb_substr($ua, 0, 255), $device['id']]);
}

/** All paired devices. */
function pd_dev_list(PDO $db): array
{
    try {
        return $db->query("SELECT * FROM infoscreen_devices WHERE status = 'active' ORDER BY name, id")->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return [];
    }
}

/** Is the device online (fetched recently)? */
function pd_dev_online(array $device): bool
{
    return $device['last_seen_at'] && strtotime($device['last_seen_at']) > time() - PD_DEV_ONLINE_MINUTES * 60;
}

/** A short description of the player, from its user agent. */
function pd_dev_player(?string $ua): string
{
    $ua = (string)$ua;
    $os = str_contains($ua, 'Android') ? (preg_match('/AFT|Fire TV|AFTM/i', $ua) ? 'Fire TV' : 'Android')
        : (str_contains($ua, 'CrOS') ? 'ChromeOS' : (str_contains($ua, 'Windows') ? 'Windows'
        : (preg_match('/Raspbian|armv7l|aarch64/i', $ua) ? 'Raspberry Pi' : (str_contains($ua, 'Linux') ? 'Linux'
        : (preg_match('/iPad|Macintosh/', $ua) ? 'Apple' : '')))));
    $br = str_contains($ua, 'Edg/') ? 'Edge' : (str_contains($ua, 'Firefox') ? 'Firefox' : (str_contains($ua, 'Chrome') ? 'Chrome'
        : (str_contains($ua, 'Safari') ? 'Safari' : '')));
    return trim($os . ($os && $br ? ' · ' : '') . $br);
}

/** What a device shows: [locations, per-screen overrides, huisstijl choice, playlist] for pd_infoscreen_screen_data(). */
function pd_dev_screen_args(array $device): array
{
    $parts = json_decode((string)($device['parts'] ?? ''), true);
    $overrides = pd_infoscreen_screen_overrides(json_encode(['infoscreenParts' => is_array($parts) ? $parts : []]));
    $brand = $device['brand'] ?? null;
    return [pd_infoscreen_locs($device['locations'] ?? null), $overrides, $brand === null ? null : (string)$brand,
        !empty($device['playlist_id']) ? (int)$device['playlist_id'] : null];
}
