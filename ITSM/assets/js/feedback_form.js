/*
 * ============================================================================
 *  FEEDBACK - SEND POP-UP + mga gamit ng parehong page (user at admin)
 * ============================================================================
 *  ANO ITO : window.FBX = api(), esc(), list() (table na standard), shot(), ask().
 *            Send / Create pop-up: validation, screenshot (pili, drop, paste), AJAX.
 *  GAMIT   : <script src="../assets/js/feedback_form.js"></script>  bago ang feedback.js / feedback_admin.js
 *  DATA    : window.FB ; ?ajax=feedback ; sessionStorage fbFrom (sidebar.js)
 *  OUTPUT  : event "fb:sent" { id } pagka-save
 * ============================================================================
 */
(function () {
    const form = document.getElementById('fbForm');
    if (!form) return;
    const $ = id => document.getElementById(id), esc = v => { const d = document.createElement('div'); d.textContent = v == null ? '' : String(v); return d.innerHTML; };
    const toast = (m, t) => window.showToast && showToast(m, t);
    function api(action, data) {
        const b = data instanceof FormData ? data : new URLSearchParams(Object.assign({ t: Date.now() }, data));
        b.append('action', action);
        return fetch('index.php?ajax=feedback', { method: 'POST', body: b, credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(async r => { let d; try { d = JSON.parse(await r.text()); } catch (_) { throw new Error('Your session may have expired. Please reload the page.'); } if (!d.success) { const e = new Error(d.message || 'Something went wrong.'); e.errors = d.errors || {}; throw e; } return d; });
    }
    /* Tanong bago gumawa (standard na pop-up ng system) */
    const ask = o => window.itsmConfirm ? itsmConfirm(o) : Promise.resolve(confirm(o.title));
    const shot = f => `<a href="${esc(f.url)}" target="_blank" rel="noopener" title="${esc(f.name)}">${f.image ? `<img src="${esc(f.url)}" alt="${esc(f.name)}" loading="lazy">` : `<i class="bi bi-file-earmark-pdf"></i>${esc(f.name)}`}</a>`;
    const field = (l, v) => `<div class="lmr-field"><label>${esc(l)}</label><p style="white-space: pre-wrap">${esc(v)}</p></div>`;
    const pill = (t, l) => l ? `<span class="lmr-status lmr-tone-${esc(t)}">${esc(l)}</span>` : '<span class="text-muted">—</span>';
    /* Table na kapareho ng ibang list page: [search][filter] ... [button], [25 v] Showing */
    function list(columns, placeholder, empty) {
        const el = $('requestsTable');
        const table = jQuery(el).DataTable({
            data: [], columns, rowId: x => 'fb' + x.id, pageLength: 25, lengthMenu: [10, 25, 50, 100], order: [[0, 'desc']], autoWidth: false,
            createdRow: (tr, x) => { tr.dataset.fbId = x.id; tr.tabIndex = 0; },
            dom: "<'row mb-3 align-items-center g-2'<'col-lg-6'f><'col-lg-6 inv-toolbar'>><'row dt-row'<'col-12'tr>><'row mt-2 align-items-center'<'col-md-5'i><'col-md-7'p>>",
            language: { search: '', searchPlaceholder: placeholder, emptyTable: empty, zeroRecords: 'Nothing matches your search or filter.' },
            initComplete: function () {
                const w = $('requestsTable_wrapper'), lbl = w.querySelector('.dataTables_filter label');
                w.querySelector('.inv-toolbar').appendChild($('fbToolbar'));
                lbl.after($('fbFilterDropdown'));
            },
            infoCallback: function (s, start, end, max, total) {
                const len = this.api().page.len(), sel = `<select class="form-select form-select-sm inv-len-select" aria-label="Rows per page">${s.aLengthMenu.map(n => `<option value="${n}"${n === len ? ' selected' : ''}>${n}</option>`).join('')}</select>`;
                return total ? `${sel} Showing ${start} to ${end} of ${total} entries` : `${sel} No entries`;
            }
        });
        jQuery('#requestsTable_wrapper').on('change', '.inv-len-select', function () { table.page.len(+this.value).draw(); });
        return table;
    }
    /* Filter (v): tawagin ang apply(values) */
    function filter(apply, defaults) {
        const f = $('fbFilterForm'), hide = () => bootstrap.Dropdown.getOrCreateInstance($('fbFilterBtn')).hide();
        const get = () => Object.fromEntries(new FormData(f));
        const run = () => { const v = get(); document.querySelector('#fbFilterBtn .inv-filter-dot').classList.toggle('d-none', !Object.keys(v).some(k => v[k] !== (defaults[k] || ''))); apply(v); };
        f.addEventListener('submit', e => { e.preventDefault(); run(); hide(); });
        document.querySelector('[data-fb-reset]').addEventListener('click', e => { e.preventDefault(); f.reset(); run(); });
        document.querySelector('[data-fb-close]').addEventListener('click', hide);
        return { get, reset: () => { f.reset(); run(); } };
    }
    /* Details: < > at arrow keys, ayon sa ayos ng table ngayon */
    function nav(modalEl, table, current, go) {
        const ids = () => table.rows({ search: 'applied', order: 'applied' }).data().toArray().map(x => x.id);
        function paint() {
            const l = ids(), i = l.indexOf(current());
            modalEl.querySelector('[data-fb-counter]').textContent = i >= 0 ? (i + 1) + ' / ' + l.length : '';
            modalEl.querySelector('[data-fb-step="-1"]').disabled = i <= 0;
            modalEl.querySelector('[data-fb-step="1"]').disabled = i < 0 || i >= l.length - 1;
        }
        const step = d => { const l = ids(), i = l.indexOf(current()); if (i >= 0 && l[i + d] !== undefined) go(l[i + d]); };
        modalEl.querySelectorAll('[data-fb-step]').forEach(b => b.addEventListener('click', () => step(+b.dataset.fbStep)));
        document.addEventListener('keydown', e => {
            if (!modalEl.classList.contains('show') || document.querySelectorAll('.modal.show').length > 1 || (e.target.closest && e.target.closest('input, textarea, select'))) return;
            if (e.key === 'ArrowLeft') { e.preventDefault(); step(-1); }
            if (e.key === 'ArrowRight') { e.preventDefault(); step(1); }
        });
        return paint;
    }
    /* ?open=ID sa URL, o notification habang nasa page na ito */
    function links(open, load) {
        const q = new URLSearchParams(location.search), id = q.get('open'), create = q.get('create');
        if (id || create) {
            q.delete('open'); q.delete('create');
            history.replaceState(history.state, '', location.pathname + '?' + q.toString().replace(/%2F/gi, '/'));
            if (id) open(id); else modal.show();
        }
        document.addEventListener('itsm:open-link', e => {
            let u; try { u = new URL(e.detail.url, location.href).searchParams; } catch (_) { return; }
            if (itsmPageOf(e.detail.url) !== 'feedback' || !u.get('open') || !form.isConnected) return;
            e.preventDefault();
            load();
            open(u.get('open'));
        });
    }

    /* ---------- SEND POP-UP ---------- */
    const modalEl = $('fbFormModal'), modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    const TXT = FB.dev ? {
        bug: ['e.g. Print button throws an error', 'Description', 'Steps to reproduce and what happens.'], enhancement: ['e.g. Add a date filter', 'Description', 'What should change and why.'],
        ux: ['e.g. Cancel action is hard to find', 'Description', 'What is unclear and where.'], question: ['e.g. How is the SLA computed?', 'Question', 'What do you need to know?']
    } : {
        bug: ['e.g. The Print button does nothing', 'What happened?', 'Tell us what you clicked and what you saw.'], enhancement: ['e.g. Add a date filter to my tickets', 'What is your idea?', 'What would you like, and how would it help you?'],
        ux: ['e.g. I could not find where to cancel', 'What is confusing?', 'Tell us what you were looking for.'], question: ['e.g. How do I change the requestor?', 'What is your question?', 'Ask anything about using this system.']
    };
    const AREA = { 'announcement/announcements': 'Announcements', 'ticket/all_tickets': 'Tickets', 'ticket/requests': 'IT LMR', 'ticket/purch_lmr': 'Purchasing LMR', 'transaction/transactions': 'Issued Assets', 'help/center': 'Help Center', dashboard: 'Dashboard', 'inventory/all_assets': 'Inventory', 'inventory/credentials': 'Credentials', logs: 'Logs', settings: 'Settings' };
    let files = [], from = {}, busy = false, sure = false;
    const type = () => (form.querySelector('[name=type]:checked') || {}).value || '';
    function pick() {
        const t = type() || 'bug', x = TXT[t];
        $('fbTitle').placeholder = x[0]; $('fbDetailsL').textContent = x[1]; $('fbDetails').placeholder = x[2];
        form.querySelectorAll('[data-for]').forEach(d => { d.hidden = type() !== d.dataset.for; });
    }
    modalEl.addEventListener('show.bs.modal', () => {
        try { from = JSON.parse(sessionStorage.getItem('fbFrom') || '{}') || {}; } catch (_) { from = {}; }
        const a = AREA[from.page];
        if (!$('fbArea').value && a && [...$('fbArea').options].some(o => o.text === a)) $('fbArea').value = a;
        pick();
    });
    const dirty = () => !!(type() || $('fbTitle').value.trim() || $('fbDetails').value.trim() || files.length);
    modalEl.addEventListener('hide.bs.modal', e => {
        if (busy) { e.preventDefault(); return; }
        if (sure || !dirty()) return;
        e.preventDefault();
        ask({ title: 'Discard what you typed?', message: 'It has not been sent yet.', confirmText: 'Discard', variant: 'warning' }).then(ok => { if (ok) { sure = true; modal.hide(); } });
    });
    modalEl.addEventListener('hidden.bs.modal', () => { sure = false; form.reset(); files.forEach(f => f.url && URL.revokeObjectURL(f.url)); files = []; drawFiles(); showErrors({}); });
    form.addEventListener('click', e => { if (e.target.closest('[data-fb-ticket]')) { sure = true; modal.hide(); } });
    form.addEventListener('change', e => { if (e.target.name === 'type') pick(); clearErr(e); });
    form.addEventListener('input', clearErr);
    function clearErr(e) { const f = e.target.closest('.fb-f'); if (!f) return; f.classList.remove('is-invalid'); const x = f.querySelector('[data-err]'); if (x) x.textContent = ''; }
    function showErrors(errs) {
        let first = null;
        form.querySelectorAll('[data-err]').forEach(x => {
            const m = errs[x.dataset.err] || '', f = x.closest('.fb-f');
            x.textContent = m;
            f.classList.toggle('is-invalid', !!m);
            if (m && !first) first = f.querySelector('input:not([type=file]), textarea, select');
        });
        if (first) first.focus();
    }
    function validate() {
        const e = {};
        if (!type()) e.type = FB.dev ? 'Choose a type.' : 'Choose what it is about.';
        if ($('fbTitle').value.trim().length < 5) e.title = 'Enter at least 5 characters.';
        if (!$('fbArea').value) e.area = FB.dev ? 'Choose a component.' : 'Choose where it happened.';
        if ($('fbDetails').value.trim().length < 10) e.details = 'Enter at least 10 characters.';
        if (type() === 'bug' && !$('fbImpact').value) e.impact = FB.dev ? 'Choose the impact.' : 'Choose how it affects your work.';
        showErrors(e);
        return !Object.keys(e).length;
    }
    function add(l) {
        let msg = '';
        [...l].forEach(f => {
            const ext = (f.name.split('.').pop() || '').toLowerCase();
            if (!['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf'].includes(ext)) msg = 'Only images and PDF files can be added.';
            else if (f.size > 10485760) msg = 'Each file must be 10 MB or smaller.';
            else if (files.length >= FB.maxFiles) msg = 'You can add up to ' + FB.maxFiles + ' files.';
            else files.push({ f, url: f.type.startsWith('image/') ? URL.createObjectURL(f) : '' });
        });
        drawFiles();
        form.querySelector('[data-err=files]').textContent = msg;
    }
    function drawFiles() { $('fbFileList').innerHTML = files.map((x, i) => `<li>${x.url ? `<img src="${x.url}" alt="">` : '<i class="bi bi-file-earmark-pdf"></i>'}<span>${esc(x.f.name)}</span><button type="button" data-rm="${i}" aria-label="Remove ${esc(x.f.name)}"><i class="bi bi-x-lg"></i></button></li>`).join(''); }
    $('fbFiles').addEventListener('change', e => { add(e.target.files); e.target.value = ''; });
    $('fbFileList').addEventListener('click', e => { const b = e.target.closest('[data-rm]'); if (b) { const x = files.splice(+b.dataset.rm, 1)[0]; if (x.url) URL.revokeObjectURL(x.url); drawFiles(); } });
    ['dragover', 'dragleave', 'drop'].forEach(n => $('fbDrop').addEventListener(n, e => { e.preventDefault(); $('fbDrop').classList.toggle('is-over', n === 'dragover'); if (n === 'drop') add(e.dataTransfer.files); }));
    form.addEventListener('paste', e => {
        const l = [...(e.clipboardData ? e.clipboardData.files : [])].filter(f => f.type.startsWith('image/'));
        if (!l.length) return;
        e.preventDefault();
        add(l.map((f, i) => new File([f], 'screenshot-' + (files.length + i + 1) + '.' + (f.type.split('/')[1] || 'png'), { type: f.type })));
    });
    form.addEventListener('submit', e => {
        e.preventDefault();
        if (busy || !validate()) return;
        busy = true;
        window.itsmBusy && itsmBusy($('fbSend'), true);
        const b = new FormData(form);
        files.forEach(x => b.append('files[]', x.f, x.f.name));
        b.append('from', from.page || '');
        b.append('viewport', innerWidth + 'x' + innerHeight);
        api('submit', b).then(d => {
            busy = false; sure = true;
            modal.hide();
            toast(FB.dev ? d.item.ref + ' created.' : 'Thank you! Your reference is ' + d.item.ref + '.', 'success');
            document.dispatchEvent(new CustomEvent('fb:sent', { detail: { id: d.item.id } }));
        }).catch(err => { busy = false; showErrors(err.errors || {}); toast(err.message, 'danger'); })
            .finally(() => { window.itsmBusy && itsmBusy($('fbSend'), false); });
    });
    window.FBX = { $, esc, toast, api, ask, shot, field, pill, list, filter, nav, links };
})();
