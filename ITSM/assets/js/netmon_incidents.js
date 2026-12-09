/*
 * ============================================================================
 *  NETWORK MONITOR - INCIDENTS (admin/netmon/incidents.php)
 * ============================================================================
 *  ANO ITO : Timeline ng Down / Up / Maintenance, naka-grupo bawat araw, may
 *            tagal at "ongoing" kapag Down pa. Filter: status, monitor, araw,
 *            search; "Load more" (100 bawat kuha).
 *  GAMIT   : <script src="../assets/js/netmon_chart.js"></script>
 *            <script src="../assets/js/netmon_incidents.js"></script>
 *  DATA    : ?ajax=netmon_events (monitor, status, days, q, offset), ?ajax=netmon_list (pangalan)
 *            window.NM_INC = {monitor}
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    'use strict';
    const $id = id => document.getElementById(id);
    if (!$id('nmIncPage') || !window.NmViz) return;
    const V = window.NmViz, esc = V.esc;
    const F = { monitor: (window.NM_INC || {}).monitor || 0, status: '', days: 7, q: '', offset: 0 };
    let items = [];

    const get = (a, q) => fetch('?ajax=' + a + (q || ''), { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } }).then(r => r.json());

    function load(append) {
        if (!append) { F.offset = 0; items = []; }
        const q = '&monitor=' + F.monitor + '&status=' + encodeURIComponent(F.status) + '&days=' + F.days + '&q=' + encodeURIComponent(F.q) + '&offset=' + F.offset;
        return get('netmon_events', q).then(r => {
            if (!r.success) { $id('nmIncList').innerHTML = '<div class="alert alert-danger">' + esc(r.message || 'Could not load.') + '</div>'; return; }
            items = items.concat(r.events);
            F.offset += r.events.length;
            $id('nmIncMore').classList.toggle('d-none', !r.more);
            const k = n => document.querySelector('[data-k="' + n + '"]');
            k('downs').textContent = r.summary.downs;
            k('monitors').textContent = r.summary.monitors;
            const ongoing = items.filter(e => e.ongoing && e.status === 0 && !e.paused);
            k('ongoing').textContent = F.status === '' || F.status === '0' ? ongoing.length : '—';
            k('total').textContent = V.fmtDur(items.filter(e => e.status === 0).reduce((s, e) => s + e.secs, 0));
            render();
        });
    }
    function render() {
        if (!items.length) { $id('nmIncList').innerHTML = '<div class="nm-empty is-small"><i class="bi bi-emoji-smile"></i> No incidents in this range.</div>'; return; }
        let day = '', html = '';
        items.forEach(e => {
            const d = V.toDate(e.at).toLocaleDateString(undefined, { weekday: 'short', month: 'long', day: 'numeric', year: 'numeric' });
            if (d !== day) { day = d; html += '<div class="nm-inc-day">' + esc(d) + '</div>'; }
            const st = V.STATUS[e.status] || V.STATUS[0];
            const ico = { 0: 'bi-arrow-down', 1: 'bi-arrow-up', 2: 'bi-hourglass', 3: 'bi-cone-striped' }[e.status];
            const what = e.first ? 'first check: ' + st.label.toLowerCase() : { 0: 'went down', 1: 'is back up', 3: 'maintenance started', 2: 'not answering (retrying)' }[e.status];
            html += '<div class="nm-inc' + (e.ongoing && e.status === 0 && !e.paused ? ' is-ongoing' : '') + '" data-event-id="' + e.id + '">'
                + '<span class="nm-inc-ico is-' + st.key + '"><i class="bi ' + ico + '"></i></span>'
                + '<div class="nm-inc-main"><b><a href="?page=netmon/board&monitor=' + e.monitor_id + '">' + esc(e.name) + '</a></b> <span class="text-muted small">' + what + '</span>'
                + '<small>' + esc(V.fmtTime(e.at)) + ' · ' + esc(e.category) + ' · <code>' + esc(e.host) + '</code> · ' + esc(e.msg) + '</small></div>'
                + '<div class="nm-inc-dur">' + (e.ongoing ? '<b data-since="' + esc(e.at) + '">' + V.fmtDur(e.secs) + '</b><small>' + (e.paused ? 'paused since' : e.status === 0 ? 'still down' : 'until now') + '</small>'
                                              : '<b>' + V.fmtDur(e.secs) + '</b><small>until ' + esc(V.fmtTime(e.until)) + '</small>') + '</div></div>';
        });
        $id('nmIncList').innerHTML = html;
    }
    setInterval(() => document.querySelectorAll('#nmIncPage [data-since]').forEach(s => { s.textContent = V.fmtDur((Date.now() - V.toDate(s.dataset.since)) / 1000); }), 1000);
    setInterval(() => load(), 60000);

    $id('nmIncStatus').addEventListener('click', e => {
        const b = e.target.closest('[data-status]');
        if (!b) return;
        F.status = b.dataset.status;
        document.querySelectorAll('#nmIncStatus [data-status]').forEach(x => { const on = x === b; x.classList.toggle('active', on); x.setAttribute('aria-selected', on ? 'true' : 'false'); });
        load();
    });
    $id('nmIncDays').addEventListener('change', e => { F.days = +e.target.value; load(); });
    $id('nmIncMon').addEventListener('change', e => { F.monitor = +e.target.value; load(); });
    let t = 0;
    $id('nmIncQ').addEventListener('input', e => { clearTimeout(t); t = setTimeout(() => { F.q = e.target.value.trim(); load(); }, 250); });
    $id('nmIncMore').addEventListener('click', () => load(true));

    get('netmon_list').then(r => {
        if (!r.success) return;
        const sel = $id('nmIncMon');
        sel.innerHTML = '<option value="0">All monitors</option>' + r.monitors.slice().sort((a, b) => a.name.localeCompare(b.name))
            .map(m => '<option value="' + m.id + '"' + (m.id === F.monitor ? ' selected' : '') + '>' + esc(m.name) + '</option>').join('');
    });
    load();
})();
