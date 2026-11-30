/*
 * ============================================================================
 *  CREATE TICKET POP-UP - galaw
 * ============================================================================
 *  ANO ITO : Galaw ng #ticketCreateModal (user/ticket/includes/ticket_form_modal.php
 *            at admin/ticket/includes/ticket_form_modal.php):
 *              - bukas mula sa tile na may data-ticket-type, o ?create=<uri>
 *              - palit ng header ayon sa uri (Incident / Service / Change)
 *              - topic -> listahan ng options (galing sa window.TICKET_FORM)
 *              - bilang ng letra, drag & drop na attachments (max 3, 10 MB)
 *              - validation sa browser, tapos AJAX save
 *              - ADMIN: requestor picker (search ng user) at uri na Material
 *
 *  GAMIT   : <script src="../assets/js/ticket_create.js"></script>
 *            pagkatapos ng window.TICKET_FORM. Kailangan: Bootstrap,
 *            toast.js (showToast). Opsyonal: loadTickets() ng all_tickets.php.
 *
 *  DATA    : window.TICKET_FORM.subjects = [{id, name, desc, options:[{id, name, desc}]}]
 *            window.TICKET_FORM.users    = [{id, name, email, dept, company}]  (admin lang)
 *            window.TICKET_FORM.saveUrl  (default ?ajax=save_ticket)
 *            POST user: user/ticket/crud/save_ticket.php ; admin: admin/ticket/crud/save_ticket.php
 *
 *  OUTPUT  : Walang return. Pagka-save: sarado ang pop-up, toast, at
 *            nire-refresh ang My Tickets (user) / lumalabas sa listahan via realtime (admin).
 * ============================================================================
 */
(function () {
    const modalEl = document.getElementById('ticketCreateModal');
    if (!modalEl) return;

    const cfg      = window.TICKET_FORM || { subjects: [] };
    const form     = document.getElementById('ticketCreateForm');
    const modal    = bootstrap.Modal.getOrCreateInstance(modalEl);
    const submit   = document.getElementById('tfSubmit');
    const errBox   = form.querySelector('.tf-errors');
    const optsBox  = document.getElementById('tfOptions');
    const issue    = document.getElementById('tfIssue');
    const counter  = document.getElementById('tfCount');
    const drop     = document.getElementById('tfDrop');
    const fileIn   = document.getElementById('tfFiles');
    const fileList = document.getElementById('tfFileList');
    const toast    = (m, t) => window.showToast ? showToast(m, t) : alert(m);
    const esc      = s => String(s == null ? '' : s).replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    const MAX_FILES = 3;
    const MAX_SIZE  = 10 * 1024 * 1024;
    const EXT_OK    = ['jpg', 'jpeg', 'png', 'pdf', 'doc', 'docx'];
    let files = [];
    let busy  = false;

    const ADMIN = !!cfg.admin;
    const TYPES = ADMIN ? {
        incident: { icon: 'fa-triangle-exclamation', title: 'New Incident',         sub: 'Log something that is broken, on behalf of a user.' },
        service:  { icon: 'fa-screwdriver-wrench',   title: 'New Service Request',  sub: 'Log a request for access, software, a reset, etc.' },
        change:   { icon: 'fa-arrows-rotate',        title: 'New Change Request',   sub: 'Log a change to a system, process or hardware.' },
        material: { icon: 'fa-box',                  title: 'New Material Request', sub: 'Log a request for equipment or supplies.' }
    } : {
        incident: { icon: 'fa-triangle-exclamation', title: 'Report an Incident',  sub: "Tell us what is broken and we'll get it fixed." },
        service:  { icon: 'fa-screwdriver-wrench',   title: 'Service Request',     sub: 'Ask for something new: access, software, a password reset, etc.' },
        change:   { icon: 'fa-arrows-rotate',        title: 'Change Request',      sub: 'Request a change to a system, process or hardware.' }
    };

    /* ---------- Uri ng request ---------- */
    function setType(type) {
        const t = TYPES[type] || TYPES.incident;
        const radio = form.querySelector(`input[name="ticket_category"][value="${type in TYPES ? type : 'incident'}"]`);
        if (radio) radio.checked = true;
        document.getElementById('tfHeadIcon').innerHTML = `<i class="fa-solid ${t.icon}"></i>`;
        document.getElementById('tfTitle').textContent = t.title;
        document.getElementById('tfSub').textContent = t.sub;
    }
    form.querySelectorAll('input[name="ticket_category"]').forEach(r =>
        r.addEventListener('change', () => setType(r.value)));

    /*
     * ---------- REQUESTOR PICKER (admin lang) ----------
     *  ANO ITO : Search sa listahan ng user (pangalan, email, department, company).
     *            Keyboard: ↑ ↓ para pumili, Enter para kunin, Esc para isara.
     *  DATA    : cfg.users ; hidden input name="user_id"
     */
    const req = (function () {
        const search = document.getElementById('tfReqSearch');
        if (!search) return null;
        const list   = document.getElementById('tfReqList');
        const combo  = document.getElementById('tfReqCombo');
        const picked = document.getElementById('tfReqPicked');
        const idIn   = document.getElementById('tfReqId');
        const users  = (cfg.users || []).map(u => Object.assign(u, {
            hay: [u.name, u.email, u.dept, u.company].join(' ').toLowerCase()
        }));
        const LIMIT = 50;
        let hits = [], active = -1;
        const initials = n => String(n || '?').trim().split(/\s+/).slice(0, 2).map(w => w[0] || '').join('').toUpperCase();
        const metaOf = u => [u.dept, u.company].filter(Boolean).join(' · ') || u.email || '';
        const mark = (text, q) => {
            const t = String(text || '');
            const i = q ? t.toLowerCase().indexOf(q) : -1;
            return i < 0 ? esc(t) : esc(t.slice(0, i)) + '<mark>' + esc(t.slice(i, i + q.length)) + '</mark>' + esc(t.slice(i + q.length));
        };

        function open(on) { list.hidden = !on; search.setAttribute('aria-expanded', on ? 'true' : 'false'); }
        function paint() {
            const q = search.value.trim().toLowerCase();
            const words = q.split(/\s+/).filter(Boolean);
            const all = words.length ? users.filter(u => words.every(w => u.hay.includes(w))) : users;
            hits = all.slice(0, LIMIT);
            active = hits.length ? 0 : -1;
            list.innerHTML = hits.length
                ? hits.map((u, i) => `<li class="tf-combo-item${i === active ? ' active' : ''}" role="option" id="tfReqOpt${i}" data-i="${i}">
                        <span class="tk-avatar">${esc(initials(u.name))}</span>
                        <span class="min-w-0"><span class="tf-person-name">${mark(u.name, words[0])}</span>
                        <span class="tf-person-meta">${mark(metaOf(u), words[0])}${u.email ? ' · ' + mark(u.email, words[0]) : ''}</span></span>
                    </li>`).join('') + (all.length > LIMIT ? `<li class="tf-combo-more">Showing ${LIMIT} of ${all.length}. Keep typing to narrow down.</li>` : '')
                : '<li class="tf-combo-empty">No user matches your search.</li>';
            search.setAttribute('aria-activedescendant', active >= 0 ? 'tfReqOpt' + active : '');
            open(true);
        }
        function move(d) {
            if (!hits.length) return;
            active = (active + d + hits.length) % hits.length;
            list.querySelectorAll('.tf-combo-item').forEach((li, i) => li.classList.toggle('active', i === active));
            const el = list.querySelector('.tf-combo-item.active');
            if (el) el.scrollIntoView({ block: 'nearest' });
            search.setAttribute('aria-activedescendant', 'tfReqOpt' + active);
        }
        function choose(u) {
            idIn.value = u ? u.id : '';
            if (u) {
                document.getElementById('tfReqAvatar').textContent = initials(u.name);
                document.getElementById('tfReqName').textContent = u.name;
                document.getElementById('tfReqMeta').textContent = [u.email, metaOf(u)].filter(Boolean).join(' · ');
                clearErr('user_id');
            }
            picked.hidden = !u;
            combo.hidden = !!u;
            open(false);
        }

        search.addEventListener('input', paint);
        search.addEventListener('focus', paint);
        search.addEventListener('keydown', e => {
            if (e.key === 'ArrowDown') { e.preventDefault(); list.hidden ? paint() : move(1); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); move(-1); }
            else if (e.key === 'Enter') { e.preventDefault(); if (!list.hidden && hits[active]) choose(hits[active]); }
            else if (e.key === 'Escape' && !list.hidden) { e.preventDefault(); e.stopPropagation(); open(false); }
        });
        search.addEventListener('blur', () => setTimeout(() => open(false), 120));
        list.addEventListener('mousedown', e => {
            const li = e.target.closest('.tf-combo-item');
            if (!li) return;
            e.preventDefault();
            choose(hits[+li.dataset.i]);
        });
        document.getElementById('tfReqChange').addEventListener('click', () => {
            choose(null);
            search.value = '';
            setTimeout(() => search.focus(), 0);
        });

        return {
            reset() { search.value = ''; choose(null); },
            focus() { search.focus({ preventScroll: true }); },
            value() { return idIn.value; }
        };
    })();

    /* ---------- Topic -> options ---------- */
    function renderOptions(subjectId) {
        const s = cfg.subjects.find(x => String(x.id) === String(subjectId));
        if (!s) {
            optsBox.innerHTML = '<div class="tf-options-empty"><i class="fa-regular fa-hand-pointer"></i> Pick a topic above to see the options.</div>';
            return;
        }
        if (!s.options.length) {
            optsBox.innerHTML = '<div class="tf-options-empty">No specific options for this topic. Just describe your concern below.</div>';
            return;
        }
        optsBox.innerHTML = s.options.map(o => `
            <label class="tf-option">
                <input type="radio" name="subject_details_id" value="${o.id}">
                <span class="tf-radio"></span>
                <span><b>${esc(o.name)}</b>${o.desc ? `<small>${esc(o.desc)}</small>` : ''}</span>
            </label>`).join('');
    }
    form.querySelectorAll('input[name="subject_id"]').forEach(r =>
        r.addEventListener('change', () => { renderOptions(r.value); clearErr('subject_id'); }));
    optsBox.addEventListener('change', () => clearErr('subject_details_id'));
    form.querySelectorAll('input[name="priority"], input[name="impact"]').forEach(r =>
        r.addEventListener('change', () => clearErr(r.name)));

    /* ---------- Description counter ---------- */
    issue.addEventListener('input', () => { counter.textContent = issue.value.length; clearErr('issue'); });

    /* ---------- Attachments ---------- */
    const fmtSize = b => b < 1024 * 1024 ? Math.max(1, Math.round(b / 1024)) + ' KB' : (b / 1024 / 1024).toFixed(1) + ' MB';
    const fileIcon = n => /\.pdf$/i.test(n) ? 'fa-file-pdf' : /\.docx?$/i.test(n) ? 'fa-file-word' : 'fa-file-image';

    function renderFiles() {
        fileList.innerHTML = files.map((f, i) => `
            <li class="tf-file">
                <i class="fa-regular ${fileIcon(f.name)}"></i>
                <span class="tf-file-name" title="${esc(f.name)}">${esc(f.name)}</span>
                <span class="tf-file-size">${fmtSize(f.size)}</span>
                <button type="button" class="tf-file-x" data-i="${i}" aria-label="Remove ${esc(f.name)}"><i class="fa-solid fa-xmark"></i></button>
            </li>`).join('');
        drop.classList.toggle('is-full', files.length >= MAX_FILES);
    }
    function addFiles(list) {
        clearErr('attachments');
        for (const f of list) {
            const ext = (f.name.split('.').pop() || '').toLowerCase();
            if (files.length >= MAX_FILES) { setErr('attachments', `You can attach up to ${MAX_FILES} files only.`); break; }
            if (!EXT_OK.includes(ext))     { setErr('attachments', `"${f.name}" is not allowed. Use JPG, PNG, PDF, DOC or DOCX.`); continue; }
            if (f.size > MAX_SIZE)         { setErr('attachments', `"${f.name}" is larger than 10 MB.`); continue; }
            files.push(f);
        }
        renderFiles();
    }
    fileIn.addEventListener('change', () => { addFiles(fileIn.files); fileIn.value = ''; });
    drop.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); fileIn.click(); } });
    ['dragenter', 'dragover'].forEach(t => drop.addEventListener(t, e => { e.preventDefault(); drop.classList.add('is-over'); }));
    ['dragleave', 'drop'].forEach(t => drop.addEventListener(t, e => { e.preventDefault(); drop.classList.remove('is-over'); }));
    drop.addEventListener('drop', e => addFiles(e.dataTransfer.files));
    fileList.addEventListener('click', e => {
        const x = e.target.closest('.tf-file-x');
        if (!x) return;
        files.splice(+x.dataset.i, 1);
        clearErr('attachments');
        renderFiles();
    });

    /* ---------- Errors ---------- */
    function section(field) { return form.querySelector(`[data-field="${field}"]`); }
    function setErr(field, msg) {
        const s = section(field);
        if (!s) return;
        s.classList.add('is-invalid');
        const fb = s.querySelector('.tf-feedback');
        if (fb) fb.textContent = msg;
    }
    function clearErr(field) { const s = section(field); if (s) s.classList.remove('is-invalid'); }
    function clearAll() {
        form.querySelectorAll('.is-invalid').forEach(s => s.classList.remove('is-invalid'));
        errBox.classList.add('d-none');
    }
    function focusFirstError() {
        const s = form.querySelector('.is-invalid');
        if (s) {
            s.scrollIntoView({ behavior: 'smooth', block: 'center' });
            const f = s.querySelector('input:not([type=file]):not([type=hidden]), textarea');
            if (f) setTimeout(() => f.focus({ preventScroll: true }), 250);
        }
    }

    function validate() {
        clearAll();
        const val = n => (form.querySelector(`input[name="${n}"]:checked`) || {}).value;
        const sub = val('subject_id');
        const s   = cfg.subjects.find(x => String(x.id) === String(sub));
        if (!sub) setErr('subject_id', 'Choose what your concern is about.');
        if (s && s.options.length && !val('subject_details_id')) setErr('subject_details_id', 'Choose the option that best fits your concern.');
        if (!val('priority')) setErr('priority', 'Choose a priority.');
        if (!val('impact'))   setErr('impact', 'Choose who is affected.');
        if (!issue.value.trim()) setErr('issue', 'Please describe your concern.');
        if (req && !req.value()) setErr('user_id', 'Choose who this ticket is for.');
        const ok = !form.querySelector('.is-invalid');
        if (!ok) focusFirstError();
        return ok;
    }

    /* ---------- Reset / bukas ---------- */
    function reset(type) {
        form.reset();
        files = [];
        renderFiles();
        renderOptions(null);
        counter.textContent = '0';
        clearAll();
        if (req) req.reset();
        setType(type);
    }

    window.openTicketForm = function (type) {
        reset(type in TYPES ? type : 'incident');
        modal.show();
    };

    document.addEventListener('click', e => {
        const b = e.target.closest('[data-ticket-type]');
        if (!b || b.classList.contains('perm-locked')) return;
        e.preventDefault();
        window.openTicketForm(b.dataset.ticketType);
    });

    modalEl.addEventListener('shown.bs.modal', () => {
        if (req) { req.focus(); return; }
        const first = form.querySelector('input[name="subject_id"]');
        if (first) first.focus({ preventScroll: true });
    });
    modalEl.addEventListener('hide.bs.modal', e => { if (busy) e.preventDefault(); });

    /* ---------- Save ---------- */
    form.addEventListener('submit', e => {
        e.preventDefault();
        if (busy || !validate()) return;
        busy = true;
        window.itsmBusy && itsmBusy(submit, true);

        const fd = new FormData(form);
        files.forEach(f => fd.append('attachments[]', f, f.name));

        fetch(cfg.saveUrl || '?ajax=save_ticket', { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(async res => {
                let data;
                try { data = JSON.parse(await res.text()); }
                catch (_) { throw new Error(res.redirected ? 'Your session has expired. Please log in again.' : 'Unexpected server response. Please try again.'); }
                if (!res.ok || !data.success) { const err = new Error(data.message || 'Could not submit the ticket.'); err.data = data; throw err; }
                return data;
            })
            .then(data => {
                busy = false;
                modal.hide();
                toast(data.message, 'success');
                // Ipakita sa listahan: chip na "Open" + refresh
                const openChip = document.querySelector('.tk-page .lmr-filter[data-group="open"]');
                if (openChip && !openChip.classList.contains('active')) openChip.click();
                if (typeof window.loadTickets === 'function') window.loadTickets();
                // Admin list (admin_tickets.js): idagdag agad ang bagong row kahit offline ang realtime
                document.dispatchEvent(new CustomEvent('aticket:changed', { detail: { id: data.ticket_id } }));
            })
            .catch(err => {
                busy = false;
                const fields = err.data && err.data.errors ? err.data.errors : null;
                if (fields) {
                    Object.keys(fields).forEach(k => setErr(k, fields[k]));
                    focusFirstError();
                } else {
                    errBox.textContent = err.message;
                    errBox.classList.remove('d-none');
                }
                toast(err.message, 'danger');
            })
            .finally(() => { window.itsmBusy && itsmBusy(submit, false); });
    });

    // ?create=incident -> buksan agad
    if (cfg.openCreate) {
        const go = () => window.openTicketForm(cfg.openCreate);
        document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', go) : go();
    }
})();
