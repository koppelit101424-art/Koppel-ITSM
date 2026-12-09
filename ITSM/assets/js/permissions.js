/*
 * ============================================================================
 *  PERMISSIONS PAGE - Setup + Check access
 * ============================================================================
 *  ANO ITO : 1. Kaliwa: listahan ng Departments / Positions / Users (search,
 *               "With settings only", bilang ng ✓ allow / ✕ deny)
 *            2. Kanan: lahat ng action, naka-grupo ayon sa portal at module.
 *                 Department        -> checkbox: ✓ allow / blank
 *                 Position / User   -> 3-state: blank (inherit) -> ✓ -> ✕
 *               Sa User, ipinapakita sa blank kung ano ang mamanahin at
 *               saan galing ("✓ from Position: Sales Engineer").
 *               Group checkbox bawat module; Find an action; Presets;
 *               Save as preset; Clear all; Save bar na may bilang ng binago.
 *            3. Check access: resulta + dahilan ng bawat action ng isang user.
 *            4. + Add department / position (kahit wala pang user; may babala
 *               kapag may kahawig na pangalan) at Remove ng idinagdag.
 *            5. Positions: hierarchy (drag ⋮⋮ o Alt + ↑ / ↓), parang roles sa
 *               Discord. Kusang naka-save; mas mataas = nasusunod kapag
 *               magkasalungat ang mga role ng isang user.
 *            6. User: Roles (position sa account + dagdag na roles).
 *            7. View as: tingnan ang system na parang ibang role / user.
 *
 *  GAMIT   : <script src="../assets/js/permissions.js"></script>
 *            (admin/organization/permissions.php; kailangan ang
 *             window.PERM_CATALOG, itsmConfirm, showToast, bootstrap)
 *
 *  DATA    : index.php?ajax=perm_subjects | perm_rules | perm_save |
 *            perm_presets | perm_preset_save | perm_preset_delete | perm_check |
 *            perm_subject_add | perm_subject_remove | perm_order_save |
 *            perm_user_roles | perm_preview | perm_view_as
 *
 *  OUTPUT  : Walang return; binubuo ang UI at nagse-save sa server.
 * ============================================================================
 */
(function () {
    const CATALOG = window.PERM_CATALOG || [];
    const root = document.querySelector('.perm-page');
    if (!root) return;

    const $ = sel => root.querySelector(sel);
    const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const toast = (m, t) => { if (window.showToast) window.showToast(m, t || 'success'); };
    const ALL_KEYS = CATALOG.flatMap(p => p.modules.flatMap(m => m.actions.map(a => a.key)));
    const ACTION = {};
    CATALOG.forEach(p => p.modules.forEach(m => m.actions.forEach(a => { ACTION[a.key] = Object.assign({ module: m.label, portal: p.label }, a); })));
    const TYPE_ICON = { view: 'bi-eye', create: 'bi-plus-circle', edit: 'bi-pencil', delete: 'bi-trash', status: 'bi-arrow-repeat',
                        interact: 'bi-chat-dots', export: 'bi-download', print: 'bi-printer', manage: 'bi-sliders' };
    const SCOPE_ICON = { department: 'bi-building', position: 'bi-person-vcard', user: 'bi-person', default: 'bi-globe2' };
    const allowOnly = sc => sc === 'department' || sc === 'default';       // Allow / Not set lang (walang Deny)
    const ENFORCED = new Set(window.PERM_ENFORCED || []);
    /* Badge sa kanan ng pangalan: saang portal ang user (ayon sa user type) */
    function portalBadge(userType) {
        if (!userType) return '';
        const admin = ['admin', 'agent', 'manager'].includes(String(userType).toLowerCase());
        return '<span class="perm-upill perm-upill-' + (admin ? 'admin' : 'user') + '" title="' + esc(String(userType).charAt(0).toUpperCase() + String(userType).slice(1))
             + ' — uses the ' + (admin ? 'Admin' : 'User') + ' portal">' + (admin ? 'Admin portal' : 'User portal') + '</span>';
    }

    /* ---------- AJAX ---------- */
    function get(ajax, params) {
        const q = new URLSearchParams(Object.assign({ ajax }, params || {}));
        return fetch('index.php?' + q.toString(), { credentials: 'same-origin', cache: 'no-store' })
            .then(r => r.json().catch(() => ({})).then(j => {
                if (!r.ok || !j.success) throw new Error(j.message || 'Could not load. Please try again.');
                return j;
            }));
    }
    function post(ajax, data) {
        const fd = new FormData();
        Object.entries(data).forEach(([k, v]) => fd.append(k, v));
        return fetch('index.php?ajax=' + ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(r => r.json().catch(() => ({ message: 'Unexpected reply from the server. Please try again.' }))
                .then(j => ({ ok: r.ok && !!j.success, status: r.status, data: j })));
    }

    /* ---------- Estado ---------- */
    const st = {
        tab: 'setup',
        scope: 'department',
        lists: {},                // scope -> items (department / position)
        subject: null,            // { scope, key, name, ... }
        saved: {},                // key -> 1|0
        draft: {},                // key -> 1|0
        inherited: {},            // key -> { allow, from }   (User lang)
        presets: [],
        sel: new Set(),           // napiling positions (checkbox; para sa Group)
        groups: []                // [{id, name}] (Positions)
    };
    const isDirty = () => changedKeys().length > 0;
    function changedKeys() {
        const keys = new Set([...Object.keys(st.saved), ...Object.keys(st.draft)]);
        return [...keys].filter(k => st.saved[k] !== st.draft[k]);
    }

    /* ======================================================================
     *  TABS: Setup / Check access
     * ==================================================================== */
    root.querySelectorAll('.perm-tab').forEach(btn => btn.addEventListener('click', () => {
        st.tab = btn.dataset.tab;
        root.querySelectorAll('.perm-tab').forEach(b => {
            b.classList.toggle('active', b === btn);
            b.setAttribute('aria-selected', b === btn ? 'true' : 'false');
        });
        root.querySelectorAll('.perm-pane').forEach(p => p.classList.toggle('d-none', p.dataset.pane !== st.tab));
        updateSavebar();
    }));

    /* ======================================================================
     *  KALIWA: listahan ng subject
     * ==================================================================== */
    const listEl = $('#permSubjects');
    const searchEl = $('#permSubjectSearch');
    const onlySetEl = $('#permOnlySet');
    let userTimer = null;

    root.querySelectorAll('.perm-scope').forEach(btn => btn.addEventListener('click', () => {
        if (btn.dataset.scope === st.scope) return;
        st.scope = btn.dataset.scope;
        root.querySelectorAll('.perm-scope').forEach(b => b.classList.toggle('active', b === btn));
        searchEl.value = '';
        searchEl.placeholder = { department: 'Search departments...', position: 'Search positions...', user: 'Search name, position, department...' }[st.scope];
        updateAddBtn();
        loadSubjects();
    }));
    searchEl.addEventListener('input', () => {
        if (st.scope === 'user') { clearTimeout(userTimer); userTimer = setTimeout(loadSubjects, 300); }
        else renderSubjects();
    });
    onlySetEl.addEventListener('change', () => (st.scope === 'user' ? loadSubjects() : renderSubjects()));

    function loadSubjects(force) {
        if (st.scope !== 'user' && st.lists[st.scope] && !force) { renderSubjects(); return Promise.resolve(); }
        listEl.innerHTML = '<div class="perm-loading"><span class="spinner-border spinner-border-sm me-2"></span>Loading...</div>';
        const scope = st.scope;
        const no = st.listReq = (st.listReq || 0) + 1;          // ang pinakahuling request lang ang ipapakita
        const params = scope === 'user' ? { type: 'user', q: searchEl.value.trim(), with_rules: onlySetEl.checked ? 1 : '' } : { type: scope };
        return get('perm_subjects', params).then(j => {
            if (scope !== st.scope || no !== st.listReq) return;
            st.lists[scope] = j.items;
            st.userWithRules = j.with_rules;
            if (scope === 'position') { st.rankedCount = j.ranked || 0; st.groups = j.groups || []; }
            if (j.default) setDefaultBadge(j.default.allow);
            renderSubjects();
        }).catch(err => { listEl.innerHTML = '<div class="perm-loading text-danger">' + esc(err.message) + '</div>'; });
    }

    function renderSubjects() {
        const items = st.lists[st.scope] || [];
        const q = searchEl.value.trim().toLowerCase();
        const shown = st.scope === 'user' ? items : items.filter(it =>
            (!q || it.name.toLowerCase().includes(q)) && (!onlySetEl.checked || it.allow + it.deny > 0));
        $('#permSubjectCount').textContent = st.scope === 'user'
            ? (st.userWithRules ? st.userWithRules + ' with settings' : '')
            : shown.length + ' of ' + items.length;
        if (!shown.length) {
            listEl.innerHTML = '<div class="perm-loading">' + (st.scope === 'user' && !q && !onlySetEl.checked
                ? 'Type a name to find a user.' : 'Nothing found.') + '</div>';
            return;
        }
        const rankable = st.scope === 'position';
        const canDrag = rankable && !q && !onlySetEl.checked;
        updateRankHint(canDrag);
        // Groups: header bago ang unang miyembro; "Other positions" bago ang walang group
        let lastG = null;
        const groups = rankable ? (st.groups || []) : [];
        const groupHead = it => {
            if (!groups.length) return '';
            const g = it.group || 0;
            if (g === lastG) return '';
            lastG = g;
            const gi = groups.find(x => x.id === g);
            const n = shown.filter(x => (x.group || 0) === g).length;
            return '<div class="perm-group-head' + (g ? '' : ' is-other') + '" data-group="' + g + '" tabindex="0" title="' + (g ? 'Group: positions here are above the ones outside groups. Right-click for actions.' : 'Positions not in a group') + '">'
                 + '<i class="bi ' + (g ? 'bi-folder2-open' : 'bi-list-ul') + '"></i><span>' + esc(gi ? gi.name : 'Other positions') + '</span><small>' + n + '</small></div>';
        };
        listEl.innerHTML = shown.map(it => {
            const active = st.subject && st.subject.scope === st.scope && st.subject.key === it.key;
            const xtra = rankable && it.extra ? ' · <span class="perm-extra-tag" title="Users who have this as an extra role">+' + it.extra + ' extra</span>' : '';
            const ulink = (it.users || it.extra)
                ? '<span class="perm-users-link" role="button" tabindex="0" data-users="' + esc(it.key) + '" title="Show the users">' + it.users + ' user' + (it.users === 1 ? '' : 's') + '</span>'
                : it.users + ' users';
            const sub = st.scope === 'user'
                ? esc(it.sub || '—') + (it.active ? '' : ' · <span class="text-danger">inactive</span>')
                : ulink + xtra + (it.users === 0 && !it.extra
                    ? (it.added ? ' · <span class="perm-added-tag">added here</span>' : ' · <span class="text-muted">no users yet</span>') : '');
            const allow = st.scope === 'user' ? null : it.allow;
            const badges = st.scope === 'user'
                ? (it.rules ? '<span class="perm-badge perm-badge-set" title="Has its own settings">' + it.rules + '</span>' : '')
                : (allow ? '<span class="perm-badge perm-badge-allow" title="Allowed actions"><i class="bi bi-check-lg"></i>' + allow + '</span>' : '')
                  + (it.deny ? '<span class="perm-badge perm-badge-deny" title="Denied actions"><i class="bi bi-x-lg"></i>' + it.deny + '</span>' : '');
            const btn = '<button type="button" class="perm-subject' + (active ? ' active' : '') + '" role="option" aria-selected="' + active + '" data-key="' + esc(it.key) + '"'
                 + (canDrag ? ' aria-keyshortcuts="Alt+ArrowUp Alt+ArrowDown"' : '') + '>'
                 + '<span class="perm-subject-txt"><span class="perm-subject-title">' + esc(it.name) + (st.scope === 'user' ? portalBadge(it.user_type) : '') + '</span><span class="perm-subject-sub">' + sub + '</span></span>'
                 + '<span class="perm-subject-badges">' + badges + '</span></button>';
            if (!rankable) return btn;
            const no = items.indexOf(it) + 1;
            const sel = st.sel.has(it.key);
            return groupHead(it)
                 + '<div class="perm-subject-row' + (canDrag ? ' can-drag' : '') + (active ? ' active' : '') + (sel ? ' is-picked' : '') + (it.group ? ' in-group' : '') + '" data-row-key="' + esc(it.key) + '" data-group="' + (it.group || 0) + '">'
                 + '<input type="checkbox" class="form-check-input perm-sel" data-sel="' + esc(it.key) + '"' + (sel ? ' checked' : '') + ' aria-label="Select ' + esc(it.name) + '" title="Select (right-click for actions)">'
                 + (canDrag ? '<span class="perm-drag" title="Drag to change the order (or Alt + ↑ / ↓)"><i class="bi bi-grip-vertical"></i></span>' : '')
                 + '<span class="perm-rank' + (it.rank ? '' : ' is-unranked') + '" title="' + (it.rank ? 'Rank ' + no : 'Not ordered yet (A–Z at the bottom)') + '">' + no + '</span>'
                 + btn + '</div>';
        }).join('');
    }

    /* ======================================================================
     *  HIERARCHY NG POSITIONS (drag & drop, parang roles sa Discord)
     * ==================================================================== */
    /* Tinanggal na ang paliwanag sa itaas ng Positions (⋮⋮ at tooltip na lang) */
    function updateRankHint() {
        $('#permRankHint').classList.add('d-none');
    }
    let dragRow = null;
    let dragStartOrder = '';
    const orderOfDom = () => [...listEl.querySelectorAll('.perm-subject-row')].map(r => r.dataset.rowKey);
    listEl.addEventListener('pointerdown', e => {
        const h = e.target.closest('.perm-drag');
        if (h) h.closest('.perm-subject-row').draggable = true;
    });
    // Pinindot lang (hindi hinila): ibalik para hindi mahila ang ibang bahagi ng row
    listEl.addEventListener('pointerup', () => {
        if (!dragRow) listEl.querySelectorAll('.perm-subject-row[draggable="true"]').forEach(r => { r.draggable = false; });
    });
    listEl.addEventListener('dragstart', e => {
        const row = e.target.closest && e.target.closest('.perm-subject-row');
        if (!row || !row.draggable) { e.preventDefault(); return; }
        dragRow = row;
        dragStartOrder = orderOfDom().join('\n');
        e.dataTransfer.effectAllowed = 'move';
        try { e.dataTransfer.setData('text/plain', row.dataset.rowKey); } catch (_) { /* IE */ }
        requestAnimationFrame(() => row.classList.add('is-dragging'));
        listEl.classList.add('is-sorting');
    });
    listEl.addEventListener('dragover', e => {
        if (!dragRow) return;
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
        // Kusang scroll kapag malapit sa itaas / ibaba
        const box = listEl.getBoundingClientRect();
        if (e.clientY < box.top + 40) listEl.scrollTop -= 12;
        else if (e.clientY > box.bottom - 40) listEl.scrollTop += 12;
        const over = e.target.closest && e.target.closest('.perm-subject-row');
        if (!over || over === dragRow) return;
        const r = over.getBoundingClientRect();
        const after = e.clientY > r.top + r.height / 2;
        if (after ? over.nextElementSibling !== dragRow : over.previousElementSibling !== dragRow) {
            over.insertAdjacentElement(after ? 'afterend' : 'beforebegin', dragRow);
        }
    });
    listEl.addEventListener('drop', e => { if (dragRow) e.preventDefault(); });
    listEl.addEventListener('dragend', () => {
        if (!dragRow) return;
        const row = dragRow;
        dragRow = null;
        row.draggable = false;
        row.classList.remove('is-dragging');
        listEl.classList.remove('is-sorting');
        const order = orderOfDom();
        if (order.join('\n') === dragStartOrder) return;
        // Napunta sa ibang group (o labas ng group)? Ilipat ang miyembro
        let h = row.previousElementSibling;
        while (h && !h.classList.contains('perm-group-head')) h = h.previousElementSibling;
        const was = +row.dataset.group || 0, now = h ? (+h.dataset.group || 0) : was;
        if ((st.groups || []).length && now !== was) {
            const it = itemOf(row.dataset.rowKey);
            groupOp(now ? { op: 'add', id: now, names: JSON.stringify([it.name]) } : { op: 'remove', names: JSON.stringify([it.name]) });
            return;
        }
        applyOrder(order, row.dataset.rowKey);
    });
    // Keyboard: Alt + ↑ / ↓ sa napiling position
    listEl.addEventListener('keydown', e => {
        if (!e.altKey || (e.key !== 'ArrowUp' && e.key !== 'ArrowDown')) return;
        const row = e.target.closest('.perm-subject-row.can-drag');
        if (!row) return;
        e.preventDefault();
        const order = orderOfDom();
        const i = order.indexOf(row.dataset.rowKey);
        const j = e.key === 'ArrowUp' ? i - 1 : i + 1;
        if (j < 0 || j >= order.length) return;
        [order[i], order[j]] = [order[j], order[i]];
        applyOrder(order, row.dataset.rowKey);
        const again = [...listEl.querySelectorAll('.perm-subject-row')].find(r => r.dataset.rowKey === row.dataset.rowKey);
        if (again) again.querySelector('.perm-subject').focus();
    });
    /* Bagong pagkakasunod: ayusin ang listahan, saka i-save (may kaunting antala) */
    let orderTimer = null;
    function applyOrder(order, movedKey) {
        const items = st.lists.position || [];
        const pos = new Map(order.map((k, i) => [k, i]));
        items.sort((a, b) => (pos.has(a.key) ? pos.get(a.key) : 1e9) - (pos.has(b.key) ? pos.get(b.key) : 1e9));
        items.forEach((it, i) => { it.rank = i + 1; });
        st.rankedCount = items.length;
        renderSubjects();
        st.orderMoved = movedKey;
        $('#permRankHintTxt').innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving order...';
        st.orderSaving = true;
        clearTimeout(orderTimer);
        orderTimer = setTimeout(saveOrder, 600);
    }
    function saveOrder(retry) {
        const names = (st.lists.position || []).map(it => it.name);
        post('perm_order_save', { order: JSON.stringify(names), moved: st.orderMoved || '' }).then(res => {
            if (res.status === 429 && !retry) { setTimeout(() => saveOrder(true), 3200); return; }   // parehong laman sa loob ng 3s
            st.orderSaving = false;
            if (!res.ok) { toast(res.data.message || 'Could not save the order.', 'danger'); delete st.lists.position; if (st.scope === 'position') loadSubjects(true); return; }
            $('#permRankHintTxt').innerHTML = '<i class="bi bi-check-circle-fill text-success me-1"></i>Order saved. Higher wins when roles disagree.';
            setTimeout(() => { if (!st.orderSaving) updateRankHint(st.scope === 'position' && !searchEl.value.trim() && !onlySetEl.checked); }, 2500);
            if (st.subject && st.subject.scope === 'position') {
                const it = (st.lists.position || []).find(x => x.key === st.subject.key);
                if (it) { st.subject.rank = it.rank; renderHead(); }
            }
            if (st.subject && st.subject.scope === 'user') refreshUserRoles();
        }).catch(() => { st.orderSaving = false; toast('Could not connect. The order was not saved.', 'danger'); });
    }

    listEl.addEventListener('click', e => {
        const ul = e.target.closest('.perm-users-link');
        if (ul) { e.preventDefault(); e.stopPropagation(); const it = itemOf(ul.dataset.users); openUsers(st.scope, ul.dataset.users, it ? it.name : ul.dataset.users); return; }
        const cb = e.target.closest('.perm-sel');
        if (cb) { if (cb.checked) st.sel.add(cb.dataset.sel); else st.sel.delete(cb.dataset.sel); cb.closest('.perm-subject-row').classList.toggle('is-picked', cb.checked); return; }
        const btn = e.target.closest('.perm-subject');
        if (!btn) return;
        const key = btn.dataset.key;
        if (st.subject && st.subject.scope === st.scope && st.subject.key === key) return;
        confirmLeave().then(ok => { if (ok) openSubject(st.scope, key); });
    });

    function confirmLeave() {
        if (!isDirty()) return Promise.resolve(true);
        return itsmConfirm({
            title: 'Discard unsaved changes?',
            message: 'You changed ' + changedKeys().length + ' permission(s) of ' + st.subject.name + ' without saving.',
            confirmText: 'Discard',
            variant: 'warning'
        });
    }

    /* ======================================================================
     *  KANAN: editor ng isang subject
     * ==================================================================== */
    function openSubject(scope, key) {
        $('#permEmpty').classList.add('d-none');
        $('#permEditor').classList.remove('d-none');
        $('#permMatrix').innerHTML = '<div class="perm-loading"><span class="spinner-border spinner-border-sm me-2"></span>Loading...</div>';
        return get('perm_rules', { scope, key }).then(j => {
            st.subject = Object.assign({ scope }, j.subject);
            st.saved = Object.assign({}, j.rules);
            st.draft = Object.assign({}, j.rules);
            st.inherited = j.inherited || {};
            $('#permFind').value = '';
            renderRoles();
            renderHead();
            renderMatrix();
            renderSubjects();
            $('#permDefaultBtn').classList.toggle('active', scope === 'default');
            updateSavebar();
        }).catch(err => {
            toast(err.message, 'danger');
            $('#permMatrix').innerHTML = '';
        });
    }

    function renderHead() {
        const s = st.subject;
        $('#permSubjectIco').innerHTML = '<i class="bi ' + SCOPE_ICON[s.scope] + '"></i>';
        $('#permSubjectIco').className = 'perm-subject-ico perm-ico-' + s.scope;
        $('#permSubjectName').innerHTML = esc(s.name) + (s.scope === 'user' ? portalBadge(s.user_type) : '');
        let meta = { department: 'Department', position: 'Position', user: 'User', default: 'Everyone' }[s.scope];
        if (s.scope === 'default') {
            $('#permSubjectMeta').innerHTML = 'Everyone · <span class="perm-users-link" role="button" tabindex="0" data-head-users="1">' + s.users + ' active users</span>'
                + ' · Used when nothing is set for the user, their positions or departments.';
            $('#permRemoveBtn').classList.add('d-none');
            $('#permLegend').innerHTML = '';
            $('#permLegend').classList.add('d-none');
            return;
        }
        if (s.scope === 'user') {
            const deps = s.departments || [];
            const dep = deps.length ? 'Department' + (deps.length > 1 ? 's: ' : ': ') + deps.join(', ')
                      : 'Department: ' + (s.department || '—') + ' (not used)';
            meta += ' · ' + dep + (s.company ? ' · ' + s.company : '') + (s.active ? '' : ' · inactive');
        } else {
            if (s.scope === 'position') {
                const total = (st.lists.position || []).length;
                meta += ' · ' + (s.rank ? 'Rank ' + s.rank + (total ? ' of ' + total : '') : 'Not ordered yet');
            }
            meta += ' · ' + s.users + ' user' + (s.users === 1 ? '' : 's') + (s.extra ? ' + ' + s.extra + ' as extra role' : '')
                  + (s.added && !s.users ? ' · added here; applies to users with this exact name' : '');
        }
        $('#permSubjectMeta').textContent = meta;
        if (s.scope !== 'user' && (s.users || s.extra)) {                  // "N users" -> listahan
            $('#permSubjectMeta').innerHTML = esc(meta).replace(esc(s.users + ' user' + (s.users === 1 ? '' : 's')),
                '<span class="perm-users-link" role="button" tabindex="0" data-head-users="1">' + s.users + ' user' + (s.users === 1 ? '' : 's') + '</span>');
        }
        $('#permRemoveBtn').classList.toggle('d-none', !(s.added && !s.users));
        // Walang legend (tooltip na lang sa mga button sa kanan)
        $('#permLegend').innerHTML = '';
        $('#permLegend').classList.add('d-none');
    }

    /* Estado ng isang key: allow | deny | inherit */
    const stateOf = k => (st.draft[k] === 1 ? 'allow' : st.draft[k] === 0 ? 'deny' : 'inherit');

    /* Kaliwa: status lang (hindi kinikliking) -> kita agad kung allow / deny / inherit */
    function cbHtml(k) {
        const s = stateOf(k);
        return '<span class="perm-cb perm-cb-status" data-key="' + k + '" data-state="' + s + '" title="' + esc(statusText(k)) + '" aria-hidden="true"></span>';
    }
    /* Paliwanag ng status (tooltip na lang; wala nang text sa row) */
    function statusText(k) {
        const s = stateOf(k);
        const scope = st.subject.scope;
        if (s === 'allow') return 'Allowed';
        if (s === 'deny') return 'Denied';
        if (scope === 'department') return 'Not set';
        if (scope === 'default') return 'Not set: not allowed when nothing else allows it';
        if (scope === 'position') return 'Inherit (from a lower role, the department or @default)';
        const inh = st.inherited[k];
        if (!inh) return 'Inherit: not set anywhere, so not allowed';
        return 'Inherit: ' + (inh.allow ? 'allowed' : 'denied') + ' by ' + inh.from;
    }
    /* Kanan: mga icon button para palitan (✓ Allow | ↺ Inherit | ✕ Deny; Department: Allow / Not set) */
    function segHtml(k) {
        const s = stateOf(k);
        const a = ACTION[k];
        const dept = allowOnly(st.subject.scope);
        const opts = dept
            ? [['allow', '1', 'bi-check-lg', 'Allow'], ['inherit', '', 'bi-dash-lg', 'Not set']]
            : [['allow', '1', 'bi-check-lg', 'Allow'],
               ['inherit', '', 'bi-arrow-counterclockwise', 'Inherit (' + (st.subject.scope === 'user' ? 'from roles / department' : 'from a lower role or the department') + ')'],
               ['deny', '0', 'bi-x-lg', 'Deny']];                                     // ✓ | ↺ | ✕
        return '<div class="perm-seg" role="radiogroup" aria-label="' + esc(a.module + ': ' + a.label) + '">' + opts.map(([st_, v, ic, t]) =>
            '<button type="button" class="perm-seg-btn perm-seg-' + st_ + (s === st_ ? ' active' : '') + '" role="radio" aria-checked="' + (s === st_) + '"'
            + ' data-set="' + v + '" title="' + esc(t) + '" aria-label="' + esc(t) + '"><i class="bi ' + ic + '"></i></button>').join('') + '</div>';
    }
    /* Text sa kanan: ano ang mangyayari sa user (minana / resulta) */
    function noteHtml(k) {
        const s = stateOf(k);
        const scope = st.subject.scope;
        if (s === 'allow') return '<span class="perm-note perm-note-allow">Allowed</span>';
        if (s === 'deny') return '<span class="perm-note perm-note-deny">Denied</span>';
        if (scope === 'department') return '<span class="perm-note">Not set</span>';
        if (scope === 'default') return '<span class="perm-note">Not set → not allowed</span>';
        if (scope === 'position') return '<span class="perm-note">Inherit · lower role / department</span>';
        const inh = st.inherited[k];
        if (!inh) return '<span class="perm-note">Inherit · not set → <b>not allowed</b></span>';
        return '<span class="perm-note perm-note-inh-' + (inh.allow ? 'allow' : 'deny') + '">Inherit · <i class="bi ' + (inh.allow ? 'bi-check-lg' : 'bi-x-lg') + '"></i>'
             + (inh.allow ? 'allowed' : 'denied') + ' by ' + esc(inh.from) + '</span>';
    }

    /*
     * TABS: User Portal | Admin Portal (magkatabi; isa lang ang nakikita).
     * Naaalala ang huling pinili (localStorage "itsmPermPortalTab").
     */
    /*
     * Aling portal ang ipapakita: sa isang USER, ayon sa user type niya
     * (user -> User Portal; admin / agent / manager -> Admin Portal).
     * Sa Department / Position: pareho (halo-halo ang user type).
     */
    const ADMIN_TYPES = ['admin', 'agent', 'manager'];
    function portalsFor(userType) {
        if (!userType) return CATALOG;
        const want = ADMIN_TYPES.includes(String(userType).toLowerCase()) ? 'admin' : 'user';
        const list = CATALOG.filter(p => p.id === want);
        return list.length ? list : CATALOG;
    }
    const subjectPortals = () => portalsFor(st.subject && st.subject.scope === 'user' ? (st.subject.user_type || '') : '');
    let portalTab = CATALOG.length ? CATALOG[0].id : '';
    try { const t = localStorage.getItem('itsmPermPortalTab'); if (CATALOG.some(p => p.id === t)) portalTab = t; } catch (e) { /* */ }
    function tabsHtml() {
        const shown = subjectPortals();
        if (!shown.some(p => p.id === portalTab)) portalTab = shown[0].id;      // hal. user -> User Portal
        return '<div class="perm-ptabs" role="tablist" aria-label="Portal">' + shown.map(p =>
            '<button type="button" class="perm-ptab' + (p.id === portalTab ? ' active' : '') + '" role="tab" data-ptab="' + p.id + '"'
            + ' aria-selected="' + (p.id === portalTab) + '"><i class="bi ' + p.icon + '"></i>' + esc(p.label)
            + '<span class="perm-ptab-n" data-ptab-n="' + p.id + '"></span><span class="perm-ptab-dot d-none" data-ptab-dot="' + p.id + '" title="Unsaved changes"></span></button>').join('')
            + '</div>';
    }
    function showPortal(id) {
        portalTab = id;
        try { localStorage.setItem('itsmPermPortalTab', id); } catch (e) { /* */ }
        $('#permMatrix').querySelectorAll('.perm-ptab').forEach(b => {
            const on = b.dataset.ptab === id;
            b.classList.toggle('active', on);
            b.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        applyFind();
    }
    /* Bilang sa tab: ilang allowed (o ilang tugma kapag may hinahanap) + tuldok kapag may hindi pa naka-save */
    function refreshTabs() {
        const q = $('#permFind') ? $('#permFind').value.trim() : '';
        CATALOG.forEach(p => {
            const keys = p.modules.flatMap(m => m.actions.map(a => a.key));
            const n = $('#permMatrix').querySelector('[data-ptab-n="' + p.id + '"]');
            if (n) {
                if (q) {
                    const hits = $('#permMatrix').querySelectorAll('.perm-portal[data-portal="' + p.id + '"] .perm-row:not(.d-none)').length;
                    n.textContent = hits + ' found';
                    n.classList.toggle('is-zero', !hits);
                } else {
                    const allow = keys.filter(k => st.draft[k] === 1).length;
                    n.textContent = allow + '/' + keys.length;
                    n.classList.toggle('is-zero', !allow);
                }
            }
            const dot = $('#permMatrix').querySelector('[data-ptab-dot="' + p.id + '"]');
            if (dot) dot.classList.toggle('d-none', !keys.some(k => st.saved[k] !== st.draft[k]));
        });
    }
    $('#permMatrix').addEventListener('click', e => {
        const t = e.target.closest('.perm-ptab');
        if (t) showPortal(t.dataset.ptab);
    });

    function renderMatrix() {
        const html = tabsHtml() + subjectPortals().map(p => '<div class="perm-portal" data-portal="' + p.id + '">'
            + '<div class="perm-portal-head"><i class="bi ' + p.icon + '"></i>' + esc(p.label)
            +   '<label class="perm-enf perm-enf-all ms-auto" title="Turn Enforce ON / OFF for every module of the ' + esc(p.label) + '">'
            +     '<input type="checkbox" class="form-check-input perm-enf-all-input" role="switch" data-portal="' + p.id + '">'
            +     '<span>Enforce all</span><small class="perm-enf-all-n" data-portal-n="' + p.id + '"></small></label></div>'
            + p.modules.map(m => '<div class="perm-module" data-module="' + m.id + '">'
                + '<div class="perm-module-head">'
                +   '<button type="button" class="perm-cb perm-group-cb" data-group="' + m.id + '" title="Tick or clear all in ' + esc(m.label) + '"></button>'
                +   '<i class="bi ' + m.icon + ' perm-module-ico"></i><span class="perm-module-name">' + esc(m.label) + '</span>'
                +   '<span class="perm-portal-pill perm-portal-' + p.id + '" title="These actions apply in the ' + esc(p.label) + '">' + esc(p.label.replace(' Portal', '')) + ' portal</span>'
                +   '<span class="perm-module-count" data-count="' + m.id + '"></span>'
                +   '<label class="perm-enf" title="Enforce: when ON, only allowed people can use ' + esc(m.label) + '">'
                +     '<input type="checkbox" class="form-check-input perm-enf-input" role="switch" data-enf="' + m.id + '"' + (ENFORCED.has(m.id) ? ' checked' : '') + '>'
                +     '<span>Enforce</span></label>'
                +   (!allowOnly(st.subject.scope)
                        ? '<div class="dropdown ms-1"><button type="button" class="perm-module-more" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More for ' + esc(m.label) + '"><i class="bi bi-three-dots"></i></button>'
                          + '<ul class="dropdown-menu dropdown-menu-end shadow-sm">'
                          + '<li><button type="button" class="dropdown-item" data-bulk="allow" data-group="' + m.id + '"><i class="bi bi-check-lg me-2 text-primary"></i>Allow all</button></li>'
                          + '<li><button type="button" class="dropdown-item" data-bulk="deny" data-group="' + m.id + '"><i class="bi bi-x-lg me-2 text-danger"></i>Deny all</button></li>'
                          + '<li><button type="button" class="dropdown-item" data-bulk="inherit" data-group="' + m.id + '"><i class="bi bi-arrow-counterclockwise me-2"></i>Inherit all</button></li></ul></div>'
                        : '')
                + '</div>'
                + m.actions.map(a => '<div class="perm-row" data-key="' + a.key + '" data-find="' + esc((m.label + ' ' + a.label + ' ' + a.hint + ' ' + a.type).toLowerCase()) + '">'
                    + cbHtml(a.key)
                    + '<div class="perm-row-txt"><span class="perm-row-label">' + esc(a.label) + '</span><span class="perm-row-hint">' + esc(a.hint) + '</span></div>'
                    + '<span class="perm-type perm-type-' + a.type + '" title="' + esc(a.type) + '"><i class="bi ' + (TYPE_ICON[a.type] || 'bi-dot') + '"></i>' + esc(a.type === 'status' ? 'update' : a.type) + '</span>'
                    + segHtml(a.key)
                    + '</div>').join('')
                + '</div>').join('')
            + '</div>').join('');
        $('#permMatrix').innerHTML = html;
        refreshGroups();
        applyFind();
        renderEnfSummary();
    }

    function refreshRow(k) {
        const row = $('#permMatrix').querySelector('.perm-row[data-key="' + k + '"]');
        if (!row) return;
        row.querySelector('.perm-cb').outerHTML = cbHtml(k);
        row.querySelector('.perm-seg').outerHTML = segHtml(k);
        row.classList.toggle('is-changed', st.saved[k] !== st.draft[k]);
    }
    function refreshGroups() {
        setTimeout(refreshTabs, 0);
        CATALOG.forEach(p => p.modules.forEach(m => {
            const keys = m.actions.map(a => a.key);
            const allow = keys.filter(k => st.draft[k] === 1).length;
            const deny = keys.filter(k => st.draft[k] === 0).length;
            const g = $('#permMatrix').querySelector('.perm-group-cb[data-group="' + m.id + '"]');
            if (g) {
                const state = allow === keys.length ? 'allow' : (allow || deny) ? 'partial' : 'inherit';
                g.dataset.state = state;
                g.setAttribute('role', 'checkbox');
                g.setAttribute('aria-checked', state === 'allow' ? 'true' : state === 'partial' ? 'mixed' : 'false');
                g.setAttribute('aria-label', 'All in ' + m.label);
            }
            const c = $('#permMatrix').querySelector('[data-count="' + m.id + '"]');
            if (c) c.innerHTML = (allow ? '<span class="perm-badge perm-badge-allow"><i class="bi bi-check-lg"></i>' + allow + '</span>' : '')
                               + (deny ? '<span class="perm-badge perm-badge-deny"><i class="bi bi-x-lg"></i>' + deny + '</span>' : '')
                               + '<span class="perm-module-total">of ' + keys.length + '</span>';
        }));
        const allow = ALL_KEYS.filter(k => st.draft[k] === 1).length;
        const deny = ALL_KEYS.filter(k => st.draft[k] === 0).length;
        $('#permSummary').innerHTML = '<span class="perm-badge perm-badge-allow"><i class="bi bi-check-lg"></i>' + allow + ' allowed</span>'
            + (!allowOnly(st.subject.scope) ? '<span class="perm-badge perm-badge-deny"><i class="bi bi-x-lg"></i>' + deny + ' denied</span>' : '');
    }

    function setKey(k, v) {
        if (v === null || v === undefined) delete st.draft[k]; else st.draft[k] = v;
        refreshRow(k);
    }
    /* Susunod na estado kapag kinlik: dept ✓<->blank; iba: blank -> ✓ -> ✕ -> blank */
    function nextState(k) {
        const s = stateOf(k);
        if (allowOnly(st.subject.scope)) return s === 'allow' ? null : 1;
        return s === 'inherit' ? 1 : s === 'allow' ? 0 : null;
    }

    $('#permMatrix').addEventListener('click', e => {
        const bulk = e.target.closest('[data-bulk]');
        if (bulk) {
            const mod = findModule(bulk.dataset.group);
            const v = { allow: 1, deny: 0, inherit: null }[bulk.dataset.bulk];
            mod.actions.forEach(a => setKey(a.key, v));
            afterChange();
            return;
        }
        const group = e.target.closest('.perm-group-cb');
        if (group) {
            const mod = findModule(group.dataset.group);
            const allAllow = mod.actions.every(a => st.draft[a.key] === 1);
            mod.actions.forEach(a => setKey(a.key, allAllow ? null : 1));
            afterChange();
            return;
        }
        // Ang mga button sa kanan lang ang nagpapalit (ang checkbox sa kaliwa ay status lang)
        const seg = e.target.closest('.perm-seg-btn');
        if (seg) {
            const row = seg.closest('.perm-row');
            const k = row.dataset.key;
            const v = seg.dataset.set === '' ? null : Number(seg.dataset.set);
            setKey(k, v);
            afterChange();
            const again = row.querySelector('.perm-seg-btn[data-set="' + seg.dataset.set + '"]');
            if (again) again.focus();
        }
    });
    // Keyboard: Space / Enter sa row ay parang click (ang .perm-cb ay button na)
    function findModule(id) {
        for (const p of CATALOG) for (const m of p.modules) if (m.id === id) return m;
        return { actions: [] };
    }
    function afterChange() {
        refreshGroups();
        updateSavebar();
    }

    /* ---------- Find an action ---------- */
    function applyFind() {
        const q = $('#permFind').value.trim().toLowerCase();
        $('#permMatrix').querySelectorAll('.perm-module').forEach(mod => {
            let any = false;
            mod.querySelectorAll('.perm-row').forEach(r => {
                const ok = !q || r.dataset.find.includes(q);
                r.classList.toggle('d-none', !ok);
                any = any || ok;
            });
            mod.classList.toggle('d-none', !any);
        });
        $('#permMatrix').querySelectorAll('.perm-portal').forEach(p =>
            p.classList.toggle('d-none', p.dataset.portal !== portalTab));
        // Walang tugma sa tab na ito pero meron sa kabila: sabihin
        const cur = $('#permMatrix').querySelector('.perm-portal[data-portal="' + portalTab + '"]');
        let none = $('#permMatrix').querySelector('.perm-ptab-empty');
        if (cur && q && !cur.querySelector('.perm-module:not(.d-none)')) {
            if (!none) { none = document.createElement('div'); none.className = 'perm-ptab-empty'; cur.after(none); }
            none.textContent = 'No action here matches "' + q + '". Check the other portal tab.';
            none.classList.remove('d-none');
        } else if (none) none.classList.add('d-none');
        refreshTabs();
    }
    $('#permFind').addEventListener('input', applyFind);

    /* ======================================================================
     *  SAVE BAR
     * ==================================================================== */
    function updateSavebar() {
        const n = st.subject ? changedKeys().length : 0;
        $('#permSavebar').classList.toggle('show', n > 0 && st.tab === 'setup');
        $('#permDirtyText').textContent = n + ' unsaved change' + (n === 1 ? '' : 's') + (st.subject ? ' · ' + st.subject.name : '');
    }
    $('#permDiscardBtn').addEventListener('click', () => {
        st.draft = Object.assign({}, st.saved);
        renderMatrix();
        updateSavebar();
    });
    $('#permSaveBtn').addEventListener('click', save);
    function save() {
        if (!st.subject || !isDirty()) return;
        const btn = $('#permSaveBtn');
        const spin = btn.querySelector('.spinner-border');
        btn.disabled = true;
        spin.classList.remove('d-none');
        const subject = st.subject;
        const draft = Object.assign({}, st.draft);
        post('perm_save', { scope: subject.scope, key: subject.key, rules: JSON.stringify(draft) }).then(res => {
            if (!res.ok) { toast(res.data.message || 'Could not save. Please try again.', res.status === 429 ? 'warning' : 'danger'); return; }
            if (st.subject !== subject) return;
            st.saved = draft;
            renderMatrix();
            updateSavebar();
            toast(res.data.message || 'Saved.');
            // Bagong bilang sa listahan
            if (subject.scope === 'default') setDefaultBadge(Object.values(draft).filter(v => v === 1).length);
            else if (subject.scope === 'user') loadSubjects(); else { delete st.lists[subject.scope]; if (st.scope === subject.scope) loadSubjects(true); }
        }).catch(() => toast('Could not connect. Please check your internet and try again.', 'danger'))
          .finally(() => { btn.disabled = false; spin.classList.add('d-none'); });
    }
    document.addEventListener('keydown', e => {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's' && st.tab === 'setup' && isDirty()) { e.preventDefault(); save(); }
    });
    window.addEventListener('beforeunload', e => { if (isDirty()) { e.preventDefault(); e.returnValue = ''; } });

    /* ======================================================================
     *  CLEAR ALL + PRESETS
     * ==================================================================== */
    $('#permClearBtn').addEventListener('click', () => {
        if (!st.subject) return;
        itsmConfirm({
            title: 'Clear all settings?',
            message: 'Every box of ' + st.subject.name + ' goes back to ' + (allowOnly(st.subject.scope) ? 'not set' : 'inherit') + '. Nothing is saved until you click Save changes.',
            confirmText: 'Clear all',
            variant: 'warning'
        }).then(ok => { if (ok) { st.draft = {}; renderMatrix(); updateSavebar(); } });
    });

    function loadPresets() {
        return get('perm_presets').then(j => { st.presets = j.items; renderPresets(); })
            .catch(err => { $('#permPresetMenu').innerHTML = '<li class="dropdown-item-text text-danger small">' + esc(err.message) + '</li>'; });
    }
    function renderPresets() {
        const item = p => '<li class="perm-preset-item"><button type="button" class="dropdown-item" data-preset="' + esc(p.id) + '">'
            + '<span class="perm-preset-name">' + esc(p.name) + ' <span class="perm-preset-n">' + p.perms.length + '</span></span>'
            + '<span class="perm-preset-desc">' + esc(p.description || '') + (p.by ? ' · by ' + esc(p.by) : '') + '</span></button>'
            + (p.builtin ? '' : '<button type="button" class="perm-preset-del" data-del-preset="' + esc(p.id) + '" title="Delete preset" aria-label="Delete preset ' + esc(p.name) + '"><i class="bi bi-trash"></i></button>')
            + '</li>';
        const builtin = st.presets.filter(p => p.builtin);
        const custom = st.presets.filter(p => !p.builtin);
        $('#permPresetMenu').innerHTML = '<li><h6 class="dropdown-header">Built-in</h6></li>' + builtin.map(item).join('')
            + '<li><hr class="dropdown-divider"></li><li><h6 class="dropdown-header">Your presets</h6></li>'
            + (custom.length ? custom.map(item).join('') : '<li class="dropdown-item-text text-muted small">None yet. Use "Save as preset".</li>');
    }
    $('#permPresetMenu').addEventListener('click', e => {
        const del = e.target.closest('[data-del-preset]');
        if (del) {
            e.stopPropagation();
            const p = st.presets.find(x => x.id === del.dataset.delPreset);
            itsmConfirm({
                title: 'Delete preset?', message: 'Settings already saved to departments, positions or users are not changed.',
                items: [p ? p.name : ''], confirmText: 'Delete', variant: 'danger',
                onConfirm: () => post('perm_preset_delete', { id: del.dataset.delPreset }).then(res => {
                    if (!res.ok) throw new Error(res.data.message || 'Could not delete the preset.');
                    toast(res.data.message);
                })
            }).then(ok => { if (ok) loadPresets(); });
            return;
        }
        const btn = e.target.closest('[data-preset]');
        if (!btn || !st.subject) return;
        const p = st.presets.find(x => x.id === btn.dataset.preset);
        if (!p) return;
        itsmConfirm({
            title: 'Apply "' + p.name + '"?',
            message: 'This replaces the current boxes of ' + st.subject.name + ': ' + p.perms.length + ' action(s) become Allowed, and everything else goes back to '
                   + (st.subject.scope === 'department' ? 'not set' : 'inherit') + '. Review it, then click Save changes.',
            confirmText: 'Apply preset',
            variant: 'primary'
        }).then(ok => {
            if (!ok) return;
            st.draft = {};
            p.perms.forEach(k => { if (ACTION[k]) st.draft[k] = 1; });
            renderMatrix();
            updateSavebar();
        });
    });

    const presetModalEl = document.getElementById('permPresetModal');
    const presetModal = window.bootstrap ? bootstrap.Modal.getOrCreateInstance(presetModalEl) : null;
    $('#permSavePresetBtn').addEventListener('click', () => {
        if (!st.subject) return;
        const allowed = ALL_KEYS.filter(k => st.draft[k] === 1);
        if (!allowed.length) { toast('Tick at least one action first.', 'warning'); return; }
        document.getElementById('permPresetInfo').textContent = 'The ' + allowed.length + ' allowed action(s) of ' + st.subject.name
            + ' will be saved. Denied boxes are not part of a preset.';
        const name = document.getElementById('permPresetName');
        name.value = '';
        name.classList.remove('is-invalid');
        document.getElementById('permPresetDesc').value = '';
        presetModal.show();
        setTimeout(() => name.focus(), 300);
    });
    document.getElementById('permPresetForm').addEventListener('submit', e => {
        e.preventDefault();
        const name = document.getElementById('permPresetName');
        const err = document.getElementById('permPresetNameErr');
        name.classList.remove('is-invalid');
        if (!name.value.trim()) { name.classList.add('is-invalid'); err.textContent = 'Enter a preset name.'; return; }
        const perms = ALL_KEYS.filter(k => st.draft[k] === 1);
        post('perm_preset_save', { name: name.value.trim(), description: document.getElementById('permPresetDesc').value.trim(), perms: JSON.stringify(perms) })
            .then(res => {
                if (!res.ok) {
                    if (res.data.errors && res.data.errors.name) { name.classList.add('is-invalid'); err.textContent = res.data.errors.name; }
                    else toast(res.data.message || 'Could not save the preset.', 'danger');
                    return;
                }
                presetModal.hide();
                toast(res.data.message);
                loadPresets();
            }).catch(() => toast('Could not connect. Please try again.', 'danger'));
    });

    /* ======================================================================
     *  CHECK ACCESS
     * ==================================================================== */
    const chkSearch = $('#permCheckSearch');
    const chkResults = $('#permCheckResults');
    let chkTimer = null;
    let chkData = null;
    chkSearch.addEventListener('input', () => {
        clearTimeout(chkTimer);
        const q = chkSearch.value.trim();
        if (q.length < 2) { chkResults.classList.add('d-none'); return; }
        chkTimer = setTimeout(() => get('perm_subjects', { type: 'user', q }).then(j => {
            chkResults.innerHTML = j.items.length ? j.items.map(u => '<button type="button" class="perm-check-hit" data-id="' + esc(u.key) + '">'
                + '<b>' + esc(u.name) + portalBadge(u.user_type) + '</b><small>' + esc(u.sub || '—') + (u.active ? '' : ' · inactive') + '</small></button>').join('')
                : '<div class="perm-loading">No users found.</div>';
            chkResults.classList.remove('d-none');
        }).catch(err => toast(err.message, 'danger')), 300);
    });
    chkResults.addEventListener('click', e => {
        const hit = e.target.closest('.perm-check-hit');
        if (!hit) return;
        chkResults.classList.add('d-none');
        chkSearch.value = hit.querySelector('b').textContent;
        runCheck(hit.dataset.id);
    });
    document.addEventListener('click', e => { if (!e.target.closest('.perm-check-find')) chkResults.classList.add('d-none'); });
    $('#permCheckAllowedOnly').addEventListener('change', renderCheck);

    function runCheck(id) {
        $('#permCheckBody').innerHTML = '<div class="perm-loading"><span class="spinner-border spinner-border-sm me-2"></span>Checking...</div>';
        get('perm_check', { user_id: id }).then(j => { chkData = j; renderCheck(); })
            .catch(err => { $('#permCheckBody').innerHTML = '<div class="perm-loading text-danger">' + esc(err.message) + '</div>'; });
    }
    function renderCheck() {
        if (!chkData) return;
        const u = chkData.user;
        const perms = chkData.perms;
        const onlyAllowed = $('#permCheckAllowedOnly').checked;
        const allowed = ALL_KEYS.filter(k => perms[k] && perms[k].allow).length;
        const SRC = { user: 'User', position: 'Position', department: 'Department', default: '@default', none: 'Not set' };
        let html = '<div class="perm-check-user">'
            + '<span class="perm-subject-ico perm-ico-user"><i class="bi bi-person"></i></span>'
            + '<div class="flex-grow-1 min-w-0"><div class="perm-subject-name">' + esc(u.name) + portalBadge(u.user_type) + (u.is_active ? '' : ' <span class="badge text-bg-secondary">inactive</span>') + '</div>'
            + '<div class="perm-subject-meta">Roles: ' + ((u.roles || []).length ? u.roles.map(r => esc(r.name) + (r.primary ? '' : ' <small>(extra)</small>')).join(' <i class="bi bi-chevron-right perm-gt"></i> ') : '— (no position)')
            + ' · ' + ((u.departments || []).length > 1 ? 'Departments: ' + u.departments.map(esc).join(', ') : 'Department: ' + esc(u.department || '—') + (u.department_used ? '' : ' (not used)'))
            + ' · ' + esc(u.user_type) + '</div></div>'
            + '<div class="perm-summary"><span class="perm-badge perm-badge-allow"><i class="bi bi-check-lg"></i>' + allowed + ' of ' + ALL_KEYS.length + ' allowed</span></div>'
            + '<button type="button" class="btn btn-sm btn-outline-primary" data-va-user="' + u.id + '" data-va-name="' + esc(u.name) + '"><i class="bi bi-eye me-1"></i>View as</button>'
            + '<button type="button" class="btn btn-sm btn-outline-primary" data-edit-user="' + u.id + '"><i class="bi bi-pencil me-1"></i>Edit this user</button>'
            + '</div>';
        if (u.user_type === 'admin') html += '<div class="perm-banner perm-banner-soft"><i class="bi bi-shield-check"></i><div>This user is an <b>admin</b>. Today, admins can do everything regardless of these settings.</div></div>';
        portalsFor(u.user_type).forEach(p => {
            const mods = p.modules.map(m => {
                const rows = m.actions.filter(a => !onlyAllowed || perms[a.key].allow).map(a => {
                    const r = perms[a.key];
                    return '<tr><td class="perm-ck-action">' + esc(a.label) + '<small>' + esc(a.hint) + '</small></td>'
                        + '<td><span class="perm-result ' + (r.allow ? 'is-allow' : 'is-deny') + '"><i class="bi ' + (r.allow ? 'bi-check-circle-fill' : 'bi-x-circle') + '"></i>' + (r.allow ? 'Allowed' : 'Not allowed') + '</span></td>'
                        + '<td><span class="perm-lvl perm-lvl-' + r.source + '">' + SRC[r.source] + '</span> <span class="perm-ck-from">' + esc(r.source === 'none' ? 'no setting anywhere' : r.from) + '</span></td></tr>';
                }).join('');
                return rows ? '<tr class="perm-ck-mod"><th colspan="3"><i class="bi ' + m.icon + ' me-2"></i>' + esc(m.label) + '</th></tr>' + rows : '';
            }).join('');
            if (mods) html += '<div class="perm-portal-head mt-3"><i class="bi ' + p.icon + '"></i>' + esc(p.label) + '</div>'
                + '<div class="table-responsive"><table class="table table-sm perm-ck-table align-middle mb-0"><thead><tr><th>Action</th><th>Result</th><th>Decided by</th></tr></thead><tbody>' + mods + '</tbody></table></div>';
        });
        if (onlyAllowed && !allowed) html += '<div class="perm-loading">This user is not allowed to do anything yet.</div>';
        $('#permCheckBody').innerHTML = html;
    }
    $('#permCheckBody').addEventListener('click', e => {
        const va = e.target.closest('[data-va-user]');
        if (va) { openViewAs({ user: { id: va.dataset.vaUser, name: va.dataset.vaName, user_type: chkData && chkData.user ? chkData.user.user_type : '' } }); return; }
        const b = e.target.closest('[data-edit-user]');
        if (!b) return;
        confirmLeave().then(ok => {
            if (!ok) return;
            root.querySelector('.perm-tab[data-tab="setup"]').click();
            root.querySelector('.perm-scope[data-scope="user"]').click();
            searchEl.value = chkData.user.name;
            loadSubjects().then(() => openSubject('user', String(b.dataset.editUser)));
        });
    });


    /* ======================================================================
     *  + ADD DEPARTMENT / POSITION  (+ Remove ng idinagdag na wala pang user)
     * ==================================================================== */
    const addBtn = $('#permAddBtn');
    const addModalEl = document.getElementById('permAddModal');
    const addModal = window.bootstrap ? bootstrap.Modal.getOrCreateInstance(addModalEl) : null;
    const addName = document.getElementById('permAddName');
    function updateAddBtn() {
        const show = st.scope !== 'user';
        addBtn.classList.toggle('d-none', !show);
        const what = st.scope === 'position' ? 'position' : 'department';
        addBtn.title = 'Add a ' + what;
        addBtn.setAttribute('aria-label', 'Add a ' + what);
    }
    updateAddBtn();
    addBtn.addEventListener('click', () => {
        const what = st.scope === 'position' ? 'Position' : 'Department';
        document.getElementById('permAddTitle').innerHTML = '<i class="bi bi-plus-lg me-2"></i>Add ' + what.toLowerCase();
        document.getElementById('permAddLabel').innerHTML = what + ' name <span class="text-danger">*</span>';
        addName.placeholder = st.scope === 'position' ? 'e.g., Junior Purchaser' : 'e.g., Business Development';
        addName.value = searchEl.value.trim();
        addName.classList.remove('is-invalid');
        document.getElementById('permAddList').innerHTML = (st.lists[st.scope] || []).map(it => '<option value="' + esc(it.name) + '">').join('');
        showSimilar();
        confirmLeave().then(ok => { if (ok) { addModal.show(); setTimeout(() => addName.focus(), 300); } });
    });
    /* Babala kapag may kahawig na (para iwas doble gaya ng "IT Department" at "I.T Department") */
    function norm(v) { return String(v).toLowerCase().replace(/[^a-z0-9]/g, ''); }
    function showSimilar() {
        const box = document.getElementById('permAddSimilar');
        const q = norm(addName.value);
        const hits = q.length < 2 ? [] : (st.lists[st.scope] || []).filter(it => {
            const n = norm(it.name);
            return n === q || (q.length >= 3 && (n.includes(q) || q.includes(n)));
        }).slice(0, 5);
        box.classList.toggle('d-none', !hits.length);
        box.innerHTML = hits.length ? '<i class="bi bi-exclamation-triangle me-1"></i>Similar names already exist: '
            + hits.map(h => '<button type="button" class="perm-similar" data-open="' + esc(h.key) + '">' + esc(h.name) + ' <small>(' + h.users + ')</small></button>').join(' ')
            + '<div class="small mt-1">Click one to open it instead.</div>' : '';
    }
    addName.addEventListener('input', () => { addName.classList.remove('is-invalid'); showSimilar(); });
    document.getElementById('permAddSimilar').addEventListener('click', e => {
        const b = e.target.closest('[data-open]');
        if (!b) return;
        addModal.hide();
        openSubject(st.scope, b.dataset.open);
    });
    document.getElementById('permAddForm').addEventListener('submit', e => {
        e.preventDefault();
        const name = addName.value.trim();
        const err = document.getElementById('permAddErr');
        if (!name) { addName.classList.add('is-invalid'); err.textContent = 'Enter a name.'; return; }
        const btn = document.getElementById('permAddSave');
        const spin = btn.querySelector('.spinner-border');
        btn.disabled = true;
        spin.classList.remove('d-none');
        const scope = st.scope;
        post('perm_subject_add', { scope, name }).then(res => {
            if (!res.ok) {
                if (res.data.errors && res.data.errors.name) { addName.classList.add('is-invalid'); err.textContent = res.data.errors.name; }
                else toast(res.data.message || 'Could not add. Please try again.', 'danger');
                return;
            }
            addModal.hide();
            toast(res.data.message, res.data.exists ? 'info' : 'success');
            searchEl.value = '';
            delete st.lists[scope];
            loadSubjects(true).then(() => openSubject(scope, res.data.key));
        }).catch(() => toast('Could not connect. Please try again.', 'danger'))
          .finally(() => { btn.disabled = false; spin.classList.add('d-none'); });
    });

    $('#permRemoveBtn').addEventListener('click', () => {
        const s = st.subject;
        if (!s || !s.added) return;
        itsmConfirm({
            title: 'Remove this ' + s.scope + '?',
            message: 'It was added on this page and has no users yet. Its permission settings are removed too.'
                   + (s.extra ? ' ' + s.extra + ' user(s) have it as an extra role; it will be removed from them.' : ''),
            items: [s.name],
            confirmText: 'Remove',
            variant: 'danger',
            onConfirm: () => post('perm_subject_remove', { scope: s.scope, key: s.key }).then(res => {
                if (!res.ok) throw new Error(res.data.message || 'Could not remove.');
                toast(res.data.message);
            })
        }).then(ok => {
            if (!ok) return;
            st.subject = null; st.saved = {}; st.draft = {};
            $('#permEditor').classList.add('d-none');
            $('#permEmpty').classList.remove('d-none');
            updateSavebar();
            delete st.lists[s.scope];
            if (st.scope === s.scope) loadSubjects(true);
        });
    });


    /* ======================================================================
     *  ENFORCE SWITCH (bawat module; para sa LAHAT, hindi lang sa subject)
     * ==================================================================== */
    function moduleInfo(id) {
        for (const p of CATALOG) for (const m of p.modules) if (m.id === id) return { portal: p, mod: m };
        return null;
    }
    function renderEnfSummary() {
        const names = [];
        CATALOG.forEach(p => p.modules.forEach(m => { if (ENFORCED.has(m.id)) names.push(p.label.replace(' Portal', '') + ' › ' + m.label); }));
        // Maikli: bilang bawat portal; buong listahan sa tooltip
        $('#permEnfSummary').innerHTML = 'Enforced: ' + CATALOG.map(p => {
            const n = p.modules.filter(m => ENFORCED.has(m.id)).length;
            return '<b title="' + esc(p.modules.filter(m => ENFORCED.has(m.id)).map(m => m.label).join(', ') || 'None') + '">'
                 + esc(p.label.replace(' Portal', '')) + ' ' + n + '/' + p.modules.length + '</b>';
        }).join(' · ') + '.';
        root.querySelectorAll('.perm-enf-input').forEach(i => { i.checked = ENFORCED.has(i.dataset.enf); i.closest('.perm-module').classList.toggle('is-enforced', i.checked); });
        // Enforce all: ON kapag lahat; "kalahati" kapag ilan lang
        CATALOG.forEach(p => {
            const n = p.modules.filter(m => ENFORCED.has(m.id)).length;
            root.querySelectorAll('.perm-enf-all-input[data-portal="' + p.id + '"]').forEach(i => {
                i.checked = n === p.modules.length;
                i.indeterminate = n > 0 && n < p.modules.length;
                i.closest('.perm-enf-all').classList.toggle('is-on', n > 0);
            });
            root.querySelectorAll('[data-portal-n="' + p.id + '"]').forEach(el => { el.textContent = n + '/' + p.modules.length; });
        });
    }
    /* Enforce all ng isang portal (may babala bago i-ON) */
    $('#permMatrix').addEventListener('change', e => {
        const input = e.target.closest('.perm-enf-all-input');
        if (!input) return;
        const pid = input.dataset.portal;
        const portal = CATALOG.find(p => p.id === pid);
        const on = input.checked;
        input.checked = !on;
        renderEnfSummary();
        const go = () => post('perm_enforce_portal', { portal: pid, on: on ? 1 : 0 }).then(res => {
            if (!res.ok) throw new Error(res.data.message || 'Could not change the switches.');
            ENFORCED.clear();
            (res.data.enforced || []).forEach(m => ENFORCED.add(m));
            toast(res.data.message, on ? 'warning' : 'success');
        });
        if (!on) {
            itsmConfirm({ title: 'Turn OFF all of the ' + portal.label + '?', message: 'Every module of the ' + portal.label + ' will work like before for everyone. Your ticks stay saved.',
                          confirmText: 'Turn OFF all', variant: 'primary', onConfirm: go }).then(renderEnfSummary);
            return;
        }
        get('perm_impact_portal', { portal: pid }).then(j => {
            const empty = j.modules.filter(m => !m.anyone);
            const mine = j.modules.filter(m => !m.my_view);
            const items = j.modules.map(m => m.label + (m.anyone ? '' : ' — nobody allowed yet (everyone blocked)') + (m.my_view ? '' : ' — you lose view'));
            let note = '';
            if (empty.length) note += empty.length + ' module(s) have nobody allowed yet, so everyone will be blocked there. ';
            if (mine.length) note += 'You will also lose access to view ' + mine.length + ' module(s). ';
            if (pid === 'admin') note += 'Permissions stays open for admins.';
            return itsmConfirm({
                title: 'Turn ON all of the ' + portal.label + '?',
                message: 'From now on every category of the ' + portal.label + ' follows the ticks for users, positions and departments. Categories that someone is not allowed to use disappear from their sidebar.',
                items, note, confirmText: 'Turn ON all', variant: empty.length || mine.length ? 'danger' : 'warning', onConfirm: go
            });
        }).then(renderEnfSummary).catch(err => toast(err.message, 'danger'));
    });
    /* Kaparehong module sa kabilang portal (parehong pangalan, hal. Purchasing LMR) */
    function counterpart(id) {
        const info = moduleInfo(id);
        if (!info) return null;
        for (const p of CATALOG) {
            if (p.id === info.portal.id) continue;
            const m = p.modules.find(x => x.label === info.mod.label);
            if (m) return { portal: p, mod: m };
        }
        return null;
    }
    /* Pagkatapos i-ON / OFF: itanong kung isasabay ang kabilang portal */
    function offerPair(id, on) {
        const c = counterpart(id);
        if (!c || ENFORCED.has(c.mod.id) === on) return Promise.resolve();
        return itsmConfirm({
            title: (on ? 'Also turn ON ' : 'Also turn OFF ') + c.mod.label + ' in the ' + c.portal.label + '?',
            message: on
                ? 'So ' + c.mod.label + ' follows the same rule in both portals: people without permission will not see it in the ' + c.portal.label + ' sidebar either. Tick its actions in the ' + c.portal.label + ' section too.'
                : c.mod.label + ' in the ' + c.portal.label + ' will work like before for everyone.',
            confirmText: on ? 'Turn ON too' : 'Turn OFF too', variant: on ? 'warning' : 'primary',
            onConfirm: () => setEnforce(c.mod.id, on)
        });
    }
    function setEnforce(id, on) {
        return post('perm_enforce', { module: id, on: on ? 1 : 0 }).then(res => {
            if (!res.ok) throw new Error(res.data.message || 'Could not change the switch.');
            ENFORCED.clear();
            (res.data.enforced || []).forEach(m => ENFORCED.add(m));
            toast(res.data.message, on ? 'warning' : 'success');
        });
    }
    $('#permMatrix').addEventListener('change', e => {
        const input = e.target.closest('.perm-enf-input');
        if (!input) return;
        const id = input.dataset.enf;
        const on = input.checked;
        input.checked = !on;                                   // babalik lang kapag kinumpirma
        const info = moduleInfo(id);
        if (!on) {
            itsmConfirm({
                title: 'Turn OFF enforcement?', message: info.mod.label + ' (' + info.portal.label + ') will work like before for everyone. Your ticks stay saved.',
                confirmText: 'Turn OFF', variant: 'primary', onConfirm: () => setEnforce(id, false)
            }).then(ok => { renderEnfSummary(); return ok ? offerPair(id, false) : null; }).then(renderEnfSummary);
            return;
        }
        get('perm_impact', { module: id }).then(imp => {
            const items = info.mod.actions.map(a => {
                const c = imp.keys[a.key] || { allowed: 0, denied: 0 };
                return a.label + ': ' + c.allowed + ' allowed, ' + c.denied + ' blocked';
            });
            const anyone = Object.values(imp.keys).some(c => c.allowed > 0);
            const myView = info.mod.actions.filter(a => a.type === 'view').some(a => imp.mine[a.key] === false);
            let note = imp.users + ' active ' + (imp.portal === 'admin' ? 'admin-portal ' : '') + 'user(s) checked.';
            if (!anyone) note = 'Nobody is allowed anything in this module yet, so EVERYONE will be blocked. ' + note;
            if (myView) note += ' You will also lose access to view it.';
            return itsmConfirm({
                title: 'Turn ON enforcement for ' + info.mod.label + '?',
                message: 'From now on only allowed people can use ' + info.mod.label + ' (' + info.portal.label + '). Others see grayed-out buttons and a "no permission" message.',
                items, note, confirmText: 'Turn ON', variant: anyone && !myView ? 'warning' : 'danger',
                onConfirm: () => setEnforce(id, true)
            });
        }).then(ok => { renderEnfSummary(); return ok ? offerPair(id, true) : null; }).then(renderEnfSummary).catch(err => toast(err.message, 'danger'));
    });

    /* ======================================================================
     *  ROLES NG USER (position sa account + dagdag na roles)
     * ==================================================================== */
    /* Listahan ng positions (para sa Add role at View as), kahit ibang tab ang bukas */
    function ensureList(scope) {
        if (st.lists[scope]) return Promise.resolve(st.lists[scope]);
        return get('perm_subjects', { type: scope }).then(j => {
            st.lists[scope] = j.items;
            if (scope === 'position') { st.rankedCount = j.ranked || 0; st.groups = j.groups || []; }
            return j.items;
        });
    }
    function renderRoles() {
        const s = st.subject;
        const box = $('#permRoles');
        box.classList.toggle('d-none', !s || s.scope !== 'user');
        if (!s || s.scope !== 'user') return;
        const roles = s.roles || [];
        $('#permRolesList').innerHTML = roles.length ? roles.map((r, i) => '<span class="perm-role-chip' + (r.primary ? ' is-primary' : '') + '"'
                + ' title="' + (r.primary ? 'Position on the user account (change it in the user profile)' : 'Extra role') + (r.rank ? ' · rank ' + r.rank : ' · not ordered yet') + '">'
                + '<span class="perm-role-no">' + (i + 1) + '</span>' + esc(r.name)
                + (r.primary ? '<i class="bi bi-lock-fill perm-role-lock" aria-label="from user account"></i>'
                             : '<button type="button" class="perm-role-del" data-del-role="' + esc(r.name) + '" aria-label="Remove role ' + esc(r.name) + '"><i class="bi bi-x"></i></button>')
                + '</span>' + (i < roles.length - 1 ? '<i class="bi bi-chevron-right perm-gt" aria-hidden="true"></i>' : '')).join('')
            : '<span class="text-muted small">No position on the account. Add a role to give this user role permissions.</span>';
    }
    function renderRoleOpts() {
        const have = new Set((st.subject.roles || []).map(r => r.name.toLowerCase()));
        const q = $('#permRoleFind').value.trim().toLowerCase();
        const items = (st.lists.position || []).filter(it => !have.has(it.name.toLowerCase()) && (!q || it.name.toLowerCase().includes(q)));
        $('#permRoleOpts').innerHTML = items.length ? items.slice(0, 60).map(it => '<button type="button" class="dropdown-item perm-role-opt" data-add-role="' + esc(it.name) + '">'
                + '<span class="perm-rank' + (it.rank ? '' : ' is-unranked') + '">' + ((st.lists.position || []).indexOf(it) + 1) + '</span>'
                + '<span class="text-truncate">' + esc(it.name) + '</span><small class="ms-auto text-muted">' + it.users + '</small></button>').join('')
            : '<div class="small text-muted px-2 py-1">No more positions.</div>';
    }
    $('#permRoleAddBtn').addEventListener('show.bs.dropdown', () => {
        $('#permRoleFind').value = '';
        $('#permRoleOpts').innerHTML = '<div class="perm-loading"><span class="spinner-border spinner-border-sm me-2"></span>Loading...</div>';
        ensureList('position').then(renderRoleOpts).catch(err => { $('#permRoleOpts').innerHTML = '<div class="small text-danger px-2">' + esc(err.message) + '</div>'; });
        setTimeout(() => $('#permRoleFind').focus(), 50);
    });
    $('#permRoleFind').addEventListener('input', renderRoleOpts);
    function extraRoles() { return (st.subject.roles || []).filter(r => !r.primary).map(r => r.name); }
    function saveRoles(names, msg) {
        const s = st.subject;
        return post('perm_user_roles', { user_id: s.key, roles: JSON.stringify(names) }).then(res => {
            if (!res.ok) { toast(res.data.message || 'Could not save the roles.', res.status === 429 ? 'warning' : 'danger'); return; }
            if (st.subject !== s) return;
            s.roles = res.data.roles || [];
            renderRoles();
            toast(msg || res.data.message);
            refreshUserRoles();
            if (st.scope === 'position') loadSubjects(true); else delete st.lists.position;   // bagong bilang ng "extra"
        }).catch(() => toast('Could not connect. Please try again.', 'danger'));
    }
    $('#permRoleOpts').addEventListener('click', e => {
        const b = e.target.closest('[data-add-role]');
        if (!b) return;
        const n = b.dataset.addRole;
        bootstrap.Dropdown.getOrCreateInstance($('#permRoleAddBtn')).hide();
        saveRoles(extraRoles().concat(n), 'Role "' + n + '" added to ' + st.subject.name + '.');
    });
    $('#permRolesList').addEventListener('click', e => {
        const b = e.target.closest('[data-del-role]');
        if (!b) return;
        const n = b.dataset.delRole;
        saveRoles(extraRoles().filter(x => x !== n), 'Role "' + n + '" removed from ' + st.subject.name + '.');
    });
    /* Bagong "minana" pagkatapos magbago ang roles o ang hierarchy (hindi nawawala ang draft) */
    function refreshUserRoles() {
        const s = st.subject;
        if (!s || s.scope !== 'user') return;
        get('perm_rules', { scope: 'user', key: s.key }).then(j => {
            if (st.subject !== s) return;
            st.inherited = j.inherited || {};
            s.roles = j.subject.roles || [];
            renderRoles();
            ALL_KEYS.forEach(refreshRow);
        }).catch(() => {});
    }

    /* ======================================================================
     *  VIEW AS = POV (user / positions / departments, o pagsamahin)
     *  Preview: perm_preview; Start: perm_pov_start (papasok bilang sila, read-only)
     * ==================================================================== */
    const vaModalEl = document.getElementById('permViewAsModal');
    const vaModal = window.bootstrap ? bootstrap.Modal.getOrCreateInstance(vaModalEl) : null;
    const va = { user: null, roles: new Set(), depts: new Set(), timer: null, req: 0 };
    const vaEl = id => document.getElementById(id);

    function openViewAs(preset) {
        preset = preset || {};
        va.user = preset.user || null;
        va.roles = new Set(preset.roles || []);
        va.depts = new Set(preset.departments || (preset.department ? [preset.department] : []));
        vaEl('permVaFind').value = '';
        vaEl('permVaDeptFind').value = '';
        vaEl('permVaUserFind').value = '';
        vaEl('permVaRoles').innerHTML = vaEl('permVaDepts').innerHTML = '<div class="perm-loading"><span class="spinner-border spinner-border-sm me-2"></span>Loading...</div>';
        renderVaUser();
        vaModal.show();
        Promise.all([ensureList('position'), ensureList('department')]).then(() => { renderVaLists(); previewVa(); })
            .catch(err => toast(err.message, 'danger'));
    }
    function renderVaUser() {
        const box = vaEl('permVaUserPicked');
        box.classList.toggle('d-none', !va.user);
        vaEl('permVaUserBox').classList.toggle('d-none', !!va.user);
        box.innerHTML = va.user ? '<span class="perm-va-userchip"><i class="bi bi-person"></i>' + esc(va.user.name) + portalBadge(va.user.user_type)
            + '<button type="button" class="perm-va-userx" aria-label="Remove user">&times;</button></span>'
            + '<div class="small text-muted mt-1">Uses their own positions and departments, unless you pick some below (those replace theirs).</div>' : '';
        vaEl('permVaPortalBox').classList.toggle('d-none', !!va.user);   // may user = portal niya
    }
    function listHtml(scope, set, q) {
        const all = st.lists[scope] || [];
        const shown = all.filter(it => !q || it.name.toLowerCase().includes(q) || set.has(it.name));
        return shown.length ? shown.map(it => '<label class="perm-va-role">'
                + '<input type="checkbox" class="form-check-input" data-va="' + scope + '" value="' + esc(it.name) + '"' + (set.has(it.name) ? ' checked' : '') + '>'
                + (scope === 'position' ? '<span class="perm-rank' + (it.rank ? '' : ' is-unranked') + '">' + (all.indexOf(it) + 1) + '</span>' : '')
                + '<span class="text-truncate">' + esc(it.name) + '</span><small class="ms-auto text-muted">' + it.users + '</small></label>').join('')
            : '<div class="perm-loading">Nothing found.</div>';
    }
    function renderVaLists() {
        vaEl('permVaRoles').innerHTML = listHtml('position', va.roles, vaEl('permVaFind').value.trim().toLowerCase());
        vaEl('permVaDepts').innerHTML = listHtml('department', va.depts, vaEl('permVaDeptFind').value.trim().toLowerCase());
    }
    vaEl('permVaFind').addEventListener('input', renderVaLists);
    vaEl('permVaDeptFind').addEventListener('input', renderVaLists);
    vaModalEl.addEventListener('change', e => {
        const cb = e.target.closest('input[data-va]');
        if (cb) {
            const set = cb.dataset.va === 'position' ? va.roles : va.depts;
            cb.checked ? set.add(cb.value) : set.delete(cb.value);
            previewVa();
        }
        if (e.target.name === 'permVaPortal') previewVa();
    });
    vaEl('permVaClear').addEventListener('click', () => { va.user = null; va.roles.clear(); va.depts.clear(); renderVaUser(); renderVaLists(); previewVa(); });
    vaEl('permVaUserPicked').addEventListener('click', e => { if (e.target.closest('.perm-va-userx')) { va.user = null; renderVaUser(); previewVa(); } });

    // Hanap ng user
    let vaUserTimer = null;
    vaEl('permVaUserFind').addEventListener('input', () => {
        clearTimeout(vaUserTimer);
        const q = vaEl('permVaUserFind').value.trim();
        const box = vaEl('permVaUserResults');
        if (q.length < 2) { box.classList.add('d-none'); return; }
        vaUserTimer = setTimeout(() => get('perm_subjects', { type: 'user', q }).then(j => {
            box.innerHTML = j.items.length ? j.items.map(u => '<button type="button" class="perm-check-hit" data-id="' + esc(u.key) + '" data-name="' + esc(u.name) + '" data-type="' + esc(u.user_type || '') + '">'
                + '<b>' + esc(u.name) + portalBadge(u.user_type) + '</b><small>' + esc(u.sub || '—') + (u.active ? '' : ' · inactive') + '</small></button>').join('')
                : '<div class="perm-loading">No users found.</div>';
            box.classList.remove('d-none');
        }).catch(err => toast(err.message, 'danger')), 300);
    });
    vaEl('permVaUserResults').addEventListener('click', e => {
        const hit = e.target.closest('.perm-check-hit');
        if (!hit) return;
        vaEl('permVaUserResults').classList.add('d-none');
        va.user = { id: hit.dataset.id, name: hit.dataset.name, user_type: hit.dataset.type };
        renderVaUser();
        previewVa();
    });

    function vaParams() {
        if (!va.user && !va.roles.size && !va.depts.size) return null;
        const p = { roles: JSON.stringify([...va.roles]), departments: JSON.stringify([...va.depts]) };
        if (va.user) p.user_id = va.user.id;
        else p.portal = (vaModalEl.querySelector('input[name="permVaPortal"]:checked') || {}).value || 'user';
        return p;
    }
    /* Resulta: ilang action ang puwede, bawat module, at ang pagkakasunod */
    function previewVa() {
        const out = vaEl('permVaSummary');
        const params = vaParams();
        vaEl('permVaStart').disabled = !params;
        if (!params) { out.innerHTML = '<div class="text-muted small">Pick a user, positions, departments, or any mix of them.</div>'; return; }
        out.innerHTML = '<div class="perm-loading"><span class="spinner-border spinner-border-sm me-2"></span>Checking...</div>';
        clearTimeout(va.timer);
        const no = ++va.req;
        va.timer = setTimeout(() => get('perm_preview', params).then(j => {
            if (no !== va.req) return;
            const portals = CATALOG.filter(p => p.id === j.portal);
            const keys = portals.flatMap(p => p.modules.flatMap(m => m.actions.map(a => a.key)));
            const allowed = keys.filter(k => j.perms[k] && j.perms[k].allow).length;
            const order = []
                .concat(va.user ? ['<span class="perm-lvl perm-lvl-user"><i class="bi bi-person"></i>' + esc(va.user.name) + '</span>'] : [])
                .concat((j.roles || []).map(r => '<span class="perm-lvl perm-lvl-position">' + esc(r.name) + '</span>'))
                .concat((j.departments || []).map(d => '<span class="perm-lvl perm-lvl-department">' + esc(d) + '</span>'));
            const mods = [];
            portals.forEach(p => p.modules.forEach(m => {
                const n = m.actions.filter(a => j.perms[a.key] && j.perms[a.key].allow).length;
                mods.push('<span class="perm-va-mod' + (n ? '' : ' is-none') + '"><i class="bi ' + m.icon + '"></i>' + esc(m.label) + ' <b>' + n + '/' + m.actions.length + '</b></span>');
            }));
            out.innerHTML = '<div class="perm-va-head"><b>' + esc(j.label) + '</b> ' + portalBadge(j.portal === 'admin' ? 'agent' : 'user') + '</div>'
                + (order.length ? '<div class="perm-va-order small mb-2"><span class="text-muted">Checked in this order (first setting wins):</span><div class="perm-order mt-1">'
                    + order.join('<i class="bi bi-chevron-right"></i>') + '</div></div>' : '')
                + '<div class="perm-va-count"><span class="perm-badge perm-badge-allow"><i class="bi bi-check-lg"></i>' + allowed + ' of ' + keys.length + ' actions allowed</span></div>'
                + '<div class="perm-va-mods">' + mods.join('') + '</div>'
                + '<div class="small text-muted mt-2"><i class="bi bi-info-circle me-1"></i>Opens the ' + (j.portal === 'admin' ? 'Admin' : 'User') + ' portal as them'
                + (va.user ? '' : ' (data shown is yours)') + '. Read-only; real Enforce switches apply. Exit from the bar at the top.</div>';
        }).catch(err => { if (no === va.req) out.innerHTML = '<div class="text-danger small">' + esc(err.message) + '</div>'; }), 250);
    }

    vaEl('permVaStart').addEventListener('click', () => {
        const params = vaParams();
        if (!params) return;
        const btn = vaEl('permVaStart');
        const spin = btn.querySelector('.spinner-border');
        const go = () => {
            btn.disabled = true;
            spin.classList.remove('d-none');
            post('perm_pov_start', params).then(res => {
                if (!res.ok) { toast(res.data.message || 'Could not start.', 'danger'); return; }
                window.location.href = res.data.go || 'index.php';
            }).catch(() => toast('Could not connect. Please try again.', 'danger'))
              .finally(() => { btn.disabled = false; spin.classList.add('d-none'); });
        };
        if (!isDirty()) { go(); return; }
        confirmLeave().then(ok => { if (ok) { st.draft = Object.assign({}, st.saved); go(); } });
    });

    $('#permViewAsTop').addEventListener('click', () => {
        const s = st.subject;
        openViewAs(s ? presetFor(s) : {});
    });
    $('#permViewAsBtn').addEventListener('click', () => { if (st.subject) openViewAs(presetFor(st.subject)); });
    function presetFor(s) {
        if (s.scope === 'user') return { user: { id: s.key, name: s.name, user_type: s.user_type } };
        if (s.scope === 'position') return { roles: [s.name] };
        if (s.scope === 'default') return {};
        return { departments: [s.name] };
    }

    /* ======================================================================
     *  @default, RIGHT-CLICK MENU, RENAME / DELETE, GROUPS, MGA USER
     * ==================================================================== */
    function itemOf(key) { return (st.lists[st.scope] || []).find(x => x.key === key) || null; }
    function setDefaultBadge(n) {
        $('#permDefaultBadge').innerHTML = n ? '<span class="perm-badge perm-badge-allow" title="Allowed for everyone"><i class="bi bi-check-lg"></i>' + n + '</span>' : '';
    }
    $('#permDefaultBtn').addEventListener('click', () => {
        if (st.subject && st.subject.scope === 'default') return;
        confirmLeave().then(ok => { if (ok) openSubject('default', '@default'); });
    });
    $('#permSubjectMeta').addEventListener('click', e => {
        if (!e.target.closest('[data-head-users]') || !st.subject) return;
        openUsers(st.subject.scope, st.subject.key, st.subject.name);
    });
    root.addEventListener('keydown', e => {
        if ((e.key === 'Enter' || e.key === ' ') && e.target.matches && e.target.matches('.perm-users-link')) { e.preventDefault(); e.target.click(); }
    });

    // ---------- Mga user (modal) ----------
    const usersModalEl = document.getElementById('permUsersModal');
    const usersModal = window.bootstrap ? bootstrap.Modal.getOrCreateInstance(usersModalEl) : null;
    let usersData = [];
    function renderUsers() {
        const q = document.getElementById('permUsersFind').value.trim().toLowerCase();
        const list = usersData.filter(u => !q || (u.name + ' ' + u.emp_id + ' ' + u.position + ' ' + u.department).toLowerCase().includes(q));
        document.getElementById('permUsersCount').textContent = list.length + ' of ' + usersData.length + ' user' + (usersData.length === 1 ? '' : 's');
        document.getElementById('permUsersList').innerHTML = list.length ? list.map(u =>
            '<div class="perm-user-item"><span class="perm-user-av">' + esc((u.name || '?').split(/\s+/).map(x => x[0]).slice(0, 2).join('').toUpperCase()) + '</span>'
            + '<span class="perm-user-txt"><b>' + esc(u.name) + portalBadge(u.user_type) + '</b><small>' + esc([u.emp_id, u.position, u.department].filter(Boolean).join(' · ') || '—') + '</small></span>'
            + (u.via === 'extra' ? '<span class="perm-added-tag" title="Given as an extra role / department on the Permissions page">extra</span>' : '')
            + (u.active ? '' : '<span class="badge text-bg-secondary">inactive</span>') + '</div>').join('')
            : '<div class="perm-loading">' + (usersData.length ? 'No user matches.' : 'No users.') + '</div>';
    }
    function openUsers(scope, key, name) {
        document.getElementById('permUsersTitle').innerHTML = '<i class="bi bi-people me-2"></i>' + esc(scope === 'default' ? 'Everyone (@default)' : name);
        document.getElementById('permUsersFind').value = '';
        document.getElementById('permUsersList').innerHTML = '<div class="perm-loading"><span class="spinner-border spinner-border-sm me-2"></span>Loading...</div>';
        document.getElementById('permUsersCount').textContent = '';
        usersModal.show();
        get('perm_subject_users', { scope, key }).then(j => { usersData = j.users || []; renderUsers(); })
            .catch(err => { document.getElementById('permUsersList').innerHTML = '<div class="perm-loading text-danger">' + esc(err.message) + '</div>'; });
    }
    document.getElementById('permUsersFind').addEventListener('input', renderUsers);

    // ---------- Pangalan (modal): rename / bagong group ----------
    const nameModalEl = document.getElementById('permNameModal');
    const nameModal = window.bootstrap ? bootstrap.Modal.getOrCreateInstance(nameModalEl) : null;
    const nameInput = document.getElementById('permNameInput');
    let nameJob = null;                                      // { save: name => Promise<res> }
    function askName(o) {
        nameJob = o;
        document.getElementById('permNameTitle').innerHTML = '<i class="bi ' + (o.icon || 'bi-pencil') + ' me-2"></i>' + esc(o.title);
        document.getElementById('permNameLabel').innerHTML = esc(o.label) + ' <span class="text-danger">*</span>';
        document.getElementById('permNameHelp').innerHTML = o.help || '';
        nameInput.value = o.value || '';
        nameInput.classList.remove('is-invalid');
        nameModal.show();
        setTimeout(() => { nameInput.focus(); nameInput.select(); }, 300);
    }
    nameInput.addEventListener('input', () => nameInput.classList.remove('is-invalid'));
    document.getElementById('permNameForm').addEventListener('submit', e => {
        e.preventDefault();
        const v = nameInput.value.trim();
        const err = document.getElementById('permNameErr');
        if (!v) { nameInput.classList.add('is-invalid'); err.textContent = 'Enter a name.'; return; }
        const btn = document.getElementById('permNameSave'), spin = btn.querySelector('.spinner-border');
        btn.disabled = true; spin.classList.remove('d-none');
        nameJob.save(v).then(res => {
            if (!res.ok) {
                if (res.data.errors && res.data.errors.name) { nameInput.classList.add('is-invalid'); err.textContent = res.data.errors.name; }
                else toast(res.data.message || 'Could not save.', 'danger');
                return;
            }
            nameModal.hide();
            toast(res.data.message || 'Saved.');
            if (nameJob.done) nameJob.done(res.data);
        }).catch(() => toast('Could not connect. Please try again.', 'danger'))
          .finally(() => { btn.disabled = false; spin.classList.add('d-none'); });
    });

    function reloadList(openKey) {
        const scope = st.scope;
        delete st.lists[scope];
        return loadSubjects(true).then(() => { if (openKey !== undefined && openKey !== null) openSubject(scope, openKey); });
    }

    // ---------- Rename / Delete ----------
    function renameSubject(scope, it) {
        const what = scope === 'position' ? 'position' : 'department';
        askName({ title: 'Rename ' + what, label: 'New ' + what + ' name', value: it.name,
            help: 'Changes the ' + what + ' on the account of <b>all ' + it.users + ' user' + (it.users === 1 ? '' : 's') + '</b>, and keeps its permissions'
                + (scope === 'position' ? ', rank and group.' : '. Old requests and tickets keep the old name.'),
            save: name => post('perm_subject_rename', { scope, key: it.key, name }),
            done: d => {
                const wasOpen = st.subject && st.subject.scope === scope && st.subject.key === it.key;
                if (wasOpen && isDirty()) { st.saved = Object.assign({}, st.draft); }
                reloadList(wasOpen ? d.key : null);
            } });
    }
    function deleteSubject(scope, it) {
        const what = scope === 'position' ? 'position' : 'department';
        post('perm_subject_delete', { scope, key: it.key }).then(res => {
            if (!res.ok) { toast(res.data.message || 'Could not delete.', 'danger'); return; }
            const users = res.data.users || [];
            const acct = users.filter(u => u.via === 'account').length;
            itsmConfirm({
                title: 'Delete the ' + what + ' "' + it.name + '"?',
                message: (users.length
                    ? users.length + ' user' + (users.length === 1 ? '' : 's') + ' will lose this ' + what + ' and its permissions'
                      + (acct ? '. Their ' + what + ' on the account becomes blank' : '') + '. They fall back to their other settings or @default.'
                    : 'No user has this ' + what + '.') + (res.data.rules ? ' Its ' + res.data.rules + ' setting(s) are removed.' : '') + ' This cannot be undone.',
                items: users.slice(0, 200).map(u => u.name + (u.via === 'extra' ? ' (extra)' : '') + (u.active ? '' : ' (inactive)')),
                confirmText: 'Delete',
                variant: 'danger',
                onConfirm: () => post('perm_subject_delete', { scope, key: it.key, confirm: 1 }).then(r => {
                    if (!r.ok) throw new Error(r.data.message || 'Could not delete.');
                    toast(r.data.message);
                })
            }).then(ok => {
                if (!ok) return;
                if (st.subject && st.subject.scope === scope && st.subject.key === it.key) {
                    st.subject = null; st.saved = {}; st.draft = {};
                    $('#permEditor').classList.add('d-none');
                    $('#permEmpty').classList.remove('d-none');
                    updateSavebar();
                }
                st.sel.delete(it.key);
                reloadList();
            });
        }).catch(() => toast('Could not connect. Please try again.', 'danger'));
    }

    // ---------- Groups ----------
    function groupOp(data) {
        return post('perm_group_save', data).then(res => {
            if (!res.ok) { toast(res.data.message || 'Could not save.', 'danger'); return res; }
            toast(res.data.message);
            st.sel.clear();
            reloadList();
            return res;
        }).catch(() => toast('Could not connect. Please try again.', 'danger'));
    }
    const picked = key => {                                   // napili; kung wala sa napili ang ni-right-click: siya lang
        if (key && !st.sel.has(key)) return [key];
        return [...st.sel];
    };
    const namesOf = keys => JSON.stringify(keys.map(k => (itemOf(k) || { name: k }).name));

    // ---------- Right-click menu ----------
    const cm = document.getElementById('permCtxMenu');
    let cmFor = null;
    function hideCm() { cm.hidden = true; cmFor = null; }
    function cmItem(act, icon, label, opt) {
        opt = opt || {};
        return '<button type="button" class="perm-cm-item' + (opt.danger ? ' is-danger' : '') + '" role="menuitem" data-cm="' + act + '"' + (opt.arg !== undefined ? ' data-arg="' + esc(opt.arg) + '"' : '')
             + (opt.off ? ' disabled' : '') + '><i class="bi ' + icon + '"></i><span>' + esc(label) + '</span></button>';
    }
    listEl.addEventListener('contextmenu', e => {
        if (st.scope === 'user') return;
        const head = e.target.closest('.perm-group-head');
        const row = e.target.closest('.perm-subject-row, .perm-subject');
        if (!head && !row) return;
        e.preventDefault();
        let html;
        if (head) {
            const gid = +head.dataset.group;
            if (!gid) { hideCm(); return; }
            const gi = (st.groups || []).find(g => g.id === gid);
            const idx = (st.groups || []).indexOf(gi);
            cmFor = { group: gi };
            html = '<div class="perm-cm-title"><i class="bi bi-folder2-open me-1"></i>' + esc(gi ? gi.name : '') + '</div>'
                 + cmItem('g-rename', 'bi-pencil', 'Rename group')
                 + cmItem('g-up', 'bi-arrow-up', 'Move group up', { off: idx <= 0 })
                 + cmItem('g-down', 'bi-arrow-down', 'Move group down', { off: idx >= st.groups.length - 1 })
                 + '<hr>' + cmItem('g-delete', 'bi-folder-x', 'Ungroup (keep positions)', { danger: true });
        } else {
            const key = row.dataset.rowKey || row.dataset.key;
            const it = itemOf(key);
            if (!it) return;
            cmFor = { key, it };
            const isPos = st.scope === 'position';
            const sel = isPos ? picked(key) : [key];
            const many = sel.length > 1;
            html = '<div class="perm-cm-title">' + esc(many ? sel.length + ' positions selected' : it.name) + '</div>'
                 + (many ? '' : cmItem('open', 'bi-box-arrow-in-right', 'Open'))
                 + (many ? '' : cmItem('users', 'bi-people', 'Show users (' + it.users + ')', { off: !it.users && !it.extra }))
                 + (many ? '' : cmItem('rename', 'bi-pencil', 'Rename'));
            if (isPos) {
                html += '<hr><div class="perm-cm-sub">Group</div>'
                     + cmItem('g-new', 'bi-folder-plus', 'New group from ' + (many ? 'these ' + sel.length : 'this'))
                     + (st.groups || []).filter(g => many || g.id !== it.group).map(g => cmItem('g-add', 'bi-folder-symlink', 'Move to “' + g.name + '”', { arg: g.id })).join('')
                     + (sel.some(k => (itemOf(k) || {}).group) ? cmItem('g-remove', 'bi-folder-minus', 'Remove from group') : '')
                     + (st.sel.size ? cmItem('unselect', 'bi-square', 'Clear selection (' + st.sel.size + ')') : '');
            }
            if (!many) html += '<hr>' + cmItem('delete', 'bi-trash', 'Delete ' + (isPos ? 'position' : 'department'), { danger: true });
        }
        cm.innerHTML = html;
        cm.hidden = false;
        const w = cm.offsetWidth, h = cm.offsetHeight;
        cm.style.left = Math.max(8, Math.min(e.clientX, innerWidth - w - 8)) + 'px';
        cm.style.top = Math.max(8, Math.min(e.clientY, innerHeight - h - 8)) + 'px';
        const first = cm.querySelector('.perm-cm-item:not([disabled])');
        if (first) first.focus();
    });
    cm.addEventListener('click', e => {
        const b = e.target.closest('[data-cm]');
        if (!b || !cmFor) return;
        const f = cmFor, act = b.dataset.cm, scope = st.scope;
        hideCm();
        if (act === 'open') confirmLeave().then(ok => { if (ok) openSubject(scope, f.key); });
        if (act === 'users') openUsers(scope, f.key, f.it.name);
        if (act === 'rename') confirmLeave().then(ok => { if (ok) renameSubject(scope, f.it); });
        if (act === 'delete') deleteSubject(scope, f.it);
        if (act === 'unselect') { st.sel.clear(); renderSubjects(); }
        if (act === 'g-new') {
            const keys = picked(f.key);
            askName({ title: 'New group', icon: 'bi-folder-plus', label: 'Group name', value: '',
                help: keys.length + ' position' + (keys.length === 1 ? '' : 's') + ' go into this group. Positions in a group are above the ones outside groups in the hierarchy.',
                save: name => post('perm_group_save', { op: 'create', name, names: namesOf(keys) }),
                done: () => { st.sel.clear(); reloadList(); } });
        }
        if (act === 'g-add') groupOp({ op: 'add', id: b.dataset.arg, names: namesOf(picked(f.key)) });
        if (act === 'g-remove') groupOp({ op: 'remove', names: namesOf(picked(f.key)) });
        if (act === 'g-rename') askName({ title: 'Rename group', icon: 'bi-folder2-open', label: 'Group name', value: f.group.name,
                save: name => post('perm_group_save', { op: 'rename', id: f.group.id, name }), done: () => reloadList() });
        if (act === 'g-up' || act === 'g-down') groupOp({ op: 'move', id: f.group.id, dir: act === 'g-up' ? 'up' : 'down' });
        if (act === 'g-delete') itsmConfirm({ title: 'Ungroup "' + f.group.name + '"?', message: 'The group is removed. Its positions stay, with their permissions, below the other groups.',
                confirmText: 'Ungroup', variant: 'warning' }).then(ok => { if (ok) groupOp({ op: 'delete', id: f.group.id }); });
    });
    cm.addEventListener('keydown', e => {
        const items = [...cm.querySelectorAll('.perm-cm-item:not([disabled])')], i = items.indexOf(document.activeElement);
        if (e.key === 'Escape') { e.preventDefault(); hideCm(); }
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); const n = items[(i + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length]; if (n) n.focus(); }
    });
    document.addEventListener('click', e => { if (!cm.hidden && !cm.contains(e.target)) hideCm(); });
    document.addEventListener('scroll', hideCm, true);
    window.addEventListener('resize', hideCm);

    /* ---------- Simula ---------- */
    loadSubjects();
    loadPresets();
    renderEnfSummary();
})();
