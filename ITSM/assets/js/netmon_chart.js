/*
 * ============================================================================
 *  NETWORK MONITOR - HEARTBEAT BAR, SPARKLINE AT RESPONSE CHART (SVG)
 * ============================================================================
 *  ANO ITO : Mga guhit ng Network Monitor, walang dagdag na library:
 *              NmViz.bar(beats, slots)        -> HTML ng heartbeat bar (bawat check = isang guhit)
 *              NmViz.spark(beats, w, h)       -> SVG string ng maliit na ping line
 *              NmViz.chart(el, data, opts)    -> interactive na response-time chart (hover = detalye)
 *              NmViz.fmtMs(ms) / fmtAgo(date) / fmtDur(secs) / STATUS
 *  GAMIT   : <script src="../assets/js/netmon_chart.js"></script> bago ang netmon.js
 *  DATA    : beats = [[status, ping_ms|null, 'Y-m-d H:i:s', msg], ...] (luma -> bago)
 *            chart data = {mode: 'beats'|'hours', from, to, points: [[time, ping, status, min?, max?, up?, down?]]}
 *  OUTPUT  : window.NmViz
 * ============================================================================
 */
(function () {
    'use strict';
    const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const STATUS = {
        0: { key: 'down', label: 'Down', color: '#ef4444' },
        1: { key: 'up', label: 'Up', color: '#10b981' },
        2: { key: 'pending', label: 'Pending', color: '#f59e0b' },
        3: { key: 'maint', label: 'Maintenance', color: '#6366f1' },
    };
    // Tumatanggap ng Date, numero (ms) o "YYYY-MM-DD HH:MM:SS"
    const toDate = s => (s instanceof Date ? s : typeof s === 'number' ? new Date(s) : new Date(String(s).replace(' ', 'T')));
    const pad = n => String(n).padStart(2, '0');

    function fmtMs(ms) {
        if (ms == null || isNaN(ms)) return '—';
        ms = Number(ms);
        if (ms < 1) return ms.toFixed(2) + ' ms';
        if (ms < 10) return ms.toFixed(1) + ' ms';
        if (ms < 1000) return Math.round(ms) + ' ms';
        return (ms / 1000).toFixed(2) + ' s';
    }
    function fmtDur(s) {
        s = Math.max(0, Math.round(s));
        if (s < 60) return s + 's';
        if (s < 3600) return Math.floor(s / 60) + 'm ' + (s % 60 ? (s % 60) + 's' : '');
        if (s < 86400) return Math.floor(s / 3600) + 'h ' + Math.floor((s % 3600) / 60) + 'm';
        return Math.floor(s / 86400) + 'd ' + Math.floor((s % 86400) / 3600) + 'h';
    }
    function fmtAgo(d, now) {
        if (!d) return 'never';
        const s = Math.round(((now || Date.now()) - toDate(d).getTime()) / 1000);
        if (s < 5) return 'just now';
        if (s < 60) return s + 's ago';
        if (s < 3600) return Math.floor(s / 60) + 'm ago';
        if (s < 86400) return Math.floor(s / 3600) + 'h ago';
        return Math.floor(s / 86400) + 'd ago';
    }
    function fmtTime(d, withDate) {
        d = toDate(d);
        let h = d.getHours(), ap = h >= 12 ? 'PM' : 'AM';
        h = h % 12 || 12;
        const t = h + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds()) + ' ' + ap;
        if (!withDate) return t;
        return d.toLocaleDateString(undefined, { month: 'short', day: 'numeric' }) + ', ' + t;
    }

    /* Heartbeat bar: laging `slots` na guhit; ang kulang (bago pa) ay abo */
    function bar(beats, slots) {
        const list = (beats || []).slice(-slots);
        let html = '';
        for (let i = list.length; i < slots; i++) html += '<i class="nm-b is-empty"></i>';
        list.forEach(b => {
            const st = STATUS[b[0]] || STATUS[0];
            const tip = st.label + ' · ' + fmtTime(b[2], true) + (b[1] != null ? ' · ' + fmtMs(b[1]) : '') + (b[3] ? '\n' + b[3] : '');
            html += '<i class="nm-b is-' + st.key + '" data-tip="' + esc(tip) + '"></i>';
        });
        return '<div class="nm-bar" style="--slots:' + slots + '">' + html + '</div>';
    }

    /* Maliit na ping line (sparkline) */
    function spark(beats, w, h) {
        const pts = (beats || []).map(b => b[1]);
        const vals = pts.filter(v => v != null);
        if (vals.length < 2) return '<svg class="nm-spark" viewBox="0 0 ' + w + ' ' + h + '" preserveAspectRatio="none" aria-hidden="true"></svg>';
        const max = Math.max(...vals) * 1.15 || 1, min = 0;
        const n = pts.length, dx = w / Math.max(1, n - 1);
        let d = '', area = '', started = false, downs = '';
        pts.forEach((v, i) => {
            const x = (i * dx).toFixed(1);
            if (v == null) {
                if ((beats[i] || [])[0] === 0) downs += '<rect x="' + Math.max(0, i * dx - dx / 2).toFixed(1) + '" y="0" width="' + Math.max(1.5, dx).toFixed(1) + '" height="' + h + '" />';
                started = false;
                return;
            }
            const y = (h - 2 - ((v - min) / (max - min)) * (h - 4)).toFixed(1);
            d += (started ? 'L' : 'M') + x + ' ' + y + ' ';
            started = true;
        });
        const first = pts.findIndex(v => v != null), last = pts.length - 1 - [...pts].reverse().findIndex(v => v != null);
        area = d + 'L' + (last * dx).toFixed(1) + ' ' + h + ' L' + (first * dx).toFixed(1) + ' ' + h + ' Z';
        return '<svg class="nm-spark" viewBox="0 0 ' + w + ' ' + h + '" preserveAspectRatio="none" aria-hidden="true">'
             + '<g class="nm-spark-down">' + downs + '</g>'
             + '<path class="nm-spark-area" d="' + area + '"/><path class="nm-spark-line" d="' + d + '"/></svg>';
    }

    /* ------------------------------------------------------------------ */
    /*  RESPONSE-TIME CHART (interactive)                                   */
    /* ------------------------------------------------------------------ */
    function chart(el, data, opts) {
        opts = opts || {};
        const W = Math.max(320, el.clientWidth || 600), H = opts.height || 240;
        const P = { l: 52, r: 14, t: 14, b: 28 };
        const iw = W - P.l - P.r, ih = H - P.t - P.b;
        const pts = (data.points || []).map(p => ({ t: toDate(p[0]).getTime(), v: p[1], s: p[2], min: p[3], max: p[4], up: p[5], down: p[6] }));
        const t0 = toDate(data.from).getTime(), t1 = toDate(data.to).getTime();
        const vals = pts.filter(p => p.v != null).map(p => (data.mode === 'hours' && p.max != null ? p.max : p.v));
        if (!pts.length) {
            el.innerHTML = '<div class="nm-chart-empty"><i class="bi bi-graph-up"></i>No checks in this range yet.</div>';
            return;
        }
        let vmax = vals.length ? Math.max(...vals) : 1;
        const step = niceStep(vmax / 4);
        vmax = Math.max(step * 4, step);
        const X = t => P.l + ((t - t0) / Math.max(1, t1 - t0)) * iw;
        const Y = v => P.t + ih - (v / vmax) * ih;

        // Mga pula/lila na guhit kapag Down / Maintenance
        let bands = '';
        const avgGap = pts.length > 1 ? (pts[pts.length - 1].t - pts[0].t) / (pts.length - 1) : 60000;
        pts.forEach(p => {
            const isDown = data.mode === 'hours' ? p.down > 0 : p.s === 0;
            if (!isDown && p.s !== 3) return;
            const x = X(p.t - avgGap / 2), w = Math.max(2, (avgGap / Math.max(1, t1 - t0)) * iw);
            bands += '<rect class="' + (isDown ? 'is-down' : 'is-maint') + '" x="' + x.toFixed(1) + '" y="' + P.t + '" width="' + w.toFixed(1) + '" height="' + ih + '"' + (data.mode === 'hours' && p.down ? ' opacity="' + Math.min(1, .25 + p.down / Math.max(1, p.up + p.down)).toFixed(2) + '"' : '') + '/>';
        });
        // Linya + area (putol kapag walang ping) ; min-max na banda para sa 'hours'
        let line = '', area = '', range = '', seg = [];
        const flush = () => {
            if (!seg.length) return;
            line += seg.map((p, i) => (i ? 'L' : 'M') + X(p.t).toFixed(1) + ' ' + Y(p.v).toFixed(1)).join(' ') + ' ';
            area += 'M' + X(seg[0].t).toFixed(1) + ' ' + (P.t + ih) + ' ' + seg.map(p => 'L' + X(p.t).toFixed(1) + ' ' + Y(p.v).toFixed(1)).join(' ') + ' L' + X(seg[seg.length - 1].t).toFixed(1) + ' ' + (P.t + ih) + ' Z ';
            if (data.mode === 'hours') {
                const top = seg.filter(p => p.max != null), bot = seg.filter(p => p.min != null).reverse();
                if (top.length && bot.length) range += 'M' + top.map(p => X(p.t).toFixed(1) + ' ' + Y(p.max).toFixed(1)).join(' L') + ' L' + bot.map(p => X(p.t).toFixed(1) + ' ' + Y(p.min).toFixed(1)).join(' L') + ' Z ';
            }
            seg = [];
        };
        pts.forEach(p => { if (p.v == null) flush(); else seg.push(p); });
        flush();

        // Axis
        let grid = '';
        for (let i = 0; i <= 4; i++) {
            const v = step * i, y = Y(v);
            grid += '<line x1="' + P.l + '" x2="' + (W - P.r) + '" y1="' + y.toFixed(1) + '" y2="' + y.toFixed(1) + '"/>'
                  + '<text class="nm-ax" x="' + (P.l - 8) + '" y="' + (y + 4).toFixed(1) + '" text-anchor="end">' + esc(fmtMs(v).replace(' ', '')) + '</text>';
        }
        const ticks = 6, span = t1 - t0;
        for (let i = 0; i <= ticks; i++) {
            const t = t0 + (span * i) / ticks, d = new Date(t);
            const lab = span > 2 * 86400000 ? d.toLocaleDateString(undefined, { month: 'short', day: 'numeric' }) : (d.getHours() % 12 || 12) + ':' + pad(d.getMinutes()) + (d.getHours() >= 12 ? 'p' : 'a');
            grid += '<text class="nm-ax" x="' + X(t).toFixed(1) + '" y="' + (H - 8) + '" text-anchor="' + (i === 0 ? 'start' : i === ticks ? 'end' : 'middle') + '">' + esc(lab) + '</text>';
        }

        el.innerHTML = '<div class="nm-chart-wrap"><svg class="nm-chart" viewBox="0 0 ' + W + ' ' + H + '" width="' + W + '" height="' + H + '" role="img" aria-label="Response time chart">'
            + '<defs><linearGradient id="nmGrad" x1="0" x2="0" y1="0" y2="1"><stop offset="0%" stop-color="#10b981" stop-opacity=".28"/><stop offset="100%" stop-color="#10b981" stop-opacity="0"/></linearGradient></defs>'
            + '<g class="nm-grid">' + grid + '</g><g class="nm-bands">' + bands + '</g>'
            + (range ? '<path class="nm-range" d="' + range + '"/>' : '')
            + '<path class="nm-area" d="' + area + '" fill="url(#nmGrad)"/><path class="nm-line" d="' + line + '"/>'
            + '<line class="nm-cross" x1="0" x2="0" y1="' + P.t + '" y2="' + (P.t + ih) + '" visibility="hidden"/><circle class="nm-dotc" r="4" visibility="hidden"/>'
            + '<rect class="nm-hit" x="' + P.l + '" y="' + P.t + '" width="' + iw + '" height="' + ih + '"/></svg>'
            + '<div class="nm-chart-tip" hidden></div></div>';

        // Hover: pinakamalapit na punto
        const svg = el.querySelector('svg'), tip = el.querySelector('.nm-chart-tip'), cross = svg.querySelector('.nm-cross'), dot = svg.querySelector('.nm-dotc');
        const move = e => {
            const r = svg.getBoundingClientRect(), x = ((e.clientX - r.left) / r.width) * W;
            const t = t0 + ((x - P.l) / iw) * (t1 - t0);
            let best = null, bd = Infinity;
            for (const p of pts) { const d = Math.abs(p.t - t); if (d < bd) { bd = d; best = p; } }
            if (!best) return;
            const bx = X(best.t);
            cross.setAttribute('x1', bx); cross.setAttribute('x2', bx); cross.setAttribute('visibility', 'visible');
            if (best.v != null) { dot.setAttribute('cx', bx); dot.setAttribute('cy', Y(best.v)); dot.setAttribute('visibility', 'visible'); } else dot.setAttribute('visibility', 'hidden');
            const st = STATUS[data.mode === 'hours' ? (best.down ? 0 : 1) : best.s] || STATUS[1];
            tip.innerHTML = '<b>' + esc(fmtTime(best.t, true)) + '</b>'
                + (data.mode === 'hours'
                    ? '<span>Avg ' + esc(fmtMs(best.v)) + (best.min != null ? ' · min ' + esc(fmtMs(best.min)) + ' · max ' + esc(fmtMs(best.max)) : '') + '</span>'
                      + '<span><i class="nm-dot is-up"></i>' + best.up + ' up' + (best.down ? ' · <i class="nm-dot is-down"></i>' + best.down + ' down' : '') + '</span>'
                    : '<span><i class="nm-dot is-' + st.key + '"></i>' + st.label + ' · ' + esc(fmtMs(best.v)) + '</span>');
            tip.hidden = false;
            const left = (bx / W) * r.width;
            tip.style.left = Math.min(r.width - tip.offsetWidth - 4, Math.max(4, left + 12)) + 'px';
        };
        svg.addEventListener('mousemove', move);
        svg.addEventListener('mouseleave', () => { tip.hidden = true; cross.setAttribute('visibility', 'hidden'); dot.setAttribute('visibility', 'hidden'); });
    }
    function niceStep(raw) {
        if (!(raw > 0)) return 1;
        const e = Math.pow(10, Math.floor(Math.log10(raw))), f = raw / e;
        return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 2.5 ? 2.5 : f <= 5 ? 5 : 10) * e;
    }

    window.NmViz = { bar, spark, chart, fmtMs, fmtDur, fmtAgo, fmtTime, toDate, STATUS, esc };
})();
