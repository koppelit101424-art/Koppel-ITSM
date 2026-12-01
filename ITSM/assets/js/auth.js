/*
 * ============================================================================
 *  LOGIN / FORGOT / RESET PASSWORD - form
 * ============================================================================
 *  ANO ITO : 1. Show / Hide ng password, babala ng Caps Lock
 *            2. Walang dobleng submit
 *  GAMIT   : shared/auth/layout.php
 *  DATA    : [data-show], #auForm
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    'use strict';

    /* ---------- PASSWORD ---------- */
    document.querySelectorAll('[data-show]').forEach(function (b) {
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
    if (document.querySelector('.au-note.is-error')) {
        var p = document.getElementById('password');
        if (p) p.focus();
    }

    /* ---------- SUBMIT ---------- */
    var form = document.getElementById('auForm');
    if (form) {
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
