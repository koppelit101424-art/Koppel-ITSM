<script>
$(document).ready(function() {
    // Initialize DataTable
    // Kapag may window.invTableOptions ang page (hal. all_assets.php), iyon ang gamit;
    // kung wala, ang dating settings sa ibaba.
    var table = $('#inventoryTable').DataTable(window.invTableOptions || {
        "pageLength": 25,
        "lengthMenu": [10, 25, 50, 100, 250, 500, 1000, 3000, 5000],
        "columnDefs": [
            { "visible": false, "targets": [0, 7, 11] },
            { "orderable": false, "targets": [10] }
        ],
        "order": [[0, 'desc']],
        "autoWidth": false,
        "language": {
            "search": "Search within table:"
        }
    });
    window.inventoryTable = table; // para sa assets/js/inventory_table.js


    // === Global Search ===
    $('#globalSearch').on('keyup', function() {
        table.search(this.value).draw();
    });

    // === Filter by Item Name ===
    $('#filterByName').on('change', function() {
        var val = $(this).val();
        table.column(2).search(val ? '^' + $.fn.dataTable.util.escapeRegex(val) + '$' : '', true, false).draw();
    });

  // Type filter (buttons)
    $('.type-filter').on('click', function() {
    // Reset all buttons to outline
    $('.type-filter')
        .removeClass('btn-blue active')
        .addClass('btn-outline-blue');

    // Set only the clicked one to blue
    $(this)
        .removeClass('btn-blue')
        .addClass('btn-blue active');

        const type = $(this).data('type');
        if (type) {
        table.column(10).search('^' + type + '$', true, false).draw(); 
        } else {
        table.column(10).search('').draw();
        }
    });

    /*
     * ========================================================================
     *  ITEM DETAILS MODAL + PREVIOUS / NEXT NAVIGATION
     * ========================================================================
     *  ANO ITO : Click ng row -> buksan ang Item Details modal. Sa loob ng
     *            modal, ‹ / › (o ArrowLeft / ArrowRight) para lumipat sa
     *            naunang / susunod na item nang hindi isinasara ang modal.
     *  GAMIT   : Awtomatiko. Ang pagkakasunod ay ang nakikita sa table:
     *            sumusunod sa kasalukuyang sort (default: ID) at search/filter,
     *            kasama ang mga row sa ibang page. Lilipat din ang page ng
     *            table para makita ang kasalukuyang item.
     *            Sa una / huling item, naka-disable ang arrow (walang wrap).
     *  DATA    : data-* attributes ng bawat <tr> (inventory_row.php o ang
     *            row loop ng asset_listing.php) + DataTables API.
     *  OUTPUT  : Napunong #itemDetailsModal, counter na "12 / 299".
     * ========================================================================
     */
    var itemModalEl  = document.getElementById('itemDetailsModal');
    var currentItemRow = null;   // <tr> na kasalukuyang naka-display sa modal

    // Lahat ng row ayon sa kasalukuyang search + sort (lahat ng page)
    function visibleItemRows() {
        // Mga UNIT (kasama ang nasa loob ng group; assets/js/inventory_groups.js)
        if (window.invUnits) return window.invUnits({ search: 'applied', order: 'applied' });
        return table.rows({ search: 'applied', order: 'applied' }).nodes().toArray();
    }

    // I-update ang counter at i-enable/disable ang arrows
    function updateItemNav() {
        var rows = visibleItemRows();
        var idx  = rows.indexOf(currentItemRow);
        $('#itemNavCounter').text(idx >= 0 ? (idx + 1) + ' / ' + rows.length : '');
        $('#itemPrevBtn').prop('disabled', idx <= 0);
        $('#itemNextBtn').prop('disabled', idx < 0 || idx >= rows.length - 1);
    }

    // step = -1 (previous) o +1 (next)
    function navigateItem(step) {
        var rows = visibleItemRows();
        var idx  = rows.indexOf(currentItemRow);
        var next = rows[idx + step];
        if (idx < 0 || !next) return;

        fillItemModal(next);
        document.dispatchEvent(new CustomEvent('itsm:opened', { detail: { g: 'asset', ids: [next.dataset.itemId] } }));   // basa na (notif_bell.js)

        // Ilipat ang page ng table kung nasa ibang page ang item (o ang group nito)
        showEntryPage(next);
    }

    // Lumipat sa page ng table kung saan nakikita ang unit (row nito o ng group nito)
    function showEntryPage(unitTr) {
        var entry = window.invEntryOf ? window.invEntryOf(unitTr) : unitTr;
        var pos = table.rows({ search: 'applied', order: 'applied' }).nodes().toArray().indexOf(entry);
        var len = table.page.len();
        if (pos >= 0 && len > 0) {
            var page = Math.floor(pos / len);
            if (page !== table.page()) table.page(page).draw(false);
        }
        if (window.invRevealUnit) window.invRevealUnit(unitTr);
    }

    $('#itemPrevBtn').on('click', function() { navigateItem(-1); });
    $('#itemNextBtn').on('click', function() { navigateItem(1); });

    $(document).on('keydown', function(e) {
        if (!itemModalEl || !itemModalEl.classList.contains('show')) return;
        if ($(e.target).is('input, select, textarea, [contenteditable]')) return;
        if (e.key === 'ArrowLeft')  { e.preventDefault(); navigateItem(-1); }
        if (e.key === 'ArrowRight') { e.preventDefault(); navigateItem(1); }
    });

    // === MODAL on CLICK ===
    $('#inventoryTable tbody').on('click', 'tr', function(e) {
        if (!$(this).data('item-id')) return;   // hal. "No items found" row
        fillItemModal(this);
        document.dispatchEvent(new CustomEvent('itsm:opened', { detail: { g: 'asset', ids: [this.dataset.itemId] } }));   // basa na (notif_bell.js)
        bootstrap.Modal.getOrCreateInstance(itemModalEl).show();
    });

    /*
     * ------------------------------------------------------------------------
     *  ?view_item=ID  -> bukas agad ang Details ng asset na iyon
     * ------------------------------------------------------------------------
     *  GAMIT   : link ng Item sa Issuance > Transaction Details
     *            (index.php?page=inventory/all_assets&view_item=90)
     *  OUTPUT  : Item Details modal ng asset; lilipat din ang table sa page
     *            nito. Inaalis ang ?view_item sa URL pagkatapos.
     * ------------------------------------------------------------------------
     */
    (function () {
        var params = new URLSearchParams(location.search);
        var viewId = params.get('view_item');
        if (!viewId || !itemModalEl) return;
        params.delete('view_item');
        history.replaceState(null, '', location.pathname + '?' + params.toString());

        var all = window.invUnits ? window.invUnits({}) : table.rows().nodes().toArray();
        var row = all.find(function (tr) { return String(tr.dataset.itemId) === String(viewId); });
        if (!row) {
            if (window.showToast) showToast('That asset was not found. It may have been deleted.', 'warning');
            return;
        }
        showEntryPage(row);
        setTimeout(function () {                        // pagkatapos ma-define ang fillItemModal
            fillItemModal(row);
            document.dispatchEvent(new CustomEvent('itsm:opened', { detail: { g: 'asset', ids: [viewId] } }));   // basa na (notif_bell.js)
            bootstrap.Modal.getOrCreateInstance(itemModalEl).show();
        }, 0);
    })();

    // Punuin ang modal mula sa data-* ng isang <tr>
    function fillItemModal(rowEl) {

        var $row = $(rowEl);
        currentItemRow = rowEl;
        var itemId = $row.data('item-id');   // ✅ FIXED

        $('#modalItemId').text($row.data('item-id')|| '—');
        $('#modalItemCode').text($row.data('code') || '—');
        $('#modalItemName').text($row.data('name') || '—');
        $('#modalItemBrand').text($row.data('brand') || '—');
        $('#modalItemModel').text($row.data('model') || '—');
        $('#modalItemSerial').text($row.data('serial') || '—');
        $('#modalItemDesc').text($row.data('desc') || '—');
        $('#modalItemQty').text($row.data('qty') || '0');
        $('#modalItemReceived').text($row.data('received') || '—');
        $('#modalItemPurchased').text($row.data('purchased') || '—');
        $('#modalItemType').text($row.data('type') || '—');

        var statusHtml = (parseInt($row.data('qty')) > 0)
            ? '<span class="status-active">In Stock</span>'
            : '<span class="status-inactive">In Use</span>';

        $('#modalItemStatus').html(statusHtml);
            // ✅ QR CODE
            var qr = $row.data('qr');

            if(qr){
                $('#modalQrImage')
                    .attr('src', 'inventory/' + qr)
                    .show();

                $('#modalQrEmpty').hide();
            }else{
                $('#modalQrImage').hide();
                $('#modalQrEmpty').show();
            }
                // Laptop / PC Specs
        var cpu = $row.data('cpu');
        var ram = $row.data('ram');
        var rom = $row.data('rom');

        if(cpu || ram || rom){

            $('#pcSpecsSection').show();

            $('#modalCpu').text(cpu || '—');
            $('#modalRam').text(ram || '—');
            $('#modalRom').text(rom || '—');
            $('#modalMotherboard').text($row.data('motherboard') || '—');
            $('#modalOs').text($row.data('os') || '—');
            $('#modalKey').text($row.data('key') || '—');
            $('#modalAntivirus').text($row.data('antivirus') || '—');
            $('#modalCompName').text($row.data('compname') || '—');

        }else{
            $('#pcSpecsSection').hide();
        }
        // Status, may hawak, location at History (assets/js/asset_tools.js)
        if (window.assetDetailsFill) window.assetDetailsFill(rowEl);
        updateItemNav();
    }


    /*
     * ========================================================================
     *  EDIT / BORROW / ISSUE  (galing sa right-click menu)
     * ========================================================================
     *  ANO ITO : Binubuksan ang pop-up (includes/item_action_modals.php) ng
     *            item na na-right-click, sa halip na lumipat ng page.
     *  DATA    : menuItemId - item_id ng huling na-right-click na row
     *  OUTPUT  : openItemAction('edit' | 'borrow' | 'issue', menuItemId)
     * ========================================================================
     */
    var menuItemId = null;
    [['#editLink', 'edit'], ['#borrowLink', 'borrow'], ['#issueLink', 'issue']].forEach(function (pair) {
        $(pair[0]).attr('href', '#').on('click', function (e) {
            e.preventDefault();
            $('#contextMenu').hide();
            if (window.openItemAction && menuItemId) window.openItemAction(pair[1], menuItemId);
        });
    });

    // === CONTEXT MENU (Right-click) ===
$('#inventoryTable tbody').on('contextmenu', 'tr', function(e) {
        var $row = $(this);
        var itemId = $row.data('item-id');
        if (!itemId) return;            // row ng group / "No items": normal na menu ng browser
        e.preventDefault();
        var qty = parseInt($row.data('qty'));
        menuItemId = itemId;
        // $('#deleteLink').attr('href', '?page=inventory/crud/delete_item&item_id=' + encodeURIComponent(itemId));
        /*
         * --------------------------------------------------------------------
         *  DELETE (right-click)
         * --------------------------------------------------------------------
         *  ANO ITO : Bootstrap confirm pop-up (itsmConfirm, may warning icon),
         *            tapos AJAX delete. Walang reload: inaalis ang row sa table.
         *  DATA    : POST ?ajax=delete_items  item_ids[]=<id>
         *            (crud/bulk_delete_items.php; hindi binubura ang naka-issue)
         *  OUTPUT  : Toast ng resulta; event "inventory:items-deleted" { ids }
         * --------------------------------------------------------------------
         */
        $('#deleteLink')
    .attr('href', '#')
    .off('click')
    .on('click', function (e) {
        e.preventDefault();
        $('#contextMenu').hide();

        var label = [$row.data('code'), $row.data('name')].filter(Boolean).join(' — ')
                  + ($row.data('brand') ? ' (' + $row.data('brand') + ')' : '');

        // ARCHIVE (asset_ledger.php): ang Delete ay paglipat sa Archive; sa Archive
        // view lang ang tunay na pagbura (permanent=1)
        var archiveOn = !!window.INV_ASSET_ON, permanent = archiveOn && $row.data('state') === 'archived';
        itsmConfirm({
            title: permanent ? 'Delete this item permanently?' : (archiveOn ? 'Move this item to the Archive?' : 'Delete this item?'),
            message: permanent
                ? 'The item record will be removed. Its history stays in the asset history. This cannot be undone.'
                : (archiveOn ? 'It will be hidden from the list. Its history is kept and you can restore it from Archive.'
                             : 'This item will be permanently removed from the inventory. This action cannot be undone.'),
            items: [label],
            note: 'Items that are currently issued cannot be ' + (archiveOn && !permanent ? 'archived.' : 'deleted.'),
            confirmText: permanent ? 'Delete permanently' : (archiveOn ? 'Archive' : 'Delete'),
            variant: 'danger',
            onConfirm: function () {
                var body = new URLSearchParams();
                body.append('item_ids[]', itemId);
                if (permanent) body.append('permanent', '1');
                return fetch('?ajax=delete_items', { method: 'POST', body: body, credentials: 'same-origin' })
                    .then(function (res) {
                        return res.text().then(function (text) {
                            try { return JSON.parse(text); }
                            catch (_) { throw new Error(res.redirected ? 'Session expired. Please log in again.' : 'Server error. Please try again.'); }
                        });
                    })
                    .then(function (data) {
                        var gone = (data.deleted || []).map(String);
                        if (!gone.length) {
                            var why = (data.skipped && data.skipped[0] && data.skipped[0].reason) || data.message;
                            showToast('Nothing changed: ' + why + '.', 'warning');
                            return;
                        }
                        if (window.invRemoveUnits) window.invRemoveUnits(gone);
                        else table.rows(function (idx, d, node) { return gone.indexOf(String(node.dataset.itemId)) !== -1; })
                                  .remove().draw(false);
                        document.dispatchEvent(new CustomEvent('inventory:items-deleted', { detail: { ids: gone } }));
                        showToast(data.message || 'Done.', 'success');
                    });
            }
        });
    });
        $('#copyLink').attr(
    'href',
    '?page=inventory/crud/copy_item&copy_item=' + encodeURIComponent(itemId)
);
        
        if (qty > 0) {
            $('#borrowLink, #issueLink').show();
        } else {
            $('#borrowLink, #issueLink').hide();
        }

        $('#contextMenu')
            .css({
                display: 'block',
                left: e.pageX + 'px',
                top: e.pageY + 'px'
            });
    });

    $(document).on('click', function() {
        $('#contextMenu').hide();
    });

    $('#contextMenu').on('click', function(e) {
        e.stopPropagation();
    });
});
</script>