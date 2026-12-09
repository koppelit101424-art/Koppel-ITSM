/*
 * ============================================================================
 *  PURCHASING LMR PAGE - table, filter, Details, bulk update
 * ============================================================================
 *  ANO ITO : Lahat ng galaw ng Purchasing LMR page
 *            (shared/purchasing/lmr_list.php), kapareho ng IT LMR:
 *              1. DataTable + status chips (may bilang) + filter ▾
 *                 + Compact / Expand
 *                 [search] [filter ▾] [⤢] ............ [CSV] [+ Create LMR]
 *              2. Click sa row -> Details (BUONG PAGE, walang reload) na may
 *                 Back at Previous / Next (susunod na LMR row; at ← →).
 *                 URL: &lmr=<LMR No.>[&item=<id>], kaya gumagana ang Back
 *                 ng browser, refresh at pag-share ng link.
 *                 Purchasing: Update panel sa kanan ->
 *                   All items      -> ticket/includes/update_lmr.php
 *                   This item only -> ticket/includes/assign_request.php
 *              3. Right-click (o pindutin nang matagal sa phone / tablet) ng bawat row / item:
 *                 Sign / Approve, View, Update, Select, Edit, Cancel LMR (sariling Pending), Print LMR
 *              4. Purchasing: checkbox -> bulk bar sa ibaba ->
 *                 Bulk Update pop-up (ticket/includes/bulk_update_requests.php)
 *              5. Export CSV at Print LMR (lahat ng nakikita, o ang mga napili)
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
        // Request View: sa akin | walang purchaser | isang purchaser (user_id)
        if (extra.view === 'assigned' && d.purchaser_id !== cfg.me) return false;
        if (extra.view === 'unassigned' && d.purchaser_id > 1) return false;
        if (/^\d+$/.test(extra.view || '') && d.purchaser_id !== +extra.view) return false;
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
    // Purchaser (nasa listahan ng puwedeng i-assign): "Assigned to Me" agad.
    // Lahat ng naka-assign sa kanya ang makikita (walang company filter). Reset = All Requests.
    const viewSel = document.getElementById('pfView');
    const mineFirst = !!(viewSel && cfg.mineFirst);
    if (mineFirst) {
        viewSel.value = 'assigned';
        applyFilter();
    }
    // Gaya ng dati: naka-select agad ang sariling company (Purchasing tools)
    const companySel = document.getElementById('pfCompany');
    if (!mineFirst && companySel && cfg.defaultCompany && companySel.querySelector('option[value="' + CSS.escape(cfg.defaultCompany) + '"]')) {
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
    // Link na may lumang reference (REQ-…) kahit may LMR No. na
    const refNode = key => /^REQ-/.test(key || '') ? table.rows().nodes().toArray().find(tr => (rowItems(tr)[0] || {}).ref === key) || null : null;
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
    window.PURCH_TABLE = { refreshRows: ids => refreshRows(ids), rowNode: id => rowNode(id), live: (ids, full) => liveUpdate(ids, full),
                           shownIds: () => filteredItems().map(d => d.id) };

    /*
     * liveUpdate() -> bagong data galing sa iba (live_tables.js)
     * DATA : ids - mga nabagong item; full - habulin lahat mula sa huling sync
     * Hindi ginagalaw ang Update form na may hindi pa naka-save.
     */
    let since = (cfg.now || 0) - 2;
    function liveUpdate(ids, full) {
        if (saving) return Promise.resolve();
        const openId = viewOpen ? currentId : null, dirty = viewOpen && isDirty();
        const before = new Map(table.rows().nodes().toArray().map(tr => [tr.dataset.lmr, tr.dataset.items]));
        return refreshRows(ids, full ? since : 0).then(() => {
            table.rows().nodes().each(tr => {
                if (before.get(tr.dataset.lmr) === tr.dataset.items) return;
                tr.classList.add('lmr-row-flash');
                setTimeout(() => tr.classList.remove('lmr-row-flash'), 2200);
            });
            if (viewOpen && openId && currentRow && !dirty && before.get(currentRow.dataset.lmr) !== currentRow.dataset.items) { fillDetails(openId); setUrl(false); }
            else if (viewOpen) updateNav();
        });
    }

    function refreshRows(ids, from) {
        extraCache.clear(); extraFor = '';                 // Items / Activity: kunin ulit (tumatakbo lang pagkatapos ng page load)
        filesCache.clear(); filesFor = '';
        return fetch('ticket/includes/purch_rows.php?ids=' + encodeURIComponent(ids.join(',')) + (from > 0 ? '&since=' + from : ''),
                     { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(r => r.json())
            .then(res => {
                if (!res.success) throw new Error(res.message || 'Could not refresh the table.');
                if (from > 0 && res.now) since = res.now - 2;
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
                    // Nabigyan ng LMR No. (REQ-… -> KOP-…): alisin ang row na may lumang susi
                    rowItems(fresh).forEach(d => {
                        const was = rowNode(d.id);
                        if (was && was !== old && was.dataset.lmr !== key && table.row(was).any()) {
                            if (expanded.delete(was.dataset.lmr)) expanded.add(key);
                            table.row(was).child.remove();
                            table.row(was).remove();
                        }
                    });
                    if (old) { table.row(old).child.remove(); table.row(old).remove(); }   // nananatili sa "expanded" 
                    table.row.add(fresh);
                });
                reindex();
                if (currentId) currentRow = rowNode(currentId);
                table.draw(false);
                if (viewOpen && !currentRow) { toast('This LMR is no longer in your list.', 'warning'); hideView(true); }
                reopenChildren();
                refreshCounts();
                refreshSelection();
            });
    }

    // =====================================================================
    //  2. PAGPILI (CHECKBOX) + BULK BAR  (Purchasing lang)
    // =====================================================================
    const selected = new Set();
    let viewOpen = false;                                    // bukas ba ang Details (buong page)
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
            <button type="button" class="inv-bulk-btn" data-bulk="print"${permAttr('print')} title="Print selected LMRs" aria-label="Print selected LMRs"><i class="bi bi-printer"></i></button>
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
        bar.classList.toggle('show', selected.size > 0 && !viewOpen);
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
            if (e.key === 'Escape' && selected.size && !viewOpen && !document.querySelector('.modal.show')) clearSelection();
        });
        bar.addEventListener('click', e => {
            const btn = e.target.closest('[data-bulk]');
            if (!btn) return;
            switch (btn.dataset.bulk) {
                case 'select-all':   selectFiltered(true); break;
                case 'unselect-all':
                case 'cancel':       clearSelection(); break;
                case 'update':       openBulk(); break;
                case 'print':        printMany(selectedItems(), false); break;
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
    function toggleChild(tr) { table.row(tr).child.isShown() ? closeChild(tr) : openChild(tr); allButtons(); }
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

    /*
     * EXPAND ALL / COLLAPSE ALL (iisang button): mga LMR na may maraming item.
     * May nakabukas -> "Collapse all LMRs" (isara lahat); wala -> "Expand all LMRs"
     * (buksan ang mga tugma sa search / filter / tab ngayon, lahat ng page).
     */
    const multi = sel => table.rows(sel || {}).nodes().toArray().filter(tr => rowItems(tr).length > 1);
    const allBtn = document.getElementById('purchAllToggle');
    let anyOpen = false;
    function allButtons() {
        const list = multi({ search: 'applied' });
        anyOpen = list.some(tr => table.row(tr).child.isShown());
        document.getElementById('purchAllBtns').classList.toggle('d-none', !list.length);
        allBtn.innerHTML = anyOpen ? '<i class="bi bi-arrows-collapse"></i><span>Collapse all LMRs</span>' : '<i class="bi bi-arrows-expand"></i><span>Expand all LMRs</span>';
        allBtn.title = anyOpen ? 'Show one row per LMR' : 'Show the items of every LMR in the list';
        allBtn.setAttribute('aria-pressed', String(anyOpen));
    }
    allBtn.addEventListener('click', () => {
        if (anyOpen) multi().forEach(closeChild);
        else multi({ search: 'applied' }).forEach(tr => { if (!table.row(tr).child.isShown()) openChild(tr); });
        allButtons();
    });
    table.on('draw', allButtons);

    // =====================================================================
    //  3. ROW CLICK + ⋮ MENU
    // =====================================================================
    function printLmr(d) {
        window.open('ticket/includes/print_purch_request.php?lmr_no=' + encodeURIComponent(d.lmr_no), '_blank');
    }
    /*
     * ---------------------------------------------------------------------
     *  printMany()  -> maraming LMR sa iisang print (bawat LMR: sariling page)
     * ---------------------------------------------------------------------
     *  DATA   : items - mga item; buong LMR ng bawat isa ang ipi-print
     *           ask   - kumpirmahin muna kapag marami (button ng page)
     * ---------------------------------------------------------------------
     */
    const PRINT_MAX = 50;                                    // kapareho ng PURCH_PRINT_MAX sa print_request.php
    function printMany(items, ask) {
        if (window.itsmPermGuard && !window.itsmPermGuard(cfg.perm && cfg.perm.print)) return;   // Permissions: Print
        const byLmr = new Map();                             // isang request_id bawat LMR
        (items || []).forEach(d => { if (!byLmr.has(d.lmr_no)) byLmr.set(d.lmr_no, d.id); });
        const n = byLmr.size;
        if (!n) { toast('There are no LMRs to print.', 'warning'); return; }
        if (n > PRINT_MAX) { toast('You can print up to ' + PRINT_MAX + ' LMRs at a time (' + n + ' now). Use the search or filter, or select the LMRs to print.', 'warning'); return; }
        const open = () => window.open('ticket/includes/print_purch_request.php?ids=' + [...byLmr.values()].join(','), '_blank');
        if (!ask || n === 1 || !window.itsmConfirm) { open(); return; }
        itsmConfirm({ title: 'Print ' + n + ' LMRs?', message: 'All LMRs shown in the table will open in one print file, one LMR per form.',
                      confirmText: 'Print', variant: 'primary' }).then(ok => { if (ok) open(); });
    }
    const firstItem = tr => (passItems(tr)[0] || rowItems(tr)[0] || {}).id;

    $(tableEl).on('click', 'tbody tr', function (e) {
        // Item sa loob ng ▸
        const ci = e.target.closest('.purch-ci');
        if (ci) {
            if (e.target.closest('input, label')) return;
            openDetails(+ci.dataset.item, 'item');
            return;
        }
        const a = e.target.closest('[data-purch-action]');
        if (a) {
            e.preventDefault();
            const d = rowData(this);
            if (a.dataset.purchAction === 'view')   openDetails(firstItem(this), 'lmr');
            if (a.dataset.purchAction === 'expand') openChild(this);
            if (a.dataset.purchAction === 'cancel') openCancel(rowItems(this), null);
            if (a.dataset.purchAction === 'delete') openDelete(rowItems(this), null);
            if (a.dataset.purchAction === 'print' && d) printLmr(d);
            return;
        }
        if (e.target.closest('.purch-expand')) { toggleChild(this); return; }
        if (e.target.closest('a, button, .dropdown, input, .inv-check-cell')) return;
        if (!this.dataset.items) return;                   // "No entries" row
        openDetails(firstItem(this), 'lmr');
    });
    // Keyboard: Enter sa item ng ▸
    tableEl.addEventListener('keydown', e => {
        const ci = e.target.closest && e.target.closest('.purch-ci');
        if (ci && (e.key === 'Enter' || e.key === ' ') && !e.target.closest('input')) { e.preventDefault(); openDetails(+ci.dataset.item, 'item'); }
    });

    // =====================================================================
    //  3b. RIGHT-CLICK MENU (LMR row, o item sa loob ng ▸)
    // =====================================================================
    //  Laging nakalista ang Cancel: kapag hindi puwede, naka-disable at may
    //  dahilan (cancel_why galing sa server).
    // ---------------------------------------------------------------------
    const cm = document.createElement('div');
    cm.id = 'purchContextMenu';
    cm.className = 'lmr-context-menu';
    cm.setAttribute('role', 'menu');
    document.body.appendChild(cm);
    let cmFor = null;                                        // { tr, one (item o null) }
    function hideMenu() {
        if (!cmFor) return;
        cm.classList.remove('show');
        tableEl.querySelectorAll('.purch-cm-on').forEach(x => x.classList.remove('purch-cm-on'));
        cmFor = null;
    }
    // Bakit hindi puwedeng kanselahin ang buong LMR ('' = puwede)
    function cancelWhy(items) {
        const live = items.filter(x => x.status !== 'cancelled');
        if (!live.length) return 'Already cancelled';
        const bad = live.find(x => x.cancel_why);
        return bad ? bad.cancel_why : '';
    }
    // Edit LMR (edit_lmr.php): buong LMR lang; bakit hindi puwede (null = huwag ipakita)
    const EDIT_HIDE = ['Only the creator or the requestor can edit', 'You have no permission to edit'];
    function editWhy(items) {
        items = items.filter(x => x.status !== 'cancelled');            // na-cancel na item: hindi kasama sa Edit
        if (!items.length || EDIT_HIDE.includes(items[0].edit_why)) return null;
        const bad = items.find(x => !x.can_edit);
        return bad ? (bad.edit_why || 'Cannot be edited') : '';
    }
    /* Buksan ang Edit LMR pop-up (purch_lmr_create.js); luma: hiwalay na page */
    function openEditLmr(id) {
        if (window.purchEditLmr) { window.purchEditLmr(id); return; }
        const u = '?page=ticket/includes/edit_request&request_id=' + encodeURIComponent(id);
        if (window.itsmNav) itsmNav.go(u); else location.href = u;
    }
    function cmLink(act, icon, label, opt) {
        opt = opt || {};
        return `<a href="#" role="menuitem" data-cm="${act}"${opt.why ? ' class="is-off" aria-disabled="true"' : opt.danger ? ' class="text-danger"' : ''}${opt.perm && !opt.why ? permAttr(opt.perm) : ''}>
            <i class="fas ${icon}${opt.danger || opt.why ? '' : ' text-secondary'}"></i><span class="lmr-cm-txt">${escH(label)}${opt.why ? '<small>' + escH(opt.why) + '</small>' : ''}</span></a>`;
    }
    // Archive / Unarchive: buong LMR lang (hindi sa item ng ▸), Purchasing na may Update
    function archiveLink(tr, one, items) {
        if (one || !items[0].can_archive || !window.purchBucket) return '';
        const tab = purchBucket(tr);
        if (tab === 'archived') return cmLink('unarchive', 'fa-box-open', 'Unarchive', { perm: 'update' });
        if (tab === 'closed' || tab === 'rejected') return '';
        return cmLink('archive', 'fa-box-archive', 'Archive', { perm: 'update' });
    }
    function setArchived(items, on) {
        const d = items[0];
        postForm('ticket/includes/archive_lmr.php', new URLSearchParams({ lmr_no: d.lmr_no, do: on ? 'archive' : 'unarchive' }))
            .then(res => { toast(res.message || 'Saved.', 'success'); return refreshRows(items.map(x => x.id)); })
            .catch(err => toast(err.message, 'danger'));
    }
    tableEl.addEventListener('contextmenu', e => {
        if (e.target.closest('input, .dropdown-menu')) return;
        const ci = e.target.closest('.purch-ci');
        const one = ci ? itemData(+ci.dataset.item) : null;
        const tr = one ? rowNode(one.id) : e.target.closest('tbody tr[data-lmr]');
        if (!tr) return;
        const items = rowItems(tr);
        if (!items.length) return;
        e.preventDefault();
        hideMenu();
        cmFor = { tr, one };
        const many = items.length > 1, target = one || items[0], list = one ? [one] : items;
        const picked = list.every(x => selected.has(String(x.id)));
        const item = one && many;                            // isang item ng maraming-item na LMR
        cm.innerHTML = `<div class="lmr-cm-title">${escH(target.lmr_label || target.lmr_no)}${one ? ' · ' + escH(one.item) : many ? ' · ' + items.length + ' items' : ' · ' + escH(target.item)}</div>`
            + (!one && tr.dataset.paStage ? cmLink('pa_sign', 'fa-signature', tr.dataset.paStage === 'approve' ? 'Approve' : 'Sign') : '')   // purch_approval.js
            + cmLink('view', 'fa-eye', item ? 'View item' : 'View details')
            + (!one && many ? cmLink('expand', 'fa-list', table.row(tr).child.isShown() ? 'Hide items' : 'Show the ' + items.length + ' items') : '')
            + (cfg.isPurchasing && list.some(x => x.can_update) ? cmLink('update', 'fa-arrows-rotate', item ? 'Update item' : 'Update status', { perm: 'update' }) : '')
            + (editWhy(items) !== null ? cmLink('edit', 'fa-pen', 'Edit LMR', { perm: 'edit', why: editWhy(items) }) : '')
            + (target.can_print ? cmLink('print', 'fa-print', 'Print LMR', { perm: 'print' }) : '')
            + (cfg.isPurchasing ? cmLink('select', picked ? 'fa-square' : 'fa-square-check', picked ? 'Unselect' : 'Select') : '')
            + archiveLink(tr, one, items)
            + (!one && items[0].can_ask && window.paAskOpen ? cmLink('ask', 'fa-file-signature', 'Ask for signature…') : '')
            + '<hr>' + cmLink('cancel', 'fa-ban', item ? 'Cancel item' : 'Cancel LMR', { danger: true, perm: 'cancel', why: item ? one.cancel_why : cancelWhy(items) })
            + (cfg.canDelete ? cmLink('delete', 'fa-trash', item ? 'Delete item' : 'Delete LMR', { danger: true }) : '');
        tr.classList.add('purch-cm-on');
        cm.classList.add('show');
        // Keyboard (Menu key): walang posisyon ng mouse -> sa row
        const r = tr.getBoundingClientRect();
        const cx = e.clientX || r.left + 60, cy = e.clientY || r.top + 20;
        const w = cm.offsetWidth, h = cm.offsetHeight;
        const left = cx + w > innerWidth - 8 ? cx - w : cx, top = cy + h > innerHeight - 8 ? cy - h : cy;
        cm.style.left = Math.max(8, left) + scrollX + 'px';
        cm.style.top  = Math.max(8, top) + scrollY + 'px';
        cm.querySelector('a').focus({ preventScroll: true });
    });
    // ---------------------------------------------------------------------
    //  PINDUTIN NANG MATAGAL (phone / tablet, walang right-click):
    //  ~0.5 s na hawak sa row -> kaparehong menu. Hindi tutuloy ang tap
    //  (hindi bubukas ang details). Kapag gumalaw ang daliri (scroll), kanselado.
    //  Android: may sarili itong contextmenu sa long-press -> isa lang ang lalabas.
    // ---------------------------------------------------------------------
    const HOLD_MS = 500, HOLD_MOVE = 10;
    let hold = null;                                         // { timer, x, y, target, fired }
    const holdCancel = () => { if (hold) clearTimeout(hold.timer); };
    tableEl.addEventListener('touchstart', e => {
        holdCancel();
        hold = null;
        if (e.touches.length !== 1 || e.target.closest('input, a, button, .purch-expand')) return;
        const t = e.touches[0];
        const target = e.target;
        if (!target.closest('tbody tr[data-lmr], .purch-ci')) return;
        hold = { x: t.clientX, y: t.clientY, target, fired: false };
        hold.timer = setTimeout(() => {
            if (!hold || hold.fired) return;
            hold.fired = true;
            if (navigator.vibrate) navigator.vibrate(15);
            hold.target.dispatchEvent(new MouseEvent('contextmenu', { bubbles: true, cancelable: true, clientX: hold.x, clientY: hold.y }));
        }, HOLD_MS);
    }, { passive: true });
    tableEl.addEventListener('touchmove', e => {
        if (!hold || hold.fired) return;
        const t = e.touches[0];
        if (Math.abs(t.clientX - hold.x) > HOLD_MOVE || Math.abs(t.clientY - hold.y) > HOLD_MOVE) { holdCancel(); hold = null; }
    }, { passive: true });
    tableEl.addEventListener('touchend', e => {
        holdCancel();
        if (hold && hold.fired && e.cancelable) e.preventDefault();   // walang click pagkatapos (hindi bubukas ang details / hindi sasara ang menu)
    }, { passive: false });
    tableEl.addEventListener('touchcancel', () => { holdCancel(); hold = null; });
    // Sariling long-press ng browser (Android): huwag nang ulitin ang sa atin
    tableEl.addEventListener('contextmenu', e => { if (hold && !hold.fired && e.isTrusted) { holdCancel(); hold.fired = true; } }, true);

    cm.addEventListener('click', e => {
        const a = e.target.closest('[data-cm]');
        if (!a || !cmFor) return;
        e.preventDefault();
        if (a.classList.contains('is-off') || a.closest('.perm-locked')) return;
        const { tr, one } = cmFor, items = rowItems(tr), act = a.dataset.cm;
        hideMenu();
        const want = one ? 'item' : 'lmr', id = one ? one.id : firstItem(tr);
        if (act === 'view') openDetails(id, want);
        if (act === 'pa_sign') { const b = tr.querySelector('[data-pa-open]'); if (b) b.click(); }
        if (act === 'expand') toggleChild(tr);
        if (act === 'update') { openDetails(id, want); if (upd && !upd.status.disabled) upd.status.focus(); }
        if (act === 'edit') openEditLmr(items[0].id);
        if (act === 'print') printLmr(items[0]);
        if (act === 'delete') openDelete(items, one && items.length > 1 ? one : null);
        if (act === 'cancel') openCancel(items, one && items.length > 1 ? one : null);
        if (act === 'archive' || act === 'unarchive') setArchived(items, act === 'archive');
        if (act === 'ask' && window.paAskOpen) paAskOpen(items[0].lmr_id);       // purch_approval.js
        if (act === 'select') {
            const list = one ? [one] : items, on = !list.every(x => selected.has(String(x.id)));
            list.forEach(x => on ? selected.add(String(x.id)) : selected.delete(String(x.id)));
            refreshSelection();
        }
    });
    cm.addEventListener('keydown', e => {
        const links = Array.from(cm.querySelectorAll('a')), at = links.indexOf(document.activeElement);
        if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); hideMenu(); }
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            links[(at + (e.key === 'ArrowDown' ? 1 : -1) + links.length) % links.length].focus({ preventScroll: true });
        }
    });
    document.addEventListener('click', e => { if (!cm.contains(e.target)) hideMenu(); });
    document.addEventListener('contextmenu', e => { if (!tableEl.contains(e.target) && !cm.contains(e.target)) hideMenu(); });
    window.addEventListener('scroll', hideMenu, { passive: true });
    table.on('draw', hideMenu);

    // =====================================================================
    //  4. DETAILS (buong page) na may Back, Previous / Next at ← →
    // =====================================================================
    const detailsEl = document.getElementById('purchView');
    const listEl    = document.getElementById('purchListView');
    let currentRow = null;                               // LMR row ng nakabukas na item
    let currentId  = null;                               // item na nakabukas
    let scope      = 'item';                             // 'lmr' = buong LMR (lahat ng item) | 'item' = isang item
    let original   = {};                                 // halaga pagbukas (para sa Save)
    let saving     = false;
    let listScroll = 0;                                  // posisyon ng listahan bago buksan

    // Previous / Next: mga LMR row na pumasa sa filter (ayos ng table). Kapag
    // ang nakabukas ay wala sa filter (hal. galing sa link): lahat ng LMR.
    function navRows() {
        const rows = filteredRows();
        return rows.includes(currentRow) ? rows : table.rows({ order: 'applied' }).nodes().toArray();
    }
    const lmrItems = () => rowItems(currentRow);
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
    /* Buong LMR: ilang item ang nasa bawat hakbang (kapag magkakaiba ang status) */
    function stepCounts(items) {
        detailsEl.querySelectorAll('#purchSteps .pd-step').forEach(li => {
            const old = li.querySelector('.pd-step-n');
            if (old) old.remove();
            const n = items ? items.filter(x => x.status === li.dataset.step).length : 0;
            if (n) li.insertAdjacentHTML('beforeend', '<span class="pd-step-n" title="' + n + ' item' + (n === 1 ? '' : 's') + '">' + n + '</span>');
        });
    }
    function fillSteps(d) {
        const steps = el('purchSteps'), order = el('purchOrderSteps'), flag = el('purchFlag');
        const rejected = d.status === 'rejected', closed = d.status === 'closed', cancelled = d.status === 'cancelled';
        steps.classList.toggle('is-stopped', rejected || cancelled);
        markSteps(steps, closed ? FINAL : d.status);
        // "Step 3 of 7" sa kanan ng Progress
        const all = steps.querySelectorAll('.pd-step');
        const at = Array.from(all).findIndex(li => li.dataset.step === d.status);
        el('purchStepMeta').textContent = rejected ? 'Rejected' : cancelled ? 'Cancelled' : closed ? 'Completed'
                                        : at >= 0 ? 'Step ' + (at + 1) + ' of ' + all.length : '';
        if (closed) steps.querySelectorAll('.pd-step').forEach(li => { li.classList.add('is-done'); li.classList.remove('is-current'); });
        const showOrder = d.status === FINAL || (closed && d.order_status !== 'n/a');
        order.classList.toggle('d-none', !showOrder);
        if (showOrder) markSteps(order, d.order_status);
        flag.className = 'pd-flag' + (rejected ? ' is-red' : closed || cancelled ? ' is-slate' : ' d-none');
        flag.innerHTML = rejected ? '<i class="bi bi-x-octagon me-1"></i>This request was <b>rejected</b>.'
                       : cancelled ? '<i class="bi bi-slash-circle me-1"></i>This request was <b>cancelled</b> by the requestor. See Activity for details.'
                       : closed   ? '<i class="bi bi-archive me-1"></i>This request is <b>closed</b>.' : '';
    }

    // Days Elapsed ng buong LMR (kapareho ng purch_lmr_days() sa purch_table.php)
    function lmrDays(items) {
        const on = items.filter(x => !['rejected', 'cancelled'].includes(x.status));
        const live = on.length ? on : items, open = live.filter(x => !x.days_end);
        return { days: Math.max(...(open.length ? open : live).map(x => x.days)), end: open.length ? '' : live[0].days_end };
    }
    // Pinakamaagang yugto ng LMR (Rejected / Closed lang kapag iyon na lahat)
    function leastItem(items) {
        const order = Array.from(detailsEl.querySelectorAll('#purchSteps .pd-step')).map(li => li.dataset.step);
        const live = items.filter(x => order.includes(x.status));
        return live.sort((a, b) => order.indexOf(a.status) - order.indexOf(b.status))[0] || items[0];
    }
    const uniqOf = (items, key) => [...new Set(items.map(x => String(x[key] == null ? '' : x[key])))];

    /*
     * ---------------------------------------------------------------------
     *  fillDetails()  -> ilagay ang laman ng view
     * ---------------------------------------------------------------------
     *  DATA   : id   - request_id ng item
     *           want - 'lmr' (buong LMR) o 'item'; wala = kung ano ang dati.
     *                  Iisa ang item ng LMR -> laging 'item'
     * ---------------------------------------------------------------------
     */
    function fillDetails(id, want) {
        let d = itemData(id);
        if (!d) return;
        currentRow = rowNode(d.id);
        const items = lmrItems(), many = items.length > 1;
        scope = many ? (want || scope) : 'item';
        const all = scope === 'lmr';
        if (all) d = items[0];
        currentId = d.id;
        detailsEl.classList.toggle('is-lmr', all);
        table.rows().nodes().each(r => r.classList.remove('lmr-row-current'));
        if (currentRow) currentRow.classList.add('lmr-row-current');
        tableEl.querySelectorAll('.purch-ci.is-current').forEach(x => x.classList.remove('is-current'));
        const ci = tableEl.querySelector('.purch-ci[data-item="' + d.id + '"]');
        if (ci && !all) ci.classList.add('is-current');

        const at = items.findIndex(x => x.id === d.id) + 1;
        el('purchDTitle').textContent = d.lmr_label || d.lmr_no;
        // Hindi pa approved: badge sa tabi ng LMR No.
        if (d.no_pending) {
            const off = (currentRow ? lmrItems() : [d]).every(x => ['rejected', 'cancelled'].includes(x.status));
            el('purchDTitle').insertAdjacentHTML('beforeend', ` <span class="lmr-status lmr-tone-amber lmr-pend" title="The LMR number is given once it is approved">${off ? 'Not approved' : 'Not approved yet'}</span>`);
        }
        el('purchDSub').textContent = all ? items.length + ' items in this LMR'
            : (many ? 'Item ' + at + ' of ' + items.length + ' · ' : '') + d.item + (d.po ? ' · PO ' + d.po : '');
        renderScope(items, d);

        // Status at Urgency pill (kapareho ng kulay sa table); buong LMR: buod
        const pPill = el('purchDPriority'), sPill = el('purchDStatus');
        const least = all ? leastItem(items.slice()) : d;
        const stats = all ? uniqOf(items, 'status') : [d.status], prios = all ? uniqOf(items, 'priority') : [d.priority];
        pPill.className = d.priority && prios.length === 1 ? 'lmr-status lmr-tone-' + d.priority_tone : prios.length > 1 ? 'lmr-status lmr-tone-slate' : 'd-none';
        pPill.textContent = prios.length > 1 ? 'Mixed urgency' : d.priority ? d.priority_label : '';
        sPill.className = 'lmr-status lmr-tone-' + (stats.length > 1 ? 'purple' : d.status_tone);
        sPill.textContent = stats.length > 1 ? stats.length + ' statuses' : d.status_label;

        setField('requestor', d.requestor);
        // Initials ng requester sa avatar (hal. "Juan Dela Cruz" -> "JC")
        const parts = String(d.requestor || '').trim().split(/\s+/).filter(Boolean);
        el('purchDAvatar').textContent = parts.length ? (parts[0][0] + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase() : '?';
        setField('company', d.company);
        setField('department', d.department);
        setField('project', d.project);
        setField('form_requestor', d.form_requestor);
        setField('prepared', d.prepared);
        el('purchQtyLbl').textContent = all ? 'Items' : 'Quantity';
        setField('qty', all ? items.length + ' items' : d.quantity ? d.quantity + ' ' + (d.uom || '') : '');
        const first = all ? items.filter(x => x.needed_iso).sort((a, b) => a.needed_iso < b.needed_iso ? -1 : 1)[0] : d;   // pinakamaaga
        setField('needed', first ? first.needed : '');
        setField('created', d.created);
        const dy = all ? lmrDays(items) : { days: d.days, end: d.days_end };
        setField('days', dy.days + ' working day' + (dy.days === 1 ? '' : 's'));
        el('purchDaysFact').classList.toggle('is-done', dy.end === 'done');    // Final PO Approved: huminto na (berde)
        el('purchDaysFact').classList.toggle('is-late', !dy.end && dy.days > 15);
        el('purchDaysFact').title = dy.end === 'done' ? 'From creation to Final PO Approved. No longer counting.' : dy.end ? 'Until it was rejected or cancelled. No longer counting.' : '';
        setField('item', d.item);
        setField('category', d.category);
        setField('description', d.description);
        setField('remarks', d.remarks);
        setField('purchaser', d.purchaser_id === 1 ? 'Unassigned' : d.purchaser);
        setField('po', d.po);
        setField('order', d.order_status !== 'n/a' ? d.order_label : '');
        fillSteps(least);
        stepCounts(stats.length > 1 ? items : null);
        if (stats.length > 1) {
            el('purchStepMeta').textContent = items.length + ' items · ' + stats.length + ' statuses';
            const out = ['rejected', 'closed', 'cancelled'].map(k => [k, items.filter(x => x.status === k).length]).filter(x => x[1]);
            if (out.length) {
                el('purchFlag').className = 'pd-flag is-slate';
                el('purchFlag').innerHTML = '<i class="bi bi-info-circle me-1"></i>' + out.map(x => x[1] + ' item' + (x[1] === 1 ? '' : 's') + ' ' + x[0]).join(' · ');
            }
        }
        if (all) renderItems(items);

        // Mga gawain sa itaas
        // Edit LMR: buong LMR (lahat ng item ay puwede)
        const editAll = currentRow ? lmrItems() : [d];
        el('purchDEdit').dataset.id = d.id;
        el('purchDEdit').classList.toggle('d-none', editWhy(editAll) !== '');
        el('purchDEdit').title = 'Edit this LMR (while Pending)';
        el('purchDCancel').classList.toggle('d-none', !(all ? canCancelLmr(items) : d.can_cancel));
        el('purchDCancel').querySelector('span').textContent = all || !many ? 'Cancel LMR' : 'Cancel item';
        el('purchDCancel').title = all || !many ? 'Cancel LMR' : 'Cancel this item only';
        if (el('purchDDelete')) {
            el('purchDDelete').querySelector('span').textContent = el('purchDDelete').title = all || !many ? 'Delete LMR' : 'Delete item';
        }
        el('purchDPrint').classList.toggle('d-none', !d.can_print);
        el('purchDExport').href = 'ticket/export_purch_activity.php?request_id=' + encodeURIComponent(d.id);
        detailsEl.querySelectorAll('[data-f-lmr]').forEach(x => { x.textContent = d.lmr_label || d.lmr_no; });
        loadExtra(d);

        if (cfg.isPurchasing) fillUpdate(d);
        updateNav();
    }

    // Chips sa itaas: All items | bawat item
    function renderScope(items, d) {
        const box = el('purchScope'), many = items.length > 1;
        box.classList.toggle('d-none', !many);
        box.innerHTML = !many ? '' : `
            <button type="button" class="pd-scope-btn${scope === 'lmr' ? ' active' : ''}" data-scope-go="lmr"${scope === 'lmr' ? ' aria-current="true"' : ''}>
                <i class="bi bi-boxes"></i><span>All items (${items.length})</span></button>`
            + items.map((x, i) => {
                const on = scope === 'item' && x.id === d.id;
                return `<button type="button" class="pd-scope-btn lmr-tone-${escH(x.status_tone)}${on ? ' active' : ''}" data-scope-go="${x.id}"${on ? ' aria-current="true"' : ''} title="${escH(x.item + ' — ' + x.status_label)}">
                    <span class="pd-scope-no">${i + 1}</span><span>${escH(x.item)}</span><i class="pd-scope-dot" aria-hidden="true"></i></button>`;
            }).join('');
        const on = box.querySelector('.active');
        if (on && box.scrollHeight > box.clientHeight) box.scrollTop = Math.max(0, on.offsetTop - box.offsetTop - 48);
    }

    // Listahan ng item (tingin na "All items")
    function renderItems(items) {
        el('pdItemsList').innerHTML = items.map((x, i) => `
            <button type="button" class="pd-litem" data-goto="${x.id}" role="listitem">
                <span class="pd-litem-no">${i + 1}</span>
                <span class="pd-litem-main">
                    <span class="pd-litem-name">${escH(x.item)}</span>
                    ${x.description ? '<span class="pd-litem-meta">' + escH(x.description) + '</span>' : ''}
                    <span class="pd-litem-meta">${escH([x.quantity + ' ' + x.uom, x.category, x.needed ? 'Needed ' + x.needed : ''].filter(v => String(v).trim()).join(' · '))}</span>
                    <span class="pd-litem-meta">${escH(x.purchaser || '—')}${x.po ? ' · PO ' + escH(x.po) : ''}</span>
                </span>
                <span class="pd-litem-side">
                    <span class="lmr-status lmr-tone-${escH(x.status_tone)}">${escH(x.status_label)}</span>
                    ${x.order_status !== 'n/a' ? '<span class="pd-litem-meta">' + escH(x.order_label) + '</span>' : ''}
                    <span class="pd-litem-open">View <i class="bi bi-chevron-right"></i></span>
                </span>
            </button>`).join('');
    }

    function updateNav() {
        const rows = navRows(), i = rows.indexOf(currentRow);
        el('purchNavCounter').textContent = i >= 0 ? (i + 1) + ' of ' + rows.length : '';
        el('purchPrevBtn').disabled = i <= 0;
        el('purchNextBtn').disabled = i < 0 || i >= rows.length - 1;
    }

    const DISCARD = 'Discard your unsaved changes?';
    const okToLeave = () => !isDirty() || confirm(DISCARD);

    // Lipat sa susunod / naunang LMR row
    function step(dir) {
        if (saving) return;
        const rows = navRows(), i = rows.indexOf(currentRow), next = rows[i + dir];
        if (i < 0 || !next || !okToLeave()) return;
        // Sundan ng listahan ang page ng bagong row (para tama pag-Back)
        const at = filteredRows().indexOf(next), page = Math.floor(at / table.page.len());
        if (at >= 0 && page !== table.page()) table.page(page).draw(false);
        fillDetails((rowItems(next)[0] || {}).id, 'lmr');
        markOpened();
        setUrl(false);
        window.scrollTo(0, 0);
    }

    // Lipat ng tingin sa parehong LMR: All items <-> isang item
    function switchTo(id, want) {
        if (saving || (want === scope && id === currentId) || !okToLeave()) return;
        fillDetails(id, want);
        setUrl(false);
    }

    /*
     * ---------------------------------------------------------------------
     *  VIEW + URL  (walang reload)
     * ---------------------------------------------------------------------
     *  openDetails : itago ang listahan, ipakita ang view, bagong history
     *  closeView   : Back button; history.back() kapag galing sa listahan
     *  applyUrl    : sundin ang URL (refresh, link, Back / Forward)
     * ---------------------------------------------------------------------
     */
    /* Binuksan ng user: basa na ang notification ng LMR na ito (notif_bell.js) */
    function markOpened() {
        document.dispatchEvent(new CustomEvent('itsm:opened', { detail: { g: 'purch', ids: lmrItems().map(x => x.id) } }));
    }
    function viewUrl(open) {
        const u = new URL(location.href);
        ['lmr', 'item', 'request_id'].forEach(k => u.searchParams.delete(k));
        u.hash = '';
        const d = cur();
        if (open && d) {
            // Hindi pa approved: walang REQ-… sa address bar (request_id ng unang item na lang)
            if (d.no_pending) u.searchParams.set('request_id', (lmrItems()[0] || d).id);
            else u.searchParams.set('lmr', d.lmr_no);
            if (scope === 'item' && lmrItems().length > 1) u.searchParams.set('item', d.id);
        }
        return u.href.replace(/%2F/gi, '/');
    }
    function setUrl(push) {
        const url = viewUrl(true);
        if (push && 'scrollRestoration' in history) history.scrollRestoration = 'manual';   // tayo ang magbabalik ng scroll
        if (push) history.pushState({ purchView: 1, pushed: 1 }, '', url);
        else if (url !== location.href) history.replaceState(Object.assign({}, history.state || {}, { purchView: 1 }), '', url);
    }
    function showView() {
        if (viewOpen) return;
        listScroll = window.scrollY;
        viewOpen = true;
        listEl.classList.add('d-none');
        detailsEl.classList.remove('d-none');
        refreshSelection();
        window.scrollTo(0, 0);
        el('purchDTitle').focus({ preventScroll: true });
    }
    /* fixUrl: ibalik din ang URL ng listahan (hindi galing sa Back ng browser) */
    function hideView(fixUrl) {
        if (!viewOpen) return;
        if (fixUrl) history.replaceState(Object.assign({}, history.state || {}, { purchView: 0, pushed: 0 }), '', viewUrl(false));
        viewOpen = false;
        detailsEl.classList.add('d-none');
        listEl.classList.remove('d-none');
        resetCompose();
        ['attachment', 'po'].forEach(closeUploader);
        if (upd) { original = current(); upd.comment.value = ''; }
        refreshSelection();
        window.scrollTo(0, listScroll);
        // Ang huling tiningnang row: i-scroll kapag wala sa screen
        if (currentRow && currentRow.isConnected) {
            const r = currentRow.getBoundingClientRect();
            if (r.top < 70 || r.bottom > innerHeight) currentRow.scrollIntoView({ block: 'center' });
        }
        currentId = null;
        extraFor = '';
    }
    function openDetails(id, want) {
        if (!itemData(id)) return;
        showTab('details');                                  // laging sa Details kapag bagong bukas
        fillDetails(id, want || 'lmr');
        setUrl(true);
        showView();
        markOpened();
    }
    if (window.itsmNav && itsmNav.ownHistory) itsmNav.ownHistory();
    /* Notification ng LMR habang nasa page na ito: buksan agad, walang reload */
    document.addEventListener('itsm:open-link', e => {
        let q;
        try { q = new URL(e.detail.url, location.href).searchParams; } catch (_) { return; }
        const id = q.get('request_id');
        if (!id || itsmPageOf(e.detail.url) !== pageParam || !listEl.isConnected) return;
        e.preventDefault();
        if (viewOpen && (saving || !okToLeave())) return;
        const open = () => { if (viewOpen) { showTab('details'); fillDetails(id, 'lmr'); setUrl(false); window.scrollTo(0, 0); markOpened(); } else openDetails(id); };
        if (itemData(id)) { open(); return; }
        refreshRows([id]).catch(() => {}).then(() => {       // bagong LMR na wala pa sa listahan
            if (itemData(id)) open();
            else toast('This LMR was not found, or you do not have access to it.', 'warning');
        });
    });
    let skipAsk = false;                                     // natanong na (Back button)
    function closeView() {
        if (saving || !okToLeave()) return;
        const st = history.state || {};
        if (st.pushed) { skipAsk = true; history.back(); }
        else hideView(true);
    }
    function applyUrl() {
        const q = new URLSearchParams(location.search);
        const lmr = q.get('lmr'), item = q.get('item'), req = q.get('request_id');
        if (!lmr && !req) { hideView(false); return; }
        const tr = lmr ? (lmrNode(lmr) || refNode(lmr)) : rowNode(req);
        if (!tr) {
            toast('This LMR was not found, or you do not have access to it.', 'warning');
            hideView(false);
            history.replaceState(history.state, '', viewUrl(false));
            return;
        }
        const one = item && rowItems(tr).find(d => String(d.id) === item);
        if (!viewOpen) showTab('details');
        fillDetails(one ? one.id : rowItems(tr)[0].id, one ? 'item' : 'lmr');
        setUrl(false);
        showView();
        markOpened();
    }
    window.addEventListener('popstate', () => {
        const page = itsmPageOf();
        if (page !== pageParam) return;                      // ibang page: page_nav.js na ang bahala
        if (viewOpen && !skipAsk && (saving || !okToLeave())) {
            setUrl(true);                                    // ayaw umalis: ibalik ang URL
            return;
        }
        skipAsk = false;
        applyUrl();
    });
    const pageParam = itsmPageOf();
    // Link palabas ng page (sidebar atbp.) o pagsara ng tab habang may hindi pa naka-save
    let leaving = false;
    document.addEventListener('click', e => {
        if (!viewOpen || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey) return;
        const a = e.target.closest && e.target.closest('a[href]');
        if (!a || a.target === '_blank' || /^(#|javascript:)/.test(a.getAttribute('href')) || !isDirty()) return;
        if (confirm(DISCARD)) leaving = true;
        else { e.preventDefault(); e.stopPropagation(); }
    }, true);
    window.addEventListener('beforeunload', e => {
        if (viewOpen && !leaving && isDirty()) { e.preventDefault(); e.returnValue = ''; }
    });

    // ---------------------------------------------------------------------
    //  TABS: Details | Attachments | Activity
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
        // Kapag lampas na sa tabs ang scroll: bumalik sa simula ng bagong tab
        if (viewOpen) {
            const top = detailsEl.querySelector('.pd-tabs').getBoundingClientRect().top + window.scrollY - 150;
            if (window.scrollY > top) window.scrollTo(0, Math.max(0, top));
        }
    }
    detailsEl.querySelectorAll('.pd-tab').forEach(t => t.addEventListener('click', () => showTab(t.dataset.ptab)));

    function loadExtra(d) {
        loadFiles(d);
        const key = String(d.id);                            // bawat item (may sariling Goods Received)
        const view = scope + ':' + key;                      // tingin + item
        const fresh = extraFor !== view;
        if (fresh) resetCompose();
        extraFor = view;
        if (fresh) {
            el('pdCountActivity').textContent = '…';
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
            .then(res => { if (extraFor === view) renderExtra(res); })
            .catch(err => {
                if (extraFor !== view) return;
                const msg = '<div class="pd-empty text-danger"><i class="bi bi-exclamation-triangle me-1"></i>' + escH(err.message) + '</div>';
                el('pdActivityList').innerHTML = '<li>' + msg + '</li>';
                el('pdCountActivity').textContent = '!';
            });
    }

    /* Iisang update ng maraming item (parehong tao, oras at pagbabago) -> isang entry */
    function groupActs(list) {
        const out = [], seen = new Map();
        list.forEach(a => {
            const key = JSON.stringify([a.who, a.when, a.changes, a.comment]);
            const g = seen.get(key);
            if (g && !g.ids.has(a.request_id)) { g.ids.add(a.request_id); g.names.push(a.item); return; }
            const x = Object.assign({}, a, { ids: new Set([a.request_id]), names: [a.item] });
            seen.set(key, x);
            out.push(x);
        });
        return out;
    }

    function renderExtra(res) {
        const items = res.items || [], acts = groupActs(res.activity || []);
        renderGoods(res.goods, res.activity || []);
        el('pdCountActivity').textContent = acts.length;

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
                        ${items.length > 1 ? '<div class="pd-tl-item-name"><i class="bi bi-box me-1"></i>' + escH(a.names.length > 1 ? (a.names.length === items.length ? 'All ' : '') + a.names.length + ' items: ' + a.names.reverse().join(', ') : a.item) + '</div>' : ''}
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

    // Galing sa IT LMR: ang LIVE na form (hindi file), una sa Attachments; click -> viewer (lmr_form_viewer.js)
    function formCard(f) {
        return `
            <li class="pd-fcard pd-fk-form" title="${escH(f.title)}">
                <a class="pd-fthumb" href="${escH(f.view)}" data-live-form aria-label="View ${escH(f.title)}">
                    ${window.lmrFormViewer ? lmrFormViewer.thumb(f.view, f.title) : ''}
                    <span class="pd-fthumb-open"><i class="bi bi-arrows-fullscreen"></i>View</span>
                </a>
                <div class="pd-finfo">
                    <div class="pd-fname">${escH(f.title)}</div>
                    <div class="pd-fmeta"><i class="bi bi-file-earmark-text"></i>LMR form · always up to date</div>
                    <div class="pd-fmeta pd-fdate">Shows the signatures as of now</div>
                </div>
            </li>`;
    }

    function renderFilesTab(res) {
        filesData = res;
        const multi = res.item_count > 1;
        const live = res.form ? 1 : 0;
        [['attachment', res.attachments || [], 'No attachments yet.'], ['po', res.po || [], 'No PO attachments yet.']].forEach(([k, list, empty]) => {
            const sec = fSection(k);
            const form = k === 'attachment' && res.form ? formCard(res.form) : '';
            sec.querySelector('[data-files-count]').textContent = list.length + (k === 'attachment' ? live : 0);
            sec.querySelector('[data-files-list]').innerHTML = form + (list.length ? list.map(f => fileCard(f, multi)).join('')
                : (form ? '' : '<li class="pd-empty"><i class="bi bi-inbox d-block mb-1"></i>' + empty + '</li>'));
        });
        el('pdCountFiles').textContent = (res.attachments || []).length + (res.po || []).length + live;
    }
    detailsEl.addEventListener('click', e => {
        const a = e.target.closest('[data-live-form]');
        if (!a || !filesData || !filesData.form || !window.lmrFormViewer) return;
        e.preventDefault();
        const f = filesData.form;
        lmrFormViewer.open({ title: f.title, view: f.view, print: f.print, pdf: f.pdf, pdfName: f.pdf_name });
    });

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
    let goodsItem = null;                                    // item na dapat kumpirmahin (Confirm now)
    function renderGoods(g, acts) {
        const all = scope === 'lmr';
        // Buong LMR: mga natanggap na item na wala pang sagot (ang sagot ay bawat item)
        const open = all ? lmrItems().filter(d => d.order_status === 'goods received'
            && !acts.some(a => a.request_id === d.id && (a.changes || []).some(c => c.label === 'Goods Received'))) : [];
        const pending = !all && !!(g && g.pending);
        goodsItem = all && open.length ? open[0].id : null;
        el('pdGoods').classList.toggle('d-none', !pending);
        el('pdGoodsNotice').classList.toggle('d-none', all ? !open.length : (!pending || !!(g && g.last)));
        el('pdGoodsNoticeText').innerHTML = all
            ? '<b>Goods received.</b> ' + open.length + ' item' + (open.length === 1 ? ' is' : 's are') + ' waiting for your confirmation. Confirm each item.'
            : '<b>Goods received.</b> Please confirm whether you received this item.';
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
    el('pdComment').addEventListener('input', () => { el('pdCommentPost').disabled = !el('pdComment').value.trim(); });
    el('pdGoodsJump').addEventListener('click', () => {
        if (scope === 'lmr' && goodsItem) { switchTo(goodsItem, 'item'); if (scope !== 'item') return; }
        showTab('activity');
        el('pdGoods').scrollIntoView({ behavior: 'smooth', block: 'center' });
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
                renderExtra(res);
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

    // Item sa listahan o sa chips: lumipat ng tingin (parehong LMR)
    el('pdItemsList').addEventListener('click', e => {
        const b = e.target.closest('[data-goto]');
        if (!b) return;
        showTab('details');
        switchTo(+b.dataset.goto, 'item');
        if (scope === 'item') window.scrollTo(0, 0);
    });
    el('purchScope').addEventListener('click', e => {
        const b = e.target.closest('[data-scope-go]');
        if (!b) return;
        if (b.dataset.scopeGo === 'lmr') switchTo(lmrItems()[0].id, 'lmr');
        else switchTo(+b.dataset.scopeGo, 'item');
    });

    el('purchBackBtn').addEventListener('click', closeView);
    el('purchPrevBtn').addEventListener('click', () => step(-1));
    el('purchNextBtn').addEventListener('click', () => step(1));
    document.addEventListener('keydown', e => {
        if (!viewOpen || e.defaultPrevented || e.altKey || e.ctrlKey || e.metaKey || document.querySelector('.modal.show, .dropdown-menu.show')) return;
        if (e.target.closest && e.target.closest('input, textarea, select, [contenteditable], [role="tab"]')) return;
        if (e.key === 'ArrowLeft')  { e.preventDefault(); step(-1); }
        if (e.key === 'ArrowRight') { e.preventDefault(); step(1); }
        if (e.key === 'Escape')     { e.preventDefault(); closeView(); }
    });
    el('purchDPrint').addEventListener('click', () => { const d = cur(); if (d) printLmr(d); });

    // ---------------------------------------------------------------------
    //  CANCEL (requestor / gumawa, habang Pending): cancel_lmr.php
    // ---------------------------------------------------------------------
    //  Buong LMR: lahat ng item na hindi pa cancelled ay dapat Pending.
    //  Hindi binubura; status = Cancelled at nasa history pa rin.
    // ---------------------------------------------------------------------
    function canCancelLmr(items) {
        const live = items.filter(x => x.status !== 'cancelled');
        return live.length > 0 && live.every(x => x.can_cancel);
    }
    const cancelEl = el('purchCancelModal');
    const cancelModal = bootstrap.Modal.getOrCreateInstance(cancelEl);
    let cancelFor = null;                                    // { lmr, id (isang item; 0 = buong LMR), ids }
    let cancelBusy = false;
    function openCancel(items, one) {
        if (!items.length || (one ? !one.can_cancel : !canCancelLmr(items))) return;
        const live = items.filter(x => x.status !== 'cancelled');
        const single = one && items.length > 1;
        cancelFor = { lmr: items[0].lmr_no, label: items[0].lmr_label || items[0].lmr_no, id: single ? one.id : 0, ids: items.map(x => x.id) };
        const word = single ? 'Cancel item' : 'Cancel LMR';
        el('purchCancelTitle').querySelector('span').textContent = word;
        el('purchCancelSave').querySelector('span').textContent = word;
        el('purchCancelText').innerHTML = single
            ? 'Cancel <b>' + escH(one.item) + '</b> of <b>' + escH(cancelFor.label) + '</b>? The other items will continue.'
            : 'Cancel <b>' + escH(cancelFor.label) + '</b>' + (live.length > 1 ? ' and all of its <b>' + live.length + ' items</b>' : '') + '?';
        el('purchCancelReason').value = '';
        cancelModal.show();
    }
    // Edit LMR mula sa Details (pop-up; purch_lmr_create.js)
    el('purchDEdit').addEventListener('click', e => { e.preventDefault(); if (e.currentTarget.dataset.id) openEditLmr(+e.currentTarget.dataset.id); });
    el('purchDCancel').addEventListener('click', () => {
        if (saving || !okToLeave()) return;
        openCancel(lmrItems(), scope === 'lmr' ? null : cur());
    });
    cancelEl.addEventListener('hide.bs.modal', e => { if (cancelBusy) e.preventDefault(); });
    el('purchCancelForm').addEventListener('submit', e => {
        e.preventDefault();
        if (cancelBusy || !cancelFor) return;
        const body = new URLSearchParams({ lmr_no: cancelFor.lmr, reason: el('purchCancelReason').value.trim() });
        if (cancelFor.id) body.append('request_id', cancelFor.id);
        const ids = cancelFor.ids, btn = el('purchCancelSave');
        cancelBusy = true;
        btn.disabled = true;
        postForm('ticket/includes/cancel_lmr.php', body)
            .then(res => {
                toast(res.message || 'Cancelled.', 'success');
                cancelBusy = false;
                cancelModal.hide();
                resetCompose();
                return refreshRows(ids).then(() => { if (viewOpen && currentId) fillDetails(currentId); });
            })
            .catch(err => toast(err.message, 'danger'))
            .finally(() => { cancelBusy = false; btn.disabled = false; });
    });

    // ---------------------------------------------------------------------
    //  DELETE (admin lang): delete_lmr.php
    // ---------------------------------------------------------------------
    //  Kailangan ang dahilan at i-type ang LMR No.; may kopya sa server.
    // ---------------------------------------------------------------------
    const delEl = el('purchDeleteModal');
    const delModal = delEl ? bootstrap.Modal.getOrCreateInstance(delEl) : null;
    let delFor = null;                                       // { lmr, id (isang item; 0 = buong LMR), ids, left }
    let delBusy = false;
    const delReady = () => !!delFor && el('purchDeleteReason').value.trim() !== ''
        && [delFor.label, delFor.lmr].map(x => String(x).toLowerCase()).includes(el('purchDeleteConfirm').value.trim().toLowerCase());   // ipinapakitang LMR No. (o ang susi)
    function openDelete(items, one) {
        if (!delModal || !items.length) return;
        const single = one && items.length > 1;
        delFor = { lmr: items[0].lmr_no, label: items[0].lmr_label || items[0].lmr_no, id: single ? one.id : 0, ids: items.map(x => x.id), left: single ? items.filter(x => x.id !== one.id).map(x => x.id) : [] };
        const word = single ? 'Delete item' : 'Delete LMR';
        el('purchDeleteTitle').querySelector('span').textContent = word;
        el('purchDeleteSave').querySelector('span').textContent = word;
        el('purchDeleteNo').textContent = delFor.label;
        el('purchDeleteText').innerHTML = single
            ? 'Delete <b>' + escH(one.item) + '</b> from <b>' + escH(delFor.label) + '</b>? The other ' + delFor.left.length + ' item' + (delFor.left.length === 1 ? '' : 's') + ' will stay.'
            : 'Delete <b>' + escH(delFor.label) + '</b> with ' + (items.length > 1 ? 'all of its <b>' + items.length + ' items</b>' : '<b>1 item</b>') + ' and its activity?';
        el('purchDeleteReason').value = el('purchDeleteConfirm').value = '';
        el('purchDeleteSave').disabled = true;
        delModal.show();
    }
    if (delModal) {
        el('purchDDelete').addEventListener('click', () => {
            if (saving || !okToLeave()) return;
            openDelete(lmrItems(), scope === 'lmr' ? null : cur());
        });
        ['purchDeleteReason', 'purchDeleteConfirm'].forEach(k => el(k).addEventListener('input', () => { el('purchDeleteSave').disabled = delBusy || !delReady(); }));
        delEl.addEventListener('hide.bs.modal', e => { if (delBusy) e.preventDefault(); });
        el('purchDeleteForm').addEventListener('submit', e => {
            e.preventDefault();
            if (delBusy || !delReady()) return;
            const { lmr, id, ids, left } = delFor;
            const body = new URLSearchParams({ lmr_no: lmr, reason: el('purchDeleteReason').value.trim(), confirm: el('purchDeleteConfirm').value.trim() });
            if (id) body.append('request_id', id);
            delBusy = true;
            el('purchDeleteSave').disabled = true;
            postForm('ticket/includes/delete_lmr.php', body)
                .then(res => {
                    toast(res.message || 'Deleted.', 'success');
                    delBusy = false;
                    delModal.hide();
                    resetCompose();
                    if (viewOpen) {
                        if (left.length) { currentId = left[0]; scope = 'lmr'; }   // manatili sa LMR na may natitirang item
                        else { if (upd) original = current(); hideView(true); }
                    }
                    return refreshRows(ids).then(() => { if (viewOpen && currentId) { fillDetails(currentId, 'lmr'); setUrl(false); } });
                })
                .catch(err => toast(err.message, 'danger'))
                .finally(() => { delBusy = false; el('purchDeleteSave').disabled = !delReady(); });
        });
    }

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
        status: upd.status.value, order: upd.order.value || (scope === 'lmr' ? '' : 'n/a'), po: upd.po.value.trim()
    });
    // updDirty: may binago sa Update Request (para sa Save button)
    // isDirty : updDirty O may tinype sa Activity (para sa babala bago lumipat / magsara)
    const updDirty = () => !!upd && !!currentRow && !upd.status.disabled && (
        Object.keys(original).some(k => current()[k] !== original[k]) || upd.comment.value.trim() !== '');
    const draftDirty = () => !!(el('pdComment').value.trim() || el('pdGoodsComment').value.trim());
    const isDirty = () => updDirty() || draftDirty();

    // Kailangan pa ba ng PO? Buong LMR: hindi kapag may PO na ang bawat item at hindi ito binura
    function needPo() {
        if (upd.status.value !== FINAL || upd.po.value.trim() !== '') return false;
        return scope !== 'lmr' || (original.po || '') !== '' || openItems().some(d => !d.po);
    }
    const openItems = () => scope === 'lmr' ? lmrItems().filter(d => d.can_update) : [cur()].filter(Boolean);   // hindi Closed

    function finalPoRules() {
        const fin = upd.status.value === FINAL;
        upd.po.disabled = !fin;
        upd.order.disabled = !fin;
        if (!fin) { upd.order.value = upd.order.querySelector('option[value=""]') ? '' : 'n/a'; upd.po.value = ''; }
        upd.po.classList.toggle('is-invalid', needPo() && upd.po.dataset.touched === '1');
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
        const missingPo = needPo();
        const dirty = updDirty();
        upd.save.disabled = saving || missingPo || !dirty;
        upd.save.title = missingPo ? 'PO Number is required for Final PO Approved.' : '';
        if (saving) setSaveHint('');
        else if (missingPo) setSaveHint('<i class="bi bi-exclamation-circle me-1"></i>Enter the PO Number to save a Final PO Approved request.', 'warn');
        else if (!dirty) setSaveHint('<i class="bi bi-info-circle me-1"></i>No changes yet. Change a field or add a comment to save.');
        else setSaveHint('<i class="bi bi-dot"></i>You have unsaved changes.', 'dirty');
    }

    function fillUpdate(d) {
        const all = scope === 'lmr', items = lmrItems(), many = items.length > 1;
        // Closed (o status na hindi mapipili): basa lang ang Update Request
        const open = openItems().filter(x => x.can_update);
        const locked = !open.length;
        el('purchPanelTitle').querySelector('span').textContent = !many ? 'Update Request' : all ? 'Update LMR' : 'Update Item';
        el('purchPanelSub').textContent = !many ? 'Changes are saved to the request history' : all ? 'Applies to all items of ' + (d.lmr_label || d.lmr_no) : d.item;
        el('purchApply').classList.toggle('d-none', !many);
        el('purchApply').querySelectorAll('[data-apply]').forEach(b => {
            const on = b.dataset.apply === scope;
            b.classList.toggle('active', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
            if (b.dataset.apply === 'lmr') b.querySelector('span').textContent = 'All items (' + items.length + ')';
        });
        const skip = items.length - open.length;
        el('purchApplyNote').classList.toggle('d-none', !many);
        el('purchApplyNote').innerHTML = all
            ? 'Only the fields you change are saved, on <b>all ' + open.length + ' items</b>.' + (skip ? ' ' + skip + ' closed or cancelled item' + (skip === 1 ? '' : 's') + ' will not change.' : '')
            : 'Only this item will change. The other items keep their own status.';
        el('purchLocked').classList.toggle('d-none', !locked);
        el('purchLockedStatus').textContent = d.status_label;
        el('purchUpdateFields').querySelectorAll('input, select, textarea, button').forEach(x => { x.disabled = locked; });
        upd.save.classList.toggle('d-none', locked);
        // Mga pansamantalang option (inactive na purchaser, "Mixed")
        [upd.purchaser, upd.category, upd.priority, upd.status, upd.order].forEach(x => x.querySelectorAll('option[data-temp]').forEach(o => o.remove()));
        const src = all ? (open.length ? open : items) : [d];
        const same = (key, sel) => {                          // iisang halaga, o "Mixed" (huwag galawin)
            const v = uniqOf(src, key);
            if (v.length === 1) return v[0];
            const o = new Option('Mixed (keep as is)', '__mixed');
            o.dataset.temp = '1';
            sel.insertBefore(o, sel.firstChild);
            return '__mixed';
        };
        let pid = same('purchaser_id', upd.purchaser);
        if (pid !== '__mixed' && !upd.purchaser.querySelector('option[value="' + pid + '"]')) {
            const o = new Option(src[0].purchaser + ' (inactive)', pid);
            o.dataset.temp = '1';
            upd.purchaser.add(o);
        }
        upd.purchaser.value = pid || '1';
        syncPurchaserTitle();
        const cat = same('category_id', upd.category);
        upd.category.value  = cat === '0' ? '' : cat;
        upd.priority.value  = same('priority', upd.priority);
        upd.status.value    = same('status', upd.status);
        if (upd.status.value === '' && src[0].status) {                 // hal. Pending / LMR Approved: pirma ang nagpapalit nito
            const o = new Option(src[0].status_label + ' (set by signature)', src[0].status);
            o.dataset.temp = '1';
            upd.status.insertBefore(o, upd.status.firstChild);
            upd.status.value = src[0].status;
        }
        if (uniqOf(src, 'order_status').length > 1) {
            const o = new Option('Mixed (keep as is)', '');
            o.dataset.temp = '1';
            upd.order.insertBefore(o, upd.order.firstChild);
            upd.order.value = '';
        } else upd.order.value = src[0].order_status || 'n/a';
        const pos = uniqOf(src, 'po');
        upd.po.value        = pos.length === 1 ? pos[0] : '';
        upd.po.placeholder  = pos.length > 1 ? 'Mixed (keep as is)' : 'Required for Final PO';
        upd.comment.value   = '';
        delete upd.po.dataset.touched;
        if (locked) { original = current(); upd.save.disabled = true; setSaveHint('<i class="bi bi-lock me-1"></i>Closed or cancelled requests cannot be updated here.'); return; }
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
            if (needPo()) {
                upd.po.dataset.touched = '1';
                finalPoRules();
                toast('PO Number is required when the status is Final PO Approved.', 'warning');
                upd.po.focus();
                return;
            }
            const all = scope === 'lmr';
            let body;
            if (all) {
                // Buong LMR: mga binago lang ang ipinapadala
                const NAMES = { status: 'status', purchaser: 'purchaser_id', priority: 'priority', category: 'category_id', order: 'order_status', po: 'po_no' };
                body = new URLSearchParams({ lmr_no: d.lmr_no, comment: upd.comment.value.trim() });
                Object.keys(NAMES).forEach(k => {
                    if (c[k] !== original[k] && c[k] !== '__mixed' && !((k === 'po' || k === 'order') && c.status !== FINAL)) body.append(NAMES[k], c[k]);
                });
            } else {
                body = new URLSearchParams({
                    request_id: d.id, status: c.status, purchaser_id: c.purchaser, priority: c.priority,
                    category_id: c.category, order_status: c.order, po_no: c.status === FINAL ? c.po : '',
                    comment: upd.comment.value.trim()
                });
            }
            const run = () => {
                saving = true;
                upd.save.disabled = true;
                upd.save.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';
                return postForm('ticket/includes/' + (all ? 'update_lmr.php' : 'assign_request.php'), body)
                    .then(res => {
                        toast(res.message || 'Request updated.', 'success');
                        return refreshRows(lmrItems().map(x => x.id));
                    })
                    .then(() => { saving = false; if (viewOpen && currentId) { fillDetails(currentId); setUrl(false); } })
                    .catch(err => {
                        saving = false;
                        toast(err.message, 'danger');
                        upd.save.innerHTML = '<i class="fas fa-save me-1"></i>Save Changes';
                        checkSave();
                    });
            };
            if (!all || !window.itsmConfirm) { run(); return; }
            // Buong LMR: kumpirmahin muna, kasama ang mga item na magbabago ang status
            const txt = sel => (sel.selectedOptions[0] || {}).text || '';
            const list = [];
            if (body.has('status'))       list.push('Status → ' + txt(upd.status));
            if (body.has('order_status')) list.push('Order Status → ' + txt(upd.order));
            if (body.has('po_no'))        list.push('PO Number → ' + c.po);
            if (body.has('purchaser_id')) list.push('Assigned Purchaser → ' + txt(upd.purchaser));
            if (body.has('priority'))     list.push('Urgency → ' + txt(upd.priority));
            if (body.has('category_id'))  list.push('Category → ' + txt(upd.category));
            if (upd.comment.value.trim()) list.push('Comment added to the history');
            const stats = uniqOf(openItems(), 'status_label');
            itsmConfirm({
                title: 'Update all ' + openItems().length + ' items?', items: list, confirmText: 'Update all', variant: 'primary',
                message: 'This applies to every item of ' + (d.lmr_label || d.lmr_no) + (openItems().length < lmrItems().length ? ' except closed or cancelled items.' : '.'),
                note: body.has('status') && stats.length > 1 ? 'The items now have different statuses (' + stats.join(', ') + '). All of them will become ' + txt(upd.status) + '.' : ''
            }).then(ok => { if (ok) run(); });
        });

        // All items | This item only
        el('purchApply').addEventListener('click', e => {
            const b = e.target.closest('[data-apply]');
            if (b) switchTo(b.dataset.apply === 'lmr' ? lmrItems()[0].id : currentId, b.dataset.apply);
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
        ['Request ID', 'id'], ['LMR No.', 'lmr_label'], ['PO No.', 'po'], ['Company', 'company'],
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
    document.querySelectorAll('[data-purch-page="print"]').forEach(btn => btn.addEventListener('click', () => printMany(filteredItems(), true)));

    refreshSelection();
    applyUrl();                                              // link / refresh na may &lmr= o &request_id=
});
