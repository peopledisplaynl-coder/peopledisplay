<?php
/**
 * media.php
 * Upload naar: /includes/media.php
 *
 * Media management (2.12.0): one overview of every uploaded file, where it is used,
 * storage per location with a limit, and removing files that nothing uses any more.
 *
 * Files stay where they always were (uploads/infoscreen, uploads/profiles, images/emp_*);
 * the table `media` only adds who uploaded a file and for which locations. Files that
 * were uploaded before 2.12.0 are registered by pd_media_sync() on first use.
 * Whether a file is used is always worked out live from the tables that point at it,
 * so the overview can never say "unused" for a file that a message or employee still shows.
 */

require_once __DIR__ . '/infoscreen.php';

const PD_MEDIA_DEFAULT_QUOTA_MB = 1024;      // per location, changeable by the SuperAdmin
const PD_MEDIA_MAX_SIDE = 1920;              // infoscreen images are scaled down to this
const PD_MEDIA_UNUSED_GRACE = 600;           // seconds: a fresh upload is never offered for removal

/** Kinds of media: key => [label, counts towards the location quota] */
const PD_MEDIA_KINDS = [
    'image'    => ['Afbeelding', true],
    'logo'     => ['Logo', true],
    'video'    => ['Video', true],
    'profile'  => ['Profielfoto', false],
    'employee' => ['Medewerkersfoto', false],
];

function pd_media_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $db->exec("CREATE TABLE IF NOT EXISTS `media` (
        `id`            int(11)      NOT NULL AUTO_INCREMENT,
        `path`          varchar(255) NOT NULL COMMENT 'relative to the app root, e.g. uploads/infoscreen/bericht_x.jpg',
        `kind`          varchar(20)  NOT NULL DEFAULT 'image',
        `bytes`         bigint       NOT NULL DEFAULT 0,
        `locations`     text         DEFAULT NULL COMMENT 'JSON list at upload, NULL = organisation / all locations',
        `original_name` varchar(255) DEFAULT NULL,
        `uploaded_by`   int(11)      DEFAULT NULL,
        `created_at`    datetime     NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_path` (`path`),
        KEY `idx_kind` (`kind`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS `media_quotas` (
        `location_name` varchar(100) NOT NULL COMMENT '* = default for every location, empty = organisation',
        `quota_mb`      int(11)      NOT NULL,
        PRIMARY KEY (`location_name`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $done = true;
}

// ─────────────────────────────────────────────────────────────────────────────
// Paths
// ─────────────────────────────────────────────────────────────────────────────

/** Kind of a stored file from its path, or null when the path is not a media file. */
function pd_media_kind(string $path): ?string
{
    if (str_contains($path, '..') || str_contains($path, '\\')) return null;
    if (preg_match('~^uploads/infoscreen/logo_[^/]+$~', $path)) return 'logo';
    if (preg_match('~^uploads/infoscreen/[^/]+\.(jpe?g|png|gif|webp)$~i', $path)) return 'image';
    if (preg_match('~^uploads/media/[^/]+\.(mp4|webm)$~i', $path)) return 'video';
    if (preg_match('~^uploads/profiles/[^/]+\.(jpe?g|png|gif|webp)$~i', $path)) return 'profile';
    if (preg_match('~^images/emp_[^/]+\.(jpe?g|png|gif|webp)$~i', $path)) return 'employee';
    return null;
}

/**
 * The stored file a reference points at (an image path, '/uploads/…', a full URL of this
 * or an old domain, or a bare employee photo name), or null for anything else.
 */
function pd_media_ref(?string $ref): ?string
{
    $ref = trim((string)$ref);
    if ($ref === '') return null;
    $path = $ref;
    if (preg_match('~^https?://~i', $ref)) {
        $path = (string)parse_url($ref, PHP_URL_PATH);
    }
    $path = rawurldecode($path);
    if (preg_match('~(?:^|/)((?:uploads/(?:infoscreen|profiles|media)|images)/[^/?#]+)$~', $path, $m)) {
        return pd_media_kind($m[1]) !== null ? $m[1] : null;
    }
    // A bare name: the check-in screen shows it from images/ (app.js BASE_PHOTO_URL)
    if (!preg_match('~^https?://~i', $ref) && preg_match('~^emp_[^/]+$~', basename($path))) {
        return 'images/' . basename($path);
    }
    return null;
}

/** All media files on disk: path => [bytes, mtime]. */
function pd_media_disk(string $appRoot): array
{
    $root = rtrim($appRoot, '/');
    $out = [];
    foreach (['uploads/infoscreen', 'uploads/profiles', 'uploads/media', 'images'] as $dir) {
        foreach (glob($root . '/' . $dir . '/*', GLOB_NOSORT) ?: [] as $file) {
            $path = $dir . '/' . basename($file);
            if (!is_file($file) || pd_media_kind($path) === null) continue;
            $out[$path] = ['bytes' => (int)filesize($file), 'mtime' => (int)filemtime($file)];
        }
    }
    return $out;
}

// ─────────────────────────────────────────────────────────────────────────────
// Where a file is used
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Every place that shows a stored file: path => list of
 * ['what' => text, 'locs' => list|null (null = all locations), 'url' => link or null, 'note' => text].
 */
function pd_media_usage(PDO $db): array
{
    $use = [];
    $add = function (?string $ref, string $what, ?array $locs, ?string $url, string $note = '') use (&$use) {
        $path = pd_media_ref($ref);
        if ($path !== null) $use[$path][] = ['what' => $what, 'locs' => $locs, 'url' => $url, 'note' => $note];
    };
    try {
        foreach ($db->query("SELECT id, title, image_path, locations, active, ends_at FROM infoscreen_messages WHERE image_path IS NOT NULL AND image_path <> ''") as $m) {
            $locs = pd_infoscreen_locs($m['locations']);
            $note = !(int)$m['active'] ? 'uitgezet' : ($m['ends_at'] && strtotime($m['ends_at']) < time() ? 'verlopen' : '');
            $add($m['image_path'], 'Bericht „' . $m['title'] . '"', $locs ?: null, 'infoscreen_manage.php?tab=berichten&edit=' . (int)$m['id'], $note);
        }
    } catch (\Throwable $e) {
        // infoscreen tables not created yet
    }
    try {
        // Uploaded videos (2.13.0); a separate query, so images still count before the column exists
        foreach ($db->query("SELECT id, title, video_url, locations, active, ends_at FROM infoscreen_messages WHERE video_url LIKE 'uploads/media/%'") as $m) {
            $locs = pd_infoscreen_locs($m['locations']);
            $note = !(int)$m['active'] ? 'uitgezet' : ($m['ends_at'] && strtotime($m['ends_at']) < time() ? 'verlopen' : '');
            $add($m['video_url'], 'Video „' . $m['title'] . '"', $locs ?: null, 'infoscreen_manage.php?tab=berichten&edit=' . (int)$m['id'], $note);
        }
    } catch (\Throwable $e) {
    }
    try {
        // Photo reports (2.16.0)
        foreach ($db->query("SELECT id, title, gallery, locations, active, ends_at FROM infoscreen_messages WHERE gallery IS NOT NULL AND gallery <> ''") as $m) {
            $locs = pd_infoscreen_locs($m['locations']);
            $note = !(int)$m['active'] ? 'uitgezet' : ($m['ends_at'] && strtotime($m['ends_at']) < time() ? 'verlopen' : '');
            foreach (pd_infoscreen_gallery($m['gallery']) as $photo) {
                $add($photo, 'Fotoreportage „' . $m['title'] . '"', $locs ?: null, 'infoscreen_manage.php?tab=berichten&edit=' . (int)$m['id'], $note);
            }
        }
    } catch (\Throwable $e) {
    }
    try {
        // News pictures are normally on the news site; only a picture on this server counts
        foreach ($db->query("SELECT title, image_url FROM infoscreen_items WHERE image_url LIKE '%/uploads/%'") as $n) {
            $add($n['image_url'], 'Nieuwsbericht „' . $n['title'] . '"', null, 'infoscreen_manage.php?tab=nieuws');
        }
    } catch (\Throwable $e) {
    }
    try {
        foreach ($db->query("SELECT location_name, logo_path FROM infoscreen_branding WHERE logo_path IS NOT NULL AND logo_path <> ''") as $b) {
            $loc = (string)$b['location_name'];
            $add($b['logo_path'], $loc === '' ? 'Logo van de organisatie' : 'Logo van ' . $loc, $loc === '' ? null : [$loc],
                'infoscreen_manage.php?tab=huisstijl&loc=' . rawurlencode($loc));
        }
    } catch (\Throwable $e) {
    }
    foreach ($db->query("SELECT id, username, display_name, profile_photo FROM users WHERE deleted_at IS NULL AND profile_photo IS NOT NULL AND profile_photo <> ''") as $u) {
        $add($u['profile_photo'], 'Profielfoto van ' . ($u['display_name'] ?: $u['username']), null, null);
    }
    foreach ($db->query("SELECT id, naam, foto_url, actief, COALESCE(home_locatie, locatie) AS loc FROM employees WHERE foto_url IS NOT NULL AND foto_url <> ''") as $e) {
        $add($e['foto_url'], 'Foto van ' . $e['naam'], $e['loc'] ? [(string)$e['loc']] : null, 'employees_manage.php',
            (int)$e['actief'] ? '' : 'medewerker verwijderd (te herstellen)');
    }
    return $use;
}

// ─────────────────────────────────────────────────────────────────────────────
// Library
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Bring the table in line with the disk: register files that are not in it yet (from before
 * 2.12.0, or put there by FTP), forget rows whose file is gone, keep sizes current.
 */
function pd_media_sync(PDO $db, string $appRoot, ?array $disk = null, ?array $usage = null): void
{
    pd_media_schema($db);
    $disk ??= pd_media_disk($appRoot);
    $rows = $db->query("SELECT id, path, bytes FROM media")->fetchAll(PDO::FETCH_ASSOC);
    $known = [];
    foreach ($rows as $r) {
        if (!isset($disk[$r['path']])) {
            $db->prepare("DELETE FROM media WHERE id = ?")->execute([$r['id']]);
            continue;
        }
        $known[$r['path']] = true;
        if ((int)$r['bytes'] !== $disk[$r['path']]['bytes']) {
            $db->prepare("UPDATE media SET bytes = ? WHERE id = ?")->execute([$disk[$r['path']]['bytes'], $r['id']]);
        }
    }
    $missing = array_diff_key($disk, $known);
    if (!$missing) return;
    $usage ??= pd_media_usage($db);
    $ins = $db->prepare("INSERT IGNORE INTO media (path, kind, bytes, locations, created_at) VALUES (?, ?, ?, ?, ?)");
    foreach ($missing as $path => $f) {
        $locs = null;
        foreach ($usage[$path] ?? [] as $u) {
            if ($u['locs'] === null) { $locs = null; break; }
            $locs = array_merge($locs ?? [], $u['locs']);
        }
        $ins->execute([$path, pd_media_kind($path), $f['bytes'], $locs ? pd_infoscreen_locs_json($locs) : null, date('Y-m-d H:i:s', $f['mtime'])]);
    }
}

/** Register a file that was just stored. */
function pd_media_register(PDO $db, string $appRoot, string $path, ?string $locationsJson, int $userId, string $originalName = ''): void
{
    try {
        pd_media_schema($db);
        $kind = pd_media_kind($path);
        if ($kind === null) return;
        $bytes = (int)@filesize(rtrim($appRoot, '/') . '/' . $path);
        $db->prepare("INSERT INTO media (path, kind, bytes, locations, original_name, uploaded_by) VALUES (?, ?, ?, ?, ?, ?)
                      ON DUPLICATE KEY UPDATE bytes = VALUES(bytes), locations = VALUES(locations), original_name = VALUES(original_name), uploaded_by = VALUES(uploaded_by)")
           ->execute([$path, $kind, $bytes, $locationsJson, mb_substr($originalName, 0, 255) ?: null, $userId ?: null]);
    } catch (\Throwable $e) {
        error_log('media register: ' . $e->getMessage()); // never block an upload on the overview
    }
}

/**
 * Locations a file counts for: those of the places that use it, otherwise those it was uploaded for.
 * '' = organisation (a file for all locations).
 */
function pd_media_buckets(array $item): array
{
    if ($item['usage']) {
        $b = [];
        foreach ($item['usage'] as $u) {
            foreach ($u['locs'] ?? [''] as $l) $b[$l] = true;
        }
        return array_keys($b);
    }
    $locs = pd_infoscreen_locs($item['locations'] ?? null);
    return $locs ?: [''];
}

/** Every media file with its usage. Sorted newest first. */
function pd_media_items(PDO $db, string $appRoot): array
{
    pd_media_schema($db);
    $disk = pd_media_disk($appRoot);
    $usage = pd_media_usage($db);
    pd_media_sync($db, $appRoot, $disk, $usage);
    $items = [];
    foreach ($db->query("SELECT m.*, COALESCE(u.display_name, u.username) AS uploader FROM media m
                         LEFT JOIN users u ON u.id = m.uploaded_by ORDER BY m.created_at DESC, m.id DESC")->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $m['usage'] = $usage[$m['path']] ?? [];
        $m['used'] = (bool)$m['usage'];
        $m['buckets'] = pd_media_buckets($m);
        $m['counts'] = PD_MEDIA_KINDS[$m['kind']][1] ?? false;
        $m['removable'] = !$m['used'] && strtotime($m['created_at']) < time() - PD_MEDIA_UNUSED_GRACE;
        $items[] = $m;
    }
    return $items;
}

// ─────────────────────────────────────────────────────────────────────────────
// Storage limit
// ─────────────────────────────────────────────────────────────────────────────

/** Limits in MB: ['*' => default, '' => organisation, 'Locatie' => …] (only rows that were set). */
function pd_media_quotas(PDO $db): array
{
    pd_media_schema($db);
    $out = [];
    foreach ($db->query("SELECT location_name, quota_mb FROM media_quotas") as $r) $out[(string)$r['location_name']] = (int)$r['quota_mb'];
    return $out;
}

function pd_media_limit_mb(array $quotas, string $bucket): int
{
    return $quotas[$bucket] ?? ($quotas['*'] ?? PD_MEDIA_DEFAULT_QUOTA_MB);
}

/** Bytes used per location ('' = organisation), only media that count towards the limit. */
function pd_media_used(array $items): array
{
    $used = [];
    foreach ($items as $i) {
        if (!$i['counts']) continue;
        foreach ($i['buckets'] as $b) $used[$b] = ($used[$b] ?? 0) + (int)$i['bytes'];
    }
    return $used;
}

/**
 * Refuse an upload of $bytes for these locations (JSON list, null = organisation) when it
 * does not fit. Throws RuntimeException with a message for the user.
 */
function pd_media_check_quota(PDO $db, string $appRoot, ?string $locationsJson, int $bytes): void
{
    $items = pd_media_items($db, $appRoot);
    $used = pd_media_used($items);
    $quotas = pd_media_quotas($db);
    foreach (pd_infoscreen_locs($locationsJson) ?: [''] as $b) {
        $limit = pd_media_limit_mb($quotas, $b) * 1048576;
        if (($used[$b] ?? 0) + $bytes > $limit) {
            throw new RuntimeException('Er is niet genoeg opslag voor dit bestand (' . pd_media_size($bytes) . ') bij '
                . ($b === '' ? 'de organisatie' : $b) . ': ' . pd_media_size($used[$b] ?? 0) . ' van ' . pd_media_size($limit)
                . ' is in gebruik. Verwijder ongebruikte media bij 🖼️ Media of vraag de beheerder om meer ruimte.');
        }
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// Who may see what
// ─────────────────────────────────────────────────────────────────────────────

/**
 * What this user may manage, or null for nothing:
 * infoscreen media within their infoscreen locations (right Berichten or Huisstijl),
 * staff photos (admins and employee managers), profile photos (admins and user managers),
 * and the limits (SuperAdmin).
 */
function pd_media_scope(PDO $db, int $userId): ?array
{
    $st = $db->prepare("SELECT role FROM users WHERE id = ? AND deleted_at IS NULL");
    $st->execute([$userId]);
    $role = (string)$st->fetchColumn();
    $is = pd_infoscreen_scope($db, $userId);
    $infoscreen = $is && (!empty($is['rights']['messages']) || !empty($is['rights']['branding']));
    $scope = [
        'role'       => $role,
        'infoscreen' => $infoscreen,
        'all'        => $infoscreen && $is['all'],
        'locations'  => $infoscreen ? $is['locations'] : [],
        'employee'   => in_array($role, ['admin', 'superadmin', 'employee_manager'], true),
        'profile'    => in_array($role, ['admin', 'superadmin', 'user_manager'], true),
        'settings'   => $role === 'superadmin',
    ];
    return $scope['infoscreen'] || $scope['employee'] || $scope['profile'] ? $scope : null;
}

function pd_media_visible(array $scope, array $item): bool
{
    if ($item['kind'] === 'employee') return $scope['employee'];
    if ($item['kind'] === 'profile') return $scope['profile'];
    if (!$scope['infoscreen']) return false;
    if ($scope['all']) return true;
    return !in_array('', $item['buckets'], true) && !array_diff($item['buckets'], $scope['locations']);
}

/** Delete one unused file. Returns false when it is used, too new, or not a media file. */
function pd_media_delete(PDO $db, string $appRoot, array $item): bool
{
    if (!$item['removable'] || pd_media_kind((string)$item['path']) === null) return false;
    // Check again right before deleting: something may have started using it
    if (isset(pd_media_usage($db)[$item['path']])) return false;
    $file = rtrim($appRoot, '/') . '/' . $item['path'];
    if (is_file($file) && !@unlink($file)) return false;
    $db->prepare("DELETE FROM media WHERE path = ?")->execute([$item['path']]);
    return true;
}

/** Delete a stored file right away when nothing uses it any more (old photo replaced, etc.). */
function pd_media_forget(PDO $db, string $appRoot, ?string $ref): void
{
    $path = pd_media_ref($ref);
    if ($path === null) return;
    try {
        if (isset(pd_media_usage($db)[$path])) return;
        @unlink(rtrim($appRoot, '/') . '/' . $path);
        pd_media_schema($db);
        $db->prepare("DELETE FROM media WHERE path = ?")->execute([$path]);
    } catch (\Throwable $e) {
        error_log('media forget: ' . $e->getMessage());
    }
}

/** Keep media pointing at a renamed location (called via pd_infoscreen_rename_location). */
function pd_media_rename_location(PDO $db, string $old, string $new): void
{
    pd_media_schema($db);
    $upd = $db->prepare("UPDATE media SET locations = ? WHERE id = ?");
    foreach ($db->query("SELECT id, locations FROM media WHERE locations IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $list = pd_infoscreen_locs($r['locations']);
        if (in_array($old, $list, true)) {
            $upd->execute([pd_infoscreen_locs_json(array_map(fn($l) => $l === $old ? $new : $l, $list)), $r['id']]);
        }
    }
    $db->prepare("UPDATE IGNORE media_quotas SET location_name = ? WHERE location_name = ?")->execute([$new, $old]);
}

// ─────────────────────────────────────────────────────────────────────────────
// Images
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Make an uploaded image smaller in place: at most $maxSide pixels, JPEG at quality 85.
 * GIFs are left alone (they may be animated). Without GD nothing happens.
 * Keeps the original when the result would be larger.
 */
function pd_media_shrink(string $file, int $maxSide = PD_MEDIA_MAX_SIDE): void
{
    if (!function_exists('imagecreatetruecolor')) return;
    $info = @getimagesize($file);
    if (!$info) return;
    [$w, $h, $type] = $info;
    if (!in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) return;
    $size = (int)filesize($file);
    if (max($w, $h) <= $maxSide && $size <= 1048576) return;
    if ($w * $h > 40000000) return; // too large to decode safely on shared hosting

    $src = match ($type) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($file),
        IMAGETYPE_PNG  => @imagecreatefrompng($file),
        IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file) : false,
    };
    if (!$src) return;
    // Photos from a phone: turn them the right way up
    if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $o = (int)((@exif_read_data($file) ?: [])['Orientation'] ?? 1);
        $rot = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
        if ($rot) {
            $r = imagerotate($src, $rot, 0);
            if ($r) { imagedestroy($src); $src = $r; [$w, $h] = [imagesx($src), imagesy($src)]; }
        }
    }
    $scale = min(1, $maxSide / max($w, $h));
    $nw = max(1, (int)round($w * $scale));
    $nh = max(1, (int)round($h * $scale));
    $dst = imagecreatetruecolor($nw, $nh);
    if ($type !== IMAGETYPE_JPEG) {
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
    }
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    $tmp = $file . '.shrink';
    $ok = match ($type) {
        IMAGETYPE_JPEG => imagejpeg($dst, $tmp, 85),
        IMAGETYPE_PNG  => imagepng($dst, $tmp, 9),
        IMAGETYPE_WEBP => function_exists('imagewebp') && imagewebp($dst, $tmp, 85),
    };
    imagedestroy($src);
    imagedestroy($dst);
    clearstatcache(true, $file);
    if ($ok && is_file($tmp) && (filesize($tmp) < $size || max($w, $h) > $maxSide)) {
        @rename($tmp, $file);
    }
    @unlink($tmp);
    clearstatcache(true, $file);
}

function pd_media_size(int $bytes): string
{
    if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 1, ',', '.') . ' GB';
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
    return $bytes <= 0 ? '0 kB' : max(1, (int)round($bytes / 1024)) . ' kB';
}

/** The largest upload PHP accepts on this server, in bytes. */
/** post_max_size in bytes: what one form may send in total (several photos at once, 2.16.0); 0 = no limit */
function pd_media_php_post_limit(): int
{
    $v = trim((string)ini_get('post_max_size'));
    $n = (int)$v;
    return match (strtolower(substr($v, -1))) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n };
}

function pd_media_php_limit(): int
{
    $toBytes = function (string $v): int {
        $v = trim($v);
        $n = (int)$v;
        return match (strtolower(substr($v, -1))) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n };
    };
    $a = $toBytes((string)ini_get('upload_max_filesize'));
    $b = $toBytes((string)ini_get('post_max_size'));
    return min($a ?: PHP_INT_MAX, $b ?: PHP_INT_MAX);
}
