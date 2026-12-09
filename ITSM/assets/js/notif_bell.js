/*
 * ============================================================================
 *  NOTIFICATION BELL - galaw (admin + user header)
 * ============================================================================
 *  ANO ITO : 1. Kinukuha ang notifications ng user (bilang + listahan).
 *            2. Realtime (hub): may ring ng bell, badge sa kanan ng kategorya
 *               sa sidebar, at bilang sa title ng tab na parang Facebook:
 *                 "ITSM - IT LMR (3)"
 *                 may bago habang nasa ibang tab: salitan sa "ITSM (3) New IT LMR"
 *               WALANG toast. Reserba: check kada 60s kapag walang hub.
 *            3. ISANG realtime connection lang bawat browser kahit maraming tab
 *               (Web Locks + BroadcastChannel), kaya kahit nakatagong tab ay
 *               nakakatanggap. Lumang browser: gaya ng dati (isara kapag nakatago).
 *            4. Signal na "live" -> event na "itsm:live" (live_tables.js)
 *            5. Click sa notification = basa na + buksan. WALANG auto-read: nababasa
 *               lang kapag binuksan ang record (event "itsm:opened" {g, ids}),
 *               pinindot ang notification, o "Mark all as read" (bar sa itaas).
 *  GAMIT   : <script src="../assets/js/notif_bell.js" defer></script>
 *            (shared/notifications/bell.php)
 *  DATA    : GET/POST index.php?ajax=notifications ; #nbWrap[data-rt|data-uid] ;
 *            sidebar: a[data-nb="it_lmr"] (tingnan ang notif_groups() sa PHP)
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    const wrap = document.getElementById('nbWrap');
    const list = document.getElementById('nbList');
    if (!wrap || !list || window.__itsmBell) return;
    window.__itsmBell = true;                      // isang beses lang (shell; hindi inuulit ng page_nav)
    const count = document.getElementById('nbCount');
    const bell  = document.getElementById('nbBell');
    const all   = document.getElementById('nbReadAll');
    const API   = 'index.php?ajax=notifications';
    const POLL  = 60000;

    const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const ICON = {
        announcement:    ['nb-ico-ann', 'fa-solid fa-bullhorn',      'New announcement'],
        ticket_new:      ['nb-ico-tk',  'fa-solid fa-ticket',        'New ticket'],
        ticket_msg:      ['nb-ico-men', 'fa-solid fa-comment-dots',  'New message'],
        ticket_activity: ['nb-ico-tk',  'fa-solid fa-arrows-rotate', 'Ticket update'],
        it_lmr_new:      ['nb-ico-tk',  'fa-solid fa-file-lines',    'New IT LMR'],
        it_lmr_activity: ['nb-ico-tk',  'fa-solid fa-file-lines',    'IT LMR update'],
        purch_new:       ['nb-ico-men', 'fa-solid fa-cart-shopping', 'New Purchasing LMR'],
        purch_activity:  ['nb-ico-men', 'fa-solid fa-cart-shopping', 'Purchasing LMR update'],
        asset_new:       ['nb-ico-ann', 'fa-solid fa-boxes-stacked', 'New item in Assets'],
        asset_issued:    ['nb-ico-ann', 'fa-solid fa-laptop',        'Issued assets update']
    };
    // Pinakabagong oras na nakita na (ang notification ng parehong ticket ay
    // umaakyat ulit sa itaas kapag may bago, kaya oras ang tinitingnan, hindi id)
    let seenMax = null;
    let busy = false, again = false;

    function ago(ts) {
        const s = Math.max(0, Math.floor(Date.now() / 1000 - ts));
        if (s < 60) return 'just now';
        const m = Math.floor(s / 60); if (m < 60) return m + 'm ago';
        const h = Math.floor(m / 60); if (h < 24) return h + 'h ago';
        const d = Math.floor(h / 24); if (d < 7) return d + 'd ago';
        return new Date(ts * 1000).toLocaleDateString();
    }

    function render(d) {
        const n = total = d.unread || 0;
        counts = d.counts || {};
        renderBadges();
        setTitle();
        refs = d.refs || {};
        markRows();
        strip();
        got = true;
        if (pend) { const x = pend; pend = null; opened(x.g, x.ids); }
        count.textContent = n > 9 ? '9+' : n;
        count.classList.toggle('d-none', n === 0);
        bell.setAttribute('aria-label', n ? `Notifications, ${n} unread` : 'Notifications');
        all.disabled = n === 0;
        const items = d.items || [];
        list.innerHTML = items.length ? items.map(it => {
            const ic = ICON[it.type] || ['nb-ico-ann', 'fa-solid fa-bell'];
            return `<li><a href="${esc(it.link)}" class="nb-item${it.read ? '' : ' is-unread'}" data-id="${it.id}">
                <span class="nb-ico ${ic[0]}"><i class="${ic[1]}"></i></span>
                <span class="nb-txt"><span>${esc(it.body)}: <b>${esc(it.title)}</b></span><small data-ts="${it.ts}">${ago(it.ts)}</small></span>
                <span class="nb-dot" aria-hidden="true"></span></a></li>`;
        }).join('') : '<li class="nb-empty">You\'re all caught up. No notifications yet.</li>';
    }

    function ring() { bell.classList.remove('is-ring'); void bell.offsetWidth; bell.classList.add('is-ring'); }

    /* ---------- BADGE SA SIDEBAR ---------- */
    const links = () => Array.from(document.querySelectorAll('#sidebar a[data-nb]'));
    function badge(a, n) {
        let b = a.querySelector(':scope > .sb-badge');
        if (!n) { if (b) b.remove(); return; }
        if (!b) { b = document.createElement('span'); b.className = 'sb-badge'; a.appendChild(b); }
        const t = n > 99 ? '99+' : String(n);
        if (b.textContent !== t) { b.textContent = t; b.setAttribute('aria-label', n + ' new'); b.classList.remove('is-pop'); void b.offsetWidth; b.classList.add('is-pop'); }
    }
    let counts = {}, total = 0;
    function renderBadges() {
        links().forEach(a => badge(a, counts[a.dataset.nb] || 0));
        // Grupong may ▾ (hal. Tickets, Inventory): kabuuan ng nasa loob
        document.querySelectorAll('#sidebar .menu-group').forEach(g => {
            const btn = g.querySelector('.dropdown-btn');
            if (btn) badge(btn, Array.from(g.querySelectorAll('.submenu a[data-nb]')).reduce((n, a) => n + (counts[a.dataset.nb] || 0), 0));
        });
    }

    /* ---------- TITLE NG TAB (parang Facebook) ---------- */
    let flash = '', flashTimer = 0, flashOn = false;
    function pageName() {
        const a = document.querySelector('#sidebar a.active[href]:not(.dropdown-btn)');
        return a ? a.dataset.title || '' : '';
    }
    const num = () => total ? ' (' + (total > 99 ? '99+' : total) + ')' : '';
    function setTitle() {
        const name = pageName();
        document.title = flashOn && flash ? 'ITSM' + num() + ' ' + flash : 'ITSM' + (name ? ' - ' + name : '') + num();
    }
    const away = () => document.hidden || !document.hasFocus();
    function startFlash(text) {
        flash = text;
        if (flashTimer || !away()) { setTitle(); return; }
        flashOn = true;
        setTitle();
        flashTimer = setInterval(() => { flashOn = !flashOn; setTitle(); }, 1500);
    }
    function stopFlash() { clearInterval(flashTimer); flashTimer = 0; flashOn = false; flash = ''; setTitle(); }
    window.addEventListener('focus', stopFlash);

    /* ---------- HINDI PA NABABASA: tatak na NEW sa row + bar sa itaas ng page ----------
       WALANG auto-read: nababasa lang kapag binuksan ang record, pinindot ang
       notification, o "Mark all as read". */
    let refs = {}, marked = new Set();                      // marked: kasama ang rows na nasa ibang page ng table
    const group = () => { const a = document.querySelector('#sidebar a.active[data-nb]'); return a ? a.dataset.nb : ''; };
    function markRows() {
        const g = group(), ids = new Set((refs[g] || []).map(String)), on = new Set();
        if (ids.size) {
            if (g === 'it_lmr') document.querySelectorAll('#requestsTable tbody tr[data-request-id]').forEach(tr => { if (ids.has(tr.dataset.requestId)) on.add(tr); });
            if (g === 'purch' && window.PURCH_TABLE) ids.forEach(id => { const tr = PURCH_TABLE.rowNode(id); if (tr) on.add(tr); });
            if (g === 'asset') {
                if (window.invUnits) invUnits({}).forEach(tr => { if (ids.has(tr.dataset.itemId)) on.add(tr); });
                if (window.invGroups) invGroups.list().forEach(gid => {      // group na may hindi pa nababasang unit
                    const row = invGroups.groupRow(gid);
                    if (row && invGroups.unitsOf(gid).some(u => ids.has(u.dataset.itemId))) on.add(row);
                });
            }
            if (g === 'feedback') document.querySelectorAll('[data-fb-id]').forEach(x => { if (ids.has(x.dataset.fbId)) on.add(x); });
            if (g === 'announce') document.querySelectorAll('.an-card[data-an-id]').forEach(c => { if (ids.has(c.dataset.anId)) on.add(c); });
            if (g === 'netmon') document.querySelectorAll('#nmGroups [data-monitor-id]').forEach(c => { if (ids.has(c.dataset.monitorId)) on.add(c); });   // Network Monitor (Down / Up)
        }
        marked.forEach(x => { if (!on.has(x)) x.classList.remove('nb-new'); });
        on.forEach(x => x.classList.add('nb-new'));
        marked = on;
        document.dispatchEvent(new CustomEvent('itsm:nbmarked', { detail: { g, ids: [...ids] } }));
    }
    function strip() {
        const g = group(), n = g && g !== 'ticket' ? counts[g] || 0 : 0, box = document.querySelector('.content');
        let el = document.getElementById('nbStrip');
        if (!n || !box) { if (el) el.remove(); return; }
        if (!el || el.parentElement !== box) {
            if (el) el.remove();
            el = document.createElement('div');
            el.id = 'nbStrip';
            el.className = 'nb-strip';
            el.innerHTML = '<i class="bi bi-bell-fill"></i><span></span><button type="button">Mark all as read</button>';
            el.querySelector('button').addEventListener('click', () => {
                const b = new URLSearchParams(); b.append('action', 'read'); b.append('group', group());
                markRead(b);
            });
            box.prepend(el);
        }
        el.querySelector('span').innerHTML = '<b>' + n + ' unread</b> in ' + esc(pageName()) + '. ' + ({ issued: 'Check the list below.', announce: 'Click a post marked UNREAD to read it.' }[g] || 'Open an item marked NEW to read it.');
    }
    /* Binuksan ng user ang record */
    function opened(g, ids) {
        const un = new Set((refs[g] || []).map(String)), hit = (ids || []).map(String).filter(x => un.has(x));
        if (!hit.length) return;
        const b = new URLSearchParams(); b.append('action', 'read'); b.append('group', g);
        hit.forEach(x => b.append('refs[]', x));
        markRead(b);
    }
    let pend = null, got = false;                            // binuksan bago dumating ang listahan (link / refresh)
    document.addEventListener('itsm:opened', e => { const d = e.detail || {}; if (got) opened(d.g, d.ids); else pend = d; });
    document.addEventListener('click', e => {
        if (!e.target.closest) return;
        const card = e.target.closest('.an-card.nb-new');
        if (card) opened('announce', [card.dataset.anId]);
    });
    document.addEventListener('fb:drawn', () => markRows());
    document.addEventListener('nm:drawn', () => markRows());           // Network Monitor: muling iginuhit ang cards
    if (window.jQuery) jQuery(document).on('draw.dt', () => setTimeout(markRows, 0));

    /* May bagong dating: ring + title (walang toast) */
    function announceNew(items) {
        if (seenMax === null) return;
        const fresh = items.filter(it => it.ts > seenMax && !it.read);
        if (!fresh.length) return;
        ring();
        startFlash(fresh.length > 1 ? fresh.length + ' new notifications' : (ICON[fresh[0].type] || [])[2] || 'New notification');
    }

    async function load() {
        if (busy) { again = true; return; }
        busy = true;
        try {
            const r = await fetch(API, { credentials: 'same-origin', cache: 'no-store' });
            if (!r.ok) return;
            const d = await r.json();
            if (!d.success) return;
            render(d);
            announceNew(d.items || []);
            const max = (d.items || []).reduce((m, it) => Math.max(m, it.ts), 0);
            seenMax = Math.max(seenMax || 0, max);
        } catch (_) { /* offline: susubok ulit */ }
        finally { busy = false; if (again) { again = false; load(); } }
    }

    async function markRead(body) {
        try {
            const r = await fetch(API, { method: 'POST', body, credentials: 'same-origin' });
            const d = await r.json();
            if (d.success) { render(d); tell({ t: 'reload' }); }
        } catch (_) { /* ok lang */ }
    }

    function openItem(id, link) {
        const b = new URLSearchParams(); b.append('action', 'read'); b.append('ids[]', id);
        markRead(b);
        try { bootstrap.Dropdown.getOrCreateInstance(bell).hide(); } catch (_) {}
        // Nasa page na ng record: ang page na ang magbubukas, walang reload (hal. purch_lmr.js)
        if (!document.dispatchEvent(new CustomEvent('itsm:open-link', { cancelable: true, detail: { url: link } }))) return;
        if (window.itsmNav) window.itsmNav.go(link); else location.href = link;
    }

    all.addEventListener('click', () => { const b = new URLSearchParams(); b.append('action', 'read'); b.append('all', '1'); markRead(b); });
    list.addEventListener('click', e => {
        const a = e.target.closest('.nb-item');
        if (!a || e.ctrlKey || e.metaKey || e.shiftKey) return;
        e.preventDefault();
        openItem(a.dataset.id, a.getAttribute('href'));
    });
    // Bukas ang dropdown: i-refresh ang "5m ago"
    bell.addEventListener('show.bs.dropdown', () => list.querySelectorAll('small[data-ts]').forEach(s => { s.textContent = ago(+s.dataset.ts); }));
    bell.addEventListener('click', () => { bell.classList.remove('is-pop'); void bell.offsetWidth; bell.classList.add('is-pop'); });
    bell.addEventListener('animationend', () => bell.classList.remove('is-pop', 'is-ring'));

    // ---- Realtime (hub): isang connection bawat browser + reserbang check ----
    const NAME = 'itsm-rt-' + location.pathname.replace(/[^/]*$/, '') + (wrap.dataset.uid || '');
    const bc = window.BroadcastChannel ? new BroadcastChannel(NAME) : null;
    const shared = !!(bc && navigator.locks && navigator.locks.request);
    let es = null, live = false;

    function tell(msg) { if (bc) bc.postMessage(msg); }
    function handle(msg) {
        if (msg.t === 'reload') { load(); return; }
        if (msg.t === 'ready') { live = true; load(); document.dispatchEvent(new CustomEvent('itsm:live', { detail: { resync: true } })); return; }
        if (msg.t === 'down') { live = false; return; }
        if (msg.t === 'new') { load(); return; }
        if (msg.t === 'live') document.dispatchEvent(new CustomEvent('itsm:live', { detail: msg.d || {} }));
    }
    function emit(msg) { handle(msg); if (shared) tell(msg); }
    function connect() {
        const url = wrap.dataset.rt;
        if (!url || !window.EventSource || es || (!shared && document.hidden)) return;
        es = new EventSource(url);
        es.addEventListener('ready', () => emit({ t: 'ready' }));        // (re)connect: habulin ang mga nakaligtaan
        es.addEventListener('new', () => emit({ t: 'new' }));
        es.addEventListener('removed', () => emit({ t: 'new' }));
        es.addEventListener('live', e => { let d = {}; try { d = JSON.parse(e.data); } catch (_) {} emit({ t: 'live', d }); });
        es.onerror = () => {
            emit({ t: 'down' });                       // kusang nagre-reconnect, maliban kung CLOSED
            if (es && es.readyState === EventSource.CLOSED) { es = null; setTimeout(connect, 15000); }
        };
    }
    if (bc) bc.onmessage = e => handle(e.data || {});
    setInterval(() => { if (!live) load(); }, POLL);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) { stopFlash(); load(); connectAny(); document.dispatchEvent(new CustomEvent('itsm:live', { detail: { wake: true } })); }
        else if (!shared && es) { es.close(); es = null; live = false; }   // lumang browser: iwas maubos ang connection
    });
    function connectAny() { if (!shared) connect(); }
    // Ang unang tab ang may hawak ng connection; kapag isinara, ang susunod na tab ang papalit
    if (shared) navigator.locks.request(NAME, () => new Promise(() => { connect(); })).catch(() => connect());
    else connect();

    // Lumipat ng page (page_nav.js): title, badge at "basa na"
    document.addEventListener('itsm:navload', () => { renderBadges(); setTitle(); markRows(); strip(); });

    // Binuksan ang ticket: nabasa na sa server, i-update ang bilang
    document.addEventListener('ticket:opened', load);

    setTitle();
    load();
})();
