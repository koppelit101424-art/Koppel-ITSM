/*
 * ============================================================================
 *  SETTINGS PAGE - galaw
 * ============================================================================
 *  ANO ITO : Galaw ng admin/settings.php:
 *              - palit ng section (kaliwang listahan; #hash sa URL)
 *              - "Unsaved changes": naka-enable lang ang Save / Discard kapag may binago,
 *                may tuldok sa section, at babala bago umalis sa page
 *              - AJAX save bawat card; error sa mismong field
 *              - live na label ng minuto ("1 d 3 h") at haba ng business hours
 *              - placeholder chips ([ITEM]) na isinisingit sa cursor
 *              - holidays: add / delete (i-click ulit para kumpirmahin), filter
 *              - SEARCH sa header: suggestion dropdown ng lahat ng setting
 *                (↑ ↓ Enter Esc, "/" para mag-search); pagpili -> lipat, scroll, highlight
 *              - Tickets > round robin: search + dropdown na may checkbox + listahan ng napili
 *  GAMIT   : <script src="../assets/js/settings.js"></script> pagkatapos ng window.SETTINGS
 *            Kailangan: toast.js (showToast). Opsyonal: itsmBusy (form_guard.js)
 *  DATA    : window.SETTINGS = { holidays: [{id, date, label, desc}], today: 'YYYY-MM-DD' }
 *            POST ?ajax=settings_api  (admin/settings/settings_api.php)
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    const page = document.querySelector('.st-page');
    if (!page) return;
    const cfg   = window.SETTINGS || { holidays: [], today: '' };
    const toast = (m, t) => window.showToast ? showToast(m, t) : alert(m);
    const busy  = (b, on) => { if (window.itsmBusy) itsmBusy(b, on); else b.disabled = on; };
    const esc   = s => String(s == null ? '' : s).replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    function api(payload) {
        return fetch('?ajax=settings_api', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify(payload)
        }).then(async res => {
            let d;
            try { d = JSON.parse(await res.text()); }
            catch (_) { throw new Error(res.redirected ? 'Your session has expired. Please log in again.' : 'Unexpected server response.'); }
            if (!res.ok || !d.success) { const e = new Error(d.message || 'Could not save.'); e.data = d; throw e; }
            return d;
        });
    }

    /* ---------- SECTION NAV ---------- */
    const cards = [...page.querySelectorAll('[data-st-section]')];
    const navs  = [...page.querySelectorAll('[data-st-nav]')];
    function show(name, push) {
        if (!cards.some(c => c.dataset.stSection === name)) name = cards[0].dataset.stSection;
        cards.forEach(c => { c.hidden = c.dataset.stSection !== name; });
        navs.forEach(n => {
            const on = n.dataset.stNav === name;
            n.classList.toggle('active', on);
            on ? n.setAttribute('aria-current', 'page') : n.removeAttribute('aria-current');
        });
        if (push) history.replaceState(null, '', '#' + name);
    }
    navs.forEach(n => n.addEventListener('click', e => { e.preventDefault(); show(n.dataset.stNav, true); }));
    window.addEventListener('hashchange', () => show(location.hash.slice(1)));
    show(location.hash.slice(1));

    /* ---------- FORM -> object (sinusunod ang name="a[b][c]") ---------- */
    function toObject(form) {
        const out = {};
        form.querySelectorAll('input[name], select[name], textarea[name]').forEach(el => {
            if ((el.type === 'checkbox' || el.type === 'radio') && !el.checked) return;
            const keys = el.name.replace(/\]/g, '').split('[');
            let o = out;
            keys.forEach((k, i) => {
                if (i === keys.length - 1) o[k] = el.value;
                else o = (o[k] = o[k] || {});
            });
        });
        return out;
    }
    const snap = form => JSON.stringify(toObject(form));

    /* ---------- MGA FORM NA MAY SAVE BAR ---------- */
    const forms = cards.filter(c => c.tagName === 'FORM' && c.dataset.action);
    const base  = new Map();

    function setDirty(form) {
        const dirty = snap(form) !== base.get(form);
        form.classList.toggle('is-dirty', dirty);
        form.querySelector('[data-st-save]').disabled = !dirty;
        form.querySelector('[data-st-discard]').disabled = !dirty;
        const nav = navs.find(n => n.dataset.stNav === form.dataset.stSection);
        if (nav) nav.classList.toggle('is-dirty', dirty);
    }
    // Pagkatapos ma-save: ito na ang bagong "default" (para tama ang Discard)
    function commitDefaults(form) {
        form.querySelectorAll('input, textarea').forEach(el => {
            if (el.type === 'checkbox' || el.type === 'radio') el.defaultChecked = el.checked;
            else el.defaultValue = el.value;
        });
        form.querySelectorAll('select').forEach(s => [...s.options].forEach(o => { o.defaultSelected = o.selected; }));
        base.set(form, snap(form));
    }
    function clearErrors(form) { form.querySelectorAll('.is-invalid').forEach(x => x.classList.remove('is-invalid')); }
    function showErrors(form, errors) {
        let first = null;
        Object.keys(errors || {}).forEach(k => {
            const box = form.querySelector(`[data-field="${k}"]`);
            if (!box) return;
            box.classList.add('is-invalid');
            const err = box.querySelector('.st-err');
            if (err) err.textContent = errors[k];
            first = first || box;
        });
        if (first) {
            first.scrollIntoView({ behavior: 'smooth', block: 'center' });
            const f = first.querySelector('input, select, textarea');
            if (f) setTimeout(() => f.focus({ preventScroll: true }), 250);
        }
    }

    forms.forEach(form => {
        base.set(form, snap(form));
        const onEdit = e => {
            const box = e.target.closest('[data-field]');
            if (box) box.classList.remove('is-invalid');
            setDirty(form);
        };
        form.addEventListener('input', onEdit);
        form.addEventListener('change', onEdit);

        form.querySelector('[data-st-discard]').addEventListener('click', () => {
            form.reset();
            clearErrors(form);
            form.querySelectorAll('[data-st-min]').forEach(minHint);
            hoursHint();
            setDirty(form);
        });

        form.addEventListener('submit', e => {
            e.preventDefault();
            const btn = form.querySelector('[data-st-save]');
            if (btn.disabled) return;
            clearErrors(form);
            busy(btn, true);
            api(Object.assign({ action: form.dataset.action }, toObject(form)))
                .then(d => { commitDefaults(form); setDirty(form); toast(d.message, 'success'); })
                .catch(err => { showErrors(form, err.data && err.data.errors); toast(err.message, 'danger'); })
                .finally(() => { busy(btn, false); setDirty(form); });
        });
    });

    // Babala bago umalis kapag may hindi pa naka-save
    window.addEventListener('beforeunload', e => {
        if (forms.some(f => f.classList.contains('is-dirty'))) { e.preventDefault(); e.returnValue = ''; }
    });

    /* ---------- LIVE NA LABEL NG ORAS ---------- */
    function fmtMin(m) {
        m = Math.max(0, parseInt(m, 10) || 0);
        if (!m) return '0 min';
        const d = Math.floor(m / 1440), h = Math.floor((m % 1440) / 60), n = m % 60;
        return [d && d + ' d', h && h + ' h', n && n + ' min'].filter(Boolean).join(' ');
    }
    function minHint(inp) {
        const hint = inp.closest('[data-field]').querySelector('.st-min-hint');
        if (hint) hint.textContent = fmtMin(inp.value);
    }
    page.querySelectorAll('[data-st-min]').forEach(inp => inp.addEventListener('input', () => minHint(inp)));

    const start = document.getElementById('stStart'), end = document.getElementById('stEnd');
    function hoursHint() {
        const hint = document.getElementById('stHoursHint');
        if (!hint || !start || !end) return;
        const toMin = t => { const [a, b] = String(t).split(':').map(Number); return a * 60 + b; };
        const diff = start.value && end.value ? toMin(end.value) - toMin(start.value) : 0;
        hint.textContent = diff > 0 ? fmtMin(diff) + ' per working day' : 'End time must be later than the start time.';
    }
    [start, end].forEach(x => x && x.addEventListener('input', hoursHint));

    /* ---------- PLACEHOLDER CHIPS ---------- */
    page.addEventListener('click', e => {
        const tag = e.target.closest('[data-st-insert]');
        if (!tag) return;
        const ta = document.getElementById(tag.dataset.target);
        if (!ta) return;
        const s = ta.selectionStart ?? ta.value.length, en = ta.selectionEnd ?? s, text = tag.dataset.stInsert;
        ta.setRangeText(text, s, en, 'end');
        ta.focus();
        ta.dispatchEvent(new Event('input', { bubbles: true }));
    });

    /* ---------- HOLIDAYS ---------- */
    const holList = document.getElementById('stHolList');
    const holForm = document.getElementById('stHolForm');
    let holidays = cfg.holidays || [], holFilter = 'upcoming';
    const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    const dayDiff = d => Math.round((new Date(d + 'T00:00:00') - new Date(cfg.today + 'T00:00:00')) / 86400000);

    function renderHolidays() {
        if (!holList) return;
        const up = holidays.filter(x => x.date >= cfg.today), past = holidays.filter(x => x.date < cfg.today);
        document.getElementById('stHolUp').textContent = up.length;
        document.getElementById('stHolPast').textContent = past.length;
        document.getElementById('stHolAll').textContent = holidays.length;
        const list = holFilter === 'upcoming' ? up : holFilter === 'past' ? past.slice().reverse() : holidays;
        if (!list.length) {
            holList.innerHTML = `<li class="st-empty"><i class="fa-regular fa-calendar"></i>${
                holFilter === 'past' ? 'No past holidays.' : holFilter === 'upcoming' ? 'No upcoming holidays. Add one above.' : 'No holidays yet. Add one above.'}</li>`;
            return;
        }
        holList.innerHTML = list.map(x => {
            const [y, m, d] = x.date.split('-').map(Number);
            const n = dayDiff(x.date);
            const badge = n === 0 ? '<span class="st-hol-badge soon">Today</span>'
                        : n > 0 && n <= 30 ? `<span class="st-hol-badge soon">in ${n} day${n > 1 ? 's' : ''}</span>`
                        : n > 30 ? '<span class="st-hol-badge">Upcoming</span>' : '';
            return `<li class="st-hol${n < 0 ? ' is-past' : ''}">
                <span class="st-cal" aria-hidden="true"><span class="st-cal-m">${MONTHS[m - 1]}</span><span class="st-cal-d">${d}</span></span>
                <span class="min-w-0">
                    <span class="st-hol-name d-block">${esc(x.desc || 'Holiday')}${badge}</span>
                    <span class="st-hol-date">${esc(x.label)}</span>
                </span>
                <button type="button" class="st-hol-x" data-hol-del="${x.id}" title="Remove" aria-label="Remove ${esc(x.desc || 'holiday')}"><i class="fa-regular fa-trash-can"></i></button>
            </li>`;
        }).join('');
    }

    page.querySelectorAll('[data-hol-filter]').forEach(b => b.addEventListener('click', () => {
        holFilter = b.dataset.holFilter;
        page.querySelectorAll('[data-hol-filter]').forEach(x => x.classList.toggle('active', x === b));
        renderHolidays();
    }));

    if (holForm) {
        holForm.addEventListener('input', e => { const b = e.target.closest('[data-field]'); if (b) b.classList.remove('is-invalid'); });
        holForm.addEventListener('submit', e => {
            e.preventDefault();
            const btn = document.getElementById('stHolAdd');
            clearErrors(holForm);
            busy(btn, true);
            api({ action: 'add_holiday', date: holForm.date.value, desc: holForm.desc.value })
                .then(d => {
                    holidays = d.holidays;
                    holFilter = holForm.date.value >= cfg.today ? 'upcoming' : 'past';
                    page.querySelectorAll('[data-hol-filter]').forEach(x => x.classList.toggle('active', x.dataset.holFilter === holFilter));
                    holForm.reset();
                    renderHolidays();
                    toast(d.message, 'success');
                    holForm.date.focus();
                })
                .catch(err => { showErrors(holForm, err.data && err.data.errors); toast(err.message, 'danger'); })
                .finally(() => busy(btn, false));
        });
    }

    // Delete: unang click = "Remove?", pangalawang click = tanggal na
    if (holList) holList.addEventListener('click', e => {
        const b = e.target.closest('[data-hol-del]');
        if (!b) return;
        if (!b.classList.contains('confirm')) {
            holList.querySelectorAll('.st-hol-x.confirm').forEach(x => { x.classList.remove('confirm'); x.innerHTML = '<i class="fa-regular fa-trash-can"></i>'; });
            b.classList.add('confirm');
            b.textContent = 'Remove?';
            setTimeout(() => { if (b.isConnected && b.classList.contains('confirm')) { b.classList.remove('confirm'); b.innerHTML = '<i class="fa-regular fa-trash-can"></i>'; } }, 3000);
            return;
        }
        busy(b, true);
        api({ action: 'delete_holiday', id: +b.dataset.holDel })
            .then(d => { holidays = d.holidays; renderHolidays(); toast(d.message, 'success'); })
            .catch(err => { toast(err.message, 'danger'); busy(b, false); });
    });
    renderHolidays();

    /*
     * ---------- SEARCH NG SETTINGS (suggestion dropdown) ----------
     *  ANO ITO : Hinahanap ang setting ayon sa pangalan, paliwanag, section at
     *            keywords. Naka-grupo ayon sa section ang resulta.
     *  DATA    : galing sa mismong page (mga .st-row, .st-block, .st-sla-row)
     *            + listahan ng holidays
     *  OUTPUT  : pagpili -> show(section), scroll sa setting, highlight, focus sa control
     */
    const sInput = document.getElementById('stSearchInput');
    const sList  = document.getElementById('stSearchList');
    if (sInput && sList) {
        const txt = el => (el ? el.textContent : '').replace(/\s+/g, ' ').trim();
        const secMeta = {};
        navs.forEach(n => {
            secMeta[n.dataset.stNav] = {
                label: txt(n.querySelector('.st-nav-label')),
                desc: txt(n.querySelector('.st-nav-desc')),
                icon: (n.querySelector('.st-nav-ico i') || {}).className || 'fa-solid fa-gear'
            };
        });

        // Index ng lahat ng setting (isang beses lang; ang holidays ay dinadagdag tuwing search)
        const index = [];
        cards.forEach(card => {
            const sec = card.dataset.stSection, kw = card.dataset.stKeywords || '';
            index.push({ sec, title: secMeta[sec].label, desc: secMeta[sec].desc, kw, el: () => card, kind: 'section' });
            card.querySelectorAll('.st-row').forEach(row => index.push({
                sec, title: txt(row.querySelector('.st-row-text label')), desc: txt(row.querySelector('.st-row-text small')), kw, el: () => row
            }));
            card.querySelectorAll('.st-block').forEach(b => index.push({
                sec, title: txt(b.querySelector('.st-block-head b')) + ' email', desc: txt(b.querySelector('.st-block-head small')),
                kw: 'subject message body template placeholder', el: () => b
            }));
            card.querySelectorAll('.st-sla-row').forEach(r => {
                const p = txt(r.querySelector('.st-prio'));
                index.push({ sec, title: p + ' priority SLA', desc: 'First response and resolution targets', kw: 'response resolution minutes target', el: () => r });
            });
        });
        const addHol = document.getElementById('stHolForm');
        if (addHol) index.push({ sec: 'holidays', title: 'Add a holiday', desc: 'Exclude a date from the SLA clock', kw: 'new holiday date', el: () => addHol });

        let hits = [], active = -1;
        // Highlight: hinahati ang RAW na text, saka ine-escape bawat piraso (ligtas sa HTML)
        const reEsc = w => w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        const mark = (t, words) => {
            const ws = words.filter(Boolean);
            if (!ws.length) return esc(t);
            const re = new RegExp('(' + ws.map(reEsc).join('|') + ')', 'ig');
            return String(t).split(re).map((part, i) => i % 2 ? '<mark>' + esc(part) + '</mark>' : esc(part)).join('');
        };
        function search(q) {
            const words = q.toLowerCase().split(/\s+/).filter(Boolean);
            if (!words.length) return [];
            const all = index.concat(holidays.map(h => ({
                sec: 'holidays', title: h.desc || 'Holiday', desc: h.label, kw: 'holiday ' + h.date, hol: h.id,
                el: () => holList.querySelector(`[data-hol-del="${h.id}"]`)?.closest('.st-hol')
            })));
            return all.map(it => {
                const t = it.title.toLowerCase();
                const hay = [t, it.desc, secMeta[it.sec].label, it.kw].join(' ').toLowerCase();
                if (!words.every(w => hay.includes(w))) return null;
                const score = (t.startsWith(words[0]) ? 0 : t.includes(words[0]) ? 1 : 2) + (it.kind === 'section' ? -0.5 : 0);
                return Object.assign({ score }, it);
            }).filter(Boolean).sort((a, b) => a.score - b.score).slice(0, 12);
        }
        function open(on) { sList.hidden = !on; sInput.setAttribute('aria-expanded', on ? 'true' : 'false'); }
        function paint() {
            const q = sInput.value.trim();
            if (!q) { open(false); return; }
            const words = q.split(/\s+/).filter(Boolean);
            hits = search(q);
            active = hits.length ? 0 : -1;
            if (!hits.length) {
                sList.innerHTML = `<li class="st-search-empty"><i class="fa-solid fa-magnifying-glass"></i>No settings match "${esc(q)}".</li>`;
                open(true);
                return;
            }
            // Naka-grupo ayon sa section (sinusunod ang pagkakasunod ng resulta)
            const order = [...new Set(hits.map(h => h.sec))];
            let html = '', i = 0;
            const flat = [];
            order.forEach(sec => {
                html += `<li class="st-search-group" role="presentation">${esc(secMeta[sec].label)}</li>`;
                hits.filter(h => h.sec === sec).forEach(h => {
                    flat.push(h);
                    html += `<li class="st-search-item${i === 0 ? ' active' : ''}" role="option" id="stSOpt${i}" data-i="${i}">
                        <span class="st-search-item-ico"><i class="${h.hol ? 'fa-regular fa-calendar' : esc(secMeta[sec].icon)}"></i></span>
                        <span class="min-w-0"><b>${mark(h.title, words)}</b>${h.desc ? `<small>${mark(h.desc, words)}</small>` : ''}</span>
                        <i class="fa-solid fa-arrow-turn-down fa-rotate-90 st-search-go"></i>
                    </li>`;
                    i++;
                });
            });
            hits = flat;
            html += '<li class="st-search-foot" role="presentation"><span><kbd>↑</kbd> <kbd>↓</kbd> to move</span><span><kbd>Enter</kbd> to open</span><span><kbd>Esc</kbd> to close</span></li>';
            sList.innerHTML = html;
            sInput.setAttribute('aria-activedescendant', 'stSOpt0');
            open(true);
        }
        function move(d) {
            if (!hits.length) return;
            active = (active + d + hits.length) % hits.length;
            sList.querySelectorAll('.st-search-item').forEach(li => li.classList.toggle('active', +li.dataset.i === active));
            const el = sList.querySelector('.st-search-item.active');
            if (el) el.scrollIntoView({ block: 'nearest' });
            sInput.setAttribute('aria-activedescendant', 'stSOpt' + active);
        }
        function go(h) {
            if (!h) return;
            open(false);
            show(h.sec, true);
            if (h.hol) {                                   // siguraduhing nakikita sa listahan
                holFilter = 'all';
                page.querySelectorAll('[data-hol-filter]').forEach(x => x.classList.toggle('active', x.dataset.holFilter === 'all'));
                renderHolidays();
            }
            requestAnimationFrame(() => {
                const el = h.el();
                if (!el) return;
                el.scrollIntoView({ behavior: 'smooth', block: h.kind === 'section' ? 'start' : 'center' });
                if (h.kind === 'section') return;
                el.classList.remove('st-hit'); void el.offsetWidth; el.classList.add('st-hit');
                const ctl = el.querySelector('input:not([type=hidden]), select, textarea');
                if (ctl && !h.hol) setTimeout(() => ctl.focus({ preventScroll: true }), 350);
            });
        }

        sInput.addEventListener('input', paint);
        sInput.addEventListener('focus', () => { if (sInput.value.trim()) paint(); });
        sInput.addEventListener('blur', () => setTimeout(() => open(false), 120));
        sInput.addEventListener('keydown', e => {
            if (e.key === 'ArrowDown') { e.preventDefault(); sList.hidden ? paint() : move(1); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); move(-1); }
            else if (e.key === 'Enter') { e.preventDefault(); if (!sList.hidden) go(hits[active]); }
            else if (e.key === 'Escape') { if (!sList.hidden) { e.preventDefault(); open(false); } else { sInput.value = ''; sInput.blur(); } }
        });
        sList.addEventListener('mousedown', e => {
            const li = e.target.closest('.st-search-item');
            if (!li) return;
            e.preventDefault();
            go(hits[+li.dataset.i]);
        });
        // "/" kahit saan sa page (hindi habang nagta-type sa ibang field)
        document.addEventListener('keydown', e => {
            if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
            const t = e.target;
            if (t.closest && t.closest('input, textarea, select, [contenteditable="true"]')) return;
            e.preventDefault();
            sInput.focus();
            sInput.select();
        });
    }
    /* ---------- ROUND ROBIN: search + dropdown na may checkbox + listahan ng napili ----------
     * Ang mismong checkbox (name="ticket_rr_staff[id]") ay nasa dropdown, kaya gumagana
     * ang Save / Discard (form.reset) gaya ng ibang field. Ang listahan ay galing sa mga naka-check. */
    const rr = page.querySelector('.st-rr');
    if (rr) {
        const form   = rr.closest('form');
        const input  = rr.querySelector('.st-rr-search');
        const menu   = rr.querySelector('.st-rr-menu');
        const opts   = [...rr.querySelectorAll('.st-rr-opt')];
        const list   = rr.querySelector('.st-rr-list');
        const none   = rr.querySelector('.st-rr-none');
        const empty  = rr.querySelector('.st-rr-empty');
        const lastId = +rr.dataset.last || 0;                        // susunod = unang napili na lampas dito (tf_auto_assign)
        const box    = o => o.querySelector('input');
        let active   = -1;

        const mark = (text, q) => {
            const i = q ? text.toLowerCase().indexOf(q) : -1;
            return i < 0 ? esc(text) : esc(text.slice(0, i)) + '<mark>' + esc(text.slice(i, i + q.length)) + '</mark>' + esc(text.slice(i + q.length));
        };
        const shown = () => opts.filter(o => !o.hidden);
        function filter() {
            const q = input.value.trim().toLowerCase();
            opts.forEach(o => {
                const name = o.dataset.name, dept = o.dataset.dept;
                o.hidden = !!q && !(name + ' ' + dept).toLowerCase().includes(q);
                o.querySelector('b').innerHTML = mark(name, q);
                const sm = o.querySelector('small');
                if (sm) sm.innerHTML = mark(dept, q);
            });
            empty.hidden = shown().length > 0;
            setActive(-1);
        }
        function setActive(i) {
            const v = shown();
            opts.forEach(o => o.classList.remove('is-active'));
            active = v.length ? Math.max(-1, Math.min(i, v.length - 1)) : -1;
            if (active >= 0) { v[active].classList.add('is-active'); v[active].scrollIntoView({ block: 'nearest' }); }
        }
        const open  = () => { menu.hidden = false; input.setAttribute('aria-expanded', 'true'); };
        const close = () => { menu.hidden = true; input.setAttribute('aria-expanded', 'false'); input.value = ''; filter(); };

        function render() {
            const sel = opts.filter(o => box(o).checked)
                .sort((a, b) => +box(a).value - +box(b).value);      // ito ang ayos ng ikot (tf_rr_pool)
            const nextO  = sel.find(o => +box(o).value > lastId) || sel[0];
            const nextId = nextO ? box(nextO).value : '';
            list.innerHTML = sel.map((o, i) => `
                <li class="st-rr-item" data-id="${esc(box(o).value)}">
                    <span class="st-rr-no">${i + 1}</span>
                    <span class="st-rr-av">${esc(o.dataset.ini)}</span>
                    <span class="st-rr-txt"><b>${esc(o.dataset.name)}</b>${o.dataset.dept ? `<small>${esc(o.dataset.dept)}</small>` : ''}</span>
                    ${box(o).value === nextId ? '<span class="st-rr-next">Next</span>' : ''}
                    <button type="button" class="st-rr-x" data-rr-remove="${esc(box(o).value)}" aria-label="Remove ${esc(o.dataset.name)}" title="Remove"><i class="fa-solid fa-xmark"></i></button>
                </li>`).join('');
            none.hidden = sel.length > 0;
            rr.querySelector('.st-rr-sel-n').textContent = sel.length ? `· ${sel.length} of ${opts.length}` : '';
            rr.querySelector('.st-rr-count').textContent = `${sel.length} selected`;
            opts.forEach(o => o.setAttribute('aria-selected', box(o).checked ? 'true' : 'false'));
        }
        const changed = () => { render(); form.dispatchEvent(new Event('change', { bubbles: true })); };

        input.addEventListener('focus', () => { filter(); open(); });
        input.addEventListener('click', open);
        input.addEventListener('input', () => { filter(); open(); });
        input.addEventListener('keydown', e => {
            const v = shown();
            if (e.key === 'ArrowDown') { e.preventDefault(); open(); setActive(active + 1); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); setActive(active - 1); }
            else if (e.key === 'Enter') {
                e.preventDefault();                                   // hindi mag-submit ang form
                const o = active >= 0 ? v[active] : (v.length === 1 ? v[0] : null);
                if (o) { box(o).checked = !box(o).checked; changed(); }
            }
            else if (e.key === 'Escape') { if (!menu.hidden) { e.preventDefault(); close(); } }
            else if (e.key === 'Tab') close();
        });
        menu.addEventListener('mousedown', e => { if (!e.target.closest('input')) e.preventDefault(); });   // hindi mawala ang focus
        opts.forEach(o => box(o).addEventListener('change', render));
        menu.querySelector('[data-rr-all]').addEventListener('click', () => { shown().forEach(o => { box(o).checked = true; }); changed(); });
        menu.querySelector('[data-rr-none]').addEventListener('click', () => { shown().forEach(o => { box(o).checked = false; }); changed(); });
        list.addEventListener('click', e => {
            const b = e.target.closest('[data-rr-remove]');
            if (!b) return;
            const o = opts.find(x => box(x).value === b.dataset.rrRemove);
            if (o) { box(o).checked = false; changed(); }
        });
        document.addEventListener('click', e => { if (!rr.querySelector('.st-rr-pick').contains(e.target)) close(); });
        form.addEventListener('reset', () => setTimeout(render));    // Discard
        render();
    }

    /* ---------- PC Inventory: copy / generate ng agent token ---------- */
    const pcTok = document.getElementById('stPcToken');
    if (pcTok) {
        const field = document.getElementById('stPcTokenVal');
        pcTok.querySelector('[data-pc-token-copy]')?.addEventListener('click', () => {
            if (!field.value) { toast('No token yet. Click Generate first.', 'warning'); return; }
            navigator.clipboard?.writeText(field.value).then(() => toast('Token copied.', 'success'), () => toast('Could not copy.', 'danger'));
        });
        const gen = pcTok.querySelector('[data-pc-token-gen]');
        gen?.addEventListener('click', () => {
            if (field.value && !confirm('Regenerate the token? Agents using the old token will stop reporting until updated.')) return;
            busy(gen, true);
            api({ action: 'pcinv_token' })
                .then(d => {
                    if (!d.success) throw new Error(d.message || 'Could not generate a token.');
                    field.value = d.token;
                    gen.textContent = 'Regenerate';
                    toast(d.message, 'success');
                })
                .catch(e => toast(e.message, 'danger'))
                .finally(() => busy(gen, false));
        });
    }
})();
