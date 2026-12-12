/**
 * ═══════════════════════════════════════════════════════════════════
 * WiFi Auto Check-in v5.0  (PeopleDisplay 2.22.0)
 *
 * Hoe het werkt
 * - Alleen in de geïnstalleerde app (PWA) en alleen als er een medewerker aan het account of de
 *   telefoon gekoppeld is.
 * - Elke minuut vraagt de app aan de server: "bij welke locatie hoort deze verbinding?". De SERVER
 *   stelt het IP-adres vast; de telefoon geeft niets op en er gaat niets naar een externe dienst.
 * - Op een locatie en status OUT  -> de app stelt inchecken voor.
 * - Status IN, was kort geleden op een locatie en nu niet meer -> uitcheck-aftelling van 2 minuten.
 *   Komt de verbinding terug, dan stopt de aftelling. Daarna wordt de medewerker uitgecheckt, net
 *   als bij gewoon uitchecken (subknop weg, terug naar de thuislocatie).
 * - Is de server niet te bereiken (geen internet), of kan de server het niet beoordelen, dan gebeurt
 *   er niets: een haperende verbinding checkt niemand uit.
 *
 * Beperking van een webapp: alleen terwijl de app open staat. Op een vergrendelde telefoon wordt
 * de browser stilgezet; de controle gaat dan verder zodra de app weer open is.
 * ═══════════════════════════════════════════════════════════════════
 */
(function () {
    'use strict';

    const CONFIG = {
        tickMs: 60000,            // controle elke minuut
        graceTickMs: 15000,       // tijdens de aftelling elke 15 seconden
        graceSeconds: 120,        // 2 minuten aftellen voor het uitchecken
        snoozeMinutes: 30,        // "Niet nu": na 30 minuten opnieuw vragen
        stayMinutes: 60,          // "Ik blijf ingecheckt": 60 minuten niet uitchecken
        promptTimeoutMs: 20000,   // de vraag verdwijnt na 20 seconden (en komt na 30 minuten terug)
        presenceHours: 12,        // alleen uitchecken als de telefoon de laatste 12 uur op een locatie was
        fetchTimeoutMs: 8000
    };

    const KEY = {
        enabled: 'wifiAutoCheckinEnabled',
        linked: 'linkedEmployeeID',
        presence: 'wifiLastPresence',     // {t, loc}: laatst gezien op een locatie
        lostSince: 'wifiLostSince',       // moment waarop de verbinding met de locatie wegviel
        stayUntil: 'wifiStayUntil',
        snoozeUntil: 'wifiSnoozeUntil',
        dismissedDay: 'wifiDismissedDay'
    };

    let timer = null;
    let busy = false;
    let running = false;
    let promptOpen = false;
    let graceModal = null;
    let graceUi = null;
    let finishing = false;
    let lastCheckoutTry = 0;
    let audioCtx = null;

    function debug() {
        try {
            if (localStorage.getItem('wifiDebug') === '1') console.log.apply(console, ['[WiFi]'].concat([].slice.call(arguments)));
        } catch (e) { /* geen opslag beschikbaar */ }
    }

    // ── opslag ───────────────────────────────────────────────────────
    function lsGet(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
    function lsSet(k, v) { try { localStorage.setItem(k, String(v)); } catch (e) { /* ignore */ } }
    function lsDel(k) { try { localStorage.removeItem(k); } catch (e) { /* ignore */ } }
    function lsNum(k) { const n = parseInt(lsGet(k) || '', 10); return isNaN(n) ? 0 : n; }
    function today() { return new Date().toDateString(); }

    /** Opruimen van de sleutels van de vorige versie (per locatie) */
    function cleanOldKeys() {
        try {
            Object.keys(localStorage).forEach(function (k) {
                if (/^wifi(PromptDismissed|PromptSnoozed|CheckedIn|LastPrompt)_/.test(k)) localStorage.removeItem(k);
            });
        } catch (e) { /* ignore */ }
    }

    // ── wie en wanneer ───────────────────────────────────────────────
    /** Gekoppeld via het beheer (account) of via de koppelpopup op deze telefoon */
    function employeeId() {
        return String(window.PD_LINKED_EMPLOYEE_ID || lsGet(KEY.linked) || '');
    }

    function isStandalone() {
        return (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || window.navigator.standalone === true;
    }

    function shouldRun() {
        if (lsGet(KEY.enabled) === 'false') return false;
        if (!isStandalone()) return false;
        return employeeId() !== '';
    }

    // ── server ───────────────────────────────────────────────────────
    async function getState() {
        const ctrl = typeof AbortController === 'function' ? new AbortController() : null;
        const to = setTimeout(function () { if (ctrl) ctrl.abort(); }, CONFIG.fetchTimeoutMs);
        try {
            const r = await fetch('/api/check_location_by_ip.php?employee_id=' + encodeURIComponent(employeeId()), {
                credentials: 'same-origin', cache: 'no-store', signal: ctrl ? ctrl.signal : undefined
            });
            if (!r.ok) return { ok: false };
            const d = await r.json();
            if (!d || !d.success) return { ok: false };
            return { ok: true, found: !!d.found, unknown: !!d.unknown, location: d.location || null,
                     checkin: d.checkin_location || (d.location && d.location.name) || '', employee: d.employee || null };
        } catch (e) {
            debug('geen verbinding met de server:', e && e.message);
            return { ok: false };
        } finally {
            clearTimeout(to);
        }
    }

    async function setStatus(status) {
        const r = await fetch('/api/update_employee_status.php', {
            method: 'POST', credentials: 'same-origin', cache: 'no-store',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ employee_id: employeeId(), status: status })
        });
        let d = null;
        try { d = await r.json(); } catch (e) { /* geen JSON */ }
        if (!r.ok || !d || !d.success) {
            const err = new Error((d && d.error) || 'Mislukt');
            err.code = d && d.code;
            throw err;
        }
        return d;
    }

    // ── beslissen ────────────────────────────────────────────────────
    async function tick() {
        if (busy || !shouldRun()) return;
        busy = true;
        try {
            const s = await getState();
            if (!s.ok || !s.employee) return;      // geen verbinding of geen medewerker: niets doen
            if (s.unknown) {                       // de server kan het niet beoordelen: niets doen
                cancelGrace(true);
                return;
            }
            handle(s);
        } finally {
            busy = false;
        }
    }

    function handle(s) {
        const emp = s.employee;

        if (s.found) {
            // Op een locatie
            lsSet(KEY.presence, JSON.stringify({ t: Date.now(), loc: s.location ? s.location.name : '' }));
            if (lsNum(KEY.lostSince)) {
                cancelGrace(false);
            }
            if (emp.status === 'OUT') maybePrompt(s);
            return;
        }

        // Niet op een locatie
        if (emp.status !== 'IN') { cancelGrace(true); return; }
        if (emp.sub_status) { cancelGrace(true); return; }                  // bijv. THUISWERKEN of VAKANTIE: niet uitchecken
        if (Date.now() < lsNum(KEY.stayUntil)) { cancelGrace(true); return; } // "Ik blijf ingecheckt"

        let presence = null;
        try { presence = JSON.parse(lsGet(KEY.presence) || 'null'); } catch (e) { /* ignore */ }
        if (!presence || (Date.now() - presence.t) > CONFIG.presenceHours * 3600 * 1000) {
            // Deze telefoon is de laatste uren niet op een locatie gezien (bijv. thuis ingecheckt): niets doen
            cancelGrace(true);
            return;
        }
        startGrace(presence.loc || '');
    }

    // ── inchecken voorstellen ────────────────────────────────────────
    function maybePrompt(s) {
        if (promptOpen) return;
        if (lsGet(KEY.dismissedDay) === today()) return;
        if (Date.now() < lsNum(KEY.snoozeUntil)) return;
        showCheckInPrompt(s);
    }

    function el(tag, css, text) {
        const e = document.createElement(tag);
        if (css) e.style.cssText = css;
        if (text !== undefined) e.textContent = text;   // textContent: namen kunnen nooit als HTML worden gelezen
        return e;
    }

    function overlay(z) {
        return el('div', 'position:fixed;top:0;left:0;width:100vw;height:100vh;background:rgba(0,0,0,0.8);z-index:' + z +
            ';display:flex;align-items:center;justify-content:center;padding:20px;');
    }

    function button(label, css, onClick) {
        const b = el('button', 'width:100%;border:none;cursor:pointer;font-weight:700;' + css, label);
        b.addEventListener('click', onClick);
        return b;
    }

    function showCheckInPrompt(s) {
        promptOpen = true;
        const emp = s.employee;
        const place = s.checkin || (s.location && s.location.name) || '';

        const bg = overlay(999999);
        bg.id = 'wifi-checkin-prompt';
        const card = el('div', 'background:#fff;border-radius:20px;max-width:400px;width:100%;padding:30px;text-align:center;box-shadow:0 20px 60px rgba(0,0,0,0.4);');
        card.appendChild(el('div', 'font-size:64px;margin-bottom:15px;', '📍'));
        card.appendChild(el('h2', 'margin:0 0 8px;color:#2c3e50;font-size:24px;', 'Locatie gedetecteerd'));
        card.appendChild(el('p', 'color:#7f8c8d;margin:0 0 8px;font-size:14px;', 'Je bent verbonden met het netwerk van'));
        card.appendChild(el('p', 'color:#667eea;font-size:22px;font-weight:700;margin:0 0 20px;', s.location ? s.location.name : ''));
        const who = el('div', 'background:#f8f9fa;border-radius:12px;padding:15px;margin-bottom:25px;');
        who.appendChild(el('p', 'color:#495057;font-size:14px;margin:0;', 'Inchecken als'));
        who.appendChild(el('p', 'color:#2c3e50;font-size:18px;font-weight:600;margin:5px 0 0;', emp.naam || ''));
        if (emp.functie) who.appendChild(el('p', 'color:#7f8c8d;font-size:13px;margin:3px 0 0;', emp.functie));
        if (place && s.location && place !== s.location.name) {
            who.appendChild(el('p', 'color:#7f8c8d;font-size:13px;margin:8px 0 0;', 'Op locatie: ' + place));
        }
        card.appendChild(who);

        function close() { bg.remove(); promptOpen = false; clearTimeout(autoClose); }
        const autoClose = setTimeout(function () {
            if (!promptOpen) return;
            lsSet(KEY.snoozeUntil, Date.now() + CONFIG.snoozeMinutes * 60000);
            close();
            toast('⏰ Ik vraag het over ' + CONFIG.snoozeMinutes + ' minuten opnieuw');
        }, CONFIG.promptTimeoutMs);

        card.appendChild(button('✓ Ja, check in', 'padding:16px;background:linear-gradient(135deg,#667eea,#764ba2);color:#fff;border-radius:12px;font-size:16px;margin-bottom:10px;', async function () {
            clearTimeout(autoClose);
            try {
                const d = await setStatus('IN');
                close();
                toast('✅ Ingecheckt' + (d.locatie ? ' bij ' + d.locatie : ''));
                setTimeout(function () { location.reload(); }, 1500);
            } catch (e) {
                close();
                toast('❌ ' + (e.code === 'not_on_location' ? e.message : 'Inchecken mislukt'), 5000);
            }
        }));
        card.appendChild(button('✕ Niet nu (over ' + CONFIG.snoozeMinutes + ' min)', 'padding:14px;background:#f8f9fa;color:#495057;border:2px solid #e9ecef;border-radius:12px;font-size:15px;margin-bottom:10px;', function () {
            lsSet(KEY.snoozeUntil, Date.now() + CONFIG.snoozeMinutes * 60000);
            close();
        }));
        card.appendChild(button('🚫 Vandaag niet meer', 'padding:12px;background:transparent;color:#e74c3c;font-size:14px;', function () {
            lsSet(KEY.dismissedDay, today());
            close();
        }));
        bg.appendChild(card);
        document.body.appendChild(bg);
    }

    // ── uitchecken: aftellen ─────────────────────────────────────────
    function startGrace(placeName) {
        let since = lsNum(KEY.lostSince);
        if (!since || (Date.now() - since) > CONFIG.presenceHours * 3600 * 1000) {
            since = Date.now();
            lsSet(KEY.lostSince, since);
            debug('verbinding met de locatie weggevallen, aftelling gestart');
        }
        const remaining = CONFIG.graceSeconds * 1000 - (Date.now() - since);
        if (remaining <= 0) {
            // De aftelling was al verlopen (telefoon sliep): geen venster, wel eerst opnieuw controleren
            finishGrace();
            return;
        }
        if (!graceModal) showGraceModal(placeName);
    }

    function cancelGrace(silent) {
        const had = lsNum(KEY.lostSince) > 0 || graceModal;
        lsDel(KEY.lostSince);
        hideGraceModal();
        if (had && !silent) toast('✅ Weer op de locatie, uitchecken geannuleerd');
    }

    function showGraceModal(placeName) {
        playSound('start');
        const bg = overlay(9999999);
        bg.id = 'grace-period-modal';
        const card = el('div', 'background:#fff;border-radius:20px;max-width:420px;width:100%;padding:30px;text-align:center;box-shadow:0 20px 60px rgba(0,0,0,0.5);');
        card.appendChild(el('div', 'font-size:64px;margin-bottom:12px;', '⚠️'));
        card.appendChild(el('h2', 'margin:0 0 10px;color:#e74c3c;font-size:24px;', 'Je lijkt vertrokken'));
        card.appendChild(el('p', 'color:#7f8c8d;margin:0 0 20px;font-size:15px;line-height:1.5;',
            'Je zit niet meer op het netwerk van ' + (placeName || 'de locatie') + '. Automatisch uitchecken over:'));
        const box = el('div', 'background:linear-gradient(135deg,#e74c3c,#c0392b);color:#fff;padding:20px;border-radius:15px;margin-bottom:20px;');
        const count = el('div', 'font-size:56px;font-weight:900;letter-spacing:2px;', '2:00');
        box.appendChild(count);
        box.appendChild(el('div', 'font-size:14px;margin-top:6px;opacity:0.9;', 'minuten'));
        card.appendChild(box);
        card.appendChild(el('p', 'color:#856404;background:#fff3cd;border-radius:10px;padding:12px;font-size:13px;margin:0 0 20px;line-height:1.5;',
            'Maak weer verbinding met het wifi van de locatie om het uitchecken te annuleren.'));
        card.appendChild(button('✓ Ik blijf ingecheckt', 'padding:16px;background:linear-gradient(135deg,#48bb78,#38a169);color:#fff;border-radius:12px;font-size:16px;margin-bottom:10px;', function () {
            lsSet(KEY.stayUntil, Date.now() + CONFIG.stayMinutes * 60000);
            cancelGrace(true);
            toast('✅ Je blijft ingecheckt (' + CONFIG.stayMinutes + ' minuten)');
        }));
        card.appendChild(button('🚪 Nu uitchecken', 'padding:14px;background:#f8f9fa;color:#495057;border:2px solid #e9ecef;border-radius:12px;font-size:15px;', function () {
            hideGraceModal();
            doCheckout();
        }));
        bg.appendChild(card);
        document.body.appendChild(bg);
        graceModal = bg;

        let warned = false;
        function update() {
            const since = lsNum(KEY.lostSince);
            if (!since) { hideGraceModal(); return; }
            const left = Math.max(0, CONFIG.graceSeconds * 1000 - (Date.now() - since));
            const sec = Math.ceil(left / 1000);
            count.textContent = Math.floor(sec / 60) + ':' + String(sec % 60).padStart(2, '0');
            if (!warned && sec <= 60) { warned = true; playSound('warning'); }
            if (left <= 0) { hideGraceModal(); finishGrace(); }
        }
        update();
        graceUi = setInterval(update, 1000);
    }

    function hideGraceModal() {
        if (graceUi) { clearInterval(graceUi); graceUi = null; }
        if (graceModal) { graceModal.remove(); graceModal = null; }
    }

    /** De tijd is om: eerst nog één keer controleren, dan uitchecken */
    async function finishGrace() {
        if (finishing) return;
        finishing = true;
        try {
            const s = await getState();
            if (!s.ok) return;                                   // geen verbinding: later opnieuw proberen
            if (s.unknown || s.found || !s.employee || s.employee.status !== 'IN' || s.employee.sub_status) {
                cancelGrace(true);
                return;
            }
            await doCheckout();
        } finally {
            finishing = false;
        }
    }

    async function doCheckout() {
        if (Date.now() - lastCheckoutTry < 30000) return;        // niet in een lus blijven proberen
        lastCheckoutTry = Date.now();
        try {
            await setStatus('OUT');
            lsDel(KEY.lostSince);
            lsDel(KEY.presence);
            lsDel(KEY.dismissedDay);     // als je terugkomt, vraagt de app weer of je wilt inchecken
            lsDel(KEY.snoozeUntil);
            toast('✅ Automatisch uitgecheckt');
            setTimeout(function () { location.reload(); }, 1500);
        } catch (e) {
            debug('uitchecken mislukt:', e && e.message);
            toast('❌ Uitchecken mislukt, ik probeer het zo opnieuw', 4000);
        }
    }

    // ── geluid en meldingen ──────────────────────────────────────────
    function playSound(type) {
        try {
            if (type === 'start') {
                beep(250, 1200, 0.5);
                setTimeout(function () { beep(250, 1200, 0.5); }, 350);
            } else {
                beep(300, 1400, 0.6);
                setTimeout(function () { beep(300, 1400, 0.6); }, 400);
                setTimeout(function () { beep(300, 1400, 0.6); }, 800);
            }
        } catch (e) { /* geluid is niet nodig */ }
    }

    function beep(duration, frequency, volume) {
        try {
            const AC = window.AudioContext || window.webkitAudioContext;
            if (!AC) return;
            if (!audioCtx) audioCtx = new AC();
            const osc = audioCtx.createOscillator();
            const gain = audioCtx.createGain();
            osc.connect(gain);
            gain.connect(audioCtx.destination);
            osc.frequency.value = frequency;
            osc.type = 'square';
            gain.gain.setValueAtTime(volume, audioCtx.currentTime);
            gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + duration / 1000);
            osc.start(audioCtx.currentTime);
            osc.stop(audioCtx.currentTime + duration / 1000);
        } catch (e) { /* ignore */ }
    }

    function toast(message, duration) {
        const t = el('div', 'position:fixed;bottom:80px;left:50%;transform:translateX(-50%);background:#2c3e50;color:#fff;padding:14px 24px;border-radius:12px;font-size:15px;font-weight:600;box-shadow:0 6px 20px rgba(0,0,0,0.3);z-index:99999999;max-width:90%;text-align:center;', message);
        document.body.appendChild(t);
        setTimeout(function () { t.remove(); }, duration || 3000);
    }

    // ── aan en uit ───────────────────────────────────────────────────
    function schedule() {
        clearTimeout(timer);
        if (!running) return;
        const delay = lsNum(KEY.lostSince) ? CONFIG.graceTickMs : CONFIG.tickMs;
        timer = setTimeout(async function () {
            if (!document.hidden) await tick();
            schedule();
        }, delay);
    }

    function onWake() { if (running && !document.hidden) tick(); }

    function start() {
        if (running || !shouldRun()) return;
        running = true;
        document.addEventListener('visibilitychange', onWake);
        window.addEventListener('online', onWake);
        const c = navigator.connection;
        if (c && c.addEventListener) c.addEventListener('change', function () { setTimeout(onWake, 3000); });
        tick().then(schedule);
    }

    function stop() {
        running = false;
        clearTimeout(timer);
        hideGraceModal();
    }

    function init() {
        cleanOldKeys();
        if (!shouldRun()) { debug('niet actief (geen geïnstalleerde app, uitgezet of geen medewerker gekoppeld)'); return; }
        start();
    }

    window.WiFiAutoCheckin = {
        init: init,
        start: start,
        stop: stop,
        checkNow: tick,
        shouldRun: shouldRun,
        isMobilePWA: isStandalone,
        getGracePeriodStatus: function () {
            const since = lsNum(KEY.lostSince);
            return { active: since > 0, startedAt: since || null,
                     secondsLeft: since ? Math.max(0, CONFIG.graceSeconds - Math.floor((Date.now() - since) / 1000)) : 0 };
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
