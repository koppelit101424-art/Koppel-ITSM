/*
 * ============================================================================
 *  USERS PAGE - table, filters, search, sort, pop-up forms
 * ============================================================================
 *  ANO ITO : 1. DataTable (client-side): search, sort, paging
 *            2. Filters: company chips (marami), filter icon (Department,
 *               Area, User type, Date hired, walang email), ▾ ng Status
 *               (may bilang) + chips ng naka-apply na filter (× para alisin)
 *            3. Click sa row = Profile (parang social media; user_profile.js),
 *               o Details pop-up kapag wala ito; ⋮ / right-click = menu
 *            4. Add / Edit (iisang pop-up, may live check ng Emp ID at babala
 *               sa kahawig na Department / Position), Change password,
 *               Enable / Disable at Delete (confirm pop-up)
 *               Pagka-save, napapalitan agad ang row (walang reload)
 *            5. Export CSV / Print ng naka-filter (lahat ng page)
 *
 *  GAMIT   : <script src="../assets/js/users.js"></script>
 *            sa dulo ng admin/organization/users.php
 *
 *  DATA    : data-* ng bawat <tr class="usr-row"> (user_row_html())
 *            index.php?ajax=user_get | user_check_empid | user_save |
 *                           user_password | user_status | user_delete
 *
 *  OUTPUT  : Walang return; binabago ang table at nagpapakita ng toast.
 * ============================================================================
 */
jQuery(function ($) {
    const tableEl = document.getElementById('usersTable');
    if (!tableEl) return;

    const COL = { check: 0, id: 1, name: 2, emp: 3, email: 4, position: 5, department: 6, company: 7, area: 8, type: 9, hired: 10, status: 11, actions: 12, search: 13 };
    const toast = (m, t) => { if (window.showToast) window.showToast(m, t || 'success'); };
    const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const can = k => !window.itsmCan || window.itsmCan(k);

    /* ---------- AJAX ---------- */
    function get(ajax, params) {
        return fetch('index.php?' + new URLSearchParams(Object.assign({ ajax }, params || {})), { credentials: 'same-origin', cache: 'no-store' })
            .then(r => r.json().catch(() => ({})).then(j => ({ ok: r.ok && !!j.success, status: r.status, data: j })));
    }
    function post(ajax, data) {
        const fd = new FormData();
        Object.entries(data).forEach(([k, v]) => fd.append(k, v == null ? '' : v));
        return fetch('index.php?ajax=' + ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(r => r.json().catch(() => ({ message: 'Unexpected reply from the server. Please try again.' }))
                .then(j => ({ ok: r.ok && !!j.success, status: r.status, data: j })));
    }

    /* ---------- Filters ---------- */
    const filters = { comps: new Set(), status: '', department: '', area: '', type: '', from: '', to: '', email: '' };

    /*
     * ------------------------------------------------------------------------
     *  ANG TABLE
     * ------------------------------------------------------------------------
     */
    const table = $(tableEl).DataTable({
        pageLength: 25,
        lengthMenu: [10, 25, 50, 100, 250, 500],
        autoWidth: false,
        order: [[COL.name, 'asc']],
        columnDefs: [
            { targets: [COL.id, COL.search], visible: false },
            { targets: COL.actions, orderable: false, searchable: false, className: 'usr-act-cell' },
            { targets: COL.check, orderable: false, searchable: false, className: 'inv-check-cell' }
        ],
        dom: "<'row mb-3 align-items-center g-2'<'col-lg-5'f><'col-lg-7 inv-toolbar'>>" +
             "<'row dt-row'<'col-12'tr>>" +
             "<'row mt-2 align-items-center'<'col-md-5'i><'col-md-7'p>>",
        language: {
            search: '',
            searchPlaceholder: 'Search name, Emp ID, email, position...',
            emptyTable: 'No users yet. Click "Add User" to add one.',
            zeroRecords: 'No users match your search or filters.'
        },
        initComplete: function () {
            const slot = document.querySelector('#usersTable_wrapper .inv-toolbar');
            const btns = document.getElementById('usrToolbarButtons');
            if (slot && btns) slot.appendChild(btns);
            const label = document.querySelector('#usersTable_wrapper .dataTables_filter label');
            const fw = document.getElementById('usrFilterWrap');
            const vt = document.getElementById('usrViewToggle');
            if (label && fw) label.after(fw);
            if (fw && vt) fw.after(vt);
            bootstrap.Dropdown.getOrCreateInstance(document.getElementById('usrFilterBtn'), { autoClose: 'outside', popperConfig: { strategy: 'fixed' } });
        },
        infoCallback: function (settings, start, end, max, total) {
            const len = this.api().page.len();
            const opts = settings.aLengthMenu.filter(n => n > 0)
                .map(n => `<option value="${n}"${n === len ? ' selected' : ''}>${n}</option>`).join('');
            const select = `<select class="form-select form-select-sm inv-len-select usr-len-select" aria-label="Rows per page">${opts}</select>`;
            if (total === 0) return `${select} No entries`;
            const filtered = total !== max ? ` <span class="text-muted">(filtered from ${max})</span>` : '';
            return `${select} Showing ${start} to ${end} of ${total} user${total === 1 ? '' : 's'}${filtered}`;
        }
    });
    window.usersTable = table;
    $(document).on('change', '.usr-len-select', function () { table.page.len(parseInt(this.value, 10)).draw(); });

    /* passes(tr, skip): pasado ba ang row sa mga filter (maliban sa search) */
    function passes(tr, skip) {
        const d = tr.dataset;
        if (filters.comps.size && !filters.comps.has(d.company || '(none)')) return false;
        if (skip !== 'status' && filters.status && d.status !== filters.status) return false;
        if (filters.department && d.department !== filters.department) return false;
        if (filters.area && d.area !== filters.area) return false;
        if (filters.type && d.type !== filters.type) return false;
        if (filters.from && (!d.hired || d.hired < filters.from)) return false;
        if (filters.to && (!d.hired || d.hired > filters.to)) return false;
        if (filters.email === 'with' && d.hasEmail !== '1') return false;
        if (filters.email === 'without' && d.hasEmail === '1') return false;
        return true;
    }
    $.fn.dataTable.ext.search.push(function (settings, data, i) {
        if (settings.nTable !== tableEl) return true;
        const tr = settings.aoData[i].nTr;
        return tr ? passes(tr) : true;
    });

    /* Bilang ng chips at ng ▾ ng Status */
    function counts() {
        const rows = table.rows().nodes().toArray();
        document.querySelectorAll('.usr-st').forEach(b => {
            const n = rows.filter(tr => passes(tr, 'status') && (!b.dataset.st || tr.dataset.status === b.dataset.st)).length;
            b.querySelector('.usr-opt-n').textContent = n;
            b.disabled = n === 0 && !b.classList.contains('active');
        });
        const per = {};
        rows.forEach(tr => { const c = tr.dataset.company || '(none)'; per[c] = (per[c] || 0) + 1; });
        document.querySelectorAll('.usr-chip').forEach(ch => {
            const c = ch.dataset.comp;
            ch.querySelector('.usr-chip-count').textContent = c === '' ? rows.length : (per[c] || 0);
        });
    }

    const F_TEXT = { department: 'Department', area: 'Area', type: 'Type', from: 'Hired from', to: 'Hired to', email: 'Email' };
    function renderChips() {
        const chips = [];
        if (filters.status) chips.push(['status', 'Status: ' + filters.status.charAt(0).toUpperCase() + filters.status.slice(1)]);
        Object.keys(F_TEXT).forEach(k => {
            if (!filters[k]) return;
            let v = filters[k];
            if (k === 'type') { const o = document.querySelector('#usrFType2 option[value="' + CSS.escape(v) + '"]'); if (o) v = o.textContent; }
            if (k === 'email') v = v === 'with' ? 'has one' : 'none';
            chips.push([k, F_TEXT[k] + ': ' + v]);
        });
        document.getElementById('usrChips').innerHTML = chips.map(([k, t]) =>
            `<span class="usr-fchip">${esc(t)}<button type="button" class="usr-fchip-x" data-k="${k}" aria-label="Remove filter ${esc(t)}">&times;</button></span>`).join('');
        const panelOn = ['department', 'area', 'type', 'from', 'to', 'email'].some(k => filters[k]);
        document.getElementById('usrFilterDot').classList.toggle('d-none', !panelOn);
        document.querySelector('.usr-status-toggle').classList.toggle('usr-th-filtered', !!filters.status);
    }
    function apply() { renderChips(); table.draw(); counts(); }

    /* ---------- Company chips ---------- */
    $(document).on('click', '.usr-chip', function () {
        const c = this.dataset.comp;
        if (c === '') filters.comps.clear();
        else filters.comps.has(c) ? filters.comps.delete(c) : filters.comps.add(c);
        if (filters.comps.size && filters.comps.size === document.querySelectorAll('.usr-chip').length - 1) filters.comps.clear();
        document.querySelectorAll('.usr-chip').forEach(ch => {
            const on = ch.dataset.comp === '' ? filters.comps.size === 0 : filters.comps.has(ch.dataset.comp);
            ch.classList.toggle('active', on);
            ch.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        apply();
    });

    /* ---------- Filter icon ---------- */
    $(document).on('change', '.usr-f', function () {
        const k = this.dataset.f;
        filters[k] = this.value;
        apply();
    });
    function clearFilter(k) {
        if (k === 'status') { setStatus(''); return; }
        filters[k] = '';
        const el = document.querySelector('.usr-f[data-f="' + k + '"]');
        if (el) el.value = '';
    }
    $(document).on('click', '.usr-fchip-x', function () { clearFilter(this.dataset.k); apply(); });
    $(document).on('click', '.usr-clear-all', function () {
        ['status', 'department', 'area', 'type', 'from', 'to', 'email'].forEach(clearFilter);
        apply();
    });

    /* ---------- ▾ ng Status (nasa loob ng <th>: capture para hindi mag-sort) ---------- */
    const dd = btn => bootstrap.Dropdown.getOrCreateInstance(btn, { popperConfig: { strategy: 'fixed' } });
    function setStatus(v) {
        filters.status = v;
        document.querySelectorAll('.usr-st').forEach(b => b.classList.toggle('active', b.dataset.st === v));
    }
    document.addEventListener('click', function (e) {
        const toggle = e.target.closest('.usr-status-toggle');
        const opt = e.target.closest('.usr-st');
        if (!toggle && !opt) return;
        e.stopPropagation();
        e.preventDefault();
        const btn = document.querySelector('.usr-status-toggle');
        if (toggle) { counts(); dd(btn).toggle(); return; }
        if (opt.disabled) return;
        dd(btn).hide();
        setStatus(opt.dataset.st);
        apply();
    }, true);

    /*
     * ------------------------------------------------------------------------
     *  MGA ROW: palitan / alisin pagka-save (walang reload)
     * ------------------------------------------------------------------------
     */
    const findRow = id => table.rows().nodes().toArray().find(tr => tr.dataset.id === String(id)) || null;
    function upsertRow(html) {
        const tmp = document.createElement('tbody');
        tmp.innerHTML = html.trim();
        const tr = tmp.firstElementChild;
        const old = findRow(tr.dataset.id);
        if (old) { table.row(old).remove(); }
        table.row.add(tr).draw(false);
        if (window.itsmPermGate) window.itsmPermGate(tr);
        tr.classList.add('usr-row-flash');
        setTimeout(() => tr.classList.remove('usr-row-flash'), 2500);
        counts();
        return tr;
    }

    /* ---------- Row: click = Details; ⋮ / right-click = menu ---------- */
    $(tableEl).on('click', 'tbody tr.usr-row', function (e) {
        if (e.target.closest('a, button, input, .dropdown-menu, .inv-check-cell')) return;
        const sel = window.getSelection && window.getSelection();
        if (sel && String(sel).trim() !== '' && this.contains(sel.anchorNode)) return;
        openProfile(this.dataset.id);
    });
    /* Profile na parang social media (assets/js/user_profile.js); kapag wala: Details pop-up */
    /* Pagkakasunod ng ‹ › sa pop-up: ang naka-filter at naka-sort na table (lahat ng page) */
    const navList = () => table.rows({ search: 'applied', order: 'applied' }).nodes().toArray().map(tr => tr.dataset.id);
    function openProfile(id) {
        if (window.itsmUserProfile) window.itsmUserProfile.open(Number(id), { list: navList() });
        else openDetails(id);
    }
    $(tableEl).on('click', '.usr-act-profile', function () { openProfile(this.closest('tr').dataset.id); });
    /*
     * Right-click sa row = ang parehong menu, pero lumalabas KUNG NASAAN ANG CURSOR.
     * (Ang ⋮ button ay sa ilalim pa rin nito.) Pansamantalang Dropdown na ang
     * "reference" ay ang puwesto ng mouse; tinatanggal pagsara para bumalik sa dati.
     */
    $(tableEl).on('contextmenu', 'tbody tr.usr-row', function (e) {
        if (e.target.closest('a, input')) return;
        const btn = this.querySelector('.usr-more');
        if (!btn) return;
        e.preventDefault();
        document.querySelectorAll('.usr-more[aria-expanded="true"]').forEach(b => bootstrap.Dropdown.getOrCreateInstance(b).hide());
        const x = e.clientX, y = e.clientY;
        const old = bootstrap.Dropdown.getInstance(btn);
        if (old) old.dispose();
        const dd = new bootstrap.Dropdown(btn, {
            reference: { getBoundingClientRect: () => ({ x, y, top: y, bottom: y, left: x, right: x, width: 0, height: 0 }) },
            popperConfig: c => Object.assign({}, c, { strategy: 'fixed', placement: 'bottom-start' }),
            offset: [0, 2]
        });
        btn.addEventListener('hidden.bs.dropdown', () => dd.dispose(), { once: true });   // ⋮ = sa ilalim ulit
        dd.show();
        const menu = btn.parentElement.querySelector('.dropdown-menu');
        const first = menu && menu.querySelector('.dropdown-item:not(.disabled)');
        if (first) first.focus({ preventScroll: true });
    });
    $(tableEl).on('click', '.usr-act-view', function () { openDetails(this.closest('tr').dataset.id); });
    $(tableEl).on('click', '.usr-act-edit', function () { openForm(this.closest('tr').dataset.id); });
    $(tableEl).on('click', '.usr-act-pw', function () { const tr = this.closest('tr'); openPw(tr.dataset.id, tr.dataset.name); });
    $(tableEl).on('click', '.usr-act-status', function () { const tr = this.closest('tr'); toggleStatus(tr.dataset.id, tr.dataset.name, tr.dataset.status === 'disabled'); });
    $(tableEl).on('click', '.usr-act-delete', function () { const tr = this.closest('tr'); deleteUser(tr.dataset.id, tr.dataset.name); });

    /*
     * ------------------------------------------------------------------------
     *  DETAILS POP-UP
     * ------------------------------------------------------------------------
     */
    const dEl = document.getElementById('usrDetailModal');
    const dModal = bootstrap.Modal.getOrCreateInstance(dEl);
    let dUser = null;
    const fmtDate = v => v ? new Date(v + 'T00:00:00').toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' }) : '';
    function initials(n) { const p = String(n || '').split(/[\s,]+/).filter(Boolean); return ((p[0] || '?')[0] + (p.length > 1 ? p[p.length - 1][0] : '')).toUpperCase(); }
    function hue(n) { let h = 0; for (const ch of String(n || '')) h = (h * 31 + ch.charCodeAt(0)) % 360; return h; }
    function statusOf(u) { return Number(u.is_active) !== 1 ? 'disabled' : (u.date_resigned ? 'resigned' : 'active'); }

    // ‹ › sa Details pop-up din
    const dNav = { list: [], id: null };
    function dUpdateNav() {
        const i = dNav.list.indexOf(String(dNav.id));
        const on = dNav.list.length > 1 && i >= 0;
        dEl.querySelectorAll('[data-d-nav]').forEach(b => {
            b.classList.toggle('d-none', !on);
            b.disabled = !on || (b.dataset.dNav === '-1' ? i <= 0 : i >= dNav.list.length - 1);
        });
    }
    function dStep(d) {
        const i = dNav.list.indexOf(String(dNav.id));
        if (i >= 0 && dNav.list[i + d]) openDetails(dNav.list[i + d], true);
    }
    dEl.addEventListener('click', e => { const b = e.target.closest('[data-d-nav]'); if (b && !b.disabled) dStep(Number(b.dataset.dNav)); });
    document.addEventListener('keydown', e => {
        if (!dEl.classList.contains('show') || (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight')) return;
        if (e.target.closest && e.target.closest('input, textarea, select')) return;
        e.preventDefault();
        dStep(e.key === 'ArrowLeft' ? -1 : 1);
    });
    function openDetails(id, keep) {
        if (!keep) dNav.list = navList();
        dNav.id = String(id);
        dUpdateNav();
        document.getElementById('usrDLoading').classList.remove('d-none');
        document.getElementById('usrDBody').classList.add('d-none');
        dModal.show();
        get('user_get', { id }).then(res => {
            if (!res.ok) { dModal.hide(); toast(res.data.message || 'Could not load the user.', 'danger'); return; }
            const u = dUser = res.data.user;
            const st = statusOf(u);
            const av = document.getElementById('usrDAvatar');
            av.textContent = initials(u.fullname);
            av.style.setProperty('--h', hue(u.fullname));
            document.getElementById('usrDName').textContent = u.fullname + (u.is_me ? ' (you)' : '');
            document.getElementById('usrDSub').textContent = [u.position, u.department, u.company].filter(Boolean).join(' · ');
            const show = (k, v) => { const el = dEl.querySelector('[data-v="' + k + '"]'); el.innerHTML = v ? esc(v) : '<span class="usr-none">—</span>'; };
            ['emp_id', 'email', 'position', 'department', 'company', 'area', 'type_label'].forEach(k => show(k, u[k]));
            show('date_hired', fmtDate(u.date_hired));
            show('date_resigned', fmtDate(u.date_resigned));
            dEl.querySelector('[data-v="status"]').innerHTML = '<span class="usr-status usr-status-' + st + '">' + st.charAt(0).toUpperCase() + st.slice(1) + '</span>';
            const h = u.history || {};
            const keys = Object.keys(h);
            document.getElementById('usrDHist').innerHTML = keys.length
                ? '<label>Linked records</label><div class="usr-d-hist-list">' + keys.map(k => '<span class="usr-hist-pill"><b>' + h[k] + '</b> ' + esc(k) + '</span>').join('') + '</div>'
                : '<label>Linked records</label><div class="text-muted small">None yet.</div>';
            const stBtn = document.getElementById('usrDStatus');
            if (stBtn) {
                stBtn.innerHTML = st === 'disabled' ? '<i class="bi bi-person-check me-1"></i>Enable' : '<i class="bi bi-person-slash me-1"></i>Disable';
                stBtn.classList.toggle('d-none', !!u.is_me && st !== 'disabled');
            }
            const del = document.getElementById('usrDDelete');
            if (del) del.classList.toggle('d-none', !!u.is_me);
            document.getElementById('usrDProfile').classList.toggle('d-none', !window.itsmUserProfile);
            document.getElementById('usrDLoading').classList.add('d-none');
            document.getElementById('usrDBody').classList.remove('d-none');
        });
    }
    const after = (fn) => () => { if (!dUser) return; const u = dUser; dModal.hide(); setTimeout(() => fn(u), 200); };
    const on = (id, fn) => { const el = document.getElementById(id); if (el) el.addEventListener('click', fn); };
    on('usrDEdit', after(u => openForm(u.user_id)));
    on('usrDPw', after(u => openPw(u.user_id, u.fullname)));
    on('usrDStatus', after(u => toggleStatus(u.user_id, u.fullname, statusOf(u) === 'disabled')));
    on('usrDDelete', after(u => deleteUser(u.user_id, u.fullname)));
    on('usrDProfile', after(u => window.itsmUserProfile && window.itsmUserProfile.open(u.user_id)));

    /*
     * ------------------------------------------------------------------------
     *  ADD / EDIT POP-UP
     * ------------------------------------------------------------------------
     */
    const fEl = document.getElementById('usrFormModal');
    const fModal = bootstrap.Modal.getOrCreateInstance(fEl);
    const form = document.getElementById('usrForm');
    const fState = { dirty: false, empTimer: null, empTaken: false };
    function clearErrors(f) {
        f.querySelectorAll('.is-invalid').forEach(x => x.classList.remove('is-invalid'));
        f.querySelectorAll('[data-err]').forEach(x => { x.textContent = ''; });
    }
    function showErrors(f, errors) {
        let first = null;
        Object.entries(errors || {}).forEach(([k, msg]) => {
            const input = f.querySelector('[name="' + k + '"]');
            const box = f.querySelector('[data-err="' + k + '"]');
            if (input) { input.classList.add('is-invalid'); first = first || input; }
            if (box) box.textContent = msg;
        });
        if (first) first.focus();
    }
    function openForm(id) {
        if (!can(id ? 'users.edit' : 'users.create')) { if (window.itsmPermGuard) window.itsmPermGuard(id ? 'users.edit' : 'users.create'); return; }
        form.reset();
        clearErrors(form);
        fState.dirty = false; fState.empTaken = false;
        document.getElementById('usrEmpMsg').textContent = '';
        form.querySelectorAll('.usr-similar').forEach(x => x.classList.add('d-none'));
        Object.values(multis).forEach(m => m.set([]));
        setResigned(false);
        form.querySelector('[name="id"]').value = id || '';
        form.querySelectorAll('.usr-only-add').forEach(x => x.classList.toggle('d-none', !!id));
        document.getElementById('usrFTitle').innerHTML = id ? '<i class="bi bi-pencil-square me-2"></i>Edit user' : '<i class="bi bi-person-plus me-2"></i>Add user';
        // v3.00: Database / AD section (users_integrations.js)
        const integOpen = u => document.dispatchEvent(new CustomEvent('usr:form-open', { detail: { id: id || null, user: u || null } }));
        if (!id) { form.querySelector('[name="user_type"]').value = 'user'; integOpen(null); fModal.show(); setTimeout(() => form.emp_id.focus(), 300); return; }
        get('user_get', { id }).then(res => {
            if (!res.ok) { toast(res.data.message || 'Could not load the user.', 'danger'); return; }
            const u = res.data.user;
            ['emp_id', 'fullname', 'email', 'area', 'date_hired'].forEach(k => { form[k].value = u[k] || ''; });
            setResigned(!!u.date_resigned, u.date_resigned || '');
            const comp = form.company;
            if (u.company && ![...comp.options].some(o => o.value === u.company)) comp.add(new Option(u.company, u.company));
            comp.value = u.company || '';
            const type = form.user_type;
            if (u.user_type && ![...type.options].some(o => o.value === u.user_type)) type.add(new Option(u.user_type, u.user_type));
            type.value = u.user_type || 'user';
            if (multis.positions) multis.positions.set([u.position].concat(u.extra_positions || []));
            if (multis.departments) multis.departments.set([u.department].concat(u.extra_departments || []));
            integOpen(u);
            fModal.show();
            setTimeout(() => form.fullname.focus(), 300);
        });
    }
    /* Resigned: ipakita ang petsa kapag naka-check (default: ngayon); alisin kapag hindi */
    const resignBox = document.getElementById('usrFIsResigned');
    const resignDate = document.getElementById('usrFResigned');
    function setResigned(on, date) {
        resignBox.checked = on;
        resignDate.closest('.usr-resign-date').classList.toggle('d-none', !on);
        resignDate.required = on;
        if (!on) { resignDate.value = ''; resignDate.classList.remove('is-invalid'); }
        else if (date !== undefined) resignDate.value = date;
        else if (!resignDate.value) resignDate.value = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);
    }
    resignBox.addEventListener('change', () => {
        setResigned(resignBox.checked);
        fState.dirty = true;
        if (resignBox.checked) resignDate.focus();
    });

    form.addEventListener('input', e => {
        fState.dirty = true;
        if (e.target.classList.contains('is-invalid')) e.target.classList.remove('is-invalid');
        if (e.target.name === 'emp_id') checkEmp();
        if (e.target.name === 'department' || e.target.name === 'position') similar(e.target);
    });
    /* Live check: may gumagamit na ba ng Emp ID */
    function checkEmp() {
        clearTimeout(fState.empTimer);
        const v = form.emp_id.value.trim();
        const msg = document.getElementById('usrEmpMsg');
        if (!v) { msg.textContent = ''; fState.empTaken = false; return; }
        fState.empTimer = setTimeout(() => get('user_check_empid', { emp_id: v, id: form.elements.namedItem('id').value || 0 }).then(res => {
            if (form.emp_id.value.trim() !== v) return;
            fState.empTaken = !!res.data.taken;
            msg.className = 'form-text usr-empid-msg ' + (res.data.taken ? 'text-danger' : 'text-success');
            msg.innerHTML = res.data.taken ? '<i class="bi bi-x-circle me-1"></i>Already used by ' + esc(res.data.by) : '<i class="bi bi-check-circle me-1"></i>Available';
        }), 400);
    }
    /*
     * ------------------------------------------------------------------------
     *  SUGGESTIONS (Position, Department, Area)
     * ------------------------------------------------------------------------
     *  ANO ITO : Maliit na listahan SA ILALIM ng field (kapalit ng <datalist>
     *            ng browser na hindi maayos ang itsura): hanggang ~6 na makikita,
     *            scrollable; naka-highlight ang tugma. ↑ ↓ para pumili,
     *            Enter / click para ilagay, Esc para isara.
     *  DATA    : mga <option> ng #usrListPosition / #usrListDepartment / #usrListArea
     * ------------------------------------------------------------------------
     */
    function suggest(input, opts) {
        opts = opts || {};
        const listId = input.getAttribute('list');
        if (!listId) return;
        const dl = document.getElementById(listId);
        let source = [], COUNT = {};
        const load = () => {                                         // basahin ulit (may bagong idinagdag pagka-save)
            const opt = [...dl.options].filter(o => o.value);
            source = opt.map(o => o.value);
            COUNT = {};
            opt.forEach(o => { COUNT[o.value] = Number(o.dataset.n || 0); });   // ilang user ang may ganito (badge)
            input._usrSugSource = source;
        };
        load();
        input.removeAttribute('list');                               // patayin ang datalist ng browser
        input.setAttribute('autocomplete', 'off');
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-expanded', 'false');
        const wrap = document.createElement('div');
        wrap.className = 'usr-sug-wrap';
        input.parentNode.insertBefore(wrap, input);
        wrap.appendChild(input);
        const box = document.createElement('div');
        box.className = 'usr-sug';
        box.setAttribute('role', 'listbox');
        box.id = input.id + 'Sug';
        input.setAttribute('aria-controls', box.id);
        wrap.appendChild(box);
        let idx = -1, items = [];
        const mark = (text, q) => {
            const i = q ? text.toLowerCase().indexOf(q) : -1;
            return i < 0 ? esc(text) : esc(text.slice(0, i)) + '<b>' + esc(text.slice(i, i + q.length)) + '</b>' + esc(text.slice(i + q.length));
        };
        function render() {
            load();
            const q = input.value.trim().toLowerCase();
            const starts = source.filter(v => q && v.toLowerCase().startsWith(q));
            const has = source.filter(v => !q || (v.toLowerCase().includes(q) && !v.toLowerCase().startsWith(q)));
            const skip = opts.exclude ? opts.exclude() : [];
            items = starts.concat(has).filter(v => v !== input.value && !skip.includes(v.toLowerCase()));   // buong listahan (scrollable)
            idx = -1;
            box.innerHTML = items.length
                ? items.map((v, i) => '<div class="usr-sug-item" role="option" data-i="' + i + '"><span class="usr-sug-text">' + mark(v, q) + '</span>'
                    + '<span class="usr-sug-n' + (COUNT[v] ? '' : ' is-zero') + '" title="' + COUNT[v] + ' user(s) have this on their account">' + COUNT[v] + '</span></div>').join('')
                : '';
            const show = items.length > 0 && document.activeElement === input;
            box.classList.toggle('show', show);
            input.setAttribute('aria-expanded', show ? 'true' : 'false');
        }
        function pick(i) {
            if (i < 0 || i >= items.length) return;
            if (opts.onPick) { opts.onPick(items[i]); input.value = ''; render(); return; }
            input.value = items[i];
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
            close();
        }
        function close() { box.classList.remove('show'); input.setAttribute('aria-expanded', 'false'); idx = -1; }
        function move(d) {
            if (!box.classList.contains('show')) { render(); return; }
            idx = (idx + d + items.length) % items.length;
            box.querySelectorAll('.usr-sug-item').forEach((el, i) => el.classList.toggle('active', i === idx));
            const el = box.children[idx];
            if (el) el.scrollIntoView({ block: 'nearest' });
        }
        input.addEventListener('input', render);
        input.addEventListener('focus', render);
        input.addEventListener('blur', () => setTimeout(close, 150));
        input.addEventListener('keydown', e => {
            if (e.key === 'ArrowDown') { e.preventDefault(); move(1); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); move(-1); }
            else if (e.key === 'Enter' && box.classList.contains('show') && idx >= 0) { e.preventDefault(); pick(idx); }
            else if (e.key === 'Escape' && box.classList.contains('show')) { e.preventDefault(); e.stopPropagation(); close(); }
        });
        box.addEventListener('mousedown', e => {                       // mousedown: bago ang blur
            const it = e.target.closest('.usr-sug-item');
            if (!it) return;
            e.preventDefault();
            pick(Number(it.dataset.i));
        });
        input._usrSugClose = close;
    }
    ['usrFArea'].forEach(id => { const el = document.getElementById(id); if (el) suggest(el); });

    /*
     * ------------------------------------------------------------------------
     *  OTHER POSITIONS / DEPARTMENTS (para sa permissions lang)
     * ------------------------------------------------------------------------
     *  Chips + maliit na suggestions. Ang listahan ay nasa hidden input
     *  (JSON) na kasama sa user_save. Kilalang pangalan lang ang puwede.
     * ------------------------------------------------------------------------
     */
    const multis = {};
    /*
     * positions / departments: chips. Ang UNA (★) ang nasa account
     * (hidden "position" / "department"); ang iba ay "extra_positions" /
     * "extra_departments" (para sa permissions). Puwede ang bago (may babala sa Save).
     */
    const MULTI = {
        positions:   { main: 'usrFPos',  extra: 'extra_positions',   word: 'position',   list: 'usrListPosition' },
        departments: { main: 'usrFDept', extra: 'extra_departments', word: 'department', list: 'usrListDepartment' }
    };
    document.querySelectorAll('.usr-multi').forEach(box => {
        const name = box.dataset.multi;
        const cfg = MULTI[name];
        if (!cfg) return;
        const input = box.querySelector('.usr-multi-input');
        const chips = box.querySelector('.usr-multi-chips');
        const mainEl = document.getElementById(cfg.main);
        const extraEl = document.querySelector('#usrForm input[name="' + cfg.extra + '"]');
        const m = multis[name] = { values: [], box, input, cfg };
        m.render = () => {
            mainEl.value = m.values[0] || '';
            extraEl.value = JSON.stringify(m.values.slice(1));
            chips.innerHTML = m.values.map((v, i) => {
                const main = i === 0;
                return '<span class="usr-mchip' + (main ? ' is-main' : '') + '" title="' + (main ? 'Main ' + cfg.word + ' (on the account)' : 'Click to make this the main ' + cfg.word) + '">'
                    + (main ? '<i class="bi bi-star-fill"></i>' + esc(v) : '<button type="button" class="usr-mchip-main" data-i="' + i + '">' + esc(v) + '</button>')
                    + '<button type="button" class="usr-mchip-x" data-i="' + i + '" aria-label="Remove ' + esc(v) + '">&times;</button></span>';
            }).join('');
            input.placeholder = m.values.length ? 'Add another ' + cfg.word + '...' : 'Type or pick a ' + cfg.word + '...';
        };
        m.set = list => {
            const seen = new Set();
            m.values = (list || []).map(v => String(v || '').trim()).filter(v => v && !seen.has(v.toLowerCase()) && seen.add(v.toLowerCase()));
            m.render();
        };
        m.add = v => {
            v = String(v).trim().replace(/\s+/g, ' ');
            if (!v || m.values.some(x => x.toLowerCase() === v.toLowerCase())) return;
            m.values.push(v);
            m.render();
            fState.dirty = true;
            const err = form.querySelector('[data-err="' + cfg.word + '"]');
            if (err) err.textContent = '';
        };
        suggest(input, { onPick: m.add, exclude: () => m.values.map(x => x.toLowerCase()) });
        chips.addEventListener('click', e => {
            const x = e.target.closest('.usr-mchip-x');
            const mk = e.target.closest('.usr-mchip-main');
            if (x) m.values.splice(Number(x.dataset.i), 1);
            else if (mk) { const [v] = m.values.splice(Number(mk.dataset.i), 1); m.values.unshift(v); }    // gawing main
            else return;
            m.render();
            fState.dirty = true;
        });
        const addTyped = () => {
            if (!input.value.trim()) return;
            const v = input.value.trim().toLowerCase();
            m.add((input._usrSugSource || []).find(x => x.toLowerCase() === v) || input.value);
            input.value = '';
            if (input._usrSugClose) input._usrSugClose();
        };
        m.addTyped = addTyped;
        // Enter = idagdag; Backspace sa blangko = alisin ang huli
        input.addEventListener('keydown', e => {
            if (e.key === 'Enter' && input.value.trim()) { e.preventDefault(); addTyped(); }
            else if (e.key === 'Backspace' && !input.value && m.values.length) { m.values.pop(); m.render(); fState.dirty = true; }
        });
        // Umalis sa field na may naka-type pa: idagdag na rin
        input.addEventListener('blur', () => setTimeout(() => { if (document.activeElement !== input) addTyped(); }, 200));
        box.addEventListener('click', e => { if (!e.target.closest('button')) input.focus(); });
    });

    /* Babala kapag kahawig pero hindi pareho (hal. "I.T Department" vs "IT Department") */
    const norm = v => String(v).toLowerCase().replace(/[^a-z0-9]/g, '');
    function similar(input) {
        const box = form.querySelector('[data-similar="' + input.name + '"]');
        if (!box) return;
        const list = [...document.getElementById(input.name === 'department' ? 'usrListDepartment' : 'usrListPosition').options].map(o => o.value);
        const v = input.value.trim();
        const q = norm(v);
        if (!q || list.some(x => x === v)) { box.classList.add('d-none'); return; }
        const hits = list.filter(x => { const n = norm(x); return n === q || (q.length >= 4 && (n.includes(q) || q.includes(n))); }).slice(0, 4);
        box.classList.toggle('d-none', !hits.length);
        box.innerHTML = hits.length ? '<i class="bi bi-exclamation-triangle me-1"></i>Similar existing: '
            + hits.map(h => '<button type="button" class="usr-sim" data-v="' + esc(h) + '">' + esc(h) + '</button>').join(' ')
            + '<div class="small">Use the exact same name so permissions and reports match.</div>' : '';
    }
    form.addEventListener('click', e => {
        const b = e.target.closest('.usr-sim');
        if (!b) return;
        const input = b.closest('.col-md-6').querySelector('input.form-control');
        input.value = b.dataset.v;
        b.closest('.usr-similar').classList.add('d-none');
        fState.dirty = true;
    });
    form.addEventListener('submit', e => {
        e.preventDefault();
        clearErrors(form);
        const errs = {};
        // May naka-type pa sa Position / Department na hindi pa naidagdag: idagdag na
        Object.values(multis).forEach(m => m.addTyped && m.addTyped());
        ['emp_id', 'fullname', 'company'].forEach(k => { if (!form[k].value.trim()) errs[k] = 'This field is required.'; });
        if (!multis.positions || !multis.positions.values.length) errs.position = 'Add at least one position.';
        if (!multis.departments || !multis.departments.values.length) errs.department = 'Add at least one department.';
        if (form.email.value.trim() && !form.email.checkValidity()) errs.email = 'Enter a valid email address (e.g., name@koppel.ph).';
        if (resignBox.checked && !resignDate.value) errs.date_resigned = 'Enter the resignation date, or untick Resigned.';
        if (fState.empTaken) errs.emp_id = 'This employee ID is already used.';
        if (Object.keys(errs).length) { showErrors(form, errs); return; }

        // Wala sa listahan ang Position / Department? Babala muna: ise-save bilang BAGO
        const fresh = [];
        const nearOf = (opts, v) => { const q = norm(v); return opts.filter(o => { const n = norm(o); return n === q || (q.length >= 4 && (n.includes(q) || q.includes(n))); }).slice(0, 3); };
        // Lahat ng chip ng position at department
        Object.values(multis).forEach(m => {
            const opts = [...document.getElementById(m.cfg.list).options].map(o => o.value);
            m.values = m.values.map(v => {
                const same = opts.find(o => o.toLowerCase() === v.toLowerCase());
                if (same) return same;                                    // iba lang ang laki ng letra: gamitin ang existing
                fresh.push({ field: m.cfg.word, label: m.cfg.word, v, near: nearOf(opts, v) });
                return v;
            });
            m.render();
        });
        if (fresh.length) {
            const kinds = [...new Set(fresh.map(f => f.label))];
            const both = kinds.length === 2;
            const many = fresh.length > 1;
            const near = fresh.filter(f => f.near.length).map(f => 'Similar existing ' + f.label + ': ' + f.near.join(', ') + '.');
            itsmConfirm({
                title: both ? 'New position and department' : 'New ' + kinds[0] + (many ? 's' : ''),
                message: (many ? 'These are' : 'This ' + kinds[0] + ' is') + ' not in the existing list. '
                       + 'Saving will add ' + (many ? 'them' : 'it') + ' as new. Use the exact same name for everyone so permissions and reports match.',
                items: fresh.map(f => 'New ' + f.label + ': "' + f.v + '"'),
                note: near.length ? near.join(' ') + ' Click Cancel to pick one instead.' : '',
                confirmText: 'Save as new',
                variant: 'warning'
            }).then(ok => {
                if (ok) { doSave(fresh); return; }
                const f = fresh[0];                                       // balik sa field; ipakita ang kahawig
                document.getElementById(f.field === 'position' ? 'usrFPosIn' : 'usrFDeptIn').focus();
            });
            return;
        }
        doSave([]);
    });
    /* Ang mismong pag-save (pagkatapos ng babala kung may bago) */
    function doSave(fresh) {
        const btn = document.getElementById('usrFSave');
        const spin = btn.querySelector('.spinner-border');
        btn.disabled = true; spin.classList.remove('d-none');
        post('user_save', Object.fromEntries(new FormData(form))).then(res => {
            if (!res.ok) {
                if (res.data.errors) showErrors(form, res.data.errors);
                toast(res.data.message || 'Could not save. Please try again.', res.status === 429 ? 'warning' : 'danger');
                return;
            }
            fState.dirty = false;
            fModal.hide();
            upsertRow(res.data.row);
            // Idagdag ang bagong pangalan sa suggestions (1 user na ngayon)
            (fresh || []).forEach(f => {
                const dl = document.getElementById(f.field === 'position' ? 'usrListPosition' : 'usrListDepartment');
                const o = document.createElement('option');
                o.value = f.v;
                o.dataset.n = '1';
                dl.appendChild(o);
            });
            toast(res.data.message + (fresh && fresh.length ? ' New ' + fresh.map(f => f.label + ' "' + f.v + '"').join(' and ') + ' added.' : ''));
            if (res.data.password) showNewPassword(res.data.password, form.fullname.value);
        }).catch(() => toast('Could not connect. Please check your internet and try again.', 'danger'))
          .finally(() => { btn.disabled = false; spin.classList.add('d-none'); });
    }
    // Isara habang may binago: tanungin muna
    fEl.addEventListener('hide.bs.modal', e => {
        if (!fState.dirty) return;
        e.preventDefault();
        itsmConfirm({ title: 'Discard changes?', message: 'The changes you made in this form will not be saved.', confirmText: 'Discard', variant: 'warning' })
            .then(ok => { if (ok) { fState.dirty = false; fModal.hide(); } });
    });
    /* Ipakita nang isang beses ang ginawang password */
    function showNewPassword(pw, name) {
        itsmConfirm({
            title: 'Temporary password',
            message: 'Give this password to ' + name + '. It is shown only once; ask the user to change it after logging in.',
            items: [pw], confirmText: 'Copy and close', variant: 'primary'
        }).then(ok => {
            if (ok && navigator.clipboard) navigator.clipboard.writeText(pw).then(() => toast('Password copied.')).catch(() => {});
        });
    }

    /* ---------- Show / hide password ---------- */
    document.addEventListener('click', e => {
        const b = e.target.closest('.usr-pw-eye');
        if (!b) return;
        const input = document.getElementById(b.dataset.for);
        const show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        b.innerHTML = '<i class="bi ' + (show ? 'bi-eye-slash' : 'bi-eye') + '"></i>';
        b.title = show ? 'Hide password' : 'Show password';
    });

    /*
     * ------------------------------------------------------------------------
     *  CHANGE PASSWORD
     * ------------------------------------------------------------------------
     */
    const pEl = document.getElementById('usrPwModal');
    const pModal = bootstrap.Modal.getOrCreateInstance(pEl);
    const pForm = document.getElementById('usrPwForm');
    function openPw(id, name) {
        if (!can('users.password')) { if (window.itsmPermGuard) window.itsmPermGuard('users.password'); return; }
        pForm.reset();
        clearErrors(pForm);
        pForm.elements.namedItem('id').value = id;
        ['usrPwNew', 'usrPwConfirm'].forEach(x => { document.getElementById(x).type = 'password'; });
        document.getElementById('usrPwFor').textContent = 'New password for ' + name + '.';
        pModal.show();
        setTimeout(() => document.getElementById('usrPwNew').focus(), 300);
    }
    document.getElementById('usrPwGen').addEventListener('click', () => {
        const chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
        const a = new Uint32Array(10);
        crypto.getRandomValues(a);
        const pw = [...a].map(n => chars[n % chars.length]).join('');
        ['usrPwNew', 'usrPwConfirm'].forEach(x => { const el = document.getElementById(x); el.value = pw; el.type = 'text'; });
    });
    pForm.addEventListener('submit', e => {
        e.preventDefault();
        clearErrors(pForm);
        const pw = pForm.password.value, cf = pForm.confirm.value;
        if (pw.length < 6) { showErrors(pForm, { password: 'Use at least 6 characters.' }); return; }
        if (pw !== cf) { showErrors(pForm, { confirm: 'The two passwords do not match.' }); return; }
        const btn = document.getElementById('usrPwSave');
        const spin = btn.querySelector('.spinner-border');
        btn.disabled = true; spin.classList.remove('d-none');
        post('user_password', { id: pForm.elements.namedItem('id').value, password: pw, confirm: cf, must_change_pw: document.getElementById('usrPwMust').checked ? 1 : 0 }).then(res => {
            if (!res.ok) { if (res.data.errors) showErrors(pForm, res.data.errors); toast(res.data.message || 'Could not change the password.', 'danger'); return; }
            pModal.hide();
            toast(res.data.message);
        }).catch(() => toast('Could not connect. Please try again.', 'danger'))
          .finally(() => { btn.disabled = false; spin.classList.add('d-none'); });
    });

    /*
     * ------------------------------------------------------------------------
     *  ENABLE / DISABLE at DELETE (confirm pop-up)
     * ------------------------------------------------------------------------
     */
    function toggleStatus(id, name, enable) {
        if (!can('users.edit')) { if (window.itsmPermGuard) window.itsmPermGuard('users.edit'); return; }
        if (!enable && String(id) === String(window.USR_ME)) { toast('You cannot disable your own account.', 'warning'); return; }
        let msg = '';
        itsmConfirm({
            title: enable ? 'Enable this account?' : 'Disable this account?',
            message: enable ? 'The user can log in again.' : 'The user can no longer log in. Their records stay.',
            items: [name], confirmText: enable ? 'Enable' : 'Disable', variant: enable ? 'primary' : 'warning',
            onConfirm: () => post('user_status', { id, active: enable ? 1 : 0 }).then(res => {
                if (!res.ok) throw new Error(res.data.message || 'Could not change the status.');
                upsertRow(res.data.row);
                msg = res.data.message;
            })
        }).then(ok => { if (ok && msg) toast(msg); });
    }
    function deleteUser(id, name) {
        if (!can('users.delete')) { if (window.itsmPermGuard) window.itsmPermGuard('users.delete'); return; }
        if (String(id) === String(window.USR_ME)) { toast('You cannot delete your own account.', 'warning'); return; }
        let msg = '';
        itsmConfirm({
            title: 'Delete user?',
            message: 'This permanently removes the account. Users with tickets, requests or issued items cannot be deleted; disable them instead.',
            items: [name], confirmText: 'Delete', variant: 'danger',
            onConfirm: () => post('user_delete', { id }).then(res => {
                if (!res.ok) throw new Error(res.data.message || 'Could not delete the user.');
                msg = res.data.message;
            })
        }).then(ok => {
            if (!ok) return;
            const tr = findRow(id);
            if (tr) table.row(tr).remove().draw(false);
            counts();
            toast(msg || 'User deleted.');
        });
    }

    /*
     * ------------------------------------------------------------------------
     *  EXPORT CSV / PRINT (naka-filter, lahat ng page)
     * ------------------------------------------------------------------------
     */
    const HEAD = ['ID', 'Emp ID', 'Name', 'Email', 'Position', 'Department', 'Company', 'Area', 'Type', 'Date Hired', 'Status'];
    function shownRows() {
        return rowsToData(table.rows({ search: 'applied', order: 'applied' }).nodes().toArray());
    }
    /* Ang ID at Search ay nakatagong column (wala sa cells): 0 ☐, 1 Name … 10 Status */
    function rowsToData(nodes) {
        return nodes.map(tr => {
            const c = i => (tr.cells[i + 1] ? tr.cells[i + 1].textContent : '');
            const name = tr.querySelector('.usr-name');
            return [tr.dataset.id, c(1), name ? name.textContent : '', c(2), c(3), c(4), c(5), c(6), c(7), c(8), c(9)]
                .map(v => { v = String(v).replace(/\s+/g, ' ').trim(); return v === '—' ? '' : v; });
        });
    }
    document.getElementById('usrExportBtn').addEventListener('click', () => exportRows(shownRows()));
    function exportRows(rows) {
        if (window.itsmPermGuard && !window.itsmPermGuard('users.export')) return;
        if (!rows.length) { toast('No users to export.', 'warning'); return; }
        const csv = [HEAD].concat(rows).map(r => r.map(v => '"' + String(v).replace(/"/g, '""') + '"').join(',')).join('\r\n');
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob(['﻿' + csv], { type: 'text/csv;charset=utf-8' }));
        a.download = 'users_' + new Date().toISOString().slice(0, 10) + '.csv';
        a.click();
        setTimeout(() => URL.revokeObjectURL(a.href), 2000);
        toast(rows.length + ' user(s) exported.');
    }
    document.getElementById('usrPrintBtn').addEventListener('click', () => printRows(shownRows()));
    function printRows(rows) {
        if (window.itsmPermGuard && !window.itsmPermGuard('users.export')) return;
        if (!rows.length) { toast('No users to print.', 'warning'); return; }
        const w = window.open('', '_blank', 'width=1100,height=750');
        if (!w) { toast('Allow pop-ups to print.', 'warning'); return; }
        w.document.write('<html><head><title>Users</title><style>body{font-family:Arial,sans-serif;padding:16px}h2{margin:0 0 4px}small{color:#555}'
            + 'table{width:100%;border-collapse:collapse;font-size:11px;margin-top:12px}th,td{border:1px solid #999;padding:4px 6px;text-align:left}th{background:#eee}</style></head><body>'
            + '<h2>Users</h2><small>' + rows.length + ' user(s) · printed ' + esc(new Date().toLocaleString()) + '</small>'
            + '<table><thead><tr>' + HEAD.map(h => '<th>' + h + '</th>').join('') + '</tr></thead><tbody>'
            + rows.map(r => '<tr>' + r.map(v => '<td>' + esc(v) + '</td>').join('') + '</tr>').join('') + '</tbody></table></body></html>');
        w.document.close();
        w.focus();
        setTimeout(() => w.print(), 300);
    }


    /*
     * ------------------------------------------------------------------------
     *  BULK SELECTION + ACTION BAR (kapareho ng Inventory)
     * ------------------------------------------------------------------------
     *  ☐ bawat row / header (lahat ng naka-filter). Bar sa ibabang-gitna:
     *    Select all · Unselect · Print · CSV · Enable · Disable · Delete · ✕
     *  Ang hindi puwede (hal. sariling account, may history) ay nilalaktawan
     *  at sinasabi kung bakit.
     * ------------------------------------------------------------------------
     */
    const selected = new Set();
    const checkAll = document.getElementById('usrCheckAll');
    const bar = document.createElement('div');
    bar.id = 'usrBulkBar';
    bar.className = 'inv-bulk-bar';
    bar.setAttribute('role', 'toolbar');
    bar.setAttribute('aria-label', 'Bulk actions');
    bar.innerHTML = '<span class="inv-bulk-count"><b id="usrBulkCount">0</b> selected</span><span class="inv-bulk-sep"></span>'
        + '<button type="button" class="inv-bulk-btn" data-bulk="select-all" title="Select all (filtered)" aria-label="Select all"><i class="bi bi-check2-square"></i></button>'
        + '<button type="button" class="inv-bulk-btn" data-bulk="unselect-all" title="Unselect all" aria-label="Unselect all"><i class="bi bi-square"></i></button>'
        + '<span class="inv-bulk-sep"></span>'
        + '<button type="button" class="inv-bulk-btn" data-bulk="print" data-perm="users.export" title="Print selected" aria-label="Print selected"><i class="bi bi-printer"></i></button>'
        + '<button type="button" class="inv-bulk-btn" data-bulk="export" data-perm="users.export" title="Export selected (CSV)" aria-label="Export selected"><i class="bi bi-filetype-csv"></i></button>'
        + (window.USR_ACTIONS
            ? '<span class="inv-bulk-sep"></span>'
              + '<button type="button" class="inv-bulk-btn" data-bulk="enable" data-perm="users.edit" title="Enable selected accounts" aria-label="Enable selected"><i class="bi bi-person-check"></i></button>'
              + '<button type="button" class="inv-bulk-btn" data-bulk="disable" data-perm="users.edit" title="Disable selected accounts" aria-label="Disable selected"><i class="bi bi-person-slash"></i></button>'
              + '<button type="button" class="inv-bulk-btn inv-bulk-danger" data-bulk="delete" data-perm="users.delete" title="Delete selected" aria-label="Delete selected"><i class="bi bi-trash3"></i></button>'
            : '')
        + '<button type="button" class="inv-bulk-btn" data-bulk="cancel" title="Cancel (Esc)" aria-label="Cancel"><i class="bi bi-x-lg"></i></button>';
    document.body.appendChild(bar);
    if (window.itsmPermGate) window.itsmPermGate(bar);

    const filteredNodes = () => table.rows({ search: 'applied' }).nodes().toArray();
    const selectedNodes = () => table.rows({ order: 'applied' }).nodes().toArray().filter(tr => selected.has(tr.dataset.id));
    function refreshSel() {
        table.rows().nodes().toArray().forEach(tr => {
            const box = tr.querySelector('.usr-row-check');
            if (!box) return;
            box.checked = selected.has(box.value);
            tr.classList.toggle('inv-row-selected', box.checked);
        });
        // Nabura na sa table: alisin din sa napili
        const ids = new Set(table.rows().nodes().toArray().map(tr => tr.dataset.id));
        [...selected].forEach(id => { if (!ids.has(id)) selected.delete(id); });
        const vis = filteredNodes().map(tr => tr.dataset.id);
        const picked = vis.filter(id => selected.has(id)).length;
        checkAll.checked = vis.length > 0 && picked === vis.length;
        checkAll.indeterminate = picked > 0 && picked < vis.length;
        document.getElementById('usrBulkCount').textContent = selected.size;
        bar.classList.toggle('show', selected.size > 0);
    }
    function selectFiltered(on) {
        filteredNodes().forEach(tr => { on ? selected.add(tr.dataset.id) : selected.delete(tr.dataset.id); });
        refreshSel();
    }
    // Click sa cell ng checkbox = click sa checkbox (hindi bubuksan ang profile / hindi magso-sort)
    document.addEventListener('click', e => {
        const cell = e.target.closest('#usersTable .inv-check-cell');
        if (!cell) return;
        e.stopPropagation();
        const box = cell.querySelector('input[type="checkbox"]');
        if (box && e.target !== box) box.click();
    }, true);
    tableEl.addEventListener('change', e => {
        if (e.target === checkAll) { selectFiltered(checkAll.checked); return; }
        if (e.target.classList.contains('usr-row-check')) {
            e.target.checked ? selected.add(e.target.value) : selected.delete(e.target.value);
            refreshSel();
        }
    });
    table.on('draw', refreshSel);
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && selected.size && !document.querySelector('.modal.show')) { selected.clear(); refreshSel(); }
    });

    function runBulk(action) {
        const nodes = selectedNodes();
        const ids = nodes.map(tr => tr.dataset.id);
        const names = nodes.map(tr => tr.dataset.name);
        const n = ids.length;
        const T = {
            enable:  { title: 'Enable ' + n + ' account(s)?', message: 'These users can log in again.', btn: 'Enable', variant: 'primary', perm: 'users.edit' },
            disable: { title: 'Disable ' + n + ' account(s)?', message: 'These users can no longer log in. Their records stay.', btn: 'Disable', variant: 'warning', perm: 'users.edit',
                       note: 'Your own account and the last active admin are skipped.' },
            delete:  { title: 'Delete ' + n + ' user(s)?', message: 'This permanently removes the accounts. This cannot be undone.', btn: 'Delete', variant: 'danger', perm: 'users.delete',
                       note: 'Users with tickets, requests, issued items or desktops are skipped (disable them instead). Your own account is skipped.' }
        }[action];
        if (window.itsmPermGuard && !window.itsmPermGuard(T.perm)) return;
        let result = null;
        itsmConfirm({
            title: T.title, message: T.message, items: names, note: T.note || '', confirmText: T.btn + ' ' + n, variant: T.variant,
            onConfirm: () => {
                const fd = new FormData();
                fd.append('do', action);
                ids.forEach(id => fd.append('ids[]', id));
                return fetch('index.php?ajax=user_bulk', { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(r => r.json().catch(() => ({})).then(j => {
                        if (!r.ok || !j.success) throw new Error(j.message || 'Could not finish. Please try again.');
                        result = j;
                    }));
            }
        }).then(ok => {
            if (!ok || !result) return;
            (result.rows || []).forEach(html => upsertRow(html));
            (result.deleted || []).forEach(id => { const tr = findRow(id); if (tr) table.row(tr).remove(); });
            table.draw(false);
            (result.done || []).forEach(id => selected.delete(String(id)));
            refreshSel();
            counts();
            const skipped = result.skipped || [];
            toast(result.message, skipped.length ? 'warning' : 'success');
            if (skipped.length) {
                itsmConfirm({ title: skipped.length + ' user(s) were skipped', message: 'They are still selected.', items: skipped.map(x => x.name + ' — ' + x.reason),
                              confirmText: 'OK', variant: 'warning' });
            }
        });
    }
    bar.addEventListener('click', e => {
        const b = e.target.closest('[data-bulk]');
        if (!b || b.classList.contains('perm-locked')) return;
        switch (b.dataset.bulk) {
            case 'select-all':   selectFiltered(true); break;
            case 'unselect-all':
            case 'cancel':       selected.clear(); refreshSel(); break;
            case 'print':        printRows(rowsToData(selectedNodes())); break;
            case 'export':       exportRows(rowsToData(selectedNodes())); break;
            default:             runBulk(b.dataset.bulk);
        }
    });

    /* ---------- Add button + ?add_user / ?edit_user / ?pw_user ---------- */
    document.getElementById('usrAddBtn').addEventListener('click', () => openForm(null));
    const qs = new URLSearchParams(location.search);
    if (qs.get('add_user')) openForm(null);
    else if (qs.get('edit_user')) openForm(qs.get('edit_user'));
    else if (qs.get('pw_user')) {
        const tr = findRow(qs.get('pw_user'));
        openPw(qs.get('pw_user'), tr ? tr.dataset.name : 'this user');
    }
    if (qs.get('add_user') || qs.get('edit_user') || qs.get('pw_user')) {
        ['add_user', 'edit_user', 'pw_user'].forEach(k => qs.delete(k));
        history.replaceState(null, '', location.pathname + '?' + qs.toString());
    }

    counts();
});
