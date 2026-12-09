/*
 * ============================================================================
 *  VIEW TICKET POP-UP (end user) - galaw
 * ============================================================================
 *  ANO ITO : Galaw ng #ticketViewModal (user/ticket/includes/ticket_view_modal.php):
 *              1. TicketView.open(id): kukunin ang ticket (?ajax=get_ticket)
 *              2. Conversation: TicketChat (assets/js/ticket_chat.js) - reply,
 *                 files, Messenger style na history
 *              3. Realtime: TicketLive -> realtime hub (walang polling);
 *                 kapag may signal, kinukuha ang mga bago sa ?ajax=ticket_delta
 *              4. Activity timeline, rating (kapag closed), preview ng file
 *
 *  GAMIT   : <script src="../assets/js/ticket_chat.js"></script>
 *            <script src="../assets/js/ticket_view.js"></script>
 *            TicketView.open(5);   // o ?open=5 sa URL
 *
 *  DATA    : GET  ?ajax=get_ticket&ticket_id=      GET ?ajax=get_messages&ticket_id=
 *            GET  ?ajax=ticket_delta&ticket_id=&msg=&log=
 *            POST ?ajax=send_message (FormData)    POST ?ajax=rate_ticket {ticket_id, rating}
 *            SSE  ../rt/sub?topics=ticket.<id>&token=...  (realtime hub)
 *
 *  OUTPUT  : window.TicketView = { open, close }
 * ============================================================================
 */
(function () {
    const modalEl = document.getElementById('ticketViewModal');
    if (!modalEl || !window.TicketChat) return;

    const { esc, initials, cap, readJson } = window.TicketUI;
    const $ = id => document.getElementById(id);
    const modal    = bootstrap.Modal.getOrCreateInstance(modalEl);
    const timeline = $('tvTimeline');
    const live     = $('tvLive');
    const toast    = (m, t) => window.showToast ? showToast(m, t) : alert(m);

    let tid = 0, ticket = null, canChat = false, logIds = new Set(), hideWhenShown = false;

    const CATS = {
        incident: ['fa-triangle-exclamation', 'tk-c-incident', 'Incident'],
        service:  ['fa-screwdriver-wrench',   'tk-c-service',  'Service'],
        change:   ['fa-arrows-rotate',        'tk-c-change',   'Change'],
        material: ['fa-cart-shopping',        'tk-c-material', 'Material']
    };
    const RATE_LABELS = ['', 'Very unsatisfied', 'Unsatisfied', 'Okay', 'Satisfied', 'Very satisfied'];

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
        emptyText: 'No messages yet. IT Support will reply here.',
        onPreview: f => openViewer(f),
        // Tanong ng rating sa usapan (tuwing resolved / closed): ang may-ari ang sumasagot
        canRate: true,
        onRate: (promptId, rating, comment) => fetch('?ajax=rate_ticket', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ ticket_id: tid, prompt_id: promptId, rating, comment })
        }).then(res => readJson(res, 'Could not save your rating.')).then(d => {
            toast(d.message, 'success');
            if (typeof window.loadTickets === 'function') window.loadTickets();
            return d.rate;
        })
    });

    const liveConn = TicketLive({
        onState: setLive,
        onDelta: d => {
            if (d.ticket && d.ticket.id !== tid) return;
            document.dispatchEvent(new CustomEvent('ticket:opened', { detail: { id: tid } }));     // nakikita ngayon: basa na ang bell
            chat.addLive(d.messages || [], false);
            if (d.pins) chat.setPins(d.pins);
            if (d.rates) chat.setRates(d.rates);
            if (d.logs && d.logs.length) appendLogs(d.logs);
            if (d.ticket) {
                const changed = !ticket || d.ticket.status !== ticket.status || d.ticket.assignee !== ticket.assignee || d.ticket.rating !== ticket.rating;
                renderTicket(d.ticket);
                if (changed && typeof window.loadTickets === 'function') window.loadTickets();
            }
        }
    });

    /* =====================================================================
       RENDER
       ===================================================================== */
    function renderTicket(t) {
        ticket = t;
        $('tvNo').textContent = t.number;
        $('tvTitle').textContent = t.subject + (t.subject_details ? ' — ' + t.subject_details : '');
        const st = $('tvStatus');
        st.className = 'lmr-status lmr-tone-' + t.status_tone;
        st.textContent = cap(t.status);

        const cat = CATS[t.category] || ['fa-ticket', '', cap(t.category)];
        const who = t.assignee
            ? `<span class="tk-who"><span class="tk-avatar">${esc(initials(t.assignee))}</span>${esc(t.assignee)}</span>`
            : '<span class="tk-who is-none"><span class="tk-avatar"><i class="fa-solid fa-user"></i></span>Unassigned</span>';
        $('tvDetails').innerHTML = `
            <dt>Status</dt><dd><span class="lmr-status lmr-tone-${t.status_tone}">${esc(cap(t.status))}</span></dd>
            <dt>Priority</dt><dd><span class="tk-prio tk-p-${esc(t.priority)}">${esc(cap(t.priority))}</span></dd>
            <dt>Category</dt><dd><span class="tk-cat ${cat[1]}"><i class="fa-solid ${cat[0]}"></i>${esc(cat[2])}</span></dd>
            <dt>Impact</dt><dd>${esc(t.impact || '—')}</dd>
            <dt>Topic</dt><dd>${esc(t.subject)}${t.subject_details ? `<br><small class="text-muted">${esc(t.subject_details)}</small>` : ''}</dd>
            <dt>Assigned to</dt><dd>${who}</dd>
            <dt>Requested by</dt><dd>${esc(t.requester)}</dd>
            <dt>Created</dt><dd>${esc(t.created)}</dd>`;

        // Chat: bawal kapag Triage pa, canceled, resolved o closed (t.chat_ok / t.chat_why mula sa server)
        const closed = !t.chat_ok || !canChat;
        $('tvComposer').classList.toggle('d-none', closed);
        $('tvHint').classList.toggle('d-none', closed);
        const note = $('tvClosedNote');
        note.classList.toggle('d-none', !closed);
        note.querySelector('span').textContent = !canChat
            ? "You don't have permission to send messages."
            : (t.chat_why || `This ticket is ${t.status}.`);
        chat.setTicket(t, !closed);
        renderConfirm(t);
        renderReopen(t);

        // Rating: nasa usapan na ("How was your experience?"); dito ang pinakabago lang
        $('tvRate').classList.add('d-none');
        const rated = $('tvRated');
        rated.classList.toggle('d-none', !(t.rating > 0));
        if (t.rating > 0) {
            rated.innerHTML = `<span class="tk-stars">${[1, 2, 3, 4, 5].map(i => `<i class="fa-solid fa-star${i > t.rating ? ' off' : ''}"></i>`).join('')}</span>Your latest rating — ${esc(RATE_LABELS[t.rating])}`;
        }
    }

    /* ---------- Naayos na ba? (2 button: Resolved / Not resolved) ----------
     *  Laging nakalabas habang aktibo ang ticket (t.can_confirm). Pagkasagot:
     *  ipinapakita ang sagot at may "Change". Resolved -> puwede nang i-Resolve
     *  ni IT; Not resolved -> Close lang. (shared/helpers/ticket_flow.php)
     */
    let confirmEdit = false;
    function renderConfirm(t) {
        const box = $('tvConfirm');
        const show = !!t.can_confirm;
        box.classList.toggle('d-none', !show);
        if (!show) { box.innerHTML = ''; confirmEdit = false; return; }
        if (t.confirm && !confirmEdit) {
            const ok = t.confirm === 'resolved';
            box.className = 'tv-confirm is-answered ' + (ok ? 'is-ok' : 'is-no');
            box.innerHTML = `<i class="fa-solid ${ok ? 'fa-circle-check' : 'fa-circle-xmark'}"></i>
                <span class="tv-confirm-q">You said: <b>${ok ? 'Resolved' : 'Not resolved'}</b></span>
                <button type="button" class="tv-confirm-change" data-tv-confirm-edit>Change</button>`;
            return;
        }
        box.className = 'tv-confirm';
        box.innerHTML = `<span class="tv-confirm-q"><i class="fa-regular fa-circle-question"></i>Is your problem fixed?</span>
            <span class="tv-confirm-btns">
                <button type="button" class="tv-confirm-btn is-ok${t.confirm === 'resolved' ? ' on' : ''}" data-tv-confirm="resolved"><i class="fa-solid fa-check"></i>Resolved</button>
                <button type="button" class="tv-confirm-btn is-no${t.confirm === 'not resolved' ? ' on' : ''}" data-tv-confirm="not resolved"><i class="fa-solid fa-xmark"></i>Not resolved</button>
            </span>`;
    }
    $('tvConfirm').addEventListener('click', e => {
        if (e.target.closest('[data-tv-confirm-edit]')) { confirmEdit = true; renderConfirm(ticket); return; }
        const b = e.target.closest('[data-tv-confirm]');
        if (!b || !tid) return;
        const id = tid, answer = b.dataset.tvConfirm;
        $('tvConfirm').querySelectorAll('button').forEach(x => { x.disabled = true; });
        fetch('?ajax=confirm_ticket', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ ticket_id: id, answer })
        })
            .then(res => readJson(res, 'Could not save your answer.'))
            .then(d => {
                toast(d.message, 'success');
                confirmEdit = false;
                if (id === tid && ticket) renderConfirm(Object.assign(ticket, { confirm: d.confirm }));
            })
            .catch(err => { toast(err.message, 'danger'); if (ticket) renderConfirm(ticket); });
    });

    /* ---------- Request to reopen (resolved / closed) ----------
     *  Kailangan ng reason (min 10 letra). Habang nakabinbin: "waiting for IT Support".
     *  Kapag na-decline: makikita ang reason ng IT. (shared/helpers/ticket_flow.php)
     */
    const REOPEN_MIN = 10;
    let reopenForm = false;
    function renderReopen(t) {
        const box = $('tvReopen');
        const r = t.reopen || {};
        const show = !!t.can_reopen;
        box.classList.toggle('d-none', !show);
        if (!show) { box.innerHTML = ''; reopenForm = false; return; }
        const last = r.last && r.last.decision === 'declined'
            ? `<div class="tv-reopen-last"><i class="fa-solid fa-circle-xmark"></i><span><b>${esc(r.last.by)}</b> declined your last request: “${esc(r.last.reason)}”</span></div>` : '';
        if (r.pending) {
            reopenForm = false;
            box.className = 'tv-reopen is-pending';
            box.innerHTML = `<div class="tv-reopen-row"><i class="fa-solid fa-hourglass-half"></i>
                <span><b>Reopen requested</b> · waiting for IT Support<small>Your reason: “${esc(r.pending.reason)}”</small></span></div>`;
            return;
        }
        if (reopenForm) {
            if (box.classList.contains('is-form')) return;            // nagta-type pa: huwag burahin (realtime refresh)
            box.className = 'tv-reopen is-form';
            box.innerHTML = `${last}<label class="tv-reopen-lbl" for="tvReopenReason">Why should IT Support reopen this ticket?</label>
                <textarea id="tvReopenReason" class="form-control" rows="3" maxlength="1000" placeholder="Example: The printer stopped working again this morning after the fix."></textarea>
                <div class="tv-reopen-foot">
                    <small class="tv-reopen-hint" id="tvReopenHint">At least ${REOPEN_MIN} characters. IT Support will see this.</small>
                    <button type="button" class="tv-reopen-cancel" data-tv-reopen-cancel>Cancel</button>
                    <button type="button" class="tv-reopen-send" data-tv-reopen-send disabled><i class="fa-solid fa-paper-plane"></i>Send request</button>
                </div>`;
            setTimeout(() => $('tvReopenReason') && $('tvReopenReason').focus(), 30);
            return;
        }
        box.className = 'tv-reopen';
        box.innerHTML = `${last}<div class="tv-reopen-row"><i class="fa-solid fa-rotate-left"></i>
            <span>Still having this problem?<small>Ask IT Support to open this ticket again.</small></span>
            <button type="button" class="tv-reopen-open" data-tv-reopen-start>Request to reopen</button></div>`;
    }
    $('tvReopen').addEventListener('click', e => {
        if (e.target.closest('[data-tv-reopen-start]')) { reopenForm = true; renderReopen(ticket); return; }
        if (e.target.closest('[data-tv-reopen-cancel]')) { reopenForm = false; renderReopen(ticket); return; }
        const send = e.target.closest('[data-tv-reopen-send]');
        if (!send || !tid) return;
        const id = tid, reason = $('tvReopenReason').value.trim();
        if (reason.length < REOPEN_MIN) return;
        send.disabled = true;
        fetch('?ajax=reopen_ticket', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ ticket_id: id, reason })
        })
            .then(res => readJson(res, 'Could not send your request.'))
            .then(d => {
                toast(d.message, 'success');
                reopenForm = false;
                if (id === tid && ticket) {
                    ticket.reopen = Object.assign({}, ticket.reopen, { pending: { reason, at: '', by: 'You' } });
                    renderReopen(ticket);
                }
            })
            .catch(err => { toast(err.message, 'danger'); send.disabled = false; });
    });
    $('tvReopen').addEventListener('input', e => {
        if (e.target.id !== 'tvReopenReason') return;
        const n = e.target.value.trim().length;
        $('tvReopen').querySelector('[data-tv-reopen-send]').disabled = n < REOPEN_MIN;
        $('tvReopenHint').textContent = n < REOPEN_MIN ? `At least ${REOPEN_MIN} characters (${n}/${REOPEN_MIN}). IT Support will see this.` : 'IT Support will see this.';
    });

    function renderAttachments(list) {
        $('tvAttCount').textContent = list.length;
        $('tvFiles').innerHTML = TicketUI.attTiles(list);   // maliit na preview; click = view
        $('tvFiles').dataset.list = JSON.stringify(list);
    }

    function logItem(l) {
        const icon = { status: 'fa-flag', assign: 'fa-user-check', note: 'fa-comment-dots', field: 'fa-pen' }[l.kind] || 'fa-pen';
        let text;
        if (l.kind === 'assign') text = `Ticket assigned to <b>${esc(l.to || 'Unassigned')}</b>`;
        else if (l.kind === 'note') text = `<b>${esc(l.who)}</b> added a note`;
        else text = `<b>${esc(l.who)}</b> changed ${esc(l.field)}` + (l.from ? ` from <span class="tv-from">${esc(cap(l.from))}</span>` : '') + ` to <b>${esc(cap(l.to))}</b>`;
        const tone = l.kind === 'status' ? { resolved: 'green', closed: 'slate', canceled: 'gray', pending: 'amber', 'waiting for customer': 'amber' }[String(l.to).toLowerCase()] || 'blue' : '';
        const note = l.comment && l.kind !== 'assign' ? `<div class="tv-ev-note">${esc(l.comment)}</div>` : '';
        return `<li class="tv-ev">
            <span class="tv-ev-icon${tone ? ' lmr-tone-' + tone : ''}"><i class="fa-solid ${icon}"></i></span>
            <div class="tv-ev-body">${text}${note}<div class="tv-ev-when">${esc(l.when)}</div></div>
        </li>`;
    }
    function appendLogs(list) {
        const html = [];
        list.forEach(l => { if (logIds.has(l.id)) return; logIds.add(l.id); if (!l.skip) html.push(logItem(l)); });
        if (html.length) {
            const empty = timeline.querySelector('.tv-empty');
            if (empty) empty.remove();
            timeline.insertAdjacentHTML('afterbegin', html.reverse().join(''));
        }
        $('tvLogCount').textContent = timeline.querySelectorAll('.tv-ev').length;
        if (!timeline.children.length) timeline.innerHTML = '<li class="tv-empty"><i class="fa-solid fa-clock-rotate-left"></i>No activity yet.</li>';
    }

    function setLive(state) {
        live.dataset.state = state;
        live.querySelector('.tv-live-text').textContent = { live: 'Live', wait: 'Connecting…', off: 'Offline · retry' }[state];
    }
    live.addEventListener('click', () => { if (live.dataset.state === 'off') liveConn.retry(); });

    /* =====================================================================
       BUKSAN / ISARA
       ===================================================================== */
    function reset() {
        liveConn.stop();
        ticket = null; logIds = new Set();
        $('tvNo').textContent = '—';
        $('tvTitle').textContent = 'Loading…';
        $('tvStatus').textContent = '';
        $('tvLogCount').textContent = $('tvAttCount').textContent = '0';
        $('tvChatCount').textContent = '0';
        timeline.innerHTML = '';
        $('tvDetails').innerHTML = '<div class="tv-skel"></div><div class="tv-skel"></div><div class="tv-skel"></div>';
        $('tvFiles').innerHTML = '';
        $('tvRate').classList.add('d-none');
        $('tvRated').classList.add('d-none');
        $('tvClosedNote').classList.add('d-none');
        chat.reset();
        closeViewer();
        setTab('chat');
        setLive('wait');
        resetStars();
    }

    function open(id) {
        id = parseInt(id, 10);
        if (!id) return;
        reset();
        reopenForm = false;                                           // bagong ticket: walang bukas na form
        $('tvReopen').className = 'tv-reopen d-none';
        $('tvReopen').innerHTML = '';
        hideWhenShown = false;
        tid = id;
        modal.show();
        fetch(`?ajax=get_ticket&ticket_id=${id}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(res => readJson(res, 'Could not load the ticket.'))
            .then(d => {
                if (id !== tid) return;
                document.dispatchEvent(new CustomEvent('ticket:opened', { detail: { id: tid } }));     // basa na ang bell ng ticket na ito
                canChat = !!d.can_chat;
                renderTicket(d.ticket);
                renderAttachments(d.attachments);
                chat.load({ ticket: d.ticket, messages: d.messages, pins: d.pins, has_before: d.has_before, msg_total: d.msg_total, me: d.me, canReply: canChat && d.ticket.chat_ok });
                appendLogs(d.logs);
                liveConn.start(d.realtime && d.realtime.url, d.cursor, `?ajax=ticket_delta&ticket_id=${id}`);
            })
            .catch(err => {
                if (id !== tid) return;
                toast(err.message, 'danger');
                if (modal._isTransitioning) hideWhenShown = true; else modal.hide();
            });
    }
    function close() { modal.hide(); }

    modalEl.addEventListener('shown.bs.modal', () => {
        if (hideWhenShown) { hideWhenShown = false; modal.hide(); return; }
        chat.autoGrow();
        chat.toBottom();
        if (!$('tvComposer').classList.contains('d-none')) chat.focus();
    });
    modalEl.addEventListener('hidden.bs.modal', () => { liveConn.stop(); tid = 0; });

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

    /* =====================================================================
       RATING
       ===================================================================== */
    let chosen = 0;
    const stars = [...modalEl.querySelectorAll('.tv-star')];
    function paintStars(n) { stars.forEach(s => s.classList.toggle('on', +s.dataset.v <= n)); }
    function resetStars() {
        chosen = 0; paintStars(0);
        stars.forEach(s => s.setAttribute('aria-checked', 'false'));
        $('tvRateLabel').textContent = 'Tap a star to rate';
        $('tvRateBtn').disabled = true;
    }
    stars.forEach(s => {
        s.addEventListener('mouseenter', () => { paintStars(+s.dataset.v); $('tvRateLabel').textContent = RATE_LABELS[+s.dataset.v]; });
        s.addEventListener('click', () => {
            chosen = +s.dataset.v;
            stars.forEach(x => x.setAttribute('aria-checked', String(+x.dataset.v === chosen)));
            $('tvRateBtn').disabled = false;
        });
    });
    $('tvStars').addEventListener('mouseleave', () => { paintStars(chosen); $('tvRateLabel').textContent = chosen ? RATE_LABELS[chosen] : 'Tap a star to rate'; });
    $('tvRateBtn').addEventListener('click', () => {
        if (!chosen || !tid) return;
        const id = tid;
        fetch('?ajax=rate_ticket', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ ticket_id: id, rating: chosen })
        })
            .then(res => readJson(res, 'Could not save your rating.'))
            .then(d => {
                toast(d.message, 'success');
                if (id === tid && ticket) renderTicket(Object.assign({}, ticket, { rating: d.rating, can_rate: false }));
                if (typeof window.loadTickets === 'function') window.loadTickets();
            })
            .catch(err => toast(err.message, 'danger'));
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

    window.TicketView = { open, close };
    const cfg = window.TICKET_VIEW || {};
    if (cfg.openId) {
        const go = () => open(cfg.openId);
        document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', go) : go();
    }
})();
