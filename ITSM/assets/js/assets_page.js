/*
 * ============================================================================
 *  ASSETS PAGE - skeleton loading
 * ============================================================================
 *  ANO ITO : Habang inihahanda ng DataTables ang inventory table, skeleton ang
 *            nakikita (hindi ang buong listahan na biglang nagbabago ang ayos).
 *            Pagka-init ng table: tanggal ang skeleton, lalabas ang table.
 *            Pananggalang: kapag hindi nag-init sa loob ng 8 segundo (hal. may
 *            error sa ibang script), ipapakita pa rin ang table.
 *  GAMIT   : <script src="../assets/js/assets_page.js"></script>  BAGO ang script ng table
 *            <div class="card ap-card" data-table="desktopTable">  (default: inventoryTable)
 *            (All Assets at Desktops)
 *  DATA    : #apSkel (skeleton), ang table na nasa data-table, .ap-card
 *  OUTPUT  : class "is-ready" sa .ap-card
 * ============================================================================
 */
(function () {
    const card = document.querySelector('.ap-card');
    if (!card) return;
    const tableId = card.dataset.table || 'inventoryTable';
    let done = false;
    function ready() {
        if (done) return;
        done = true;
        card.classList.add('is-ready');
        const sk = document.getElementById('apSkel');
        if (sk) setTimeout(() => sk.remove(), 250);
    }
    if (window.jQuery) {
        jQuery(document).on('init.dt', (e, settings) => { if (settings.nTable && settings.nTable.id === tableId) ready(); });
        // Kung nauna nang nag-init (hal. naka-cache ang script)
        jQuery(() => { if (jQuery.fn.dataTable && jQuery.fn.dataTable.isDataTable('#' + tableId)) ready(); });
    }
    setTimeout(ready, 8000);
})();
