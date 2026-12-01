/*
 * ============================================================================
 *  ISSUANCE TABLE
 * ============================================================================
 *  ANO ITO : Galaw ng "Issuance Record" page (admin/inventory/transactions.php):
 *              1. DataTable (search, sort, [25 ▾] Showing ...)
 *              2. [Code ▾] column: Code | Brand | Model | Serial
 *              3. Click sa row -> Transaction Details modal, may ‹ › (at ← →)
 *                 para sa naunang / susunod na row
 *              4. Right-click (admin) -> Edit / Return / Print
 *              5. Print at Export CSV ng LAHAT ng naka-filter na row
 *              6. Checkbox + bulk bar (Select all, Unselect all,
 *                 Print / Export ng napili)
 *
 *  GAMIT   : <script src="../assets/js/issuance.js"></script>
 *            (kasunod ng table_view_mode.js para sa Compact / Expand)
 *
 *  DATA    : data-* ng bawat <tr> (includes/trans_row.php)
 *
 *  OUTPUT  : Walang return; galaw lang ng page.
 * ============================================================================
 */
jQuery(function ($) {
    const tableEl = document.getElementById('transactionTable');
    if (!tableEl) return;

    // HTML-escape para sa text na isinusulat sa page
    const esc = v => String(v ?? '').replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    // Ayos ng column (dapat tugma sa trans_row_html)
    const COLUMNS = ['select', 'id', 'user', 'item', 'switch', 'code', 'brand', 'model', 'serial',
                     'qty', 'date', 'retstat', 'returned', 'status', 'extra'];

    // =========================================================================
    //  0. ISSUANCE NA MAY MARAMING ITEM (row ng issuance + mga item sa ilalim)
    // -------------------------------------------------------------------------
    //  ANO ITO : <tr class="trn-grp-row"> = isang issuance (hal. ISS-2026-00012
    //            · 3 items). Nasa <template class="trn-grp-lines"> ang mga item;
    //            lumalabas sa ilalim kapag pinindot (DataTables child rows).
    //            Search: bukas ang issuance at iyon lang ang tugmang item.
    // =========================================================================
    const grpTr = {}, lines = {}, userOpen = {};
    tableEl.querySelectorAll('tbody tr.trn-grp-row').forEach(tr => { grpTr[tr.dataset.issuanceId] = tr; });
    document.querySelectorAll('template.trn-grp-lines').forEach(t => {
        lines[t.dataset.issuanceId] = Array.from(t.content.children).filter(n => n.tagName === 'TR').map(n => {
            const tr = document.importNode(n, true);
            tr.classList.add('trn-line-row', 'inv-unit-row');   // itsura: inventory_table.css
            return tr;
        });
        t.remove();
    });

    // =========================================================================
    //  1. TABLE
    // =========================================================================
    const table = $(tableEl).DataTable({
        pageLength: 25,
        lengthMenu: [10, 25, 50, 100, 250, 500, 1000],
        columns: COLUMNS.map(name => {
            if (name === 'select') return { name, orderable: false, searchable: false, className: 'inv-check-cell' };
            if (name === 'extra')  return { name, visible: false };
            return { name };
        }),
        order: [[COLUMNS.indexOf('id'), 'desc']],
        autoWidth: false,
        dom: "<'row mb-3 align-items-center g-2'<'col-lg-6'f><'col-lg-6 inv-toolbar'>>" +
             "<'row dt-row'<'col-12'tr>>" +
             "<'row mt-2 align-items-center'<'col-md-5'i><'col-md-7'p>>",
        language: {
            search: '',
            searchPlaceholder: 'Search user, item, code, serial...',
            emptyTable: 'No issuance records found',
            zeroRecords: 'No matching records'
        },

        // [search] [filter] [Compact|Expand] ........ [Print] [Export CSV]
        initComplete: function () {
            const wrap  = document.getElementById('transactionTable_wrapper');
            const slot  = wrap.querySelector('.inv-toolbar');
            const label = wrap.querySelector('.dataTables_filter label');
            const btns  = document.getElementById('trnToolbarButtons');
            if (btns && slot) slot.appendChild(btns);
            if (label) {
                label.after(document.getElementById('trnFilterDropdown'));
                document.getElementById('trnFilterDropdown').after(document.getElementById('trnViewToggle'));
            }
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

    // ---- Issuance: search, bukas / sara, at listahan ng mga ITEM (hindi row ng issuance)
    const words = () => String(table.search() || '').toLowerCase().split(/\s+/).filter(Boolean);
    const hay = tr => (tr._hay ??= Object.values(tr.dataset).join(' ').toLowerCase());
    function matching(id, w) {
        const list = lines[id] || [];
        if (!w.length) return list;
        const m = list.filter(tr => w.every(x => hay(tr).includes(x)));
        return m.length ? m : list;
    }
    function setOpen(id, on) {
        const tr = grpTr[id];
        if (!tr) return;
        const row = table.row(tr);
        if (on) { row.child(lines[id] || []); row.child.show(); } else if (row.child.isShown()) row.child.hide();
        tr.classList.toggle('inv-grp-open', on);
        tr.querySelector('.inv-grp-toggle')?.setAttribute('aria-expanded', on ? 'true' : 'false');
    }
    function applyFilter() {
        const w = words();
        table.rows({ page: 'current' }).nodes().each(tr => {
            if (!tr.classList.contains('trn-grp-row')) return;
            const id = tr.dataset.issuanceId, keep = matching(id, w);
            (lines[id] || []).forEach(l => l.classList.toggle('inv-unit-hidden', !keep.includes(l)));
            setOpen(id, w.length ? true : !!userOpen[id]);
        });
    }
    table.on('draw', applyFilter);
    applyFilter();
    // Lahat ng ITEM na <tr> (kasama ang nasa loob ng issuance), sa pagkakasunod ng table
    function flat(opts) {
        const w = opts && opts.search === 'applied' ? words() : [];
        const out = [];
        table.rows(opts || {}).nodes().each(tr => {
            if (tr.classList.contains('trn-grp-row')) out.push(...matching(tr.dataset.issuanceId, w));
            else out.push(tr);
        });
        return out;
    }
    const entryOf = tr => (tr && tr.dataset.issuanceId && grpTr[tr.dataset.issuanceId] && tr.classList.contains('trn-line-row')) ? grpTr[tr.dataset.issuanceId] : tr;

    // Click sa row ng issuance = bukas / sara (hindi sa checkbox / link)
    tableEl.addEventListener('click', e => {
        const tr = e.target.closest('tr.trn-grp-row');
        if (!tr || e.target.closest('.inv-check-cell, a, input')) return;
        const id = tr.dataset.issuanceId;
        const on = !table.row(tr).child.isShown();
        if (on) userOpen[id] = true; else delete userOpen[id];
        setOpen(id, on);
        if (on) applyFilter();
    });
    tableEl.addEventListener('keydown', e => {
        const b = e.target.closest('.trn-grp-row .inv-grp-toggle');
        if (b && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); b.click(); }
    });

    $(document).on('change', '#transactionTable_wrapper .inv-len-select', function () {
        table.page.len(parseInt(this.value, 10)).draw();
    });

    // =========================================================================
    //  2. [Code ▾] COLUMN SWITCH
    // -------------------------------------------------------------------------
    //  Nasa cell ang Code, Brand, Model at Serial; ang data-show-item ng
    //  <table> ang nagsasabi kung alin ang nakikita (CSS). Ang sort ay
    //  sumusunod sa napili (data-order ng cell).
    // =========================================================================
    const SWITCH = {
        code:   { label: 'Code',   key: 'item_code' },
        brand:  { label: 'Brand',  key: 'brand' },
        model:  { label: 'Model',  key: 'model' },
        serial: { label: 'Serial', key: 'serial_number' }
    };
    const switchIdx = COLUMNS.indexOf('switch');

    function showSwitch(name) {
        if (!SWITCH[name]) return;
        tableEl.dataset.showItem = name;
        const th = table.column(switchIdx).header();
        th.querySelector('.inv-th-label').textContent = SWITCH[name].label;
        th.querySelectorAll('[data-show]').forEach(b => b.classList.toggle('active', b.dataset.show === name));

        table.rows().every(function () { setSwitchOrder(this.node()); });
        table.rows().invalidate('dom').draw(false);
    }

    // Sort ng [Code ▾] = value ng napili (hal. Model) para sa isang row
    function setSwitchOrder(tr) {
        const key  = (SWITCH[tableEl.dataset.showItem] || SWITCH.code).key;
        const cell = tr.cells[switchIdx];
        if (cell) cell.setAttribute('data-order', tr.dataset[key] || '');
    }

    // Nasa loob ng <th> ang ▾; huwag hayaang mag-sort ang click dito
    document.addEventListener('click', function (e) {
        const toggle = e.target.closest('.trn-col-toggle');
        const option = e.target.closest('#transactionTable .inv-col-switch [data-show]');
        const inMenu = e.target.closest('#transactionTable .inv-col-switch .dropdown-menu');

        if (toggle) {
            e.stopPropagation();
            e.preventDefault();
            bootstrap.Dropdown.getOrCreateInstance(toggle, { popperConfig: { strategy: 'fixed' } }).toggle();
            return;
        }
        if (option) {
            e.stopPropagation();
            e.preventDefault();
            bootstrap.Dropdown.getOrCreateInstance(option.closest('.inv-col-switch').querySelector('.trn-col-toggle')).hide();
            showSwitch(option.dataset.show);
            return;
        }
        if (inMenu) e.stopPropagation();
    }, true);

    // =========================================================================
    //  3. ROW CLICK -> DETAILS MODAL
    // =========================================================================
    const modalEl = document.getElementById('transactionModal');

    let currentRow = null;                                // row na nasa modal

    // Lahat ng row ayon sa kasalukuyang search + sort (lahat ng page)
    const navRows = () => flat({ search: 'applied', order: 'applied' });

    function fillDetails(tr) {
        currentRow = tr;
        const d = tr.dataset;
        $(tableEl).find('tbody tr').removeClass('inv-row-selected');
        tr.classList.add('inv-row-selected');

        const show = v => (v && String(v).trim() !== '') ? v : '—';
        $('#modalTransId').text(d.transaction);
        // Pangalan ng user = link sa profile pop-up (user_profile.js)
        if (d.userId && d.userId !== '0') {
            $('#modalUser').html(`<a href="index.php?page=organization/includes/user_assets&user_id=${encodeURIComponent(d.userId)}" class="trn-user">${esc(d.user)}</a>`);
        } else {
            $('#modalUser').text(show(d.user));
        }
        // Item = link sa Assets page; bubukas doon ang Details ng asset na ito
        if (d.itemId && d.itemId !== '0') {
            $('#modalItem').html(`<a href="index.php?page=inventory/all_assets&view_item=${encodeURIComponent(d.itemId)}" class="trn-item-link" title="Open this asset in Assets">${esc(show(d.item))} <i class="bi bi-box-arrow-up-right small"></i></a>`);
        } else {
            $('#modalItem').text(show(d.item));
        }
        $('#modalBrand').text(show(d.brand));
        $('#modalModel').text(show(d.model));
        $('#modalSerial').text(show(d.serial_number));
        $('#modalQty').text(show(d.qty));
        $('#modalDate').text(show(d.date));
        $('#modalReturned').text(show(d.returnedLabel));
        $('#modalRemarks').text(show(d.remarksView));     // sarili, o ang iisang remarks ng issuance
        $('#modalStatus').text(show(d.status));
        $('#modalCpu').text(show(d.cpu));
        $('#modalRam').text(show(d.ram));
        $('#modalRom').text(show(d.rom));
        $('#modalOs').text(show(d.os));
        $('#modalReceived').text(show(d.received));
        // Issuance No. + link sa slip (kapag kasama sa isang issuance)
        $('#modalIssuanceWrap').toggleClass('d-none', !d.issuance_no);
        $('#modalIssuance').html(d.issuance_no
            ? `${esc(d.issuance_no)} <a href="?page=inventory/print/print_issuance&id=${encodeURIComponent(d.issuanceId)}" target="_blank" rel="noopener" class="small ms-1" data-perm="tx.print"><i class="bi bi-printer"></i> Print slip</a>`
            : '');
        updateNav();
    }

    // Counter "12 / 350" at enable/disable ng ‹ ›
    function updateNav() {
        const rows = navRows();
        const i = rows.indexOf(currentRow);
        $('#trnNavCounter').text(i >= 0 ? `${i + 1} / ${rows.length}` : '');
        $('#trnPrevBtn').prop('disabled', i <= 0);
        $('#trnNextBtn').prop('disabled', i < 0 || i >= rows.length - 1);
    }

    // Lumipat sa naunang (-1) / susunod (+1) na row; sundan din ang page ng table
    function step(dir) {
        const rows = navRows();
        const i = rows.indexOf(currentRow);
        const next = rows[i + dir];
        if (i < 0 || !next) return;
        // Page ng table kung saan nakikita ang item (o ang issuance nito)
        const pos = table.rows({ search: 'applied', order: 'applied' }).nodes().toArray().indexOf(entryOf(next));
        const page = pos >= 0 ? Math.floor(pos / table.page.len()) : table.page();
        if (page !== table.page()) table.page(page).draw(false);
        fillDetails(next);
    }

    $(tableEl).on('click', 'tbody tr', function (e) {
        if (e.button !== 0 || $(e.target).closest('a, button, .dt-stop').length) return;
        if (!this.dataset.transaction) return;            // "No entries" row
        fillDetails(this);
        if (modalEl) bootstrap.Modal.getOrCreateInstance(modalEl).show();
    });

    $('#trnPrevBtn').on('click', () => step(-1));
    $('#trnNextBtn').on('click', () => step(1));

    // ← / → habang bukas ang Details (hindi kapag nagta-type)
    document.addEventListener('keydown', function (e) {
        if (!modalEl || !modalEl.classList.contains('show')) return;
        if (e.target.closest('input, textarea, select, [contenteditable]')) return;
        if (e.key === 'ArrowLeft')  { e.preventDefault(); step(-1); }
        if (e.key === 'ArrowRight') { e.preventDefault(); step(1); }
    });

    // =========================================================================
    //  4. RIGHT-CLICK MENU (admin lang; wala ang #contextMenu kapag hindi)
    // =========================================================================
    const menu = document.getElementById('contextMenu');
    let menuRow = null;                                   // row na na-right-click
    if (menu) {
        const returnLink        = document.getElementById('returnLink');
        const printLink         = document.getElementById('printLink');
        const printReturnedLink = document.getElementById('printReturnedLink');
        const editLink          = document.getElementById('editLink');

        $(tableEl).on('contextmenu', 'tbody tr', function (e) {
            const id  = this.dataset.transaction;
            const iss = this.dataset.issuanceId;                  // kasama sa isang issuance (o ang row mismo ng issuance)
            if (!id && !iss) return;
            e.preventDefault();
            menuRow = this;

            if (iss) {
                // ISSUANCE: Return = ilang item nang sabay; Print = buong issuance (lahat ng item sa iisang form)
                const all  = issLines(iss);
                const open = all.filter(tr => tr.dataset.returned === '0').length;
                const back = all.length - open;
                const slip = '?page=inventory/print/print_issuance&id=' + encodeURIComponent(iss);
                // Edit: ang BUONG issuance (hindi ang isang item sa ilalim nito)
                editLink.style.display = 'block';
                editLink.href = '#';
                editLink.lastChild.textContent = all.length > 1 ? ` Edit Issuance (${all.length} items)` : ' Edit Issuance';
                returnLink.style.display        = open ? 'block' : 'none';
                printReturnedLink.style.display = back ? 'block' : 'none';
                returnLink.href        = '#';
                printLink.href         = slip;
                printReturnedLink.href = slip + '&returned=1';
                returnLink.lastChild.textContent        = all.length > 1 ? ` Return items (${open} with user)` : ' Return';
                printLink.lastChild.textContent         = all.length > 1 ? ` Print Issuance (${all.length} items)` : ' Print Issuance';
                printReturnedLink.lastChild.textContent = all.length > 1 ? ` Print Returned (${back} items)` : ' Print Returned';
            } else {
                const notReturned = this.dataset.returned === '0';
                editLink.style.display = 'block';
                editLink.lastChild.textContent = ' Edit';
                printLink.href = '?page=inventory/print/print_transaction&id=' + id;
                editLink.href  = '?page=inventory/crud/edit_transaction&id=' + id;
                returnLink.lastChild.textContent = ' Return';
                printLink.lastChild.textContent = ' Print Issuance';
                printReturnedLink.lastChild.textContent = ' Print Returned';

                returnLink.style.display        = notReturned ? 'block' : 'none';
                printReturnedLink.style.display = notReturned ? 'none' : 'block';
                if (notReturned) returnLink.href = '?page=inventory/crud/return_item&id=' + id;
                else printReturnedLink.href = '?page=inventory/print/print_returned&id=' + id;
            }

            menu.style.top  = e.pageY + 'px';
            menu.style.left = e.pageX + 'px';
            menu.style.display = 'block';
        });

        document.addEventListener('click', () => { menu.style.display = 'none'; });
        document.addEventListener('keydown', e => { if (e.key === 'Escape') menu.style.display = 'none'; });

        // Edit / Return = pop-up (Ctrl/Cmd-click: lumang link pa rin)
        editLink.addEventListener('click', e => {
            if (!menuRow) return;
            if (menuRow.dataset.issuanceId) {                    // issuance: i-edit ang buong issuance
                e.preventDefault();
                openEditIss(menuRow.dataset.issuanceId);
                return;
            }
            if (e.ctrlKey || e.metaKey) return;
            e.preventDefault();
            openEdit(menuRow);
        });
        returnLink.addEventListener('click', e => {
            if (!menuRow) return;
            const iss = menuRow.dataset.issuanceId;
            if (iss) {                                            // issuance: ilang item nang sabay
                e.preventDefault();
                openReturnMany(iss, menuRow.dataset.transaction ? [menuRow.dataset.transaction] : null);
                return;
            }
            if (e.ctrlKey || e.metaKey) return;
            e.preventDefault();
            openReturn(menuRow);
        });
    }

    // =========================================================================
    //  4b. EDIT / RETURN POP-UP (AJAX, walang reload)
    // -------------------------------------------------------------------------
    //  ANO ITO : Pinupuno ang form mula sa data-* ng row; pag-save, pinapalitan
    //            ang row sa table at may toast.
    //  DATA    : POST ?ajax=update_transaction / ?ajax=return_transaction
    //  OUTPUT  : { success, message, row_html }
    // =========================================================================
    const rowById = id => flat({}).find(tr => tr.dataset.transaction === String(id)) || null;

    // Kasama sa isang issuance: buuin ulit ang listahan (walang buong reload)
    let reloadTimer = null;
    const reloadSoon = () => { clearTimeout(reloadTimer); reloadTimer = setTimeout(() => window.itsmNav ? window.itsmNav.reload() : location.reload(), 400); };

    function putRow(html) {
        const holder = document.createElement('tbody');
        holder.innerHTML = html;
        const fresh = holder.querySelector('tr');
        if (!fresh) return;
        if (fresh.dataset.issuanceId) { reloadSoon(); return; }
        setSwitchOrder(fresh);
        const old = rowById(fresh.dataset.transaction);
        if (old) table.row(old).remove();
        table.row.add(fresh).draw(false);
        fresh.classList.add('inv-row-new');
    }

    async function post(url, body) {
        const res  = await fetch(url, { method: 'POST', body, credentials: 'same-origin' });
        const text = await res.text();
        let data;
        try { data = JSON.parse(text); }
        catch (_) {
            throw new Error(res.redirected || /login/i.test(text)
                ? 'Your session has expired. Please log in again.'
                : 'Server error. Please reload the page and try again.');
        }
        if (!res.ok || !data.success) throw new Error(data.message || 'Something went wrong. Please try again.');
        return data;
    }

    // Maikling buod sa itaas ng form: #ID · User · Item (Code)
    function infoHtml(d) {
        return `<div class="fw-semibold">${esc(d.item || '—')} <span class="inv-code text-muted">${esc(d.item_code || '')}</span></div>`
             + `<div class="small text-muted">#${esc(d.transaction)} · ${esc(d.user || '—')} · ${esc(d.date || '')}</div>`;
    }

    function setupForm(form, url, onDone) {
        if (!form) return;
        const modalEl = form.closest('.modal');
        const errBox  = form.querySelector('[data-error]');
        const saveBtn = form.querySelector('[data-save]');

        modalEl.addEventListener('hidden.bs.modal', () => {
            errBox.classList.add('d-none');
            form.classList.remove('was-validated');
        });

        form.addEventListener('submit', async e => {
            e.preventDefault();
            errBox.classList.add('d-none');
            if (!form.checkValidity()) { form.classList.add('was-validated'); return; }

            saveBtn.disabled = true;
            saveBtn.querySelector('.spinner-border').classList.remove('d-none');
            try {
                const data = await post(url, new FormData(form));
                if (data.row_html) putRow(data.row_html);
                (data.extra_rows_html || []).forEach(putRow);      // hal. naibalik na bahagi (hinati)
                bootstrap.Modal.getOrCreateInstance(modalEl).hide();
                window.showToast?.(data.message, 'success');
                onDone?.(data);
            } catch (err) {
                errBox.textContent = err.message;
                errBox.classList.remove('d-none');
            } finally {
                saveBtn.disabled = false;
                saveBtn.querySelector('.spinner-border').classList.add('d-none');
            }
        });
    }

    const editForm   = document.getElementById('trnEditForm');
    const returnForm = document.getElementById('trnReturnForm');
    setupForm(editForm, 'index.php?ajax=update_transaction');
    setupForm(returnForm, 'index.php?ajax=return_transaction');

    // Reason of Issuance (radio): nakatago at hindi ipinapadala kapag Borrow
    function setReason(form, value, action) {
        const hide = action === 'borrowed';
        form.querySelector('.issuance-reason').parentElement.classList.toggle('d-none', hide);
        form.querySelectorAll('input[name="reason"]').forEach(r => {
            r.disabled = hide;
            if (value !== undefined) r.checked = r.value === (value || '');
        });
    }
    [editForm, document.getElementById('trnEditIssForm')].forEach(f => {
        f?.elements['action'].addEventListener('change', e => setReason(f, undefined, e.target.value));
    });

    function openEdit(tr) {
        if (!editForm || !tr) return;
        const d = tr.dataset;
        editForm.elements['transaction_id'].value = d.transaction;
        editForm.elements['action'].value         = ['issued', 'borrowed', 'returned'].includes(d.status) ? d.status : 'issued';
        editForm.elements['quantity'].value       = d.qty || 1;
        setReason(editForm, d.reason, editForm.elements['action'].value);
        editForm.elements['remarks'].value        = d.remarks || '';
        editForm.querySelector('[data-info]').innerHTML = infoHtml(d);
        bootstrap.Modal.getOrCreateInstance(editForm.closest('.modal')).show();
    }

    function openReturn(tr) {
        if (!returnForm || !tr) return;
        const d = tr.dataset;
        if (d.returned === '1') { window.showToast?.('This item was already returned.', 'warning'); return; }
        const today = new Date();
        const iso = new Date(today.getTime() - today.getTimezoneOffset() * 60000).toISOString().slice(0, 10);

        returnForm.elements['transaction_id'].value    = d.transaction;
        returnForm.querySelector('#trnRetIssued').value = d.qty || '';
        returnForm.elements['quantity_returned'].value = d.qty || 1;
        returnForm.elements['quantity_returned'].max   = d.qty || 1;
        returnForm.elements['date_returned'].value     = iso;
        returnForm.elements['remarks'].value           = d.remarks || '';
        returnForm.querySelector('[data-info]').innerHTML = infoHtml(d);
        bootstrap.Modal.getOrCreateInstance(returnForm.closest('.modal')).show();
    }

    // =========================================================================
    //  4c. RETURN ITEMS (ilang item ng isang issuance nang sabay)
    // -------------------------------------------------------------------------
    //  DATA   : POST ?ajax=return_items  lines[i][transaction_id|quantity]
    //  OUTPUT : toast, refresh ng listahan, at (kung naka-check) ang Returned
    //           Asset Form ng mga naibalik sa bagong tab
    // =========================================================================
    // Lahat ng item ng isang issuance (naka-group man o isa lang)
    function issLines(iss) {
        return lines[iss] || flat({}).filter(tr => tr.dataset.issuanceId === String(iss) && tr.dataset.transaction);
    }

    const rmForm = document.getElementById('trnReturnManyForm');
    let rmIss = null;
    function rmRefresh() {
        if (!rmForm) return;
        const rows = Array.from(rmForm.querySelectorAll('tbody tr'));
        const on = rows.filter(tr => tr.querySelector('.trn-rm-check').checked);
        rows.forEach(tr => tr.classList.toggle('trn-rm-off', !tr.querySelector('.trn-rm-check').checked));
        const all = document.getElementById('trnRmAll');
        all.checked = on.length === rows.length && rows.length > 0;
        all.indeterminate = on.length > 0 && on.length < rows.length;
        const units = on.reduce((n, tr) => n + (+tr.querySelector('.trn-rm-qty').value || 0), 0);
        rmForm.querySelector('[data-count]').textContent = on.length ? `${on.length} item${on.length > 1 ? 's' : ''} · ${units} unit${units > 1 ? 's' : ''}` : 'Choose the items to return.';
        rmForm.querySelector('[data-label]').textContent = on.length > 1 ? `Return ${on.length} items` : 'Return item';
        rmForm.querySelector('[data-save]').disabled = !on.length;
    }

    function openReturnMany(iss, only) {
        if (!rmForm) return;
        const open = issLines(iss).filter(tr => tr.dataset.returned === '0');
        if (!open.length) { window.showToast?.('All items of this issuance were already returned.', 'warning'); return; }
        rmIss = iss;
        const d0 = open[0].dataset;
        rmForm.querySelector('[data-info]').innerHTML =
            `<div class="fw-semibold">${esc(d0.issuance_no || '')} <span class="text-muted fw-normal">· ${open.length} item${open.length > 1 ? 's' : ''} with the user</span></div>`
          + `<div class="small text-muted">${esc(d0.user || '—')} · ${esc(d0.date || '')}</div>`;
        rmForm.querySelector('tbody').innerHTML = open.map(tr => {
            const d = tr.dataset;
            const checked = !only || only.includes(d.transaction);
            return `<tr data-id="${esc(d.transaction)}">
                <td><input type="checkbox" class="form-check-input trn-rm-check" ${checked ? 'checked' : ''} aria-label="Return ${esc(d.item)}"></td>
                <td><div class="fw-semibold">${esc(d.item)}</div><div class="trn-rm-sub"><code>${esc(d.item_code)}</code> · ${esc([d.brand, d.model].filter(Boolean).join(' '))}${d.serial_number && d.serial_number !== 'N/A' ? ' · SN ' + esc(d.serial_number) : ''} · #${esc(d.transaction)}</div></td>
                <td class="text-end">${esc(d.qty)}</td>
                <td><input type="number" class="form-control form-control-sm trn-rm-qty" min="1" max="${esc(d.qty)}" value="${esc(d.qty)}" aria-label="Quantity to return"></td>
            </tr>`;
        }).join('');
        const t = new Date();
        rmForm.elements['date_returned'].value = new Date(t.getTime() - t.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
        rmForm.elements['remarks'].value = '';
        rmForm.querySelector('[data-error]').classList.add('d-none');
        rmRefresh();
        bootstrap.Modal.getOrCreateInstance(rmForm.closest('.modal')).show();
    }

    if (rmForm) {
        rmForm.addEventListener('input', rmRefresh);
        rmForm.addEventListener('change', e => {
            if (e.target.id === 'trnRmAll') rmForm.querySelectorAll('.trn-rm-check').forEach(c => { c.checked = e.target.checked; });
            rmRefresh();
        });
        rmForm.addEventListener('submit', async e => {
            e.preventDefault();
            const err = rmForm.querySelector('[data-error]');
            err.classList.add('d-none');
            if (!rmForm.elements['date_returned'].value) { rmForm.elements['date_returned'].reportValidity(); return; }
            const fd = new FormData();
            fd.append('date_returned', rmForm.elements['date_returned'].value);
            fd.append('remarks', rmForm.elements['remarks'].value);
            let k = 0, bad = null;
            rmForm.querySelectorAll('tbody tr').forEach(tr => {
                if (!tr.querySelector('.trn-rm-check').checked) return;
                const q = tr.querySelector('.trn-rm-qty');
                if (!(+q.value >= 1 && +q.value <= +q.max)) bad = bad || q;
                fd.append(`lines[${k}][transaction_id]`, tr.dataset.id);
                fd.append(`lines[${k}][quantity]`, q.value);
                k++;
            });
            if (bad) { bad.classList.add('is-invalid'); bad.focus(); err.textContent = 'Quantity to return must be from 1 to the quantity with the user.'; err.classList.remove('d-none'); return; }
            const btn = rmForm.querySelector('[data-save]');
            const printAfter = document.getElementById('trnRmPrint').checked;
            const win = printAfter ? window.open('', '_blank') : null;     // buksan ngayon (hindi haharangin ng pop-up blocker)
            btn.disabled = true;
            btn.querySelector('.spinner-border').classList.remove('d-none');
            try {
                const data = await post('index.php?ajax=return_items', fd);
                bootstrap.Modal.getOrCreateInstance(rmForm.closest('.modal')).hide();
                window.showToast?.(data.message, 'success');
                if (win) win.location = '?page=inventory/print/print_issuance&id=' + encodeURIComponent(rmIss)
                                      + '&returned=1&tx=' + encodeURIComponent((data.returned_ids || []).join(','));
                reloadSoon();
            } catch (ex) {
                if (win) win.close();
                err.textContent = ex.message;
                err.classList.remove('d-none');
            } finally {
                btn.querySelector('.spinner-border').classList.add('d-none');
                rmRefresh();
            }
        });
    }

    // =========================================================================
    //  4d. EDIT ISSUANCE (buong issuance: Issue/Borrow, petsa, reason, remarks, qty)
    // -------------------------------------------------------------------------
    //  DATA   : POST ?ajax=update_issuance  issuance_id, action, action_date,
    //           reason, remarks, lines[i][transaction_id|quantity] (hawak pa lang)
    //  OUTPUT : toast + refresh ng listahan
    // =========================================================================
    const eiForm = document.getElementById('trnEditIssForm');
    function openEditIss(iss) {
        if (!eiForm) return;
        const all = issLines(iss);
        if (!all.length) { window.showToast?.('Issuance not found in the current list.', 'warning'); return; }
        const d0 = all[0].dataset;
        eiForm.elements['issuance_id'].value = iss;
        eiForm.elements['action'].value      = d0.issuance_action === 'borrowed' ? 'borrowed' : 'issued';
        eiForm.elements['action_date'].value = d0.issuance_date || '';
        setReason(eiForm, d0.issuance_reason, eiForm.elements['action'].value);
        eiForm.elements['remarks'].value     = d0.issuance_remarks || '';
        eiForm.querySelector('[data-info]').innerHTML =
            `<div class="fw-semibold">${esc(d0.issuance_no || '')} <span class="text-muted fw-normal">· ${all.length} item${all.length > 1 ? 's' : ''}</span></div>`
          + `<div class="small text-muted">${esc(d0.user || '—')}</div>`;
        eiForm.querySelector('tbody').innerHTML = all.map(tr => {
            const d = tr.dataset, open = d.returned === '0';
            return `<tr data-id="${esc(d.transaction)}">
                <td><div class="fw-semibold">${esc(d.item)}</div><div class="trn-rm-sub"><code>${esc(d.item_code)}</code>${d.serial_number && d.serial_number !== 'N/A' ? ' · SN ' + esc(d.serial_number) : ''} · #${esc(d.transaction)}</div></td>
                <td><span class="inv-pill inv-pill-${esc(d.status)}">${esc(d.status.charAt(0).toUpperCase() + d.status.slice(1))}</span>${open ? '' : `<div class="trn-rm-sub">${esc(d.returnedLabel)}</div>`}</td>
                <td>${open ? `<input type="number" class="form-control form-control-sm trn-ei-qty" min="1" value="${esc(d.qty)}" aria-label="Quantity">` : esc(d.qty)}</td>
            </tr>`;
        }).join('');
        eiForm.querySelector('[data-error]').classList.add('d-none');
        bootstrap.Modal.getOrCreateInstance(eiForm.closest('.modal')).show();
    }
    if (eiForm) {
        eiForm.addEventListener('submit', async e => {
            e.preventDefault();
            const err = eiForm.querySelector('[data-error]');
            err.classList.add('d-none');
            if (!eiForm.checkValidity()) { eiForm.reportValidity(); return; }
            const fd = new FormData(eiForm);
            let k = 0, bad = null;
            eiForm.querySelectorAll('tbody tr').forEach(tr => {
                const q = tr.querySelector('.trn-ei-qty');
                if (!q) return;                                          // naibalik na
                if (!(+q.value >= 1)) bad = bad || q;
                fd.append(`lines[${k}][transaction_id]`, tr.dataset.id);
                fd.append(`lines[${k}][quantity]`, q.value);
                k++;
            });
            if (bad) { bad.classList.add('is-invalid'); bad.focus(); err.textContent = 'Quantity must be 1 or more. Use Return items for items given back.'; err.classList.remove('d-none'); return; }
            const btn = eiForm.querySelector('[data-save]');
            btn.disabled = true;
            btn.querySelector('.spinner-border').classList.remove('d-none');
            try {
                const data = await post('index.php?ajax=update_issuance', fd);
                bootstrap.Modal.getOrCreateInstance(eiForm.closest('.modal')).hide();
                window.showToast?.(data.message, 'success');
                reloadSoon();
            } catch (ex) {
                err.textContent = ex.message;
                err.classList.remove('d-none');
            } finally {
                btn.disabled = false;
                btn.querySelector('.spinner-border').classList.add('d-none');
            }
        });
    }

    // Lumang link / bookmark: ?edit_transaction=ID o ?return_transaction=ID
    (function openFromUrl() {
        const params = new URLSearchParams(location.search);
        const editId = params.get('edit_transaction');
        const retId  = params.get('return_transaction');
        if (!editId && !retId) return;

        const tr = rowById(editId || retId);
        if (!tr) window.showToast?.('Transaction not found in the current list.', 'warning');
        else if (editId) openEdit(tr);
        else openReturn(tr);

        params.delete('edit_transaction');
        params.delete('return_transaction');
        history.replaceState(null, '', location.pathname + '?' + params.toString());
    })();

    // =========================================================================
    //  5. PRINT AT EXPORT CSV (lahat ng naka-filter / naka-search na row)
    // =========================================================================
    const REPORT = [
        ['ID', 'transaction'], ['Issuance', 'issuance_no'], ['User', 'user'], ['Item', 'item'], ['Code', 'item_code'],
        ['Brand', 'brand'], ['Model', 'model'], ['Serial', 'serial_number'], ['Qty', 'qty'],
        ['Date', 'date'], ['Returned', 'returnedLabel'], ['Status', 'status'], ['Remarks', 'remarksView']
    ];
    const filteredRows = () => flat({ search: 'applied', order: 'applied' });

    function printRows(rows) {
        const head = REPORT.map(([label]) => `<th>${label}</th>`).join('');
        const body = rows.map(tr =>
            '<tr>' + REPORT.map(([, key]) => `<td>${esc(tr.dataset[key])}</td>`).join('') + '</tr>').join('');

        const win = window.open('', '', 'width=1200,height=700');
        if (!win) { window.showToast?.('Please allow pop-ups to print.', 'warning'); return; }
        win.document.write(`<html><head><title>Transaction Report</title><style>
            body{font-family:Arial;padding:20px} h2{text-align:center;margin-bottom:20px}
            table{border-collapse:collapse;width:100%;font-size:12px}
            th,td{border:1px solid #000;padding:6px;text-align:left} th{background:#eee}
            </style></head><body><h2>Transaction Report</h2>
            <table><thead><tr>${head}</tr></thead><tbody>${body}</tbody></table></body></html>`);
        win.document.close();
        win.focus();
        win.print();
    }

    function exportRows(rows) {
        if (window.itsmPermGuard && !window.itsmPermGuard('tx.export')) return;   // Permissions: Export
        const cell = v => `"${String(v ?? '').replace(/"/g, '""')}"`;
        const lines = [REPORT.map(([label]) => cell(label)).join(',')];
        rows.forEach(tr => lines.push(REPORT.map(([, key]) => cell(tr.dataset[key])).join(',')));

        const blob = new Blob(['﻿' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = `transactions_${new Date().toISOString().slice(0, 10)}.csv`;
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    }

    $('#trnPrintBtn').on('click', () => printRows(filteredRows()));
    $('#trnExportBtn').on('click', () => exportRows(filteredRows()));

    // =========================================================================
    //  6. CHECKBOX + BULK BAR
    // -------------------------------------------------------------------------
    //  ANO ITO : Pumili ng ilang record (checkbox). Lalabas sa ibaba ang bar:
    //            [N selected | Select all | Unselect all | Print | CSV | ✕]
    //            "Select all" / header checkbox = lahat ng naka-filter
    //            (lahat ng page). Esc = alisin ang pagkakapili.
    // =========================================================================
    const selected = new Set();
    const checkAll = document.getElementById('trnCheckAll');

    const bar = document.createElement('div');
    bar.className = 'inv-bulk-bar';
    bar.setAttribute('role', 'toolbar');
    bar.setAttribute('aria-label', 'Bulk actions');
    bar.innerHTML = `
        <span class="inv-bulk-count"><b id="trnBulkCount">0</b> selected</span>
        <span class="inv-bulk-sep"></span>
        <button type="button" class="inv-bulk-btn" data-bulk="select-all"   title="Select all"      aria-label="Select all"><i class="bi bi-check2-square"></i></button>
        <button type="button" class="inv-bulk-btn" data-bulk="unselect-all" title="Unselect all"    aria-label="Unselect all"><i class="bi bi-square"></i></button>
        <button type="button" class="inv-bulk-btn" data-bulk="print" data-perm="tx.print" title="Print selected"  aria-label="Print selected"><i class="bi bi-printer"></i></button>
        <button type="button" class="inv-bulk-btn" data-bulk="export" data-perm="tx.export" title="Export selected (CSV)" aria-label="Export selected"><i class="bi bi-filetype-csv"></i></button>
        <button type="button" class="inv-bulk-btn" data-bulk="cancel"       title="Cancel"          aria-label="Cancel"><i class="bi bi-x-lg"></i></button>`;
    document.body.appendChild(bar);

    // Napiling rows, sa pagkakasunod ng table
    const selectedRows = () => flat({ order: 'applied' })
        .filter(tr => selected.has(tr.dataset.transaction));

    function refreshSelection() {
        // Checkbox ng issuance: lahat / ilan / wala sa mga item nito ang napili
        Object.keys(grpTr).forEach(id => {
            const box = grpTr[id].querySelector('.trn-grp-check');
            const list = lines[id] || [];
            const n = list.filter(tr => selected.has(tr.dataset.transaction)).length;
            if (box) { box.checked = list.length > 0 && n === list.length; box.indeterminate = n > 0 && n < list.length; }
            grpTr[id].classList.toggle('inv-row-selected', !!box && box.checked);
        });
        flat({}).forEach(tr => {
            const box = tr.querySelector('.trn-row-check');
            if (!box) return;
            box.checked = selected.has(tr.dataset.transaction);
            tr.classList.toggle('inv-row-selected', box.checked);
        });

        const visible = filteredRows().map(tr => tr.dataset.transaction);
        const picked  = visible.filter(id => selected.has(id)).length;
        if (checkAll) {
            checkAll.checked = visible.length > 0 && picked === visible.length;
            checkAll.indeterminate = picked > 0 && picked < visible.length;
        }
        document.getElementById('trnBulkCount').textContent = selected.size;
        bar.classList.toggle('show', selected.size > 0);
    }
    function selectVisible(on) {
        filteredRows().forEach(tr => on ? selected.add(tr.dataset.transaction) : selected.delete(tr.dataset.transaction));
        refreshSelection();
    }
    function clearSelection() { selected.clear(); refreshSelection(); }

    // Click kahit saan sa checkbox cell: pipili lang (walang details / sort)
    document.addEventListener('click', function (e) {
        const cell = e.target.closest('#transactionTable .inv-check-cell');
        if (!cell) return;
        e.stopPropagation();
        const box = cell.querySelector('input[type="checkbox"]');
        if (box && e.target !== box) box.click();
    }, true);

    tableEl.addEventListener('change', function (e) {
        if (e.target === checkAll) { selectVisible(checkAll.checked); return; }
        if (e.target.classList.contains('trn-grp-check')) {             // lahat ng item ng issuance
            const id = e.target.closest('tr').dataset.issuanceId;
            (lines[id] || []).forEach(tr => e.target.checked ? selected.add(tr.dataset.transaction) : selected.delete(tr.dataset.transaction));
            refreshSelection();
            return;
        }
        if (e.target.classList.contains('trn-row-check')) {
            e.target.checked ? selected.add(e.target.value) : selected.delete(e.target.value);
            refreshSelection();
        }
    });

    table.on('draw', refreshSelection);

    bar.addEventListener('click', function (e) {
        const btn = e.target.closest('[data-bulk]');
        if (!btn) return;
        switch (btn.dataset.bulk) {
            case 'select-all':   selectVisible(true); break;
            case 'unselect-all':
            case 'cancel':       clearSelection(); break;
            case 'print':        printRows(selectedRows()); break;
            case 'export':       exportRows(selectedRows()); break;
        }
    });

    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && selected.size && !document.querySelector('.modal.show')) clearSelection();
    });

});
