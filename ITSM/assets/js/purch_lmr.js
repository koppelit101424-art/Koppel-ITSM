/*
 * ============================================================================
 *  PURCHASING LMR PAGE - table, filter, Details, bulk update
 * ============================================================================
 *  ANO ITO : Lahat ng galaw ng Purchasing LMR page
 *            (shared/purchasing/lmr_list.php), kapareho ng IT LMR:
 *              1. DataTable + status chips (may bilang) + filter ▾
 *                 + Compact / Expand
 *                 [search] [filter ▾] [⤢] ............ [CSV] [+ Create LMR]
 *              2. Click sa row -> Details pop-up na may ‹ › (at ← →)
 *                 Purchasing: diretsong i-edit sa form -> Save Changes
 *                   (ticket/includes/assign_request.php)
 *              3. ⋮ ng bawat row: View, Open full page, Edit, Print LMR
 *              4. Purchasing: checkbox -> bulk bar sa ibaba ->
 *                 Bulk Update pop-up (ticket/includes/bulk_update_requests.php)
 *              5. Export CSV (lahat ng nakikita, o ang mga napili)
 *            Pagka-save: kinukuha ang bagong row sa server
 *            (ticket/includes/purch_rows.php) at pinapalitan, walang reload.
 *
 *  GAMIT   : <script src="../assets/js/purch_lmr.js"></script> sa dulo ng
 *            lmr_list.php. Kailangan: jQuery, DataTables, Bootstrap,
 *            toast.js (showToast), confirm_modal.js (itsmConfirm),
 *            table_view_mode.js, at window.PURCH = { me, isPurchasing,
 *            defaultCompany }
 *
 *  DATA    : ISANG <tr> BAWAT LMR; data-items (JSON ng bawat item) mula sa
 *            purch_lmr_row_html() sa shared/purchasing/purch_table.php.
 *            Item pa rin ang unit ng Details, Update, Bulk at CSV; ▸ sa LMR
 *            row = ipakita ang mga item nito (child row).
 *
 *  OUTPUT  : Walang return. Binabago ang table at ang mga pop-up.
 * ============================================================================
 */
jQuery(function ($) {
    const cfg     = window.PURCH || {};
    /* data-perm para sa mga button na ginagawa dito (perm_gate.js ang nagla-lock) */
    const permAttr = name => (cfg.perm && cfg.perm[name]) ? ' data-perm="' + cfg.perm[name] + '"' : '';
    const tableEl = document.getElementById('requestsTable');
    if (!tableEl) return;

    const toast   = (msg, type) => window.showToast ? showToast(msg, type) : alert(msg);
    // ---------------------------------------------------------------------
    //  ISANG ROW BAWAT LMR: ang <tr data-items='[...]'> ay may JSON ng bawat
    //  item. Item pa rin ang unit ng Details, Update, Bulk at CSV.
    // ---------------------------------------------------------------------
    const itemsCache = new WeakMap();
    const rowItems = tr => {
        if (!tr || !tr.dataset || !tr.dataset.items) return [];
        let v = itemsCache.get(tr);
        if (!v) { try { v = JSON.parse(tr.dataset.items); } catch (_) { v = []; } itemsCache.set(tr, v); }
        return v;
    };
    let itemIndex = new Map();                               // item id -> { d, tr }
    const itemData = id => (itemIndex.get(String(id)) || {}).d || null;
    const rowData  = tr => rowItems(tr)[0] || null;          // unang item ng LMR row
    // Mga item na pumasa sa filter (itinatakda ng search filter sa ibaba)
    const passItems = tr => tr && tr._pass ? tr._pass : rowItems(tr);
    const escH    = s => String(s == null ? '' : s).replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const FINAL   = 'final po approved';

    // =====================================================================
    //  1. DATATABLE + FILTER
    // =====================================================================
    // Ayos ng column (dapat tugma sa purch_lmr_row_html sa purch_table.php)
    const COLUMNS = (cfg.isPurchasing ? ['select'] : []).concat(['lmr', 'requester', 'department', 'item',
        'category', 'description', 'qty', 'po', 'purchaser', 'urgency', 'status', 'order', 'created',
        'days', 'needed', 'actions']);

    const table = $(tableEl).DataTable({
        pageLength: 25,
        lengthMenu: [10, 25, 50, 100, 500, 1000, 5000],
        order: [[COLUMNS.indexOf('lmr'), 'desc']],
        autoWidth: false,
        columns: COLUMNS.map(name => {
            if (name === 'select')  return { name, orderable: false, searchable: false, className: 'inv-check-cell' };
            if (name === 'actions') return { name, orderable: false, searchable: false };
            return { name };
        }),
        dom: "<'row mb-3 align-items-center g-2'<'col-lg-6'f><'col-lg-6 inv-toolbar'>>" +
             "<'row dt-row'<'col-12'tr>>" +
             "<'row mt-2 align-items-center'<'col-md-5'i><'col-md-7'p>>",
        language: {
            search: '',
            searchPlaceholder: 'Search LMR, PO, item, requester…',
            emptyTable: 'No purchasing requests yet.',
            zeroRecords: 'No requests match your search or filter.'
        },
        // [search] [filter] [Compact|Expand] ........ [Export CSV] [+ Create LMR]
        initComplete: function () {
            const wrap  = document.getElementById('requestsTable_wrapper');
            const slot  = wrap.querySelector('.inv-toolbar');
            const lbl   = wrap.querySelector('.dataTables_filter label');
            const btns  = document.getElementById('purchToolbarButtons');
            const fdrop = document.getElementById('purchFilterDropdown');
            const vtog  = document.getElementById('purchViewToggle');
            if (btns && slot) slot.appendChild(btns);
            if (lbl && fdrop) { lbl.after(fdrop); if (vtog) fdrop.after(vtog); }
        },
        // [25 ▾] Showing 1 to 25 of 300 entries
        infoCallback: function (settings, start, end, max, total) {
            const len = this.api().page.len();
            const options = settings.aLengthMenu.map(n =>
                `<option value="${n}"${n === len ? ' selected' : ''}>${n}</option>`).join('');
            const select = `<select class="form-select form-select-sm inv-len-select" aria-label="Rows per page">${options}</select>`;
            if (total === 0) return `${select} No entries`;
            const filtered = total !== max ? ` <span class="text-muted">(filtered from ${max})</span>` : '';
            return `${select} Showing ${start} to ${end} of ${total} entries${filtered}`;
        }
    });

    $(document).on('change', '#requestsTable_wrapper .inv-len-select', function () {
        table.page.len(parseInt(this.value, 10)).draw();
    });

    // Status chips + filter ▾ (sa browser lang; walang reload)
    let activeStatus = '';
    let extra = {};
    $.fn.dataTable.ext.search.push(function (settings, data, index) {
        if (settings.nTable !== tableEl) return true;
        const tr = settings.aoData[index] && settings.aoData[index].nTr;
        if (!tr) return false;
        // Pumapasa ang LMR kapag may KAHIT ISANG item na tugma
        tr._pass = rowItems(tr).filter(itemPasses);
        return tr._pass.length > 0;
    });

    function itemPasses(d) {
        const st = d.status;
        if (activeStatus === 'not_final') { if (st === FINAL) return false; }
        else if (activeStatus && st !== activeStatus) return false;
        if (!Object.keys(extra).length) return true;
        const low = v => String(v || '').toLowerCase().trim();
        if (extra.view === 'assigned' && d.purchaser_id !== cfg.me) return false;
        if (extra.company && low(d.company) !== extra.company) return false;
        if (extra.department && low(d.department) !== extra.department) return false;
        if (extra.priority && d.priority !== extra.priority) return false;
        if (extra.order_status && d.order_status !== extra.order_status) return false;
        if (extra.category && String(d.category_id) !== extra.category) return false;
        if (extra.created_from && (!d.created_iso || d.created_iso < extra.created_from)) return false;
        if (extra.created_to && (!d.created_iso || d.created_iso > extra.created_to)) return false;
        return true;
    }

    document.querySelectorAll('.lmr-filter').forEach(btn => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('.lmr-filter').forEach(b => b.classList.toggle('active', b === btn));
            activeStatus = btn.dataset.status || '';
            table.draw();
        });
    });

    const filterForm = document.getElementById('purchFilterForm');
    const filterBtn  = document.getElementById('purchFilterBtn');
    function applyFilter() {
        extra = {};
        new FormData(filterForm).forEach((v, k) => { if (String(v).trim() !== '') extra[k] = String(v); });
        filterBtn.querySelector('.inv-filter-dot').classList.toggle('d-none', !Object.keys(extra).length);
        table.draw();
    }
    filterForm.addEventListener('submit', e => {
        e.preventDefault();
        applyFilter();
        bootstrap.Dropdown.getOrCreateInstance(filterBtn).hide();
    });
    document.getElementById('purchFilterReset').addEventListener('click', e => {
        e.preventDefault();
        filterForm.reset();
        applyFilter();
    });
    // Gaya ng dati: naka-select agad ang sariling company (Purchasing tools)
    const companySel = document.getElementById('pfCompany');
    if (companySel && cfg.defaultCompany && companySel.querySelector('option[value="' + CSS.escape(cfg.defaultCompany) + '"]')) {
        companySel.value = cfg.defaultCompany;
        applyFilter();
    }

    function refreshCounts() {
        // Ilang LMR ang may item na ganitong status
        const counts = { '': 0, not_final: 0 };
        table.rows().nodes().each(tr => {
            const st = new Set(rowItems(tr).map(d => d.status));
            counts[''] += 1;
            st.forEach(k => { counts[k] = (counts[k] || 0) + 1; });
            if ([...st].some(k => k !== FINAL)) counts.not_final += 1;
        });
        document.querySelectorAll('.lmr-count').forEach(el => { el.textContent = counts[el.dataset.countFor] || 0; });
    }

    // ---------------------------------------------------------------------
    //  Mga tulong sa rows
    // ---------------------------------------------------------------------
    const rowNode = id => (itemIndex.get(String(id)) || {}).tr || null;     // LMR row ng isang item
    const lmrNode = key => table.rows().nodes().toArray().find(tr => tr.dataset.lmr === key) || null;
    function reindex() {
        itemIndex = new Map();
        table.rows().nodes().each(tr => rowItems(tr).forEach(d => itemIndex.set(String(d.id), { d, tr })));
    }
    reindex();

    /*
     * ---------------------------------------------------------------------
     *  postForm()  -> POST sa endpoint, laging JSON ang sagot
     * ---------------------------------------------------------------------
     *  OUTPUT : Promise<data>. Error kapag success=false o hindi JSON
     *           (hal. naubos ang session).
     * ---------------------------------------------------------------------
     */
    function postForm(url, body) {
        return fetch(url, { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(async res => {
                const text = await res.text();
                let data;
                try { data = JSON.parse(text); }
                catch (_) {
                    throw new Error(res.redirected || /page=login/.test(res.url)
                        ? 'Your session has expired. Please log in again.'
                        : 'Unexpected server response. Please reload the page and try again.');
                }
                if (!res.ok || data.success === false) throw new Error(data.message || 'Something went wrong. Please try again.');
                return data;
            });
    }

    /*
     * ---------------------------------------------------------------------
     *  refreshRows()  -> kunin ang bagong <tr> sa server at palitan
     * ---------------------------------------------------------------------
     *  DATA   : ids - mga request_id na binago
     *  OUTPUT : Promise; napalitan ang rows (nabura kung hindi na makita)
     * ---------------------------------------------------------------------
     */
    // Para sa ibang script (hal. Create LMR pop-up): kunin / idagdag ang rows
    window.PURCH_TABLE = { refreshRows: ids => refreshRows(ids), rowNode: id => rowNode(id) };

    function refreshRows(ids) {
        extraCache.clear(); extraFor = '';                 // Items / Activity: kunin ulit (tumatakbo lang pagkatapos ng page load)
        filesCache.clear(); filesFor = '';
        return fetch('ticket/includes/purch_rows.php?ids=' + encodeURIComponent(ids.join(',')),
                     { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(r => r.json())
            .then(res => {
                if (!res.success) throw new Error(res.message || 'Could not refresh the table.');
                const rows = res.rows || {};
                const tpl  = document.createElement('tbody');
                // Nabura / hindi na makita: alisin ang LMR row kapag hindi na ibinalik
                (res.missing || []).forEach(id => {
                    const old = rowNode(id);
                    if (old && !(old.dataset.lmr in rows)) { expanded.delete(old.dataset.lmr); table.row(old).child.remove(); table.row(old).remove(); }
                });
                // Palitan ang buong LMR row (kasama lahat ng item nito)
                Object.keys(rows).forEach(key => {
                    tpl.innerHTML = rows[key];
                    const fresh = tpl.firstElementChild;
                    const old = lmrNode(key);
                    if (old) { table.row(old).child.remove(); table.row(old).remove(); }   // nananatili sa "expanded" 
                    table.row.add(fresh);
                });
                reindex();
                if (currentId) currentRow = rowNode(currentId);
                table.draw(false);
                reopenChildren();
                refreshCounts();
                refreshSelection();
            });
    }

    // =====================================================================
    //  2. PAGPILI (CHECKBOX) + BULK BAR  (Purchasing lang)
    // =====================================================================
    const selected = new Set();
    const checkAll = document.getElementById('purchCheckAll');
    const bar = document.createElement('div');
    if (cfg.isPurchasing) {
        bar.id = 'purchBulkBar';
        bar.className = 'inv-bulk-bar';
        bar.setAttribute('role', 'toolbar');
        bar.setAttribute('aria-label', 'Bulk actions for selected requests');
        bar.innerHTML = `
            <span class="inv-bulk-count"><b id="purchSelCount">0</b> selected</span>
            <span class="inv-bulk-sep"></span>
            <button type="button" class="inv-bulk-btn" data-bulk="select-all"   title="Select all shown" aria-label="Select all shown"><i class="bi bi-check2-square"></i></button>
            <button type="button" class="inv-bulk-btn" data-bulk="unselect-all" title="Unselect all"     aria-label="Unselect all"><i class="bi bi-square"></i></button>
            <span class="inv-bulk-sep"></span>
            <button type="button" class="inv-bulk-btn" data-bulk="update"${permAttr('bulk')} title="Update selected" aria-label="Update selected"><i class="bi bi-pencil-square"></i></button>
            <button type="button" class="inv-bulk-btn" data-bulk="export"${permAttr('export')} title="Export selected (CSV)" aria-label="Export selected as CSV"><i class="bi bi-filetype-csv"></i></button>
            <span class="inv-bulk-sep"></span>
            <button type="button" class="inv-bulk-btn" data-bulk="cancel" title="Cancel (Esc)" aria-label="Cancel selection"><i class="bi bi-x-lg"></i></button>`;
        document.body.appendChild(bar);
    }

    // Mga LMR row na pumasa sa filter, at ang mga item nila (ayos ng table)
    const filteredRows  = () => table.rows({ search: 'applied', order: 'applied' }).nodes().toArray();
    const filteredItems = () => filteredRows().flatMap(passItems);
    const selectedItems = () => table.rows({ order: 'applied' }).nodes().toArray()
        .flatMap(tr => rowItems(tr).filter(d => selected.has(String(d.id))));

    function refreshSelection() {
        if (!cfg.isPurchasing) return;
        selected.forEach(id => { if (!itemIndex.has(id)) selected.delete(id); });
        table.rows().nodes().each(tr => {
            const ids = rowItems(tr).map(d => String(d.id));
            const n = ids.filter(id => selected.has(id)).length;
            const box = tr.querySelector('.purch-lmr-check');
            if (box) { box.checked = n > 0 && n === ids.length; box.indeterminate = n > 0 && n < ids.length; }
            tr.classList.toggle('inv-row-selected', n > 0);
            const child = table.row(tr).child();
            if (child && child.length) {
                $(child).find('.purch-item-check').each(function () {
                    this.checked = selected.has(this.value);
                    this.closest('.purch-ci').classList.toggle('is-picked', this.checked);
                });
            }
        });
        const visible = filteredItems().map(d => String(d.id));
        const picked  = visible.filter(id => selected.has(id)).length;
        if (checkAll) {
            checkAll.checked = visible.length > 0 && picked === visible.length;
            checkAll.indeterminate = picked > 0 && picked < visible.length;
        }
        document.getElementById('purchSelCount').textContent = selected.size + ' item' + (selected.size === 1 ? '' : 's');
        bar.classList.toggle('show', selected.size > 0);
    }
    function selectFiltered(on) {
        filteredItems().forEach(d => on ? selected.add(String(d.id)) : selected.delete(String(d.id)));
        refreshSelection();
    }
    function clearSelection() { selected.clear(); refreshSelection(); }

    if (cfg.isPurchasing) {
        // Click kahit saan sa checkbox cell: pipili lang (hindi bubuksan ang request)
        document.addEventListener('click', e => {
            // (Ang checkbox ng item sa loob ng ▸ ay nasa <label>: kusa nang kini-click ng browser)
            const cell = e.target.closest('#requestsTable .inv-check-cell');
            if (!cell) return;
            e.stopPropagation();
            const box = cell.querySelector('input[type="checkbox"]');
            if (box && e.target !== box) box.click();
        }, true);
        tableEl.addEventListener('change', e => {
            if (e.target === checkAll) { selectFiltered(checkAll.checked); return; }
            // LMR row: lahat ng item nito
            if (e.target.classList.contains('purch-lmr-check')) {
                const tr = e.target.closest('tr');
                rowItems(tr).forEach(d => e.target.checked ? selected.add(String(d.id)) : selected.delete(String(d.id)));
                refreshSelection();
            }
            // Isang item (sa loob ng ▸)
            if (e.target.classList.contains('purch-item-check')) {
                e.target.checked ? selected.add(e.target.value) : selected.delete(e.target.value);
                refreshSelection();
            }
        });
        table.on('draw', refreshSelection);
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape' && selected.size && !document.querySelector('.modal.show')) clearSelection();
        });
        bar.addEventListener('click', e => {
            const btn = e.target.closest('[data-bulk]');
            if (!btn) return;
            switch (btn.dataset.bulk) {
                case 'select-all':   selectFiltered(true); break;
                case 'unselect-all':
                case 'cancel':       clearSelection(); break;
                case 'update':       openBulk(); break;
                case 'export':       exportCSV(selectedItems(), 'purchasing_requests_selected'); break;
            }
        });
    }

    // =====================================================================
    //  2b. ▸ MGA ITEM NG LMR (child row sa ilalim ng LMR row)
    // =====================================================================
    //  Bawat item: sariling status, purchaser, urgency, PO at petsa.
    //  Click sa item -> Details ng item na iyon. Malabo ang item na hindi
    //  tugma sa filter (pero makikita pa rin).
    // ---------------------------------------------------------------------
    const expanded = new Set();                              // LMR No. na nakabukas
    function childHtml(tr) {
        const pass = new Set(passItems(tr).map(d => d.id));
        const owner = (rowItems(tr)[0] || {}).requestor;          // requester na nasa LMR row
        return '<div class="purch-child" role="list" aria-label="Items of ' + escH(tr.dataset.lmr) + '">'
            + rowItems(tr).map((d, i) => `
            <div class="purch-ci${pass.has(d.id) ? '' : ' is-dim'}${selected.has(String(d.id)) ? ' is-picked' : ''}${d.id === currentId ? ' is-current' : ''}"
                 role="listitem" tabindex="0" data-item="${d.id}" title="View this item">
                ${cfg.isPurchasing ? `<label class="purch-ci-check" title="Select this item"><input type="checkbox" class="form-check-input purch-item-check" value="${d.id}"${selected.has(String(d.id)) ? ' checked' : ''} aria-label="Select ${escH(d.item)}"></label>` : ''}
                <span class="purch-ci-no">${i + 1}</span>
                <div class="purch-ci-main">
                    <span class="purch-ci-name">${escH(d.item)}</span>
                    <span class="purch-ci-sub">${escH([d.quantity + ' ' + d.uom, d.category].filter(x => String(x).trim()).join(' · '))}</span>
                    ${d.requestor !== owner ? '<span class="purch-ci-sub purch-ci-other"><i class="bi bi-person me-1"></i>Requested by ' + escH(d.requestor) + '</span>' : ''}
                </div>
                <div class="purch-ci-col"><span class="purch-ci-lbl">Assigned to</span>${d.purchaser_id === 1 ? '<span class="purch-unassigned">Unassigned</span>' : escH(d.purchaser)}</div>
                <div class="purch-ci-col purch-ci-narrow"><span class="purch-ci-lbl">Urgency</span>${d.priority ? '<span class="lmr-status lmr-tone-' + escH(d.priority_tone) + '">' + escH(d.priority_label) + '</span>' : '—'}</div>
                <div class="purch-ci-col"><span class="purch-ci-lbl">Status</span><span class="lmr-status lmr-tone-${escH(d.status_tone)}">${escH(d.status_label)}</span>${d.order_status !== 'n/a' ? '<span class="purch-ci-sub">' + escH(d.order_label) + '</span>' : ''}</div>
                <div class="purch-ci-col purch-ci-narrow"><span class="purch-ci-lbl">PO</span>${d.po ? escH(d.po) : '—'}</div>
                <div class="purch-ci-col purch-ci-narrow"><span class="purch-ci-lbl">Needed</span>${escH(d.needed || '—')}</div>
                <span class="purch-ci-open">View <i class="bi bi-chevron-right"></i></span>
            </div>`).join('') + '</div>';
    }
    function openChild(tr) {
        if (rowItems(tr).length < 2) return;
        table.row(tr).child(childHtml(tr), 'purch-child-row').show();
        expanded.add(tr.dataset.lmr);
        tr.classList.add('is-open');
        const b = tr.querySelector('.purch-expand');
        if (b) { b.setAttribute('aria-expanded', 'true'); b.title = 'Hide items'; }
    }
    function closeChild(tr) {
        if (!tr) return;
        table.row(tr).child.hide();
        expanded.delete(tr.dataset.lmr);
        tr.classList.remove('is-open');
        const b = tr.querySelector('.purch-expand');
        if (b) { b.setAttribute('aria-expanded', 'false'); b.title = 'Show items'; }
    }
    function toggleChild(tr) { table.row(tr).child.isShown() ? closeChild(tr) : openChild(tr); }
    /* Pagkatapos ng filter / palit ng row: i-render ulit ang mga nakabukas */
    function reopenChildren() {
        table.rows().nodes().each(tr => { if (expanded.has(tr.dataset.lmr) && !table.row(tr).child.isShown()) openChild(tr); });
    }
    // Pagkatapos ng filter / sort: i-render ulit ang nakabukas (malabo ang item na hindi tugma)
    table.on('draw', () => {
        table.rows({ page: 'current' }).nodes().each(tr => {
            if (table.row(tr).child.isShown()) table.row(tr).child(childHtml(tr), 'purch-child-row').show();
        });
    });

    // =====================================================================
    //  3. ROW CLICK + ⋮ MENU
    // =====================================================================
    function printLmr(d) {
        window.open('ticket/includes/print_purch_request.php?lmr_no=' + encodeURIComponent(d.lmr_no), '_blank');
    }
    const firstItem = tr => (passItems(tr)[0] || rowItems(tr)[0] || {}).id;

    $(tableEl).on('click', 'tbody tr', function (e) {
        // Item sa loob ng ▸
        const ci = e.target.closest('.purch-ci');
        if (ci) {
            if (e.target.closest('input, label')) return;
            openDetails(+ci.dataset.item);
            return;
        }
        const a = e.target.closest('[data-purch-action]');
        if (a) {
            e.preventDefault();
            const d = rowData(this);
            if (a.dataset.purchAction === 'view')   openDetails(firstItem(this));
            if (a.dataset.purchAction === 'expand') openChild(this);
            if (a.dataset.purchAction === 'print' && d) printLmr(d);
            return;
        }
        if (e.target.closest('.purch-expand')) { toggleChild(this); return; }
        if (e.target.closest('a, button, .dropdown, input, .inv-check-cell')) return;
        if (!this.dataset.items) return;                   // "No entries" row
        openDetails(firstItem(this));
    });
    // Keyboard: Enter sa item ng ▸
    tableEl.addEventListener('keydown', e => {
        const ci = e.target.closest && e.target.closest('.purch-ci');
        if (ci && (e.key === 'Enter' || e.key === ' ') && !e.target.closest('input')) { e.preventDefault(); openDetails(+ci.dataset.item); }
    });

    // =====================================================================
    //  4. DETAILS POP-UP na may ‹ › at ← →
    // =====================================================================
    const detailsEl    = document.getElementById('purchDetailsModal');
    const detailsModal = bootstrap.Modal.getOrCreateInstance(detailsEl);
    let currentRow = null;                               // LMR row ng nakabukas na item
    let currentId  = null;                               // item na nakabukas
    let original   = {};                                 // halaga pagbukas (para sa Save)
    let saving     = false;

    // ‹ ›: lahat ng item (na pumasa sa filter) ayon sa ayos ng table
    const navItems = () => filteredItems().map(d => d.id);
    const cur = () => currentId ? itemData(currentId) : null;
    const el = id => document.getElementById(id);

    // Text ng Details (— kapag wala). Lahat ng [data-f] na may ganitong pangalan.
    function setField(name, value) {
        const empty = value == null || String(value).trim() === '';
        detailsEl.querySelectorAll('[data-f="' + name + '"]').forEach(f => {
            f.classList.toggle('lmr-empty', empty);
            f.textContent = empty ? '—' : String(value);
        });
    }

    /*
     * ---------------------------------------------------------------------
     *  fillSteps()  -> progress stepper ng status (at ng order)
     * ---------------------------------------------------------------------
     *  DATA   : d - data-purch ng row
     *  OUTPUT : .is-done / .is-current sa mga hakbang; Order steps kapag
     *           Final PO; pulang banner kapag Rejected, abo kapag Closed
     * ---------------------------------------------------------------------
     */
    function markSteps(list, value) {
        const steps = Array.from(list.querySelectorAll('.pd-step'));
        const at = steps.findIndex(li => li.dataset.step === value);
        steps.forEach((li, i) => {
            li.classList.toggle('is-done', at >= 0 && i < at);
            li.classList.toggle('is-current', i === at);
        });
    }
    function fillSteps(d) {
        const steps = el('purchSteps'), order = el('purchOrderSteps'), flag = el('purchFlag');
        const rejected = d.status === 'rejected', closed = d.status === 'closed';
        steps.classList.toggle('is-stopped', rejected);
        markSteps(steps, closed ? FINAL : d.status);
        // "Step 3 of 7" sa kanan ng Progress
        const all = steps.querySelectorAll('.pd-step');
        const at = Array.from(all).findIndex(li => li.dataset.step === d.status);
        el('purchStepMeta').textContent = rejected ? 'Rejected' : closed ? 'Completed'
                                        : at >= 0 ? 'Step ' + (at + 1) + ' of ' + all.length : '';
        if (closed) steps.querySelectorAll('.pd-step').forEach(li => { li.classList.add('is-done'); li.classList.remove('is-current'); });
        const showOrder = d.status === FINAL || (closed && d.order_status !== 'n/a');
        order.classList.toggle('d-none', !showOrder);
        if (showOrder) markSteps(order, d.order_status);
        flag.className = 'pd-flag' + (rejected ? ' is-red' : closed ? ' is-slate' : ' d-none');
        flag.innerHTML = rejected ? '<i class="bi bi-x-octagon me-1"></i>This request was <b>rejected</b>.'
                       : closed   ? '<i class="bi bi-archive me-1"></i>This request is <b>closed</b>.' : '';
    }

    function fillDetails(id) {
        const d = itemData(id);
        if (!d) return;
        currentId  = d.id;
        currentRow = rowNode(d.id);
        table.rows().nodes().each(r => r.classList.remove('lmr-row-current'));
        if (currentRow) currentRow.classList.add('lmr-row-current');
        tableEl.querySelectorAll('.purch-ci.is-current').forEach(x => x.classList.remove('is-current'));
        const ci = tableEl.querySelector('.purch-ci[data-item="' + d.id + '"]');
        if (ci) ci.classList.add('is-current');

        el('purchDTitle').textContent = d.lmr_no + ' · ' + d.item;
        el('purchDSub').textContent = 'Purchasing LMR #' + d.id + (d.po ? ' · PO ' + d.po : '');

        // Status at Urgency pill ng ITEM (kapareho ng kulay sa table)
        const pPill = el('purchDPriority'), sPill = el('purchDStatus');
        pPill.className = d.priority ? 'lmr-status lmr-tone-' + d.priority_tone : 'd-none';
        pPill.textContent = d.priority ? d.priority_label : '';
        sPill.className = 'lmr-status lmr-tone-' + d.status_tone;
        sPill.textContent = d.status_label;

        setField('requestor', d.requestor);
        // Initials ng requester sa avatar (hal. "Juan Dela Cruz" -> "JC")
        const parts = String(d.requestor || '').trim().split(/\s+/).filter(Boolean);
        el('purchDAvatar').textContent = parts.length ? (parts[0][0] + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase() : '?';
        setField('company', d.company);
        setField('department', d.department);
        setField('qty', d.quantity ? d.quantity + ' ' + (d.uom || '') : '');
        setField('needed', d.needed);
        setField('created', d.created);
        setField('days', d.days + ' working day' + (d.days === 1 ? '' : 's'));
        el('purchDaysFact').classList.toggle('is-late', d.days > 15);
        setField('item', d.item);
        setField('category', d.category);
        setField('description', d.description);
        setField('remarks', d.remarks);
        setField('purchaser', d.purchaser_id === 1 ? 'Unassigned' : d.purchaser);
        setField('po', d.po);
        setField('order', d.order_status !== 'n/a' ? d.order_label : '');
        fillSteps(d);

        // Mga gawain sa ibaba
        el('purchDFull').href = '?page=ticket/view_purch_request&request_id=' + encodeURIComponent(d.id);
        el('purchDEdit').href = '?page=ticket/includes/edit_request&request_id=' + encodeURIComponent(d.id);
        el('purchDEdit').classList.toggle('d-none', !d.can_edit);
        el('purchDPrint').classList.toggle('d-none', !d.can_print);
        el('purchDExport').href = 'ticket/export_purch_activity.php?request_id=' + encodeURIComponent(d.id);
        detailsEl.querySelectorAll('[data-f-lmr]').forEach(x => { x.textContent = d.lmr_no; });
        loadExtra(d);

        if (cfg.isPurchasing) fillUpdate(d);
        updateNav();
    }

    function updateNav() {
        const ids = navItems();
        const i = ids.indexOf(currentId);
        el('purchNavCounter').textContent = i >= 0 ? (i + 1) + ' / ' + ids.length + ' items' : '';
        el('purchPrevBtn').disabled = i <= 0;
        el('purchNextBtn').disabled = i < 0 || i >= ids.length - 1;
    }

    function step(dir) {
        if (saving) return;
        if (isDirty() && !confirm('Discard your unsaved changes?')) return;
        const ids = navItems();
        const i = ids.indexOf(currentId);
        const next = ids[i + dir];
        if (i < 0 || next === undefined) return;
        // Lumipat ng page kapag nasa ibang page ang LMR ng susunod na item
        const rowsAll = filteredRows();
        const at = rowsAll.indexOf(rowNode(next));
        const page = Math.floor(at / table.page.len());
        if (at >= 0 && page !== table.page()) table.page(page).draw(false);
        fillDetails(next);
    }

    function openDetails(id) {
        if (!itemData(id)) return;
        showTab('details');                                  // laging sa Details kapag bagong bukas
        fillDetails(id);
        detailsModal.show();
    }

    // ---------------------------------------------------------------------
    //  TABS: Details | Items in this LMR | Activity
    // ---------------------------------------------------------------------
    //  Items + Activity: ticket/includes/lmr_details.php (isang beses bawat
    //  LMR; nililinis ang cache tuwing may na-save -> refreshRows)
    // ---------------------------------------------------------------------
    const extraCache = new Map();                            // request_id -> Promise<data>
    let extraFor = '';                                       // lmr_no na nakapakita

    function showTab(name) {
        detailsEl.querySelectorAll('.pd-tab').forEach(t => {
            const on = t.dataset.ptab === name;
            t.classList.toggle('active', on);
            t.setAttribute('aria-selected', on ? 'true' : 'false');
            t.tabIndex = on ? 0 : -1;
        });
        detailsEl.querySelectorAll('.pd-pane').forEach(p => p.classList.toggle('active', p.dataset.ppane === name));
        const body = detailsEl.querySelector('.modal-body');
        if (body) body.scrollTop = Math.min(body.scrollTop, detailsEl.querySelector('.pd-tabs').offsetTop - 12);
    }
    detailsEl.querySelectorAll('.pd-tab').forEach(t => t.addEventListener('click', () => showTab(t.dataset.ptab)));

    function loadExtra(d) {
        loadFiles(d);
        const key = String(d.id);                            // bawat item (may sariling Goods Received)
        if (extraFor !== key) resetCompose();
        const fresh = extraFor !== key;
        extraFor = key;
        if (fresh) {
            el('pdCountItems').textContent = '…';
            el('pdCountActivity').textContent = '…';
            el('pdItemsList').innerHTML = '<div class="pd-empty"><span class="spinner-border spinner-border-sm me-2"></span>Loading…</div>';
            el('pdActivityList').innerHTML = '<li class="pd-empty"><span class="spinner-border spinner-border-sm me-2"></span>Loading…</li>';
        }
        if (!extraCache.has(key)) {
            extraCache.set(key, fetch('ticket/includes/lmr_details.php?id=' + encodeURIComponent(d.id),
                                      { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(r => r.json())
                .then(res => { if (!res.success) throw new Error(res.message || 'Could not load.'); return res; })
                .catch(err => { extraCache.delete(key); throw err; }));
        }
        extraCache.get(key)
            .then(res => { if (extraFor === key) renderExtra(res, d.id); })
            .catch(err => {
                if (extraFor !== key) return;
                const msg = '<div class="pd-empty text-danger"><i class="bi bi-exclamation-triangle me-1"></i>' + escH(err.message) + '</div>';
                el('pdItemsList').innerHTML = msg;
                el('pdActivityList').innerHTML = '<li>' + msg + '</li>';
                el('pdCountItems').textContent = '!';
                el('pdCountActivity').textContent = '!';
            });
    }

    function renderExtra(res, currentId) {
        renderGoods(res.goods);
        const items = res.items || [], acts = res.activity || [];
        el('pdCountItems').textContent = items.length;
        el('pdCountActivity').textContent = acts.length;

        el('pdItemsList').innerHTML = items.map((it, i) => `
            <button type="button" class="pd-litem${it.id === currentId ? ' is-current' : ''}" data-goto="${it.id}" role="listitem"
                    ${it.id === currentId ? 'aria-current="true"' : ''}>
                <span class="pd-litem-no">${i + 1}</span>
                <span class="pd-litem-main">
                    <span class="pd-litem-name">${escH(it.item)}${it.id === currentId ? '<span class="pd-litem-here">Viewing</span>' : ''}</span>
                    <span class="pd-litem-meta">${escH([it.quantity + ' ' + it.uom, it.category, it.needed ? 'Needed ' + it.needed : ''].filter(Boolean).join(' · '))}</span>
                    <span class="pd-litem-meta">${escH(it.purchaser || '—')}${it.po ? ' · PO ' + escH(it.po) : ''}</span>
                </span>
                <span class="pd-litem-side">
                    <span class="lmr-status lmr-tone-${escH(it.status_tone)}">${escH(it.status_label)}</span>
                    ${it.id === currentId ? '' : '<span class="pd-litem-open">View <i class="bi bi-chevron-right"></i></span>'}
                </span>
            </button>`).join('') || '<div class="pd-empty">No other items.</div>';

        // Timeline: pinagsama ayon sa araw
        let lastDay = '';
        el('pdActivityList').innerHTML = acts.length ? acts.map(a => {
            const head = a.day !== lastDay ? '<li class="pd-tl-day">' + escH(new Date(a.day + 'T00:00:00').toLocaleDateString(undefined, { weekday: 'short', month: 'long', day: 'numeric', year: 'numeric' })) + '</li>' : '';
            lastDay = a.day;
            const ini = String(a.who).replace(/,/g, ' ').trim().split(/\s+/).filter(Boolean);
            const initials = ini.length ? (ini[0][0] + (ini.length > 1 ? ini[ini.length - 1][0] : '')).toUpperCase() : '?';
            const changes = (a.changes || []).map(c => `
                <div class="pd-tl-change"><span class="pd-tl-field">${escH(c.label)}</span>
                    ${c.old ? '<span class="pd-tl-old">' + escH(c.old) + '</span><i class="bi bi-arrow-right"></i>' : ''}
                    <span class="pd-tl-new">${escH(c.new || '—')}</span></div>`).join('');
            return head + `
                <li class="pd-tl-item${a.comment && !changes ? ' is-comment' : ''}">
                    <span class="pd-tl-avatar" aria-hidden="true">${escH(initials)}</span>
                    <div class="pd-tl-body">
                        <div class="pd-tl-head"><b>${escH(a.who)}</b>
                            <span class="pd-tl-time">${escH(a.when)}</span></div>
                        ${items.length > 1 ? '<div class="pd-tl-item-name"><i class="bi bi-box me-1"></i>' + escH(a.item) + '</div>' : ''}
                        ${changes}
                        ${a.comment ? '<div class="pd-tl-comment">' + escH(a.comment) + '</div>' : ''}
                    </div>
                </li>`;
        }).join('') : '<li class="pd-empty"><i class="bi bi-chat-square-text d-block mb-1"></i>No activity yet. Changes and comments will appear here.</li>';
    }

    // ---------------------------------------------------------------------
    //  TAB: ATTACHMENTS (Attachments + PO Attachments ng buong LMR)
    // ---------------------------------------------------------------------
    //  Data / upload: ticket/includes/lmr_attachments.php
    //  Card: mini preview (larawan, unang pahina ng PDF, icon ng uri) +
    //  info sa ilalim. Click -> buksan sa bagong tab. Upload: sa loob ng
    //  tab (walang bagong pop-up); PO: Purchasing lang.
    // ---------------------------------------------------------------------
    const FILES_URL  = 'ticket/includes/lmr_attachments.php';
    const filesCache = new Map();                            // lmr_no -> Promise<data>
    let filesFor     = '';
    let filesData    = null;
    const picked     = { attachment: [], po: [] };
    const FTYPES     = ['jpg', 'jpeg', 'png', 'pdf', 'doc', 'docx', 'csv', 'xls', 'xlsx', 'xlsm', 'xlsb', 'xlt', 'xltx', 'xltm', 'ods'];
    const fSection   = kind => detailsEl.querySelector('[data-files-kind="' + kind + '"]');
    const fmtBytes   = b => b == null ? '' : b < 1024 ? b + ' B' : b < 1048576 ? Math.round(b / 1024) + ' KB' : (b / 1048576).toFixed(1) + ' MB';
    const fKind = ext => ['jpg', 'jpeg', 'png'].includes(ext) ? 'image' : ext === 'pdf' ? 'pdf' : ['doc', 'docx'].includes(ext) ? 'word' : ext === 'csv' ? 'csv' : 'sheet';
    const fIcon = { image: 'bi-file-earmark-image', pdf: 'bi-file-earmark-pdf', word: 'bi-file-earmark-word', csv: 'bi-filetype-csv', sheet: 'bi-file-earmark-spreadsheet' };
    const fLabel = { image: 'Image', pdf: 'PDF document', word: 'Word document', csv: 'CSV file', sheet: 'Spreadsheet' };

    let filesReq = 0;                                        // request na pinagbuksan ng upload
    function loadFiles(d) {
        if (d.id !== filesReq) { filesReq = d.id; closeUploader('attachment'); closeUploader('po'); }
        const key = d.lmr_no;
        if (filesFor !== key) {
            filesFor = key;
            ['attachment', 'po'].forEach(k => { closeUploader(k); fSection(k).querySelector('[data-files-list]').innerHTML = '<li class="pd-empty"><span class="spinner-border spinner-border-sm me-2"></span>Loading…</li>'; });
            el('pdCountFiles').textContent = '…';
        }
        if (!filesCache.has(key)) {
            filesCache.set(key, fetch(FILES_URL + '?id=' + encodeURIComponent(d.id), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(r => r.json())
                .then(res => { if (!res.success) throw new Error(res.message || 'Could not load the attachments.'); return res; })
                .catch(err => { filesCache.delete(key); throw err; }));
        }
        filesCache.get(key)
            .then(res => { if (filesFor === key) renderFilesTab(res); })
            .catch(err => {
                if (filesFor !== key) return;
                el('pdCountFiles').textContent = '!';
                ['attachment', 'po'].forEach(k => { fSection(k).querySelector('[data-files-list]').innerHTML = '<li class="pd-empty text-danger">' + escH(err.message) + '</li>'; });
            });
    }

    function fileCard(f, multi) {
        const kind = fKind(f.ext), missing = f.size == null;
        const thumb = missing
            ? '<div class="pd-fthumb-icon is-missing"><i class="bi bi-file-earmark-x"></i><span>File not found</span></div>'
            : kind === 'image' ? `<img src="${escH(f.url)}" alt="" loading="lazy">`
            : kind === 'pdf'   ? `<iframe src="${escH(f.url)}#toolbar=0&navpanes=0&scrollbar=0&view=FitH" title="Preview of ${escH(f.name)}" tabindex="-1" loading="lazy"></iframe>`
            : `<div class="pd-fthumb-icon is-${kind}"><i class="bi ${fIcon[kind]}"></i><span>${escH((f.ext || '').toUpperCase())}</span></div>`;
        return `
            <li class="pd-fcard pd-fk-${kind}${missing ? ' is-missing' : ''}" title="${escH(f.name)}">
                <a class="pd-fthumb" ${missing ? 'aria-disabled="true"' : `href="${escH(f.url)}" target="_blank" rel="noopener"`} aria-label="Open ${escH(f.name)}">
                    ${thumb}${missing ? '' : '<span class="pd-fthumb-open"><i class="bi bi-box-arrow-up-right"></i>Open</span>'}
                </a>
                <div class="pd-finfo">
                    <div class="pd-fname">${escH(f.name)}</div>
                    <div class="pd-fmeta"><i class="bi ${fIcon[kind]}"></i>${escH(fLabel[kind])}${f.size != null ? ' · ' + fmtBytes(f.size) : ''}</div>
                    ${multi ? `<div class="pd-fmeta"><i class="bi bi-box"></i>Item #${f.item_no} · ${escH(f.item)}</div>` : ''}
                    <div class="pd-fmeta pd-fdate">${escH(f.uploaded)}</div>
                </div>
            </li>`;
    }

    function renderFilesTab(res) {
        filesData = res;
        const multi = res.item_count > 1;
        [['attachment', res.attachments || [], 'No attachments yet.'], ['po', res.po || [], 'No PO attachments yet.']].forEach(([k, list, empty]) => {
            const sec = fSection(k);
            sec.querySelector('[data-files-count]').textContent = list.length;
            sec.querySelector('[data-files-list]').innerHTML = list.length ? list.map(f => fileCard(f, multi)).join('')
                : '<li class="pd-empty"><i class="bi bi-inbox d-block mb-1"></i>' + empty + '</li>';
        });
        el('pdCountFiles').textContent = (res.attachments || []).length + (res.po || []).length;
    }

    // --- Upload sa loob ng tab ---
    function openUploader(kind) {
        const sec = fSection(kind), d = cur();
        if (!d) return;
        picked[kind] = [];
        sec.querySelector('[data-files-uploader]').classList.remove('d-none');
        sec.querySelector('[data-files-add]').classList.add('d-none');
        sec.querySelector('[data-files-err]').textContent = '';
        sec.querySelector('[data-files-target]').innerHTML = filesData && filesData.item_count > 1
            ? '<i class="bi bi-box me-1"></i>Will be added to: <b>' + escH(d.item) + '</b>' : '';
        renderPicked(kind);
    }
    function closeUploader(kind) {
        const sec = fSection(kind);
        if (!sec) return;
        picked[kind] = [];
        sec.querySelector('[data-files-uploader]').classList.add('d-none');
        const add = sec.querySelector('[data-files-add]');
        if (add) add.classList.remove('d-none');
    }
    function renderPicked(kind) {
        const sec = fSection(kind), list = picked[kind];
        sec.querySelector('[data-files-picked]').innerHTML = list.map((f, i) => `
            <li><i class="bi ${fIcon[fKind((f.name.split('.').pop() || '').toLowerCase())]}"></i><span class="pd-up-name">${escH(f.name)}</span>
                <small>${fmtBytes(f.size)}</small>
                <button type="button" class="pd-up-rm" data-picked-rm="${i}" aria-label="Remove ${escH(f.name)}"><i class="bi bi-x-lg"></i></button></li>`).join('');
        const go = sec.querySelector('[data-files-go]');
        go.disabled = !list.length;
        go.innerHTML = '<i class="bi bi-upload me-1"></i>Upload' + (list.length ? ' ' + list.length + ' file' + (list.length === 1 ? '' : 's') : '');
    }
    function pickFiles(kind, fileList) {
        const sec = fSection(kind), errs = [];
        Array.from(fileList).forEach(f => {
            const ext = (f.name.split('.').pop() || '').toLowerCase();
            if (!FTYPES.includes(ext)) { errs.push('"' + f.name + '" is not an allowed file type.'); return; }
            if (picked[kind].some(x => x.name === f.name && x.size === f.size)) return;
            if (picked[kind].length >= 10) { errs.push('You can add a maximum of 10 files at a time.'); return; }
            if (picked[kind].reduce((n, x) => n + x.size, 0) + f.size > 10 * 1048576) { errs.push('"' + f.name + '" would go over the 10 MB total.'); return; }
            picked[kind].push(f);
        });
        sec.querySelector('[data-files-err]').innerHTML = [...new Set(errs)].map(escH).join('<br>');
        renderPicked(kind);
    }

    detailsEl.querySelectorAll('[data-files-kind]').forEach(sec => {
        const kind = sec.dataset.filesKind;
        const add = sec.querySelector('[data-files-add]');
        if (add) add.addEventListener('click', () => openUploader(kind));
        sec.querySelector('[data-files-cancel]').addEventListener('click', () => closeUploader(kind));
        sec.querySelector('[data-files-input]').addEventListener('change', e => { pickFiles(kind, e.target.files); e.target.value = ''; });
        const drop = sec.querySelector('.pd-drop');
        ['dragenter', 'dragover'].forEach(t => drop.addEventListener(t, e => { e.preventDefault(); drop.classList.add('is-over'); }));
        ['dragleave', 'drop'].forEach(t => drop.addEventListener(t, e => { e.preventDefault(); drop.classList.remove('is-over'); }));
        drop.addEventListener('drop', e => { if (e.dataTransfer && e.dataTransfer.files.length) pickFiles(kind, e.dataTransfer.files); });
        sec.querySelector('[data-files-picked]').addEventListener('click', e => {
            const b = e.target.closest('[data-picked-rm]');
            if (b) { picked[kind].splice(+b.dataset.pickedRm, 1); renderPicked(kind); }
        });
        sec.querySelector('[data-files-go]').addEventListener('click', () => {
            const d = cur();
            if (!d || !picked[kind].length) return;
            const go = sec.querySelector('[data-files-go]');
            const fd = new FormData();
            fd.append('id', d.id);
            fd.append('kind', kind);
            picked[kind].forEach(f => fd.append('files[]', f, f.name));
            go.disabled = true;
            go.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Uploading…';
            postForm(FILES_URL, fd)
                .then(res => {
                    toast(res.message || 'Files added.', 'success');
                    filesCache.set(d.lmr_no, Promise.resolve(res));
                    closeUploader(kind);
                    renderFilesTab(res);
                })
                .catch(err => { sec.querySelector('[data-files-err]').textContent = err.message; renderPicked(kind); });
        });
    });

    // ---------------------------------------------------------------------
    //  ACTIVITY: Confirm Goods Received + Add a comment
    // ---------------------------------------------------------------------
    //  Parehong nagse-save sa history (ticket/includes/lmr_details.php POST);
    //  ibinabalik ng server ang bagong Items / Activity, kaya agad lumalabas.
    // ---------------------------------------------------------------------
    let goodsAnswer = '';
    function renderGoods(g) {
        const pending = !!(g && g.pending);
        el('pdGoods').classList.toggle('d-none', !pending);
        el('pdGoodsNotice').classList.toggle('d-none', !pending || !!(g && g.last));
        const last = g && g.last;
        el('pdGoodsLast').classList.toggle('d-none', !last);
        el('pdGoodsLast').innerHTML = last
            ? '<i class="bi ' + (last.answer === 'Yes' ? 'bi-check-circle-fill text-success' : 'bi-x-circle-fill text-danger') + ' me-1"></i>'
              + 'Already confirmed: <b>' + escH(last.answer) + '</b> by ' + escH(last.who) + ' · ' + escH(last.when)
              + '<span class="d-block small text-muted mt-1">You can submit again if something changed.</span>'
            : '';
    }
    function resetCompose() {
        goodsAnswer = '';
        detailsEl.querySelectorAll('[data-goods]').forEach(b => { b.classList.remove('active'); b.setAttribute('aria-checked', 'false'); });
        el('pdGoodsComment').value = '';
        el('pdGoodsErr').textContent = '';
        el('pdComment').value = '';
        checkGoods();
        el('pdCommentPost').disabled = true;
    }
    function checkGoods() {
        el('pdGoodsSubmit').disabled = !goodsAnswer || !el('pdGoodsComment').value.trim();
    }
    detailsEl.querySelectorAll('[data-goods]').forEach(b => b.addEventListener('click', () => {
        goodsAnswer = b.dataset.goods;
        detailsEl.querySelectorAll('[data-goods]').forEach(x => {
            const on = x === b;
            x.classList.toggle('active', on);
            x.setAttribute('aria-checked', on ? 'true' : 'false');
        });
        el('pdGoodsErr').textContent = '';
        checkGoods();
        el('pdGoodsComment').focus();
    }));
    el('pdGoodsComment').addEventListener('input', checkGoods);
    // Hindi Purchasing (walang Update panel): babala rin kapag isinara na may tinype
    if (!cfg.isPurchasing) {
        detailsEl.addEventListener('hide.bs.modal', e => { if (draftDirty() && !confirm('Discard your unsaved comment?')) e.preventDefault(); });
    }
    el('pdComment').addEventListener('input', () => { el('pdCommentPost').disabled = !el('pdComment').value.trim(); });
    el('pdGoodsJump').addEventListener('click', () => {
        showTab('activity');
        el('pdGoods').scrollIntoView({ behavior: 'smooth', block: 'start' });
        const first = detailsEl.querySelector('[data-goods]');
        if (first) first.focus({ preventScroll: true });
    });

    /* I-save sa history, tapos ipakita agad ang bagong activity */
    function postActivity(body, btn, label) {
        const d = cur();
        if (!d) return Promise.reject(new Error('No request selected.'));
        body.append('id', d.id);
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';
        return postForm('ticket/includes/lmr_details.php', body)
            .then(res => {
                toast(res.message || 'Saved.', 'success');
                extraCache.set(String(d.id), Promise.resolve(res));
                // Ibang item ng parehong LMR: kunin ulit ang activity nila sa susunod
                [...extraCache.keys()].forEach(k => { if (k !== String(d.id)) extraCache.delete(k); });
                resetCompose();
                renderExtra(res, d.id);
                return res;
            })
            .finally(() => { btn.innerHTML = label; });
    }
    el('pdGoodsSubmit').addEventListener('click', () => {
        const comment = el('pdGoodsComment').value.trim();
        if (!goodsAnswer || !comment) return;
        const btn = el('pdGoodsSubmit'), label = btn.innerHTML;
        const send = () => postActivity(new URLSearchParams({ action: 'goods_received', answer: goodsAnswer, comment }), btn, label)
            .catch(err => { el('pdGoodsErr').textContent = err.message; checkGoods(); });
        // "No" -> kumpirmahin muna (para hindi mapindot nang hindi sinasadya)
        if (goodsAnswer === 'no' && window.itsmConfirm) {
            itsmConfirm({ title: 'Report a problem with this item?', message: 'You are saying you did NOT receive the item, or it has a problem. Purchasing will see your comment.',
                          items: [comment], confirmText: 'Submit', variant: 'warning' }).then(ok => { if (ok) send(); });
        } else send();
    });
    el('pdCommentPost').addEventListener('click', () => {
        const comment = el('pdComment').value.trim();
        if (!comment) return;
        const btn = el('pdCommentPost'), label = btn.innerHTML;
        postActivity(new URLSearchParams({ action: 'comment', comment }), btn, label)
            .catch(err => { toast(err.message, 'danger'); btn.disabled = false; });
    });

    // Items in this LMR: click -> ipakita ang item na iyon (walang bagong pop-up)
    el('pdItemsList').addEventListener('click', e => {
        const b = e.target.closest('[data-goto]');
        if (!b || b.classList.contains('is-current') || saving) return;
        const tr = itemData(b.dataset.goto);
        if (!tr) { toast('This item is not in the current list. Clear the filters and try again.', 'warning'); return; }
        if (isDirty() && !confirm('Discard your unsaved changes?')) return;
        fillDetails(+b.dataset.goto);
        showTab('details');
    });

    el('purchPrevBtn').addEventListener('click', () => step(-1));
    el('purchNextBtn').addEventListener('click', () => step(1));
    document.addEventListener('keydown', e => {
        if (!detailsEl.classList.contains('show')) return;
        if (e.target.closest && e.target.closest('input, textarea, select, [contenteditable]')) return;
        if (e.key === 'ArrowLeft')  { e.preventDefault(); step(-1); }
        if (e.key === 'ArrowRight') { e.preventDefault(); step(1); }
    });
    detailsEl.addEventListener('hidden.bs.modal', () => { if (currentRow) currentRow.classList.remove('lmr-row-current'); });
    detailsEl.addEventListener('hide.bs.modal', e => { if (saving) e.preventDefault(); });
    el('purchDPrint').addEventListener('click', () => { const d = cur(); if (d) printLmr(d); });

    // ---------------------------------------------------------------------
    //  UPDATE REQUEST (Purchasing): Final PO rules + Save
    // ---------------------------------------------------------------------
    //  Order Status at PO No: Final PO Approved lang; ibang status ->
    //  Order Status = N/A, PO = blangko. Final PO Approved -> kailangan ang PO.
    // ---------------------------------------------------------------------
    const upd = cfg.isPurchasing ? {
        purchaser: el('purchPurchaser'), category: el('purchCategory'), priority: el('purchPriority'),
        status: el('purchStatus'), order: el('purchOrderStatus'), po: el('purchPO'), comment: el('purchComment'),
        save: el('purchSave')
    } : null;

    const current = () => ({
        purchaser: upd.purchaser.value, category: upd.category.value, priority: upd.priority.value,
        status: upd.status.value, order: upd.order.value || 'n/a', po: upd.po.value.trim()
    });
    // updDirty: may binago sa Update Request (para sa Save button)
    // isDirty : updDirty O may tinype sa Activity (para sa babala bago lumipat / magsara)
    const updDirty = () => !!upd && !!currentRow && !upd.status.disabled && (
        Object.keys(original).some(k => current()[k] !== original[k]) || upd.comment.value.trim() !== '');
    const draftDirty = () => !!(el('pdComment').value.trim() || el('pdGoodsComment').value.trim());
    const isDirty = () => updDirty() || draftDirty();

    function finalPoRules() {
        const fin = upd.status.value === FINAL;
        upd.po.disabled = !fin;
        upd.order.disabled = !fin;
        if (!fin) { upd.order.value = 'n/a'; upd.po.value = ''; }
        upd.po.classList.toggle('is-invalid', fin && upd.po.value.trim() === '' && upd.po.dataset.touched === '1');
    }
    /*
     * ---------------------------------------------------------------------
     *  checkSave()  -> i-enable / i-disable ang Save + paliwanag sa itaas
     * ---------------------------------------------------------------------
     *  Naka-disable kapag: wala pang binago (Purchaser, Category, Urgency,
     *  Status, Order Status, PO) AT walang comment; o Final PO na walang
     *  PO Number. HINDI required ang comment: sapat na ang kahit isang
     *  binagong field (o comment lang).
     * ---------------------------------------------------------------------
     */
    function setSaveHint(text, tone) {
        const hint = el('purchSaveHint');
        hint.className = 'pd-save-hint' + (tone ? ' is-' + tone : '');
        hint.innerHTML = text;
    }
    function checkSave() {
        const c = current();
        const missingPo = c.status === FINAL && c.po === '';
        const dirty = updDirty();
        upd.save.disabled = saving || missingPo || !dirty;
        upd.save.title = missingPo ? 'PO Number is required for Final PO Approved.' : '';
        if (saving) setSaveHint('');
        else if (missingPo) setSaveHint('<i class="bi bi-exclamation-circle me-1"></i>Enter the PO Number to save a Final PO Approved request.', 'warn');
        else if (!dirty) setSaveHint('<i class="bi bi-info-circle me-1"></i>No changes yet. Change a field or add a comment to save.');
        else setSaveHint('<i class="bi bi-dot"></i>You have unsaved changes.', 'dirty');
    }

    function fillUpdate(d) {
        // Closed (o status na hindi mapipili): basa lang ang Update Request
        const locked = !d.can_update;
        el('purchLocked').classList.toggle('d-none', !locked);
        el('purchLockedStatus').textContent = d.status_label;
        el('purchUpdateFields').querySelectorAll('input, select, textarea, button').forEach(x => { x.disabled = locked; });
        upd.save.classList.toggle('d-none', locked);
        // Purchaser na hindi na aktibo: pansamantalang option (inaalis sa susunod na row)
        upd.purchaser.querySelectorAll('option[data-temp]').forEach(o => o.remove());
        if (!upd.purchaser.querySelector('option[value="' + d.purchaser_id + '"]')) {
            const o = new Option(d.purchaser + ' (inactive)', String(d.purchaser_id));
            o.dataset.temp = '1';
            upd.purchaser.add(o);
        }
        upd.purchaser.value = String(d.purchaser_id || 1);
        syncPurchaserTitle();
        upd.category.value  = d.category_id ? String(d.category_id) : '';
        upd.priority.value  = d.priority;
        upd.status.value    = d.status;
        upd.order.value     = d.order_status || 'n/a';
        upd.po.value        = d.po;
        upd.comment.value   = '';
        delete upd.po.dataset.touched;
        if (locked) { original = current(); upd.save.disabled = true; setSaveHint('<i class="bi bi-lock me-1"></i>Closed requests cannot be updated here.'); return; }
        finalPoRules();
        original = current();
        upd.save.innerHTML = '<i class="fas fa-save me-1"></i>Save Changes';
        checkSave();
    }

    // Buong pangalan bilang tooltip (kapag "…" ang dulo dahil mahaba)
    function syncPurchaserTitle() {
        const o = upd.purchaser.selectedOptions[0];
        const grp = o && o.parentElement.tagName === 'OPTGROUP' ? ' (' + o.parentElement.label + ')' : '';
        upd.purchaser.title = o ? o.text + grp : '';
    }

    if (upd) {
        upd.purchaser.addEventListener('change', syncPurchaserTitle);
        upd.status.addEventListener('change', () => { finalPoRules(); checkSave(); });
        [upd.purchaser, upd.category, upd.priority, upd.order].forEach(x => x.addEventListener('change', checkSave));
        upd.po.addEventListener('input', () => { upd.po.dataset.touched = '1'; finalPoRules(); checkSave(); });
        upd.comment.addEventListener('input', checkSave);
        el('purchAssignMe').addEventListener('click', () => {
            if (!upd.purchaser.querySelector('option[value="' + cfg.me + '"]')) {
                toast('You are not in the list of active Purchasing staff.', 'warning');
                return;
            }
            upd.purchaser.value = String(cfg.me);
            syncPurchaserTitle();
            checkSave();
        });

        upd.save.addEventListener('click', () => {
            if (!currentRow || saving) return;
            const d = cur();
            const c = current();
            if (c.status === FINAL && c.po === '') {
                upd.po.dataset.touched = '1';
                finalPoRules();
                toast('PO Number is required when the status is Final PO Approved.', 'warning');
                upd.po.focus();
                return;
            }
            const body = new URLSearchParams({
                request_id: d.id, status: c.status, purchaser_id: c.purchaser, priority: c.priority,
                category_id: c.category, order_status: c.order, po_no: c.status === FINAL ? c.po : '',
                comment: upd.comment.value.trim()
            });
            saving = true;
            upd.save.disabled = true;
            upd.save.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';
            postForm('ticket/includes/assign_request.php', body)
                .then(res => {
                    toast(res.message || 'Request updated.', 'success');
                    return refreshRows([d.id]);
                })
                .then(() => { saving = false; if (currentId) fillDetails(currentId); })
                .catch(err => {
                    saving = false;
                    toast(err.message, 'danger');
                    upd.save.innerHTML = '<i class="fas fa-save me-1"></i>Save Changes';
                    checkSave();
                });
        });

        // Huwag mawala ang hindi pa naka-save kapag isinara nang hindi sinasadya
        detailsEl.addEventListener('hide.bs.modal', e => {
            if (!saving && isDirty() && !confirm('Discard your unsaved changes?')) e.preventDefault();
        });
    }

    // =====================================================================
    //  5. BULK UPDATE (Purchasing)
    // =====================================================================
    const bulkEl = document.getElementById('purchBulkModal');
    const bulk = bulkEl ? {
        modal: bootstrap.Modal.getOrCreateInstance(bulkEl), form: el('purchBulkForm'),
        purchaser: el('bulkPurchaser'), category: el('bulkCategory'), priority: el('bulkPriority'),
        status: el('bulkStatus'), order: el('bulkOrderStatus'), po: el('bulkPO'), comment: el('bulkComment'),
        save: el('purchBulkSave')
    } : null;
    let bulkIds = [];
    let bulkBusy = false;

    function bulkFinalPoRules() {
        const fin = bulk.status.value === FINAL;
        bulk.po.disabled = !fin;
        bulk.order.disabled = !fin;
        if (!fin) { bulk.po.value = ''; bulk.order.value = ''; }
    }

    function openBulk() {
        const list = selectedItems();
        if (!list.length) { toast('Please select at least one item.', 'warning'); return; }
        bulkIds = list.map(d => Number(d.id));
        const first = list[0];
        const keys = ['purchaser_id', 'category_id', 'priority', 'status', 'order_status', 'po'];
        const mixed = list.some(x => keys.some(k => String(x[k]) !== String(first[k])));

        // Lahat ay "No Change" sa simula (hindi na kinokopya ang unang napili,
        // para hindi mapatungan ang ibang request, lalo na ang PO Number)
        bulk.form.reset();
        bulkFinalPoRules();
        el('purchBulkCount').textContent = bulkIds.length;
        el('purchBulkMixed').classList.toggle('d-none', !mixed);
        bulk.modal.show();
    }

    if (bulk) {
        bulk.status.addEventListener('change', bulkFinalPoRules);
        bulkEl.addEventListener('hide.bs.modal', e => { if (bulkBusy) e.preventDefault(); });
        bulk.form.addEventListener('submit', e => {
            e.preventDefault();
            if (bulkBusy) return;
            const v = {
                status: bulk.status.value, priority: bulk.priority.value, purchaser_id: bulk.purchaser.value,
                category_id: bulk.category.value, order_status: bulk.order.disabled ? '' : bulk.order.value,
                po_no: bulk.po.disabled ? '' : bulk.po.value.trim(), comment: bulk.comment.value.trim()
            };
            if (Object.values(v).every(x => x === '')) { toast('Change at least one field, or write a comment.', 'warning'); return; }
            if (v.status === FINAL && v.po_no === '') { toast('PO Number is required when the status is Final PO Approved.', 'warning'); bulk.po.focus(); return; }

            const run = () => {
                const body = new URLSearchParams(v);
                bulkIds.forEach(id => body.append('request_ids[]', id));
                bulkBusy = true;
                window.itsmBusy && itsmBusy(bulk.save, true);
                return postForm('ticket/includes/bulk_update_requests.php', body)
                    .then(res => {
                        toast(res.message || 'Requests updated.', 'success');
                        bulkBusy = false;
                        bulk.modal.hide();
                        clearSelection();
                        return refreshRows(bulkIds);
                    })
                    .catch(err => { toast(err.message, 'danger'); })
                    .finally(() => { bulkBusy = false; window.itsmBusy && itsmBusy(bulk.save, false); });
            };
            const msg = 'Update ' + bulkIds.length + ' selected request' + (bulkIds.length === 1 ? '' : 's') + '? Emails are sent for status changes.';
            if (window.itsmConfirm) itsmConfirm({ title: 'Update selected requests?', message: msg, confirmText: 'Update', onConfirm: run });
            else if (confirm(msg)) run();
        });
    }

    // =====================================================================
    //  6. EXPORT CSV (lahat ng nakikita, o ang mga napili)
    // =====================================================================
    const CSV_COLS = [
        ['Request ID', 'id'], ['LMR No.', 'lmr_no'], ['PO No.', 'po'], ['Company', 'company'],
        ['Requested By', 'requestor'], ['Department', 'department'], ['Item', 'item'], ['Category', 'category'],
        ['Description', 'description'], ['Quantity', 'quantity'], ['UoM', 'uom'], ['Assigned To', 'purchaser'],
        ['Urgency', 'priority_label'], ['Status', 'status_label'], ['Order Status', 'order_label'],
        ['Date Created', 'created'], ['Date Needed', 'needed'], ['Days Elapsed', 'days'], ['Remarks', 'remarks']
    ];
    /* items: listahan ng item data (isang linya bawat item) */
    function exportCSV(items, name) {
        if (window.itsmPermGuard && !window.itsmPermGuard(cfg.perm && cfg.perm.export)) return;   // Permissions: Export
        const rows = (items || []).filter(Boolean);
        if (!rows.length) { toast('There are no purchasing requests to export.', 'warning'); return; }
        const cell = v => '"' + String(v == null ? '' : v).replace(/"/g, '""') + '"';
        const lines = [CSV_COLS.map(c => cell(c[0])).join(',')]
            .concat(rows.map(r => CSV_COLS.map(c => cell(r[c[1]])).join(',')));
        const blob = new Blob(['﻿' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = name + '_' + new Date().toISOString().slice(0, 10) + '.csv';
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(a.href), 1000);
        toast(rows.length + ' item' + (rows.length === 1 ? '' : 's') + ' exported.', 'success');
    }
    document.querySelectorAll('[data-purch-page="export"]').forEach(btn => btn.addEventListener('click', () =>
        exportCSV(filteredItems(), 'purchasing_requests')));

    refreshSelection();
});
