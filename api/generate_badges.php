<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * BESTANDSNAAM: generate_badges.php
 * UPLOAD NAAR:  /api/generate_badges.php
 *
 * Badges als PDF voor de Badge generator (admin/badges_generate.php).
 * POST met JSON: employee_ids, template, code_type, accent, show_afdeling, show_id,
 * layout (grid|single), back {enabled, title, text}, logo (data-URL).
 * De tekenkant staat in includes/badge_pdf.php.
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');
header('Cache-Control: no-store');

function pd_badges_fail(string $msg, int $code = 500): void
{
    if (!headers_sent()) {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['success' => false, 'error' => $msg]);
    exit;
}

try {
    require_once __DIR__ . '/../includes/session_boot.php';
    pd_session_start();
    require_once __DIR__ . '/../includes/db.php';
    require_once __DIR__ . '/../includes/edition.php';
    require_once __DIR__ . '/../includes/request_guard.php';
    require_once __DIR__ . '/../admin/auth_helper.php';
    require_once __DIR__ . '/../includes/badge_pdf.php';

    pd_require_post_same_origin();

    if (empty($_SESSION['user_id'])) {
        pd_badges_fail('Niet ingelogd', 401);
    }
    // Zelfde toegang als de pagina: een beheerrol met het recht "Badge generator"
    if (!in_array($_SESSION['role'] ?? '', ['admin', 'superadmin', 'employee_manager', 'user_manager'], true)
        || !hasAdminFeature('manage_badges')
        || pd_infoscreen_only($db)) {
        pd_badges_fail('Geen toegang', 403);
    }

    $data = pd_read_json_or_post();
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($data['employee_ids'] ?? [])), static fn ($v) => $v > 0)));
    if (!$ids) {
        pd_badges_fail('Selecteer eerst medewerkers', 400);
    }
    if (count($ids) > PD_BADGE_MAX) {
        pd_badges_fail('Maximaal ' . PD_BADGE_MAX . ' badges tegelijk', 400);
    }

    $o = pd_badge_normalize_options($data);
    $logoBin = null;
    if (!empty($data['logo'])) {
        $logoBin = pd_badge_logo_from_data_url($data['logo']);
        if ($logoBin === null) {
            pd_badges_fail('Het logo is geen geldige PNG, JPEG of GIF (maximaal 1,5 MB)', 400);
        }
    }

    $ph = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("SELECT id, employee_id, naam, voornaam, achternaam, functie, afdeling, locatie, foto_url, bhv
                          FROM employees WHERE id IN ($ph) AND actief = 1");
    $stmt->execute($ids);
    $byId = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $byId[(int)$row['id']] = $row;
    }
    $emps = [];
    foreach ($ids as $id) {               // volgorde van de selectie aanhouden
        if (isset($byId[$id])) {
            $emps[] = $byId[$id];
        }
    }
    if (!$emps) {
        pd_badges_fail('Geen medewerkers gevonden', 404);
    }

    $root = dirname(__DIR__);
    $tcpdf = null;
    foreach ([$root . '/vendor/tecnickcom/tcpdf/tcpdf.php', $root . '/tcpdf/tcpdf.php', dirname($root) . '/tcpdf/tcpdf.php'] as $p) {
        if (is_file($p)) {
            $tcpdf = $p;
            break;
        }
    }
    if (!$tcpdf) {
        pd_badges_fail('TCPDF is niet gevonden op de server', 500);
    }

    pd_badge_cleanup_tmp($root);
    $pdf = pd_badge_build_pdf($emps, $o, $logoBin, $root, $tcpdf);

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $pdf->Output('badges_' . date('Ymd_His') . '.pdf', 'D');
    exit;
} catch (Throwable $e) {
    error_log('generate_badges.php: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    pd_badges_fail('De PDF kon niet worden gemaakt', 500);
}
