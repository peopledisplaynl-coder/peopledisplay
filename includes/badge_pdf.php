<?php
/**
 * PeopleDisplay
 * Copyright (c) 2024 Ton Labee — https://peopledisplay.nl
 *
 * Starter versie: GNU AGPL v3 (zie /LICENSE)
 * Commercieel gebruik boven Starter limieten vereist een licentie.
 */
/**
 * Badges als PDF (/includes/badge_pdf.php).
 *
 * Tekent de badges van de Badge generator (admin/badges_generate.php) met TCPDF.
 * Het ontwerp is hetzelfde als dat van de voorvertoning en de PNG-export in de browser
 * (admin/badge_render.js): alle maten zijn in millimeter op een kaart van 85,6 x 54 mm.
 * Verander je hier een maat, verander hem daar dan ook.
 *
 * Geen databasetoegang: de aanroeper geeft de medewerkers en de opties mee.
 */

const PD_BADGE_W = 85.6;
const PD_BADGE_H = 54.0;
const PD_BADGE_FOOTER_Y = 39.0;
const PD_BADGE_MAX = 500;
const PD_BADGE_TEMPLATES = ['professional', 'colorful', 'minimalist', 'emergency'];
const PD_BADGE_DEFAULT_ACCENT = [
    'professional' => '#4C63D2',
    'colorful'     => '#E0509A',
    'minimalist'   => '#111111',
    'emergency'    => '#DC2626',
];

// ── Opties ───────────────────────────────────────────────────────────────

/**
 * Maak van de ingestuurde gegevens veilige, vaste opties.
 */
function pd_badge_normalize_options(array $d): array
{
    $template = in_array($d['template'] ?? '', PD_BADGE_TEMPLATES, true) ? $d['template'] : 'professional';
    $code = in_array($d['code_type'] ?? '', ['qr', 'barcode', 'both'], true) ? $d['code_type'] : 'qr';
    $accent = (string)($d['accent'] ?? '');
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $accent)) {
        $accent = '';
    }
    $back = is_array($d['back'] ?? null) ? $d['back'] : [];
    $clean = function ($v, int $max): string {
        $v = trim((string)$v);
        $v = preg_replace('/[^\P{C}\n]+/u', '', $v) ?? '';   // geen stuurtekens, wel regeleinden
        return mb_substr($v, 0, $max);
    };
    return [
        'template'      => $template,
        'code_type'     => $code,
        'accent'        => $accent,
        'show_afdeling' => !empty($d['show_afdeling']),
        'show_id'       => !empty($d['show_id']),
        'layout'        => (($d['layout'] ?? '') === 'single') ? 'single' : 'grid',
        'back'          => !empty($back['enabled']),
        'back_title'    => $clean($back['title'] ?? '', 60),
        'back_text'     => $clean($back['text'] ?? '', 240),
    ];
}

/**
 * Een logo uit een data-URL ("data:image/png;base64,..."): alleen PNG, JPEG of GIF, ten
 * hoogste 1,5 MB. Geeft de bytes of null.
 */
function pd_badge_logo_from_data_url($dataUrl): ?string
{
    if (!is_string($dataUrl) || strpos($dataUrl, 'data:image/') !== 0) {
        return null;
    }
    $comma = strpos($dataUrl, ',');
    if ($comma === false || strlen($dataUrl) > 2200000) {
        return null;
    }
    $bin = base64_decode(substr($dataUrl, $comma + 1), true);
    if ($bin === false || strlen($bin) > 1572864) {
        return null;
    }
    $info = @getimagesizefromstring($bin);
    if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF], true)) {
        return null;
    }
    return $bin;
}

// ── Kleuren en namen ─────────────────────────────────────────────────────

function pd_badge_hex_rgb(string $hex): ?array
{
    if (!preg_match('/^#?([0-9a-fA-F]{6})$/', $hex, $m)) {
        return null;
    }
    $n = hexdec($m[1]);
    return [($n >> 16) & 255, ($n >> 8) & 255, $n & 255];
}

function pd_badge_lum(array $c): float
{
    $f = static function ($v) {
        $v /= 255;
        return $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
    };
    return 0.2126 * $f($c[0]) + 0.7152 * $f($c[1]) + 0.0722 * $f($c[2]);
}

function pd_badge_mix(array $a, array $b, float $t): array
{
    return [(int)round($a[0] + ($b[0] - $a[0]) * $t), (int)round($a[1] + ($b[1] - $a[1]) * $t), (int)round($a[2] + ($b[2] - $a[2]) * $t)];
}

/** Tekstkleur op de accentkleur. */
function pd_badge_on_accent(array $c): array
{
    return pd_badge_lum($c) > 0.45 ? [17, 24, 39] : [255, 255, 255];
}

/** Accentkleur als tekstkleur op wit. */
function pd_badge_accent_text(array $c): array
{
    return pd_badge_lum($c) > 0.4 ? pd_badge_mix($c, [0, 0, 0], 0.5) : $c;
}

function pd_badge_accent(string $template, string $accent): array
{
    if ($template === 'emergency') {
        return [220, 38, 38];
    }
    return pd_badge_hex_rgb($accent) ?? pd_badge_hex_rgb(PD_BADGE_DEFAULT_ACCENT[$template] ?? '#4C63D2');
}

function pd_badge_name(array $e): string
{
    $v = trim((string)($e['voornaam'] ?? ''));
    $a = trim((string)($e['achternaam'] ?? ''));
    return ($v !== '' && $a !== '') ? $v . ' ' . $a : trim((string)($e['naam'] ?? ''));
}

function pd_badge_initials(array $e): string
{
    $v = trim((string)($e['voornaam'] ?? ''));
    $a = trim((string)($e['achternaam'] ?? ''));
    if ($v !== '' && $a !== '') {
        $aw = preg_split('/\s+/', $a, -1, PREG_SPLIT_NO_EMPTY) ?: [$a];
        $main = end($aw);
        foreach ($aw as $w) {   // eerste woord met hoofdletter: slaat "de", "van der" over
            if (mb_substr($w, 0, 1) !== mb_strtolower(mb_substr($w, 0, 1))) {
                $main = $w;
                break;
            }
        }
        $s = mb_substr($v, 0, 1) . mb_substr($main, 0, 1);
    } else {
        $parts = preg_split('/\s+/', pd_badge_name($e), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $s = count($parts) > 1 ? mb_substr($parts[0], 0, 1) . mb_substr(end($parts), 0, 1) : mb_substr($parts[0] ?? '?', 0, 2);
    }
    return mb_strtoupper($s);
}

function pd_badge_is_bhv(array $e): bool
{
    return strtolower(trim((string)($e['bhv'] ?? ''))) === 'ja';
}

// ── Afbeeldingen ─────────────────────────────────────────────────────────

/**
 * Foto van een medewerker als ['kind' => 'img'|'svg', 'data' => bytes, 'w' => int, 'h' => int].
 * Eigen foto's (de adres van deze website of een pad) worden van schijf gelezen, niet via
 * het internet. Een foto van een andere website wordt met een korte time-out opgehaald.
 */
function pd_badge_load_photo(string $url, string $root): ?array
{
    $url = trim($url);
    if ($url === '') {
        return null;
    }
    $path = parse_url($url, PHP_URL_PATH) ?: '';
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    $own  = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    $bin  = null;

    if ($host === '' || $host === $own || preg_match('~^/(images|uploads)/~', $path)) {
        $rootReal = realpath($root);
        $cand = $rootReal ? realpath($rootReal . '/' . ltrim(rawurldecode($path), '/')) : false;
        if ($cand && strpos($cand, $rootReal . DIRECTORY_SEPARATOR) === 0 && is_file($cand) && filesize($cand) <= 6291456) {
            $bin = @file_get_contents($cand);
        }
    }
    if ($bin === null && $host !== '' && preg_match('~^https?://~i', $url)) {
        $ip = gethostbyname($host);
        if ($ip !== $host && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            $ctx = stream_context_create(['http' => ['timeout' => 4, 'follow_location' => 0, 'ignore_errors' => false]]);
            $bin = @file_get_contents($url, false, $ctx, 0, 6291457);
            if ($bin !== false && strlen($bin) > 6291456) {
                $bin = false;
            }
        }
        if ($bin === false) {
            $bin = null;
        }
    }
    if ($bin === null || $bin === '') {
        return null;
    }
    if (stripos(ltrim($bin), '<svg') !== false && stripos(substr($bin, 0, 1024), '<svg') !== false) {
        return ['kind' => 'svg', 'data' => $bin, 'w' => 1, 'h' => 1];
    }
    $info = @getimagesizefromstring($bin);
    if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF], true)) {
        // WebP of iets anders: omzetten met GD als dat kan
        if (function_exists('imagecreatefromstring') && ($im = @imagecreatefromstring($bin))) {
            ob_start();
            imagejpeg($im, null, 90);
            $bin = ob_get_clean();
            imagedestroy($im);
            $info = @getimagesizefromstring($bin);
        }
        if (!$info) {
            return null;
        }
    }
    return ['kind' => 'img', 'data' => $bin, 'w' => max(1, (int)$info[0]), 'h' => max(1, (int)$info[1])];
}

/** Ruim oude tijdelijke bestanden van de vorige badge generator op (logo's en foto's). */
function pd_badge_cleanup_tmp(string $root): void
{
    foreach (['tmp/badge_logos', 'tmp/badge_photos'] as $dir) {
        $full = $root . '/' . $dir;
        if (!is_dir($full)) {
            continue;
        }
        foreach (glob($full . '/*') ?: [] as $f) {
            if (is_file($f) && filemtime($f) < time() - 86400) {
                @unlink($f);
            }
        }
    }
}

// ── Tekenen ──────────────────────────────────────────────────────────────

function pd_badge_font(string $text): string
{
    // De standaardlettertypen kennen alleen Latijn-1; voor andere tekens (Pools, Turks, ...) DejaVu.
    return preg_match('/[^\x{0000}-\x{00FF}\x{20AC}\x{2019}\x{2013}]/u', $text) ? 'dejavusanscondensed' : 'helvetica';
}

function pd_badge_fill($pdf, array $c, float $alpha = 1.0): void
{
    $pdf->SetFillColor($c[0], $c[1], $c[2]);
    $pdf->SetAlpha($alpha);
}

function pd_badge_rr($pdf, float $x, float $y, float $w, float $h, float $r, array $c, float $alpha = 1.0, string $corners = '1111'): void
{
    pd_badge_fill($pdf, $c, $alpha);
    $pdf->RoundedRect($x, $y, $w, $h, $r, $corners, 'F');
    $pdf->SetAlpha(1);
}

function pd_badge_stroke_rr($pdf, float $x, float $y, float $w, float $h, float $r, array $c, float $lw): void
{
    $pdf->SetDrawColor($c[0], $c[1], $c[2]);
    $pdf->SetLineWidth($lw);
    $pdf->RoundedRect($x, $y, $w, $h, $r, '1111', 'D');
}

function pd_badge_rect($pdf, float $x, float $y, float $w, float $h, array $c, float $alpha = 1.0): void
{
    pd_badge_fill($pdf, $c, $alpha);
    $pdf->Rect($x, $y, $w, $h, 'F');
    $pdf->SetAlpha(1);
}

function pd_badge_circle($pdf, float $cx, float $cy, float $r, ?array $fill, float $alpha = 1.0, ?array $stroke = null, float $lw = 0.0): void
{
    $style = '';
    if ($fill) {
        pd_badge_fill($pdf, $fill, $alpha);
        $style .= 'F';
    }
    if ($stroke && $lw > 0) {
        $pdf->SetDrawColor($stroke[0], $stroke[1], $stroke[2]);
        $pdf->SetLineWidth($lw);
        $style .= 'D';
    }
    $pdf->Circle($cx, $cy, $r, 0, 360, $style);
    $pdf->SetAlpha(1);
}

function pd_badge_hline($pdf, float $x1, float $x2, float $y, array $c, float $lw): void
{
    $pdf->SetDrawColor($c[0], $c[1], $c[2]);
    $pdf->SetLineWidth($lw);
    $pdf->Line($x1, $y, $x2, $y);
}

function pd_badge_text_width($pdf, string $s, string $font, string $style, float $pt): float
{
    return $pdf->GetStringWidth($s, $font, $style, $pt);
}

/**
 * Tekst in een vak van w x h mm, verticaal gecentreerd, uitlijning L/C/R. De tekst wordt
 * kleiner gezet tot hij past, en als het niet anders kan afgekapt met "...".
 */
function pd_badge_text($pdf, string $str, float $x, float $y, float $w, float $h, array $o): float
{
    if ($str === '') {
        return 0.0;
    }
    $font = pd_badge_font($str);
    $style = !empty($o['bold']) ? 'B' : '';
    $pt = (float)$o['pt'];
    $min = (float)($o['min'] ?? $pt);
    while ($pt > $min && pd_badge_text_width($pdf, $str, $font, $style, $pt) > $w) {
        $pt -= 0.5;
    }
    if ($pt < $min) {
        $pt = $min;
    }
    $t = $str;
    if (pd_badge_text_width($pdf, $t, $font, $style, $pt) > $w) {
        while (mb_strlen($t) > 1 && pd_badge_text_width($pdf, $t . '...', $font, $style, $pt) > $w) {
            $t = mb_substr($t, 0, -1);
        }
        $t = rtrim($t) . '...';
    }
    $tw = pd_badge_text_width($pdf, $t, $font, $style, $pt);
    $c = $o['color'];
    $pdf->SetFont($font, $style, $pt);
    $pdf->SetTextColor($c[0], $c[1], $c[2]);
    $pdf->SetXY($x, $y);
    $pdf->Cell($w, $h, $t, 0, 0, $o['align'] ?? 'L', false, '', 0, false, 'T', 'M');
    return $tw;
}

/**
 * Naam: op een regel (hooguit tot 9 pt verkleind), of op twee regels van 10 pt als de naam lang is.
 * Geeft terug hoeveel lager de regels onder de naam moeten beginnen (0 of 3,4 mm).
 */
function pd_badge_name_block($pdf, string $name, float $x, float $y, float $w, array $color, bool $upper = false): float
{
    $str = $upper ? mb_strtoupper($name) : $name;
    $font = pd_badge_font($str);
    $p = 11.5;
    while ($p > 9 && pd_badge_text_width($pdf, $str, $font, 'B', $p) > $w) {
        $p -= 0.5;
    }
    if (pd_badge_text_width($pdf, $str, $font, 'B', $p) <= $w) {
        pd_badge_text($pdf, $str, $x, $y, $w, 6, ['bold' => true, 'pt' => $p, 'color' => $color]);
        return 0.0;
    }
    $words = preg_split('/\s+/', $str, -1, PREG_SPLIT_NO_EMPTY) ?: [$str];
    $l1 = '';
    $i = 0;
    while ($i < count($words) - 1 && pd_badge_text_width($pdf, $l1 !== '' ? $l1 . ' ' . $words[$i] : $words[$i], $font, 'B', 10) <= $w) {
        $l1 = $l1 !== '' ? $l1 . ' ' . $words[$i] : $words[$i];
        $i++;
    }
    if ($l1 === '') {
        $l1 = $words[0];
        $i = 1;
    }
    $l2 = implode(' ', array_slice($words, $i));
    pd_badge_text($pdf, $l1, $x, $y - 0.2, $w, 4.8, ['bold' => true, 'pt' => 10, 'min' => 7.5, 'color' => $color]);
    pd_badge_text($pdf, $l2, $x, $y + 4.4, $w, 4.8, ['bold' => true, 'pt' => 10, 'min' => 7.5, 'color' => $color]);
    return 3.4;
}

/** Verdeel tekst over regels (woordafbreking), hoogstens $maxLines regels. */
function pd_badge_wrap($pdf, string $str, bool $bold, float $pt, float $maxW, int $maxLines): array
{
    $font = pd_badge_font($str);
    $style = $bold ? 'B' : '';
    $lines = [];
    foreach (preg_split('/\r?\n/', $str) as $para) {
        $words = preg_split('/\s+/', $para, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!$words) {
            $lines[] = '';
            continue;
        }
        $line = '';
        foreach ($words as $word) {
            $try = $line === '' ? $word : $line . ' ' . $word;
            if ($line !== '' && pd_badge_text_width($pdf, $try, $font, $style, $pt) > $maxW) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $try;
            }
        }
        $lines[] = $line;
    }
    if (count($lines) > $maxLines) {
        $lines = array_slice($lines, 0, $maxLines);
        $last = $lines[$maxLines - 1] . ' ...';
        while (mb_strlen($last) > 4 && pd_badge_text_width($pdf, $last, $font, $style, $pt) > $maxW) {
            $last = mb_substr($last, 0, -5) . ' ...';
        }
        $lines[$maxLines - 1] = $last;
    }
    return $lines;
}

/** Een afbeelding uit bytes tekenen. */
function pd_badge_image($pdf, string $bin, float $x, float $y, float $w, float $h): void
{
    $pdf->Image('@' . $bin, $x, $y, $w, $h, '', '', '', false, 300, '', false, false, 0, false, false, false);
}

/** Foto bijgesneden (cover) in een cirkel. */
function pd_badge_draw_photo_circle($pdf, ?array $photo, float $cx, float $cy, float $r): bool
{
    if (!$photo) {
        return false;
    }
    $pdf->StartTransform();
    $pdf->Circle($cx, $cy, $r, 0, 360, 'CNZ');
    if ($photo['kind'] === 'svg') {
        $pdf->ImageSVG('@' . $photo['data'], $cx - $r, $cy - $r, 2 * $r, 2 * $r, '', '', '', 0, false);
    } else {
        $k = max(2 * $r / $photo['w'], 2 * $r / $photo['h']);
        $dw = $photo['w'] * $k;
        $dh = $photo['h'] * $k;
        pd_badge_image($pdf, $photo['data'], $cx - $dw / 2, $cy - $dh / 2, $dw, $dh);
    }
    $pdf->StopTransform();
    return true;
}

/** Afmetingen van een logo dat in een vak past (contain). */
function pd_badge_contain(?array $logo, float $maxW, float $maxH): array
{
    $k = min($maxW / $logo['w'], $maxH / $logo['h']);
    return [$logo['w'] * $k, $logo['h'] * $k];
}

function pd_badge_photo_block($pdf, array $e, ?array $photo, float $cx, float $cy, float $r, array $ring, float $ringW, array $tint): void
{
    pd_badge_circle($pdf, $cx, $cy, $r + 0.9, [255, 255, 255], 1.0, $ring, $ringW);
    if (!pd_badge_draw_photo_circle($pdf, $photo, $cx, $cy, $r)) {
        pd_badge_circle($pdf, $cx, $cy, $r, $tint, 1.0);
        pd_badge_text($pdf, pd_badge_initials($e), $cx - $r, $cy - $r, 2 * $r, 2 * $r,
            ['bold' => true, 'pt' => $r * 2.0, 'min' => 8, 'color' => $ring, 'align' => 'C']);
    }
}

function pd_badge_bhv_pill($pdf, float $x, float $y, ?array $border): void
{
    pd_badge_rr($pdf, $x, $y, 11, 4.6, 1.2, [220, 38, 38]);
    if ($border) {
        pd_badge_stroke_rr($pdf, $x, $y, 11, 4.6, 1.2, $border, 0.3);
    }
    pd_badge_text($pdf, 'BHV', $x, $y, 11, 4.6, ['bold' => true, 'pt' => 6.5, 'color' => [255, 255, 255], 'align' => 'C']);
}

function pd_badge_bhv_dot($pdf, float $cx, float $cy): void
{
    pd_badge_circle($pdf, $cx, $cy, 3.8, [220, 38, 38], 1.0, [255, 255, 255], 0.5);
    pd_badge_text($pdf, 'BHV', $cx - 3.8, $cy - 3.8, 7.6, 7.6, ['bold' => true, 'pt' => 5, 'color' => [255, 255, 255], 'align' => 'C']);
}

/** Logo op een wit afgerond vlakje, op x met midden cy. Geeft de breedte van het vlakje. */
function pd_badge_chip_logo($pdf, array $logo, float $x, float $cy, float $maxW, float $maxH): float
{
    [$lw, $lh] = pd_badge_contain($logo, $maxW, $maxH);
    pd_badge_rr($pdf, $x, $cy - ($lh + 2) / 2, $lw + 2, $lh + 2, 1.4, [255, 255, 255]);
    pd_badge_image($pdf, $logo['data'], $x + 1, $cy - $lh / 2, $lw, $lh);
    return $lw + 2;
}

/** QR-code en/of streepjescode (zwart op wit) in het vak x,y,w,h. */
function pd_badge_codes($pdf, string $id, string $type, bool $showId, float $x, float $y, float $w, float $h): void
{
    $idColor = [51, 65, 85];
    $qrSize = min($h - 1.6, 12.0);
    $qrStyle = ['border' => 0, 'vpadding' => 0, 'hpadding' => 0, 'fgcolor' => [0, 0, 0], 'bgcolor' => false, 'module_width' => 1, 'module_height' => 1];
    $qr = static function (float $qx, float $qy, float $size) use ($pdf, $id, $qrStyle) {
        $pdf->write2DBarcode($id, 'QRCODE,L', $qx, $qy, $size, $size, $qrStyle, 'N');
    };
    $bars = static function (float $maxW, float $bh, float $bx, float $by) use ($pdf, $id) {
        $barcode = new TCPDFBarcode($id, 'C128');
        $arr = $barcode->getBarcodeArray();
        $modules = max(1, (int)$arr['maxw']);
        $mod = min(0.5, $maxW / $modules);
        $tw = $modules * $mod;
        $style = ['position' => '', 'align' => 'L', 'stretch' => false, 'fitwidth' => false, 'cellfitalign' => '', 'border' => false,
                  'hpadding' => 0, 'vpadding' => 0, 'fgcolor' => [0, 0, 0], 'bgcolor' => false, 'text' => false];
        $pdf->write1DBarcode($id, 'C128', $bx + ($maxW - $tw) / 2, $by, $tw, $bh, $mod, $style, 'N');
    };

    if ($type === 'barcode') {
        $bh = $h - ($showId ? 5.2 : 1.6);
        $bw = min(52.0, $w - 6);
        $bars($bw, $bh, $x + ($w - $bw) / 2, $y + ($showId ? 0.8 : ($h - $bh) / 2));
        if ($showId) {
            pd_badge_text($pdf, $id, $x, $y + $h - 3.9, $w, 3.4, ['bold' => false, 'pt' => 6.5, 'min' => 5, 'color' => $idColor, 'align' => 'C']);
        }
    } elseif ($type === 'both') {
        $qr($x + 2, $y + ($h - $qrSize) / 2, $qrSize);
        $bx = $x + 2 + $qrSize + 4;
        $bw = $w - 4 - $qrSize - 4;
        $bh = $h - ($showId ? 5.2 : 1.6);
        $bars($bw, $bh, $bx, $y + ($showId ? 0.8 : ($h - $bh) / 2));
        if ($showId) {
            pd_badge_text($pdf, $id, $bx, $y + $h - 3.9, $bw, 3.4, ['bold' => false, 'pt' => 6.5, 'min' => 5, 'color' => $idColor, 'align' => 'C']);
        }
    } else {
        $gap = 3.0;
        $idW = 0.0;
        if ($showId) {
            $idW = min(pd_badge_text_width($pdf, $id, pd_badge_font($id), 'B', 9), $w - $qrSize - 8);
        }
        $total = $qrSize + ($showId ? $gap + $idW : 0);
        $qx = $x + ($w - $total) / 2;
        $qr($qx, $y + ($h - $qrSize) / 2, $qrSize);
        if ($showId) {
            pd_badge_text($pdf, $id, $qx + $qrSize + $gap, $y, $idW + 0.5, $h, ['bold' => true, 'pt' => 9, 'min' => 6, 'color' => $idColor, 'align' => 'L']);
        }
    }
}

/**
 * De voorkant van een badge met linksboven op ($x,$y). Alle maten zijn relatief aan die hoek.
 */
function pd_badge_front($pdf, array $e, array $o, ?array $photo, ?array $logo, float $x, float $y): void
{
    $t = $o['template'];
    $acc = pd_badge_accent($t, $o['accent']);
    $id = (string)($e['employee_id'] ?? $e['id'] ?? '');
    $name = pd_badge_name($e);
    $bhv = pd_badge_is_bhv($e);
    $light = [255, 255, 255];
    $W = PD_BADGE_W;
    $H = PD_BADGE_H;
    $T = static function (string $s, float $tx, float $ty, float $tw, float $th, array $opt) use ($pdf, $x, $y) {
        return pd_badge_text($pdf, $s, $x + $tx, $y + $ty, $tw, $th, $opt);
    };

    if ($t === 'colorful') {
        pd_badge_rr($pdf, $x, $y, $W, $H, 3, $acc);
        $pdf->StartTransform();
        $pdf->RoundedRect($x, $y, $W, $H, 3, '1111', 'CNZ');
        pd_badge_circle($pdf, $x + $W - 6, $y + 4, 17, $light, 0.12);
        pd_badge_circle($pdf, $x + 3, $y + $H - 2, 14, $light, 0.12);
        $pdf->StopTransform();
        pd_badge_rr($pdf, $x + 29, $y + 4, $W - 33, 28, 2.5, $light, 0.96);
        $cx = 15.5;
        $cy = 18.0;
        pd_badge_photo_block($pdf, $e, $photo, $x + $cx, $y + $cy, 11, $light, 0.0, pd_badge_mix($acc, $light, 0.75));
        if ($bhv) {
            pd_badge_bhv_dot($pdf, $x + $cx + 8, $y + $cy + 8.5);
        }
        $tc = pd_badge_accent_text($acc);
        $tx = 32.0;
        $tw = $W - 36;
        $nw = $tw;
        if ($logo) {
            [$lw, $lh] = pd_badge_contain($logo, 12, 5);
            $chipW = $lw + 2;
            pd_badge_rr($pdf, $x + $W - 6.5 - $chipW, $y + 6, $chipW, $lh + 2, 1.2, $light);
            pd_badge_image($pdf, $logo['data'], $x + $W - 6.5 - $chipW + 1, $y + 7, $lw, $lh);
            pd_badge_stroke_rr($pdf, $x + $W - 6.5 - $chipW, $y + 6, $chipW, $lh + 2, 1.2, [226, 232, 240], 0.2);
            $nw = $tw - $chipW - 2;
        }
        $dx = pd_badge_name_block($pdf, $name, $x + $tx, $y + 6.4, $nw, $tc);
        $T((string)($e['functie'] ?? ''), $tx, 12.6 + $dx, $nw, 4.4, ['bold' => false, 'pt' => 8.5, 'min' => 6.5, 'color' => [71, 85, 105]]);
        $yy = 17.4 + $dx;
        if ($o['show_afdeling'] && !empty($e['afdeling'])) {
            $T((string)$e['afdeling'], $tx, $yy, $tw, 3.8, ['bold' => false, 'pt' => 7.5, 'min' => 6, 'color' => [100, 116, 139]]);
            $yy += 4.2;
        }
        if (!empty($e['locatie'])) {
            $T((string)$e['locatie'], $tx, $yy, $tw, 3.8, ['bold' => false, 'pt' => 7.5, 'min' => 6, 'color' => [148, 163, 184]]);
        }
        pd_badge_rr($pdf, $x + 4, $y + 34.5, $W - 8, 16, 2.5, $light, 0.96);
        pd_badge_codes($pdf, $id, $o['code_type'], $o['show_id'], $x + 5, $y + 35.2, $W - 10, 14.6);
        return;
    }

    if ($t === 'minimalist') {
        pd_badge_rr($pdf, $x, $y, $W, $H, 2.5, $light);
        $pdf->StartTransform();
        $pdf->RoundedRect($x, $y, $W, $H, 2.5, '1111', 'CNZ');
        pd_badge_rect($pdf, $x, $y, $W, 1.4, $acc);
        $pdf->StopTransform();
        pd_badge_stroke_rr($pdf, $x + 0.18, $y + 0.18, $W - 0.36, $H - 0.36, 2.4, [17, 17, 17], 0.35);
        $mlx = 5.0;
        if ($logo) {
            [$lw, $lh] = pd_badge_contain($logo, 20, 7);
            pd_badge_image($pdf, $logo['data'], $x + 5, $y + 3.6, $lw, $lh);
            $mlx += $lw + 3;
        }
        $T(mb_strtoupper((string)($e['locatie'] ?? '')), $mlx, 2.4, $W - $mlx - 5 - ($bhv ? 14 : 0), 9.4, ['bold' => true, 'pt' => 6.5, 'min' => 5.5, 'color' => [107, 114, 128]]);
        if ($bhv) {
            pd_badge_bhv_pill($pdf, $x + $W - 5 - 11, $y + 5, null);
        }
        pd_badge_photo_block($pdf, $e, $photo, $x + 17, $y + 25, 11, [17, 17, 17], 0.4, [243, 244, 246]);
        $mx = 33.0;
        $mw = $W - 33 - 5;
        $mdx = pd_badge_name_block($pdf, $name, $x + $mx, $y + 16.8, $mw, [17, 17, 17], true);
        $T((string)($e['functie'] ?? ''), $mx, 22.8 + $mdx, $mw, 4.2, ['bold' => false, 'pt' => 8.5, 'min' => 6.5, 'color' => [55, 65, 81]]);
        if ($o['show_afdeling'] && !empty($e['afdeling'])) {
            $T((string)$e['afdeling'], $mx, 27.4 + $mdx, $mw, 3.8, ['bold' => false, 'pt' => 7.5, 'min' => 6, 'color' => [107, 114, 128]]);
        }
        pd_badge_hline($pdf, $x + 4, $x + $W - 4, $y + PD_BADGE_FOOTER_Y, [17, 17, 17], 0.25);
        pd_badge_codes($pdf, $id, $o['code_type'], $o['show_id'], $x + 4, $y + PD_BADGE_FOOTER_Y + 0.8, $W - 8, 13.4);
        return;
    }

    if ($t === 'emergency') {
        $red = [220, 38, 38];
        pd_badge_rr($pdf, $x, $y, $W, $H, 2.5, $light);
        $pdf->StartTransform();
        $pdf->RoundedRect($x, $y, $W, $H, 2.5, '1111', 'CNZ');
        pd_badge_rect($pdf, $x, $y, $W, 11, $red);
        $pdf->StopTransform();
        pd_badge_stroke_rr($pdf, $x + 0.4, $y + 0.4, $W - 0.8, $H - 0.8, 2.2, $red, 0.8);
        pd_badge_rect($pdf, $x + 4.3, $y + 5.5 - 0.8, 5, 1.6, $light);
        pd_badge_rect($pdf, $x + 6.1, $y + 5.5 - 2.5, 1.6, 5, $light);
        $T($bhv ? 'BHV-HULPVERLENER' : 'MEDEWERKER', 0, 0, $W, 11, ['bold' => true, 'pt' => 8.5, 'color' => $light, 'align' => 'C']);
        if ($logo) {
            [$lw, $lh] = pd_badge_contain($logo, 12, 7);
            pd_badge_rr($pdf, $x + $W - 4 - $lw - 2, $y + 5.5 - ($lh + 2) / 2, $lw + 2, $lh + 2, 1.2, $light);
            pd_badge_image($pdf, $logo['data'], $x + $W - 4 - $lw - 1, $y + 5.5 - $lh / 2, $lw, $lh);
        }
        pd_badge_photo_block($pdf, $e, $photo, $x + 17, $y + 25, 11, $red, 0.7, [254, 226, 226]);
        $ex = 33.0;
        $ew = $W - 33 - 5;
        $edx = pd_badge_name_block($pdf, $name, $x + $ex, $y + 16.2, $ew, [185, 28, 28]);
        $T((string)($e['functie'] ?? ''), $ex, 22.4 + $edx, $ew, 4.4, ['bold' => false, 'pt' => 8.5, 'min' => 6.5, 'color' => [17, 24, 39]]);
        $yy = 27.0 + $edx;
        if ($o['show_afdeling'] && !empty($e['afdeling'])) {
            $T((string)$e['afdeling'], $ex, $yy, $ew, 3.8, ['bold' => false, 'pt' => 7.5, 'min' => 6, 'color' => [71, 85, 105]]);
            $yy += 4;
        }
        if (!empty($e['locatie'])) {
            $T((string)$e['locatie'], $ex, $yy, $ew, 3.8, ['bold' => false, 'pt' => 7.5, 'min' => 6, 'color' => [71, 85, 105]]);
        }
        pd_badge_hline($pdf, $x + 4, $x + $W - 4, $y + PD_BADGE_FOOTER_Y, $red, 0.25);
        pd_badge_codes($pdf, $id, $o['code_type'], $o['show_id'], $x + 4, $y + PD_BADGE_FOOTER_Y + 0.8, $W - 8, 13.4);
        return;
    }

    // professional
    pd_badge_rr($pdf, $x, $y, $W, $H, 3, $light);
    $pdf->StartTransform();
    $pdf->RoundedRect($x, $y, $W, $H, 3, '1111', 'CNZ');
    pd_badge_rect($pdf, $x, $y, $W, 13.5, $acc);
    $pdf->StopTransform();
    pd_badge_stroke_rr($pdf, $x + 0.15, $y + 0.15, $W - 0.3, $H - 0.3, 2.9, [217, 222, 231], 0.3);
    $onA = pd_badge_on_accent($acc);
    $lx = 4.0;
    if ($logo) {
        $lx += pd_badge_chip_logo($pdf, $logo, $x + 4, $y + 6.75, 24, 9) + 3;
    }
    $labelW = $W - 4 - ($bhv ? 11 + 3 : 0) - $lx;
    $T((string)($e['locatie'] ?? ''), $lx, 0, $labelW, 13.5, ['bold' => true, 'pt' => 8, 'min' => 6, 'color' => $onA]);
    if ($bhv) {
        pd_badge_bhv_pill($pdf, $x + $W - 4 - 11, $y + (13.5 - 4.6) / 2, $light);
    }
    pd_badge_photo_block($pdf, $e, $photo, $x + 17.5, $y + 26.25, 11, $acc, 0.6, pd_badge_mix($acc, $light, 0.82));
    $px = 33.0;
    $pw = $W - 33 - 5;
    $pdx = pd_badge_name_block($pdf, $name, $x + $px, $y + 17.8, $pw, [31, 41, 55]);
    $T((string)($e['functie'] ?? ''), $px, 24 + $pdx, $pw, 4.4, ['bold' => false, 'pt' => 8.5, 'min' => 6.5, 'color' => [71, 85, 105]]);
    if ($o['show_afdeling'] && !empty($e['afdeling'])) {
        $T((string)$e['afdeling'], $px, 28.6 + $pdx, $pw, 3.8, ['bold' => false, 'pt' => 7.5, 'min' => 6, 'color' => [100, 116, 139]]);
    }
    pd_badge_hline($pdf, $x + 4, $x + $W - 4, $y + PD_BADGE_FOOTER_Y, [226, 232, 240], 0.2);
    pd_badge_codes($pdf, $id, $o['code_type'], $o['show_id'], $x + 4, $y + PD_BADGE_FOOTER_Y + 0.8, $W - 8, 13.4);
}

/** De achterkant van een badge. */
function pd_badge_back($pdf, array $o, ?array $logo, float $x, float $y): void
{
    $t = $o['template'];
    $acc = pd_badge_accent($t, $o['accent']);
    $light = [255, 255, 255];
    $W = PD_BADGE_W;
    $H = PD_BADGE_H;
    $filled = ($t === 'professional' || $t === 'colorful');
    $fg = $filled ? pd_badge_on_accent($acc) : ($t === 'emergency' ? [185, 28, 28] : [17, 17, 17]);
    $body = $filled ? pd_badge_on_accent($acc) : [55, 65, 81];
    $T = static function (string $s, float $tx, float $ty, float $tw, float $th, array $opt) use ($pdf, $x, $y) {
        return pd_badge_text($pdf, $s, $x + $tx, $y + $ty, $tw, $th, $opt);
    };

    if ($filled) {
        pd_badge_rr($pdf, $x, $y, $W, $H, 3, $acc);
        if ($t === 'colorful') {
            $pdf->StartTransform();
            $pdf->RoundedRect($x, $y, $W, $H, 3, '1111', 'CNZ');
            pd_badge_circle($pdf, $x + $W - 6, $y + 4, 17, $light, 0.12);
            pd_badge_circle($pdf, $x + 3, $y + $H - 2, 14, $light, 0.12);
            $pdf->StopTransform();
        }
    } else {
        pd_badge_rr($pdf, $x, $y, $W, $H, 2.5, $light);
        $pdf->StartTransform();
        $pdf->RoundedRect($x, $y, $W, $H, 2.5, '1111', 'CNZ');
        if ($t === 'emergency') {
            pd_badge_rect($pdf, $x, $y, $W, 11, [220, 38, 38]);
        } else {
            pd_badge_rect($pdf, $x, $y, $W, 1.4, $acc);
        }
        $pdf->StopTransform();
        if ($t === 'emergency') {
            pd_badge_stroke_rr($pdf, $x + 0.4, $y + 0.4, $W - 0.8, $H - 0.8, 2.2, [220, 38, 38], 0.8);
            pd_badge_rect($pdf, $x + 4.3, $y + 5.5 - 0.8, 5, 1.6, $light);
            pd_badge_rect($pdf, $x + 6.1, $y + 5.5 - 2.5, 1.6, 5, $light);
            $T('BHV', 0, 0, $W, 11, ['bold' => true, 'pt' => 8.5, 'color' => $light, 'align' => 'C']);
        } else {
            pd_badge_stroke_rr($pdf, $x + 0.18, $y + 0.18, $W - 0.36, $H - 0.36, 2.4, [17, 17, 17], 0.35);
        }
    }
    // Logo, kop en tekst als een blok in het midden van de vrije ruimte.
    $regionTop = ($t === 'emergency') ? 11.0 : 0.0;
    $title = trim($o['back_title']);
    $text = trim($o['back_text']);
    $ld = $logo ? pd_badge_contain($logo, 40, 14) : null;
    $logoH = $ld ? $ld[1] + 3 + 3 : 0.0;
    $maxLines = max(1, (int)floor(($H - $regionTop - 6 - $logoH - ($title !== '' ? 6.4 : 0)) / 3.6));
    $lines = $text !== '' ? pd_badge_wrap($pdf, $text, false, 7.5, $W - 16, $maxLines) : [];
    $total = $logoH + ($title !== '' ? 6.4 : 0) + count($lines) * 3.6;
    $top = $regionTop + max(3.0, ($H - $regionTop - $total) / 2);
    if ($ld) {
        $cw = $ld[0] + 3;
        $ch = $ld[1] + 3;
        if ($filled) {
            pd_badge_rr($pdf, $x + ($W - $cw) / 2, $y + $top, $cw, $ch, 1.8, $light);
        }
        pd_badge_image($pdf, $logo['data'], $x + ($W - $ld[0]) / 2, $y + $top + 1.5, $ld[0], $ld[1]);
        $top += $ch + 3;
    }
    if ($title !== '') {
        $T($title, 8, $top, $W - 16, 5, ['bold' => true, 'pt' => 10, 'min' => 7, 'color' => $fg, 'align' => 'C']);
        $top += 6.4;
    }
    foreach ($lines as $i => $ln) {
        $T($ln, 8, $top + $i * 3.6, $W - 16, 3.6, ['bold' => false, 'pt' => 7.5, 'color' => $body, 'align' => 'C']);
    }
}

/** Snijmarkeringen om een badge, in de witruimte ernaast. */
function pd_badge_crop_marks($pdf, float $x, float $y): void
{
    $pdf->SetDrawColor(170, 170, 170);
    $pdf->SetLineWidth(0.1);
    $w = PD_BADGE_W;
    $h = PD_BADGE_H;
    $a = 0.6;
    $b = 2.2;
    foreach ([[$x, $y, -1, -1], [$x + $w, $y, 1, -1], [$x, $y + $h, -1, 1], [$x + $w, $y + $h, 1, 1]] as [$cx, $cy, $dx, $dy]) {
        $pdf->Line($cx + $dx * $a, $cy, $cx + $dx * $b, $cy);
        $pdf->Line($cx, $cy + $dy * $a, $cx, $cy + $dy * $b);
    }
}

/**
 * Bouw de PDF. $emps: medewerkers (in de gewenste volgorde); $o: genormaliseerde opties.
 * Geeft het TCPDF-object terug; de aanroeper doet Output().
 */
function pd_badge_build_pdf(array $emps, array $o, ?string $logoBin, string $root, string $tcpdfPath)
{
    require_once $tcpdfPath;
    $barcodes = dirname($tcpdfPath) . '/tcpdf_barcodes_1d.php';
    if (!class_exists('TCPDFBarcode') && is_file($barcodes)) {
        require_once $barcodes;
    }

    $single = $o['layout'] === 'single';
    $pdf = $single
        ? new TCPDF('L', 'mm', [PD_BADGE_W, PD_BADGE_H], true, 'UTF-8', false)
        : new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
    $pdf->SetCreator('PeopleDisplay');
    $pdf->SetTitle('Badges');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(0, 0, 0);
    $pdf->SetCellPadding(0);
    $pdf->SetAutoPageBreak(false);

    $logo = null;
    if ($logoBin !== null) {
        $info = @getimagesizefromstring($logoBin);
        if ($info) {
            $logo = ['data' => $logoBin, 'w' => max(1, (int)$info[0]), 'h' => max(1, (int)$info[1])];
        }
    }

    // Opstelling op A4: 2 kolommen x 5 rijen, in het midden van de pagina.
    $gapH = 6.0;
    $gapV = 3.0;
    $perPage = 10;
    $gx = (210 - (2 * PD_BADGE_W + $gapH)) / 2;
    $gy = (297 - (5 * PD_BADGE_H + 4 * $gapV)) / 2;

    $photos = [];
    foreach (array_chunk($emps, $single ? 1 : $perPage) as $chunk) {
        $pdf->AddPage();
        foreach ($chunk as $i => $e) {
            $fx = $single ? 0.0 : $gx + ($i % 2) * (PD_BADGE_W + $gapH);
            $fy = $single ? 0.0 : $gy + intdiv($i, 2) * (PD_BADGE_H + $gapV);
            $key = (int)($e['id'] ?? 0);
            if (!array_key_exists($key, $photos)) {
                $photos[$key] = pd_badge_load_photo((string)($e['foto_url'] ?? ''), $root);
            }
            pd_badge_front($pdf, $e, $o, $photos[$key], $logo, $fx, $fy);
            if (!$single) {
                pd_badge_crop_marks($pdf, $fx, $fy);
            }
        }
        if ($o['back']) {
            // Achterkant op een eigen pagina; de kolommen staan gespiegeld, zodat de achterkant
            // bij dubbelzijdig printen (draaien over de lange zijde) achter de voorkant valt.
            $pdf->AddPage();
            foreach ($chunk as $i => $e) {
                $bx = $single ? 0.0 : $gx + (1 - ($i % 2)) * (PD_BADGE_W + $gapH);
                $by = $single ? 0.0 : $gy + intdiv($i, 2) * (PD_BADGE_H + $gapV);
                pd_badge_back($pdf, $o, $logo, $bx, $by);
                if (!$single) {
                    pd_badge_crop_marks($pdf, $bx, $by);
                }
            }
        }
    }
    return $pdf;
}
