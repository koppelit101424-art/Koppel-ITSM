/*
 * ============================================================================
 *  USERS PAGE - directory overview
 * ============================================================================
 *  ANO ITO : Itaas ng Users page:
 *              - Mga bilang (click = filter; i-click ulit = alisin):
 *                All, Active, Resigned, Disabled (▾ Status ng table),
 *                IT admins (filter ▾ "User type"), Hired in 30 days (sarili),
 *                No email (filter ▾ "Email")
 *              - "By company" bar + legend: click = company chip ng table
 *                (nakatago); puwedeng marami
 *            Binibilang ulit tuwing nagbabago ang table (add, edit, status).
 *  GAMIT   : <script src="../assets/js/users_page.js"></script>  pagkatapos ng users.js
 *  DATA    : data-status, data-type, data-company, data-hired, data-has-email ng bawat row
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    const tableEl = document.getElementById('usersTable');
    if (!tableEl || !window.jQuery || !jQuery.fn.dataTable) return;
    const $ = id => document.getElementById(id);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const since30 = (() => { const d = new Date(); d.setDate(d.getDate() - 30); return d.toISOString().slice(0, 10); })();
    const isNew = tr => !!tr.dataset.hired && tr.dataset.hired >= since30;
    const SHADES = ['#1E3A8A', '#3B5BB5', '#6F87C9', '#A3B4DE', '#CBD5E1', '#94A3B8', '#64748B'];
    let newOnly = false;

    jQuery.fn.dataTable.ext.search.push(function (settings, data, idx) {
        if (settings.nTable !== tableEl || !newOnly) return true;
        const tr = settings.aoData[idx] && settings.aoData[idx].nTr;
        return tr ? isNew(tr) : true;
    });

    function setup(table) {
        const stBtn = v => document.querySelector(`.usr-st[data-st="${v}"]`);
        const sel = f => document.querySelector(`.usr-f[data-f="${f}"]`);
        const setSel = (f, v) => { const el = sel(f); if (el && el.value !== v) { el.value = v; jQuery(el).trigger('change'); } };
        const curStatus = () => { const a = document.querySelector('.usr-st.active'); return a ? a.dataset.st : ''; };
        const show = label => { $('uoFocus').classList.toggle('d-none', !label); if (label) $('uoFocus').querySelector('b').textContent = label; };

        function current() {
            if (newOnly) return 'new';
            if (sel('type') && sel('type').value === 'admin') return 'admin';
            if (sel('email') && sel('email').value === 'without') return 'noemail';
            return curStatus() || 'all';
        }
        function mark() {
            const k = current();
            document.querySelectorAll('[data-uo]').forEach(b => b.classList.toggle('active', b.dataset.uo === k));
            const chips = [...document.querySelectorAll('.usr-chip.active')].map(c => c.dataset.comp);
            document.querySelectorAll('[data-uo-comp]').forEach(b => b.classList.toggle('active', chips.includes(b.dataset.uoComp)));
        }
        function reset() {
            newOnly = false; show('');
            if (curStatus()) stBtn('').click();
            setSel('type', '');
            setSel('email', '');
        }
        function pick(k) {
            const was = current();
            reset();
            if (k === was || k === 'all') { table.draw(); mark(); return; }       // i-click ulit = alisin
            if (['active', 'resigned', 'disabled'].includes(k)) stBtn(k).click();
            else if (k === 'admin') setSel('type', 'admin');
            else if (k === 'noemail') setSel('email', 'without');
            else if (k === 'new') { newOnly = true; show('Hired in the last 30 days'); table.draw(); }
            mark();
        }
        function recount() {
            const rows = table.rows().nodes().toArray();
            const n = { all: rows.length, active: 0, resigned: 0, disabled: 0, admin: 0, new: 0, noemail: 0 };
            const comp = {};
            rows.forEach(tr => {
                const d = tr.dataset;
                if (n[d.status] !== undefined) n[d.status]++;
                if (d.type === 'admin') n.admin++;
                if (isNew(tr)) n.new++;
                if (d.hasEmail !== '1') n.noemail++;
                const c = d.company || '(none)';
                comp[c] = (comp[c] || 0) + 1;
            });
            document.querySelectorAll('[data-uo-n]').forEach(el => {
                const v = n[el.dataset.uoN];
                el.textContent = v.toLocaleString();
                el.closest('.uo-stat').classList.toggle('is-zero', !v);
            });
            const list = Object.entries(comp).sort((a, b) => b[1] - a[1]);
            const total = rows.length || 1;
            $('uoBar').innerHTML = list.map(([c, v], i) =>
                `<button type="button" class="uo-seg" data-uo-comp="${esc(c)}" style="flex:${v};--c:${SHADES[i % SHADES.length]}" title="${esc(c)}: ${v} (${Math.round(v / total * 100)}%)"></button>`).join('');
            $('uoLegend').innerHTML = list.map(([c, v], i) =>
                `<button type="button" class="uo-leg" data-uo-comp="${esc(c)}" style="--c:${SHADES[i % SHADES.length]}"><i></i>${esc(c)}<b>${v}</b><span>${Math.round(v / total * 100)}%</span></button>`).join('');
            mark();
        }

        document.addEventListener('click', e => {
            const s = e.target.closest('[data-uo]');
            if (s) { pick(s.dataset.uo); return; }
            const c = e.target.closest('[data-uo-comp]');
            if (c) {
                const chip = [...document.querySelectorAll('.usr-chip')].find(x => x.dataset.comp === c.dataset.uoComp);
                if (chip) chip.click();
                setTimeout(mark, 0);
                return;
            }
            if (e.target.closest('.usr-st, .usr-fchip-x, .usr-clear-all')) setTimeout(mark, 0);
        });
        jQuery(document).on('change', '.usr-f', () => setTimeout(mark, 0));
        $('uoFocusChip').addEventListener('click', () => { newOnly = false; show(''); table.draw(); mark(); });
        jQuery(tableEl).on('draw.dt', recount);
        recount();
    }

    if (jQuery.fn.dataTable.isDataTable(tableEl)) setup(jQuery(tableEl).DataTable());
    else jQuery(document).on('init.dt', (e, settings) => { if (settings.nTable === tableEl) setup(new jQuery.fn.dataTable.Api(settings)); });
})();
