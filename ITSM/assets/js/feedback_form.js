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
    let files = [], from = {}, busy = false, sure = false, marks = [];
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
    const dirty = () => !!(type() || $('fbTitle').value.trim() || $('fbDetails').value.trim() || files.length || marks.length);
    modalEl.addEventListener('hide.bs.modal', e => {
        if (busy) { e.preventDefault(); return; }
        if (sure || !dirty()) return;
        e.preventDefault();
        ask({ title: 'Discard what you typed?', message: 'It has not been sent yet.', confirmText: 'Discard', variant: 'warning' }).then(ok => { if (ok) { sure = true; modal.hide(); } });
    });
    modalEl.addEventListener('hidden.bs.modal', () => {
        sure = false;
        if (marking) { marking = false; return; }            // papunta sa "Mark on the page": itinabi na ang laman
        form.reset(); files.forEach(f => f.url && URL.revokeObjectURL(f.url)); files = []; drawFiles(); marks = []; drawMarks(); showErrors({});
    });

    /* ---------- MARK ON THE PAGE (assets/js/feedback_mark.js) ----------
     * Itinatabi ang laman ng form (pati screenshot, kung kasya) sa sessionStorage 'fbMark',
     * saka iikot ang user sa mga page at gagawa ng kahon + note. "Done" -> babalik dito
     * (?page=feedback&fb_resume=1) at buo pa rin ang form, kasama ang mga marka.
     */
    let marking = false;
    const FIELDS = ['title', 'area', 'details', 'expected', 'impact'];
    function drawMarks() {
        $('fbMarkList').innerHTML = marks.map((m, i) => `<li><span class="fb-mark-no">${i + 1}</span><span class="fb-mark-txt"><b>${esc(m.page_title || m.page_key)}</b>${esc(m.comment || '(no note)')}</span>`
            + `<button type="button" data-mark-rm="${i}" aria-label="Remove mark ${i + 1}"><i class="bi bi-x-lg"></i></button></li>`).join('');
    }
    $('fbMarkList').addEventListener('click', e => { const b = e.target.closest('[data-mark-rm]'); if (b) { marks.splice(+b.dataset.markRm, 1); drawMarks(); } });
    const toData = f => new Promise(res => { const r = new FileReader(); r.onload = () => res(r.result); r.onerror = () => res(''); r.readAsDataURL(f); });
    $('fbMarkStart').addEventListener('click', () => {
        if (!window.FBMark) { toast('Please reload the page and try again.', 'warning'); return; }
        const draft = { type: type() };
        FIELDS.forEach(k => { draft[k] = form.elements[k] ? form.elements[k].value : ''; });
        const total = files.reduce((n, x) => n + x.f.size, 0);
        const keep = total <= 3 * 1048576;                     // sessionStorage: hanggang ~3 MB lang
        Promise.all(keep ? files.map(x => toData(x.f).then(d => ({ name: x.f.name, type: x.f.type, data: d }))) : []).then(fl => {
            try {
                FBMark.start({ draft, files: fl, marks, from });
            } catch (_) {
                FBMark.start({ draft, files: [], marks, from });
                toast('Your attachments are too big to keep while marking. Please add them again after.', 'warning');
            }
            if (!keep && files.length) toast('Your attachments are too big to keep while marking. Please add them again after.', 'warning');
            marking = true; sure = true;
            modal.hide();
        });
    });
    // Bumalik mula sa pag-mark: ibalik ang laman at buksan ang form
    (function resume() {
        const q = new URLSearchParams(location.search);
        if (!q.get('fb_resume')) return;
        // Direkta sa sessionStorage: sa buong load, mas nauuna ang script na ito kaysa sa
        // feedback_mark.js (defer sa <head>), kaya wala pa ang window.FBMark dito
        let st = null;
        try { st = JSON.parse(sessionStorage.getItem('fbMark') || 'null'); } catch (_) { st = null; }
        sessionStorage.removeItem('fbMark');
        if (st && !st.resume) st = null;
        q.delete('fb_resume');
        history.replaceState(history.state, '', location.pathname + '?' + q.toString().replace(/%2F/gi, '/'));
        if (!st) return;
        const d = st.draft || {};
        if (d.type) { const r = form.querySelector('[name=type][value="' + d.type + '"]'); if (r) r.checked = true; }
        FIELDS.forEach(k => { if (form.elements[k] && d[k] != null) form.elements[k].value = d[k]; });
        from = st.from || from;
        marks = st.marks || [];
        Promise.all((st.files || []).filter(x => x.data).map(x => fetch(x.data).then(r => r.blob()).then(b => new File([b], x.name, { type: x.type }))))
            .then(l => { add(l); drawMarks(); pick(); modal.show(); })
            .catch(() => { drawMarks(); pick(); modal.show(); });
    })();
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
        b.append('marks', JSON.stringify(marks));
        api('submit', b).then(d => {
            busy = false; sure = true;
            marks = [];
            modal.hide();
            toast(FB.dev ? d.item.ref + ' created.' : 'Thank you! Your reference is ' + d.item.ref + '.', 'success');
            document.dispatchEvent(new CustomEvent('fb:sent', { detail: { id: d.item.id } }));
        }).catch(err => { busy = false; showErrors(err.errors || {}); toast(err.message, 'danger'); })
            .finally(() => { window.itsmBusy && itsmBusy($('fbSend'), false); });
    });
    /* Mga marka ng report (detalye): may "Show on page" -> lumalabo ang paligid at lumalabas ang kahon */
    function marksHtml(marks) {
        if (!marks || !marks.length) return '';
        const here = /\/admin\//.test(location.pathname) ? 'admin' : 'user';
        return '<div class="fb-marks-view"><h6><i class="bi bi-bounding-box me-1"></i>Marked on the page (' + marks.length + ')</h6>' + marks.map(m => {
            const same = m.portal === here;
            const url = same ? m.url + (m.url.indexOf('?') < 0 ? '?' : '&') + 'fb_mark=' + m.id : '#';
            // Ibang portal (hal. marka ng user, binubuksan ng admin): sa server kukunin ang link -> "View as" ng nag-report (read-only)
            return `<div class="fb-mark-row"><span class="fb-mark-no">${m.no}</span><span class="fb-mark-txt"><b>${esc(m.page_title || m.page_key)}</b>${esc(m.comment || '(no note)')}${m.context ? ' · ' + esc(m.context) : ''}</span>`
                + `<a class="btn btn-sm btn-outline-primary" href="${esc(url)}" data-no-nav${same ? '' : ` data-fb-mark-open="${m.id}" target="_blank" rel="noopener"`} title="${same ? 'Open the page and show this area' : 'Opens the ' + m.portal + ' portal in a new tab as the person who reported it (read-only)'}"><i class="bi bi-crosshair me-1"></i>Show on page</a></div>`;
        }).join('') + '</div>';
    }
    /*
     * "Show on page" ng marka sa IBANG portal: humingi ng link sa server (mark_open), saka buksan sa bagong tab.
     * Binubuksan agad ang tab (bago ang fetch) para hindi harangin ng popup blocker.
     */
    document.addEventListener('click', e => {
        const a = e.target.closest && e.target.closest('a[data-fb-mark-open]');
        if (!a) return;
        e.preventDefault();
        if (a.classList.contains('disabled')) return;
        a.classList.add('disabled');
        const w = window.open('about:blank', '_blank');
        api('mark_open', { mark: a.dataset.fbMarkOpen })
            .then(d => { const go = new URL(d.go, location.href).href; if (w) w.location.href = go; else location.href = go; })
            .catch(err => { if (w) w.close(); toast(err.message, 'error'); })
            .finally(() => a.classList.remove('disabled'));
    });
    window.FBX = { $, esc, toast, api, ask, shot, field, pill, list, filter, nav, links, marksHtml };
})();
