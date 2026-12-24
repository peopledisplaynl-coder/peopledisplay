<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * ============================================================
 * AUDIT LOG
 * ============================================================
 * Locatie: /admin/audit_log.php
 * Wie heeft wat gewijzigd: medewerkers, statuswijzigingen, gebruikers, locaties en afdelingen.
 * 2.23.0: meer gebeurtenissen, namen bij gebruikers/locaties/afdelingen, tellers volgen de filters,
 *         bron (IP en apparaat) zichtbaar, export naar CSV, opruiming (zie includes/audit_helper.php).
 * ============================================================
 */

require_once __DIR__ . '/../includes/session_boot.php';
pd_session_start();
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/audit_helper.php';
require_once __DIR__ . '/../includes/session_tracker.php';
require_once __DIR__ . '/auth_helper.php';

requireAdmin();
requireAdminFeature('view_audit_log');

// Af en toe oude regels opruimen
pd_audit_purge_sometimes($db);

// Detecteer welke tijdstempel kolom bestaat
$timeCol = 'created_at'; // standaard
try {
    $cols = $db->query("SHOW COLUMNS FROM employee_audit LIKE 'changed_at'")->fetch();
    if ($cols) $timeCol = 'changed_at';
} catch (Exception $e) {}

// Get filters
$action_filter = $_GET['action'] ?? 'all';
$period_filter = $_GET['period'] ?? '7d';
$employee_filter = $_GET['employee'] ?? '';
$date_from = $_GET['date_from'] ?? '';
$date_to = $_GET['date_to'] ?? '';
$page = max(1, intval($_GET['page'] ?? 1));
$per_page = 50;
$offset = ($page - 1) * $per_page;

// Build WHERE: eerst alles behalve de actie (voor de tellers), daarna met de actie
$where_clauses = [];
$params = [];

if (!empty($employee_filter)) {
    // Zoek in het ID, in medewerkersnamen en in gebruikersnamen (USER_<id>)
    $where_clauses[] = "(employee_id LIKE ? OR employee_id IN (
        SELECT employee_id FROM employees 
        WHERE naam LIKE ? OR voornaam LIKE ? OR achternaam LIKE ?
    ) OR employee_id IN (
        SELECT CONCAT('USER_', id) FROM users WHERE username LIKE ? OR display_name LIKE ?
    ))";
    for ($k = 0; $k < 6; $k++) $params[] = "%{$employee_filter}%";
}

if ($period_filter === 'custom' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_from) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_to)) {
    $where_clauses[] = "$timeCol >= ? AND $timeCol <= ?";
    $params[] = $date_from . ' 00:00:00';
    $params[] = $date_to . ' 23:59:59';
} elseif ($period_filter !== 'all' && $period_filter !== 'custom') {
    $intervals = ['24h' => '24 HOUR', '7d' => '7 DAY', '30d' => '30 DAY'];
    if (isset($intervals[$period_filter])) {
        $where_clauses[] = "$timeCol >= DATE_SUB(NOW(), INTERVAL {$intervals[$period_filter]})";
    }
}

// Tellers bovenaan: dezelfde zoekopdracht en periode, maar alle acties
$counts_where_sql = !empty($where_clauses) ? 'WHERE ' . implode(' AND ', $where_clauses) : '';
$action_counts = ['INSERT' => 0, 'UPDATE' => 0, 'DELETE' => 0, 'STATUS_CHANGE' => 0];
$stmt = $db->prepare("SELECT action, COUNT(*) as count FROM employee_audit $counts_where_sql GROUP BY action");
$stmt->execute($params);
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $action_counts[$row['action']] = (int)$row['count'];
}

if ($action_filter !== 'all') {
    $where_clauses[] = "action = ?";
    $params[] = $action_filter;
}
$where_sql = !empty($where_clauses) ? 'WHERE ' . implode(' AND ', $where_clauses) : '';

// Export naar CSV (zelfde filters, maximaal 20.000 regels)
if (($_GET['export'] ?? '') === 'csv') {
    $stmt = $db->prepare("SELECT * FROM employee_audit $where_sql ORDER BY $timeCol DESC LIMIT 20000");
    $stmt->execute($params);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="audit-log-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM, zodat Excel de tekens goed leest
    fputcsv($out, ['Tijdstip', 'ID', 'Naam', 'Actie', 'Veld', 'Oud', 'Nieuw', 'Door', 'IP-adres', 'Apparaat'], ';');
    $csvCache = [];
    while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
        // Voorkom dat Excel een cel als formule uitvoert
        $safe = static function ($v) { $v = (string)$v; return ($v !== '' && strpos('=+-@', $v[0]) !== false) ? "'" . $v : $v; };
        fputcsv($out, [
            $r[$timeCol], $r['employee_id'], empty($r['employee_id']) ? '' : $safe(pd_audit_entity_label($r['employee_id'], $db, $csvCache)), $r['action'],
            $safe($r['field_changed'] ?? ''), $safe($r['old_value'] ?? ''), $safe($r['new_value'] ?? ''),
            $safe(pd_audit_user_label($db, $r['changed_by'])), pd_demo_ip($r['ip_address'] ?? ''),
            SessionTracker::parseBrowser($r['user_agent'] ?? '') . ' / ' . SessionTracker::parseDevice($r['user_agent'] ?? ''),
        ], ';');
    }
    fclose($out);
    exit;
}

// Get count
$count_sql = "SELECT COUNT(*) FROM employee_audit $where_sql";
$stmt = $db->prepare($count_sql);
$stmt->execute($params);
$total_records = (int)$stmt->fetchColumn();
$total_pages = (int)ceil($total_records / $per_page);

// Get records
$sql = "SELECT * FROM employee_audit $where_sql ORDER BY $timeCol DESC, id DESC LIMIT ? OFFSET ?";
$params[] = $per_page;
$params[] = $offset;
$stmt = $db->prepare($sql);
$stmt->execute($params);
$records = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Naam bij een regel: een medewerker (employee_id), een gebruiker (USER_<id>), een locatie (LOCATION_<id>),
// een afdeling (DEPARTMENT_<id>) of een hele groep gebruikers (USERS) of een systeemonderdeel (BACKUP, SUBSTATUS, REMEMBER_TOKENS)
$employee_cache = [];
function pd_audit_entity_label($id, $db, &$cache) {
    if (empty($id)) return '-';
    if (isset($cache[$id])) return $cache[$id];
    $label = (string)$id;
    try {
        if ($id === 'USERS') {
            $label = 'Gebruikers (groep)';
        } elseif ($id === 'BACKUP') {
            $label = '💾 Back-up';
        } elseif ($id === 'SUBSTATUS') {
            $label = '🔄 Sub status instellingen';
        } elseif ($id === 'REMEMBER_TOKENS') {
            $label = '🔑 Onthoud-mij sessies';
        } elseif (preg_match('/^USER_(\d+)$/', $id, $m)) {
            $st = $db->prepare("SELECT display_name, username FROM users WHERE id = ? LIMIT 1");
            $st->execute([(int)$m[1]]);
            $u = $st->fetch(PDO::FETCH_ASSOC);
            $label = '👤 ' . ($u ? ($u['display_name'] ?: $u['username']) : 'verwijderde gebruiker #' . $m[1]);
        } elseif (preg_match('/^LOCATION_(\d+)$/', $id, $m)) {
            $st = $db->prepare("SELECT location_name FROM locations WHERE id = ? LIMIT 1");
            $st->execute([(int)$m[1]]);
            $n = $st->fetchColumn();
            $label = '📍 ' . ($n !== false ? $n : 'locatie #' . $m[1]);
        } elseif (preg_match('/^DEPARTMENT_(\d+)$/', $id, $m)) {
            $st = $db->prepare("SELECT afdeling_name FROM afdelingen WHERE id = ? LIMIT 1");
            $st->execute([(int)$m[1]]);
            $n = $st->fetchColumn();
            $label = '🏢 ' . ($n !== false ? $n : 'afdeling #' . $m[1]);
        } else {
            $st = $db->prepare("SELECT naam, voornaam, achternaam FROM employees WHERE employee_id = ? LIMIT 1");
            $st->execute([$id]);
            $emp = $st->fetch(PDO::FETCH_ASSOC);
            if ($emp) $label = $emp['naam'] ?: trim($emp['voornaam'] . ' ' . $emp['achternaam']);
        }
    } catch (Throwable $e) {
        // laat het ID zelf zien
    }
    return $cache[$id] = $label;
}
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>📋 Audit log</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Arial, sans-serif; background: #f5f7fa; color: #2d3748; }
        .header { background: white; padding: 20px 30px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); margin-bottom: 30px; }
        .header h1 { font-size: 28px; color: #2c3e50; margin-bottom: 5px; }
        .header .subtitle { color: #718096; font-size: 14px; }
        .container { max-width: 1400px; margin: 0 auto; padding: 0 30px 30px; }
        .back-link { display: inline-block; margin-bottom: 20px; color: #667eea; text-decoration: none; font-weight: 600; }
        .stats-bar { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 15px; margin-bottom: 25px; }
        .stat-card { background: white; padding: 15px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
        .stat-card .label { color: #718096; font-size: 13px; margin-bottom: 5px; }
        .stat-card .value { font-size: 28px; font-weight: bold; color: #2c3e50; }
        .filters-card { background: white; padding: 20px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); margin-bottom: 25px; }
        .filters-card h2 { font-size: 18px; margin-bottom: 15px; color: #2c3e50; }
        .filters-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; margin-bottom: 15px; }
        .filter-group { display: flex; flex-direction: column; gap: 6px; }
        .filter-group label { font-size: 13px; font-weight: 600; color: #4a5568; }
        select, input { padding: 8px; border: 2px solid #e2e8f0; border-radius: 6px; font-size: 14px; }
        select:focus, input:focus { outline: none; border-color: #667eea; box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1); }
        .btn { padding: 8px 16px; border: none; border-radius: 6px; cursor: pointer; font-size: 14px; font-weight: 600; text-decoration: none; display: inline-block; }
        .btn-primary { background: #667eea; color: white; }
        .btn-secondary { background: #718096; color: white; }
        .audit-table { background: white; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        thead { background: #f7fafc; }
        th { padding: 12px; text-align: left; font-size: 12px; font-weight: 700; color: #4a5568; text-transform: uppercase; border-bottom: 2px solid #e2e8f0; }
        td { padding: 12px; border-bottom: 1px solid #e2e8f0; font-size: 14px; }
        tr:hover { background: #f7fafc; }
        .action-badge { display: inline-block; padding: 3px 8px; border-radius: 4px; font-size: 11px; font-weight: 600; }
        .action-INSERT { background: #c6f6d5; color: #22543d; }
        .action-UPDATE { background: #bee3f8; color: #2c5282; }
        .action-DELETE { background: #fed7d7; color: #742a2a; }
        .action-STATUS_CHANGE { background: #feebc8; color: #7c2d12; }
        .action-FORCE_LOGOUT { background: #e9d8fd; color: #44337a; }
        .action-MIGRATION { background: #e2e8f0; color: #4a5568; }
        .source { color: #a0aec0; font-size: 11px; margin-top: 2px; }
        .retention { color: #718096; font-size: 12px; margin-top: 15px; text-align: center; }
        .timestamp { color: #718096; font-size: 13px; }
        .employee-id { font-family: 'Courier New', monospace; background: #f7fafc; padding: 2px 6px; border-radius: 3px; font-size: 11px; }
        .pagination { display: flex; justify-content: center; align-items: center; gap: 10px; margin-top: 20px; padding: 15px; background: white; border-radius: 8px; }
        .pagination-btn { padding: 6px 12px; border: 2px solid #e2e8f0; background: white; border-radius: 6px; text-decoration: none; color: inherit; font-weight: 600; }
        .pagination-btn.disabled { opacity: 0.5; pointer-events: none; }
        .no-records { text-align: center; padding: 40px; color: #718096; }
    </style>
</head>
<body>

<div class="header">
    <h1>📋 Audit log</h1>
    <p class="subtitle">Wie heeft wat gewijzigd: medewerkers, statuswijzigingen, gebruikers, locaties en afdelingen</p>
</div>

<div class="container">
    <a href="dashboard.php" class="back-link">← Dashboard</a>
    
    <div class="stats-bar">
        <div class="stat-card">
            <div class="label">Totaal</div>
            <div class="value"><?= number_format($total_records) ?></div>
        </div>
        <div class="stat-card">
            <div class="label">Toegevoegd</div>
            <div class="value" style="color: #38a169;"><?= number_format($action_counts['INSERT']) ?></div>
        </div>
        <div class="stat-card">
            <div class="label">Gewijzigd</div>
            <div class="value" style="color: #3182ce;"><?= number_format($action_counts['UPDATE']) ?></div>
        </div>
        <div class="stat-card">
            <div class="label">Status</div>
            <div class="value" style="color: #d69e2e;"><?= number_format($action_counts['STATUS_CHANGE']) ?></div>
        </div>
        <div class="stat-card">
            <div class="label">Verwijderd</div>
            <div class="value" style="color: #e53e3e;"><?= number_format($action_counts['DELETE']) ?></div>
        </div>
    </div>
    
    <div class="filters-card">
        <h2>🔍 Filters</h2>
        <form method="GET">
            <div class="filters-grid">
                <div class="filter-group">
                    <label>Actie</label>
                    <select name="action">
                        <option value="all" <?= $action_filter === 'all' ? 'selected' : '' ?>>Alle</option>
                        <option value="INSERT" <?= $action_filter === 'INSERT' ? 'selected' : '' ?>>Toegevoegd</option>
                        <option value="UPDATE" <?= $action_filter === 'UPDATE' ? 'selected' : '' ?>>Gewijzigd</option>
                        <option value="STATUS_CHANGE" <?= $action_filter === 'STATUS_CHANGE' ? 'selected' : '' ?>>Status</option>
                        <option value="DELETE" <?= $action_filter === 'DELETE' ? 'selected' : '' ?>>Verwijderd</option>
                        <option value="FORCE_LOGOUT" <?= $action_filter === 'FORCE_LOGOUT' ? 'selected' : '' ?>>Uitgelogd door beheerder</option>
                        <option value="MIGRATION" <?= $action_filter === 'MIGRATION' ? 'selected' : '' ?>>Database-update</option>
                    </select>
                </div>
                <div class="filter-group">
                    <label>Periode</label>
                    <select name="period" id="period" onchange="toggleCustom()">
                        <option value="24h" <?= $period_filter === '24h' ? 'selected' : '' ?>>24 uur</option>
                        <option value="7d" <?= $period_filter === '7d' ? 'selected' : '' ?>>7 dagen</option>
                        <option value="30d" <?= $period_filter === '30d' ? 'selected' : '' ?>>30 dagen</option>
                        <option value="all" <?= $period_filter === 'all' ? 'selected' : '' ?>>Alles</option>
                        <option value="custom" <?= $period_filter === 'custom' ? 'selected' : '' ?>>Aangepast</option>
                    </select>
                </div>
                <div class="filter-group">
                    <label>Zoeken</label>
                    <input type="text" name="employee" placeholder="Naam, medewerker-ID of gebruiker..." value="<?= htmlspecialchars($employee_filter) ?>">
                </div>
                <div class="filter-group" id="date-from" style="<?= $period_filter === 'custom' ? '' : 'display:none' ?>">
                    <label>Van</label>
                    <input type="date" name="date_from" value="<?= htmlspecialchars($date_from) ?>">
                </div>
                <div class="filter-group" id="date-to" style="<?= $period_filter === 'custom' ? '' : 'display:none' ?>">
                    <label>Tot</label>
                    <input type="date" name="date_to" value="<?= htmlspecialchars($date_to) ?>">
                </div>
            </div>
            <button type="submit" class="btn btn-primary">🔍 Toepassen</button>
            <a href="audit_log.php" class="btn btn-secondary">Reset</a>
            <a href="?<?= htmlspecialchars(http_build_query(array_merge($_GET, ['export' => 'csv', 'page' => null]))) ?>" class="btn btn-secondary" style="margin-left:10px;">⬇️ Exporteer (CSV)</a>
        </form>
    </div>
    
    <?php if (count($records) > 0): ?>
        <div class="audit-table">
            <table>
                <thead>
                    <tr>
                        <th>Tijdstip</th>
                        <th>ID</th>
                        <th>Naam</th>
                        <th>Actie</th>
                        <th>Veld</th>
                        <th>Oud → Nieuw</th>
                        <th>Door</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($records as $r): ?>
                        <tr>
                            <td class="timestamp"><?= date('Y-m-d H:i:s', strtotime($r[$timeCol])) ?>
                                <div class="source"><?= htmlspecialchars(trim(pd_demo_ip($r['ip_address'] ?? '') . ' · ' . SessionTracker::parseBrowser($r['user_agent'] ?? '') . ' / ' . SessionTracker::parseDevice($r['user_agent'] ?? ''), ' ·')) ?></div>
                            </td>
                            <td><span class="employee-id"><?= htmlspecialchars((string)$r['employee_id']) ?></span></td>
                            <td><?= htmlspecialchars(pd_audit_entity_label($r['employee_id'], $db, $employee_cache)) ?></td>
                            <td><span class="action-badge action-<?= htmlspecialchars(preg_replace('/[^A-Z_]/', '', (string)$r['action'])) ?>"><?= htmlspecialchars((string)$r['action']) ?></span></td>
                            <td><?= htmlspecialchars($r['field_changed'] ?? '-') ?></td>
                            <td style="font-size: 13px;">
                                <span style="color: #e53e3e;"><?= htmlspecialchars($r['old_value'] ?? '-') ?></span> 
                                → 
                                <span style="color: #38a169;"><?= htmlspecialchars($r['new_value'] ?? '-') ?></span>
                            </td>
                            <td><?= htmlspecialchars(pd_audit_user_label($db, $r['changed_by'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        
        <?php if ($total_pages > 1): ?>
            <div class="pagination">
                <a href="?<?= http_build_query(array_merge($_GET, ['page' => max(1, $page - 1)])) ?>" 
                   class="pagination-btn <?= $page <= 1 ? 'disabled' : '' ?>">← Vorige</a>
                <span>Pagina <?= $page ?> / <?= $total_pages ?> (<?= number_format($total_records) ?>)</span>
                <a href="?<?= http_build_query(array_merge($_GET, ['page' => min($total_pages, $page + 1)])) ?>" 
                   class="pagination-btn <?= $page >= $total_pages ? 'disabled' : '' ?>">Volgende →</a>
            </div>
        <?php endif; ?>
        <p class="retention">Statuswijzigingen worden <?= (int)PD_AUDIT_KEEP_STATUS_DAYS ?> dagen bewaard, alle andere wijzigingen <?= (int)round(PD_AUDIT_KEEP_OTHER_DAYS / 365) ?> jaar. Daarna worden ze automatisch verwijderd.</p>
    <?php else: ?>
        <div class="audit-table">
            <div class="no-records">
                <div style="font-size: 48px; margin-bottom: 10px;">📭</div>
                <h3>Geen Records</h3>
                <p>Geen audit records gevonden met de huidige filters.</p>
            </div>
        </div>
    <?php endif; ?>
</div>

<script>
function toggleCustom() {
    const val = document.getElementById('period').value;
    document.getElementById('date-from').style.display = val === 'custom' ? 'block' : 'none';
    document.getElementById('date-to').style.display = val === 'custom' ? 'block' : 'none';
}
</script>

</body>
</html>
