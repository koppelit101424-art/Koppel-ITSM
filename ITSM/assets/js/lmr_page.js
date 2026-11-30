/*
 * ============================================================================
 *  IT LMR PAGE - pipeline at needs action
 * ============================================================================
 *  ANO ITO : Itaas ng IT LMR page:
 *              - REQUEST PIPELINE: Pending -> Proceed Request -> On Stock -> Closed
 *                (+ Ended: Rejected, Canceled, All). Click = status chip ng table.
 *              - NEEDS ACTION: Overdue, Due in 7 days, Pending 7+ days.
 *                Click = filter (may "Showing: ... ✕"); i-click ulit = alisin.
 *              - Bilang ng requests / items sa header.
 *            Binibilang ulit tuwing nagbabago ang table (save, status, delete).
 *  GAMIT   : <script src="../assets/js/lmr_page.js"></script>  pagkatapos ng lmr_requests.js
 *  DATA    : data-request (JSON) at data-status ng bawat row ng #requestsTable
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    const tableEl = document.getElementById('requestsTable');
    if (!tableEl || !window.jQuery || !jQuery.fn.dataTable) return;
    const $ = id => document.getElementById(id);
    const rowData = tr => {
        const raw = tr.dataset.request;
        if (tr._lpRaw === raw) return tr._lp;
        try { tr._lp = JSON.parse(raw); } catch (_) { tr._lp = null; }
        tr._lpRaw = raw;
        return tr._lp;
    };
    const ACTIVE = ['pending', 'proceed request'];           // hindi pa tapos
    const ymd = d => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    const dayStr = n => { const d = new Date(); d.setDate(d.getDate() + n); return ymd(d); };
    const FOCUS = {
        overdue: ['Overdue (past the needed date)', d => ACTIVE.includes(d.status) && d.date_needed && d.date_needed < dayStr(0)],
        soon:    ['Due in the next 7 days', d => ACTIVE.includes(d.status) && d.date_needed && d.date_needed >= dayStr(0) && d.date_needed <= dayStr(7)],
        aging:   ['Pending for 7+ days', d => d.status === 'pending' && d.created_iso && d.created_iso <= dayStr(-7)]
    };
    let focus = null;
    const KNOWN = ['pending', 'proceed request', 'on stock', 'closed', 'rejected', 'canceled'];
    const cap = s => String(s || '').replace(/\b\w/g, c => c.toUpperCase());
    // Lumang status (hal. "received"): sariling filter na "legacy:<status>"
    const getFocus = k => {
        if (!k) return null;
        if (FOCUS[k]) return FOCUS[k];
        if (k.startsWith('legacy:')) { const st = k.slice(7); return ['Status: ' + cap(st), d => d.status === st]; }
        return null;
    };

    jQuery.fn.dataTable.ext.search.push(function (settings, data, idx) {
        if (settings.nTable !== tableEl || !focus) return true;
        const tr = settings.aoData[idx] && settings.aoData[idx].nTr;
        const d = tr && rowData(tr);
        const f = getFocus(focus);
        return d && f ? f[1](d) : true;
    });

    function setup(table) {
        const chip = status => document.querySelector(`.lmr-filter[data-status="${CSS.escape(status)}"]`);
        function markStage() {
            const active = document.querySelector('.lmr-filter.active');
            const st = active ? active.dataset.status || '' : '';
            document.querySelectorAll('[data-lp-stage]').forEach(b => b.classList.toggle('active', !focus && b.dataset.lpStage === st && st !== ''));
            const all = document.querySelector('[data-lp-stage=""]');
            if (all) all.classList.toggle('active', !focus && st === '');
        }
        function setFocus(k) {
            focus = getFocus(k) ? k : null;
            if (focus) { const c = chip(''); if (c) c.click(); }      // sa lahat ng status
            $('lpFocus').classList.toggle('d-none', !focus);
            if (focus) $('lpFocus').querySelector('b').textContent = getFocus(focus)[0];
            document.querySelectorAll('[data-lp-focus]').forEach(b => b.classList.toggle('active', b.dataset.lpFocus === focus));
            markStage();
            table.draw();
        }
        function recount() {
            const rows = table.rows().nodes().toArray();
            const st = {}, n = { overdue: 0, soon: 0, aging: 0 }, lmrs = new Set();
            rows.forEach(tr => {
                const d = rowData(tr);
                if (!d) return;
                st[d.status] = (st[d.status] || 0) + 1;
                if (d.lmr_no) lmrs.add(d.lmr_no);
                Object.keys(FOCUS).forEach(k => { if (FOCUS[k][1](d)) n[k]++; });
            });
            document.querySelectorAll('[data-lp-count]').forEach(el => {
                const k = el.dataset.lpCount;
                el.textContent = k === '' ? rows.length : (st[k] || 0);
            });
            document.querySelectorAll('[data-lp-n]').forEach(el => {
                const v = n[el.dataset.lpN];
                el.textContent = v;
                el.closest('.lp-act').classList.toggle('is-zero', !v);
            });
            // Lumang status: ipakita kung mayroon
            const legacy = Object.keys(st).filter(k => !KNOWN.includes(k)).sort();
            $('lpLegacy').classList.toggle('d-none', !legacy.length);
            $('lpLegacyList').innerHTML = legacy.map(k => {
                const esc = String(k).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
                return `<button type="button" class="lp-end lp-t-gray${focus === 'legacy:' + k ? ' active' : ''}" data-lp-focus="legacy:${esc}"><i class="fa-solid fa-clock-rotate-left"></i>${esc.replace(/\b\w/g, c => c.toUpperCase())}<b>${st[k]}</b></button>`;
            }).join('');
            const lm = document.querySelector('[data-lp="lmrs"]'), it = document.querySelector('[data-lp="items"]');
            if (lm) lm.textContent = lmrs.size;
            if (it) it.textContent = rows.length;
        }

        document.addEventListener('click', e => {
            const s = e.target.closest('[data-lp-stage]');
            if (s) {
                focus = null; $('lpFocus').classList.add('d-none');
                document.querySelectorAll('[data-lp-focus]').forEach(b => b.classList.remove('active'));
                const c = chip(s.dataset.lpStage);
                if (c) c.click();
                return;
            }
            const f = e.target.closest('[data-lp-focus]');
            if (f) { setFocus(focus === f.dataset.lpFocus ? null : f.dataset.lpFocus); return; }
            // Status chip ng table mismo -> alisin ang focus, i-highlight ang stage
            const c = e.target.closest('.lmr-filter');
            if (c && e.isTrusted && focus) { focus = null; $('lpFocus').classList.add('d-none'); document.querySelectorAll('[data-lp-focus]').forEach(b => b.classList.remove('active')); table.draw(); }
            if (c) setTimeout(markStage, 0);
        });
        $('lpFocusChip').addEventListener('click', () => setFocus(null));
        jQuery(tableEl).on('draw.dt', recount);
        recount();
        markStage();
    }

    if (jQuery.fn.dataTable.isDataTable(tableEl)) setup(jQuery(tableEl).DataTable());
    else jQuery(document).on('init.dt', (e, settings) => { if (settings.nTable === tableEl) setup(new jQuery.fn.dataTable.Api(settings)); });
})();
