/*
 * ============================================================================
 *  TABLE VIEW MODE - Compact / Expand
 * ============================================================================
 *  ANO ITO : Isang icon button sa tabi ng filter; bawat click ay palit
 *            Compact <-> Expand (nagpapalit din ang icon ⤢ / ⤡).
 *            Pinapalitan kung aling column ang nakikita:
 *              Compact -> mga column na may class "inv-ccol" + karaniwan
 *              Expand  -> mga column na may class "inv-xcol" + karaniwan
 *            (CSS lang ang nagtatago: nasa DOM pa rin ang lahat ng <td>, kaya
 *             hindi nagugulo ang bilang/puwesto ng cells at kasama pa rin sa
 *             search ang lahat.)
 *
 *  GAMIT   : <table id="xTable" class="inv-table" data-view="compact">
 *              <th class="inv-ccol">..</th> <th class="inv-xcol">..</th>
 *            <button class="inv-icon-btn inv-view-toggle" data-view-for="xTable">
 *              <i class="bi bi-arrows-angle-expand"></i>
 *            </button>
 *            <script src="../assets/js/table_view_mode.js"></script>
 *
 *  DATA    : localStorage "itsm.tableView.<table id>" (natatandaan ang napili
 *            bawat table; kapag hindi magamit, Compact lang)
 *
 *  OUTPUT  : data-view sa <table>; event "itsm:view-change" (detail.mode)
 * ============================================================================
 */
(function () {
    const KEY = id => 'itsm.tableView.' + id;

    function read(id) {
        try { return localStorage.getItem(KEY(id)); } catch (_) { return null; }
    }
    function write(id, mode) {
        try { localStorage.setItem(KEY(id), mode); } catch (_) { /* private mode: ok lang */ }
    }

    // Icon at label ng button: ipinapakita kung saan ito lilipat
    const NEXT = {
        compact: { icon: 'bi-arrows-angle-expand',   label: 'Expand table (show all columns)' },
        expand:  { icon: 'bi-arrows-angle-contract', label: 'Compact table (fewer columns)' }
    };

    function apply(toggle, mode, save) {
        const id = toggle.dataset.viewFor;
        const table = document.getElementById(id);
        if (!table) return;
        mode = mode === 'expand' ? 'expand' : 'compact';

        table.dataset.view = mode;
        toggle.dataset.mode = mode;
        toggle.setAttribute('aria-pressed', mode === 'expand');
        toggle.title = NEXT[mode].label;
        toggle.setAttribute('aria-label', NEXT[mode].label);
        const icon = toggle.querySelector('i');
        if (icon) icon.className = 'bi ' + NEXT[mode].icon;
        if (save) write(id, mode);

        // Iayos ulit ng DataTables ang lapad ng header
        if (window.jQuery && jQuery.fn.dataTable && jQuery.fn.dataTable.isDataTable(table)) {
            jQuery(table).DataTable().columns.adjust();
        }
        table.dispatchEvent(new CustomEvent('itsm:view-change', { detail: { mode } }));
    }

    function init() {
        document.querySelectorAll('[data-view-for]').forEach(toggle => {
            const table = document.getElementById(toggle.dataset.viewFor);
            apply(toggle, read(toggle.dataset.viewFor) || (table && table.dataset.view) || 'compact', false);
        });
    }

    // Isang button: Compact <-> Expand
    document.addEventListener('click', function (e) {
        const btn = e.target.closest('[data-view-for]');
        if (!btn) return;
        e.preventDefault();
        apply(btn, btn.dataset.mode === 'expand' ? 'compact' : 'expand', true);
    });

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
