/**
 * PeopleDisplay - badge renderer (browser)
 * Upload to: /admin/badge_render.js
 *
 * Draws a badge on a <canvas> for the live preview and the PNG export of
 * admin/badges_generate.php. All geometry is in millimetres (85.6 x 54 mm card) and
 * mirrors includes/badge_pdf.php, which draws the same design in the PDF. When you
 * change a measurement here, change it there too.
 *
 * Needs (loaded before this file): qrcode-generator.js and JsBarcode.code128.min.js
 * from admin/vendor/.
 */
(function (root) {
    'use strict';

    var W = 85.6, H = 54;
    var PT = 25.4 / 72;                    // 1 pt in mm
    var FONT = 'Helvetica, Arial, "Liberation Sans", sans-serif';
    var FOOTER_Y = 39;                     // line above the code area (not for Colorful)
    var DEFAULT_ACCENT = {
        professional: '#4C63D2',
        colorful: '#E0509A',
        minimalist: '#111111',
        emergency: '#DC2626'
    };
    var RED = [220, 38, 38];

    // ---------- colours ----------
    function hexToRgb(hex) {
        var m = /^#?([0-9a-f]{6})$/i.exec(hex || '');
        if (!m) return null;
        var n = parseInt(m[1], 16);
        return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
    }
    function lum(c) {
        function f(v) { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }
        return 0.2126 * f(c[0]) + 0.7152 * f(c[1]) + 0.0722 * f(c[2]);
    }
    function mix(a, b, t) {
        return [Math.round(a[0] + (b[0] - a[0]) * t), Math.round(a[1] + (b[1] - a[1]) * t), Math.round(a[2] + (b[2] - a[2]) * t)];
    }
    function onAccent(c) { return lum(c) > 0.45 ? [17, 24, 39] : [255, 255, 255]; }   // text on the accent colour
    function accentText(c) { return lum(c) > 0.4 ? mix(c, [0, 0, 0], 0.5) : c; }     // accent as text colour on white
    function resolveAccent(template, accent) {
        if (template === 'emergency') return RED.slice();
        return hexToRgb(accent) || hexToRgb(DEFAULT_ACCENT[template] || DEFAULT_ACCENT.professional);
    }
    function css(c, a) { return 'rgba(' + c[0] + ',' + c[1] + ',' + c[2] + ',' + (a == null ? 1 : a) + ')'; }

    // ---------- employee data ----------
    function displayName(e) {
        var v = (e.voornaam || '').trim(), a = (e.achternaam || '').trim();
        return (v && a) ? v + ' ' + a : (e.naam || '').trim();
    }
    function initials(e) {
        var v = (e.voornaam || '').trim(), a = (e.achternaam || '').trim(), s;
        if (v && a) {
            var aw = a.split(/\s+/).filter(Boolean), main = aw[aw.length - 1];
            for (var i = 0; i < aw.length; i++) { if (aw[i].charAt(0) !== aw[i].charAt(0).toLowerCase()) { main = aw[i]; break; } }
            s = v.charAt(0) + main.charAt(0);
        } else {
            var parts = displayName(e).split(/\s+/).filter(Boolean);
            s = parts.length > 1 ? parts[0].charAt(0) + parts[parts.length - 1].charAt(0) : (parts[0] || '?').slice(0, 2);
        }
        return s.toUpperCase();
    }
    function isBhv(e) { return String(e.bhv || '').trim().toLowerCase() === 'ja'; }

    // ---------- drawing helper (mm in, pixels out) ----------
    function Gfx(ctx, s) { this.c = ctx; this.s = s; }
    Gfx.prototype.rr = function (x, y, w, h, r, corners) {
        var c = this.c, s = this.s, k = corners || '1111';
        var tl = k[0] === '1' ? r : 0, tr = k[1] === '1' ? r : 0, br = k[2] === '1' ? r : 0, bl = k[3] === '1' ? r : 0;
        c.beginPath();
        c.moveTo((x + tl) * s, y * s);
        c.lineTo((x + w - tr) * s, y * s);
        if (tr) c.arcTo((x + w) * s, y * s, (x + w) * s, (y + tr) * s, tr * s);
        c.lineTo((x + w) * s, (y + h - br) * s);
        if (br) c.arcTo((x + w) * s, (y + h) * s, (x + w - br) * s, (y + h) * s, br * s);
        c.lineTo((x + bl) * s, (y + h) * s);
        if (bl) c.arcTo(x * s, (y + h) * s, x * s, (y + h - bl) * s, bl * s);
        c.lineTo(x * s, (y + tl) * s);
        if (tl) c.arcTo(x * s, y * s, (x + tl) * s, y * s, tl * s);
        c.closePath();
    };
    Gfx.prototype.fillRR = function (x, y, w, h, r, color, alpha, corners) {
        this.rr(x, y, w, h, r, corners);
        this.c.fillStyle = css(color, alpha);
        this.c.fill();
    };
    Gfx.prototype.strokeRR = function (x, y, w, h, r, color, lw) {
        this.rr(x, y, w, h, r);
        this.c.strokeStyle = css(color);
        this.c.lineWidth = lw * this.s;
        this.c.stroke();
    };
    Gfx.prototype.clipRR = function (x, y, w, h, r) { this.c.save(); this.rr(x, y, w, h, r); this.c.clip(); };
    Gfx.prototype.restore = function () { this.c.restore(); };
    Gfx.prototype.circle = function (cx, cy, r, fill, alpha, stroke, lw) {
        var c = this.c, s = this.s;
        c.beginPath();
        c.arc(cx * s, cy * s, r * s, 0, Math.PI * 2);
        if (fill) { c.fillStyle = css(fill, alpha); c.fill(); }
        if (stroke && lw > 0) { c.strokeStyle = css(stroke); c.lineWidth = lw * s; c.stroke(); }
    };
    Gfx.prototype.rect = function (x, y, w, h, color, alpha) {
        this.c.fillStyle = css(color, alpha);
        this.c.fillRect(x * this.s, y * this.s, w * this.s, h * this.s);
    };
    Gfx.prototype.hline = function (x1, x2, y, color, lw) {
        var c = this.c, s = this.s;
        c.beginPath(); c.moveTo(x1 * s, y * s); c.lineTo(x2 * s, y * s);
        c.strokeStyle = css(color); c.lineWidth = lw * s; c.stroke();
    };
    Gfx.prototype.setFont = function (bold, pt) {
        this.c.font = (bold ? 'bold ' : '') + (pt * PT * this.s) + 'px ' + FONT;
    };
    Gfx.prototype.width = function (str, bold, pt) {
        this.setFont(bold, pt);
        return this.c.measureText(str).width / this.s;
    };
    // Shrink the text until it fits; as a last resort cut it off with "...".
    Gfx.prototype.fit = function (str, bold, pt, minPt, maxW) {
        var p = pt;
        while (p > minPt && this.width(str, bold, p) > maxW) p -= 0.5;
        if (p < minPt) p = minPt;
        var t = str;
        if (this.width(t, bold, p) > maxW) {
            while (t.length > 1 && this.width(t + '...', bold, p) > maxW) t = t.slice(0, -1);
            t = t.replace(/\s+$/, '') + '...';
        }
        return { text: t, pt: p };
    };
    // Text in a box of w x h mm: vertically centred, align L/C/R. Returns the used width.
    Gfx.prototype.text = function (str, x, y, w, h, o) {
        if (!str) return 0;
        var f = this.fit(str, o.bold, o.pt, o.min || o.pt, w);
        var fs = f.pt * PT;
        var base = y + h / 2 + (o.bold ? 0.367 : 0.353) * fs;
        var tw = this.width(f.text, o.bold, f.pt);
        var tx = o.align === 'C' ? x + (w - tw) / 2 : (o.align === 'R' ? x + w - tw : x);
        this.setFont(o.bold, f.pt);
        this.c.fillStyle = css(o.color, o.alpha);
        this.c.textBaseline = 'alphabetic';
        this.c.textAlign = 'left';
        this.c.fillText(f.text, tx * this.s, base * this.s);
        return tw;
    };
    // Cover-crop an image into a circle.
    Gfx.prototype.photo = function (img, cx, cy, r) {
        var c = this.c, s = this.s;
        c.save();
        c.beginPath(); c.arc(cx * s, cy * s, r * s, 0, Math.PI * 2); c.clip();
        var iw = img.naturalWidth || img.width, ih = img.naturalHeight || img.height;
        var k = Math.max(2 * r / iw, 2 * r / ih);
        var dw = iw * k, dh = ih * k;
        c.drawImage(img, (cx - dw / 2) * s, (cy - dh / 2) * s, dw * s, dh * s);
        c.restore();
    };
    // Name: one line (shrunk to 9 pt at most), or two lines at 10 pt for a long name.
    // Returns how much lower the lines under the name must start (0 or 3.4 mm).
    function drawName(g, name, x, y, w, color, upper) {
        var str = upper ? name.toUpperCase() : name, p = 11.5;
        while (p > 9 && g.width(str, true, p) > w) p -= 0.5;
        if (g.width(str, true, p) <= w) {
            g.text(str, x, y, w, 6, { bold: true, pt: p, color: color });
            return 0;
        }
        var words = str.split(/\s+/), l1 = '', i = 0;
        while (i < words.length - 1 && g.width(l1 ? l1 + ' ' + words[i] : words[i], true, 10) <= w) { l1 = l1 ? l1 + ' ' + words[i] : words[i]; i++; }
        if (!l1) { l1 = words[0]; i = 1; }
        var l2 = words.slice(i).join(' ');
        g.text(l1, x, y - 0.2, w, 4.8, { bold: true, pt: 10, min: 7.5, color: color });
        g.text(l2, x, y + 4.4, w, 4.8, { bold: true, pt: 10, min: 7.5, color: color });
        return 3.4;
    }

    // Fit an image into a box (contain), centred; returns the drawn size in mm.
    function containSize(img, maxW, maxH) {
        var iw = img.naturalWidth || img.width, ih = img.naturalHeight || img.height;
        var k = Math.min(maxW / iw, maxH / ih);
        return { w: iw * k, h: ih * k };
    }

    // ---------- shared pieces ----------
    function drawPhoto(g, e, img, cx, cy, r, ring, ringW, tint) {
        g.circle(cx, cy, r + 0.9, [255, 255, 255], 1, ring, ringW);
        if (img) {
            g.photo(img, cx, cy, r);
        } else {
            g.circle(cx, cy, r, tint, 1);
            g.text(initials(e), cx - r, cy - r, 2 * r, 2 * r, { bold: true, pt: r * 2.0, min: 8, color: ring, align: 'C' });
        }
    }
    function drawBhvPill(g, x, y, border) {
        g.fillRR(x, y, 11, 4.6, 1.2, RED, 1);
        if (border) g.strokeRR(x, y, 11, 4.6, 1.2, border, 0.3);
        g.text('BHV', x, y, 11, 4.6, { bold: true, pt: 6.5, color: [255, 255, 255], align: 'C' });
    }
    function drawBhvDot(g, cx, cy) {
        g.circle(cx, cy, 3.8, RED, 1, [255, 255, 255], 0.5);
        g.text('BHV', cx - 3.8, cy - 3.8, 7.6, 7.6, { bold: true, pt: 5, color: [255, 255, 255], align: 'C' });
    }
    function drawChipLogo(g, img, x, cy, maxW, maxH) {
        // White rounded chip with the logo; returns the chip width.
        var d = containSize(img, maxW, maxH);
        var cw = d.w + 2, ch = d.h + 2;
        g.fillRR(x, cy - ch / 2, cw, ch, 1.4, [255, 255, 255], 1);
        g.c.drawImage(img, (x + 1) * g.s, (cy - d.h / 2) * g.s, d.w * g.s, d.h * g.s);
        return cw;
    }

    // Code area: QR and/or barcode, black on white, inside the box x,y,w,h.
    function drawCodes(g, id, type, showId, x, y, w, h) {
        var black = [0, 0, 0], idColor = [51, 65, 85];
        var qrSize = Math.min(h - 1.6, 12);
        function qr(qx, qy, size) {
            var q = root.qrcode(0, 'L');
            q.addData(id); q.make();
            var n = q.getModuleCount(), m = size / n;
            // Draw the modules slightly overlapping so no hairlines appear between them.
            g.c.fillStyle = 'rgb(0,0,0)';
            for (var r = 0; r < n; r++) for (var c = 0; c < n; c++) {
                if (q.isDark(r, c)) g.c.fillRect(Math.floor((qx + c * m) * g.s), Math.floor((qy + r * m) * g.s),
                    Math.ceil(m * g.s) + 0, Math.ceil(m * g.s) + 0);
            }
        }
        function bars(maxW, bh, bx, by, align) {
            var o = {};
            root.JsBarcode(o, id, { format: 'CODE128' });
            var bits = o.encodings.map(function (e) { return e.data; }).join('');
            var mod = Math.min(0.5, maxW / bits.length);
            var tw = bits.length * mod;
            var sx = bx + (align === 'C' ? (maxW - tw) / 2 : 0);
            g.c.fillStyle = 'rgb(0,0,0)';
            var i = 0;
            while (i < bits.length) {
                if (bits[i] === '1') {
                    var j = i; while (j < bits.length && bits[j] === '1') j++;
                    g.c.fillRect(Math.round((sx + i * mod) * g.s), Math.round(by * g.s),
                        Math.max(1, Math.round((j - i) * mod * g.s)), Math.round(bh * g.s));
                    i = j;
                } else i++;
            }
            return { x: sx, w: tw };
        }
        if (type === 'barcode') {
            var bh = h - (showId ? 5.2 : 1.6);
            var bw = Math.min(52, w - 6);
            var by = y + (showId ? 0.8 : (h - bh) / 2);
            var b = bars(bw, bh, x + (w - bw) / 2, by, 'C');
            if (showId) g.text(id, x, y + h - 3.9, w, 3.4, { bold: false, pt: 6.5, min: 5, color: idColor, align: 'C' });
        } else if (type === 'both') {
            qr(x + 2, y + (h - qrSize) / 2, qrSize);
            var bx = x + 2 + qrSize + 4, bw2 = w - 4 - qrSize - 4;
            var bh2 = h - (showId ? 5.2 : 1.6);
            bars(bw2, bh2, bx, y + (showId ? 0.8 : (h - bh2) / 2), 'C');
            if (showId) g.text(id, bx, y + h - 3.9, bw2, 3.4, { bold: false, pt: 6.5, min: 5, color: idColor, align: 'C' });
        } else {
            var idW = 0, gap = 3, idPt = 9;
            if (showId) { idW = Math.min(g.width(id, true, idPt), w - qrSize - 8); }
            var total = qrSize + (showId ? gap + idW : 0);
            var qx = x + (w - total) / 2;
            qr(qx, y + (h - qrSize) / 2, qrSize);
            if (showId) g.text(id, qx + qrSize + gap, y, idW + 0.5, h, { bold: true, pt: idPt, min: 6, color: idColor, align: 'L' });
        }
    }

    // ---------- templates (front) ----------
    function front(g, e, o, imgs) {
        var t = o.template, acc = resolveAccent(t, o.accent), id = String(e.employee_id || e.id || '');
        var name = displayName(e), bhv = isBhv(e);
        var light = [255, 255, 255];
        var tint = mix(acc, light, 0.82);
        var codeBox = [4, FOOTER_Y + 0.8, W - 8, 13.4];

        if (t === 'colorful') {
            g.fillRR(0, 0, W, H, 3, acc, 1);
            g.clipRR(0, 0, W, H, 3);
            g.circle(W - 6, 4, 17, light, 0.12);
            g.circle(3, H - 2, 14, light, 0.12);
            g.restore();
            g.fillRR(29, 4, W - 33, 28, 2.5, light, 0.96);
            var cx = 15.5, cy = 18;
            drawPhoto(g, e, imgs.photo, cx, cy, 11, light, 0, mix(acc, light, 0.75));
            if (bhv) drawBhvDot(g, cx + 8, cy + 8.5);
            var tc = accentText(acc), tx = 32, tw = W - 36, nw = tw;
            if (imgs.logo) {
                // Small white chip with the logo in the top-right corner of the info card.
                var d = containSize(imgs.logo, 12, 5);
                var chipW = d.w + 2, chipH = d.h + 2;
                g.fillRR(W - 6.5 - chipW, 6, chipW, chipH, 1.2, [255, 255, 255], 1);
                g.c.drawImage(imgs.logo, (W - 6.5 - chipW + 1) * g.s, 7 * g.s, d.w * g.s, d.h * g.s);
                g.strokeRR(W - 6.5 - chipW, 6, chipW, chipH, 1.2, [226, 232, 240], 0.2);
                nw = tw - chipW - 2;
            }
            var dx = drawName(g, name, tx, 6.4, nw, tc, false);
            g.text(e.functie || '', tx, 12.6 + dx, nw, 4.4, { bold: false, pt: 8.5, min: 6.5, color: [71, 85, 105] });
            var yy = 17.4 + dx;
            if (o.showAfdeling && e.afdeling) { g.text(e.afdeling, tx, yy, tw, 3.8, { bold: false, pt: 7.5, min: 6, color: [100, 116, 139] }); yy += 4.2; }
            if (e.locatie) g.text(e.locatie, tx, yy, tw, 3.8, { bold: false, pt: 7.5, min: 6, color: [148, 163, 184] });
            g.fillRR(4, 34.5, W - 8, 16, 2.5, light, 0.96);
            drawCodes(g, id, o.codeType, o.showId, 5, 35.2, W - 10, 14.6);
            return;
        }

        if (t === 'minimalist') {
            g.fillRR(0, 0, W, H, 2.5, light, 1);
            g.clipRR(0, 0, W, H, 2.5);
            g.rect(0, 0, W, 1.4, acc, 1);
            g.restore();
            g.strokeRR(0.18, 0.18, W - 0.36, H - 0.36, 2.4, [17, 17, 17], 0.35);
            var mlx = 5;
            if (imgs.logo) {
                var dl = containSize(imgs.logo, 20, 7);
                g.c.drawImage(imgs.logo, 5 * g.s, 3.6 * g.s, dl.w * g.s, dl.h * g.s);
                mlx += dl.w + 3;
            }
            g.text((e.locatie || '').toUpperCase(), mlx, 2.4, W - mlx - 5 - (bhv ? 14 : 0), 9.4, { bold: true, pt: 6.5, min: 5.5, color: [107, 114, 128] });
            if (bhv) drawBhvPill(g, W - 5 - 11, 5, null);
            drawPhoto(g, e, imgs.photo, 17, 25, 11, [17, 17, 17], 0.4, [243, 244, 246]);
            var mx = 33, mw = W - 33 - 5;
            var mdx = drawName(g, name, mx, 16.8, mw, [17, 17, 17], true);
            g.text(e.functie || '', mx, 22.8 + mdx, mw, 4.2, { bold: false, pt: 8.5, min: 6.5, color: [55, 65, 81] });
            if (o.showAfdeling && e.afdeling) g.text(e.afdeling, mx, 27.4 + mdx, mw, 3.8, { bold: false, pt: 7.5, min: 6, color: [107, 114, 128] });
            g.hline(4, W - 4, FOOTER_Y, [17, 17, 17], 0.25);
            drawCodes(g, id, o.codeType, o.showId, codeBox[0], codeBox[1], codeBox[2], codeBox[3]);
            return;
        }

        if (t === 'emergency') {
            g.fillRR(0, 0, W, H, 2.5, light, 1);
            g.clipRR(0, 0, W, H, 2.5);
            g.rect(0, 0, W, 11, RED, 1);
            g.restore();
            g.strokeRR(0.4, 0.4, W - 0.8, H - 0.8, 2.2, RED, 0.8);
            // white cross
            g.rect(4.3, 5.5 - 0.8, 5, 1.6, light, 1);
            g.rect(6.1, 5.5 - 2.5, 1.6, 5, light, 1);
            g.text(bhv ? 'BHV-HULPVERLENER' : 'MEDEWERKER', 0, 0, W, 11, { bold: true, pt: 8.5, color: light, align: 'C' });
            if (imgs.logo) {
                var de = containSize(imgs.logo, 12, 7);
                g.fillRR(W - 4 - de.w - 2, 5.5 - (de.h + 2) / 2, de.w + 2, de.h + 2, 1.2, light, 1);
                g.c.drawImage(imgs.logo, (W - 4 - de.w - 1) * g.s, (5.5 - de.h / 2) * g.s, de.w * g.s, de.h * g.s);
            }
            drawPhoto(g, e, imgs.photo, 17, 25, 11, RED, 0.7, [254, 226, 226]);
            var ex = 33, ew = W - 33 - 5;
            var edx = drawName(g, name, ex, 16.2, ew, [185, 28, 28], false);
            g.text(e.functie || '', ex, 22.4 + edx, ew, 4.4, { bold: false, pt: 8.5, min: 6.5, color: [17, 24, 39] });
            var yy2 = 27 + edx;
            if (o.showAfdeling && e.afdeling) { g.text(e.afdeling, ex, yy2, ew, 3.8, { bold: false, pt: 7.5, min: 6, color: [71, 85, 105] }); yy2 += 4; }
            if (e.locatie) g.text(e.locatie, ex, yy2, ew, 3.8, { bold: false, pt: 7.5, min: 6, color: [71, 85, 105] });
            g.hline(4, W - 4, FOOTER_Y, RED, 0.25);
            drawCodes(g, id, o.codeType, o.showId, codeBox[0], codeBox[1], codeBox[2], codeBox[3]);
            return;
        }

        // professional
        g.fillRR(0, 0, W, H, 3, light, 1);
        g.clipRR(0, 0, W, H, 3);
        g.rect(0, 0, W, 13.5, acc, 1);
        g.restore();
        g.strokeRR(0.15, 0.15, W - 0.3, H - 0.3, 2.9, [217, 222, 231], 0.3);
        var onA = onAccent(acc), lx = 4;
        if (imgs.logo) lx += drawChipLogo(g, imgs.logo, 4, 6.75, 24, 9) + 3;
        var labelW = W - 4 - (bhv ? 11 + 3 : 0) - lx;
        g.text(e.locatie || '', lx, 0, labelW, 13.5, { bold: true, pt: 8, min: 6, color: onA });
        if (bhv) drawBhvPill(g, W - 4 - 11, (13.5 - 4.6) / 2, light);
        drawPhoto(g, e, imgs.photo, 17.5, 26.25, 11, acc, 0.6, tint);
        var px = 33, pw = W - 33 - 5;
        var pdx = drawName(g, name, px, 17.8, pw, [31, 41, 55], false);
        g.text(e.functie || '', px, 24 + pdx, pw, 4.4, { bold: false, pt: 8.5, min: 6.5, color: [71, 85, 105] });
        if (o.showAfdeling && e.afdeling) g.text(e.afdeling, px, 28.6 + pdx, pw, 3.8, { bold: false, pt: 7.5, min: 6, color: [100, 116, 139] });
        g.hline(4, W - 4, FOOTER_Y, [226, 232, 240], 0.2);
        drawCodes(g, id, o.codeType, o.showId, codeBox[0], codeBox[1], codeBox[2], codeBox[3]);
    }

    // ---------- back ----------
    function wrap(g, str, bold, pt, maxW, maxLines) {
        var lines = [], paras = String(str || '').split(/\r?\n/);
        for (var p = 0; p < paras.length; p++) {
            var words = paras[p].split(/\s+/).filter(Boolean), line = '';
            if (!words.length) { lines.push(''); continue; }
            for (var i = 0; i < words.length; i++) {
                var tryLine = line ? line + ' ' + words[i] : words[i];
                if (line && g.width(tryLine, bold, pt) > maxW) { lines.push(line); line = words[i]; } else line = tryLine;
            }
            lines.push(line);
        }
        if (lines.length > maxLines) {
            lines = lines.slice(0, maxLines);
            lines[maxLines - 1] = g.fit(lines[maxLines - 1] + ' ...', bold, pt, pt, maxW).text;
        }
        return lines;
    }
    function back(g, o, imgs) {
        var t = o.template, acc = resolveAccent(t, o.accent), light = [255, 255, 255];
        var filled = (t === 'professional' || t === 'colorful');
        var fg = filled ? onAccent(acc) : (t === 'emergency' ? [185, 28, 28] : [17, 17, 17]);
        var body = filled ? onAccent(acc) : [55, 65, 81];
        if (filled) {
            g.fillRR(0, 0, W, H, 3, acc, 1);
            if (t === 'colorful') {
                g.clipRR(0, 0, W, H, 3);
                g.circle(W - 6, 4, 17, light, 0.12);
                g.circle(3, H - 2, 14, light, 0.12);
                g.restore();
            }
        } else {
            g.fillRR(0, 0, W, H, 2.5, light, 1);
            if (t === 'emergency') {
                g.clipRR(0, 0, W, H, 2.5); g.rect(0, 0, W, 11, RED, 1); g.restore();
                g.strokeRR(0.4, 0.4, W - 0.8, H - 0.8, 2.2, RED, 0.8);
                g.rect(4.3, 5.5 - 0.8, 5, 1.6, light, 1);
                g.rect(6.1, 5.5 - 2.5, 1.6, 5, light, 1);
                g.text('BHV', 0, 0, W, 11, { bold: true, pt: 8.5, color: light, align: 'C' });
            } else {
                g.clipRR(0, 0, W, H, 2.5); g.rect(0, 0, W, 1.4, acc, 1); g.restore();
                g.strokeRR(0.18, 0.18, W - 0.36, H - 0.36, 2.4, [17, 17, 17], 0.35);
            }
        }
        // Centre the logo, title and text as one block in the free area.
        var regionTop = (t === 'emergency') ? 11 : 0;
        var title = (o.backTitle || '').trim(), text = (o.backText || '').trim();
        var ld = imgs.logo ? containSize(imgs.logo, 40, 14) : null;
        var logoH = ld ? ld.h + 3 + 3 : 0;
        var maxLines = Math.max(1, Math.floor((H - regionTop - 6 - logoH - (title ? 6.4 : 0)) / 3.6));
        var lines = text ? wrap(g, text, false, 7.5, W - 16, maxLines) : [];
        var total = logoH + (title ? 6.4 : 0) + lines.length * 3.6;
        var top = regionTop + Math.max(3, (H - regionTop - total) / 2);
        if (ld) {
            var cw = ld.w + 3, ch = ld.h + 3;
            if (filled) g.fillRR((W - cw) / 2, top, cw, ch, 1.8, light, 1);
            g.c.drawImage(imgs.logo, ((W - ld.w) / 2) * g.s, (top + 1.5) * g.s, ld.w * g.s, ld.h * g.s);
            top += ch + 3;
        }
        if (title) {
            g.text(title, 8, top, W - 16, 5, { bold: true, pt: 10, min: 7, color: fg, align: 'C' });
            top += 6.4;
        }
        for (var i = 0; i < lines.length; i++) {
            g.text(lines[i], 8, top + i * 3.6, W - 16, 3.6, { bold: false, pt: 7.5, color: body, align: 'C' });
        }
    }

    // ---------- public API ----------
    var imageCache = {};
    function tryLoad(url) {
        return new Promise(function (resolve) {
            var img = new Image();
            img.onload = function () { resolve(img); };
            img.onerror = function () { resolve(null); };
            img.src = url;
        });
    }
    function loadImage(url) {
        if (!url) return Promise.resolve(null);
        if (!imageCache[url]) {
            // A photo saved with a full address (maybe of an old host) is still a file on this
            // server: try the same-origin path first (no tainted canvas, so the PNG export works),
            // then the address itself.
            var local = null;
            try {
                var u = new URL(url, location.href);
                if (/^\/(images|uploads)\//.test(u.pathname) && u.origin !== location.origin) local = u.pathname;
            } catch (e) { /* data: URLs and others stay as they are */ }
            imageCache[url] = local
                ? tryLoad(local).then(function (img) { return img || tryLoad(url); })
                : tryLoad(url);
        }
        return imageCache[url];
    }

    function normalizeOptions(o) {
        o = o || {};
        return {
            template: DEFAULT_ACCENT[o.template] ? o.template : 'professional',
            accent: o.accent || '',
            codeType: (o.codeType === 'barcode' || o.codeType === 'both') ? o.codeType : 'qr',
            showAfdeling: !!o.showAfdeling,
            showId: !!o.showId,
            backTitle: o.backTitle || '',
            backText: o.backText || ''
        };
    }

    // Draw one badge on a canvas. canvas is resized to the badge; pxPerMm sets the resolution.
    function renderFront(canvas, emp, opts, logoImg, pxPerMm) {
        var o = normalizeOptions(opts);
        return loadImage(emp.foto_url).then(function (photo) {
            canvas.width = Math.round(W * pxPerMm); canvas.height = Math.round(H * pxPerMm);
            var ctx = canvas.getContext('2d');
            ctx.clearRect(0, 0, canvas.width, canvas.height);
            front(new Gfx(ctx, pxPerMm), emp, o, { photo: photo, logo: logoImg || null });
            return canvas;
        });
    }
    function renderBack(canvas, opts, logoImg, pxPerMm) {
        var o = normalizeOptions(opts);
        canvas.width = Math.round(W * pxPerMm); canvas.height = Math.round(H * pxPerMm);
        var ctx = canvas.getContext('2d');
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        back(new Gfx(ctx, pxPerMm), o, { logo: logoImg || null });
        return Promise.resolve(canvas);
    }

    root.PDBadge = {
        W: W, H: H, DEFAULT_ACCENT: DEFAULT_ACCENT,
        renderFront: renderFront, renderBack: renderBack, loadImage: loadImage,
        displayName: displayName, isBhv: isBhv
    };
})(window);
