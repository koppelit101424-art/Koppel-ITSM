/*
 * ============================================================================
 *  DESKTOPS PAGE
 * ============================================================================
 *  ANO ITO : Lahat ng galaw ng Desktops page, walang page reload:
 *              1. Table (DataTables) + area filter
 *              2. Details pop-up na may ‹ › (at ← → sa keyboard)
 *              3. Add / Edit pop-up  -> POST ?ajax=save_desktop
 *              4. Re/assign pop-up   -> POST ?ajax=assign_desktops
 *              5. Checkbox + bulk bar (Select all, Unselect all,
 *                 Re/assign, Cancel)
 *              6. Right-click menu, Export CSV, at ?add_desktop=1 /
 *                 ?edit_desktop=ID / ?assign_desktop=ID sa URL
 *
 *  GAMIT   : <script src="../assets/js/desktops.js"></script> sa dulo ng
 *            inventory/desktops.php (kasunod ng desktop_modal.php).
 *            Kailangan: jQuery, DataTables, Bootstrap 5, Select2,
 *            showToast() (toast.js)
 *
 *  DATA    : data-* ng bawat <tr class="desktop-row"> (desktop_row.php)
 *            Edit: POST ?ajax=get_desktop_details (id)
 *
 *  OUTPUT  : Walang return. Pinapalitan ang row sa table pagka-save at
 *            nagpapakita ng toast.
 * ============================================================================
 */
jQuery(function ($) {
    'use strict';

    const tableEl = document.getElementById('desktopTable');
    if (!tableEl) return;

    // Mga column, by name (para hindi masira kapag nagdagdag ng column)
    // (xarea, cpu, ram, rom, ip, mac = Expand lang; table_view_mode.js)
    const COLUMNS = ['select', 'id', 'qr', 'user', 'department', 'position', 'pc',
                     'xarea', 'cpu', 'ram', 'rom', 'ip', 'mac', 'area', 'specs'];
    const col = name => COLUMNS.indexOf(name);

    const esc = s => String(s ?? '').replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    /*
     * ------------------------------------------------------------------------
     *  post(url, body)
     * ------------------------------------------------------------------------
     *  ANO ITO : fetch POST na laging JSON ang balik. Kapag HTML ang sagot
     *            (hal. login page dahil nag-expire ang session), malinaw na
     *            error ang ibinabato.
     *  OUTPUT  : Promise<object> (ang JSON); throw Error(message) kapag mali
     * ------------------------------------------------------------------------
     */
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
        if (!res.ok || data.success === false || data.error) {
            throw new Error(data.message || data.error || 'Something went wrong. Please try again.');
        }
        return data;
    }

    // =========================================================================
    //  1. TABLE
    // =========================================================================
    const table = $(tableEl).DataTable({
        pageLength: 25,
        lengthMenu: [10, 25, 50, 100, 250, 500],
        columns: COLUMNS.map(name => {
            if (name === 'select') return { name, orderable: false, searchable: false, className: 'inv-check-cell' };
            if (name === 'qr')     return { name, orderable: false, searchable: false };
            if (name === 'id' || name === 'area' || name === 'specs') return { name, visible: false };
            return { name };
        }),
        order: [[col('id'), 'desc']],          // pinakabago muna
        autoWidth: false,
        dom: "<'row mb-3 align-items-center g-2'<'col-lg-5'f><'col-lg-7 inv-toolbar'>>" +
             "<'row dt-row'<'col-12'tr>>" +
             "<'row mt-2 align-items-center'<'col-md-5'i><'col-md-7'p>>",
        language: {
            search: '',
            searchPlaceholder: 'Search user, PC name, IP, MAC, CPU...',
            emptyTable: 'No desktops found',
            zeroRecords: 'No matching desktops'
        },
        initComplete: function () {
            const slot = document.querySelector('#desktopTable_wrapper .inv-toolbar');
            const btns = document.getElementById('dskToolbarButtons');
            if (slot && btns) slot.appendChild(btns);
            const label  = document.querySelector('#desktopTable_wrapper .dataTables_filter label');
            const toggle = document.getElementById('dskViewToggle');
            if (label && toggle) label.after(toggle);
        },
        // "[25 ▾] Showing 1 to 25 of 129 entries"
        infoCallback: function (settings, start, end, max, total) {
            const len = this.api().page.len();
            const opts = settings.aLengthMenu.filter(n => n > 0)
                .map(n => `<option value="${n}"${n === len ? ' selected' : ''}>${n}</option>`).join('');
            const select = `<select class="form-select form-select-sm inv-len-select dsk-len-select" aria-label="Rows per page">${opts}</select>`;
            if (total === 0) return `${select} No entries`;
            const filtered = total !== max ? ` <span class="text-muted">(filtered from ${max})</span>` : '';
            return `${select} Showing ${start} to ${end} of ${total} entries${filtered}`;
        }
    });

    $(document).on('change', '.dsk-len-select', function () {
        table.page.len(parseInt(this.value, 10)).draw();
    });

    /*
     * ------------------------------------------------------------------------
     *  AREA FILTER (multi-select)
     * ------------------------------------------------------------------------
     *  ANO ITO : Pills sa itaas ng table.
     *              - "All"          -> ito lang ang naka-select; lahat ng row
     *              - click sa area  -> select / unselect (puwedeng marami);
     *                                  nawawala ang "All"
     *              - kapag walang natirang area, o napili isa-isa ang lahat
     *                -> kusang balik sa "All" (laging may naka-select)
     *  DATA    : data-area ng bawat pill at bawat <tr>
     *  OUTPUT  : selectedAreas (walang laman = All)
     * ------------------------------------------------------------------------
     */
    const $allPill   = $('.dsk-area[data-area=""]');
    const $areaPills = $('.dsk-area').not($allPill);
    const selectedAreas = new Set();                       // walang laman = All
    const allAreasSelected = () => selectedAreas.size === 0;

    function syncAreaPills() {
        // Napili isa-isa ang lahat ng area = All na lang
        if (selectedAreas.size === $areaPills.length) selectedAreas.clear();

        $areaPills.each(function () {
            const on = selectedAreas.has(String($(this).attr('data-area')));
            $(this).toggleClass('active', on).attr('aria-pressed', on);
        });
        $allPill.toggleClass('active', allAreasSelected()).attr('aria-pressed', allAreasSelected());
    }

    $.fn.dataTable.ext.search.push(function (settings, data, idx) {
        if (settings.nTable !== tableEl || allAreasSelected()) return true;
        return selectedAreas.has(table.row(idx).node()?.dataset.area || '');
    });

    $allPill.on('click', function () {
        selectedAreas.clear();
        syncAreaPills();
        table.draw();
    });

    $areaPills.on('click', function () {
        const area = String($(this).attr('data-area'));
        selectedAreas.has(area) ? selectedAreas.delete(area) : selectedAreas.add(area);
        syncAreaPills();                                   // walang natira -> All
        table.draw();
    });

    syncAreaPills();

    const rowById = id => table.rows().nodes().toArray().find(tr => tr.dataset.id === String(id)) || null;

    /*
     * ------------------------------------------------------------------------
     *  putRow(html, isNew)
     * ------------------------------------------------------------------------
     *  ANO ITO : Pinapalitan (o dinadagdag) ang row gamit ang HTML galing sa
     *            server, nang hindi lumilipat ng page.
     *  OUTPUT  : ang bagong <tr> (sandaling naka-highlight)
     * ------------------------------------------------------------------------
     */
    function putRow(html, isNew) {
        const holder = document.createElement('tbody');
        holder.innerHTML = html;
        const fresh = holder.querySelector('tr');
        if (!fresh) return null;

        const old = rowById(fresh.dataset.id);
        if (old) table.row(old).remove();
        table.row.add(fresh);
        table.draw(false);

        if (isNew) {
            // Ipakita ang bagong row: page kung nasaan ito
            const pos = table.rows({ search: 'applied', order: 'applied' }).nodes().toArray().indexOf(fresh);
            if (pos >= 0) table.page(Math.floor(pos / table.page.len())).draw(false);
        }
        if (old && currentRow === old) currentRow = fresh;

        fresh.classList.add('inv-row-new');
        refreshSelection();
        return fresh;
    }

    // =========================================================================
    //  2. DETAILS + ‹ › NAVIGATION
    // =========================================================================
    const detailsEl = document.getElementById('desktopDetailsModal');
    const details   = bootstrap.Modal.getOrCreateInstance(detailsEl);
    let currentRow  = null;

    const visibleRows = () => table.rows({ search: 'applied', order: 'applied' }).nodes().toArray();

    function fillDetails(tr) {
        currentRow = tr;
        const d = tr.dataset;
        const show = v => (v && String(v).trim() !== '') ? v : '—';

        $('#dskDetailsTitle').text(show(d.computer));
        $('#dskDArea').text(d.area ? 'Area: ' + d.area : 'No area');
        $('#dskDQr').attr('src', d.qr ? 'inventory/qrcodes/' + d.qr : '');

        if (d.userId) {
            $('#dskDUser').text(d.user);
            $('#dskDUserMeta').text([d.position, d.department].filter(Boolean).join(' · ') || '—');
        } else {
            $('#dskDUser').html('<span class="dsk-unassigned">Unassigned</span>');
            $('#dskDUserMeta').text('No user assigned to this desktop');
        }

        $(detailsEl).find('[data-f]').each(function () {
            const key = this.dataset.f.replace(/-([a-z])/g, (m, c) => c.toUpperCase());
            const val = d[key];
            this.textContent = show(val);
            this.classList.toggle('dsk-empty', !(val && String(val).trim()));
        });
        // Naka-link na parts + History (assets/js/asset_tools.js)
        if (window.assetDesktopFill) window.assetDesktopFill(d.id);
        updateNav();
    }

    function updateNav() {
        const rows = visibleRows();
        const i = rows.indexOf(currentRow);
        $('#dskNavCounter').text(i >= 0 ? `${i + 1} / ${rows.length}` : '');
        $('#dskPrevBtn').prop('disabled', i <= 0);
        $('#dskNextBtn').prop('disabled', i < 0 || i >= rows.length - 1);
    }

    function navigate(step) {
        const rows = visibleRows();
        const i = rows.indexOf(currentRow);
        const next = rows[i + step];
        if (i < 0 || !next) return;
        fillDetails(next);
        const page = Math.floor((i + step) / table.page.len());
        if (page !== table.page()) table.page(page).draw(false);
    }

    function openDetails(tr) {
        fillDetails(tr);
        details.show();
    }

    $('#dskPrevBtn').on('click', () => navigate(-1));
    $('#dskNextBtn').on('click', () => navigate(1));
    $(document).on('keydown', function (e) {
        if (!detailsEl.classList.contains('show')) return;
        if ($(e.target).is('input, select, textarea, [contenteditable]')) return;
        if (e.key === 'ArrowLeft')  { e.preventDefault(); navigate(-1); }
        if (e.key === 'ArrowRight') { e.preventDefault(); navigate(1); }
    });

    // Click ng row -> Details (hindi kapag checkbox, QR o pangalan ng user)
    $(tableEl).on('click', 'tbody tr.desktop-row', function (e) {
        if ($(e.target).closest('.inv-check-cell, .dt-stop').length) return;
        openDetails(this);
    });

    /*
     * Lipat mula Details papunta sa ibang pop-up: isara muna ang Details,
     * saka buksan ang susunod (hindi pinapatong ang dalawang modal).
     */
    function fromDetails(open) {
        if (!detailsEl.classList.contains('show')) { open(); return; }
        detailsEl.addEventListener('hidden.bs.modal', () => open(), { once: true });
        details.hide();
    }

    $(detailsEl).on('click', '[data-dsk-action]', function () {
        const id = currentRow?.dataset.id;
        if (!id) return;
        const action = this.dataset.dskAction;
        fromDetails(() => action === 'edit' ? openForm(id) : openAssign([id]));
    });

    // =========================================================================
    //  3. ADD / EDIT
    // =========================================================================
    const formModalEl = document.getElementById('desktopFormModal');
    const formModal   = bootstrap.Modal.getOrCreateInstance(formModalEl);
    const form        = document.getElementById('desktopForm');
    const formError   = document.getElementById('dskFormError');
    const saveBtn     = document.getElementById('dskFormSave');

    function setBusy(btn, on) {
        btn.disabled = on;
        btn.querySelector('.spinner-border')?.classList.toggle('d-none', !on);
    }
    function showError(box, msg) {
        box.textContent = msg;
        box.classList.toggle('d-none', !msg);
    }

    /*
     * ------------------------------------------------------------------------
     *  AREA COMBO
     * ------------------------------------------------------------------------
     *  ANO ITO : Text field ng Area na may suggestion list. Lumalabas ang
     *            listahan pagka-focus (kahit wala pang laman) at sumasala
     *            habang nagta-type. ↑ ↓ para pumili, Enter para kunin,
     *            Esc para isara.
     *  DATA    : <li data-id> sa #dskFAreaList (desktop_area_tb)
     *  OUTPUT  : hidden desktop_area_id = id ng tugmang area, o '' kapag
     *            wala sa listahan (invalid ang field, hindi masi-save)
     * ------------------------------------------------------------------------
     */
    const areaInput  = document.getElementById('dskFArea');
    const areaHidden = form.desktop_area_id;
    const areaCombo  = areaInput.closest('.dsk-combo');
    const areaItems  = [...areaCombo.querySelectorAll('li[data-id]')];
    const areaEmpty  = areaCombo.querySelector('.dsk-combo-empty');
    const norm = s => String(s ?? '').trim().toLowerCase();

    // Tugma ba ang text sa isang area? (hindi mahalaga ang laki ng titik)
    function syncArea() {
        const hit = areaItems.find(li => norm(li.textContent) === norm(areaInput.value));
        areaHidden.value = hit ? hit.dataset.id : '';
        areaInput.setCustomValidity(hit ? '' : 'Choose an area from the list.');
        areaItems.forEach(li => li.setAttribute('aria-selected', li === hit ? 'true' : 'false'));
        return hit;
    }
    function setArea(li) {
        areaInput.value = li ? li.textContent.trim() : '';
        syncArea();
    }
    const setAreaById   = id   => setArea(areaItems.find(li => li.dataset.id === String(id ?? '')));
    const setAreaByName = name => setArea(areaItems.find(li => norm(li.textContent) === norm(name)));

    function visibleAreas() { return areaItems.filter(li => !li.hidden); }
    function highlight(li) {
        areaItems.forEach(x => x.classList.toggle('active', x === li));
        li?.scrollIntoView({ block: 'nearest' });
    }
    function filterAreas() {
        // Kapag eksaktong tugma na (hal. kapipili lang), ipakita ang lahat
        const q = syncArea() ? '' : norm(areaInput.value);
        areaItems.forEach(li => { li.hidden = q !== '' && !norm(li.textContent).includes(q); });
        areaEmpty.hidden = visibleAreas().length > 0;
        highlight(null);
    }
    function openAreas() {
        filterAreas();
        areaCombo.classList.add('open');
        areaInput.setAttribute('aria-expanded', 'true');
    }
    function closeAreas() {
        areaCombo.classList.remove('open');
        areaInput.setAttribute('aria-expanded', 'false');
    }

    areaInput.addEventListener('focus', openAreas);
    areaInput.addEventListener('click', openAreas);
    areaInput.addEventListener('input', openAreas);
    areaInput.addEventListener('blur', () => {
        closeAreas();
        const hit = syncArea();
        if (hit) areaInput.value = hit.textContent.trim();   // ayusin ang laki ng titik
    });
    areaInput.addEventListener('keydown', function (e) {
        const list = visibleAreas();
        const cur  = list.findIndex(li => li.classList.contains('active'));
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            if (!areaCombo.classList.contains('open')) openAreas();
            const next = e.key === 'ArrowDown' ? Math.min(cur + 1, list.length - 1) : Math.max(cur - 1, 0);
            highlight(list[next]);
        } else if (e.key === 'Enter' && areaCombo.classList.contains('open')) {
            const pick = list[cur] || (list.length === 1 ? list[0] : null);
            if (pick) { e.preventDefault(); setArea(pick); closeAreas(); }
        } else if (e.key === 'Escape' && areaCombo.classList.contains('open')) {
            e.preventDefault();
            e.stopPropagation();          // huwag isara ang buong pop-up
            closeAreas();
        } else if (e.key === 'Tab' && cur >= 0) {
            setArea(list[cur]);
        }
    });
    // mousedown (hindi click) para mauna bago ang blur ng input
    areaCombo.querySelector('.dsk-combo-list').addEventListener('mousedown', function (e) {
        const li = e.target.closest('li[data-id]');
        e.preventDefault();
        if (!li) return;
        setArea(li);
        closeAreas();
    });

    /*
     * openForm(id)  -> id = walang laman: Add; may id: Edit (kinukuha muna
     *                 ang pinakabagong detalye sa server)
     */
    async function openForm(id) {
        form.reset();
        form.classList.remove('was-validated');
        showError(formError, '');
        form.desktop_id.value = '';
        setArea(null);
        closeAreas();
        $(form.antivirus).find('option[data-extra]').remove();

        const isEdit = !!id;
        $('#dskFormTitle').html(isEdit
            ? '<i class="bi bi-pencil-square me-2"></i>Edit Desktop'
            : '<i class="bi bi-pc-display me-2"></i>Add Desktop');
        saveBtn.querySelector('.dsk-save-label').textContent = isEdit ? 'Save Changes' : 'Save Desktop';

        if (!isEdit) {
            // Kapag isang area lang ang naka-filter, iyon na ang default
            if (!allAreasSelected() && selectedAreas.size === 1) setAreaByName([...selectedAreas][0]);
            formModal.show();
            return;
        }

        try {
            const body = new URLSearchParams({ id });
            const d = await post('?ajax=get_desktop_details', body);
            form.desktop_id.value = d.desktop_id;
            ['cpu', 'ram', 'rom_w_serial', 'motherboard', 'monitor_w_serial', 'avr', 'mouse', 'keyboard',
             'ip_address', 'mac_address', 'computer_name', 'windows_key', 'tag_number', 'remarks']
                .forEach(f => { if (form[f]) form[f].value = d[f] ?? ''; });
            setAreaById(d.desktop_area_id);

            // Antivirus: panatilihin kahit lumang value na wala sa listahan
            const av = (d.antivirus ?? '').trim();
            if (av && !$(form.antivirus).find('option').filter((_, o) => o.value === av).length) {
                $(form.antivirus).append($('<option data-extra>').val(av).text(av));
            }
            form.antivirus.value = av || 'YES';
            formModal.show();
        } catch (err) {
            showToast(err.message, 'danger');
        }
    }

    formModalEl.addEventListener('shown.bs.modal', () => form.computer_name.focus());

    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        showError(formError, '');
        syncArea();                        // Area na wala sa listahan = invalid
        if (!form.checkValidity()) {
            form.classList.add('was-validated');
            form.querySelector(':invalid')?.focus();
            return;
        }

        setBusy(saveBtn, true);
        try {
            const data = await post('?ajax=save_desktop', new FormData(form));
            formModal.hide();
            const tr = putRow(data.row_html, data.mode === 'add');
            updateAreaCounts();            // bago, o napalitan ang Area
            showToast(data.message, data.warning ? 'warning' : 'success');
            if (tr && data.mode === 'edit' && currentRow === tr) fillDetails(tr);
        } catch (err) {
            showError(formError, err.message);
        } finally {
            setBusy(saveBtn, false);
        }
    });

    $('#dskAddBtn').on('click', () => openForm(null));

    // =========================================================================
    //  QR POP-UP
    // -------------------------------------------------------------------------
    //  ANO ITO : Click sa QR = pop-up (hindi na new tab).
    //            Ctrl/Shift/Cmd-click o middle-click = new tab pa rin.
    //  GAMIT   : Print -> ang PNG mismo ang pini-print (naka-iframe), kaya
    //            kapareho ng output kapag pini-print mula sa new tab.
    //            New tab / Download -> parehong file.
    // =========================================================================
    const qrModalEl = document.getElementById('dskQrModal');
    const qrModal   = bootstrap.Modal.getOrCreateInstance(qrModalEl);
    let qrUrl = '';
    let qrBackToDetails = false;   // bumalik sa Details kapag doon galing

    function openQr(tr, fromDetailsModal) {
        if (!tr || !tr.dataset.qr) return;
        const d = tr.dataset;
        qrUrl = 'inventory/qrcodes/' + d.qr;
        $('#dskQrTitle').html('<i class="fas fa-qrcode me-2"></i>').append(document.createTextNode(d.computer || 'QR Code'));
        $('#dskQrSub').text(d.user ? d.user : 'Unassigned');
        $('#dskQrImg').attr('src', qrUrl);
        $('#dskQrOpen').attr('href', qrUrl);
        $('#dskQrDownload').attr({ href: qrUrl, download: qrUrl.split('/').pop() });

        qrBackToDetails = !!fromDetailsModal;
        if (fromDetailsModal) fromDetails(() => qrModal.show());
        else qrModal.show();
    }

    $(tableEl).on('click', 'a.dsk-qr-link', function (e) {
        if (e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;   // new tab pa rin
        e.preventDefault();
        openQr(this.closest('tr'), false);
    });

    $('#dskDQr').on('click', () => openQr(currentRow, true));

    qrModalEl.addEventListener('hidden.bs.modal', () => {
        if (qrBackToDetails && currentRow) { qrBackToDetails = false; details.show(); }
    });

    // Print: i-load ang PNG sa nakatagong iframe at i-print iyon
    $('#dskQrPrint').on('click', function () {
        if (!qrUrl) return;
        const frame = document.createElement('iframe');
        frame.setAttribute('aria-hidden', 'true');
        frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden;';
        frame.onload = () => {
            try {
                frame.contentWindow.focus();
                frame.contentWindow.print();
            } catch (_) {
                window.open(qrUrl, '_blank');   // fallback: new tab
            }
            setTimeout(() => frame.remove(), 60000);
        };
        frame.src = qrUrl;
        document.body.appendChild(frame);
    });

    // =========================================================================
    //  GENERATE QR (AJAX)
    // -------------------------------------------------------------------------
    //  ANO ITO : Gumagawa ng kulang na QR nang walang reload.
    //  OUTPUT  : toast kapag ayos; #dskQrProblemModal kapag may pumalya.
    //            Ina-update agad ang QR cell ng mga desktop na nagawan.
    // =========================================================================
    const qrBtn = document.getElementById('dskQrBtn');

    function showQrProblems(summary, problems) {
        document.getElementById('dskQrProblemSummary').textContent = summary;
        const list = document.getElementById('dskQrProblemList');
        list.replaceChildren(...(problems.length ? problems : ['Unknown error.']).map(text => {
            const li = document.createElement('li');
            li.textContent = text;
            return li;
        }));
        bootstrap.Modal.getOrCreateInstance(document.getElementById('dskQrProblemModal')).show();
    }

    $(qrBtn).on('click', async function () {
        if (qrBtn.disabled) return;
        qrBtn.disabled = true;
        qrBtn.querySelector('.spinner-border').classList.remove('d-none');
        qrBtn.querySelector('.fa-qrcode').classList.add('d-none');

        try {
            const res  = await fetch('index.php?ajax=generate_desktop_qr', { method: 'POST', credentials: 'same-origin' });
            const text = await res.text();
            let data;
            try { data = JSON.parse(text); }
            catch (_) {
                throw new Error(res.redirected || /login/i.test(text)
                    ? 'Your session has expired. Please log in again.'
                    : 'Server error. Please reload the page and try again.');
            }

            Object.values(data.rows || {}).forEach(html => putRow(html, false));

            if (data.success) {
                showToast(data.message, (data.created || data.regenerated) ? 'success' : 'info');
            } else {
                showQrProblems(data.message || 'QR codes could not be generated.', data.problems || []);
            }
        } catch (err) {
            showQrProblems('QR codes could not be generated.', [err.message]);
        } finally {
            qrBtn.disabled = false;
            qrBtn.querySelector('.spinner-border').classList.add('d-none');
            qrBtn.querySelector('.fa-qrcode').classList.remove('d-none');
        }
    });

    // Bilang sa area pills (pagkatapos mag-add)
    function updateAreaCounts() {
        const counts = {};
        const all = table.rows().nodes().toArray();
        all.forEach(tr => { counts[tr.dataset.area] = (counts[tr.dataset.area] || 0) + 1; });
        $('.dsk-area').each(function () {
            const a = String($(this).attr('data-area') ?? '');
            $(this).find('.dsk-area-count').text(a === '' ? all.length : (counts[a] || 0));
        });
    }

    // =========================================================================
    //  4. RE/ASSIGN (isa o marami)
    // =========================================================================
    const assignModalEl = document.getElementById('desktopAssignModal');
    const assignModal   = bootstrap.Modal.getOrCreateInstance(assignModalEl);
    const assignError   = document.getElementById('dskAssignError');
    const assignBtn     = document.getElementById('dskAssignBtn');
    const unassignBtn   = document.getElementById('dskUnassignBtn');
    const $userSelect   = $('#dskAssignUser');
    let assignIds = [];

    // Select2: hinahanap na listahan; ipinapakita rin ang position · department
    const s2Option = o => {
        if (!o.id) return o.text;
        const meta = o.element?.dataset.meta || '';
        return $('<span>').text(o.text).append(meta ? $('<span class="dsk-s2-meta">').text(meta) : null);
    };
    $userSelect.select2({
        dropdownParent: $(assignModalEl),
        placeholder: 'Search a user...',
        allowClear: true,
        width: '100%',
        templateResult: s2Option
    }).on('change', () => { assignBtn.disabled = !$userSelect.val(); });

    function openAssign(ids) {
        assignIds = ids.map(String);
        const rows = assignIds.map(rowById).filter(Boolean);
        if (!rows.length) return;

        showError(assignError, '');
        const n = rows.length;
        $('#dskAssignTitle').html(`<i class="bi bi-person-gear me-2"></i>Re/assign User` +
            (n > 1 ? ` <span class="badge bg-light text-dark ms-1">${n} desktops</span>` : ''));
        $('#dskAssignSummary').text(n > 1 ? `${n} selected desktops` : 'Desktop');
        $('#dskAssignList').html(rows.map(tr =>
            `<li><span class="inv-code">${esc(tr.dataset.computer || 'ID ' + tr.dataset.id)}</span>` +
            `<span class="dsk-al-user">${tr.dataset.user ? esc(tr.dataset.user) : '<em>Unassigned</em>'}</span></li>`).join(''));

        // Iisang desktop na may user: siya ang paunang napili
        const current = n === 1 ? rows[0].dataset.userId : '';
        $userSelect.val(current && $userSelect.find(`option[value="${current}"]`).length ? current : null).trigger('change');
        unassignBtn.classList.toggle('d-none', !rows.some(tr => tr.dataset.userId));
        assignModal.show();
    }

    assignModalEl.addEventListener('shown.bs.modal', () => $userSelect.select2('open'));

    async function runAssign(unassign) {
        showError(assignError, '');
        const body = new URLSearchParams();
        assignIds.forEach(id => body.append('desktop_ids[]', id));
        if (unassign) body.append('unassign', '1');
        else body.append('user_id', $userSelect.val() || '');

        const btn = unassign ? unassignBtn : assignBtn;
        setBusy(btn, true);
        try {
            const data = await post('?ajax=assign_desktops', body);
            assignModal.hide();
            Object.values(data.rows || {}).forEach(html => putRow(html, false));
            showToast(data.message, 'success');
            if (assignIds.length > 1) clearSelection();
        } catch (err) {
            // Galing sa confirm pop-up (sarado na ang Assign modal): toast na lang
            if (assignModalEl.classList.contains('show')) showError(assignError, err.message);
            else showToast(err.message, 'danger');
        } finally {
            setBusy(btn, false);
            assignBtn.disabled = !$userSelect.val();
        }
    }

    assignBtn.addEventListener('click', () => runAssign(false));
    unassignBtn.addEventListener('click', () => {
        const n = assignIds.length;
        const go = () => runAssign(true);
        if (typeof itsmConfirm !== 'function') { go(); return; }
        assignModal.hide();
        assignModalEl.addEventListener('hidden.bs.modal', () => itsmConfirm({
            title: n > 1 ? `Remove user from ${n} desktops?` : 'Remove user from this desktop?',
            message: 'The desktop will become unassigned. You can assign it again anytime.',
            confirmText: 'Remove user',
            variant: 'danger',
            onConfirm: go
        }), { once: true });
    });

    // =========================================================================
    //  5. CHECKBOX + BULK BAR
    // =========================================================================
    const selected = new Set();
    const checkAll = document.getElementById('dskCheckAll');

    const bar = document.createElement('div');
    bar.className = 'inv-bulk-bar';
    bar.setAttribute('role', 'toolbar');
    bar.setAttribute('aria-label', 'Bulk actions');
    bar.innerHTML = `
        <span class="inv-bulk-count"><b id="dskBulkCount">0</b> selected</span>
        <span class="inv-bulk-sep"></span>
        <button type="button" class="inv-bulk-btn" data-bulk="select-all"   title="Select all"   aria-label="Select all"><i class="bi bi-check2-square"></i></button>
        <button type="button" class="inv-bulk-btn" data-bulk="unselect-all" title="Unselect all" aria-label="Unselect all"><i class="bi bi-square"></i></button>
        <button type="button" class="inv-bulk-btn" data-bulk="assign" data-perm="desktops.assign" title="Re/assign user" aria-label="Re/assign user"><i class="bi bi-person-gear"></i></button>
        <button type="button" class="inv-bulk-btn" data-bulk="cancel"       title="Cancel"       aria-label="Cancel"><i class="bi bi-x-lg"></i></button>`;
    document.body.appendChild(bar);

    function refreshSelection() {
        const known = new Set();
        table.rows().nodes().toArray().forEach(tr => {
            known.add(tr.dataset.id);
            const box = tr.querySelector('.dsk-row-check');
            if (!box) return;
            box.checked = selected.has(tr.dataset.id);
            tr.classList.toggle('inv-row-selected', box.checked);
        });
        selected.forEach(id => { if (!known.has(id)) selected.delete(id); });

        const visible = visibleRows().map(tr => tr.dataset.id);
        const picked  = visible.filter(id => selected.has(id)).length;
        checkAll.checked = visible.length > 0 && picked === visible.length;
        checkAll.indeterminate = picked > 0 && picked < visible.length;

        document.getElementById('dskBulkCount').textContent = selected.size;
        bar.classList.toggle('show', selected.size > 0);
    }
    function selectVisible(on) {
        visibleRows().forEach(tr => on ? selected.add(tr.dataset.id) : selected.delete(tr.dataset.id));
        refreshSelection();
    }
    function clearSelection() { selected.clear(); refreshSelection(); }

    // Click sa checkbox cell: pipili lang (walang Details / sort)
    document.addEventListener('click', function (e) {
        const cell = e.target.closest('#desktopTable .inv-check-cell');
        if (!cell) return;
        e.stopPropagation();
        const box = cell.querySelector('input[type="checkbox"]');
        if (box && e.target !== box) box.click();
    }, true);

    tableEl.addEventListener('change', function (e) {
        if (e.target === checkAll) { selectVisible(checkAll.checked); return; }
        if (e.target.classList.contains('dsk-row-check')) {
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
            case 'assign':       openAssign([...selected]); break;
        }
    });

    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && selected.size && !document.querySelector('.modal.show')) clearSelection();
    });

    // =========================================================================
    //  6. RIGHT-CLICK MENU
    // =========================================================================
    const menu = document.getElementById('desktopContextMenu');
    let menuRow = null;

    $(tableEl).on('contextmenu', 'tbody tr.desktop-row', function (e) {
        e.preventDefault();
        menuRow = this;
        $(menu).css({ top: e.pageY + 'px', left: e.pageX + 'px' }).show();
        // Huwag lumampas sa kanan ng screen
        const over = e.pageX + menu.offsetWidth - (window.scrollX + document.documentElement.clientWidth) + 8;
        if (over > 0) menu.style.left = (e.pageX - over) + 'px';
    });
    $(document).on('click scroll', e => { if (!$(e.target).closest(menu).length) $(menu).hide(); });
    $(document).on('keydown', e => { if (e.key === 'Escape') $(menu).hide(); });

    $(menu).on('click', '[data-ctx]', function () {
        $(menu).hide();
        if (!menuRow) return;
        const id = menuRow.dataset.id;
        switch (this.dataset.ctx) {
            case 'view':   openDetails(menuRow); break;
            case 'edit':   openForm(id); break;
            case 'assign': openAssign([id]); break;
        }
    });

    // =========================================================================
    //  7. EXPORT CSV (lahat ng row na tugma sa search/area, lahat ng page)
    // =========================================================================
    $('#dskExportBtn').on('click', function () {
        if (window.itsmPermGuard && !window.itsmPermGuard('desktops.export')) return;   // Permissions: Export
        const fields = [
            ['ID', 'id'], ['Area', 'area'], ['QR', 'qr'], ['User', 'user'], ['Department', 'department'],
            ['Position', 'position'], ['PC Name', 'computer'], ['CPU', 'cpu'], ['RAM', 'ram'],
            ['Storage', 'rom'], ['IP Address', 'ip'], ['MAC Address', 'mac'], ['Motherboard', 'motherboard'],
            ['Monitor', 'monitor'], ['Windows Key', 'windowsKey'], ['Keyboard', 'keyboard'], ['Mouse', 'mouse'],
            ['AVR', 'avr'], ['Antivirus', 'antivirus'], ['Tag', 'tag'], ['Remarks', 'remarks']
        ];
        const cell = v => `"${String(v ?? '').replace(/"/g, '""')}"`;
        const lines = [fields.map(f => cell(f[0])).join(',')];
        visibleRows().forEach(tr => lines.push(fields.map(f => cell(tr.dataset[f[1]])).join(',')));

        const blob = new Blob(['﻿' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = `desktops_${new Date().toISOString().slice(0, 10)}.csv`;
        a.click();
        setTimeout(() => URL.revokeObjectURL(a.href), 1000);
    });

    // =========================================================================
    //  8. MULA SA LUMANG LINK: ?add_desktop=1 | ?edit_desktop=ID | ?assign_desktop=ID
    // =========================================================================
    const params = new URLSearchParams(location.search);
    const clean = () => {
        ['add_desktop', 'edit_desktop', 'assign_desktop'].forEach(k => params.delete(k));
        history.replaceState(null, '', '?' + params.toString());
    };
    if (params.get('add_desktop')) { clean(); openForm(null); }
    else if (+params.get('edit_desktop') > 0) { const id = params.get('edit_desktop'); clean(); openForm(id); }
    else if (+params.get('assign_desktop') > 0) { const id = params.get('assign_desktop'); clean(); openAssign([id]); }

    refreshSelection();
});
