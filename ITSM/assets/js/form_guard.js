/*
 * ============================================================================
 *  FORM GUARD  (walang dobleng submit + loading + toast ng resulta)
 * ============================================================================
 *  ANO ITO : Pang-lahat na harang para hindi madoble ang pag-save ng data:
 *
 *            1. FORM SUBMIT (normal na <form method="post">)
 *               - Pagka-submit: naka-disable ang mga Save/Submit button at
 *                 may spinner ang pinindot; hindi na tatanggap ng ikalawang
 *                 submit hanggang sumagot ang server.
 *               - Kapag walang koneksyon: hindi ise-submit (toast).
 *               - Kapag hindi sumagot ang server sa loob ng 45s: bubuksan
 *                 ulit ang button para makasubok ulit (toast).
 *               - Pagbalik sa page gamit ang Back: bukas ulit ang button.
 *
 *            2. AJAX (fetch at jQuery $.ajax / $.post) na HINDI GET
 *               - Ang button na kakapindot lang ay naka-disable + spinner
 *                 habang naghihintay; bukas ulit pagkatapos (pumalya man o
 *                 hindi). Kapag ok, may maikling cooldown bago mabuksan.
 *               - Ang EKSAKTONG parehong request na sabay na ipinadala
 *                 (hal. double-click) ay iisang beses lang ipinapadala sa
 *                 server; pareho ang sagot na nakukuha ng dalawa.
 *               - Kapag palya ang network: toast + itsmNet.check().
 *               - Ang GET (hal. auto-refresh kada 2s) ay hindi ginagalaw.
 *
 *            3. LOADING: manipis na guhit sa itaas habang may hinihintay,
 *               at "Still working..." kapag lampas 4s (mabagal na internet).
 *
 *            4. alert() -> toast. Ang mga lumang alert('Saved!') /
 *               alert('Update failed') ay lumalabas na bilang toast
 *               (success / danger / info ayon sa mensahe).
 *
 *  GAMIT   : <script src="../assets/js/form_guard.js"></script>
 *            (sa <head>, PAGKATAPOS ng toast.js at net_status.js)
 *
 *            Pang-iwas sa guard:   <form data-no-guard>  /  <button data-no-guard>
 *            Manual na loading:    itsmLoading.begin();  itsmLoading.end();
 *            Manual na busy:       itsmBusy(button, true / false);
 *
 *  DATA    : Mga submit / click event ng page, window.fetch,
 *            XMLHttpRequest (gamit ng jQuery), window.itsmNet (net_status.js)
 *
 *  OUTPUT  : Walang return. Binabago lang ang estado ng mga button, ang
 *            loading bar, at nagpapakita ng toast.
 * ============================================================================
 */
(function () {
    const LOCK_TIMEOUT = 45000;   // max na hintay sa normal na form submit
    const COOLDOWN     = 1000;    // hintay bago mabuksan ulit ang button pagka-OK
    const CLICK_WINDOW = 1500;    // ang click na ito kalapit ng request = siya ang nag-request
    const BAR_DELAY    = 250;     // huwag ipakita ang loading bar sa napakabilis na request
    const SLOW_AFTER   = 4000;    // "Still working..." pagkalipas nito

    const toast = (msg, type, opts) => window.showToast && window.showToast(msg, type, opts);
    const online = () => !window.itsmNet || window.itsmNet.isOnline();

    // =====================================================================
    //  LOADING BAR + "Still working..."
    // =====================================================================
    let pending = 0, barTimer = null, slowTimer = null, loaderEl = null, slowEl = null;

    function loaderEls() {
        if (!loaderEl && document.body) {
            loaderEl = document.createElement('div');
            loaderEl.id = 'itsmLoader';
            loaderEl.setAttribute('aria-hidden', 'true');

            slowEl = document.createElement('div');
            slowEl.id = 'itsmSlowNote';
            slowEl.setAttribute('role', 'status');
            slowEl.innerHTML = '<span class="spinner-border"></span><span>Still working… please wait</span>';

            document.body.append(loaderEl, slowEl);
        }
        return !!loaderEl;
    }

    function begin() {
        pending++;
        if (pending !== 1) return;
        barTimer  = setTimeout(() => loaderEls() && loaderEl.classList.add('show'), BAR_DELAY);
        slowTimer = setTimeout(() => loaderEls() && slowEl.classList.add('show'), SLOW_AFTER);
    }

    function end() {
        pending = Math.max(0, pending - 1);
        if (pending) return;
        clearTimeout(barTimer);
        clearTimeout(slowTimer);
        if (loaderEl) { loaderEl.classList.remove('show'); slowEl.classList.remove('show'); }
    }

    window.itsmLoading = { begin, end };

    // =====================================================================
    //  BUSY NA BUTTON
    // =====================================================================
    /*
     * ---------------------------------------------------------------------
     *  itsmBusy()
     * ---------------------------------------------------------------------
     *  DATA   : el - button / input / a;  on - true = busy, false = balik
     *  OUTPUT : true kapag binago (false kapag naka-disable na dati pa,
     *           kaya hindi natin ito gagalawin pagbalik)
     * ---------------------------------------------------------------------
     */
    function setBusy(el, on) {
        if (!el) return false;
        if (on) {
            if (el.dataset.itsmBusy || el.disabled) return false;
            el.dataset.itsmBusy = '1';
            el.classList.add('itsm-busy');
            el.setAttribute('aria-busy', 'true');
            if ('disabled' in el && el.tagName !== 'A') el.disabled = true;
            else el.setAttribute('aria-disabled', 'true');
            return true;
        }
        if (!el.dataset.itsmBusy) return false;
        delete el.dataset.itsmBusy;
        el.classList.remove('itsm-busy');
        el.removeAttribute('aria-busy');
        if ('disabled' in el && el.tagName !== 'A') el.disabled = false;
        else el.removeAttribute('aria-disabled');
        return true;
    }
    window.itsmBusy = setBusy;

    // Huling pinindot na button (para malaman kung sino ang nag-request)
    let lastClick = { el: null, t: 0 };
    document.addEventListener('click', e => {
        const el = e.target.closest && e.target.closest('button, input[type="submit"], input[type="button"], a.btn, .dropdown-item, [role="button"]');
        if (!el || el.closest('[data-no-guard]')) return;
        lastClick = { el, t: Date.now() };
    }, true);

    function takeTrigger() {
        const { el, t } = lastClick;
        if (!el || Date.now() - t > CLICK_WINDOW || !el.isConnected) return null;
        // Mga link sa context menu / dropdown: hindi gagawing busy (nawawala rin agad)
        if (el.matches('.dropdown-item, .context-menu-item') || el.closest('.custom-menu')) return null;
        lastClick = { el: null, t: 0 };
        return el;
    }

    /*
     * Isang AJAX na hindi GET: loading bar + busy na button.
     * OUTPUT: function na tatawagin pagkatapos (ok = true kapag 2xx)
     */
    function trackRequest() {
        begin();
        const btn = takeTrigger();
        const mine = setBusy(btn, true);
        let done = false;
        return function finish(ok) {
            if (done) return;
            done = true;
            end();
            if (!mine) return;
            // OK: maikling cooldown para hindi agad maulit; palya: bukas agad
            if (ok) setTimeout(() => setBusy(btn, false), COOLDOWN);
            else setBusy(btn, false);
        };
    }

    // =====================================================================
    //  FETCH
    // =====================================================================
    const nativeFetch = window.fetch.bind(window);
    const inflight = new Map();   // susi ng request -> Promise<Response>

    function bodyKey(body) {
        if (body == null) return '';
        if (typeof body === 'string') return body;
        if (body instanceof URLSearchParams) return body.toString();
        if (typeof FormData !== 'undefined' && body instanceof FormData) {
            const parts = [];
            body.forEach((v, k) => parts.push(k + '=' + (typeof v === 'string' ? v : (v.name + ':' + v.size + ':' + v.lastModified))));
            return parts.join('&');
        }
        return null;              // Blob / ArrayBuffer / iba pa: hindi kinukumpara
    }

    window.fetch = function (input, init) {
        const method = String((init && init.method) || (input instanceof Request ? input.method : 'GET')).toUpperCase();
        if (method === 'GET' || method === 'HEAD') return nativeFetch(input, init);

        if (!online()) {
            toast('No internet connection. Your request was not sent — please wait until you are reconnected.', 'danger');
            return Promise.reject(new TypeError('No internet connection.'));
        }

        // Para malaman ng server na AJAX ito (JSON ang sagot kapag doble)
        if (!(input instanceof Request)) {
            const headers = new Headers((init && init.headers) || {});
            if (!headers.has('X-Requested-With')) headers.set('X-Requested-With', 'XMLHttpRequest');
            init = Object.assign({}, init, { headers });
        }

        // Sabay na eksaktong parehong request: iisang padala lang
        const url = input instanceof Request ? input.url : String(input);
        const b = bodyKey(init && init.body);
        const key = b === null ? null : method + ' ' + url + ' ' + b;
        if (key && inflight.has(key)) {
            return inflight.get(key).then(res => res.clone());
        }

        const finish = trackRequest();
        const base = nativeFetch(input, init);
        if (key) inflight.set(key, base);

        base.then(res => {
            finish(res.ok);
            if (res.status === 429) {
                res.clone().json().then(d => toast(d.message || 'Please wait a moment before trying again.', 'warning')).catch(() => {});
            } else if (res.status >= 500) {
                toast('Server error (' + res.status + '). Your changes may not have been saved. Please try again.', 'danger');
            }
        }, err => {
            finish(false);
            if (err && err.name === 'AbortError') return;
            toast('Could not reach the server. Your request was not completed — please check your connection and try again.', 'danger');
            window.itsmNet && window.itsmNet.check();
        }).finally(() => { if (key) inflight.delete(key); });

        // Bawat tumawag ay may sariling kopya ng sagot
        return base.then(res => res.clone());
    };

    // =====================================================================
    //  XMLHttpRequest (jQuery $.ajax / $.post)
    // =====================================================================
    const xo = XMLHttpRequest.prototype;
    const nativeOpen = xo.open;
    const nativeSend = xo.send;

    xo.open = function (method) {
        this._itsmMethod = String(method || 'GET').toUpperCase();
        return nativeOpen.apply(this, arguments);
    };

    xo.send = function () {
        const m = this._itsmMethod || 'GET';
        if (m !== 'GET' && m !== 'HEAD') {
            if (!online()) {
                toast('No internet connection. Your request was not sent — please wait until you are reconnected.', 'danger');
                // I-abort agad: tatakbo ang error handler ng page (hindi maiipit ang jQuery)
                const r = nativeSend.apply(this, arguments);
                try { this.abort(); } catch (_) {}
                return r;
            }
            const finish = trackRequest();
            this.addEventListener('loadend', () => {
                const ok = this.status >= 200 && this.status < 300;
                finish(ok);
                if (this.status === 0) {
                    window.itsmNet && window.itsmNet.check();
                } else if (this.status === 429) {
                    let msg = 'Please wait a moment before trying again.';
                    try { msg = JSON.parse(this.responseText).message || msg; } catch (_) {}
                    toast(msg, 'warning');
                } else if (this.status >= 500) {
                    toast('Server error (' + this.status + '). Your changes may not have been saved. Please try again.', 'danger');
                }
            });
        }
        return nativeSend.apply(this, arguments);
    };

    // =====================================================================
    //  BUTTON NA NAKA-DISABLE / NAGLO-LOAD: walang ginagawa ang click
    //  (pati data-bs-dismiss: hindi magsasara ng pop-up habang nagse-save)
    // =====================================================================
    function busyBlock(e) {
        const el = e.target.closest && e.target.closest('button, .btn, a, [role="button"], input[type="submit"], input[type="button"]');
        if (!el) return;
        const busy = el.disabled || el.getAttribute('aria-busy') === 'true'
                  || (el.getAttribute('aria-disabled') === 'true' && !el.classList.contains('perm-locked'))   // perm_gate.js ang bahala sa 🔒
                  || el.classList.contains('disabled');
        if (!busy) return;
        e.preventDefault();
        e.stopImmediatePropagation();
    }
    ['click', 'mousedown', 'mouseup', 'dblclick'].forEach(t => document.addEventListener(t, busyBlock, true));

    // =====================================================================
    //  NORMAL NA FORM SUBMIT
    // =====================================================================
    function submitButtons(form) {
        const list = Array.from(form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"], input[type="image"]'));
        if (form.id) {
            document.querySelectorAll('[form="' + CSS.escape(form.id) + '"]').forEach(el => {
                if (el.matches('button[type="submit"], button:not([type]), input[type="submit"]')) list.push(el);
            });
        }
        return list;
    }

    function unlockForm(form) {
        if (!form.dataset.itsmLocked) return;
        delete form.dataset.itsmLocked;
        clearTimeout(form._itsmTimer);
        submitButtons(form).forEach(btn => {
            if (btn.dataset.itsmLockDisabled) {
                delete btn.dataset.itsmLockDisabled;
                btn.disabled = false;
            }
            setBusy(btn, false);
        });
        end();
    }

    function lockForm(form, submitter) {
        const method = (submitter && submitter.getAttribute('formmethod')) || form.getAttribute('method') || 'get';
        const target = (submitter && submitter.getAttribute('formtarget')) || form.getAttribute('target') || '';
        const navigates = !target || target === '_self' || target === '_top' || target === '_parent';

        form.dataset.itsmLocked = '1';
        begin();

        // setTimeout 0: pagkatapos makuha ng browser ang laman ng form
        // (kasama ang name/value ng pinindot na button), saka i-disable
        setTimeout(() => {
            if (!form.dataset.itsmLocked) return;
            submitButtons(form).forEach(btn => {
                if (btn === submitter) { setBusy(btn, true); return; }
                if (!btn.disabled) { btn.dataset.itsmLockDisabled = '1'; btn.disabled = true; }
            });
            if (submitter && !submitButtons(form).includes(submitter)) setBusy(submitter, true);
        }, 0);

        // GET / bagong tab / download: maikling lock lang
        const short = method.toLowerCase() !== 'post' || !navigates;
        form._itsmTimer = setTimeout(() => {
            unlockForm(form);
            if (!short) toast('The server is taking too long to respond. Please check the page before trying again.', 'warning');
        }, short ? 1500 : LOCK_TIMEOUT);
    }

    // 1) CAPTURE: harangin ang doble / offline bago pa tumakbo ang ibang handler
    window.addEventListener('submit', e => {
        const form = e.target;
        if (!(form instanceof HTMLFormElement) || form.hasAttribute('data-no-guard')) return;

        if (form.dataset.itsmLocked) {
            e.preventDefault();
            e.stopImmediatePropagation();
            toast('Please wait — your request is still being submitted.', 'warning');
            return;
        }
        if (!online()) {
            e.preventDefault();
            e.stopImmediatePropagation();
            toast('No internet connection. Please wait until you are reconnected before submitting.', 'danger');
        }
    }, true);

    // 2) BUBBLE sa window (huling tatakbo): i-lock lang kung tuloy talaga
    //    ang submit (hindi pinigilan ng AJAX handler o ng confirm()).
    window.addEventListener('submit', e => {
        const form = e.target;
        if (!(form instanceof HTMLFormElement) || form.hasAttribute('data-no-guard')) return;
        if (e.defaultPrevented) return;
        lockForm(form, e.submitter || null);
    });

    // form.submit() mula sa JavaScript (walang submit event)
    const nativeSubmit = HTMLFormElement.prototype.submit;
    HTMLFormElement.prototype.submit = function () {
        if (!this.hasAttribute('data-no-guard')) {
            if (this.dataset.itsmLocked) {
                toast('Please wait — your request is still being submitted.', 'warning');
                return;
            }
            if (!online()) {
                toast('No internet connection. Please wait until you are reconnected before submitting.', 'danger');
                return;
            }
            lockForm(this, null);
        }
        return nativeSubmit.call(this);
    };

    // Bumalik gamit ang Back (bfcache): buksan ulit ang lahat
    window.addEventListener('pageshow', e => {
        if (!e.persisted) return;
        document.querySelectorAll('form[data-itsm-locked]').forEach(unlockForm);
        document.querySelectorAll('[data-itsm-busy]').forEach(el => setBusy(el, false));
        pending = 1; end();
    });

    // =====================================================================
    //  alert() -> TOAST
    // =====================================================================
    const nativeAlert = window.alert.bind(window);
    window.nativeAlert = nativeAlert;

    window.alert = function (message) {
        if (!window.showToast) return nativeAlert(message);
        const text = String(message == null ? '' : message).trim();
        if (!text) return;
        const lower = text.toLowerCase();
        let type = 'info';
        if (/(error|fail|invalid|unable|cannot|can't|not |denied|expired|required|missing|wrong|already exists|please (select|enter|fill|choose|provide))/.test(lower)) type = 'danger';
        else if (/(success|saved|updated|added|created|deleted|removed|submitted|sent|assigned|approved|completed|done)/.test(lower)) type = 'success';
        else if (/(warning|please|must|only)/.test(lower)) type = 'warning';
        // persist: lalabas pa rin kahit mag-reload / lumipat ng page agad pagkatapos
        window.showToast(text, type, { persist: true });
    };
})();
