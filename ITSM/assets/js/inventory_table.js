/*
 * ============================================================================
 *  INVENTORY TABLE - column switch at bagong row
 * ============================================================================
 *  ANO ITO : 1. Ang maliit na dropdown sa header ng "QR" at "Brand". Ang
 *               napili ang nagiging laman, label at sort ng column na iyon:
 *                 QR    -> ID | QR | Code
 *                 Brand -> Brand | Model | Serial Number |
 *                          Description | Type | Condition
 *            2. Kapag may na-save na item sa "Add New Item" pop-up, idinadagdag
 *               ang row sa table nang hindi nagre-reload.
 *            3. Kapag may na-edit / na-borrow / na-issue na item (pop-up sa
 *               includes/item_action_modals.php), pinapalitan ang laman ng
 *               row nito nang hindi nagre-reload.
 *
 *  GAMIT   : <script src="../assets/js/inventory_table.js"></script>
 *            pagkatapos ng inv_js.php (kailangan ang window.inventoryTable).
 *
 *  DATA    : window.inventoryTable   - ang DataTable (gawa ng inv_js.php)
 *            event "inventory:item-added" mula sa add_item_modal.php,
 *            detail = { rowHtml: '<tr>...</tr>' }
 *            event "inventory:item-updated" mula sa item_action_modals.php,
 *            detail = { itemId, rowHtml, handled }
 *
 *  OUTPUT  : Walang return. Binabago ang nakikitang column / nagdadagdag
 *            ng row (naka-highlight sandali, nasa page 1).
 * ============================================================================
 */
// jQuery(...) = hintayin munang mabuo ang DataTable sa inv_js.php (document.ready)
jQuery(function ($) {
    const table = window.inventoryTable;
    if (!table) return;

    const tableEl = document.getElementById('inventoryTable');

    /*
     * Bawat pagpipilian: label sa header at kung saang data-* ng <tr>
     * kukunin ang value na pang-sort.
     */
    const OPTIONS = {
        qr:    { id:    { label: 'ID',            sortBy: 'itemId' },
                 qr:    { label: 'QR',            sortBy: 'code'   },
                 code:  { label: 'Code',          sortBy: 'code'   } },
        brand: { brand: { label: 'Brand',         sortBy: 'brand'  },
                 model: { label: 'Model',         sortBy: 'model'  },
                 serial:{ label: 'Serial Number', sortBy: 'serial' },
                 desc:  { label: 'Description',   sortBy: 'desc'   },
                 type:  { label: 'Type',          sortBy: 'type'   },
                 condition: { label: 'Condition', sortBy: 'condition' } }
    };
    // Puwesto ng <td> sa inventory_row.php (by name, mula sa INVENTORY_COLUMNS)
    const NAMES = window.INVENTORY_COLUMNS || [];
    const COLUMN_INDEX = { qr: NAMES.indexOf('qr'), brand: NAMES.indexOf('brand') };

    /*
     * ------------------------------------------------------------------------
     *  setSortValue()
     * ------------------------------------------------------------------------
     *  DATA   : tr - isang row; group - 'qr' o 'brand'
     *  OUTPUT : Nilalagay sa data-order ng cell ang value ng napiling
     *           pagpipilian (hal. model), para iyon ang ginagamit sa sort.
     * ------------------------------------------------------------------------
     */
    function setSortValue(tr, group) {
        const chosen = tableEl.dataset['show' + group[0].toUpperCase() + group.slice(1)];
        const cell = tr.cells[COLUMN_INDEX[group]];
        const key = OPTIONS[group][chosen].sortBy;
        // Row ng group (inventory_groups.js): buod na "g" + pangalan (hal. data-g-brand)
        const value = tr.classList.contains('inv-grp-row') ? tr.dataset['g' + key[0].toUpperCase() + key.slice(1)] : tr.dataset[key];
        if (cell) cell.setAttribute('data-order', value || '');
    }

    /*
     * ------------------------------------------------------------------------
     *  showColumn()
     * ------------------------------------------------------------------------
     *  DATA   : group - 'qr' o 'brand';  name - napiling pagpipilian
     *  OUTPUT : Pinapalitan ang laman (CSS), label ng header, marka sa menu,
     *           at ang sort ng column.
     * ------------------------------------------------------------------------
     */
    function showColumn(group, name) {
        tableEl.dataset['show' + group[0].toUpperCase() + group.slice(1)] = name;

        const th = document.querySelector('#inventoryTable thead th[data-col="' + group + '"]');
        th.querySelector('.inv-th-label').textContent = OPTIONS[group][name].label;
        th.querySelectorAll('[data-show]').forEach(item =>
            item.classList.toggle('active', item.dataset.show === name));

        // Basahin ulit ng DataTables ang bagong data-order ng lahat ng row
        table.rows().every(function () { setSortValue(this.node(), group); });
        table.rows().invalidate('dom').draw(false);
    }

    /*
     * Ang dropdown ay nasa loob ng <th>, at nagso-sort ang DataTables kapag
     * na-click ang <th>. Kaya dito pinapatigil ang click (stopPropagation) at
     * kami na mismo ang nagbubukas/nagsasara ng dropdown.
     * Naka-"document" ang listener dahil inaalis ng DataTables sa page ang
     * <th> ng nakatagong column.
     */
    document.addEventListener('click', function (e) {
        const toggle = e.target.closest('.inv-col-toggle');
        const option = e.target.closest('.inv-col-switch [data-show]');
        const inMenu = e.target.closest('.inv-col-switch .dropdown-menu');

        if (toggle) {
            e.stopPropagation();
            e.preventDefault();
            bootstrap.Dropdown.getOrCreateInstance(toggle, {
                popperConfig: { strategy: 'fixed' }   // hindi natatakpan ng table-responsive
            }).toggle();
            return;
        }

        if (option) {
            e.stopPropagation();
            e.preventDefault();
            const toggleBtn = option.closest('.inv-col-switch').querySelector('.inv-col-toggle');
            bootstrap.Dropdown.getOrCreateInstance(toggleBtn).hide();
            showColumn(toggleBtn.dataset.group, option.dataset.show);
            return;
        }

        if (inMenu) e.stopPropagation(); // ibang click sa loob ng menu: huwag mag-sort
    }, true); // capture: mauna bago ang sort ng DataTables

    // Kapag nagsara/nag-click sa labas, isara ang lahat ng bukas na switch menu
    document.addEventListener('click', function (e) {
        if (e.target.closest('.inv-col-switch')) return;
        document.querySelectorAll('.inv-col-toggle[aria-expanded="true"]').forEach(btn =>
            bootstrap.Dropdown.getOrCreateInstance(btn).hide());
    });

    /*
     * ------------------------------------------------------------------------
     *  BAGONG ITEM (galing sa Add New Item pop-up)
     * ------------------------------------------------------------------------
     *  DATA   : e.detail.rowHtml - <tr> mula sa inventory_row_html()
     *  OUTPUT : Nasa itaas ng page 1 ang bagong row, naka-highlight sandali.
     * ------------------------------------------------------------------------
     */
    document.addEventListener('inventory:item-added', function (e) {
        const holder = document.createElement('tbody');
        holder.innerHTML = e.detail.rowHtml;
        const tr = holder.querySelector('tr');
        if (!tr) return;
        // Tab (all_assets.php: INV_KIND): hindi idinadagdag ang item na nasa kabilang tab
        const kind = window.INV_KIND;
        if (kind && kind !== 'all' && tr.dataset.tracking && (tr.dataset.tracking === 'consumable') !== (kind === 'consumables')) return;

        // Sundin ang kasalukuyang napili sa QR at Brand para tama ang sort
        setSortValue(tr, 'qr');
        setSortValue(tr, 'brand');

        const node = table.row.add(tr).draw().node();
        table.page('first').draw('page');
        node.classList.add('inv-row-new');
    });

    /*
     * ------------------------------------------------------------------------
     *  NA-UPDATE NA ITEM (Edit / Borrow / Issue pop-up)
     * ------------------------------------------------------------------------
     *  DATA   : e.detail.itemId, e.detail.rowHtml - bagong <tr> mula sa
     *           inventory_row_html()
     *  OUTPUT : Parehong <tr> pa rin (hindi pinapalitan ang node), kaya:
     *             - nananatili ang checkbox / pagkakapili (cell 0)
     *             - gumagana pa rin ang ‹ › ng details modal
     *           Pinapalitan ang data-* at ang cells 1-6, binubura ang cache ng
     *           jQuery .data(), at sinasabihan ang DataTables (sort/search).
     *           detail.handled = true para hindi na mag-reload ang pop-up.
     * ------------------------------------------------------------------------
     */
    document.addEventListener('inventory:item-updated', function (e) {
        const detail = e.detail || {};
        const all = window.invUnits ? window.invUnits({}) : table.rows().nodes().toArray();   // kasama ang nasa group
        const tr = all.find(node => String(node.dataset.itemId) === String(detail.itemId));
        if (!tr || !detail.rowHtml) return;

        const holder = document.createElement('tbody');
        holder.innerHTML = detail.rowHtml;
        const fresh = holder.querySelector('tr');
        if (!fresh) return;

        // data-* ng row (gamit ng details modal, right-click, Print, CSV)
        Array.from(tr.attributes).forEach(a => { if (a.name.startsWith('data-')) tr.removeAttribute(a.name); });
        Array.from(fresh.attributes).forEach(a => { if (a.name.startsWith('data-')) tr.setAttribute(a.name, a.value); });
        jQuery(tr).removeData();          // luma ang laman ng cache ng jQuery .data()

        // Cells 1-6 (hindi ang 0 = checkbox): laman at LAHAT ng attribute
        // (hal. data-order ng Received, para tama ang sort pagkatapos mag-edit)
        for (let i = 1; i < fresh.cells.length && i < tr.cells.length; i++) {
            const cell = tr.cells[i], src = fresh.cells[i];
            Array.from(cell.attributes).forEach(a => cell.removeAttribute(a.name));
            Array.from(src.attributes).forEach(a => cell.setAttribute(a.name, a.value));
            cell.innerHTML = src.innerHTML;
        }

        setSortValue(tr, 'qr');
        setSortValue(tr, 'brand');
        tr._hay = null;                    // search cache ng inventory_groups.js
        // Unit sa loob ng group ay hindi sariling row ng DataTables (ang group ang ina-update)
        if (!tr.classList.contains('inv-unit-row')) table.row(tr).invalidate('dom').draw(false);

        tr.classList.remove('inv-row-new');
        void tr.offsetWidth;               // para maulit ang highlight animation
        tr.classList.add('inv-row-new');
        detail.handled = true;
    });
});
