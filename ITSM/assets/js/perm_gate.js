/*
 * ============================================================================
 *  PERMISSION GATE - itsura ng mga bawal na button / input / view
 * ============================================================================
 *  ANO ITO : Kapag WALANG permission ang user (galing sa server:
 *            window.ITSM_PERM_DENY = { key: "mensahe" }), binabago ang mga
 *            element na may data-perm:
 *              button / link / menu item -> grayed out + 🔒 + tooltip; ang click
 *                                           ay hinaharang at may toast na
 *                                           "You don't have permission..."
 *              input / textarea          -> readonly + grayed out
 *              select / checkbox / radio -> disabled + grayed out
 *              data-perm-mode="hide"     -> tinatago nang buo
 *              data-perm-mode="view"     -> (container) malabo + mensaheng
 *                                           "You don't have permission to view this"
 *              data-perm-mode="form"     -> (container) lahat ng input sa loob
 *                                           ay naka-lock + maikling paalala
 *            Hindi gumagamit ng "disabled" sa button/link para hindi ito
 *            ma-enable ulit ng ibang code, at para gumana ang tooltip.
 *
 *            PAALALA: itsura lang ito. Ang totoong harang ay nasa server
 *            (perm_require / perm_allowed sa shared/helpers/permissions.php).
 *
 *  GAMIT   : <button data-perm="creds.edit">Edit</button>
 *            <div data-perm="creds.view" data-perm-mode="view">...</div>
 *            data-perm="a b"      -> kailangan LAHAT
 *            data-perm-any="a b"  -> kahit ISA lang
 *            JS: itsmCan('creds.edit')  -> true / false
 *                itsmPermGate(element)  -> ilapat ulit sa bagong HTML
 *                itsmPermMessage(key)   -> mensahe
 *                itsmPermGuard(key)     -> false + toast kapag bawal (CSV export)
 *
 *            SIDEBAR: ang link na bawal ay TINATAGO (hindi naka-🔒); ang buong
 *            kategorya (hal. Inventory) ay tinatago kapag lahat ng laman ay
 *            bawal, at ang heading (hal. "System") kapag wala nang natira.
 *
 *            VIEW AS: kapag may window.ITSM_PERM_VIEWAS, may bar sa itaas na
 *            "Viewing as ..." na may Change (admin) at Exit
 *            (POST index.php?ajax=perm_view_as_exit).
 *
 *  DATA    : window.ITSM_PERM_DENY, window.ITSM_PERM_VIEWAS
 *            (perm_boot_script() sa <head>)
 *
 *  OUTPUT  : Binabago ang DOM; global na itsmCan / itsmPermGate.
 * ============================================================================
 */
(function () {
    const DENY = window.ITSM_PERM_DENY || {};
    const GENERIC = "You don't have permission to do this. Ask your administrator if you need access.";

    window.itsmCan = key => !Object.prototype.hasOwnProperty.call(DENY, key);
    window.itsmPermMessage = key => DENY[key] || GENERIC;
    /* Para sa mga function na ginagawa sa browser (hal. CSV export):
       if (!itsmPermGuard('assets.export')) return; */
    window.itsmPermGuard = key => {
        if (!key || window.itsmCan(key)) return true;
        if (window.showToast) window.showToast(window.itsmPermMessage(key), 'warning');
        return false;
    };

    const hasAny = Object.keys(DENY).length > 0;

    /* ---------- VIEW AS bar: "Viewing as XXX ▾" + Exit (parang Discord) ---------- */
    const escH = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    function viewAsBar() {
        const va = window.ITSM_PERM_VIEWAS;
        if (!va || document.getElementById('permViewAsBar')) return;
        const bar = document.createElement('div');
        bar.id = 'permViewAsBar';
        bar.className = 'perm-va-bar';
        bar.setAttribute('role', 'status');
        const h = Math.floor(va.minutes / 60), m = va.minutes % 60;
        bar.title = (va.pov ? 'Read-only: their own data, sidebar and permissions. Nothing can be saved. ' : 'Preview of the permission boxes. ')
                  + va.denied + ' action(s) blocked. Ends in ' + (h ? h + 'h ' : '') + m + 'm.';
        bar.innerHTML = '<i class="bi bi-eye-fill"></i>'
            + '<span class="perm-va-bar-txt">Viewing as <b></b></span>'
            + (va.pov && va.switch ? '<button type="button" class="perm-va-bar-btn perm-va-bar-switch" aria-haspopup="true" aria-expanded="false" title="View as someone else"><i class="bi bi-chevron-down"></i></button>'
               : (va.admin ? '<a class="perm-va-bar-btn" href="index.php?page=organization/permissions" title="Change"><i class="bi bi-chevron-down"></i></a>' : ''))
            + '<button type="button" class="perm-va-bar-btn perm-va-bar-exit"><i class="bi bi-x-lg me-1"></i>Exit</button>';
        bar.querySelector('b').textContent = va.label;
        bar.querySelector('.perm-va-bar-exit').addEventListener('click', e => {
            const btn = e.currentTarget;
            btn.disabled = true;
            fetch('index.php?ajax=perm_view_as_exit', { method: 'POST', credentials: 'same-origin', body: new FormData() })
                .then(r => r.json()).then(j => {
                    if (!j.success) throw new Error(j.message);
                    if (j.go) window.location.href = j.go; else window.location.reload();
                }).catch(err => {
                    btn.disabled = false;
                    if (window.showToast) window.showToast((err && err.message) || 'Could not exit. Please try again.', 'danger');
                });
        });
        document.body.appendChild(bar);
        document.body.classList.add('perm-va-on');
        const sw = bar.querySelector('.perm-va-bar-switch');
        if (sw) setupSwitch(bar, sw);
    }

    /* Menu: User / Positions / Departments (+ Portal kapag walang user) -> lumipat agad */
    function setupSwitch(bar, sw) {
        const menu = document.createElement('div');
        menu.className = 'perm-va-menu d-none';
        menu.setAttribute('role', 'dialog');
        menu.setAttribute('aria-label', 'View as');
        menu.innerHTML = '<div class="perm-va-menu-sec"><label>User</label><div class="perm-va-menu-user"></div>'
            + '<input type="search" class="form-control form-control-sm perm-va-menu-q" placeholder="Search a user..." autocomplete="off"><div class="perm-va-menu-hits"></div></div>'
            + '<div class="perm-va-menu-cols"><div class="perm-va-menu-sec"><label>Positions</label><input type="search" class="form-control form-control-sm perm-va-menu-f" data-f="positions" placeholder="Filter..."><div class="perm-va-menu-list" data-list="positions"></div></div>'
            + '<div class="perm-va-menu-sec"><label>Departments</label><input type="search" class="form-control form-control-sm perm-va-menu-f" data-f="departments" placeholder="Filter..."><div class="perm-va-menu-list" data-list="departments"></div></div></div>'
            + '<div class="perm-va-menu-portal"><label class="me-2">Portal</label><label><input type="radio" name="pvaPortal" value="user"> User</label><label><input type="radio" name="pvaPortal" value="admin"> Admin</label></div>'
            + '<div class="perm-va-menu-foot"><button type="button" class="btn btn-sm btn-link text-muted px-0 perm-va-menu-clear">Clear</button>'
            + '<button type="button" class="btn btn-sm btn-primary perm-va-menu-go">View</button></div>';
        document.body.appendChild(menu);
        const sel = { user: null, positions: new Set(), departments: new Set() };
        let data = null, loaded = false;
        const listEl = n => menu.querySelector('[data-list="' + n + '"]');
        function renderUser() {
            const box = menu.querySelector('.perm-va-menu-user');
            box.innerHTML = sel.user ? '<span class="perm-va-menu-chip">' + escH(sel.user.name) + ' <small>' + escH(sel.user.type || '') + '</small><button type="button" data-x="user">&times;</button></span>' : '';
            menu.querySelector('.perm-va-menu-q').classList.toggle('d-none', !!sel.user);
            menu.querySelector('.perm-va-menu-portal').classList.toggle('d-none', !!sel.user);
        }
        function renderList(n) {
            const q = (menu.querySelector('[data-f="' + n + '"]').value || '').trim().toLowerCase();
            const all = data ? data[n] : [];
            const shown = all.filter(x => !q || x.name.toLowerCase().includes(q) || sel[n].has(x.name));
            listEl(n).innerHTML = shown.length ? shown.map(x => '<label class="perm-va-menu-item"><input type="checkbox" data-n="' + n + '" value="' + escH(x.name) + '"' + (sel[n].has(x.name) ? ' checked' : '') + '>'
                + (n === 'positions' && x.rank ? '<span class="perm-va-menu-rank">' + x.rank + '</span>' : '') + '<span>' + escH(x.name) + '</span><small>' + x.users + '</small></label>').join('')
                : '<div class="perm-va-menu-empty">Nothing found.</div>';
        }
        function open() {
            const r = bar.getBoundingClientRect();
            menu.style.top = (r.bottom + 6) + 'px';
            menu.style.left = Math.max(8, Math.min(window.innerWidth - 448, r.left + r.width / 2 - 220)) + 'px';
            menu.classList.remove('d-none');
            sw.setAttribute('aria-expanded', 'true');
            if (loaded) return;
            listEl('positions').innerHTML = listEl('departments').innerHTML = '<div class="perm-va-menu-empty">Loading...</div>';
            fetch('index.php?ajax=perm_pov_options', { credentials: 'same-origin', cache: 'no-store' }).then(r => r.json()).then(j => {
                if (!j.success) throw new Error(j.message);
                data = j; loaded = true;
                const s = j.sel || {};
                sel.user = s.user || null;
                (s.roles || []).forEach(x => sel.positions.add(x));
                (s.departments || []).forEach(x => sel.departments.add(x));
                const pr = menu.querySelector('input[name="pvaPortal"][value="' + (j.portal || 'user') + '"]');
                if (pr) pr.checked = true;
                renderUser(); renderList('positions'); renderList('departments');
            }).catch(err => { listEl('positions').innerHTML = '<div class="perm-va-menu-empty">' + escH(err.message || 'Could not load.') + '</div>'; });
        }
        const close = () => { menu.classList.add('d-none'); sw.setAttribute('aria-expanded', 'false'); };
        sw.addEventListener('click', e => { e.stopPropagation(); menu.classList.contains('d-none') ? open() : close(); });
        document.addEventListener('click', e => { if (!menu.contains(e.target) && !sw.contains(e.target)) close(); });
        document.addEventListener('keydown', e => { if (e.key === 'Escape') close(); });
        menu.addEventListener('input', e => {
            if (e.target.matches('.perm-va-menu-f')) renderList(e.target.dataset.f);
            if (e.target.matches('.perm-va-menu-q')) {
                clearTimeout(menu._t);
                const q = e.target.value.trim();
                const hits = menu.querySelector('.perm-va-menu-hits');
                if (q.length < 2) { hits.innerHTML = ''; return; }
                menu._t = setTimeout(() => fetch('index.php?ajax=perm_pov_options&q=' + encodeURIComponent(q), { credentials: 'same-origin' }).then(r => r.json()).then(j => {
                    hits.innerHTML = (j.users || []).map(u => '<button type="button" class="perm-va-menu-hit" data-id="' + u.id + '" data-name="' + escH(u.name) + '" data-type="' + escH(u.type) + '">'
                        + escH(u.name) + ' <small>' + escH(u.type) + (u.sub ? ' · ' + escH(u.sub) : '') + '</small></button>').join('') || '<div class="perm-va-menu-empty">No users found.</div>';
                }), 300);
            }
        });
        menu.addEventListener('change', e => {
            const cb = e.target.closest('input[data-n]');
            if (cb) cb.checked ? sel[cb.dataset.n].add(cb.value) : sel[cb.dataset.n].delete(cb.value);
        });
        menu.addEventListener('click', e => {
            const hit = e.target.closest('.perm-va-menu-hit');
            if (hit) { sel.user = { id: hit.dataset.id, name: hit.dataset.name, type: hit.dataset.type }; menu.querySelector('.perm-va-menu-q').value = ''; menu.querySelector('.perm-va-menu-hits').innerHTML = ''; renderUser(); return; }
            if (e.target.closest('[data-x="user"]')) { sel.user = null; renderUser(); return; }
            if (e.target.closest('.perm-va-menu-clear')) { sel.user = null; sel.positions.clear(); sel.departments.clear(); renderUser(); renderList('positions'); renderList('departments'); return; }
            const go = e.target.closest('.perm-va-menu-go');
            if (!go) return;
            if (!sel.user && !sel.positions.size && !sel.departments.size) { if (window.showToast) window.showToast('Pick a user, a position or a department.', 'warning'); return; }
            go.disabled = true;
            const body = new URLSearchParams({ roles: JSON.stringify([...sel.positions]), departments: JSON.stringify([...sel.departments]),
                                               portal: (menu.querySelector('input[name="pvaPortal"]:checked') || {}).value || 'user' });
            if (sel.user) body.append('user_id', sel.user.id);
            fetch('index.php?ajax=perm_pov_switch', { method: 'POST', body, credentials: 'same-origin' }).then(r => r.json()).then(j => {
                if (!j.success) throw new Error(j.message);
                window.location.href = j.go;
            }).catch(err => { go.disabled = false; if (window.showToast) window.showToast(err.message || 'Could not switch.', 'danger'); });
        });
    }
    if (window.ITSM_PERM_VIEWAS) {
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', viewAsBar); else viewAsBar();
    }

    /* Aling key ang bawal sa element (null = puwede) */
    function deniedKey(el) {
        const all = (el.getAttribute('data-perm') || '').split(/\s+/).filter(Boolean);
        const any = (el.getAttribute('data-perm-any') || '').split(/\s+/).filter(Boolean);
        const badAll = all.find(k => !window.itsmCan(k));
        if (badAll) return badAll;
        if (any.length && !any.some(k => window.itsmCan(k))) return any[0];
        return null;
    }

    const LOCK = '<i class="bi bi-lock-fill perm-lock-ico-sm" aria-hidden="true"></i>';

    function lockControl(el, msg) {
        el.classList.add('perm-locked');
        el.setAttribute('aria-disabled', 'true');
        el.setAttribute('title', msg);
        el.dataset.permMsg = msg;
        const tag = el.tagName;
        const type = (el.getAttribute('type') || '').toLowerCase();
        if (tag === 'INPUT' && ['checkbox', 'radio', 'file', 'submit', 'button', 'range', 'color'].includes(type) || tag === 'SELECT') {
            el.disabled = true;
            // Sariling maliit na balot (hindi ang parent) para sa tooltip at toast:
            // hindi naaapektuhan ang ibang control sa parehong lalagyan
            if (!(el.parentElement && el.parentElement.classList.contains('perm-locked-wrap'))) {
                const wrap = document.createElement('span');
                wrap.className = 'perm-locked-wrap';
                wrap.setAttribute('title', msg);
                wrap.dataset.permMsg = msg;
                el.parentNode.insertBefore(wrap, el);
                wrap.appendChild(el);
            }
        } else if (tag === 'INPUT' || tag === 'TEXTAREA') {
            el.readOnly = true;
            el.tabIndex = -1;
        } else if (!el.querySelector('.perm-lock-ico-sm')) {
            el.insertAdjacentHTML('beforeend', LOCK);
        }
        if (tag === 'A' && el.hasAttribute('href')) { el.dataset.permHref = el.getAttribute('href'); el.removeAttribute('href'); el.setAttribute('role', 'link'); }
        // Huwag makapagbukas ng pop-up / dropdown ang naka-lock (Bootstrap data-api)
        if (el.hasAttribute('data-bs-toggle')) { el.dataset.permBsToggle = el.getAttribute('data-bs-toggle'); el.removeAttribute('data-bs-toggle'); }
    }

    function lockView(el, msg) {
        if (el.classList.contains('perm-view-locked')) return;
        el.classList.add('perm-view-locked');
        el.setAttribute('aria-hidden', 'true');
        const note = document.createElement('div');
        note.className = 'perm-view-msg';
        note.setAttribute('role', 'note');
        note.innerHTML = '<span class="perm-lock-ico"><i class="bi bi-lock-fill"></i></span><div><b>You don\'t have permission to view this.</b><small></small></div>';
        note.querySelector('small').textContent = msg;
        el.insertAdjacentElement('afterend', note);
    }

    function lockForm(el, msg) {
        if (el.classList.contains('perm-form-locked')) return;
        el.classList.add('perm-form-locked');
        el.querySelectorAll('input, select, textarea, button[type="submit"], .btn').forEach(c => {
            if (c.matches('[data-bs-dismiss], .btn-close')) return;                // puwede pa ring isara
            lockControl(c, msg);
        });
        if (!el.querySelector(':scope > .perm-form-note')) {
            const note = document.createElement('div');
            note.className = 'perm-form-note';
            note.innerHTML = '<i class="bi bi-lock-fill me-1"></i><span></span>';
            note.querySelector('span').textContent = msg;
            el.prepend(note);
        }
    }

    function gate(el) {
        if (el.dataset.permDone === '1') return;
        const key = deniedKey(el);
        if (!key) return;
        el.dataset.permDone = '1';
        const msg = window.itsmPermMessage(key);
        // Sa sidebar: itago na lang (hindi ipakita ang hindi magagamit)
        const mode = (el.closest && el.closest('#sidebar')) ? 'hide' : (el.getAttribute('data-perm-mode') || '');
        if (mode === 'hide') { el.classList.add('perm-hidden'); return; }
        if (mode === 'view') { lockView(el, msg); return; }
        if (mode === 'form') { lockForm(el, msg); return; }
        lockControl(el, msg);
    }

    window.itsmPermGate = function (root) {
        if (!hasAny) return;
        const r = root || document;
        if (r.nodeType === 1 && (r.hasAttribute('data-perm') || r.hasAttribute('data-perm-any'))) gate(r);
        (r.querySelectorAll ? r.querySelectorAll('[data-perm], [data-perm-any]') : []).forEach(gate);
        tidySidebar();
    };

    /*
     * Sidebar: itago ang kategoryang wala nang laman (lahat ng link sa submenu
     * ay bawal), at ang heading na wala nang link hanggang sa susunod na heading.
     */
    function tidySidebar() {
        const sb = document.getElementById('sidebar');
        if (!sb) return;
        const hidden = el => !!el.closest('.perm-hidden');
        sb.querySelectorAll('.menu-group').forEach(g => {
            const links = [...g.querySelectorAll('.submenu a[href]')];
            if (!links.length) return;
            g.classList.toggle('perm-hidden', links.every(a => a.classList.contains('perm-hidden')));
        });
        const nodes = [...sb.querySelectorAll('.menu-group-title, a[href]')].filter(n => !n.closest('.sidebar-header, .sidebar-footer'));
        nodes.forEach((n, i) => {
            if (!n.classList.contains('menu-group-title')) return;
            let any = false;
            for (let j = i + 1; j < nodes.length && !nodes[j].classList.contains('menu-group-title'); j++) {
                if (!hidden(nodes[j])) { any = true; break; }
            }
            n.classList.toggle('perm-hidden', !any);
        });
    }

    if (!hasAny) return;                                    // walang bawal: walang gagawin

    /* Harangin ang click / Enter / submit sa naka-lock (capture: mauna sa ibang code) */
    let lastToast = 0;
    function block(e) {
        const el = e.target.closest && e.target.closest('.perm-locked, .perm-locked-wrap, .perm-view-locked, .perm-form-locked .perm-locked');
        if (!el) return;
        if (e.type === 'keydown' && !['Enter', ' '].includes(e.key)) return;
        e.preventDefault();
        e.stopImmediatePropagation();
        const msg = el.dataset.permMsg || (el.querySelector('[data-perm-msg]') || {}).dataset?.permMsg || GENERIC;
        const now = Date.now();
        if (now - lastToast > 1200 && window.showToast) { window.showToast(msg, 'warning'); lastToast = now; }
    }
    // Sa window (capture): nauuna pa sa mga listener sa document, gaya ng Bootstrap
    // (data-bs-toggle="modal"), kaya hindi na mabubuksan ang pop-up ng naka-lock na button
    ['click', 'keydown', 'submit', 'dblclick'].forEach(t => window.addEventListener(t, block, true));

    function start() {
        window.itsmPermGate(document);
        new MutationObserver(list => {
            for (const m of list) {
                m.addedNodes.forEach(n => { if (n.nodeType === 1) window.itsmPermGate(n); });
                if (m.type === 'attributes' && m.target.nodeType === 1) { delete m.target.dataset.permDone; gate(m.target); }
            }
        }).observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['data-perm', 'data-perm-any'] });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
