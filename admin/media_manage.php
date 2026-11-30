<?php
/**
 * media_manage.php
 * Upload naar: /admin/media_manage.php
 *
 * Media (2.12.0): every uploaded file, where it is used, storage per location and removing
 * files that nothing uses. Each user sees what they may manage (includes/media.php,
 * pd_media_scope): infoscreen media of their own locations, staff and profile photos for
 * admins, the storage limits for the SuperAdmin. Removing always asks for confirmation and
 * only works for files that are not used anywhere.
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/version.php';
require_once __DIR__ . '/../includes/infoscreen.php';
require_once __DIR__ . '/auth_helper.php';

requireLogin();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
pd_infoscreen_ensure_schema($db);
$userId = (int)$_SESSION['user_id'];
$scope = pd_media_scope($db, $userId);
$isAdminRole = in_array($_SESSION['role'] ?? '', PD_IS_ADMIN_ROLES, true);
if ($scope === null) {
    header('Location: ' . ($isAdminRole ? 'dashboard.php' : '../frontpage.php'));
    exit;
}
$appRoot = dirname(__DIR__);
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$locations = $db->query("SELECT location_name FROM locations ORDER BY location_name")->fetchAll(PDO::FETCH_COLUMN);
$items = pd_media_items($db, $appRoot);
$visible = array_values(array_filter($items, fn($i) => pd_media_visible($scope, $i)));
$byPath = array_column($visible, null, 'path');

// Filters stay in the address after an action
$kind = isset(PD_MEDIA_KINDS[$_GET['kind'] ?? '']) ? $_GET['kind'] : '';
$loc = (string)($_GET['loc'] ?? '');
$onlyUnused = !empty($_GET['unused']);
$query = http_build_query(array_filter(['kind' => $kind, 'loc' => $loc, 'unused' => $onlyUnused ? 1 : null]));

// ─────────────────────────────────────────────────────────────────────────────
// Actions
// ─────────────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $back = 'media_manage.php' . ($query !== '' ? '?' . $query : '');
    $flash = function (string $text, bool $ok = true) use ($back) {
        $_SESSION['pd_flash'] = ($ok ? '✅ ' : '❌ ') . $text;
        header('Location: ' . $back);
        exit;
    };
    if (!pd_infoscreen_csrf_ok($_POST['csrf'] ?? null)) $flash('De pagina was verlopen. Probeer het opnieuw.', false);
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'delete' || $action === 'delete_many') {
        $paths = $action === 'delete' ? [(string)($_POST['path'] ?? '')] : array_map('strval', (array)($_POST['paths'] ?? []));
        $n = 0; $bytes = 0; $kept = 0;
        foreach ($paths as $p) {
            $item = $byPath[$p] ?? null;
            if ($item && pd_media_delete($db, $appRoot, $item)) { $n++; $bytes += (int)$item['bytes']; } else { $kept++; }
        }
        if (!$n) $flash('Er is niets verwijderd: het bestand wordt nog gebruikt, is net geüpload of valt buiten uw locaties.', false);
        $flash($n . ($n === 1 ? ' bestand' : ' bestanden') . ' verwijderd, ' . pd_media_size($bytes) . ' vrijgemaakt.'
            . ($kept ? ' ' . $kept . ' overgeslagen omdat ze inmiddels weer gebruikt worden.' : ''));
    }

    if ($action === 'save_quotas') {
        if (!$scope['settings']) $flash('Alleen de SuperAdmin kan de opslaglimieten wijzigen.', false);
        $clean = fn($v) => trim((string)$v) === '' ? null : max(10, min(1048576, (int)$v));
        $db->exec("DELETE FROM media_quotas");
        $ins = $db->prepare("INSERT INTO media_quotas (location_name, quota_mb) VALUES (?, ?)");
        $default = $clean($_POST['quota_default'] ?? '') ?? PD_MEDIA_DEFAULT_QUOTA_MB;
        if ($default !== PD_MEDIA_DEFAULT_QUOTA_MB) $ins->execute(['*', $default]);
        foreach (array_merge([''], $locations) as $l) {
            $v = $clean($_POST['quota'][$l === '' ? '__org' : $l] ?? '');
            if ($v !== null) $ins->execute([$l, $v]);
        }
        $flash('Opslaglimieten opgeslagen.');
    }
    $flash('Onbekende actie.', false);
}

// ─────────────────────────────────────────────────────────────────────────────
// Data for the page
// ─────────────────────────────────────────────────────────────────────────────
$flashMsg = $_SESSION['pd_flash'] ?? '';
unset($_SESSION['pd_flash']);
$csrf = pd_infoscreen_csrf_token();
$quotas = pd_media_quotas($db);
$used = pd_media_used($items);

// Storage meters: the buckets this user works in
$buckets = [];
if ($scope['infoscreen']) {
    foreach ($scope['all'] ? array_merge([''], $locations) : $scope['locations'] as $b) {
        $limit = pd_media_limit_mb($quotas, $b) * 1048576;
        $buckets[$b] = ['used' => $used[$b] ?? 0, 'limit' => $limit, 'pct' => $limit ? min(100, (int)round(($used[$b] ?? 0) * 100 / $limit)) : 0];
    }
}
$photoBytes = array_sum(array_map(fn($i) => $i['counts'] ? 0 : (int)$i['bytes'], $visible));
$unused = array_values(array_filter($visible, fn($i) => $i['removable']));
$unusedBytes = array_sum(array_column($unused, 'bytes'));

$shown = array_values(array_filter($visible, function ($i) use ($kind, $loc, $onlyUnused) {
    if ($kind !== '' && $i['kind'] !== $kind) return false;
    if ($onlyUnused && $i['used']) return false;
    if ($loc === '__org') return in_array('', $i['buckets'], true) && $i['counts'];
    if ($loc !== '') return in_array($loc, $i['buckets'], true) && $i['counts'];
    return true;
}));
$confirm = !empty($_GET['opruimen']);
$kindsVisible = array_filter(PD_MEDIA_KINDS, fn($k) => $k === 'employee' ? $scope['employee'] : ($k === 'profile' ? $scope['profile'] : $scope['infoscreen']), ARRAY_FILTER_USE_KEY);
$phpLimit = pd_media_php_limit();
$date = fn($d) => date('j-n-Y', strtotime($d));
?>
<!DOCTYPE html>
<html lang="nl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Media — PeopleDisplay</title>
<style>
    * { margin: 0; padding: 0; box-sizing: border-box; }
    body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); min-height: 100vh; padding: 20px; color: #1f2937; }
    .back-link { display: inline-block; margin-bottom: 16px; color: #fff; text-decoration: none; font-weight: 600; margin-right: 18px; }
    .back-link:hover { text-decoration: underline; }
    .container { max-width: 1150px; margin: 0 auto; background: #fff; border-radius: 12px; padding: 28px 30px 34px; box-shadow: 0 10px 40px rgba(0,0,0,.2); }
    h1 { font-size: 26px; }
    h2 { font-size: 18px; margin-bottom: 12px; }
    .subtitle { color: #6b7280; font-size: 14px; margin: 4px 0 20px; }
    .alert { padding: 12px 16px; border-radius: 8px; margin-bottom: 18px; font-weight: 500; font-size: 14px; }
    .alert.ok { background: #d1fae5; color: #065f46; border: 1px solid #a7f3d0; }
    .alert.err { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
    .info { background: #eff6ff; border-left: 4px solid #3b82f6; padding: 12px 16px; border-radius: 6px; font-size: 13.5px; color: #1e3a5f; line-height: 1.55; margin-bottom: 18px; }
    .info.warn { background: #fffbeb; border-left-color: #f59e0b; color: #5b4204; }
    .panel { border: 1px solid #e5e7eb; border-radius: 10px; padding: 18px 20px; margin-bottom: 22px; background: #fcfcfd; }
    .meters { display: grid; grid-template-columns: repeat(auto-fill, minmax(250px, 1fr)); gap: 12px 18px; }
    .meter .top { display: flex; justify-content: space-between; gap: 8px; font-size: 13.5px; font-weight: 600; margin-bottom: 5px; }
    .meter .top span:last-child { color: #6b7280; font-weight: 500; white-space: nowrap; }
    .bar { height: 10px; border-radius: 99px; background: #e5e7eb; overflow: hidden; }
    .bar i { display: block; height: 100%; border-radius: 99px; background: #10b981; min-width: 2px; }
    .bar i.warn { background: #f59e0b; } .bar i.full { background: #ef4444; }
    .facts { display: flex; gap: 22px; flex-wrap: wrap; font-size: 13px; color: #4b5563; margin-top: 14px; }
    .btn { display: inline-flex; align-items: center; gap: 6px; padding: 9px 16px; border: none; border-radius: 7px; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; white-space: nowrap; font-family: inherit; }
    .btn-primary { background: linear-gradient(135deg, #667eea, #764ba2); color: #fff; }
    .btn-light { background: #f3f4f6; color: #374151; } .btn-light:hover { background: #e5e7eb; }
    .btn-danger { background: #fee2e2; color: #b91c1c; } .btn-danger:hover { background: #fecaca; }
    .btn-sm { padding: 6px 10px; font-size: 12.5px; }
    .unused-bar { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; background: #fffbeb; border: 1.5px solid #fcd34d; color: #5b4204; border-radius: 10px; padding: 12px 16px; margin-bottom: 18px; font-size: 14px; }
    .filters { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin-bottom: 16px; }
    .filters select { padding: 7px 10px; border: 1.5px solid #d1d5db; border-radius: 7px; font-size: 14px; font-family: inherit; background: #fff; }
    .check { display: inline-flex; align-items: center; gap: 7px; font-size: 14px; cursor: pointer; }
    .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 14px; }
    .card { border: 1px solid #e5e7eb; border-radius: 10px; overflow: hidden; background: #fff; display: flex; flex-direction: column; }
    .card.unused { border-color: #fcd34d; }
    .card .pic { height: 140px; background: #f3f4f6 center/contain no-repeat; display: flex; align-items: center; justify-content: center; font-size: 42px; }
    .card .pic img, .card .pic video { width: 100%; height: 100%; object-fit: contain; background: #111; }
    .card .body { padding: 10px 12px 12px; font-size: 13px; display: flex; flex-direction: column; gap: 5px; flex: 1; }
    .card .name { font-weight: 700; font-size: 13.5px; word-break: break-all; }
    .muted { color: #6b7280; font-size: 12.5px; }
    .pill { display: inline-block; padding: 2px 8px; border-radius: 99px; font-size: 11.5px; font-weight: 600; white-space: nowrap; background: #eef2ff; color: #3730a3; }
    .pill.unused { background: #fef3c7; color: #92400e; } .pill.used { background: #d1fae5; color: #065f46; }
    .loc-badge { display: inline-block; padding: 1px 8px; border-radius: 99px; border: 1px solid #d1d5db; font-size: 11.5px; font-weight: 600; color: #374151; margin: 1px 2px 1px 0; }
    .uses { margin: 2px 0 0; padding-left: 16px; } .uses li { margin: 1px 0; } .uses a { color: #4338ca; }
    .card .foot { margin-top: auto; padding-top: 6px; display: flex; justify-content: flex-end; }
    table { width: 100%; border-collapse: collapse; font-size: 14px; }
    th { text-align: left; font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: #6b7280; padding: 8px 10px; border-bottom: 2px solid #e5e7eb; }
    td { padding: 8px 10px; border-bottom: 1px solid #f0f1f3; vertical-align: middle; }
    td img { width: 56px; height: 40px; object-fit: cover; border-radius: 5px; background: #e5e7eb; display: block; }
    input[type=number] { width: 110px; padding: 7px 9px; border: 1.5px solid #d1d5db; border-radius: 7px; font-size: 14px; }
    .quota-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 8px 22px; margin: 10px 0 14px; }
    .quota-grid label { display: flex; justify-content: space-between; align-items: center; gap: 10px; font-size: 13.5px; }
    .empty { text-align: center; padding: 36px 10px; color: #6b7280; }
    details.settings summary { cursor: pointer; font-weight: 700; color: #312e81; font-size: 15px; }
</style>
</head>
<body>
<a class="back-link" href="<?= $isAdminRole ? 'dashboard.php' : '../frontpage.php' ?>">← Terug naar <?= $isAdminRole ? 'Dashboard' : 'start' ?></a>
<?php if ($scope['infoscreen']): ?><a class="back-link" href="infoscreen_manage.php">📺 Infoscherm</a><?php endif; ?>
<div class="container">
    <h1>🖼️ Media</h1>
    <div class="subtitle">Alle geüploade afbeeldingen en foto's, waar ze gebruikt worden en hoeveel ruimte ze innemen.</div>

    <?php if ($flashMsg): ?><div class="alert <?= str_starts_with($flashMsg, '❌') ? 'err' : 'ok' ?>"><?= $h($flashMsg) ?></div><?php endif; ?>

<?php if ($confirm): ?>
    <h2>🧹 Ongebruikte bestanden opruimen</h2>
    <?php if (!$unused): ?>
        <div class="empty">Er zijn geen ongebruikte bestanden. <a href="media_manage.php">Terug naar Media</a></div>
    <?php else: ?>
    <div class="info warn">Deze bestanden worden <strong>nergens</strong> gebruikt: niet in een bericht, niet als logo en niet als foto van een medewerker of gebruiker.
        Verwijderen is <strong>definitief</strong>. Haal het vinkje weg bij een bestand dat u wilt bewaren.</div>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
        <input type="hidden" name="action" value="delete_many">
        <table>
            <thead><tr><th><input type="checkbox" checked onclick="document.querySelectorAll('input[name=&quot;paths[]&quot;]').forEach(c => c.checked = this.checked)"></th><th></th><th>Bestand</th><th>Soort</th><th>Grootte</th><th>Geüpload</th></tr></thead>
            <tbody>
            <?php foreach ($unused as $i): ?>
                <tr>
                    <td><input type="checkbox" name="paths[]" value="<?= $h($i['path']) ?>" checked></td>
                    <td><?php if ($i['kind'] !== 'video'): ?><img src="../<?= $h($i['path']) ?>" alt="" loading="lazy"><?php endif; ?></td>
                    <td><?= $h($i['original_name'] ?: basename($i['path'])) ?></td>
                    <td><?= $h(PD_MEDIA_KINDS[$i['kind']][0]) ?></td>
                    <td><?= pd_media_size((int)$i['bytes']) ?></td>
                    <td><?= $date($i['created_at']) ?><?= $i['uploader'] ? ' · ' . $h($i['uploader']) : '' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <div style="margin-top:16px;display:flex;gap:8px">
            <button class="btn btn-danger" type="submit" onclick="return confirm('De aangevinkte bestanden definitief verwijderen?')">🗑️ Aangevinkte bestanden verwijderen</button>
            <a class="btn btn-light" href="media_manage.php">Annuleren</a>
        </div>
    </form>
    <?php endif; ?>
<?php else: ?>

    <?php if ($buckets || $photoBytes): ?>
    <div class="panel">
        <h2>💾 Opslag</h2>
        <?php if ($buckets): ?>
        <div class="meters">
            <?php foreach ($buckets as $b => $m): $cls = $m['pct'] >= 100 ? 'full' : ($m['pct'] >= 80 ? 'warn' : ''); ?>
            <div class="meter">
                <div class="top"><span><?= $b === '' ? '🌐 Organisatie (alle locaties)' : '📍 ' . $h($b) ?></span><span><?= pd_media_size($m['used']) ?> van <?= pd_media_size($m['limit']) ?></span></div>
                <div class="bar" title="<?= $m['pct'] ?>%"><i class="<?= $cls ?>" style="width:<?= $m['pct'] ?>%"></i></div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <div class="facts">
            <?php if ($scope['employee'] || $scope['profile']): ?><span>👤 Foto's van medewerkers en gebruikers: <?= pd_media_size($photoBytes) ?> (tellen niet mee voor de limiet)</span><?php endif; ?>
            <span>⬆️ Grootste upload op deze server: <?= pd_media_size($phpLimit) ?></span>
            <?php if ($scope['infoscreen']): ?><span>🎬 Video's: maximaal <?= PD_IS_VIDEO_MAX_MB ?> MB, niet in de back-up. Langer? Gebruik YouTube of Vimeo.</span><?php endif; ?>
        </div>
        <p class="muted" style="margin-top:10px">Afbeeldingen voor het infoscherm worden bij het uploaden verkleind tot maximaal 1920 pixels. Een bestand voor alle locaties telt mee bij de organisatie, een bestand voor meer locaties bij elk van die locaties.</p>
    </div>
    <?php endif; ?>

    <?php if ($scope['settings']): ?>
    <div class="panel">
        <details class="settings">
            <summary>⚙️ Opslaglimieten (SuperAdmin)</summary>
            <form method="post" style="margin-top:12px">
                <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                <input type="hidden" name="action" value="save_quotas">
                <label class="check" style="gap:10px">Standaard per locatie
                    <input type="number" name="quota_default" min="10" step="10" value="<?= (int)($quotas['*'] ?? PD_MEDIA_DEFAULT_QUOTA_MB) ?>"> MB</label>
                <p class="muted" style="margin-top:6px">Een eigen limiet per locatie (leeg = de standaard):</p>
                <div class="quota-grid">
                    <?php foreach (array_merge([''], $locations) as $l): ?>
                    <label><span><?= $l === '' ? '🌐 Organisatie' : '📍 ' . $h($l) ?></span>
                        <span><input type="number" name="quota[<?= $l === '' ? '__org' : $h($l) ?>]" min="10" step="10" value="<?= isset($quotas[$l]) ? (int)$quotas[$l] : '' ?>" placeholder="<?= (int)($quotas['*'] ?? PD_MEDIA_DEFAULT_QUOTA_MB) ?>"> MB</span></label>
                    <?php endforeach; ?>
                </div>
                <button class="btn btn-primary" type="submit">💾 Opslaan</button>
                <span class="muted" style="margin-left:8px">Houd rekening met de ruimte van uw hostingpakket: alle locaties samen mogen niet meer gebruiken dan er is.</span>
            </form>
        </details>
    </div>
    <?php endif; ?>

    <?php if ($unused): ?>
    <div class="unused-bar">
        <span>🧹 <strong><?= count($unused) ?> <?= count($unused) === 1 ? 'bestand wordt' : 'bestanden worden' ?> nergens gebruikt</strong> (<?= pd_media_size($unusedBytes) ?>).</span>
        <a class="btn btn-light btn-sm" href="?opruimen=1">Bekijken en opruimen</a>
    </div>
    <?php endif; ?>

    <form class="filters" method="get">
        <select name="kind" onchange="this.form.submit()">
            <option value="">Alle soorten</option>
            <?php foreach ($kindsVisible as $k => [$label]): ?><option value="<?= $k ?>" <?= $kind === $k ? 'selected' : '' ?>><?= $h($label) ?></option><?php endforeach; ?>
        </select>
        <?php if ($buckets): ?>
        <select name="loc" onchange="this.form.submit()">
            <option value="">Alle locaties</option>
            <?php foreach (array_keys($buckets) as $b): ?><option value="<?= $b === '' ? '__org' : $h($b) ?>" <?= ($b === '' ? '__org' : $b) === $loc ? 'selected' : '' ?>><?= $b === '' ? 'Organisatie' : $h($b) ?></option><?php endforeach; ?>
        </select>
        <?php endif; ?>
        <label class="check"><input type="checkbox" name="unused" value="1" <?= $onlyUnused ? 'checked' : '' ?> onchange="this.form.submit()"> Alleen ongebruikt</label>
        <span class="muted"><?= count($shown) ?> van <?= count($visible) ?> bestanden</span>
    </form>

    <?php if (!$shown): ?>
        <div class="empty"><div style="font-size:40px">🖼️</div><?= $visible ? 'Geen bestanden met deze filters.' : 'Er zijn nog geen geüploade bestanden.' ?></div>
    <?php else: ?>
    <div class="grid">
        <?php foreach ($shown as $i): ?>
        <div class="card <?= $i['used'] ? '' : 'unused' ?>">
            <div class="pic"><?php if ($i['kind'] === 'video'): ?><video src="../<?= $h($i['path']) ?>#t=1" muted preload="metadata"></video><?php else: ?><img src="../<?= $h($i['path']) ?>" alt="" loading="lazy"><?php endif; ?></div>
            <div class="body">
                <div class="name"><?= $h($i['original_name'] ?: basename($i['path'])) ?></div>
                <div><span class="pill"><?= $h(PD_MEDIA_KINDS[$i['kind']][0]) ?></span> <span class="muted"><?= pd_media_size((int)$i['bytes']) ?> · <?= $date($i['created_at']) ?><?= $i['uploader'] ? ' · ' . $h($i['uploader']) : '' ?></span></div>
                <?php if ($i['counts']): ?><div><?= implode('', array_map(fn($b) => '<span class="loc-badge">' . ($b === '' ? '🌐 Organisatie' : '📍 ' . $h($b)) . '</span>', $i['buckets'])) ?></div><?php endif; ?>
                <?php if ($i['used']): ?>
                    <div><span class="pill used">In gebruik</span></div>
                    <ul class="uses">
                        <?php foreach ($i['usage'] as $u): ?>
                        <li><?= $u['url'] ? '<a href="' . $h($u['url']) . '">' . $h($u['what']) . '</a>' : $h($u['what']) ?><?= $u['note'] ? ' <span class="muted">(' . $h($u['note']) . ')</span>' : '' ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <div><span class="pill unused">Niet in gebruik</span><?= $i['removable'] ? '' : ' <span class="muted">net geüpload</span>' ?></div>
                <?php endif; ?>
                <?php if ($i['removable']): ?>
                <form class="foot" method="post" onsubmit="return confirm('Dit bestand definitief verwijderen?')">
                    <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="path" value="<?= $h($i['path']) ?>">
                    <button class="btn btn-danger btn-sm" type="submit">🗑️ Verwijderen</button>
                </form>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <p class="muted" style="margin-top:14px">Een bestand dat in gebruik is, kunt u niet verwijderen. Pas eerst het bericht, het logo of de medewerker aan; daarna verschijnt het bij de ongebruikte bestanden.</p>
    <?php endif; ?>
<?php endif; ?>
</div>
</body>
</html>
