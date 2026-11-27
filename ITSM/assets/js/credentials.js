/*
 * ============================================================================
 *  CREDENTIALS PAGE - table, filters, search, sort, password
 * ============================================================================
 *  ANO ITO : 1. DataTable (client-side): search, sort, paging
 *            2. Mga filter: category chips (marami), filter icon (may link /
 *               recovery email / remarks), ▾ ng Last Updated (kailan, sino)
 *               + chips ng naka-apply na filter sa itaas (× para alisin)
 *            3. Password: 👁 show (tatago ulit pagkalipas ng 30s), ⧉ copy.
 *               Kinukuha sa server (credential_secret) kapag pinindot lang.
 *            4. Copy ng username / link / host / recovery email
 *            5. ⋮ / right-click: Details, Open link, Copy username / password,
 *               Edit, Delete
 *            6b. Pop-up (AJAX, walang lipat ng page): click sa row = Details
 *               (‹ › / ← →), Add / Edit form, Delete; pagka-save napapalitan
 *               agad ang row sa table at ang bilang ng mga chip
 *            6. Export CSV (ang naka-filter) at Import CSV
 *
 *  GAMIT   : <script src="../assets/js/credentials.js"></script>
 *            sa dulo ng admin/inventory/includes/creds_table.php
 *
 *  DATA    : data-* ng bawat <tr class="cred-row"> (cred_row_html())
 *            index.php?ajax=credential_secret | export_credentials |
 *                           import_credentials | credential_get |
 *                           credential_save | credential_delete
 *
 *  OUTPUT  : Walang return; binabago ang table at nagpapakita ng toast.
 * ============================================================================
 */
jQuery(function ($) {
    const tableEl = document.getElementById('credentialTable');
    if (!tableEl) return;

    const COL = { id: 0, system: 1, category: 2, username: 3, password: 4, link: 5, recovery: 6, updated: 7, actions: 8, search: 9 };
    const REVEAL_MS = 30000;
    const toast = (msg, type) => { if (window.showToast) window.showToast(msg, type || 'success'); };
    const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    /* ---------- Kasalukuyang filters ---------- */
    const filters = { cats: new Set(), has: new Set(), when: '', by: '' };

    /*
     * ------------------------------------------------------------------------
     *  ANG TABLE
     * ------------------------------------------------------------------------
     */
    const table = $(tableEl).DataTable({
        pageLength: 25,
        lengthMenu: [10, 25, 50, 100, 250],
        autoWidth: false,
        order: [[COL.system, 'asc']],                 // A-Z ayon sa System
        columnDefs: [
            { targets: [COL.id, COL.search], visible: false },
            { targets: [COL.password, COL.actions], orderable: false, searchable: false },
            { targets: COL.actions, className: 'cred-act-cell' },
            { targets: COL.system, className: 'cred-sys-cell' },
            { targets: COL.password, className: 'cred-pw-cell inv-xcol' }
        ],
        dom: "<'row mb-3 align-items-center g-2'<'col-lg-5'f><'col-lg-7 inv-toolbar'>>" +
             "<'row dt-row'<'col-12'tr>>" +
             "<'row mt-2 align-items-center'<'col-md-5'i><'col-md-7'p>>",
        language: {
            search: '',
            searchPlaceholder: 'Search system, username, link...',
            emptyTable: 'No credentials yet. Click "Add Credential" to add one.',
            zeroRecords: 'No credentials match your search or filters.'
        },
        initComplete: function () {
            const slot = document.querySelector('#credentialTable_wrapper .inv-toolbar');
            const btns = document.getElementById('credToolbarButtons');
            if (slot && btns) slot.appendChild(btns);
            const label = document.querySelector('#credentialTable_wrapper .dataTables_filter label');
            const fw = document.getElementById('credFilterWrap');
            const vt = document.getElementById('credViewToggle');
            if (label && fw) label.after(fw);
            if (fw && vt) fw.after(vt);
        },
        // "[25 ▾] Showing 1 to 25 of 71 entries"
        infoCallback: function (settings, start, end, max, total) {
            const len = this.api().page.len();
            const opts = settings.aLengthMenu.filter(n => n > 0)
                .map(n => `<option value="${n}"${n === len ? ' selected' : ''}>${n}</option>`).join('');
            const select = `<select class="form-select form-select-sm inv-len-select cred-len-select" aria-label="Rows per page">${opts}</select>`;
            if (total === 0) return `${select} No entries`;
            const filtered = total !== max ? ` <span class="text-muted">(filtered from ${max})</span>` : '';
            return `${select} Showing ${start} to ${end} of ${total} credential${total === 1 ? '' : 's'}${filtered}`;
        }
    });
    $(document).on('change', '.cred-len-select', function () { table.page.len(parseInt(this.value, 10)).draw(); });

    /*
     * ------------------------------------------------------------------------
     *  FILTER NG ROW (kasama ng search ng DataTables)
     * ------------------------------------------------------------------------
     */
    /*
     *  passes(tr, skip) -> pasado ba ang row sa mga filter (maliban sa search)
     *  skip = 'when' | 'by' -> huwag isama ang filter na iyon (para sa bilang
     *  ng mga option sa ▾ ng Last Updated)
     */
    function whenOk(tr, when) {
        if (!when) return true;
        const days = parseInt(when, 10);
        const age = (Date.now() / 1000 - parseInt(tr.dataset.updated || '0', 10)) / 86400;
        return days > 0 ? age <= days : age >= -days;
    }
    function passes(tr, skip) {
        const d = tr.dataset;
        if (filters.cats.size && !filters.cats.has(d.category)) return false;
        for (const h of filters.has) {
            if (d['has' + h.charAt(0).toUpperCase() + h.slice(1)] !== '1') return false;
        }
        if (skip !== 'by' && filters.by && d.by !== filters.by) return false;
        if (skip !== 'when' && !whenOk(tr, filters.when)) return false;
        return true;
    }
    $.fn.dataTable.ext.search.push(function (settings, data, dataIndex) {
        if (settings.nTable !== tableEl) return true;
        const tr = settings.aoData[dataIndex].nTr;
        return tr ? passes(tr) : true;
    });

    /* Bilang ng bawat option ng ▾ (kasama ang ibang filter); 0 = disabled */
    function countUpdatedMenu() {
        const rows = table.rows().nodes().toArray();
        document.querySelectorAll('.cred-when').forEach(b => {
            const n = rows.filter(tr => passes(tr, 'when') && whenOk(tr, b.dataset.when)).length;
            b.querySelector('.cred-opt-n').textContent = n;
            b.disabled = n === 0 && !b.classList.contains('active');
        });
        document.querySelectorAll('.cred-by-opt').forEach(b => {
            const n = rows.filter(tr => passes(tr, 'by') && (!b.dataset.by || tr.dataset.by === b.dataset.by)).length;
            let el = b.querySelector('.cred-opt-n');
            if (!el) { el = document.createElement('span'); el.className = 'cred-opt-n'; b.appendChild(el); }
            el.textContent = n;
            b.disabled = n === 0 && !b.classList.contains('active');
        });
    }

    const WHEN_TEXT = { '30': 'Changed in the last 30 days', '90': 'Changed in the last 3 months', '180': 'Changed in the last 6 months', '-180': 'Not changed in 6+ months', '-365': 'Not changed in 1+ year' };
    const HAS_TEXT = { link: 'Has link / host', recovery: 'Has recovery email', remarks: 'Has remarks' };

    /* Chips ng naka-apply na filter (bukod sa category) + tuldok sa filter icon */
    function renderChips() {
        const box = document.getElementById('credChips');
        const chips = [];
        filters.has.forEach(h => chips.push(['has', h, HAS_TEXT[h]]));
        if (filters.when) chips.push(['when', '', WHEN_TEXT[filters.when]]);
        if (filters.by) chips.push(['by', '', 'Updated by: ' + filters.by]);
        box.innerHTML = chips.map(([k, v, text]) =>
            `<span class="cred-fchip">${esc(text)}<button type="button" class="cred-fchip-x" data-k="${k}" data-v="${esc(v)}" aria-label="Remove filter ${esc(text)}">&times;</button></span>`
        ).join('');
        document.getElementById('credFilterDot').classList.toggle('d-none', filters.has.size === 0);
    }

    function apply() {
        renderChips();
        table.draw();
    }

    /* ---------- Category chips (multi-select; walang napili = All) ---------- */
    const $chipAll = $('.cred-cat-chip[data-cat=""]');
    $(document).on('click', '.cred-cat-chip', function () {
        const cat = this.dataset.cat;
        if (cat === '') {
            filters.cats.clear();
        } else if (filters.cats.has(cat)) {
            filters.cats.delete(cat);
        } else {
            filters.cats.add(cat);
        }
        if (filters.cats.size && filters.cats.size === $('.cred-cat-chip:not(.d-none)').length - 1) filters.cats.clear();   // lahat = All
        $('.cred-cat-chip').each(function () {
            const c = this.dataset.cat;
            const on = c === '' ? filters.cats.size === 0 : filters.cats.has(c);
            this.classList.toggle('active', on);
            this.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        apply();
    });

    /* ---------- Filter icon: may link / recovery / remarks ---------- */
    $(document).on('change', '.cred-has', function () {
        this.checked ? filters.has.add(this.dataset.has) : filters.has.delete(this.dataset.has);
        apply();
    });

    /* ---------- ▾ ng Last Updated ---------- */
    function markMenu(sel, attr, value) {
        document.querySelectorAll(sel).forEach(b => b.classList.toggle('active', b.dataset[attr] === value));
    }
    function setWhen(v) { filters.when = v; markMenu('.cred-when', 'when', v); }
    function setBy(v)   { filters.by = v;   markMenu('.cred-by-opt', 'by', v); }
    /*
     * Ang ▾ ay nasa loob ng <th>, at nagso-sort ang DataTables kapag na-click
     * ang <th>. Kaya naka-capture ang listener (nauuna sa sort): dito na
     * binubuksan ang menu at pinipili ang option. strategy "fixed" = hindi
     * natatakpan ng .table-responsive.
     */
    const dd = btn => bootstrap.Dropdown.getOrCreateInstance(btn, { popperConfig: { strategy: 'fixed' } });
    document.addEventListener('click', function (e) {
        const sw = e.target.closest('#credentialTable thead .inv-col-switch');
        if (sw) {
            e.stopPropagation();
            const toggle = sw.querySelector('.inv-col-toggle');
            const when = e.target.closest('.cred-when');
            const by = e.target.closest('.cred-by-opt');
            if (e.target.closest('.inv-col-toggle')) { e.preventDefault(); countUpdatedMenu(); dd(toggle).toggle(); return; }
            if (when) setWhen(when.dataset.when);
            if (by) setBy(by.dataset.by);
            if ((when && when.disabled) || (by && by.disabled)) return;
            if (when || by) { dd(toggle).hide(); apply(); }
            return;
        }
        // ⋮ ng row: gawin muna ang dropdown na "fixed" bago ito buksan ng Bootstrap
        const more = e.target.closest('#credentialTable .cred-more');
        if (more) dd(more);
    }, true);

    // Nakatatak ang header kapag may filter
    function markHeader() {
        const th = tableEl.querySelector('thead .inv-col-switch .inv-col-toggle');
        if (th) th.classList.toggle('cred-th-filtered', !!(filters.when || filters.by));
    }

    /* ---------- × sa chip at "Clear all filters" ---------- */
    $(document).on('click', '.cred-fchip-x', function () {
        const k = this.dataset.k;
        if (k === 'has') {
            filters.has.delete(this.dataset.v);
            const box = document.querySelector('.cred-has[data-has="' + this.dataset.v + '"]');
            if (box) box.checked = false;
        }
        if (k === 'when') setWhen('');
        if (k === 'by') setBy('');
        apply();
    });
    $(document).on('click', '.cred-clear-all', function () {
        filters.has.clear();
        document.querySelectorAll('.cred-has').forEach(b => { b.checked = false; });
        setWhen(''); setBy('');
        $chipAll.trigger('click');          // category = All + apply()
        table.search('');
        const input = document.querySelector('#credentialTable_wrapper .dataTables_filter input');
        if (input) input.value = '';
        apply();
    });
    table.on('draw', markHeader);

    /*
     * ------------------------------------------------------------------------
     *  COPY (may fallback para sa http / lumang browser)
     * ------------------------------------------------------------------------
     */
    function copyText(text) {
        // execCommand muna: gumagana kahit hindi https (ito ang gamit ng dating page)
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.cssText = 'position:fixed;top:-1000px;left:-1000px;opacity:0';
        document.body.appendChild(ta);
        ta.select();
        ta.setSelectionRange(0, text.length);
        let ok = false;
        try { ok = document.execCommand('copy'); } catch (err) { ok = false; }
        ta.remove();
        if (ok) return Promise.resolve();
        if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text);
        return Promise.reject(new Error('copy failed'));
    }
    function flashCopied(btn) {
        const i = btn.querySelector('i');
        if (!i) return;
        i.className = 'bi bi-check2';
        btn.classList.add('is-done');
        setTimeout(() => { i.className = 'bi bi-copy'; btn.classList.remove('is-done'); }, 1500);
    }

    $(tableEl).on('click', '.cred-copy-text', function (e) {
        e.stopPropagation();
        const btn = this;
        copyText(btn.dataset.copy || '')
            .then(() => { flashCopied(btn); toast((btn.dataset.what || 'Text') + ' copied.'); })
            .catch(() => toast('Could not copy. Select the text and press Ctrl+C.', 'warning'));
    });

    /*
     * ------------------------------------------------------------------------
     *  PASSWORD: kunin sa server (credential_secret)
     * ------------------------------------------------------------------------
     *  DATA   : { b64 } = base64 ng eksaktong bytes ng password -> UTF-8
     *  OUTPUT : Promise<string>
     * ------------------------------------------------------------------------
     */
    function fetchSecret(id, purpose) {
        return fetch('index.php?ajax=credential_secret&id=' + encodeURIComponent(id) + '&purpose=' + purpose,
                     { credentials: 'same-origin', cache: 'no-store' })
            .then(r => r.json().catch(() => ({})).then(j => {
                if (!r.ok || !j.success) throw new Error(j.message || 'Could not get the password. Please try again.');
                const bin = atob(j.b64 || '');
                const bytes = Uint8Array.from(bin, c => c.charCodeAt(0));
                return new TextDecoder('utf-8').decode(bytes);
            }));
    }

    const hideTimers = new Map();
    function hidePw(tr) {
        const box = tr.querySelector('.cred-pw');
        if (!box) return;
        box.querySelector('.cred-pw-value').textContent = '••••••••';
        box.classList.remove('is-shown');
        const b = box.querySelector('.cred-reveal');
        b.querySelector('i').className = 'bi bi-eye';
        b.title = 'Show password';
        b.setAttribute('aria-label', 'Show password');
        clearTimeout(hideTimers.get(tr));
        hideTimers.delete(tr);
    }

    $(tableEl).on('click', '.cred-reveal', function (e) {
        e.stopPropagation();
        const btn = this;
        const tr = btn.closest('tr');
        const box = tr.querySelector('.cred-pw');
        if (box.classList.contains('is-shown')) { hidePw(tr); return; }
        btn.disabled = true;
        fetchSecret(tr.dataset.id, 'view').then(pw => {
            box.querySelector('.cred-pw-value').textContent = pw;
            box.classList.add('is-shown');
            btn.querySelector('i').className = 'bi bi-eye-slash';
            btn.title = 'Hide password';
            btn.setAttribute('aria-label', 'Hide password');
            hideTimers.set(tr, setTimeout(() => hidePw(tr), REVEAL_MS));   // kusang tatago
        }).catch(err => toast(err.message, 'danger'))
          .finally(() => { btn.disabled = false; });
    });

    function copyPassword(tr, btn) {
        fetchSecret(tr.dataset.id, 'copy')
            .then(pw => copyText(pw))
            .then(() => { if (btn) flashCopied(btn); toast('Password of "' + (tr.dataset.system || '') + '" copied.'); })
            .catch(err => toast(err && err.message && err.message !== 'copy failed' ? err.message
                : 'Could not copy. Click 👁 to show the password, then copy it.', 'warning'));
    }
    $(tableEl).on('click', '.cred-copy-pw', function (e) {
        e.stopPropagation();
        copyPassword(this.closest('tr'), this);
    });

    /*
     * ------------------------------------------------------------------------
     *  ⋮ MENU + RIGHT-CLICK
     * ------------------------------------------------------------------------
     */
    $(tableEl).on('click', '.cred-act-copy-user', function () {
        copyText(this.dataset.copy || '')
            .then(() => toast('Username copied.'))
            .catch(() => toast('Could not copy. Switch to Expand view and copy it there.', 'warning'));
    });
    $(tableEl).on('click', '.cred-act-copy-pw', function () {
        const tr = this.closest('tr');
        copyPassword(tr, tr.querySelector('.cred-copy-pw'));
    });

    $(tableEl).on('click', '.cred-act-view', function () { openDetails(this.closest('tr').dataset.id); });
    $(tableEl).on('click', '.cred-act-edit', function () { openForm(this.closest('tr').dataset.id); });
    $(tableEl).on('click', '.cred-act-delete', function () {
        const tr = this.closest('tr');
        deleteCred(tr.dataset.id, tr.dataset.system);
    });

    // Right-click sa row = buksan ang ⋮ menu nito (hindi sa link / text na kinokopya)
    $(tableEl).on('contextmenu', 'tbody tr.cred-row', function (e) {
        if (e.target.closest('a, input, .cred-pw.is-shown')) return;
        const btn = this.querySelector('.cred-more');
        if (!btn || !window.bootstrap) return;
        e.preventDefault();
        dd(btn).show();
    });

    // Click sa row = Details pop-up (hindi kapag button / link / may pinipiling text)
    $(tableEl).on('click', 'tbody tr.cred-row', function (e) {
        if (e.target.closest('a, button, input, .dropdown-menu, .cred-pw.is-shown')) return;
        const sel = window.getSelection && window.getSelection();
        if (sel && String(sel).trim() !== '' && this.contains(sel.anchorNode)) return;
        openDetails(this.dataset.id);
    });

    /*
     * ------------------------------------------------------------------------
     *  MGA ROW: palitan / alisin pagka-save o pagka-delete (walang reload)
     * ------------------------------------------------------------------------
     */
    function findRow(id) {
        return table.rows().nodes().toArray().find(tr => tr.dataset.id === String(id)) || null;
    }
    function upsertRow(html) {
        const tmp = document.createElement('tbody');
        tmp.innerHTML = html.trim();
        const tr = tmp.firstElementChild;
        if (!tr) return;
        const old = findRow(tr.dataset.id);
        if (old) table.row(old).remove();
        table.row.add(tr).draw(false);
        tr.classList.add('inv-row-new');
        setTimeout(() => tr.classList.remove('inv-row-new'), 2600);
        addUpdater(tr.dataset.by);
        recountChips();
    }
    function removeRow(id) {
        const tr = findRow(id);
        if (tr) table.row(tr).remove().draw(false);
        recountChips();
    }
    /* Bilang ng bawat category chip (nakatago ang walang laman) */
    function recountChips() {
        const count = {};
        let all = 0;
        table.rows().nodes().toArray().forEach(tr => { count[tr.dataset.category] = (count[tr.dataset.category] || 0) + 1; all++; });
        document.querySelectorAll('.cred-cat-chip').forEach(chip => {
            const n = chip.dataset.cat === '' ? all : (count[chip.dataset.cat] || 0);
            chip.querySelector('.cred-chip-count').textContent = n;
            if (chip.dataset.cat !== '') chip.classList.toggle('d-none', n === 0 && !filters.cats.has(chip.dataset.cat));
        });
    }
    /* Bagong pangalan sa "Updated by" ng ▾ */
    function addUpdater(name) {
        if (!name || [...document.querySelectorAll('.cred-by-opt')].some(b => b.dataset.by === name)) return;
        const menu = document.querySelector('.cred-upd-menu');
        const li = document.createElement('li');
        li.innerHTML = '<button type="button" class="dropdown-item cred-by-opt" data-by="' + esc(name) + '">' + esc(name) + '</button>';
        menu.appendChild(li);
    }

    /*
     * ------------------------------------------------------------------------
     *  DELETE (AJAX; admin)
     * ------------------------------------------------------------------------
     */
    function post(ajax, data) {
        const fd = data instanceof FormData ? data : Object.entries(data).reduce((f, [k, v]) => (f.append(k, v), f), new FormData());
        return fetch('index.php?ajax=' + ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(r => r.json().catch(() => ({ message: 'Unexpected reply from the server. Please try again.' }))
                .then(j => ({ ok: r.ok && !!j.success, status: r.status, data: j })));
    }
    function deleteCred(id, system) {
        let msg = '';
        itsmConfirm({
            title: 'Delete credential?',
            message: 'This permanently removes the account and its password. This cannot be undone.',
            items: [system || ('Credential #' + id)],
            confirmText: 'Delete',
            variant: 'danger',
            onConfirm: () => post('credential_delete', { id }).then(res => {
                if (!res.ok && res.status !== 404) throw new Error(res.data.message || 'Could not delete. Please try again.');
                msg = res.data.message || 'Credential deleted.';
            })
        }).then(ok => {
            if (!ok) return;
            removeRow(id);
            if (cm.id === String(id)) modal.hide();
            toast(msg);
        });
    }

    /*
     * ========================================================================
     *  POP-UP: Details + Add / Edit  (#credModal, credential_modal.php)
     * ========================================================================
     *  DATA   : credential_get (detalye), credential_secret (password),
     *           credential_save, credential_delete
     *  OUTPUT : cm = { id, cred, mode } ; binabago ang table pagka-save
     * ========================================================================
     */
    const modalEl = document.getElementById('credModal');
    const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    const form = document.getElementById('credForm');
    const $m = sel => modalEl.querySelector(sel);
    const cm = { id: '', cred: null, mode: 'view', dirty: false, allowClose: false, timer: null, reqNo: 0 };

    function setMode(mode) {
        cm.mode = mode;
        modalEl.dataset.mode = mode;
    }
    function setHead(title, sub, icon, tone) {
        $m('#credMTitle').textContent = title;
        $m('#credMSub').textContent = sub || '';
        const av = $m('#credMAvatar');
        av.className = 'cred-m-avatar cred-tone-' + (tone || 'gray');
        av.innerHTML = '<i class="bi ' + (icon || 'bi-key') + '"></i>';
    }

    /* ---------- ‹ › : ang mga row na nakikita (filter + sort ng table) ---------- */
    function navIds() {
        return table.rows({ search: 'applied', order: 'applied' }).nodes().toArray().map(tr => tr.dataset.id);
    }
    function updateNav() {
        const ids = navIds();
        const i = ids.indexOf(cm.id);
        $m('#credPrevBtn').disabled = i <= 0;
        $m('#credNextBtn').disabled = i < 0 || i >= ids.length - 1;
        $m('#credNavCounter').textContent = i >= 0 ? (i + 1) + ' / ' + ids.length : '';
    }
    function go(step) {
        if (cm.mode !== 'view') return;
        const ids = navIds();
        const i = ids.indexOf(cm.id);
        const next = ids[i + step];
        if (i < 0 || next === undefined) return;
        // Lumipat din ng page ang table para makita ang row
        const pos = table.rows({ search: 'applied', order: 'applied' }).nodes().toArray().findIndex(tr => tr.dataset.id === next);
        const len = table.page.len();
        if (len > 0 && Math.floor(pos / len) !== table.page()) table.page(Math.floor(pos / len)).draw('page');
        openDetails(next);
    }
    $m('#credPrevBtn').addEventListener('click', () => go(-1));
    $m('#credNextBtn').addEventListener('click', () => go(1));
    document.addEventListener('keydown', e => {
        if (!modalEl.classList.contains('show') || cm.mode !== 'view') return;
        if (document.querySelector('.modal.show:not(#credModal)')) return;     // may confirm pop-up
        if (e.key === 'ArrowLeft') { e.preventDefault(); go(-1); }
        if (e.key === 'ArrowRight') { e.preventDefault(); go(1); }
    });

    /* ---------- Password sa Details ---------- */
    function hideModalPw() {
        clearTimeout(cm.timer);
        const box = $m('.cred-m-pw');
        box.classList.remove('is-shown');
        $m('.cred-m-pw-value').textContent = '••••••••';
        const b = $m('.cred-m-reveal');
        b.querySelector('i').className = 'bi bi-eye';
        b.title = 'Show password';
        b.setAttribute('aria-label', 'Show password');
    }
    $m('.cred-m-reveal').addEventListener('click', function () {
        if ($m('.cred-m-pw').classList.contains('is-shown')) { hideModalPw(); return; }
        const id = cm.id;
        this.disabled = true;
        fetchSecret(id, 'view').then(pw => {
            if (cm.id !== id) return;
            $m('.cred-m-pw-value').textContent = pw;
            $m('.cred-m-pw').classList.add('is-shown');
            this.querySelector('i').className = 'bi bi-eye-slash';
            this.title = 'Hide password';
            this.setAttribute('aria-label', 'Hide password');
            cm.timer = setTimeout(hideModalPw, REVEAL_MS);
        }).catch(err => toast(err.message, 'danger'))
          .finally(() => { this.disabled = false; });
    });
    $m('.cred-m-copy-pw').addEventListener('click', function () {
        const btn = this;
        fetchSecret(cm.id, 'copy')
            .then(pw => copyText(pw))
            .then(() => { flashCopied(btn); toast('Password copied.'); })
            .catch(err => toast(err && err.message && err.message !== 'copy failed' ? err.message
                : 'Could not copy. Click 👁 to show the password, then copy it.', 'warning'));
    });
    modalEl.querySelectorAll('.cred-m-copy').forEach(btn => btn.addEventListener('click', function () {
        const c = cm.cred || {};
        const f = btn.dataset.copyField;
        const value = f === 'url_link' ? (c.link_href || c.link_text || '') : (c[f] || '');
        copyText(value).then(() => { flashCopied(btn); toast(btn.title.replace('Copy ', '').replace(/^./, ch => ch.toUpperCase()) + ' copied.'); })
            .catch(() => toast('Could not copy. Select the text and press Ctrl+C.', 'warning'));
    }));

    /* ---------- Punan ang Details ---------- */
    function fillDetails(c) {
        cm.cred = c;
        setHead(c.system, c.category_label + (c.description ? ' · ' + c.description : ''), c.category_icon, c.category_tone);
        const set = (key, html, empty) => {
            const el = $m('[data-v="' + key + '"]');
            el.innerHTML = empty ? '<span class="cred-none">—</span>' : html;
        };
        set('username', esc(c.username), !c.username);
        set('recovery_email', esc(c.recovery_email), !c.recovery_email);
        set('description', esc(c.description), !c.description);
        set('remarks', esc(c.remarks), !c.remarks);
        set('link', c.link_href
            ? '<a href="' + esc(c.link_href) + '" target="_blank" rel="noopener noreferrer" class="cred-link"><i class="bi bi-box-arrow-up-right"></i>' + esc(c.link_href) + '</a>'
            : '<span class="cred-mono">' + esc(c.link_text) + '</span>', !c.link_text);
        $m('[data-v="updated"]').textContent = c.updated || '—';
        $m('[data-v="updated_by"]').textContent = c.updated_by || 'Unknown';
        $m('[data-v="created"]').textContent = c.created || '—';
        // Copy buttons: wala kapag walang laman
        modalEl.querySelectorAll('.cred-m-copy').forEach(b => {
            const f = b.dataset.copyField;
            b.classList.toggle('d-none', !(f === 'url_link' ? c.link_text : c[f]));
        });
        hideModalPw();
        $m('.cred-m-pw').classList.toggle('cred-m-nopw', !c.has_password);
        if (!c.has_password) $m('.cred-m-pw-value').innerHTML = '<span class="cred-none">—</span>';
        const open = $m('#credMOpen');
        open.classList.toggle('d-none', !c.link_href);
        open.href = c.link_href || '#';
    }

    function openDetails(id) {
        id = String(id);
        cm.id = id;
        cm.dirty = false;
        setMode('view');
        const no = ++cm.reqNo;
        const tr = findRow(id);
        setHead(tr ? tr.dataset.system : 'Credential', '', 'bi-key', 'gray');
        $m('#credMLoading').classList.remove('d-none');
        $m('#credMView').classList.add('d-none');
        updateNav();
        if (!modalEl.classList.contains('show')) { cm.allowClose = false; modal.show(); }
        fetch('index.php?ajax=credential_get&id=' + encodeURIComponent(id), { credentials: 'same-origin', cache: 'no-store' })
            .then(r => r.json().catch(() => ({})).then(j => {
                if (!r.ok || !j.success) throw Object.assign(new Error(j.message || 'Could not load the credential.'), { status: r.status });
                return j;
            }))
            .then(j => {
                if (no !== cm.reqNo) return;                       // may mas bagong click na
                fillDetails(j.cred);
                $m('#credMLoading').classList.add('d-none');
                $m('#credMView').classList.remove('d-none');
            })
            .catch(err => {
                if (no !== cm.reqNo) return;
                toast(err.message, 'danger');
                if (err.status === 404) removeRow(id);
                modal.hide();
            });
    }

    /* ---------- Add / Edit form ---------- */
    function clearErrors() {
        form.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));
        form.querySelectorAll('[data-err]').forEach(el => { el.textContent = ''; });
    }
    function showErrors(errors) {
        let first = null;
        Object.entries(errors || {}).forEach(([name, text]) => {
            const input = form.elements[name];
            const fb = form.querySelector('[data-err="' + name + '"]');
            if (input) { input.classList.add('is-invalid'); first = first || input; }
            if (fb) fb.textContent = text;
        });
        if (first) first.focus();
    }
    function setPwVisible(show) {
        const input = form.elements.password;
        const btn = document.getElementById('credFPwToggle');
        input.type = show ? 'text' : 'password';
        btn.querySelector('i').className = 'bi ' + (show ? 'bi-eye-slash' : 'bi-eye');
        btn.title = show ? 'Hide password' : 'Show password';
        btn.setAttribute('aria-label', btn.title);
    }
    document.getElementById('credFPwToggle').addEventListener('click', () => setPwVisible(form.elements.password.type === 'password'));

    function openForm(id) {
        id = id ? String(id) : '';
        form.reset();
        clearErrors();
        setPwVisible(false);
        form.elements.cred_id.value = id;
        cm.dirty = false;
        if (!id) {
            cm.id = '';
            cm.cred = null;
            // Kapag isang category lang ang naka-filter, iyon ang default
            if (filters.cats.size === 1) {
                const only = [...filters.cats][0];
                if ([...form.elements.category.options].some(o => o.value === only)) form.elements.category.value = only;
            }
            setHead('Add Credential', 'Fill in the account details. Fields with * are required.', 'bi-plus-lg', 'navy');
            setMode('form');
            if (!modalEl.classList.contains('show')) { cm.allowClose = false; modal.show(); }
            setTimeout(() => form.elements.system.focus(), 300);
            return;
        }
        // Edit: kunin ang detalye at password
        const no = ++cm.reqNo;
        cm.id = id;
        Promise.all([
            fetch('index.php?ajax=credential_get&id=' + encodeURIComponent(id), { credentials: 'same-origin', cache: 'no-store' })
                .then(r => r.json().catch(() => ({})).then(j => { if (!r.ok || !j.success) throw new Error(j.message || 'Could not load the credential.'); return j.cred; })),
            fetchSecret(id, 'view').catch(() => '')
        ]).then(([c, pw]) => {
            if (no !== cm.reqNo) return;
            cm.cred = c;
            form.elements.system.value = c.system;
            form.elements.category.value = c.category || '';
            form.elements.description.value = c.description;
            form.elements.username.value = c.username;
            form.elements.password.value = pw;
            form.elements.url_link.value = c.url_link;
            form.elements.recovery_email.value = c.recovery_email;
            form.elements.remarks.value = c.remarks;
            setHead('Edit Credential', c.system, c.category_icon, c.category_tone);
            setMode('form');
            cm.dirty = false;
            if (!modalEl.classList.contains('show')) { cm.allowClose = false; modal.show(); }
            setTimeout(() => form.elements.system.focus(), 300);
        }).catch(err => toast(err.message, 'danger'));
    }
    form.addEventListener('input', () => { cm.dirty = true; });
    form.addEventListener('change', () => { cm.dirty = true; });

    function confirmDiscard() {
        if (cm.mode !== 'form' || !cm.dirty) return Promise.resolve(true);
        return itsmConfirm({
            title: 'Discard changes?',
            message: 'The changes you made in this form will not be saved.',
            confirmText: 'Discard',
            variant: 'warning'
        });
    }
    document.getElementById('credFCancel').addEventListener('click', () => {
        confirmDiscard().then(ok => {
            if (!ok) return;
            cm.dirty = false;
            if (cm.id && cm.cred) { setMode('view'); fillDetails(cm.cred); $m('#credMView').classList.remove('d-none'); updateNav(); }
            else modal.hide();
        });
    });
    // Isara (X / Esc / labas) habang may binago sa form -> magtanong muna
    modalEl.addEventListener('hide.bs.modal', e => {
        if (cm.allowClose || cm.mode !== 'form' || !cm.dirty) return;
        e.preventDefault();
        confirmDiscard().then(ok => { if (ok) { cm.allowClose = true; cm.dirty = false; modal.hide(); } });
    });
    modalEl.addEventListener('hidden.bs.modal', () => {
        hideModalPw();
        setPwVisible(false);
        form.elements.password.value = '';                    // walang password na naiiwan sa page
        cm.allowClose = false;
        cm.dirty = false;
        cm.reqNo++;
    });

    if (window.CRED_IS_ADMIN) {
        $m('#credMEdit').addEventListener('click', () => openForm(cm.id));
        $m('#credMDelete').addEventListener('click', () => deleteCred(cm.id, cm.cred ? cm.cred.system : ''));
    }
    document.getElementById('credAddBtn').addEventListener('click', () => openForm(''));

    /* ---------- Save ---------- */
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        clearErrors();
        const errors = {};
        if (!form.elements.system.value.trim()) errors.system = 'Enter the system name.';
        if (!form.elements.username.value.trim()) errors.username = 'Enter the username.';
        if (form.elements.password.value === '') errors.password = 'Enter the password.';
        if (Object.keys(errors).length) { showErrors(errors); return; }

        const btn = document.getElementById('credFSave');
        const spin = btn.querySelector('.spinner-border');
        btn.disabled = true;
        spin.classList.remove('d-none');
        post('credential_save', new FormData(form)).then(res => {
            if (!res.ok) {
                if (res.data.errors) showErrors(res.data.errors);
                toast(res.data.message || 'Could not save. Please try again.', res.status === 422 ? 'warning' : 'danger');
                return;
            }
            if (res.data.row) upsertRow(res.data.row);
            toast(res.data.message || 'Saved.');
            cm.dirty = false;
            form.elements.password.value = '';
            openDetails(res.data.id);                            // ipakita ang na-save
        }).catch(() => toast('Could not connect. Please check your internet and try again.', 'danger'))
          .finally(() => { btn.disabled = false; spin.classList.add('d-none'); });
    });

    /* ---------- Bukas agad: ?add_cred=1 / ?edit_cred=5 (mula sa lumang link) ---------- */
    (function () {
        const q = new URLSearchParams(location.search);
        const editId = q.get('edit_cred');
        if (q.get('add_cred')) openForm('');
        else if (editId) (window.CRED_IS_ADMIN ? openForm : openDetails)(editId);
        if (q.has('add_cred') || q.has('edit_cred')) {
            q.delete('add_cred'); q.delete('edit_cred');
            history.replaceState(null, '', location.pathname + '?' + q.toString());
        }
    })();

    /*
     * ------------------------------------------------------------------------
     *  EXPORT (naka-filter) + IMPORT
     * ------------------------------------------------------------------------
     */
    document.getElementById('credExportBtn').addEventListener('click', function () {
        const all = table.rows().count();
        const nodes = table.rows({ search: 'applied' }).nodes().toArray();
        if (!nodes.length) { toast('Nothing to export. Clear the filters first.', 'warning'); return; }
        const ids = nodes.length === all ? '' : nodes.map(tr => tr.dataset.id).join(',');
        itsmConfirm({
            title: 'Export credentials?',
            message: 'The CSV file will contain ' + nodes.length + ' credential' + (nodes.length === 1 ? '' : 's')
                   + (ids ? ' (the ones shown with your filters)' : '') + ', including their passwords in plain text. Keep the file safe and delete it when done.',
            confirmText: 'Export',
            variant: 'warning'
        }).then(ok => {
            if (ok) window.location.href = 'index.php?ajax=export_credentials' + (ids ? '&ids=' + ids : '');
        });
    });

    const fileInput = document.getElementById('credImportFile');
    document.getElementById('credImportBtn').addEventListener('click', () => fileInput.click());
    fileInput.addEventListener('change', function () {
        const file = this.files[0];
        this.value = '';
        if (!file) return;
        itsmConfirm({
            title: 'Import credentials?',
            message: 'Every row of "' + file.name + '" will be added as a new credential. Use the same columns as Export CSV.',
            confirmText: 'Import',
            variant: 'primary',
            onConfirm: () => {
                const fd = new FormData();
                fd.append('excel', file);
                return fetch('index.php?ajax=import_credentials', { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(r => r.json().catch(() => ({})).then(j => {
                        if (!r.ok || !j.success) throw new Error(j.message || 'Import failed. Please try again.');
                        return j;
                    }))
                    .then(j => { window.location.href = '?page=inventory/credentials&msg=' + encodeURIComponent(j.message); });
            }
        });
    });

    renderChips();
});
