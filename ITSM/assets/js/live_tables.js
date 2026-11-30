/*
 * ============================================================================
 *  LIVE TABLES - kusang pag-update ng bukas na page kapag may bagong data
 * ============================================================================
 *  ANO ITO : Kapag may signal ("itsm:live", galing sa notif_bell.js), ina-update
 *            LANG ang nagbagong row ng bukas na page, walang reload:
 *              IT LMR (admin + user), Assets   -> kinukuha ang page, row lang na
 *                                                 bago / nagbago / nawala ang pinapalitan
 *              Purchasing LMR                  -> ticket/includes/purch_rows.php
 *              Announcements                   -> feed
 *              Issuance, Desktops, Issued Assets -> button na "New data. Show"
 *            Hindi ginagalaw habang may bukas na pop-up o may tina-type; hinihintay
 *            munang matapos. Nananatili ang search, filter, page at napili.
 *
 *  GAMIT   : <script src="../assets/js/live_tables.js" defer></script>
 *            (shared/notifications/bell.php; bago ang notif_bell.js)
 *            Ang isang page na may sariling paraan: window.PURCH_TABLE.live(ids),
 *            window.AN_LIVE.set(html), window.invLive.apply({...})
 *
 *  DATA    : event "itsm:live" detail = { m: module, ids: [..] } | { resync | wake }
 *  OUTPUT  : Walang return. Binabago ang table.
 * ============================================================================
 */
(function () {
    'use strict';
    if (window.__itsmLive) return;
    window.__itsmLive = true;

    const page = () => new URLSearchParams(location.search).get('page') || '';
    const isDT = id => window.jQuery && jQuery.fn.dataTable && jQuery.fn.dataTable.isDataTable('#' + id);
    const PAGES = {
        'ticket/requests':            { m: 'it_lmr',   run: syncLmr },
        'ticket/purch_lmr':           { m: 'purch',    run: syncPurch },
        'inventory/all_assets':       { m: 'assets',   run: syncAssets },
        'announcement/announcements': { m: 'announce', run: syncFeed },
        'inventory/transactions':     { m: 'issuance', run: pill },
        'inventory/desktops':         { m: 'desktops', run: pill },
        'transaction/transactions':   { m: 'issuance', run: pill }
    };

    /* May ginagawa ang user: huwag munang galawin */
    function busy() {
        if (document.querySelector('.modal.show, .content .dropdown-menu.show, .driver-active')) return true;
        const a = document.activeElement;
        return !!(a && a.closest && a.closest('.content') && a.matches('textarea, [contenteditable="true"]') && (a.value || a.textContent || '').trim());
    }

    let want = null, timer = 0, running = false;             // want = { ids:Set, full:bool }
    function ask(d) {
        const p = PAGES[page()];
        if (!p) return;
        if (d.m && d.m !== p.m && !(d.m === 'issuance' && p.m === 'assets')) return;
        if (d.wake && Date.now() - lastSync < 15000) return; // kababalik lang sa tab
        want = want || { ids: new Set(), full: false };
        (d.ids || []).forEach(i => want.ids.add(i));
        if (!d.m || !(d.ids || []).length) want.full = true;
        clearTimeout(timer);
        timer = setTimeout(flush, 700);                      // pagsamahin ang sunod-sunod
    }
    let lastSync = Date.now();
    async function flush() {
        const p = PAGES[page()];
        if (!want || !p || running) return;
        if (document.hidden) return;                         // pagbalik sa tab (wake) na lang
        if (busy()) { clearTimeout(timer); timer = setTimeout(flush, 2500); return; }
        const w = want;
        want = null;
        running = true;
        const at = location.href;
        try { await p.run(w, () => location.href === at && !busy()); lastSync = Date.now(); }
        catch (e) { /* offline / nag-expire: susubok ulit sa susunod na signal */ }
        finally { running = false; if (want) { clearTimeout(timer); timer = setTimeout(flush, 700); } }
    }
    document.addEventListener('itsm:live', e => ask(e.detail || {}));
    document.addEventListener('visibilitychange', () => { if (!document.hidden && want) flush(); });
    document.addEventListener('itsm:navload', () => { want = null; lastSync = Date.now(); hidePill(); });

    async function fetchDoc() {
        const r = await fetch(location.href, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'text/html', 'X-ITSM-Live': '1' } });
        if (!r.ok || r.redirected) throw new Error('page');
        return new DOMParser().parseFromString(await r.text(), 'text/html');
    }
    const flashRow = tr => { tr.classList.add('lmr-row-flash'); setTimeout(() => tr.classList.remove('lmr-row-flash'), 2200); };

    /* ---------- IT LMR ---------- */
    async function syncLmr(w, ok) {
        if (!isDT('requestsTable')) return;
        const doc = await fetchDoc();
        if (!ok()) { want = want || { ids: new Set(), full: true }; return; }
        const src = doc.getElementById('requestsTable');
        if (!src) return;
        const dt = jQuery('#requestsTable').DataTable();
        const sig = tr => (tr.dataset.request || tr.dataset.ulmr || '') + '|' + (tr.dataset.status || '');
        const now = new Map(), fresh = new Map();
        dt.rows().nodes().toArray().forEach(tr => now.set(tr.dataset.requestId, tr));
        src.querySelectorAll('tbody tr[data-request-id]').forEach(tr => fresh.set(tr.dataset.requestId, document.importNode(tr, true)));
        const touched = [];
        fresh.forEach((tr, id) => {
            const old = now.get(id);
            if (old && sig(old) === sig(tr)) return;
            if (old) dt.row(old).remove();
            dt.row.add(tr);
            touched.push(tr);
        });
        let gone = 0;
        now.forEach((tr, id) => { if (!fresh.has(id)) { dt.row(tr).remove(); gone++; } });
        if (touched.length || gone) { dt.draw(false); touched.forEach(flashRow); }
    }

    /* ---------- PURCHASING LMR ---------- */
    function syncPurch(w) {
        if (!window.PURCH_TABLE || !PURCH_TABLE.live) return;
        return PURCH_TABLE.live(Array.from(w.ids), w.full);
    }

    /* ---------- ASSETS ---------- */
    async function syncAssets(w, ok) {
        if (!isDT('inventoryTable') || !window.invLive) return;
        const doc = await fetchDoc();
        if (!ok()) { want = want || { ids: new Set(), full: true }; return; }
        invLive.apply(doc);
        const st = document.querySelectorAll('.ap-stats .ap-stat-n'), nu = doc.querySelectorAll('.ap-stats .ap-stat-n');   // mga bilang sa itaas
        if (st.length === nu.length) st.forEach((x, i) => { x.textContent = nu[i].textContent; });
    }

    /* ---------- ANNOUNCEMENTS ---------- */
    async function syncFeed(w, ok) {
        if (!window.AN_LIVE) return;
        const doc = await fetchDoc();
        const feed = doc.getElementById('anFeed'), cur = document.getElementById('anFeed');
        if (!feed || !cur || !ok()) return;
        const ids = f => Array.from(f.querySelectorAll('.an-card')).map(c => c.dataset.anId + ':' + (c.querySelector('.an-title') || c).textContent.trim().slice(0, 200)).join('|');
        if (ids(feed) === ids(cur)) return;
        const before = new Set(Array.from(cur.querySelectorAll('.an-card')).map(c => c.dataset.anId));
        AN_LIVE.set(feed.innerHTML);
        cur.querySelectorAll('.an-card').forEach(c => { if (!before.has(c.dataset.anId)) { c.classList.add('is-flash'); setTimeout(() => c.classList.remove('is-flash'), 1800); } });
    }

    /* ---------- IBA: button na "New data" ---------- */
    let pillEl = null;
    function hidePill() { if (pillEl) { pillEl.remove(); pillEl = null; } }
    function pill() { /* ipinapakita ng listener sa ibaba (tiyak na may nabago) */ }
    function showPill() {
        if (pillEl) return;
        pillEl = document.createElement('button');
        pillEl.type = 'button';
        pillEl.className = 'live-pill';
        pillEl.innerHTML = '<i class="bi bi-arrow-clockwise"></i> New data available. Show';
        pillEl.addEventListener('click', () => { hidePill(); if (window.itsmNav) itsmNav.reload(); else location.reload(); });
        document.body.appendChild(pillEl);
    }
    document.addEventListener('itsm:live', e => {
        const p = PAGES[page()], d = e.detail || {};
        if (p && p.run === pill && d.m === p.m) showPill();
    });
})();
