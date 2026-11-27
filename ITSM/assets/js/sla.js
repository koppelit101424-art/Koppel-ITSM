/*
 * ============================================================================
 *  SLA PAGE - galaw
 * ============================================================================
 *  ANO ITO : Galaw ng admin/ticket/sla.php:
 *              - PALIT NG PETSA = AJAX (walang reload): preset chips, Custom / Apply,
 *                at palit ng petsa; naka-update ang URL, gumagana ang Back / Forward
 *              - "Custom" chip -> focus sa petsa
 *              - click sa Met / Failed -> pop-up na listahan ng ticket (AJAX):
 *                response at resolution vs target (bar), rating, at
 *                status timeline kapag binuksan ang ticket
 *              - search sa loob ng pop-up
 *  GAMIT   : <script src="../assets/js/sla.js"></script> pagkatapos ng window.SLA_PAGE
 *  DATA    : window.SLA_PAGE = { start, end, colors }
 *            GET ?ajax=sla_data&start=&end=   -> { html, start, end, active, label }
 *            GET ?ajax=sla_ticket_logs&admin=&type=met|not_met&start=&end=
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    const cfg = window.SLA_PAGE || {};
    const $ = id => document.getElementById(id);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const cap = s => String(s || '').replace(/\b\w/g, c => c.toUpperCase());

    /* ---------- PETSA (AJAX: walang reload) ---------- */
    const form = $('slaRange');
    const slaBody = $('slaBody');
    const inStart = form ? form.querySelector('input[name="start"]') : null;
    const inEnd = form ? form.querySelector('input[name="end"]') : null;
    let loadSeq = 0, ctrl = null;

    function setActive(key) {
        document.querySelectorAll('.sla-preset').forEach(x => x.classList.toggle('active', x.dataset.preset === key));
    }
    function load(start, end, push) {
        if (!slaBody) return;
        const id = ++loadSeq;
        if (ctrl) ctrl.abort();
        ctrl = window.AbortController ? new AbortController() : null;
        slaBody.classList.add('is-loading');
        slaBody.setAttribute('aria-busy', 'true');
        fetch(`?ajax=sla_data&start=${encodeURIComponent(start)}&end=${encodeURIComponent(end)}`,
              { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: ctrl ? ctrl.signal : undefined })
            .then(async r => {
                let d; try { d = JSON.parse(await r.text()); } catch (_) { throw new Error(r.redirected ? 'Your session has expired. Please log in again.' : 'Could not load the report.'); }
                if (!r.ok || !d.success) throw new Error(d.message || 'Could not load the report.');
                return d;
            })
            .then(d => {
                if (id !== loadSeq) return;
                slaBody.innerHTML = d.html;
                cfg.start = d.start; cfg.end = d.end;
                inStart.value = d.start; inEnd.value = d.end;
                $('slaRangeLabel').textContent = d.label;
                setActive(d.active);
                const url = `?page=ticket/sla&start=${d.start}&end=${d.end}`;
                if (push) history.pushState({ start: d.start, end: d.end }, '', url);
                else history.replaceState({ start: d.start, end: d.end }, '', url);
            })
            .catch(err => {
                if (err.name === 'AbortError' || id !== loadSeq) return;
                window.showToast ? showToast(err.message, 'danger') : alert(err.message);
            })
            .finally(() => {
                if (id !== loadSeq) return;
                slaBody.classList.remove('is-loading');
                slaBody.setAttribute('aria-busy', 'false');
            });
    }
    if (form && slaBody) {
        history.replaceState({ start: cfg.start, end: cfg.end }, '', location.href);
        document.querySelectorAll('.sla-preset[data-start]').forEach(a => a.addEventListener('click', e => {
            if (e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) return;     // bagong tab: hayaan
            e.preventDefault();
            setActive(a.dataset.preset);
            load(a.dataset.start, a.dataset.end, true);
        }));
        form.addEventListener('submit', e => {
            e.preventDefault();
            if (!inStart.value || !inEnd.value) { (inStart.value ? inEnd : inStart).focus(); return; }
            load(inStart.value, inEnd.value, true);
        });
        // Palit ng petsa: kusang i-apply (kapag parehong may laman)
        [inStart, inEnd].forEach(inp => inp.addEventListener('change', () => {
            setActive('custom');
            if (inStart.value && inEnd.value) load(inStart.value, inEnd.value, true);
        }));
        window.addEventListener('popstate', e => {
            const st = e.state;
            if (st && st.start) load(st.start, st.end, false);
        });
    }
    const chip = $('slaCustomChip');
    if (chip) chip.addEventListener('click', () => { setActive('custom'); inStart.focus(); if (inStart.showPicker) try { inStart.showPicker(); } catch (_) {} });

    /* ---------- DETALYE ---------- */
    const modalEl = $('slaDetailModal');
    if (!modalEl || !window.bootstrap) return;
    const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    const body = $('slaDetailBody');
    const search = $('slaDetailSearch');
    let list = [], seq = 0;

    function dur(m) {
        if (m === null || m === undefined) return '—';
        if (m <= 0) return '0m';
        const d = Math.floor(m / 1440), h = Math.floor((m % 1440) / 60), n = m % 60;
        return [d && d + 'd', h && h + 'h', !d && n && n + 'm'].filter(Boolean).join(' ');
    }
    function fmtDate(s) {
        const d = new Date(String(s).replace(' ', 'T'));
        return isNaN(d) ? s : d.toLocaleString('en-US', { month: 'short', day: '2-digit', year: 'numeric', hour: 'numeric', minute: '2-digit' });
    }
    function meter(label, min, target, met) {
        const pct = min === null ? 0 : Math.min(100, Math.round(min / Math.max(1, target) * 100));
        const tone = min === null ? 'none' : met ? 'good' : 'bad';
        return `<div class="sla-meter">
            <div class="sla-meter-top"><span>${label}</span>
                <b class="sla-t-${tone}">${min === null ? 'No record' : dur(min)}</b><small>/ ${dur(target)}</small>
                <i class="fa-solid ${met ? 'fa-circle-check sla-t-good' : 'fa-circle-xmark sla-t-bad'}"></i></div>
            <span class="sla-bar sla-t-${tone}"><span style="width:${pct}%"></span></span>
        </div>`;
    }
    function stars(n) {
        if (!n) return '<small class="text-muted">Not rated</small>';
        let o = '';
        for (let i = 1; i <= 5; i++) o += `<i class="${i <= n ? 'fa-solid' : 'fa-regular'} fa-star"></i>`;
        return `<span class="sla-stars sm">${o}</span>`;
    }
    function timeline(logs) {
        if (!logs || !logs.length) return '<div class="text-muted small p-2">No status changes recorded.</div>';
        return `<ol class="sla-tl">${logs.map(l => `
            <li class="${l.to === 'pending' ? 'is-pause' : l.to === 'resolved' ? 'is-done' : ''}">
                <span class="sla-tl-dot"></span>
                <div class="sla-tl-main"><span class="sla-tl-from">${esc(cap(l.from || 'new'))}</span>
                    <i class="fa-solid fa-arrow-right-long"></i><b>${esc(cap(l.to))}</b></div>
                <span class="sla-tl-when">${esc(fmtDate(l.when))}</span>
                <span class="sla-tl-spent" title="Business time since the previous step">${dur(l.minutes)}</span>
            </li>`).join('')}</ol>`;
    }
    function render() {
        const q = search.value.trim().toLowerCase();
        const shown = q ? list.filter(t => [t.number, t.subject, t.details, t.issue, t.priority].join(' ').toLowerCase().includes(q)) : list;
        if (!shown.length) {
            body.innerHTML = `<div class="sla-empty"><i class="fa-regular fa-folder-open"></i><b>${list.length ? 'No tickets match your search.' : 'No tickets.'}</b></div>`;
            return;
        }
        body.innerHTML = shown.map(t => `
            <article class="sla-tk${t.met ? ' is-met' : ' is-failed'}" style="--p:${cfg.colors[t.priority] || '#94a3b8'}">
                <button type="button" class="sla-tk-head" data-sla-open="${t.id}" aria-expanded="false">
                    <span class="sla-tk-no">${esc(t.number)}</span>
                    <span class="sla-pill"><span></span>${esc(cap(t.priority))}</span>
                    <span class="sla-tk-subj text-truncate"><b>${esc(t.subject)}</b>${t.details ? ' · ' + esc(t.details) : ''}</span>
                    <span class="ms-auto d-flex align-items-center gap-2 flex-none">
                        ${stars(t.rating)}
                        <span class="sla-badge ${t.met ? 'is-met' : 'is-failed'}">${t.met ? 'Met' : 'Failed'}</span>
                        <i class="fa-solid fa-chevron-down sla-tk-caret"></i>
                    </span>
                </button>
                <div class="sla-tk-sum">
                    ${meter('Response', t.response_min, t.target_response, t.response_met)}
                    ${meter('Resolution', t.resolution_min, t.target_resolution, t.resolution_met)}
                    <div class="sla-tk-when"><i class="fa-regular fa-clock me-1"></i>${esc(fmtDate(t.created))}</div>
                </div>
                <div class="sla-tk-more" hidden>
                    ${t.issue ? `<p class="sla-tk-issue">${esc(t.issue)}</p>` : ''}
                    ${timeline(t.logs)}
                    <a class="btn btn-sm btn-outline-primary mt-2" href="?page=ticket/view_ticket&ticket_id=${t.id}" target="_blank" rel="noopener"><i class="fa-solid fa-arrow-up-right-from-square me-1"></i>Open ticket</a>
                </div>
            </article>`).join('');
    }

    document.addEventListener('click', e => {
        const b = e.target.closest('[data-sla-detail]');
        if (!b) return;
        const id = ++seq;
        const met = b.dataset.type === 'met';
        $('slaDetailTitle').innerHTML = `<i class="fa-solid ${met ? 'fa-circle-check' : 'fa-circle-xmark'} me-2"></i>${esc(b.dataset.name)} · ${met ? 'Met SLA' : 'Failed SLA'}`;
        search.value = '';
        list = [];
        body.innerHTML = '<div class="sla-loading"><span class="spinner-border spinner-border-sm me-2"></span>Loading tickets…</div>';
        modal.show();
        fetch(`?ajax=sla_ticket_logs&admin=${encodeURIComponent(b.dataset.admin)}&type=${b.dataset.type}&start=${cfg.start}&end=${cfg.end}`,
              { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(r => r.json())
            .then(d => {
                if (id !== seq) return;
                if (!d.success) throw new Error(d.message || 'Could not load tickets.');
                list = d.tickets || [];
                $('slaDetailSub').textContent = `${list.length} ticket${list.length === 1 ? '' : 's'} · ${$('slaRangeLabel').textContent}`;
                render();
            })
            .catch(err => { if (id === seq) body.innerHTML = `<div class="sla-empty text-danger"><i class="fa-solid fa-triangle-exclamation"></i><b>${esc(err.message)}</b></div>`; });
    });
    search.addEventListener('input', render);
    body.addEventListener('click', e => {
        const h = e.target.closest('[data-sla-open]');
        if (!h) return;
        const card = h.closest('.sla-tk');
        const more = card.querySelector('.sla-tk-more');
        more.hidden = !more.hidden;
        card.classList.toggle('is-open', !more.hidden);
        h.setAttribute('aria-expanded', String(!more.hidden));
    });
    modalEl.addEventListener('shown.bs.modal', () => search.focus({ preventScroll: true }));
})();
