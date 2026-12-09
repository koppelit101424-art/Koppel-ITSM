/*
 * ============================================================================
 *  MARK ANCHOR - ikabit ang kahon sa MISMONG bahagi ng page (shared)
 * ============================================================================
 *  ANO ITO : Ang kahon (Consultation note / feedback mark) ay nakadikit sa
 *            element na nasa ilalim nito, hindi sa coordinate ng page. Kaya:
 *              - sumusunod sa scroll ng page, ng pop-up at ng table
 *              - sumusunod sa row kahit na-sort / na-filter (data-lmr, data-id...)
 *              - nakatago kapag ibang TAB / PINILI na ang bukas (hal. Departments
 *                -> Positions, ibang department, page 2 ng table). Kusa ito sa
 *                LAHAT ng page (pati bagong feature): basta ang tab / pinili ay
 *                may class "active" o aria-selected / aria-pressed / aria-current
 *              - lumalabas LANG kapag nakikita ang bahaging iyon, sa parehong
 *                estado: parehong URL params (hal. request_id=982), at kapag
 *                nasa pop-up, parehong pamagat ng pop-up
 *  GAMIT   : <script src="../assets/js/mark_anchor.js" defer></script>
 *            (bago ang consult_mode.js / feedback_mark.js)
 *              const t = ItsmAnchor.capture({ left, top, width, height });   // viewport px
 *              const r = ItsmAnchor.resolve(t);  // { left, top, width, height, modal } o null
 *              const off = ItsmAnchor.watch(fn); // tawagin ang fn kapag may nagbago; off() = tigil
 *              ItsmAnchor.host()                 // saan ilalagay ang layer: bukas na pop-up o body
 *              ItsmAnchor.reveal(t)              // i-scroll (page, pop-up, table) hanggang makita ang kahon
 *  DATA    : DOM lang
 *  OUTPUT  : window.ItsmAnchor
 * ============================================================================
 */
(function () {
    'use strict';
    if (window.ItsmAnchor) return;

    // Mga attribute na pagkakakilanlan ng record / bahagi (sumusunod kahit nag-sort)
    const ATTRS = ['data-lmr', 'data-request-id', 'data-id', 'data-key', 'data-row-key', 'data-pane', 'data-ppane', 'data-tab', 'data-ptab',
                   'data-pt-tab', 'data-la-tab', 'data-scope', 'data-files-kind', 'data-field', 'data-f', 'name', 'for'];
    const IGNORE_Q = ['page', 'consult_note', 'fb_mark', 'fb_resume', 'msg', 'msg_type', '_'];
    const esc = v => (window.CSS && CSS.escape) ? CSS.escape(v) : String(v).replace(/["\\]/g, '\\$&');
    const isUi = el => !!(el && el.closest && el.closest('.cm-ui, .cm-pop'));

    function topModal() {
        const l = document.querySelectorAll('.modal.show');
        return l.length ? l[l.length - 1] : null;
    }
    function modalTitle(m) {
        const t = m && m.querySelector('.modal-title');
        return t ? t.textContent.replace(/\s+/g, ' ').trim().slice(0, 140) : '';
    }
    function stateNow() {
        const q = new URLSearchParams(location.search), out = {};
        q.forEach((v, k) => { if (IGNORE_Q.indexOf(k) < 0) out[k] = v; });
        return out;
    }
    function sameState(st) {
        const now = stateNow(), a = Object.keys(st || {}), b = Object.keys(now);
        return a.length === b.length && a.every(k => now[k] === st[k]);
    }
    function visible(el) {
        if (!el || !el.isConnected) return false;
        if (el.checkVisibility && !el.checkVisibility({ checkVisibilityCSS: true })) return false;
        const r = el.getBoundingClientRect();
        return r.width > 0 && r.height > 0;
    }

    /* May sariling scroll ang element (hal. katawan ng pop-up, table)? body/html = window ang nag-i-scroll */
    function scroller(el) {
        if (!el || el === document.body || el === document.documentElement) return false;
        const cs = getComputedStyle(el);
        return (/(auto|scroll|overlay)/.test(cs.overflowY) && el.scrollHeight > el.clientHeight + 1)
            || (/(auto|scroll|overlay)/.test(cs.overflowX) && el.scrollWidth > el.clientWidth + 1);
    }

    // ---- Selector ng element: id (walang numero) > identity attribute > :nth-of-type ----
    function seg(el) {
        if (el.id && !/\d/.test(el.id)) {
            try { if (document.querySelectorAll('#' + esc(el.id)).length === 1) return { s: '#' + esc(el.id), stop: true }; } catch (_) { /* hindi valid */ }
        }
        const tag = el.tagName.toLowerCase();
        for (const a of ATTRS) {
            const v = el.getAttribute(a);
            if (v && v.length <= 80) return { s: tag + '[' + a + '="' + esc(v) + '"]' };
        }
        // Iba pang pagkakakilanlan ng record: data-item-id, data-user-id, data-lmr-no ... (sumusunod kahit nag-sort / nag-filter)
        for (const at of el.attributes) {
            if (!/^data-[\w-]*(id|no|code|key)$/i.test(at.name) || !at.value.trim() || at.value.length > 80) continue;
            const same = el.parentElement ? Array.from(el.parentElement.children).filter(c => c.tagName === el.tagName && c.getAttribute(at.name) === at.value).length : 1;
            if (same === 1) return { s: tag + '[' + at.name + '="' + esc(at.value) + '"]' };   // kakaiba lang sa kapatid
        }
        let i = 1, p = el.previousElementSibling;
        while (p) { if (p.tagName === el.tagName) i++; p = p.previousElementSibling; }
        return { s: tag + ':nth-of-type(' + i + ')' };
    }
    function selectorOf(el) {
        const parts = [];
        let e = el, stopped = false;
        while (e && e !== document.body && e !== document.documentElement && parts.length < 30) {
            const g = seg(e);
            parts.unshift(g.s);
            if (g.stop) { stopped = true; break; }
            e = e.parentElement;
        }
        return (stopped ? '' : 'body > ') + parts.join(' > ');
    }

    // ---- Row / card at "fingerprint" ng laman nito ----
    const ROW = 'tr, li, [role="row"], .card, .list-group-item';
    function rowOf(el) {
        let r = el && el.closest ? el.closest(ROW) : null;
        // Row = paulit-ulit (may kapatid na kapareho), hindi ang buong card ng page
        while (r && r !== document.body) {
            const p = r.parentElement;
            if (p && Array.from(p.children).some(c => c !== r && c.tagName === r.tagName && (r.matches('tr, li, [role="row"]') || c.className === r.className))) return r;
            r = p ? p.closest(ROW) : null;
        }
        return null;
    }
    const fp = el => String(el.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 120);
    function relSel(row, el) {                                       // selector mula sa row papunta sa el
        const parts = [];
        for (let e = el; e && e !== row && parts.length < 15; e = e.parentElement) parts.unshift(seg(e).s);
        return ':scope > ' + parts.join(' > ');
    }
    // ---- Bukas na TAB / PINILI noong ginawa ang kahon (para sa LAHAT ng page) ----
    const ACTIVE_Q = '.active, [aria-selected="true"], [aria-pressed="true"], [aria-current]:not([aria-current="false"])';
    const GROUP_Q = '[role="tablist"], [role="listbox"], [role="radiogroup"], .nav, .pagination, .list-group, .btn-group, ul, ol';
    // Saklaw: ang bukas na pop-up ng target, o ang laman ng page (hindi sidebar / header)
    const rootOf = el => (el && el.closest && (el.closest('.modal') || el.closest('.main .content, .content, main'))) || document.body;
    /* Pangalan ng tab / pinili: tag + identity attribute, o tag + text */
    function activeKey(a) {
        const tag = a.tagName.toLowerCase();
        for (const n of ATTRS) { const v = a.getAttribute(n); if (v && v.length <= 80) return tag + '[' + n + '=' + v + ']'; }
        for (const at of a.attributes) {
            if (/^data-[\w-]*(id|no|code|key|tab|scope|view|value|filter|kind|status|type)$/i.test(at.name) && at.value && at.value.length <= 80)
                return tag + '[' + at.name + '=' + at.value + ']';
        }
        let tx = String(a.textContent || '').replace(/\s+/g, ' ').trim();
        // Bilang sa tab (hal. "Pending 59") ay nagbabago: alisin, maliban kung bilang lang (page 1, 2 ...)
        if (/[a-z]/i.test(tx)) tx = tx.replace(/\d[\d,.]*/g, '').replace(/\s+/g, ' ').trim();
        return tx && tx.length <= 60 ? tag + ':' + tx : '';
    }
    /*
     * actives(el) -> ['button[data-scope=department]', 'div[data-key=5]', ...]
     * Mga bukas na tab / pinili sa paligid ng target. Hindi kasama ang tab-group na kinalalagyan
     * MISMO ng target (hal. kahon sa listahan ng department: nakikita pa rin kahit ibang department
     * ang napili), at ang nasa loob ng nakasarang menu.
     */
    function actives(el) {
        const root = rootOf(el), out = [];
        for (const a of root.querySelectorAll(ACTIVE_Q)) {
            // Page number ng table: hindi (ang row mismo ang sinusundan kahit lumipat ng page)
            if (isUi(a) || a.closest('.dropdown-menu, .cm-ui, .cm-pop, .pagination, .dataTables_paginate, .dt-paging') || (a.closest('.modal') || null) !== (root.classList.contains('modal') ? root : null)) continue;
            if (a === el || a.contains(el)) continue;                                    // ang target mismo / lalagyan nito
            const g = a.parentElement && (a.parentElement.closest(GROUP_Q) || a.parentElement);
            if (g && g.contains(el)) continue;                                          // nasa parehong listahan ang target
            if (!visible(a)) continue;
            const k = activeKey(a);
            if (k && out.indexOf(k) < 0) out.push(k);
            if (out.length >= 12) break;
        }
        return out;
    }
    function sameActives(t, el) {
        if (!Array.isArray(t.ac) || !t.ac.length) return true;                          // lumang kahon: walang tala
        const now = actives(el);
        return t.ac.every(k => now.indexOf(k) >= 0);
    }

    /* Ang row ng target ay may tala (rk): siguraduhing iyon pa rin; kung hindi, hanapin ayon sa laman */
    function byRow(t, el) {
        if (!t.rk) return el;
        const r0 = el && rowOf(el);
        if (r0 && r0.tagName.toLowerCase() === t.rt && fp(r0) === t.rk) return el;
        let found = null;
        for (const c of document.querySelectorAll(t.rt)) {
            if (isUi(c) || fp(c) !== t.rk || !visible(c)) continue;
            let x = c;
            if (t.rs) { try { x = c.querySelector(t.rs); } catch (_) { x = null; } }
            if (x) { found = x; break; }
        }
        return found;
    }

    /*
     * capture(rect) -> target
     * Ang pinakamaliit na element na sumasaklaw sa ~90% ng kahon (mula sa nasa gitna nito).
     */
    function capture(r) {
        const cx = r.left + r.width / 2, cy = r.top + r.height / 2;
        let el = (document.elementsFromPoint(cx, cy) || []).find(x => !isUi(x)) || document.body;
        const area = Math.max(1, r.width * r.height);
        while (el && el !== document.body && el !== document.documentElement) {
            const a = el.getBoundingClientRect();
            const ix = Math.max(0, Math.min(a.right, r.left + r.width) - Math.max(a.left, r.left));
            const iy = Math.max(0, Math.min(a.bottom, r.top + r.height) - Math.max(a.top, r.top));
            if (ix * iy >= area * 0.9) break;
            el = el.parentElement;
        }
        if (!el || el === document.documentElement) el = document.body;
        // Ang kahon ay lumampas sa row (hal. kasama ang header): ang ROW na nasa gitna ng kahon ang target,
        // hindi ang buong table, para sumunod ito sa row kahit lumipat ng tab / filter / search
        const hit = rowOf((document.elementsFromPoint(cx, cy) || []).find(x => !isUi(x)));
        if (hit && el !== hit && el.contains(hit)) el = hit;
        const a = el.getBoundingClientRect();
        const m = el.closest('.modal');
        // Kapag may sariling scroll ang element: puwesto sa LAMAN nito (kasama ang scroll), para tama kahit iba ang scroll mamaya
        const sx = scroller(el) ? el.scrollLeft : 0, sy = scroller(el) ? el.scrollTop : 0;
        const t = { v: 1, sel: el === document.body ? 'body' : selectorOf(el),
                 dx: Math.round(r.left - a.left + sx), dy: Math.round(r.top - a.top + sy), w: Math.round(r.width), h: Math.round(r.height),
                 aw: Math.round(a.width), st: stateNow(), mt: m ? modalTitle(m) : '' };
        // Row / card na walang pagkakakilanlan (":nth-of-type" lang): itala ang laman nito, para
        // pagkatapos mag-search / filter / lumipat ng tab ay ang PAREHONG row ang hahanapin, hindi ang
        // row na nasa parehong puwesto na lang
        const row = rowOf(el);
        if (row && /:nth-of-type\(/.test(seg(row).s)) {
            t.rt = row.tagName.toLowerCase();
            t.rk = fp(row);
            t.rs = row === el ? '' : relSel(row, el);
        }
        const ac = actives(el);
        if (ac.length) t.ac = ac;
        return t;
    }

    /*
     * place(target) -> { r, el, clip } o null  (walang check kung naka-scroll palabas)
     *   clip = mga lalagyang may overflow (pinakaloob muna), kasama ang element mismo kapag may sariling scroll
     */
    function place(t) {
        if (!t || !t.sel || !sameState(t.st)) return null;
        let el = null;
        try { el = document.querySelector(t.sel); } catch (_) { return null; }
        el = byRow(t, el);                                            // naiba ang ayos ng row (search / filter / tab)
        if (!el || !visible(el)) return null;
        if (!sameActives(t, el)) return null;                         // ibang tab / pinili na ang bukas
        const m = el.closest('.modal'), top = topModal();
        if (top ? m !== top : !!m) return null;                       // may bukas na pop-up: ang laman lang nito
        if (m && t.mt && modalTitle(m) !== t.mt) return null;          // ibang record na gumagamit ng parehong pop-up
        const a = el.getBoundingClientRect(), k = t.aw > 0 ? a.width / t.aw : 1;
        const own = scroller(el);
        const r = { left: a.left + t.dx * k - (own ? el.scrollLeft : 0), top: a.top + t.dy - (own ? el.scrollTop : 0),
                    width: Math.max(10, t.w * k), height: Math.max(10, t.h), modal: m || null, el };
        const clip = own ? [el] : [];
        for (let p = el.parentElement; p && p !== document.body && p !== document.documentElement; p = p.parentElement) {
            const cs = getComputedStyle(p);
            if (/(auto|scroll|overlay|hidden|clip)/.test(cs.overflowX + ' ' + cs.overflowY)) clip.push(p);
        }
        return { r, el, clip };
    }
    /* resolve(target) -> rect sa viewport (px) o null kapag hindi nakikita ang bahaging iyon */
    function resolve(t) {
        const p = place(t);
        if (!p) return null;
        const r = p.r, cx = r.left + r.width / 2, cy = r.top + r.height / 2;
        // Naka-scroll palabas sa sariling lalagyan (table, katawan ng pop-up): huwag ipakita (gamitin ang reveal)
        for (const c0 of p.clip) {
            const c = c0.getBoundingClientRect();
            if (cx < c.left || cx > c.right || cy < c.top || cy > c.bottom) return null;
        }
        if (r.top + r.height < 0 || r.top > innerHeight || r.left + r.width < 0 || r.left > innerWidth) r.off = true;   // nasa labas ng screen
        return r;
    }
    /*
     * reveal(target): i-scroll ang bawat lalagyan (pinakaloob muna: table / katawan ng pop-up / pop-up),
     * saka ang page, hanggang nasa gitna ng nakikita ang kahon. OUTPUT: true kapag nahanap ang bahagi
     */
    function reveal(t) {
        let p = place(t);
        if (!p) return false;
        const center = (r, c) => {                                  // ilipat ang scroll ng c para nasa gitna nito ang r
            const b = c.getBoundingClientRect();
            const dy = (r.top + Math.min(r.height, b.height) / 2) - (b.top + b.height / 2);
            const dx = (r.left + Math.min(r.width, b.width) / 2) - (b.left + b.width / 2);
            // 'instant': may scroll-behavior: smooth ang Bootstrap (animated), kailangan ang tamang puwesto agad
            const top = c.scrollHeight > c.clientHeight + 1 && Math.abs(dy) > 2 ? c.scrollTop + dy : c.scrollTop;
            const left = c.scrollWidth > c.clientWidth + 1 && Math.abs(dx) > 2 ? c.scrollLeft + dx : c.scrollLeft;
            if (top !== c.scrollTop || left !== c.scrollLeft) c.scrollTo({ top, left, behavior: 'instant' });
        };
        for (let i = 0; i < p.clip.length; i++) {
            const c = p.clip[i];
            if (c.scrollHeight > c.clientHeight + 1 || c.scrollWidth > c.clientWidth + 1) {
                center(p.r, c);
                p = place(t) || p;                                   // bagong puwesto pagkatapos mag-scroll
            }
        }
        const r = p.r;
        if (r.top < 0 || r.top + Math.min(r.height, innerHeight) > innerHeight || r.left < 0 || r.left > innerWidth)
            window.scrollBy({ left: Math.abs(r.left + r.width / 2 - innerWidth / 2) > innerWidth / 2 ? r.left - innerWidth / 3 : 0,
                              top: r.top + Math.min(r.height, innerHeight) / 2 - innerHeight / 2, behavior: 'instant' });
        return true;
    }

    /* watch(fn): tawagin ang fn (isang beses bawat frame) kapag may nagbago sa page */
    function watch(fn) {
        let queued = false;
        const run = () => { if (queued) return; queued = true; requestAnimationFrame(() => { queued = false; try { fn(); } catch (e) { console.error(e); } }); };
        const evs = [[window, 'scroll', true], [window, 'resize', false], [window, 'popstate', false], [document, 'shown.bs.modal', false],
                     [document, 'hidden.bs.modal', false], [document, 'itsm:navload', false], [document, 'transitionend', true]];
        evs.forEach(([t, e, c]) => t.addEventListener(e, run, c));
        const mo = new MutationObserver(recs => {
            for (const r of recs) {
                const el = r.target.nodeType === 1 ? r.target : r.target.parentElement;
                if (!isUi(el)) { run(); return; }                       // sariling UI: huwag (iwas walang katapusang loop)
            }
        });
        mo.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['class', 'style', 'hidden', 'open', 'aria-selected', 'aria-pressed', 'aria-current'] });
        run();
        return () => { evs.forEach(([t, e, c]) => t.removeEventListener(e, run, c)); mo.disconnect(); };
    }

    /*
     * Pop-up ng marka (kahit sarado pa): para mabuksan ng "Show on page".
     * Mula sa selector (nasa DOM pa rin ang pop-up kahit sarado), o sa lumang anchor 'modal:<id>'.
     */
    function modalOf(t, anchor) {
        let m = null;
        if (t && t.sel) { try { const el = document.querySelector(t.sel); m = el && el.closest('.modal'); } catch (_) { m = null; } }
        if (!m && anchor && anchor.indexOf('modal:') === 0) m = document.getElementById(anchor.slice(6)) || null;
        return m && m.classList.contains('modal') ? m : null;
    }
    /* Buksan ang pop-up ng marka. OUTPUT: true kapag may binuksan (hintayin ang shown.bs.modal) */
    function openModalOf(t, anchor) {
        const m = modalOf(t, anchor);
        if (!m || m.classList.contains('show') || !window.bootstrap) return false;
        try { bootstrap.Modal.getOrCreateInstance(m).show(); return true; } catch (_) { return false; }
    }

    window.ItsmAnchor = { capture, resolve, reveal, watch, host: () => topModal() || document.body, topModal, modalTitle, stateNow, sameState, modalOf, openModalOf };
})();
