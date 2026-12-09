/*
 * ============================================================================
 *  LMR FORM - LUGAR NG SIGNATURE (drag & drop, may SMART GUIDES na parang Canva)
 * ============================================================================
 *  ANO ITO : Tumatakbo sa loob ng print page (?map=1) na nasa iframe ng
 *            IT LMR Settings at Purchasing LMR Settings. Nadadrag ang
 *            "signature over printed name" ng bawat pipirma; may hawakan sa
 *            kanang ibaba para sa lapad.
 *            SMART GUIDES habang ginagalaw:
 *              - magenta na linya kapag pantay ang gilid / gitna / itaas /
 *                ibaba sa ibang pirma, sa gitna ng form, o sa gitna ng cell
 *                (kusang dumidikit)
 *              - pantay na pagitan: dumidikit kapag pareho ang layo sa
 *                magkabilang katabi, o kapareho ng pagitan ng ibang pirma
 *                (may sukat na nakikita)
 *              - layo sa pinakamalapit na katabi (px)
 *              - resize: dumidikit sa parehong lapad ng ibang pirma
 *            MARAMI: Shift+click para pumili ng ilan -> Align / Distribute /
 *            Same width sa toolbar sa itaas; sabay ring nadadrag.
 *            Alt = galaw nang walang dikit. Arrow keys = usog (Shift = mas malaki).
 *            Ctrl+Z = undo, Ctrl+Y / Ctrl+Shift+Z = redo. Esc = alisin ang pili.
 *            ZOOM : - / % / + / Fit sa toolbar, Ctrl+scroll (sa tapat ng cursor),
 *                   Ctrl+= / Ctrl+- / Ctrl+0
 *            GALAW NG FORM (pan): i-drag ang bakanteng bahagi ng form,
 *                   o Space+drag / gitnang button ng mouse kahit saan
 *  GAMIT   : shared/helpers/lmr_approval.php (la_print_overlay, map mode)
 *            shared/purchasing/purch_approval.php (pa_print_js, map mode)
 *  DATA    : .la-drag[data-stage] sa loob ng #laWrap
 *            Porsiyento: x, w = sa lapad ng #laWrap ; y = sa taas nito
 *  OUTPUT  : window.laMapGet() -> { pre: {x, y, w}, sup: {...} }
 *            window.laMapSet(map)
 *            parent: postMessage({ laMap: 'change' }) kapag may binago
 * ============================================================================
 */
(function () {
    'use strict';
    var wrap = document.getElementById('laWrap');
    if (!wrap) return;
    var blocks = [].slice.call(wrap.querySelectorAll('.la-drag'));
    var r2 = function (n) { return Math.round(n * 100) / 100; };
    var tell = function () { try { parent.postMessage({ laMap: 'change' }, location.origin); } catch (e) { /* walang parent */ } };
    var SNAP = 6;                                  // px sa screen: gaano kalapit bago dumikit
    var EPS = 0.75;                                // px: "pantay na" (para sa guhit)

    // ---------- Itsura ng guides / toolbar ----------
    var css = document.createElement('style');
    css.textContent =
        '.la-guides{position:absolute;inset:0;pointer-events:none;z-index:20}' +
        '.la-g-v,.la-g-h{position:absolute;border:0 dashed #e0249a}' +
        '.la-g-v{width:0;border-left-width:1px}.la-g-h{height:0;border-top-width:1px}' +
        '.la-g-sp{position:absolute;background:#e0249a}' +
        '.la-g-sp.is-dist{background:#8b3dff;opacity:.75}' +
        '.la-g-sp.h{height:1px}.la-g-sp.v{width:1px}' +
        '.la-g-sp.h:before,.la-g-sp.h:after{content:"";position:absolute;top:-3px;width:1px;height:7px;background:inherit}' +
        '.la-g-sp.h:before{left:0}.la-g-sp.h:after{right:0}' +
        '.la-g-sp.v:before,.la-g-sp.v:after{content:"";position:absolute;left:-3px;height:1px;width:7px;background:inherit}' +
        '.la-g-sp.v:before{top:0}.la-g-sp.v:after{bottom:0}' +
        '.la-g-lbl{position:absolute;transform:translate(-50%,-50%);padding:0 4px;border-radius:3px;background:#e0249a;color:#fff;font:600 9px/14px Arial,sans-serif;white-space:nowrap}' +
        '.la-g-lbl.is-dist{background:#8b3dff}' +
        '.la-g-lbl.is-size{background:#1f2937}' +
        '.la-drag.is-sel{outline:2px solid #8b3dff!important;outline-offset:2px;background:rgba(139,61,255,.08)}' +
        '.la-sel-box{position:absolute;border:1px solid #8b3dff;pointer-events:none;z-index:19}' +
        '.la-tools{position:fixed;top:8px;left:50%;transform:translateX(-50%);z-index:1000;display:flex;align-items:center;gap:2px;flex-wrap:nowrap;justify-content:center;white-space:nowrap;' +
        'max-width:calc(100% - 16px);padding:4px 6px;border-radius:10px;background:#fff;box-shadow:0 4px 18px rgba(15,23,42,.18);border:1px solid #e5e7eb;font:12px/1.2 Arial,sans-serif;color:#1f2937}' +
        '.la-tools .la-t-hint{padding:3px 6px;color:#6b7280;min-width:0;flex:0 1 auto;overflow:hidden;text-overflow:ellipsis}' +
        '.la-tools>*:not(.la-t-hint){flex:0 0 auto}' +
        '.la-tools .la-t-hint b{color:#1f2937}' +
        '.la-tools .la-t-n{padding:3px 8px;font-weight:700;color:#8b3dff}' +
        '.la-tools .la-t-sep{width:1px;height:18px;background:#e5e7eb;margin:0 3px}' +
        '.la-tools button{border:0;background:transparent;border-radius:6px;padding:4px 7px;cursor:pointer;font:inherit;color:inherit;display:inline-flex;align-items:center;gap:4px}' +
        '.la-tools button:hover:not(:disabled){background:#f3f0ff;color:#6d28d9}' +
        '.la-tools button:disabled{opacity:.4;cursor:default}' +
        '.la-tools svg{width:14px;height:14px;fill:none;stroke:currentColor;stroke-width:1.6;stroke-linecap:round}' +
        '.la-sizer{position:relative;margin:0 auto}.la-stage{position:absolute;left:0;top:0;transform-origin:0 0}' +
        'html.la-pan-ok, html.la-pan-ok body{cursor:grab}' +
        'html.la-panning, html.la-panning *{cursor:grabbing!important;user-select:none}' +
        '.la-tools .la-t-z{min-width:44px;justify-content:center;font-weight:600;font-variant-numeric:tabular-nums}' +
        '@media print{.la-tools,.la-guides{display:none!important}.la-stage{transform:none!important;position:static}.la-sizer{width:auto!important;height:auto!important}}';
    document.head.appendChild(css);
    var layer = document.createElement('div');
    layer.className = 'la-guides';
    wrap.appendChild(layer);

    // ---------- ZOOM: ang buong form ay nasa .la-stage na naka-scale, sa loob ng .la-sizer ----------
    // .la-sizer = laki ng form PAGKATAPOS mag-zoom (para tama ang scroll at nasa gitna kapag maliit)
    var baseW = document.body.clientWidth || innerWidth;
    var stage = document.createElement('div'), sizer = document.createElement('div');
    stage.className = 'la-stage';
    sizer.className = 'la-sizer';
    while (document.body.firstChild) stage.appendChild(document.body.firstChild);
    sizer.appendChild(stage);
    document.body.appendChild(sizer);
    stage.style.width = baseW + 'px';
    var zoom = 1, ZMIN = 0.5, ZMAX = 3;
    function layoutZoom() {
        var h = stage.offsetHeight;                                   // taas na walang zoom (layout)
        sizer.style.width = (baseW * zoom) + 'px';
        sizer.style.height = (h * zoom) + 'px';
        stage.style.transform = zoom === 1 ? '' : 'scale(' + zoom + ')';
    }
    /*
     * setZoom(z, cx, cy): ang punto sa ilalim ng (cx, cy) ng screen ay nananatili sa lugar
     */
    function setZoom(z, cx, cy) {
        z = Math.max(ZMIN, Math.min(ZMAX, Math.round(z * 100) / 100));
        if (z === zoom) return;
        if (cx == null) { cx = innerWidth / 2; cy = innerHeight / 2; }
        var R0 = sizer.getBoundingClientRect();
        var px = (cx - R0.left) / zoom, py = (cy - R0.top) / zoom;      // punto sa form (walang zoom)
        zoom = z;
        layoutZoom();
        var R1 = sizer.getBoundingClientRect();                          // bagong lugar (hal. nasa gitna kapag maliit)
        window.scrollTo({ left: scrollX + (R1.left + px * zoom) - cx, top: scrollY + (R1.top + py * zoom) - cy, behavior: 'instant' });
        clearGuides();
        paintSel();
    }
    function fitZoom() { setZoom((innerWidth - 24) / baseW); }
    function zoomAction(a) {
        var steps = [0.5, 0.67, 0.75, 0.9, 1, 1.1, 1.25, 1.5, 1.75, 2, 2.5, 3];
        if (a === 'in') setZoom(steps.filter(function (x) { return x > zoom + 0.001; })[0] || ZMAX);
        else if (a === 'out') setZoom(steps.filter(function (x) { return x < zoom - 0.001; }).pop() || ZMIN);
        else if (a === 'reset') setZoom(1);
        else if (a === 'fit') fitZoom();
    }
    layoutZoom();
    window.addEventListener('load', layoutZoom);                           // mga larawan: nagbabago ang taas
    document.body.style.margin = '0';
    document.body.style.overflow = 'auto';
    // Ctrl + scroll = zoom sa tapat ng cursor
    window.addEventListener('wheel', function (e) {
        if (!(e.ctrlKey || e.metaKey)) return;
        e.preventDefault();
        setZoom(zoom * Math.exp(-e.deltaY * 0.0025), e.clientX, e.clientY);
    }, { passive: false });

    // ---------- PAN: i-drag ang form (bakanteng bahagi, Space+drag, gitnang button) ----------
    var spaceDown = false, panning = null;
    function startPan(e) {
        panning = { x: e.clientX, y: e.clientY, sx: scrollX, sy: scrollY, moved: false, id: e.pointerId };
        document.documentElement.classList.add('la-panning');
        try { document.documentElement.setPointerCapture(e.pointerId); } catch (_) { /* wala */ }
    }
    document.addEventListener('pointermove', function (e) {
        if (!panning) return;
        var dx = e.clientX - panning.x, dy = e.clientY - panning.y;
        if (Math.abs(dx) + Math.abs(dy) > 3) panning.moved = true;
        window.scrollTo({ left: panning.sx - dx, top: panning.sy - dy, behavior: 'instant' });
    });
    function endPan() {
        if (!panning) return false;
        var moved = panning.moved;
        panning = null;
        document.documentElement.classList.remove('la-panning');
        return moved;
    }
    document.addEventListener('pointerup', function () { var p = panning, moved = endPan(); if (p && !moved && !p.keep) setSel([]); });
    document.addEventListener('pointercancel', endPan);
    window.addEventListener('keydown', function (e) {
        if (e.code === 'Space' && !spaceDown && !/^(INPUT|TEXTAREA|SELECT|BUTTON)$/.test((e.target.tagName || ''))) {
            spaceDown = true; e.preventDefault(); document.documentElement.classList.add('la-pan-ok');
        } else if (e.code === 'Space') e.preventDefault();
    });
    window.addEventListener('keyup', function (e) { if (e.code === 'Space') { spaceDown = false; document.documentElement.classList.remove('la-pan-ok'); } });
    document.addEventListener('auxclick', function (e) { if (e.button === 1) e.preventDefault(); });

    // ---------- Puwesto: % (naka-save) <-> px sa loob ng #laWrap ----------
    var CW = function () { return wrap.clientWidth || 1; };
    var CH = function () { return wrap.clientHeight || 1; };
    function pos(b) {
        return { x: parseFloat(b.style.left) || 0, y: parseFloat(b.style.top) || 0, w: parseFloat(b.style.width) || 12 };
    }
    function put(b, p) {
        b.style.left  = r2(Math.max(-20, Math.min(110, p.x))) + '%';
        b.style.top   = r2(Math.max(-400, Math.min(300, p.y))) + '%';
        b.style.width = r2(Math.max(4, Math.min(40, p.w))) + '%';
    }
    function box(l, t, w, h) { return { l: l, t: t, w: w, h: h, r: l + w, b: t + h, cx: l + w / 2, cy: t + h / 2 }; }
    function rectOf(b) { return box(b.offsetLeft, b.offsetTop, b.offsetWidth, b.offsetHeight); }
    function setPx(b, l, t, w) { put(b, { x: l / CW() * 100, y: t / CH() * 100, w: w / CW() * 100 }); }
    function union(rs) {
        var l = Infinity, t = Infinity, r = -Infinity, bt = -Infinity;
        rs.forEach(function (x) { l = Math.min(l, x.l); t = Math.min(t, x.t); r = Math.max(r, x.r); bt = Math.max(bt, x.b); });
        return box(l, t, r - l, bt - t);
    }
    function scale() { var R = wrap.getBoundingClientRect(); return (R.width / (wrap.offsetWidth || 1)) || 1; }
    // Mga cell ng form (td/th) sa px ng #laWrap: para sa "gitna ng cell" / "guhit ng pirma"
    function cellRects(k) {
        var R = wrap.getBoundingClientRect(), out = [];
        [].forEach.call(wrap.querySelectorAll('td, th'), function (c) {
            var a = c.getBoundingClientRect();
            if (a.width < 8 || a.height < 6) return;
            out.push(box((a.left - R.left) / k - wrap.clientLeft, (a.top - R.top) / k - wrap.clientTop, a.width / k, a.height / k));
        });
        return out;
    }
    var overlapY = function (a, b) { return Math.min(a.b, b.b) - Math.max(a.t, b.t) > 0; };
    var overlapX = function (a, b) { return Math.min(a.r, b.r) - Math.max(a.l, b.l) > 0; };

    // ---------- Undo / redo ----------
    var hist = [], fut = [];
    function snap() { return JSON.stringify(window.laMapGet()); }
    function remember() { hist.push(snap()); if (hist.length > 80) hist.shift(); fut = []; }
    function restore(from, to) {
        if (!from.length) return;
        to.push(snap());
        apply(JSON.parse(from.pop()));
        tell();
        paintSel();
    }
    function apply(map) { blocks.forEach(function (b) { if (map && map[b.dataset.stage]) put(b, map[b.dataset.stage]); }); }

    // ---------- Pili (isa o marami) ----------
    var sel = [];
    var selBox = document.createElement('div');
    selBox.className = 'la-sel-box';
    selBox.hidden = true;
    wrap.appendChild(selBox);
    function paintSel() {
        blocks.forEach(function (b) { b.classList.toggle('is-sel', sel.indexOf(b) >= 0); });
        if (sel.length > 1) {
            var u = union(sel.map(rectOf));
            selBox.hidden = false;
            selBox.style.cssText = 'left:' + (u.l - 4) + 'px;top:' + (u.t - 4) + 'px;width:' + (u.w + 8) + 'px;height:' + (u.h + 8) + 'px';
        } else selBox.hidden = true;
        paintTools();
    }
    function setSel(list) { sel = list; paintSel(); }

    // ---------- Guides ----------
    function clearGuides() { layer.innerHTML = ''; }
    function el(cls, css) { var d = document.createElement('div'); d.className = cls; d.style.cssText = css; layer.appendChild(d); return d; }
    function label(x, y, txt, cls) { el('la-g-lbl' + (cls ? ' ' + cls : ''), 'left:' + x + 'px;top:' + y + 'px').textContent = txt; }
    function vLine(x, y1, y2) { el('la-g-v', 'left:' + x + 'px;top:' + y1 + 'px;height:' + Math.max(0, y2 - y1) + 'px'); }
    function hLine(y, x1, x2) { el('la-g-h', 'top:' + y + 'px;left:' + x1 + 'px;width:' + Math.max(0, x2 - x1) + 'px'); }
    // Pagitan na pahalang: mula x1 hanggang x2 sa taas na y (may sukat)
    function hGap(x1, x2, y, dist) {
        if (x2 - x1 < 1) return;
        el('la-g-sp h' + (dist ? ' is-dist' : ''), 'left:' + x1 + 'px;top:' + y + 'px;width:' + (x2 - x1) + 'px');
        label((x1 + x2) / 2, y - 9, Math.round(x2 - x1), dist ? 'is-dist' : '');
    }
    function vGap(y1, y2, x, dist) {
        if (y2 - y1 < 1) return;
        el('la-g-sp v' + (dist ? ' is-dist' : ''), 'top:' + y1 + 'px;left:' + x + 'px;height:' + (y2 - y1) + 'px');
        label(x + 14, (y1 + y2) / 2, Math.round(y2 - y1), dist ? 'is-dist' : '');
    }
    var midY = function (a, b) { return (Math.max(a.t, b.t) + Math.min(a.b, b.b)) / 2; };
    var midX = function (a, b) { return (Math.max(a.l, b.l) + Math.min(a.r, b.r)) / 2; };

    /*
     * Mga linya na puwedeng dikitan.
     *   xs: patayong linya { v, a, b } (a..b = haba ng guhit)
     *   ys: pahalang na linya { v, a, b }
     */
    function targets(c, others, cells) {
        var xs = [], ys = [], W = CW(), H = CH();
        others.forEach(function (o) {
            [o.l, o.cx, o.r].forEach(function (v) { xs.push({ v: v, a: o.t, b: o.b }); });
            [o.t, o.cy, o.b].forEach(function (v) { ys.push({ v: v, a: o.l, b: o.r }); });
        });
        xs.push({ v: W / 2, a: 0, b: H, page: true });             // gitna ng form
        cells.forEach(function (k) {
            // Gitna ng cell (pirma sa gitna ng kahon nito): ang mga cell lang na malapit sa taas ng pirma
            if (k.b > c.t - c.h && k.t < c.b + c.h && k.w > c.w * 0.6) xs.push({ v: k.cx, a: k.t, b: k.b, cell: true });
            // Guhit ng cell (itaas / ibaba): ang mga cell lang na nasa ilalim / ibabaw ng pirma
            if (overlapX(k, c)) { ys.push({ v: k.b, a: k.l, b: k.r, cell: true }); ys.push({ v: k.t, a: k.l, b: k.r, cell: true }); }
        });
        return { xs: xs, ys: ys };
    }
    // Mga pagitan sa pagitan ng magkatabing pirma sa iisang hanay (row = pahalang, col = patayo)
    function rowGaps(list, horiz) {
        var s = list.slice().sort(function (a, b) { return horiz ? a.l - b.l : a.t - b.t; }), out = [];
        for (var i = 0; i < s.length; i++) {
            for (var j = i + 1; j < s.length; j++) {
                var A = s[i], B = s[j];
                if (horiz ? !overlapY(A, B) : !overlapX(A, B)) continue;
                var g = horiz ? B.l - A.r : B.t - A.b;
                if (g > 0) { out.push({ g: g, A: A, B: B }); break; }   // pinakamalapit na kasunod lang
            }
        }
        return out;
    }
    // Pinakamalapit na katabi: kaliwa / kanan / itaas / ibaba
    function neighbours(c, others) {
        var n = { L: null, R: null, T: null, B: null };
        others.forEach(function (o) {
            if (overlapY(o, c)) {
                if (o.r <= c.l + EPS && (!n.L || o.r > n.L.r)) n.L = o;
                if (o.l >= c.r - EPS && (!n.R || o.l < n.R.l)) n.R = o;
            }
            if (overlapX(o, c)) {
                if (o.b <= c.t + EPS && (!n.T || o.b > n.T.b)) n.T = o;
                if (o.t >= c.b - EPS && (!n.B || o.t < n.B.t)) n.B = o;
            }
        });
        return n;
    }

    /* Dikit habang ginagalaw: OUTPUT { dx, dy } na idadagdag sa c */
    function snapMove(c, others, cells, th) {
        var T = targets(c, others, cells), bx = null, by = null;
        var tryX = function (d) { if (Math.abs(d) <= th && (bx === null || Math.abs(d) < Math.abs(bx))) bx = d; };
        var tryY = function (d) { if (Math.abs(d) <= th && (by === null || Math.abs(d) < Math.abs(by))) by = d; };
        T.xs.forEach(function (t) { [c.l, c.cx, c.r].forEach(function (v) { tryX(t.v - v); }); });
        T.ys.forEach(function (t) { [c.t, c.cy, c.b].forEach(function (v) { tryY(t.v - v); }); });
        // Pantay na pagitan (pahalang)
        var row = others.filter(function (o) { return overlapY(o, c); });
        var L = null, R = null;
        row.forEach(function (o) { if (o.cx < c.cx && (!L || o.r > L.r)) L = o; if (o.cx > c.cx && (!R || o.l < R.l)) R = o; });
        if (L && R) tryX((L.r + R.l - c.w) / 2 - c.l);
        rowGaps(row, true).forEach(function (x) { if (L) tryX(L.r + x.g - c.l); if (R) tryX(R.l - c.w - x.g - c.l); });
        // Pantay na pagitan (patayo)
        var col = others.filter(function (o) { return overlapX(o, c); });
        var U = null, D = null;
        col.forEach(function (o) { if (o.cy < c.cy && (!U || o.b > U.b)) U = o; if (o.cy > c.cy && (!D || o.t < D.t)) D = o; });
        if (U && D) tryY((U.b + D.t - c.h) / 2 - c.t);
        rowGaps(col, false).forEach(function (x) { if (U) tryY(U.b + x.g - c.t); if (D) tryY(D.t - c.h - x.g - c.t); });
        return { dx: bx || 0, dy: by || 0 };
    }

    /* Iguhit ang guides para sa kasalukuyang puwesto ng c */
    function paintGuides(c, others, cells, opt) {
        clearGuides();
        opt = opt || {};
        var T = targets(c, others, cells), seenX = {}, seenY = {};
        T.xs.forEach(function (t) {
            if (opt.noX) return;
            [c.l, c.cx, c.r].forEach(function (v) {
                if (Math.abs(t.v - v) > EPS) return;
                var k = Math.round(t.v);
                var a = Math.min(t.a, c.t) - 6, b = Math.max(t.b, c.b) + 6;
                if (seenX[k]) { seenX[k].a = Math.min(seenX[k].a, a); seenX[k].b = Math.max(seenX[k].b, b); } else seenX[k] = { v: t.v, a: a, b: b };
            });
        });
        T.ys.forEach(function (t) {
            if (opt.noY) return;
            [c.t, c.cy, c.b].forEach(function (v) {
                if (Math.abs(t.v - v) > EPS) return;
                var k = Math.round(t.v);
                var a = Math.min(t.a, c.l) - 6, b = Math.max(t.b, c.r) + 6;
                if (seenY[k]) { seenY[k].a = Math.min(seenY[k].a, a); seenY[k].b = Math.max(seenY[k].b, b); } else seenY[k] = { v: t.v, a: a, b: b };
            });
        });
        Object.keys(seenX).forEach(function (k) { var s = seenX[k]; vLine(s.v, s.a, s.b); });
        Object.keys(seenY).forEach(function (k) { var s = seenY[k]; hLine(s.v, s.a, s.b); });

        if (opt.noGaps) return;
        // Pagitan: magenta kapag PANTAY (sa kabila o sa ibang pares), lila = layo lang
        var n = neighbours(c, others), done = {};
        var rowG = rowGaps(others.filter(function (o) { return overlapY(o, c); }), true);
        var colG = rowGaps(others.filter(function (o) { return overlapX(o, c); }), false);
        var same = function (g, list) { return list.filter(function (x) { return Math.abs(x.g - g) <= EPS; }); };
        if (n.L || n.R) {
            var gL = n.L ? c.l - n.L.r : null, gR = n.R ? n.R.l - c.r : null;
            var eqLR = n.L && n.R && Math.abs(gL - gR) <= EPS;
            if (n.L) {
                var mL = eqLR ? [] : same(gL, rowG);
                hGap(n.L.r, c.l, midY(n.L, c), !(eqLR || mL.length));
                mL.forEach(function (x) { hGap(x.A.r, x.B.l, midY(x.A, x.B), false); done['h' + Math.round(x.A.r)] = 1; });
            }
            if (n.R) {
                var mR = eqLR ? [] : same(gR, rowG);
                hGap(c.r, n.R.l, midY(c, n.R), !(eqLR || mR.length));
                mR.forEach(function (x) { if (!done['h' + Math.round(x.A.r)]) hGap(x.A.r, x.B.l, midY(x.A, x.B), false); });
            }
        }
        if (n.T || n.B) {
            var gT = n.T ? c.t - n.T.b : null, gB = n.B ? n.B.t - c.b : null;
            var eqTB = n.T && n.B && Math.abs(gT - gB) <= EPS;
            if (n.T) {
                var mT = eqTB ? [] : same(gT, colG);
                vGap(n.T.b, c.t, midX(n.T, c), !(eqTB || mT.length));
                mT.forEach(function (x) { vGap(x.A.b, x.B.t, midX(x.A, x.B), false); done['v' + Math.round(x.A.b)] = 1; });
            }
            if (n.B) {
                var mB = eqTB ? [] : same(gB, colG);
                vGap(c.b, n.B.t, midX(c, n.B), !(eqTB || mB.length));
                mB.forEach(function (x) { if (!done['v' + Math.round(x.A.b)]) vGap(x.A.b, x.B.t, midX(x.A, x.B), false); });
            }
        }
    }

    // ---------- Drag / resize ----------
    var suppressClick = false;
    blocks.forEach(function (b) {
        b.tabIndex = 0;
        b.setAttribute('role', 'button');
        b.setAttribute('aria-label', (b.querySelector('.la-sig-tag') || b).textContent + ': drag to move, arrow keys to nudge, Shift+click to select several');
        b.addEventListener('pointerdown', function (e) {
            if (e.button !== 0) return;
            e.preventDefault();
            b.focus({ preventScroll: true });
            var resize = e.target.classList.contains('la-sig-rz');
            if (e.shiftKey && !resize) {                           // Shift+click: idagdag / alisin sa pili
                var i = sel.indexOf(b);
                setSel(i >= 0 ? sel.filter(function (x) { return x !== b; }) : sel.concat([b]));
                if (sel.indexOf(b) < 0) return;                      // inalis: walang drag
            } else if (sel.indexOf(b) < 0 || resize) setSel([b]);
            var k = scale(), th = SNAP / k, sx = e.clientX, sy = e.clientY;
            var moving = resize ? [b] : sel.slice();
            var starts = moving.map(rectOf), G0 = union(starts);
            var others = blocks.filter(function (x) { return moving.indexOf(x) < 0; }).map(rectOf);
            var cells = cellRects(k), moved = false;
            b.classList.add('is-on');
            b.setPointerCapture(e.pointerId);
            function move(ev) {
                var dx = (ev.clientX - sx) / k, dy = (ev.clientY - sy) / k;
                if (!moved) { if (Math.abs(dx) + Math.abs(dy) < 2) return; moved = true; remember(); }
                if (resize) {
                    var s = starts[0], w = Math.max(CW() * 0.04, Math.min(CW() * 0.4, s.w + dx)), sameW = null;
                    if (!ev.altKey) {
                        var best = null, tryW = function (nw, o) { var d = nw - w; if (Math.abs(d) <= th && (best === null || Math.abs(d) < Math.abs(best.d))) best = { d: d, o: o }; };
                        others.forEach(function (o) { tryW(o.w, o); });                                  // parehong lapad
                        targets(box(s.l, s.t, w, s.h), others, cells).xs.forEach(function (t) { tryW(t.v - s.l, null); });   // kanang gilid sa linya
                        if (best) { w += best.d; sameW = best.o; }
                    }
                    setPx(b, s.l, s.t, w);
                    var c = rectOf(b);
                    paintGuides(c, others, cells, { noY: true, noGaps: true });
                    // Pareho ang lapad: ipakita ang sukat sa dalawa
                    others.forEach(function (o) { if (Math.abs(o.w - c.w) <= EPS) { label(o.cx, o.b + 9, Math.round(o.w) + ' px', 'is-size'); sameW = sameW || o; } });
                    label(c.cx, c.b + 9, Math.round(c.w) + ' × ' + Math.round(c.h) + (sameW ? ' · same width' : ''), 'is-size');
                    return;
                }
                var cand = box(G0.l + dx, G0.t + dy, G0.w, G0.h);
                if (!ev.altKey) { var sn = snapMove(cand, others, cells, th); cand = box(cand.l + sn.dx, cand.t + sn.dy, cand.w, cand.h); }
                moving.forEach(function (m, i) { setPx(m, starts[i].l + (cand.l - G0.l), starts[i].t + (cand.t - G0.t), starts[i].w); });
                var now = moving.length > 1 ? union(moving.map(rectOf)) : rectOf(moving[0]);
                paintGuides(now, others, cells, ev.altKey ? { noX: true, noY: true } : null);
                paintSel();
            }
            function up() {
                b.classList.remove('is-on');
                b.removeEventListener('pointermove', move);
                b.removeEventListener('pointerup', up);
                b.removeEventListener('pointercancel', up);
                clearGuides();
                paintSel();
                if (moved) { suppressClick = true; setTimeout(function () { suppressClick = false; }, 0); tell(); }
            }
            b.addEventListener('pointermove', move);
            b.addEventListener('pointerup', up);
            b.addEventListener('pointercancel', up);
        });
        b.addEventListener('keydown', function (e) {
            var k = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[e.key];
            if (!k) return;
            e.preventDefault();
            if (sel.indexOf(b) < 0) setSel([b]);
            remember();
            var st = e.shiftKey ? 2 : 0.25;
            sel.forEach(function (x) { var p = pos(x); put(x, { x: p.x + k[0] * st, y: p.y + k[1] * st * 4, w: p.w }); });
            paintSel();
            // Saglit na ipakita ang guides habang nag-uusog
            var moving = sel.slice(), others = blocks.filter(function (x) { return moving.indexOf(x) < 0; }).map(rectOf);
            paintGuides(moving.length > 1 ? union(moving.map(rectOf)) : rectOf(b), others, cellRects(scale()));
            clearTimeout(b._gt);
            b._gt = setTimeout(clearGuides, 900);
            tell();
        });
    });
    // Pindot sa labas ng pirma: alisin ang pili
    // Bakanteng bahagi / Space / gitnang button: i-drag ang form (pan); pindot lang = alisin ang pili
    document.addEventListener('pointerdown', function (e) {
        if (e.target.closest('.la-tools')) return;
        var onBox = e.target.closest('.la-drag');
        if (e.button === 1 || (e.button === 0 && (spaceDown || !onBox))) {
            e.preventDefault();
            e.stopPropagation();
            startPan(e);
            if (onBox || e.button === 1) panning.keep = true;          // huwag alisin ang pili
        }
    }, true);
    document.addEventListener('keydown', function (e) {
        var mod = e.ctrlKey || e.metaKey;
        if (mod && (e.key === '=' || e.key === '+')) { e.preventDefault(); zoomAction('in'); return; }
        if (mod && (e.key === '-' || e.key === '_')) { e.preventDefault(); zoomAction('out'); return; }
        if (mod && e.key === '0') { e.preventDefault(); zoomAction('reset'); return; }
        if (mod && (e.key === 'z' || e.key === 'Z') && !e.shiftKey) { e.preventDefault(); restore(hist, fut); }
        else if (mod && (e.key === 'y' || ((e.key === 'z' || e.key === 'Z') && e.shiftKey))) { e.preventDefault(); restore(fut, hist); }
        else if (e.key === 'Escape' && sel.length) setSel([]);
    });

    // ---------- Toolbar: Align / Distribute / Same width (parang "Position" ng Canva) ----------
    var ico = {
        left: '<path d="M2 1v14M5 4h9M5 11h6"/>', hcenter: '<path d="M8 1v14M3 4h10M5 11h6"/>', right: '<path d="M14 1v14M2 4h9M5 11h6"/>',
        top: '<path d="M1 2h14M4 5v9M11 5v6"/>', vmiddle: '<path d="M1 8h14M4 3v10M11 5v6"/>', bottom: '<path d="M1 14h14M4 2v9M11 5v6"/>',
        dh: '<path d="M1 2v12M15 2v12M5 5v6M11 5v6"/>', dv: '<path d="M2 1h12M2 15h12M5 5h6M5 11h6"/>', sw: '<path d="M2 5h12M2 11h12M2 3v4M14 3v4M2 9v4M14 9v4"/>',
        zin: '<path d="M7 2.5a4.5 4.5 0 1 0 0 9 4.5 4.5 0 0 0 0-9zM10.3 10.3 14 14M5 7h4M7 5v4"/>',
        zout: '<path d="M7 2.5a4.5 4.5 0 1 0 0 9 4.5 4.5 0 0 0 0-9zM10.3 10.3 14 14M5 7h4"/>',
        fit: '<path d="M2 5.5V2h3.5M10.5 2H14v3.5M14 10.5V14h-3.5M5.5 14H2v-3.5"/>',
        cbox: '<path d="M1.5 3.5h13v9h-13zM8 5.5v5M5.5 8h5"/>',
        undo: '<path d="M5 3 2 6l3 3M2 6h8a4 4 0 0 1 0 8H7"/>', redo: '<path d="m11 3 3 3-3 3M14 6H6a4 4 0 0 0 0 8h3"/>'
    };
    var svg = function (k) { return '<svg viewBox="0 0 16 16" aria-hidden="true">' + ico[k] + '</svg>'; };
    var tools = document.createElement('div');
    tools.className = 'la-tools';
    tools.setAttribute('role', 'toolbar');
    tools.setAttribute('aria-label', 'Signature placement tools');
    document.body.appendChild(tools);
    function paintTools() {
        paintToolsBody();
        tools.insertAdjacentHTML('beforeend', '<span class="la-t-sep"></span>' +
            '<button type="button" data-z="out" title="Zoom out (Ctrl+-)"' + (zoom <= ZMIN ? ' disabled' : '') + '>' + svg('zout') + '</button>' +
            '<button type="button" data-z="reset" class="la-t-z" title="Back to 100% (Ctrl+0)">' + Math.round(zoom * 100) + '%</button>' +
            '<button type="button" data-z="in" title="Zoom in (Ctrl+=)"' + (zoom >= ZMAX ? ' disabled' : '') + '>' + svg('zin') + '</button>' +
            '<button type="button" data-z="fit" title="Fit the form to the screen">' + svg('fit') + 'Fit</button>');
    }
    function paintToolsBody() {
        var n = sel.length;
        var btn = function (a, t, k, dis) { return '<button type="button" data-a="' + a + '" title="' + t + '"' + (dis ? ' disabled' : '') + '>' + svg(k) + '</button>'; };
        var ur = btn('undo', 'Undo (Ctrl+Z)', 'undo', !hist.length) + btn('redo', 'Redo (Ctrl+Y)', 'redo', !fut.length);
        var cb = '<button type="button" data-a="cbox" title="Put in the middle of its box on the form">' + svg('cbox') + 'Center in box</button>';
        if (n === 0) {
            tools.innerHTML = ur + '<span class="la-t-sep"></span><span class="la-t-hint"><b>Shift+click</b> to pick several · <b>Alt</b> = no snapping · drag the page to move it · <b>Ctrl+scroll</b> to zoom</span>';
            return;
        }
        if (n === 1) {
            tools.innerHTML = ur + '<span class="la-t-sep"></span>' + cb + '<span class="la-t-sep"></span><span class="la-t-hint"><b>Shift+click</b> another box to line them up</span>';
            return;
        }
        tools.innerHTML = ur + '<span class="la-t-sep"></span><span class="la-t-n">' + n + ' selected</span><span class="la-t-sep"></span>' +
            btn('left', 'Align left edges', 'left') + btn('hcenter', 'Align centers (up and down)', 'hcenter') + btn('right', 'Align right edges', 'right') +
            '<span class="la-t-sep"></span>' +
            btn('top', 'Align tops', 'top') + btn('vmiddle', 'Align middles (in one row)', 'vmiddle') + btn('bottom', 'Align bottoms', 'bottom') +
            '<span class="la-t-sep"></span>' +
            btn('dh', 'Same space between, left to right' + (n < 3 ? ' (pick 3 or more)' : ''), 'dh', n < 3) +
            btn('dv', 'Same space between, top to bottom' + (n < 3 ? ' (pick 3 or more)' : ''), 'dv', n < 3) +
            '<span class="la-t-sep"></span>' +
            '<button type="button" data-a="sw" title="Make all as wide as the first one you picked">' + svg('sw') + 'Same width</button>' + cb;
    }
    tools.addEventListener('pointerdown', function (e) { e.preventDefault(); });   // huwag mawala ang pili
    tools.addEventListener('click', function (e) {
        var zb = e.target.closest('button[data-z]');
        if (zb) { if (!zb.disabled) zoomAction(zb.dataset.z); return; }
        var bt = e.target.closest('button[data-a]');
        if (!bt || bt.disabled) return;
        var a = bt.dataset.a;
        if (a === 'undo') return restore(hist, fut);
        if (a === 'redo') return restore(fut, hist);
        if (a === 'cbox') {
            if (!sel.length) return;
            var cells = cellRects(scale()), moved = 0;
            remember();
            sel.forEach(function (b) {
                var r = rectOf(b), best = null;
                // Ang kahon (cell) na kinalalagyan ng pirma: ang may pinakamalaking sakop sa pirma
                cells.forEach(function (k) {
                    var ix = Math.min(k.r, r.r) - Math.max(k.l, r.l), iy = Math.min(k.b, r.b) - Math.max(k.t, r.t);
                    var area = Math.max(0, ix) * Math.max(0, iy);
                    if (area > 0 && k.w >= r.w * 0.6 && (!best || area > best.a || (area === best.a && k.w * k.h < best.k.w * best.k.h))) best = { a: area, k: k };
                });
                if (best) { setPx(b, best.k.cx - r.w / 2, r.t, r.w); moved++; }
            });
            if (!moved) hist.pop();
            paintSel();
            if (moved) tell();
            return;
        }
        if (sel.length < 2) return;
        remember();
        var rs = sel.map(rectOf), u = union(rs);
        sel.forEach(function (b, i) {
            var r = rs[i], l = r.l, t = r.t, w = r.w;
            if (a === 'left') l = u.l;
            else if (a === 'hcenter') l = u.cx - r.w / 2;
            else if (a === 'right') l = u.r - r.w;
            else if (a === 'top') t = u.t;
            else if (a === 'vmiddle') t = u.cy - r.h / 2;
            else if (a === 'bottom') t = u.b - r.h;
            else if (a === 'sw') { w = rs[0].w; l = r.cx - w / 2; }     // gitna ay hindi gumagalaw
            setPx(b, l, t, w);
        });
        if (a === 'dh' || a === 'dv') {
            var h = a === 'dh';
            var order = sel.map(function (b, i) { return { b: b, r: rs[i] }; }).sort(function (x, y) { return h ? x.r.cx - y.r.cx : x.r.cy - y.r.cy; });
            var total = order.reduce(function (s, x) { return s + (h ? x.r.w : x.r.h); }, 0);
            var gap = ((h ? u.w : u.h) - total) / (order.length - 1), at = h ? u.l : u.t;
            order.forEach(function (x) {
                setPx(x.b, h ? at : x.r.l, h ? x.r.t : at, x.r.w);
                at += (h ? x.r.w : x.r.h) + gap;
            });
        }
        paintSel();
        tell();
    });
    paintTools();

    window.laMapGet = function () {
        var out = {};
        blocks.forEach(function (b) { out[b.dataset.stage] = pos(b); });
        return out;
    };
    window.laMapSet = function (map) {          // tinatawag ng parent (hal. "Default"): may undo rin
        remember();
        apply(map);
        paintSel();
    };
    // Bawat undo/redo/galaw: i-refresh ang undo/redo na button
    var _tell = tell;
    tell = function () { _tell(); paintTools(); };

    // Ipakita agad ang footer (nasa ibaba ng form)
    window.addEventListener('load', function () { wrap.scrollIntoView({ block: 'center' }); });
})();
