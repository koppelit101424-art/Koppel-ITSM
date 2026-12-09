/*
 * ============================================================================
 *  ADMIN VIEW TICKET POP-UP - galaw
 * ============================================================================
 *  ANO ITO : Galaw ng #aTicketModal (admin/ticket/includes/ticket_view_modal.php):
 *              1. ATicketView.open(id, ids): kukunin ang ticket (?ajax=get_ticket);
 *                 ‹ › / Alt+← → para sa ibang ticket sa listahan
 *              2. Conversation: TicketChat (ticket_chat.js) - reply, files, history
 *              3. Realtime: TicketLive -> realtime hub (walang polling)
 *              4. Sidebar: Change status at Assign (nasa loob, hindi pangalawang
 *                 modal), Category / Priority / Urgency / Impact, Assign to me
 *              5. Activity + internal notes; SLA countdown sa header
 *
 *  GAMIT   : <script src="../assets/js/ticket_chat.js"></script>
 *            <script src="../assets/js/admin_ticket_view.js"></script>
 *            ATicketView.open(5, [5, 9, 12]);
 *
 *  DATA    : GET  ?ajax=get_ticket | ticket_delta | get_messages
 *            POST ?ajax=send_message
 *            POST ?page=ticket/includes/update_ticket_field  (status, field, comment_only)
 *            POST ?page=ticket/includes/reassign_ticket
 *
 *  OUTPUT  : window.ATicketView = { open, close }
 *            Event "aticket:changed" (detail.id) kapag may binago dito
 * ============================================================================
 */
(function () {
    const modalEl = document.getElementById('aTicketModal');
    if (!modalEl || !window.TicketChat) return;

    const { esc, initials, cap, readJson } = window.TicketUI;
    const $ = id => document.getElementById(id);
    const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    const toast = (m, t) => window.showToast ? showToast(m, t) : alert(m);
    const timeline = $('tvTimeline');

    let tid = 0, ticket = null, me = 0, logIds = new Set(), list = [], hideWhenShown = false, slaTimer = null;

    const CATS = {
        incident: ['fa-triangle-exclamation', 'tk-c-incident', 'Incident'],
        service:  ['fa-screwdriver-wrench',   'tk-c-service',  'Service'],
        change:   ['fa-arrows-rotate',        'tk-c-change',   'Change'],
        material: ['fa-cart-shopping',        'tk-c-material', 'Material']
    };
    const statusMeta = s => ((window.ATICKETS || {}).meta || {})[s] || ['blue', 'fa-circle'];
    const changed = () => modalEl.dispatchEvent(new CustomEvent('aticket:changed', { bubbles: true, detail: { id: tid } }));

    const originCard = t => `<div class="tv-origin">
            <div class="tv-origin-head"><span class="tk-avatar">${esc(initials(t.requester))}</span><span><b>${esc(t.requester)}</b> opened this ticket · ${esc(t.created)}</span></div>
            <div class="tv-origin-topic">${esc(t.subject)}${t.subject_details ? ' › ' + esc(t.subject_details) : ''}</div>
            <div class="tv-origin-text">${esc(t.issue)}</div>
        </div>`;

    const chat = TicketChat(modalEl, {
        messagesUrl: '?ajax=get_messages',
        sendUrl: '?ajax=send_message',
        searchUrl: '?ajax=search_messages',
        pinUrl: '?ajax=pin_message',
        onShowChat: () => setTab('chat'),
        toast,
        origin: originCard,
        emptyText: 'No messages yet. Reply to the requester below.',
        onPreview: f => openViewer(f)
    });

    const live = TicketLive({
        onState: setLive,
        onDelta: d => {
            if (!d.ticket || d.ticket.id !== tid) return;
            document.dispatchEvent(new CustomEvent('ticket:opened', { detail: { id: tid } }));     // nakikita ngayon: basa na
            chat.addLive(d.messages || [], false);
            if (d.pins) chat.setPins(d.pins);
            if (d.rates) chat.setRates(d.rates);
            if (d.logs && d.logs.length) appendLogs(d.logs);
            const before = ticket ? ticket.status + '|' + ticket.assigned_id + '|' + ticket.priority : '';
            renderTicket(d.ticket);
            if (before && before !== d.ticket.status + '|' + d.ticket.assigned_id + '|' + d.ticket.priority) changed();
        }
    });

    /* =====================================================================
       RENDER
       ===================================================================== */
    function renderTicket(t) {
        ticket = t;
        $('tvNo').textContent = t.number;
        $('tvTitle').textContent = t.subject + (t.subject_details ? ' — ' + t.subject_details : '');
        const m = statusMeta(t.status);
        const st = $('tvStatus');
        st.className = 'lmr-status lmr-tone-' + m[0];
        st.innerHTML = `<i class="fa-solid ${m[1]} me-1"></i>${esc(cap(t.status))}`;
        $('atvPrio').innerHTML = `<span class="tk-prio tk-p-${esc(t.priority)}">${esc(cap(t.priority))}</span>`;

        // Requester
        $('atvReqAvatar').textContent = initials(t.requester);
        $('atvReqName').textContent = t.requester || '—';
        $('atvReqSub').textContent = [t.department, t.email].filter(Boolean).join(' · ');

        // Status / Assignee
        const sBtn = $('atvStatusBtn');
        sBtn.innerHTML = `<span class="lmr-status lmr-tone-${m[0]}"><i class="fa-solid ${m[1]} me-1"></i>${esc(cap(t.status))}</span>` +
            (t.can_status && t.flow.length ? '<i class="fa-solid fa-chevron-down at-caret"></i>' : '');
        sBtn.disabled = !t.can_status || !t.flow.length;
        const aBtn = $('atvAssignBtn');
        aBtn.title = t.assignee || 'Unassigned';
        aBtn.innerHTML = (t.assignee
            ? `<span class="tk-who"><span class="tk-avatar">${esc(initials(t.assignee))}</span><span class="atv-name">${esc(t.assignee)}</span></span>`
            : '<span class="tk-who is-none"><span class="tk-avatar"><i class="fa-solid fa-user-plus"></i></span>Unassigned</span>') +
            (t.can_reassign ? '<i class="fa-solid fa-chevron-down at-caret"></i>' : '');
        aBtn.disabled = !t.can_reassign;
        $('atvTake').classList.toggle('d-none', !t.can_reassign || t.is_mine);

        // Sagot ng customer: Resolved -> puwedeng i-Resolve; kung hindi -> Close lang
        // (Settings > Tickets: always | ask | off)
        const cf = $('atvConfirm');
        const showCf = t.confirm_mode !== 'off' && (t.can_confirm || t.can_ask);
        cf.classList.toggle('d-none', !showCf);
        if (showCf) {
            const c = t.can_confirm ? t.confirm : '';
            const askBtn = t.can_ask && c !== 'resolved'
                ? `<button type="button" class="atv-ask" id="atvAsk"><i class="fa-regular fa-circle-question me-1"></i>${t.can_confirm ? 'Ask again' : 'Ask customer'}</button>` : '';
            cf.className = 'atv-confirm ' + (c === 'resolved' ? 'is-ok' : c === 'not resolved' ? 'is-no' : 'is-wait');
            cf.innerHTML = (c === 'resolved'
                ? '<i class="fa-solid fa-circle-check"></i><span>Customer says <b>Resolved</b>. You can now resolve this ticket.</span>'
                : c === 'not resolved'
                    ? '<i class="fa-solid fa-circle-xmark"></i><span>Customer says <b>Not resolved</b>. Until they say Resolved, this ticket can only be closed.</span>'
                    : t.can_confirm
                        ? '<i class="fa-regular fa-clock"></i><span>Waiting for the customer to mark it <b>Resolved</b>. Until then it can only be closed.</span>'
                        : '<i class="fa-regular fa-circle-question"></i><span>When you think it is fixed, ask the customer. Resolve unlocks once they say <b>Resolved</b>.</span>')
                + askBtn;
        }

        renderReopen(t);

        // Fields
        const setSel = (id, v) => {
            const el = $(id);
            if (![...el.options].some(o => o.value.toLowerCase() === String(v).toLowerCase()) && v) el.add(new Option(cap(v), v));
            [...el.options].forEach(o => { o.selected = o.value.toLowerCase() === String(v).toLowerCase(); });
            el.disabled = !t.can_edit;
            el.dataset.current = el.value;
        };
        setSel('atvCategory', t.category);
        setSel('atvPriority', t.priority);
        setSel('atvUrgency', t.urgency || 'medium');
        setSel('atvImpact', t.impact || 'Individual');
        const lock = $('atvLockNote');
        const lockMsg = t.status === 'closed' ? 'This ticket is closed.'
            : !t.is_mine ? 'Assign the ticket to yourself to change its status and details.' : '';
        lock.classList.toggle('d-none', !lockMsg);
        lock.querySelector('span').textContent = lockMsg;
        if (!t.can_status) togglePanel('status', false);
        if (!t.can_reassign) togglePanel('assign', false);

        // Request
        const cat = CATS[t.category] || ['fa-ticket', '', cap(t.category)];
        $('tvDetails').innerHTML = `
            <dt>Category</dt><dd><span class="tk-cat ${cat[1]}"><i class="fa-solid ${cat[0]}"></i>${esc(cat[2])}</span></dd>
            <dt>Topic</dt><dd>${esc(t.subject)}${t.subject_details ? `<br><small class="text-muted">${esc(t.subject_details)}</small>` : ''}</dd>
            <dt>Created</dt><dd>${esc(t.created)}</dd>`;
        const lmr = $('atvLmr');
        lmr.classList.toggle('d-none', t.category !== 'material');
        lmr.href = `?page=ticket/requests&create=1&ticket_id=${t.id}`;

        // Composer
        $('tvComposer').classList.toggle('d-none', !t.can_reply);
        $('tvHint').classList.toggle('d-none', !t.can_reply);
        const note = $('tvClosedNote');
        note.classList.toggle('d-none', t.can_reply);
        note.querySelector('span').textContent = t.chat_why || (t.status === 'closed' ? 'This ticket is closed.' : "You don't have permission to reply.");
        chat.setTicket(t, t.can_reply);
        $('atvNoteForm').classList.toggle('d-none', !t.can_note);

        // Rating
        const rated = $('tvRated');
        // PRIVATE ang rating ng customer: sa CSAT / DSAT ng Performance page lang makikita
        rated.classList.add('d-none');
        rated.innerHTML = '';

        startSla();
    }

    function renderAttachments(items) {
        $('tvAttCount').textContent = items.length;
        $('tvFiles').innerHTML = TicketUI.attTiles(items);   // maliit na preview; click = view
        $('tvFiles').dataset.list = JSON.stringify(items);
    }

    function logItem(l) {
        const icon = { status: 'fa-flag', assign: 'fa-user-check', note: 'fa-comment-dots', field: 'fa-pen' }[l.kind] || 'fa-pen';
        let text;
        if (l.kind === 'assign') text = `<b>${esc(l.who)}</b> assigned the ticket to <b>${esc(l.to || 'Unassigned')}</b>`;
        else if (l.kind === 'note') text = `<b>${esc(l.who)}</b> added ${l.private ? 'an internal note' : 'a note'}`;
        else text = `<b>${esc(l.who)}</b> changed ${esc(l.field)}` + (l.from ? ` from <span class="tv-from">${esc(cap(l.from))}</span>` : '') + ` to <b>${esc(cap(l.to))}</b>`;
        if (l.private) text += '<span class="tv-ev-private">Internal</span>';
        const tone = l.kind === 'status' ? (statusMeta(String(l.to).toLowerCase())[0]) : (l.private ? 'amber' : '');
        const showNote = l.comment && !(l.kind === 'assign' && /transferred the ticket/i.test(l.comment));
        return `<li class="tv-ev${l.private ? ' is-private' : ''}">
            <span class="tv-ev-icon${tone ? ' lmr-tone-' + tone : ''}"><i class="fa-solid ${l.private ? 'fa-lock' : icon}"></i></span>
            <div class="tv-ev-body">${text}${showNote ? `<div class="tv-ev-note">${esc(l.comment)}</div>` : ''}<div class="tv-ev-when">${esc(l.when)}</div></div>
        </li>`;
    }
    function appendLogs(items) {
        const html = [];
        items.forEach(l => { if (logIds.has(l.id)) return; logIds.add(l.id); if (!l.skip) html.push(logItem(l)); });
        if (html.length) {
            const empty = timeline.querySelector('.tv-empty');
            if (empty) empty.remove();
            timeline.insertAdjacentHTML('afterbegin', html.reverse().join(''));
        }
        $('tvLogCount').textContent = timeline.querySelectorAll('.tv-ev').length;
        if (!timeline.children.length) timeline.innerHTML = '<li class="tv-empty"><i class="fa-solid fa-clock-rotate-left"></i>No activity yet.</li>';
    }

    function setLive(state) {
        const el = $('tvLive');
        el.dataset.state = state;
        el.querySelector('.tv-live-text').textContent = { live: 'Live', wait: 'Connecting…', off: 'Offline · retry' }[state];
    }
    $('tvLive').addEventListener('click', () => { if ($('tvLive').dataset.state === 'off') live.retry(); });

    /* =====================================================================
       SLA COUNTDOWN (lokal na orasan lang; pareho ng lumang view_ticket)
       ===================================================================== */
    function startSla() {
        clearInterval(slaTimer);
        const el = $('atvSla');
        if (!ticket) { el.textContent = ''; return; }
        if (ticket.status === 'closed') {
            el.dataset.state = 'rated';
            el.innerHTML = ticket.rating > 0 ? `<i class="fa-solid fa-star"></i> ${ticket.rating}/5` : '<i class="fa-regular fa-star"></i> Not rated';
            return;
        }
        if (['resolved', 'canceled'].includes(ticket.status)) { el.textContent = ''; return; }
        const sla = ticket.sla || {};
        const deadline = new Date(sla.deadline);
        const days = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
        const tick = () => {
            const now = new Date();
            const pad = n => String(n).padStart(2, '0');
            const today = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
            const [sh, sm] = String(sla.start || '07:30').split(':').map(Number);
            const [eh, em] = String(sla.end || '18:00').split(':').map(Number);
            const mins = now.getHours() * 60 + now.getMinutes();
            const working = !sla.days || !Object.keys(sla.days).length || +sla.days[days[now.getDay()]] === 1;
            let pause = '';
            if (ticket.status === 'pending') pause = 'Paused';
            else if ((sla.holidays || []).includes(today)) pause = 'Holiday';
            else if (!working) pause = 'Non-working day';
            else if (mins < sh * 60 + sm || mins > eh * 60 + em) pause = 'Outside business hours';
            const diff = Math.floor((deadline - now) / 1000);
            const hms = diff <= 0 ? '00:00:00' : `${pad(Math.floor(diff / 3600))}:${pad(Math.floor(diff % 3600 / 60))}:${pad(diff % 60)}`;
            if (diff <= 0) { el.dataset.state = 'breach'; el.innerHTML = '<i class="fa-solid fa-triangle-exclamation"></i> SLA exceeded'; return; }
            el.dataset.state = pause ? 'paused' : diff < 3600 * 2 ? 'warn' : 'ok';
            el.innerHTML = `<i class="fa-regular fa-clock"></i> ${hms}${pause ? ' · ' + pause : ''}`;
        };
        tick();
        slaTimer = setInterval(tick, 1000);
    }

    /* =====================================================================
       BUKSAN / ISARA / ‹ ›
       ===================================================================== */
    function reset() {
        live.stop();
        clearInterval(slaTimer);
        ticket = null; logIds = new Set();
        $('tvNo').textContent = '—';
        $('tvTitle').textContent = 'Loading…';
        $('tvStatus').textContent = '';
        $('atvPrio').innerHTML = '';
        $('atvSla').textContent = '';
        $('tvLogCount').textContent = $('tvAttCount').textContent = $('tvChatCount').textContent = '0';
        timeline.innerHTML = '';
        $('tvDetails').innerHTML = '<div class="tv-skel"></div><div class="tv-skel"></div>';
        $('tvFiles').innerHTML = '';
        $('tvRated').classList.add('d-none');
        $('atvNote').value = '';
        $('atvNoteSave').disabled = true;
        togglePanel('status', false);
        togglePanel('assign', false);
        chat.reset();
        closeViewer();
        setTab('chat');
        setLive('wait');
    }

    function updateNav() {
        const i = list.indexOf(tid);
        $('atvPrev').disabled = i <= 0;
        $('atvNext').disabled = i < 0 || i >= list.length - 1;
        $('atvPrev').classList.toggle('d-none', list.length < 2);
        $('atvNext').classList.toggle('d-none', list.length < 2);
        $('atvCounter').textContent = i >= 0 && list.length > 1 ? `${i + 1} / ${list.length}` : '';
    }

    function load(id) {
        reset();
        tid = id;
        updateNav();
        fetch(`?ajax=get_ticket&ticket_id=${id}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(res => readJson(res, 'Could not load the ticket.'))
            .then(d => {
                if (id !== tid) return;
                me = d.me;
                // Nabasa na (server: tn_mark_seen) -> alisin ang NEW / UPDATED sa listahan
                document.dispatchEvent(new CustomEvent('ticket:opened', { detail: { id } }));
                renderTicket(d.ticket);
                renderAttachments(d.attachments);
                chat.load({ ticket: d.ticket, messages: d.messages, pins: d.pins, has_before: d.has_before, msg_total: d.msg_total, me: d.me, canReply: d.ticket.can_reply });
                appendLogs(d.logs);
                live.start(d.realtime && d.realtime.url, d.cursor, `?ajax=ticket_delta&ticket_id=${id}`);
                if (modalEl.classList.contains('show')) chat.autoGrow();
            })
            .catch(err => {
                if (id !== tid) return;
                toast(err.message, 'danger');
                if (modal._isTransitioning) hideWhenShown = true; else modal.hide();
            });
    }

    function open(id, ids) {
        id = parseInt(id, 10);
        if (!id) return;
        list = (ids || []).map(Number).filter(Boolean);
        hideWhenShown = false;
        load(id);
        modal.show();
    }
    function go(step) {
        const i = list.indexOf(tid);
        const next = list[i + step];
        if (next) load(next);
    }
    $('atvPrev').addEventListener('click', () => go(-1));
    $('atvNext').addEventListener('click', () => go(1));
    modalEl.addEventListener('keydown', e => {
        if (!e.altKey || !['ArrowLeft', 'ArrowRight'].includes(e.key)) return;
        e.preventDefault();
        go(e.key === 'ArrowLeft' ? -1 : 1);
    });

    modalEl.addEventListener('shown.bs.modal', () => {
        if (hideWhenShown) { hideWhenShown = false; modal.hide(); return; }
        chat.autoGrow();
        chat.toBottom();
    });
    modalEl.addEventListener('hidden.bs.modal', () => { document.dispatchEvent(new CustomEvent('ticket:closed')); live.stop(); clearInterval(slaTimer); tid = 0; });

    function setTab(name) {
        const wasChat = !!modalEl.querySelector('[data-tv-pane="chat"].active');
        modalEl.querySelectorAll('[data-tv-tab]').forEach(b => {
            const on = b.dataset.tvTab === name;
            b.classList.toggle('active', on);
            b.setAttribute('aria-selected', on);
        });
        modalEl.querySelectorAll('[data-tv-pane]').forEach(p => p.classList.toggle('active', p.dataset.tvPane === name));
        if (name === 'chat' && !wasChat) chat.toBottom();   // galing sa ibang tab lang (hindi sa jump ng search / pin)
    }
    modalEl.querySelectorAll('[data-tv-tab]').forEach(b => b.addEventListener('click', () => setTab(b.dataset.tvTab)));

    // Requester: full profile sa bagong tab (hindi puwedeng magpatong ang dalawang modal)
    $('atvRequester').addEventListener('click', () => {
        if (ticket && ticket.user_id) window.open(`?page=organization/includes/user_assets&user_id=${ticket.user_id}`, '_blank', 'noopener');
    });

    /* =====================================================================
       SAVE HELPERS
       ===================================================================== */
    const postJson = (url, body) => fetch(url, {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body)
    }).then(res => readJson(res, 'Could not save the change.'));

    function afterSave(msg) {
        if (msg) toast(msg, 'success');
        live.sync();           // kunin agad ang bagong estado (darating din ang realtime signal)
        changed();
    }

    function togglePanel(name, on) {
        const panel = $(name === 'status' ? 'atvStatusPanel' : 'atvAssignPanel');
        panel.classList.toggle('d-none', !on);
    }
    modalEl.querySelectorAll('[data-atv-cancel]').forEach(b => b.addEventListener('click', () => togglePanel(b.dataset.atvCancel, false)));

    /* ---------- Change status (inline) ---------- */
    $('atvStatusBtn').addEventListener('click', () => {
        if (!ticket || !ticket.can_status) return;
        const opts = $('atvStatusOptions');
        opts.innerHTML = ticket.flow.map(s => {
            const m = statusMeta(s);
            return `<label class="lmr-status-option lmr-tone-${m[0]}"><input type="radio" name="atv_status" value="${esc(s)}"><i class="fa-solid ${m[1]}"></i> ${esc(cap(s))}</label>`;
        }).join('');
        $('atvStatusComment').value = '';
        $('atvStatusComment').classList.remove('is-invalid');
        $('atvStatusPublic').checked = true;
        togglePanel('assign', false);
        togglePanel('status', $('atvStatusPanel').classList.contains('d-none'));
    });
    $('atvStatusSave').addEventListener('click', () => {
        const picked = $('atvStatusOptions').querySelector('input:checked');
        const comment = $('atvStatusComment').value.trim();
        if (!picked) { toast('Choose the new status.', 'warning'); return; }
        if (!comment) { $('atvStatusComment').classList.add('is-invalid'); $('atvStatusComment').focus(); return; }
        const btn = $('atvStatusSave');
        window.itsmBusy && itsmBusy(btn, true);
        postJson('?page=ticket/includes/update_ticket_field', {
            ticket_id: tid, field: 'status', value: picked.value, comment, is_public: $('atvStatusPublic').checked ? 1 : 0
        })
            .then(() => { togglePanel('status', false); afterSave(`Status changed to ${cap(picked.value)}.`); })
            .catch(err => toast(err.message, 'danger'))
            .finally(() => { window.itsmBusy && itsmBusy(btn, false); });
    });

    /* ---------- Ask customer: "Naayos na ba?" (Settings > Tickets: mode 'ask') ---------- */
    $('atvConfirm').addEventListener('click', e => {
        const b = e.target.closest('#atvAsk');
        if (!b || !tid) return;
        b.disabled = true;
        postJson('?page=ticket/includes/update_ticket_field', { ticket_id: tid, field: 'ask_confirm' })
            .then(() => toast('The customer was asked to confirm.', 'success'))
            .catch(err => { toast(err.message, 'danger'); b.disabled = false; });
    });

    /* ---------- Request to reopen ng customer: Reopen / Decline (laging may reason) ----------
     *  Reason: sa Decline lang (para alam ng customer kung bakit; hindi magamit na pang-skip ng pila).
     *  Nakikita ng customer ang reason. (shared/helpers/ticket_flow.php -> tf_reopen_decide)
     */
    const REOPEN_MIN = 10;
    function renderReopen(t) {
        const box = $('atvReopen');
        const r = t.reopen || {};
        const p = r.pending;
        const lastHtml = r.last && t.can_reopen
            ? `<div class="atv-reopen-last">Last request was <b>${esc(r.last.decision)}</b> by ${esc(r.last.by)}${r.last.reason ? `: “${esc(r.last.reason)}”` : '.'}</div>` : '';
        if (!p) {
            box.dataset.key = '';
            box.classList.toggle('d-none', !lastHtml);
            box.className = 'atv-reopen is-done' + (lastHtml ? '' : ' d-none');
            box.innerHTML = lastHtml;
            return;
        }
        const key = p.at + '|' + p.reason + '|' + (t.can_decide_reopen ? 1 : 0);
        if (box.dataset.key === key && !box.classList.contains('d-none')) return;   // nagta-type pa: huwag burahin
        box.dataset.key = key;
        box.className = 'atv-reopen';
        box.innerHTML = `<div class="atv-reopen-head"><i class="fa-solid fa-rotate-left"></i><span><b>${esc(t.requester || 'The customer')}</b> asks to reopen this ticket<small>${esc(p.at)}</small></span></div>
            <div class="atv-reopen-why">“${esc(p.reason)}”</div>
            ${t.can_decide_reopen ? `
            <textarea class="form-control form-control-sm" id="atvReopenReason" rows="2" maxlength="1000" placeholder="Reason for declining (the customer will see this)"></textarea>
            <div class="atv-reopen-foot">
                <small class="atv-reopen-hint" id="atvReopenHint">A reason is needed only to decline.</small>
                <button type="button" class="atv-reopen-btn is-no" data-atv-reopen="decline" disabled><i class="fa-solid fa-xmark me-1"></i>Decline</button>
                <button type="button" class="atv-reopen-btn is-ok" data-atv-reopen="reopen"><i class="fa-solid fa-rotate-left me-1"></i>Reopen</button>
            </div>` : '<small class="atv-reopen-hint">Only the assigned IT staff can reopen or decline.</small>'}
            ${lastHtml}`;
    }
    $('atvReopen').addEventListener('input', e => {
        if (e.target.id !== 'atvReopenReason') return;
        const n = e.target.value.trim().length;
        $('atvReopen').querySelector('[data-atv-reopen="decline"]').disabled = n < REOPEN_MIN;   // Decline lang ang may reason
        $('atvReopenHint').textContent = n < REOPEN_MIN ? `To decline, write a reason (${n}/${REOPEN_MIN} characters).` : 'The customer will see this reason.';
    });
    $('atvReopen').addEventListener('click', e => {
        const b = e.target.closest('[data-atv-reopen]');
        if (!b || !tid) return;
        const reason = $('atvReopenReason').value.trim();
        const decision = b.dataset.atvReopen;
        if (decision === 'decline' && reason.length < REOPEN_MIN) return;
        $('atvReopen').querySelectorAll('button, textarea').forEach(x => { x.disabled = true; });
        postJson('?page=ticket/includes/update_ticket_field', { ticket_id: tid, field: 'reopen_decision', value: decision, comment: reason })
            .then(() => { $('atvReopen').dataset.key = ''; afterSave(decision === 'reopen' ? 'Ticket reopened.' : 'Reopen request declined.'); })
            .catch(err => {
                toast(err.message, 'danger');
                $('atvReopen').querySelectorAll('button, textarea').forEach(x => { x.disabled = false; });
                $('atvReopenReason').dispatchEvent(new Event('input', { bubbles: true }));   // Decline: balik sa tamang estado
            });
    });

    /* ---------- Assign (inline) + Assign to me ---------- */
    const aList = $('atvAssignList');
    function filterPeople(q) {
        q = q.trim().toLowerCase();
        aList.querySelectorAll('.at-person-opt').forEach(l => l.classList.toggle('d-none', !!q && !l.dataset.name.includes(q)));
    }
    $('atvAssignBtn').addEventListener('click', () => {
        if (!ticket || !ticket.can_reassign) return;
        $('atvAssignSearch').value = '';
        filterPeople('');
        aList.querySelectorAll('.at-person-opt').forEach(l => {
            const inp = l.querySelector('input');
            const cur = +inp.value === (ticket.assigned_id || 0);
            l.classList.toggle('is-current', cur);
            inp.checked = cur;
        });
        $('atvAssignSave').disabled = true;
        $('atvAssignHint').innerHTML = '';
        togglePanel('status', false);
        const opening = $('atvAssignPanel').classList.contains('d-none');
        togglePanel('assign', opening);
        if (opening) $('atvAssignSearch').focus();
    });
    $('atvAssignSearch').addEventListener('input', e => filterPeople(e.target.value));
    aList.addEventListener('change', () => {
        const v = +(aList.querySelector('input:checked') || {}).value || 0;
        $('atvAssignSave').disabled = v === (ticket.assigned_id || 0);
        $('atvAssignSave').textContent = v ? 'Assign' : 'Unassign';
        $('atvAssignHint').innerHTML = !ticket.assigned_id && v ? '<i class="fa-solid fa-circle-info"></i>Status will change to <b>In Progress</b>.'
            : ticket.assigned_id && !v ? '<i class="fa-solid fa-circle-info"></i>Status will change to <b>Waiting For Support</b>.' : '';
    });
    function assign(adminId, btn) {
        window.itsmBusy && itsmBusy(btn, true);
        return fetch('?page=ticket/includes/reassign_ticket', {
            method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' },
            body: new URLSearchParams({ ticket_id: tid, admin_id: adminId })
        })
            .then(res => readJson(res, 'Could not update the assignment.'))
            .then(r => { togglePanel('assign', false); afterSave(r.message); })
            .catch(err => toast(err.message, 'danger'))
            .finally(() => { window.itsmBusy && itsmBusy(btn, false); });
    }
    $('atvAssignSave').addEventListener('click', e => assign(+(aList.querySelector('input:checked') || {}).value || 0, e.currentTarget));
    $('atvTake').addEventListener('click', e => { if (me) assign(me, e.currentTarget); });

    /* ---------- Category / Priority / Urgency / Impact ---------- */
    modalEl.querySelectorAll('.atv-field').forEach(sel => sel.addEventListener('change', () => {
        if (!ticket || !ticket.can_edit) return;
        const prev = sel.dataset.current;
        postJson('?page=ticket/includes/update_ticket_field', { ticket_id: tid, field: sel.dataset.field, value: sel.value })
            .then(() => { sel.dataset.current = sel.value; afterSave(`${sel.previousElementSibling ? sel.previousElementSibling.textContent : 'Field'} updated.`); })
            .catch(err => { sel.value = prev; toast(err.message, 'danger'); });
    }));

    /* ---------- Internal note ---------- */
    $('atvNote').addEventListener('input', e => { $('atvNoteSave').disabled = !e.target.value.trim(); });
    $('atvNote').addEventListener('keydown', e => {
        if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); $('atvNoteForm').requestSubmit(); }
    });
    $('atvNoteForm').addEventListener('submit', e => {
        e.preventDefault();
        const text = $('atvNote').value.trim();
        if (!text || !tid) return;
        const btn = $('atvNoteSave');
        window.itsmBusy && itsmBusy(btn, true);
        postJson('?page=ticket/includes/update_ticket_field', { ticket_id: tid, field: 'comment_only', comment: text, is_public: 0 })
            .then(() => { $('atvNote').value = ''; btn.disabled = true; afterSave(); })
            .catch(err => toast(err.message, 'danger'))
            .finally(() => { window.itsmBusy && itsmBusy(btn, false); btn.disabled = !$('atvNote').value.trim(); });
    });

    /* =====================================================================
       ATTACHMENT PREVIEW (nasa loob ng pop-up)
       ===================================================================== */
    function closeViewer() { $('tvViewer').classList.add('d-none'); $('tvViewerBody').innerHTML = ''; }
    function openViewer(a) {
        $('tvViewerName').textContent = a.name;
        $('tvViewerDl').href = a.url;
        $('tvViewerBody').innerHTML = a.kind === 'image' ? `<img src="${esc(a.url)}" alt="${esc(a.name)}">`
            : a.kind === 'pdf' ? `<iframe src="${esc(a.url)}" title="${esc(a.name)}"></iframe>`
            : `<div class="text-center text-white-50"><i class="fa-regular fa-file fa-3x mb-3 d-block"></i>This file can't be previewed.<br><a class="btn btn-light btn-sm mt-3" href="${esc(a.url)}" download>Download file</a></div>`;
        $('tvViewer').classList.remove('d-none');
        $('tvViewerClose').focus();
    }
    $('tvFiles').addEventListener('click', e => {
        const b = e.target.closest('[data-tv-preview]');
        if (!b) return;
        const a = JSON.parse($('tvFiles').dataset.list || '[]')[+b.dataset.tvPreview];
        if (a) openViewer(a);
    });
    $('tvViewerClose').addEventListener('click', closeViewer);
    modalEl.addEventListener('keydown', e => {
        if (e.key === 'Escape' && !$('tvViewer').classList.contains('d-none')) { e.stopPropagation(); closeViewer(); }
    }, true);

    window.ATicketView = { open, close: () => modal.hide() };
})();
