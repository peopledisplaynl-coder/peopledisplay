<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * BESTANDSNAAM: badges_generate.php
 * LOCATIE:      /admin/badges_generate.php
 *
 * Badge generator: naambadges met QR-code of streepjescode, als PDF (te printen) of als
 * PNG-afbeeldingen. De voorvertoning en de PNG's worden in de browser getekend met
 * admin/badge_render.js; de PDF komt van api/generate_badges.php (includes/badge_pdf.php).
 * Beide tekenen hetzelfde ontwerp.
 */

require_once __DIR__ . '/../includes/session_boot.php';
pd_session_start();
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/version.php';
require_once __DIR__ . '/../includes/edition.php';
require_once __DIR__ . '/auth_helper.php';

requireAdmin();
requireAdminFeature('manage_badges');
if (pd_infoscreen_only($db)) {   // edition "Alleen infoscherm": geen medewerkers, dus geen badges
    header('Location: dashboard.php');
    exit;
}

$employees = $db->query("
    SELECT id, employee_id, naam, voornaam, achternaam, functie, afdeling, locatie, foto_url, bhv
    FROM employees
    WHERE actief = 1
    ORDER BY naam ASC
")->fetchAll(PDO::FETCH_ASSOC);

$locations = $db->query("SELECT DISTINCT locatie FROM employees WHERE actief = 1 AND locatie IS NOT NULL AND locatie != '' ORDER BY locatie")->fetchAll(PDO::FETCH_COLUMN);

try {
    $afdelingen = $db->query("SELECT afdeling_naam FROM afdelingen WHERE active = 1 ORDER BY sort_order, afdeling_naam")->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {
    $afdelingen = [];
}
if (empty($afdelingen)) {
    $afdelingen = $db->query("SELECT DISTINCT afdeling FROM employees WHERE actief = 1 AND afdeling IS NOT NULL AND afdeling != '' ORDER BY afdeling")->fetchAll(PDO::FETCH_COLUMN);
}

function pd_h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function pd_badge_display_name(array $e): string
{
    return (trim((string)$e['voornaam']) !== '' && trim((string)$e['achternaam']) !== '')
        ? trim($e['voornaam']) . ' ' . trim($e['achternaam']) : (string)$e['naam'];
}
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>🎫 Badge generator - PeopleDisplay</title>
    <style>
        :root {
            --bg: #f3f5f9; --card: #fff; --line: #e2e8f0; --line-strong: #cbd5e0;
            --text: #1a202c; --muted: #64748b; --accent: #4c63d2; --accent-soft: #eef1fd;
            --ok: #059669; --danger: #dc2626; --radius: 12px;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        [hidden] { display: none !important; }
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Arial, sans-serif; background: var(--bg); color: var(--text); padding: 20px; line-height: 1.4; }
        button, input, select, textarea { font: inherit; color: inherit; }
        .page { max-width: 1400px; margin: 0 auto; }

        .header { background: var(--card); padding: 20px 24px; border-radius: var(--radius); margin-bottom: 20px; box-shadow: 0 1px 3px rgba(0,0,0,.08); display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-wrap: wrap; }
        .header h1 { font-size: 26px; }
        .header p { color: var(--muted); font-size: 14px; margin-top: 2px; }

        .btn { padding: 10px 18px; border: none; border-radius: 8px; cursor: pointer; font-weight: 600; font-size: 14px; text-decoration: none; display: inline-flex; align-items: center; justify-content: center; gap: 6px; transition: background .15s, box-shadow .15s, opacity .15s; }
        .btn:focus-visible, .tpl:focus-within, input:focus-visible, select:focus-visible, textarea:focus-visible { outline: 3px solid rgba(76,99,210,.35); outline-offset: 1px; }
        .btn-back { background: #718096; color: #fff; }
        .btn-back:hover { background: #4a5568; }
        .btn-primary { background: var(--accent); color: #fff; padding: 13px 22px; font-size: 15px; flex: 1; }
        .btn-primary:hover:not(:disabled) { background: #3b50b8; box-shadow: 0 4px 12px rgba(76,99,210,.35); }
        .btn-green { background: var(--ok); color: #fff; padding: 13px 22px; font-size: 15px; flex: 1; }
        .btn-green:hover:not(:disabled) { background: #047857; }
        .btn:disabled { opacity: .45; cursor: not-allowed; }
        .btn-small { background: #e8edf5; color: #334155; padding: 7px 12px; font-size: 13px; }
        .btn-small:hover { background: #d9e1ee; }
        .btn-bhv { background: #fee2e2; color: #991b1b; }
        .btn-bhv:hover { background: #fecaca; }

        .layout { display: grid; grid-template-columns: minmax(340px, 5fr) minmax(420px, 7fr); gap: 20px; align-items: start; }
        .card { background: var(--card); border-radius: var(--radius); padding: 22px; box-shadow: 0 1px 3px rgba(0,0,0,.08); }
        .card + .card { margin-top: 20px; }
        .card h2 { font-size: 18px; margin-bottom: 14px; display: flex; align-items: center; gap: 8px; }
        .card h3, legend { font-size: 14px; font-weight: 700; color: #334155; margin-bottom: 8px; }
        .hint { font-size: 12.5px; color: var(--muted); margin-top: 6px; }

        /* Medewerkers */
        .filters { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 10px; }
        label.field > span { display: block; font-size: 12.5px; font-weight: 600; color: var(--muted); margin-bottom: 3px; }
        select, input[type=text], textarea { width: 100%; padding: 9px 10px; border: 1.5px solid var(--line); border-radius: 8px; background: #fff; font-size: 14px; }
        select:focus, input[type=text]:focus, textarea:focus { border-color: var(--accent); outline: none; }
        .actions { display: flex; gap: 8px; flex-wrap: wrap; margin: 10px 0; }
        .count-line { font-size: 13px; color: var(--muted); margin-bottom: 8px; }
        .count-line strong { color: var(--text); }
        .employee-list { max-height: 640px; overflow-y: auto; border: 1.5px solid var(--line); border-radius: 10px; padding: 6px; }
        .employee-item { display: flex; align-items: center; gap: 10px; padding: 8px 10px; border: 1.5px solid transparent; border-radius: 8px; cursor: pointer; user-select: none; }
        .employee-item:hover { background: #f8fafc; }
        .employee-item.selected { background: var(--accent-soft); border-color: #c7d0f5; }
        .employee-item input { width: 18px; height: 18px; flex: none; accent-color: var(--accent); }
        .employee-photo { width: 38px; height: 38px; border-radius: 50%; object-fit: cover; flex: none; background: #e2e8f0; }
        .employee-initials { display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 13px; color: #fff; background: #94a3b8; }
        .employee-info { min-width: 0; flex: 1; }
        .employee-name { font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .employee-details { font-size: 12.5px; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .tag { font-size: 11px; font-weight: 700; padding: 2px 7px; border-radius: 99px; flex: none; }
        .tag-bhv { background: #fee2e2; color: #991b1b; }
        .tag-nophoto { background: #f1f5f9; color: #64748b; font-weight: 600; }
        .empty { text-align: center; color: var(--muted); padding: 30px 10px; font-size: 14px; }

        /* Voorbeeld */
        .preview-wrap { background: #e9edf4; border-radius: 10px; padding: 18px; text-align: center; }
        .preview-wrap canvas { width: 100%; max-width: 560px; height: auto; border-radius: 9px; box-shadow: 0 6px 20px rgba(15,23,42,.22); background: #fff; }
        .preview-bar { display: flex; align-items: center; justify-content: center; gap: 10px; margin-top: 12px; flex-wrap: wrap; font-size: 13px; color: var(--muted); }
        .seg { display: inline-flex; border: 1.5px solid var(--line-strong); border-radius: 8px; overflow: hidden; }
        .seg button { background: #fff; border: none; padding: 6px 12px; cursor: pointer; font-size: 13px; font-weight: 600; color: #475569; }
        .seg button[aria-pressed=true] { background: var(--accent); color: #fff; }
        .stats { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; margin-top: 14px; }
        .stat { background: #f8fafc; border-radius: 10px; padding: 10px; text-align: center; }
        .stat b { display: block; font-size: 24px; color: var(--accent); line-height: 1.1; }
        .stat span { font-size: 12.5px; color: var(--muted); }
        .generate { display: flex; gap: 10px; margin-top: 16px; flex-wrap: wrap; }
        .status { min-height: 22px; margin-top: 10px; font-size: 13.5px; }
        .status.ok { color: var(--ok); } .status.err { color: var(--danger); } .status.busy { color: var(--muted); }

        /* Ontwerp */
        fieldset { border: none; margin-bottom: 18px; min-width: 0; }
        .templates { display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px; }
        .tpl { border: 2px solid var(--line); border-radius: 10px; padding: 8px; cursor: pointer; display: block; background: #fff; transition: border-color .15s, box-shadow .15s; }
        .tpl:hover { border-color: var(--line-strong); }
        .tpl.on { border-color: var(--accent); box-shadow: 0 0 0 3px rgba(76,99,210,.15); }
        .tpl input { position: absolute; opacity: 0; pointer-events: none; }
        .tpl canvas { width: 100%; height: auto; display: block; border-radius: 6px; background: #f1f5f9; }
        .tpl b { display: block; margin-top: 6px; font-size: 14px; }
        .tpl small { color: var(--muted); font-size: 12px; }
        .row { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
        .opt { display: flex; align-items: center; gap: 8px; padding: 4px 0; cursor: pointer; font-size: 14px; }
        .opt input { width: 17px; height: 17px; accent-color: var(--accent); }
        input[type=color] { width: 46px; height: 36px; padding: 2px; border: 1.5px solid var(--line); border-radius: 8px; background: #fff; cursor: pointer; }
        .swatches { display: flex; gap: 6px; }
        .swatch { width: 26px; height: 26px; border-radius: 50%; border: 2px solid #fff; box-shadow: 0 0 0 1.5px var(--line-strong); cursor: pointer; padding: 0; }
        .logo-box { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .logo-box img { max-height: 44px; max-width: 110px; border: 1px solid var(--line); border-radius: 6px; background: #fff; padding: 3px; }
        #back-fields { margin-top: 8px; display: grid; gap: 8px; }
        textarea { resize: vertical; min-height: 64px; }

        @media (max-width: 1000px) { .layout { grid-template-columns: 1fr; } .employee-list { max-height: 420px; } }
        @media (max-width: 520px) { body { padding: 10px; } .filters { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
<div class="page">
    <div class="header">
        <div>
            <h1>🎫 Badge generator</h1>
            <p>Maak naambadges met een QR-code of streepjescode, bijvoorbeeld voor de scanner.</p>
        </div>
        <a href="dashboard.php" class="btn btn-back">← Terug naar dashboard</a>
    </div>

    <div class="layout">
        <!-- LINKS: medewerkers -->
        <section class="card" aria-labelledby="h-emp">
            <h2 id="h-emp">👥 Medewerkers</h2>

            <div class="filters">
                <label class="field"><span>Locatie</span>
                    <select id="filter-location">
                        <option value="">Alle locaties</option>
                        <?php foreach ($locations as $loc): ?><option value="<?= pd_h($loc) ?>"><?= pd_h($loc) ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label class="field"><span>Afdeling</span>
                    <select id="filter-afdeling">
                        <option value="">Alle afdelingen</option>
                        <?php foreach ($afdelingen as $afd): ?><option value="<?= pd_h($afd) ?>"><?= pd_h($afd) ?></option><?php endforeach; ?>
                    </select>
                </label>
            </div>
            <label class="field"><span>Zoeken op naam</span><input type="text" id="search-input" placeholder="Typ een naam…" autocomplete="off"></label>

            <div class="actions">
                <button type="button" class="btn btn-small" id="btn-all" title="Selecteer alle medewerkers die nu in de lijst staan">✓ Alles in de lijst</button>
                <button type="button" class="btn btn-small" id="btn-none">✗ Niets</button>
                <button type="button" class="btn btn-small btn-bhv" id="btn-bhv">🚨 Alleen BHV'ers</button>
            </div>
            <div class="count-line"><strong id="visible-count"><?= count($employees) ?></strong> in de lijst, <strong id="selected-count">0</strong> geselecteerd</div>

            <div class="employee-list" id="employee-list">
                <?php foreach ($employees as $emp): $nm = pd_badge_display_name($emp); ?>
                    <label class="employee-item"
                           data-id="<?= (int)$emp['id'] ?>"
                           data-location="<?= pd_h(mb_strtolower((string)$emp['locatie'])) ?>"
                           data-afdeling="<?= pd_h(mb_strtolower((string)$emp['afdeling'])) ?>"
                           data-name="<?= pd_h(mb_strtolower($nm . ' ' . $emp['naam'])) ?>"
                           data-bhv="<?= strtolower(trim((string)$emp['bhv'])) === 'ja' ? '1' : '0' ?>">
                        <input type="checkbox" aria-label="<?= pd_h($nm) ?>">
                        <?php if (!empty($emp['foto_url'])): ?>
                            <img src="<?= pd_h($emp['foto_url']) ?>" class="employee-photo" alt="" loading="lazy">
                        <?php else: ?>
                            <span class="employee-photo employee-initials"><?= pd_h(mb_strtoupper(mb_substr($nm, 0, 1))) ?></span>
                        <?php endif; ?>
                        <span class="employee-info">
                            <span class="employee-name" style="display:block"><?= pd_h($nm) ?></span>
                            <span class="employee-details" style="display:block"><?= pd_h(trim(($emp['functie'] ?: '-') . ($emp['locatie'] ? ' • ' . $emp['locatie'] : ''))) ?></span>
                        </span>
                        <?php if (empty($emp['foto_url'])): ?><span class="tag tag-nophoto" title="Geen foto: de badge toont de initialen">geen foto</span><?php endif; ?>
                        <?php if (strtolower(trim((string)$emp['bhv'])) === 'ja'): ?><span class="tag tag-bhv">BHV</span><?php endif; ?>
                    </label>
                <?php endforeach; ?>
                <div class="empty" id="no-match" hidden>Niemand gevonden met deze filters.</div>
                <?php if (!$employees): ?><div class="empty">Er zijn nog geen actieve medewerkers.</div><?php endif; ?>
            </div>
        </section>

        <!-- RECHTS: voorbeeld en ontwerp -->
        <div>
            <section class="card" aria-labelledby="h-prev">
                <h2 id="h-prev">👁 Voorbeeld</h2>
                <div class="preview-wrap">
                    <canvas id="preview-canvas" width="10" height="6" aria-label="Voorbeeld van de badge"></canvas>
                    <div class="preview-bar">
                        <span class="seg" id="side-seg" hidden>
                            <button type="button" data-side="front" aria-pressed="true">Voorkant</button>
                            <button type="button" data-side="back" aria-pressed="false">Achterkant</button>
                        </span>
                        <span class="seg" id="nav-seg" hidden>
                            <button type="button" id="prev-emp" aria-label="Vorige medewerker">◀</button>
                            <button type="button" id="next-emp" aria-label="Volgende medewerker">▶</button>
                        </span>
                        <span id="preview-caption"></span>
                    </div>
                </div>

                <div class="stats">
                    <div class="stat"><b id="stat-sel">0</b><span>Geselecteerd</span></div>
                    <div class="stat"><b id="stat-pages">0</b><span id="stat-pages-label">Pagina's (A4)</span></div>
                    <div class="stat"><b id="stat-total"><?= count($employees) ?></b><span>Actieve medewerkers</span></div>
                </div>

                <div class="generate">
                    <button type="button" id="btn-pdf" class="btn btn-primary" disabled>🎫 PDF maken om te printen</button>
                    <button type="button" id="btn-png" class="btn btn-green" disabled>🖼 PNG's downloaden (ZIP)</button>
                </div>
                <div class="status" id="status" role="status" aria-live="polite"></div>
            </section>

            <section class="card" aria-labelledby="h-design">
                <h2 id="h-design">🎨 Ontwerp</h2>

                <fieldset>
                    <legend>Sjabloon</legend>
                    <div class="templates" id="templates">
                        <label class="tpl" data-t="professional"><input type="radio" name="template" value="professional"><canvas></canvas><b>Professional</b><small>Gekleurde balk, foto, naam en code</small></label>
                        <label class="tpl" data-t="colorful"><input type="radio" name="template" value="colorful"><canvas></canvas><b>Colorful</b><small>Kleurrijk, leuk voor kinderopvang en scholen</small></label>
                        <label class="tpl" data-t="minimalist"><input type="radio" name="template" value="minimalist"><canvas></canvas><b>Minimalist</b><small>Zwart-wit en rustig</small></label>
                        <label class="tpl" data-t="emergency"><input type="radio" name="template" value="emergency"><canvas></canvas><b>Emergency</b><small>Rood, voor BHV-hulpverleners</small></label>
                    </div>
                </fieldset>

                <fieldset>
                    <legend>Kleur</legend>
                    <div class="row">
                        <input type="color" id="accent" value="#4c63d2" aria-label="Accentkleur">
                        <div class="swatches" id="swatches"></div>
                        <button type="button" class="btn btn-small" id="accent-reset">Standaard</button>
                    </div>
                    <p class="hint" id="accent-hint">De kleur van de balk, de rand en de accenten. Kies bijvoorbeeld de kleur van je organisatie.</p>
                </fieldset>

                <fieldset>
                    <legend>Logo (niet verplicht)</legend>
                    <input type="file" id="logo-file" accept="image/png,image/jpeg,image/gif,image/webp,image/svg+xml" hidden>
                    <div class="logo-box">
                        <button type="button" class="btn btn-small" id="logo-pick">📁 Kies een logo</button>
                        <img id="logo-img" alt="Gekozen logo" hidden>
                        <span id="logo-name" class="hint" style="margin:0">Geen logo gekozen</span>
                        <button type="button" class="btn btn-small" id="logo-remove" hidden>✕ Weghalen</button>
                    </div>
                    <p class="hint">Het logo wordt verkleind meegestuurd. Een logo met een doorzichtige achtergrond (PNG) werkt het mooist.</p>
                </fieldset>

                <fieldset>
                    <legend>Code op de badge</legend>
                    <label class="opt"><input type="radio" name="code" value="qr"> 🔲 QR-code</label>
                    <label class="opt"><input type="radio" name="code" value="barcode"> 📊 Streepjescode (Code 128)</label>
                    <label class="opt"><input type="radio" name="code" value="both"> 🔲📊 Allebei</label>
                    <p class="hint">De camera-scanner van PeopleDisplay leest alleen QR-codes. Een streepjescode werkt met een handscanner (USB of bluetooth).</p>
                </fieldset>

                <fieldset>
                    <legend>Op de badge</legend>
                    <label class="opt"><input type="checkbox" id="opt-afdeling"> Afdeling tonen</label>
                    <label class="opt"><input type="checkbox" id="opt-id"> Medewerker-ID leesbaar bij de code (handig als een code niet scant)</label>
                </fieldset>

                <fieldset>
                    <legend>Papier</legend>
                    <label class="opt"><input type="radio" name="layout" value="grid"> 10 badges per A4, met snijmarkeringen</label>
                    <label class="opt"><input type="radio" name="layout" value="single"> 1 badge per pagina (85,6 × 54 mm), voor een kaartprinter</label>
                </fieldset>

                <fieldset>
                    <legend>Achterkant</legend>
                    <label class="opt"><input type="checkbox" id="opt-back"> Achterkant toevoegen</label>
                    <div id="back-fields" hidden>
                        <label class="field"><span>Kop (bijvoorbeeld de naam van de organisatie)</span><input type="text" id="back-title" maxlength="60"></label>
                        <label class="field"><span>Tekst (bijvoorbeeld: Gevonden? Breng deze pas terug naar …)</span><textarea id="back-text" maxlength="240"></textarea></label>
                        <p class="hint">In de PDF staat de achterkant op een eigen pagina na de voorkanten. Print dubbelzijdig en draai over de <b>lange zijde</b>: de achterkanten staan gespiegeld, zodat ze precies achter de voorkant vallen.</p>
                    </div>
                </fieldset>
            </section>
        </div>
    </div>
</div>

<script src="vendor/qrcode-generator.js"></script>
<script src="vendor/JsBarcode.code128.min.js"></script>
<script src="vendor/jszip.min.js"></script>
<script src="badge_render.js?v=<?= urlencode(PD_CURRENT_VERSION) ?>"></script>
<script>
(function () {
    'use strict';

    var allEmployees = <?= json_encode($employees, $jsonFlags) ?>;
    var PX_PREVIEW = 8, PX_THUMB = 2.6, PX_EXPORT = 300 / 25.4;
    var SAMPLE = { id: 0, employee_id: 'E001', naam: 'Anna de Vries', voornaam: 'Anna', achternaam: 'de Vries',
                   functie: 'Directeur', afdeling: 'Onderwijs', locatie: 'Hoofdgebouw', foto_url: '', bhv: 'Ja' };
    var SWATCHES = ['#4C63D2', '#0E7490', '#047857', '#B45309', '#E0509A', '#7C3AED', '#334155'];
    var STORE_KEY = 'pd_badge_settings_v2';

    var S = { template: 'professional', accent: '', codeType: 'qr', showAfdeling: false, showId: true,
              layout: 'grid', backEnabled: false, backTitle: '', backText: '', logo: '' };
    var selected = new Set();       // employee ids (strings)
    var current = 0;                // index into the selection for the preview
    var side = 'front';
    var logoImg = null;
    var busy = false;

    function $(id) { return document.getElementById(id); }
    var items = Array.prototype.slice.call(document.querySelectorAll('.employee-item'));
    var byId = {};
    allEmployees.forEach(function (e) { byId[String(e.id)] = e; });

    // ---------- settings (remembered in this browser) ----------
    function save() {
        try { localStorage.setItem(STORE_KEY, JSON.stringify(S)); } catch (e) { /* private mode or full: ignore */ }
    }
    function load() {
        try {
            var v = JSON.parse(localStorage.getItem(STORE_KEY) || 'null');
            if (v && typeof v === 'object') for (var k in S) if (k in v && typeof v[k] === typeof S[k]) S[k] = v[k];
        } catch (e) { /* ignore */ }
        if (!PDBadge.DEFAULT_ACCENT[S.template]) S.template = 'professional';
    }
    function opts() {
        return { template: S.template, accent: S.accent, codeType: S.codeType, showAfdeling: S.showAfdeling,
                 showId: S.showId, backTitle: S.backTitle, backText: S.backText };
    }
    function selectedEmployees() {   // in list order
        return allEmployees.filter(function (e) { return selected.has(String(e.id)); });
    }

    // ---------- selection ----------
    function visible(item) { return !item.hidden; }
    function setItem(item, on) {
        var id = item.dataset.id;
        if (on) selected.add(id); else selected.delete(id);
        item.classList.toggle('selected', on);
        item.querySelector('input').checked = on;
    }
    function filterList() {
        var loc = $('filter-location').value.toLowerCase();
        var afd = $('filter-afdeling').value.toLowerCase();
        var q = $('search-input').value.trim().toLowerCase();
        var shown = 0;
        items.forEach(function (it) {
            var ok = (!loc || it.dataset.location === loc) && (!afd || it.dataset.afdeling === afd) && (!q || it.dataset.name.indexOf(q) !== -1);
            it.hidden = !ok;
            if (ok) shown++;
        });
        $('visible-count').textContent = shown;
        $('no-match').hidden = shown !== 0 || !items.length;
    }
    function selectionChanged() {
        var n = selected.size;
        $('selected-count').textContent = n;
        $('stat-sel').textContent = n;
        var pages = S.layout === 'single' ? n : Math.ceil(n / 10);
        if (S.backEnabled) pages *= 2;
        $('stat-pages').textContent = pages;
        $('stat-pages-label').textContent = S.layout === 'single' ? 'Pagina\'s (kaartformaat)' : 'Pagina\'s (A4)';
        $('btn-pdf').disabled = busy || n === 0;
        $('btn-png').disabled = busy || n === 0;
        var list = selectedEmployees();
        if (current >= list.length) current = Math.max(0, list.length - 1);
        $('nav-seg').hidden = list.length < 2;
        renderPreview();
    }

    // ---------- rendering ----------
    var timer = null;
    function renderSoon() { clearTimeout(timer); timer = setTimeout(renderAll, 60); }
    function previewEmployee() {
        var list = selectedEmployees();
        return list.length ? list[Math.min(current, list.length - 1)] : SAMPLE;
    }
    function renderPreview() {
        var canvas = $('preview-canvas'), emp = previewEmployee(), list = selectedEmployees();
        $('side-seg').hidden = !S.backEnabled;
        if (!S.backEnabled) side = 'front';
        Array.prototype.forEach.call($('side-seg').querySelectorAll('button'), function (b) {
            b.setAttribute('aria-pressed', b.dataset.side === side ? 'true' : 'false');
        });
        var p = side === 'back'
            ? PDBadge.renderBack(canvas, opts(), logoImg, PX_PREVIEW)
            : PDBadge.renderFront(canvas, emp, opts(), logoImg, PX_PREVIEW);
        $('preview-caption').textContent = list.length
            ? (side === 'back' ? 'Achterkant' : PDBadge.displayName(emp)) + (list.length > 1 ? '  (' + (Math.min(current, list.length - 1) + 1) + ' van ' + list.length + ')' : '')
            : 'Voorbeeld met een fictieve medewerker. Selecteer medewerkers om hun badge te zien.';
        return p;
    }
    function renderThumbs() {
        var emp = previewEmployee();
        Array.prototype.forEach.call(document.querySelectorAll('.tpl'), function (tpl) {
            var t = tpl.dataset.t, o = opts();
            o.template = t;
            tpl.classList.toggle('on', t === S.template);
            tpl.querySelector('input').checked = (t === S.template);
            PDBadge.renderFront(tpl.querySelector('canvas'), emp, o, logoImg, PX_THUMB);
        });
    }
    function renderAll() {
        // controls
        $('accent').value = (S.accent || PDBadge.DEFAULT_ACCENT[S.template]).toLowerCase();
        var emerg = S.template === 'emergency';
        $('accent').disabled = emerg;
        $('accent-reset').disabled = emerg;
        Array.prototype.forEach.call($('swatches').children, function (b) { b.disabled = emerg; b.style.opacity = emerg ? .4 : 1; });
        $('accent-hint').textContent = emerg
            ? 'Het sjabloon Emergency is altijd rood, zodat het direct opvalt.'
            : 'De kleur van de balk, de rand en de accenten. Kies bijvoorbeeld de kleur van je organisatie.';
        document.querySelector('input[name=code][value=' + S.codeType + ']').checked = true;
        document.querySelector('input[name=layout][value=' + S.layout + ']').checked = true;
        $('opt-afdeling').checked = S.showAfdeling;
        $('opt-id').checked = S.showId;
        $('opt-back').checked = S.backEnabled;
        $('back-fields').hidden = !S.backEnabled;
        selectionChanged();
        renderThumbs();
    }

    // ---------- logo ----------
    function setLogo(dataUrl, name) {
        S.logo = dataUrl || '';
        if (!dataUrl) {
            logoImg = null;
        }
        $('logo-img').hidden = !dataUrl;
        $('logo-remove').hidden = !dataUrl;
        $('logo-name').textContent = dataUrl ? name : 'Geen logo gekozen';
        if (dataUrl) {
            $('logo-img').src = dataUrl;
            PDBadge.loadImage(dataUrl).then(function (img) { logoImg = img; renderAll(); });
        } else {
            renderAll();
        }
        save();
    }
    function handleLogoFile(file) {
        if (!file) return;
        if (!/^image\//.test(file.type)) { setStatus('Kies een afbeelding (PNG, JPEG of GIF).', 'err'); return; }
        var reader = new FileReader();
        reader.onload = function () {
            var img = new Image();
            img.onload = function () {
                // Verklein en bewaar als PNG: klein om te versturen, en altijd een formaat dat de PDF aankan.
                var iw = img.naturalWidth || 300, ih = img.naturalHeight || 300;
                var k = Math.min(1, 600 / Math.max(iw, ih)), c = document.createElement('canvas');
                c.width = Math.max(1, Math.round(iw * k)); c.height = Math.max(1, Math.round(ih * k));
                c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
                setLogo(c.toDataURL('image/png'), file.name);
                setStatus('', '');
            };
            img.onerror = function () { setStatus('Dit logo kon niet worden gelezen.', 'err'); };
            img.src = reader.result;
        };
        reader.readAsDataURL(file);
    }

    // ---------- output ----------
    function setStatus(msg, cls) { var s = $('status'); s.textContent = msg; s.className = 'status ' + (cls || ''); }
    function setBusy(on) { busy = on; selectionChanged(); }
    function download(blob, name) {
        var url = URL.createObjectURL(blob), a = document.createElement('a');
        a.href = url; a.download = name; document.body.appendChild(a); a.click(); document.body.removeChild(a);
        setTimeout(function () { URL.revokeObjectURL(url); }, 2000);
    }
    function stamp() {
        var d = new Date(), p = function (n) { return String(n).padStart(2, '0'); };
        return d.getFullYear() + p(d.getMonth() + 1) + p(d.getDate()) + '_' + p(d.getHours()) + p(d.getMinutes());
    }

    async function makePdf() {
        var list = selectedEmployees();
        if (!list.length || busy) return;
        setBusy(true);
        setStatus('De PDF wordt gemaakt…', 'busy');
        try {
            var res = await fetch('../api/generate_badges.php', {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    employee_ids: list.map(function (e) { return e.id; }),
                    template: S.template, code_type: S.codeType, accent: S.accent,
                    show_afdeling: S.showAfdeling, show_id: S.showId, layout: S.layout,
                    back: { enabled: S.backEnabled, title: S.backTitle, text: S.backText },
                    logo: S.logo || null
                })
            });
            if (!res.ok) {
                var msg = 'Er ging iets mis (code ' + res.status + ').';
                try { var j = await res.json(); if (j && j.error) msg = j.error; } catch (e) { /* no JSON */ }
                throw new Error(msg);
            }
            download(await res.blob(), 'badges_' + stamp() + '.pdf');
            setStatus('✅ De PDF is gedownload (' + list.length + (list.length === 1 ? ' badge' : ' badges') + ').', 'ok');
        } catch (err) {
            setStatus('❌ ' + err.message, 'err');
        } finally {
            setBusy(false);
        }
    }

    function fileSafe(s) {
        return String(s).normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^A-Za-z0-9_-]+/g, '_').replace(/^_+|_+$/g, '') || 'badge';
    }
    function toBlob(canvas) {
        return new Promise(function (resolve, reject) {
            try { canvas.toBlob(function (b) { b ? resolve(b) : reject(new Error('leeg')); }, 'image/png'); } catch (e) { reject(e); }
        });
    }
    async function makePng() {
        var list = selectedEmployees();
        if (!list.length || busy) return;
        setBusy(true);
        try {
            var zip = new JSZip(), canvas = document.createElement('canvas'), used = {};
            for (var i = 0; i < list.length; i++) {
                setStatus('Bezig met badge ' + (i + 1) + ' van ' + list.length + '…', 'busy');
                await PDBadge.renderFront(canvas, list[i], opts(), logoImg, PX_EXPORT);
                var base = fileSafe((list[i].employee_id || list[i].id) + '_' + PDBadge.displayName(list[i]));
                used[base] = (used[base] || 0) + 1;
                zip.file(base + (used[base] > 1 ? '_' + used[base] : '') + '.png', await toBlob(canvas));
            }
            if (S.backEnabled) {
                await PDBadge.renderBack(canvas, opts(), logoImg, PX_EXPORT);
                zip.file('achterkant.png', await toBlob(canvas));
            }
            setStatus('Het ZIP-bestand wordt samengesteld…', 'busy');
            download(await zip.generateAsync({ type: 'blob' }), 'badges_png_' + stamp() + '.zip');
            setStatus('✅ ' + list.length + (list.length === 1 ? ' PNG' : ' PNG\'s') + ' gedownload in een ZIP-bestand (300 dpi, 85,6 × 54 mm).', 'ok');
        } catch (err) {
            var cors = err && err.name === 'SecurityError';
            setStatus('❌ ' + (cors ? 'Een foto komt van een andere website en kan niet worden gebruikt. Maak in dat geval een PDF.' : 'De PNG\'s konden niet worden gemaakt: ' + err.message), 'err');
        } finally {
            setBusy(false);
        }
    }

    // ---------- events ----------
    items.forEach(function (it) {
        it.querySelector('input').addEventListener('change', function (e) { setItem(it, e.target.checked); selectionChanged(); renderThumbs(); });
    });
    $('btn-all').addEventListener('click', function () { items.forEach(function (it) { if (visible(it)) setItem(it, true); }); selectionChanged(); renderThumbs(); });
    $('btn-none').addEventListener('click', function () { items.forEach(function (it) { setItem(it, false); }); selectionChanged(); renderThumbs(); });
    $('btn-bhv').addEventListener('click', function () {
        var n = 0;
        items.forEach(function (it) { var on = it.dataset.bhv === '1'; setItem(it, on); if (on) n++; });
        selectionChanged(); renderThumbs();
        setStatus(n ? n + ' BHV\'ers geselecteerd.' : 'Er zijn geen BHV\'ers in de lijst.', n ? 'ok' : 'err');
    });
    ['filter-location', 'filter-afdeling'].forEach(function (id) { $(id).addEventListener('change', filterList); });
    $('search-input').addEventListener('input', filterList);

    Array.prototype.forEach.call(document.querySelectorAll('input[name=template]'), function (r) {
        r.addEventListener('change', function () { S.template = r.value; save(); renderAll(); });
    });
    Array.prototype.forEach.call(document.querySelectorAll('input[name=code]'), function (r) {
        r.addEventListener('change', function () { S.codeType = r.value; save(); renderAll(); });
    });
    Array.prototype.forEach.call(document.querySelectorAll('input[name=layout]'), function (r) {
        r.addEventListener('change', function () { S.layout = r.value; save(); renderAll(); });
    });
    $('accent').addEventListener('input', function () { S.accent = this.value; save(); renderSoon(); });
    $('accent-reset').addEventListener('click', function () { S.accent = ''; save(); renderAll(); });
    SWATCHES.forEach(function (c) {
        var b = document.createElement('button');
        b.type = 'button'; b.className = 'swatch'; b.style.background = c; b.title = c; b.setAttribute('aria-label', 'Kleur ' + c);
        b.addEventListener('click', function () { S.accent = c.toLowerCase(); save(); renderAll(); });
        $('swatches').appendChild(b);
    });
    $('opt-afdeling').addEventListener('change', function () { S.showAfdeling = this.checked; save(); renderAll(); });
    $('opt-id').addEventListener('change', function () { S.showId = this.checked; save(); renderAll(); });
    $('opt-back').addEventListener('change', function () { S.backEnabled = this.checked; if (this.checked) side = 'back'; save(); renderAll(); });
    $('back-title').addEventListener('input', function () { S.backTitle = this.value; save(); renderSoon(); });
    $('back-text').addEventListener('input', function () { S.backText = this.value; save(); renderSoon(); });
    $('logo-pick').addEventListener('click', function () { $('logo-file').click(); });
    $('logo-file').addEventListener('change', function () { handleLogoFile(this.files[0]); this.value = ''; });
    $('logo-remove').addEventListener('click', function () { setLogo('', ''); });
    Array.prototype.forEach.call($('side-seg').querySelectorAll('button'), function (b) {
        b.addEventListener('click', function () { side = b.dataset.side; renderPreview(); });
    });
    $('prev-emp').addEventListener('click', function () { var n = selected.size; if (n) { current = (current - 1 + n) % n; side = 'front'; renderAll(); } });
    $('next-emp').addEventListener('click', function () { var n = selected.size; if (n) { current = (current + 1) % n; side = 'front'; renderAll(); } });
    $('btn-pdf').addEventListener('click', makePdf);
    $('btn-png').addEventListener('click', makePng);

    // ---------- start ----------
    load();
    $('back-title').value = S.backTitle;
    $('back-text').value = S.backText;
    filterList();
    if (S.logo) {
        $('logo-img').src = S.logo; $('logo-img').hidden = false; $('logo-remove').hidden = false; $('logo-name').textContent = 'Bewaard logo';
        PDBadge.loadImage(S.logo).then(function (img) { logoImg = img; renderAll(); });
    }
    renderAll();
})();
</script>
</body>
</html>
