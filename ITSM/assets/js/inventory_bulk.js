/*
 * ============================================================================
 *  INVENTORY BULK SELECTION + ACTION BAR
 * ============================================================================
 *  ANO ITO : Checkbox sa bawat row at sa header (select all), at isang
 *            action bar sa ibabang-gitna ng screen na lumalabas kapag may
 *            napili. Icons lang ang mga button:
 *              ☑ Select all   ☐ Unselect all   🖨 Print   CSV   QR
 *              🗑 Delete   ✕ Cancel
 *            (Print / CSV / QR = mga napili lang)
 *
 *  GAMIT   : <script src="../assets/js/inventory_bulk.js"></script>
 *            pagkatapos ng inventory_table.js. Kailangan:
 *              window.inventoryTable  (DataTable)
 *              window.INV_CAN_DELETE  (true kapag admin)
 *
 *  DATA    : value ng .inv-row-check = item_id
 *            Delete -> POST index.php?ajax=delete_items (item_ids[])
 *
 *  OUTPUT  : Walang return. Ina-update ang mga checkbox at ang action bar;
 *            pagka-delete, inaalis ang mga row at nagpapakita ng toast.
 * ============================================================================
 */
// jQuery(...) = hintayin munang mabuo ang DataTable sa inv_js.php (document.ready)
jQuery(function () {
    const table = window.inventoryTable;
    const tableEl = document.getElementById('inventoryTable');
    if (!table || !tableEl) return;

    const selected = new Set();        // mga napiling item_id (kahit nasa ibang page)
    const checkAll = document.getElementById('invCheckAll');

    // ---------------------------------------------------------------------
    //  ACTION BAR (ginagawa dito para iisang file lang)
    // ---------------------------------------------------------------------
    const bar = document.createElement('div');
    bar.id = 'invBulkBar';
    bar.className = 'inv-bulk-bar';
    bar.setAttribute('role', 'toolbar');
    bar.setAttribute('aria-label', 'Bulk actions');
    bar.innerHTML = `
        <span class="inv-bulk-count"><b id="invBulkCount">0</b> selected</span>
        <span class="inv-bulk-sep"></span>
        <button type="button" class="inv-bulk-btn" data-action="select-all"   title="Select all"   aria-label="Select all"><i class="bi bi-check2-square"></i></button>
        <button type="button" class="inv-bulk-btn" data-action="unselect-all" title="Unselect all" aria-label="Unselect all"><i class="bi bi-square"></i></button>
        <span class="inv-bulk-sep"></span>
        <button type="button" class="inv-bulk-btn" data-action="print"     title="Print selected"           aria-label="Print selected"><i class="bi bi-printer"></i></button>
        <button type="button" class="inv-bulk-btn" data-action="export" data-perm="assets.export" title="Export selected (CSV)"    aria-label="Export selected"><i class="bi bi-filetype-csv"></i></button>
        <button type="button" class="inv-bulk-btn" data-action="print-qr"  title="Print QR codes of selected" aria-label="Print QR codes of selected"><i class="bi bi-qr-code"></i></button>
        ${window.openIssueItems ? `<span class="inv-bulk-sep"></span>
        <button type="button" class="inv-bulk-btn" data-action="issue" data-perm="assets.issue" title="Issue selected to a user" aria-label="Issue selected"><i class="fas fa-file-signature"></i></button>
        <button type="button" class="inv-bulk-btn" data-action="borrow" data-perm="assets.issue" title="Lend selected (Borrow)" aria-label="Borrow selected"><i class="fas fa-hand-holding"></i></button>` : ''}
        ${window.INV_ASSET_ON && !window.INV_ARCHIVE_VIEW ? '<button type="button" class="inv-bulk-btn" data-action="status" data-perm="assets.status" title="Change status / location of selected" aria-label="Change status or location"><i class="bi bi-flag"></i></button>' : ''}
        ${window.INV_ARCHIVE_VIEW ? '<button type="button" class="inv-bulk-btn" data-action="restore" data-perm="assets.delete" title="Restore selected from the Archive" aria-label="Restore selected"><i class="bi bi-arrow-up-circle"></i></button>' : ''}
        ${window.INV_CAN_DELETE ? `<button type="button" class="inv-bulk-btn inv-bulk-danger" data-action="delete" data-perm="assets.delete" title="${window.INV_ARCHIVE_VIEW ? 'Delete selected permanently' : (window.INV_ASSET_ON ? 'Move selected to the Archive' : 'Delete selected')}" aria-label="Delete selected"><i class="bi ${window.INV_ASSET_ON && !window.INV_ARCHIVE_VIEW ? 'bi-archive' : 'bi-trash3'}"></i></button>` : ''}
        <button type="button" class="inv-bulk-btn" data-action="cancel" title="Cancel" aria-label="Cancel"><i class="bi bi-x-lg"></i></button>`;
    document.body.appendChild(bar);

    // Lahat ng row na tugma sa kasalukuyang search/filter (lahat ng page)
    // (mga UNIT: kasama ang nasa loob ng group, hindi ang row ng group; inventory_groups.js)
    const units         = opts => window.invUnits ? window.invUnits(opts) : table.rows(opts).nodes().toArray();
    const filteredNodes = () => units({ search: 'applied' });
    const allNodes      = () => units({});
    // Mga napiling row, sa pagkakasunod ng table (para sa Print / CSV / QR)
    const selectedNodes = () => units({ order: 'applied' })
        .filter(tr => selected.has(tr.querySelector('.inv-row-check')?.value));

    /*
     * ---------------------------------------------------------------------
     *  refresh()
     * ---------------------------------------------------------------------
     *  OUTPUT : Tugma ang mga checkbox sa "selected", ang bilang sa bar,
     *           ang header checkbox (may check / kalahati / wala), at kung
     *           nakikita ang bar.
     * ---------------------------------------------------------------------
     */
    function refresh() {
        allNodes().forEach(tr => {
            const box = tr.querySelector('.inv-row-check');
            if (!box) return;
            box.checked = selected.has(box.value);
            tr.classList.toggle('inv-row-selected', box.checked);
        });

        const visible = filteredNodes().map(tr => tr.querySelector('.inv-row-check')?.value).filter(Boolean);
        const picked  = visible.filter(id => selected.has(id)).length;
        if (checkAll) {
            checkAll.checked = visible.length > 0 && picked === visible.length;
            checkAll.indeterminate = picked > 0 && picked < visible.length;
        }

        document.getElementById('invBulkCount').textContent = selected.size;
        bar.classList.toggle('show', selected.size > 0);
        // Para sa checkbox ng bawat group (inventory_groups.js)
        document.dispatchEvent(new CustomEvent('inventory:selection', { detail: { selected } }));
    }

    // Piliin / alisin ang ilang item_id nang sabay (checkbox ng group)
    window.invBulk = {
        set(ids, on) { ids.forEach(id => on ? selected.add(String(id)) : selected.delete(String(id))); refresh(); },
        selected: () => new Set(selected)
    };

    function selectFiltered(on) {
        filteredNodes().forEach(tr => {
            const id = tr.querySelector('.inv-row-check')?.value;
            if (id) on ? selected.add(id) : selected.delete(id);
        });
        refresh();
    }

    function clearAll() {
        selected.clear();
        refresh();
    }

    /*
     * Pag-click sa checkbox (o sa cell nito): pipili lang, HINDI bubuksan ang
     * Item Details. "Capture" para mauna bago ang row-click ng inv_js.php.
     */
    document.addEventListener('click', function (e) {
        const cell = e.target.closest('#inventoryTable .inv-check-cell');
        if (!cell) return;
        e.stopPropagation();                           // walang details modal / sort

        const box = cell.querySelector('input[type="checkbox"]');
        if (e.target !== box) box.click();             // click sa cell = click sa box
    }, true);

    tableEl.addEventListener('change', function (e) {
        if (e.target === checkAll) {
            selectFiltered(checkAll.checked);
            return;
        }
        if (e.target.classList.contains('inv-row-check')) {
            e.target.checked ? selected.add(e.target.value) : selected.delete(e.target.value);
            refresh();
        }
    });

    // Bawat draw (page, sort, search): ibalik ang tamang check
    table.on('draw', refresh);

    // Esc: alisin ang lahat ng napili
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && selected.size && !document.querySelector('.modal.show')) clearAll();
    });

    /*
     * ---------------------------------------------------------------------
     *  deleteSelected()
     * ---------------------------------------------------------------------
     *  DATA   : selected -> POST ?ajax=delete_items
     *  OUTPUT : Inaalis sa table ang mga nabura; toast ng resulta. Ang hindi
     *           nabura (hal. naka-issue) ay nananatiling napili.
     * ---------------------------------------------------------------------
     */
    function deleteSelected(btn) {
        const n = selected.size;
        if (!n) return;

        // Listahan ng mapipili para sa confirm pop-up: "CODE — Item (Brand)"
        const labels = [];
        allNodes().forEach(function (tr) {
            if (!selected.has(String(tr.dataset.itemId))) return;
            labels.push([tr.dataset.code, tr.dataset.name].filter(Boolean).join(' — ')
                + (tr.dataset.brand ? ' (' + tr.dataset.brand + ')' : ''));
        });

        // ARCHIVE (asset_ledger.php): Delete = ilipat sa Archive; sa Archive view lang ang tunay na pagbura
        const s = n > 1 ? 's' : '';
        const archive = window.INV_ASSET_ON && !window.INV_ARCHIVE_VIEW;
        itsmConfirm({
            title: archive ? `Move ${n} selected item${s} to the Archive?`
                 : (window.INV_ARCHIVE_VIEW ? `Delete ${n} item${s} permanently?` : `Delete ${n} selected item${s}?`),
            message: archive ? 'They will be hidden from the list. Their history is kept and you can restore them from Archive.'
                 : 'These items will be permanently removed from the inventory. This action cannot be undone.',
            items: labels,
            note: `Items that are currently issued will be skipped.`,
            confirmText: archive ? `Archive ${n} item${s}` : `Delete ${n} item${s}`,
            variant: 'danger',
            onConfirm: () => runDelete(btn)
        });
    }

    /* Ang mismong AJAX delete (tinatawag ng confirm pop-up; may spinner habang tumatakbo) */
    function runDelete(btn) {
        const body = new URLSearchParams();
        selected.forEach(id => body.append('item_ids[]', id));
        if (window.INV_ARCHIVE_VIEW) body.append('permanent', '1');

        btn.disabled = true;
        return fetch('?ajax=delete_items', { method: 'POST', body, credentials: 'same-origin' })
            .then(async res => {
                const text = await res.text();
                try { return JSON.parse(text); }
                catch (_) { throw new Error(res.redirected ? 'Session expired. Please log in again.' : 'Server error. Please reload the page.'); }
            })
            .then(data => {
                const gone = new Set((data.deleted || []).map(String));
                if (gone.size) {
                    if (window.invRemoveUnits) window.invRemoveUnits([...gone]);
                    else table.rows((idx, d, node) => gone.has(node.querySelector('.inv-row-check')?.value)).remove().draw(false);
                    gone.forEach(id => selected.delete(id));
                }
                showToast(data.message || 'Done.', gone.size ? (data.skipped?.length ? 'warning' : 'success') : 'danger');
                refresh();
            })
            .finally(() => { btn.disabled = false; });   // error: toast mula sa confirm pop-up
    }

    // Nabura mula sa right-click Delete: alisin din sa mga napili
    document.addEventListener('inventory:items-deleted', e => {
        (e.detail?.ids || []).forEach(id => selected.delete(String(id)));
        refresh();
    });

    bar.addEventListener('click', function (e) {
        const btn = e.target.closest('[data-action]');
        if (!btn) return;
        switch (btn.dataset.action) {
            case 'select-all':   selectFiltered(true); break;
            case 'unselect-all': clearAll(); break;
            case 'delete':       deleteSelected(btn); break;
            // Asset ledger (assets/js/asset_tools.js)
            case 'status':       window.openAssetStatus?.([...selected]); break;
            case 'restore':      window.assetRestore?.([...selected]); break;
            // Mga napili lang (functions sa all_assets.php)
            case 'print':        window.printInventory?.(selectedNodes()); break;
            case 'export':       window.exportInventoryCSV?.(selectedNodes()); break;
            case 'print-qr':     window.printQRStickers?.(selectedNodes()); break;
            // Issue / Borrow ng mga napili (isang issuance; includes/issue_items_modal.php)
            case 'issue':
            case 'borrow':       window.openIssueItems?.(btn.dataset.action, selectedNodes().map(tr => +tr.dataset.itemId)); break;
            case 'cancel':       clearAll(); break;
        }
    });

    refresh();
});
