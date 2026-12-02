/*
 * ============================================================================
 *  PURCHASING LMR PAGE - KPI at procurement tracker
 * ============================================================================
 *  ANO ITO : Itaas ng Purchasing LMR page:
 *              - KPI: Open (LMR Approved hanggang Draft PO Approved), In progress, Urgent (in progress), Past needed date,
 *                Assigned to me (Purchasing)  -> click = quick filter
 *              - Tracker 1 (Sourcing): status ng item; click = status chip
 *              - Tracker 2 (Order & payment): order status; click = filter ▾
 *                "Order Status" (kita ang tuldok ng filter)
 *              - Ended: Rejected, Closed, Cancelled, All requests
 *            Bilang = ilang LMR ang may item sa yugtong iyon (gaya ng chips).
 *            Binibilang ulit tuwing nagbabago ang table (save, bulk, filter ▾).
 *  GAMIT   : <script src="../assets/js/purch_page.js"></script>  pagkatapos ng purch_lmr.js
 *  DATA    : data-items (JSON ng bawat item) ng bawat row ng #requestsTable,
 *            window.PURCH.me
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    const tableEl = document.getElementById('requestsTable');
    if (!tableEl || !window.jQuery || !jQuery.fn.dataTable) return;
    const cfg = window.PURCH || {};
    const $ = id => document.getElementById(id);
    const cache = new WeakMap();
    const items = tr => {
        let v = cache.get(tr);
        if (!v || v.raw !== tr.dataset.items) {
            let list = [];
            try { list = JSON.parse(tr.dataset.items || '[]'); } catch (_) {}
            v = { raw: tr.dataset.items, list };
            cache.set(tr, v);
        }
        return v.list;
    };
    const DONE = ['final po approved', 'rejected', 'closed', 'cancelled'];
    const today = (() => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; })();
    const live = d => !DONE.includes(d.status);
    const FOCUS = {
        open:    ['Open (LMR Approved to Draft PO Approved)', d => (cfg.openStatuses || []).includes(d.status)],
        active:  ['In progress (not yet Final PO)', d => live(d)],
        urgent:  ['Urgent and in progress', d => live(d) && d.priority === 'urgent'],
        overdue: ['Past the needed date', d => live(d) && d.needed_iso && d.needed_iso < today],
        mine:    ['Assigned to me', d => d.purchaser_id === cfg.me]
    };
    let focus = null;

    jQuery.fn.dataTable.ext.search.push(function (settings, data, idx) {
        if (settings.nTable !== tableEl || !focus) return true;
        const tr = settings.aoData[idx] && settings.aoData[idx].nTr;
        return tr ? items(tr).some(FOCUS[focus][1]) : true;
    });

    function setup(table) {
        const chip = st => document.querySelector(`.lmr-filter[data-status="${CSS.escape(st)}"]`);
        const orderSel = $('pfOrder'), form = $('purchFilterForm');

        function showFocus(label) {
            $('ppFocus').classList.toggle('d-none', !label);
            if (label) $('ppFocus').querySelector('b').textContent = label;
        }
        function mark() {
            const act = document.querySelector('.lmr-filter.active');
            const st = act ? act.dataset.status || '' : '';
            const ord = orderSel ? orderSel.value : '';
            document.querySelectorAll('[data-pp-status]').forEach(b => b.classList.toggle('active', !focus && !ord && b.dataset.ppStatus === st));
            document.querySelectorAll('[data-pp-order]').forEach(b => b.classList.toggle('active', !focus && b.dataset.ppOrder === ord));
            document.querySelectorAll('[data-pp-focus]').forEach(b => b.classList.toggle('active', b.dataset.ppFocus === focus));
            // Naka-collapse ang tracker: ipakita kung aling status ang naka-filter (hal. "Pending · 59")
            const on = document.querySelector('#ppCard .pp-step.active, #ppCard .pp-end.active');
            if ($('ppNow')) {
                const lbl = on ? (on.querySelector('.pp-step-lbl') || on).textContent.replace(/\d+\s*$/, '').trim() : (focus ? 'Quick filter' : 'All requests');
                const n = on ? (on.querySelector('[data-pp-count]') || {}).textContent : '';
                $('ppNow').textContent = lbl + (n && n !== '—' ? ' · ' + n : '');
            }
            // Progress bar: navy ang linya hanggang sa napiling hakbang
            document.querySelectorAll('.pp-track').forEach(ol => {
                const lis = [...ol.children];
                const at = lis.findIndex(li => li.querySelector('.pp-step.active'));
                lis.forEach((li, i) => {
                    li.classList.toggle('is-done', at >= 0 && i < at);
                    li.classList.toggle('is-current', i === at);
                });
            });
        }
        function clearOrder() {
            if (orderSel && orderSel.value) { orderSel.value = ''; form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit', { cancelable: true })); }
        }
        function setFocus(k) {
            focus = k && FOCUS[k] ? k : null;
            if (focus) { clearOrder(); const c = chip(''); if (c) c.click(); }
            showFocus(focus ? FOCUS[focus][0] : '');
            table.draw();
            mark();
        }
        function recount() {
            const rows = table.rows().nodes().toArray();
            const c = {}, n = { open: 0, active: 0, urgent: 0, overdue: 0, mine: 0 };
            let itemCount = 0;
            rows.forEach(tr => {
                const list = items(tr);
                itemCount += list.length;
                new Set(list.map(d => 's:' + d.status)).forEach(k => { c[k] = (c[k] || 0) + 1; });
                new Set(list.map(d => 'o:' + d.order_status)).forEach(k => { c[k] = (c[k] || 0) + 1; });
                Object.keys(FOCUS).forEach(k => { if (list.some(FOCUS[k][1])) n[k]++; });
            });
            c.all = rows.length;
            document.querySelectorAll('[data-pp-count]').forEach(el => {
                const v = c[el.dataset.ppCount] || 0;
                el.textContent = v;
                const step = el.closest('.pp-step');
                if (step) step.classList.toggle('is-zero', !v);
            });
            document.querySelectorAll('[data-pp-n]').forEach(el => {
                const v = n[el.dataset.ppN];
                el.textContent = v;
                el.closest('.pp-kpi').classList.toggle('is-zero', !v);
            });
            const lm = document.querySelector('[data-pp="lmrs"]'), it = document.querySelector('[data-pp="items"]');
            if (lm) lm.textContent = rows.length;
            if (it) it.textContent = itemCount;
        }

        document.addEventListener('click', e => {
            const s = e.target.closest('[data-pp-status]');
            if (s) {
                focus = null; clearOrder();
                const st = s.dataset.ppStatus;
                const c = chip(st);
                if (c) c.click();
                showFocus(st ? 'Status: ' + (s.title || s.textContent.replace(/\d+$/, '').trim()) : '');
                mark();
                return;
            }
            const o = e.target.closest('[data-pp-order]');
            if (o && orderSel) {
                focus = null;
                const c = chip(''); if (c) c.click();
                orderSel.value = orderSel.value === o.dataset.ppOrder ? '' : o.dataset.ppOrder;
                form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit', { cancelable: true }));
                showFocus(orderSel.value ? 'Order status: ' + o.title : '');
                mark();
                return;
            }
            const f = e.target.closest('[data-pp-focus]');
            if (f) { setFocus(focus === f.dataset.ppFocus ? null : f.dataset.ppFocus); return; }
        });
        $('ppFocusChip').addEventListener('click', () => {
            focus = null; clearOrder();
            const c = chip(''); if (c) c.click();
            showFocus('');
            table.draw();
            mark();
        });
        // Binago ang filter ▾ mismo -> sundan ang highlight
        if (form) form.addEventListener('submit', () => setTimeout(mark, 0));
        jQuery(tableEl).on('draw.dt', () => { recount(); mark(); });
        recount();
        mark();
    }

    // Status tracker: naka-collapse sa simula; Show / Hide
    const ppToggle = $('ppToggle');
    if (ppToggle) ppToggle.addEventListener('click', () => {
        const open = ppToggle.getAttribute('aria-expanded') !== 'true';
        ppToggle.setAttribute('aria-expanded', String(open));
        $('ppBody').hidden = !open;
        $('ppCard').classList.toggle('is-collapsed', !open);
        $('ppToggleAct').textContent = open ? 'Hide' : 'Show';
    });

    if (jQuery.fn.dataTable.isDataTable(tableEl)) setup(jQuery(tableEl).DataTable());
    else jQuery(document).on('init.dt', (e, settings) => { if (settings.nTable === tableEl) setup(new jQuery.fn.dataTable.Api(settings)); });
})();
