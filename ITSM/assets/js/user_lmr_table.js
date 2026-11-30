/*
 * ============================================================================
 *  IT LMR - END USER: table, filter at Details pop-up
 * ============================================================================
 *  ANO ITO : Galaw ng listahan sa user portal (user/ticket/requests.php),
 *            kapareho ng admin IT LMR (assets/js/lmr_requests.js) pero
 *            pang-end user lang:
 *              1. DataTable + status chips (may bilang) + filter ▾
 *                 (Ticket, petsa) + Compact / Expand
 *                 [search] [filter ▾] [⤢] ..................... [+ Create LMR]
 *              2. Click sa row -> Details pop-up na may ‹ › (at ← →):
 *                 history, recommendations, na-issue (basa lang)
 *              3. ⋮ ng bawat row: View, Edit (sariling Pending), Print LMR
 *            Ang Create / Edit pop-up ay nasa assets/js/user_lmr.js
 *            (window.ulmrOpen).
 *
 *  GAMIT   : <script src="../assets/js/user_lmr_table.js"></script>
 *            pagkatapos ng table_view_mode.js, itsm_combo.js at user_lmr.js.
 *            Kailangan: jQuery, DataTables, Bootstrap, toast.js (showToast).
 *
 *  DATA    : data-ulmr (JSON) ng bawat <tr>; ?ajax=get_lmr_details
 *
 *  OUTPUT  : Walang return. Table, Details pop-up at toast.
 * ============================================================================
 */
jQuery(function ($) {
    const tableEl = document.getElementById('requestsTable');
    if (!tableEl) return;

    const toast   = (msg, type) => window.showToast ? showToast(msg, type) : alert(msg);
    const rowData = tr => { try { return JSON.parse(tr.dataset.ulmr); } catch (_) { return null; } };
    const escH    = s => String(s == null ? '' : s).replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    // =====================================================================
    //  1. DATATABLE + FILTER
    // =====================================================================
    // Ayos ng column (dapat tugma sa $ulmrRow sa user/ticket/requests.php)
    const COLUMNS = ['lmr', 'item', 'department', 'ticket', 'description', 'qty', 'uom',
                     'created', 'status', 'needed', 'remarks', 'actions'];

    const table = $(tableEl).DataTable({
        pageLength: 25,
        lengthMenu: [10, 25, 50, 100, 250],
        order: [[COLUMNS.indexOf('lmr'), 'desc']],
        autoWidth: false,
        columns: COLUMNS.map(name => name === 'actions' ? { name, orderable: false, searchable: false } : { name }),
        dom: "<'row mb-3 align-items-center g-2'<'col-lg-6'f><'col-lg-6 inv-toolbar'>>" +
             "<'row dt-row'<'col-12'tr>>" +
             "<'row mt-2 align-items-center'<'col-md-5'i><'col-md-7'p>>",
        language: {
            search: '',
            searchPlaceholder: 'Search LMR, item, description…',
            emptyTable: 'You have no IT LMR yet. Click "Create LMR" to request an item.',
            zeroRecords: 'No requests match your search or filter.'
        },

        // [search] [filter] [Compact|Expand] .................. [+ Create LMR]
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
        if (activeStatus && tr.dataset.status !== activeStatus) return false;
        if (!Object.keys(extra).length) return true;
        const d = rowData(tr);
        if (!d) return true;
        if (extra.ticket === 'with' && !d.ticket_id) return false;
        if (extra.ticket === 'without' && d.ticket_id) return false;
        if (extra.created_from && (!d.created_iso || d.created_iso < extra.created_from)) return false;
        if (extra.created_to && (!d.created_iso || d.created_iso > extra.created_to)) return false;
        if (extra.needed_from && (!d.date_needed || d.date_needed < extra.needed_from)) return false;
        if (extra.needed_to && (!d.date_needed || d.date_needed > extra.needed_to)) return false;
        return true;
    });

    document.querySelectorAll('.lmr-filter').forEach(btn => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('.lmr-filter').forEach(b => b.classList.toggle('active', b === btn));
            activeStatus = btn.dataset.status || '';
            table.draw();
        });
    });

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

    // =====================================================================
    //  2. MGA GAWAIN (⋮ menu, Details footer)
    // =====================================================================
    function printLmr(d) {
        if (!d.can_print) {
            toast('Printing is only available when the request status is "Proceed Request".', 'warning');
            return;
        }
        window.open('?page=ticket/includes/print_request&lmr_no=' + encodeURIComponent(d.lmr_no), '_blank');
    }

    function editLmr(d) {
        if (!d.can_edit) { toast('Only your own Pending requests can be edited.', 'warning'); return; }
        if (window.ulmrOpen) window.ulmrOpen('edit', d);
    }

    function runAction(action, tr) {
        const d = rowData(tr);
        if (!d) return;
        if (action === 'view')  openDetails(tr);
        if (action === 'edit')  editLmr(d);
        if (action === 'print') printLmr(d);
    }

    // Click sa row -> Details; ⋮ menu -> gawain
    $(tableEl).on('click', 'tbody tr', function (e) {
        const a = e.target.closest('[data-ulmr-action]');
        if (a) { e.preventDefault(); runAction(a.dataset.ulmrAction, this); return; }
        if (e.target.closest('a, button, .dropdown, input')) return;
        if (!this.dataset.ulmr) return;                   // "No entries" row
        openDetails(this);
    });

    // =====================================================================
    //  3. DETAILS POP-UP na may ‹ › at ← →
    // =====================================================================
    const detailsEl    = document.getElementById('lmrDetailsModal');
    const detailsModal = bootstrap.Modal.getOrCreateInstance(detailsEl);
    let currentRow = null;
    let detailsReq = 0;                                  // para hindi magulo ang sagot ng lumang fetch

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
        pill.className = (tr.querySelector('.lmr-status') || {}).className || 'lmr-status';
        pill.textContent = d.status_label;

        setField('requestor', d.requestor);
        setField('department', d.department);
        setField('item', d.item);
        setField('description', d.description);
        setField('qty', d.quantity ? d.quantity + ' ' + (d.uom || '') : '');
        setField('ticket', d.ticket, d.ticket
            ? '<a href="?page=ticket/view&ticket_id=' + encodeURIComponent(d.ticket_id) + '" class="lmr-ticket-link">' + escH(d.ticket) + '</a>' : '');
        setField('created', d.created);
        setField('needed', d.needed);
        setField('remarks', d.remarks);
        setField('created_by', '…');

        // Mga button sa ibaba: ayon sa puwedeng gawin
        detailsEl.querySelector('[data-ulmr-detail="edit"]').classList.toggle('d-none', !d.can_edit);
        detailsEl.querySelector('[data-ulmr-detail="print"]').classList.toggle('d-none', !d.can_print);

        const hist   = document.getElementById('lmrDHistory');
        const recs   = document.getElementById('lmrDRecs');
        const issued = document.getElementById('lmrDIssued');
        const recCount = document.getElementById('lmrDRecCount');
        hist.innerHTML = '<li class="lmr-tl-empty"><span class="spinner-border spinner-border-sm me-2"></span>Loading…</li>';
        lmrHistoryPanel(null);                            // naglo-load pa
        lmrRecsLoading(recs, recCount);
        issued.innerHTML = '<li class="text-muted small">Loading…</li>';

        const req = ++detailsReq;
        fetch('?ajax=get_lmr_details&request_id=' + encodeURIComponent(d.id), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(r => r.json())
            .then(res => {
                if (req !== detailsReq) return;
                if (!res.success) throw new Error(res.message || 'Could not load the details.');
                setField('created_by', res.created_by);
                lmrHistoryPanel((res.history || []).length);   // nakatago kapag walang laman
                timeline(hist, res.history, 'No status changes yet.', h =>
                    '<li><div class="lmr-tl-head"><b>' + escH(h.from || '—') + '</b> <i class="bi bi-arrow-right"></i> <b>' + escH(h.to) + '</b></div>' +
                    '<div class="lmr-tl-meta">' + escH(h.when) + (h.by ? ' · ' + escH(h.by) : '') + '</div>' +
                    (h.comment ? '<div class="lmr-tl-text">' + escH(h.comment) + '</div>' : '') + '</li>');
                lmrRenderRecs(recs, recCount, res.recommendations);   // kanang panel, parang Facebook
                const iss = res.issuances || [];
                issued.innerHTML = iss.length
                    ? iss.map(t => '<li><span><b>#' + t.id + '</b> · ' + escH(t.date) + ' · ' + t.qty + ' × ' + escH(t.item) +
                          (t.code ? ' <span class="text-muted">(' + escH(t.code) + ')</span>' : '') +
                          (t.action === 'returned'
                              ? ' <span class="lmr-src lmr-src-returned">Returned' + (t.returned ? ' ' + escH(t.returned) : '') + '</span>'
                              : ' <span class="lmr-src lmr-src-issued">With you</span>') + '</span></li>').join('')
                    : '<li class="text-muted small">Nothing has been issued for this item yet.</li>';
            })
            .catch(err => {
                if (req !== detailsReq) return;
                setField('created_by', '');
                const msg = '<li class="lmr-tl-empty text-danger">' + escH(err.message || 'Could not load.') + '</li>';
                hist.innerHTML = recs.innerHTML = issued.innerHTML = msg;
            });

        updateNav();
    }

    // Counter "3 / 12" at enable/disable ng ‹ ›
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
        document.dispatchEvent(new CustomEvent('itsm:opened', { detail: { g: 'it_lmr', ids: table.rows().nodes().toArray().filter(x => x.dataset.lmrNo === tr.dataset.lmrNo).map(x => x.dataset.requestId) } }));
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

    // Print: bukas pa rin ang Details. Edit: isara muna ang Details, tapos buksan ang form
    detailsEl.querySelector('.modal-footer').addEventListener('click', e => {
        const btn = e.target.closest('[data-ulmr-detail]');
        if (!btn || !currentRow) return;
        const d = rowData(currentRow);
        if (btn.dataset.ulmrDetail === 'print') { printLmr(d); return; }
        detailsEl.addEventListener('hidden.bs.modal', () => editLmr(d), { once: true });
        detailsModal.hide();
    });

    // Galing sa notification (?open=ID): buksan ang detalye
    const qOpen = new URLSearchParams(location.search);
    if (qOpen.has('open')) {
        const tr = table.rows().nodes().toArray().find(x => x.dataset.requestId === qOpen.get('open'));
        if (tr) openDetails(tr);
        qOpen.delete('open');
        history.replaceState(history.state, '', location.pathname + '?' + qOpen.toString());
    }
});
