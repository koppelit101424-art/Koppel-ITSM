/*
 * ============================================================================
 *  FLOATING LIVE LOGS  (maliit na box sa kanang ibaba, parang chat box)
 * ============================================================================
 *  ANO ITO : Live na logs na makikita kahit nasa ibang page ka.
 *              - Bagong log sa ibaba (bawat ilang segundo)
 *              - Click sa linya = buong text (click ulit = isang linya)
 *              - Double-click = buksan ang Logs page sa log na iyon
 *              - _  = minimize (bar lang na may bilang ng bagong log)
 *              ×  = isara;  ⏸ = pause / resume
 *            Naaalala kung bukas / naka-minimize kahit lumipat ng page.
 *
 *  GAMIT   : Kasama sa admin/index.php (para lang sa puwedeng tumingin ng
 *            Logs). Binubuksan ng "Float" button sa Logs page:
 *              window.itsmLogsFloat.open() | close() | isOpen()
 *
 *  DATA    : index.php?ajax=fetch_logs&mode=cli   -> huling mga log
 *            Bago: window.itsmLogsLive (assets/js/logs_live.js, long polling;
 *            iisang koneksyon para sa lahat ng tab)
 *            localStorage "itsmLogsFloat" = "" | "open" | "min"
 *
 *  OUTPUT  : #logFloat sa <body>; event na "itsm:logs-float" kapag nagbago
 * ============================================================================
 */
(function () {
    const KEY = 'itsmLogsFloat';
    const POLL_MS = 5000;               // reserba lang (kapag walang logs_live.js)
    const MAX = 200;                    // pinakamaraming linya sa box (lampas = alis ang luma)
    const LVL = { info: 'INFO', success: 'INFO', warning: 'WARN', error: 'ERROR' };

    let state = '';
    try { state = localStorage.getItem(KEY) || ''; } catch (e) { /* walang localStorage */ }
    let box = null, list = null, maxId = 0, timer = null, busy = false, paused = false, unseen = 0, lines = 0, unsub = null, missed = false;

    const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const save = () => { try { localStorage.setItem(KEY, state); } catch (e) { /* */ } document.dispatchEvent(new Event('itsm:logs-float')); };
    const atBottom = () => list.scrollHeight - list.scrollTop - list.clientHeight < 24;

    function build() {
        if (box) return;
        box = document.createElement('div');
        box.id = 'logFloat';
        box.className = 'lf-box';
        box.setAttribute('role', 'complementary');
        box.setAttribute('aria-label', 'Live logs');
        box.innerHTML =
            '<div class="lf-head" title="Click to minimize / restore">'
          +   '<span class="lf-dot"></span><span class="lf-title">Live logs</span><span class="lf-new d-none"></span>'
          +   '<span class="lf-tools">'
          +     '<button type="button" class="lf-btn" data-lf="pause" title="Pause"><i class="bi bi-pause-fill"></i></button>'
          +     '<a class="lf-btn" href="index.php?page=logs" title="Open the Logs page"><i class="bi bi-box-arrow-up-right"></i></a>'
          +     '<button type="button" class="lf-btn" data-lf="min" title="Minimize"><i class="bi bi-dash-lg"></i></button>'
          +     '<button type="button" class="lf-btn" data-lf="close" title="Close"><i class="bi bi-x-lg"></i></button>'
          +   '</span>'
          + '</div>'
          + '<div class="lf-list" aria-live="polite"><div class="lf-empty">Loading...</div></div>';
        document.body.appendChild(box);
        list = box.querySelector('.lf-list');

        box.querySelector('.lf-head').addEventListener('click', e => {
            const b = e.target.closest('[data-lf]');
            if (e.target.closest('a')) return;
            if (!b) { setState(state === 'min' ? 'open' : 'min'); return; }
            if (b.dataset.lf === 'min') setState('min');
            else if (b.dataset.lf === 'close') close();
            else if (b.dataset.lf === 'pause') {
                paused = !paused;
                box.classList.toggle('is-paused', paused);
                b.innerHTML = '<i class="bi ' + (paused ? 'bi-play-fill' : 'bi-pause-fill') + '"></i>';
                b.title = paused ? 'Resume' : 'Pause';
                if (!paused && missed) { missed = false; poll(); }
            }
        });
        list.addEventListener('click', e => {
            const l = e.target.closest('.lf-line');
            if (l && !String(window.getSelection())) l.classList.toggle('is-open');
        });
        list.addEventListener('dblclick', e => {
            const l = e.target.closest('.lf-line');
            if (l) window.location.href = 'index.php?page=logs';
        });
        // Scroll ng user lang (hindi ang kusang pag-scroll) ang nagbubura ng badge
        list.addEventListener('scroll', () => { if (autoScroll) { autoScroll = false; return; } if (atBottom()) seenIfReady(); });
        box.addEventListener('mouseenter', seenIfReady);
        box.addEventListener('focusin', seenIfReady);
        box.addEventListener('click', seenIfReady);
    }

    function lineHtml(r) {
        const t = String(r.timestamp || '').slice(11);
        const text = String(r.description || '').replace(/\s*\n+\s*/g, '  │  ');
        return '<div class="lf-line lf-' + esc(r.level) + '" title="' + esc(r.timestamp + '  ' + (r.log_type === 'system' ? 'System' : 'User') + '/' + (LVL[r.level] || 'INFO')) + '">'
             + '<span class="lf-time">' + esc(t) + '</span><span class="lf-lvl">' + (LVL[r.level] || 'INFO') + '</span>'
             + '<span class="lf-text">' + esc(text) + (r.occurrences > 1 ? ' (x' + r.occurrences + ')' : '') + '</span></div>';
    }
    function add(rows, first) {
        if (!rows.length) { if (first) list.innerHTML = '<div class="lf-empty">No logs yet.</div>'; return; }
        const stick = first || atBottom();
        if (first || list.querySelector('.lf-empty')) { list.innerHTML = ''; lines = 0; }
        // Hindi pa nakikita (parang chat): naka-minimize, nasa ibang tab, naka-scroll
        // pataas, o hindi hinahawakan / tinitingnan ang box -> may badge + naka-highlight
        const unseenNow = !first && (state !== 'open' || document.hidden || !stick || !engaged());
        list.insertAdjacentHTML('beforeend', rows.map(r => unseenNow ? lineHtml(r).replace('class="lf-line ', 'class="lf-line lf-unseen ') : lineHtml(r)).join(''));
        lines += rows.length;
        while (lines > MAX && list.firstElementChild) { list.firstElementChild.remove(); lines--; }
        maxId = Math.max(maxId, rows[rows.length - 1].log_id || 0);
        if (stick && state === 'open') { autoScroll = true; list.scrollTop = list.scrollHeight; }
        if (unseenNow) { unseen += rows.length; showNew(); }
    }
    /* Hawak / tinitingnan ng user ang box (mouse sa ibabaw o naka-focus) */
    const engaged = () => !!box && (box.matches(':hover') || box.contains(document.activeElement));
    let autoScroll = false;
    function showNew() {
        const b = box.querySelector('.lf-new');
        b.textContent = unseen > 99 ? '99+' : unseen;
        b.classList.toggle('d-none', !unseen);
    }
    function clearNew() {
        unseen = 0;
        if (!box) return;
        showNew();
        box.querySelectorAll('.lf-unseen').forEach(l => l.classList.remove('lf-unseen'));
    }
    /* Nakita na: kapag hinawakan ang bukas na box habang nasa ibaba ang scroll */
    function seenIfReady() { if (box && state === 'open' && !document.hidden && atBottom()) clearNew(); }

    function get(params) {
        return fetch('index.php?ajax=fetch_logs&' + new URLSearchParams(params), { credentials: 'same-origin', cache: 'no-store' })
            .then(r => { if (r.status === 403) { close(); throw new Error('no permission'); } return r.json(); });
    }
    function load() {
        get({ mode: 'cli', limit: 60 }).then(j => {
            maxId = j.max_id || 0;
            add((j.data || []).slice().reverse(), true);
        }).catch(() => { if (list) list.innerHTML = '<div class="lf-empty">Could not load the logs.</div>'; });
    }
    function poll() {
        if (!box || busy || paused || document.hidden || !maxId) return;
        busy = true;
        get({ mode: 'poll', after_id: maxId, limit: 100 }).then(j => {
            const rows = j.data || [];
            if (rows.length) add(rows, false); else maxId = Math.max(maxId, j.max_id || 0);
        }).catch(() => {}).finally(() => { busy = false; });
    }

    function setState(s) {
        state = s;
        save();
        if (!s) return;
        build();
        box.classList.toggle('is-min', s === 'min');
        if (s === 'open') { autoScroll = true; list.scrollTop = list.scrollHeight; clearNew(); }
    }
    /* Bagong log galing sa hub (agad, walang polling) */
    function onLive(rows) {
        if (!box || !rows.length) return;
        if (paused) { missed = true; return; }
        rows = rows.filter(r => r.log_id > maxId);
        if (rows.length) add(rows, false);
    }
    function open() {
        const first = !box;
        setState('open');
        if (first) load();
        if (window.itsmLogsLive) { if (!unsub) unsub = window.itsmLogsLive.on(onLive); }
        else if (!timer) timer = setInterval(poll, POLL_MS);
    }
    function close() {
        state = '';
        save();
        if (box) { box.remove(); box = null; list = null; }
        clearInterval(timer); timer = null; maxId = 0; unseen = 0;
        if (unsub) { unsub(); unsub = null; }
    }

    window.itsmLogsFloat = { open, close, isOpen: () => !!state };
    document.addEventListener('visibilitychange', () => { if (!document.hidden && !window.itsmLogsLive) poll(); });

    // Ibalik ang dating ayos (bukas / naka-minimize) pagbukas ng page
    function start() {
        if (!state) return;
        const s = state;
        open();
        if (s === 'min') setState('min');
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
