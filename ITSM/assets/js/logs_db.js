/*
 * ============================================================================
 *  LOGS PAGE - "Database" tab (MySQL audit log)
 * ============================================================================
 *  ANO ITO : Pindot ng "Database" -> nakatago ang User/System logs
 *            (#logsView) at lumalabas ang #dbAuditView: listahan ng
 *            INSERT / UPDATE / DELETE, pagbago ng table at sign-in sa MySQL,
 *            kasama ang MySQL account at ang ITSM user. Pindot ng All /
 *            User Logs / System Logs -> balik sa dati.
 *            Dalawang itsura (Table / CLI), gaya ng User/System Logs:
 *              Table - may paging; click ng row = buong query
 *              CLI   - console: luma sa itaas, bago sa ibaba; scroll pataas =
 *                      mas luma; kusang lumalabas ang bago (bawat 15s)
 *                [2026-12-07 15:17:24] [reynier162000@localhost/INSERT] Reynier Apurillo(628) activity_logs: INSERT ...
 *
 *  GAMIT   : <script src="../assets/js/logs_db.js"></script> kasunod ng
 *            logs.js sa admin/activity_logs/logs.php.
 *
 *  DATA    : index.php?ajax=fetch_db_audit (kind, mysql, itsm, table,
 *            date_from, date_to, q, page, per, opts, mode=cli|poll)
 *            localStorage "itsmDbLogsView" (table | cli)
 *
 *  OUTPUT  : Walang return; pinupuno ang #dbaRows / #dbaConsole, #dbaInfo,
 *            dropdowns at #dbAuditModal. Kinukuha lang ang data kapag
 *            binuksan ang tab.
 * ============================================================================
 */
(function () {
    const view = document.getElementById('dbAuditView');
    const btn  = document.getElementById('logDbBtn');
    if (!view || !btn) return;

    const $id    = (x) => document.getElementById(x);
    const logsV  = $id('logsView');
    const rowsEl = $id('dbaRows');
    const POLL_MS = 15000, CLI_PAGE = 300, MAX_LINES = 3000;
    const state = { page: 1, loaded: false, opts: false, busy: 0, rows: [], open: false };

    const KIND = {
        insert:  ['Insert', 'dba-k-insert', 'INSERT'],  update: ['Update', 'dba-k-update', 'UPDATE'],
        delete:  ['Delete', 'dba-k-delete', 'DELETE'],  schema: ['Table change', 'dba-k-schema', 'SCHEMA'],
        trigger: ['Trigger', 'dba-k-other', 'TRIGGER'],
        connect: ['Sign-in', 'dba-k-connect', 'SIGN-IN'], failed: ['Failed sign-in', 'dba-k-failed', 'FAILED'],
        other:   ['Other', 'dba-k-other', 'OTHER'],
    };
    const kindOf = (r) => KIND[r.kind] || KIND.other;
    const esc = (v) => String(v == null ? '' : v).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const oneLine = (s) => String(s == null ? '' : s).replace(/\s+/g, ' ').trim();
    const fmtTs = (ts) => {
        const d = new Date(String(ts).replace(' ', 'T'));
        if (isNaN(d)) return esc(ts);
        return esc(d.toLocaleDateString('en-US', { month: 'short', day: '2-digit', year: 'numeric' }))
             + ' <small>' + esc(d.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', second: '2-digit' })) + '</small>';
    };
    const itsmUser = (r) => r.itsm_uid == null
        ? '<span class="log-none">—</span>'
        : esc(r.itsm_name || ('User #' + r.itsm_uid)) + ' <small class="text-muted">#' + r.itsm_uid + '</small>'
          + (r.itsm_by != null ? ' <span class="badge text-bg-warning" title="Done while admin #' + r.itsm_by + ' used View as">view as</span>' : '');
    const queryText = (r) => (r.kind === 'connect' || r.kind === 'failed') ? (r.db ? 'database ' + r.db : '(password check)') : r.query;

    /* ---------- VIEW MODE: 'table' o 'cli' ---------- */
    let mode = 'table';
    try { if (localStorage.getItem('itsmDbLogsView') === 'cli') mode = 'cli'; } catch (e) { /* walang localStorage */ }
    const isCli = () => mode === 'cli';
    function applyMode() {
        view.classList.toggle('dba-view-cli', isCli());
        view.querySelectorAll('.dba-view-btn').forEach((b) => b.classList.toggle('active', b.dataset.dbaView === mode));
        if (!isCli()) $id('dbaConsoleNew').classList.add('d-none');
    }
    applyMode();
    view.querySelectorAll('.dba-view-btn').forEach((b) => b.addEventListener('click', () => {
        if (b.dataset.dbaView === mode) return;
        mode = b.dataset.dbaView;
        try { localStorage.setItem('itsmDbLogsView', mode); } catch (e) { /* ok lang */ }
        applyMode();
        load();
    }));

    /* ---------- Lipat ng tab ---------- */
    function show(on) {
        state.open = on;
        view.classList.toggle('d-none', !on);
        if (logsV) logsV.classList.toggle('d-none', on);
        btn.classList.toggle('active', on);
        if (on) {
            document.querySelectorAll('.log-type-btn').forEach((b) => b.classList.remove('active'));
            if (!state.loaded) load();
            else if (isCli()) { cliPoll(); cons.scrollTop = cons.scrollHeight; }
        }
    }
    btn.addEventListener('click', () => show(true));
    // All / User / System: logs.js ang naglalagay ng active; dito ibinabalik lang ang view
    document.querySelectorAll('.log-type-btn').forEach((b) => b.addEventListener('click', () => show(false)));

    /* ---------- Request ---------- */
    function params(extra) {
        const p = Object.assign({
            kind: $id('dbaKind').value, mysql: $id('dbaMysql').value, itsm: $id('dbaItsm').value,
            table: $id('dbaTable').value, date_from: $id('dbaFrom').value, date_to: $id('dbaTo').value,
            q: $id('dbaSearch').value.trim(), own: $id('dbaOwn').checked ? 1 : '',
        }, extra || {});
        Object.keys(p).forEach((k) => { if (p[k] === '' || p[k] == null) delete p[k]; });
        return new URLSearchParams(p).toString();
    }
    function getJson(extra) {
        return fetch('index.php?ajax=fetch_db_audit&' + params(extra), { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then((r) => r.json().catch(() => ({ ok: false, message: 'The server sent an unexpected answer (HTTP ' + r.status + ').' })))
            .catch(() => ({ ok: false, message: 'Could not reach the server.' }));
    }
    function fillSelect(sel, items) {
        const cur = sel.value;
        sel.querySelectorAll('option[data-dyn]').forEach((o) => o.remove());
        items.forEach(([v, t]) => {
            const o = document.createElement('option');
            o.value = v; o.textContent = t; o.dataset.dyn = '1';
            sel.appendChild(o);
        });
        sel.value = cur;
    }
    /* Pareho sa Table at CLI: mensahe kapag error / hindi pa naka-setup, at ang dropdowns.
       Ibinabalik ang true kapag may data na puwedeng ipakita. */
    function common(d) {
        const setup = $id('dbaSetup');
        state.loaded = true;
        $id('dbaInfo').textContent = '';
        if (!d || !d.ok) {
            setup.classList.add('d-none');
            showEmpty((d && d.message) || 'Could not load the database logs.', true);
            return false;
        }
        if (!d.setup) {
            setup.classList.remove('d-none');
            setup.innerHTML = '<i class="bi bi-info-circle me-1"></i>' + esc(d.message)
                + '<div class="mt-1">The server admin runs this once, from the ITSM folder:</div><code class="d-block mt-1">' + esc(d.command) + '</code>';
            showEmpty('No database logs yet.', false);
            return false;
        }
        setup.classList.add('d-none');
        if (d.opts) {
            state.opts = true;
            fillSelect($id('dbaMysql'), d.opts.mysql.map((u) => [u, u]));
            fillSelect($id('dbaItsm'), d.opts.itsm.map((u) => [String(u.id), u.name + ' (#' + u.id + ')']));
            fillSelect($id('dbaTable'), d.opts.table.map((t) => [t, t]));
        }
        return true;
    }
    function showEmpty(msg, isErr) {
        if (isCli()) {
            lines.innerHTML = '<div class="log-line ' + (isErr ? 'log-line-error' : 'log-line-none') + '">' + esc(msg) + '</div>';
            cli.more = false; setTop();
        } else {
            rowsEl.innerHTML = '<tr><td colspan="6" class="text-center ' + (isErr ? 'text-danger' : 'text-muted') + ' py-4">' + esc(msg) + '</td></tr>';
        }
    }
    function load() { if (isCli()) cliReset(); else tableLoad(); }

    /* ---------- TABLE VIEW ---------- */
    function tableLoad() {
        const my = ++state.busy;
        rowsEl.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">Loading...</td></tr>';
        getJson({ page: state.page, per: $id('dbaPer').value, opts: state.opts ? '' : 1 }).then((d) => { if (my === state.busy && !isCli()) tableRender(d); });
    }
    function tableRender(d) {
        if (!common(d)) return;
        state.rows = d.rows;
        if (!d.rows.length) {
            rowsEl.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">No matching entries.</td></tr>';
        } else {
            rowsEl.innerHTML = d.rows.map((r, i) => {
                const k = kindOf(r);
                const err = r.retcode ? ' <span class="badge text-bg-danger" title="MySQL error ' + r.retcode + '">error ' + r.retcode + '</span>' : '';
                return '<tr data-i="' + i + '">'
                    + '<td class="log-date">' + fmtTs(r.ts) + '</td>'
                    + '<td>' + esc(r.mysql_user) + ' <small class="text-muted">@' + esc(r.client) + '</small></td>'
                    + '<td>' + itsmUser(r) + '</td>'
                    + '<td><span class="dba-kind ' + k[1] + '">' + esc(k[0]) + '</span>' + err + '</td>'
                    + '<td>' + (r.table ? esc(r.table) : '<span class="log-none">—</span>') + '</td>'
                    + '<td class="dba-q log-mono" title="Click to see all">' + esc(oneLine(queryText(r)).slice(0, 220)) + '</td></tr>';
            }).join('');
        }
        const from = d.rows.length ? (d.page - 1) * d.per + 1 : 0;
        $id('dbaInfo').textContent = (d.rows.length ? 'Showing ' + from + '–' + (from + d.rows.length - 1) + ' of ' + d.total.toLocaleString() + (d.more ? '+' : '') : 'No entries')
            + (d.latest ? ' · newest entry ' + d.latest : '') + ' · ' + (d.env === 'production' ? 'Production' : 'Staging') + ' database';
        $id('dbaPrev').disabled = d.page <= 1;
        $id('dbaNext').disabled = d.page * d.per >= d.total && !d.more;
    }
    rowsEl.addEventListener('click', (ev) => {
        const tr = ev.target.closest('tr[data-i]');
        if (tr && state.rows[+tr.dataset.i]) details(state.rows[+tr.dataset.i]);
    });

    /* ---------- CLI VIEW ---------- */
    const cons   = $id('dbaConsole');
    const lines  = $id('dbaConsoleLines');
    const topEl  = $id('dbaConsoleTop');
    const newBtn = $id('dbaConsoleNew');
    const cli = { rows: new Map(), minId: 0, maxId: 0, more: true, loading: false, req: 0, unseen: 0, clipped: false, polling: false };

    function lineHtml(r) {
        const k = kindOf(r);
        const who = r.itsm_uid != null ? ' <span class="dba-who">' + esc((r.itsm_name || 'User') + '(' + r.itsm_uid + ')' + (r.itsm_by != null ? ' [view as by #' + r.itsm_by + ']' : '')) + '</span>' : '';
        const tbl = r.table ? ' <span class="dba-tbl">' + esc(r.table) + '</span>:' : (who ? ':' : '');
        const err = r.retcode ? ' <span class="dba-l-err">(MySQL error ' + r.retcode + ')</span>' : '';
        return '<div class="log-line dba-l-' + esc(r.kind) + '" data-id="' + r.id + '">'
             + esc('[' + r.ts + '] ') + '<span class="dba-tag">' + esc('[' + r.mysql_user + '@' + r.client + '/' + k[2] + ']') + '</span>'
             + who + tbl + ' ' + esc(oneLine(queryText(r))) + err + '</div>';
    }
    const atBottom = () => cons.scrollHeight - cons.scrollTop - cons.clientHeight < 30;
    function setTop() {
        topEl.textContent = cli.clipped ? '— Older lines were cleared to keep the console fast (latest ' + MAX_LINES.toLocaleString() + ' shown). Use search or filters to find older entries. —'
            : cli.loading ? 'Loading older entries...'
            : cli.more ? '↑ Scroll up for older entries'
            : '— Start of database logs —';
    }
    /* Simula ulit: pinakabagong CLI_PAGE na linya */
    function cliReset() {
        const no = ++cli.req;
        cli.rows.clear(); cli.minId = 0; cli.maxId = 0; cli.more = true; cli.unseen = 0; cli.clipped = false;
        lines.innerHTML = '<div class="log-line log-line-none">Loading...</div>';
        newBtn.classList.add('d-none');
        cli.loading = true; setTop();
        getJson({ mode: 'cli', limit: CLI_PAGE, opts: state.opts ? '' : 1 }).then((d) => {
            if (no !== cli.req || !isCli()) return;
            cli.loading = false;
            if (!common(d)) return;
            const rows = d.rows.slice().reverse();                 // luma -> bago
            rows.forEach((r) => cli.rows.set(r.id, r));
            cli.minId = rows.length ? rows[0].id : 0;
            cli.maxId = Math.max(d.max_id || 0, rows.length ? rows[rows.length - 1].id : 0);
            cli.more = !!d.more;
            lines.innerHTML = rows.length ? rows.map(lineHtml).join('') : '<div class="log-line log-line-none">No matching entries.</div>';
            setTop(); cliInfo(d);
            cons.scrollTop = cons.scrollHeight;
        });
    }
    function cliInfo(d) {
        $id('dbaInfo').textContent = (d.latest ? 'Newest entry ' + d.latest + ' · ' : '') + (d.env === 'production' ? 'Production' : 'Staging') + ' database';
    }
    /* Mas luma kapag nasa itaas na ang scroll */
    function cliOlder() {
        if (cli.loading || !cli.more || cli.clipped || !cli.minId) return;
        if (cli.rows.size >= MAX_LINES) { cli.clipped = true; setTop(); return; }
        const no = cli.req;
        cli.loading = true; setTop();
        getJson({ mode: 'cli', limit: CLI_PAGE, before_id: cli.minId }).then((d) => {
            if (no !== cli.req) return;
            cli.loading = false;
            if (d && d.ok && d.setup) {
                const rows = d.rows.slice().reverse();
                cli.more = !!d.more;
                if (rows.length) {
                    const before = cons.scrollHeight;
                    rows.forEach((r) => cli.rows.set(r.id, r));
                    cli.minId = rows[0].id;
                    lines.insertAdjacentHTML('afterbegin', rows.map(lineHtml).join(''));
                    cons.scrollTop += cons.scrollHeight - before;     // manatili sa parehong linya
                }
            }
            setTop();
        });
    }
    cons.addEventListener('scroll', () => {
        if (cons.scrollTop < 60) cliOlder();
        if (atBottom() && cli.unseen) { cli.unseen = 0; newBtn.classList.add('d-none'); }
    });
    /* Bago: idinadagdag sa ibaba; lampas MAX_LINES = alisin ang pinakaluma */
    function cliPoll() {
        if (cli.polling || cli.loading || !cli.maxId && !cli.rows.size && lines.querySelector('.log-line-error')) return;
        const no = cli.req;
        cli.polling = true;
        getJson({ mode: 'poll', limit: 500, after_id: cli.maxId }).then((d) => {
            cli.polling = false;
            if (no !== cli.req || !d || !d.ok || !d.setup) return;
            cliInfo(d);
            const rows = d.rows.filter((r) => !cli.rows.has(r.id));
            if (!rows.length) return;
            const stick = atBottom();
            if (lines.querySelector('.log-line-none')) lines.innerHTML = '';
            lines.insertAdjacentHTML('beforeend', rows.map((r) => lineHtml(r).replace('class="log-line ', 'class="log-line log-line-new ')).join(''));
            rows.forEach((r) => cli.rows.set(r.id, r));
            cli.maxId = Math.max(cli.maxId, rows[rows.length - 1].id);
            if (!cli.minId) cli.minId = rows[0].id;
            while (cli.rows.size > MAX_LINES && lines.firstElementChild) {
                const first = lines.firstElementChild;
                cli.rows.delete(Number(first.dataset.id));
                const h = first.offsetHeight;
                first.remove();
                if (!stick) cons.scrollTop -= h;
                cli.clipped = true;
            }
            if (cli.clipped) { const f = lines.firstElementChild; cli.minId = f ? Number(f.dataset.id) : cli.minId; setTop(); }
            if (stick) cons.scrollTop = cons.scrollHeight;
            else {
                cli.unseen += rows.length;
                newBtn.textContent = '↓ ' + cli.unseen + ' new entr' + (cli.unseen === 1 ? 'y' : 'ies');
                newBtn.classList.remove('d-none');
            }
        });
    }
    newBtn.addEventListener('click', () => { cons.scrollTop = cons.scrollHeight; cli.unseen = 0; newBtn.classList.add('d-none'); });
    lines.addEventListener('click', (ev) => {
        if (window.getSelection && String(window.getSelection()).length) return;   // pumipili ng text: huwag buksan
        const ln = ev.target.closest('.log-line[data-id]');
        if (ln && cli.rows.get(Number(ln.dataset.id))) details(cli.rows.get(Number(ln.dataset.id)));
    });
    const timer = setInterval(() => {
        if (state.open && state.loaded && isCli() && !document.hidden && !document.querySelector('.modal.show')) cliPoll();
    }, POLL_MS);
    // Lipat ng page nang walang reload (page_nav.js): itigil ang timer
    if (window.itsmNav && window.itsmNav.onLeave) window.itsmNav.onLeave(() => clearInterval(timer));

    /* ---------- Detalye (Table at CLI) ---------- */
    function details(r) {
        const k = kindOf(r)[0];
        const cell = (label, html) => '<div class="col-md-6"><label>' + esc(label) + '</label><p>' + html + '</p></div>';
        $id('dbaDetail').innerHTML =
              cell('Date / Time', esc(r.ts))
            + cell('Action', esc(k) + ' <small class="text-muted">(' + esc(r.event) + (r.retcode ? ', MySQL error ' + r.retcode : '') + ')</small>')
            + cell('MySQL account', esc(r.mysql_user + '@' + r.client))
            + cell('Database', esc(r.db || '—'))
            + cell('ITSM user', itsmUser(r))
            + cell('Table', esc(r.table || '—'))
            + cell('Portal', esc(r.portal || '—'))
            + cell('Connection / request', esc('#' + r.conn_id + (r.req ? ' · request ' + r.req : '')));
        $id('dbaQuery').textContent = r.query || '(none)';
        if (window.bootstrap) bootstrap.Modal.getOrCreateInstance($id('dbAuditModal')).show();
    }

    /* ---------- Filters at paging ---------- */
    const reload = () => { state.page = 1; load(); };
    ['dbaKind', 'dbaMysql', 'dbaItsm', 'dbaTable', 'dbaFrom', 'dbaTo', 'dbaPer', 'dbaOwn'].forEach((x) => $id(x).addEventListener('change', reload));
    let t = 0;
    $id('dbaSearch').addEventListener('input', () => { clearTimeout(t); t = setTimeout(reload, 350); });
    $id('dbaRefresh').addEventListener('click', () => { state.opts = false; load(); });
    $id('dbaClear').addEventListener('click', () => {
        $id('dbaKind').value = 'changes';
        ['dbaMysql', 'dbaItsm', 'dbaTable', 'dbaFrom', 'dbaTo', 'dbaSearch'].forEach((x) => { $id(x).value = ''; });
        $id('dbaOwn').checked = false;
        reload();
    });
    $id('dbaPrev').addEventListener('click', () => { if (state.page > 1) { state.page--; tableLoad(); } });
    $id('dbaNext').addEventListener('click', () => { state.page++; tableLoad(); });
})();
