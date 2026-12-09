/*
 * ============================================================================
 *  USERS - INTEGRATIONS (v3.00, admin lang)
 * ============================================================================
 *  ANO ITO : 1. Add / Edit user: "Database access" at "Active Directory".
 *               Ipinapakita / itinatago ang mga field ayon sa switch at checkbox;
 *               "Check" = subok lang sa DB / AD (walang sine-save). Ang mismong
 *               check bago i-save ay nasa server (user_save).
 *            2. Toolbar "Integrations": kalagayan, Test connection, ON / OFF.
 *  GAMIT   : <script src="../assets/js/users_integrations.js"> pagkatapos ng users.js
 *            Event mula sa users.js: 'usr:form-open' { id, user }
 *  DATA    : index.php?ajax=integ_settings | integ_settings_save | integ_test | integ_check
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    'use strict';
    const $ = id => document.getElementById(id);
    const form = $('usrForm');
    if (!form || !$('usrDbOn')) return;
    const toast = (m, t) => { if (window.showToast) window.showToast(m, t || 'success'); };
    const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const get = a => fetch('index.php?ajax=' + a, { credentials: 'same-origin', cache: 'no-store' }).then(r => r.json());
    const post = (a, data) => {
        const fd = new FormData();
        Object.entries(data).forEach(([k, v]) => fd.append(k, v == null ? '' : v));
        return fetch('index.php?ajax=' + a, { method: 'POST', body: fd, credentials: 'same-origin' }).then(r => r.json());
    };
    let state = null, editing = false;
    const loadState = () => get('integ_settings').then(d => { if (d && d.success) state = d.state; return state; }).catch(() => state);
    loadState();

    /* =========================== 1. FORM ============================ */
    const dbOn = $('usrDbOn'), adOn = $('usrAdOn');
    let was = { dbms: { on: false, user: '' }, ad: { on: false, user: '' } };   // dati (Edit): blangkong password = panatilihin
    const show = (sel, on) => form.querySelectorAll(sel).forEach(x => x.classList.toggle('d-none', !on));
    function adReady() { const a = state && state.ad; return !!(a && a.ldap && a.config && a.tested); }
    const fieldsOf = what => what === 'dbms' ? [$('usrDbUser'), $('usrDbPw')] : [$('usrAdUser'), $('usrAdPw')];
    function sync() {
        show('[data-integ-body="db"]', dbOn.checked);
        // MySQL ang password: itago ang ITSM Password (Add user)
        const pwBox = $('usrFPwBox');
        if (pwBox) { pwBox.classList.toggle('usr-db-hide', dbOn.checked); if (dbOn.checked) $('usrFPw').value = ''; }
        const keepDb = editing && was.dbms.on && $('usrDbUser').value.trim() === was.dbms.user;
        show('[data-db-keep]', keepDb); show('[data-db-req]', !keepDb);
        // "Ask for a new password at first sign-in": MySQL -> MySQL password; AD lang -> hindi puwede
        const must = $('usrFMust');
        if (must) {
            const adOnly = adOn.checked && !dbOn.checked;
            if (adOnly && !must.disabled) { must.dataset.was = must.checked ? '1' : '0'; must.checked = false; }
            if (!adOnly && must.disabled) must.checked = must.dataset.was !== '0';
            must.disabled = adOnly;
            const mode = adOnly ? 'ad' : (dbOn.checked ? 'db' : 'itsm');
            form.querySelectorAll('[data-must-hint]').forEach(x => x.classList.toggle('d-none', x.dataset.mustHint !== mode));
        }
        show('[data-integ-body="ad"]', adOn.checked);
        show('[data-ad-off]', adOn.checked && !adReady());
        const keepAd = editing && was.ad.on && $('usrAdUser').value.trim().toLowerCase() === was.ad.user;
        show('[data-ad-keep]', keepAd); show('[data-ad-req]', !keepAd);
    }
    function result(what, ok, msg) {
        const el = form.querySelector('[data-integ-result="' + what + '"]');
        el.className = 'usr-integ-result' + (msg ? (ok ? ' is-ok' : ' is-bad') : '');
        el.innerHTML = msg ? '<i class="bi ' + (ok ? 'bi-check-circle-fill' : 'bi-x-circle-fill') + ' me-1"></i>' + esc(msg) : '';
    }

    /*
     * LIVE CHECK (MySQL at AD): kusang sinusuri 2 segundo pagkatapos tumigil mag-type
     * sa username o password (walang Check button). Isang beses lang bawat magkaparehong
     * credentials (sa AD: para hindi mabilang nang paulit-ulit ang maling password);
     * ang luma at naunang sagot ay hindi ipinapakita.
     */
    const live = { dbms: { timer: 0, seq: 0, last: '' }, ad: { timer: 0, seq: 0, last: '' } };
    const LABEL = { dbms: 'MySQL', ad: 'Active Directory' };
    function liveCheck(what) {
        const L = live[what], on = what === 'dbms' ? dbOn : adOn;
        clearTimeout(L.timer);
        if (!on.checked) return;
        const [u, p] = fieldsOf(what), user = u.value.trim(), pass = p.value;
        const el = form.querySelector('[data-integ-result="' + what + '"]');
        if (!user || !pass) { result(what, true, ''); L.last = ''; return; }
        const key = user.toLowerCase() + '\u0000' + pass;
        if (key === L.last) return;
        el.className = 'usr-integ-result'; el.textContent = 'Checks when you stop typing…';
        L.timer = setTimeout(() => {
            const seq = ++L.seq;
            L.last = key;
            el.className = 'usr-integ-result'; el.textContent = 'Checking with ' + LABEL[what] + '…';
            post('integ_check', { what, id: form.querySelector('[name="id"]').value || 0, user, password: pass })
                .then(r => { if (seq === L.seq) result(what, !!r.ok, r.message || 'Could not check.'); })
                .catch(() => { if (seq === L.seq) { result(what, false, 'Could not connect. Please try again.'); L.last = ''; } });
        }, 2000);
    }
    ['dbms', 'ad'].forEach(w => fieldsOf(w).forEach(x => x.addEventListener('input', () => { sync(); liveCheck(w); })));
    dbOn.addEventListener('change', () => { sync(); result('dbms', true, ''); liveCheck('dbms'); });
    adOn.addEventListener('change', () => { sync(); result('ad', true, ''); liveCheck('ad'); });

    document.addEventListener('usr:form-open', e => {
        const u = e.detail.user, ig = (u && u.integration) || {};
        editing = !!e.detail.id;
        if (u && u.integ_state) state = Object.assign({}, state || {}, u.integ_state);
        dbOn.checked = +ig.dbms_on === 1;
        adOn.checked = +ig.ad_on === 1;
        $('usrDbUser').value = ig.dbms_user || '';
        $('usrAdUser').value = ig.ad_user || '';
        $('usrDbPw').value = ''; $('usrAdPw').value = '';
        was = { dbms: { on: dbOn.checked, user: ig.dbms_user || '' }, ad: { on: adOn.checked, user: (ig.ad_user || '').toLowerCase() } };
        Object.values(live).forEach(L => { clearTimeout(L.timer); L.seq++; L.last = ''; });   // walang naiiwang check mula sa naunang user
        const st = { ok: 'Checked', unchecked: 'Not checked yet', bad: 'Not accepted', locked: 'Locked', disabled: 'Disabled', expired: 'Password expired', down: 'Could not check' };
        result('dbms', ig.dbms_status === 'ok', +ig.dbms_on ? 'Last check: ' + (st[ig.dbms_status] || ig.dbms_status || '—') : '');
        result('ad', ig.ad_status === 'ok', +ig.ad_on ? 'Last check: ' + (st[ig.ad_status] || ig.ad_status || '—') : '');
        if (!state) loadState().then(sync);
        sync();
    });

    /* ====================== 2. INTEGRATIONS POP-UP ====================== */
    const mEl = $('usrIntegModal');
    if (!mEl) return;
    const modal = bootstrap.Modal.getOrCreateInstance(mEl);
    const when = t => t ? new Date(t * 1000).toLocaleString('en-US', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '';
    const row = (ok, text, warn) => `<li class="${ok ? 'ok' : warn ? 'warn' : 'bad'}"><i class="bi ${ok ? 'bi-check-circle-fill' : warn ? 'bi-dash-circle-fill' : 'bi-x-circle-fill'}"></i><span>${text}</span></li>`;
    function render() {
        if (!state) return;
        const a = state.ad, d = state.dbms, c = state.counts || {};
        mEl.querySelector('[data-ig-checks="ad"]').innerHTML =
            row(a.ldap, a.ldap ? 'PHP LDAP extension installed' : 'PHP LDAP extension is not installed (<code>sudo dnf install php-ldap</code>)')
            + row(a.config, a.config ? 'ad.php found in the config folder' : 'ad.php is not in the config folder yet')
            + row(a.tested, a.tested ? 'Test passed ' + when(a.tested_at) : 'Not tested yet' + (a.test_msg ? ': ' + esc(a.test_msg) : ''))
            + row(+c.ad > 0, (+c.ad || 0) + ' user' + (+c.ad === 1 ? '' : 's') + ' set to sign in with Active Directory', true);
        mEl.querySelector('[data-ig-checks="dbms"]').innerHTML =
            row(true, 'Database server: <code>' + esc(d.host) + '</code>' + (d.file ? '' : ' (default; no dbms.php)'))
            + row(d.tested, d.tested ? 'Test passed ' + when(d.tested_at) : 'Not tested yet' + (d.test_msg ? ': ' + esc(d.test_msg) : ''))
            + row(+c.dbms > 0, (+c.dbms || 0) + ' user' + (+c.dbms === 1 ? '' : 's') + ' sign in with a MySQL account', true);
        const so = state.sso || {};
        mEl.querySelector('[data-ig-checks="sso"]').innerHTML =
            row(so.tested, so.tested ? 'Test passed ' + when(so.tested_at) + (so.test_msg ? ': ' + esc(so.test_msg) : '') : 'Not tested yet. Press Test from this PC on a domain PC.' + (so.test_msg ? ' Last: ' + esc(so.test_msg) : ''));
        const ssoSw = $('usrIgSsoOn');
        ssoSw.checked = !!so.enabled; ssoSw.disabled = !so.enabled && !so.tested; ssoSw.title = ssoSw.disabled ? 'Pass the test first' : '';
        const adSw = $('usrIgAdOn');
        adSw.checked = !!a.enabled; adSw.disabled = !a.enabled && !(a.ldap && a.config && a.tested);
        adSw.title = adSw.disabled ? 'Pass the test first' : '';
    }
    $('usrIntegBtn') && $('usrIntegBtn').addEventListener('click', () => { loadState().then(render); modal.show(); });
    mEl.addEventListener('click', e => {
        const b = e.target.closest('[data-ig-test]');
        if (!b) return;
        const what = b.dataset.igTest, msg = mEl.querySelector('[data-ig-msg="' + what + '"]');
        b.disabled = true; msg.className = 'usr-ig-msg'; msg.textContent = 'Testing…';
        const req = what === 'sso'
            ? fetch((mEl.dataset.whoami || '../sso/whoami.php') + '?mode=test', { credentials: 'same-origin', cache: 'no-store' }).then(r => r.json().catch(() => ({ ok: false, message: 'Single sign-on is not set up on the server yet.' }))).then(d => loadState().then(() => { render(); return d; }))
            : post('integ_test', { what });
        req.then(d => {
            if (d.state) { state = d.state; render(); }
            msg.className = 'usr-ig-msg ' + (d.ok ? 'is-ok' : 'is-bad');
            msg.textContent = d.message || '';
        }).catch(() => { msg.className = 'usr-ig-msg is-bad'; msg.textContent = 'Could not connect. Please try again.'; })
          .finally(() => { b.disabled = false; });
    });
    [['usrIgAdOn', 'ad'], ['usrIgSsoOn', 'sso']].forEach(([id, what]) => $(id).addEventListener('change', e => {
        const on = e.target.checked;
        const go = () => post('integ_settings_save', { what, on: on ? 1 : 0 }).then(d => {
            if (d.state) state = d.state;
            render();
            toast(d.message || (d.success ? 'Saved.' : 'Could not save.'), d.success ? 'success' : 'danger');
        });
        const text = what === 'sso'
            ? (on ? 'Linked users on domain PCs will be signed in with their Windows account, without a password.' : 'Everyone will use the sign-in form.')
            : what === 'ad'
            ? (on ? 'Users set to "Sign in with Active Directory" will use their AD password from now on.' : 'Everyone will sign in with the ITSM password again.')
            : (on ? 'Users set to "Require a database account" can sign in only if their database account is valid.' : 'Database accounts will no longer be checked at sign-in.');
        if (window.itsmConfirm) itsmConfirm({ title: (on ? 'Turn on ' : 'Turn off ') + ({ ad: 'Active Directory sign-in?', sso: 'single sign-on?', dbms: 'the database check?' })[what], message: text, confirmText: on ? 'Turn on' : 'Turn off', variant: on ? 'primary' : 'warning' })
            .then(ok => { if (ok) go(); else { e.target.checked = !on; } });
        else if (confirm(text)) go(); else e.target.checked = !on;
    }));
})();
