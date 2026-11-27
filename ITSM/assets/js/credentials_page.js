/*
 * ============================================================================
 *  CREDENTIALS PAGE - vault health
 * ============================================================================
 *  ANO ITO : Itaas ng Credentials page (password vault style):
 *              - Password freshness: % na binago sa loob ng 6 buwan + bar
 *                (<6 buwan / 6-12 buwan / 1+ taon)
 *              - Needs attention: 1+ taon, walang recovery email, walang link
 *            Click: ang "kailan binago" ay gumagamit ng ▾ ng Last Updated
 *            (credentials.js; may chip na sa toolbar); ang "walang recovery /
 *            link" ay sariling filter dito (may "Showing: ... ✕").
 *            Binibilang ulit tuwing nagbabago ang table (add, edit, import).
 *  GAMIT   : <script src="../assets/js/credentials_page.js"></script>  pagkatapos ng credentials.js
 *  DATA    : data-updated (unix), data-has-recovery, data-has-link ng bawat row
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    const tableEl = document.getElementById('credentialTable');
    if (!tableEl || !window.jQuery || !jQuery.fn.dataTable) return;
    const $ = id => document.getElementById(id);
    const FOCUS = {
        norec:  ['No recovery email', tr => tr.dataset.hasRecovery !== '1'],
        nolink: ['No link or host', tr => tr.dataset.hasLink !== '1']
    };
    let focus = null;
    const ageDays = tr => (Date.now() / 1000 - parseInt(tr.dataset.updated || '0', 10)) / 86400;

    jQuery.fn.dataTable.ext.search.push(function (settings, data, idx) {
        if (settings.nTable !== tableEl || !focus) return true;
        const tr = settings.aoData[idx] && settings.aoData[idx].nTr;
        return tr ? FOCUS[focus][1](tr) : true;
    });

    function setup(table) {
        function mark() {
            const act = document.querySelector('.cred-when.active');
            const when = act ? act.dataset.when : '';
            document.querySelectorAll('[data-cv-when]').forEach(b => b.classList.toggle('active', !focus && b.dataset.cvWhen === when));
            document.querySelectorAll('[data-cv-focus]').forEach(b => b.classList.toggle('active', b.dataset.cvFocus === focus));
        }
        function setFocus(k) {
            focus = k && FOCUS[k] ? k : null;
            $('cvFocus').classList.toggle('d-none', !focus);
            if (focus) $('cvFocus').querySelector('b').textContent = FOCUS[focus][0];
            table.draw();
            mark();
        }
        function recount() {
            const rows = table.rows().nodes().toArray();
            const n = { total: rows.length, fresh: 0, mid: 0, old: 0, norec: 0, nolink: 0 };
            rows.forEach(tr => {
                const a = ageDays(tr);
                if (a <= 180) n.fresh++; else if (a < 365) n.mid++; else n.old++;
                if (FOCUS.norec[1](tr)) n.norec++;
                if (FOCUS.nolink[1](tr)) n.nolink++;
            });
            n.stale = n.mid + n.old;
            n.pct = n.total ? Math.round(n.fresh / n.total * 100) : 0;
            document.querySelectorAll('[data-cv]').forEach(el => {
                const v = n[el.dataset.cv];
                el.textContent = v;
                const item = el.closest('.cv-item');
                if (item) item.classList.toggle('is-zero', !v);
            });
            document.querySelectorAll('[data-cv-w]').forEach(seg => {
                const v = n[seg.dataset.cvW];
                seg.style.flexGrow = v;
                seg.style.display = v ? '' : 'none';
                seg.title = `${seg.dataset.cvW === 'fresh' ? 'Changed in the last 6 months' : seg.dataset.cvW === 'mid' ? '6 to 12 months old' : '1+ year old'}: ${v}`;
            });
            mark();
        }

        document.addEventListener('click', e => {
            const w = e.target.closest('[data-cv-when]');
            if (w) {
                if (focus) setFocus(null);
                const cur = document.querySelector('.cred-when.active');
                const target = cur && cur.dataset.when === w.dataset.cvWhen ? '' : w.dataset.cvWhen;   // i-click ulit = alisin
                const btn = document.querySelector(`.cred-when[data-when="${target}"]`);
                if (btn) { btn.disabled = false; btn.click(); }
                setTimeout(mark, 0);
                return;
            }
            const f = e.target.closest('[data-cv-focus]');
            if (f) { setFocus(focus === f.dataset.cvFocus ? null : f.dataset.cvFocus); return; }
            if (e.target.closest('.cred-when, .cred-fchip-x, .cred-clear-all')) setTimeout(mark, 0);
        });
        $('cvFocusChip').addEventListener('click', () => setFocus(null));
        jQuery(tableEl).on('draw.dt', recount);
        recount();
    }

    if (jQuery.fn.dataTable.isDataTable(tableEl)) setup(jQuery(tableEl).DataTable());
    else jQuery(document).on('init.dt', (e, settings) => { if (settings.nTable === tableEl) setup(new jQuery.fn.dataTable.Api(settings)); });
})();
