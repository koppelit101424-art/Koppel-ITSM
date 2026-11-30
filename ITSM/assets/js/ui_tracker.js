/*
 * ============================================================================
 *  UI TRACKER  (bawat galaw ng user -> Logs)
 * ============================================================================
 *  ANO ITO : Itinatala ang lahat ng ginagawa ng user sa screen:
 *              - click ng button / link / menu / tab / checkbox na button
 *              - input field: KAPAG TAPOS nang mag-edit (change / blur),
 *                hindi bawat pindot ng key; may dati -> bagong value
 *              - dropdown (select), checkbox, radio, file
 *              - search box (pagkatapos tumigil mag-type) at mga filter
 *              - pag-submit ng form at mga validation error (HTML5 at
 *                .is-invalid + .invalid-feedback na mensahe)
 *              - mga mensaheng lumalabas (toast) at pagbukas ng pop-up
 *            Ipinapadala nang naka-batch: ~2s pagkatapos ng unang galaw
 *            (walang request kapag walang ginagawa), o pag-alis sa page.
 *
 *            HINDI ipinapadala ang laman ng password / sikretong field
 *            (type=password, o pangalan na may pass, token, secret, ...).
 *
 *  GAMIT   : <script src="../assets/js/ui_tracker.js" defer></script>
 *            (admin/index.php at user/index.php; naka-login lang)
 *            Huwag itala ang isang bahagi: data-no-track sa element / lalagyan.
 *
 *  DATA    : POST index.php?ajax=ui_log  (shared/logs/ui_log.php)
 *  OUTPUT  : Wala sa screen; mga row sa Logs.
 * ============================================================================
 */
(function () {
    if (window.__itsmUiTracker) return;
    window.__itsmUiTracker = true;

    const SECRET = /pass|pwd|token|secret|otp|csrf|api_?key|hash|salt/i;
    const queue = [];
    const params = new URLSearchParams(location.search);
    const pageKey = params.get('page') || '';

    const clean = (v, n) => String(v == null ? '' : v).replace(/\s+/g, ' ').trim().slice(0, n || 200);
    /* "inventory/credentials" -> "Inventory › Credentials" */
    function pageName() {
        const parts = (pageKey || 'dashboard').split('/').filter(p => !['includes', 'crud'].includes(p));
        return parts.map(p => p.charAt(0).toUpperCase() + p.slice(1).replace(/_/g, ' ')).join(' › ');
    }
    const ignored = el => !el || !el.closest || !!el.closest('[data-no-track], #logFloat, #logConsole');

    /* Pangalan ng isang button / link: aria-label, title, text, value */
    function labelOf(el) {
        let t = el.getAttribute('aria-label') || '';
        if (!t) {
            const c = el.cloneNode(true);
            c.querySelectorAll('.visually-hidden, .spinner-border, .badge, .perm-lock-ico-sm').forEach(x => x.remove());
            t = c.textContent;
        }
        t = clean(t, 80) || el.getAttribute('title') || el.getAttribute('data-bs-original-title') || el.value || el.id || '';
        if (!clean(t)) {
            const i = el.querySelector('i.bi');
            if (i) t = (i.className.match(/bi-([\w-]+)/) || [])[1] || '';
            if (t) t = t.replace(/-/g, ' ') + ' icon';
        }
        return clean(t, 80);
    }
    /* Pangalan ng field: <label for>, nakapalibot na label, aria-label, placeholder, name */
    function fieldOf(el) {
        let t = '';
        if (el.id) {
            const l = document.querySelector('label[for="' + CSS.escape(el.id) + '"]');
            if (l) t = l.textContent;
        }
        if (!clean(t)) { const l = el.closest('label'); if (l) t = l.textContent; }
        t = clean(t, 80).replace(/\s*\*\s*$/, '') || el.getAttribute('aria-label') || el.getAttribute('placeholder') || el.name || el.id || el.type || '';
        return clean(t, 80);
    }
    /* Saan: pamagat ng pop-up, o pangalan ng form / card */
    function ctxOf(el) {
        const m = el.closest('.modal');
        if (m) { const h = m.querySelector('.modal-title'); if (h) return 'pop-up "' + clean(h.textContent, 60) + '"'; }
        const dd = el.closest('.dropdown-menu');
        if (dd) { const tg = dd.parentElement && dd.parentElement.querySelector('[data-bs-toggle="dropdown"]'); if (tg && labelOf(tg)) return 'menu "' + labelOf(tg) + '"'; }
        const f = el.closest('form');
        if (f && (f.getAttribute('aria-label') || f.id)) return 'form "' + clean(f.getAttribute('aria-label') || f.id, 60) + '"';
        const card = el.closest('.card');
        if (card) { const h = card.querySelector('.card-header h5, .card-header h4, .card-title'); if (h) return 'section "' + clean(h.textContent, 60) + '"'; }
        return '';
    }
    const isSecret = el => el && (el.type === 'password' || SECRET.test((el.name || '') + ' ' + (el.id || '') + ' ' + (el.autocomplete || '')));

    function push(ev) {
        ev.page = pageName();
        ev.key = pageKey;
        ev.url = location.pathname + location.search;
        ev.at = new Date().toTimeString().slice(0, 8);
        queue.push(ev);
        if (queue.length >= 25) flush();
        else if (!flushTimer) flushTimer = setTimeout(flush, 2000);   // isang padala para sa sunod-sunod na galaw
    }
    let flushTimer = null;
    function flush(useBeacon) {
        clearTimeout(flushTimer); flushTimer = null;
        if (!queue.length) return;
        const batch = queue.splice(0, 50);
        const body = new URLSearchParams({ events: JSON.stringify(batch) });
        if (useBeacon && navigator.sendBeacon) { navigator.sendBeacon('index.php?ajax=ui_log', body); return; }
        // XHR (hindi fetch) para hindi gumalaw ang loading bar ng net_status.js
        try {
            const x = new XMLHttpRequest();
            x.open('POST', 'index.php?ajax=ui_log', true);
            x.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
            x.send(body.toString());
        } catch (e) { /* walang magagawa */ }
    }
    // Walang timer kapag walang galaw: nagpapadala lang ~2s pagkatapos ng unang galaw
    window.addEventListener('pagehide', () => flush(true));
    document.addEventListener('visibilitychange', () => { if (document.hidden) flush(true); });

    /* ---------- CLICK ---------- */
    const CLICKABLE = 'button, a[href], a[role], [role="button"], [role="menuitem"], [role="tab"], [role="checkbox"], [role="option"], .dropdown-item, summary, [data-bs-toggle], input[type="button"], input[type="submit"], input[type="reset"]';
    document.addEventListener('click', e => {
        const el = e.target.closest && e.target.closest(CLICKABLE);
        if (!el || ignored(el)) return;
        const tag = el.tagName;
        const kind = el.classList.contains('dropdown-item') || el.getAttribute('role') === 'menuitem' ? 'menu item'
                   : el.getAttribute('role') === 'tab' || el.classList.contains('nav-link') ? 'tab'
                   : el.getAttribute('role') === 'checkbox' ? 'checkbox'
                   : el.getAttribute('role') === 'option' ? 'option'
                   : tag === 'A' ? 'link' : 'button';
        let label = labelOf(el);
        if (el.getAttribute('role') === 'checkbox' && el.getAttribute('aria-checked')) label += ' (was ' + el.getAttribute('aria-checked') + ')';
        if (el.classList.contains('perm-locked') || el.getAttribute('aria-disabled') === 'true') label += ' — blocked (no permission)';
        push({ t: 'click', kind, label, ctx: ctxOf(el) });
    }, true);
    // Double-click (hal. sa row ng table)
    document.addEventListener('dblclick', e => {
        const row = e.target.closest && e.target.closest('tr');
        if (!row || ignored(row) || !row.closest('tbody')) return;
        // Walang sikreto: alisin ang password / token na nakalabas sa row
        const c = row.cloneNode(true);
        c.querySelectorAll('[class*="pw"], [class*="pass"], [class*="secret"], [class*="token"], [data-v="password"], input[type="password"]').forEach(x => x.remove());
        push({ t: 'click', kind: 'table row (double-click)', label: clean(c.textContent, 100), ctx: ctxOf(row) });
    }, true);

    /* ---------- INPUT: tandaan ang dati, itala kapag tapos (change) ---------- */
    const before = new WeakMap();
    const valOf = el => el.tagName === 'SELECT'
        ? [...el.selectedOptions].map(o => clean(o.textContent, 80)).join(', ')
        : el.type === 'checkbox' || el.type === 'radio' ? (el.checked ? 'on' : 'off') : el.value;
    document.addEventListener('focusin', e => {
        const el = e.target;
        if (el.matches && el.matches('input, textarea, select') && !before.has(el)) before.set(el, valOf(el));
    }, true);
    document.addEventListener('change', e => {
        const el = e.target;
        if (!el.matches || !el.matches('input, textarea, select') || ignored(el)) return;
        const type = (el.type || '').toLowerCase();
        if (type === 'search' || el.closest('.dataTables_filter')) return;          // search: sariling tala
        const field = fieldOf(el);
        const ctx = ctxOf(el);
        const secret = isSecret(el);
        const name = el.name || el.id || '';
        if (el.tagName === 'SELECT') {
            const from = before.has(el) ? before.get(el) : '';
            push({ t: 'select', field, name, from, to: valOf(el), ctx });
        } else if (type === 'checkbox') {
            push({ t: 'check', field, name, to: el.checked ? 'on' : 'off', ctx });
        } else if (type === 'radio') {
            if (el.checked) push({ t: 'radio', field: (el.name ? fieldOf(el) : field), name, to: fieldOf(el) || el.value, ctx });
        } else if (type === 'file') {
            push({ t: 'file', field, name, to: [...(el.files || [])].map(f => f.name + ' (' + Math.round(f.size / 1024) + ' KB)').join(', '), ctx });
        } else {
            const from = before.has(el) ? before.get(el) : '';
            const to = el.value;
            if (from === to) return;
            push({ t: 'input', field, name, from: secret ? (from ? '(hidden)' : '') : clean(from, 300), to: secret ? (to ? '(hidden)' : '') : clean(to, 300), ctx });
        }
        before.set(el, valOf(el));
    }, true);

    /* ---------- SEARCH: pagkatapos tumigil mag-type (1.2s) o Enter ---------- */
    const searchTimers = new WeakMap();
    const lastSearch = new WeakMap();
    function logSearch(el) {
        const v = clean(el.value, 200);
        if (lastSearch.get(el) === v) return;
        lastSearch.set(el, v);
        push({ t: 'search', field: fieldOf(el) || 'search', to: v, ctx: ctxOf(el) });
    }
    document.addEventListener('input', e => {
        const el = e.target;
        if (!el.matches || ignored(el) || !(el.type === 'search' || el.closest('.dataTables_filter'))) return;
        clearTimeout(searchTimers.get(el));
        searchTimers.set(el, setTimeout(() => logSearch(el), 1200));
    }, true);
    document.addEventListener('keydown', e => {
        const el = e.target;
        if (e.key === 'Enter' && el.matches && (el.type === 'search' || (el.closest && el.closest('.dataTables_filter')))) { clearTimeout(searchTimers.get(el)); logSearch(el); }
    }, true);

    /* ---------- FORM SUBMIT + VALIDATION ---------- */
    document.addEventListener('submit', e => {
        const f = e.target;
        if (ignored(f)) return;
        const title = (f.closest('.modal') && f.closest('.modal').querySelector('.modal-title')) || f.querySelector('h5, h4, legend');
        push({ t: 'submit', label: clean(f.getAttribute('aria-label') || (title && title.textContent) || f.id || f.getAttribute('action') || 'form', 80), ctx: ctxOf(f) });
    }, true);
    // HTML5: required, pattern, atbp.
    document.addEventListener('invalid', e => {
        const el = e.target;
        if (ignored(el)) return;
        push({ t: 'validation', field: fieldOf(el), to: clean(el.validationMessage, 200), ctx: ctxOf(el) });
    }, true);
    // Bootstrap: .is-invalid + .invalid-feedback (galing sa JS / server)
    const seenInvalid = new WeakMap();
    function checkInvalid(el) {
        if (!el.classList || !el.classList.contains('is-invalid') || ignored(el)) return;
        setTimeout(() => {
            let fb = el.parentElement && el.parentElement.querySelector('.invalid-feedback');
            if (!fb && el.closest('.input-group')) fb = el.closest('.input-group').parentElement.querySelector('.invalid-feedback');
            const msg = clean(fb ? fb.textContent : '', 200) || 'invalid value';
            if (seenInvalid.get(el) === msg) return;
            seenInvalid.set(el, msg);
            push({ t: 'validation', field: fieldOf(el), to: msg, ctx: ctxOf(el) });
        }, 50);
    }
    new MutationObserver(list => {
        for (const m of list) {
            if (m.type === 'attributes') {
                if (m.target.classList.contains('is-invalid')) checkInvalid(m.target);
                else seenInvalid.delete(m.target);
            }
        }
    }).observe(document.documentElement, { subtree: true, attributes: true, attributeFilter: ['class'] });

    /* ---------- MGA MENSAHE (toast) ---------- */
    function wrapToast() {
        if (typeof window.showToast !== 'function' || window.showToast.__tracked) return;
        const orig = window.showToast;
        const wrapped = function (msg, type) {
            try { push({ t: 'message', to: clean(typeof msg === 'string' ? msg : (msg && msg.textContent) || '', 300), level: type || 'success' }); } catch (e) { /* */ }
            return orig.apply(this, arguments);
        };
        wrapped.__tracked = true;
        window.showToast = wrapped;
    }
    wrapToast();
    document.addEventListener('DOMContentLoaded', wrapToast);

    /* ---------- POP-UP NA BINUKSAN ---------- */
    document.addEventListener('shown.bs.modal', e => {
        if (ignored(e.target)) return;
        const h = e.target.querySelector('.modal-title');
        push({ t: 'open', label: clean(h ? h.textContent : e.target.id, 80) });
    });
})();
