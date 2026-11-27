/*
 * ============================================================================
 *  DESKTOPS PAGE - stat cards
 * ============================================================================
 *  ANO ITO : Mga card sa itaas ng Desktops table:
 *              All desktops · Assigned · Unassigned · No QR code
 *            Click = filter sa table (kasabay ng area filter at search).
 *            Laging tama ang bilang: binibilang ulit tuwing nagbabago ang
 *            table (add, edit, assign, Generate QR) - walang reload.
 *  GAMIT   : <script src="../assets/js/desktops_page.js"></script>  pagkatapos ng desktops.js
 *  DATA    : [data-dsk-stat] cards; data-user-id at data-qr ng bawat <tr>
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    const tableEl = document.getElementById('desktopTable');
    const cards = [...document.querySelectorAll('[data-dsk-stat]')];
    if (!tableEl || !cards.length || !window.jQuery || !jQuery.fn.dataTable) return;

    let mode = '';
    const TESTS = {
        assigned:   tr => !!tr.dataset.userId,
        unassigned: tr => !tr.dataset.userId,
        noqr:       tr => !tr.dataset.qr
    };

    jQuery.fn.dataTable.ext.search.push(function (settings, data, idx) {
        if (settings.nTable !== tableEl || !mode) return true;
        const tr = settings.aoData[idx] && settings.aoData[idx].nTr;
        return tr ? TESTS[mode](tr) : true;
    });

    function setup(table) {
        function recount() {
            const rows = table.rows().nodes().toArray();
            const n = { '': rows.length, assigned: 0, unassigned: 0, noqr: 0 };
            rows.forEach(tr => { Object.keys(TESTS).forEach(k => { if (TESTS[k](tr)) n[k]++; }); });
            cards.forEach(c => {
                const k = c.dataset.dskStat;
                const el = c.querySelector('[data-dsk-count]');
                if (el) el.textContent = n[k].toLocaleString();
                const flag = c.querySelector('.ap-stat-flag');
                if (flag) flag.classList.toggle('d-none', !n[k]);
            });
        }
        cards.forEach(c => c.addEventListener('click', () => {
            const k = c.dataset.dskStat;
            mode = mode === k ? '' : k;                    // i-click ulit = balik sa lahat
            cards.forEach(x => {
                const on = x.dataset.dskStat === mode;
                x.classList.toggle('active', on);
                x.setAttribute('aria-pressed', String(on));
            });
            table.draw();
        }));
        jQuery(tableEl).on('draw.dt', recount);
        recount();
    }

    if (jQuery.fn.dataTable.isDataTable(tableEl)) setup(jQuery(tableEl).DataTable());
    else jQuery(document).on('init.dt', (e, settings) => { if (settings.nTable === tableEl) setup(new jQuery.fn.dataTable.Api(settings)); });
})();
