/*
 * ============================================================================
 *  NOTIFICATION BELL - galaw (admin + user header)
 * ============================================================================
 *  ANO ITO : 1. Kinukuha ang notifications ng user (bilang + listahan).
 *            2. Realtime: kapag may bagong announcement, sinasabihan ng hub
 *               (topic "notify") -> kukunin ulit; may ring ng bell at toast
 *               ("New announcement: <title>", pindot = buksan).
 *               Reserba: check kada 60s (o pagbalik sa tab) kapag walang hub.
 *            3. Click sa notification = basa na + buksan ang announcement.
 *               "Mark all as read" = lahat.
 *  GAMIT   : <script src="../assets/js/notif_bell.js" defer></script>
 *            (shared/notifications/bell.php)
 *  DATA    : GET/POST index.php?ajax=notifications ; #nbWrap[data-rt]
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
        announcement:    ['nb-ico-ann', 'fa-solid fa-bullhorn'],
        ticket_new:      ['nb-ico-tk',  'fa-solid fa-ticket'],
        ticket_msg:      ['nb-ico-men', 'fa-solid fa-comment-dots'],
        ticket_activity: ['nb-ico-tk',  'fa-solid fa-arrows-rotate']
    };
    const LEAD = { announcement: 'New announcement: ', ticket_new: 'New ticket: ', ticket_msg: '', ticket_activity: '' };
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
        const n = d.unread || 0;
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

    // Toast para sa mga bagong dating (hindi sa unang load)
    function announceNew(items) {
        if (seenMax === null) return;
        const fresh = items.filter(it => it.ts > seenMax && !it.read).reverse();
        if (!fresh.length) return;
        ring();
        if (!window.showToast) return;
        if (fresh.length > 2) { window.showToast(fresh.length + ' new notifications. Click the bell to see them.', 'info'); return; }
        fresh.forEach(it => {
            const t = window.showToast(LEAD[it.type] !== undefined && LEAD[it.type] !== '' ? LEAD[it.type] + it.title : it.body + ': ' + it.title, 'info');
            if (t && t.addEventListener) {                 // pindot sa toast = buksan
                t.style.cursor = 'pointer';
                t.addEventListener('click', e => { if (!e.target.closest('button')) openItem(it.id, it.link); });
            }
        });
    }

    async function load() {
        if (busy) { again = true; return; }
        busy = true;
        try {
            const r = await fetch(API, { credentials: 'same-origin', cache: 'no-store' });
            if (!r.ok) return;
            const d = await r.json();
            if (!d.success) return;
            announceNew(d.items || []);
            render(d);
            const max = (d.items || []).reduce((m, it) => Math.max(m, it.ts), 0);
            seenMax = Math.max(seenMax || 0, max);
        } catch (_) { /* offline: susubok ulit */ }
        finally { busy = false; if (again) { again = false; load(); } }
    }

    async function markRead(body) {
        try {
            const r = await fetch(API, { method: 'POST', body, credentials: 'same-origin' });
            const d = await r.json();
            if (d.success) render(d);
        } catch (_) { /* ok lang */ }
    }

    function openItem(id, link) {
        const b = new URLSearchParams(); b.append('action', 'read'); b.append('ids[]', id);
        markRead(b);
        try { bootstrap.Dropdown.getOrCreateInstance(bell).hide(); } catch (_) {}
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

    // ---- Realtime (hub) + reserbang check ----
    let es = null, live = false;
    function connect() {
        const url = wrap.dataset.rt;
        if (!url || !window.EventSource) return;
        es = new EventSource(url);
        es.onopen = () => { live = true; };
        es.addEventListener('ready', () => { live = true; load(); });   // (re)connect: habulin ang mga nakaligtaan
        es.addEventListener('new', load);
        es.addEventListener('removed', load);
        es.onerror = () => { live = false; };          // kusang nagre-reconnect ang EventSource
    }
    setInterval(() => { if (!live && !document.hidden) load(); }, POLL);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) load(); });

    load();
    connect();
})();
