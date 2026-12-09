/*
 * ============================================================================
 *  FEEDBACK (admin / dev) - triage, usapan, GitHub issue
 * ============================================================================
 *  ANO ITO : Table ng issues (search, filter, bilang) at Details na pop-up na
 *            may ‹ ›: triage, reply / internal note, environment, GitHub. AJAX.
 *  GAMIT   : <script src="../assets/js/feedback_admin.js"></script>  pagkatapos ng feedback_form.js
 *  DATA    : window.FBA ; ?ajax=feedback
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
jQuery(function ($j) {
    const el = document.getElementById('faView');
    if (!el || !window.FBX) return;
    const { $, esc, toast, api, ask, shot, field, pill, list, filter, nav, links } = FBX;
    const modal = bootstrap.Modal.getOrCreateInstance(el), ghModal = bootstrap.Modal.getOrCreateInstance($('faGhModal'));
    let items = [], quick = '', cur = null, kind = 'reply', info = null, sure = false;
    const SEV = Object.keys(FBA.sev), dash = '<span class="text-muted">—</span>', KEYS = ['status', 'type', 'severity', 'priority', 'area', 'assigned_to'];
    const gh = x => x.gh_number ? `<span class="fb-ghno is-${esc(x.gh_state)}"><i class="bi bi-github"></i>#${x.gh_number}</span>` : dash;
    const col = (html, sort) => ({ data: null, render: (d, t, x) => t === 'display' ? html(x) : sort(x) });
    const pad = n => String(n).padStart(11, '0');
    const table = list([
        col(x => `<span class="lmr-no">${esc(x.ref)}</span>`, x => pad(x.id) + x.ref),
        col(x => `<b class="fb-t">${esc(x.title)}</b><div class="lmr-sub">${esc(x.reporter)}${x.department ? ' · ' + esc(x.department) : ''}${x.files ? ' · <i class="bi bi-paperclip"></i>' + x.files : ''}</div>`, x => x.title + ' ' + x.reporter + ' ' + x.department),
        col(x => esc(x.type_label), x => x.type_label),
        col(x => x.severity ? pill(FBA.sev[x.severity][1], FBA.sev[x.severity][0]) : dash, x => x.severity ? SEV.length - SEV.indexOf(x.severity) : 0),
        col(x => esc(x.priority) || dash, x => x.priority || 'P9'), col(x => pill(x.tone, x.status_label), x => x.status_label),
        col(x => esc(x.area), x => x.area), col(x => esc(x.assignee) || dash, x => x.assignee), col(gh, x => x.gh_number ? '#' + x.gh_number : ''),
        col(x => esc(x.created.replace(/ \d+:.*/, '')), x => pad(x.created_ts))
    ], 'Search reference, title, reporter…', 'No issues yet.');
    const isOpen = x => !x.closed;
    const Q = { new: x => x.status === 'new', bugs: x => isOpen(x) && x.type === 'bug', critical: x => isOpen(x) && x.severity === 'critical', mine: x => isOpen(x) && x.assigned_to === FBA.me, nogh: x => isOpen(x) && !x.gh_number };
    const f = filter(() => { quick = ''; draw(); }, { status: 'open' });
    let paint = null;
    function draw() {
        const v = f.get();
        table.clear().rows.add(items.filter(x => (quick ? Q[quick](x) : v.status === 'open' ? isOpen(x) : !v.status || x.status === v.status) && (!v.type || x.type === v.type) && (!v.severity || x.severity === v.severity)
            && (v.assigned_to === '' || x.assigned_to === +v.assigned_to) && (!v.area || x.area === v.area))).draw(false);
        document.querySelectorAll('[data-fb-q]').forEach(b => { const n = items.filter(Q[b.dataset.fbQ]).length; b.querySelector('b').textContent = n; b.classList.toggle('is-zero', !n); b.classList.toggle('active', quick === b.dataset.fbQ); });
        document.dispatchEvent(new Event('fb:drawn'));
        if (paint) paint();
    }
    const load = () => api('list', {}).then(d => { items = d.items; draw(); }).catch(e => toast(e.message, 'danger'));
    document.querySelectorAll('[data-fb-q]').forEach(b => b.addEventListener('click', () => { quick = quick === b.dataset.fbQ ? '' : b.dataset.fbQ; draw(); }));
    $j('#requestsTable').on('click', 'tbody tr[data-fb-id]', function () { open(+this.dataset.fbId); }).on('keydown', 'tbody tr[data-fb-id]', function (e) { if (e.key === 'Enter') open(+this.dataset.fbId); });

    /* ---------- DETAILS ---------- */
    const edit = $('faEdit'), reply = $('faReply'), box = reply.querySelector('textarea');
    function fill(d, keep) {
        const same = keep && cur && cur.item.id === d.item.id, held = same ? changes() : {};
        cur = d;
        const x = d.item, c = d.context;
        $('faTitle').textContent = x.title;
        $('faSub').textContent = x.ref + ' · ' + x.created;
        KEYS.forEach(k => {
            const e = edit.elements.namedItem(k);
            if (![...e.options].some(o => o.value === String(x[k]))) e.add(new Option(k === 'assigned_to' ? x.assignee : x[k], x[k]));
            e.value = k in held ? held[k] : x[k];          // hindi nawawala ang hindi pa naka-save
        });
        edit.elements.namedItem('duplicate_of').value = held.duplicate_of || (x.duplicate_of ? 'FB-' + String(x.duplicate_of).padStart(5, '0') : '');
        edit.querySelectorAll('select, input').forEach(i => { i.disabled = !FBA.canManage; });
        onEdit();
        $('faText').innerHTML = field('Message', d.details) + (d.expected ? field('Expected behavior', d.expected) : '') + (d.impact ? field('Impact (reporter)', d.impact) : '');
        $('faFiles').innerHTML = d.files.map(shot).join('') + FBX.marksHtml(d.marks);
        $('faEnv').innerHTML = [['Reporter', x.reporter], ['Department', x.department + (x.company ? ' (' + x.company + ')' : '')], ['Page', c.page], ['Portal', c.portal], ['Browser', c.browser], ['OS', c.os], ['Viewport', c.viewport]].map(([k, v]) => `<div class="col-6">${field(k, v || 'Unknown')}</div>`).join('');
        $('faTalk').innerHTML = d.messages.filter(m => !(m.kind === 'event' && /^Status:/.test(m.body))).map(m => ['event', 'log'].includes(m.kind) ? `<div class="fb-ev"><span>${esc(m.who)}: ${esc(m.body)}</span><time>${esc(m.when)}</time></div>`
            : `<div class="fb-msg${m.kind === 'note' ? ' is-note' : m.reporter ? '' : ' is-me'}"><b>${esc(m.who)}${m.kind === 'note' ? ' · Internal note' : m.reporter ? ' · Reporter' : ''}</b><p>${esc(m.body)}</p><time>${esc(m.when)}</time></div>`).join('') || '<div class="text-muted small">No activity yet.</div>';
        reply.hidden = !FBA.canManage;
        drawGh();
        const i = items.findIndex(y => y.id === x.id);
        if (i >= 0) items[i] = x; else items.unshift(x);
        draw();
    }
    function changes() {
        const o = {}, x = cur.item;
        KEYS.forEach(k => { const v = edit.elements.namedItem(k).value; if (v !== String(x[k])) o[k] = v; });
        const dup = edit.elements.namedItem('duplicate_of').value.replace(/\D/g, '');
        if (edit.elements.namedItem('status').value === 'duplicate' ? +dup !== x.duplicate_of || o.status : x.duplicate_of) o.duplicate_of = dup;
        return o;
    }
    function onEdit() {
        const st = edit.elements.namedItem('status').value;
        edit.querySelector('.fb-dup').hidden = st !== 'duplicate';
        $('faUserWord').textContent = FBA.userWord[st];
        $('faSave').disabled = !FBA.canManage || !Object.keys(changes()).length;
    }
    edit.addEventListener('input', onEdit);
    const dirty = () => cur && (Object.keys(changes()).length > 0 || box.value.trim() !== '');
    const leave = () => dirty() ? ask({ title: 'Discard unsaved changes?', message: 'Your changes or message for ' + cur.item.ref + ' are not saved yet.', confirmText: 'Discard', variant: 'warning' }) : Promise.resolve(true);
    el.addEventListener('hide.bs.modal', e => { if (sure || !dirty()) return; e.preventDefault(); leave().then(ok => { if (ok) { sure = true; modal.hide(); } }); });
    el.addEventListener('hidden.bs.modal', () => { sure = false; cur = null; box.value = ''; });
    const run = (p, btn, keep) => { if (btn) btn.disabled = true; return p.then(d => { if (d.item) fill(d, keep); if (d.message) toast(d.message, 'success'); return d; }).catch(e => { toast(e.message, 'danger'); throw e; }).finally(() => { if (btn) btn.disabled = false; if (cur) onEdit(); }); };
    edit.addEventListener('submit', e => { e.preventDefault(); run(api('update', Object.assign({ id: cur.item.id }, changes())), $('faSave')).catch(() => {}); });
    reply.querySelectorAll('[data-kind]').forEach(b => b.addEventListener('click', () => {
        kind = b.dataset.kind;
        reply.querySelectorAll('[data-kind]').forEach(y => y.classList.toggle('active', y === b));
        reply.classList.toggle('is-note', kind === 'note');
        reply.querySelector('[type=submit]').textContent = kind === 'note' ? 'Add note' : 'Send reply';
    }));
    reply.addEventListener('submit', e => { e.preventDefault(); if (box.value.trim()) run(api('message', { id: cur.item.id, kind, body: box.value }), reply.querySelector('[type=submit]'), true).then(() => { box.value = ''; }).catch(() => {}); });
    paint = nav(el, table, () => cur ? cur.item.id : 0, id => leave().then(ok => { if (ok) open(id); }));
    function open(id) {
        id = +id;
        api('aget', { id }).then(d => { box.value = ''; fill(d); modal.show(); el.querySelector('.modal-body').scrollTop = 0; document.dispatchEvent(new CustomEvent('itsm:opened', { detail: { g: 'feedback', ids: [id] } })); }).catch(e => toast(e.message, 'danger'));
    }

    /* ---------- GITHUB ---------- */
    function drawGh() {
        const x = cur.item, url = 'https://github.com/' + cur.repo + '/issues/' + x.gh_number;
        $('faGh').innerHTML = !FBA.canRepo ? (x.gh_number ? gh(x) : '<span class="text-muted">No GitHub issue.</span>')
            : x.gh_number ? `<div class="d-flex align-items-center gap-2 mb-2">${gh(x)}<span class="small text-muted">${esc(x.gh_state === 'closed' ? 'Closed' : 'Open')}${cur.gh_checked ? ' · checked ' + esc(cur.gh_checked) : ''}</span></div>
                <div class="d-flex flex-wrap gap-2"><a class="btn btn-sm btn-outline-secondary" href="${esc(url)}" target="_blank" rel="noopener">Open on GitHub</a><button type="button" class="btn btn-sm btn-outline-secondary" data-gh="refresh">Refresh</button><button type="button" class="btn btn-sm btn-outline-secondary" data-gh="${x.gh_state === 'closed' ? 'reopen' : 'close'}">${x.gh_state === 'closed' ? 'Reopen' : 'Close'} issue</button><button type="button" class="btn btn-sm btn-outline-danger" data-gh="unlink">Unlink</button></div>`
            : `<div class="d-flex flex-wrap gap-2"><button type="button" class="btn btn-sm btn-primary" data-gh="create"><i class="bi bi-github me-1"></i>Create GitHub issue</button><div class="input-group input-group-sm fb-gh-link"><input class="form-control" id="faGhNo" placeholder="Issue no." aria-label="Existing issue number"><button type="button" class="btn btn-outline-secondary" data-gh="link">Link</button></div></div>`;
    }
    $('faGh').addEventListener('click', e => {
        const b = e.target.closest('[data-gh]');
        if (!b) return;
        const id = cur.item.id, a = b.dataset.gh, no = cur.item.gh_number;
        if (a === 'create') {
            b.disabled = true;
            api('gh_draft', { id }).then(d => {
                info = d.info;
                $('ghTitle').value = d.draft.title; $('ghBody').value = d.draft.body; $('ghLabel').value = d.draft.label;
                $('faGhRepo').textContent = info.repo;
                $('faGhWarn').innerHTML = (info.public ? '<b>Public repository.</b> Anyone on the internet can read this issue. Known names, contacts and internal addresses were removed. Attachments are not sent.' : '<b>Private repository.</b> Attachments are not sent.')
                    + (info.connected ? '' : ' ' + esc(info.error && info.error !== 'GitHub is not connected.' ? info.error : 'GitHub is not connected yet: it opens in a new tab with this text, then link the issue number here.'));
                $('faGhGo').textContent = info.connected ? 'Create issue' : 'Continue on GitHub';
                $('ghOk').checked = false;
                $('faGhOkWrap').hidden = !info.public;
                sync();
                ghModal.show();
            }).catch(x => toast(x.message, 'danger')).finally(() => { b.disabled = false; });
        }
        if (a === 'link') run(api('gh_link', { id, number: $('faGhNo').value }), b, true).catch(() => {});
        if (a === 'refresh') run(api('gh_refresh', { id }), b, true).catch(() => {});
        if (a === 'close' || a === 'reopen') ask({ title: (a === 'close' ? 'Close' : 'Reopen') + ' issue #' + no + '?', message: 'This changes the issue on GitHub.', confirmText: a === 'close' ? 'Close issue' : 'Reopen issue', variant: 'primary' }).then(ok => { if (ok) run(api('gh_state', { id, to: a === 'close' ? 'closed' : 'open' }), b, true).catch(() => {}); });
        if (a === 'unlink') ask({ title: 'Unlink issue #' + no + '?', message: 'The issue on GitHub is not deleted.', confirmText: 'Unlink', variant: 'warning' }).then(ok => { if (ok) run(api('gh_unlink', { id }), b, true).catch(() => {}); });
    });
    const sync = () => { $('faGhGo').disabled = !!(info && info.public && !$('ghOk').checked); };
    $('ghOk').addEventListener('change', sync);
    $('faGhForm').addEventListener('submit', e => {
        e.preventDefault();
        const title = $('ghTitle').value.trim(), body = $('ghBody').value.trim();
        if (!title || !body) { toast('Enter the title and body.', 'warning'); return; }
        if (!info.connected) {
            window.open('https://github.com/' + info.repo + '/issues/new?' + new URLSearchParams({ title, body: body.slice(0, 5000), labels: $('ghLabel').value }), '_blank', 'noopener');
            ghModal.hide();
            toast('After you submit on GitHub, type the issue number here and click Link.', 'info');
            return;
        }
        run(api('gh_create', { id: cur.item.id, title, body, label: $('ghLabel').value, public_ok: $('ghOk').checked ? 1 : '' }), $('faGhGo'), true).then(() => ghModal.hide()).catch(() => {});
    });

    document.addEventListener('fb:sent', () => { f.reset(); load(); });
    document.addEventListener('visibilitychange', () => { if (!document.hidden) load(); });
    load().then(() => links(open, load));
});
