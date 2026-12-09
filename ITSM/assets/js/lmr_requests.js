/*
 * ============================================================================
 *  IT LMR PAGE - table, pagpili, bulk actions, pop-ups
 * ============================================================================
 *  ANO ITO : Lahat ng galaw ng IT LMR page (admin/ticket/requests.php):
 *              1. DataTable + filter ng status (may bilang) + filter ▾
 *                 (Department, Requestor, Ticket, petsa) + Compact / Expand
 *                 [search] [filter ▾] [⤢] ......... [Print] [CSV] [+ Create]
 *              1b. Click sa row -> Details pop-up na may ‹ › (at ← →)
 *              2. Checkbox sa bawat row + bulk action bar sa ibaba:
 *                   ☑ Select all  ☐ Unselect all | ⟳ Change status
 *                   🖨 Print  CSV  🗑 Delete | ✕ Cancel
 *              3. ⋮ menu at right-click menu ng bawat row:
 *                   View, Edit, Change status, Print LMR, Delete
 *              4. Create / Edit pop-up      -> POST ?ajax=save_request
 *                 Requestor at Purchaser = text + suggestion (itsm_combo.js);
 *                 Items = listahan sa kaliwa, form ng napili sa kanan.
 *                 Edit = lahat ng item ng LMR (puwedeng magdagdag).
 *              5. Change status pop-up      -> POST ?ajax=update_status_lmr
 *              6. Delete (confirm pop-up)   -> POST ?ajax=delete_requests
 *            Walang page reload: pinapalitan / dinadagdag / inaalis lang ang
 *            row sa table, at may toast ng resulta.
 *
 *  GAMIT   : <script src="../assets/js/lmr_requests.js"></script>
 *            sa dulo ng ticket/requests.php. Kailangan: jQuery, DataTables,
 *            Bootstrap, toast.js (showToast), confirm_modal.js (itsmConfirm),
 *            table_view_mode.js (Compact / Expand), itsm_combo.js,
 *            at window.LMR = { me, canDeleteAll, nextLmr, ticketRef,
 *                              openCreate, openEdit, users, purchasers }
 *
 *  DATA    : data-request (JSON) ng bawat <tr> (gawa ng lmr_row_html()
 *            sa ticket/includes/lmr_helpers.php)
 *
 *  OUTPUT  : Walang return. Binabago ang table, ang action bar at ang mga
 *            pop-up.
 * ============================================================================
 */
jQuery(function ($) {
    const cfg     = window.LMR || {};
    const tableEl = document.getElementById('requestsTable');
    if (!tableEl) return;

    const toast = (msg, type) => window.showToast ? showToast(msg, type) : console.log(msg);

    // =====================================================================
    //  1. DATATABLE + FILTER
    // =====================================================================
    const rowData = tr => { try { return JSON.parse(tr.dataset.request); } catch (_) { return null; } };

    // Ayos ng column (dapat tugma sa lmr_row_html sa lmr_helpers.php)
    const COLUMNS = ['select', 'lmr', 'requestor', 'department', 'ticket', 'item', 'description',
                     'qty', 'uom', 'created', 'status', 'needed', 'source', 'purchaser', 'remarks', 'actions'];

    const table = $(tableEl).DataTable({
        pageLength: 25,
        lengthMenu: [10, 25, 50, 100, 250, 500, 1000],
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
            searchPlaceholder: 'Search LMR, item, requestor…',
            emptyTable: 'No IT LMR requests yet.',
            zeroRecords: 'No requests match your search or filter.'
        },

        // [search] [filter] [Compact|Expand] ........ [Print] [Export CSV] [+ Create LMR]
        initComplete: function () {
            const wrap  = document.getElementById('requestsTable_wrapper');
            const slot  = wrap.querySelector('.inv-toolbar');
            const lbl   = wrap.querySelector('.dataTables_filter label');
            const btns  = document.getElementById('lmrToolbarButtons');
            const fdrop = document.getElementById('lmrFilterDropdown');
            const vtog  = document.getElementById('lmrViewToggle');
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
    window.lmrTable = table;

    $(document).on('change', '#requestsTable_wrapper .inv-len-select', function () {
        table.page.len(parseInt(this.value, 10)).draw();
    });

    // Status chips + filter ▾ (sa browser lang; walang reload)
    let activeStatus = '';
    let extra = {};                                     // laman ng filter ▾
    // Tab: For Approval (Pending) | Active Requests | Closed | Archive
    //   Closed  = Closed at lampas na sa N araw (Age)
    //   Archive = hindi Closed at lampas na sa N araw (pareho ang status, para sa tracking)
    //   N = cfg.archiveDays (IT LMR settings; default 30)
    const TABS = ['approval', 'other', 'closed', 'archive'];
    let activeTab = TABS.includes(localStorage.getItem('lmrTab')) ? localStorage.getItem('lmrTab') : 'approval';
    const archiveDays = () => +cfg.archiveDays || 30;
    function bucket(tr) {                               // tugma sa lmr_bucket() sa lmr_helpers.php
        const st = tr.dataset.status;
        if (st === 'pending') return 'approval';
        if (tr.dataset.archived === '1') return st === 'closed' ? 'closed' : 'archive';   // manual na Archive (right-click)
        if ((+tr.dataset.age || 0) < archiveDays()) return 'other';
        return st === 'closed' ? 'closed' : 'archive';
    }
    const focusOn = () => { const f = document.getElementById('lpFocus'); return !!f && !f.classList.contains('d-none'); };
    // For Approval: ISANG row bawat LMR No. (isang Approve para sa buong LMR); "+N more items" sa row
    let leads = new Map();                              // lmr_no -> { id (pinakamaliit na request_id), n }
    const grouped = () => activeTab === 'approval' && !focusOn() && (!activeStatus || activeStatus === 'pending');
    function computeLeads() {
        leads = new Map();
        const nodes = table.rows().nodes().toArray();
        nodes.forEach(tr => {
            if (tr.dataset.status !== 'pending') return;
            const k = tr.dataset.lmrNo, id = +tr.dataset.requestId, c = leads.get(k);
            if (!c) leads.set(k, { id, n: 1 });
            else { c.n++; if (id < c.id) c.id = id; }
        });
        const itemCol = COLUMNS.indexOf('item');
        nodes.forEach(tr => {
            const old = tr.querySelector('.la-more');
            if (old) old.remove();
            const c = tr.dataset.status === 'pending' && leads.get(tr.dataset.lmrNo);
            if (!c || c.n < 2 || c.id !== +tr.dataset.requestId || !tr.cells[itemCol]) return;
            const b = document.createElement('span');
            b.className = 'la-more';
            b.textContent = '+' + (c.n - 1) + ' more item' + (c.n > 2 ? 's' : '');
            tr.cells[itemCol].appendChild(b);
        });
    }
    $.fn.dataTable.ext.search.push(function (settings, data, index) {
        if (settings.nTable !== tableEl) return true;
        const tr = settings.aoData[index] && settings.aoData[index].nTr;
        if (!tr) return false;
        if (activeStatus && tr.dataset.status !== activeStatus) return false;
        if (!focusOn() && bucket(tr) !== activeTab) return false;
        if (grouped() && tr.dataset.status === 'pending' && (leads.get(tr.dataset.lmrNo) || {}).id !== +tr.dataset.requestId) return false;
        if (!Object.keys(extra).length) return true;
        const d = rowData(tr);
        if (!d) return true;
        if (extra.department && d.department !== extra.department) return false;
        if (extra.requestor && d.requestor !== extra.requestor) return false;
        if (extra.ticket === 'with' && !d.ticket_id) return false;
        if (extra.ticket === 'without' && d.ticket_id) return false;
        if (extra.created_from && (!d.created_iso || d.created_iso < extra.created_from)) return false;
        if (extra.created_to && (!d.created_iso || d.created_iso > extra.created_to)) return false;
        if (extra.needed_from && (!d.date_needed || d.date_needed < extra.needed_from)) return false;
        if (extra.needed_to && (!d.date_needed || d.date_needed > extra.needed_to)) return false;
        return true;
    });

    function markTabs() {
        const on = focusOn() ? '' : activeTab;
        document.querySelectorAll('[data-la-tab]').forEach(b => {
            b.classList.toggle('active', b.dataset.laTab === on);
            b.setAttribute('aria-selected', String(b.dataset.laTab === on));
        });
        const card = tableEl.closest('.card');
        if (card) { card.classList.toggle('la-tab-approval', on === 'approval'); card.classList.toggle('la-tab-other', on === 'other'); }
        const note = document.getElementById('laTabNote'), n = archiveDays();
        if (note) {
            const txt = on === 'archive' ? `Archived by hand, or not closed and no activity for ${n} days. Same status, kept here for tracking so they don't mix with new requests.`
                      : on === 'closed' ? `Closed requests with no activity for ${n} days.` : '';
            note.lastElementChild.textContent = txt;
            note.hidden = !txt;
        }
    }
    function setTab(tab, draw) {
        activeTab = TABS.includes(tab) ? tab : 'approval';
        try { localStorage.setItem('lmrTab', activeTab); } catch (_) { /* private mode */ }
        markTabs();
        if (draw) table.draw();
    }
    window.lmrSetTab = setTab;

    document.querySelectorAll('.lmr-filter').forEach(btn => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('.lmr-filter').forEach(b => b.classList.toggle('active', b === btn));
            activeStatus = btn.dataset.status || '';
            // stage -> tamang tab (Pending = For Approval; ibang status: sa tab ngayon, o Active Requests)
            if (activeStatus === 'pending') setTab('approval', false);
            else if (activeStatus && activeTab === 'approval') setTab('other', false);
            table.draw();
            setTimeout(markTabs, 0);
        });
    });

    // Tab: balik sa lahat ng status ng tab na iyon
    document.querySelectorAll('[data-la-tab]').forEach(b => b.addEventListener('click', () => {
        const f = document.getElementById('lpFocusChip');
        if (focusOn() && f) f.click();                                   // alisin ang "Needs action" filter
        setTab(b.dataset.laTab, false);
        const all = document.querySelector('.lmr-filter[data-status=""]');
        if (all) all.click(); else table.draw();
    }));
    $(tableEl).on('draw.dt', markTabs);
    markTabs();
    refreshCounts();
    table.draw();                                       // ilapat agad ang tab (For Approval / Active Requests)

    const filterForm = document.getElementById('lmrFilterForm');
    const filterBtn  = document.getElementById('lmrFilterBtn');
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
    document.getElementById('lmrFilterReset').addEventListener('click', e => {
        e.preventDefault();
        filterForm.reset();
        applyFilter();
    });

    function refreshCounts() {
        computeLeads();
        const counts = {};
        let total = 0;
        table.rows().nodes().each(tr => {
            total++;
            counts[tr.dataset.status] = (counts[tr.dataset.status] || 0) + 1;
        });
        document.querySelectorAll('.lmr-count').forEach(el => {
            const k = el.dataset.countFor;
            el.textContent = k ? (counts[k] || 0) : total;
        });
        const tabN = { approval: leads.size, other: 0, closed: 0, archive: 0 };   // For Approval: bilang ng LMR
        const n = archiveDays();
        table.rows().nodes().each(tr => {
            const b = bucket(tr);
            if (b !== 'approval') tabN[b]++;
        });
        document.querySelectorAll('[data-la-n]').forEach(el => { el.textContent = tabN[el.dataset.laN] ?? 0; });
        document.querySelectorAll('[data-la-tab="closed"], [data-la-tab="archive"]').forEach(b => {
            b.title = b.dataset.laTab === 'closed' ? `Closed requests with no activity for ${n} days` : `Not closed and no activity for ${n} days`;
        });
    }
    window.lmrSetArchiveDays = days => { cfg.archiveDays = days; refreshCounts(); markTabs(); table.draw(false); };   // lmr_approval.js (Settings)

    // ---------------------------------------------------------------------
    //  Mga tulong sa rows
    // ---------------------------------------------------------------------
    const rowNode = id => table.rows().nodes().toArray().find(tr => tr.dataset.requestId === String(id)) || null;
    const dataById = id => { const tr = rowNode(id); return tr ? rowData(tr) : null; };
    const label   = d => d.lmr_no + ' — ' + d.item + (d.quantity ? ' (' + d.quantity + ' ' + d.uom + ')' : '');

    /* Palitan o idagdag ang rows mula sa sagot ng server: [{ id, html }] */
    function upsertRows(rows) {
        (rows || []).forEach(r => {
            const old = rowNode(r.id);
            if (old) table.row(old).remove();
            const tpl = document.createElement('tbody');
            tpl.innerHTML = r.html.trim();
            const tr = tpl.firstElementChild;
            table.row.add(tr);
            tr.classList.add('lmr-row-flash');
            setTimeout(() => tr.classList.remove('lmr-row-flash'), 2100);
        });
        table.draw(false);
        refreshCounts();
        refreshSelection();
    }

    window.lmrUpsertRows = rows => upsertRows(rows);    // lmr_approval.js (Approve / Sign)

    function removeRows(ids) {
        const gone = new Set((ids || []).map(String));
        if (!gone.size) return;
        table.rows((i, d, tr) => gone.has(tr.dataset.requestId)).remove().draw(false);
        gone.forEach(id => selected.delete(id));
        refreshCounts();
        refreshSelection();
    }

    /*
     * ---------------------------------------------------------------------
     *  postJSON()
     * ---------------------------------------------------------------------
     *  DATA   : url, body (URLSearchParams / FormData)
     *  OUTPUT : Promise<data>. Nag-e-error (Error.message = mensaheng
     *           pang-user) kapag hindi JSON o success:false.
     * ---------------------------------------------------------------------
     */
    function postJSON(url, body) {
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
                if (!res.ok || data.success === false) {
                    const err = new Error(data.message || 'Something went wrong. Please try again.');
                    err.data = data;
                    throw err;
                }
                return data;
            });
    }

    // =====================================================================
    //  2. PAGPILI (CHECKBOX) + BULK ACTION BAR
    // =====================================================================
    const selected = new Set();
    const checkAll = document.getElementById('lmrCheckAll');

    const bar = document.createElement('div');
    bar.id = 'lmrBulkBar';
    bar.className = 'inv-bulk-bar';
    bar.setAttribute('role', 'toolbar');
    bar.setAttribute('aria-label', 'Bulk actions for selected LMR requests');
    bar.innerHTML = `
        <span class="inv-bulk-count"><b id="lmrBulkCount">0</b> selected</span>
        <span class="inv-bulk-sep"></span>
        <button type="button" class="inv-bulk-btn" data-bulk="select-all"   title="Select all shown"  aria-label="Select all shown"><i class="bi bi-check2-square"></i></button>
        <button type="button" class="inv-bulk-btn" data-bulk="unselect-all" title="Unselect all"      aria-label="Unselect all"><i class="bi bi-square"></i></button>
        <span class="inv-bulk-sep"></span>
        <button type="button" class="inv-bulk-btn" data-bulk="status" data-perm="aitlmr.status" title="Change status of selected" aria-label="Change status of selected"><i class="bi bi-arrow-repeat"></i></button>
        <button type="button" class="inv-bulk-btn" data-bulk="print" data-perm="aitlmr.print" title="Print selected"            aria-label="Print selected"><i class="bi bi-printer"></i></button>
        <button type="button" class="inv-bulk-btn" data-bulk="export" data-perm="aitlmr.export" title="Export selected (CSV)"     aria-label="Export selected as CSV"><i class="bi bi-filetype-csv"></i></button>
        <button type="button" class="inv-bulk-btn inv-bulk-danger" data-bulk="delete" data-perm="aitlmr.delete" title="Delete selected" aria-label="Delete selected"><i class="bi bi-trash3"></i></button>
        <span class="inv-bulk-sep"></span>
        <button type="button" class="inv-bulk-btn" data-bulk="cancel" title="Cancel (Esc)" aria-label="Cancel selection"><i class="bi bi-x-lg"></i></button>`;
    document.body.appendChild(bar);

    const filteredNodes = () => table.rows({ search: 'applied' }).nodes().toArray();
    const selectedNodes = () => table.rows({ order: 'applied' }).nodes().toArray().filter(tr => selected.has(tr.dataset.requestId));

    function refreshSelection() {
        table.rows().nodes().each(tr => {
            const on = selected.has(tr.dataset.requestId);
            const box = tr.querySelector('.lmr-row-check');
            if (box) box.checked = on;
            tr.classList.toggle('inv-row-selected', on);
        });
        // Alisin sa "selected" ang wala na sa table
        const ids = new Set(table.rows().nodes().toArray().map(tr => tr.dataset.requestId));
        selected.forEach(id => { if (!ids.has(id)) selected.delete(id); });

        const visible = filteredNodes().map(tr => tr.dataset.requestId);
        const picked  = visible.filter(id => selected.has(id)).length;
        checkAll.checked = visible.length > 0 && picked === visible.length;
        checkAll.indeterminate = picked > 0 && picked < visible.length;

        document.getElementById('lmrBulkCount').textContent = selected.size;
        bar.classList.toggle('show', selected.size > 0);
    }

    function selectFiltered(on) {
        filteredNodes().forEach(tr => on ? selected.add(tr.dataset.requestId) : selected.delete(tr.dataset.requestId));
        refreshSelection();
    }
    function clearSelection() { selected.clear(); refreshSelection(); }

    function toggleRow(tr) {
        const id = tr.dataset.requestId;
        selected.has(id) ? selected.delete(id) : selected.add(id);
        refreshSelection();
    }

    // Click sa checkbox cell: pipili lang (hindi bubuksan ang request, hindi magso-sort)
    document.addEventListener('click', e => {
        const cell = e.target.closest('#requestsTable .inv-check-cell');
        if (!cell) return;
        e.stopPropagation();
        const box = cell.querySelector('input[type="checkbox"]');
        if (e.target !== box) box.click();
    }, true);

    tableEl.addEventListener('change', e => {
        if (e.target === checkAll) { selectFiltered(checkAll.checked); return; }
        if (e.target.classList.contains('lmr-row-check')) {
            e.target.checked ? selected.add(e.target.value) : selected.delete(e.target.value);
            refreshSelection();
        }
    });

    table.on('draw', refreshSelection);

    document.addEventListener('keydown', e => {
        if (e.key !== 'Escape') return;
        if (contextMenu.classList.contains('show')) { hideContextMenu(); return; }
        if (selected.size && !document.querySelector('.modal.show')) clearSelection();
    });

    bar.addEventListener('click', e => {
        const btn = e.target.closest('[data-bulk]');
        if (!btn) return;
        const ids = Array.from(selected);
        switch (btn.dataset.bulk) {
            case 'select-all':   selectFiltered(true); break;
            case 'unselect-all':
            case 'cancel':       clearSelection(); break;
            case 'status':       openStatus(ids); break;
            case 'print':        printRows(selectedNodes()); break;
            case 'export':       exportCSV(selectedNodes(), 'it_lmr_selected'); break;
            case 'delete':       confirmDelete(ids); break;
        }
    });

    // =====================================================================
    //  3. ROW CLICK, ⋮ MENU, RIGHT-CLICK MENU
    // =====================================================================
    function runAction(action, id) {
        const d = dataById(id);
        if (!d) return;
        switch (action) {
            case 'view':   openDetails(rowNode(id)); break;
            case 'edit':   openForm('edit', d); break;
            case 'status': openStatus([String(id)]); break;
            case 'print':  window.open('?page=ticket/print/print_request&lmr_no=' + encodeURIComponent(d.lmr_no), '_blank'); break;
            case 'delete': confirmDelete([String(id)]); break;
        }
    }

    tableEl.addEventListener('click', e => {
        // Active: Purchase -> Create Purchasing LMR (naka-fill na + IT LMR form na may pirma bilang attachment)
        const buy = e.target.closest('[data-lmr-buy]');
        if (buy) {
            e.preventDefault();
            const d = rowData(buy.closest('tr'));
            if (!d) return;
            buy.classList.add('is-busy');
            location.href = '?page=ticket/purch_lmr&create=1&from_it_lmr=' + encodeURIComponent(d.lmr_no);
            return;
        }
        const act = e.target.closest('[data-lmr-action]');
        if (act) {
            e.preventDefault();
            runAction(act.dataset.lmrAction, act.closest('tr').dataset.requestId);
            return;
        }
        const tr = e.target.closest('tbody tr[data-request-id]');
        if (!tr || e.target.closest('a, button, input, .lmr-actions-cell, .dropdown-menu')) return;

        // May napili na: ang click ay pagpili rin
        if (selected.size) { toggleRow(tr); return; }

        // Ctrl/Cmd-click: buong page sa bagong tab
        if (e.ctrlKey || e.metaKey) {
            window.open('?page=ticket/view_request&request_id=' + encodeURIComponent(tr.dataset.requestId), '_blank');
            return;
        }
        openDetails(tr);
    });

    // Archive / Unarchive (buong LMR No.): Active -> Archive ; Archive -> Unarchive (balik sa Active)
    function archiveItem(tr) {
        const b = bucket(tr);
        if (b === 'other') return '<a href="#" role="menuitem" data-cm="archive"><i class="fas fa-box-archive text-secondary"></i>Archive LMR</a>';
        if (b === 'archive') return '<a href="#" role="menuitem" data-cm="unarchive"><i class="fas fa-box-open text-secondary"></i>Unarchive LMR</a>';
        return '';
    }
    function setArchived(id, act) {
        const d = dataById(id);
        if (!d) return;
        postJSON('?ajax=lmr_approval&action=' + act, new URLSearchParams({ action: act, lmr_no: d.lmr_no }))
            .then(res => { upsertRows(res.rows); toast(res.message || 'Saved.', 'success'); })
            .catch(err => toast(err.message, 'danger'));
    }

    // Right-click menu
    const contextMenu = document.getElementById('lmrContextMenu');
    let menuId = null;

    function hideContextMenu() { contextMenu.classList.remove('show'); menuId = null; }

    tableEl.addEventListener('contextmenu', e => {
        const tr = e.target.closest('tbody tr[data-request-id]');
        if (!tr) return;
        const d = rowData(tr);
        if (!d) return;
        e.preventDefault();
        menuId = tr.dataset.requestId;

        const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        contextMenu.innerHTML = `
            <div class="lmr-cm-title">${esc(d.lmr_no)} · ${esc(d.item)}</div>
            <a href="#" role="menuitem" data-cm="view"><i class="fas fa-eye text-secondary"></i>View details</a>
            <a href="#" role="menuitem" data-cm="edit"><i class="fas fa-pen text-primary"></i>Edit</a>
            <a href="#" role="menuitem" data-cm="status"><i class="fas fa-arrows-rotate text-warning"></i>Change status</a>
            <a href="#" role="menuitem" data-cm="print"><i class="fas fa-print text-secondary"></i>Print LMR</a>
            <a href="#" role="menuitem" data-cm="select"><i class="far ${selected.has(menuId) ? 'fa-square' : 'fa-square-check'} text-secondary"></i>${selected.has(menuId) ? 'Unselect' : 'Select'}</a>
            ${archiveItem(tr)}
            <hr>
            <a href="#" role="menuitem" data-cm="delete" class="text-danger"><i class="fas fa-trash"></i>Delete</a>`;

        contextMenu.classList.add('show');
        const w = contextMenu.offsetWidth, h = contextMenu.offsetHeight;
        let x = e.pageX, y = e.pageY;
        if (e.clientX + w > window.innerWidth - 8)  x = e.pageX - w;
        if (e.clientY + h > window.innerHeight - 8) y = e.pageY - h;
        contextMenu.style.left = Math.max(8, x) + 'px';
        contextMenu.style.top  = Math.max(8, y) + 'px';
        contextMenu.querySelector('a').focus();
    });

    contextMenu.addEventListener('click', e => {
        const a = e.target.closest('[data-cm]');
        if (!a) return;
        e.preventDefault();
        const id = menuId;
        hideContextMenu();
        if (a.dataset.cm === 'select') { const tr = rowNode(id); if (tr) toggleRow(tr); return; }
        if (a.dataset.cm === 'archive' || a.dataset.cm === 'unarchive') { setArchived(id, a.dataset.cm); return; }
        runAction(a.dataset.cm, id);
    });
    document.addEventListener('click', e => { if (!contextMenu.contains(e.target)) hideContextMenu(); });
    window.addEventListener('scroll', hideContextMenu, { passive: true });

    // =====================================================================
    //  3b. DETAILS POP-UP (click sa row) na may ‹ › at ← →
    // =====================================================================
    const detailsEl    = document.getElementById('lmrDetailsModal');
    const detailsModal = bootstrap.Modal.getOrCreateInstance(detailsEl);
    let currentRow = null;
    let detailsReq = 0;                                  // para hindi magulo ang sagot ng lumang fetch

    const escH = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    // Lahat ng row ayon sa kasalukuyang search + filter + sort (lahat ng page)
    const navRows = () => table.rows({ search: 'applied', order: 'applied' }).nodes().toArray();

    function setField(name, value, html) {
        const el = detailsEl.querySelector('[data-f="' + name + '"]');
        if (!el) return;
        const empty = value == null || String(value).trim() === '';
        el.classList.toggle('lmr-empty', empty);
        if (empty) el.textContent = '—';
        else if (html) el.innerHTML = html;
        else el.textContent = value;
    }

    function timeline(listEl, items, emptyText, render) {
        listEl.innerHTML = items && items.length
            ? items.map(render).join('')
            : '<li class="lmr-tl-empty">' + escH(emptyText) + '</li>';
    }

    function fillDetails(tr) {
        const d = rowData(tr);
        if (!d) return;
        currentRow = tr;
        table.rows().nodes().each(r => r.classList.remove('lmr-row-current'));
        tr.classList.add('lmr-row-current');

        document.getElementById('lmrDetailsTitle').textContent = d.lmr_no + ' · ' + d.item;
        document.getElementById('lmrDSub').textContent = 'IT LMR request #' + d.id;
        const pill = document.getElementById('lmrDStatus');
        const tone = (tr.querySelector('.lmr-status') || {}).className || 'lmr-status';
        pill.className = tone;
        pill.textContent = d.status_label;

        setField('requestor', d.requestor);
        setField('department', d.department);
        setField('item', d.item);
        setField('description', d.description);
        setField('qty', d.quantity ? d.quantity + ' ' + (d.uom || '') : '');
        setField('ticket', d.ticket, d.ticket
            ? '<a href="?page=ticket/view_ticket&ticket_id=' + encodeURIComponent(d.ticket_id) + '" class="lmr-ticket-link">' + escH(d.ticket) + '</a>' : '');
        setField('created', d.created);
        setField('needed', d.needed);
        setField('remarks', d.remarks);
        setField('purchaser', d.purchaser);
        setField('source', d.source_label || 'Not set');
        setField('request_type', d.request_type_label);
        setField('old_purchased', d.old_purchased);
        setField('created_by', '…');

        const hist = document.getElementById('lmrDHistory');
        const recs = document.getElementById('lmrDRecs');
        const recCount = document.getElementById('lmrDRecCount');
        hist.innerHTML = '<li class="lmr-tl-empty"><span class="spinner-border spinner-border-sm me-2"></span>Loading…</li>';
        lmrHistoryPanel(null);                            // naglo-load pa
        lmrRecsLoading(recs, recCount);

        const req = ++detailsReq;
        fetch('?ajax=get_lmr_details&request_id=' + encodeURIComponent(d.id), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(r => r.json())
            .then(res => {
                if (req !== detailsReq) return;
                if (!res.success) throw new Error(res.message || 'Could not load the history.');
                setField('created_by', res.created_by);
                lmrHistoryPanel((res.history || []).length);   // nakatago kapag walang laman
                timeline(hist, res.history, 'No status changes yet.', h =>
                    '<li><div class="lmr-tl-head">' + (h.from === h.to ? '<b>' + escH(h.to) + '</b>'          // walang palit ng status (hal. Archive)
                        : '<b>' + escH(h.from || '—') + '</b> <i class="bi bi-arrow-right"></i> <b>' + escH(h.to) + '</b>') + '</div>' +
                    '<div class="lmr-tl-meta">' + escH(h.when) + (h.by ? ' · ' + escH(h.by) : '') + '</div>' +
                    (h.comment ? '<div class="lmr-tl-text">' + escH(h.comment) + '</div>' : '') + '</li>');
                lmrRenderRecs(recs, recCount, res.recommendations);   // kanang panel, parang Facebook
            })
            .catch(err => {
                if (req !== detailsReq) return;
                setField('created_by', '');
                const msg = '<li class="lmr-tl-empty text-danger">' + escH(err.message || 'Could not load.') + '</li>';
                hist.innerHTML = recs.innerHTML = msg;
            });

        updateNav();
        detailsEl.dispatchEvent(new CustomEvent('lmr:details-filled'));
    }

    /*
     * ---------------------------------------------------------------------
     *  RECOMMENDATIONS: comment box sa kanang panel (parang Facebook)
     * ---------------------------------------------------------------------
     *  Enter = post, Shift+Enter = bagong linya; lumalaki ang box habang
     *  nagta-type. POST ?ajax=add_lmr_recommendation -> bagong listahan.
     * ---------------------------------------------------------------------
     */
    const recForm = document.getElementById('lmrDRecForm');
    const recText = document.getElementById('lmrDRecText');
    const recSend = recForm ? recForm.querySelector('.lmr-fb-send') : null;
    if (recForm) {
        // Lumalaki habang nagta-type (hanggang 120px, tapos may scroll)
        const grow = () => {
            recText.style.height = '';
            const h = Math.max(36, recText.scrollHeight);
            recText.style.height = Math.min(h, 120) + 'px';
            recText.style.overflowY = h > 120 ? 'auto' : 'hidden';
        };
        const sync = () => { recSend.disabled = !recText.value.trim(); };
        recText.addEventListener('input', () => { grow(); sync(); });
        recText.addEventListener('keydown', e => {
            if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); recForm.requestSubmit(); }
        });
        recForm.addEventListener('submit', e => {
            e.preventDefault();
            const text = recText.value.trim();
            if (!text || !currentRow || recSend.dataset.busy) return;
            recSend.dataset.busy = '1';
            recSend.disabled = true;
            const id = currentRow.dataset.requestId;
            postJSON('?ajax=add_lmr_recommendation', new URLSearchParams({ request_id: id, recommendation: text }))
                .then(data => {
                    recText.value = '';
                    grow();
                    if (currentRow && currentRow.dataset.requestId === id) {
                        lmrRenderRecs(document.getElementById('lmrDRecs'), document.getElementById('lmrDRecCount'), data.recommendations);
                    }
                })
                .catch(err => toast(err.message, 'danger'))
                .finally(() => { delete recSend.dataset.busy; sync(); });
        });
        // Bagong request sa Details -> blangkong comment box
        detailsEl.addEventListener('lmr:details-filled', () => { recText.value = ''; grow(); sync(); });
        sync();
    }

    // Counter "12 / 139" at enable/disable ng ‹ ›
    function updateNav() {
        const rows = navRows();
        const i = rows.indexOf(currentRow);
        document.getElementById('lmrNavCounter').textContent = i >= 0 ? (i + 1) + ' / ' + rows.length : '';
        document.getElementById('lmrPrevBtn').disabled = i <= 0;
        document.getElementById('lmrNextBtn').disabled = i < 0 || i >= rows.length - 1;
    }

    // Lumipat sa naunang (-1) / susunod (+1) na row; sundan din ang page ng table
    function step(dir) {
        const rows = navRows();
        const i = rows.indexOf(currentRow);
        const next = rows[i + dir];
        if (i < 0 || !next) return;
        const page = Math.floor((i + dir) / table.page.len());
        if (page !== table.page()) table.page(page).draw(false);
        markOpened(next);
        fillDetails(next);
    }

    /* Binuksan: basa na ang notification ng LMR na ito (notif_bell.js) */
    function markOpened(tr) {
        const no = (rowData(tr) || {}).lmr_no;
        document.dispatchEvent(new CustomEvent('itsm:opened', { detail: { g: 'it_lmr', ids: table.rows().nodes().toArray().filter(x => (rowData(x) || {}).lmr_no === no).map(x => x.dataset.requestId) } }));
    }
    function openDetails(tr) {
        if (!tr) return;
        markOpened(tr);
        fillDetails(tr);
        detailsModal.show();
    }

    document.getElementById('lmrPrevBtn').addEventListener('click', () => step(-1));
    document.getElementById('lmrNextBtn').addEventListener('click', () => step(1));
    document.addEventListener('keydown', e => {
        if (!detailsEl.classList.contains('show')) return;
        if (e.target.closest && e.target.closest('input, textarea, select, [contenteditable]')) return;
        if (e.key === 'ArrowLeft')  { e.preventDefault(); step(-1); }
        if (e.key === 'ArrowRight') { e.preventDefault(); step(1); }
    });
    detailsEl.addEventListener('hidden.bs.modal', () => {
        if (currentRow) currentRow.classList.remove('lmr-row-current');
    });

    // Mga button sa ibaba ng Details: isara muna, tapos buksan ang susunod na pop-up
    detailsEl.querySelector('.modal-footer').addEventListener('click', e => {
        const btn = e.target.closest('[data-lmr-detail]');
        if (!btn || !currentRow) return;
        const action = btn.dataset.lmrDetail;
        const id = currentRow.dataset.requestId;
        if (action === 'print') { runAction('print', id); return; }
        detailsEl.addEventListener('hidden.bs.modal', () => runAction(action, id), { once: true });
        detailsModal.hide();
    });

    // =====================================================================
    //  4. CREATE / EDIT POP-UP
    // ---------------------------------------------------------------------
    //  Itaas : Requestor / Purchaser = text + suggestion (itsm_combo.js)
    //  Items : kaliwa = listahan (#lmrItemList); kanan = form ng napiling
    //          item (#lmrItems; isa lang ang nakikita, nasa DOM ang lahat
    //          para kasama sa FormData)
    // =====================================================================
    const formModalEl = document.getElementById('lmrFormModal');
    const formModal   = bootstrap.Modal.getOrCreateInstance(formModalEl);
    const form        = document.getElementById('lmrForm');
    const itemsBox    = document.getElementById('lmrItems');
    const itemList    = document.getElementById('lmrItemList');
    const itemTpl     = document.getElementById('lmrItemTemplate');
    const saveBtn     = form.querySelector('.lmr-save-btn');
    const errorsBox   = form.querySelector('.lmr-form-errors');
    const deptInput   = document.getElementById('lmrDept');
    const userRoot    = document.getElementById('lmrUserCombo');
    const purchRoot   = document.getElementById('lmrPurchaserCombo');
    let formBusy      = false;
    let itemSeq       = 0;

    // Requestor: tugma sa pangalan o department; napupuno ang Department
    const userCombo = itsmCombo(userRoot, {
        source: cfg.users || [],
        emptyText: 'No matching requestor',
        onChange: it => { deptInput.value = it ? (it.dept || '') : ''; loadUnits(); }
    });
    // Purchaser: mga taga-Purchasing lang; optional
    const purchCombo = itsmCombo(purchRoot, {
        source: cfg.purchasers || [],
        emptyText: 'No matching Purchasing staff'
    });

    const panels   = () => Array.from(itemsBox.querySelectorAll('.lmr-item'));
    const fieldOf  = (panel, f) => panel.querySelector('[data-field="' + f + '"]');

    // Maliit na tanda sa listahan: puwedeng i-issue o bibilhin
    const STOCK_TAG = {
        ok:   ' · <span class="lmr-stock-text-ok">from stock</span>',
        err:  ' · <span class="lmr-stock-text-out">not enough stock</span>',
        buy:  ' · <span class="lmr-stock-text-none">for purchase</span>',
        none: ' · <span class="lmr-stock-text-none">for purchase</span>',
        issued: ' · <span class="lmr-stock-text-ok">issued</span>',
        unset: ' · <span class="lmr-stock-text-none">source not set</span>'
    };

    /* Listahan sa kaliwa: pangalan, qty/UoM at status ng bawat item */
    function renderList() {
        const all = panels();
        itemList.innerHTML = '';
        all.forEach((panel, i) => {
            const name = fieldOf(panel, 'item').value.trim();
            const qty  = fieldOf(panel, 'quantity').value;
            const uom  = fieldOf(panel, 'uom').value.trim();
            const sel  = fieldOf(panel, 'status');
            const stat = sel.selectedOptions[0] ? sel.selectedOptions[0].textContent : '';
            const isNew = !fieldOf(panel, 'request_id').value && formModalEl.dataset.mode === 'edit';

            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'lmr-item-tab' + (panel.classList.contains('active') ? ' active' : '')
                          + (panel.classList.contains('has-error') ? ' has-error' : '');
            btn.setAttribute('role', 'tab');
            btn.setAttribute('aria-selected', panel.classList.contains('active'));
            btn.setAttribute('aria-controls', panel.id);
            btn.dataset.panel = panel.id;
            btn.innerHTML =
                '<span class="lmr-item-tab-no">' + (i + 1) + '</span>' +
                '<span class="lmr-item-tab-body">' +
                    '<span class="lmr-item-tab-name' + (name ? '' : ' is-empty') + '">' + escH(name || 'New item') + '</span>' +
                    '<span class="lmr-item-tab-meta">' + escH((qty || '—') + ' ' + uom) + ' · ' + escH(stat) +
                        (STOCK_TAG[panel.dataset.stock] || '') +
                        (isNew ? ' · <span class="text-success">new</span>' : '') + '</span>' +
                '</span>' +
                (panel.classList.contains('has-error') ? '<i class="bi bi-exclamation-circle-fill text-danger ms-auto" title="Please check this item"></i>' : '');
            itemList.appendChild(btn);
            panel.querySelector('.lmr-item-no').textContent = 'Item #' + (i + 1);
        });
        form.querySelector('.lmr-items-count').textContent = all.length;
    }

    /* Ipakita ang form ng isang item sa kanan */
    function showItem(panel, focus) {
        if (!panel) return;
        panels().forEach(p => p.classList.toggle('active', p === panel));
        renderList();
        const tab = itemList.querySelector('[data-panel="' + panel.id + '"]');
        if (tab) tab.scrollIntoView({ block: 'nearest' });
        if (focus) fieldOf(panel, 'item').focus();
    }

    /*
     * ---------------------------------------------------------------------
     *  STOCK NG ITEM (galing Assets)
     * ---------------------------------------------------------------------
     *  ANO ITO : Badge kung puwedeng i-issue mula sa Assets (may stock) o
     *            kailangang bilhin (0 stock / wala sa Assets).
     *  DATA    : cfg.assetItems [{ name, stock }]  (stock = kabuuang qty ng
     *            parehong pangalan sa item_tb)
     *  OUTPUT  : stockBadge(it) -> HTML para sa suggestion;
     *            updateStock(panel) -> badge sa ilalim ng Item field
     *            autofillDesc(panel) -> Item Description ng napiling item
     * ---------------------------------------------------------------------
     */
    const assetByName = new Map((cfg.assetItems || []).map(a => [a.name.toLowerCase().trim(), a]));

    function stockBadge(it) {
        return it.stock > 0
            ? '<span class="lmr-stock lmr-stock-ok" title="Can be issued from Assets">' + it.stock + ' in stock</span>'
            : '<span class="lmr-stock lmr-stock-out" title="No stock left in Assets">Out of stock</span>';
    }

    // Mga description ng bawat item sa Assets (naka-ayos: pinakamaraming stock muna)
    const descsByItem = new Map();
    (cfg.assetDescs || []).forEach(d => {
        const k = d.item.toLowerCase().trim();
        if (!descsByItem.has(k)) descsByItem.set(k, []);
        descsByItem.get(k).push(d);
    });
    const knownDescs = new Set((cfg.assetDescs || []).map(d => d.name.toLowerCase()));

    /* Ang eksaktong variant (item + description) sa Assets, kung mayroon */
    function variantOf(panel) {
        const name = fieldOf(panel, 'item').value.trim().toLowerCase();
        const desc = fieldOf(panel, 'description').value.trim().toLowerCase();
        return (descsByItem.get(name) || []).find(d => d.name.toLowerCase() === desc) || null;
    }

    /*
     * ---------------------------------------------------------------------
     *  SOURCE + STOCK CHECK (lahat ng item sa form)
     * ---------------------------------------------------------------------
     *  ANO ITO : Bawat item ay "From Assets stock" (babawas sa Assets pagka-
     *            save) o "For purchase". Kapag stock: bawal lumampas ang Qty
     *            sa available -> pula ang Qty, may mensahe sa ilalim, at
     *            hindi mase-save. Pinaghahatian ng mga item na pareho ang
     *            pinagkukunan (hal. 2 item na parehong "Laptop").
     *  DATA    : cfg.assetItems / assetDescs (stock ngayon), at sa Edit ang
     *            panel.dataset.taken (hawak na ng item; babalik muna pagka-save)
     *  OUTPUT  : Badge sa ilalim ng Item, mensahe sa ilalim ng Qty,
     *            panel.dataset.stock (para sa listahan sa kaliwa)
     * ---------------------------------------------------------------------
     */
    const holdsStock = statusKey => statusKey !== 'rejected' && statusKey !== 'canceled';

    /* Saan kukunin: variant (item + description) o lahat ng may parehong pangalan */
    function poolOf(panel) {
        const name = fieldOf(panel, 'item').value.trim().toLowerCase();
        const a = name ? assetByName.get(name) : null;
        if (!a) return null;
        const v = variantOf(panel);
        return v ? { key: 'v:' + name + '|' + v.name.toLowerCase(), stock: v.stock, variant: true }
                 : { key: 'n:' + name, stock: a.stock, variant: false };
    }

    /* Stock na hawak na ng item na ito (Edit, parehong item) */
    function ownTaken(panel) {
        const t = parseInt(panel.dataset.taken || '0', 10) || 0;
        return t && fieldOf(panel, 'item').value.trim().toLowerCase() === (panel.dataset.origItem || '') ? t : 0;
    }

    // 'stock' | 'purchase' | '' (lumang item na hindi pa alam)
    const sourceOf = panel => fieldOf(panel, 'source').value;

    function setSource(panel, src, byUser) {
        fieldOf(panel, 'source').value = src;
        panel.querySelectorAll('.lmr-source-btn').forEach(b => {
            const on = b.dataset.source === src;
            b.classList.toggle('active', on);
            b.setAttribute('aria-checked', on);
        });
        if (byUser) panel.dataset.sourceTouched = '1';
    }

    function refreshStock() {
        const all = panels();
        const budget = new Map();                      // pool -> natitirang stock
        all.forEach(p => {
            const pool = p._pool = poolOf(p);
            if (!pool) return;
            if (!budget.has(pool.key)) budget.set(pool.key, Math.max(0, pool.stock));
            budget.set(pool.key, budget.get(pool.key) + ownTaken(p));
        });

        all.forEach(p => {
            syncOldUnit(p);                            // nagbago ang Item -> ibang dating unit
            const name   = fieldOf(p, 'item').value.trim();
            const qtyEl  = fieldOf(p, 'quantity');
            const qty    = parseInt(qtyEl.value, 10) || 0;
            const status = fieldOf(p, 'status').value;
            const pool   = p._pool;
            const what   = pool && pool.variant ? ' (this description)' : '';
            const hint   = p.querySelector('.lmr-stock-hint');
            const stockBtn = p.querySelector('.lmr-source-btn[data-source="stock"]');

            // Wala sa Assets: bibilhin lang
            stockBtn.disabled = !pool;
            stockBtn.title = pool ? 'Take this quantity from Assets stock when saved' : 'Not in Assets';
            const canTake = pool ? Math.max(0, pool.stock) + ownTaken(p) : 0;
            const issued  = parseInt(p.dataset.issued || '0', 10) || 0;     // na-issue na sa Assets
            const need    = Math.max(0, qty - issued);                      // natitirang kailangan
            if (!pool && !issued && (sourceOf(p) || !p.dataset.sourceTouched)) setSource(p, 'purchase');
            else if (pool && !p.dataset.sourceTouched) setSource(p, canTake > 0 ? 'stock' : 'purchase');
            // Buo nang na-issue: wala nang pipiliin
            p.querySelectorAll('.lmr-source-btn').forEach(b => { if (issued >= qty && qty > 0) b.disabled = true; });

            let error = '', html = '', tag = '';
            const src = sourceOf(p);
            const issuedTxt = issued ? escH(p.dataset.issuedLabel || ('Issued ' + issued + ' from Assets')) : '';
            if (!name) {
                tag = '';
            } else if (issued && need === 0) {
                html = '<span class="lmr-stock lmr-stock-ok"><i class="bi bi-box-arrow-up-right me-1"></i>' + issuedTxt + '</span>';
                tag = 'issued';
            } else if (!src) {
                html = (issued ? '<span class="lmr-stock lmr-stock-ok me-1">' + issuedTxt + '</span>' : '') +
                       '<span class="lmr-stock lmr-stock-none"><i class="bi bi-question-circle me-1"></i>Source not set — ' +
                       'choose one, or use "Link issuance" in Details if it was issued from Assets</span>';
                tag = 'unset';
            } else if (!pool) {
                html = '<span class="lmr-stock lmr-stock-none"><i class="bi bi-cart me-1"></i>Not in Assets — for purchase</span>';
                tag = 'none';
            } else if (src === 'purchase') {
                html = '<span class="lmr-stock lmr-stock-none"><i class="bi bi-cart me-1"></i>For purchase · ' +
                       (pool.stock > 0 ? pool.stock + ' in stock' + what + ' (not used)' : 'out of stock' + what) + '</span>';
                tag = 'buy';
            } else if (!holdsStock(status)) {
                html = '<span class="lmr-stock lmr-stock-none"><i class="bi bi-slash-circle me-1"></i>' +
                       (status === 'rejected' ? 'Rejected' : 'Canceled') + ' — Assets stock is not used</span>';
                tag = 'buy';
            } else {
                const left = budget.get(pool.key);
                const pre  = issued ? '<span class="lmr-stock lmr-stock-ok me-1">' + issuedTxt + '</span>' : '';
                if (need > left) {
                    error = left > 0
                        ? 'Only ' + left + ' available in Assets' + what + '. Lower the quantity or choose "For purchase".'
                        : 'Out of stock in Assets' + what + '. Choose "For purchase".';
                    html = pre + '<span class="lmr-stock lmr-stock-out"><i class="bi bi-x-circle me-1"></i>Not enough stock — ' +
                           (left > 0 ? 'only ' + left + ' available' : 'out of stock') + what + '</span>';
                    tag = 'err';
                } else {
                    html = pre + '<span class="lmr-stock lmr-stock-ok"><i class="bi bi-check-circle me-1"></i>' + need +
                           ' reserved from Assets on save · ' + (left - need) + ' left' + what + '</span>';
                    tag = issued ? 'issued' : 'ok';
                }
                budget.set(pool.key, Math.max(0, left - need));
            }

            hint.innerHTML = html;
            p.dataset.stock = tag;

            // Mali ang Qty: pula + mensahe sa ilalim + hindi mase-save
            qtyEl.setCustomValidity(error);
            p.querySelector('.lmr-qty-error').textContent = error || 'Enter a whole number from 1 to 127.';
            if (error) qtyEl.classList.add('is-invalid');
            else if (qtyEl.checkValidity()) qtyEl.classList.remove('is-invalid');
        });
    }
    // Lumang pangalan (tinatawag pa sa ibang bahagi)
    const updateStock = () => refreshStock();

    /* Bagong stock galing server (pagka-save / delete / status) */
    function applyAssets(a) {
        if (!a) return;
        (a.items || []).forEach(x => {
            const t = assetByName.get(String(x.name).toLowerCase().trim());
            if (t) t.stock = x.stock;
        });
        (a.descs || []).forEach(x => {
            const list = descsByItem.get(String(x.item).toLowerCase().trim()) || [];
            const t = list.find(d => d.name.toLowerCase() === String(x.name).toLowerCase());
            if (t) t.stock = x.stock;
        });
    }

    /* Suggestion ng Item Description: ng napiling item lang (kapag nasa
       Assets), kung hindi ay lahat ng description */
    function scopeDescs(panel) {
        const list = descsByItem.get(fieldOf(panel, 'item').value.trim().toLowerCase());
        if (panel._descCombo) panel._descCombo.setSource(list && list.length ? list : (cfg.assetDescs || []));
    }

    /*
     * Pumili ng Item -> punuin ang Item Description (variant na may
     * pinakamaraming stock). Hindi pinapalitan ang description na sariling
     * type ng user; pinapalitan lang kapag blangko o galing din sa Assets.
     */
    function autofillDesc(panel) {
        const list = descsByItem.get(fieldOf(panel, 'item').value.trim().toLowerCase());
        const desc = fieldOf(panel, 'description');
        const cur  = desc.value.trim();
        if (list && list.length && (cur === '' || knownDescs.has(cur.toLowerCase()))
            && !list.some(d => d.name.toLowerCase() === cur.toLowerCase())) {
            desc.value = list[0].name;
            desc.classList.remove('is-invalid');
            desc.classList.add('lmr-autofilled');
            setTimeout(() => desc.classList.remove('lmr-autofilled'), 1200);
        }
        scopeDescs(panel);
    }

    /*
     * ---------------------------------------------------------------------
     *  REQUEST TYPE + DATE PURCHASED
     * ---------------------------------------------------------------------
     *  ANO ITO : Defective Return / Replacement -> kusang hinahanap ang dating
     *            unit: ang NAG-IISANG asset na hawak ng requestor na kapareho
     *            ng Item. May petsa ito = readonly; wala = ita-type ng IT (at
     *            mase-save din sa asset). Wala o marami ang tugma = type lang.
     *            New Request -> walang dating unit at petsa.
     *  DATA    : GET ?ajax=get_lmr_units&user_id=12
     *  OUTPUT  : hidden old_item_id, old_date_purchased, at hint sa ilalim
     * ---------------------------------------------------------------------
     */
    const unitCache = new Map();                       // user_id -> [{ id, name, label, held, purchased }]
    let units = [], unitsUser = 0;

    const typeOf = panel => (panel.querySelector('.lmr-type:checked') || {}).value || '';

    function syncOldUnit(panel) {
        const type = typeOf(panel);
        const idEl = fieldOf(panel, 'old_item_id');
        const date = fieldOf(panel, 'old_date_purchased');
        const hint = panel.querySelector('.lmr-old-hint');
        const prev = parseInt(idEl.value, 10) || 0;
        const name = fieldOf(panel, 'item').value.trim().toLowerCase();
        const orig = panel._oldUnit;                   // naka-save na sa LMR
        const needs = type === 'defective' || type === 'replacement';
        const matches = needs && name ? units.filter(u => u.held && u.name.toLowerCase() === name) : [];

        let unit = null;
        if (needs && orig && orig.user === unitsUser && name === panel.dataset.origItem) {
            unit = units.find(u => u.id === orig.id) || orig;
        } else if (panel._autoUnit && matches.length === 1) {
            unit = matches[0];
        }

        const id = unit ? unit.id : 0;
        // Ibang unit / New Request: huwag iwan ang petsa ng dating unit
        if (type === 'new' || (prev && prev !== id)) date.value = '';
        idEl.value = id;
        if (unit && unit.purchased) date.value = unit.purchased;
        date.readOnly = !!(unit && unit.purchased);
        date.disabled = type === 'new';

        if (type === 'new') hint.textContent = 'Not needed for a new request.';
        else if (unit && unit.purchased) hint.textContent = 'From Assets: ' + unit.label;
        else if (unit) hint.textContent = 'No record in Assets. The date you type is also saved to ' + unit.label + '.';
        else if (panel._autoUnit && matches.length > 1) hint.textContent = 'The requestor has ' + matches.length + ' of this item. Type the date.';
        else hint.textContent = '';
    }

    function loadUnits() {
        const uid = parseInt(form.elements.user_id.value, 10) || 0;
        unitsUser = uid;
        const apply = list => {
            if (uid !== unitsUser) return;             // napalitan na ang requestor
            units = list;
            panels().forEach(syncOldUnit);
        };
        apply(unitCache.get(uid) || []);               // huwag iwan ang listahan ng dating requestor
        if (!uid || unitCache.has(uid)) return;
        fetch('?ajax=get_lmr_units&user_id=' + uid, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(r => r.json())
            .then(res => {
                if (!res.success) throw new Error(res.message);
                unitCache.set(uid, res.units);
                apply(res.units);
            })
            .catch(() => toast('Could not load the assets of the requestor.', 'warning'));
    }
    itemsBox.addEventListener('change', e => {
        if (!e.target.matches('.lmr-type')) return;
        const panel = e.target.closest('.lmr-item');
        panel.querySelectorAll('.lmr-type').forEach(r => r.classList.remove('is-invalid'));
        // Na-issue na: baka ang BAGONG unit na ang hawak; huwag nang hulaan
        if (!(parseInt(panel.dataset.issued || '0', 10) > 0)) panel._autoUnit = true;
        syncOldUnit(panel);
    });

    /* Magdagdag ng isang item (d = laman, para sa Edit) */
    function addItem(d) {
        const panel = itemTpl.content.firstElementChild.cloneNode(true);
        const idx = itemSeq++;
        panel.id = 'lmrItemPanel' + idx;
        panel.querySelectorAll('[data-field]').forEach(input => {
            input.name = 'items[' + idx + '][' + input.dataset.field + ']';
            input.id = 'lmrItem' + idx + '_' + input.dataset.field;
            const lbl = input.parentElement.querySelector('.form-label');
            if (lbl) lbl.htmlFor = input.id;
        });
        // Request Type: required sa bagong item; optional sa dating LMR
        panel._autoUnit = !d;
        panel.querySelectorAll('.lmr-type').forEach(r => {
            r.name = 'items[' + idx + '][request_type]';
            r.id = 'lmrItem' + idx + '_type_' + r.value;
            r.nextElementSibling.htmlFor = r.id;
            r.required = !(d && d.id);
        });
        panel.querySelector('.lmr-type-req').classList.toggle('d-none', !!(d && d.id));
        if (d) {
            const set = (f, v) => { const el = fieldOf(panel, f); if (el && v != null) el.value = v; };
            set('request_id', d.id); set('item', d.item); set('description', d.description);
            set('quantity', d.quantity); set('uom', d.uom); set('date_needed', d.date_needed); set('remarks', d.remarks);

            // Lumang unit na naka-save
            if (d.old_item_id) {
                panel._oldUnit = { id: d.old_item_id, label: d.old_unit, user: d.user_id, purchased: d.old_asset_date };
                fieldOf(panel, 'old_item_id').value = d.old_item_id;
            }
            panel.querySelectorAll('.lmr-type').forEach(r => { r.checked = r.value === d.request_type; });
            set('old_date_purchased', d.old_date);

            // Lumang status (hal. "Received") na wala sa listahan: idagdag para hindi mapalitan
            const sel = fieldOf(panel, 'status');
            if (d.status && !Array.from(sel.options).some(o => o.value === d.status)) {
                sel.add(new Option(d.status_label || d.status, d.status));
            }
            sel.value = d.status || 'pending';

            // Source: hawak ang stock -> "From Assets stock"
            panel.dataset.taken = d.stock_taken || 0;
            panel.dataset.origItem = String(d.item || '').trim().toLowerCase();
            panel.dataset.issued = d.issued_qty || 0;
            panel.dataset.issuedLabel = d.issued_qty ? 'Issued ' + d.issued_qty + ' from Assets (#' + (d.issued_trns || []).join(', #') + ')'
                + (d.returned_qty ? ' · ' + d.returned_qty + ' returned' : '') : '';
            // Lumang item na walang tala: '' (hindi "For purchase")
            setSource(panel, d.stock_taken > 0 ? 'stock' : (d.source || ''), true);
        }
        // Dating item sa Edit: hindi tinatanggal dito (gamitin ang Delete sa table)
        if (d && d.id) panel.querySelector('.lmr-remove-item').remove();

        // Item: type + suggestion mula sa Assets (puwede rin ang sariling text)
        const combo = panel.querySelector('.lmr-item-combo');
        combo.querySelector('.itsm-combo-list').id = 'lmrItemSug' + idx;
        fieldOf(panel, 'item').setAttribute('aria-controls', 'lmrItemSug' + idx);
        itsmCombo(combo, { source: cfg.assetItems || [], free: true, emptyText: 'Not in Assets — you can still type it', badge: stockBadge });

        // Item Description: suggestion mula sa description ng items sa Assets
        const dCombo = panel.querySelector('.lmr-desc-combo');
        dCombo.querySelector('.itsm-combo-list').id = 'lmrDescSug' + idx;
        fieldOf(panel, 'description').setAttribute('aria-controls', 'lmrDescSug' + idx);
        panel._descCombo = itsmCombo(dCombo, { source: cfg.assetDescs || [], free: true, emptyText: 'No matching description in Assets — you can still type it', badge: stockBadge });
        scopeDescs(panel);

        panel.querySelectorAll('.lmr-source-btn').forEach(b => b.addEventListener('click', () => {
            if (b.disabled) return;
            setSource(panel, b.dataset.source, true);
            refreshStock();
            renderList();
        }));

        itemsBox.appendChild(panel);
        refreshStock();
        return panel;
    }

    form.querySelector('.lmr-add-item').addEventListener('click', () => {
        const prev = panels().find(p => p.classList.contains('active'));
        const panel = addItem();
        // Kopyahin ang Date Needed ng kasalukuyang item para mabilis
        if (prev) fieldOf(panel, 'date_needed').value = fieldOf(prev, 'date_needed').value;
        showItem(panel, true);
    });

    itemList.addEventListener('click', e => {
        const tab = e.target.closest('.lmr-item-tab');
        if (tab) showItem(document.getElementById(tab.dataset.panel), false);
    });
    // ↑ ↓ sa listahan
    itemList.addEventListener('keydown', e => {
        if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
        e.preventDefault();
        const all = panels();
        const i = all.findIndex(p => p.classList.contains('active'));
        const next = all[i + (e.key === 'ArrowDown' ? 1 : -1)];
        if (next) { showItem(next, false); itemList.querySelector('.lmr-item-tab.active').focus(); }
    });

    /* May na-input na ba ang user sa item na ito? (ang default na Qty 1,
       UoM "pc", Status Pending at kinopyang Date Needed ay hindi kasama) */
    function itemHasInput(panel) {
        const v = f => (fieldOf(panel, f).value || '').trim();
        return v('item') !== '' || v('description') !== '' || v('remarks') !== ''
            || (v('quantity') !== '' && v('quantity') !== '1')
            || (v('uom') !== '' && v('uom').toLowerCase() !== 'pc')
            || v('status') !== 'pending'
            || typeOf(panel) !== '' || v('old_date_purchased') !== '';
    }

    function removeItem(panel) {
        const i = panels().indexOf(panel);
        panel.remove();
        refreshStock();                      // nabakante ang stock na hawak nito
        showItem(panels()[Math.max(0, i - 1)], false);
    }

    itemsBox.addEventListener('click', e => {
        const btn = e.target.closest('.lmr-remove-item');
        if (!btn || panels().length <= 1) return;
        const panel = btn.closest('.lmr-item');

        // Blangko: tanggal agad. May laman: itanong muna
        if (!itemHasInput(panel) || !window.itsmConfirm) { removeItem(panel); return; }

        const no   = panels().indexOf(panel) + 1;
        const name = fieldOf(panel, 'item').value.trim();
        const qty  = fieldOf(panel, 'quantity').value + ' ' + fieldOf(panel, 'uom').value.trim();
        itsmConfirm({
            title:       'Remove item #' + no + '?',
            message:     'This item already has details typed in. Removing it will discard what you entered.',
            items:       [(name || 'Unnamed item') + ' (' + qty.trim() + ')'],
            note:        'Nothing is deleted from the database until you click Save.',
            confirmText: 'Remove item',
            variant:     'danger',
            onConfirm:   () => { removeItem(panel); }
        });
    });
    // Live na pagbabago ng listahan habang nagta-type
    itemsBox.addEventListener('input', e => {
        const panel = e.target.closest('.lmr-item');
        if (panel && panel.classList.contains('has-error') && Array.from(panel.querySelectorAll('[required]')).every(i => i.checkValidity())) {
            panel.classList.remove('has-error');
        }
        if (e.target.matches('[data-field="item"]')) scopeDescs(panel);
        if (e.target.matches('[data-field="item"], [data-field="quantity"], [data-field="description"]')) updateStock(panel);
        if (e.target.matches('[data-field="item"], [data-field="quantity"], [data-field="uom"]')) renderList();
    });
    itemsBox.addEventListener('change', e => { if (e.target.matches('[data-field="status"]')) { refreshStock(); renderList(); } });
    // Pumili mula sa suggestion:
    //   Item        -> punuin ang Item Description
    //   Description -> punuin ang Item (pangalan ng item na may ganoong description)
    itemsBox.addEventListener('itsm:combo-pick', e => {
        const panel = e.target.closest('.lmr-item');
        if (e.target.matches('[data-field="item"]')) {
            autofillDesc(panel);
        } else if (e.target.matches('[data-field="description"]') && e.detail && e.detail.item) {
            const item = fieldOf(panel, 'item');
            item.value = e.detail.item;
            item.classList.remove('is-invalid');
            scopeDescs(panel);
        }
        updateStock(panel);
        renderList();
    });
    // Na-type ang eksaktong pangalan ng item (hindi pinili): autofill din
    itemsBox.addEventListener('focusout', e => {
        if (!e.target.matches('[data-field="item"]')) return;
        const panel = e.target.closest('.lmr-item');
        setTimeout(() => { autofillDesc(panel); updateStock(panel); renderList(); }, 0);
    });

    function showErrors(list) {
        if (!list || !list.length) { errorsBox.classList.add('d-none'); errorsBox.innerHTML = ''; return; }
        const ul = document.createElement('ul');
        list.forEach(t => { const li = document.createElement('li'); li.textContent = t; ul.appendChild(li); });
        errorsBox.innerHTML = '<div class="fw-semibold mb-1"><i class="fas fa-circle-exclamation me-1"></i>Please fix the following:</div>';
        errorsBox.appendChild(ul);
        errorsBox.classList.remove('d-none');
        errorsBox.scrollIntoView({ block: 'nearest' });
    }

    /*
     * ---------------------------------------------------------------------
     *  validateForm()  -> true kapag ayos
     * ---------------------------------------------------------------------
     *  ANO ITO : Sariling check (naka-novalidate ang form, dahil hindi
     *            ma-focus ng browser ang field ng nakatagong item).
     *            Ang unang may mali ay ipinapakita at naka-focus.
     * ---------------------------------------------------------------------
     */
    function validateForm() {
        refreshStock();
        const errs = [];
        let focusEl = null;

        const userInput = document.getElementById('lmrUser');
        const userOk = !!form.elements.user_id.value;
        userRoot.classList.toggle('is-invalid', !userOk);
        userInput.classList.toggle('is-invalid', !userOk);
        if (!userOk) {
            errs.push(userInput.value.trim() ? 'Requestor "' + userInput.value.trim() + '" is not in the list. Choose a name from the suggestions.' : 'Please choose the requestor.');
            focusEl = userInput;
        }

        const pInput = document.getElementById('lmrPurchaser');
        const pOk = !pInput.value.trim() || !!form.elements.purchaser_id.value;
        purchRoot.classList.toggle('is-invalid', !pOk);
        pInput.classList.toggle('is-invalid', !pOk);
        if (!pOk) {
            errs.push('Purchaser "' + pInput.value.trim() + '" is not a Purchasing staff. Choose from the suggestions or leave it blank.');
            focusEl = focusEl || pInput;
        }

        let firstBad = null;
        panels().forEach((panel, i) => {
            const bad = Array.from(panel.querySelectorAll('[required], [data-field="quantity"], [data-field="old_date_purchased"]')).filter(el => !el.checkValidity());
            panel.classList.toggle('has-error', bad.length > 0);
            bad.forEach(el => el.classList.add('is-invalid'));
            if (bad.length) {
                const name = fieldOf(panel, 'item').value.trim();
                const qtyEl = fieldOf(panel, 'quantity');
                const stockMsg = qtyEl.validity.customError ? qtyEl.validationMessage : '';
                const other = bad.some(el => el !== qtyEl || !qtyEl.validity.customError);
                const label = 'Item #' + (i + 1) + (name ? ' (' + name + ')' : '') + ': ';
                if (stockMsg) errs.push(label + stockMsg);
                if (other) errs.push(label + 'please complete the required fields.');
                if (!firstBad) firstBad = { panel, el: bad[0] };
            }
        });

        if (firstBad) {
            showItem(firstBad.panel, false);
            focusEl = focusEl || firstBad.el;
        } else {
            renderList();
        }
        showErrors(errs);
        if (focusEl) {
            focusEl.focus();
            // Hindi na kailangan ang pop-up ng browser kapag may mensahe na sa ilalim ng Qty
            if (focusEl.reportValidity && focusEl.closest('.lmr-item') && !focusEl.validity.customError) focusEl.reportValidity();
        }
        return errs.length === 0;
    }
    // Alisin ang pula kapag inayos na
    form.addEventListener('input', e => { if (e.target.checkValidity && e.target.checkValidity()) e.target.classList.remove('is-invalid'); });

    /*
     * ---------------------------------------------------------------------
     *  openForm()
     * ---------------------------------------------------------------------
     *  DATA   : mode - 'create' | 'edit';  d - data ng row (edit) o
     *           { ticket } (create mula sa ticket)
     *  OUTPUT : Bukas na pop-up na may tamang laman. Edit: lahat ng item
     *           ng LMR, nakabukas ang item na pinili.
     * ---------------------------------------------------------------------
     */
    function openForm(mode, d) {
        d = d || {};
        form.reset();
        showErrors(null);
        form.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));
        itemsBox.innerHTML = '';
        itemSeq = 0;
        unitCache.clear();                             // sariwang petsa galing sa Assets
        units = [];
        unitsUser = mode === 'edit' ? (parseInt(d.user_id, 10) || 0) : 0;   // bago ang addItem(): huwag matanggal ang naka-save na unit
        formModalEl.dataset.mode = mode;
        form.elements.mode.value = mode;
        form.elements.request_id.value = mode === 'edit' ? d.id : '';

        document.getElementById('lmrFormTitle').innerHTML = mode === 'edit'
            ? '<i class="bi bi-pencil-square me-2"></i>Edit LMR ' + escH(d.lmr_no)
            : '<i class="bi bi-cart-plus me-2"></i>Create LMR';
        document.getElementById('lmrNo').value = mode === 'edit' ? d.lmr_no : (cfg.nextLmr || '') + ' (auto)';
        document.getElementById('lmrTicket').value = d.ticket || '';
        saveBtn.textContent = mode === 'edit' ? 'Save changes' : 'Save LMR';

        let start = null;
        if (mode === 'edit') {
            // Kasalukuyang laman (editable pa rin)
            userCombo.set(d.user_id, d.requestor, d.department);
            deptInput.value = d.department || '';
            purchCombo.set(d.purchaser_id, d.purchaser, 'Purchasing');

            // Lahat ng item na may parehong LMR No (ayon sa ID)
            const group = table.rows().nodes().toArray().map(rowData)
                .filter(x => x && x.lmr_no === d.lmr_no)
                .sort((a, b) => a.id - b.id);
            (group.length ? group : [d]).forEach(x => {
                const panel = addItem(x);
                if (x.id === d.id) start = panel;
            });
        } else {
            userCombo.clear();
            purchCombo.clear();
            deptInput.value = '';
            start = addItem();
        }
        loadUnits();
        showItem(start || panels()[0], false);
        formModal.show();
    }

    formModalEl.addEventListener('shown.bs.modal', () => {
        if (formModalEl.dataset.mode === 'edit') {
            const active = panels().find(p => p.classList.contains('active'));
            if (active) fieldOf(active, 'item').focus();
        } else {
            document.getElementById('lmrUser').focus();
        }
    });
    // Huwag isara habang nagse-save
    formModalEl.addEventListener('hide.bs.modal', e => { if (formBusy) e.preventDefault(); });

    form.addEventListener('submit', e => {
        e.preventDefault();
        if (formBusy) return;
        if (!validateForm()) return;

        formBusy = true;
        window.itsmBusy && itsmBusy(saveBtn, true);

        postJSON('?ajax=save_request', new FormData(form))
            .then(data => {
                formBusy = false;
                applyAssets(data.assets);          // bagong stock sa Assets
                upsertRows(data.rows);
                if (data.mode === 'create' && data.lmr_no) {
                    // Susunod na numero para sa susunod na Create
                    const n = parseInt(String(data.lmr_no).slice(3), 10);
                    if (n) cfg.nextLmr = 'IT-' + String(n + 1).padStart(6, '0');
                }
                formModal.hide();
                toast(data.message || 'Saved.', 'success');
            })
            .catch(err => {
                formBusy = false;
                const d = err.data || {};
                applyAssets(d.assets);              // baka nagbago ang stock habang nagfi-fill
                refreshStock();
                // Kulang ang stock ayon sa server: markahan ang Qty ng item na iyon
                let firstPanel = null;
                Object.keys(d.item_errors || {}).forEach(i => {
                    const panel = panels()[+i];
                    if (!panel) return;
                    const qtyEl = fieldOf(panel, 'quantity');
                    qtyEl.setCustomValidity(d.item_errors[i].message);
                    qtyEl.classList.add('is-invalid');
                    panel.querySelector('.lmr-qty-error').textContent = d.item_errors[i].message;
                    panel.classList.add('has-error');
                    firstPanel = firstPanel || panel;
                });
                if (firstPanel) showItem(firstPanel, false);
                showErrors(d.errors ? d.errors : [err.message]);
                toast(err.message, 'danger');
            })
            .finally(() => { window.itsmBusy && itsmBusy(saveBtn, false); });
    });

    // =====================================================================
    //  5. CHANGE STATUS POP-UP (isa o marami)
    // =====================================================================
    const statusModalEl = document.getElementById('lmrStatusModal');
    const statusModal   = bootstrap.Modal.getOrCreateInstance(statusModalEl);
    const statusForm    = document.getElementById('lmrStatusForm');
    const statusSave    = statusForm.querySelector('.lmr-status-save');
    let statusIds  = [];
    let statusBusy = false;

    function openStatus(ids) {
        statusIds = (ids || []).map(String).filter(id => rowNode(id));
        if (!statusIds.length) return;
        statusForm.reset();

        const datas = statusIds.map(dataById).filter(Boolean);
        const sub = statusModalEl.querySelector('.lmr-status-subtitle');
        sub.textContent = datas.length === 1 ? label(datas[0]) : datas.length + ' selected requests';

        // Kasalukuyang status (kapag iisa lang ang status ng lahat)
        const current = new Set(datas.map(d => d.status));
        statusForm.querySelectorAll('.lmr-status-option').forEach(opt => {
            opt.classList.toggle('is-current', current.size === 1 && current.has(opt.querySelector('input').value));
        });

        statusSave.textContent = datas.length === 1 ? 'Update status' : 'Update ' + datas.length + ' requests';
        statusModal.show();
    }

    statusModalEl.addEventListener('shown.bs.modal', () => {
        const first = statusForm.querySelector('.lmr-status-option:not(.is-current) input');
        if (first) first.focus();
    });
    statusModalEl.addEventListener('hide.bs.modal', e => { if (statusBusy) e.preventDefault(); });

    statusForm.addEventListener('submit', e => {
        e.preventDefault();
        if (statusBusy) return;
        const status = (statusForm.querySelector('input[name="status"]:checked') || {}).value;
        if (!status) { toast('Please choose the new status.', 'warning'); return; }

        const body = new URLSearchParams();
        statusIds.forEach(id => body.append('request_ids[]', id));
        body.append('status', status);
        body.append('comment', statusForm.elements.comment.value.trim());

        statusBusy = true;
        window.itsmBusy && itsmBusy(statusSave, true);

        postJSON('?ajax=update_status_lmr', body)
            .then(data => {
                statusBusy = false;
                applyAssets(data.assets);
                upsertRows(data.rows);
                if (statusIds.length > 1) clearSelection();
                statusModal.hide();
                toast(data.message || 'Status updated.', 'success');
            })
            .catch(err => {
                statusBusy = false;
                toast(err.message, 'danger');
            })
            .finally(() => { window.itsmBusy && itsmBusy(statusSave, false); });
    });

    // =====================================================================
    //  6. DELETE (confirm pop-up + AJAX)
    // =====================================================================
    function confirmDelete(ids) {
        const datas = (ids || []).map(dataById).filter(Boolean);
        const n = datas.length;
        if (!n || !window.itsmConfirm) return;

        const notMine = cfg.canDeleteAll ? 0 : datas.filter(d => d.created_by !== cfg.me).length;
        if (notMine === n) {
            toast(n === 1 ? 'Only admins can delete an LMR created by someone else.' : 'Only admins can delete LMRs created by others.', 'warning');
            return;
        }

        itsmConfirm({
            title:       n === 1 ? 'Delete this LMR item?' : 'Delete ' + n + ' LMR items?',
            message:     'This permanently removes the request' + (n === 1 ? '' : 's') + ' and its status history. This action cannot be undone.',
            items:       datas.map(label),
            note:        notMine ? notMine + ' item' + (notMine === 1 ? '' : 's') + ' created by others will be skipped (admins only).' : '',
            confirmText: n === 1 ? 'Delete' : 'Delete ' + n + ' items',
            variant:     'danger',
            onConfirm:   () => {
                const body = new URLSearchParams();
                datas.forEach(d => body.append('request_ids[]', d.id));
                return postJSON('?ajax=delete_requests', body).then(data => {
                    applyAssets(data.assets);
                    removeRows(data.deleted);
                    toast(data.message, data.skipped && data.skipped.length ? 'warning' : 'success');
                });
            }
        });
    }

    // =====================================================================
    //  PRINT at CSV (lahat ng nakikita, o ang mga napili)
    // =====================================================================
    const COLS = [
        ['LMR', 'lmr_no'], ['Requestor', 'requestor'], ['Ticket', 'ticket'], ['Department', 'department'],
        ['Item', 'item'], ['Description', 'description'], ['Qty', 'quantity'], ['UoM', 'uom'],
        ['Created', 'created'], ['Status', 'status_label'], ['Needed', 'needed'], ['Remarks', 'remarks']
    ];

    /*
     * ---------------------------------------------------------------------
     *  printRows()  -> "Request Report" (LUMANG FORMAT; huwag baguhin)
     * ---------------------------------------------------------------------
     *  ANO ITO : Kaparehong-kapareho ng dating Print ng IT LMR: pamagat na
     *            "Request Report", 11 column (LMR hanggang Needed), Arial
     *            12px, itim na border, status na maliliit na titik.
     *  DATA    : nodes - mga <tr> na ipi-print (lahat ng naka-filter, o ang
     *            mga napili sa bulk bar)
     *  OUTPUT  : Bagong window na may print dialog.
     * ---------------------------------------------------------------------
     */
    function printRows(nodes) {
        const rows = nodes.map(rowData).filter(Boolean);
        if (!rows.length) { toast('Nothing to print.', 'warning'); return; }
        const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

        let html = `
        <html>
        <head>
            <title>Request Report</title>
            <style>
                body { font-family: Arial; padding: 20px; }
                h2 { text-align: center; margin-bottom: 20px; }
                table {
                    width: 100%;
                    border-collapse: collapse;
                    font-size: 12px;
                }
                th, td {
                    border: 1px solid #000;
                    padding: 6px;
                    text-align: left;
                }
                th { background: #f0f0f0; }
            </style>
        </head>
        <body>

        <h2>Request Report</h2>

        <table>
            <thead>
                <tr>
                    <th>LMR</th>
                    <th>Requestor</th>
                    <th>Ticket</th>
                    <th>Department</th>
                    <th>Item</th>
                    <th>Description</th>
                    <th>Qty</th>
                    <th>UoM</th>
                    <th>Created</th>
                    <th>Status</th>
                    <th>Needed</th>
                </tr>
            </thead>
            <tbody>
        `;

        rows.forEach(r => {
            html += `
            <tr>
                <td>${esc(r.lmr_no)}</td>
                <td>${esc(r.requestor)}</td>
                <td>${esc(r.ticket)}</td>
                <td>${esc(r.department)}</td>
                <td>${esc(r.item)}</td>
                <td>${esc(r.description)}</td>
                <td>${esc(r.quantity)}</td>
                <td>${esc(r.uom)}</td>
                <td>${esc(r.created)}</td>
                <td>${esc(String(r.status_label || '').toLowerCase())}</td>
                <td>${esc(r.needed)}</td>
            </tr>
            `;
        });

        html += `
            </tbody>
        </table>

        </body>
        </html>
        `;

        const win = window.open('', '', 'width=1000,height=700');
        if (!win) { toast('Please allow pop-ups to print.', 'warning'); return; }
        win.document.write(html);
        win.document.close();
        win.print();
    }

    function exportCSV(nodes, name) {
        if (window.itsmPermGuard && !window.itsmPermGuard('aitlmr.export')) return;   // Permissions: Export
        const rows = nodes.map(rowData).filter(Boolean);
        if (!rows.length) { toast('Nothing to export.', 'warning'); return; }
        const cell = v => '"' + String(v == null ? '' : v).replace(/"/g, '""') + '"';
        const lines = [['ID'].concat(COLS.map(c => c[0])).map(cell).join(',')]
            .concat(rows.map(r => [r.id].concat(COLS.map(c => r[c[1]])).map(cell).join(',')));

        const blob = new Blob(['﻿' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = name + '_' + new Date().toISOString().slice(0, 10) + '.csv';
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(a.href), 1000);
        toast(rows.length + ' request' + (rows.length === 1 ? '' : 's') + ' exported.', 'success');
    }

    // Mga button sa itaas ng card
    document.querySelectorAll('[data-lmr-page-action]').forEach(btn => {
        btn.addEventListener('click', () => {
            switch (btn.dataset.lmrPageAction) {
                case 'create': openForm('create', { ticket: '' }); break;
                case 'print':  printRows(table.rows({ search: 'applied', order: 'applied' }).nodes().toArray()); break;
                case 'export': exportCSV(table.rows({ search: 'applied', order: 'applied' }).nodes().toArray(), 'it_lmr'); break;
            }
        });
    });

    // =====================================================================
    //  BUKSAN AGAD (galing sa lumang link: ?create=1 / ?edit=ID)
    // =====================================================================
    refreshSelection();
    const params = new URLSearchParams(location.search);
    if (cfg.openCreate) {
        openForm('create', { ticket: cfg.ticketRef || '' });
    } else if (cfg.openEdit) {
        const d = dataById(cfg.openEdit);
        if (d) openForm('edit', d);
        else toast('That request was not found. It may have been deleted.', 'warning');
    }
    // Galing sa notification: buksan ang detalye
    const openTr = params.has('open') ? rowNode(params.get('open')) : null;
    if (openTr) openDetails(openTr);
    else if (params.has('open')) toast('That request was not found. It may have been deleted.', 'warning');
    if (params.has('open')) { params.delete('open'); history.replaceState(history.state, '', location.pathname + '?' + params.toString()); }
    if (params.has('create') || params.has('edit') || params.has('ticket_id')) {
        ['create', 'edit', 'ticket_id'].forEach(k => params.delete(k));
        history.replaceState(null, '', location.pathname + '?' + params.toString());
    }
});
