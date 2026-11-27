/*
 * ============================================================================
 *  SIGNATURE PAD
 * ============================================================================
 *  ANO ITO : Canvas na pinipirmahan (mouse, touch, stylus; Pointer Events).
 *              - makinis na guhit (quadratic curve), kapal ayon sa bilis
 *              - matalas sa retina (devicePixelRatio), sumusunod sa laki ng box
 *              - Undo bawat stroke, Clear
 *              - export: PNG na transparent at naka-crop sa mismong pirma
 *  GAMIT   : const pad = SignaturePad(canvas, { color: '#0f172a', width: 2.4, onChange(empty) {} });
 *            pad.undo(); pad.clear(); pad.isEmpty(); pad.setColor('#1E3A8A');
 *            pad.toDataURL()  -> 'data:image/png;base64,...' (null kapag walang pirma)
 *            (admin/signature/signature.php at ITSM/sign/index.php)
 *  DATA    : Wala (nasa memory ang strokes)
 *  OUTPUT  : object na may mga function sa itaas
 * ============================================================================
 */
(function () {
    window.SignaturePad = function (canvas, opts) {
        opts = Object.assign({ color: '#0f172a', width: 2.4, onChange: null }, opts || {});
        const ctx = canvas.getContext('2d');
        let strokes = [];          // [{color, width, pts: [{x, y, w}]}]
        let cur = null, ratio = 1;

        function resize() {
            const r = canvas.getBoundingClientRect();
            if (!r.width || !r.height) return;
            ratio = Math.max(window.devicePixelRatio || 1, 1);
            canvas.width = Math.round(r.width * ratio);
            canvas.height = Math.round(r.height * ratio);
            redraw();
        }
        function drawStroke(s, c) {
            c.strokeStyle = s.color; c.fillStyle = s.color;
            c.lineCap = 'round'; c.lineJoin = 'round';
            const p = s.pts;
            if (p.length === 1) { c.beginPath(); c.arc(p[0].x, p[0].y, p[0].w / 2, 0, Math.PI * 2); c.fill(); return; }
            for (let i = 1; i < p.length; i++) {
                const a = p[i - 1], b = p[i];
                const m1 = i > 1 ? { x: (p[i - 2].x + a.x) / 2, y: (p[i - 2].y + a.y) / 2 } : a;
                const m2 = { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 };
                c.beginPath();
                c.lineWidth = (a.w + b.w) / 2;
                c.moveTo(m1.x, m1.y);
                c.quadraticCurveTo(a.x, a.y, m2.x, m2.y);
                c.stroke();
            }
        }
        function redraw() {
            ctx.setTransform(1, 0, 0, 1, 0, 0);
            ctx.clearRect(0, 0, canvas.width, canvas.height);
            ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
            strokes.forEach(s => drawStroke(s, ctx));
        }
        const changed = () => { if (opts.onChange) opts.onChange(strokes.length === 0); };

        function point(e) {
            const r = canvas.getBoundingClientRect();
            return { x: e.clientX - r.left, y: e.clientY - r.top, t: e.timeStamp || Date.now() };
        }
        canvas.style.touchAction = 'none';
        canvas.addEventListener('pointerdown', e => {
            if (e.button !== undefined && e.button > 0) return;
            e.preventDefault();
            canvas.setPointerCapture && canvas.setPointerCapture(e.pointerId);
            const p = point(e);
            cur = { color: opts.color, width: opts.width, pts: [{ x: p.x, y: p.y, w: opts.width }], last: p };
            strokes.push(cur);
            redraw();
            changed();
        });
        canvas.addEventListener('pointermove', e => {
            if (!cur) return;
            e.preventDefault();
            const evs = e.getCoalescedEvents ? e.getCoalescedEvents() : [e];
            evs.forEach(ev => {
                const p = point(ev), l = cur.last;
                const dist = Math.hypot(p.x - l.x, p.y - l.y);
                if (dist < 0.8) return;
                const v = dist / Math.max(1, p.t - l.t);                    // px / ms
                const target = Math.max(cur.width * 0.45, Math.min(cur.width * 1.35, cur.width * (1.5 - v * 0.6)));
                const prevW = cur.pts[cur.pts.length - 1].w;
                cur.pts.push({ x: p.x, y: p.y, w: prevW + (target - prevW) * 0.35 });
                cur.last = p;
            });
            redraw();
        });
        const end = () => { if (cur) { delete cur.last; cur = null; } };
        ['pointerup', 'pointercancel', 'pointerleave'].forEach(t => canvas.addEventListener(t, end));

        if (window.ResizeObserver) new ResizeObserver(resize).observe(canvas);
        else window.addEventListener('resize', resize);
        resize();

        return {
            undo() { strokes.pop(); redraw(); changed(); },
            clear() { strokes = []; redraw(); changed(); },
            isEmpty() { return strokes.length === 0; },
            setColor(c) { opts.color = c; },
            setWidth(w) { opts.width = w; },
            resize,
            // PNG na naka-crop sa pirma (may 12px na palugit), transparent
            toDataURL() {
                if (!strokes.length) return null;
                let x1 = Infinity, y1 = Infinity, x2 = -Infinity, y2 = -Infinity;
                strokes.forEach(s => s.pts.forEach(p => {
                    x1 = Math.min(x1, p.x - p.w); y1 = Math.min(y1, p.y - p.w);
                    x2 = Math.max(x2, p.x + p.w); y2 = Math.max(y2, p.y + p.w);
                }));
                const pad = 12, scale = 2;
                const w = Math.max(40, Math.ceil(x2 - x1 + pad * 2)), h = Math.max(20, Math.ceil(y2 - y1 + pad * 2));
                const out = document.createElement('canvas');
                out.width = Math.min(3000, w * scale); out.height = Math.min(1500, h * scale);
                const c = out.getContext('2d');
                const k = Math.min(out.width / w, out.height / h);
                c.setTransform(k, 0, 0, k, (pad - x1) * k, (pad - y1) * k);
                strokes.forEach(s => drawStroke(s, c));
                return out.toDataURL('image/png');
            }
        };
    };
})();
