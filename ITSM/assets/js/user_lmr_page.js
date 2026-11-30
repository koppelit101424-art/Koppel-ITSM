/*
 * ============================================================================
 *  IT LMR (END USER) - KPI at progress tracker
 * ============================================================================
 *  ANO ITO : Itaas ng "My IT requests" page:
 *              - KPI: In progress, Ready to issue, Needed within 7 days
 *                (click = quick filter; i-click ulit = alisin)
 *              - Progress tracker: Pending -> Proceed Request -> On Stock ->
 *                Closed; navy ang linya hanggang sa napiling hakbang
 *              - Ended: Rejected, Canceled, lumang status, All items
 *            Click sa hakbang = status chip ng table (nakatago).
 *            Binibilang ulit tuwing nagbabago ang table (create / edit).
 *  GAMIT   : <script src="../assets/js/user_lmr_page.js"></script>  pagkatapos ng user_lmr_table.js
 *  DATA    : data-ulmr (JSON) at data-status ng bawat row ng #requestsTable
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    const tableEl = document.getElementById('requestsTable');
    if (!tableEl || !window.jQuery || !jQuery.fn.dataTable) return;
    const $ = id => document.getElementById(id);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const cap = s => String(s || '').replace(/\b\w/g, c => c.toUpperCase());
    const data = tr => {
        if (tr._ulRaw !== tr.dataset.ulmr) { try { tr._ul = JSON.parse(tr.dataset.ulmr); } catch (_) { tr._ul = null; } tr._ulRaw = tr.dataset.ulmr; }
        return tr._ul;
    };
    const KNOWN = ['pending', 'proceed request', 'on stock', 'closed', 'rejected', 'canceled'];
    const day = n => { const d = new Date(); d.setDate(d.getDate() + n); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; };
    const FOCUS = {
        active: ['In progress (Pending or Proceed Request)', d => d.status === 'pending' || d.status === 'proceed request'],
        ready:  ['Ready to issue (On Stock)', d => d.status === 'on stock'],
        soon:   ['Needed within 7 days', d => (d.status === 'pending' || d.status === 'proceed request') && d.date_needed && d.date_needed >= day(0) && d.date_needed <= day(7)]
    };
    let focus = null, legacy = '';

    jQuery.fn.dataTable.ext.search.push(function (settings, x, idx) {
        if (settings.nTable !== tableEl || (!focus && !legacy)) return true;
        const tr = settings.aoData[idx] && settings.aoData[idx].nTr;
        const d = tr && data(tr);
        if (!d) return true;
        if (legacy) return d.status === legacy;
        return FOCUS[focus][1](d);
    });

    function setup(table) {
        const chip = st => document.querySelector(`.lmr-filter[data-status="${CSS.escape(st)}"]`);
        const show = label => { $('ulFocus').classList.toggle('d-none', !label); if (label) $('ulFocus').querySelector('b').textContent = label; };
        function mark() {
            const act = document.querySelector('.lmr-filter.active');
            const st = (focus || legacy) ? null : (act ? act.dataset.status || '' : '');
            document.querySelectorAll('[data-ul-status]').forEach(b => b.classList.toggle('active', b.dataset.ulStatus === st));
            document.querySelectorAll('[data-ul-focus]').forEach(b => b.classList.toggle('active', b.dataset.ulFocus === focus));
            document.querySelectorAll('[data-ul-legacy]').forEach(b => b.classList.toggle('active', b.dataset.ulLegacy === legacy));
            document.querySelectorAll('.pp-track').forEach(ol => {
                const lis = [...ol.children];
                const at = lis.findIndex(li => li.querySelector('.pp-step.active'));
                lis.forEach((li, i) => { li.classList.toggle('is-done', at >= 0 && i < at); li.classList.toggle('is-current', i === at); });
            });
        }
        function toAll() { const c = chip(''); if (c) c.click(); }
        function recount() {
            const rows = table.rows().nodes().toArray();
            const st = {}, n = { active: 0, ready: 0, soon: 0 }, lmrs = new Set();
            rows.forEach(tr => {
                const d = data(tr); if (!d) return;
                st[d.status] = (st[d.status] || 0) + 1;
                if (d.lmr_no) lmrs.add(d.lmr_no);
                Object.keys(FOCUS).forEach(k => { if (FOCUS[k][1](d)) n[k]++; });
            });
            document.querySelectorAll('[data-ul-count]').forEach(el => {
                const k = el.dataset.ulCount, v = k === '' ? rows.length : (st[k] || 0);
                el.textContent = v;
                const step = el.closest('.pp-step'); if (step) step.classList.toggle('is-zero', !v);
            });
            document.querySelectorAll('[data-ul-n]').forEach(el => { const v = n[el.dataset.ulN]; el.textContent = v; el.closest('.pp-kpi').classList.toggle('is-zero', !v); });
            const old = Object.keys(st).filter(k => !KNOWN.includes(k)).sort();
            $('ulLegacy').innerHTML = old.map(k => `<button type="button" class="pp-end" data-ul-legacy="${esc(k)}" title="Status from the old workflow"><i class="fa-solid fa-clock-rotate-left"></i>${esc(cap(k))}<b>${st[k]}</b></button>`).join('');
            const lm = document.querySelector('[data-ul="lmrs"]'), it = document.querySelector('[data-ul="items"]');
            if (lm) lm.textContent = lmrs.size;
            if (it) it.textContent = rows.length;
            mark();
        }

        document.addEventListener('click', e => {
            const s = e.target.closest('[data-ul-status]');
            if (s) {
                focus = null; legacy = '';
                const c = chip(s.dataset.ulStatus); if (c) c.click();
                show(s.dataset.ulStatus ? 'Status: ' + cap(s.dataset.ulStatus) : '');
                mark();
                return;
            }
            const l = e.target.closest('[data-ul-legacy]');
            if (l) {
                focus = null;
                legacy = legacy === l.dataset.ulLegacy ? '' : l.dataset.ulLegacy;
                toAll();
                show(legacy ? 'Status: ' + cap(legacy) : '');
                table.draw(); mark();
                return;
            }
            const f = e.target.closest('[data-ul-focus]');
            if (f) {
                legacy = '';
                focus = focus === f.dataset.ulFocus ? null : f.dataset.ulFocus;
                toAll();
                show(focus ? FOCUS[focus][0] : '');
                table.draw(); mark();
            }
        });
        $('ulFocusChip').addEventListener('click', () => { focus = null; legacy = ''; toAll(); show(''); table.draw(); mark(); });
        jQuery(tableEl).on('draw.dt', recount);
        recount();
    }

    if (jQuery.fn.dataTable.isDataTable(tableEl)) setup(jQuery(tableEl).DataTable());
    else jQuery(document).on('init.dt', (e, settings) => { if (settings.nTable === tableEl) setup(new jQuery.fn.dataTable.Api(settings)); });
})();
