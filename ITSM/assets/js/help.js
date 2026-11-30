/*
 * ============================================================================
 *  HELP CENTER - galaw ng page
 * ============================================================================
 *  ANO ITO : Tanong -> tugmang articles agad; kapag naka-ON ang AI, susunod ang
 *            sagot nito. Basahin ang article, "Show me" (tours.js), boto.
 *            Admin: Insights, Manage (articles) at AI settings.
 *  GAMIT   : <script src="../assets/js/help.js"></script>  (shared/help/page.php)
 *  DATA    : window.HELP ; POST index.php?ajax=help
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    const cfg = window.HELP || {};
    const $ = id => document.getElementById(id);
    if (!$('hcPage')) return;
    const toast = (m, t) => window.showToast ? showToast(m, t) : alert(m);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const api = (action, data) => {
        const b = new URLSearchParams(Object.assign({ action }, data || {}));
        return fetch('index.php?ajax=help', { method: 'POST', body: b, credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(async r => { let d; try { d = JSON.parse(await r.text()); } catch (_) { throw new Error('Your session may have expired. Please reload the page.'); } if (!d.success) throw new Error(d.message || 'Something went wrong.'); return d; });
    };
    /* Simpleng ayos ng text: 1. hakbang, - bullet, **bold** (laging naka-escape muna) */
    function format(t) {
        let html = '', open = '';
        const close = () => { if (open) { html += '</' + open + '>'; open = ''; } };
        String(t || '').split(/\r?\n/).forEach(l => {
            const s = esc(l.trim()).replace(/\*\*(.+?)\*\*/g, '<b>$1</b>');
            if (!s) return;
            const m = /^(\d+)\.\s+(.*)$/.exec(s), b = /^-\s+(.*)$/.exec(s), tag = m ? 'ol' : b ? 'ul' : '';
            if (tag !== open) { close(); if (tag) { html += '<' + tag + '>'; open = tag; } }
            html += m ? '<li>' + m[2] + '</li>' : b ? '<li>' + b[1] + '</li>' : '<p>' + s + '</p>';
        });
        close();
        return html;
    }
    // Tour na pang-ibang portal: itago ang button
    const hideTours = () => document.querySelectorAll('.hc-row-tour').forEach(b => { if (window.itsmTour && !itsmTour.can(b.dataset.hcTour)) b.remove(); });
    if (window.itsmTour) hideTours(); else window.addEventListener('load', hideTours);
    const canTour = k => !!(k && window.itsmTour && itsmTour.can(k));

    /* ---------- BASAHIN ---------- */
    const readEl = $('hcRead'), read = bootstrap.Modal.getOrCreateInstance(readEl);
    let now = null;
    function openArticle(a) {
        if (!a) return;
        now = a;
        $('hcReadT').textContent = a.title;
        $('hcReadC').textContent = a.category;
        $('hcReadB').innerHTML = format(a.body);
        $('hcReadTour').classList.toggle('d-none', !canTour(a.tour));
        readEl.querySelectorAll('[data-hc-vote]').forEach(b => { b.disabled = false; });
        read.show();
        api('view', { id: a.id }).catch(() => {});
    }
    const byId = id => (cfg.articles || []).find(a => a.id === +id) || (found || []).find(a => a.id === +id);
    $('hcReadTour').addEventListener('click', () => { if (now) itsmTour.start(now.tour); });
    readEl.querySelectorAll('[data-hc-vote]').forEach(b => b.addEventListener('click', () => {
        readEl.querySelectorAll('[data-hc-vote]').forEach(x => { x.disabled = true; });
        api('vote', { id: now.id, up: b.dataset.hcVote }).then(() => toast('Thank you for your feedback.', 'success')).catch(e => toast(e.message, 'danger'));
    }));
    $('hcPage').addEventListener('click', e => {
        const c = e.target.closest('[data-hc-cat]');
        if (c) {
            document.querySelectorAll('[data-hc-cat]').forEach(x => { x.classList.toggle('active', x === c); if (x === c) x.setAttribute('aria-current', 'true'); else x.removeAttribute('aria-current'); });
            document.querySelectorAll('[data-hc-sec]').forEach(x => x.classList.toggle('active', x.dataset.hcSec === c.dataset.hcCat));
            return;
        }
        const o = e.target.closest('[data-hc-open]'), t = e.target.closest('[data-hc-tour]');
        if (t) { itsmTour.start(t.dataset.hcTour); return; }
        if (o) openArticle(byId(o.dataset.hcOpen));
    });

    /* ---------- TANONG ---------- */
    let found = [], seq = 0;
    $('hcAsk').addEventListener('submit', e => {
        e.preventDefault();
        const q = $('hcQ').value.trim(), box = $('hcAnswer');
        if (!q) { $('hcQ').focus(); return; }
        const my = ++seq;
        box.classList.remove('d-none');
        box.innerHTML = '<div class="hc-loading">Searching…</div>';
        api('ask', { q }).then(d => {
            if (my !== seq) return;
            found = d.articles || [];
            const top = found[0];
            box.innerHTML = (d.ai && found.length ? '<div class="hc-ai" id="hcAi"><i class="fa-solid fa-robot"></i><div><span class="spinner-border spinner-border-sm me-2"></span>The assistant is writing an answer. This can take up to a minute.</div></div>' : '')
                + (top ? `<article class="hc-top"><small>${esc(top.category)}</small><h5>${esc(top.title)}</h5><div class="hc-body">${format(top.body)}</div>
                    ${canTour(top.tour) ? '<button type="button" class="btn btn-primary" data-hc-tour="' + esc(top.tour) + '"><i class="fa-solid fa-circle-play me-1"></i>Show me</button>' : ''}</article>` : '<div class="hc-none">No article matches that yet. Try other words' + (cfg.ticket ? ', or <a href="' + cfg.ticket + '">create a ticket</a> so IT can help.' : '.') + '</div>')
                + (found.length > 1 ? '<div class="hc-more">Related: ' + found.slice(1).map(a => `<button type="button" class="hc-link" data-hc-open="${a.id}">${esc(a.title)}</button>`).join('') + '</div>' : '');
            if (top) api('view', { id: top.id }).catch(() => {});
            if (!d.ai || !top) return;
            api('ai', { q }).then(x => { if (my === seq && $('hcAi')) $('hcAi').lastElementChild.innerHTML = format(x.answer); })
                .catch(err => { if (my === seq && $('hcAi')) $('hcAi').lastElementChild.textContent = err.message; });
        }).catch(err => { if (my === seq) box.innerHTML = '<div class="hc-none">' + esc(err.message) + '</div>'; });
    });

    if (!cfg.manage) return;

    /* ======================= ADMIN ======================= */
    const loaded = {};
    document.querySelectorAll('[data-hc-tab]').forEach(t => t.addEventListener('click', () => {
        const k = t.dataset.hcTab;
        document.querySelectorAll('[data-hc-tab]').forEach(x => { x.classList.toggle('active', x === t); x.setAttribute('aria-selected', x === t ? 'true' : 'false'); });
        document.querySelectorAll('[data-hc-pane]').forEach(p => p.classList.toggle('active', p.dataset.hcPane === k));
        if (k !== 'read' && !loaded[k]) { loaded[k] = true; ({ insights: loadInsights, manage: loadList, ai: loadAi })[k](); }
    }));

    /* ---------- INSIGHTS ---------- */
    const TONE = { bad: ['Act now', 'fa-circle-exclamation'], warn: ['Watch', 'fa-triangle-exclamation'], info: ['Note', 'fa-circle-info'], good: ['Good', 'fa-circle-check'] };
    function loadInsights() {
        const box = $('hcInsights');
        api('insights').then(d => {
            box.className = '';
            box.innerHTML = '<div class="hc-ops">' + (d.opinions.length ? d.opinions.map(o => `<a class="hc-op is-${o.tone}" href="${esc(o.link)}"><i class="fa-solid ${TONE[o.tone][1]}"></i><span><small>${TONE[o.tone][0]}</small><b>${esc(o.title)}</b><span>${esc(o.text)}</span></span></a>`).join('') : '<div class="hc-none">Nothing needs attention right now.</div>') + '</div>'
                + (d.ai ? '<button type="button" class="btn btn-outline-primary mb-3" id="hcAiOp"><i class="fa-solid fa-robot me-1"></i>Ask the AI for its opinion</button><div class="hc-ai d-none" id="hcAiOpBox"><i class="fa-solid fa-robot"></i><div></div></div>' : '')
                + '<div class="hc-nums">' + d.metrics.map(m => `<div><span>${esc(m[0])}</span><b>${m[1] === null ? '—' : esc(m[1])}</b></div>`).join('') + '</div>';
            const b = $('hcAiOp');
            if (b) b.addEventListener('click', () => {
                const out = $('hcAiOpBox');
                b.disabled = true; out.classList.remove('d-none');
                out.lastElementChild.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Reading the numbers…';
                api('insights', { ai: 1 }).then(x => { out.lastElementChild.innerHTML = format(x.answer); }).catch(e => { out.lastElementChild.textContent = e.message; }).finally(() => { b.disabled = false; });
            });
        }).catch(e => { loaded.insights = false; box.textContent = e.message; });
    }

    /* ---------- MANAGE ---------- */
    let all = [], aud = '';
    const AUD = { users: 'Users', it: 'IT', ai: 'AI' };
    const edit = bootstrap.Modal.getOrCreateInstance($('hcEdit')), form = $('hcForm');
    $('hcFTour').insertAdjacentHTML('beforeend', (window.itsmTour ? itsmTour.list() : []).map(t => `<option value="${t.key}">${esc(t.name)} (${t.portal === 'any' ? 'both' : t.portal})</option>`).join(''));
    function loadList() { api('list').then(d => { all = d.articles; rows(); }).catch(e => { loaded.manage = false; toast(e.message, 'danger'); }); }
    function rows() {
        const q = $('hcFind').value.trim().toLowerCase();
        const list = all.filter(a => (!aud || a.audience === aud) && (!q || (a.title + ' ' + a.category + ' ' + a.keywords).toLowerCase().includes(q)));
        $('hcRows').innerHTML = list.map(a => `<tr><td><b>${esc(a.title)}</b>${+a.is_active ? '' : ' <span class="badge bg-secondary">Hidden</span>'}</td><td>${AUD[a.audience] || esc(a.audience)}</td><td>${esc(a.category)}</td><td>${a.tour ? '<i class="fa-solid fa-circle-play text-primary" title="' + esc(a.tour) + '"></i>' : '—'}</td>
            <td class="text-end">${+a.views}</td><td class="text-end">${+a.vote_up} / ${+a.vote_up + +a.vote_down}</td><td class="text-end"><button type="button" class="btn btn-sm btn-outline-secondary" data-hc-edit="${+a.article_id}">Edit</button></td></tr>`).join('')
            || '<tr><td colspan="7" class="text-center text-muted py-4">No articles found.</td></tr>';
        $('hcCats').innerHTML = [...new Set(all.map(a => a.category))].map(c => `<option value="${esc(c)}"></option>`).join('');
    }
    $('hcFind').addEventListener('input', rows);
    document.querySelectorAll('[data-hc-aud]').forEach(b => b.addEventListener('click', () => { aud = b.dataset.hcAud; document.querySelectorAll('[data-hc-aud]').forEach(x => x.classList.toggle('active', x === b)); rows(); }));
    function openEdit(a) {
        form.reset();
        const f = form.elements;
        f.namedItem('id').value = a ? a.article_id : '';
        ['title', 'audience', 'category', 'body', 'keywords', 'tour'].forEach(k => { f.namedItem(k).value = a ? a[k] : k === 'audience' ? aud || 'users' : ''; });
        f.namedItem('is_active').checked = a ? +a.is_active === 1 : true;
        $('hcEditT').textContent = a ? 'Edit article' : 'New article';
        $('hcDel').classList.toggle('d-none', !a);
        edit.show();
    }
    $('hcNew').addEventListener('click', () => openEdit(null));
    $('hcRows').addEventListener('click', e => { const b = e.target.closest('[data-hc-edit]'); if (b) openEdit(all.find(a => +a.article_id === +b.dataset.hcEdit)); });
    let busy = false;
    form.addEventListener('submit', e => {
        e.preventDefault();
        if (busy) return;
        busy = true;
        api('save', Object.fromEntries(new FormData(form))).then(d => { all = d.articles; rows(); edit.hide(); toast(d.message, 'success'); }).catch(err => toast(err.message, 'danger')).finally(() => { busy = false; });
    });
    $('hcDel').addEventListener('click', () => {
        const id = form.elements.namedItem('id').value, name = form.elements.namedItem('title').value;
        const go = () => api('delete', { id }).then(d => { all = d.articles; rows(); edit.hide(); toast(d.message, 'success'); }).catch(err => toast(err.message, 'danger'));
        itsmConfirm({ title: 'Delete this article?', message: name, confirmText: 'Delete', variant: 'danger' }).then(ok => { if (ok) go(); });
    });

    /* ---------- AI SETTINGS ---------- */
    const aiForm = $('hcAiForm');
    let aiPoll = 0;
    const el = n => aiForm.elements.namedItem(n);
    /* Dropdown: kung wala sa listahan ang naka-save, ilagay pa rin para makita */
    function options(name, list, saved, missing) {
        const l = list.slice();
        if (!l.some(o => String(o[0]) === saved)) l.push([saved, saved + (missing ? ' (' + missing + ')' : '')]);
        el(name).innerHTML = l.map(o => `<option value="${esc(String(o[0]))}">${esc(o[1])}</option>`).join('');
    }
    function fillAi(d) {
        const s = d.status, c = d.cfg, off = s.devices.filter(x => !x.usable);
        options('device', s.devices.filter(x => x.usable).map(x => [x.value, x.label]), c.device, 'not detected, CPU is used');
        options('model', s.models.map(m => [m, m]), c.model, 'not installed');
        options('threads', Array.from({ length: s.cpus }, (_, i) => [i + 1, (i + 1) + (i + 1 === s.cpus ? ' (all)' : '')]), c.threads);
        options('mem_limit', [2500, 3500, 4400, 6000, 8000, 10000, 12000, 16000, 24000, 32000, 48000, 64000].filter(m => m < s.ram).map(m => [m, m.toLocaleString() + ' MB']).concat([[0, 'No limit']]), c.mem_limit);
        options('ctx', [1024, 2048, 4096, 8192].map(n => [n, n.toLocaleString()]), c.ctx);
        options('keep', [['0', 'Unload right away'], ['30s', '30 seconds'], ['2m', '2 minutes'], ['5m', '5 minutes'], ['15m', '15 minutes'], ['30m', '30 minutes']], c.keep);
        Object.keys(c).forEach(k => { const x = el(k); if (!x) return; if (x.type === 'checkbox') x.checked = c[k] === '1'; else x.value = c[k]; });
        $('hcAiDevNote').textContent = s.devices.filter(x => x.usable).length > 1 ? '' : 'No usable GPU detected. ' + off.map(x => x.label + ': ' + x.why).join(' ');
        if (off.length && s.devices.filter(x => x.usable).length > 1) $('hcAiDevNote').textContent = off.map(x => x.label + ': ' + x.why).join(' ');
        aiStatus(d);
    }
    function aiStatus(d) {
        const s = d.status, enough = s.loaded || s.mem >= s.need, on = d.cfg.enabled === '1', ready = s.online && s.installed && enough;
        const it = (ok, icon, t) => `<span class="${ok === null ? '' : ok ? 'ok' : 'no'}"><i class="fa-solid ${icon || (ok ? 'fa-circle-check' : 'fa-circle-xmark')}"></i>${t}</span>`;
        $('hcAiStatus').innerHTML = it(s.online, '', s.online ? 'Ollama is running' : 'Ollama is not running') + it(s.installed, '', s.installed ? 'Model is installed' : 'Model is not installed')
            + it(enough, 'fa-memory', `${s.mem.toLocaleString()} MB free of ${s.need.toLocaleString()} MB needed`)
            + it(on || ready ? true : null, 'fa-power-off', on ? 'Assistant is ON' : ready ? 'Assistant is OFF. Ready to turn on' : 'Assistant is OFF' + (s.online && s.installed ? '. Waiting for more memory' : ''));
        restartBar(s.server);
    }
    /* Kailangan ba ng restart */
    function restartBar(v) {
        const box = $('hcAiRestart'), btn = '<button type="button" class="btn btn-sm btn-primary" id="hcAiRestartBtn">Restart AI now</button>';
        const V = {
            setup:      ['warn', 'fa-screwdriver-wrench', '<b>One-time setup needed.</b> Hardware settings are saved, but they cannot be applied from here until an administrator runs this once on the server:<code>' + esc(v.cmd || '') + '</code>', ''],
            pending:    ['warn', 'fa-rotate', '<b>Restart needed.</b> Not applied yet: ' + v.diff.map(esc).join(', ') + '.', btn],
            restarting: ['busy', '', '<b>Restarting the AI…</b> This takes a few seconds.', ''],
            failed:     ['bad', 'fa-triangle-exclamation', '<b>The restart failed.</b> ' + esc(v.msg), btn],
            ok:         ['good', 'fa-circle-check', '<b>No restart needed.</b>' + (v.at ? ' Last restart from here: ' + esc(new Date(v.at * 1000).toLocaleString('en-US', { dateStyle: 'medium', timeStyle: 'short' })) + '.' : ''), btn.replace('btn-primary', 'btn-outline-secondary').replace(' now', '')],
        }[v.state];
        box.classList.toggle('d-none', !V);
        clearTimeout(aiPoll);
        if (!V) return;
        box.className = 'hc-ai-restart ' + V[0];
        box.innerHTML = (V[1] ? `<i class="fa-solid ${V[1]}"></i>` : '<span class="spinner-border spinner-border-sm"></span>') + `<div>${V[2]}</div>${V[3]}`;
        const b = $('hcAiRestartBtn');
        if (b) b.addEventListener('click', () => {
            itsmConfirm({ title: 'Restart the AI now?', message: 'Only the AI is restarted. ITSM keeps running.', confirmText: 'Restart AI', variant: 'primary' }).then(ok => {
                if (!ok) return;
                b.disabled = true;
                api('ai_restart', { t: Date.now() }).then(d => { aiStatus(d); toast(d.message, 'success'); }).catch(e => { b.disabled = false; toast(e.message, 'danger'); });
            });
        });
        if (v.state === 'restarting') aiPoll = setTimeout(() => api('settings', { t: Date.now() }).then(aiStatus).catch(() => restartBar(v)), 2500);
    }
    function loadAi() { api('settings', { t: Date.now() }).then(fillAi).catch(e => { loaded.ai = false; $('hcAiStatus').textContent = e.message; }); }
    aiForm.addEventListener('submit', e => {
        e.preventDefault();
        const v = Object.fromEntries(new FormData(aiForm));
        ['enabled', 'insights'].forEach(k => { v[k] = el(k).checked ? '1' : '0'; });
        v.t = Date.now();
        api('settings_save', v).then(d => { fillAi(d); toast(d.status.server.state === 'pending' ? 'Settings saved. Restart the AI to apply them.' : d.message, 'success'); }).catch(err => { toast(err.message, 'danger'); });
    });
})();
