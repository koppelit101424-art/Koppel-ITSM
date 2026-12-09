/*
 * ============================================================================
 *  CONSULTATION MODE (Admin portal; kapag may window.ITSM_CONSULT)
 * ============================================================================
 *  ANO ITO : Habang naka-on:
 *              - Malayang nakakaikot at nakakapindot sa lahat ng page, pero
 *                WALANG nase-save (harang dito + sa server: shared/helpers/consult.php)
 *              - Kahon + comment sa anumang bahagi ng page:
 *                  right-click + drag   (o ang "Box" tool + left-drag)
 *              - Pin na may numero sa bawat kahon; pag pinindot: lumalabo ang
 *                paligid (spotlight) at lumalabas ang comment
 *              - Notes panel sa kanan: notes ng page na ito + iba pang page
 *              - Bar sa ibaba: pangalan ng konsultasyon, Box, Notes, Hide, Exit
 *            Tumatagal kahit lumipat ng page (page_nav.js): ang layer ay nasa
 *            .main (hindi napapalitan); notes ay kinukuha ulit bawat page.
 *  GAMIT   : admin/index.php (sa <head>, kapag consult_active()):
 *              window.ITSM_CONSULT = { id, code, title }
 *              <script src="../assets/js/consult_mode.js" defer></script>
 *            ?consult_note=<id> sa URL -> ipakita agad ang note na iyon
 *  DATA    : ?ajax=consult_notes | consult_note_save | consult_note_status |
 *            consult_note_delete | consult_exit   (admin/consult/consult_api.php)
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    'use strict';
    /* Pinapatakbo sa simula (kapag naka-mode na) o ng System Consultations page
       (window.itsmConsult.start(cfg)) nang walang reload ng page */
    function start(CFG) {
    if (!CFG || window.__consultMode) return;
    window.__consultMode = true;
    // Lahat ng listener sa window / document: tinatanggal pagka-Exit
    const offs = [];
    const on = (t, type, fn, opt) => { t.addEventListener(type, fn, opt); offs.push(() => t.removeEventListener(type, fn, opt)); };

    const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const toast = (m, t) => (window.showToast ? showToast(m, t || 'info') : console.log(m));
    const TAGS = { note: ['Note', 'bi-sticky'], issue: ['Issue', 'bi-bug'], idea: ['Idea', 'bi-lightbulb'], question: ['Question', 'bi-question-circle'] };
    const MIN = 10;                                           // pinakamaliit na kahon (px)
    const _fetch = window.fetch.bind(window);
    document.documentElement.classList.add('cm-on');

    // =====================================================================
    //  1. WALANG NASE-SAVE (client side; may harang din sa server)
    // =====================================================================
    let lastWarn = 0;
    const warn = () => { if (Date.now() - lastWarn > 2500) { lastWarn = Date.now(); toast('Consultation mode: changes are not saved.', 'warning'); } };
    // Pinapayagan: consult_*, at ang "nabasa na" ng notification bell (hindi data ng system)
    const isConsultUrl = u => /[?&]ajax=(consult_|notifications\b|ui_log\b|keepalive\b)/.test(String(u || ''));
    const prevFetch = window.fetch;
    window.fetch = function (input, init) {
        const method = String((init && init.method) || (input && input.method) || 'GET').toUpperCase();
        const url = typeof input === 'string' ? input : (input && input.url) || '';
        if (method !== 'GET' && method !== 'HEAD' && !isConsultUrl(url)) {
            warn();
            const body = JSON.stringify({ success: false, status: 'error', consult_block: true, read_only: true,
                                          message: 'Consultation mode is on: changes are not saved. Exit consultation mode to save.' });
            return Promise.resolve(new Response(body, { status: 403, headers: { 'Content-Type': 'application/json' } }));
        }
        return _fetch(input, init);
    };
    on(document, 'submit', e => {                // karaniwang form (POST)
        const f = e.target;
        if (!(f instanceof HTMLFormElement) || f.closest('.cm-ui')) return;
        if (String(f.getAttribute('method') || 'get').toLowerCase() !== 'post') return;
        e.preventDefault();
        e.stopImmediatePropagation();
        warn();
    }, true);

    // =====================================================================
    //  2. UI: bar, layer, panel
    // =====================================================================
    const bar = document.createElement('div');
    bar.className = 'cm-ui cm-bar';
    bar.setAttribute('role', 'toolbar');
    bar.setAttribute('aria-label', 'Consultation mode');
    bar.innerHTML = `
        <span class="cm-bar-live"><span class="cm-dot" aria-hidden="true"></span>Consultation mode</span>
        <span class="cm-bar-name" title="${esc(CFG.title)}"><b>${esc(CFG.code)}</b> ${esc(CFG.title)}</span>
        <span class="cm-bar-sep"></span>
        <button type="button" class="cm-bar-btn" data-cm="box" aria-pressed="false" title="Box tool: drag to draw (or right-click + drag anywhere)"><i class="bi bi-bounding-box"></i><span>Box</span></button>
        <button type="button" class="cm-bar-btn" data-cm="panel" aria-pressed="false" title="Notes on this page"><i class="bi bi-chat-square-text"></i><span>Notes</span><b class="cm-count" data-cm-count>0</b></button>
        <button type="button" class="cm-bar-btn" data-cm="hide" aria-pressed="false" title="Hide or show the boxes"><i class="bi bi-eye-slash"></i><span>Hide</span></button>
        <button type="button" class="cm-bar-btn is-exit" data-cm="exit" title="Exit consultation mode"><i class="bi bi-box-arrow-left"></i><span>Exit</span></button>`;
    document.body.appendChild(bar);

    const panel = document.createElement('aside');
    panel.className = 'cm-ui cm-panel';
    panel.hidden = true;
    panel.setAttribute('aria-label', 'Consultation notes');
    panel.innerHTML = `
        <div class="cm-panel-head"><b><i class="bi bi-chat-square-text me-1"></i>Notes</b>
            <label class="cm-panel-opt"><input type="checkbox" data-cm-showdone> Show resolved</label>
            <button type="button" class="cm-x" data-cm="panel" aria-label="Close notes"><i class="bi bi-x-lg"></i></button></div>
        <div class="cm-panel-tip"><i class="bi bi-mouse2"></i>Right-click + drag on the page to box an area, or use <b>Box</b>.</div>
        <div class="cm-panel-sec">This page</div>
        <div class="cm-list" data-cm-list></div>
        <div class="cm-panel-sec">Other pages</div>
        <div class="cm-pages" data-cm-pages></div>`;
    document.body.appendChild(panel);

    const catcher = document.createElement('div');        // Box tool: sumasalo ng left-drag (hindi napipindot ang page)
    catcher.className = 'cm-ui cm-catcher';
    catcher.hidden = true;
    document.body.appendChild(catcher);

    // =====================================================================
    //  LAYER: fixed; nasa ibabaw ng page, o NASA LOOB ng bukas na pop-up
    //  (hindi inaagaw ng focus trap ng Bootstrap). Ang kahon ay nakadikit
    //  sa mismong element sa ilalim nito: assets/js/mark_anchor.js
    // =====================================================================
    const A = window.ItsmAnchor;
    const content = () => document.querySelector('.main .content') || document.querySelector('.content') || document.body;
    const layer = document.createElement('div');
    layer.className = 'cm-ui cm-flayer';
    function hostLayer() { const h = A.host(); if (layer.parentNode !== h) h.appendChild(layer); return layer; }

    // Page ng URL: maikling slug (hal. /admin/purchasing-lmr) o ?page= -> itsmPageOf() ng page_boot.js
    const pageKey = () => (window.itsmPageOf && itsmPageOf(location.href)) || new URLSearchParams(location.search).get('page') || 'dashboard';
    // Link pabalik sa page na ito (para sa "Show on page"): index.php?page=<key>&<iba pang query>
    function pageUrl() {
        const q = new URLSearchParams(location.search);
        ['consult_note', 'fb_mark', 'page'].forEach(k => q.delete(k));
        return 'index.php?page=' + pageKey() + (q.toString() ? '&' + q.toString() : '');
    }
    function pageTitle() {
        const h = content().querySelector('h1, h2, h3, h4, h5, .card-title, .page-title');
        const t = (h && h.textContent.trim()) || document.title || pageKey();
        return t.replace(/\s+/g, ' ').slice(0, 150);
    }
    function context() {
        const m = A.topModal(), t = A.modalTitle(m);
        return t ? 'Pop-up: ' + t : '';
    }

    // =====================================================================
    //  3. NOTES NG PAGE
    // =====================================================================
    let notes = [], pages = [], showDone = false, focusId = 0, spot = null, card = null, tempBox = null, tempTarget = null, tempRect = null;
    const visibleNotes = () => notes.filter(n => showDone || n.status !== 'resolved');
    // Lumang note (walang target): sa .content o sa pop-up (anchor 'modal:<id>'), gaya ng dati
    const modalKeyOf = m => 'modal:' + (m.id || A.modalTitle(m).slice(0, 100));
    function legacyRect(n) {
        const top = A.topModal();
        let frame;
        if (n.anchor) { if (!top || modalKeyOf(top) !== n.anchor) return null; frame = top.querySelector('.modal-content') || top; }
        else { if (top) return null; frame = content(); }
        const fr = frame.getBoundingClientRect(), k = n.vw > 0 ? fr.width / n.vw : 1;
        const r = { left: fr.left + n.x * k, top: fr.top + n.y, width: Math.max(MIN, n.w * k), height: Math.max(MIN, n.h) };
        if (r.top + r.height < 0 || r.top > innerHeight) r.off = true;
        return r;
    }
    // Lumang note: sa parehong URL params lang (hal. request_id=982), gaya ng bagong note (mark_anchor.js)
    const SKIP_Q = ['page', 'consult_note', 'fb_mark', 'fb_resume', 'msg', 'msg_type', '_'];
    function legacyState(n) {
        const out = {};
        try { new URL(n.url || '', location.href).searchParams.forEach((v, k) => { if (SKIP_Q.indexOf(k) < 0) out[k] = v; }); } catch (e) {}
        return out;
    }
    const rectOf = n => (n.target ? A.resolve(n.target) : (A.sameState(legacyState(n)) ? legacyRect(n) : null));   // px sa viewport, o null kapag hindi nakikita
    const boxes = new Map();                                  // note id -> element (ina-update, hindi ginagawang bago)
    // Page na pinagkunan ng notes. Habang lumilipat ng page (page_nav.js: nauuna ang
    // URL at bagong laman bago ang itsm:navload), HUWAG ipakita ang kahon ng lumang page
    let notesKey = pageKey();
    function clearBoxes() { boxes.forEach(el => el.remove()); boxes.clear(); }
    function render() {
        if (!window.__consultMode) return;
        if (notesKey !== pageKey()) {                         // ibang page na: walang kahon hanggang makuha ang notes nito
            if (boxes.size) clearBoxes();
            if (focusId) closeSpot();
            return;
        }
        const L = hostLayer(), list = visibleNotes(), seen = new Set();
        list.forEach((n, i) => {
            const r = rectOf(n);
            if (!r) return;
            seen.add(n.id);
            let el = boxes.get(n.id);
            if (!el) { el = document.createElement('div'); el.innerHTML = '<button type="button" class="cm-pin"></button>'; boxes.set(n.id, el); }
            el.className = 'cm-box is-' + n.tag + (n.status === 'resolved' ? ' is-done' : '') + (n.id === focusId ? ' is-focus' : '');
            el.dataset.note = n.id;
            el.title = n.comment.slice(0, 140);
            const pin = el.firstChild;
            pin.dataset.pin = n.id;
            pin.textContent = i + 1;
            pin.setAttribute('aria-label', 'Note ' + (i + 1));
            Object.assign(el.style, { left: r.left + 'px', top: r.top + 'px', width: r.width + 'px', height: r.height + 'px' });
            if (el.parentNode !== L) L.appendChild(el);
        });
        boxes.forEach((el, id) => { if (!seen.has(id)) { el.remove(); if (!notes.some(n => n.id === id)) boxes.delete(id); } });
        // Spotlight at card: sumusunod sa kahon (scroll, pop-up, lipat ng view)
        if (focusId) {
            const n = notes.find(x => x.id === focusId), r = n && seen.has(focusId) ? rectOf(n) : null;
            if (!r) closeSpot();
            else { placeSpot(r); if (card) { if (card.parentNode !== A.host()) A.host().appendChild(card); placeNear(card, r); } }
        }
        // Bagong kahon habang nagsusulat
        if (tempBox) {
            const r = (tempTarget && A.resolve(tempTarget)) || tempRect;
            Object.assign(tempBox.style, { left: r.left + 'px', top: r.top + 'px', width: r.width + 'px', height: r.height + 'px' });
            if (tempBox.parentNode !== L) L.appendChild(tempBox);
            if (pop) placeNear(pop, r);
        }
    }
    // Panel + bilang (kapag nagbago lang ang notes, hindi bawat frame)
    function renderPanel() {
        const list = visibleNotes();
        bar.querySelector('[data-cm-count]').textContent = notes.filter(n => n.status !== 'resolved').length;
        panel.querySelector('[data-cm-list]').innerHTML = list.length ? list.map((n, i) => `
            <button type="button" class="cm-item${n.status === 'resolved' ? ' is-done' : ''}${n.id === focusId ? ' active' : ''}" data-pin="${n.id}">
                <span class="cm-item-no is-${esc(n.tag)}">${i + 1}</span>
                <span class="cm-item-txt"><b>${esc(n.comment)}</b><small><i class="bi ${TAGS[n.tag] ? TAGS[n.tag][1] : 'bi-sticky'}"></i> ${esc(TAGS[n.tag] ? TAGS[n.tag][0] : n.tag)} · ${esc(n.by)} · ${esc(n.at)}${n.context ? ' · ' + esc(n.context) : ''}</small></span>
            </button>`).join('') : '<div class="cm-empty">No notes on this page yet.</div>';
        const others = pages.filter(p => p.page_key !== pageKey());
        panel.querySelector('[data-cm-pages]').innerHTML = others.length ? others.map(p => `
            <a class="cm-page" href="${esc(p.url || ('?page=' + p.page_key))}"><i class="bi bi-window"></i><span>${esc(p.title || p.page_key)}</span><b>${p.open}</b><small>/ ${p.total}</small></a>`).join('')
            : '<div class="cm-empty">No notes on other pages.</div>';
    }
    let loadSeq = 0;
    function load() {
        const my = ++loadSeq, key = pageKey();
        return _fetch('?ajax=consult_notes&page_key=' + encodeURIComponent(key), { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } })
            .then(r => r.json()).then(d => {
                if (my !== loadSeq || !d.success || key !== pageKey()) return;
                notes = d.notes || []; pages = d.pages || []; notesKey = key;
                render(); renderPanel();
                const want = +new URLSearchParams(location.search).get('consult_note') || 0;
                if (want && notes.some(n => n.id === want)) setTimeout(() => spotlight(want, true), 450);
            }).catch(() => {});
    }
    function api(action, data) {
        const fd = new FormData();
        Object.keys(data).forEach(k => fd.append(k, data[k]));
        return _fetch('?ajax=' + action, { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(r => r.json().catch(() => ({ success: false, message: 'Unexpected server response.' })))
            .then(d => { if (!d.success) throw Object.assign(new Error(d.message || 'Something went wrong.'), { data: d }); return d; });
    }

    // =====================================================================
    //  4. PAGGUHIT NG KAHON (right-click + drag, o Box tool + left-drag)
    // =====================================================================
    let drag = null, suppressCtx = false, tool = false;
    const ghost = document.createElement('div');
    ghost.className = 'cm-ui cm-ghost';
    ghost.hidden = true;
    document.body.appendChild(ghost);
    const notOurs = el => !(el && el.closest && el.closest('.cm-bar, .cm-panel, .cm-pop'));
    function startDrag(e) { drag = { cx0: e.clientX, cy0: e.clientY, cx1: e.clientX, cy1: e.clientY, moved: false }; }
    function moveDrag(e) {
        if (!drag) return;
        drag.cx1 = e.clientX; drag.cy1 = e.clientY;
        if (!drag.moved && (Math.abs(drag.cx1 - drag.cx0) > 8 || Math.abs(drag.cy1 - drag.cy0) > 8)) {
            drag.moved = true;
            document.documentElement.classList.add('cm-drawing');
            ghost.hidden = false;
        }
        if (!drag.moved) return;
        Object.assign(ghost.style, { left: Math.min(drag.cx0, drag.cx1) + 'px', top: Math.min(drag.cy0, drag.cy1) + 'px',
                                     width: Math.abs(drag.cx1 - drag.cx0) + 'px', height: Math.abs(drag.cy1 - drag.cy0) + 'px' });
    }
    function endDrag() {
        if (!drag) return false;
        const d = drag;
        drag = null;
        document.documentElement.classList.remove('cm-drawing');
        ghost.hidden = true;
        if (!d.moved) return false;
        const r = { left: Math.min(d.cx0, d.cx1), top: Math.min(d.cy0, d.cy1), width: Math.abs(d.cx1 - d.cx0), height: Math.abs(d.cy1 - d.cy0) };
        if (r.width < MIN || r.height < MIN) return true;
        // Lumang sukat (fallback): mula sa .content
        const fr = content().getBoundingClientRect();
        compose({ target: A.capture(r), rect: r, x: Math.round(r.left - fr.left), y: Math.round(r.top - fr.top), w: Math.round(r.width), h: Math.round(r.height), vw: Math.round(fr.width) });
        return true;
    }
    on(window, 'mousedown', e => {
        if (e.button !== 2 || !notOurs(e.target)) return;      // right-click lang (puwede ring sa ibabaw ng ibang kahon)
        startDrag(e);
    }, true);
    on(window, 'mousemove', moveDrag, true);
    on(window, 'mouseup', e => {
        if (e.button === 2 && drag) { if (endDrag()) { suppressCtx = true; setTimeout(() => { suppressCtx = false; }, 400); } }
    }, true);
    // Kapag gumuhit (hinila): huwag nang ilabas ang right-click menu ng page / browser
    on(window, 'contextmenu', e => {
        if (suppressCtx || (drag && drag.moved)) { e.preventDefault(); e.stopImmediatePropagation(); suppressCtx = false; }
    }, true);
    // Box tool
    function setTool(on) {
        tool = on;
        catcher.hidden = !on;
        bar.querySelector('[data-cm="box"]').setAttribute('aria-pressed', String(on));
        bar.querySelector('[data-cm="box"]').classList.toggle('active', on);
    }
    catcher.addEventListener('mousedown', e => { if (e.button === 0) { e.preventDefault(); startDrag(e); } });
    catcher.addEventListener('mouseup', e => { if (e.button === 0 && drag) { endDrag(); } });

    // =====================================================================
    //  5. COMMENT (bagong kahon o i-edit)
    // =====================================================================
    let pop = null;
    function closePop() { if (pop) { pop.remove(); pop = null; } }
    function placeNear(el, r) {                              // r = rect sa viewport (px)
        const W = el.offsetWidth, H = el.offsetHeight;
        let left = r.left + r.width + 12, top = r.top;
        if (left + W > innerWidth - 12) left = r.left - W - 12;
        if (left < 12) { left = Math.min(innerWidth - W - 12, Math.max(12, r.left)); top = r.top + r.height + 12; }
        top = Math.max(12, Math.min(innerHeight - H - 70, top));
        el.style.left = left + 'px';
        el.style.top = top + 'px';
    }
    function compose(box, note) {
        closePop();
        closeSpot();
        const n = note || Object.assign({ id: 0, comment: '', tag: 'note' }, box);
        const r0 = note ? rectOf(note) : box.rect;
        if (!r0) { toast('Open the part of the page where this note is first.', 'warning'); return; }
        if (!note) {
            tempBox = document.createElement('div');
            tempBox.className = 'cm-box is-new';
            tempTarget = box.target; tempRect = box.rect;
            hostLayer().appendChild(tempBox);
        }
        pop = document.createElement('div');
        pop.className = 'cm-ui cm-pop cm-compose';
        pop.setAttribute('role', 'dialog');
        pop.setAttribute('aria-label', note ? 'Edit note' : 'Add a note');
        pop.innerHTML = `
            <div class="cm-pop-head"><b>${note ? 'Edit note' : 'Add a note'}</b><button type="button" class="cm-x" data-pop="cancel" aria-label="Cancel"><i class="bi bi-x-lg"></i></button></div>
            <div class="cm-tags" role="radiogroup" aria-label="Type">${Object.entries(TAGS).map(([k, [t, ic]]) =>
                `<button type="button" class="cm-tag is-${k}${n.tag === k ? ' active' : ''}" role="radio" aria-checked="${n.tag === k}" data-tag="${k}"><i class="bi ${ic}"></i>${t}</button>`).join('')}</div>
            <textarea class="form-control cm-text" rows="4" maxlength="4000" placeholder="What should be noted about this area?">${esc(n.comment)}</textarea>
            <div class="cm-pop-err" hidden></div>
            <div class="cm-pop-foot"><small>${esc(context() || pageTitle())}</small>
                <button type="button" class="btn btn-sm btn-light" data-pop="cancel">Cancel</button>
                <button type="button" class="btn btn-sm btn-primary" data-pop="save"><i class="bi bi-check2 me-1"></i>Save note</button></div>`;
        A.host().appendChild(pop);                            // sa loob ng pop-up: hindi inaagaw ang focus
        placeNear(pop, r0);
        render();
        const ta = pop.querySelector('.cm-text');
        setTimeout(() => ta.focus(), 30);
        let tag = n.tag;
        const done = () => { if (tempBox) tempBox.remove(); tempBox = tempTarget = tempRect = null; closePop(); };
        pop.addEventListener('click', e => {
            const t = e.target.closest('[data-tag]');
            if (t) { tag = t.dataset.tag; pop.querySelectorAll('[data-tag]').forEach(x => { x.classList.toggle('active', x === t); x.setAttribute('aria-checked', String(x === t)); }); return; }
            const b = e.target.closest('[data-pop]');
            if (!b) return;
            if (b.dataset.pop === 'cancel') { done(); return; }
            const text = ta.value.trim();
            const err = pop.querySelector('.cm-pop-err');
            if (!text) { err.textContent = 'Write a comment.'; err.hidden = false; ta.focus(); return; }
            b.disabled = true;
            const data = note ? { id: note.id, comment: text, tag }
                : { page_key: pageKey(), page_title: pageTitle(), url: pageUrl(), context: context(), anchor: '',
                    target: JSON.stringify(n.target || null), x: n.x, y: n.y, w: n.w, h: n.h, vw: n.vw, comment: text, tag };
            api('consult_note_save', data).then(d => {
                done();
                toast(d.message, 'success');
                return load().then(() => spotlight(d.note.id));
            }).catch(er => { b.disabled = false; err.textContent = er.message; err.hidden = false; });
        });
        pop.addEventListener('keydown', e => {
            if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); done(); }
            if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); pop.querySelector('[data-pop="save"]').click(); }
        });
        if (tool) setTool(false);
    }

    // =====================================================================
    //  6. SPOTLIGHT (lumalabo ang paligid + lumalabas ang comment)
    // =====================================================================
    function placeSpot(r) {
        if (!spot) return;
        Object.assign(spot.style, { left: r.left - 6 + 'px', top: r.top - 6 + 'px', width: r.width + 12 + 'px', height: r.height + 12 + 'px' });
        if (spot.parentNode !== layer) layer.appendChild(spot);
    }
    function closeSpot() {
        if (spot) { spot.remove(); spot = null; }
        if (card) { card.remove(); card = null; }
        const had = focusId;
        focusId = 0;
        panel.querySelectorAll('.cm-item.active').forEach(x => x.classList.remove('active'));
        document.documentElement.classList.remove('cm-spotlit');
        if (had) { const el = boxes.get(had); if (el) el.classList.remove('is-focus'); }
    }
    function where(n) {                                       // bakit hindi nakikita ang kahon
        if (n.target && !A.sameState(n.target.st)) return 'other';
        return n.context ? 'This note is in a pop-up (' + n.context.replace(/^Pop-up: /, '') + '). Open it to see the box.'
                         : 'This note is on a part of the page that is not shown now (for example a tab or a closed section). Open it to see the box.';
    }
    function spotlight(id, fromLink, opened) {
        let n = visibleNotes().find(x => x.id === id);
        if (!n) { n = notes.find(x => x.id === id); if (n && n.status === 'resolved') { showDone = true; panel.querySelector('[data-cm-showdone]').checked = true; renderPanel(); } }
        if (!n) return;
        closePop();
        closeSpot();
        if (n.target) A.reveal(n.target);                             // i-scroll muna (page, pop-up, table) papunta sa kahon
        const r = rectOf(n);
        if (!r) {
            // Nasa pop-up na sarado: buksan ito, saka ipakita ang kahon
            if (!opened && (!n.target || A.sameState(n.target.st)) && A.openModalOf(n.target, n.anchor)) {
                const once = () => { document.removeEventListener('shown.bs.modal', once); setTimeout(() => spotlight(id, true, true), 250); };
                document.addEventListener('shown.bs.modal', once);
                return;
            }
            const w = where(n);
            if (w === 'other' && !fromLink && n.url) {          // ibang record / view ng page: pumunta roon
                const u = n.url + (n.url.indexOf('?') < 0 ? '?' : '&') + 'consult_note=' + n.id;
                if (window.itsmNav) itsmNav.go(u); else location.href = u;
            } else toast(w === 'other' ? 'This note is on another record or view of this page.' : w, 'info');
            return;
        }
        focusId = id;
        if (r.off && !n.target) window.scrollBy({ top: r.top - innerHeight / 3, behavior: 'smooth' });
        spot = document.createElement('div');
        spot.className = 'cm-spot';
        placeSpot(r);
        document.documentElement.classList.add('cm-spotlit');
        const all = visibleNotes(), idx = all.findIndex(x => x.id === id);
        card = document.createElement('div');
        card.className = 'cm-ui cm-pop cm-card';
        card.setAttribute('role', 'dialog');
        card.setAttribute('aria-label', 'Note ' + (idx + 1));
        const [tl, ti] = TAGS[n.tag] || ['Note', 'bi-sticky'];
        card.innerHTML = `
            <div class="cm-pop-head"><span class="cm-item-no is-${esc(n.tag)}">${idx + 1}</span><span class="cm-card-tag is-${esc(n.tag)}"><i class="bi ${ti}"></i>${tl}</span>
                ${n.status === 'resolved' ? '<span class="cm-done-tag"><i class="bi bi-check2"></i>Resolved</span>' : ''}
                <button type="button" class="cm-x ms-auto" data-c="close" aria-label="Close"><i class="bi bi-x-lg"></i></button></div>
            <div class="cm-card-text">${esc(n.comment).replace(/\n/g, '<br>')}</div>
            <div class="cm-card-meta">${esc(n.by)} · ${esc(n.at)}${n.context ? '<br>' + esc(n.context) : ''}</div>
            <div class="cm-pop-foot">
                <button type="button" class="btn btn-sm btn-light" data-c="prev" ${all.length < 2 ? 'disabled' : ''} title="Previous (P)"><i class="bi bi-chevron-left"></i></button>
                <button type="button" class="btn btn-sm btn-light" data-c="next" ${all.length < 2 ? 'disabled' : ''} title="Next (N)"><i class="bi bi-chevron-right"></i></button>
                <span class="ms-auto"></span>
                <button type="button" class="btn btn-sm btn-light" data-c="edit" title="Edit"><i class="bi bi-pencil"></i></button>
                <button type="button" class="btn btn-sm btn-light text-danger" data-c="delete" title="Delete"><i class="bi bi-trash"></i></button>
                <button type="button" class="btn btn-sm ${n.status === 'resolved' ? 'btn-outline-secondary' : 'btn-success'}" data-c="resolve">${n.status === 'resolved' ? 'Reopen' : '<i class="bi bi-check2 me-1"></i>Resolve'}</button>
            </div>`;
        A.host().appendChild(card);
        placeNear(card, r);
        setTimeout(() => { if (card) card.querySelector('[data-c="close"]').focus({ preventScroll: true }); }, 60);
        panel.querySelectorAll('.cm-item').forEach(x => x.classList.toggle('active', +x.dataset.pin === id));
        render();
        card.addEventListener('click', e => {
            const b = e.target.closest('[data-c]');
            if (!b) return;
            const a = b.dataset.c;
            if (a === 'close') closeSpot();
            if (a === 'prev' || a === 'next') { const k = all.length; spotlight(all[(idx + (a === 'next' ? 1 : -1) + k) % k].id); }
            if (a === 'edit') { closeSpot(); compose(null, n); }
            if (a === 'resolve') api('consult_note_status', { id: n.id, status: n.status === 'resolved' ? 'open' : 'resolved' })
                .then(d => { toast(d.message, 'success'); return load().then(() => { if (d.note.status === 'resolved' && !showDone) closeSpot(); else spotlight(n.id); }); })
                .catch(er => toast(er.message, 'danger'));
            if (a === 'delete') {
                const go = () => api('consult_note_delete', { id: n.id }).then(d => { toast(d.message, 'success'); closeSpot(); return load(); });
                if (window.itsmConfirm) itsmConfirm({ title: 'Delete this note?', message: 'The box and its comment will be removed.', confirmText: 'Delete', variant: 'danger', onConfirm: go });
                else if (confirm('Delete this note?')) go().catch(er => toast(er.message, 'danger'));
            }
        });
    }

    // =====================================================================
    //  7. MGA PINDOT AT KEYBOARD
    // =====================================================================
    on(document, 'click', e => {
        // Pin, ang mismong kahon, o ang note sa panel -> ipakita ang note
        const hit = e.target.closest('.cm-flayer .cm-box[data-note], .cm-panel [data-pin]');
        if (hit) { e.preventDefault(); e.stopPropagation(); spotlight(+(hit.dataset.note || hit.dataset.pin)); return; }
        if (spot && !e.target.closest('.cm-pop, .cm-bar, .cm-panel, .modal, .itsm-confirm')) closeSpot();
    }, true);
    bar.addEventListener('click', e => {
        const b = e.target.closest('[data-cm]');
        if (!b) return;
        const a = b.dataset.cm;
        if (a === 'box') setTool(!tool);
        if (a === 'hide') { const on = document.documentElement.classList.toggle('cm-hide'); b.setAttribute('aria-pressed', String(on)); b.classList.toggle('active', on); b.querySelector('span').textContent = on ? 'Show' : 'Hide'; if (on) closeSpot(); }
        if (a === 'exit') {
            api('consult_exit', {}).then(d => { stop(); toast(d.message || 'Consultation mode is off.', 'success'); document.dispatchEvent(new CustomEvent('itsm:consult', { detail: { on: false } })); })
                .catch(er => toast(er.message, 'danger'));
        }
        if (a === 'panel') togglePanel();
    });
    panel.addEventListener('click', e => { if (e.target.closest('[data-cm="panel"]')) togglePanel(false); });
    panel.querySelector('[data-cm-showdone]').addEventListener('change', e => { showDone = e.target.checked; closeSpot(); render(); renderPanel(); });
    function togglePanel(force) {
        const on = force === undefined ? panel.hidden : force;
        panel.hidden = !on;
        document.documentElement.classList.toggle('cm-panel-on', on);
        bar.querySelector('[data-cm="panel"]').setAttribute('aria-pressed', String(on));
        bar.querySelector('[data-cm="panel"]').classList.toggle('active', on);
        setTimeout(render, 320);                                // nagbago ang lapad ng page (transitionend din)
    }
    on(document, 'keydown', e => {
        if (e.target.closest && e.target.closest('input, textarea, select, [contenteditable]')) return;
        if (e.key === 'Escape' && (spot || tool)) { closeSpot(); setTool(false); }
        if (spot && (e.key === 'n' || e.key === 'N' || e.key === 'p' || e.key === 'P')) {
            const all = visibleNotes(), i = all.findIndex(x => x.id === focusId), k = all.length;
            if (k > 1) spotlight(all[(i + (e.key.toLowerCase() === 'n' ? 1 : -1) + k) % k].id);
        }
    });
    // Scroll, resize, pop-up, lipat ng view / page, pagbabago ng DOM -> ilipat ang mga kahon
    const unwatch = A.watch(render);
    on(document, 'hidden.bs.modal', e => {                    // nagsara ang pop-up na may sinusulat na note
        if (pop && e.target.contains(pop)) { if (tempBox) tempBox.remove(); tempBox = tempTarget = tempRect = null; closePop(); }
        if (card && e.target.contains(card)) closeSpot();
    });
    // Lumipat ng page (page_nav.js): bagong notes
    on(document, 'itsm:navload', () => { closePop(); closeSpot(); setTool(false); notes = []; notesKey = pageKey(); clearBoxes(); render(); renderPanel(); load(); });
    // Back / Forward ng browser: tanggalin agad ang mga kahon (bago pa mapalitan ang laman)
    on(window, 'popstate', () => { if (notesKey !== pageKey()) { closePop(); clearBoxes(); if (focusId) closeSpot(); } });

    // EXIT nang walang reload: alisin ang bar, layer, mga listener at ang harang sa fetch
    function stop() {
        closePop(); closeSpot(); setTool(false);
        offs.forEach(f => f()); offs.length = 0;
        unwatch();
        if (window.fetch !== prevFetch) window.fetch = prevFetch;
        [bar, panel, catcher, ghost, layer].forEach(x => x && x.remove());
        boxes.clear();
        document.querySelectorAll('.cm-mlayer, .cm-flayer').forEach(x => x.remove());
        ['cm-on', 'cm-hide', 'cm-panel-on', 'cm-spotlit', 'cm-drawing'].forEach(c => document.documentElement.classList.remove(c));
        window.ITSM_CONSULT = null;
        window.__consultMode = false;
    }
    load();
    window.itsmConsult.stop = stop;
    }

    window.itsmConsult = { start: cfg => { window.ITSM_CONSULT = cfg; start(cfg); }, stop: () => {} };
    if (window.ITSM_CONSULT) start(window.ITSM_CONSULT);
})();
