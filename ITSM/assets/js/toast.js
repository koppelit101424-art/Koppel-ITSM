/*
 * ============================================================================
 *  TOAST NOTIFICATIONS
 * ============================================================================
 *  ANO ITO : Maliit na notification sa kanang-ibaba ng screen. Hanggang 3
 *            ang sabay na nakikita (nasa itaas ang pinakabago). Bawat isa ay
 *            may sariling 5 segundong timer na makikita sa progress bar sa
 *            ilalim, kaya hindi sila sabay-sabay nawawala. May X para isara.
 *            Humihinto ang timer habang naka-hover ang mouse.
 *
 *  GAMIT   : showToast('Item added successfully!');             // success
 *            showToast('Serial number already exists', 'danger');
 *            showToast('Saved!', 'success', { persist: true });
 *              -> persist: lalabas pa rin sa susunod na page kapag nag-reload
 *                 / lumipat ng page bago ito nawala (hal. alert() bago
 *                 location.reload()).
 *            Mga type: success | danger | warning | info
 *            Kapag may kaparehong toast na nakabukas, papalitan iyon (walang
 *            dobleng toast ng iisang mensahe).
 *
 *  DATA    : Kusa ring ginagawang toast ang:
 *              1. ?msg=<text>&msg_type=<type> sa URL (galing sa redirect
 *                 pagkatapos mag-save). Binubura ito sa URL pagkatapos para
 *                 hindi lumabas ulit kapag ni-refresh.
 *              2. Mga <div class="alert ..."> sa page na nakikita pagbukas
 *                 (hindi kasama ang nasa loob ng modal, ang naka-d-none, at
 *                 ang may data-no-toast).
 *
 *  OUTPUT  : Walang return. Naglalagay ng toast sa #itsmToastStack.
 *  STYLE   : assets/css/toast.css
 * ============================================================================
 */
(function () {
    const MAX_TOASTS = 3;      // ilan ang sabay na nakikita
    const DURATION   = 5000;   // ilang millisecond bago mawala

    const ICONS = {
        success: 'fa-circle-check',
        danger:  'fa-circle-xmark',
        warning: 'fa-triangle-exclamation',
        info:    'fa-circle-info'
    };

    // Lalagyan ng mga toast (ginagawa lang kapag kailangan)
    function stack() {
        let el = document.getElementById('itsmToastStack');
        if (!el) {
            el = document.createElement('div');
            el.id = 'itsmToastStack';
            el.setAttribute('aria-live', 'polite');
            document.body.appendChild(el);
        }
        return el;
    }

    // Tanggalin ang toast na may fade-out animation
    // Mga "persist" na toast: naka-save sa sessionStorage hanggang mawala
    const STORE_KEY = 'itsmPendingToasts';
    const STORE_TTL = 6000;     // ms: gaano katagal pwedeng lumabas sa susunod na page

    function readStore() {
        try { return JSON.parse(sessionStorage.getItem(STORE_KEY) || '[]'); } catch (_) { return []; }
    }
    function writeStore(list) {
        try { sessionStorage.setItem(STORE_KEY, JSON.stringify(list)); } catch (_) {}
    }
    function forget(id) {
        if (id) writeStore(readStore().filter(t => t.id !== id));
    }

    function dismiss(toast) {
        if (toast.dataset.closing) return;
        toast.dataset.closing = '1';
        forget(toast.dataset.persistId);
        clearInterval(toast._timer);
        toast.classList.add('itsm-toast-hide');
        setTimeout(() => toast.remove(), 300);
    }

    /*
     * ------------------------------------------------------------------------
     *  showToast()
     * ------------------------------------------------------------------------
     *  DATA   : message - text na ipapakita (laging text, hindi HTML)
     *           type    - success | danger | warning | info (default success)
     *           opts    - { persist: true } (tingnan sa itaas)
     *  OUTPUT : ang ginawang toast element (null kapag wala pang <body>)
     * ------------------------------------------------------------------------
     */
    function showToast(message, type, opts) {
        type = ICONS[type] ? type : 'success';
        message = String(message == null ? '' : message);
        opts = opts || {};

        let persistId = opts._persistId || '';
        if (opts.persist && !persistId) {
            persistId = Date.now().toString(36) + Math.random().toString(36).slice(2, 7);
            writeStore(readStore().concat({ id: persistId, message, type, t: Date.now() }));
        }

        // Wala pang <body> (tinawag sa <head>): ipakita pagkabuo ng page
        if (!document.body) {
            document.addEventListener('DOMContentLoaded', () => showToast(message, type, Object.assign({}, opts, { persist: false, _persistId: persistId })));
            return null;
        }

        const box = stack();

        // Parehong mensahe na nakabukas: palitan (walang doble)
        box.querySelectorAll('.itsm-toast:not([data-closing])').forEach(t => {
            if (t.dataset.type === type && t.dataset.message === message) dismiss(t);
        });

        // Hanggang 3 lang: alisin ang pinakaluma
        const open = box.querySelectorAll('.itsm-toast:not([data-closing])');
        if (open.length >= MAX_TOASTS) dismiss(open[open.length - 1]);

        const toast = document.createElement('div');
        toast.className = 'itsm-toast itsm-toast-' + type;
        toast.dataset.type = type;
        toast.dataset.message = message;
        if (persistId) toast.dataset.persistId = persistId;
        toast.setAttribute('role', type === 'danger' ? 'alert' : 'status');

        const icon = document.createElement('i');
        icon.className = 'fa-solid ' + ICONS[type] + ' itsm-toast-icon';

        const text = document.createElement('div');
        text.className = 'itsm-toast-text';
        text.textContent = message;

        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'btn-close itsm-toast-close';
        close.setAttribute('aria-label', 'Close');
        close.addEventListener('click', () => dismiss(toast));

        const bar = document.createElement('div');
        bar.className = 'itsm-toast-bar';

        toast.append(icon, text, close, bar);
        box.prepend(toast); // pinakabago sa itaas

        // Sariling timer ng toast na ito; humihinto habang naka-hover
        let remaining = DURATION;
        let last = Date.now();
        let paused = false;
        toast.addEventListener('mouseenter', () => { paused = true; });
        toast.addEventListener('mouseleave', () => { paused = false; last = Date.now(); });

        toast._timer = setInterval(() => {
            const now = Date.now();
            if (!paused) remaining -= now - last;
            last = now;
            bar.style.width = Math.max(0, remaining / DURATION * 100) + '%';
            if (remaining <= 0) dismiss(toast);
        }, 50);

        return toast;
    }

    window.showToast = showToast;

    /* ---------- STAGING: dummy email (shared/helpers/mailer.php) ----------
       Sa staging, walang totoong email. Ipinapakita bilang toast:
         AJAX (fetch / jQuery) -> header X-ITSM-Dummy-Mail
         ibang page            -> itsmDummyMail([...]) mula sa index.php (session)
       Isang beses lang bawat email (id sa sessionStorage). */
    let seenMail;
    try { seenMail = new Set(JSON.parse(sessionStorage.getItem('itsmDummySeen') || '[]')); } catch (_) { seenMail = new Set(); }
    function dummyMail(list) {
        (list || []).forEach(m => {
            if (!m || !m.id || seenMail.has(m.id)) return;
            seenMail.add(m.id);
            showToast('Staging: dummy email only, nothing was sent. To: ' + (m.to || '—') + (m.subject ? ' · ' + m.subject : ''), 'info');
        });
        try { sessionStorage.setItem('itsmDummySeen', JSON.stringify([...seenMail].slice(-50))); } catch (_) { /* private mode */ }
    }
    window.itsmDummyMail = dummyMail;
    const readMailHeader = v => { if (v) { try { dummyMail(JSON.parse(decodeURIComponent(v))); } catch (_) { /* sira */ } } };
    if (window.fetch && !window.fetch._itsmMail) {
        const f0 = window.fetch;
        window.fetch = function () {
            return f0.apply(this, arguments).then(r => { try { readMailHeader(r.headers.get('X-ITSM-Dummy-Mail')); } catch (_) { /* opaque */ } return r; });
        };
        window.fetch._itsmMail = true;
    }
    if (window.XMLHttpRequest && !XMLHttpRequest.prototype._itsmMail) {
        const s0 = XMLHttpRequest.prototype.send;
        XMLHttpRequest.prototype.send = function () {
            this.addEventListener('load', () => { try { readMailHeader(this.getResponseHeader('X-ITSM-Dummy-Mail')); } catch (_) { /* wala */ } });
            return s0.apply(this, arguments);
        };
        XMLHttpRequest.prototype._itsmMail = true;
    }

    // Mga mensaheng galing sa server: ?msg= at mga .alert sa page
    // (pagka-load, at pagkalipat ng page nang walang reload: assets/js/page_nav.js)
    function fromServer(e) {
        // Mga "persist" na toast mula sa nakaraang page (kung bago pa).
        // Pagka-load lang; sa lipat nang walang reload, nakikita pa ang toast.
        if (!e || e.type === 'DOMContentLoaded') {
            const fresh = readStore().filter(t => Date.now() - t.t < STORE_TTL);
            writeStore(fresh);
            fresh.forEach(t => showToast(t.message, t.type, { _persistId: t.id }));
        }

        const params = new URLSearchParams(location.search);
        const msg = params.get('msg');

        if (msg) {
            showToast(msg, params.get('msg_type') || 'success');
            params.delete('msg');
            params.delete('msg_type');
            const q = params.toString();
            history.replaceState(history.state, '', location.pathname + (q ? '?' + q : '') + location.hash);
        }

        document.querySelectorAll('.alert').forEach(el => {
            if (el.closest('.modal') || el.closest('[data-no-toast]') || el.hasAttribute('data-no-toast')) return;
            if (el.classList.contains('d-none') || el.offsetParent === null) return;
            const text = el.textContent.replace(/\s+/g, ' ').replace(/^\s*×\s*|\s*×\s*$/g, '').trim();
            if (!text) return;
            const type = ['success', 'danger', 'warning', 'info'].find(t => el.classList.contains('alert-' + t)) || 'info';
            el.remove();
            showToast(text, type);
        });
    }
    document.addEventListener('DOMContentLoaded', fromServer);
    document.addEventListener('itsm:navload', fromServer);
})();
