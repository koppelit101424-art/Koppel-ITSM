/*
 * ============================================================================
 *  FEEDBACK / ISSUE: "MARK ON THE PAGE" + "SHOW ON PAGE" (user + admin portal)
 * ============================================================================
 *  ANO ITO : 1. PAG-MARK (habang nagre-report): galing sa feedback form, iikot
 *               sa kahit anong page at gagawa ng kahon + maikling note:
 *                 right-click + drag   (o "Box" tool + left-drag)
 *               Bar sa ibaba: "Marking for your report · N marks · Box · Done · Cancel".
 *               Pindot sa kahon = makikita ang note (may Remove).
 *               Done -> balik sa feedback form (buo pa ang laman + mga marka).
 *               Nakatabi sa sessionStorage 'fbMark' (kaya tuloy kahit lumipat ng page).
 *            2. SHOW ON PAGE (pagtingin / pag-track): ?fb_mark=<id> sa URL ->
 *               lumalabo ang paligid at lumalabas ang kahon + note ng nag-report.
 *            Ang kahon ay NAKADIKIT sa mismong element (assets/js/mark_anchor.js):
 *            sumusunod sa scroll, pop-up, table at lipat ng view / record.
 *            Hindi hinaharangan ang pag-save (normal na paggamit habang nagre-report).
 *  GAMIT   : <link rel="stylesheet" href="../assets/css/consult_mode.css">
 *            <script src="../assets/js/mark_anchor.js" defer></script>
 *            <script src="../assets/js/feedback_mark.js" defer></script>   (sa <head> ng portal)
 *            window.FBMark.start({ draft, files, marks, from })   (feedback_form.js)
 *            window.FBMark.take()  -> itinabing laman (kapag bumalik), saka binubura
 *  DATA    : sessionStorage 'fbMark' ; GET ?ajax=feedback&mark=<id> (shared/feedback/api.php)
 *  OUTPUT  : window.FBMark
 * ============================================================================
 */
(function () {
    'use strict';
    if (window.FBMark) return;
    const A = window.ItsmAnchor;
    const KEY = 'fbMark';
    const MIN = 10;
    const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const toast = (m, t) => (window.showToast ? showToast(m, t || 'info') : console.log(m));
    const read = () => { try { return JSON.parse(sessionStorage.getItem(KEY) || 'null'); } catch (_) { return null; } };
    const write = v => sessionStorage.setItem(KEY, JSON.stringify(v));      // puwedeng mag-error kapag puno
    const content = () => document.querySelector('.main .content') || document.querySelector('.content') || document.body;
    // Page ng URL: maikling slug (hal. /admin/purchasing-lmr) o ?page= -> itsmPageOf() ng page_boot.js
    const pageKey = () => (window.itsmPageOf && itsmPageOf(location.href)) || new URLSearchParams(location.search).get('page') || 'dashboard';
    function pageUrl() {
        const q = new URLSearchParams(location.search);
        ['consult_note', 'fb_mark', 'page'].forEach(k => q.delete(k));
        return 'index.php?page=' + pageKey() + (q.toString() ? '&' + q.toString() : '');
    }
    function pageTitle() {
        const h = content().querySelector('h1, h2, h3, h4, h5, .card-title, .page-title');
        return ((h && h.textContent.trim()) || document.title || pageKey()).replace(/\s+/g, ' ').slice(0, 150);
    }
    function context() {
        const t = A.modalTitle(A.topModal());
        return t ? 'Pop-up: ' + t : '';
    }
    function placeNear(el, r) {                              // r = rect sa viewport
        const W = el.offsetWidth, H = el.offsetHeight;
        let left = r.left + r.width + 12, top = r.top;
        if (left + W > innerWidth - 12) left = r.left - W - 12;
        if (left < 12) { left = Math.min(innerWidth - W - 12, Math.max(12, r.left)); top = r.top + r.height + 12; }
        top = Math.max(12, Math.min(innerHeight - H - 70, top));
        el.style.left = left + 'px';
        el.style.top = top + 'px';
    }

    // ---- Layer: fixed; sa ibabaw ng page o NASA LOOB ng bukas na pop-up ----
    const layer = document.createElement('div');
    layer.className = 'cm-ui cm-flayer';
    function hostLayer() { const h = A.host(); if (layer.parentNode !== h) h.appendChild(layer); return layer; }
    // Lumang marka (walang target): mula sa .content o sa pop-up (anchor 'modal:<id>')
    const modalKeyOf = m => 'modal:' + (m.id || A.modalTitle(m).slice(0, 100));
    function legacyRect(n) {
        const top = A.topModal();
        let frame;
        if (n.anchor) { if (!top || modalKeyOf(top) !== n.anchor) return null; frame = top.querySelector('.modal-content') || top; }
        else { if (top) return null; frame = content(); }
        const fr = frame.getBoundingClientRect(), k = n.vw > 0 ? fr.width / n.vw : 1;
        return { left: fr.left + n.x * k, top: fr.top + n.y, width: Math.max(MIN, n.w * k), height: Math.max(MIN, n.h) };
    }
    const rectOf = n => (n.target ? A.resolve(n.target) : legacyRect(n));

    // =====================================================================
    //  1. PAG-MARK (habang nagre-report)
    // =====================================================================
    let bar = null, catcher = null, ghost = null, drag = null, suppressCtx = false, tool = false, pop = null;
    let temp = null;                                          // { el, target, rect } habang nagsusulat
    let view = null;                                          // { card, spot, mark } : "Show on page" o pindot sa sariling marka
    let unwatch = null;
    const boxes = [];
    const state = () => read() || {};
    const active = () => !!state().active;

    function render() {
        const L = hostLayer();
        // Mga marka habang nagre-report
        const list = active() ? (state().marks || []).map((m, i) => Object.assign({ no: i + 1, idx: i }, m)).filter(m => m.page_key === pageKey()) : [];
        let used = 0;
        list.forEach(m => {
            const r = rectOf(m);
            if (!r) return;
            let el = boxes[used];
            if (!el) { el = document.createElement('div'); el.className = 'cm-box is-issue'; el.innerHTML = '<span class="cm-pin"></span>'; boxes.push(el); }
            used++;
            el.dataset.mark = m.idx;
            el.title = m.comment || 'Mark ' + m.no;
            el.firstChild.textContent = m.no;
            Object.assign(el.style, { left: r.left + 'px', top: r.top + 'px', width: r.width + 'px', height: r.height + 'px' });
            if (el.parentNode !== L) L.appendChild(el);
        });
        boxes.slice(used).forEach(el => el.remove());
        boxes.length = used;
        // Bagong kahon habang nagsusulat
        if (temp) {
            const r = (temp.target && A.resolve(temp.target)) || temp.rect;
            Object.assign(temp.el.style, { left: r.left + 'px', top: r.top + 'px', width: r.width + 'px', height: r.height + 'px' });
            if (temp.el.parentNode !== L) L.appendChild(temp.el);
            if (pop) placeNear(pop, r);
        }
        // Spotlight ng tinitingnang marka
        if (view) {
            const r = rectOf(view.mark);
            if (!r) { view.spot.hidden = true; view.card.hidden = true; }
            else {
                view.spot.hidden = false; view.card.hidden = false;
                Object.assign(view.spot.style, { left: r.left - 6 + 'px', top: r.top - 6 + 'px', width: r.width + 12 + 'px', height: r.height + 12 + 'px' });
                if (view.spot.parentNode !== L) L.appendChild(view.spot);
                if (view.card.parentNode !== A.host()) A.host().appendChild(view.card);
                placeNear(view.card, r);
            }
        }
        if (bar) bar.querySelector('[data-fm-count]').textContent = (state().marks || []).length;
    }
    function ensureWatch() { if (!unwatch) unwatch = A.watch(render); }

    function buildBar() {
        if (bar) return;
        bar = document.createElement('div');
        bar.className = 'cm-ui cm-bar fm-bar';
        bar.setAttribute('role', 'toolbar');
        bar.setAttribute('aria-label', 'Marking for your report');
        bar.innerHTML = `
            <span class="cm-bar-live fm-live"><i class="bi bi-bounding-box"></i>Marking for your report</span>
            <span class="cm-bar-name">Right-click and drag around the problem</span>
            <span class="cm-bar-sep"></span>
            <button type="button" class="cm-bar-btn" data-fm="box" aria-pressed="false" title="Box tool: drag to draw"><i class="bi bi-bounding-box"></i><span>Box</span></button>
            <span class="cm-bar-btn fm-count-wrap" title="Marks so far"><i class="bi bi-pin-angle"></i><span>Marks</span><b class="cm-count" data-fm-count>0</b></span>
            <button type="button" class="cm-bar-btn" data-fm="cancel" title="Stop marking and discard the marks"><i class="bi bi-x-lg"></i><span>Cancel</span></button>
            <button type="button" class="cm-bar-btn is-exit fm-done" data-fm="done" title="Back to your report"><i class="bi bi-check2"></i><span>Done</span></button>`;
        document.body.appendChild(bar);
        catcher = document.createElement('div');
        catcher.className = 'cm-ui cm-catcher';
        catcher.hidden = true;
        document.body.appendChild(catcher);
        ghost = document.createElement('div');
        ghost.className = 'cm-ui cm-ghost';
        ghost.hidden = true;
        document.body.appendChild(ghost);
        bar.addEventListener('click', e => {
            const b = e.target.closest('[data-fm]');
            if (!b) return;
            if (b.dataset.fm === 'box') setTool(!tool);
            if (b.dataset.fm === 'done') finish();
            if (b.dataset.fm === 'cancel') {
                const go = () => { sessionStorage.removeItem(KEY); stop(); toast('Marking stopped. Your report was not sent.', 'info'); };
                if (window.itsmConfirm) itsmConfirm({ title: 'Stop marking?', message: 'Your marks and the report you started will be discarded.', confirmText: 'Discard', variant: 'warning' }).then(ok => { if (ok) go(); });
                else if (confirm('Discard your marks and the report you started?')) go();
            }
        });
        catcher.addEventListener('mousedown', e => { if (e.button === 0) { e.preventDefault(); startDrag(e); } });
        catcher.addEventListener('mouseup', e => { if (e.button === 0 && drag) endDrag(); });
        ensureWatch();
    }
    function setTool(on) {
        tool = on;
        if (!catcher) return;
        catcher.hidden = !on;
        const b = bar.querySelector('[data-fm="box"]');
        b.setAttribute('aria-pressed', String(on));
        b.classList.toggle('active', on);
    }
    function closeView() { if (view) { view.spot.remove(); view.card.remove(); view = null; document.removeEventListener('keydown', viewKey); } }
    function viewKey(e) { if (e.key === 'Escape') closeView(); }
    function stop() {
        setTool(false);
        if (pop) { pop.remove(); pop = null; }
        if (temp) { temp.el.remove(); temp = null; }
        closeView();
        [bar, catcher, ghost].forEach(x => x && x.remove());
        bar = catcher = ghost = null;
        boxes.forEach(el => el.remove()); boxes.length = 0;
        if (unwatch) { unwatch(); unwatch = null; }
        layer.remove();
    }
    function finish() {
        const s = state();
        s.active = false; s.resume = true;
        write(s);
        location.href = location.pathname.replace(/[^\/]*$/, '') + 'index.php?page=feedback&fb_resume=1';   // folder ng portal (hindi slug)
    }
    function startDrag(e) { drag = { cx0: e.clientX, cy0: e.clientY, cx1: e.clientX, cy1: e.clientY, moved: false }; }
    function moveDrag(e) {
        if (!drag) return;
        drag.cx1 = e.clientX; drag.cy1 = e.clientY;
        if (!drag.moved && (Math.abs(drag.cx1 - drag.cx0) > 8 || Math.abs(drag.cy1 - drag.cy0) > 8)) { drag.moved = true; document.documentElement.classList.add('cm-drawing'); ghost.hidden = false; }
        if (!drag.moved) return;
        Object.assign(ghost.style, { left: Math.min(drag.cx0, drag.cx1) + 'px', top: Math.min(drag.cy0, drag.cy1) + 'px', width: Math.abs(drag.cx1 - drag.cx0) + 'px', height: Math.abs(drag.cy1 - drag.cy0) + 'px' });
    }
    function endDrag() {
        if (!drag) return false;
        const d = drag;
        drag = null;
        document.documentElement.classList.remove('cm-drawing');
        if (ghost) ghost.hidden = true;
        if (!d.moved) return false;
        const r = { left: Math.min(d.cx0, d.cx1), top: Math.min(d.cy0, d.cy1), width: Math.abs(d.cx1 - d.cx0), height: Math.abs(d.cy1 - d.cy0) };
        if (r.width < MIN || r.height < MIN) return true;
        const fr = content().getBoundingClientRect();                  // lumang sukat (fallback)
        compose({ target: A.capture(r), rect: r, x: Math.round(r.left - fr.left), y: Math.round(r.top - fr.top), w: Math.round(r.width), h: Math.round(r.height), vw: Math.round(fr.width) });
        return true;
    }
    function compose(box) {
        if (pop) pop.remove();
        closeView();
        setTool(false);
        temp = { el: document.createElement('div'), target: box.target, rect: box.rect };
        temp.el.className = 'cm-box is-new';
        pop = document.createElement('div');
        pop.className = 'cm-ui cm-pop';
        pop.setAttribute('role', 'dialog');
        pop.setAttribute('aria-label', 'Note for this mark');
        pop.innerHTML = `<div class="cm-pop-head"><b>What is wrong here?</b><button type="button" class="cm-x" data-p="cancel" aria-label="Cancel"><i class="bi bi-x-lg"></i></button></div>
            <textarea class="form-control cm-text" rows="3" maxlength="1000" placeholder="e.g. This button does nothing when I click it."></textarea>
            <div class="cm-pop-foot"><small>${esc(context() || pageTitle())}</small>
                <button type="button" class="btn btn-sm btn-light" data-p="cancel">Cancel</button>
                <button type="button" class="btn btn-sm btn-primary" data-p="save"><i class="bi bi-check2 me-1"></i>Add mark</button></div>`;
        A.host().appendChild(pop);                                      // sa loob ng pop-up: hindi inaagaw ang focus
        placeNear(pop, box.rect);
        render();
        const ta = pop.querySelector('textarea');
        setTimeout(() => ta.focus(), 30);
        const close = () => { if (temp) { temp.el.remove(); temp = null; } if (pop) { pop.remove(); pop = null; } };
        pop.addEventListener('click', e => {
            const b = e.target.closest('[data-p]');
            if (!b) return;
            if (b.dataset.p === 'cancel') { close(); return; }
            const s = state();
            s.marks = (s.marks || []).concat([{ page_key: pageKey(), page_title: pageTitle(), context: context(), url: pageUrl(), anchor: '', target: box.target,
                x: box.x, y: box.y, w: box.w, h: box.h, vw: box.vw, comment: ta.value.trim().slice(0, 1000) }]).slice(0, 20);
            try { write(s); } catch (_) { toast('Could not keep this mark (the browser storage is full).', 'danger'); close(); return; }
            close();
            render();
            toast('Mark ' + s.marks.length + ' added. Add more, or click Done.', 'success');
        });
        pop.addEventListener('keydown', e => {
            if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); }
            if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); pop.querySelector('[data-p="save"]').click(); }
        });
    }
    // Card ng isang marka (sarili habang nagre-report, o "Show on page")
    function openView(mark, html, onClick) {
        closeView();
        if (mark.target) A.reveal(mark.target);                       // i-scroll muna (page, pop-up, table) papunta sa kahon
        const r = rectOf(mark);
        if (!r) return false;
        if (r.off && !mark.target) window.scrollBy({ top: r.top - innerHeight / 3, behavior: 'smooth' });
        const spot = document.createElement('div');
        spot.className = 'cm-spot';
        const card = document.createElement('div');
        card.className = 'cm-ui cm-pop cm-card';
        card.setAttribute('role', 'dialog');
        card.innerHTML = html;
        view = { spot, card, mark };
        document.addEventListener('keydown', viewKey);
        card.addEventListener('click', e => { if (e.target.closest('[data-s="close"]')) closeView(); else if (onClick) onClick(e); });
        render();
        return true;
    }
    function viewOwn(idx) {
        const marks = state().marks || [], m = marks[idx];
        if (!m) return;
        openView(m, `<div class="cm-pop-head"><span class="cm-item-no is-issue">${idx + 1}</span><span class="cm-card-tag is-issue"><i class="bi bi-flag"></i>Your mark ${idx + 1}</span>
                <button type="button" class="cm-x ms-auto" data-s="close" aria-label="Close"><i class="bi bi-x-lg"></i></button></div>
            <div class="cm-card-text">${m.comment ? esc(m.comment).replace(/\n/g, '<br>') : '<span class="text-muted">No note.</span>'}</div>
            <div class="cm-pop-foot"><span class="ms-auto"></span><button type="button" class="btn btn-sm btn-light text-danger" data-s="remove"><i class="bi bi-trash me-1"></i>Remove</button></div>`,
            e => {
                if (!e.target.closest('[data-s="remove"]')) return;
                const s = state();
                s.marks.splice(idx, 1);
                write(s);
                closeView();
                render();
                toast('Mark removed.', 'info');
            });
    }
    window.addEventListener('mousedown', e => { if (active() && e.button === 2 && !e.target.closest('.cm-bar, .cm-pop')) startDrag(e); }, true);
    window.addEventListener('mousemove', e => { if (drag) moveDrag(e); }, true);
    window.addEventListener('mouseup', e => { if (e.button === 2 && drag && endDrag()) { suppressCtx = true; setTimeout(() => { suppressCtx = false; }, 400); } }, true);
    window.addEventListener('contextmenu', e => { if (suppressCtx || (drag && drag.moved)) { e.preventDefault(); e.stopImmediatePropagation(); suppressCtx = false; } }, true);
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && tool) setTool(false); });
    // Pindot sa sariling marka -> note + Remove
    document.addEventListener('click', e => {
        const b = e.target.closest('.cm-flayer .cm-box[data-mark]');
        if (b) { e.preventDefault(); e.stopPropagation(); viewOwn(+b.dataset.mark); return; }
        if (view && !e.target.closest('.cm-pop, .cm-bar, .modal, .itsm-confirm')) closeView();
    }, true);

    // =====================================================================
    //  2. SHOW ON PAGE (?fb_mark=<id>)
    // =====================================================================
    let pending = null;                                       // marka na hindi pa nakikita (sarado ang pop-up / ibang view)
    function showMark(id) {
        fetch('index.php?ajax=feedback&mark=' + encodeURIComponent(id), { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } })
            .then(r => r.json()).then(d => {
                if (!d.success) { toast(d.message || 'This mark was not found.', 'warning'); return; }
                const m = d.mark;
                const q0 = new URLSearchParams(location.search);              // walang fb_mark sa URL pagkatapos
                if (q0.has('fb_mark')) { q0.delete('fb_mark'); history.replaceState(history.state, '', location.pathname + '?' + q0.toString().replace(/%2F/gi, '/')); }
                ensureWatch();
                const ok = openView(m, `<div class="cm-pop-head"><span class="cm-item-no is-issue">${m.no}</span><span class="cm-card-tag is-issue"><i class="bi bi-flag"></i>${esc(m.ref)} · mark ${m.no} of ${m.of}</span>
                        <button type="button" class="cm-x ms-auto" data-s="close" aria-label="Close"><i class="bi bi-x-lg"></i></button></div>
                    <div class="cm-card-meta mb-1"><b>${esc(m.title)}</b></div>
                    <div class="cm-card-text">${m.comment ? esc(m.comment).replace(/\n/g, '<br>') : '<span class="text-muted">No note.</span>'}</div>
                    ${m.context ? `<div class="cm-card-meta">${esc(m.context)}</div>` : ''}
                    <div class="cm-pop-foot"><span class="ms-auto"></span>
                        <a class="btn btn-sm btn-light" href="index.php?page=feedback&open=${m.feedback_id}"><i class="bi bi-arrow-left me-1"></i>Back to ${esc(m.ref)}</a></div>`);
                if (!ok && !pending && A.sameState(m.target && m.target.st) && A.openModalOf(m.target, m.anchor)) {
                    pending = m;                                      // binuksan ang pop-up: ipapakita pagbukas (shown.bs.modal)
                    return;
                }
                if (!ok) {
                    pending = null;
                    toast(m.ref + ': this mark is ' + (m.context ? 'in a pop-up (' + m.context.replace(/^Pop-up: /, '') + ')' : 'on a part of the page that is not shown now') + '. Open it to see the box.', 'info');
                } else pending = null;
            }).catch(() => {});
    }

    // =====================================================================
    //  3. SIMULA (bawat buong load at bawat lipat ng page)
    // =====================================================================
    function boot() {
        if (active()) { buildBar(); render(); }
        const want = new URLSearchParams(location.search).get('fb_mark');
        if (want) setTimeout(() => showMark(want), 450);              // hintaying maayos ang page
    }
    document.addEventListener('itsm:navload', () => { if (pop) { pop.remove(); pop = null; } if (temp) { temp.el.remove(); temp = null; } closeView(); pending = null; boot(); });
    // Bumukas ang pop-up: "Show on page" na naghihintay
    let pendingTries = 0;
    document.addEventListener('shown.bs.modal', () => {
        if (!pending) return;
        const id = pending.id;
        if (++pendingTries > 3) { pending = null; pendingTries = 0; return; }   // iwas paulit-ulit
        setTimeout(() => { pending = pending && pending.id === id ? Object.assign({}, pending, { retry: true }) : pending; showMark(id); }, 250);
    });
    document.addEventListener('hidden.bs.modal', e => {
        if (pop && e.target.contains(pop)) { if (temp) { temp.el.remove(); temp = null; } pop.remove(); pop = null; }
    });
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();

    window.FBMark = {
        start(s) {
            write(Object.assign({}, s, { active: true, resume: false }));
            buildBar();
            render();
            toast('Right-click and drag around the problem, then add a note. Click Done when finished.', 'info');
        },
        take() {
            const s = read();
            sessionStorage.removeItem(KEY);
            return s && s.resume ? s : null;
        }
    };
})();
