/*
 * ============================================================================
 *  MY PROFILE - galaw ng page (shared/profile/profile_page.php)
 * ============================================================================
 *  ANO ITO : 1. Tabs: Issued / Borrowed | My desktop
 *            2. Edit profile pop-up: Full name + Employee ID -> save
 *            3. Change email pop-up: bagong email -> code -> Confirm
 *               (sa staging, ipinapakita ang code dahil walang totoong email)
 *            4. Change password pop-up (ITSM o MySQL password). Bukas agad kapag
 *               ?pw=1 ang URL (galing sa "Change password" ng dropdown).
 *  GAMIT   : <script src="../assets/js/profile_page.js"></script> sa dulo ng page.
 *            Tumatakbo ulit kapag binalikan ang page (page_nav), kaya nakakabit
 *            lang sa mga element ng page na ito (hindi sa document).
 *  DATA    : window.PROFILE = { csrf, pending, readOnly }
 *            POST ?ajax=profile_api&action=save_info | email_send | email_confirm | email_cancel | password
 *  OUTPUT  : Binabago ang laman ng page (pangalan, Employee ID, email) nang walang reload.
 * ============================================================================
 */
(function () {
    'use strict';
    const page = document.querySelector('.pf-page');
    if (!page || page.dataset.pfReady) return;
    page.dataset.pfReady = '1';
    const P = window.PROFILE || {};
    const $ = (s, r) => (r || document).querySelector(s);
    const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
    const toast = (m, t) => (window.showToast ? showToast(m, t || 'success') : alert(m));

    // ---------- TABS ----------
    page.addEventListener('click', function (e) {
        const tab = e.target.closest('[data-pf-tab]');
        if (!tab) return;
        $$('[data-pf-tab]', page).forEach(t => { const on = t === tab; t.classList.toggle('active', on); t.setAttribute('aria-selected', on); });
        $$('[data-pf-pane]', page).forEach(p => p.classList.toggle('d-none', p.dataset.pfPane !== tab.dataset.pfTab));
    });

    if (P.readOnly) return;
    const editEl = document.getElementById('pfEditModal');
    const mailEl = document.getElementById('pfEmailModal');
    if (!editEl || !mailEl || !window.bootstrap) return;
    const editM = bootstrap.Modal.getOrCreateInstance(editEl);
    const mailM = bootstrap.Modal.getOrCreateInstance(mailEl);

    // ---------- PAGBUKAS NG POP-UP ----------
    page.addEventListener('click', function (e) {
        const b = e.target.closest('[data-pf-open]');
        if (!b) return;
        e.preventDefault();
        if (b.dataset.pfOpen === 'password') { openPw(); return; }
        if (b.dataset.pfOpen === 'edit') {
            clearErrors(editEl);
            editEl.dataset.focus = b.dataset.pfFocus || 'fullname';
            editM.show();
        } else {
            clearErrors(mailEl);
            step(P.pending ? 2 : 1);
            mailM.show();
        }
    });
    editEl.addEventListener('shown.bs.modal', () => {
        const f = editEl.querySelector('[name="' + (editEl.dataset.focus || 'fullname') + '"]');
        if (f && !f.readOnly) { f.focus(); f.select(); }
    });
    mailEl.addEventListener('shown.bs.modal', () => { const f = mailEl.querySelector(P.pending ? '#pfCode' : '#pfNewEmail'); if (f) f.focus(); });

    // ---------- TULONG ----------
    function clearErrors(root) {
        $$('.is-invalid', root).forEach(i => i.classList.remove('is-invalid'));
        $$('[data-pf-err]', root).forEach(d => { d.textContent = ''; });
    }
    function showErrors(root, errors) {
        Object.keys(errors || {}).forEach(k => {
            const input = root.querySelector('[name="' + k + '"]');
            const box = root.querySelector('[data-pf-err="' + k + '"]');
            if (input) input.classList.add('is-invalid');
            if (box) box.textContent = errors[k];
        });
        const first = root.querySelector('.is-invalid');
        if (first) first.focus();
    }
    async function post(action, data) {
        const fd = new FormData();
        fd.append('csrf', P.csrf || '');
        Object.keys(data || {}).forEach(k => fd.append(k, data[k]));
        let res, j;
        try {
            res = await fetch('index.php?ajax=profile_api&action=' + encodeURIComponent(action), { method: 'POST', body: fd, credentials: 'same-origin' });
            j = JSON.parse(await res.text());
        } catch (_) {
            return { success: false, message: res && res.redirected ? 'Your session has expired. Please log in again.' : 'Could not reach the server. Try again.' };
        }
        return j;
    }
    function busy(btn, on) {
        if (!btn) return;
        if (on) { btn.dataset.html = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>' + btn.textContent.trim(); }
        else { btn.disabled = false; if (btn.dataset.html) btn.innerHTML = btn.dataset.html; }
    }
    const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const initials = n => { const p = String(n || '').replace(/,/g, ' ').split(/\s+/).filter(Boolean); return ((p[0] || '?')[0] + (p.length > 1 ? p[p.length - 1][0] : '')).toUpperCase(); };

    // ---------- SAVE: Full name + Employee ID ----------
    editEl.querySelector('form').addEventListener('submit', async function (e) {
        e.preventDefault();
        clearErrors(editEl);
        const btn = editEl.querySelector('[data-pf-submit]');
        busy(btn, true);
        const j = await post('save_info', { fullname: this.fullname.value, emp_id: this.emp_id.value });
        busy(btn, false);
        if (!j.success) { showErrors(editEl, j.errors); if (!j.errors) toast(j.message, 'danger'); return; }
        editM.hide();
        if (j.unchanged) { toast('Nothing changed.', 'info'); return; }
        const u = j.user || {};
        $$('[data-pf-name]').forEach(el => { el.textContent = u.fullname; });
        $$('[data-pf-initials]').forEach(el => { el.textContent = initials(u.fullname); });
        $$('[data-pf-emp]').forEach(el => { el.textContent = u.emp_id; });
        const hint = page.querySelector('[data-pf-emp] + .pf-hint');
        if (hint && u.emp_id && !/^(n\/?a|none|-+)$/i.test(u.emp_id)) hint.remove();
        // Header (kanang-itaas): pangalan at initials
        $$('.user-dropdown .user-name, .user-menu .fw-semibold').forEach(el => { el.textContent = u.fullname; });
        // Header: unang titik ng unang DALAWANG salita (gaya ng admin/header.php at user/header.php)
        const hp = String(u.fullname || '').split(' ');
        $$('.user-dropdown .avatar-circle').forEach(el => { el.textContent = ((hp[0] || '').charAt(0) + (hp[1] || '').charAt(0)).toUpperCase(); });
        toast(j.message);
    });

    // ---------- EMAIL ----------
    const f1 = mailEl.querySelector('[data-pf-form="email_send"]');
    const f2 = mailEl.querySelector('[data-pf-form="email_confirm"]');
    let waitTimer = null;
    function step(n) {
        f1.classList.toggle('d-none', n !== 1);
        f2.classList.toggle('d-none', n !== 2);
        if (n === 2) wait(P.pending ? P.pending.resend_in : 0);
    }
    function wait(sec) {
        const btn = f2.querySelector('[data-pf-resend]'), txt = f2.querySelector('[data-pf-resend-wait]');
        clearInterval(waitTimer);
        let s = Math.max(0, sec | 0);
        const tick = () => { btn.disabled = s > 0; txt.textContent = s > 0 ? '(' + s + 's)' : ''; if (s-- <= 0) clearInterval(waitTimer); };
        tick();
        if (s >= 0) waitTimer = setInterval(tick, 1000);
    }
    function setPending(p, stagingCode) {
        P.pending = p || null;
        $$('[data-pf-pending-email]').forEach(el => { el.textContent = p ? p.email : ''; });
        const note = page.querySelector('[data-pf-pending-note]');
        if (note) note.classList.toggle('d-none', !p);
        let sc = f2.querySelector('.pf-staging-code');
        if (stagingCode) {
            if (!sc) { sc = document.createElement('div'); sc.className = 'alert alert-warning small py-2 pf-staging-code'; f2.prepend(sc); }
            sc.innerHTML = '<i class="bi bi-cone-striped me-1"></i><b>Staging only:</b> no real email is sent here. Your code is <b class="pf-code-val">' + esc(stagingCode) + '</b>.';
        } else if (sc && !p) sc.remove();
    }
    async function send(email, btn) {
        busy(btn, true);
        const j = await post('email_send', { email });
        busy(btn, false);
        if (!j.success) { showErrors(mailEl, j.errors); if (!j.errors) toast(j.message, 'danger'); return false; }
        setPending(j.pending, j.staging_code);
        f2.code.value = '';
        step(2);
        f2.code.focus();
        toast(j.message);
        return true;
    }
    f1.addEventListener('submit', function (e) {
        e.preventDefault();
        clearErrors(mailEl);
        send(this.email.value.trim(), this.querySelector('[data-pf-submit]'));
    });
    f2.querySelector('[data-pf-resend]').addEventListener('click', function () {
        if (P.pending) { clearErrors(mailEl); send(P.pending.email, this); }
    });
    f2.querySelector('[data-pf-cancel]').addEventListener('click', async function () {
        await post('email_cancel', {});
        setPending(null);
        f1.email.value = '';
        clearErrors(mailEl);
        step(1);
        f1.email.focus();
    });
    f2.code.addEventListener('input', function () { this.value = this.value.replace(/\D/g, '').slice(0, 6); });
    f2.addEventListener('submit', async function (e) {
        e.preventDefault();
        clearErrors(mailEl);
        const btn = this.querySelector('[data-pf-submit]');
        busy(btn, true);
        const j = await post('email_confirm', { code: this.code.value });
        busy(btn, false);
        if (!j.success) { showErrors(mailEl, j.errors); if (!j.errors) toast(j.message, 'danger'); return; }
        $$('[data-pf-email]').forEach(el => { el.textContent = j.user.email; });
        setPending(null);
        f1.email.value = '';
        mailM.hide();
        toast(j.message);
    });
    mailEl.addEventListener('hidden.bs.modal', () => clearInterval(waitTimer));

    // ---------- PASSWORD ----------
    const pwEl = document.getElementById('pfPwModal');
    const pwM = pwEl ? bootstrap.Modal.getOrCreateInstance(pwEl) : null;
    function openPw() {
        if (!pwM) { const c = document.getElementById('pfSecurity'); if (c) c.scrollIntoView({ behavior: 'smooth', block: 'center' }); return; }
        const f = pwEl.querySelector('form');
        f.reset();
        clearErrors(pwEl);
        $$('[data-pf-eye]', pwEl).forEach(b => eye(b, false));
        pwM.show();
    }
    function eye(btn, show) {
        const input = btn.parentElement.querySelector('input');
        input.type = show ? 'text' : 'password';
        btn.innerHTML = '<i class="bi bi-eye' + (show ? '-slash' : '') + '"></i>';
        btn.title = show ? 'Hide password' : 'Show password';
        btn.setAttribute('aria-label', btn.title);
    }
    if (pwEl) {
        pwEl.addEventListener('shown.bs.modal', () => pwEl.querySelector('#pfPwCur').focus());
        pwEl.addEventListener('click', e => { const b = e.target.closest('[data-pf-eye]'); if (b) eye(b, b.parentElement.querySelector('input').type === 'password'); });
        pwEl.querySelector('form').addEventListener('submit', async function (e) {
            e.preventDefault();
            clearErrors(pwEl);
            const cur = this.current_password.value, nw = this.new_password.value, cf = this.confirm_password.value;
            const err = {};
            if (!cur) err.current_password = 'Enter your current password.';
            if (nw.length < 8) err.new_password = 'Use at least 8 characters.';
            else if (nw !== cf) err.confirm_password = 'The two new passwords do not match.';
            else if (nw === cur) err.new_password = 'Choose a password that is different from your current one.';
            if (Object.keys(err).length) { showErrors(pwEl, err); return; }
            const btn = this.querySelector('[data-pf-submit]');
            busy(btn, true);
            const j = await post('password', { current_password: cur, new_password: nw, confirm_password: cf });
            busy(btn, false);
            if (!j.success) { showErrors(pwEl, j.errors); if (!j.errors) toast(j.message, 'danger'); return; }
            this.reset();
            pwM.hide();
            const asked = page.querySelector('#pfSecurity .pf-hint:not(.text-muted)');
            if (asked) asked.remove();
            toast(j.message);
        });
    }
    // Galing sa dropdown "Change password" (?pw=1): buksan agad, saka alisin sa URL
    try {
        const url = new URL(location.href);
        if (url.searchParams.get('pw') === '1') {
            url.searchParams.delete('pw');
            history.replaceState(history.state, '', url.pathname + url.search + url.hash);
            openPw();
        }
    } catch (_) { /* lumang browser */ }
})();
