/*
 * ============================================================================
 *  LOGIN / FORGOT / RESET PASSWORD - form
 * ============================================================================
 *  ANO ITO : 1. Show / Hide ng password, babala ng Caps Lock
 *            2. Walang dobleng submit
 *            3. Login (form[data-ajax]): AJAX ang bawat hakbang, kaya walang
 *               "Confirm Form Resubmission" kapag nag-refresh o nag-Back
 *            4. v3.00: Windows account ng PC, chine-check sa profile card
 *  GAMIT   : shared/auth/layout.php
 *  DATA    : [data-show], #auForm, form[data-ajax], #auSso
 *            login.php (header X-ITSM-Ajax: 1) -> { go: url } | { html: laman ng box }
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    'use strict';

    var box = document.querySelector('.au-box');
    var canAjax = !!(window.fetch && window.FormData && box);

    /* ---------- PASSWORD (Show / Hide, Caps Lock) ---------- */
    function bind(root) {
        root.querySelectorAll('[data-show]').forEach(function (b) {
            var i = document.getElementById(b.dataset.show), caps = document.getElementById(b.dataset.show + 'Caps');
            b.addEventListener('click', function () {
                var on = i.type === 'password';
                i.type = on ? 'text' : 'password';
                b.textContent = on ? 'Hide' : 'Show';
                b.setAttribute('aria-label', on ? 'Hide password' : 'Show password');
                b.setAttribute('aria-pressed', String(on));
                i.focus();
            });
            ['keydown', 'keyup'].forEach(function (t) {
                i.addEventListener(t, function (e) { if (e.getModifierState) caps.hidden = !e.getModifierState('CapsLock'); });
            });
            i.addEventListener('blur', function () { caps.hidden = true; });
        });
        var first = root.querySelector('.au-note.is-error') ? root.querySelector('#password, #code, #username')
                  : root.querySelector('[autofocus]') || root.querySelector('form:not([hidden]) input:not([type=hidden]):not([hidden])');
        if (first && first.offsetParent !== null) first.focus();
    }
    bind(document);

    /* ---------- BUSY ---------- */
    function busy(f, sub, on) {
        var btn = sub && sub.classList.contains('au-btn') ? sub : f.querySelector('.au-btn');
        if (on) {
            f.dataset.sending = '1';
            f.querySelectorAll('.au-pass input').forEach(function (i) { i.type = 'password'; });
            f.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
            if (btn) { btn.dataset.label = btn.textContent; btn.textContent = f.dataset.busy || btn.textContent; }
            if (sub && sub.classList.contains('au-acct')) sub.classList.add('is-checking');
            var card = box && box.querySelector('.au-sso-card, .au-me');     // profile card: checking animation
            if (card) card.classList.add('is-checking');
        } else {
            delete f.dataset.sending;
            f.querySelectorAll('button').forEach(function (b) { b.disabled = false; });
            if (btn && btn.dataset.label) btn.textContent = btn.dataset.label;
            box.querySelectorAll('.is-checking').forEach(function (c) { c.classList.remove('is-checking'); });
        }
    }

    /* Mensahe sa itaas kapag hindi maabot ang server */
    function oops(f) {
        var n = box.querySelector('#auNote');
        if (!n) { n = document.createElement('p'); n.id = 'auNote'; f.parentNode.insertBefore(n, f); }
        n.className = 'au-note is-error'; n.setAttribute('role', 'alert');
        n.textContent = 'Could not reach the server. Check your connection and try again.';
    }

    /* ---------- AJAX: isang hakbang ng login ---------- */
    function post(url, fd, fail) {
        fetch(url, { method: 'POST', body: fd, credentials: 'same-origin', cache: 'no-store', headers: { 'X-ITSM-Ajax': '1' } })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
            .then(function (d) {
                if (d && d.go) { location.replace(d.go); return; }              // tapos na: hindi na babalik sa login sa Back
                if (!d || typeof d.html !== 'string') throw new Error('bad reply');
                box.innerHTML = d.html;
                bind(box);
                window.scrollTo(0, 0);
            })
            .catch(fail);
    }

    if (canAjax) {
        var lastBtn = null;                                                  // para sa lumang browser na walang e.submitter
        document.addEventListener('click', function (e) { lastBtn = e.target.closest ? e.target.closest('button[type=submit]') : null; }, true);
        document.addEventListener('submit', function (e) {
            var f = e.target;
            if (!f.matches || !f.matches('form[data-ajax]')) return;
            e.preventDefault();
            if (f.dataset.sending) return;
            var sub = e.submitter || (lastBtn && lastBtn.form === f ? lastBtn : null), fd = new FormData(f);
            if (sub && sub.name) fd.append(sub.name, sub.value);              // go=back / uid=…
            busy(f, sub, true);
            post(f.action, fd, function () { busy(f, sub, false); oops(f); });
        });
    }

    /* ---------- v3.00: ALAMIN MUNA ANG WINDOWS ACCOUNT NG PC ----------
       Habang tinatanong ang ITSM/sso/login.php (Kerberos ng Apache), may
       checking animation sa profile card.
         hindi naka-join / walang sagot (6 seg) -> karaniwang form
         naka-join, walang ITSM account        -> "Contact IT" + Log in with another account
         naka-join, may ITSM account           -> step=sso (AJAX): profile card + password
       Walang auto-login: password pa rin. */
    var sso = document.getElementById('auSso');
    if (sso) {
        var showForm = function () {
            sso.hidden = true;
            var f = document.getElementById('auForm');
            if (f) { f.hidden = false; var u = f.querySelector('#username'); if (u) u.focus(); }
            document.querySelectorAll('.au-sso-after').forEach(function (x) { x.hidden = false; });
        };
        if (!canAjax) showForm();
        else {
            var done = false;
            var ac = window.AbortController ? new AbortController() : null;   // walang sagot: putulin ang request
            var timer = setTimeout(function () { if (!done) { done = true; if (ac) ac.abort(); showForm(); } }, 6000);
            fetch(sso.dataset.sso, { credentials: 'same-origin', cache: 'no-store', signal: ac ? ac.signal : undefined })
                .then(function (r) { return r.ok ? r.json() : { ok: false, joined: false }; })
                .then(function (d) {
                    if (done) return;
                    done = true; clearTimeout(timer);
                    if (d && d.ok && d.t) {                               // may ITSM account: profile card + password
                        var fd = new FormData();
                        fd.append('step', 'sso'); fd.append('t', d.t);
                        post(document.getElementById('auSsoForm').action, fd, showForm);
                        return;
                    }
                    if (d && d.joined) {                                  // naka-join, pero walang ITSM account
                        document.getElementById('auSsoWait').hidden = true;
                        document.getElementById('auSsoName').textContent = d.display || 'Windows account';
                        document.getElementById('auSsoNone').hidden = false;
                        return;
                    }
                    showForm();                                           // hindi naka-join
                })
                .catch(function () { if (!done) { done = true; clearTimeout(timer); showForm(); } });
            var other = document.getElementById('auSsoOther');
            if (other) other.addEventListener('click', showForm);
        }
    }

    /* ---------- SUBMIT (forgot / reset password: karaniwang form) ---------- */
    var form = document.getElementById('auForm');
    if (form && !form.hasAttribute('data-ajax')) {
        var btn = form.querySelector('.au-btn'), label = btn.textContent;
        form.addEventListener('submit', function (e) {
            if (btn.disabled) { e.preventDefault(); return; }
            form.querySelectorAll('.au-pass input').forEach(function (i) { i.type = 'password'; });
            btn.disabled = true;
            btn.textContent = form.dataset.busy || label;
        });
        window.addEventListener('pageshow', function () { btn.disabled = false; btn.textContent = label; });   // Back ng browser
    }
})();
