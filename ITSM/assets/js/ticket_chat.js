/*
 * ============================================================================
 *  TICKET CHAT + REALTIME (shared ng user at admin)
 * ============================================================================
 *  ANO ITO : Dalawang bahagi na ginagamit ng View Ticket pop-up ng user
 *            (ticket_view.js) at ng admin (admin_ticket_view.js):
 *
 *   1. TicketChat(root, opts) - ang Conversation:
 *        - Messenger style na "window" ng history (30 bawat page, max 90 sa
 *          screen, Previous / Newer, "N new messages", jump sa reply quote)
 *        - grupo ng bubble (avatar sa huli), click sa bubble = pangalan / oras
 *        - reply, paste / drag / attach ng files (tray na may preview),
 *          bawat file ay hiwalay na item sa chat
 *        - Search (🔍) sa lahat ng mensahe; Pinned messages (📌) na dropdown
 *
 *   2. TicketLive(opts) - realtime mula sa hub (scripts/realtime_hub.php):
 *        - EventSource sa realtime URL; kapag may "sync" o bagong koneksyon,
 *          kinukuha ang mga bago sa delta endpoint (DB ang source of truth)
 *        - sarado kapag nakatago ang tab; kusang kumokonekta ulit
 *        - WALANG setInterval / polling
 *
 *  GAMIT   : <script src="../assets/js/ticket_chat.js"></script>
 *            const chat = TicketChat(modalEl, { messagesUrl, sendUrl, searchUrl, pinUrl, toast, onPreview, origin, onShowChat });
 *            chat.load({ ticket, messages, has_before, msg_total, me, canReply });
 *            const live = TicketLive({ deltaUrl, onDelta, onState });
 *            live.start(realtimeUrl, cursor, deltaUrl);   live.stop();
 *
 *  DATA    : Markup na may mga id na tvThread, tvNewPill, tvComposer, tvMsg,
 *            tvSend, tvReplyBar, tvReplyName, tvReplyText, tvReplyCancel,
 *            tvTray, tvAttach, tvFileInput, tvChatCount (sa loob ng root).
 *            Mensahe: {id, sender_id, mine, name, text, reply, files, day, date, time}
 *
 *  OUTPUT  : window.TicketChat, window.TicketLive, window.TicketUI (helpers)
 * ============================================================================
 */
(function () {
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const initials = n => String(n || '?').trim().split(/\s+/).slice(0, 2).map(p => p[0] || '').join('').toUpperCase();
    const cap = s => String(s || '').replace(/^./, c => c.toUpperCase());
    const FILE_ICON = { pdf: 'fa-file-pdf', word: 'fa-file-word', excel: 'fa-file-excel', powerpoint: 'fa-file-powerpoint', zip: 'fa-file-zipper', image: 'fa-file-image', file: 'fa-file' };
    const fmtSize = b => !b ? '' : b < 1024 * 1024 ? Math.max(1, Math.round(b / 1024)) + ' KB' : (b / 1024 / 1024).toFixed(1) + ' MB';
    const extOf = n => (String(n).split('.').pop() || '').toUpperCase();
    const kindOf = n => {
        const e = (String(n).split('.').pop() || '').toLowerCase();
        return ['jpg', 'jpeg', 'png', 'gif', 'webp'].includes(e) ? 'image' : e === 'pdf' ? 'pdf'
            : ['doc', 'docx'].includes(e) ? 'word' : ['xls', 'xlsx', 'csv'].includes(e) ? 'excel'
            : ['ppt', 'pptx'].includes(e) ? 'powerpoint' : e === 'zip' ? 'zip' : 'file';
    };
    async function readJson(res, fallback) {
        let d;
        try { d = JSON.parse(await res.text()); }
        catch (_) { throw new Error(res.redirected ? 'Your session has expired. Please log in again.' : fallback); }
        if (!res.ok || !d.success) throw new Error(d.message || fallback);
        return d;
    }

    /* Attachments (kanang panel): maliit na preview; click = buksan sa viewer ng pop-up */
    function attTiles(list) {
        if (!list.length) return '<li class="tv-none">No attachments</li>';
        return list.map((a, i) => {
            const k = a.kind === 'image' ? 'image' : (a.kind === 'pdf' ? 'pdf' : kindOf(a.name));
            const thumb = k === 'image'
                ? `<img src="${esc(a.url)}" alt="" loading="lazy">`
                : `<span class="tv-tile-ico tv-fc-${esc(k)}"><i class="fa-solid ${FILE_ICON[k] || 'fa-file'}"></i><b>${esc(extOf(a.name))}</b></span>`;
            return `<li class="tv-tile">
                <button type="button" class="tv-tile-btn" data-tv-preview="${i}" title="View ${esc(a.name)}" aria-label="View ${esc(a.name)}">${thumb}</button>
                <span class="tv-tile-name" title="${esc(a.name)}">${esc(a.name)}</span>
                <a class="tv-tile-dl" href="${esc(a.url)}" download title="Download" aria-label="Download ${esc(a.name)}"><i class="fa-solid fa-download"></i></a>
            </li>`;
        }).join('');
    }
    window.TicketUI = { esc, initials, cap, fmtSize, extOf, kindOf, FILE_ICON, readJson, attTiles };

    /* =====================================================================
       1. TICKET CHAT
       ===================================================================== */
    window.TicketChat = function (root, opts) {
        const $ = id => root.querySelector('#' + id);
        const thread  = $('tvThread');
        const newPill = $('tvNewPill');
        const msgBox  = $('tvMsg');
        const sendBtn = $('tvSend');
        const toast   = opts.toast || ((m) => alert(m));
        const PAGE = 30, MAX_WIN = 90, MAX_FILES = 10, MAX_SIZE = 10 * 1024 * 1024;
        const EXT_OK = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'zip'];

        let tid = 0, me = 0, ticket = null, canReply = false;
        let win = [], hasBefore = false, hasAfter = false, paging = false;
        let msgTotal = 0, maxSeen = 0, missed = 0;
        let newIds = new Set(), shown = new Set(), msgData = new Map();
        let pending = [], replyTo = null, sending = false;
        let pins = [], pinnedIds = new Set(), searching = false, searchTimer = null, searchSeq = 0;

        const nearBottom = () => thread.scrollHeight - thread.scrollTop - thread.clientHeight < 80;
        // "stick" = nakadikit sa pinakabagong mensahe hanggang ang user mismo ang mag-scroll pataas
        let stick = true;
        let focus = null;     // {id, until}: mensaheng pinuntahan (search / pin / reply quote)
        const toBottom = () => { stick = true; focus = null; thread.scrollTop = thread.scrollHeight; newPill.classList.add('d-none'); };

        // Igitna ang mensahe sa conversation frame (walang animation para walang "agawan" ng scroll)
        function centerOn(id) {
            const el = thread.querySelector(`.tv-msg[data-mid="${id}"]`);
            if (!el || !thread.clientHeight) return false;
            thread.scrollTop = Math.max(0, el.offsetTop - thread.clientHeight / 2 + el.offsetHeight / 2);
            return true;
        }
        const keepFocus = () => { if (focus && Date.now() < focus.until) centerOn(focus.id); };

        // Laging nasa pinakabago pagbukas: kapag lumabas na ang pop-up (dati ay 0 ang taas)
        // o kapag natapos mag-load ang mga image, ibaba ulit kung nakadikit pa
        if (window.ResizeObserver) new ResizeObserver(() => {
            if (!thread.clientHeight) return;
            if (focus) keepFocus();
            else if (stick) thread.scrollTop = thread.scrollHeight;
        }).observe(thread);
        thread.addEventListener('load', e => {
            if (e.target.tagName !== 'IMG') return;
            if (focus) keepFocus();                       // naglo-load ang image sa itaas: manatili sa mensahe
            else if (stick) thread.scrollTop = thread.scrollHeight;
        }, true);

        // Pananaw ng nakatingin: "mine" at "You" ayon sa sender_id
        const view = m => Object.assign({}, m, {
            mine: m.sender_id !== undefined ? m.sender_id === me : !!m.mine,
            name: m.sender_id !== undefined && m.sender_id === me ? 'You' : m.name
        });

        /* ---------- HTML ng isang mensahe ---------- */
        function snippet(m) {
            const t = String(m.text || '').replace(/\s+/g, ' ').trim();
            if (t) return t.length > 120 ? t.slice(0, 120) + '…' : t;
            const n = (m.files || []).length;
            return n ? `📎 ${n} attachment${n > 1 ? 's' : ''}` : '';
        }
        function attHtml(f, mid, i) {
            if (f.kind === 'image') {
                return `<button type="button" class="tv-att tv-att-img" data-tv-att="${mid}:${i}" title="${esc(f.name)}">
                            <img src="${esc(f.url)}" alt="${esc(f.name)}" loading="lazy"></button>`;
            }
            return `<button type="button" class="tv-att tv-att-file tv-fc-${esc(f.kind)}" data-tv-att="${mid}:${i}" title="${esc(f.name)}">
                        <i class="fa-solid ${FILE_ICON[f.kind] || 'fa-file'}"></i>
                        <span class="min-w-0"><span class="tv-att-name d-block">${esc(f.name)}</span>
                        <span class="tv-att-meta">${esc(extOf(f.name))}${f.size ? ' · ' + fmtSize(f.size) : ''}</span></span>
                    </button>`;
        }
        function msgHtml(m, cont, animate, hasNext, showMeta) {
            const r = m.reply;
            const quote = r ? `<button type="button" class="tv-quote" data-tv-goto="${r.id}">
                    <b><i class="fa-solid fa-reply fa-xs me-1"></i>${esc(r.name)}</b>
                    <span>${esc(r.text || (r.files ? '📎 Attachment' : ''))}</span></button>` : '';
            const items = (m.text ? [`<div class="tv-bubble" title="${esc(m.date + ' ' + m.time)}">${esc(m.text)}</div>`] : [])
                .concat((m.files || []).map((f, i) => attHtml(f, m.id, i)));
            const avatar = m.mine ? '<i class="fa-solid fa-user"></i>' : esc(initials(m.name));
            const staff = m.role === 'admin' && !m.mine ? ' is-staff' : '';
            const pinned = pinnedIds.has(m.id);
            const acts = canReply ? `<div class="tv-acts">
                    <button type="button" class="tv-reply-btn" data-tv-reply="${m.id}" title="Reply" aria-label="Reply to this message"><i class="fa-solid fa-reply"></i></button>
                    <button type="button" class="tv-reply-btn tv-pin-btn${pinned ? ' on' : ''}" data-tv-pin="${m.id}" title="${pinned ? 'Unpin' : 'Pin'} message" aria-label="${pinned ? 'Unpin' : 'Pin'} message"><i class="fa-solid fa-thumbtack"></i></button>
                </div>` : '';
            return `
                <div class="tv-msg${m.mine ? ' mine' : ''}${staff}${cont ? ' cont' : ''}${hasNext ? ' has-next' : ''}${animate ? ' is-new' : ''}${showMeta ? ' show-meta' : ''}${pinned ? ' is-pinned' : ''}" data-mid="${m.id}">
                    <span class="tk-avatar" aria-hidden="true">${avatar}</span>
                    <div>
                        ${!m.mine ? `<div class="tv-msg-name">${esc(m.name)}</div>` : ''}
                        <div class="tv-pinned-tag"><i class="fa-solid fa-thumbtack me-1"></i>Pinned</div>
                        ${quote}
                        <div class="tv-line">
                            <div class="tv-stack">${items.join('')}</div>
                            ${acts}
                        </div>
                        <div class="tv-msg-meta">${esc(m.date)} · ${esc(m.time)}</div>
                    </div>
                </div>`;
        }

        /* ---------- Notice sa gitna ng thread (parang Discord): "X pinned a message" ---------- */
        function noticeHtml(m) {
            const r = m.reply;
            const target = r ? `<button type="button" class="tv-sys-link" data-tv-goto="${r.id}" title="${esc(r.text || 'Go to message')}">a message</button>` : 'a message';
            return `<div class="tv-sys" data-sid="${m.id}">
                    <span class="tv-sys-ico"><i class="fa-solid fa-thumbtack"></i></span>
                    <span class="tv-sys-text"><b>${esc(m.name)}</b> pinned ${target} to this conversation.
                        See all <button type="button" class="tv-sys-link" data-tv-open-pins>pinned messages</button>.</span>
                    <span class="tv-sys-time">${esc(m.time)}</span>
                </div>`;
        }

        /* ---------- Tanong ng rating (kind 'rate'): "How was your experience?" ----------
         *  opts.canRate = true (user portal, may-ari) -> 1-5 stars, saka comment + Submit
         *  iba (IT)                                   -> paalala lang: PRIVATE ang rating
         *                                                (CSAT / DSAT lang sa Performance)
         *  m.rate = { rating, comment, when } kapag na-rate na (sa nag-rate lang ipinapadala)
         */
        const RATE_WORDS = ['', 'Very poor', 'Poor', 'Okay', 'Good', 'Excellent'];
        const RATE_FACE  = ['', 'fa-face-frown', 'fa-face-meh', 'fa-face-meh-blank', 'fa-face-smile', 'fa-face-grin-stars'];
        const starRow = n => [1, 2, 3, 4, 5].map(i => `<i class="fa-solid fa-star${i > n ? ' off' : ''}"></i>`).join('');
        const PRIVATE_NOTE = '<div class="tv-rc-private"><i class="fa-solid fa-lock"></i>Private. IT Support won\'t see your rating. It only counts toward the overall satisfaction score.</div>';
        function rateHtml(m) {
            if (!opts.canRate) {
                return `<div class="tv-rc-staff" data-sid="${m.id}">
                        <i class="fa-solid fa-lock"></i>
                        <span>Feedback requested from the customer · ${esc(m.time)}. Ratings are private and only count toward CSAT / DSAT.</span>
                    </div>`;
            }
            const r = m.rate;
            if (r) {
                return `<div class="tv-rc is-done" data-sid="${m.id}" data-rc="${m.id}">
                        <span class="tv-rc-badge is-ok"><i class="fa-solid fa-check"></i></span>
                        <div class="tv-rc-title">Thanks for your feedback!</div>
                        <div class="tv-rc-given"><span class="tv-rc-mini">${starRow(r.rating)}</span><b>${esc(RATE_WORDS[r.rating] || '')}</b></div>
                        ${r.comment ? `<div class="tv-rc-comment">${esc(r.comment)}</div>` : ''}
                        <div class="tv-rc-private"><i class="fa-solid fa-lock"></i>Only you can see this · ${esc(r.when)}</div>
                    </div>`;
            }
            const who = m.name && !/^(triage|it support|you)$/i.test(m.name) ? `<b>${esc(m.name)}</b>` : 'IT Support';
            return `<div class="tv-rc" data-sid="${m.id}" data-rc="${m.id}">
                    <span class="tv-rc-badge"><i class="fa-solid fa-star"></i></span>
                    <div class="tv-rc-title">How was your experience?</div>
                    <div class="tv-rc-sub">Rate the help you got from ${who} on this ticket.</div>
                    <div class="tv-rc-stars" role="radiogroup" aria-label="Rating">
                        ${[1, 2, 3, 4, 5].map(i => `<button type="button" class="tv-rc-star" data-rc-v="${i}" role="radio" aria-checked="false" aria-label="${i} star${i > 1 ? 's' : ''}: ${RATE_WORDS[i]}"><i class="fa-solid fa-star"></i></button>`).join('')}
                    </div>
                    <div class="tv-rc-label" aria-live="polite">Tap a star to rate</div>
                    <div class="tv-rc-more" hidden>
                        <textarea class="form-control tv-rc-text" rows="2" maxlength="1000" placeholder="Anything you want to add? (optional)"></textarea>
                        <button type="button" class="btn tv-rc-send" data-rc-send="${m.id}" disabled><i class="fa-solid fa-paper-plane me-1"></i>Submit rating</button>
                    </div>
                    ${PRIVATE_NOTE}
                </div>`;
        }
        // Mga rating mula sa server (sync): palitan ang laman ng card kapag nagbago
        function setRates(list) {
            let changed = false;
            (list || []).forEach(x => {
                const m = msgData.get(x.id) || win.find(w => w.id === x.id);
                if (!m) return;
                const before = JSON.stringify(m.rate || null), after = JSON.stringify(x.rate || null);
                if (before !== after) { m.rate = x.rate || null; changed = true; }
            });
            if (changed) render('anchor');
        }
        thread.addEventListener('mouseover', e => {
            const s = e.target.closest('.tv-rc [data-rc-v]');
            if (!s) return;
            const card = s.closest('.tv-rc'), v = +s.dataset.rcV;
            card.querySelectorAll('[data-rc-v]').forEach(b => b.classList.toggle('on', +b.dataset.rcV <= v));
            rcLabel(card, v);
        });
        thread.addEventListener('mouseout', e => {
            const card = e.target.closest('.tv-rc');
            if (!card || card.classList.contains('is-done') || card.contains(e.relatedTarget)) return;
            const v = +(card.dataset.pick || 0);
            card.querySelectorAll('[data-rc-v]').forEach(b => b.classList.toggle('on', +b.dataset.rcV <= v));
            rcLabel(card, v);
        });
        thread.addEventListener('click', e => {
            const s = e.target.closest('.tv-rc [data-rc-v]');
            if (s) {
                const card = s.closest('.tv-rc'), v = +s.dataset.rcV;
                const first = !card.dataset.pick;
                card.dataset.pick = v;
                card.querySelectorAll('[data-rc-v]').forEach(b => { b.classList.toggle('on', +b.dataset.rcV <= v); b.setAttribute('aria-checked', String(+b.dataset.rcV === v)); });
                rcLabel(card, v);
                const more = card.querySelector('.tv-rc-more');
                more.hidden = false;
                card.querySelector('.tv-rc-send').disabled = false;
                if (first) {                                    // ipakita ang comment box (manatili sa ibaba kung nandoon)
                    const stick = nearBottom();
                    if (stick) toBottom(); else card.scrollIntoView({ block: 'nearest' });
                }
                return;
            }
            const send = e.target.closest('[data-rc-send]');
            if (!send || !opts.onRate) return;
            const card = send.closest('.tv-rc'), id = +send.dataset.rcSend, v = +(card.dataset.pick || 0);
            if (!v) return;
            send.disabled = true;
            send.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Sending…';
            Promise.resolve(opts.onRate(id, v, card.querySelector('.tv-rc-text').value.trim()))
                .then(rate => { if (rate) setRates([{ id, rate }]); })
                .catch(err => { toast(err.message, 'danger'); send.disabled = false; send.innerHTML = '<i class="fa-solid fa-paper-plane me-1"></i>Submit rating'; });
        });
        // Label sa ilalim ng stars: mukha + salita (hal. 😀 Excellent)
        function rcLabel(card, v) {
            const lb = card.querySelector('.tv-rc-label');
            if (!lb) return;
            lb.innerHTML = v ? `<i class="fa-regular ${RATE_FACE[v]}"></i>${RATE_WORDS[v]}` : 'Tap a star to rate';
            lb.dataset.v = v || '';
        }

        /* ---------- Sagot ng customer: "Resolved" / "Not resolved" (kind 'confirm') ---------- */
        function confirmHtml(m) {
            if (String(m.text).toLowerCase() === 'ask') {        // IT: "Ask customer" (Settings > Tickets)
                return `<div class="tv-sys tv-sys-confirm is-ask" data-sid="${m.id}">
                        <span class="tv-sys-ico"><i class="fa-regular fa-circle-question"></i></span>
                        <span class="tv-sys-text"><b>${esc(m.name)}</b> asked if the problem is fixed.</span>
                        <span class="tv-sys-time">${esc(m.time)}</span>
                    </div>`;
            }
            const ok = String(m.text).toLowerCase() === 'resolved';
            return `<div class="tv-sys tv-sys-confirm ${ok ? 'is-ok' : 'is-no'}" data-sid="${m.id}">
                    <span class="tv-sys-ico"><i class="fa-solid ${ok ? 'fa-circle-check' : 'fa-circle-xmark'}"></i></span>
                    <span class="tv-sys-text"><b>${esc(m.name)}</b> marked the problem as <b>${ok ? 'Resolved' : 'Not resolved'}</b>.</span>
                    <span class="tv-sys-time">${esc(m.time)}</span>
                </div>`;
        }

        /* Request to reopen (kind 'reopen'): "request|reopened|declined\n<reason>" (ticket_flow.php) */
        function reopenHtml(m) {
            const raw = String(m.text || '');
            const cut = raw.indexOf('\n');
            const what = (cut < 0 ? raw : raw.slice(0, cut)).trim().toLowerCase();
            const reason = cut < 0 ? '' : raw.slice(cut + 1);
            const k = { request:  ['is-ask', 'fa-rotate-left',   'asked to <b>reopen</b> the ticket'],
                        reopened: ['is-ok',  'fa-circle-check',  '<b>reopened</b> the ticket'],
                        declined: ['is-no',  'fa-circle-xmark',  '<b>declined</b> the request to reopen'] }[what] || ['is-ask', 'fa-rotate-left', 'updated the reopen request'];
            return `<div class="tv-sys tv-sys-confirm tv-sys-reopen ${k[0]}" data-sid="${m.id}">
                    <span class="tv-sys-ico"><i class="fa-solid ${k[1]}"></i></span>
                    <span class="tv-sys-text"><b>${esc(m.name)}</b> ${k[2]}.${reason ? `<span class="tv-sys-reason">“${esc(reason)}”</span>` : ''}</span>
                    <span class="tv-sys-time">${esc(m.time)}</span>
                </div>`;
        }

        /* ---------- Buong thread mula sa "win" ---------- */
        function render(keep) {
            let anchor = null;
            if (keep === 'anchor') {
                const top = thread.scrollTop;
                const el = [...thread.querySelectorAll('.tv-msg')].find(x => x.offsetTop + x.offsetHeight > top);
                if (el) anchor = { id: el.dataset.mid, off: el.offsetTop - top };
            }
            msgData = new Map();
            let html = hasBefore
                ? '<button type="button" class="tv-pager" data-tv-page="before"><i class="fa-solid fa-arrow-up"></i> Previous messages</button>'
                : (ticket && opts.origin ? opts.origin(ticket) : '');
            if (!win.length && !hasBefore) html += `<div class="tv-empty"><i class="fa-regular fa-comments"></i>${esc(opts.emptyText || 'No messages yet.')}</div>`;
            const same = (a, b) => a && b && !a.kind && !b.kind && a.day === b.day && a.mine === b.mine && a.name === b.name;
            win.forEach((m, i) => {
                msgData.set(m.id, m);
                const prev = win[i - 1], next = win[i + 1];
                if (!prev || prev.day !== m.day) html += `<div class="tv-day">${esc(m.date)}</div>`;
                html += m.kind === 'pin' ? noticeHtml(m) : m.kind === 'rate' ? rateHtml(m) : m.kind === 'confirm' ? confirmHtml(m) : m.kind === 'reopen' ? reopenHtml(m) : msgHtml(m, same(prev, m), newIds.has(m.id), same(m, next), shown.has(m.id));
            });
            if (hasAfter) html += '<button type="button" class="tv-pager" data-tv-page="after"><i class="fa-solid fa-arrow-down"></i> Newer messages</button>';
            thread.innerHTML = html;
            newIds = new Set();
            if (keep === 'bottom') toBottom();
            else if (anchor) {
                const el = thread.querySelector(`.tv-msg[data-mid="${anchor.id}"]`);
                if (el) thread.scrollTop = el.offsetTop - anchor.off;
            }
            const cnt = $('tvChatCount');
            if (cnt) cnt.textContent = msgTotal;
        }

        const byId = (a, b) => a.id - b.id;
        function merge(list) {
            const have = new Set(win.map(m => m.id));
            const add = list.map(view).filter(m => !have.has(m.id));
            win = win.concat(add).sort(byId);
            return add;
        }
        function countNew(list) { list.forEach(m => { if (m.id > maxSeen) { maxSeen = m.id; msgTotal++; } }); }
        function showNewPill(text) {
            newPill.innerHTML = `<i class="fa-solid fa-arrow-down"></i> ${text || (missed > 1 ? missed + ' new messages' : 'New message')}`;
            newPill.classList.remove('d-none');
        }

        function addLive(list, fromSend) {
            if (!list || !list.length) return;
            countNew(list);
            if (hasAfter) {
                if (fromSend) { jumpLatest(); return; }
                missed += list.filter(m => !m.kind && view(m).mine === false).length;
                showNewPill();
                render('anchor');
                return;
            }
            const stick = fromSend || nearBottom();
            const add = merge(list);
            if (!add.length) return;
            add.forEach(m => newIds.add(m.id));
            if (stick && win.length > MAX_WIN) { win = win.slice(-MAX_WIN); hasBefore = true; }
            render(stick ? 'bottom' : 'anchor');
            const incoming = add.filter(m => !m.mine && !m.kind);     // hindi kasama ang notice
            const others = incoming.length;
            if (!stick && others) { missed += others; showNewPill(); }
            if (others && opts.onIncoming) opts.onIncoming(incoming);
        }

        /* ---------- Pages mula sa server ---------- */
        function fetchPage(qs) {
            const id = tid;
            return fetch(`${opts.messagesUrl}&ticket_id=${id}${qs}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(res => readJson(res, 'Could not load messages.'))
                .then(d => { if (id !== tid) throw new Error('stale'); return d; });
        }
        const pageFail = err => { if (err.message !== 'stale') toast(err.message, 'danger'); };

        function loadPage(dir) {
            if (paging || !win.length) return;
            if (dir === 'before' ? !hasBefore : !hasAfter) return;
            paging = true;
            const btn = thread.querySelector(`[data-tv-page="${dir}"]`);
            if (btn) btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Loading…';
            const ref = dir === 'before' ? win[0].id : win[win.length - 1].id;
            fetchPage(`&${dir}=${ref}&limit=${PAGE}`)
                .then(d => {
                    merge(d.messages);
                    if (dir === 'before') {
                        hasBefore = d.has_before;
                        if (win.length > MAX_WIN) { win = win.slice(0, MAX_WIN); hasAfter = true; }
                    } else {
                        hasAfter = d.has_after;
                        if (win.length > MAX_WIN) { win = win.slice(-MAX_WIN); hasBefore = true; }
                        if (!hasAfter) { missed = 0; newPill.classList.add('d-none'); }
                    }
                    render('anchor');
                })
                .catch(pageFail)
                .finally(() => { paging = false; });
        }
        function jumpLatest() {
            if (paging) return;
            paging = true;
            fetchPage(`&limit=${PAGE}`)
                .then(d => { win = d.messages.map(view); hasBefore = d.has_before; hasAfter = false; missed = 0; render('bottom'); })
                .catch(pageFail)
                .finally(() => { paging = false; });
        }
        // Pumunta sa isang mensahe (search, pinned, reply quote); ilo-load kung wala sa screen
        function jumpTo(mid) {
            const go = () => {
                stick = false;
                focus = { id: mid, until: Date.now() + 2500 };   // bantayan habang naglo-load ang images
                requestAnimationFrame(() => {
                    if (!centerOn(mid)) return;
                    const el = thread.querySelector(`.tv-msg[data-mid="${mid}"]`);
                    el.classList.remove('flash'); void el.offsetWidth; el.classList.add('flash');
                });
            };
            if (msgData.has(mid)) { go(); return; }
            if (paging) return;
            paging = true;
            fetchPage(`&around=${mid}&limit=${PAGE}`)
                .then(d => {
                    win = d.messages.map(view); hasBefore = d.has_before; hasAfter = d.has_after;
                    render('none');
                    go();
                    if (hasAfter) { missed = 0; showNewPill('Jump to latest'); }
                })
                .catch(pageFail)
                .finally(() => { paging = false; });
        }

        thread.addEventListener('scroll', () => {
            if (!thread.clientHeight) return;            // nakatago pa ang pop-up
            if (focus && Date.now() < focus.until) return; // sariling scroll ng jump, hindi ng user
            focus = null;
            stick = nearBottom();
            if (thread.scrollTop < 40 && !stick) loadPage('before');
            if (nearBottom()) {
                if (hasAfter) loadPage('after');
                else { missed = 0; newPill.classList.add('d-none'); }
            }
        });
        newPill.addEventListener('click', () => { if (hasAfter) jumpLatest(); else { missed = 0; toBottom(); } });

        thread.addEventListener('click', e => {
            const bubble = e.target.closest('.tv-bubble');
            if (bubble && !String(window.getSelection() || '')) {
                const row = bubble.closest('.tv-msg');
                const stick = nearBottom();
                const mid = +row.dataset.mid;
                row.classList.toggle('show-meta') ? shown.add(mid) : shown.delete(mid);
                if (stick) toBottom();
                return;
            }
            const rb = e.target.closest('[data-tv-reply]');
            if (rb) { const m = msgData.get(+rb.dataset.tvReply); if (m) setReply(m); return; }
            const pb = e.target.closest('[data-tv-pin]');
            if (pb) { const mid = +pb.dataset.tvPin; togglePin(mid, !pinnedIds.has(mid)); return; }
            if (e.target.closest('[data-tv-open-pins]')) {
                const pbtn = $('tvPinBtn');
                if (pbtn && window.bootstrap) setTimeout(() => bootstrap.Dropdown.getOrCreateInstance(pbtn).show(), 0);
                return;
            }
            const q = e.target.closest('[data-tv-goto]');
            if (q) { jumpTo(+q.dataset.tvGoto); return; }
            const pg = e.target.closest('[data-tv-page]');
            if (pg) { loadPage(pg.dataset.tvPage); return; }
            const a = e.target.closest('[data-tv-att]');
            if (a && opts.onPreview) {
                const [mid, i] = a.dataset.tvAtt.split(':').map(Number);
                const m = msgData.get(mid);
                if (m && m.files[i]) opts.onPreview(m.files[i]);
            }
        });

        /* ---------- Highlight ng hinahanap (ligtas: escape muna bawat piraso) ---------- */
        function highlight(text, q) {
            text = String(text || '');
            if (!q) return esc(text);
            const re = new RegExp(q.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'gi');
            let out = '', last = 0, m;
            while ((m = re.exec(text))) {
                out += esc(text.slice(last, m.index)) + '<mark>' + esc(m[0]) + '</mark>';
                last = m.index + m[0].length;
                if (!m[0].length) re.lastIndex++;
            }
            return out + esc(text.slice(last));
        }
        const avatarOf = m => m.mine ? '<i class="fa-solid fa-user"></i>' : esc(initials(m.name));

        /* ---------- PINNED MESSAGES (dropdown) ---------- */
        function renderPins() {
            const cnt = $('tvPinCount');
            if (cnt) { cnt.textContent = pins.length; cnt.classList.toggle('d-none', !pins.length); }
            const box = $('tvPinList');
            if (!box) return;
            box.innerHTML = pins.length ? pins.map(p => {
                const files = (p.files || []).map(f => '📎 ' + esc(f.name)).join(' · ');
                return `<div class="tv-pin" role="button" tabindex="0" data-tv-goto-pin="${p.id}" title="Go to message">
                    <span class="tk-avatar">${avatarOf(p)}</span>
                    <div class="tv-pin-body">
                        <div class="tv-pin-meta"><b>${esc(p.name)}</b>${esc(p.date)} · ${esc(p.time)}</div>
                        ${p.text ? `<div class="tv-pin-text">${esc(p.text)}</div>` : ''}
                        ${files ? `<div class="tv-pin-files">${files}</div>` : ''}
                    </div>
                    ${canReply ? `<button type="button" class="tv-pin-x" data-tv-unpin="${p.id}" title="Unpin" aria-label="Unpin message"><i class="fa-solid fa-xmark"></i></button>` : ''}
                </div>`;
            }).join('') : '<div class="tv-pins-empty"><i class="fa-solid fa-thumbtack"></i>No pinned messages yet.<br>Hover a message and click <i class="fa-solid fa-thumbtack fa-xs d-inline"></i> to pin it.</div>';
        }
        function setPins(list) {
            pins = (list || []).map(view);
            const ids = new Set(pins.map(p => p.id));
            const changed = win.some(m => ids.has(m.id) !== pinnedIds.has(m.id));
            pinnedIds = ids;
            renderPins();
            if (changed && !searching) render('anchor');
        }
        function togglePin(mid, on) {
            if (!tid || !opts.pinUrl) return;
            fetch(opts.pinUrl, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ ticket_id: tid, message_id: mid, pin: on ? 1 : 0 })
            })
                .then(res => readJson(res, 'Could not update the pin.'))
                .then(d => { setPins(d.pins); if (d.notice) addLive([d.notice], false); toast(on ? 'Message pinned.' : 'Message unpinned.', 'success'); })
                .catch(err => toast(err.message, 'danger'));
        }
        const pinList = $('tvPinList');
        if (pinList) {
            const closePins = () => { const b = $('tvPinBtn'); if (b && window.bootstrap) bootstrap.Dropdown.getOrCreateInstance(b).hide(); };
            pinList.addEventListener('click', e => {
                const x = e.target.closest('[data-tv-unpin]');
                if (x) { e.stopPropagation(); togglePin(+x.dataset.tvUnpin, false); return; }
                const it = e.target.closest('[data-tv-goto-pin]');
                if (it) { closePins(); closeSearch(); if (opts.onShowChat) opts.onShowChat(); jumpTo(+it.dataset.tvGotoPin); }
            });
            pinList.addEventListener('keydown', e => {
                const it = e.target.closest('[data-tv-goto-pin]');
                if (it && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); it.click(); }
            });
        }

        /*
         * ---------- CLICK SA KAHIT SAANG BAHAGI NG BOX = FOCUS SA INPUT ----------
         *  ANO ITO : Mas malaki ang nakikitang box (composer / search bar) kaysa sa
         *            mismong input sa loob. Dati, kapag sa gilid / padding na-click,
         *            walang nangyayari. Ngayon: ang input agad ang naka-focus.
         *  GAMIT   : mousedown sa .tv-composer at #tvSearchBar (hindi sa button / input)
         */
        function focusOnBoxClick(box, input) {
            if (!box || !input) return;
            box.addEventListener('mousedown', e => {
                if (e.button !== 0 || e.target === input) return;
                if (e.target.closest('button, a, input, textarea, select, label, [role="button"], .tv-tray, .tv-replybar')) return;
                e.preventDefault();                       // huwag mawala ang focus sa input
                input.focus();
                const n = input.value.length;
                try { input.setSelectionRange(n, n); } catch (_) {}
            });
        }
        focusOnBoxClick(root.querySelector('.tv-composer'), msgBox);
        focusOnBoxClick($('tvSearchBar'), $('tvSearchInput'));

        /* ---------- SEARCH (sa lahat ng mensahe ng ticket, sa server) ---------- */
        const results = $('tvResults');
        function openSearch() {
            if (!$('tvSearchBar')) return;
            if (opts.onShowChat) opts.onShowChat();
            searching = true;
            $('tvSearchBar').classList.remove('d-none');
            $('tvSearchBtn').classList.add('active');
            results.classList.remove('d-none');
            thread.classList.add('d-none');
            newPill.classList.add('d-none');
            results.innerHTML = '<div class="tv-empty"><i class="fa-solid fa-magnifying-glass"></i>Type at least 2 characters to search this conversation.</div>';
            $('tvSearchCount').textContent = '';
            const inp = $('tvSearchInput');
            inp.value = '';
            setTimeout(() => inp.focus(), 0);
        }
        function closeSearch() {
            if (!searching) return;
            searching = false;
            searchSeq++;
            $('tvSearchBar').classList.add('d-none');
            $('tvSearchBtn').classList.remove('active');
            results.classList.add('d-none');
            results.innerHTML = '';
            thread.classList.remove('d-none');
        }
        function runSearch(q) {
            const seq = ++searchSeq;
            q = q.trim();
            if (q.length < 2) {
                $('tvSearchCount').textContent = '';
                results.innerHTML = '<div class="tv-empty"><i class="fa-solid fa-magnifying-glass"></i>Type at least 2 characters to search this conversation.</div>';
                return;
            }
            results.innerHTML = '<div class="tv-skel" style="width:70%"></div><div class="tv-skel" style="width:50%"></div>';
            fetch(`${opts.searchUrl}&ticket_id=${tid}&q=${encodeURIComponent(q)}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(res => readJson(res, 'Could not search the conversation.'))
                .then(d => {
                    if (seq !== searchSeq) return;
                    const list = d.messages.map(view);
                    $('tvSearchCount').textContent = list.length ? `${list.length}${list.length >= 50 ? '+' : ''} found` : '';
                    if (!list.length) {
                        results.innerHTML = `<div class="tv-empty"><i class="fa-regular fa-comment-dots"></i>No existing message matches “${esc(q)}”.</div>`;
                        return;
                    }
                    results.innerHTML = `<div class="tv-results-head">${list.length} matching message${list.length > 1 ? 's' : ''}</div>` + list.map(m => {
                        const files = (m.files || []).map(f => `<span class="tv-result-file">📎 ${highlight(f.name, q)}</span>`).join('');
                        return `<button type="button" class="tv-result" data-tv-result="${m.id}">
                            <span class="tk-avatar">${avatarOf(m)}</span>
                            <span class="tv-result-body">
                                <span class="tv-result-meta"><b>${esc(m.name)}</b>${esc(m.date)} · ${esc(m.time)}${pinnedIds.has(m.id) ? ' <i class="fa-solid fa-thumbtack" title="Pinned"></i>' : ''}</span>
                                ${m.text ? `<span class="tv-result-text d-block">${highlight(m.text, q)}</span>` : ''}
                                ${files ? `<span class="tv-result-files">${files}</span>` : ''}
                            </span>
                        </button>`;
                    }).join('');
                })
                .catch(err => { if (seq === searchSeq) results.innerHTML = `<div class="tv-empty">${esc(err.message)}</div>`; });
        }
        if ($('tvSearchBtn')) {
            $('tvSearchBtn').addEventListener('click', () => searching ? closeSearch() : openSearch());
            $('tvSearchClose').addEventListener('click', closeSearch);
            $('tvSearchInput').addEventListener('input', e => { clearTimeout(searchTimer); const v = e.target.value; searchTimer = setTimeout(() => runSearch(v), 250); });
            $('tvSearchInput').addEventListener('keydown', e => { if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeSearch(); } });
            results.addEventListener('click', e => {
                const r = e.target.closest('[data-tv-result]');
                if (r) { closeSearch(); jumpTo(+r.dataset.tvResult); }
            });
        }

        /* ---------- Composer ---------- */
        function autoGrow() {
            msgBox.style.height = '';
            const h = msgBox.scrollHeight;
            if (h > 36) msgBox.style.height = Math.min(h, 140) + 'px';
            msgBox.classList.toggle('is-max', h > 140);
            sendBtn.disabled = sending || (!msgBox.value.trim() && !pending.length);
        }
        msgBox.addEventListener('input', autoGrow);
        msgBox.addEventListener('keydown', e => {
            if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); $('tvComposer').requestSubmit(); }
        });

        function setReply(m) {
            replyTo = m;
            $('tvReplyBar').classList.toggle('d-none', !m);
            if (!m) return;
            $('tvReplyName').textContent = m.mine ? 'yourself' : m.name;
            $('tvReplyText').textContent = snippet(m);
            msgBox.focus();
        }
        $('tvReplyCancel').addEventListener('click', () => setReply(null));

        function renderTray() {
            const tray = $('tvTray');
            tray.classList.toggle('d-none', !pending.length);
            tray.innerHTML = pending.map((p, i) => {
                const k = kindOf(p.file.name);
                return `<li class="tv-chip tv-fc-${k}" title="${esc(p.file.name)}">
                    <div class="tv-chip-thumb">${k === 'image' ? `<img src="${p.url}" alt="">` : `<i class="fa-solid ${FILE_ICON[k]}"></i>`}</div>
                    <div class="tv-chip-info">
                        <div class="tv-chip-name">${esc(p.file.name)}</div>
                        <div class="tv-chip-meta">${esc(extOf(p.file.name))} · ${fmtSize(p.file.size)}</div>
                    </div>
                    <button type="button" class="tv-chip-x" data-tv-unpend="${i}" aria-label="Remove ${esc(p.file.name)}"><i class="fa-solid fa-xmark"></i></button>
                </li>`;
            }).join('');
            autoGrow();
        }
        function clearPending() {
            pending.forEach(p => p.url && URL.revokeObjectURL(p.url));
            pending = [];
            renderTray();
        }
        function addFiles(list) {
            let n = 0;
            for (let f of list) {
                if (/^image\.(png|jpe?g|gif|webp)$/i.test(f.name) || !f.name) {
                    const stamp = new Date().toISOString().slice(0, 19).replace(/[-:T]/g, '');
                    f = new File([f], `pasted-image-${stamp}-${pending.length + 1}.${(f.type.split('/')[1] || 'png').replace('jpeg', 'jpg')}`, { type: f.type });
                }
                const ext = (f.name.split('.').pop() || '').toLowerCase();
                if (pending.length >= MAX_FILES) { toast(`You can send up to ${MAX_FILES} files at a time.`, 'warning'); break; }
                if (!EXT_OK.includes(ext)) { toast(`"${f.name}" is not an allowed file type.`, 'warning'); continue; }
                if (f.size > MAX_SIZE) { toast(`"${f.name}" is larger than 10 MB.`, 'warning'); continue; }
                pending.push({ file: f, url: kindOf(f.name) === 'image' ? URL.createObjectURL(f) : '' });
                n++;
            }
            if (n) { renderTray(); const tray = $('tvTray'); tray.scrollLeft = tray.scrollWidth; msgBox.focus(); }
        }
        $('tvTray').addEventListener('click', e => {
            const x = e.target.closest('[data-tv-unpend]');
            if (!x) return;
            const [p] = pending.splice(+x.dataset.tvUnpend, 1);
            if (p && p.url) URL.revokeObjectURL(p.url);
            renderTray();
        });
        $('tvAttach').addEventListener('click', () => $('tvFileInput').click());
        $('tvFileInput').addEventListener('change', e => { addFiles(e.target.files); e.target.value = ''; });
        msgBox.addEventListener('paste', e => {
            const files = [...(e.clipboardData ? e.clipboardData.items : [])].filter(it => it.kind === 'file').map(it => it.getAsFile()).filter(Boolean);
            if (!files.length) return;
            e.preventDefault();
            addFiles(files);
        });
        const wrap = $('tvComposer');
        ['dragenter', 'dragover'].forEach(t => wrap.addEventListener(t, e => {
            if (![...e.dataTransfer.types].includes('Files')) return;
            e.preventDefault(); wrap.classList.add('is-over');
        }));
        ['dragleave', 'drop'].forEach(t => wrap.addEventListener(t, e => { e.preventDefault(); wrap.classList.remove('is-over'); }));
        wrap.addEventListener('drop', e => { if (e.dataTransfer.files.length) addFiles(e.dataTransfer.files); });

        wrap.addEventListener('submit', e => {
            e.preventDefault();
            const text = msgBox.value.trim();
            if ((!text && !pending.length) || sending || !tid) return;
            const id = tid;
            const fd = new FormData();
            fd.append('ticket_id', id);
            fd.append('message', text);
            if (replyTo) fd.append('reply_to', replyTo.id);
            pending.forEach(p => fd.append('files[]', p.file, p.file.name));
            sending = true;
            sendBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
            autoGrow();
            fetch(opts.sendUrl, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: fd })
                .then(res => readJson(res, 'Could not send the message.'))
                .then(d => {
                    if (id !== tid) return;
                    msgBox.value = '';
                    clearPending();
                    setReply(null);
                    if (d.message) addLive([d.message], true);
                })
                .catch(err => toast(err.message, 'danger'))
                .finally(() => {
                    sending = false;
                    sendBtn.innerHTML = '<i class="fa-solid fa-paper-plane"></i>';
                    autoGrow();
                    msgBox.focus();
                });
        });

        /* ---------- Public ---------- */
        return {
            reset() {
                tid = 0; ticket = null; win = []; hasBefore = hasAfter = paging = false;
                msgTotal = maxSeen = missed = 0; newIds = new Set(); shown = new Set(); msgData = new Map();
                closeSearch(); pins = []; pinnedIds = new Set(); renderPins();
                thread.innerHTML = '<div class="tv-skel" style="width:60%"></div><div class="tv-skel" style="width:40%"></div><div class="tv-skel" style="width:70%"></div>';
                newPill.classList.add('d-none');
                msgBox.value = '';
                clearPending();
                setReply(null);
                autoGrow();
            },
            load(d) {
                tid = d.ticket.id; ticket = d.ticket; me = d.me; canReply = !!d.canReply;
                pins = (d.pins || []).map(view); pinnedIds = new Set(pins.map(p => p.id)); renderPins();
                win = (d.messages || []).map(view);
                hasBefore = !!d.has_before; hasAfter = false;
                msgTotal = d.msg_total || win.length;
                maxSeen = win.length ? win[win.length - 1].id : 0;
                render('bottom');
            },
            setTicket(t, reply) {
                ticket = t;
                if (reply !== undefined && reply !== canReply) { canReply = reply; render('anchor'); }
            },
            addLive,
            setPins,
            setRates,
            toBottom,
            autoGrow,
            focus() { msgBox.focus(); }
        };
    };

    /* =====================================================================
       2. TICKET LIVE (realtime hub)
       ===================================================================== */
    window.TicketLive = function (opts) {
        let es = null, url = '', cursor = { msg: 0, log: 0 }, active = false, deltaUrl = opts.deltaUrl || '';
        let syncing = false, again = false, retryTimer = null, waitTimer = null;
        const state = s => opts.onState && opts.onState(s);

        function sync() {
            if (!active) return;
            if (syncing) { again = true; return; }
            syncing = true;
            if (!deltaUrl) { syncing = false; return; }
            fetch(`${deltaUrl}&msg=${cursor.msg}&log=${cursor.log}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(res => readJson(res, 'Could not refresh the ticket.'))
                .then(d => {
                    if (!active) return;
                    cursor = d.cursor || cursor;
                    if (d.realtime && d.realtime.url) url = d.realtime.url;    // bagong token
                    opts.onDelta(d);
                })
                .catch(() => { /* susubukan ulit sa susunod na signal / reconnect */ })
                .finally(() => { syncing = false; if (again) { again = false; sync(); } });
        }

        function connect() {
            close();
            if (!active || document.hidden) return;
            if (!url) { state('off'); return; }
            es = new EventSource(url);
            es.addEventListener('ready', () => { clearTimeout(waitTimer); state('live'); sync(); });
            es.addEventListener('sync', sync);
            es.onerror = () => {
                if (!es) return;
                if (es.readyState === EventSource.CLOSED) {
                    // Hal. patay ang hub o expired ang token: subukan ulit mamaya (kukuha ng bagong token)
                    close();
                    state('off');
                    clearTimeout(retryTimer);
                    retryTimer = setTimeout(() => { sync(); setTimeout(connect, 500); }, 15000);
                } else {
                    clearTimeout(waitTimer);
                    waitTimer = setTimeout(() => state('wait'), 2500);
                }
            };
        }
        function close() {
            clearTimeout(waitTimer);
            if (es) { es.close(); es = null; }
        }

        document.addEventListener('visibilitychange', () => {
            if (!active) return;
            if (document.hidden) { close(); state('off'); }
            else { state('wait'); connect(); }
        });

        return {
            start(realtimeUrl, startCursor, startDeltaUrl) {
                active = true;
                if (startDeltaUrl) deltaUrl = startDeltaUrl;
                url = realtimeUrl || '';
                cursor = Object.assign({ msg: 0, log: 0 }, startCursor || {});
                state(url ? 'wait' : 'off');
                connect();
            },
            stop() { active = false; clearTimeout(retryTimer); close(); state('off'); },
            retry() { if (active) { state('wait'); sync(); connect(); } },
            sync,
            get cursor() { return cursor; },
            set cursor(c) { cursor = c; }
        };
    };
})();
