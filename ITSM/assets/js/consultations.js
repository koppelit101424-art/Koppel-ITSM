/*
 * ============================================================================
 *  SYSTEM CONSULTATIONS PAGE (admin/consult/consultations.php)
 * ============================================================================
 *  ANO ITO : Listahan (DataTables, may status chips at search), Gawa / Baguhin
 *            (pop-up na form), Detalye (pop-up: overview + notes bawat page),
 *            at simula / labas ng Consultation mode.
 *  GAMIT   : <script src="../assets/js/consultations.js"></script>
 *  DATA    : ?ajax=consult_list | consult_get | consult_meta | consult_save |
 *            consult_status | consult_delete | consult_start | consult_exit
 *            window.CS_ACTIVE = id ng aktibong konsultasyon (0 = wala)
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    'use strict';
    const $id = id => document.getElementById(id);
    if (!$id('csTable')) return;
    const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const toast = (m, t) => (window.showToast ? showToast(m, t || 'success') : alert(m));
    const ini = n => String(n || '?').split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase();
    const STATUS_TONE = { scheduled: 'is-blue', ongoing: 'is-amber', completed: 'is-green', cancelled: 'is-gray' };

    function get(ajax, q) {
        return fetch('?ajax=' + ajax + (q || ''), { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } })
            .then(r => r.json().catch(() => ({ success: false, message: 'Unexpected server response. Please reload.' })))
            .then(d => { if (!d.success) throw Object.assign(new Error(d.message || 'Something went wrong.'), { data: d }); return d; });
    }
    function post(ajax, data) {
        const fd = new FormData();
        Object.keys(data || {}).forEach(k => fd.append(k, data[k]));
        return fetch('?ajax=' + ajax, { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(r => r.json().catch(() => ({ success: false, message: 'Unexpected server response. Please reload.' })))
            .then(d => { if (!d.success) throw Object.assign(new Error(d.message || 'Something went wrong.'), { data: d }); return d; });
    }

    const st = { items: [], status: '', meta: null, dt: null };

    // =====================================================================
    //  1. LISTAHAN
    // =====================================================================
    function notesHtml(c) {
        if (!c.notes_open && !c.notes_resolved) return '<span class="text-muted">—</span>';
        return (c.notes_open ? `<span class="cs-pill is-red" title="Open notes"><i class="bi bi-pin-angle"></i>${c.notes_open}</span>` : '')
             + (c.notes_resolved ? `<span class="cs-pill is-green" title="Resolved notes"><i class="bi bi-check2"></i>${c.notes_resolved}</span>` : '');
    }
    function rowHtml(c) {
        const live = window.CS_ACTIVE === c.id;
        const time = c.time_start ? ' · ' + c.time_start + (c.time_end ? '–' + c.time_end : '') : '';
        const startBtn = live
            ? '<button type="button" class="btn btn-sm cs-btn-live" data-act="exit" title="Exit consultation mode"><span class="cs-live-dot"></span>Live · Exit</button>'
            : (['completed', 'cancelled'].includes(c.status) ? ''
               : '<button type="button" class="btn btn-sm btn-outline-primary" data-act="start" title="Walk through the system without saving, and box areas to comment"><i class="bi bi-play-circle me-1"></i>Start mode</button>');
        return `<tr data-id="${c.id}" class="${live ? 'is-live' : ''}">
            <td data-order="${esc(c.code)}"><span class="cs-code">${esc(c.code)}</span></td>
            <td data-order="${esc(c.date + ' ' + c.time_start)}">${esc(c.date_label)}<div class="cs-sub">${esc(time.replace(' · ', ''))}</div></td>
            <td><div class="cs-topic">${esc(c.title)}</div><div class="cs-sub">${esc(c.type_label)}${c.attendees.length ? ' · ' + c.attendees.length + ' attendee' + (c.attendees.length === 1 ? '' : 's') : ''}</div></td>
            <td>${c.version ? `<span class="cs-ver">${esc(c.version)}</span>` : '<span class="text-muted">—</span>'}<div class="cs-sub">${esc(c.environment.replace('-', ' '))}</div></td>
            <td>${c.facilitator ? `<span class="cs-person"><span class="cs-av">${esc(ini(c.facilitator))}</span>${esc(c.facilitator)}</span>` : '<span class="text-muted">—</span>'}</td>
            <td data-order="${c.notes_open * 1000 + c.notes_resolved}">${notesHtml(c)}</td>
            <td data-order="${esc(c.status)}"><span class="cs-status ${STATUS_TONE[c.status] || ''}">${esc(c.status_label)}</span></td>
            <td class="text-end cs-actions">${startBtn}
                <div class="dropdown d-inline-block">
                    <button type="button" class="btn btn-sm btn-light cs-more" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More for ${esc(c.code)}"><i class="bi bi-three-dots-vertical"></i></button>
                    <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                        <li><button class="dropdown-item" type="button" data-act="view"><i class="bi bi-eye me-2"></i>View</button></li>
                        <li><button class="dropdown-item" type="button" data-act="edit"><i class="bi bi-pencil me-2"></i>Edit</button></li>
                        ${c.status !== 'completed' ? '<li><button class="dropdown-item" type="button" data-act="complete"><i class="bi bi-check2-circle me-2"></i>Mark completed</button></li>' : '<li><button class="dropdown-item" type="button" data-act="reopen"><i class="bi bi-arrow-counterclockwise me-2"></i>Reopen</button></li>'}
                        ${c.status !== 'cancelled' && c.status !== 'completed' ? '<li><button class="dropdown-item" type="button" data-act="cancel"><i class="bi bi-slash-circle me-2"></i>Cancel</button></li>' : ''}
                        <li><hr class="dropdown-divider"></li>
                        <li><button class="dropdown-item text-danger" type="button" data-act="delete"><i class="bi bi-trash me-2"></i>Delete</button></li>
                    </ul>
                </div>
            </td></tr>`;
    }
    function renderKpis() {
        const ym = new Date().toISOString().slice(0, 7);
        const set = (k, v) => { const el = document.querySelector('[data-kpi="' + k + '"]'); if (el) el.textContent = v; };
        set('total', st.items.length);
        set('ongoing', st.items.filter(c => c.status === 'ongoing').length);
        set('open', st.items.reduce((n, c) => n + c.notes_open, 0));
        set('month', st.items.filter(c => c.date.slice(0, 7) === ym).length);
        document.querySelectorAll('[data-chip-n]').forEach(el => {
            const k = el.dataset.chipN;
            el.textContent = k ? st.items.filter(c => c.status === k).length : st.items.length;
        });
    }
    function renderTable() {
        if (st.dt) { st.dt.destroy(); st.dt = null; }
        $id('csBody').innerHTML = st.items.length ? st.items.map(rowHtml).join('')
            : '<tr><td colspan="8" class="cs-empty"><i class="bi bi-chat-square-text d-block mb-2"></i>No consultations yet. Click <b>New consultation</b> to add the first one.</td></tr>';
        if (st.items.length && window.jQuery && jQuery.fn.dataTable) {
            st.dt = jQuery('#csTable').DataTable({
                order: [[1, 'desc']], pageLength: 25, lengthChange: false, info: true, dom: 'rtip',
                columnDefs: [{ targets: 'no-sort', orderable: false }],
                language: { emptyTable: 'No consultations.', zeroRecords: 'No consultation matches.' }
            });
            st.dt.search($id('csSearch').value).draw();
        }
        renderKpis();
    }
    if (window.jQuery && jQuery.fn.dataTable) {
        jQuery.fn.dataTable.ext.search.push((settings, data, idx) => {
            if (settings.nTable !== $id('csTable') || !st.status) return true;
            const tr = settings.aoData[idx] && settings.aoData[idx].nTr;
            const c = tr && st.items.find(x => x.id === +tr.dataset.id);
            return !c || c.status === st.status;
        });
    }
    function load() {
        return get('consult_list').then(d => { st.items = d.items || []; renderTable(); })
            .catch(e => { $id('csBody').innerHTML = '<tr><td colspan="8" class="cs-empty text-danger">' + esc(e.message) + '</td></tr>'; });
    }
    $id('csSearch').addEventListener('input', () => { if (st.dt) st.dt.search($id('csSearch').value).draw(); });
    document.querySelectorAll('[data-cs-status]').forEach(b => b.addEventListener('click', () => {
        st.status = b.dataset.csStatus;
        document.querySelectorAll('[data-cs-status]').forEach(x => x.classList.toggle('active', x === b));
        if (st.dt) st.dt.draw();
    }));

    // =====================================================================
    //  2. MODE: simula / labas (buong reload para lumabas ang bar sa lahat ng page)
    // =====================================================================
    // Walang reload: consult_mode.js (laging naka-load sa admin) ang nagpapakita / nag-aalis ng bar
    function liveBanner(c) {
        const old = $id('csLive');
        if (old) old.remove();
        if (!c) return;
        document.querySelector('.cs-kpis').insertAdjacentHTML('beforebegin', `<div class="cs-live" id="csLive"><span class="cs-live-dot" aria-hidden="true"></span>
            <div><b>Consultation mode is on</b> · ${esc(c.code + ' · ' + c.title)}<small>Nothing you change is saved. Right-click and drag on any page to box an area and comment.</small></div>
            <button type="button" class="btn btn-sm btn-light ms-auto" data-cs-exit><i class="bi bi-box-arrow-left me-1"></i>Exit consultation mode</button></div>`);
    }
    function startMode(id, then) {
        return post('consult_start', { id }).then(d => {
            toast(d.message);
            if (!window.itsmConsult) { location.href = then || location.href; return; }   // luma pang page: reload
            if (window.itsmConsult.stop) window.itsmConsult.stop();          // ibang konsultasyon na naka-on
            window.itsmConsult.start(d.active);
            window.CS_ACTIVE = d.active.id;
            if (then) { if (window.itsmNav) itsmNav.go(then); else location.href = then; return; }
            liveBanner(d.active);
            vModal.hide();
            load();
        }).catch(e => toast(e.message, 'danger'));
    }
    function exitMode() {
        return post('consult_exit', {}).then(d => {
            toast(d.message);
            if (window.itsmConsult && window.itsmConsult.stop) window.itsmConsult.stop(); else { location.reload(); return; }
            afterExit();
        }).catch(e => toast(e.message, 'danger'));
    }
    function afterExit() { window.CS_ACTIVE = 0; liveBanner(null); vModal.hide(); load(); }
    document.addEventListener('click', e => { if (e.target.closest('[data-cs-exit]')) exitMode(); });
    document.addEventListener('itsm:consult', e => { if (e.detail && !e.detail.on && $id('csTable')) afterExit(); });   // Exit galing sa bar sa ibaba

    // =====================================================================
    //  3. FORM (gawa / baguhin)
    // =====================================================================
    const fModal = bootstrap.Modal.getOrCreateInstance($id('csFormModal'));
    const form = $id('csForm');
    let att = [];                                            // [{id, name}]
    function meta() {
        if (st.meta) return Promise.resolve(st.meta);
        return get('consult_meta').then(d => {
            st.meta = d;
            $id('csType').innerHTML = Object.entries(d.types).map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('');
            $id('csStatus').innerHTML = Object.entries(d.statuses).map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('');
            $id('csFac').innerHTML = '<option value="">— None —</option>' + d.users.map(u => `<option value="${u.id}">${esc(u.name)}</option>`).join('');
            $id('csVersions').innerHTML = d.versions.map(v => `<option value="${esc(v)}">`).join('');
            return d;
        });
    }
    function renderAtt() {
        $id('csAttChips').innerHTML = att.map((a, i) => `<span class="cs-att-chip${a.id ? '' : ' is-guest'}"><span class="cs-av">${esc(ini(a.name))}</span>${esc(a.name)}${a.id ? '' : ' <small>guest</small>'}`
            + `<button type="button" data-att-rm="${i}" aria-label="Remove ${esc(a.name)}"><i class="bi bi-x"></i></button></span>`).join('');
    }
    function renderAttDrop() {
        const q = $id('csAttFind').value.trim().toLowerCase();
        const drop = $id('csAttDrop');
        if (!q) { drop.hidden = true; return; }
        const hits = st.meta.users.filter(u => !att.some(a => a.id === u.id) && (u.name + ' ' + u.dept + ' ' + u.pos).toLowerCase().includes(q)).slice(0, 8);
        drop.innerHTML = hits.map(u => `<button type="button" data-att-add="${u.id}"><span class="cs-av">${esc(ini(u.name))}</span><span><b>${esc(u.name)}</b><small>${esc([u.pos, u.dept].filter(Boolean).join(' · '))}</small></span></button>`).join('')
            + `<button type="button" data-att-guest="1"><span class="cs-av is-guest"><i class="bi bi-person-plus"></i></span><span><b>Add “${esc($id('csAttFind').value.trim())}”</b><small>Outside guest</small></span></button>`;
        drop.hidden = false;
    }
    $id('csAttFind').addEventListener('input', renderAttDrop);
    $id('csAttFind').addEventListener('keydown', e => {
        if (e.key === 'Enter') { e.preventDefault(); const n = $id('csAttFind').value.trim(); if (n) { att.push({ id: 0, name: n }); $id('csAttFind').value = ''; renderAtt(); renderAttDrop(); } }
        if (e.key === 'Backspace' && !$id('csAttFind').value && att.length) { att.pop(); renderAtt(); }
    });
    $id('csAtt').addEventListener('click', e => {
        const a = e.target.closest('[data-att-add]'), g = e.target.closest('[data-att-guest]'), r = e.target.closest('[data-att-rm]');
        if (a) { const u = st.meta.users.find(x => x.id === +a.dataset.attAdd); if (u) att.push({ id: u.id, name: u.name }); }
        if (g) att.push({ id: 0, name: $id('csAttFind').value.trim() });
        if (r) att.splice(+r.dataset.attRm, 1);
        if (a || g) { $id('csAttFind').value = ''; $id('csAttDrop').hidden = true; }
        if (a || g || r) { renderAtt(); $id('csAttFind').focus(); return; }
        $id('csAttFind').focus();
    });
    document.addEventListener('click', e => { if (!e.target.closest('#csAtt')) $id('csAttDrop').hidden = true; });

    function openForm(c) {
        meta().then(m => {
            form.reset();
            form.querySelectorAll('.is-invalid').forEach(x => x.classList.remove('is-invalid'));
            form.elements.id.value = c ? c.id : '';
            $id('csFormTitle').innerHTML = c ? '<i class="bi bi-pencil me-2"></i>Edit ' + esc(c.code) : '<i class="bi bi-plus-lg me-2"></i>New consultation';
            $id('csFormCode').textContent = c ? 'Created by ' + (c.created_by || '—') : 'Number: ' + m.next_code + ' (given when saved)';
            form.elements.title.value = c ? c.title : '';
            form.elements.type.value = c ? c.type : 'review';
            form.elements.date.value = c ? c.date : new Date().toISOString().slice(0, 10);
            form.elements.time_start.value = c ? c.time_start : '';
            form.elements.time_end.value = c ? c.time_end : '';
            form.elements.version.value = c ? c.version : (m.versions[0] || '');
            form.elements.environment.value = c ? c.environment : m.environment;
            form.elements.status.value = c ? c.status : 'scheduled';
            form.elements.facilitator_id.value = c ? (c.facilitator_id || '') : String(m.me);
            form.elements.agenda.value = c ? c.agenda : '';
            form.elements.summary.value = c ? c.summary : '';
            form.elements.action_items.value = c ? c.action_items : '';
            att = c ? c.attendees.map(a => ({ id: +a.id || 0, name: a.name })) : [];
            renderAtt();
            fModal.show();
            setTimeout(() => form.elements.title.focus(), 300);
        }).catch(e => toast(e.message, 'danger'));
    }
    $id('csNewBtn').addEventListener('click', () => openForm(null));
    form.addEventListener('submit', e => {
        e.preventDefault();
        form.querySelectorAll('.is-invalid').forEach(x => x.classList.remove('is-invalid'));
        const data = Object.fromEntries(new FormData(form).entries());
        data.attendees = JSON.stringify(att);
        const btn = $id('csSave'), spin = btn.querySelector('.spinner-border');
        btn.disabled = true; spin.classList.remove('d-none');
        post('consult_save', data).then(d => { fModal.hide(); toast(d.message); return load(); })
            .catch(er => {
                const errs = (er.data && er.data.errors) || {};
                Object.keys(errs).forEach(k => {
                    const fb = form.querySelector('[data-err="' + k + '"]'), inp = form.elements[k];
                    if (inp) inp.classList.add('is-invalid');
                    if (fb) fb.textContent = errs[k];
                });
                if (!Object.keys(errs).length) toast(er.message, 'danger');
            })
            .finally(() => { btn.disabled = false; spin.classList.add('d-none'); });
    });

    // =====================================================================
    //  4. DETALYE (overview + notes bawat page)
    // =====================================================================
    const vModal = bootstrap.Modal.getOrCreateInstance($id('csViewModal'));
    const TAG_ICON = { note: 'bi-sticky', issue: 'bi-bug', idea: 'bi-lightbulb', question: 'bi-question-circle' };
    const para = t => t ? esc(t).replace(/\n/g, '<br>') : '<span class="text-muted">—</span>';
    function openView(id) {
        $id('csViewBody').innerHTML = '<div class="cs-empty"><span class="spinner-border spinner-border-sm me-2"></span>Loading…</div>';
        $id('csViewFoot').innerHTML = '';
        vModal.show();
        get('consult_get', '&id=' + id).then(d => {
            const c = d.item, notes = d.notes || [];
            const live = window.CS_ACTIVE === c.id;
            $id('csViewTitle').innerHTML = '<i class="bi bi-chat-square-text me-2"></i>' + esc(c.code) + ' · ' + esc(c.title);
            const pages = {};
            notes.forEach(n => { (pages[n.page_key] = pages[n.page_key] || { title: n.page_title || n.page_key, list: [] }).list.push(n); });
            const noteHtml = Object.keys(pages).length ? Object.values(pages).map(p => `
                <div class="cs-npage"><div class="cs-npage-head"><i class="bi bi-window"></i>${esc(p.title)}<small>${p.list.length} note${p.list.length === 1 ? '' : 's'}</small></div>
                ${p.list.map((n, i) => `<div class="cs-note${n.status === 'resolved' ? ' is-done' : ''}">
                    <span class="cs-note-no">${i + 1}</span>
                    <div class="cs-note-body"><div class="cs-note-meta"><span class="cs-tag is-${esc(n.tag)}"><i class="bi ${TAG_ICON[n.tag] || 'bi-sticky'}"></i>${esc(n.tag)}</span>${esc(n.by)} · ${esc(n.at)}${n.context ? ' · in “' + esc(n.context) + '”' : ''}${n.status === 'resolved' ? ' · <b class="text-success">resolved</b>' : ''}</div>
                    <div class="cs-note-text">${para(n.comment)}</div></div>
                    <button type="button" class="btn btn-sm btn-outline-primary" data-show-note="${n.id}" data-url="${esc(n.url)}"><i class="bi bi-crosshair me-1"></i>Show on page</button>
                </div>`).join('')}</div>`).join('')
                : '<div class="cs-empty"><i class="bi bi-bounding-box d-block mb-2"></i>No notes yet. Start consultation mode, then right-click and drag on any page to box an area and comment.</div>';
            $id('csViewBody').innerHTML = `
                <div class="cs-view">
                    <aside class="cs-view-side">
                        <div class="cs-meta"><small>Status</small><span class="cs-status ${STATUS_TONE[c.status] || ''}">${esc(c.status_label)}</span></div>
                        <div class="cs-meta"><small>Date</small><b>${esc(c.date_label)}</b>${c.time_start ? '<span>' + esc(c.time_start) + (c.time_end ? '–' + esc(c.time_end) : '') + '</span>' : ''}</div>
                        <div class="cs-meta"><small>Type</small><b>${esc(c.type_label)}</b></div>
                        <div class="cs-meta"><small>System version</small><b>${esc(c.version || '—')}</b><span>${esc(c.environment.replace('-', ' '))}</span></div>
                        <div class="cs-meta"><small>Facilitator</small><b>${esc(c.facilitator || '—')}</b></div>
                        <div class="cs-meta"><small>Attendees</small>${c.attendees.length ? c.attendees.map(a => `<span class="cs-person"><span class="cs-av${a.id ? '' : ' is-guest'}">${esc(ini(a.name))}</span>${esc(a.name)}</span>`).join('') : '<b>—</b>'}</div>
                        <div class="cs-meta"><small>Notes</small><div>${notesHtml(c)}</div></div>
                    </aside>
                    <section class="cs-view-main">
                        <h6>Agenda / purpose</h6><p>${para(c.agenda)}</p>
                        <div class="row g-3"><div class="col-md-6"><h6>Summary / outcome</h6><p>${para(c.summary)}</p></div>
                        <div class="col-md-6"><h6>Action items</h6><p>${para(c.action_items)}</p></div></div>
                        <h6 class="mt-2">Notes on pages <small class="text-muted fw-normal">(boxes drawn in consultation mode)</small></h6>
                        ${noteHtml}
                    </section>
                </div>`;
            $id('csViewFoot').innerHTML = `
                <button type="button" class="btn btn-outline-danger me-auto" data-v-act="delete"><i class="bi bi-trash me-1"></i>Delete</button>
                <button type="button" class="btn btn-outline-secondary" data-v-act="edit"><i class="bi bi-pencil me-1"></i>Edit</button>
                ${live ? '<button type="button" class="btn btn-warning" data-cs-exit><i class="bi bi-box-arrow-left me-1"></i>Exit consultation mode</button>'
                       : (['completed', 'cancelled'].includes(c.status) ? '' : '<button type="button" class="btn btn-primary" data-v-act="start"><i class="bi bi-play-circle me-1"></i>Start consultation mode</button>')}`;
            $id('csViewFoot').dataset.id = c.id;
            $id('csViewBody').dataset.id = c.id;
        }).catch(e => { $id('csViewBody').innerHTML = '<div class="cs-empty text-danger">' + esc(e.message) + '</div>'; });
    }
    function showNote(consultId, noteId, url) {
        const target = (url || '?page=dashboard').replace(/[?&]consult_note=\d+/, '') + ((url || '').indexOf('?') < 0 ? '?' : '&') + 'consult_note=' + noteId;
        if (window.CS_ACTIVE === consultId) { vModal.hide(); if (window.itsmNav) itsmNav.go(target); else location.href = target; return; }
        startMode(consultId, target);                         // kailangang naka-mode para makita ang kahon
    }
    $id('csViewModal').addEventListener('click', e => {
        const sn = e.target.closest('[data-show-note]');
        if (sn) { showNote(+$id('csViewBody').dataset.id, sn.dataset.showNote, sn.dataset.url); return; }
        const b = e.target.closest('[data-v-act]');
        if (!b) return;
        const c = st.items.find(x => x.id === +$id('csViewFoot').dataset.id);
        if (!c) return;
        if (b.dataset.vAct === 'edit') { vModal.hide(); openForm(c); }
        if (b.dataset.vAct === 'start') startMode(c.id);
        if (b.dataset.vAct === 'delete') { vModal.hide(); del(c); }
    });

    // =====================================================================
    //  5. MGA ACTION SA ROW
    // =====================================================================
    function setStatus(c, s) { return post('consult_status', { id: c.id, status: s }).then(d => { toast(d.message); return load(); }).catch(e => toast(e.message, 'danger')); }
    function del(c) {
        const go = () => post('consult_delete', { id: c.id }).then(d => { toast(d.message); if (window.CS_ACTIVE === c.id) location.reload(); else load(); });
        if (!window.itsmConfirm) { if (confirm('Delete ' + c.code + '?')) go().catch(e => toast(e.message, 'danger')); return; }
        itsmConfirm({ title: 'Delete ' + c.code + '?', message: '"' + c.title + '" and its ' + (c.notes_open + c.notes_resolved) + ' note(s) will be deleted. This cannot be undone.',
                      confirmText: 'Delete', variant: 'danger', onConfirm: go });
    }
    $id('csTable').addEventListener('click', e => {
        const tr = e.target.closest('tbody tr[data-id]');
        if (!tr) return;
        const c = st.items.find(x => x.id === +tr.dataset.id);
        if (!c) return;
        const b = e.target.closest('[data-act]');
        if (!b) { if (!e.target.closest('.dropdown, button, a')) openView(c.id); return; }
        const a = b.dataset.act;
        if (a === 'view') openView(c.id);
        if (a === 'edit') openForm(c);
        if (a === 'start') startMode(c.id);
        if (a === 'exit') exitMode();
        if (a === 'complete') setStatus(c, 'completed');
        if (a === 'reopen') setStatus(c, 'ongoing');
        if (a === 'cancel') setStatus(c, 'cancelled');
        if (a === 'delete') del(c);
    });

    load();
})();
