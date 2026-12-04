<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * infoscreen.php
 * Upload naar: /includes/infoscreen.php
 *
 * Infoscreen module (2.4.0): own messages, news feeds (RSS/Atom) and weather on a
 * display, as an alternative to (or next to) the Google Slides presentation.
 *
 * - Schema: pd_infoscreen_ensure_schema() — called from migrations.php and from the
 *   infoscreen pages themselves, so a screen works before an admin has visited.
 * - Fetching: pd_infoscreen_refresh() — from cron/cron_infoscreen.php, cron_endpoint.php
 *   or lazily after a screen request. One fetch at a time (MySQL named lock).
 * - Weather providers: MET Norway (free, also for commercial use, CC BY 4.0; the
 *   default since 2.17.0), Buienradar and Open-Meteo (both free for non-commercial
 *   use only). The admin page shows their terms and the screen always shows the source. News images are hot-linked, never copied to this server.
 */

if (defined('PD_INFOSCREEN_LOADED')) {
    return;
}
define('PD_INFOSCREEN_LOADED', true);

require_once __DIR__ . '/infoscreen_branding.php';
require_once __DIR__ . '/infoscreen_rights.php';
require_once __DIR__ . '/infoscreen_devices.php';
require_once __DIR__ . '/edition.php';
require_once __DIR__ . '/media.php';

const PD_IS_MODES = ['slides', 'infoscreen', 'combined'];
// Message colours: fixed colours plus the two huisstijl colours (2.9.0)
const PD_IS_MESSAGE_COLORS = [
    'huisstijl' => ['Huisstijl', null], 'accent' => ['Accent', null],
    'blauw' => ['Blauw', '#1d4ed8'], 'groen' => ['Groen', '#15803d'], 'oranje' => ['Oranje', '#ea7a12'],
    'rood' => ['Rood', '#dc2626'], 'paars' => ['Paars', '#7c3aed'], 'grijs' => ['Grijs', '#475569'],
];
// Image in a message (2.9.0): where, how and how large
const PD_IS_IMAGE_LAYOUTS = ['left' => 'Links', 'right' => 'Rechts', 'top' => 'Boven', 'full' => 'Hele dia (tekst eroverheen)'];
const PD_IS_IMAGE_FITS = ['cover' => 'Vullen (randen kunnen wegvallen)', 'contain' => 'Helemaal tonen (niets wordt afgesneden)'];
const PD_IS_FETCH_MINUTES = 15;          // minimum minutes between fetches per source
/** MET Norway (2.17.0): its terms ask for at most one request per place every 3 hours outside the Nordic region */
const PD_IS_MET_FETCH_MINUTES = 180;
const PD_IS_ITEMS_KEEP = 40;             // news items kept per source
const PD_IS_HTTP_TIMEOUT = 8;            // seconds per request
const PD_IS_MAX_BYTES = 3 * 1024 * 1024; // max download size per request
const PD_IS_UPLOAD_DIR = 'uploads/infoscreen';
// 2.13.0: kinds of slides, short videos, a weekly schedule
const PD_IS_KINDS = ['message' => '📝 Bericht', 'poster' => '🖼️ Poster', 'video' => '🎬 Video', 'gallery' => '📸 Fotoreportage'];
/** Photo report (2.16.0): at most this many photos, each this many seconds by default */
const PD_IS_GALLERY_MAX = 20;
const PD_IS_GALLERY_SECONDS = 6;
/** Kinds that can fill the whole screen instead of the slide area (2.16.0) */
const PD_IS_FULL_KINDS = ['poster', 'video', 'gallery'];
const PD_IS_VIDEO_DIR = 'uploads/media';
const PD_IS_VIDEO_MAX_MB = 50;
const PD_IS_VIDEO_DEFAULT_SECONDS = 60;  // a YouTube or Vimeo video: how long it stays (its length is not known)
const PD_IS_DAYS = [1 => 'ma', 2 => 'di', 3 => 'wo', 4 => 'do', 5 => 'vr', 6 => 'za', 7 => 'zo'];

const PD_IS_WEATHER_PROVIDERS = [
    'met-norway' => [
        'label'       => 'MET Norway (Yr)',
        'attribution' => 'Weergegevens: MET Norway (CC BY 4.0)',
        'terms'       => 'Gratis, ook voor commercieel gebruik, met bronvermelding (staat altijd op het scherm). Aanbevolen.',
        'terms_url'   => 'https://api.met.no/doc/TermsOfService',
    ],
    'buienradar' => [
        'label'       => 'Buienradar',
        'attribution' => 'Weergegevens: Buienradar.nl',
        'terms'       => 'Gratis voor niet-commercieel gebruik, met bronvermelding (staat altijd op het scherm). Voor commercieel gebruik is toestemming van Buienradar nodig.',
        'terms_url'   => 'https://www.buienradar.nl/overbuienradar/gratis-weerdata',
    ],
    'open-meteo' => [
        'label'       => 'Open-Meteo',
        'attribution' => 'Weergegevens: Open-Meteo.com (CC BY 4.0)',
        'terms'       => 'Gratis voor niet-commercieel gebruik (tot 10.000 verzoeken per dag), met bronvermelding. Voor commercieel gebruik is een abonnement nodig.',
        'terms_url'   => 'https://open-meteo.com/en/terms',
    ],
];

const PD_IS_DEFAULT_SETTINGS = [
    'title'          => '',      // header text; empty = no title
    'slide_seconds'  => '12',    // default time per slide
    'slide_order'    => 'continue', // continue (where the screen stopped) | random (2.10.1)
    'news_slides'    => '1',     // show news items with an image as full slides
    'news_slide_max' => '4',     // max news slides per round
    'weather_slide'  => '1',     // a weather slide once per round
    'ticker'         => '1',     // headline ticker at the bottom
    'ticker_speed'   => '60',    // pixels per second
    'sidebar'        => '1',     // weather/clock sidebar
    'theme'          => 'donker',// donker | licht
    'show_clock'     => '1',
    'agenda_sidebar' => '1',     // upcoming appointments in the sidebar
    'agenda_slide'   => '1',     // an agenda slide once per round
    'agenda_days'    => '7',     // how many days ahead
    'bhv_card'       => '0',     // "BHV aanwezig" block with the checked-in BHV'ers
    'bhv_names'      => '1',     // show their names (first name + initial), not only the number
    'birthday_slide' => '0',     // "Vandaag jarig" slide + ticker item (opt-in, privacy)
];

// ─────────────────────────────────────────────────────────────────────────────
// Schema
// ─────────────────────────────────────────────────────────────────────────────

function pd_infoscreen_ensure_schema(PDO $db): bool
{
    static $done = null;
    if ($done !== null) {
        return $done;
    }
    // 2.17.0: a video folder made by hand (FTP, a copied installation) has no .htaccess of its
    // own, and uploads/.htaccess only allows images: the videos then stay black on the screen.
    $videoDir = dirname(__DIR__) . '/' . PD_IS_VIDEO_DIR;
    if (is_dir($videoDir) && !is_file($videoDir . '/.htaccess')) {
        try { pd_infoscreen_video_dir(dirname(__DIR__)); } catch (\Throwable $e) { /* not writable: nothing to do */ }
    }
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS `infoscreen_messages` (
            `id`               int(11)      NOT NULL AUTO_INCREMENT,
            `title`            varchar(200) NOT NULL,
            `body`             text         DEFAULT NULL,
            `image_path`       varchar(255) DEFAULT NULL,
            `location`         varchar(100) DEFAULT NULL COMMENT 'Verouderd sinds 2.6.0, zie locations',
            `locations`        text         DEFAULT NULL COMMENT 'JSON-lijst van locations.location_name, NULL = alle locaties',
            `starts_at`        datetime     DEFAULT NULL,
            `ends_at`          datetime     DEFAULT NULL,
            `duration_seconds` int(11)      DEFAULT NULL COMMENT 'NULL = standaard uit de instellingen',
            `priority`         tinyint(1)   NOT NULL DEFAULT 0 COMMENT '1 = belangrijk',
            `color`            varchar(20)  NOT NULL DEFAULT 'blauw',
            `active`           tinyint(1)   NOT NULL DEFAULT 1,
            `sort_order`       int(11)      NOT NULL DEFAULT 0,
            `source`           varchar(30)  NOT NULL DEFAULT 'handmatig',
            `api_key_id`       int(11)      DEFAULT NULL COMMENT 'Koppeling (Berichten-API of Teams) die het bericht plaatste',
            `external_id`      varchar(100) DEFAULT NULL COMMENT 'Eigen kenmerk van het andere systeem, om bij te werken of te verwijderen',
            `author`           varchar(150) DEFAULT NULL,
            `created_by`       int(11)      DEFAULT NULL,
            `created_at`       datetime     NOT NULL DEFAULT current_timestamp(),
            `updated_at`       datetime     DEFAULT NULL ON UPDATE current_timestamp(),
            PRIMARY KEY (`id`),
            KEY `idx_active_window` (`active`, `starts_at`, `ends_at`),
            KEY `idx_location` (`location`),
            KEY `idx_api_external` (`api_key_id`, `external_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $db->exec("CREATE TABLE IF NOT EXISTS `infoscreen_sources` (
            `id`            int(11)       NOT NULL AUTO_INCREMENT,
            `type`          enum('rss','weather','ical') NOT NULL,
            `name`          varchar(150)  NOT NULL,
            `url`           varchar(500)  DEFAULT NULL,
            `provider`      varchar(30)   DEFAULT NULL,
            `latitude`      decimal(9,6)  DEFAULT NULL,
            `longitude`     decimal(9,6)  DEFAULT NULL,
            `location`      varchar(100)  DEFAULT NULL COMMENT 'Verouderd sinds 2.6.0, zie locations',
            `locations`     text          DEFAULT NULL COMMENT 'JSON-lijst van locations.location_name, NULL = alle locaties',
            `max_items`     int(11)       NOT NULL DEFAULT 8,
            `show_images`   tinyint(1)    NOT NULL DEFAULT 1,
            `attribution`   varchar(200)  DEFAULT NULL,
            `active`        tinyint(1)    NOT NULL DEFAULT 1,
            `sort_order`    int(11)       NOT NULL DEFAULT 0,
            `data_json`     mediumtext    DEFAULT NULL COMMENT 'Weer: laatste weerdata. Website (provider web): instellingen',
            `last_fetch_at` datetime      DEFAULT NULL,
            `last_ok_at`    datetime      DEFAULT NULL,
            `last_status`   varchar(255)  DEFAULT NULL,
            `created_at`    datetime      NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`id`),
            KEY `idx_type_active` (`type`, `active`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $db->exec("CREATE TABLE IF NOT EXISTS `infoscreen_items` (
            `id`           int(11)      NOT NULL AUTO_INCREMENT,
            `source_id`    int(11)      NOT NULL,
            `item_key`     char(40)     NOT NULL,
            `title`        varchar(300) NOT NULL,
            `summary`      text         DEFAULT NULL,
            `image_url`    varchar(800) DEFAULT NULL,
            `link`         varchar(800) DEFAULT NULL,
            `published_at` datetime     DEFAULT NULL,
            `fetched_at`   datetime     NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_source_item` (`source_id`, `item_key`),
            KEY `idx_source_published` (`source_id`, `published_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $db->exec("CREATE TABLE IF NOT EXISTS `infoscreen_settings` (
            `setting_key`   varchar(50)  NOT NULL,
            `setting_value` text         DEFAULT NULL,
            `updated_at`    datetime     DEFAULT NULL ON UPDATE current_timestamp(),
            PRIMARY KEY (`setting_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Agenda (2.5.0): events from iCal sources, already expanded (repeating appointments)
        $db->exec("CREATE TABLE IF NOT EXISTS `infoscreen_events` (
            `id`         int(11)      NOT NULL AUTO_INCREMENT,
            `source_id`  int(11)      NOT NULL,
            `event_key`  char(40)     NOT NULL,
            `title`      varchar(300) NOT NULL,
            `place`      varchar(200) DEFAULT NULL,
            `starts_at`  datetime     NOT NULL,
            `ends_at`    datetime     DEFAULT NULL,
            `all_day`    tinyint(1)   NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_source_event` (`source_id`, `event_key`),
            KEY `idx_starts` (`starts_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Koppelingen (2.5.0): keys for the Berichten-API and Teams outgoing webhooks
        $db->exec("CREATE TABLE IF NOT EXISTS `infoscreen_api_keys` (
            `id`           int(11)      NOT NULL AUTO_INCREMENT,
            `type`         enum('api','teams') NOT NULL DEFAULT 'api',
            `name`         varchar(100) NOT NULL,
            `key_hash`     char(64)     DEFAULT NULL COMMENT 'SHA-256 van de API-sleutel (de sleutel zelf wordt niet bewaard)',
            `key_hint`     varchar(12)  DEFAULT NULL COMMENT 'Laatste tekens van de sleutel, om hem te herkennen',
            `secret_enc`   text         DEFAULT NULL COMMENT 'Teams-beveiligingstoken, versleuteld',
            `location`     varchar(100) DEFAULT NULL COMMENT 'Verouderd sinds 2.6.0, zie locations',
            `locations`    text         DEFAULT NULL COMMENT 'Standaardlocaties (JSON-lijst), NULL = alle locaties',
            `default_days` int(11)      NOT NULL DEFAULT 7,
            `color`        varchar(20)  NOT NULL DEFAULT 'blauw',
            `active`       tinyint(1)   NOT NULL DEFAULT 1,
            `window_start` datetime     DEFAULT NULL,
            `window_count` int(11)      NOT NULL DEFAULT 0,
            `last_used_at` datetime     DEFAULT NULL,
            `created_by`   int(11)      DEFAULT NULL,
            `created_at`   datetime     NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_key_hash` (`key_hash`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // 2.4.0 → 2.5.0: agenda sources and messages from other systems
        $type = $db->query("SHOW COLUMNS FROM `infoscreen_sources` LIKE 'type'")->fetch();
        if ($type && strpos($type['Type'], 'ical') === false) {
            $db->exec("ALTER TABLE `infoscreen_sources` MODIFY `type` ENUM('rss','weather','ical') NOT NULL");
        }
        foreach ([
            'api_key_id'  => "ALTER TABLE `infoscreen_messages` ADD COLUMN `api_key_id` int(11) DEFAULT NULL AFTER `source`",
            'external_id' => "ALTER TABLE `infoscreen_messages` ADD COLUMN `external_id` varchar(100) DEFAULT NULL AFTER `api_key_id`",
            'author'      => "ALTER TABLE `infoscreen_messages` ADD COLUMN `author` varchar(150) DEFAULT NULL AFTER `external_id`",
        ] as $column => $sql) {
            if (!$db->query("SHOW COLUMNS FROM `infoscreen_messages` LIKE '$column'")->fetch()) {
                $db->exec($sql);
            }
        }
        if (!$db->query("SHOW INDEX FROM `infoscreen_messages` WHERE Key_name = 'idx_api_external'")->fetch()) {
            $db->exec("ALTER TABLE `infoscreen_messages` ADD KEY `idx_api_external` (`api_key_id`, `external_id`)");
        }

        // 2.5 → 2.6.0: more than one location per message, source and connection (JSON list of names)
        foreach (['infoscreen_messages', 'infoscreen_sources', 'infoscreen_api_keys'] as $table) {
            if (!$db->query("SHOW COLUMNS FROM `$table` LIKE 'locations'")->fetch()) {
                $db->exec("ALTER TABLE `$table` ADD COLUMN `locations` text DEFAULT NULL AFTER `location`");
                $rows = $db->query("SELECT id, location FROM `$table` WHERE location IS NOT NULL AND location <> ''")->fetchAll(PDO::FETCH_ASSOC);
                $upd = $db->prepare("UPDATE `$table` SET locations = ? WHERE id = ?");
                foreach ($rows as $r) {
                    $upd->execute([json_encode([$r['location']], JSON_UNESCAPED_UNICODE), $r['id']]);
                }
            }
        }

        // 2.9.0: placement of the image in a message, and the huisstijl table
        foreach ([
            'image_layout' => "ALTER TABLE `infoscreen_messages` ADD COLUMN `image_layout` varchar(10) NOT NULL DEFAULT 'left' COMMENT 'left, right, top of full' AFTER `image_path`",
            'image_fit'    => "ALTER TABLE `infoscreen_messages` ADD COLUMN `image_fit` varchar(10) NOT NULL DEFAULT 'cover' COMMENT 'cover of contain' AFTER `image_layout`",
            'image_size'   => "ALTER TABLE `infoscreen_messages` ADD COLUMN `image_size` tinyint(3) NOT NULL DEFAULT 50 COMMENT 'Deel van de dia in procenten, 30-70' AFTER `image_fit`",
            // 2.13.0: posters, videos and a weekly schedule
            'kind'         => "ALTER TABLE `infoscreen_messages` ADD COLUMN `kind` varchar(10) NOT NULL DEFAULT 'message' COMMENT 'message, poster of video' AFTER `title`",
            'video_url'    => "ALTER TABLE `infoscreen_messages` ADD COLUMN `video_url` varchar(500) DEFAULT NULL COMMENT 'YouTube- of Vimeo-link, of uploads/media/…' AFTER `image_size`",
            'days'         => "ALTER TABLE `infoscreen_messages` ADD COLUMN `days` varchar(20) DEFAULT NULL COMMENT 'Weekdagen 1-7 (ma = 1), komma-gescheiden; NULL = elke dag' AFTER `ends_at`",
            'time_from'    => "ALTER TABLE `infoscreen_messages` ADD COLUMN `time_from` time DEFAULT NULL COMMENT 'Elke dag vanaf; NULL = hele dag' AFTER `days`",
            'time_to'      => "ALTER TABLE `infoscreen_messages` ADD COLUMN `time_to` time DEFAULT NULL COMMENT 'Elke dag tot' AFTER `time_from`",
            // 2.14.0: a QR code in the corner of a message or poster
            'qr_url'       => "ALTER TABLE `infoscreen_messages` ADD COLUMN `qr_url` varchar(500) DEFAULT NULL COMMENT 'Link achter de QR-code op de dia' AFTER `video_url`",
            'qr_label'     => "ALTER TABLE `infoscreen_messages` ADD COLUMN `qr_label` varchar(60) DEFAULT NULL COMMENT 'Tekst bij de QR-code' AFTER `qr_url`",
            // 2.16.0: whole screen for posters, videos and photo reports, and the photos of a report
            'full_screen'  => "ALTER TABLE `infoscreen_messages` ADD COLUMN `full_screen` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = over het hele scherm (poster, video, fotoreportage)' AFTER `qr_label`",
            'gallery'      => "ALTER TABLE `infoscreen_messages` ADD COLUMN `gallery` text DEFAULT NULL COMMENT 'Fotoreportage: JSON-lijst van uploads/infoscreen/…' AFTER `full_screen`",
            'photo_seconds' => "ALTER TABLE `infoscreen_messages` ADD COLUMN `photo_seconds` tinyint(3) NOT NULL DEFAULT 6 COMMENT 'Fotoreportage: seconden per foto' AFTER `gallery`",
            'show_title'   => "ALTER TABLE `infoscreen_messages` ADD COLUMN `show_title` tinyint(1) NOT NULL DEFAULT 1 COMMENT 'Fotoreportage: titel op de foto''s' AFTER `photo_seconds`",
        ] as $column => $sql) {
            if (!$db->query("SHOW COLUMNS FROM `infoscreen_messages` LIKE '$column'")->fetch()) {
                $db->exec($sql);
            }
        }
        pd_branding_schema($db);
        pd_dev_schema($db); // 2.11.0: screens as devices
        pd_media_schema($db); // 2.12.0: media library
        pd_infoscreen_schema_2140($db); // 2.14.0: playlists, opening hours

        $col = $db->query("SHOW COLUMNS FROM `users` LIKE 'screen_mode'")->fetch();
        if (!$col) {
            $db->exec("ALTER TABLE `users` ADD COLUMN `screen_mode` enum('slides','infoscreen','combined') NOT NULL DEFAULT 'slides' COMMENT 'Wat het scherm toont bij inactiviteit: Google Slides, Infoscherm of beide'");
        }
        $done = true;
    } catch (\Throwable $e) {
        error_log('infoscreen schema: ' . $e->getMessage());
        $done = false;
    }
    return $done;
}

// ─────────────────────────────────────────────────────────────────────────────
// Settings
// ─────────────────────────────────────────────────────────────────────────────

function pd_infoscreen_settings(PDO $db): array
{
    $settings = PD_IS_DEFAULT_SETTINGS;
    try {
        foreach ($db->query("SELECT setting_key, setting_value FROM infoscreen_settings") as $row) {
            if (array_key_exists($row['setting_key'], $settings)) {
                $settings[$row['setting_key']] = (string)$row['setting_value'];
            }
        }
    } catch (\Throwable $e) {
        // table missing: defaults
    }
    return $settings;
}

function pd_infoscreen_save_settings(PDO $db, array $input): array
{
    $clean = [];
    // The title lives in the huisstijl since 2.9.0; keep the stored one when the form has none
    $clean['title']          = array_key_exists('title', $input)
        ? mb_substr(trim((string)$input['title']), 0, 80)
        : pd_infoscreen_settings($db)['title'];
    $clean['slide_seconds']  = (string)max(5, min(120, (int)($input['slide_seconds'] ?? 12)));
    $clean['slide_order']    = ($input['slide_order'] ?? '') === 'random' ? 'random' : 'continue';
    $clean['news_slides']    = !empty($input['news_slides']) ? '1' : '0';
    $clean['news_slide_max'] = (string)max(0, min(20, (int)($input['news_slide_max'] ?? 4)));
    $clean['weather_slide']  = !empty($input['weather_slide']) ? '1' : '0';
    $clean['ticker']         = !empty($input['ticker']) ? '1' : '0';
    $clean['ticker_speed']   = (string)max(20, min(200, (int)($input['ticker_speed'] ?? 60)));
    $clean['sidebar']        = !empty($input['sidebar']) ? '1' : '0';
    $clean['theme']          = in_array($input['theme'] ?? '', ['donker', 'licht'], true) ? $input['theme'] : 'donker';
    $clean['show_clock']     = !empty($input['show_clock']) ? '1' : '0';
    $clean['agenda_sidebar'] = !empty($input['agenda_sidebar']) ? '1' : '0';
    $clean['agenda_slide']   = !empty($input['agenda_slide']) ? '1' : '0';
    $clean['agenda_days']    = (string)max(1, min(31, (int)($input['agenda_days'] ?? 7)));
    $clean['bhv_card']       = !empty($input['bhv_card']) ? '1' : '0';
    $clean['bhv_names']      = !empty($input['bhv_names']) ? '1' : '0';
    $clean['birthday_slide'] = !empty($input['birthday_slide']) ? '1' : '0';

    $stmt = $db->prepare("INSERT INTO infoscreen_settings (setting_key, setting_value) VALUES (?, ?)
                          ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    foreach ($clean as $k => $v) {
        $stmt->execute([$k, $v]);
    }
    return $clean;
}

// ─────────────────────────────────────────────────────────────────────────────
// Small helpers
// ─────────────────────────────────────────────────────────────────────────────

/** Location names of an item (JSON list); [] = all locations. */
function pd_infoscreen_locs(?string $json): array
{
    if ($json === null || $json === '') return [];
    $list = json_decode($json, true);
    return is_array($list) ? array_values(array_filter(array_map('strval', $list), fn($l) => $l !== '')) : [];
}

/** JSON for the locations column; null = all locations. */
function pd_infoscreen_locs_json(array $names): ?string
{
    $names = array_values(array_unique(array_filter(array_map(fn($n) => trim((string)$n), $names), fn($n) => $n !== '')));
    return $names ? json_encode($names, JSON_UNESCAPED_UNICODE) : null;
}

/** Does an item for $itemLocs show on a screen for $screenLocs? (empty = all, on either side) */
function pd_infoscreen_locs_match(array $itemLocs, array $screenLocs): bool
{
    return !$itemLocs || !$screenLocs || array_intersect($itemLocs, $screenLocs);
}

function pd_infoscreen_locs_label(array $names): string
{
    return $names ? implode(', ', $names) : 'Alle locaties';
}

/** Playlists and opening hours (2.14.0). */
function pd_infoscreen_schema_2140(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS `infoscreen_playlists` (
        `id`         int(11)      NOT NULL AUTO_INCREMENT,
        `name`       varchar(100) NOT NULL,
        `locations`  text         DEFAULT NULL COMMENT 'JSON list: who may edit it (NULL = all locations)',
        `created_by` int(11)      DEFAULT NULL,
        `created_at` datetime     NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS `infoscreen_playlist_items` (
        `playlist_id` int(11) NOT NULL,
        `message_id`  int(11) NOT NULL,
        `sort_order`  int(11) NOT NULL DEFAULT 0,
        PRIMARY KEY (`playlist_id`, `message_id`),
        KEY `idx_message` (`message_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS `infoscreen_hours` (
        `location_name` varchar(100) NOT NULL COMMENT 'empty = organisation (screens for all locations)',
        `hours`         text         NOT NULL COMMENT 'JSON: weekday 1-7 => \"08:00-17:30\" (missing = closed)',
        `updated_at`    datetime     DEFAULT NULL ON UPDATE current_timestamp(),
        PRIMARY KEY (`location_name`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$db->query("SHOW COLUMNS FROM `infoscreen_devices` LIKE 'playlist_id'")->fetch()) {
        $db->exec("ALTER TABLE `infoscreen_devices` ADD COLUMN `playlist_id` int(11) DEFAULT NULL COMMENT 'Afspeellijst (2.14.0); NULL = alles van de locaties' AFTER `parts`");
    }
}

/** Keep infoscreen items pointing at a location after it is renamed (called from locations_manage.php). */
function pd_infoscreen_rename_location(PDO $db, string $old, string $new): void
{
    if ($old === '' || $old === $new || !pd_infoscreen_ensure_schema($db)) return;
    foreach (['infoscreen_messages', 'infoscreen_sources', 'infoscreen_api_keys', 'infoscreen_devices', 'infoscreen_playlists'] as $table) {
        $rows = $db->query("SELECT id, locations FROM `$table` WHERE locations IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
        $upd = $db->prepare("UPDATE `$table` SET locations = ? WHERE id = ?");
        foreach ($rows as $r) {
            $list = pd_infoscreen_locs($r['locations']);
            if (in_array($old, $list, true)) {
                $upd->execute([pd_infoscreen_locs_json(array_map(fn($l) => $l === $old ? $new : $l, $list)), $r['id']]);
            }
        }
    }
    // Huisstijl of the location and the huisstijl a screen chose (2.12.0; before that they kept the old name)
    $db->prepare("UPDATE IGNORE infoscreen_branding SET location_name = ? WHERE location_name = ?")->execute([$new, $old]);
    $db->prepare("UPDATE IGNORE infoscreen_hours SET location_name = ? WHERE location_name = ?")->execute([$new, $old]);
    $db->prepare("UPDATE infoscreen_devices SET brand = ? WHERE brand = ?")->execute([$new, $old]);
    pd_media_rename_location($db, $old, $new);
}

/**
 * Location picker (2.6.0): an "Alle locaties" checkbox plus one checkbox per location.
 * $allowAll = false (Berichtenredacteur) hides "Alle locaties".
 * Posts locations_all=1 and/or locations[]; read back with pd_infoscreen_locs_from_post().
 */
function pd_infoscreen_location_picker(array $locations, array $selected, bool $allowAll = true, string $help = '', ?array $screenCounts = null): string
{
    // $screenCounts (2.10.0): per location the number of infoscreens that show it
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $isAll = $allowAll && $selected === [];
    $out = '<div class="loc-picker" data-loc-picker>';
    if ($allowAll) {
        $out .= '<label class="check loc-all"><input type="checkbox" name="locations_all" value="1"' . ($isAll ? ' checked' : '')
              . '> <strong>🌐 Alle locaties</strong></label>';
    }
    $out .= '<div class="loc-list">';
    foreach ($locations as $loc) {
        $on = !$isAll && in_array($loc, $selected, true);
        $n = $screenCounts[$loc] ?? null;
        $out .= '<label class="check"><input type="checkbox" name="locations[]" value="' . $h($loc) . '"' . ($on ? ' checked' : '')
              . ($isAll ? ' disabled' : '') . '> 📍 ' . $h($loc)
              . ($n !== null ? ' <span class="scr-count" title="Aantal infoschermen dat deze locatie toont">📺 ' . (int)$n . '</span>' : '') . '</label>';
    }
    if (!$locations) $out .= '<div class="help">Er zijn geen locaties beschikbaar.</div>';
    $out .= '</div>';
    if ($help !== '') $out .= '<div class="help">' . $help . '</div>';
    $out .= '</div>';
    return $out;
}

/** Character counter under the message text (2.6.1): advice, the screen makes long text smaller itself. */
function pd_infoscreen_text_counter_js(): string
{
    return <<<'JS'
<script>
document.querySelectorAll('textarea[name="body"]').forEach(function (ta) {
    var out = document.createElement('div');
    out.className = 'help';
    ta.insertAdjacentElement('afterend', out);
    var form = ta.form;
    function hasImage() {
        var file = form.querySelector('input[name="image"]');
        var cur = form.querySelector('.current-img');
        var rm = form.querySelector('input[name="remove_image"]');
        return (file && file.files.length > 0) || (cur && !(rm && rm.checked));
    }
    function update() {
        var n = ta.value.length, advice = hasImage() ? 250 : 450;
        out.textContent = n + ' tekens. Advies: ' + (hasImage() ? 'met afbeelding' : 'zonder afbeelding') + ' tot ongeveer ' + advice +
            ' tekens. Past het niet, dan maakt het scherm de tekst vanzelf kleiner.';
        out.style.color = n > advice ? '#b45309' : '';
        out.style.fontWeight = n > advice ? '600' : '';
    }
    ta.addEventListener('input', update);
    form.addEventListener('change', update);
    update();
});
</script>
JS;
}

/** Script for the picker: "Alle locaties" switches the single locations off. Include once per page. */
function pd_infoscreen_location_picker_js(): string
{
    return <<<'JS'
<script>
document.querySelectorAll('[data-loc-picker]').forEach(function (p) {
    var all = p.querySelector('input[name="locations_all"]');
    if (!all) return;
    all.addEventListener('change', function () {
        p.querySelectorAll('input[name="locations[]"]').forEach(function (c) { c.disabled = all.checked; if (all.checked) c.checked = false; });
    });
});
</script>
JS;
}

/**
 * Read the picker from $_POST. Returns null for "Alle locaties" (or nothing ticked, when allowed),
 * otherwise the JSON list of the ticked locations that are in $allowed.
 * With $allowAll = false an empty selection returns false (= invalid).
 */
function pd_infoscreen_locs_from_post(array $allowed, bool $allowAll = true)
{
    if ($allowAll && !empty($_POST['locations_all'])) return null;
    $picked = array_values(array_intersect($allowed, array_map('strval', (array)($_POST['locations'] ?? []))));
    if (!$picked) return $allowAll ? null : false;
    return pd_infoscreen_locs_json($picked);
}

/**
 * Old shape of the scope (2.6.0–2.9.0), kept for callers that only need messages and huisstijl.
 * The rights themselves live in includes/infoscreen_rights.php since 2.10.0.
 */
function pd_infoscreen_editor_scope(PDO $db, int $userId, bool $canManage = false): ?array
{
    $scope = pd_infoscreen_scope($db, $userId);
    if ($scope === null) return null;
    return ['all' => $scope['all'], 'locations' => $scope['locations'],
            'messages' => $scope['rights']['messages'], 'branding' => $scope['rights']['branding']];
}

/** May this scope change a message for $msgLocs? A redacteur only for messages within the own locations. */
function pd_infoscreen_scope_allows(array $scope, array $msgLocs): bool
{
    if ($scope['all']) return true;
    return $msgLocs && $scope['locations'] && !array_diff($msgLocs, $scope['locations']);
}

function pd_infoscreen_csrf_token(): string
{
    if (empty($_SESSION['pd_is_csrf'])) {
        $_SESSION['pd_is_csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['pd_is_csrf'];
}

function pd_infoscreen_csrf_ok(?string $token): bool
{
    return is_string($token) && !empty($_SESSION['pd_is_csrf']) && hash_equals($_SESSION['pd_is_csrf'], $token);
}

/** Plain text from (possibly HTML) feed text, shortened to $max characters. */
function pd_infoscreen_plain(?string $html, int $max = 0): string
{
    $text = (string)$html;
    $text = preg_replace('~<(script|style)\b[^>]*>.*?</\1>~is', ' ', $text);
    $text = preg_replace('~<br\s*/?>|</p>~i', ' ', $text);
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim(preg_replace('/\s+/u', ' ', $text));
    if ($max > 0 && mb_strlen($text) > $max) {
        $cut = mb_substr($text, 0, $max);
        $space = mb_strrpos($cut, ' ');
        $text = rtrim(mb_substr($cut, 0, $space !== false && $space > $max * 0.6 ? $space : $max), " ,.;:-") . '…';
    }
    return $text;
}

/** Only absolute http(s) URLs, max 800 characters. */
function pd_infoscreen_clean_url(?string $url): ?string
{
    $url = trim(html_entity_decode((string)$url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($url === '' || strlen($url) > 800) {
        return null;
    }
    if (str_starts_with($url, '//')) {
        $url = 'https:' . $url;
    }
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    if (!in_array($scheme, ['http', 'https'], true) || !parse_url($url, PHP_URL_HOST)) {
        return null;
    }
    return $url;
}

/** The host's IPv4 addresses when they are all public (no loopback, private, link-local); else []. */
function pd_infoscreen_public_ips(string $host): array
{
    $host = trim($host, '[]');
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return [];
        }
    }
    return $ips;
}

function pd_infoscreen_public_host(string $host): bool
{
    return pd_infoscreen_public_ips($host) !== [];
}

/**
 * GET a URL with a short timeout and a size cap. Follows up to 3 redirects, each to a
 * public host. Returns ['ok' => bool, 'status' => int, 'body' => string, 'error' => string].
 */
function pd_infoscreen_http_get(string $url, int $timeout = PD_IS_HTTP_TIMEOUT, int $maxBytes = PD_IS_MAX_BYTES, ?string $sinkPath = null): array
{
    if (function_exists('pd_infoscreen_http_get_override')) {
        $res = pd_infoscreen_http_get_override($url); // tests
        if ($sinkPath !== null && $res['ok']) {
            file_put_contents($sinkPath, $res['body']);
            $res['body'] = '';
        }
        return $res;
    }
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'cURL is niet beschikbaar op deze server'];
    }
    $version = defined('PD_CURRENT_VERSION') ? PD_CURRENT_VERSION : 'dev';
    for ($hop = 0; $hop < 4; $hop++) {
        $clean = pd_infoscreen_clean_url($url);
        if ($clean === null) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Ongeldige URL'];
        }
        $host = (string)parse_url($clean, PHP_URL_HOST);
        $ips = pd_infoscreen_public_ips($host);
        if (!$ips) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Adres niet bereikbaar of niet toegestaan (alleen openbare websites)'];
        }
        $port = (int)(parse_url($clean, PHP_URL_PORT) ?: (str_starts_with($clean, 'https:') ? 443 : 80));
        $body = '';
        $size = 0;
        $sink = $sinkPath !== null ? fopen($sinkPath, 'wb') : null;
        if ($sinkPath !== null && !$sink) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Tijdelijk bestand kon niet worden aangemaakt'];
        }
        $ch = curl_init($clean);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => $timeout,
            // MET Norway refuses requests without an identifying User-Agent with a contact address
            CURLOPT_USERAGENT      => 'PeopleDisplay-Infoscherm/' . $version . ' (+https://peopledisplay.nl; support@peopledisplay.nl)',
            CURLOPT_HTTPHEADER     => ['Accept: application/rss+xml, application/atom+xml, application/xml, text/xml, application/json;q=0.9, */*;q=0.5'],
            CURLOPT_ENCODING       => '',
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            // Connect to the address that was checked above (no second DNS lookup)
            CURLOPT_RESOLVE        => filter_var($host, FILTER_VALIDATE_IP) ? [] : [$host . ':' . $port . ':' . $ips[0]],
            // Large downloads (agendas) go to a file instead of memory
            CURLOPT_WRITEFUNCTION  => function ($ch, $chunk) use (&$body, &$size, $sink, $maxBytes) {
                $size += strlen($chunk);
                if ($size > $maxBytes) return 0;
                if ($sink) return fwrite($sink, $chunk);
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $redirect = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $err = curl_error($ch);
        curl_close($ch);
        if ($sink) fclose($sink);

        if ($status >= 300 && $status < 400 && $redirect !== '') {
            $url = $redirect;
            continue;
        }
        if ($ok === false && $size > $maxBytes) {
            return ['ok' => false, 'status' => $status, 'body' => '', 'error' => 'Bestand is te groot (meer dan ' . round($maxBytes / 1048576) . ' MB)'];
        }
        if ($ok === false) {
            return ['ok' => false, 'status' => $status, 'body' => '', 'error' => 'Verbinding mislukt: ' . $err];
        }
        if ($status !== 200) {
            return ['ok' => false, 'status' => $status, 'body' => '', 'error' => 'Server antwoordde met HTTP ' . $status];
        }
        return ['ok' => true, 'status' => $status, 'body' => $body, 'error' => ''];
    }
    return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Te veel doorverwijzingen'];
}

// ─────────────────────────────────────────────────────────────────────────────
// News feeds (RSS 2.0, RSS 1.0/RDF, Atom)
// ─────────────────────────────────────────────────────────────────────────────

/** Attribute without namespace, also on elements reached through children($ns). */
function pd_infoscreen_attr(SimpleXMLElement $node, string $name): string
{
    $attrs = $node->attributes();
    return $attrs !== null && isset($attrs[$name]) ? (string)$attrs[$name] : '';
}

/**
 * Parse a feed into items: [['key','title','summary','image','link','published'], …].
 * Throws RuntimeException with a Dutch message when the text is not a usable feed.
 */
function pd_infoscreen_parse_feed(string $xml): array
{
    $xml = ltrim($xml, "\xEF\xBB\xBF \t\r\n");
    if ($xml === '' || $xml[0] !== '<') {
        throw new RuntimeException('Dit is geen RSS- of Atom-feed (geen XML ontvangen)');
    }
    $prev = libxml_use_internal_errors(true);
    $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA | LIBXML_NOWARNING | LIBXML_NOERROR);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if ($doc === false) {
        throw new RuntimeException('De feed kon niet gelezen worden (ongeldige XML)');
    }

    $root = strtolower($doc->getName());
    $entries = [];
    if ($root === 'rss') {
        foreach ($doc->channel->item as $it) $entries[] = $it;
    } elseif ($root === 'feed') {
        foreach ($doc->children('http://www.w3.org/2005/Atom')->entry as $it) $entries[] = $it;
        if (!$entries) foreach ($doc->entry as $it) $entries[] = $it;
    } elseif ($root === 'rdf') {
        foreach ($doc->children('http://purl.org/rss/1.0/')->item as $it) $entries[] = $it;
        if (!$entries) foreach ($doc->item as $it) $entries[] = $it;
    } else {
        throw new RuntimeException('Dit is geen RSS- of Atom-feed');
    }

    $items = [];
    foreach ($entries as $e) {
        $isAtom = $root === 'feed';
        $atom = $isAtom ? $e->children('http://www.w3.org/2005/Atom') : null;
        $f = fn(string $name) => $isAtom && isset($atom->$name) ? $atom->$name : ($e->$name ?? null);

        $title = pd_infoscreen_plain((string)$f('title'), 300);
        if ($title === '') continue;

        // Link
        $link = null;
        if ($isAtom) {
            foreach (($atom->link ?? []) as $l) {
                $rel = pd_infoscreen_attr($l, 'rel');
                if ($rel === '' || $rel === 'alternate') { $link = pd_infoscreen_attr($l, 'href'); break; }
            }
        } else {
            $link = (string)$e->link;
        }

        // Text
        $content = $e->children('http://purl.org/rss/1.0/modules/content/');
        $rawHtml = (string)($isAtom ? ($atom->summary ?? $atom->content ?? '') : ($e->description ?? ''));
        if ($rawHtml === '' && isset($content->encoded)) $rawHtml = (string)$content->encoded;
        $fullHtml = $rawHtml . ' ' . (isset($content->encoded) ? (string)$content->encoded : '') . ($isAtom ? ' ' . (string)($atom->content ?? '') : '');
        $summary = pd_infoscreen_plain($rawHtml, 320);
        if ($summary === $title) $summary = '';

        // Date
        $dateRaw = (string)($isAtom ? ($atom->updated ?? $atom->published ?? '') : ($e->pubDate ?? ''));
        if ($dateRaw === '') {
            $dc = $e->children('http://purl.org/dc/elements/1.1/');
            $dateRaw = (string)($dc->date ?? '');
        }
        $ts = $dateRaw !== '' ? strtotime($dateRaw) : false;

        // Image
        $image = pd_infoscreen_find_image($e, $isAtom ? $atom : null, $fullHtml);

        $guid = (string)($isAtom ? ($atom->id ?? '') : ($e->guid ?? ''));
        $key = sha1($guid !== '' ? $guid : ($link . '|' . $title));

        $items[] = [
            'key'       => $key,
            'title'     => $title,
            'summary'   => $summary,
            'image'     => $image,
            'link'      => pd_infoscreen_clean_url($link),
            'published' => $ts ? date('Y-m-d H:i:s', $ts) : null,
        ];
    }
    return $items;
}

function pd_infoscreen_find_image(SimpleXMLElement $e, ?SimpleXMLElement $atom, string $html): ?string
{
    // <enclosure url="" type="image/jpeg"> (RSS)
    foreach (($e->enclosure ?? []) as $enc) {
        $type = strtolower(pd_infoscreen_attr($enc, 'type'));
        $url = pd_infoscreen_attr($enc, 'url');
        if ($url !== '' && ($type === '' ? preg_match('/\.(jpe?g|png|gif|webp)(\?|$)/i', $url) : str_starts_with($type, 'image/'))) {
            if ($u = pd_infoscreen_clean_url($url)) return $u;
        }
    }
    // <link rel="enclosure" type="image/..."> (Atom)
    if ($atom) {
        foreach (($atom->link ?? []) as $l) {
            if (pd_infoscreen_attr($l, 'rel') === 'enclosure' && str_starts_with(strtolower(pd_infoscreen_attr($l, 'type')), 'image/')) {
                if ($u = pd_infoscreen_clean_url(pd_infoscreen_attr($l, 'href'))) return $u;
            }
        }
    }
    // Media RSS: media:content / media:thumbnail (also inside media:group); pick the widest
    $media = $e->children('http://search.yahoo.com/mrss/');
    $candidates = [];
    $collect = function ($node) use (&$candidates) {
        foreach (($node->content ?? []) as $c) {
            $medium = strtolower(pd_infoscreen_attr($c, 'medium'));
            $type = strtolower(pd_infoscreen_attr($c, 'type'));
            $url = pd_infoscreen_attr($c, 'url');
            if ($url !== '' && ($medium === 'image' || str_starts_with($type, 'image/') || ($medium === '' && $type === '' && preg_match('/\.(jpe?g|png|gif|webp)(\?|$)/i', $url)))) {
                $candidates[] = [(int)pd_infoscreen_attr($c, 'width'), $url];
            }
        }
        foreach (($node->thumbnail ?? []) as $t) {
            if (pd_infoscreen_attr($t, 'url') !== '') $candidates[] = [(int)pd_infoscreen_attr($t, 'width'), pd_infoscreen_attr($t, 'url')];
        }
    };
    $collect($media);
    foreach (($media->group ?? []) as $g) $collect($g);
    usort($candidates, fn($a, $b) => $b[0] <=> $a[0]);
    foreach ($candidates as [, $url]) {
        if ($u = pd_infoscreen_clean_url($url)) return $u;
    }
    // First <img src> in the HTML text
    if (preg_match('~<img\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']~i', $html, $m)) {
        if ($u = pd_infoscreen_clean_url($m[1])) return $u;
    }
    return null;
}

function pd_infoscreen_fetch_rss(PDO $db, array $source): array
{
    $res = pd_infoscreen_http_get((string)$source['url']);
    if (!$res['ok']) {
        throw new RuntimeException($res['error']);
    }
    $items = pd_infoscreen_parse_feed($res['body']);
    if (!$items) {
        throw new RuntimeException('De feed bevat geen berichten');
    }
    return pd_infoscreen_store_items($db, $source, $items);
}

/** Store fetched news items (feed or website) and keep the newest PD_IS_ITEMS_KEEP. */
function pd_infoscreen_store_items(PDO $db, array $source, array $items): array
{
    $items = array_slice($items, 0, 50);
    // Items without a date keep the order of the page/feed: the first is the newest
    $t = time();
    foreach ($items as $i => $it) {
        if (empty($it['published'])) $items[$i]['published'] = date('Y-m-d H:i:s', $t - $i);
    }
    $ins = $db->prepare("INSERT INTO infoscreen_items (source_id, item_key, title, summary, image_url, link, published_at, fetched_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
                         ON DUPLICATE KEY UPDATE title = VALUES(title), summary = VALUES(summary), image_url = VALUES(image_url),
                                                 link = VALUES(link), published_at = COALESCE(VALUES(published_at), published_at), fetched_at = NOW()");
    foreach ($items as $it) {
        $ins->execute([$source['id'], $it['key'], $it['title'], $it['summary'], $it['image'], $it['link'], $it['published']]);
    }
    // Keep the newest PD_IS_ITEMS_KEEP items
    $ids = $db->prepare("SELECT id FROM infoscreen_items WHERE source_id = ? ORDER BY published_at DESC, id DESC LIMIT " . PD_IS_ITEMS_KEEP);
    $ids->execute([$source['id']]);
    $keep = array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN));
    if ($keep) {
        $db->prepare("DELETE FROM infoscreen_items WHERE source_id = ? AND id NOT IN (" . implode(',', $keep) . ")")->execute([$source['id']]);
    }
    $withImage = count(array_filter($items, fn($i) => $i['image']));
    return ['message' => count($items) . ' berichten opgehaald, ' . $withImage . ' met afbeelding', 'count' => count($items)];
}

// ─────────────────────────────────────────────────────────────────────────────
// Weather
// ─────────────────────────────────────────────────────────────────────────────

/** Weather categories used for icons and backgrounds. */
const PD_IS_WEATHER_TEXT = [
    'clear'   => 'Zonnig',
    'partly'  => 'Half bewolkt',
    'cloudy'  => 'Bewolkt',
    'fog'     => 'Mist',
    'drizzle' => 'Motregen',
    'rain'    => 'Regen',
    'showers' => 'Buien',
    'thunder' => 'Onweer',
    'snow'    => 'Sneeuw',
    'sleet'   => 'Natte sneeuw',
];

/** WMO weather code (Open-Meteo) → [category, Dutch text]. */
function pd_infoscreen_wmo(int $code): array
{
    $map = [
        0 => ['clear', 'Onbewolkt'], 1 => ['clear', 'Overwegend zonnig'], 2 => ['partly', 'Half bewolkt'], 3 => ['cloudy', 'Bewolkt'],
        45 => ['fog', 'Mist'], 48 => ['fog', 'Mist met rijp'],
        51 => ['drizzle', 'Lichte motregen'], 53 => ['drizzle', 'Motregen'], 55 => ['drizzle', 'Dichte motregen'],
        56 => ['sleet', 'Ijzel'], 57 => ['sleet', 'Zware ijzel'],
        61 => ['rain', 'Lichte regen'], 63 => ['rain', 'Regen'], 65 => ['rain', 'Zware regen'],
        66 => ['sleet', 'Lichte ijzelregen'], 67 => ['sleet', 'IJzelregen'],
        71 => ['snow', 'Lichte sneeuw'], 73 => ['snow', 'Sneeuw'], 75 => ['snow', 'Zware sneeuw'], 77 => ['snow', 'Korrelsneeuw'],
        80 => ['showers', 'Lichte buien'], 81 => ['showers', 'Buien'], 82 => ['showers', 'Zware buien'],
        85 => ['snow', 'Sneeuwbuien'], 86 => ['snow', 'Zware sneeuwbuien'],
        95 => ['thunder', 'Onweer'], 96 => ['thunder', 'Onweer met hagel'], 99 => ['thunder', 'Zwaar onweer met hagel'],
    ];
    return $map[$code] ?? ['cloudy', 'Bewolkt'];
}

/** Buienradar: category from the Dutch description, falling back to the icon letter. */
function pd_infoscreen_buienradar_category(string $description, string $iconUrl): string
{
    $d = mb_strtolower($description);
    $rules = [
        'thunder' => ['onweer', 'bliksem'],
        'sleet'   => ['natte sneeuw', 'hagel', 'ijzel'],
        'snow'    => ['sneeuw'],
        'showers' => ['bui'],
        'drizzle' => ['motregen'],
        'rain'    => ['regen'],
        'fog'     => ['mist', 'nevel'],
        'clear'   => ['zonnig', 'onbewolkt', 'helder', 'zon '],
        'partly'  => ['opklaring', 'half bewolkt', 'licht bewolkt', 'afwisselend', 'wisselend'],
        'cloudy'  => ['bewolkt', 'betrokken'],
    ];
    foreach ($rules as $cat => $words) {
        foreach ($words as $w) {
            if ($d !== '' && str_contains($d . ' ', $w)) return $cat;
        }
    }
    // Icon letter: …/weather/30x30/b.png (night icons use a double letter, e.g. cc.png)
    if (preg_match('~/([a-z])\1?\.png~i', $iconUrl, $m)) {
        $letters = [
            'a' => 'clear', 'b' => 'partly', 'j' => 'partly', 'o' => 'partly', 'r' => 'partly',
            'c' => 'cloudy', 'p' => 'cloudy',
            'd' => 'fog', 'n' => 'fog',
            'f' => 'showers', 'h' => 'showers', 'k' => 'showers',
            'l' => 'rain', 'm' => 'drizzle', 'q' => 'rain',
            'g' => 'thunder', 's' => 'thunder',
            'i' => 'snow', 't' => 'snow', 'u' => 'snow', 'v' => 'snow', 'w' => 'sleet',
        ];
        return $letters[strtolower($m[1])] ?? 'cloudy';
    }
    return 'cloudy';
}

function pd_infoscreen_num($v): ?float
{
    if ($v === null || $v === '' || !is_numeric($v)) return null;
    return (float)$v;
}

/** km/h → Beaufort. */
function pd_infoscreen_beaufort(?float $kmh): ?int
{
    if ($kmh === null) return null;
    foreach ([1, 6, 12, 20, 29, 39, 50, 62, 75, 89, 103, 118] as $bft => $limit) {
        if ($kmh < $limit) return $bft;
    }
    return 12;
}

function pd_infoscreen_compass(?float $deg): ?string
{
    if ($deg === null) return null;
    $dirs = ['N', 'NNO', 'NO', 'ONO', 'O', 'OZO', 'ZO', 'ZZO', 'Z', 'ZZW', 'ZW', 'WZW', 'W', 'WNW', 'NW', 'NNW'];
    return $dirs[(int)round(fmod($deg + 360, 360) / 22.5) % 16];
}

function pd_infoscreen_distance(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
    return 6371 * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

/** Normalise the Buienradar JSON feed for a position. */
function pd_infoscreen_parse_buienradar(string $json, float $lat, float $lon): array
{
    $data = json_decode($json, true);
    if (!is_array($data) || empty($data['actual']['stationmeasurements'])) {
        throw new RuntimeException('Onverwacht antwoord van Buienradar');
    }
    $best = null;
    $bestDist = INF;
    foreach ($data['actual']['stationmeasurements'] as $st) {
        $sLat = pd_infoscreen_num($st['lat'] ?? null);
        $sLon = pd_infoscreen_num($st['lon'] ?? null);
        if ($sLat === null || $sLon === null || pd_infoscreen_num($st['temperature'] ?? null) === null) continue;
        $dist = pd_infoscreen_distance($lat, $lon, $sLat, $sLon);
        if ($dist < $bestDist) { $bestDist = $dist; $best = $st; }
    }
    if (!$best) {
        throw new RuntimeException('Geen weerstation met metingen gevonden');
    }
    $desc = (string)($best['weatherdescription'] ?? '');
    $icon = (string)($best['iconurl'] ?? '');
    $cat = pd_infoscreen_buienradar_category($desc, $icon);
    $isDay = !preg_match('~/([a-z])\1\.png~i', $icon);

    $days = [];
    foreach (array_slice($data['forecast']['fivedayforecast'] ?? [], 0, 5) as $d) {
        $dDesc = (string)($d['weatherdescription'] ?? '');
        $min = pd_infoscreen_num($d['mintemperatureMax'] ?? $d['mintemperature'] ?? null);
        $max = pd_infoscreen_num($d['maxtemperatureMax'] ?? $d['maxtemperature'] ?? null);
        $ts = strtotime((string)($d['day'] ?? ''));
        $days[] = [
            'date'        => $ts ? date('Y-m-d', $ts) : null,
            'min'         => $min !== null ? (int)round($min) : null,
            'max'         => $max !== null ? (int)round($max) : null,
            'rain_chance' => pd_infoscreen_num($d['rainChance'] ?? null) !== null ? (int)$d['rainChance'] : null,
            'cat'         => pd_infoscreen_buienradar_category($dDesc, (string)($d['iconurl'] ?? '')),
            'desc'        => $dDesc,
        ];
    }

    $report = $data['forecast']['weatherreport'] ?? [];
    $short = $data['forecast']['shortterm']['forecast'] ?? '';
    return [
        'provider' => 'buienradar',
        'station'  => preg_replace('/^Meetstation\s+/i', '', (string)($best['stationname'] ?? '')),
        'current'  => [
            'temp'     => round((float)$best['temperature'], 1),
            'feels'    => pd_infoscreen_num($best['feeltemperature'] ?? null),
            'desc'     => $desc !== '' ? $desc : PD_IS_WEATHER_TEXT[$cat],
            'cat'      => $cat,
            'is_day'   => $isDay,
            'wind_bft' => pd_infoscreen_num($best['windspeedBft'] ?? null) !== null ? (int)$best['windspeedBft'] : null,
            'wind_dir' => $best['winddirection'] ?? null,
            'humidity' => pd_infoscreen_num($best['humidity'] ?? null) !== null ? (int)$best['humidity'] : null,
        ],
        'days'     => $days,
        'report'   => [
            'title'   => pd_infoscreen_plain((string)($report['title'] ?? ''), 120),
            'summary' => pd_infoscreen_plain((string)($report['summary'] ?? $short), 400),
        ],
    ];
}

/** Normalise an Open-Meteo forecast response. */
function pd_infoscreen_parse_openmeteo(string $json): array
{
    $data = json_decode($json, true);
    if (!is_array($data) || !isset($data['current']['temperature_2m'])) {
        $reason = is_array($data) && !empty($data['reason']) ? ': ' . $data['reason'] : '';
        throw new RuntimeException('Onverwacht antwoord van Open-Meteo' . $reason);
    }
    $c = $data['current'];
    [$cat, $desc] = pd_infoscreen_wmo((int)($c['weather_code'] ?? 3));
    $days = [];
    $daily = $data['daily'] ?? [];
    foreach (($daily['time'] ?? []) as $i => $date) {
        [$dCat, $dDesc] = pd_infoscreen_wmo((int)($daily['weather_code'][$i] ?? 3));
        $days[] = [
            'date'        => $date,
            'min'         => isset($daily['temperature_2m_min'][$i]) ? (int)round($daily['temperature_2m_min'][$i]) : null,
            'max'         => isset($daily['temperature_2m_max'][$i]) ? (int)round($daily['temperature_2m_max'][$i]) : null,
            'rain_chance' => isset($daily['precipitation_probability_max'][$i]) ? (int)$daily['precipitation_probability_max'][$i] : null,
            'cat'         => $dCat,
            'desc'        => $dDesc,
        ];
    }
    $wind = pd_infoscreen_num($c['wind_speed_10m'] ?? null);
    return [
        'provider' => 'open-meteo',
        'station'  => null,
        'current'  => [
            'temp'     => round((float)$c['temperature_2m'], 1),
            'feels'    => pd_infoscreen_num($c['apparent_temperature'] ?? null),
            'desc'     => $desc,
            'cat'      => $cat,
            'is_day'   => !isset($c['is_day']) || (int)$c['is_day'] === 1,
            'wind_bft' => pd_infoscreen_beaufort($wind),
            'wind_dir' => pd_infoscreen_compass(pd_infoscreen_num($c['wind_direction_10m'] ?? null)),
            'humidity' => isset($c['relative_humidity_2m']) ? (int)$c['relative_humidity_2m'] : null,
        ],
        'days'     => array_slice($days, 0, 5),
        'report'   => ['title' => '', 'summary' => ''],
    ];
}

/** MET Norway symbol code (without _day/_night) → [category, Dutch text]. */
function pd_infoscreen_met_symbol(string $code): array
{
    $base = preg_replace('/_(day|night|polartwilight)$/', '', strtolower($code));
    $texts = [
        'clearsky' => ['clear', 'Onbewolkt'], 'fair' => ['clear', 'Overwegend zonnig'],
        'partlycloudy' => ['partly', 'Half bewolkt'], 'cloudy' => ['cloudy', 'Bewolkt'], 'fog' => ['fog', 'Mist'],
        'lightrain' => ['drizzle', 'Lichte regen'], 'rain' => ['rain', 'Regen'], 'heavyrain' => ['rain', 'Zware regen'],
        'lightrainshowers' => ['showers', 'Lichte buien'], 'rainshowers' => ['showers', 'Buien'], 'heavyrainshowers' => ['showers', 'Zware buien'],
        'lightsleet' => ['sleet', 'Lichte natte sneeuw'], 'sleet' => ['sleet', 'Natte sneeuw'], 'heavysleet' => ['sleet', 'Zware natte sneeuw'],
        'lightsleetshowers' => ['sleet', 'Lichte buien met natte sneeuw'], 'sleetshowers' => ['sleet', 'Buien met natte sneeuw'],
        'heavysleetshowers' => ['sleet', 'Zware buien met natte sneeuw'],
        'lightsnow' => ['snow', 'Lichte sneeuw'], 'snow' => ['snow', 'Sneeuw'], 'heavysnow' => ['snow', 'Zware sneeuw'],
        'lightsnowshowers' => ['snow', 'Lichte sneeuwbuien'], 'snowshowers' => ['snow', 'Sneeuwbuien'], 'heavysnowshowers' => ['snow', 'Zware sneeuwbuien'],
    ];
    if (isset($texts[$base])) {
        // 2.18.0: at night "zonnig" is odd
        if (str_ends_with(strtolower($code), '_night') && in_array($base, ['clearsky', 'fair'], true)) {
            return ['clear', $base === 'fair' ? 'Overwegend helder' : 'Helder'];
        }
        return $texts[$base];
    }
    if (str_contains($base, 'thunder')) return ['thunder', 'Onweer'];
    foreach (['sleet' => 'Natte sneeuw', 'snow' => 'Sneeuw', 'showers' => 'Buien', 'rain' => 'Regen'] as $word => $text) {
        if (str_contains($base, $word)) return [$word === 'showers' ? 'showers' : $word, $text];
    }
    return ['cloudy', 'Bewolkt'];
}

/** Wind chill (°C) for cold, windy weather; null when it does not apply. */
function pd_infoscreen_wind_chill(float $temp, ?float $kmh): ?float
{
    if ($kmh === null || $temp > 10 || $kmh < 4.8) return null;
    $v = $kmh ** 0.16;
    return round(13.12 + 0.6215 * $temp - 11.37 * $v + 0.3965 * $temp * $v, 1);
}

/**
 * Normalise a MET Norway Locationforecast 2.0 (compact) response. Besides 'current' it
 * keeps 'hours' (the next 36 hourly steps), so the screen can show the weather of the
 * current hour although the data is only fetched every 3 hours.
 */
function pd_infoscreen_parse_metno(string $json, ?int $now = null): array
{
    $data = json_decode($json, true);
    $series = is_array($data) ? ($data['properties']['timeseries'] ?? null) : null;
    if (!is_array($series) || !$series || !isset($series[0]['data']['instant']['details']['air_temperature'])) {
        throw new RuntimeException('Onverwacht antwoord van MET Norway');
    }
    $now = $now ?? time();
    $hours = [];
    $days = [];
    foreach ($series as $step) {
        $ts = strtotime((string)($step['time'] ?? ''));
        $d = $step['data']['instant']['details'] ?? [];
        $temp = pd_infoscreen_num($d['air_temperature'] ?? null);
        if (!$ts || $temp === null) continue;
        $next = $step['data']['next_1_hours'] ?? $step['data']['next_6_hours'] ?? $step['data']['next_12_hours'] ?? null;
        $symbol = (string)($next['summary']['symbol_code'] ?? '');

        // Days in local time: min/max over all steps, the symbol around midday, rain summed
        $date = date('Y-m-d', $ts);
        $hour = (int)date('G', $ts);
        if (!isset($days[$date])) $days[$date] = ['date' => $date, 'min' => $temp, 'max' => $temp, 'rain' => 0.0, 'rain_known' => false, 'sym' => null, 'symDist' => 99];
        $days[$date]['min'] = min($days[$date]['min'], $temp);
        $days[$date]['max'] = max($days[$date]['max'], $temp);
        $daySym = (string)($step['data']['next_6_hours']['summary']['symbol_code'] ?? $symbol);
        if ($daySym !== '' && abs($hour - 11) < $days[$date]['symDist']) {
            $days[$date]['sym'] = $daySym;
            $days[$date]['symDist'] = abs($hour - 11);
        }
        // Rain: the hourly amounts while the steps are hourly, then the 6-hour amounts
        $rain = $step['data']['next_1_hours']['details']['precipitation_amount']
            ?? $step['data']['next_6_hours']['details']['precipitation_amount'] ?? null;
        if ($rain !== null) {
            $days[$date]['rain'] += (float)$rain;
            $days[$date]['rain_known'] = true;
        }

        if (count($hours) < 36 && $ts > $now - 3600 && $symbol !== '') {
            [$cat, $desc] = pd_infoscreen_met_symbol($symbol);
            $kmh = pd_infoscreen_num($d['wind_speed'] ?? null);
            $kmh = $kmh !== null ? $kmh * 3.6 : null;
            $hours[] = [
                'time'     => gmdate('c', $ts),
                'temp'     => round($temp, 1),
                'feels'    => pd_infoscreen_wind_chill($temp, $kmh),
                'desc'     => $desc,
                'cat'      => $cat,
                'is_day'   => !str_ends_with($symbol, '_night'),
                'wind_bft' => pd_infoscreen_beaufort($kmh),
                'wind_dir' => pd_infoscreen_compass(pd_infoscreen_num($d['wind_from_direction'] ?? null)),
                'humidity' => isset($d['relative_humidity']) ? (int)round($d['relative_humidity']) : null,
            ];
        }
    }
    if (!$hours) {
        throw new RuntimeException('MET Norway gaf geen verwachting voor de komende uren');
    }
    $outDays = [];
    foreach ($days as $day) {
        if ($day['date'] < date('Y-m-d', $now) || $day['sym'] === null) continue;
        [$cat, $desc] = pd_infoscreen_met_symbol($day['sym']);
        $outDays[] = [
            'date'        => $day['date'],
            'min'         => (int)round($day['min']),
            'max'         => (int)round($day['max']),
            'rain_chance' => null,
            'rain_mm'     => $day['rain_known'] ? round($day['rain'], 1) : null,
            'cat'         => $cat,
            'desc'        => $desc,
        ];
    }
    return [
        'provider' => 'met-norway',
        'station'  => null,
        'current'  => $hours[0],
        'hours'    => $hours,
        'days'     => array_slice($outDays, 0, 5),
        'report'   => ['title' => '', 'summary' => ''],
    ];
}

/**
 * Weather data for the screen at this moment: with hourly steps (MET Norway) the step of
 * the current hour becomes 'current', and days in the past are dropped.
 */
function pd_infoscreen_weather_now(array $w, ?int $now = null): array
{
    $now = $now ?? time();
    if (!empty($w['hours']) && is_array($w['hours'])) {
        $pick = null;
        foreach ($w['hours'] as $h) {
            $ts = strtotime((string)($h['time'] ?? ''));
            if ($ts && $ts <= $now) $pick = $h;
        }
        if ($pick === null) $pick = $w['hours'][0];
        unset($pick['time']);
        $w['current'] = $pick;
        unset($w['hours']);
    }
    if (!empty($w['days']) && is_array($w['days'])) {
        $today = date('Y-m-d', $now);
        $w['days'] = array_values(array_filter($w['days'], fn($d) => empty($d['date']) || $d['date'] >= $today));
    }
    return $w;
}

/** SQL expression with the minimum minutes between fetches of a source (MET Norway: 3 hours). */
function pd_infoscreen_fetch_interval_sql(): string
{
    return "(CASE WHEN type = 'weather' AND provider = 'met-norway' THEN " . PD_IS_MET_FETCH_MINUTES . " ELSE " . PD_IS_FETCH_MINUTES . " END)";
}

function pd_infoscreen_weather_url(string $provider, float $lat, float $lon): string
{
    if ($provider === 'met-norway') {
        // The terms allow at most 4 decimals
        return 'https://api.met.no/weatherapi/locationforecast/2.0/compact?' . http_build_query([
            'lat' => round($lat, 4),
            'lon' => round($lon, 4),
        ]);
    }
    if ($provider === 'open-meteo') {
        return 'https://api.open-meteo.com/v1/forecast?' . http_build_query([
            'latitude'  => round($lat, 4),
            'longitude' => round($lon, 4),
            'current'   => 'temperature_2m,apparent_temperature,relative_humidity_2m,weather_code,wind_speed_10m,wind_direction_10m,is_day',
            'daily'     => 'weather_code,temperature_2m_max,temperature_2m_min,precipitation_probability_max',
            'timezone'  => 'Europe/Amsterdam',
            'forecast_days' => 5,
        ]);
    }
    return 'https://data.buienradar.nl/2.0/feed/json';
}

function pd_infoscreen_fetch_weather(PDO $db, array $source): array
{
    $provider = (string)$source['provider'];
    if (!isset(PD_IS_WEATHER_PROVIDERS[$provider])) {
        throw new RuntimeException('Onbekende weerbron');
    }
    $lat = (float)$source['latitude'];
    $lon = (float)$source['longitude'];
    $res = pd_infoscreen_http_get(pd_infoscreen_weather_url($provider, $lat, $lon));
    if (!$res['ok']) {
        throw new RuntimeException($res['error']);
    }
    if ($provider === 'met-norway') {
        $weather = pd_infoscreen_parse_metno($res['body']);
    } elseif ($provider === 'open-meteo') {
        $weather = pd_infoscreen_parse_openmeteo($res['body']);
    } else {
        $weather = pd_infoscreen_parse_buienradar($res['body'], $lat, $lon);
    }
    $weather['fetched_at'] = date('c');
    $db->prepare("UPDATE infoscreen_sources SET data_json = ? WHERE id = ?")
       ->execute([json_encode($weather, JSON_UNESCAPED_UNICODE), $source['id']]);
    $msg = 'Weer opgehaald: ' . $weather['current']['temp'] . '°C, ' . $weather['current']['desc'];
    if (!empty($weather['station'])) $msg .= ' (meetstation ' . $weather['station'] . ')';
    return ['message' => $msg, 'count' => 1];
}

// ─────────────────────────────────────────────────────────────────────────────
// Refresh
// ─────────────────────────────────────────────────────────────────────────────

/** Fetch one source now and record the outcome. Returns ['ok' => bool, 'message' => string]. */
function pd_infoscreen_fetch_source(PDO $db, array $source): array
{
    try {
        if ($source['type'] === 'ical') {
            require_once __DIR__ . '/infoscreen_ical.php';
            $result = pd_infoscreen_fetch_ical($db, $source);
        } elseif ($source['type'] === 'weather') {
            $result = pd_infoscreen_fetch_weather($db, $source);
        } elseif (($source['provider'] ?? '') === 'web') {
            require_once __DIR__ . '/infoscreen_web.php';
            $result = pd_infoscreen_fetch_web($db, $source);
        } else {
            $result = pd_infoscreen_fetch_rss($db, $source);
        }
        $db->prepare("UPDATE infoscreen_sources SET last_fetch_at = NOW(), last_ok_at = NOW(), last_status = ? WHERE id = ?")
           ->execute([mb_substr('OK: ' . $result['message'], 0, 255), $source['id']]);
        return ['ok' => true, 'message' => $result['message']];
    } catch (\Throwable $e) {
        $msg = $e instanceof RuntimeException ? $e->getMessage() : 'Onverwachte fout';
        if (!$e instanceof RuntimeException) error_log('infoscreen fetch: ' . $e->getMessage());
        $db->prepare("UPDATE infoscreen_sources SET last_fetch_at = NOW(), last_status = ? WHERE id = ?")
           ->execute([mb_substr('Fout: ' . $msg, 0, 255), $source['id']]);
        return ['ok' => false, 'message' => $msg];
    }
}

/**
 * Fetch every active source that is due. One run at a time (named lock); stops after
 * $maxSeconds so a screen request or a web cron never hangs.
 */
function pd_infoscreen_refresh(PDO $db, bool $force = false, int $maxSeconds = 25): array
{
    if (!pd_infoscreen_ensure_schema($db)) {
        return ['ran' => false, 'results' => []];
    }
    $lock = (int)$db->query("SELECT GET_LOCK('pd_infoscreen_refresh', 0)")->fetchColumn();
    if ($lock !== 1) {
        return ['ran' => false, 'results' => []];
    }
    $results = [];
    $start = microtime(true);
    try {
        $sql = "SELECT * FROM infoscreen_sources WHERE active = 1";
        if (!$force) {
            $sql .= " AND (last_fetch_at IS NULL OR last_fetch_at < NOW() - INTERVAL " . pd_infoscreen_fetch_interval_sql() . " MINUTE)";
        }
        $sql .= " ORDER BY last_fetch_at IS NOT NULL, last_fetch_at";
        foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $source) {
            if (microtime(true) - $start > $maxSeconds) break;
            $results[$source['id']] = pd_infoscreen_fetch_source($db, $source) + ['name' => $source['name']];
        }
    } finally {
        $db->query("SELECT RELEASE_LOCK('pd_infoscreen_refresh')");
    }
    return ['ran' => true, 'results' => $results];
}

/** True when at least one active source is due for a fetch. */
function pd_infoscreen_refresh_due(PDO $db): bool
{
    try {
        return (bool)$db->query("SELECT 1 FROM infoscreen_sources WHERE active = 1
            AND (last_fetch_at IS NULL OR last_fetch_at < NOW() - INTERVAL " . pd_infoscreen_fetch_interval_sql() . " MINUTE) LIMIT 1")->fetchColumn();
    } catch (\Throwable $e) {
        return false;
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// Screen data
// ─────────────────────────────────────────────────────────────────────────────

/** Location names a user's screen is set to (empty array = all locations). */
function pd_infoscreen_user_locations(PDO $db, int $userId): array
{
    $stmt = $db->prepare("SELECT features FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $features = json_decode((string)$stmt->fetchColumn(), true);
    $locs = is_array($features['locations'] ?? null) ? $features['locations'] : [];
    return array_values(array_filter(array_map('strval', $locs), fn($l) => $l !== ''));
}

/** One message as the screen gets it, or null when it cannot be shown (a video without a valid link, a poster without image). */
function pd_infoscreen_message_out(array $m, string $baseUrl): ?array
{
    $kind = isset(PD_IS_KINDS[$m['kind'] ?? '']) ? $m['kind'] : 'message';
    $video = $kind === 'video' ? pd_infoscreen_video($m['video_url'] ?? null, $baseUrl) : null;
    if ($kind === 'video' && !$video) return null;
    if ($kind === 'poster' && !$m['image_path']) return null;
    $photos = $kind === 'gallery' ? pd_infoscreen_gallery($m['gallery'] ?? null) : [];
    if ($kind === 'gallery' && !$photos) return null;
    $abs = fn(string $p) => $baseUrl . '/' . ltrim($p, '/');
    return [
        'id'       => (int)$m['id'],
        'kind'     => $kind,
        'video'    => $video ? ['type' => $video['type'], 'src' => $video['src']] : null,
        // Weekly schedule (2.13.0): the screen checks it itself, so it switches on time between fetches
        'days'     => $m['days'] ? array_map('intval', explode(',', $m['days'])) : null,
        'from'     => $m['time_from'] ? substr($m['time_from'], 0, 5) : null,
        'to'       => $m['time_to'] ? substr($m['time_to'], 0, 5) : null,
        'title'    => $m['title'],
        'body'     => (string)$m['body'],
        'image'    => $photos ? $abs($photos[0]) : ($m['image_path'] ? $abs($m['image_path']) : null),
        // 2.16.0: whole screen, and the photos of a photo report
        'full'     => in_array($kind, PD_IS_FULL_KINDS, true) && !empty($m['full_screen']),
        'photos'   => $photos ? array_map($abs, $photos) : null,
        'photo_seconds' => $photos ? max(2, min(60, (int)($m['photo_seconds'] ?? PD_IS_GALLERY_SECONDS) ?: PD_IS_GALLERY_SECONDS)) : null,
        'show_title' => $photos ? (int)($m['show_title'] ?? 1) === 1 : null,
        'layout'   => isset(PD_IS_IMAGE_LAYOUTS[$m['image_layout'] ?? '']) ? $m['image_layout'] : 'left',
        'fit'      => ($m['image_fit'] ?? '') === 'contain' ? 'contain' : 'cover',
        'size'     => max(30, min(70, (int)($m['image_size'] ?? 50))),
        'duration' => $m['duration_seconds'] ? (int)$m['duration_seconds'] : null,
        'priority' => (int)$m['priority'] === 1,
        'color'    => isset(PD_IS_MESSAGE_COLORS[$m['color']]) ? $m['color'] : 'blauw',
        // QR code in the corner (2.14.0), only on messages and posters
        'qr'       => $kind !== 'video' && !empty($m['qr_url']) && ($qr = pd_infoscreen_qr_image((string)$m['qr_url']))
            ? ['img' => $qr, 'label' => (string)($m['qr_label'] ?? '') !== '' ? $m['qr_label'] : 'Scan mij'] : null,
    ];
}

/** Parts a screen can switch on or off itself (Infoscherm › Schermen): settings key => features key */
const PD_IS_SCREEN_PARTS = ['news_slides' => 'news', 'weather_slide' => 'weather', 'agenda_slide' => 'agenda', 'ticker' => 'ticker',
    'birthday_slide' => 'birthdays', 'bhv_card' => 'bhv'];
/** Labels in the Schermen tab (2.14.0: also news, weather, agenda and ticker per screen); the last two need employees */
const PD_IS_SCREEN_PART_LABELS = ['news' => ['news_slides', "Nieuwsdia's"], 'weather' => ['weather_slide', 'Weerdia'], 'agenda' => ['agenda_slide', 'Agendadia'],
    'ticker' => ['ticker', 'Nieuwsbalk'], 'birthdays' => ['birthday_slide', 'Vandaag jarig'], 'bhv' => ['bhv_card', 'BHV aanwezig']];

/**
 * Per-screen choices from users.features.infoscreenParts: ['birthday_slide' => '1'|'0', ...].
 * Missing or "default" = follow the setting under Weergave.
 */
function pd_infoscreen_screen_overrides(?string $featuresJson): array
{
    $parts = (json_decode((string)$featuresJson, true) ?: [])['infoscreenParts'] ?? [];
    $out = [];
    foreach (PD_IS_SCREEN_PARTS as $setting => $key) {
        $v = is_array($parts) ? ($parts[$key] ?? null) : null;
        if ($v === 'on' || $v === 'off') $out[$setting] = $v === 'on' ? '1' : '0';
    }
    return $out;
}

/** Huisstijl chosen for a screen (users.features.infoscreenBrand): null = automatic, '' = organisation, or a location. */
function pd_infoscreen_screen_brand(?string $featuresJson): ?string
{
    $v = (json_decode((string)$featuresJson, true) ?: [])['infoscreenBrand'] ?? null;
    return is_string($v) ? $v : null;
}

/** Playlist chosen for a screen account (users.features.infoscreenPlaylist, 2.14.0): null = everything of its locations. */
function pd_infoscreen_screen_playlist(?string $featuresJson): ?int
{
    $v = (json_decode((string)$featuresJson, true) ?: [])['infoscreenPlaylist'] ?? null;
    return is_int($v) && $v > 0 ? $v : null;
}

/** Value for users.features.infoscreenParts from form input ('default' | 'on' | 'off' per part). */
function pd_infoscreen_screen_parts_clean(array $input): array
{
    $out = [];
    foreach (PD_IS_SCREEN_PARTS as $key) {
        $v = $input[$key] ?? 'default';
        if ($v === 'on' || $v === 'off') $out[$key] = $v;
    }
    return $out;
}

/**
 * Everything a screen needs, already filtered for its locations.
 * $playlistId (2.14.0): the screen shows that playlist (in its own order) instead of the messages of its locations.
 */
function pd_infoscreen_screen_data(PDO $db, array $locations, string $baseUrl = '', array $overrides = [], ?string $brandChoice = null, ?int $playlistId = null): array
{
    $settings = pd_infoscreen_settings($db);
    foreach ($overrides as $k => $v) {
        if (isset(PD_IS_SCREEN_PARTS[$k])) $settings[$k] = $v === '1' ? '1' : '0';
    }
    // Edition "alleen infoscherm" (2.11.0): no employees, so no BHV block and no birthdays
    if (pd_infoscreen_only($db)) {
        $settings['bhv_card'] = '0';
        $settings['birthday_slide'] = '0';
    }

    // Messages within their time window, for this screen's locations, or the screen's playlist
    $inPlaylist = false;
    if ($playlistId) {
        $stmt = $db->prepare("SELECT m.* FROM infoscreen_playlist_items i JOIN infoscreen_messages m ON m.id = i.message_id
            WHERE i.playlist_id = ? AND m.active = 1 AND (m.starts_at IS NULL OR m.starts_at <= NOW()) AND (m.ends_at IS NULL OR m.ends_at >= NOW())
            ORDER BY i.sort_order, i.message_id LIMIT 300");
        $stmt->execute([$playlistId]);
        $inPlaylist = (bool)$db->query("SELECT COUNT(*) FROM infoscreen_playlists WHERE id = " . (int)$playlistId)->fetchColumn();
    }
    if (!$inPlaylist) {
        $stmt = $db->query("SELECT * FROM infoscreen_messages
            WHERE active = 1 AND (starts_at IS NULL OR starts_at <= NOW()) AND (ends_at IS NULL OR ends_at >= NOW())
            ORDER BY priority DESC, sort_order, id DESC LIMIT 300");
    }
    $messages = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
        if (!$inPlaylist && !pd_infoscreen_locs_match(pd_infoscreen_locs($m['locations']), $locations)) continue;
        if (count($messages) >= 50) break;
        $out = pd_infoscreen_message_out($m, $baseUrl);
        if ($out) $messages[] = $out;
    }
    $branding = pd_branding_resolve(pd_branding_rows($db), $locations, $settings['theme'], $baseUrl, $settings['title'], $brandChoice);

    // Sources
    $stmt = $db->query("SELECT * FROM infoscreen_sources WHERE active = 1 ORDER BY sort_order, id");
    $news = [];
    $weather = null;
    $calendars = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $srcLocs = pd_infoscreen_locs($s['locations']);
        if (!pd_infoscreen_locs_match($srcLocs, $locations)) continue;
        if ($s['type'] === 'ical') {
            $calendars[(int)$s['id']] = $s['attribution'] !== null && $s['attribution'] !== '' ? $s['attribution'] : $s['name'];
            continue;
        }
        if ($s['type'] === 'weather') {
            // A screen set to certain locations prefers the weather place of its location; a screen
            // for all locations prefers the place set for "all locations".
            $data = json_decode((string)$s['data_json'], true);
            if (!is_array($data)) continue;
            $specific = $srcLocs !== [];
            $better = $weather !== null
                && ($locations ? ($specific && !$weather['_specific']) : (!$specific && $weather['_specific']));
            if ($weather === null || $better) {
                $weather = $data + [
                    'place'       => $s['name'],
                    'attribution' => PD_IS_WEATHER_PROVIDERS[$s['provider']]['attribution'] ?? '',
                    '_specific'   => $specific,
                ];
            }
            continue;
        }
        $items = $db->prepare("SELECT title, summary, image_url, published_at FROM infoscreen_items
            WHERE source_id = ? ORDER BY published_at DESC, id DESC LIMIT " . max(1, min(30, (int)$s['max_items'])));
        $items->execute([$s['id']]);
        foreach ($items->fetchAll(PDO::FETCH_ASSOC) as $it) {
            $news[] = [
                'title'     => $it['title'],
                'summary'   => (string)$it['summary'],
                'image'     => (int)$s['show_images'] === 1 ? $it['image_url'] : null,
                'source'    => $s['attribution'] !== null && $s['attribution'] !== '' ? $s['attribution'] : $s['name'],
                'published' => $it['published_at'],
            ];
        }
    }
    if ($weather) {
        unset($weather['_specific']);
        $weather = pd_infoscreen_weather_now($weather);
    }

    // Agenda: what is still going on or starts within the set number of days (Amsterdam time)
    $agenda = [];
    if ($calendars) {
        $tz = new DateTimeZone('Europe/Amsterdam');
        $now = new DateTimeImmutable('now', $tz);
        $until = $now->setTime(0, 0)->modify('+' . max(1, (int)$settings['agenda_days']) . ' days');
        $ids = implode(',', array_keys($calendars));
        $ev = $db->prepare("SELECT source_id, title, place, starts_at, ends_at, all_day FROM infoscreen_events
            WHERE source_id IN ($ids) AND starts_at < ? AND (ends_at > ? OR (ends_at IS NULL AND starts_at >= ?))
            ORDER BY starts_at, title LIMIT 60");
        $nowStr = $now->format('Y-m-d H:i:s');
        $ev->execute([$until->format('Y-m-d H:i:s'), $nowStr, $now->setTime(0, 0)->format('Y-m-d H:i:s')]);
        foreach ($ev->fetchAll(PDO::FETCH_ASSOC) as $e) {
            $agenda[] = [
                'title'    => $e['title'],
                'place'    => $e['place'],
                'start'    => $e['starts_at'],
                'end'      => $e['ends_at'],
                'all_day'  => (int)$e['all_day'] === 1,
                'calendar' => count($calendars) > 1 ? $calendars[(int)$e['source_id']] : null,
            ];
        }
    }

    return [
        'settings' => [
            'title'          => $branding['title'],
            'slide_seconds'  => (int)$settings['slide_seconds'],
            'slide_order'    => $settings['slide_order'] === 'random' ? 'random' : 'continue',
            'news_slides'    => $settings['news_slides'] === '1',
            'news_slide_max' => (int)$settings['news_slide_max'],
            'weather_slide'  => $settings['weather_slide'] === '1',
            'ticker'         => $settings['ticker'] === '1',
            'ticker_speed'   => (int)$settings['ticker_speed'],
            'sidebar'        => $settings['sidebar'] === '1',
            'theme'          => $settings['theme'],
            'show_clock'     => $settings['show_clock'] === '1',
            'agenda_sidebar' => $settings['agenda_sidebar'] === '1',
            'agenda_slide'   => $settings['agenda_slide'] === '1',
            'agenda_days'    => (int)$settings['agenda_days'],
            'bhv_card'       => $settings['bhv_card'] === '1',
            'bhv_names'      => $settings['bhv_names'] === '1',
            'birthday_slide' => $settings['birthday_slide'] === '1',
        ],
        'branding'  => $branding,
        'messages'  => $messages,
        'agenda'    => $agenda,
        'news'      => $news,
        'weather'   => $weather,
        'bhv'       => $settings['bhv_card'] === '1'
            ? pd_infoscreen_bhv_present($db, $locations, $settings['bhv_names'] === '1')
            : null,
        'birthdays' => $settings['birthday_slide'] === '1' ? pd_infoscreen_birthdays($db, $locations) : [],
        // Opening hours (2.14.0): outside them the screen shows a quiet clock; null = always on
        'hours'     => pd_infoscreen_screen_hours(pd_infoscreen_hours_rows($db), $locations),
        'playlist'  => $inPlaylist ? (int)$playlistId : null,
    ];
}

/** Short display name: first name + initial of the surname ("Eva S."). */
function pd_infoscreen_short_name(array $emp): string
{
    $first = trim((string)($emp['voornaam'] ?? ''));
    $last  = trim((string)($emp['achternaam'] ?? ''));
    if ($first === '') {
        $parts = preg_split('/\s+/', trim((string)($emp['naam'] ?? '')));
        $first = (string)array_shift($parts);
        $last  = (string)end($parts);
    }
    if ($first === '') return '';
    // surname may start with a prefix ("van der Berg"): use the first capital
    $initial = preg_match('/\p{Lu}/u', $last, $m) ? $m[0] : mb_strtoupper(mb_substr($last, 0, 1));
    return $initial !== '' ? $first . ' ' . $initial . '.' : $first;
}

/**
 * BHV'ers who are checked in at the screen's locations: status IN without an extra status
 * (the extra buttons such as "Thuiswerken" or "Vakantie" also set IN, but the person is
 * not in the building — when in doubt the screen rather shows too few than too many). Returns ['count' => n, 'names' => [...]] (names empty when hidden).
 */
function pd_infoscreen_bhv_present(PDO $db, array $locations, bool $withNames): array
{
    $sql = "SELECT voornaam, achternaam, naam FROM employees
            WHERE actief = 1 AND bhv = 'Ja' AND status = 'IN' AND (sub_status IS NULL OR sub_status = '')";
    $params = [];
    if ($locations) {
        $sql .= " AND locatie IN (" . implode(',', array_fill(0, count($locations), '?')) . ")";
        $params = array_values($locations);
    }
    $sql .= " ORDER BY voornaam, achternaam";
    try {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return ['count' => 0, 'names' => []];
    }
    $names = $withNames ? array_values(array_filter(array_map('pd_infoscreen_short_name', $rows))) : [];
    return ['count' => count($rows), 'names' => array_slice($names, 0, 12)];
}

/**
 * Employees whose birthday (MM-DD, opt-in per employee) is today in Amsterdam, for the
 * screen's locations (home location, otherwise current location). 29 February is
 * celebrated on 28 February in other years.
 */
function pd_infoscreen_birthdays(PDO $db, array $locations, ?DateTimeImmutable $today = null): array
{
    $today = $today ?? new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam'));
    $days = [$today->format('m-d')];
    if ($today->format('m-d') === '02-28' && !$today->format('L')) {
        $days[] = '02-29';
    }
    $sql = "SELECT voornaam, achternaam, naam FROM employees
            WHERE actief = 1 AND verjaardag IN (" . implode(',', array_fill(0, count($days), '?')) . ")";
    $params = $days;
    if ($locations) {
        $sql .= " AND COALESCE(NULLIF(home_locatie, ''), locatie) IN ("
              . implode(',', array_fill(0, count($locations), '?')) . ")";
        $params = array_merge($params, array_values($locations));
    }
    $sql .= " ORDER BY voornaam, achternaam LIMIT 20";
    try {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return array_values(array_filter(array_map('pd_infoscreen_short_name', $stmt->fetchAll(PDO::FETCH_ASSOC))));
    } catch (\Throwable $e) {
        return []; // column not migrated yet
    }
}

/** Image placement of a message from the form: [layout, fit, size]. */
function pd_infoscreen_image_options_from_post(array $post): array
{
    return [
        isset(PD_IS_IMAGE_LAYOUTS[$post['image_layout'] ?? '']) ? $post['image_layout'] : 'left',
        ($post['image_fit'] ?? '') === 'contain' ? 'contain' : 'cover',
        max(30, min(70, (int)($post['image_size'] ?? 50))),
    ];
}

/** Message colour from the form (default: the huisstijl colour). */
function pd_infoscreen_color_from_post(array $post): string
{
    return isset(PD_IS_MESSAGE_COLORS[$post['color'] ?? '']) ? $post['color'] : 'huisstijl';
}

/**
 * Form fields for colour and image placement of a message, with a small live preview.
 * $m: the message row. $brand: resolved huisstijl (for the two huisstijl colours).
 */
function pd_infoscreen_message_style_fields(array $m, array $brand): string
{
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $swatch = function (string $key) use ($brand): string {
        if ($key === 'huisstijl') return $brand['primary']['bg'];
        if ($key === 'accent') return $brand['accent']['bg'];
        return PD_IS_MESSAGE_COLORS[$key][1];
    };
    $colors = '';
    foreach (PD_IS_MESSAGE_COLORS as $key => [$label]) {
        $colors .= '<label><input type="radio" name="color" value="' . $key . '"' . (($m['color'] ?? 'huisstijl') === $key ? ' checked' : '')
                 . ' data-hex="' . $h($swatch($key)) . '" data-text="' . $h(pd_color_text_on($swatch($key))) . '"><span><i style="background:' . $h($swatch($key)) . '"></i>'
                 . $h($label) . '</span></label>';
    }
    $layouts = '';
    foreach (PD_IS_IMAGE_LAYOUTS as $key => $label) {
        $layouts .= '<option value="' . $key . '"' . (($m['image_layout'] ?? 'left') === $key ? ' selected' : '') . '>' . $h($label) . '</option>';
    }
    $fits = '';
    foreach (PD_IS_IMAGE_FITS as $key => $label) {
        $fits .= '<option value="' . $key . '"' . (($m['image_fit'] ?? 'cover') === $key ? ' selected' : '') . '>' . $h($label) . '</option>';
    }
    $size = max(30, min(70, (int)($m['image_size'] ?? 50)));
    return '<div class="full">
        <label class="f">Achtergrondkleur</label>
        <div class="colors">' . $colors . '</div>
        <div class="help">Huisstijl en Accent zijn de kleuren van de huisstijl van het scherm; elke locatie toont ze in de eigen huisstijl.</div>
    </div>
    <div class="full msg-layout" data-msg-layout>
        <div class="msg-layout-fields">
            <div><label class="f" for="image_layout">Plaats van de afbeelding</label><select id="image_layout" name="image_layout">' . $layouts . '</select></div>
            <div><label class="f" for="image_fit">Afbeelding</label><select id="image_fit" name="image_fit">' . $fits . '</select></div>
            <div><label class="f" for="image_size">Grootte: <output data-size-out>' . $size . '%</output> van de dia</label>
                <input type="range" id="image_size" name="image_size" min="30" max="70" step="5" value="' . $size . '"></div>
            <div class="help">Liggende foto die aan de zijkanten wordt afgekapt? Kies <b>Boven</b>, of <b>Helemaal tonen</b>. Een bericht zonder tekst toont de afbeelding altijd over de hele dia.</div>
        </div>
        <div class="msg-mini" data-mini><div class="mm-img"></div><div class="mm-text"><b data-mini-title>Titel</b><span>Tekst van het bericht…</span></div></div>
    </div>';
}

function pd_infoscreen_message_style_css(): string
{
    return '<style>
.msg-layout { display: grid; grid-template-columns: minmax(0, 1fr) 240px; gap: 18px; align-items: start; }
@media (max-width: 700px) { .msg-layout { grid-template-columns: 1fr; } }
.msg-layout-fields { display: grid; gap: 10px; }
.msg-layout input[type=range] { width: 100%; }
.msg-mini { aspect-ratio: 16 / 9; border-radius: 8px; overflow: hidden; display: flex; position: relative; background: #1d4ed8; color: #fff; font-size: 11px; }
.msg-mini .mm-img { background: #9ca3af center / cover no-repeat; flex: 0 0 50%; }
.msg-mini .mm-text { flex: 1; display: flex; flex-direction: column; justify-content: center; gap: 3px; padding: 8px 10px; min-width: 0; }
.msg-mini b { font-size: 13px; line-height: 1.15; overflow: hidden; text-overflow: ellipsis; }
.msg-mini.l-right { flex-direction: row-reverse; } .msg-mini.l-top { flex-direction: column; }
.msg-mini.l-full .mm-img { position: absolute; inset: 0; }
.msg-mini.l-full .mm-text { position: absolute; left: 0; right: 0; bottom: 0; background: linear-gradient(transparent, rgba(0,0,0,.75)); color: #fff; }
.msg-mini.f-contain .mm-img { background-size: contain; background-color: rgba(0,0,0,.25); }
.msg-mini.no-img .mm-img { display: none; } .msg-mini.no-img .mm-text { align-items: center; text-align: center; }
</style>';
}

function pd_infoscreen_message_style_js(): string
{
    return <<<'JS'
<script>
(function () {
    const box = document.querySelector('[data-msg-layout]');
    if (!box) return;
    const form = box.closest('form');
    const mini = box.querySelector('[data-mini]');
    const img = mini.querySelector('.mm-img');
    const file = form.querySelector('input[type=file][name=image]');
    const current = form.querySelector('.current-img img');
    let src = current ? current.src : '';
    if (file) file.addEventListener('change', () => { if (file.files[0]) src = URL.createObjectURL(file.files[0]); update(); });
    function update() {
        const layout = form.elements.image_layout.value, fit = form.elements.image_fit.value, size = form.elements.image_size.value;
        const removed = form.elements.remove_image && form.elements.remove_image.checked;
        const has = !!src && !removed;
        mini.className = 'msg-mini l-' + layout + ' f-' + fit + (has ? '' : ' no-img');
        img.style.backgroundImage = has ? 'url("' + src + '")' : 'none';
        img.style.flexBasis = size + '%';
        box.querySelector('[data-size-out]').textContent = size + '%';
        const c = form.querySelector('input[name=color]:checked');
        if (c) { mini.style.background = c.dataset.hex; mini.style.color = c.dataset.text; }
        const t = form.elements.title ? form.elements.title.value.trim() : '';
        mini.querySelector('[data-mini-title]').textContent = t || 'Titel';
        ['image_fit', 'image_size'].forEach((n) => { form.elements[n].disabled = !has; });
        form.elements.image_layout.disabled = !has;
    }
    form.addEventListener('input', update);
    form.addEventListener('change', update);
    update();
})();
</script>
JS;
}

/**
 * Store an uploaded message image. Returns the relative path. Throws RuntimeException.
 * 2.12.0: made smaller (at most 1920 px), checked against the storage limit of the
 * message's locations ($locationsJson, null = organisation) and registered in the media library.
 */
function pd_infoscreen_store_upload(array $file, string $appRoot, ?PDO $db = null, ?string $locationsJson = null, int $userId = 0): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException(($file['error'] ?? 0) === UPLOAD_ERR_INI_SIZE || ($file['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE
            ? 'Afbeelding is te groot voor deze server (maximaal ' . pd_media_size(pd_media_php_limit()) . ')' : 'Uploaden mislukt');
    }
    if ($file['size'] > 15 * 1024 * 1024) {
        throw new RuntimeException('Afbeelding is te groot (maximaal 15 MB)');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'][$mime] ?? null;
    if ($ext === null || @getimagesize($file['tmp_name']) === false) {
        throw new RuntimeException('Alleen afbeeldingen zijn toegestaan (JPG, PNG, GIF of WEBP)');
    }
    $dir = rtrim($appRoot, '/') . '/' . PD_IS_UPLOAD_DIR;
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Map voor afbeeldingen kon niet worden aangemaakt');
    }
    pd_media_shrink($file['tmp_name']);
    clearstatcache(true, $file['tmp_name']);
    $bytes = (int)filesize($file['tmp_name']);
    if ($bytes > 5 * 1024 * 1024) {
        throw new RuntimeException('Afbeelding is te groot (maximaal 5 MB; deze server kan hem niet verkleinen)');
    }
    if ($db) pd_media_check_quota($db, $appRoot, $locationsJson, $bytes);
    $name = 'bericht_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name) && !rename($file['tmp_name'], $dir . '/' . $name)) {
        throw new RuntimeException('Afbeelding kon niet worden opgeslagen');
    }
    if ($db) pd_media_register($db, $appRoot, PD_IS_UPLOAD_DIR . '/' . $name, $locationsJson, $userId, (string)($file['name'] ?? ''));
    return PD_IS_UPLOAD_DIR . '/' . $name;
}

/**
 * Where a video comes from: an uploaded file (uploads/media/…), YouTube or Vimeo.
 * Returns ['type' => 'file'|'youtube'|'vimeo', 'src' => URL for the screen, 'id' => …] or null.
 * Embeds are muted, start by themselves, loop and show no controls (a screen has no sound or mouse).
 */
function pd_infoscreen_video(?string $url, string $baseUrl = ''): ?array
{
    $url = trim((string)$url);
    if ($url === '') return null;
    if (preg_match('~^' . preg_quote(PD_IS_VIDEO_DIR, '~') . '/[A-Za-z0-9_.-]+\.(mp4|webm)$~', $url)) {
        return ['type' => 'file', 'src' => rtrim($baseUrl, '/') . '/' . $url, 'id' => $url];
    }
    if (preg_match('~^https?://(?:www\.|m\.)?(?:youtube\.com/(?:watch\?(?:.*&)?v=|shorts/|embed/|live/)|youtu\.be/|youtube-nocookie\.com/embed/)([A-Za-z0-9_-]{11})~i', $url, $m)) {
        $id = $m[1];
        return ['type' => 'youtube', 'id' => $id, 'src' => 'https://www.youtube-nocookie.com/embed/' . $id
            . '?autoplay=1&mute=1&controls=0&loop=1&playlist=' . $id . '&playsinline=1&rel=0&modestbranding=1&iv_load_policy=3&disablekb=1'];
    }
    if (preg_match('~^https?://(?:www\.|player\.)?vimeo\.com/(?:video/|channels/[^/]+/)?(\d{5,12})(?:/([0-9a-f]{6,20}))?~i', $url, $m)) {
        $hash = !empty($m[2]) ? '&h=' . $m[2] : '';
        return ['type' => 'vimeo', 'id' => $m[1], 'src' => 'https://player.vimeo.com/video/' . $m[1] . '?autoplay=1&muted=1&loop=1&background=1&dnt=1' . $hash];
    }
    return null;
}

/** Make sure an uploaded video can be played: the uploads/.htaccess only allows images. */
function pd_infoscreen_video_dir(string $appRoot): string
{
    $dir = rtrim($appRoot, '/') . '/' . PD_IS_VIDEO_DIR;
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Map voor video\'s kon niet worden aangemaakt');
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "# PeopleDisplay: short videos for the infoscreen (2.13.0)\n"
            . "Options -Indexes\n"
            . "<FilesMatch \"\\.ph(p[3-7]?|tml|ar)$\">\n    Require all denied\n</FilesMatch>\n"
            . "<FilesMatch \"\\.(mp4|webm)$\">\n    Require all granted\n</FilesMatch>\n"
            . "<IfModule mod_headers.c>\n    <FilesMatch \"\\.(mp4|webm)$\">\n        Header set Content-Disposition \"inline\"\n    </FilesMatch>\n</IfModule>\n");
    }
    return $dir;
}

/**
 * Store an uploaded video (MP4 or WEBM, at most PD_IS_VIDEO_MAX_MB), within the storage limit of
 * the message's locations, and register it in the media library. Returns the relative path.
 */
function pd_infoscreen_store_video(array $file, string $appRoot, PDO $db, ?string $locationsJson, int $userId): string
{
    $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        throw new RuntimeException('De video is te groot voor deze server (maximaal ' . pd_media_size(pd_media_php_limit())
            . '). Maak hem korter of kleiner, of zet hem op YouTube of Vimeo en plak de link.');
    }
    if ($err !== UPLOAD_ERR_OK) throw new RuntimeException('Uploaden van de video mislukt');
    if ($file['size'] > PD_IS_VIDEO_MAX_MB * 1048576) {
        throw new RuntimeException('De video is te groot (maximaal ' . PD_IS_VIDEO_MAX_MB . ' MB). Maak hem korter of kleiner, of zet hem op YouTube of Vimeo en plak de link.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext = ['video/mp4' => 'mp4', 'video/webm' => 'webm', 'audio/mp4' => 'mp4', 'video/x-m4v' => 'mp4'][$mime] ?? null;
    if ($ext === null) {
        throw new RuntimeException('Alleen MP4 of WEBM' . ($mime === 'video/quicktime' ? ' (een .mov van een iPhone: zet hem eerst om naar MP4)' : '') . '.');
    }
    pd_media_check_quota($db, $appRoot, $locationsJson, (int)$file['size']);
    $dir = pd_infoscreen_video_dir($appRoot);
    $name = 'video_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name) && !rename($file['tmp_name'], $dir . '/' . $name)) {
        throw new RuntimeException('De video kon niet worden opgeslagen');
    }
    pd_media_register($db, $appRoot, PD_IS_VIDEO_DIR . '/' . $name, $locationsJson, $userId, (string)($file['name'] ?? ''));
    return PD_IS_VIDEO_DIR . '/' . $name;
}

/** Weekly schedule from the form: [days or null, from or null, to or null]. Throws RuntimeException. */
function pd_infoscreen_schedule_from_post(array $post): array
{
    $days = array_values(array_unique(array_filter(array_map('intval', (array)($post['days'] ?? [])), fn($d) => $d >= 1 && $d <= 7)));
    sort($days);
    if (!$days) throw new RuntimeException('Kies minimaal één dag waarop het bericht getoond wordt.');
    $time = function ($v): ?string {
        $v = trim((string)$v);
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v . ':00' : null;
    };
    $from = $time($post['time_from'] ?? '');
    $to = $time($post['time_to'] ?? '');
    if (($from === null) !== ($to === null)) throw new RuntimeException('Vul bij de tijden zowel "van" als "tot" in, of laat ze allebei leeg.');
    if ($from !== null && $to <= $from) throw new RuntimeException('De eindtijd moet na de begintijd liggen (bijv. 11:00 tot 14:00).');
    return [count($days) === 7 ? null : implode(',', $days), $from, $to];
}

/** "ma–vr 11:00–14:00", "za, zo", "elke dag 08:00–12:00", or '' for always. */
function pd_infoscreen_schedule_label(?string $days, ?string $from, ?string $to): string
{
    $list = $days ? array_map('intval', explode(',', $days)) : [];
    $d = '';
    if ($list) {
        sort($list);
        $run = count($list) > 2 && $list === range($list[0], end($list));
        $d = $run ? PD_IS_DAYS[$list[0]] . '–' . PD_IS_DAYS[end($list)] : implode(', ', array_map(fn($x) => PD_IS_DAYS[$x] ?? '', $list));
    }
    $t = $from && $to ? substr($from, 0, 5) . '–' . substr($to, 0, 5) : '';
    if ($d === '' && $t === '') return '';
    return trim(($d !== '' ? $d : 'elke dag') . ' ' . $t);
}

/** Is a scheduled message on now (Europe/Amsterdam)? */
function pd_infoscreen_schedule_now(?string $days, ?string $from, ?string $to, ?DateTimeImmutable $now = null): bool
{
    $now ??= new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam'));
    if ($days && !in_array((int)$now->format('N'), array_map('intval', explode(',', $days)), true)) return false;
    if ($from && $to) {
        $t = $now->format('H:i:s');
        if ($t < $from || $t >= $to) return false;
    }
    return true;
}

// ─────────────────────────────────────────────────────────────────────────────
// QR code and opening hours (2.14.0)
// ─────────────────────────────────────────────────────────────────────────────

/** A link for a QR code: http(s) only. Returns the cleaned link, '' for none, or null when it is not a web address. */
function pd_infoscreen_qr_clean(?string $url): ?string
{
    $url = trim((string)$url);
    if ($url === '') return '';
    if (!preg_match('~^https?://[^\s<>"]+$~i', $url) || strlen($url) > 500) return null;
    return $url;
}

/** QR code as an image (data URI with an SVG), made on this server: the link never goes to another service. */
function pd_infoscreen_qr_image(string $url): ?string
{
    static $cache = [];
    if (isset($cache[$url])) return $cache[$url];
    $tcpdf = dirname(__DIR__) . '/tcpdf/tcpdf_barcodes_2d.php';
    if (!is_file($tcpdf)) return null;
    try {
        require_once $tcpdf;
        $svg = (new TCPDF2DBarcode($url, 'QRCODE,M'))->getBarcodeSVGcode(4, 4, 'black');
    } catch (\Throwable $e) {
        error_log('infoscreen qr: ' . $e->getMessage());
        return null;
    }
    $svg = preg_replace(['/^<\?xml[^>]*\?>\s*/', '/<!DOCTYPE[^>]*>\s*/', '~<desc>.*?</desc>~s'], '', $svg);
    if (preg_match('/<svg width="(\d+(?:\.\d+)?)" height="(\d+(?:\.\d+)?)"/', $svg, $m)) {
        $svg = str_replace($m[0], '<svg viewBox="0 0 ' . $m[1] . ' ' . $m[2] . '" shape-rendering="crispEdges"', $svg);
    }
    return $cache[$url] = 'data:image/svg+xml;base64,' . base64_encode($svg);
}

/** "8:00-17:30", "8-17.30", "08:00 – 17:30" → "08:00-17:30"; '' / "dicht" / "gesloten" → '' (closed); anything else → null. */
function pd_infoscreen_hours_clean(?string $text): ?string
{
    $t = mb_strtolower(trim((string)$text));
    if ($t === '' || in_array($t, ['dicht', 'gesloten', 'closed', '-', '–'], true)) return '';
    if (!preg_match('/^(\d{1,2})(?:[:.](\d{2}))?\s*[-–tot]+\s*(\d{1,2})(?:[:.](\d{2}))?$/u', $t, $m)) return null;
    [$h1, $m1, $h2, $m2] = [(int)$m[1], (int)($m[2] ?? 0), (int)$m[3], (int)($m[4] ?? 0)];
    if ($h1 > 23 || $m1 > 59 || $h2 > 24 || $m2 > 59 || ($h2 === 24 && $m2 > 0)) return null;
    $from = sprintf('%02d:%02d', $h1, $m1);
    $to = $h2 === 24 ? '24:00' : sprintf('%02d:%02d', $h2, $m2);
    return $to > $from ? $from . '-' . $to : null;
}

/** Opening hours per location: [location => [weekday 1-7 => "08:00-17:30"]] ('' = organisation). */
function pd_infoscreen_hours_rows(PDO $db): array
{
    $out = [];
    try {
        foreach ($db->query("SELECT location_name, hours FROM infoscreen_hours") as $r) {
            $h = json_decode((string)$r['hours'], true);
            $out[(string)$r['location_name']] = is_array($h) ? $h : [];
        }
    } catch (\Throwable $e) {
        // table not created yet
    }
    return $out;
}

/**
 * When a screen is on: per weekday the opening times of its locations together, or null = always.
 * A screen is on when at least one of its locations is open; a location without opening hours is always open.
 * A screen for all locations uses the opening hours of the organisation.
 */
function pd_infoscreen_screen_hours(array $rows, array $screenLocs): ?array
{
    $locs = $screenLocs ?: [''];
    $days = [];
    foreach ($locs as $l) {
        if (!isset($rows[$l])) return null;
        foreach ($rows[$l] as $day => $range) {
            if (!preg_match('/^(\d{2}:\d{2})-(\d{2}:\d{2})$/', (string)$range, $m)) continue;
            $days[(int)$day][] = [$m[1], $m[2]];
        }
    }
    $out = [];
    foreach (range(1, 7) as $d) {
        $out[(string)$d] = $days[$d] ?? [];
    }
    return $out;
}

/** Is a screen with these hours on at $now (Europe/Amsterdam)? */
function pd_infoscreen_hours_open(?array $hours, ?DateTimeImmutable $now = null): bool
{
    if ($hours === null) return true;
    $now ??= new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam'));
    $t = $now->format('H:i');
    foreach ($hours[$now->format('N')] ?? [] as [$from, $to]) {
        if ($t >= $from && $t < $to) return true;
    }
    return false;
}

/** Delete a message image when no other message uses it. */
/** Photos of a photo report (2.16.0): the stored JSON list, only paths in the upload folder. */
function pd_infoscreen_gallery(?string $json): array
{
    $list = json_decode((string)$json, true);
    if (!is_array($list)) return [];
    $out = [];
    foreach ($list as $p) {
        $p = (string)$p;
        if (str_starts_with($p, PD_IS_UPLOAD_DIR . '/') && !str_contains($p, '..') && !in_array($p, $out, true)) $out[] = $p;
    }
    return array_slice($out, 0, PD_IS_GALLERY_MAX);
}

/** The uploaded files of a multiple file input as single $_FILES entries. */
function pd_infoscreen_files_list(?array $files): array
{
    if (!$files || !is_array($files['name'] ?? null)) return [];
    $out = [];
    foreach ($files['name'] as $i => $name) {
        if ((string)$name === '' && ($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        $out[] = ['name' => $name, 'type' => $files['type'][$i] ?? '', 'tmp_name' => $files['tmp_name'][$i] ?? '',
                  'error' => $files['error'][$i] ?? UPLOAD_ERR_NO_FILE, 'size' => $files['size'][$i] ?? 0];
    }
    return $out;
}

function pd_infoscreen_delete_image(PDO $db, ?string $path, string $appRoot): void
{
    if (!$path || !str_starts_with($path, PD_IS_UPLOAD_DIR . '/') || str_contains($path, '..')) return;
    $stmt = $db->prepare("SELECT COUNT(*) FROM infoscreen_messages WHERE image_path = ?");
    $stmt->execute([$path]);
    if ((int)$stmt->fetchColumn() === 0) {
        @unlink(rtrim($appRoot, '/') . '/' . $path);
    }
}

