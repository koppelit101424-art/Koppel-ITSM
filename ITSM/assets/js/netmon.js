/*
 * ============================================================================
 *  NETWORK MONITOR - UPTIME BOARD (admin/netmon/board.php)
 * ============================================================================
 *  ANO ITO : Galaw ng Uptime Board:
 *              - Grid / compact list ng entry, naka-grupo (Branch, Server, ...),
 *                may filter (status chips, grupo, search) at KPI
 *              - Realtime: EventSource sa hub topic 'netmon' (event 'beat');
 *                kapag patay ang hub: refresh bawat 15 segundo
 *              - Detalye (parang Uptime Kuma): heartbeat bar, uptime 24h / 30d /
 *                1y, response chart (1h..30d), cert expiry, events, details,
 *                notes, login details (show / copy password = naitatala)
 *              - Add / Edit / Clone / Delete, Pause / Resume, Maintenance, Check now
 *  GAMIT   : <script src="../assets/js/netmon_chart.js"></script>
 *            <script src="../assets/js/netmon.js"></script>
 *  DATA    : window.NM_CFG = {rt, perms{create,edit,delete,reveal}, open}
 *            ?ajax=netmon_list | netmon_get | netmon_chart | netmon_save | netmon_clone |
 *                  netmon_delete | netmon_pause | netmon_maint | netmon_check | netmon_secret
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    'use strict';
    const $id = id => document.getElementById(id);
    if (!$id('nmPage') || !window.NmViz) return;
    const V = window.NmViz, esc = V.esc;
    const CFG = window.NM_CFG || {}, P = CFG.perms || {};
    const toast = (m, t) => (window.showToast ? window.showToast(m, t || 'success') : alert(m));

    const S = {
        mons: new Map(), service: { running: true }, keyReady: true, cats: [], types: {},
        filter: { status: '', cat: '', q: '' }, view: localStorage.getItem('nmView') || 'grid',
        detail: 0, range: localStorage.getItem('nmRange') || '24h', loaded: false,
    };

    /* ---------------- AJAX ---------------- */
    function get(ajax, q) {
        return fetch('?ajax=' + ajax + (q || ''), { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } })
            .then(r => r.json().catch(() => ({ success: false, message: 'Unexpected reply (HTTP ' + r.status + ').' })));
    }
    function post(ajax, data) {
        const fd = data instanceof FormData ? data : new FormData();
        if (!(data instanceof FormData)) Object.keys(data || {}).forEach(k => fd.append(k, data[k]));
        return fetch('?ajax=' + ajax, { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(r => r.json().catch(() => ({ success: false, message: 'Unexpected reply (HTTP ' + r.status + ').' })));
    }

    /* ---------------- Tulong ---------------- */
    // Status na ipinapakita: 'paused' | 3 (maint) | 0 | 1 | 2 | 'wait'
    function eff(m) {
        if (!m.active) return 'paused';
        if (m.maint_until) return 3;
        return m.status == null ? 'wait' : m.status;
    }
    const KEY = { 0: 'down', 1: 'up', 2: 'pending', 3: 'maint', paused: 'paused', wait: 'wait' };
    const LABEL = { 0: 'Down', 1: 'Up', 2: 'Pending', 3: 'Maintenance', paused: 'Paused', wait: 'Waiting' };
    const pctClass = p => (p == null ? 'is-none' : p >= 99.5 ? 'is-good' : p >= 95 ? 'is-warn' : 'is-bad');
    const pct = p => (p == null ? '—' : (p >= 99.995 && p < 100 ? '99.99' : p === 100 ? '100' : p.toFixed(2)) + '%');
    const typeIco = t => ({ ping: 'bi-reception-4', tcp: 'bi-plug', http: 'bi-globe2', keyword: 'bi-search', json: 'bi-braces', dns: 'bi-signpost-split', docker: 'bi-box-seam',
        service: 'bi-gear', websocket: 'bi-arrow-left-right', group: 'bi-collection', push: 'bi-box-arrow-in-down', manual: 'bi-hand-index', smtp: 'bi-envelope',
        snmp: 'bi-diagram-3', mqtt: 'bi-broadcast', redis: 'bi-database', sip: 'bi-telephone', steam: 'bi-controller', mysql: 'bi-database-check' }[t] || 'bi-activity');
    const URL_TYPES = ['http', 'keyword', 'json', 'websocket'];
    const CERT_TYPES = ['http', 'keyword', 'json', 'websocket', 'smtp'];
    /* Markdown na ligtas: escape muna lahat, saka **bold**, *italic*, `code`, [link](https://…), - listahan */
    function md(src) {
        const inline = t => esc(t)
            .replace(/`([^`]+)`/g, '<code>$1</code>')
            .replace(/\*\*([^*]+)\*\*/g, '<b>$1</b>')
            .replace(/(^|[^*])\*([^*\s][^*]*)\*/g, '$1<i>$2</i>')
            .replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g, '<a href="$2" target="_blank" rel="noopener noreferrer" data-no-nav>$1</a>');
        let out = '', list = false;
        String(src || '').split(/\r?\n/).forEach(line => {
            const li = line.match(/^\s*[-*]\s+(.*)$/);
            if (li) { if (!list) { out += '<ul>'; list = true; } out += '<li>' + inline(li[1]) + '</li>'; return; }
            if (list) { out += '</ul>'; list = false; }
            out += line.trim() === '' ? '<br>' : '<p>' + inline(line) + '</p>';
        });
        return out + (list ? '</ul>' : '');
    }
    const plain = t => String(t || '').replace(/[*`#>\[\]]|\(https?:[^)]*\)/g, '').replace(/\s+/g, ' ').trim();
    const groupName = id => { const g = id && S.mons.get(id); return g ? g.name : ''; };
    function matches(m) {
        const f = S.filter, e = eff(m);
        if (f.status !== '' && String(e) !== f.status && !(f.status === '2' && e === 'wait')) return false;
        if (f.cat && m.category !== f.cat) return false;
        if (f.q) {
            const hay = [m.name, m.target, m.host, m.location, m.provider, m.account_no, m.category, m.contact, m.description, groupName(m.parent_id), (m.tags || []).join(' ')].join(' ').toLowerCase();
            if (!f.q.split(/\s+/).every(w => hay.includes(w))) return false;
        }
        return true;
    }
    function copyText(t) {
        if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(t);
        return new Promise((ok, no) => {
            const ta = document.createElement('textarea');
            ta.value = t; ta.setAttribute('readonly', ''); ta.style.cssText = 'position:fixed;left:-9999px;top:0';
            (document.querySelector('.modal.show') || document.body).appendChild(ta);
            ta.select();
            try { document.execCommand('copy') ? ok() : no(new Error('Copy failed')); } catch (e) { no(e); }
            ta.remove();
        });
    }
    const b64utf8 = b => { try { return new TextDecoder().decode(Uint8Array.from(atob(b), c => c.charCodeAt(0))); } catch (e) { return atob(b); } };

    /* ================================================================== */
    /*  BOARD                                                              */
    /* ================================================================== */
    function cardHtml(m) {
        const e = eff(m), k = KEY[e];
        let line = '';
        if (e === 0) line = '<div class="nm-card-alert is-down"><i class="bi bi-exclamation-triangle-fill"></i><span>Down' + (m.last_change ? ' for <b data-since="' + esc(m.last_change) + '">' + V.fmtDur((Date.now() - V.toDate(m.last_change)) / 1000) + '</b>' : '') + ' · ' + esc(m.msg) + '</span></div>';
        else if (e === 2) line = '<div class="nm-card-alert is-pending"><i class="bi bi-hourglass-split"></i><span>Not answering, retrying… · ' + esc(m.msg) + '</span></div>';
        else if (e === 3) line = '<div class="nm-card-alert is-maint"><i class="bi bi-cone-striped"></i><span>Maintenance until ' + esc(V.fmtTime(m.maint_until, true)) + (m.maint_note ? ' · ' + esc(m.maint_note) : '') + '</span></div>';
        else if (e === 'paused') line = '<div class="nm-card-alert is-paused"><i class="bi bi-pause-circle"></i><span>Paused — not being checked</span></div>';
        else if (e === 'wait') line = '<div class="nm-card-alert is-paused"><i class="bi bi-clock"></i><span>Waiting for the first check…</span></div>';
        return '<article class="nm-card is-' + k + '" data-monitor-id="' + m.id + '" tabindex="0" role="button" aria-label="' + esc(m.name + ': ' + LABEL[e]) + '">'
            + '<header class="nm-card-head"><span class="nm-pulse is-' + k + '" aria-hidden="true"></span>'
            + '<div class="nm-card-name"><b title="' + esc(m.name) + '">' + esc(m.name) + '</b><small><i class="bi ' + typeIco(m.type) + '"></i>' + esc(m.target) + '</small></div>'
            + '<span class="nm-pct ' + pctClass(m.up24) + '" title="Uptime, last 24 hours">' + pct(m.up24) + '<small>24h</small></span></header>'
            + V.bar(m.beats, 36)
            + '<div class="nm-card-foot">'
            + '<div class="nm-spark-box">' + V.spark(m.beats, 120, 30) + '</div>'
            + '<dl class="nm-card-stats"><div><dt>Now</dt><dd>' + (e === 1 || e === 2 ? V.fmtMs(m.ping) : '—') + '</dd></div>'
            + '<div><dt>Avg 24h</dt><dd>' + V.fmtMs(m.avg24) + '</dd></div>'
            + '<div><dt>30 days</dt><dd class="' + pctClass(m.up30) + '">' + pct(m.up30) + '</dd></div></dl></div>'
            + line
            + '<footer class="nm-card-sub"><span data-ago="' + esc(m.last_check || '') + '">' + (m.last_check ? 'Checked ' + V.fmtAgo(m.last_check) : (m.active ? 'Not checked yet' : '')) + '</span>'
            + (m.location ? '<span class="text-truncate"><i class="bi bi-geo-alt"></i>' + esc(m.location) + '</span>' : '')
            + (m.provider ? '<span class="text-truncate"><i class="bi bi-router"></i>' + esc(m.provider) + '</span>' : '')
            + (m.type === 'group' ? '<span><i class="bi bi-collection"></i>' + kids(m.id) + ' monitor' + (kids(m.id) === 1 ? '' : 's') + '</span>' : '')
            + (m.parent_id && groupName(m.parent_id) ? '<span class="text-truncate" title="Monitor group"><i class="bi bi-collection"></i>' + esc(groupName(m.parent_id)) + '</span>' : '')
            + (m.n_logins ? '<span title="Saved logins"><i class="bi bi-key"></i>' + m.n_logins + '</span>' : '')
            + '</footer>'
            + (m.description ? '<p class="nm-card-desc" title="' + esc(plain(m.description)) + '">' + esc(plain(m.description)) + '</p>' : '')
            + '</article>';
    }
    const kids = id => { let n = 0; S.mons.forEach(x => { if (x.parent_id === id) n++; }); return n; };
    function rowHtml(m) {
        const e = eff(m), k = KEY[e];
        return '<div class="nm-row is-' + k + '" data-monitor-id="' + m.id + '" tabindex="0" role="button">'
            + '<span class="nm-pulse is-' + k + '" aria-hidden="true"></span>'
            + '<div class="nm-row-name"><b>' + esc(m.name) + '</b><small>' + esc(m.target) + '</small></div>'
            + '<span class="nm-badge is-' + k + '">' + LABEL[e] + '</span>'
            + '<div class="nm-row-bar">' + V.bar(m.beats, 50) + '</div>'
            + '<span class="nm-row-ms">' + (e === 1 || e === 2 ? V.fmtMs(m.ping) : '—') + '</span>'
            + '<span class="nm-pct ' + pctClass(m.up24) + '">' + pct(m.up24) + '<small>24h</small></span></div>';
    }
    function renderBoard() {
        const all = [...S.mons.values()];
        // KPI + chips
        const n = { 0: 0, 1: 0, 2: 0, 3: 0, paused: 0 };
        let u = 0, d = 0;
        all.forEach(m => {
            const e = eff(m);
            if (e === 'wait') n[2]++; else n[e]++;
            if (m.up24 != null && m.active) { u += m.up24; d++; }
        });
        document.querySelectorAll('#nmKpis [data-kpi]').forEach(b => {
            const k = b.dataset.kpi;
            b.textContent = k === 'up' ? n[1] : k === 'down' ? n[0] : k === 'pending' ? n[2] : k === 'maint' ? n[3] : k === 'paused' ? n.paused : (d ? (u / d).toFixed(2) + '%' : '—');
        });
        $id('nmKpis').querySelector('[data-kpi-filter="0"]').classList.toggle('has-down', n[0] > 0);
        document.querySelectorAll('#nmStatusChips [data-chip-n]').forEach(s => { const k = s.dataset.chipN; s.textContent = k === '' ? all.length : n[k] || 0; });
        // Grupo (select)
        const cats = [...new Set(all.map(m => m.category))].sort((a, b) => a.localeCompare(b));
        const sel = $id('nmCat');
        const want = ['<option value="">All groups</option>'].concat(cats.map(c => '<option value="' + esc(c) + '">' + esc(c) + '</option>')).join('');
        if (sel.dataset.sig !== want) { sel.innerHTML = want; sel.dataset.sig = want; sel.value = S.filter.cat; }

        const box = $id('nmGroups');
        if (!all.length) {
            box.innerHTML = '<div class="nm-empty"><div class="nm-empty-ico"><i class="bi bi-broadcast-pin"></i></div><h5>No monitors yet</h5>'
                + '<p>Add the public IP of each branch internet line, or the IP of a server, to start watching its uptime.</p>'
                + (P.create ? '<button type="button" class="btn btn-primary" data-nm-add><i class="bi bi-plus-lg me-1"></i>Add your first monitor</button>' : '') + '</div>';
            return;
        }
        const shown = all.filter(matches);
        if (!shown.length) { box.innerHTML = '<div class="nm-empty is-small"><i class="bi bi-funnel"></i> Nothing matches the filter.</div>'; return; }
        // Pagkakasunod: Down muna, Pending, Maint, Up, Paused; tapos pangalan
        const rank = m => ({ 0: 0, 2: 1, wait: 2, 3: 3, 1: 4, paused: 5 }[eff(m)]);
        const groups = new Map();
        shown.sort((a, b) => rank(a) - rank(b) || a.name.localeCompare(b.name)).forEach(m => {
            if (!groups.has(m.category)) groups.set(m.category, []);
            groups.get(m.category).push(m);
        });
        const order = [...groups.keys()].sort((a, b) => {
            const da = groups.get(a).some(m => eff(m) === 0), db = groups.get(b).some(m => eff(m) === 0);
            return (db - da) || a.localeCompare(b);
        });
        box.classList.toggle('is-list', S.view === 'list');
        box.innerHTML = order.map(c => {
            const list = groups.get(c), down = list.filter(m => eff(m) === 0).length;
            return '<section class="nm-group" data-group="' + esc(c) + '"><h6 class="nm-group-title"><span>' + esc(c) + '</span><small>' + list.length + '</small>'
                + (down ? '<em class="is-down">' + down + ' down</em>' : list.some(m => eff(m) === 1) ? '<em class="is-up">all good</em>' : '') + '</h6>'
                + '<div class="' + (S.view === 'list' ? 'nm-rows' : 'nm-grid') + '">' + list.map(S.view === 'list' ? rowHtml : cardHtml).join('') + '</div></section>';
        }).join('');
        document.dispatchEvent(new CustomEvent('nm:drawn'));     // notif_bell.js: tatak na NEW sa may Down / Up na hindi pa nababasa
    }
    let renderQueued = 0;
    const queueRender = () => { if (!renderQueued) renderQueued = requestAnimationFrame(() => { renderQueued = 0; renderBoard(); }); };

    function showService() {
        const w = $id('nmSvcWarn');
        w.classList.toggle('d-none', !!S.service.running || !S.loaded);
        const last = w.querySelector('[data-nm-last]');
        if (last) last.textContent = S.service.last ? 'Last seen ' + V.fmtAgo(S.service.last) + '.' : '';
        $id('nmKeyWarn').classList.toggle('d-none', S.keyReady || !P.edit);
    }

    function load(quiet) {
        return get('netmon_list').then(r => {
            if (!r.success) { if (!quiet) $id('nmGroups').innerHTML = '<div class="alert alert-danger">' + esc(r.message || 'Could not load.') + '</div>'; return; }
            S.mons = new Map(r.monitors.map(m => [m.id, m]));
            S.service = r.service || {}; S.keyReady = !!r.key_ready; S.cats = r.categories || []; S.types = r.types || {};
            if (S.detail && D && S.mons.has(S.detail)) { const f = S.mons.get(S.detail); ['manual_status', 'push_at', 'domain_expiry', 'domain_checked', 'domain_msg', 'cert_expiry'].forEach(k => { D[k] = f[k]; }); }
            S.loaded = true;
            showService();
            renderBoard();
            if (S.detail && S.mons.has(S.detail)) patchDetailLive();
        });
    }

    /* ---------------- Realtime ---------------- */
    let es = null, poll = 0;
    function setLive(state) {
        const el = $id('nmLive');
        el.dataset.state = state;
        el.querySelector('span').textContent = { on: 'Live', connecting: 'Connecting…', off: 'Auto-refresh', paused: 'Paused' }[state] || state;
        el.title = state === 'on' ? 'Updates arrive the moment each check finishes' : state === 'off' ? 'Realtime is unavailable; refreshing every 15 seconds' : '';
        clearInterval(poll);
        if (state === 'off') poll = setInterval(() => load(true), 15000);
    }
    function connect() {
        if (!CFG.rt || !window.EventSource) { setLive('off'); return; }
        if (es || document.hidden) return;
        es = new EventSource(CFG.rt);
        setLive('connecting');
        es.addEventListener('ready', () => { setLive('on'); load(true); });
        es.addEventListener('beat', e => { try { applyBeats(JSON.parse(e.data).b || []); } catch (_) {} });
        es.onerror = () => {
            if (es && es.readyState === EventSource.CLOSED) { es.close(); es = null; setLive('off'); setTimeout(connect, 20000); }
            else setLive('connecting');
        };
    }
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) { if (es) { es.close(); es = null; } setLive('paused'); }
        else { load(true); connect(); }
    });
    let reloadSoon = 0;
    function applyBeats(list) {
        let important = false;
        list.forEach(b => {
            const m = S.mons.get(b.id);
            if (!m) { important = true; return; }
            m.beats.push([b.s, b.p, b.t, b.m]);
            if (m.beats.length > 100) m.beats.splice(0, m.beats.length - 100);
            const prev = eff(m);
            m.status = b.s; m.ping = b.p; m.msg = b.m; m.last_check = b.t; m.next_check = b.n; m.check_req = false;
            if (b.i) {
                m.last_change = b.t; important = true;
                if (S.loaded && prev !== 'wait' && prev !== b.s && (b.s === 0 || (b.s === 1 && prev === 0))) {
                    toast((b.s === 0 ? '🔴 ' + m.name + ' is DOWN' : '🟢 ' + m.name + ' is back UP') + ' — ' + b.m, b.s === 0 ? 'danger' : 'success');
                }
            }
            if (S.detail === b.id) patchDetailLive(true);
        });
        S.service.running = true; showService();
        queueRender();
        if (important) { clearTimeout(reloadSoon); reloadSoon = setTimeout(() => load(true), 1500); }   // bagong uptime %
    }

    /* "Checked 12s ago" + tagal ng Down: bawat segundo */
    setInterval(() => {
        document.querySelectorAll('#nmPage [data-ago]').forEach(s => { if (s.dataset.ago) s.textContent = 'Checked ' + V.fmtAgo(s.dataset.ago); });
        document.querySelectorAll('#nmPage [data-since]').forEach(s => { s.textContent = V.fmtDur((Date.now() - V.toDate(s.dataset.since)) / 1000); });
        document.querySelectorAll('#nmPage [data-next]').forEach(s => {
            const sec = Math.round((V.toDate(s.dataset.next) - Date.now()) / 1000);
            s.textContent = sec > 0 ? 'in ' + V.fmtDur(sec) : 'now';
        });
    }, 1000);
    setInterval(() => load(true), 60000);      // uptime % / bagong entry ng iba

    /* ---------------- Filters ---------------- */
    $id('nmStatusChips').addEventListener('click', e => {
        const b = e.target.closest('[data-status]');
        if (!b) return;
        setStatus(b.dataset.status);
    });
    function setStatus(v) {
        S.filter.status = v;
        document.querySelectorAll('#nmStatusChips [data-status]').forEach(x => { const on = x.dataset.status === v; x.classList.toggle('active', on); x.setAttribute('aria-selected', on ? 'true' : 'false'); });
        renderBoard();
    }
    $id('nmKpis').addEventListener('click', e => { const b = e.target.closest('[data-kpi-filter]'); if (b) setStatus(S.filter.status === b.dataset.kpiFilter ? '' : b.dataset.kpiFilter); });
    $id('nmCat').addEventListener('change', e => { S.filter.cat = e.target.value; renderBoard(); });
    let qT = 0;
    $id('nmSearch').addEventListener('input', e => { clearTimeout(qT); qT = setTimeout(() => { S.filter.q = e.target.value.trim().toLowerCase(); renderBoard(); }, 120); });
    function setView(v) {
        S.view = v; localStorage.setItem('nmView', v);
        document.querySelectorAll('[data-view]').forEach(b => { const on = b.dataset.view === v; b.classList.toggle('active', on); b.setAttribute('aria-pressed', on ? 'true' : 'false'); });
        renderBoard();
    }
    document.querySelectorAll('[data-view]').forEach(b => b.addEventListener('click', () => setView(b.dataset.view)));
    setView(S.view);

    $id('nmGroups').addEventListener('click', e => {
        if (e.target.closest('[data-nm-add]')) { openForm(null); return; }
        const c = e.target.closest('[data-monitor-id]');
        if (c) openDetail(+c.dataset.monitorId);
    });
    $id('nmGroups').addEventListener('keydown', e => {
        const c = e.target.closest('[data-monitor-id]');
        if (c && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); openDetail(+c.dataset.monitorId); }
    });
    if ($id('nmAddBtn')) $id('nmAddBtn').addEventListener('click', () => openForm(null));

    /* Export (walang password) */
    $id('nmExport').addEventListener('click', () => {
        const cols = ['Name', 'Group', 'Type', 'Target', 'Status', 'Uptime 24h', 'Uptime 30d', 'Avg ms 24h', 'Location', 'ISP / provider', 'Account / circuit', 'Bandwidth', 'Contact', 'Tags', 'Logins saved'];
        const rows = [...S.mons.values()].filter(matches).map(m => [m.name, m.category, m.type_label, m.target, LABEL[eff(m)], m.up24 ?? '', m.up30 ?? '', m.avg24 ?? '',
            m.location, m.provider, m.account_no, m.bandwidth, m.contact, (m.tags || []).join(', '), m.n_logins]);
        const csv = [cols].concat(rows).map(r => r.map(v => { v = String(v == null ? '' : v); if (/^[=+\-@]/.test(v)) v = "'" + v; return '"' + v.replace(/"/g, '""') + '"'; }).join(',')).join('\r\n');
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob(['﻿' + csv], { type: 'text/csv' }));
        a.download = 'network_monitors_' + new Date().toISOString().slice(0, 10) + '.csv';
        document.body.appendChild(a); a.click(); a.remove();
        setTimeout(() => URL.revokeObjectURL(a.href), 2000);
    });

    /* ---------------- Backup file (export) ---------------- */
    const expModal = window.bootstrap ? bootstrap.Modal.getOrCreateInstance($id('nmExpModal')) : null;
    const expForm = $id('nmExpForm');
    $id('nmBackupBtn').addEventListener('click', () => {
        expForm.reset();
        $id('nmExpPwBox').classList.add('d-none');
        expForm.querySelector('[data-exp-err]').textContent = '';
        expForm.querySelector('[data-exp-all]').textContent = S.mons.size;
        expForm.querySelector('[data-exp-shown]').textContent = [...S.mons.values()].filter(matches).length;
        expModal && expModal.show();
    });
    $id('nmExpPw').addEventListener('change', e => { $id('nmExpPwBox').classList.toggle('d-none', !e.target.checked); if (e.target.checked) expForm.elements.passphrase.focus(); });
    expForm.addEventListener('submit', e => {
        e.preventDefault();
        const err = expForm.querySelector('[data-exp-err]');
        err.textContent = '';
        const withPw = $id('nmExpPw').checked, p1 = expForm.elements.passphrase.value, p2 = expForm.elements.passphrase2.value;
        if (withPw && p1.length < 8) { err.textContent = 'Use at least 8 characters.'; return; }
        if (withPw && p1 !== p2) { err.textContent = 'The two passphrases do not match.'; return; }
        const shown = (expForm.querySelector('[name=which]:checked') || {}).value === 'shown';
        const ids = shown ? [...S.mons.values()].filter(matches).map(m => m.id) : [];
        if (shown && !ids.length) { toast('Nothing is shown by the filter.', 'warning'); return; }
        const btn = $id('nmExpGo');
        btn.disabled = true;
        post('netmon_export', { ids: ids.join(','), secrets: withPw ? 1 : 0, passphrase: withPw ? p1 : '' }).then(r => {
            btn.disabled = false;
            if (!r.success) { toast(r.message || 'Could not export.', 'danger'); return; }
            const a = document.createElement('a');
            a.href = URL.createObjectURL(new Blob([JSON.stringify(r.file, null, 1)], { type: 'application/json' }));
            a.download = r.name;
            document.body.appendChild(a); a.click(); a.remove();
            setTimeout(() => URL.revokeObjectURL(a.href), 2000);
            expModal && expModal.hide();
            toast(r.file.count + ' monitor(s) exported' + (withPw ? ' with passwords. Keep the passphrase safe.' : '.'));
        }).catch(() => { btn.disabled = false; toast('Could not export.', 'danger'); });
    });

    /* ---------------- Import ---------------- */
    const impModal = window.bootstrap ? bootstrap.Modal.getOrCreateInstance($id('nmImpModal')) : null;
    const impForm = $id('nmImpForm');
    let impData = '', impT = 0;
    if ($id('nmImportBtn')) $id('nmImportBtn').addEventListener('click', () => {
        impForm.reset(); impData = '';
        $id('nmImpInfo').textContent = ''; $id('nmImpPreview').innerHTML = '';
        $id('nmImpPwBox').classList.add('d-none');
        $id('nmImpGo').disabled = true;
        $id('nmImpHint').textContent = 'Choose a file to see what will be imported.';
        impModal && impModal.show();
    });
    $id('nmImpFile').addEventListener('change', e => {
        const f = e.target.files[0];
        impData = ''; $id('nmImpPreview').innerHTML = ''; $id('nmImpGo').disabled = true;
        if (!f) return;
        if (f.size > 8 * 1048576) { $id('nmImpInfo').textContent = 'The file is too big (8 MB max).'; return; }
        f.text().then(t => {
            let j = null;
            try { j = JSON.parse(t); } catch (_) {}
            if (!j || j.format !== 'itsm-netmon') { $id('nmImpInfo').innerHTML = '<span class="text-danger">This is not a Network Monitor backup file.</span>'; return; }
            impData = t;
            $id('nmImpInfo').textContent = (j.count || (j.monitors || []).length) + ' monitor(s) · from ' + (j.from || 'unknown') + (j.exported_at ? ' · ' + V.fmtTime(j.exported_at, true) : '');
            $id('nmImpPwBox').classList.toggle('d-none', !j.secrets);
            preview();
        });
    });
    $id('nmImpPass').addEventListener('input', () => { clearTimeout(impT); impT = setTimeout(preview, 500); });
    $id('nmImpDup').addEventListener('change', preview);
    function impBody(apply) {
        return { data: impData, passphrase: $id('nmImpPass').value, dup: (impForm.querySelector('[name=dup]:checked') || {}).value || 'skip', apply: apply ? 1 : 0 };
    }
    function showRows(r) {
        const lab = { new: ['Add', 'is-up'], update: ['Update', 'is-maint'], skip: ['Skip', 'is-paused'], error: ['Error', 'is-down'] };
        const c = r.counts;
        $id('nmImpPreview').innerHTML = (r.note ? '<div class="nm-hint mb-2"><i class="bi bi-exclamation-triangle"></i>' + esc(r.note) + '</div>' : '')
            + (r.secrets_ok ? '<div class="nm-hint mb-2"><i class="bi bi-shield-check"></i>Passphrase OK: the passwords will be imported and saved encrypted with this server\'s key.</div>' : '')
            + '<div class="small mb-2"><b>' + c.new + '</b> to add · <b>' + c.update + '</b> to update · <b>' + c.skip + '</b> to skip' + (c.error ? ' · <b class="text-danger">' + c.error + ' with errors</b>' : '') + '</div>'
            + '<div class="table-responsive nm-imp-table"><table class="table table-sm align-middle mb-0"><thead><tr><th>Action</th><th>Name</th><th>Type</th><th>Target</th><th>Note</th></tr></thead><tbody>'
            + r.rows.map(x => '<tr><td><span class="nm-badge ' + lab[x.action][1] + '">' + lab[x.action][0] + '</span></td><td>' + esc(x.name) + '</td><td class="small">' + esc(x.type) + '</td><td class="small"><code>' + esc(x.target) + '</code></td><td class="small text-muted">' + esc(x.why || '') + '</td></tr>').join('')
            + '</tbody></table></div>';
    }
    function preview() {
        if (!impData) return;
        const err = impForm.querySelector('[data-imp-err]');
        err.textContent = '';
        $id('nmImpHint').textContent = 'Checking the file…';
        post('netmon_import', impBody(false)).then(r => {
            if (!r.success) {
                if (r.field === 'passphrase') err.textContent = r.message; else toast(r.message || 'Could not read the file.', 'danger');
                $id('nmImpGo').disabled = true; $id('nmImpHint').textContent = r.message || ''; return;
            }
            showRows(r);
            const n = r.counts.new + r.counts.update;
            $id('nmImpGo').disabled = !n;
            $id('nmImpGo').innerHTML = '<i class="bi bi-check2 me-1"></i>' + (n ? 'Import ' + n + ' monitor' + (n === 1 ? '' : 's') : 'Nothing to import');
            $id('nmImpHint').textContent = n ? 'Nothing is saved until you press Import.' : '';
        });
    }
    impForm.addEventListener('submit', e => {
        e.preventDefault();
        if (!impData) return;
        const btn = $id('nmImpGo');
        btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Importing…';
        post('netmon_import', impBody(true)).then(r => {
            if (!r.success) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-check2 me-1"></i>Import'; toast(r.message || 'Could not import.', 'danger'); return; }
            showRows(r);
            $id('nmImpHint').textContent = 'Done. The new monitors are checked in a moment.';
            btn.innerHTML = '<i class="bi bi-check2-all me-1"></i>Imported';
            toast('Import: ' + r.message, r.counts.error ? 'warning' : 'success');
            load(true);
        }).catch(() => { btn.disabled = false; btn.innerHTML = '<i class="bi bi-check2 me-1"></i>Import'; toast('Could not import. Check your connection.', 'danger'); });
    });

    /* Tooltip ng heartbeat bar */
    const tipEl = $id('nmTip');
    document.addEventListener('mouseover', e => {
        const t = e.target.closest && e.target.closest('#nmPage [data-tip]');
        if (!t) { tipEl.hidden = true; return; }
        tipEl.textContent = t.dataset.tip;
        tipEl.hidden = false;
        const r = t.getBoundingClientRect();
        tipEl.style.left = Math.max(6, Math.min(window.innerWidth - tipEl.offsetWidth - 6, r.left + r.width / 2 - tipEl.offsetWidth / 2)) + 'px';
        tipEl.style.top = (r.top - tipEl.offsetHeight - 8 < 0 ? r.bottom + 8 : r.top - tipEl.offsetHeight - 8) + 'px';
    });

    /* ================================================================== */
    /*  DETALYE                                                            */
    /* ================================================================== */
    let D = null;   // buong detalye (netmon_get)
    function setUrl(id) {
        const u = new URL(location.href);
        if (id) u.searchParams.set('monitor', id); else u.searchParams.delete('monitor');
        history.replaceState(history.state, '', u.toString());
    }
    function openDetail(id) {
        S.detail = id;
        setUrl(id);
        $id('nmBoard').classList.add('d-none');
        const box = $id('nmDetail');
        box.classList.remove('d-none');
        const m = S.mons.get(id);
        box.innerHTML = '<div class="nm-loading"><span class="spinner-border spinner-border-sm me-2"></span>Loading ' + esc(m ? m.name : '') + '…</div>';
        window.scrollTo({ top: 0 });
        return get('netmon_get', '&id=' + id).then(r => {
            if (S.detail !== id) return;
            if (!r.success) { box.innerHTML = '<div class="alert alert-danger">' + esc(r.message) + '</div><button class="btn btn-light" data-nm-back>Back</button>'; return; }
            D = r.monitor; D.can_reveal = r.can_reveal;
            if (S.mons.has(id)) Object.assign(S.mons.get(id), { beats: D.beats.slice(-100) });
            renderDetail();
        });
    }
    function closeDetail() {
        S.detail = 0; D = null; setUrl(0);
        $id('nmDetail').classList.add('d-none');
        $id('nmDetail').innerHTML = '';
        $id('nmBoard').classList.remove('d-none');
        renderBoard();
    }
    function infoRow(label, val, ico) {
        if (val == null || val === '') return '';
        return '<div class="nm-info-row"><dt><i class="bi ' + ico + '"></i>' + label + '</dt><dd>' + val + '</dd></div>';
    }
    function checkingText(m) {
        if (m.type === 'group') return 'Every ' + V.fmtDur(m.interval_s) + ' and right away when a member changes';
        if (m.type === 'manual') return 'Set by hand';
        const base = (m.type === 'push' ? 'Expects a push every ' : 'Every ') + V.fmtDur(m.interval_s) + ' · ' + m.retries + ' retr' + (m.retries === 1 ? 'y' : 'ies') + ' (every ' + V.fmtDur(m.retry_s) + ')'
            + (m.type === 'push' ? '' : ' · timeout ' + m.timeout_s + 's');
        const x = [];
        if (m.type === 'ping') x.push(m.ping_count + ' packet' + (m.ping_count === 1 ? '' : 's') + ' of ' + m.ping_size + ' bytes', m.ping_per_timeout + 's per ping');
        if (['http', 'keyword', 'json'].includes(m.type)) {
            x.push(esc(m.http_method) + ' · codes ' + esc(m.accepted_codes));
            if (m.max_redirects !== 10) x.push(m.max_redirects ? 'up to ' + m.max_redirects + ' redirects' : 'no redirects');
            if (m.http_headers) x.push('custom headers');
            if (m.auth_user) x.push('basic auth as ' + esc(m.auth_user));
        }
        if (m.ignore_tls && URL_TYPES.includes(m.type)) x.push('ignores certificate errors');
        if (m.type === 'keyword') x.push('keyword “' + esc(m.keyword) + '”' + (m.keyword_invert ? ' must NOT appear' : ''));
        if (m.type === 'json') x.push('<code>' + esc(m.json_path) + '</code> ' + esc(m.expect_op) + ' “' + esc(m.expect_value) + '”');
        if (m.type === 'dns') x.push(esc(m.dns_type) + ' record' + (m.dns_resolver ? ' via ' + esc(m.dns_resolver) : ''));
        if (m.type === 'snmp') x.push('OID <code>' + esc(m.snmp_oid) + '</code> · v' + esc(m.snmp_version));
        if (m.type === 'mysql') x.push(m.db_query ? '<code>' + esc(m.db_query) + '</code>' : 'SELECT 1');
        if (m.type === 'mqtt' && m.svc_name) x.push('topic ' + esc(m.svc_name));
        if (['dns', 'snmp', 'mqtt', 'mysql'].includes(m.type) && m.expect_op) x.push('expects ' + esc(m.expect_op) + ' “' + esc(m.expect_value) + '”');
        return base + (x.length ? ' · ' + x.join(' · ') : '');
    }
    /* Panel na pang-uri: Group (miyembro), Push (URL), Manual (pindutan) */
    function typePanel(m) {
        if (m.type === 'group') {
            const ch = D.children || [];
            return '<div class="nm-card nm-d-panel"><h6><i class="bi bi-collection me-2"></i>Monitors in this group <small class="text-muted">' + ch.length + '</small></h6>'
                + (ch.length ? '<div class="nm-kids">' + ch.map(c => { const ce = c.active ? (c.status == null ? 'wait' : c.status) : 'paused';
                    return '<button type="button" class="nm-kid is-' + KEY[ce] + '" data-open-mon="' + c.id + '"><span class="nm-pulse is-' + KEY[ce] + '"></span><b>' + esc(c.name) + '</b><small>' + LABEL[ce] + (c.msg && c.active ? ' · ' + esc(c.msg) : '') + '</small></button>'; }).join('') + '</div>'
                              : '<p class="text-muted small mb-0">No monitors yet. Edit a monitor and choose this group under <b>Monitor group</b>.</p>') + '</div>';
        }
        if (m.type === 'push') {
            const url = m.push_url || '';
            return '<div class="nm-card nm-d-panel"><h6><i class="bi bi-box-arrow-in-down me-2"></i>Push URL</h6>'
                + '<p class="small text-muted mb-2">Have the branch device, server or script open this address at least every ' + V.fmtDur(m.interval_s) + '. If nothing arrives in time, it turns Down. Add <code>&amp;status=down&amp;msg=…</code> to report a problem, or <code>&amp;ping=</code> for a response time.</p>'
                + '<div class="nm-push-url"><code data-push-url>' + esc(url) + '</code><button type="button" class="btn btn-sm btn-outline-secondary" data-copy-push title="Copy"><i class="bi bi-copy"></i></button>'
                + (P.edit ? '<button type="button" class="btn btn-sm btn-outline-danger" data-act="push-token" title="Make a new URL (the old one stops working)"><i class="bi bi-arrow-repeat"></i></button>' : '') + '</div>'
                + '<div class="small mt-2 text-muted">Example (Linux cron, every minute): <code>* * * * * curl -fsS -m 10 "' + esc(url) + '&amp;msg=OK" &gt;/dev/null</code></div>'
                + '<div class="small mt-1">' + (m.push_at ? 'Last push: <b>' + esc(V.fmtAgo(m.push_at)) + '</b>' : '<span class="text-muted">No push received yet.</span>') + '</div></div>';
        }
        if (m.type === 'manual') {
            const cur = m.manual_status;
            const b = (v, label, cls, ico) => '<button type="button" class="btn btn-sm ' + (cur === v ? 'btn-' + cls : 'btn-outline-' + cls) + '" data-act="manual" data-v="' + v + '"' + (P.edit ? '' : ' disabled') + '><i class="bi ' + ico + ' me-1"></i>' + label + '</button>';
            return '<div class="nm-card nm-d-panel"><h6><i class="bi bi-hand-index me-2"></i>Manual status</h6><p class="small text-muted mb-2">This monitor is not checked automatically. Set its status by hand.</p>'
                + '<div class="d-flex gap-2 flex-wrap">' + b(1, 'Up', 'success', 'bi-arrow-up') + b(0, 'Down', 'danger', 'bi-arrow-down') + b(3, 'Maintenance', 'info', 'bi-cone-striped') + '</div></div>';
        }
        return '';
    }
    function renderDetail() {
        const m = Object.assign({}, D, S.mons.get(D.id) || {}), e = eff(m), k = KEY[e];
        const cert = m.cert_expiry ? Math.floor((V.toDate(m.cert_expiry) - Date.now()) / 86400000) : null;
        const dom = m.domain_expiry ? Math.floor((V.toDate(m.domain_expiry) - Date.now()) / 86400000) : null;
        const dateY = t => esc(V.fmtTime(t, true).replace(/,.*$/, '') + ', ' + V.toDate(t).getFullYear());
        const actions = '<div class="nm-actions">'
            + '<button class="btn btn-sm btn-outline-primary" data-act="check"' + (m.active ? '' : ' disabled') + '><i class="bi bi-arrow-repeat me-1"></i>Check now</button>'
            + (P.edit ? (m.active ? '<button class="btn btn-sm btn-outline-secondary" data-act="pause"><i class="bi bi-pause-fill me-1"></i>Pause</button>'
                                  : '<button class="btn btn-sm btn-success" data-act="resume"><i class="bi bi-play-fill me-1"></i>Resume</button>')
                      + (m.maint_until ? '<button class="btn btn-sm btn-outline-secondary" data-act="maint-end"><i class="bi bi-cone-striped me-1"></i>End maintenance</button>'
                                       : '<button class="btn btn-sm btn-outline-secondary" data-act="maint"><i class="bi bi-cone-striped me-1"></i>Maintenance</button>')
                      + '<button class="btn btn-sm btn-primary" data-act="edit"><i class="bi bi-pencil me-1"></i>Edit</button>' : '')
            + (P.create || P.delete ? '<div class="dropdown"><button class="btn btn-sm btn-light" data-bs-toggle="dropdown" aria-label="More"><i class="bi bi-three-dots"></i></button><ul class="dropdown-menu dropdown-menu-end">'
                + (P.create ? '<li><button class="dropdown-item" data-act="clone"><i class="bi bi-copy me-2"></i>Clone</button></li>' : '')
                + (P.delete ? '<li><button class="dropdown-item text-danger" data-act="delete"><i class="bi bi-trash me-2"></i>Delete</button></li>' : '') + '</ul></div>' : '')
            + '</div>';

        const stat = (label, val, sub, cls) => '<div class="nm-stat ' + (cls || '') + '"><small>' + label + '</small><b>' + val + '</b>' + (sub ? '<span>' + sub + '</span>' : '') + '</div>';
        const stats = stat('Response', e === 1 || e === 2 ? V.fmtMs(m.ping) : '—', 'Current', '')
            + stat('Avg. response', V.fmtMs(m.avg24), '24 hours')
            + stat('Uptime', pct(m.up24), '24 hours', pctClass(m.up24))
            + stat('Uptime', pct(m.up30), '30 days', pctClass(m.up30))
            + stat('Uptime', pct(m.up365), '1 year', pctClass(m.up365))
            + (CERT_TYPES.includes(m.type) && (m.cert_expiry || /^(https|wss):/i.test(m.url) || (m.type === 'smtp' && m.port === 465))
                ? stat('Cert expiry', cert == null ? '—' : cert + ' days', m.cert_expiry ? dateY(m.cert_expiry) : 'Not read yet', cert != null && cert < Math.min(m.cert_days || 14, 14) ? 'is-bad' : cert != null && cert < 30 ? 'is-warn' : '')
                : stat(m.type === 'push' ? 'Push due' : 'Next check', m.active && !m.maint_until && m.next_check ? '<span data-next="' + esc(m.next_check) + '">…</span>' : '—', (m.type === 'push' ? 'expected every ' : 'every ') + V.fmtDur(m.interval_s)))
            + (m.domain_notify ? stat('Domain expiry', dom == null ? '—' : dom + ' days', m.domain_expiry ? esc(m.domain_name || '') + ' · ' + dateY(m.domain_expiry) : esc(m.domain_msg || (m.domain_name ? 'Not read yet' : 'Not a domain name')), dom != null && dom < 14 ? 'is-bad' : dom != null && dom < (m.domain_days || 30) ? 'is-warn' : '') : '');

        const ranges = ['1h', '3h', '6h', '24h', '7d', '30d'];
        const logins = (D.logins || []).map(l => '<div class="nm-login" data-sid="' + l.id + '">'
            + '<div class="nm-login-head"><b><i class="bi bi-person-badge me-1"></i>' + esc(l.label || 'Login') + '</b>'
            + (l.url ? '<a href="' + esc(/^https?:\/\//i.test(l.url) ? l.url : 'http://' + l.url) + '" target="_blank" rel="noopener noreferrer" data-no-nav class="small"><i class="bi bi-box-arrow-up-right me-1"></i>Open</a>' : '') + '</div>'
            + '<div class="nm-login-field"><span>Username</span><code>' + (l.username ? esc(l.username) : '<i class="text-muted">none</i>') + '</code>'
            + (l.username ? '<button class="btn btn-sm btn-link" data-copy-user="' + esc(l.username) + '" title="Copy username"><i class="bi bi-copy"></i></button>' : '') + '</div>'
            + '<div class="nm-login-field"><span>Password</span>' + (l.has_pw
                ? '<code class="nm-pw" data-pw>••••••••</code>' + (D.can_reveal ? '<button class="btn btn-sm btn-link" data-pw-show title="Show"><i class="bi bi-eye"></i></button><button class="btn btn-sm btn-link" data-pw-copy title="Copy password"><i class="bi bi-copy"></i></button>' : '<small class="text-muted ms-1">no permission to view</small>')
                : '<code><i class="text-muted">none saved</i></code>') + '</div>'
            + (l.url ? '<div class="nm-login-field"><span>Address</span><code class="text-truncate">' + esc(l.url) + '</code></div>' : '')
            + (l.note ? '<p class="nm-login-note">' + esc(l.note) + '</p>' : '') + '</div>').join('');

        const events = (D.events || []).map(ev => {
            const st = V.STATUS[ev.status] || V.STATUS[0];
            return '<tr><td><span class="nm-badge is-' + st.key + '">' + st.label + '</span></td><td class="text-nowrap">' + esc(V.fmtTime(ev.at, true)) + '</td><td>' + esc(ev.msg) + '</td></tr>';
        }).join('');

        $id('nmDetail').innerHTML =
            '<div class="nm-d-top"><button type="button" class="btn btn-sm btn-light" data-nm-back><i class="bi bi-arrow-left me-1"></i>All monitors</button>'
            + '<span class="nm-crumb">' + esc(m.category) + '</span></div>'
            + '<div class="nm-d-head is-' + k + '">'
            + '<div class="nm-d-title"><span class="nm-pulse is-' + k + ' is-big" aria-hidden="true"></span><div>'
            + '<h4>' + esc(m.name) + ' <span class="nm-badge is-' + k + '" data-d-badge>' + LABEL[e] + '</span></h4>'
            + '<div class="nm-d-sub"><span><i class="bi ' + typeIco(m.type) + '"></i>' + esc(m.type_label) + '</span>'
            + (/^https?:\/\//i.test(m.url || '') && URL_TYPES.includes(m.type) ? '<a href="' + esc(m.url) + '" target="_blank" rel="noopener noreferrer" data-no-nav>' + esc(m.url) + '</a>' : ['group', 'push', 'manual'].includes(m.type) ? '' : '<code>' + esc(m.target) + '</code>')
            + (m.parent_id && D.parent_name ? '<a href="?page=netmon/board&monitor=' + m.parent_id + '" data-open-mon="' + m.parent_id + '" class="nm-tag"><i class="bi bi-collection me-1"></i>' + esc(D.parent_name) + '</a>' : '')
            + (m.upside_down ? '<span class="nm-tag is-warn">Upside down</span>' : '') + (m.notify ? '' : '<span class="nm-tag">Alerts off</span>')
            + (m.tags || []).map(t => '<span class="nm-tag">' + esc(t) + '</span>').join('') + '</div></div></div>'
            + actions + '</div>'
            + (e === 3 ? '<div class="nm-d-banner is-maint"><i class="bi bi-cone-striped"></i>Under maintenance until <b>' + esc(V.fmtTime(m.maint_until, true)) + '</b>' + (m.maint_note ? ' · ' + esc(m.maint_note) : '') + '</div>' : '')
            + (e === 'paused' ? '<div class="nm-d-banner is-paused"><i class="bi bi-pause-circle"></i>Paused. Press <b>Resume</b> to start checking again.</div>' : '')
            + typePanel(m)
            + (m.description ? '<div class="nm-card nm-d-desc">' + md(m.description) + '</div>' : '')
            + '<div class="nm-card nm-d-beat"><div class="nm-d-beat-head"><b>Heartbeat</b><span class="small text-muted" data-d-msg>' + esc(m.msg || '') + '</span>'
            + '<span class="ms-auto small text-muted" data-ago="' + esc(m.last_check || '') + '">' + (m.last_check ? 'Checked ' + V.fmtAgo(m.last_check) : '') + '</span></div>'
            + '<div data-d-bar>' + V.bar(S.mons.get(D.id) ? S.mons.get(D.id).beats : D.beats, 100) + '</div>'
            + '<div class="nm-d-beat-legend"><span><i class="nm-dot is-up"></i>Up</span><span><i class="nm-dot is-pending"></i>Pending</span><span><i class="nm-dot is-down"></i>Down</span><span><i class="nm-dot is-maint"></i>Maintenance</span></div></div>'
            + '<div class="nm-stats" data-d-stats>' + stats + '</div>'
            + '<div class="nm-card nm-d-chart"><div class="nm-d-chart-head"><b>Response time</b><div class="nm-ranges" role="tablist" aria-label="Range">'
            + ranges.map(r => '<button type="button" role="tab" class="' + (r === S.range ? 'active' : '') + '" aria-selected="' + (r === S.range) + '" data-range="' + r + '">' + r + '</button>').join('')
            + '</div></div><div id="nmChart" class="nm-chart-box"><div class="nm-loading small">Loading chart…</div></div></div>'
            + '<div class="nm-d-cols">'
            + '<div class="nm-card nm-d-info"><h6><i class="bi bi-info-circle me-2"></i>Details</h6><dl class="nm-info">'
            + infoRow('Group', esc(m.category), 'bi-collection')
            + infoRow('Location', esc(m.location), 'bi-geo-alt')
            + infoRow('ISP / provider', esc(m.provider), 'bi-router')
            + infoRow('Account / circuit', esc(m.account_no), 'bi-hash')
            + infoRow('Plan / bandwidth', esc(m.bandwidth), 'bi-speedometer2')
            + infoRow('Contact', esc(m.contact), 'bi-telephone')
            + infoRow('Checking', checkingText(m), 'bi-sliders')
            + infoRow('Alerts', m.notify ? 'Down / Up' + (m.resend_every ? ' · again every ' + m.resend_every + ' Down checks' : '')
                      + (CERT_TYPES.includes(m.type) && m.cert_notify ? ' · certificate ' + m.cert_days + ' days before' : '')
                      + (m.domain_notify ? ' · domain ' + m.domain_days + ' days before' : '') : 'Off', 'bi-bell')
            + infoRow('Added', esc(V.fmtTime(m.created_at, true)) + (D.created_by ? ' by ' + esc(D.created_by) : ''), 'bi-calendar-plus')
            + (m.updated_at ? infoRow('Last edited', esc(V.fmtTime(m.updated_at, true)) + (D.updated_by ? ' by ' + esc(D.updated_by) : ''), 'bi-pencil') : '')
            + '</dl>'
            + '<h6 class="mt-3"><i class="bi bi-journal-text me-2"></i>Notes &amp; information</h6>'
            + (D.notes ? '<div class="nm-notes">' + esc(D.notes) + '</div>' : '<p class="text-muted small mb-0">No notes yet.' + (P.edit ? ' Use <b>Edit</b> to add equipment, gateway, how to reboot, who to call…' : '') + '</p>')
            + '</div>'
            + '<div class="nm-card nm-d-logins"><h6><i class="bi bi-shield-lock me-2"></i>Login details</h6>'
            + (logins || '<p class="text-muted small mb-0">No logins saved.' + (P.edit ? ' Use <b>Edit → Login details</b> to keep the router, WinBox, server or ISP portal logins here.' : '') + '</p>')
            + '</div></div>'
            + '<div class="nm-card nm-d-events"><div class="d-flex align-items-center mb-2"><h6 class="mb-0"><i class="bi bi-exclamation-diamond me-2"></i>Important events</h6>'
            + '<a class="ms-auto small" href="?page=netmon/incidents&monitor=' + m.id + '">See all incidents</a></div>'
            + (events ? '<div class="table-responsive"><table class="table table-sm align-middle mb-0 nm-ev-table"><thead><tr><th>Status</th><th>When</th><th>Message</th></tr></thead><tbody>' + events + '</tbody></table></div>'
                      : '<p class="text-muted small mb-0">No status changes yet.</p>')
            + '</div>';
        loadChart();
    }
    /* Bagong beat habang bukas ang detalye: header, bar, stats */
    let chartT = 0;
    function patchDetailLive(fromBeat) {
        if (!D || !S.mons.has(D.id)) return;
        const m = Object.assign({}, D, S.mons.get(D.id));
        const box = $id('nmDetail');
        const head = box.querySelector('.nm-d-head');
        if (!head) return;
        const k = KEY[eff(m)];
        if (!head.classList.contains('is-' + k)) { Object.assign(D, S.mons.get(D.id)); renderDetail(); return; }
        const bar = box.querySelector('[data-d-bar]');
        if (bar) bar.innerHTML = V.bar(m.beats, 100);
        const msg = box.querySelector('[data-d-msg]');
        if (msg) msg.textContent = m.msg || '';
        const ago = box.querySelector('.nm-d-beat [data-ago]');
        if (ago) ago.dataset.ago = m.last_check || '';
        const stats = box.querySelector('[data-d-stats]');
        if (stats) {
            const first = stats.querySelector('.nm-stat b');
            if (first) first.textContent = eff(m) === 1 || eff(m) === 2 ? V.fmtMs(m.ping) : '—';
            const nx = stats.querySelector('[data-next]');
            if (nx && m.next_check) nx.dataset.next = m.next_check;
        }
        if (!fromBeat) {
            ['up24', 'up30', 'up365', 'avg24'].forEach(f => { D[f] = m[f]; });
        }
        if (fromBeat && ['1h', '3h', '6h', '24h'].includes(S.range)) { clearTimeout(chartT); chartT = setTimeout(loadChart, 800); }
    }
    function loadChart() {
        const el = $id('nmChart');
        if (!el || !D) return;
        const id = D.id;
        get('netmon_chart', '&id=' + id + '&range=' + S.range).then(r => {
            if (!D || D.id !== id || !$id('nmChart')) return;
            if (!r.success) { el.innerHTML = '<div class="nm-chart-empty">' + esc(r.message || 'Could not load the chart.') + '</div>'; return; }
            V.chart(el, r, { height: 240 });
        });
    }
    window.addEventListener('resize', () => { clearTimeout(chartT); chartT = setTimeout(() => { if (D) loadChart(); }, 300); });

    $id('nmDetail').addEventListener('click', e => {
        const t = e.target;
        if (t.closest('[data-nm-back]')) { closeDetail(); return; }
        const rg = t.closest('[data-range]');
        if (rg) {
            S.range = rg.dataset.range; localStorage.setItem('nmRange', S.range);
            rg.parentNode.querySelectorAll('[data-range]').forEach(b => { const on = b === rg; b.classList.toggle('active', on); b.setAttribute('aria-selected', on ? 'true' : 'false'); });
            loadChart();
            return;
        }
        const om = t.closest('[data-open-mon]');
        if (om) { e.preventDefault(); openDetail(+om.dataset.openMon); return; }
        if (t.closest('[data-copy-push]')) { const u = $id('nmDetail').querySelector('[data-push-url]'); copyText(u ? u.textContent : '').then(() => toast('Push URL copied.')).catch(() => toast('Could not copy.', 'danger')); return; }
        const cu = t.closest('[data-copy-user]');
        if (cu) { copyText(cu.dataset.copyUser).then(() => toast('Username copied.')).catch(() => toast('Could not copy.', 'danger')); return; }
        const pw = t.closest('[data-pw-show],[data-pw-copy]');
        if (pw) { secret(pw); return; }
        const a = t.closest('[data-act]');
        if (a && D) action(a.dataset.act, a);
    });

    function secret(btn) {
        const box = btn.closest('[data-sid]'), code = box.querySelector('[data-pw]');
        const copy = btn.hasAttribute('data-pw-copy');
        if (!copy && code.dataset.shown) { code.textContent = '••••••••'; delete code.dataset.shown; btn.innerHTML = '<i class="bi bi-eye"></i>'; return; }
        btn.disabled = true;
        get('netmon_secret', '&sid=' + box.dataset.sid + '&purpose=' + (copy ? 'copy' : 'view')).then(r => {
            btn.disabled = false;
            if (!r.success) { toast(r.message || 'Could not read the password.', 'danger'); return; }
            const val = b64utf8(r.b64);
            if (copy) { copyText(val).then(() => toast('Password copied.')).catch(() => toast('Could not copy.', 'danger')); return; }
            code.textContent = val; code.dataset.shown = '1'; btn.innerHTML = '<i class="bi bi-eye-slash"></i>';
            setTimeout(() => { if (code.dataset.shown) { code.textContent = '••••••••'; delete code.dataset.shown; btn.innerHTML = '<i class="bi bi-eye"></i>'; } }, 30000);
        }).catch(() => { btn.disabled = false; toast('Could not read the password.', 'danger'); });
    }

    function confirmDo(opts, go) {
        if (window.itsmConfirm) return window.itsmConfirm(Object.assign({ onConfirm: go }, opts));
        if (confirm(opts.message || opts.title)) go();
    }
    function action(act, btn) {
        const id = D.id, name = D.name;
        const done = r => { if (!r.success) { toast(r.message || 'Something went wrong.', 'danger'); return null; } toast(r.message || 'Done.'); return r; };
        if (act === 'check') {
            btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Checking…';
            post('netmon_check', { id }).then(r => {
                if (!r.success) toast(r.message, 'danger'); else if (!r.running) toast(r.message, 'warning');
                setTimeout(() => { if (btn.isConnected) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-arrow-repeat me-1"></i>Check now'; } }, r.running ? 2500 : 500);
                if (!es) setTimeout(() => load(true), 2500);
            });
        } else if (act === 'pause' || act === 'resume') {
            post('netmon_pause', { id, active: act === 'resume' ? 1 : 0 }).then(r => { if (done(r)) load(true).then(() => openDetail(id)); });
        } else if (act === 'maint') {
            openMaint(id);
        } else if (act === 'maint-end') {
            post('netmon_maint', { id, clear: 1 }).then(r => { if (done(r)) load(true).then(() => openDetail(id)); });
        } else if (act === 'manual') {
            post('netmon_manual', { id, status: btn.dataset.v }).then(r => { if (done(r)) { D.manual_status = +btn.dataset.v; load(true).then(() => openDetail(id)); } });
        } else if (act === 'push-token') {
            confirmDo({ title: 'Make a new push URL?', message: 'The current URL stops working right away. Update every device or script that calls it.', confirmText: 'Make new URL', variant: 'danger' },
                () => post('netmon_push_token', { id }).then(r => { if (done(r)) load(true).then(() => openDetail(id)); }));
        } else if (act === 'edit') {
            openForm(D);
        } else if (act === 'clone') {
            post('netmon_clone', { id }).then(r => { if (done(r)) load(true).then(() => openDetail(r.id)); });
        } else if (act === 'delete') {
            confirmDo({ title: 'Delete ' + name + '?', message: 'This removes the entry, its saved logins and all of its uptime history. This cannot be undone.', confirmText: 'Delete', variant: 'danger' },
                () => post('netmon_delete', { id }).then(r => { if (done(r)) { S.mons.delete(id); closeDetail(); } }));
        }
    }

    /* ================================================================== */
    /*  MAINTENANCE                                                        */
    /* ================================================================== */
    const maintModal = window.bootstrap ? bootstrap.Modal.getOrCreateInstance($id('nmMaintModal')) : null;
    let maintId = 0;
    function openMaint(id) {
        maintId = id;
        const f = $id('nmMaintForm');
        f.reset();
        $id('nmMaintUntil').classList.add('d-none');
        const d = new Date(Date.now() + 3600000);
        $id('nmMaintUntil').value = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0') + 'T' + String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
        maintModal && maintModal.show();
    }
    $id('nmMaintForm').addEventListener('change', e => { if (e.target.name === 'minutes') $id('nmMaintUntil').classList.toggle('d-none', e.target.value !== 'custom'); });
    $id('nmMaintForm').addEventListener('submit', e => {
        e.preventDefault();
        const f = e.target, fd = new FormData();
        fd.append('id', maintId);
        const mv = (f.querySelector('[name=minutes]:checked') || {}).value;
        if (mv === 'custom') fd.append('until', f.elements.until.value.replace('T', ' ') + ':00'); else fd.append('minutes', mv || 60);
        fd.append('note', f.elements.note.value);
        post('netmon_maint', fd).then(r => {
            if (!r.success) { toast(r.message, 'danger'); return; }
            maintModal && maintModal.hide();
            toast(r.message);
            load(true).then(() => openDetail(maintId));
        });
    });

    /* ================================================================== */
    /*  ADD / EDIT                                                         */
    /* ================================================================== */
    const formEl = $id('nmForm');
    const formModal = window.bootstrap ? bootstrap.Modal.getOrCreateInstance($id('nmFormModal')) : null;
    const HINT = {
        ping: 'Is the IP reachable? Best for branch internet lines and routers.', tcp: 'Is a service port open? (e.g. 3389, 22, 8291)',
        http: 'Does a web page answer with a good status code?', keyword: 'Does the page contain (or not contain) a word?',
        json: 'Read a value from a JSON reply (API) and compare it.', dns: 'Does a DNS name resolve (and to the right value)?',
        docker: 'Is a Docker / Podman container running on THIS server?', service: 'Is a systemd service active on THIS server?',
        websocket: 'Does the server accept a WebSocket upgrade (101)?', group: 'Combines other monitors: Down when any member is Down.',
        push: 'Passive: the device or script calls a URL. Down when the calls stop.', manual: 'No checks: you set Up / Down by hand.',
        smtp: 'Does the mail server answer (EHLO)?', snmp: 'Read an SNMP value from a switch, router or UPS.', mqtt: 'Can it connect to the MQTT broker (and read a topic)?',
        redis: 'Does Redis answer PING?', sip: 'Does the SIP server / PBX answer OPTIONS?', steam: 'Does the game server answer (A2S_INFO)?',
        mysql: 'Can it log in to MySQL / MariaDB and run a query?',
    };
    const DEF_PORT = { dns: 53, smtp: 25, snmp: 161, mqtt: 1883, redis: 6379, sip: 5060, steam: 27015, mysql: 3306 };
    let formMon = null;     // entry na ine-edit (para sa push URL / password)
    function syncType() {
        const t = getType();
        formEl.querySelectorAll('[data-for]').forEach(x => x.classList.toggle('d-none', !x.dataset.for.split(' ').includes(t)));
        $id('nmTypeHint').textContent = COMMON.includes(t) ? '' : HINT[t] || '';
        $id('nmHostLbl').textContent = t === 'dns' ? 'Domain name to resolve' : 'IP address or host name';
        $id('nmHost').placeholder = t === 'dns' ? 'e.g. mail.koppel.ph' : 'e.g. 112.198.10.25 or 192.168.10.1';
        $id('nmSvcLbl').textContent = t === 'docker' ? 'Container name or ID' : t === 'mqtt' ? 'Topic (optional)' : 'Service name (systemd)';
        $id('nmSvc').placeholder = t === 'docker' ? 'e.g. uptime-kuma' : t === 'mqtt' ? 'e.g. sensors/door1 (blank = connect only)' : 'e.g. httpd, mariadb, sshd';
        $id('nmPort').placeholder = DEF_PORT[t] ? String(DEF_PORT[t]) : '443';
        $id('nmAuthClrBox').classList.toggle('d-none', !(formMon && formMon.has_auth_pass));
        $id('nmAuthP').placeholder = formMon && formMon.has_auth_pass ? 'Saved • leave blank to keep' : '';
        $id('nmPushBox').innerHTML = formMon && formMon.type === 'push' && formMon.push_url
            ? '<code>' + esc(formMon.push_url) + '</code>' : '<span class="text-muted small">The push URL is made when you save. You will see it on the details page.</span>';
    }
    formEl.addEventListener('change', e => { if (e.target.name === 'mtype' && e.target.value) setType(e.target.value); });
    /* ---------- Monitor type: grid ng karaniwan + "More" na listahan sa loob ng modal ---------- */
    const COMMON = ['ping', 'tcp', 'http', 'keyword', 'dns'];
    const TYPE_LABEL = {};
    Object.values(CFG.typeGroups || {}).forEach(g => Object.assign(TYPE_LABEL, g));
    const moreRadio = $id('nmTypeMore');
    const moreBody = formEl.querySelector('[data-more-body]');
    function getType() { const r = formEl.querySelector('[name=mtype]:checked'); return r && r.value ? r.value : 'ping'; }
    function setType(t) {
        if (COMMON.includes(t)) {
            formEl.querySelector('[name=mtype][value="' + t + '"]').checked = true;
            moreRadio.value = '';
            moreBody.innerHTML = '<i class="bi bi-grid-3x3-gap"></i><b>More types</b><small>Group, Push, JSON, SNMP, MySQL…</small>';
        } else {
            moreRadio.value = t; moreRadio.checked = true;
            moreBody.innerHTML = '<i class="bi ' + typeIco(t) + '"></i><b>' + esc(TYPE_LABEL[t] || t) + '</b><small class="nm-type-change"><i class="bi bi-arrow-left-right"></i> Change type</small>';
        }
        syncType();
    }
    function showTypePage(on) {
        $id('nmTypePage').classList.toggle('d-none', !on);
        $id('nmFormMain').classList.toggle('d-none', on);
        $id('nmSaveBtn').classList.toggle('d-none', on);
        $id('nmFormHint').classList.toggle('d-none', on);
        if (on) {
            $id('nmTypeSearch').value = '';
            drawTypeList('');
            setTimeout(() => $id('nmTypeSearch').focus(), 50);
        } else {
            const r = formEl.querySelector('[name=mtype]:checked');
            if (r) r.focus({ preventScroll: true });
        }
    }
    function drawTypeList(q) {
        const cur = getType();
        q = q.trim().toLowerCase();
        let html = '';
        Object.entries(CFG.typeGroups || {}).forEach(([g, list]) => {
            const items = Object.entries(list).filter(([k, l]) => !q || (l + ' ' + k + ' ' + (HINT[k] || '')).toLowerCase().includes(q));
            if (!items.length) return;
            html += '<div class="nm-type-sec"><h6>' + esc(g) + '</h6><div class="nm-type-tiles">'
                + items.map(([k, l]) => '<button type="button" class="nm-type-tile' + (k === cur ? ' is-on' : '') + '" data-pick-type="' + k + '" aria-pressed="' + (k === cur) + '">'
                    + '<i class="bi ' + typeIco(k) + '"></i><b>' + esc(l) + '</b><small>' + esc(HINT[k] || '') + '</small></button>').join('')
                + '</div></div>';
        });
        $id('nmTypeList').innerHTML = html || '<div class="nm-empty is-small">No type matches.</div>';
    }
    // Pindot sa "More": buksan ang listahan (hindi pipiliin agad)
    moreRadio.closest('label').addEventListener('click', e => { e.preventDefault(); showTypePage(true); });
    moreRadio.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); showTypePage(true); } });
    $id('nmTypePage').addEventListener('click', e => {
        if (e.target.closest('[data-type-back]')) { showTypePage(false); return; }
        const b = e.target.closest('[data-pick-type]');
        if (b) { setType(b.dataset.pickType); showTypePage(false); }
    });
    $id('nmTypeSearch').addEventListener('input', e => drawTypeList(e.target.value));
    $id('nmTypeSearch').addEventListener('keydown', e => {
        if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); showTypePage(false); }
        if (e.key === 'Enter') { e.preventDefault(); const b = $id('nmTypeList').querySelector('[data-pick-type]'); if (b) b.click(); }
    });
    $id('nmFormModal').addEventListener('keydown', e => {
        if (e.key === 'Escape' && !$id('nmTypePage').classList.contains('d-none')) { e.preventDefault(); e.stopPropagation(); showTypePage(false); }
    }, true);
    /*
     * Dropdown na may mungkahi (Monitor group, Category): listahan pag pinindot,
     * sinasala habang nagta-type, "bago" sa dulo kapag wala pa ang tinype.
     * opts: items() -> [{val, sub}], ico, none (label o null), newLabel(v), hint(v, exists)
     */
    function makeCombo(inp, opts) {
        const box = inp.closest('.nm-combo'), list = box.querySelector('.nm-combo-list');
        let active = -1;
        const close = () => { list.classList.add('d-none'); inp.setAttribute('aria-expanded', 'false'); active = -1; };
        const hint = () => { if (opts.hint) { const v = inp.value.trim().toLowerCase(); opts.hint(inp.value.trim(), opts.items().some(x => x.val.toLowerCase() === v)); } };
        function open(all) {
            const q = all ? '' : inp.value.trim().toLowerCase();
            const items = opts.items();
            const hits = items.filter(x => !q || x.val.toLowerCase().includes(q));
            const exact = items.some(x => x.val.toLowerCase() === inp.value.trim().toLowerCase());
            let html = opts.none ? '<li role="option" class="nm-combo-opt is-none" data-val=""><i class="bi bi-dash-circle"></i>' + esc(opts.none) + '</li>' : '';
            html += hits.map(x => {
                const i = q ? x.val.toLowerCase().indexOf(q) : -1;
                const label = i >= 0 ? esc(x.val.slice(0, i)) + '<mark>' + esc(x.val.slice(i, i + q.length)) + '</mark>' + esc(x.val.slice(i + q.length)) : esc(x.val);
                return '<li role="option" class="nm-combo-opt" data-val="' + esc(x.val) + '"><i class="bi ' + opts.ico + '"></i><span>' + label + '</span>' + (x.sub ? '<small>' + esc(x.sub) + '</small>' : '') + '</li>';
            }).join('');
            if (!hits.length && q) html += '<li class="nm-combo-empty">No match.</li>';
            if (inp.value.trim() && !exact) html += '<li role="option" class="nm-combo-opt is-new" data-val="' + esc(inp.value.trim()) + '"><i class="bi bi-plus-circle"></i><span>' + esc(opts.newLabel(inp.value.trim())) + '</span></li>';
            if (!html) { close(); return; }
            list.innerHTML = html;
            list.classList.remove('d-none');
            inp.setAttribute('aria-expanded', 'true');
            active = -1;
        }
        const pick = li => { inp.value = li.dataset.val; close(); hint(); };
        function move(d) {
            const o = [...list.querySelectorAll('.nm-combo-opt')];
            if (!o.length) return;
            active = (active + d + o.length) % o.length;
            o.forEach((x, i) => x.classList.toggle('is-active', i === active));
            o[active].scrollIntoView({ block: 'nearest' });
        }
        inp.addEventListener('focus', () => open(true));
        inp.addEventListener('click', () => { if (list.classList.contains('d-none')) open(true); });
        inp.addEventListener('input', () => { open(false); hint(); });
        inp.addEventListener('keydown', e => {
            const isOpen = !list.classList.contains('d-none');
            if (e.key === 'ArrowDown') { e.preventDefault(); if (!isOpen) open(true); move(1); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); if (isOpen) move(-1); }
            else if (e.key === 'Enter' && isOpen) { e.preventDefault(); const li = list.querySelectorAll('.nm-combo-opt')[active]; if (li) pick(li); else close(); }
            else if (e.key === 'Escape' && isOpen) { e.preventDefault(); e.stopPropagation(); close(); }
            else if (e.key === 'Tab') close();
        });
        list.addEventListener('mousedown', e => { const li = e.target.closest('.nm-combo-opt'); if (li) { e.preventDefault(); pick(li); } });
        box.querySelector('[data-combo-toggle]').addEventListener('mousedown', e => {
            e.preventDefault();
            if (list.classList.contains('d-none')) { inp.focus(); open(true); } else close();
        });
        inp.addEventListener('blur', () => setTimeout(close, 120));
        return { close, hint };
    }
    const countOf = (fn) => { let n = 0; S.mons.forEach(x => { if (fn(x)) n++; }); return n + ' monitor' + (n === 1 ? '' : 's'); };
    /* Monitor group: mga Group na narito; bagong pangalan = gagawing Group pag-save */
    let pSelf = 0;
    const pCombo = makeCombo($id('nmParent'), {
        ico: 'bi-collection', none: 'None',
        items: () => [...S.mons.values()].filter(x => x.type === 'group' && x.id !== pSelf).sort((a, b) => a.name.localeCompare(b.name))
            .map(g => ({ val: g.name, sub: countOf(x => x.parent_id === g.id) })),
        newLabel: v => 'Create group “' + v + '”',
        hint: (v, has) => {
            $id('nmParentHint').innerHTML = !v ? 'Choose a group from the list, or type a new name to create it.'
                : has ? '<i class="bi bi-check2 text-success me-1"></i>Joins this existing group.'
                : '<i class="bi bi-plus-circle text-primary me-1"></i>New group: it will be created when you save.';
        },
    });
    function fillParents(m) {
        pSelf = m ? m.id : 0;
        $id('nmParent').value = m && m.parent_id ? groupName(m.parent_id) : '';
        pCombo.close(); pCombo.hint();
    }
    /* Category: mga ginagamit na + mungkahi (Branch, Server…) */
    const cCombo = makeCombo($id('nmCatIn'), {
        ico: 'bi-folder2', none: null,
        items: () => {
            const used = [...new Set([...S.mons.values()].map(x => x.category).filter(Boolean))];
            const all = used.concat((S.cats || []).filter(c => !used.some(u => u.toLowerCase() === c.toLowerCase())));
            return all.sort((a, b) => a.localeCompare(b)).map(c => ({ val: c, sub: countOf(x => x.category === c) }));
        },
        newLabel: v => 'New category “' + v + '”',
        hint: (v, has) => { $id('nmCatHint').innerHTML = v && !has ? '<i class="bi bi-plus-circle text-primary me-1"></i>New category.' : ''; },
    });

    function loginRow(l) {
        l = l || {};
        const div = document.createElement('div');
        div.className = 'nm-login-edit';
        div.dataset.sid = l.id || '';
        div.innerHTML = '<div class="row g-2">'
            + '<div class="col-md-4"><input class="form-control form-control-sm" data-f="label" maxlength="100" placeholder="What login? e.g. Router admin" value="' + esc(l.label || '') + '"></div>'
            + '<div class="col-md-4"><input class="form-control form-control-sm" data-f="username" maxlength="200" placeholder="Username" autocomplete="off" value="' + esc(l.username || '') + '"></div>'
            + '<div class="col-md-4"><div class="input-group input-group-sm"><input class="form-control" data-f="password" type="password" maxlength="500" autocomplete="new-password" placeholder="' + (l.has_pw ? 'Saved • leave blank to keep' : 'Password') + '">'
            + '<button class="btn btn-outline-secondary" type="button" data-toggle-pw title="Show while typing"><i class="bi bi-eye"></i></button></div></div>'
            + '<div class="col-md-5"><input class="form-control form-control-sm" data-f="url" maxlength="500" placeholder="Login address, e.g. https://192.168.1.1" value="' + esc(l.url || '') + '"></div>'
            + '<div class="col-md-6"><input class="form-control form-control-sm" data-f="note" maxlength="500" placeholder="Note (optional)" value="' + esc(l.note || '') + '"></div>'
            + '<div class="col-md-1 text-end"><button type="button" class="btn btn-sm btn-outline-danger" data-del-login title="Remove this login"><i class="bi bi-trash"></i></button></div>'
            + (l.has_pw ? '<div class="col-12"><div class="form-check form-check-inline small"><input class="form-check-input" type="checkbox" data-f="clear_pw" id="nmClr' + l.id + '"><label class="form-check-label" for="nmClr' + l.id + '">Remove the saved password</label></div></div>' : '')
            + '</div>';
        return div;
    }
    const countLogins = () => { $id('nmLoginCount').textContent = $id('nmLogins').querySelectorAll('.nm-login-edit:not(.is-deleted)').length; };
    $id('nmAddLogin').addEventListener('click', () => { const r = loginRow(); $id('nmLogins').appendChild(r); r.querySelector('input').focus(); countLogins(); });
    $id('nmLogins').addEventListener('click', e => {
        const tg = e.target.closest('[data-toggle-pw]');
        if (tg) { const i = tg.parentNode.querySelector('input'); i.type = i.type === 'password' ? 'text' : 'password'; return; }
        const d = e.target.closest('[data-del-login]');
        if (!d) return;
        const row = d.closest('.nm-login-edit');
        if (row.dataset.sid) { row.classList.toggle('is-deleted'); d.innerHTML = row.classList.contains('is-deleted') ? '<i class="bi bi-arrow-counterclockwise"></i>' : '<i class="bi bi-trash"></i>'; d.title = row.classList.contains('is-deleted') ? 'Undo' : 'Remove this login'; }
        else row.remove();
        countLogins();
    });

    let editId = 0;
    const CHECKS = ['keyword_invert', 'ignore_tls', 'upside_down', 'notify', 'ping_numeric', 'cert_notify', 'domain_notify', 'auth_pass_clear'];
    function openForm(m) {
        formEl.reset();
        editId = m ? m.id : 0;
        formMon = m || null;
        showTypePage(false);
        fillParents(m);
        formEl.querySelectorAll('.is-invalid').forEach(x => x.classList.remove('is-invalid'));
        formEl.querySelectorAll('[data-err]').forEach(x => { x.textContent = ''; });
        $id('nmLogins').innerHTML = '';
        $id('nmFormTitle').textContent = m ? 'Edit · ' + m.name : 'Add monitor';
        $id('nmFormHint').textContent = m ? '' : 'The first check runs right after saving.';
        const set = (n, v) => { const el = formEl.elements[n]; if (!el) return; if (el.type === 'checkbox') el.checked = !!+v; else el.value = v == null ? '' : v; };
        if (m) {
            ['name', 'host', 'port', 'url', 'keyword', 'accepted_codes', 'interval_s', 'retries', 'retry_s', 'timeout_s', 'category', 'location', 'provider', 'account_no', 'bandwidth', 'contact', 'notes',
             'description', 'resend_every', 'ping_count', 'ping_size', 'ping_per_timeout', 'http_method', 'http_body', 'max_redirects', 'auth_user', 'json_path', 'expect_op', 'expect_value',
             'dns_resolver', 'dns_type', 'svc_name', 'db_name', 'db_query', 'snmp_community', 'snmp_oid', 'snmp_version', 'manual_status', 'cert_days', 'domain_days'].forEach(n => set(n, m[n]));
            CHECKS.forEach(n => { if (n !== 'auth_pass_clear') set(n, m[n]); });
            let hd = m.http_headers || '';
            try { if (hd) hd = JSON.stringify(JSON.parse(hd), null, 2); } catch (_) {}
            set('http_headers', hd);
            set('tags', (m.tags || []).join(', '));
            if (URL_TYPES.includes(m.type) || ['service', 'docker', 'group', 'push', 'manual'].includes(m.type)) formEl.elements.host.value = '';
            if (m.type === 'dns' && m.port === 53) formEl.elements.port.value = '';
            setType(m.type);
            (m.logins || []).forEach(l => $id('nmLogins').appendChild(loginRow(l)));
        } else {
            set('category', S.filter.cat || 'Branch');
        }
        if (!m) setType('ping');
        cCombo.close(); cCombo.hint();
        countLogins();
        syncType();
        const first = formEl.querySelector('.nm-form-tabs .nav-link');
        if (first && window.bootstrap) bootstrap.Tab.getOrCreateInstance(first).show();
        formModal && formModal.show();
        setTimeout(() => $id('nmName').focus(), 350);
    }
    formEl.addEventListener('submit', e => {
        e.preventDefault();
        const fd = new FormData(formEl);
        if (editId) fd.set('id', editId);
        CHECKS.forEach(n => fd.set(n, formEl.elements[n].checked ? '1' : '0'));
        const t = getType();
        fd.set('mtype', t);
        if (URL_TYPES.includes(t)) fd.set('host', '');
        const secrets = [...$id('nmLogins').querySelectorAll('.nm-login-edit')].map(row => {
            const o = { id: +row.dataset.sid || 0 };
            if (row.classList.contains('is-deleted')) { o.delete = 1; return o; }
            row.querySelectorAll('[data-f]').forEach(i => { o[i.dataset.f] = i.type === 'checkbox' ? (i.checked ? 1 : 0) : i.value; });
            return o;
        });
        fd.set('secrets', JSON.stringify(secrets));
        const btn = $id('nmSaveBtn');
        btn.disabled = true;
        formEl.querySelectorAll('.is-invalid').forEach(x => x.classList.remove('is-invalid'));
        formEl.querySelectorAll('[data-err]').forEach(x => { x.textContent = ''; });
        post('netmon_save', fd).then(r => {
            btn.disabled = false;
            if (!r.success) {
                let firstTab = null;
                Object.entries(r.errors || {}).forEach(([k, msg]) => {
                    const fb = formEl.querySelector('[data-err="' + k + '"]');
                    if (fb) fb.textContent = msg;
                    const inp = formEl.elements[k];
                    if (inp && inp.classList) inp.classList.add('is-invalid');
                    const pane = (fb || inp || {}).closest ? (fb || inp).closest('.tab-pane') : null;
                    if (pane && !firstTab) firstTab = formEl.querySelector('[data-bs-target="#' + pane.id + '"]');
                });
                if (firstTab && window.bootstrap) bootstrap.Tab.getOrCreateInstance(firstTab).show();
                toast(r.message || 'Could not save.', 'danger');
                return;
            }
            formModal && formModal.hide();
            toast(r.message);
            load(true).then(() => openDetail(r.id));
        }).catch(() => { btn.disabled = false; toast('Could not save. Check your connection.', 'danger'); });
    });

    /* ---------------- Simula ---------------- */
    load().then(() => { if (CFG.open && S.mons.has(CFG.open)) openDetail(CFG.open); });
    connect();
})();
