<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * infoscreen_data.php
 * Upload naar: /api/infoscreen_data.php
 *
 * Everything the infoscreen (infoscherm.php) shows, filtered for the locations of the
 * signed-in screen account: messages, news, weather, display settings and the Google
 * Slides ID for the combined mode. Managers may pass ?as=<user id> to preview the
 * screen of another account; ?loc=<name> previews one location (managers, and editors
 * for their own locations). When sources are due, they are fetched after the
 * response has been sent (or, without PHP-FPM, briefly before it).
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/version.php';
require_once __DIR__ . '/../includes/infoscreen.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// A paired screen (scherm.php, 2.11.0) has no session but a device cookie
$device = null;
if (empty($_SESSION['user_id'])) {
    try {
        pd_infoscreen_ensure_schema($db);
        $device = pd_dev_active($db);
    } catch (\Throwable $e) {
        $device = null;
    }
    if (!$device) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Niet ingelogd']);
        exit;
    }
}
$userId = $device ? 0 : (int)$_SESSION['user_id'];
// ?dev=<id>: preview of a paired device, with the right Schermen for its locations
if (!$device && isset($_GET['dev'])) {
    pd_infoscreen_ensure_schema($db);
    $scope = pd_infoscreen_scope($db, $userId);
    $st = $db->prepare("SELECT * FROM infoscreen_devices WHERE id = ? AND status = 'active'");
    $st->execute([(int)$_GET['dev']]);
    $previewDev = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$previewDev || !pd_infoscreen_scope_can($scope, 'screens') || !pd_infoscreen_scope_sees_screen($scope, pd_infoscreen_locs($previewDev['locations']))) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Geen toegang']);
        exit;
    }
    $device = $previewDev;
    $device['_preview'] = true;
}
// ?as=<id>: preview of another screen account (Infoscherm › Schermen), only for managers
if (!$device && isset($_GET['as']) && (int)$_GET['as'] !== $userId) {
    // Only with the right Schermen, for a screen within the own locations (2.10.0)
    $scope = pd_infoscreen_scope($db, $userId);
    $st = $db->prepare("SELECT features FROM users WHERE id = ?");
    $st->execute([(int)$_GET['as']]);
    $asFeatures = json_decode((string)$st->fetchColumn(), true) ?: [];
    $asLocs = is_array($asFeatures['locations'] ?? null) ? array_values(array_filter(array_map('strval', $asFeatures['locations']))) : [];
    if (!pd_infoscreen_scope_can($scope, 'screens') || !pd_infoscreen_scope_sees_screen($scope, $asLocs)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Geen toegang']);
        exit;
    }
    $userId = (int)$_GET['as'];
}
// ?loc=<name>: preview of one location (2.9.0), for managers and for editors of that location
$previewLoc = null;
if (!$device && isset($_GET['loc']) && (string)$_GET['loc'] !== '') {
    $scope = pd_infoscreen_scope($db, $userId);
    $loc = (string)$_GET['loc'];
    $known = in_array($loc, $db->query("SELECT location_name FROM locations")->fetchAll(PDO::FETCH_COLUMN), true);
    if (!$scope || !$known || (!$scope['all'] && !in_array($loc, $scope['locations'], true))) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Geen toegang']);
        exit;
    }
    $previewLoc = $loc;
}
session_write_close(); // don't block other requests of this screen

try {
    pd_infoscreen_ensure_schema($db);

    $due = pd_infoscreen_refresh_due($db);
    $canFinishEarly = function_exists('fastcgi_finish_request');
    if ($due && !$canFinishEarly) {
        pd_infoscreen_refresh($db, false, 10);
        $due = false;
    }

    if ($device) {
        if (empty($device['_preview'])) {
            pd_dev_touch($db, $device, (string)($_SERVER['REMOTE_ADDR'] ?? ''), (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
        }
        [$devLocs, $devOverrides, $devBrand, $devPlaylist] = pd_dev_screen_args($device);
        $base = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/api/x.php'))), '/');
        echo json_encode([
            'success'         => true,
            'version'         => PD_CURRENT_VERSION,
            'server_time'     => date('c'),
            'screen_mode'     => 'infoscreen',
            'presentation_id' => null,
        ] + pd_infoscreen_screen_data($db, $devLocs, $base, $devOverrides, $devBrand, $devPlaylist), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } else {

        $stmt = $db->prepare("SELECT u.screen_mode, u.presentation_id, u.features, c.presentationID AS global_presentation
                              FROM users u LEFT JOIN config c ON c.id = 1 WHERE u.id = ?");
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $base = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/api/x.php'))), '/');
        $data = $previewLoc !== null
            ? pd_infoscreen_screen_data($db, [$previewLoc], $base)
            : pd_infoscreen_screen_data($db, pd_infoscreen_user_locations($db, $userId), $base,
                pd_infoscreen_screen_overrides($user['features'] ?? null), pd_infoscreen_screen_brand($user['features'] ?? null),
                pd_infoscreen_screen_playlist($user['features'] ?? null));

        // ?msg=<id> (2.13.0): preview of one message, poster or video, also outside its period or schedule
        if (isset($_GET['msg'])) {
            $scopeMsg = pd_infoscreen_scope($db, (int)$_SESSION['user_id']);
            $st = $db->prepare("SELECT * FROM infoscreen_messages WHERE id = ?");
            $st->execute([(int)$_GET['msg']]);
            $pm = $st->fetch(PDO::FETCH_ASSOC);
            $pmLocs = $pm ? pd_infoscreen_locs($pm['locations']) : [];
            $sees = $scopeMsg && pd_infoscreen_scope_can($scopeMsg, 'messages')
                && ($scopeMsg['all'] || ($scopeMsg['locations'] && pd_infoscreen_locs_match($pmLocs, $scopeMsg['locations'])));
            $out = $pm && $sees ? pd_infoscreen_message_out($pm, $base) : null;
            if (!$out) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Geen toegang']);
                exit;
            }
            $data['messages'] = [$out];
            $data['preview_message'] = (int)$pm['id'];
        }

        $presentationId = trim((string)($user['presentation_id'] ?? ''));
        if ($presentationId === '') {
            $presentationId = trim((string)($user['global_presentation'] ?? ''));
        }

        echo json_encode([
            'success'         => true,
            'version'         => PD_CURRENT_VERSION,
            'server_time'     => date('c'),
            'screen_mode'     => in_array($user['screen_mode'] ?? '', PD_IS_MODES, true) ? $user['screen_mode'] : 'slides',
            'presentation_id' => $presentationId !== '' ? $presentationId : null,
        ] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
} catch (\Throwable $e) {
    error_log('infoscreen_data: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Gegevens konden niet worden geladen']);
    exit;
}

// Fetch due sources after the screen has its answer.
if ($due && $canFinishEarly) {
    fastcgi_finish_request();
    ignore_user_abort(true);
    try {
        pd_infoscreen_refresh($db, false, 25);
    } catch (\Throwable $e) {
        error_log('infoscreen refresh: ' . $e->getMessage());
    }
}
