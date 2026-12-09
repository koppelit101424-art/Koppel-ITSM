/*
 * ============================================================================
 *  PURCHASING LMR - SETTINGS POP-UP (⚙ Settings sa toolbar)
 * ============================================================================
 *  ANO ITO : Galaw ng "Purchasing LMR Settings" (shared/purchasing/lmr_list.php
 *            #purchSettingsModal):
 *              1. Pagbukas -> kinukuha ang settings sa server (GET)
 *              2. Tabs: Departments / Companies / Branches; search;
 *                 "Not set" filter; abbreviation input sa kanan ng bawat isa
 *              3. Live preview ng LMR number:  CMPY-DEPT-YYMM-XXXXX
 *              4. Save -> dry run -> confirmation pop-up (itsmConfirm: mga
 *                 binago + epekto sa sequence) -> POST (JSON) ng mga binago
 *              0. Sidebar: Number Format / Prefixes / Request Categories +
 *                 "Search settings…" (section, department, company, branch,
 *                 category)
 *              5. Click sa "N users" -> Users pop-up (nasa loob ng Settings)
 *                 Admin: piliin / right-click / ⋮ -> "Move to another
 *                 department" (ticket/includes/lmr_dept_users.php)
 *
 *  GAMIT   : <script src="../assets/js/purch_lmr_settings.js"></script>
 *            pagkatapos ng purch_lmr.js (Purchasing lang). Kailangan:
 *            Bootstrap, toast.js (showToast), confirm_modal.js (itsmConfirm),
 *            window.PURCH
 *
 *  DATA    : ticket/includes/lmr_settings.php
 *              GET  -> { settings: { include_company, default_dept, lists } }
 *              POST -> { include_company, default_dept, items: [{kind,name,abbr}] }
 *
 *              7. Request Categories: add / edit / delete (diretsong save;
 *                 ticket/includes/lmr_categories.php)
 *
 *  OUTPUT  : Walang return. Binabago ang pop-up at nagse-save sa server.
 * ============================================================================
 */
(function () {
    const modalEl = document.getElementById('purchSettingsModal');
    if (!modalEl) return;

    const URL_   = 'ticket/includes/lmr_settings.php';
    const cfg    = window.PURCH || {};
    const el     = id => document.getElementById(id);
    const toast  = (msg, type) => window.showToast ? showToast(msg, type) : alert(msg);
    const esc    = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const key    = v => String(v || '').trim().replace(/\s+/g, ' ').toLowerCase();
    // Kapareho ng purch_prefix_clean() sa server
    const VALID  = /^[A-Z0-9](?:[A-Z0-9-]{0,8}[A-Z0-9])?$/;
    const isValid = v => v === '' || VALID.test(v);

    const HELP = {
        department: 'The <b>DEPT</b> part of the LMR number. Departments without one use the default prefix.',
        company:    'The <b>CMPY</b> part (when "Include company prefix" is on). Companies without one skip this part.',
        area:       'Optional. When set, it <b>replaces the department part</b> for users in that branch (e.g. Cebu → CEB). Leave blank for none.'
    };

    let state    = null;          // { include, def, lists: {kind: [{name,key,users,abbr,orig}]} }
    let original = null;          // { include, def }
    let kind     = 'department';
    let missingOnly = false;
    let saving   = false;

    const yymm = () => { const d = new Date(); return String(d.getFullYear()).slice(-2) + String(d.getMonth() + 1).padStart(2, '0'); };

    // =====================================================================
    //  1. LOAD
    // =====================================================================
    function load() {
        state = null;
        el('psLoading').innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Loading settings…';
        el('psLoading').classList.remove('d-none');
        showPane('format');
        el('psNavSearch').value = '';
        navSearch();
        loadCategories();
        el('psBody').classList.add('d-none');
        el('psSave').disabled = true;
        setHint('');
        fetch(URL_, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(r => r.json().catch(() => ({ success: false, message: 'Your session may have expired. Please reload the page.' })))
            .then(res => {
                if (!res.success) throw new Error(res.message || 'Could not load the settings.');
                apply(res.settings);
                el('psLoading').classList.add('d-none');
                el('psBody').classList.remove('d-none');
            })
            .catch(err => {
                el('psLoading').innerHTML = '<i class="bi bi-exclamation-triangle me-2 text-danger"></i>' + esc(err.message);
            });
    }

    function apply(s) {
        const lists = {};
        Object.keys(s.lists || {}).forEach(k => {
            lists[k] = (s.lists[k] || []).map(it => ({ ...it, abbr: it.abbr || '', orig: it.abbr || '' }));
        });
        state    = { include: !!s.include_company, def: s.default_dept || 'PURCH', lists };
        original = { include: state.include, def: state.def };
        el('psIncludeCompany').checked = state.include;
        el('psDefaultDept').value = state.def;
        el('psDefaultDept').classList.remove('is-invalid');
        fillPreviewSelects();
        renderList();
        refresh();
    }

    // =====================================================================
    //  2. LISTAHAN (tabs, search, "Not set")
    // =====================================================================
    function renderList() {
        const q     = key(el('psSearch').value);
        const items = (state.lists[kind] || []).filter(it =>
            (!q || it.key.includes(q) || it.abbr.toLowerCase().includes(q)) && (!missingOnly || it.abbr === ''));

        el('psKindHelp').innerHTML = HELP[kind];
        const fallback = kind === 'department' ? 'Uses ' + esc(state.def) : kind === 'company' ? 'Skipped' : 'No override';

        el('psList').innerHTML = items.length ? items.map(it => `
            <div class="ps-row${it.abbr === '' ? ' is-missing' : ''}${it.abbr !== it.orig ? ' is-changed' : ''}" role="listitem" data-key="${esc(it.key)}">
                <div class="ps-row-main">
                    <div class="ps-row-name" title="${esc(it.name)}">${esc(it.name)}</div>
                    <div class="ps-row-meta">${it.users
                            ? `<button type="button" class="ps-users-btn" data-users="${esc(it.key)}" title="Show the users under ${esc(it.name)}"><i class="bi bi-people"></i>${it.users} user${it.users === 1 ? '' : 's'}</button>`
                            : 'No users'}
                        <span class="ps-row-fallback">· ${fallback}</span></div>
                </div>
                <input type="text" class="form-control ps-abbr${isValid(it.abbr) ? '' : ' is-invalid'}" maxlength="10"
                       value="${esc(it.abbr)}" placeholder="—" autocomplete="off" spellcheck="false"
                       aria-label="Prefix for ${esc(it.name)}">
            </div>`).join('')
            : `<div class="ps-empty"><i class="bi bi-inbox"></i>${missingOnly ? 'Everything here has a prefix.' : 'Nothing matches your search.'}</div>`;
        refreshCounts();
    }

    function refreshCounts() {
        Object.keys(state.lists).forEach(k => {
            const c = modalEl.querySelector('[data-count="' + k + '"]');
            if (c) c.textContent = state.lists[k].length;
        });
        el('psMissingCount').textContent = (state.lists[kind] || []).filter(it => it.abbr === '').length;
        const miss = (state.lists.department || []).filter(it => it.abbr === '').length;
        el('psNavMissing').textContent = miss;
        el('psNavMissing').classList.toggle('d-none', miss === 0);
    }

    function itemOf(row) {
        return row && (state.lists[kind] || []).find(it => it.key === row.dataset.key);
    }

    // Input sa row: uppercase, validate, i-update ang state
    el('psList').addEventListener('input', e => {
        if (!e.target.classList.contains('ps-abbr')) return;
        const row = e.target.closest('.ps-row');
        const it  = itemOf(row);
        if (!it) return;
        const pos = e.target.selectionStart;
        e.target.value = e.target.value.toUpperCase().replace(/\s+/g, '');
        e.target.setSelectionRange(pos, pos);
        it.abbr = e.target.value;
        e.target.classList.toggle('is-invalid', !isValid(it.abbr));
        row.classList.toggle('is-missing', it.abbr === '');
        row.classList.toggle('is-changed', it.abbr !== it.orig);
        // Kapag ito ang nasa preview, sabay na gumagalaw
        refresh();
        el('psMissingCount').textContent = (state.lists[kind] || []).filter(x => x.abbr === '').length;
    });
    // Enter -> susunod na input; focus sa row -> gawin itong preview
    el('psList').addEventListener('keydown', e => {
        if (e.key !== 'Enter' || !e.target.classList.contains('ps-abbr')) return;
        e.preventDefault();
        const all = Array.from(el('psList').querySelectorAll('.ps-abbr'));
        const next = all[all.indexOf(e.target) + (e.shiftKey ? -1 : 1)];
        if (next) { next.focus(); next.select(); }
    });
    el('psList').addEventListener('focusin', e => {
        const it = itemOf(e.target.closest('.ps-row'));
        if (!it) return;
        const sel = { department: 'psPrevDept', company: 'psPrevCompany', area: 'psPrevArea' }[kind];
        if (el(sel).value !== it.key) { el(sel).value = it.key; refresh(); }
    });

    modalEl.querySelectorAll('.ps-tab').forEach(btn => btn.addEventListener('click', () => {
        kind = btn.dataset.kind;
        modalEl.querySelectorAll('.ps-tab').forEach(b => {
            b.classList.toggle('active', b === btn);
            b.setAttribute('aria-selected', b === btn ? 'true' : 'false');
        });
        el('psSearch').value = '';
        renderList();
    }));
    el('psSearch').addEventListener('input', renderList);
    el('psMissingOnly').addEventListener('click', () => {
        missingOnly = !missingOnly;
        el('psMissingOnly').classList.toggle('active', missingOnly);
        el('psMissingOnly').setAttribute('aria-pressed', missingOnly ? 'true' : 'false');
        renderList();
    });

    // =====================================================================
    //  3. PREVIEW:  CMPY-DEPT-YYMM-XXXXX
    // =====================================================================
    function fillPreviewSelects() {
        const opts = (list, first) => (first ? `<option value="">${esc(first)}</option>` : '')
            + list.map(it => `<option value="${esc(it.key)}">${esc(it.name)}</option>`).join('');
        const pick = (list, want) => {
            const w = key(want);
            if (w && list.some(it => it.key === w)) return w;
            const top = list.slice().sort((a, b) => b.users - a.users)[0];
            return top ? top.key : '';
        };
        el('psPrevCompany').innerHTML = opts(state.lists.company || []);
        el('psPrevDept').innerHTML    = opts(state.lists.department || []);
        el('psPrevArea').innerHTML    = opts(state.lists.area || [], 'Branch: none (Head Office)');
        el('psPrevCompany').value = pick(state.lists.company || [], cfg.myCompany);
        el('psPrevDept').value    = pick(state.lists.department || [], cfg.myDepartment);
        el('psPrevArea').value    = '';
    }

    const find = (k, v) => (state.lists[k] || []).find(it => it.key === v);

    function refresh() {
        if (!state) return;
        const cmpyIt = find('company', el('psPrevCompany').value);
        const deptIt = find('department', el('psPrevDept').value);
        const areaIt = find('area', el('psPrevArea').value);
        const ok = v => v !== '' && isValid(v);

        const cmpy = cmpyIt && ok(cmpyIt.abbr) ? cmpyIt.abbr : '';
        let dept, deptLbl = 'Department', note = [];
        if (areaIt && ok(areaIt.abbr))      { dept = areaIt.abbr; deptLbl = 'Branch'; note.push('Branch <b>' + esc(areaIt.name) + '</b> replaces the department part.'); }
        else if (deptIt && ok(deptIt.abbr)) { dept = deptIt.abbr; }
        else                                { dept = isValid(state.def) && state.def ? state.def : 'PURCH'; deptLbl = 'Default';
                                              if (deptIt) note.push('<b>' + esc(deptIt.name) + '</b> has no prefix, so the default is used.'); }

        const showCmpy = state.include && cmpy !== '';
        if (state.include && cmpyIt && cmpy === '') note.push('<b>' + esc(cmpyIt.name) + '</b> has no company prefix, so that part is skipped.');

        // Lahat ng preview (malaki sa Number Format, maliit sa Prefixes)
        const segs = n => modalEl.querySelectorAll('[data-seg="' + n + '"]');
        segs('cmpy').forEach(x => { x.querySelector('b').textContent = cmpy || 'CMPY'; x.classList.toggle('is-off', !showCmpy); });
        modalEl.querySelectorAll('[data-sep="cmpy"]').forEach(x => x.classList.toggle('is-off', !showCmpy));
        segs('dept').forEach(x => { x.querySelector('b').textContent = dept; const sm = x.querySelector('small'); if (sm) sm.textContent = deptLbl; });
        segs('date').forEach(x => { x.querySelector('b').textContent = yymm(); });
        el('psPreviewNote').innerHTML = note.join(' ');
        el('psPreview').setAttribute('aria-label', 'Preview: ' + [showCmpy ? cmpy : null, dept, yymm(), '00001'].filter(Boolean).join('-'));

        checkSave();
    }
    ['psPrevCompany', 'psPrevDept', 'psPrevArea'].forEach(id => el(id).addEventListener('change', refresh));

    el('psIncludeCompany').addEventListener('change', e => { state.include = e.target.checked; refresh(); });
    el('psDefaultDept').addEventListener('input', e => {
        e.target.value = e.target.value.toUpperCase().replace(/\s+/g, '');
        state.def = e.target.value;
        e.target.classList.toggle('is-invalid', state.def === '' || !isValid(state.def));
        renderList();                    // "Uses PURCH" sa listahan
        refresh();
    });

    // =====================================================================
    //  4. SAVE
    // =====================================================================
    function changes() {
        const items = [];
        Object.keys(state.lists).forEach(k => state.lists[k].forEach(it => {
            if (it.abbr !== it.orig) items.push({ kind: k, name: it.name, abbr: it.abbr });
        }));
        return items;
    }
    function invalidCount() {
        let n = state.def === '' || !isValid(state.def) ? 1 : 0;
        Object.keys(state.lists).forEach(k => state.lists[k].forEach(it => { if (!isValid(it.abbr)) n++; }));
        return n;
    }
    function isDirty() {
        return !!state && (state.include !== original.include || state.def !== original.def || changes().length > 0);
    }
    function setHint(html, tone) {
        el('psHint').className = 'ps-hint me-auto' + (tone ? ' is-' + tone : '');
        el('psHint').innerHTML = html;
    }
    function checkSave() {
        footerMode();
        const bad = invalidCount(), n = changes().length + (state.include !== original.include ? 1 : 0) + (state.def !== original.def ? 1 : 0);
        el('psSave').disabled = saving || bad > 0 || n === 0;
        if (saving) return;
        if (bad)    setHint('<i class="bi bi-exclamation-circle me-1"></i>' + bad + ' invalid prefix' + (bad === 1 ? '' : 'es') + '. Use letters, numbers or "-" (max 10).', 'warn');
        else if (n) setHint('<i class="bi bi-dot"></i>' + n + ' unsaved change' + (n === 1 ? '' : 's'), 'dirty');
        else        setHint('<i class="bi bi-check2 me-1"></i>All changes saved');
    }

    // ---------------------------------------------------------------------
    //  CONFIRMATION (Bootstrap pop-up: itsmConfirm sa confirm_modal.js)
    // ---------------------------------------------------------------------
    //  Laging may confirmation bago mabago ang prefix / abbreviation:
    //  1. dry run sa server (walang sine-save) -> aling prefix ang magbabago
    //  2. pop-up: mga binago + epekto sa sequence (bagong 00001 o tuloy)
    //  3. Confirm -> saka lang ang totoong save
    // ---------------------------------------------------------------------
    function postJSON(url, body) {
        return fetch(url, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify(body)
        })
            .then(r => r.json().catch(() => ({ success: false, message: 'Unexpected server response. Please reload the page.' })))
            .then(res => { if (!res.success) throw new Error(res.message || 'Something went wrong. Please try again.'); return res; });
    }

    const pad5 = n => String(n).padStart(5, '0');
    /* "KOP-SVC-2611 → KOP-SRV-2611 (40 users): new sequence, starts at KOP-SRV-2611-00001" */
    function impactLines(impact) {
        return (impact || []).map(i => i.old_prefix + '  →  ' + i.new_prefix + '  (' + i.users + ' user' + (i.users === 1 ? '' : 's') + '): '
            + (i.status === 'continue'
                ? 'continues the existing sequence, next is ' + i.new_prefix + '-' + pad5(i.new_next)
                : 'new sequence, starts at ' + i.new_prefix + '-00001'));
    }
    const SEQ_NOTE = 'Existing LMR numbers stay the same. A prefix that is not used yet this month starts a new sequence at 00001; '
                   + 'a prefix that is already used continues from its last number.';

    /* Confirm (Bootstrap); fallback sa confirm() kapag wala ang confirm_modal.js */
    function askConfirm(opts) {
        if (typeof window.itsmConfirm === 'function') return window.itsmConfirm(opts);
        const ok = confirm(opts.title + '\n\n' + opts.message + '\n\n' + (opts.items || []).join('\n') + (opts.note ? '\n\n' + opts.note : ''));
        return ok && opts.onConfirm ? Promise.resolve(opts.onConfirm()).then(() => true, err => { toast(err.message, 'danger'); return false; }) : Promise.resolve(ok);
    }

    el('psSave').addEventListener('click', () => {
        if (saving || !isDirty() || invalidCount()) return;
        const payload = { include_company: state.include, default_dept: state.def, items: changes() };
        saving = true;
        el('psSave').disabled = true;
        el('psSave').innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Checking…';
        setHint('');

        const done = () => {
            saving = false;
            el('psSave').innerHTML = '<i class="fas fa-save me-1"></i>Save Settings';
            if (state) checkSave();
        };

        postJSON(URL_, { ...payload, dry_run: true })
            .then(dry => {
                const users = (dry.impact || []).reduce((n, i) => n + i.users, 0);
                const n = (dry.changes || []).length;
                const items = (dry.changes || []).map(c => '✎  ' + c.label + ':  ' + c.from + '  →  ' + c.to)
                    .concat(impactLines(dry.impact).map(t => '⇢  ' + t));
                return askConfirm({
                    title:   'Save LMR number changes?',
                    message: n + ' change' + (n === 1 ? '' : 's') + ' to the LMR number format. '
                           + (users
                               ? 'This may change the sequence: new LMR numbers of ' + users + ' active user' + (users === 1 ? '' : 's') + ' will use a different prefix.'
                               : 'No active user\'s LMR prefix changes right now.'),
                    items,
                    note:        SEQ_NOTE,
                    confirmText: 'Save changes',
                    variant:     'warning',
                    onConfirm: () => postJSON(URL_, payload).then(res => {
                        toast(res.message || 'LMR settings saved.', 'success');
                        const prev = { c: el('psPrevCompany').value, d: el('psPrevDept').value, a: el('psPrevArea').value };
                        apply(res.settings);
                        el('psPrevCompany').value = prev.c; el('psPrevDept').value = prev.d; el('psPrevArea').value = prev.a;
                        refresh();
                    })
                });
            })
            .catch(err => toast(err.message, 'danger'))
            .finally(done);
    });

    // =====================================================================
    //  6. SIDEBAR: mga kategorya ng settings (Number Format, Prefixes,
    //     Request Categories) + "Search settings…"
    // =====================================================================
    let pane = 'format';
    function showPane(name) {
        pane = name;
        modalEl.querySelectorAll('.ps-nav-item').forEach(b => {
            const on = b.dataset.pane === name;
            b.classList.toggle('active', on);
            on ? b.setAttribute('aria-current', 'page') : b.removeAttribute('aria-current');
        });
        modalEl.querySelectorAll('.ps-pane').forEach(p => p.classList.toggle('active', p.dataset.pane === name));
        const content = modalEl.querySelector('.ps-content');
        if (content) content.scrollTop = 0;
        footerMode();
    }
    /* Footer: Save Settings = LMR number lang; sa Categories nakatago (maliban kung may hindi pa naka-save) */
    function footerMode() {
        const pa     = pane.indexOf('pa_') === 0;                  // Approvers / Signature placement (purch_approval.js)
        const onCats = pane === 'categories' || pa;
        const dirty  = !!state && isDirty();
        el('psSave').classList.toggle('d-none', onCats && !dirty);
        el('psHint').classList.toggle('d-none', onCats && !dirty);
        el('psCatNote').classList.toggle('d-none', !onCats || dirty || pa);
        modalEl.dispatchEvent(new CustomEvent('ps:pane', { detail: pane }));
    }
    modalEl.querySelectorAll('.ps-nav-item').forEach(b => b.addEventListener('click', () => showPane(b.dataset.pane)));

    // Mga salitang hinahanap bawat seksyon
    const SECTIONS = [
        { pane: 'format',     icon: 'bi-hash',       title: 'Number Format',      words: 'format lmr number preview include company prefix switch default department sequence yymm' },
        { pane: 'prefixes',   icon: 'bi-tags',       title: 'Prefixes',           words: 'prefix abbreviation department company branch area code not set users move' },
        { pane: 'categories', icon: 'bi-collection', title: 'Request Categories', words: 'request category categories purchaser default add edit delete description' },
        { pane: 'pa_approvers', icon: 'bi-people', title: 'Approvers', words: 'approver approvers approval approve canvass canvassed by sign signature pending' },
        { pane: 'pa_map', icon: 'bi-arrows-move', title: 'Signature placement', words: 'signature placement map drag position form print approved canvassed' }
    ];

    function navSearch() {
        const q = key(el('psNavSearch').value);
        el('psNavMenu').classList.toggle('d-none', !!q);
        el('psNavResults').classList.toggle('d-none', !q);
        if (!q) { el('psNavResults').innerHTML = ''; return; }

        const hit = t => key(t).includes(q);
        const out = [];
        SECTIONS.filter(sct => modalEl.querySelector('.ps-nav-item[data-pane="' + sct.pane + '"]'))      // admin lang ang Approvers
            .filter(sct => hit(sct.title) || sct.words.split(' ').some(w => w.startsWith(q) || q.includes(w)))
            .forEach(sct => out.push({ group: 'Settings', icon: sct.icon, text: sct.title, sub: '', go: { pane: sct.pane } }));
        if (state) {
            [['department', 'Department', 'bi-diagram-3'], ['company', 'Company', 'bi-building'], ['area', 'Branch', 'bi-geo-alt']].forEach(([k, label, icon]) =>
                (state.lists[k] || []).filter(it => hit(it.name) || (it.abbr && hit(it.abbr))).slice(0, 8)
                    .forEach(it => out.push({ group: 'Prefixes', icon, text: it.name, sub: label + (it.abbr ? ' · ' + it.abbr : ' · not set'), go: { pane: 'prefixes', kind: k, name: it.name } })));
        }
        cats.list.filter(c => hit(c.name) || hit(c.description) || hit(c.purchaser)).slice(0, 8)
            .forEach(c => out.push({ group: 'Request Categories', icon: 'bi-collection', text: c.name, sub: c.purchaser || 'No purchaser', go: { pane: 'categories', cat: c.name } }));

        let last = '';
        el('psNavResults').innerHTML = out.length ? out.map((r, i) => {
            const head = r.group !== last ? '<div class="ps-nav-group">' + esc(r.group) + '</div>' : '';
            last = r.group;
            return head + `<button type="button" class="ps-nav-item ps-nav-hit" role="option" data-hit="${i}">
                <i class="bi ${r.icon}"></i><span class="min-w-0"><span class="d-block text-truncate">${esc(r.text)}</span>
                ${r.sub ? `<small class="d-block text-truncate">${esc(r.sub)}</small>` : ''}</span></button>`;
        }).join('') : '<div class="ps-nav-empty">No settings match “' + esc(el('psNavSearch').value.trim()) + '”.</div>';
        el('psNavResults')._hits = out;
    }
    el('psNavSearch').addEventListener('input', navSearch);
    el('psNavSearch').addEventListener('keydown', e => {
        if (e.key === 'Enter') { e.preventDefault(); const f = el('psNavResults').querySelector('[data-hit]'); if (f) f.click(); }
        if (e.key === 'ArrowDown') { e.preventDefault(); const f = el('psNavResults').querySelector('[data-hit]'); if (f) f.focus(); }
    });
    el('psNavResults').addEventListener('keydown', e => {
        const all = Array.from(el('psNavResults').querySelectorAll('[data-hit]'));
        const i = all.indexOf(document.activeElement);
        if (e.key === 'ArrowDown' && all[i + 1]) { e.preventDefault(); all[i + 1].focus(); }
        if (e.key === 'ArrowUp') { e.preventDefault(); (all[i - 1] || el('psNavSearch')).focus(); }
    });
    el('psNavResults').addEventListener('click', e => {
        const b = e.target.closest('[data-hit]');
        if (!b) return;
        const go = (el('psNavResults')._hits || [])[+b.dataset.hit].go;
        showPane(go.pane);
        if (go.kind) {
            const tab = modalEl.querySelector('.ps-tab[data-kind="' + go.kind + '"]');
            if (tab) tab.click();
            el('psSearch').value = go.name;
            renderList();
            const inp = el('psList').querySelector('.ps-abbr');
            if (inp) { inp.focus(); inp.select(); }
        }
        if (go.cat) { el('pcSearch').value = go.cat; renderCats(); }
    });

    // =====================================================================
    //  7. REQUEST CATEGORIES (dating admin/ticket/lmr_category.php)
    // =====================================================================
    //  Diretsong nase-save ang bawat galaw (hindi sa "Save Settings").
    //  Add / Edit -> editor overlay (#pcSheet); Delete -> confirm pop-up
    //  (bawal kapag may LMR na gumagamit).
    // ---------------------------------------------------------------------
    const CAT_URL = 'ticket/includes/lmr_categories.php';
    const cats = { list: [], purchasers: [], editing: null, busy: false };

    function loadCategories() {
        el('pcList').innerHTML = '<div class="ps-empty"><span class="spinner-border spinner-border-sm"></span></div>';
        return fetch(CAT_URL, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(r => r.json().catch(() => ({ success: false, message: 'Your session may have expired. Please reload the page.' })))
            .then(res => { if (!res.success) throw new Error(res.message || 'Could not load the categories.'); applyCats(res); })
            .catch(err => { el('pcList').innerHTML = '<div class="ps-empty text-danger"><i class="bi bi-exclamation-triangle"></i>' + esc(err.message) + '</div>'; });
    }

    function applyCats(res) {
        cats.list = res.categories || [];
        cats.purchasers = res.purchasers || [];
        el('psNavCatCount').textContent = cats.list.length;
        // Filter ng purchaser: mga purchaser na may category
        const used = new Map();
        cats.list.forEach(c => { if (c.purchaser_id) used.set(String(c.purchaser_id), c.purchaser || ('User #' + c.purchaser_id)); });
        const keep = el('pcPurchaserFilter').value;
        el('pcPurchaserFilter').innerHTML = '<option value="">All purchasers</option>'
            + [...used.entries()].sort((a, b) => a[1].localeCompare(b[1])).map(([id, n]) => `<option value="${esc(id)}">${esc(n)}</option>`).join('');
        if (used.has(keep)) el('pcPurchaserFilter').value = keep;
        renderCats();
        syncPageCategories();
        if (el('psNavSearch').value) navSearch();
    }

    function renderCats() {
        const q = key(el('pcSearch').value), pid = el('pcPurchaserFilter').value;
        const list = cats.list.filter(c => (!pid || String(c.purchaser_id) === pid)
            && (!q || key(c.name).includes(q) || key(c.description).includes(q) || key(c.purchaser).includes(q)));
        el('pcList').innerHTML = list.length ? list.map(c => `
            <div class="ps-cat-row" role="listitem" data-cat="${c.id}">
                <div class="ps-cat-main">
                    <div class="ps-cat-name">${esc(c.name)}</div>
                    <div class="ps-cat-desc" title="${esc(c.description)}">${esc(c.description) || '<span class="text-muted">No description</span>'}</div>
                    <div class="ps-cat-meta">
                        <span class="ps-cat-used${c.used ? '' : ' is-zero'}"><i class="bi bi-receipt"></i>${c.used ? 'Used in ' + c.used + ' LMR item' + (c.used === 1 ? '' : 's') : 'Not used yet'}</span>
                        ${c.created ? '<span><i class="bi bi-calendar3"></i>' + esc(c.created) + '</span>' : ''}
                    </div>
                </div>
                <div class="ps-cat-side">
                    <span class="ps-cat-purch${c.purchaser ? '' : ' is-none'}" title="${esc(c.purchaser_company)}">
                        <span class="ps-uavatar">${esc(initials(c.purchaser || '?'))}</span>${esc(c.purchaser || 'No purchaser')}
                    </span>
                    <div class="ps-cat-acts">
                        <button type="button" class="ps-icon-btn" data-cat-edit="${c.id}" title="Edit" aria-label="Edit ${esc(c.name)}"><i class="bi bi-pencil-square"></i></button>
                        <button type="button" class="ps-icon-btn is-danger" data-cat-del="${c.id}" title="${c.used ? 'In use: cannot delete' : 'Delete'}" aria-label="Delete ${esc(c.name)}"><i class="bi bi-trash3"></i></button>
                    </div>
                </div>
            </div>`).join('')
            : `<div class="ps-empty"><i class="bi bi-collection"></i>${cats.list.length ? 'No categories match your search.' : 'No categories yet. Add one to get started.'}</div>`;
    }
    el('pcSearch').addEventListener('input', renderCats);
    el('pcPurchaserFilter').addEventListener('change', renderCats);

    el('pcList').addEventListener('click', e => {
        const ed = e.target.closest('[data-cat-edit]'), del = e.target.closest('[data-cat-del]');
        if (ed)  openCat(cats.list.find(c => c.id === +ed.dataset.catEdit));
        if (del) deleteCat(cats.list.find(c => c.id === +del.dataset.catDel));
        if (!ed && !del) { const row = e.target.closest('.ps-cat-row'); if (row) openCat(cats.list.find(c => c.id === +row.dataset.cat)); }
    });
    el('pcAdd').addEventListener('click', () => openCat(null));

    // --- Editor ---
    function openCat(c) {
        cats.editing = c || null;
        el('pcSheetTitle').textContent = c ? 'Edit Category' : 'Add Category';
        el('pcSheetSub').textContent = c ? c.name : 'Requestors will see it when creating an LMR.';
        el('pcName').value = c ? c.name : '';
        el('pcDesc').value = c ? c.description : '';
        // Purchasers: nakagrupo ayon sa company
        const groups = {};
        cats.purchasers.forEach(p => { (groups[p.company || 'Other'] = groups[p.company || 'Other'] || []).push(p); });
        let html = '<option value="">Choose a purchaser…</option>' + Object.keys(groups).map(g =>
            `<optgroup label="${esc(g)}">` + groups[g].map(p => `<option value="${p.id}">${esc(p.name)}</option>`).join('') + '</optgroup>').join('');
        if (c && c.purchaser_id && !cats.purchasers.some(p => p.id === c.purchaser_id)) {
            html += `<option value="${c.purchaser_id}">${esc(c.purchaser || 'User #' + c.purchaser_id)} (not active in Purchasing)</option>`;
        }
        el('pcPurchaser').innerHTML = html;
        el('pcPurchaser').value = c && c.purchaser_id ? String(c.purchaser_id) : '';
        el('pcUsage').classList.toggle('d-none', !(c && c.used));
        el('pcUsage').innerHTML = c && c.used ? '<i class="bi bi-info-circle me-1"></i>Used in <b>' + c.used + '</b> LMR item(s). A new name also shows on those requests.' : '';
        el('pcForm').querySelectorAll('.is-invalid').forEach(x => x.classList.remove('is-invalid'));
        el('pcSave').innerHTML = '<i class="fas fa-save me-1"></i>' + (c ? 'Save Category' : 'Add Category');
        el('pcSheet').classList.remove('d-none');
        requestAnimationFrame(() => el('pcSheet').classList.add('show'));
        setTimeout(() => el('pcName').focus(), 50);
    }
    function closeCat() {
        if (cats.busy) return;
        el('pcSheet').classList.remove('show');
        setTimeout(() => { if (!el('pcSheet').classList.contains('show')) el('pcSheet').classList.add('d-none'); }, 180);
    }
    el('pcSheet').addEventListener('click', e => { if (e.target.closest('[data-pc-close]')) closeCat(); });
    ['pcName', 'pcDesc', 'pcPurchaser'].forEach(id => el(id).addEventListener('input', () => el(id).classList.remove('is-invalid')));

    el('pcForm').addEventListener('submit', e => {
        e.preventDefault();
        if (cats.busy) return;
        const body = {
            action: cats.editing ? 'update' : 'create', id: cats.editing ? cats.editing.id : 0,
            name: el('pcName').value.trim(), description: el('pcDesc').value.trim(), purchaser_id: +el('pcPurchaser').value || 0
        };
        let bad = false;
        [['pcName', body.name], ['pcDesc', body.description], ['pcPurchaser', body.purchaser_id]].forEach(([id, v]) => {
            if (!v) { el(id).classList.add('is-invalid'); bad = true; }
        });
        if (bad) { el('pcForm').querySelector('.is-invalid').focus(); return; }

        cats.busy = true;
        el('pcSave').disabled = true;
        el('pcSave').innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';
        fetch(CAT_URL, { method: 'POST', credentials: 'same-origin',
                         headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body) })
            .then(r => r.json().catch(() => ({ success: false, message: 'Unexpected server response. Please reload the page.' })))
            .then(res => {
                if (!res.success) {
                    // Ipakita sa tamang field ang error ng server
                    const map = { name: 'pcName', description: 'pcDesc', purchaser_id: 'pcPurchaser' };
                    Object.keys(res.errors || {}).forEach(k => {
                        if (!map[k]) return;
                        el(map[k]).classList.add('is-invalid');
                        const fb = el(map[k]).parentElement.querySelector('.invalid-feedback');
                        if (fb) fb.textContent = res.errors[k];
                    });
                    throw new Error(res.message || 'Could not save the category.');
                }
                toast(res.message, 'success');
                applyCats(res);
                cats.busy = false;
                closeCat();
            })
            .catch(err => toast(err.message, 'danger'))
            .finally(() => {
                cats.busy = false;
                el('pcSave').disabled = false;
                el('pcSave').innerHTML = '<i class="fas fa-save me-1"></i>' + (cats.editing ? 'Save Category' : 'Add Category');
            });
    });

    function deleteCat(c) {
        if (!c) return;
        if (c.used) {
            askConfirm({
                title: 'Cannot delete this category',
                message: '"' + c.name + '" is used in ' + c.used + ' LMR item(s). Deleting it would leave those requests without a category.',
                note: 'Rename it or change its description instead.',
                confirmText: 'Edit instead', variant: 'primary'
            }).then(ok => { if (ok) openCat(c); });
            return;
        }
        askConfirm({
            title: 'Delete this category?',
            message: 'Requestors will no longer be able to choose it. This cannot be undone.',
            items: [c.name + (c.purchaser ? '  ·  ' + c.purchaser : '')],
            confirmText: 'Delete', variant: 'danger',
            onConfirm: () => postJSON(CAT_URL, { action: 'delete', id: c.id }).then(res => { toast(res.message, 'success'); applyCats(res); })
        });
    }

    /* Panatilihing tugma ang mga Category dropdown ng page (filter, Details, Bulk) */
    function syncPageCategories() {
        [['pfCategory', 'All Categories'], ['purchCategory', 'N/A'], ['bulkCategory', 'No Change']].forEach(([id, first]) => {
            const sel = document.getElementById(id);
            if (!sel) return;
            const keep = sel.value;
            sel.innerHTML = `<option value="">${esc(first)}</option>` + cats.list.map(c => `<option value="${c.id}">${esc(c.name)}</option>`).join('');
            sel.value = [...sel.options].some(o => o.value === keep) ? keep : '';
        });
    }

    // =====================================================================
    //  5. USERS POP-UP (click sa "N users") + MOVE TO ANOTHER DEPARTMENT
    // =====================================================================
    //  Nasa loob ng Settings pop-up (#psSheet). Admin lang ang may
    //  checkbox, ⋮, right-click menu at "Move to another department".
    // ---------------------------------------------------------------------
    const USERS_URL = 'ticket/includes/lmr_dept_users.php';
    const KIND_WORD = { department: 'department', company: 'company', area: 'branch' };
    const KIND_ICON = { department: 'bi-diagram-3', company: 'bi-building', area: 'bi-geo-alt' };
    const sheet = { open: false, kind: '', key: '', name: '', users: [], depts: [], canMove: false,
                    filter: 'all', picked: new Set(), moveIds: [], busy: false };
    const initials = n => { const p = String(n || '').replace(/,/g, ' ').trim().split(/\s+/).filter(Boolean);
                            return p.length ? (p[0][0] + (p.length > 1 ? p[p.length - 1][0] : '')).toUpperCase() : '?'; };

    el('psList').addEventListener('click', e => {
        const b = e.target.closest('[data-users]');
        if (b) openSheet(kind, b.dataset.users);
    });

    function openSheet(k, itemKey) {
        const it = find(k, itemKey);
        Object.assign(sheet, { open: true, kind: k, key: itemKey, name: it ? it.name : itemKey, users: [], filter: 'all', busy: false });
        sheet.picked.clear();
        el('psSheetIcon').innerHTML = '<i class="bi ' + KIND_ICON[k] + '"></i>';
        el('psSheetTitle').textContent = 'Users in ' + sheet.name;
        el('psSheetSub').textContent = 'Loading…';
        el('psUserSearch').value = '';
        modalEl.querySelectorAll('[data-ufilter]').forEach(b => b.classList.toggle('active', b.dataset.ufilter === 'all'));
        el('psUList').innerHTML = '<div class="ps-empty"><span class="spinner-border spinner-border-sm"></span></div>';
        closeMove();
        el('psSheet').classList.remove('d-none');
        requestAnimationFrame(() => el('psSheet').classList.add('show'));
        loadUsers().then(() => el('psUserSearch').focus());
    }

    function loadUsers() {
        return fetch(USERS_URL + '?kind=' + encodeURIComponent(sheet.kind) + '&key=' + encodeURIComponent(sheet.key),
                     { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(r => r.json().catch(() => ({ success: false, message: 'Your session may have expired. Please reload the page.' })))
            .then(res => {
                if (!res.success) throw new Error(res.message || 'Could not load the users.');
                sheet.users   = res.users || [];
                sheet.depts   = res.departments || [];
                sheet.canMove = !!res.can_move;
                sheet.name    = res.name || sheet.name;
                el('psSheetTitle').textContent = 'Users in ' + sheet.name;
                el('psDeptOptions').innerHTML = sheet.depts.map(d => `<option value="${esc(d)}"></option>`).join('');
                const ids = new Set(sheet.users.map(u => u.id));
                sheet.picked.forEach(id => { if (!ids.has(id)) sheet.picked.delete(id); });
                el('psSheet').classList.toggle('can-move', sheet.canMove);
                el('psSheetTip').innerHTML = sheet.canMove
                    ? '<i class="bi bi-lightbulb me-1"></i>Tick users, or <b>right-click</b> a user (or use <i class="bi bi-three-dots-vertical"></i>), to <b>move them to another department</b>.'
                    : '<i class="bi bi-lock me-1"></i>View only. Only admins can move users to another department.';
                renderUsers();
            })
            .catch(err => {
                el('psSheetSub').textContent = '';
                el('psUList').innerHTML = '<div class="ps-empty text-danger"><i class="bi bi-exclamation-triangle"></i>' + esc(err.message) + '</div>';
            });
    }

    function shownUsers() {
        const q = key(el('psUserSearch').value);
        return sheet.users.filter(u =>
            (sheet.filter === 'all' || (sheet.filter === 'active') === u.active) &&
            (!q || [u.name, u.position, u.emp_id, u.company, u.area, u.department].some(v => key(v).includes(q))));
    }

    function renderUsers() {
        const active = sheet.users.filter(u => u.active).length;
        el('psSheetSub').textContent = sheet.users.length + ' user' + (sheet.users.length === 1 ? '' : 's') + ' · ' + active + ' active'
            + (sheet.kind !== 'department' ? ' · ' + KIND_WORD[sheet.kind] : '');
        const list = shownUsers();
        el('psUList').innerHTML = list.length ? list.map(u => `
            <div class="ps-urow${u.active ? '' : ' is-inactive'}${sheet.picked.has(u.id) ? ' is-picked' : ''}" role="listitem" data-uid="${u.id}" tabindex="-1">
                ${sheet.canMove ? `<label class="ps-ucheck"><input type="checkbox" class="form-check-input" data-pick="${u.id}"${sheet.picked.has(u.id) ? ' checked' : ''} aria-label="Select ${esc(u.name)}"></label>` : ''}
                <span class="ps-uavatar" aria-hidden="true">${esc(initials(u.name))}</span>
                <div class="ps-umain">
                    <div class="ps-uname">${esc(u.name)}
                        ${u.admin ? '<span class="ps-badge ps-badge-admin">Admin</span>' : ''}
                        ${u.active ? '' : '<span class="ps-badge">Inactive</span>'}</div>
                    <div class="ps-umeta">${[u.position, sheet.kind !== 'department' ? u.department : '', u.company, u.area].filter(Boolean).map(esc).join(' · ') || '—'}</div>
                </div>
                <span class="ps-uemp">${esc(u.emp_id && u.emp_id !== 'N/A' ? u.emp_id : '—')}</span>
                ${sheet.canMove ? `<button type="button" class="ps-ukebab" data-kebab="${u.id}" aria-label="Actions for ${esc(u.name)}" title="Actions"><i class="bi bi-three-dots-vertical"></i></button>` : ''}
            </div>`).join('')
            : `<div class="ps-empty"><i class="bi bi-person-x"></i>${sheet.users.length ? 'No users match your search.' : 'No users here.'}</div>`;
        refreshPicked();
    }

    function refreshPicked() {
        const shown = shownUsers().map(u => u.id);
        const n = shown.filter(id => sheet.picked.has(id)).length;
        el('psUCheckAll').checked = shown.length > 0 && n === shown.length;
        el('psUCheckAll').indeterminate = n > 0 && n < shown.length;
        el('psSelCount').textContent = sheet.picked.size;
        el('psSelBar').classList.toggle('show', sheet.canMove && sheet.picked.size > 0 && el('psMove').classList.contains('d-none'));
        modalEl.querySelectorAll('#psUList .ps-urow').forEach(r => r.classList.toggle('is-picked', sheet.picked.has(+r.dataset.uid)));
    }

    function closeSheet() {
        if (sheet.busy) return;
        sheet.open = false;
        hideCm();
        el('psSheet').classList.remove('show');
        setTimeout(() => { if (!sheet.open) el('psSheet').classList.add('d-none'); }, 180);
    }

    // Mga galaw sa loob ng users pop-up
    el('psSheet').addEventListener('click', e => {
        if (e.target.closest('[data-sheet-close]')) { closeSheet(); return; }
        const f = e.target.closest('[data-ufilter]');
        if (f) {
            sheet.filter = f.dataset.ufilter;
            modalEl.querySelectorAll('[data-ufilter]').forEach(b => b.classList.toggle('active', b === f));
            renderUsers();
            return;
        }
        const kb = e.target.closest('[data-kebab]');
        if (kb) { const r = kb.getBoundingClientRect(); showCm(+kb.dataset.kebab, r.right, r.bottom + 4, true); return; }
        // Click sa row (hindi sa checkbox / button) = piliin
        const row = e.target.closest('.ps-urow');
        if (row && sheet.canMove && !e.target.closest('input, button, label')) togglePick(+row.dataset.uid);
    });
    el('psUList').addEventListener('change', e => {
        if (e.target.dataset.pick) togglePick(+e.target.dataset.pick, e.target.checked);
    });
    el('psUCheckAll').addEventListener('change', e => {
        shownUsers().forEach(u => e.target.checked ? sheet.picked.add(u.id) : sheet.picked.delete(u.id));
        renderUsers();
    });
    el('psUserSearch').addEventListener('input', renderUsers);
    el('psSelClear').addEventListener('click', () => { sheet.picked.clear(); renderUsers(); });
    el('psMoveOpen').addEventListener('click', () => openMove([...sheet.picked]));

    function togglePick(id, on) {
        if (on === undefined) on = !sheet.picked.has(id);
        on ? sheet.picked.add(id) : sheet.picked.delete(id);
        const box = el('psUList').querySelector('[data-pick="' + id + '"]');
        if (box) box.checked = on;
        refreshPicked();
    }

    // ---------------------------------------------------------------------
    //  Right-click menu
    // ---------------------------------------------------------------------
    let cmUser = null;
    function showCm(uid, x, y, alignRight) {
        const u = sheet.users.find(x => x.id === uid);
        if (!u || !sheet.canMove) return;
        cmUser = u;
        // Kapag kasama sa mga napili: lahat ng napili ang ililipat
        const many = sheet.picked.has(uid) && sheet.picked.size > 1;
        el('psCmTitle').textContent = many ? sheet.picked.size + ' selected users' : u.name;
        el('psCmMoveLbl').textContent = many ? 'Move ' + sheet.picked.size + ' users to another department…' : 'Move to another department…';
        el('psCmSelLbl').textContent = sheet.picked.has(uid) ? 'Unselect' : 'Select';
        const cm = el('psCm');
        cm.classList.add('show');
        cm.setAttribute('aria-hidden', 'false');
        const w = cm.offsetWidth, h = cm.offsetHeight;
        cm.style.left = Math.max(8, Math.min((alignRight ? x - w : x), window.innerWidth - w - 8)) + 'px';
        cm.style.top  = Math.max(8, Math.min(y, window.innerHeight - h - 8)) + 'px';
        cm.querySelector('button').focus();
    }
    function hideCm() {
        el('psCm').classList.remove('show');
        el('psCm').setAttribute('aria-hidden', 'true');
    }
    el('psUList').addEventListener('contextmenu', e => {
        const row = e.target.closest('.ps-urow');
        if (!row || !sheet.canMove) return;
        e.preventDefault();
        showCm(+row.dataset.uid, e.clientX, e.clientY, false);
    });
    el('psCm').addEventListener('click', e => {
        const b = e.target.closest('[data-cm]');
        if (!b || !cmUser) return;
        const u = cmUser;
        hideCm();
        if (b.dataset.cm === 'move')   openMove(sheet.picked.has(u.id) && sheet.picked.size > 1 ? [...sheet.picked] : [u.id]);
        if (b.dataset.cm === 'select') togglePick(u.id);
        if (b.dataset.cm === 'copy' && navigator.clipboard) navigator.clipboard.writeText(u.name).then(() => toast('Name copied.', 'success'));
    });
    document.addEventListener('mousedown', e => { if (!e.target.closest('#psCm')) hideCm(); });
    el('psUList').addEventListener('scroll', hideCm);

    // ---------------------------------------------------------------------
    //  Move to another department
    // ---------------------------------------------------------------------
    function openMove(ids) {
        if (!ids.length) return;
        sheet.moveIds = ids;
        const one = ids.length === 1 ? sheet.users.find(u => u.id === ids[0]) : null;
        el('psMoveWho').textContent = one ? one.name : ids.length + ' users';
        el('psMoveTo').value = '';
        el('psMove').classList.remove('d-none');
        el('psSelBar').classList.remove('show');
        checkMove();
        el('psMoveTo').focus();
    }
    function closeMove() {
        el('psMove').classList.add('d-none');
        sheet.moveIds = [];
        if (sheet.open) refreshPicked();
    }
    function checkMove() {
        const v = el('psMoveTo').value.trim().replace(/\s+/g, ' ');
        const match = sheet.depts.find(d => key(d) === key(v));
        const current = sheet.moveIds.map(id => sheet.users.find(u => u.id === id)).filter(Boolean);
        const same = match && current.length && current.every(u => key(u.department) === key(match));
        let hint = '', tone = '';
        if (!v)          hint = 'Pick an existing department from the list, or type a new one.';
        else if (same)   { hint = (current.length === 1 ? 'This user is' : 'These users are') + ' already in <b>' + esc(match) + '</b>.'; tone = 'warn'; }
        else if (match)  hint = '<i class="bi bi-check-circle me-1"></i>Existing department: <b>' + esc(match) + '</b>';
        else             { hint = '<i class="bi bi-plus-circle me-1"></i><b>New department</b> “' + esc(v) + '” will be created. Check the spelling.'; tone = 'new'; }
        el('psMoveHint').className = 'ps-move-hint' + (tone ? ' is-' + tone : '');
        el('psMoveHint').innerHTML = hint;
        el('psMoveGo').disabled = sheet.busy || !v || same || v.length > 100;
    }
    el('psMoveTo').addEventListener('input', checkMove);
    el('psMoveTo').addEventListener('keydown', e => { if (e.key === 'Enter' && !el('psMoveGo').disabled) { e.preventDefault(); el('psMoveGo').click(); } });
    el('psMoveCancel').addEventListener('click', closeMove);

    el('psMoveGo').addEventListener('click', () => {
        const target = el('psMoveTo').value.trim().replace(/\s+/g, ' ');
        const ids = sheet.moveIds.slice();
        if (!target || !ids.length || sheet.busy) return;
        const who = ids.length === 1 ? (sheet.users.find(u => u.id === ids[0]) || {}).name : ids.length + ' users';
        sheet.busy = true;
        el('psMoveGo').disabled = true;
        el('psMoveGo').innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Checking…';

        const done = () => {
            sheet.busy = false;
            el('psMoveGo').innerHTML = '<i class="bi bi-check2 me-1"></i>Move';
            if (!el('psMove').classList.contains('d-none')) checkMove();
        };

        postJSON(USERS_URL, { user_ids: ids, department: target, dry_run: true })
            .then(dry => {
                if (!dry.dry_run) { toast(dry.message, 'info'); return; }          // nandoon na sila
                const dept = dry.department || target;
                const items = impactLines(dry.impact).map(t => '⇢  ' + t);
                return askConfirm({
                    title:   'Move to another department?',
                    message: 'Move ' + who + ' to the "' + dept + '" department' + (dry.is_new ? ' (a NEW department)' : '') + '? '
                           + 'Their department controls what they can see in the system (e.g. Purchasing access)'
                           + (items.length ? ', and their new LMR numbers will use a different prefix, which may change the sequence:' : '.'),
                    items,
                    note:        items.length ? SEQ_NOTE : '',
                    confirmText: 'Move',
                    variant:     'warning',
                    onConfirm: () => postJSON(USERS_URL, { user_ids: ids, department: target }).then(res => {
                        toast(res.message, 'success');
                        ids.forEach(id => sheet.picked.delete(id));
                        sheet.busy = false;
                        closeMove();
                        return Promise.all([loadUsers(), reloadCounts()]);
                    })
                });
            })
            .catch(err => toast(err.message, 'danger'))
            .finally(done);
    });

    /*
     * ---------------------------------------------------------------------
     *  reloadCounts()  -> bagong bilang ng user sa Settings (pagkalipat)
     * ---------------------------------------------------------------------
     *  Hindi nawawala ang hindi pa naka-save na abbreviation: pinagsasama
     *  ang bagong listahan sa kasalukuyang binago.
     * ---------------------------------------------------------------------
     */
    function reloadCounts() {
        return fetch(URL_, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(r => r.json())
            .then(res => {
                if (!res.success || !state) return;
                Object.keys(res.settings.lists || {}).forEach(k => {
                    const old = new Map((state.lists[k] || []).map(it => [it.key, it]));
                    state.lists[k] = res.settings.lists[k].map(it => {
                        const prev = old.get(it.key);
                        const orig = it.abbr || '';
                        return { ...it, orig, abbr: prev && prev.abbr !== prev.orig ? prev.abbr : orig };
                    });
                });
                const keep = { c: el('psPrevCompany').value, d: el('psPrevDept').value, a: el('psPrevArea').value };
                fillPreviewSelects();
                ['psPrevCompany', 'psPrevDept', 'psPrevArea'].forEach((id, i) => {
                    const v = [keep.c, keep.d, keep.a][i];
                    if (el(id).querySelector('option[value="' + CSS.escape(v) + '"]')) el(id).value = v;
                });
                renderList();
                refresh();
            })
            .catch(() => {});
    }

    // Esc: isara muna ang menu / users pop-up, hindi ang buong Settings
    modalEl.addEventListener('keydown', e => {
        if (e.key !== 'Escape') return;
        if (!el('pcSheet').classList.contains('d-none')) { e.stopPropagation(); e.preventDefault(); closeCat(); return; }
        if (el('psNavSearch') === document.activeElement && el('psNavSearch').value) { e.stopPropagation(); e.preventDefault(); el('psNavSearch').value = ''; navSearch(); return; }
        if (el('psCm').classList.contains('show')) { e.stopPropagation(); e.preventDefault(); hideCm(); return; }
        if (!el('psMove').classList.contains('d-none') && sheet.open) { e.stopPropagation(); e.preventDefault(); closeMove(); return; }
        if (sheet.open) { e.stopPropagation(); e.preventDefault(); closeSheet(); }
    }, true);

    // =====================================================================
    //  BUKAS / SARA
    // =====================================================================
    modalEl.addEventListener('show.bs.modal', load);

    // ?settings=categories (hal. galing sa lumang "LMR Category" link): buksan agad
    const wantPane = new URLSearchParams(location.search).get('settings');
    if (wantPane && ['format', 'prefixes', 'categories', 'pa_approvers', 'pa_map'].includes(wantPane) && modalEl.querySelector('.ps-nav-item[data-pane="' + wantPane + '"]')) {
        modalEl.addEventListener('shown.bs.modal', () => showPane(wantPane), { once: true });
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
        const u = new URL(location.href);
        u.searchParams.delete('settings');
        history.replaceState(null, '', u);
    }
    modalEl.addEventListener('hidden.bs.modal', () => {
        sheet.open = false; hideCm(); el('psSheet').classList.add('d-none'); el('psSheet').classList.remove('show');
        el('pcSheet').classList.add('d-none'); el('pcSheet').classList.remove('show');
    });
    modalEl.addEventListener('hide.bs.modal', e => {
        if (saving || sheet.busy || cats.busy) { e.preventDefault(); return; }
        if (isDirty() && !confirm('Discard your unsaved LMR settings?')) e.preventDefault();
    });
})();
