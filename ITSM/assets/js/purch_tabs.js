/*
 * ============================================================================
 *  PURCHASING LMR - TABS (Pending | Active Requests | Rejected | Closed | Archived)
 * ============================================================================
 *  ANO ITO : Hinahati ang table ayon sa yugto ng BUONG LMR (lahat ng item):
 *              Pending   -> may item na Pending, O hindi pa approved (appr_wait)
 *              Active    -> tumatakbo pa, may galaw sa loob ng N araw ('ongoing')
 *              Rejected  -> lahat ng item ay Rejected / Cancelled
 *              Closed    -> tapos na (Closed: status o order status)
 *              Archived  -> naka-Archive (right-click), O hindi pa tapos at N araw nang walang galaw (last_iso;
 *                           window.PURCH.archiveDays, 30)
 *            Kapag may quick filter (KPI, status tracker, order status), sa
 *            LAHAT ng tab naghahanap (walang naka-highlight na tab), gaya ng
 *            "Needs action" ng IT LMR. Pindot sa tab = alis ang quick filter.
 *            Ang makikita ay ayon pa rin sa server (staff: naka-assign lang;
 *            admin: lahat), kaya ganoon din ang filter ▾.
 *  GAMIT   : <script src="../assets/js/purch_tabs.js"></script>  pagkatapos ng purch_page.js
 *  DATA    : data-items (JSON ng bawat item) ng bawat row ng #requestsTable;
 *            localStorage 'purchTab' (huling tab)
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    const tableEl = document.getElementById('requestsTable');
    const tabsEl = document.getElementById('purchTabs');
    if (!tableEl || !tabsEl || !window.jQuery || !jQuery.fn.dataTable) return;

    const TABS = ['pending', 'ongoing', 'rejected', 'closed', 'archived', 'mine'];   // mine = For My Signature (hindi hiwalay na bucket)
    const DAYS = +((window.PURCH || {}).archiveDays) || 30;
    const NOTE = {
        rejected: 'Rejected or cancelled requests.',
        closed: 'Finished requests (Closed).',
        mine: 'LMRs where someone asked you to sign (Ask for signature). Use Sign on the row.',
        archived: `Archived by hand, or not closed and no update for ${DAYS} days or more. Same status, kept here for tracking so they don't mix with active requests. Any new update (status, purchaser, comment, attachment, signature) moves it back to Active Requests.`
    };
    const today = (() => { const d = new Date(); return Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()); })();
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
    // Tugma sa purch_tab_of() sa shared/purchasing/purch_table.php
    function bucket(tr) {
        // Closed = status "closed" O order status "closed" (Final PO Approved -> order Closed)
        const sts = new Set(items(tr).map(d => String(d.order_status || '').toLowerCase().trim() === 'closed' ? 'closed' : String(d.status || '').toLowerCase().trim()));
        if (![...sts].some(s => !['rejected', 'cancelled', 'closed'].includes(s))) return sts.has('closed') ? 'closed' : 'rejected';
        // Manual na Archive (right-click): Archived hanggang i-Unarchive (hindi para sa Closed / Rejected)
        if (items(tr).some(d => d.archived)) return 'archived';
        // Hindi pa approved (kahit umusad na ang status, hal. Canvassing): Pending pa rin
        if (sts.has('pending') || items(tr).some(d => d.appr_wait)) return 'pending';
        // Araw mula sa HULING galaw ng LMR (pinakahuling last_iso ng lahat ng item)
        const last = items(tr).map(d => String(d.last_iso || d.created_iso || '').slice(0, 10)).filter(Boolean).sort().pop();
        if (!last) return 'ongoing';
        const [y, m, dd] = last.split('-').map(Number);
        return Math.floor((today - Date.UTC(y, m - 1, dd)) / 86400000) >= DAYS ? 'archived' : 'ongoing';
    }

    window.purchBucket = bucket;                         // purch_lmr.js: Archive / Unarchive sa right-click menu

    // Quick filter (KPI / status tracker / order status): sa lahat ng tab
    const focusChip = document.getElementById('ppFocus');
    const quickOn = () => {
        const chip = document.querySelector('.lmr-filter.active');
        return (!!focusChip && !focusChip.classList.contains('d-none')) || (!!chip && (chip.dataset.status || '') !== '');
    };

    let saved = null;
    try { saved = localStorage.getItem('purchTab'); } catch (_) { /* private mode */ }
    let active = TABS.includes(saved) ? saved : '';

    jQuery.fn.dataTable.ext.search.push(function (settings, data, idx) {
        if (settings.nTable !== tableEl || quickOn() || !active) return true;
        const tr = settings.aoData[idx] && settings.aoData[idx].nTr;
        if (!tr) return true;
        return active === 'mine' ? items(tr).some(d => d.ask_me) : bucket(tr) === active;
    });

    function mark() {
        const on = quickOn() ? '' : active;
        tabsEl.querySelectorAll('[data-pt-tab]').forEach(b => {
            b.classList.toggle('active', b.dataset.ptTab === on);
            b.setAttribute('aria-selected', String(b.dataset.ptTab === on));
            b.tabIndex = b.dataset.ptTab === (on || active) ? 0 : -1;
        });
        const note = document.getElementById('purchTabNote');
        if (note) {
            const txt = quickOn() ? 'A quick filter is on, so all tabs are searched. Click a tab to go back.' : (NOTE[on] || '');
            note.lastElementChild.textContent = txt;
            note.hidden = !txt;
        }
    }

    function setup(table) {
        function recount() {
            const n = { pending: 0, ongoing: 0, rejected: 0, closed: 0, archived: 0, mine: 0 };
            table.rows().nodes().toArray().forEach(tr => { if (tr.dataset.items) { n[bucket(tr)]++; if (items(tr).some(d => d.ask_me)) n.mine++; } });
            tabsEl.querySelectorAll('[data-pt-n]').forEach(el => { el.textContent = n[el.dataset.ptN] || 0; if (el.dataset.ptN === 'mine') el.classList.toggle('is-hot', n.mine > 0); });
            return n;
        }
        function setTab(tab) {
            active = TABS.includes(tab) ? tab : 'ongoing';
            try { localStorage.setItem('purchTab', active); } catch (_) { /* private mode */ }
            mark();
        }

        tabsEl.addEventListener('click', e => {
            const b = e.target.closest('[data-pt-tab]');
            if (!b) return;
            setTab(b.dataset.ptTab);
            const chip = document.getElementById('ppFocusChip');
            if (quickOn() && chip) chip.click();          // alisin ang quick filter (nagre-redraw na)
            else table.draw();
            mark();
        });
        // Keyboard: ← → sa mga tab
        tabsEl.addEventListener('keydown', e => {
            const d = { ArrowRight: 1, ArrowLeft: -1 }[e.key];
            if (!d) return;
            e.preventDefault();
            const i = TABS.indexOf(active);
            const t = tabsEl.querySelector(`[data-pt-tab="${TABS[(i + d + TABS.length) % TABS.length]}"]`);
            if (t) { t.click(); t.focus(); }
        });

        jQuery(tableEl).on('draw.dt', () => { recount(); mark(); });
        const n = recount();
        if (!active) setTab(n.pending ? 'pending' : 'ongoing');   // unang bukas: Pending kapag may laman
        mark();
        table.draw();
    }

    if (jQuery.fn.dataTable.isDataTable(tableEl)) setup(jQuery(tableEl).DataTable());
    else jQuery(document).on('init.dt', (e, settings) => { if (settings.nTable === tableEl) setup(new jQuery.fn.dataTable.Api(settings)); });
})();
