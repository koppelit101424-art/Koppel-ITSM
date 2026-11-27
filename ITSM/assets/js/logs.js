/*
 * ============================================================================
 *  LOGS PAGE - table, CLI, filters, realtime at detalye
 * ============================================================================
 *  ANO ITO : 1. Table: Date / Time | Level | Description, ISANG linya bawat
 *               row (ang uri · portal · module · action · IP ay nasa tabi ng
 *               description). DataTables "serverSide" (sa server ang search,
 *               filter, sort at paging).
 *            2. Filters button sa tabi ng search bar (Level, Date, User,
 *               Action, Module) + dropdown sa header ng Date at Level.
 *            3. LIVE: long polling (assets/js/logs_live.js): agad lumalabas
 *               ang bagong log sa itaas ng table (page 1) o sa ibaba ng CLI;
 *               walang paulit-ulit na request bawat ilang segundo.
 *            4. CLI: parang console ng server (hal. Minecraft): luma sa itaas,
 *               bago sa ibaba, WALANG paging. I-scroll pataas para sa mas
 *               lumang log. Kapag sobrang haba (MAX_LINES), ang pinakaluma ay
 *               inaalis (clip).
 *                 [2026-11-13 15:52:41] [User/INFO]: Juan Cruz(12) viewed logs
 *            5. DOUBLE-click sa row / linya = Log Details pop-up.
 *
 *  GAMIT   : <script src="../assets/js/logs.js"></script>
 *            sa dulo ng admin/activity_logs/logs.php (kailangan ang #logsTable).
 *
 *  DATA    : index.php?ajax=fetch_logs                -> table
 *            index.php?ajax=fetch_logs&mode=poll      -> bagong log (after_id)
 *            index.php?ajax=fetch_logs&mode=cli       -> CLI history (before_id)
 *            localStorage "itsmLogsView" (table | cli), "itsmLogsLive" (1 | 0)
 *
 *  OUTPUT  : Walang return. Pinupuno ang #logsTable / #logConsole, ang bilang
 *            sa mga button, ang chips ng filter, at #logDetailsModal.
 * ============================================================================
 */
jQuery(function ($) {
    const tableEl = document.getElementById('logsTable');
    if (!tableEl) return;

    const POLL_MS   = 5000;     // reserba lang (kapag walang assets/js/logs_live.js)
    const CLI_PAGE  = 300;      // ilang linya bawat kuha sa CLI
    const MAX_LINES = 3000;     // pinakamaraming linya sa CLI (lampas = clip ang luma)

    /* Kasalukuyang filters; ipinapasa sa fetch_logs sa bawat request */
    const filters = { type: '', level: '', action: '', module: '', user: '', date_from: '', date_to: '' };
    const chipText = {};   // filter => text na nasa chip (hal. "Level: Error")

    /* ---------- VIEW MODE: 'table' o 'cli' ---------- */
    const viewBox = document.getElementById('logsView');
    let viewMode = 'table';
    try { if (localStorage.getItem('itsmLogsView') === 'cli') viewMode = 'cli'; } catch (err) { /* walang localStorage */ }
    const isCli = () => viewMode === 'cli';
    function applyViewClass() {
        viewBox.classList.toggle('log-view-cli', isCli());
        document.querySelectorAll('.log-view-btn').forEach(btn => btn.classList.toggle('active', btn.dataset.view === viewMode));
    }
    applyViewClass();

    function esc(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
    }
    /* "sql_error" -> "Sql error" */
    function nice(value) {
        const text = String(value || '').replace(/_/g, ' ');
        return text.charAt(0).toUpperCase() + text.slice(1);
    }
    function typeHtml(row) {
        return row.log_type === 'system'
            ? '<span class="log-type log-type-system"><i class="bi bi-cpu"></i>System</span>'
            : '<span class="log-type log-type-user"><i class="bi bi-person"></i>User</span>';
    }
    function levelHtml(row) {
        return '<span class="inv-pill log-pill-' + esc(row.level) + '">' + esc(nice(row.level)) + '</span>';
    }
    /* Isang linya: ang mga bagong linya ng description ay pinagdudugtong ng " │ " */
    const oneLine = text => String(text || '').replace(/\s*\n+\s*/g, '  │  ');

    /* Mga filter + search na ipinapasa sa server (pareho sa table, poll at CLI) */
    function query(extra) {
        return Object.assign({}, filters, { 'search[value]': table ? table.search() : '' }, extra || {});
    }
    function getJson(params) {
        return $.ajax({ url: 'index.php?ajax=fetch_logs', data: params, dataType: 'json', cache: false });
    }

    /*
     * ------------------------------------------------------------------------
     *  ANG TABLE
     * ------------------------------------------------------------------------
     *  DATA   : fetch_logs.php. Ang ayos ng "columns" ay dapat kapareho ng
     *            sa fetch_logs.php: date, level, description.
     * ------------------------------------------------------------------------
     */
    let lastId = 0;            // pinakamataas na log_id na nakita na (para sa Live)
    let flashIds = new Set();  // mga bagong row na iilawan pagkatapos ng draw
    const table = $(tableEl).DataTable({
        serverSide: true,
        processing: true,
        searchDelay: 400,
        autoWidth: false,
        pageLength: 50,
        lengthMenu: [25, 50, 100, 250, 500],
        order: [[0, 'desc']],
        ajax: {
            url: 'index.php?ajax=fetch_logs',
            data: function (d) { return Object.assign(d, filters); },
            dataSrc: function (json) {
                const counts = json.counts || {};
                document.querySelectorAll('.log-count').forEach(el => {
                    el.textContent = Number(counts[el.dataset.count] || 0).toLocaleString();
                });
                if (json.max_id) lastId = Math.max(lastId, json.max_id);
                return json.data || [];
            },
            error: function () {
                if (window.showToast) showToast('Could not load the logs. Please try again.', 'danger');
            }
        },
        createdRow: function (tr, row) {
            tr.dataset.id = row.log_id;
            if (flashIds.has(row.log_id)) tr.classList.add('log-row-new');
        },
        columns: [
            { data: 'date', className: 'log-date', width: '175px',
              render: (d, t, row) => esc(row.date) + ' <small>' + esc(row.time) + '</small>' },
            { data: 'level', width: '80px', render: (d, t, row) => levelHtml(row) },
            { data: 'description', className: 'log-desc-cell',
              // Buong description; bumababa sa susunod na linya kapag lampas sa lapad
              render: (d, t, row) => '<span class="log-desc">' + esc(d) + '</span>'
                  + (row.occurrences > 1 ? '<span class="log-times" title="Times this happened">×' + row.occurrences + '</span>' : '') }
        ],
        // Itaas: [search + Filters] .......... [chips + Live + view + Refresh]
        dom: "<'row mb-3 align-items-center g-2'<'col-lg-5 log-search-col'f><'col-lg-7 log-toolbar'>>" +
             "<'row dt-row'<'col-12'tr>>" +
             "<'row mt-2 align-items-center log-paging'<'col-md-5'i><'col-md-7'p>>",
        infoCallback: function (settings, start, end, max, total) {
            const len = this.api().page.len();
            const options = [25, 50, 100, 250, 500].map(n =>
                '<option value="' + n + '"' + (n === len ? ' selected' : '') + '>' + n + '</option>').join('');
            const select = '<select class="form-select form-select-sm inv-len-select log-len-select" aria-label="Rows per page">' + options + '</select>';
            if (total === 0) return select + ' No entries';
            const filtered = total !== max ? ' <span class="text-muted">(filtered from ' + max.toLocaleString() + ')</span>' : '';
            return select + ' Showing ' + start.toLocaleString() + ' to ' + end.toLocaleString()
                 + ' of ' + total.toLocaleString() + ' entries' + filtered;
        },
        language: {
            search: '',
            searchPlaceholder: 'Search logs (description, user, IP...)',
            emptyTable: 'No logs yet',
            zeroRecords: 'No logs match the current filters',
            processing: 'Loading...'
        }
    });
    window.logsTable = table;
    table.on('draw.dt', () => { flashIds = new Set(); });

    // Ilipat ang Filters sa tabi ng search, at ang chips + buttons sa kanan
    (function () {
        const searchCol = document.querySelector('#logsTable_wrapper .log-search-col');
        const filterBtn = document.getElementById('logFilterWrap');
        if (searchCol && filterBtn) {
            const f = searchCol.querySelector('.dataTables_filter');
            (f || searchCol).appendChild(filterBtn);
            // "fixed": hindi naki-clip ng .table-responsive ang menu
            bootstrap.Dropdown.getOrCreateInstance(document.getElementById('logFilterBtn'), {
                autoClose: 'outside', popperConfig: { strategy: 'fixed' }
            });
        }
        const slot    = document.querySelector('#logsTable_wrapper .log-toolbar');
        const buttons = document.getElementById('logToolbarButtons');
        if (slot && buttons) slot.appendChild(buttons);
    })();

    document.addEventListener('change', function (e) {
        if (e.target.classList.contains('log-len-select')) table.page.len(parseInt(e.target.value, 10)).draw();
    });

    /* Ilapat ang bagong filter / search sa kasalukuyang view */
    function refresh() {
        table.draw();
        if (isCli()) cliReset();
    }
    // FLOAT: buksan / isara ang maliit na live logs box (assets/js/logs_float.js)
    const floatBtn = document.getElementById('logFloatBtn');
    function syncFloatBtn() {
        const on = !!(window.itsmLogsFloat && window.itsmLogsFloat.isOpen());
        floatBtn.classList.toggle('is-on', on);
        floatBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
    }
    floatBtn.addEventListener('click', () => {
        if (!window.itsmLogsFloat) return;
        window.itsmLogsFloat.isOpen() ? window.itsmLogsFloat.close() : window.itsmLogsFloat.open();
        syncFloatBtn();
    });
    document.addEventListener('itsm:logs-float', syncFloatBtn);
    setTimeout(syncFloatBtn, 0);

    /*
     * ------------------------------------------------------------------------
     *  CLI VIEW (console): luma sa itaas, bago sa ibaba; walang paging
     * ------------------------------------------------------------------------
     *  DATA   : fetch_logs mode=cli (before_id = mas luma), mode=poll (bago)
     *  OUTPUT : #logConsole. Double-click sa linya = Log Details.
     * ------------------------------------------------------------------------
     */
    const LEVEL_TEXT = { info: 'INFO', success: 'INFO', warning: 'WARN', error: 'ERROR' };
    const consoleEl = document.createElement('div');
    consoleEl.id = 'logConsole';
    consoleEl.className = 'log-console';
    consoleEl.setAttribute('role', 'log');
    consoleEl.setAttribute('aria-live', 'polite');
    consoleEl.innerHTML = '<div class="log-console-top" id="logConsoleTop"></div><div class="log-console-lines" id="logConsoleLines"></div>';
    tableEl.closest('.table-responsive').insertAdjacentElement('afterend', consoleEl);
    const newPill = document.createElement('button');
    newPill.type = 'button';
    newPill.className = 'log-console-new d-none';
    consoleEl.insertAdjacentElement('afterend', newPill);

    const linesEl = consoleEl.querySelector('#logConsoleLines');
    const topEl = consoleEl.querySelector('#logConsoleTop');
    const cli = { rows: new Map(), minId: 0, maxId: 0, more: true, loading: false, req: 0, unseen: 0, clipped: false };

    function lineHtml(row) {
        const source = row.log_type === 'system' ? 'System' : 'User';
        const times  = row.occurrences > 1 ? ' (x' + row.occurrences + ')' : '';
        return '<div class="log-line log-line-' + esc(row.level) + '" data-id="' + row.log_id + '">'
             + esc('[' + row.timestamp + '] [' + source + '/' + (LEVEL_TEXT[row.level] || 'INFO') + ']: ' + oneLine(row.description) + times)
             + '</div>';
    }
    const atBottom = () => consoleEl.scrollHeight - consoleEl.scrollTop - consoleEl.clientHeight < 30;
    function setTop() {
        topEl.textContent = cli.clipped ? '— Older lines were cleared to keep the console fast (latest ' + MAX_LINES.toLocaleString() + ' shown). Use search or filters to find older logs. —'
            : cli.loading ? 'Loading older logs...'
            : cli.more ? '↑ Scroll up for older logs'
            : '— Start of logs —';
    }
    /* Simula ulit (bagong filter / search / pagbukas ng CLI): pinakabagong CLI_PAGE na linya */
    function cliReset() {
        const no = ++cli.req;
        cli.rows.clear(); cli.minId = 0; cli.maxId = 0; cli.more = true; cli.unseen = 0; cli.clipped = false;
        linesEl.innerHTML = '<div class="log-line log-line-none">Loading...</div>';
        newPill.classList.add('d-none');
        cli.loading = true; setTop();
        getJson(query({ mode: 'cli', limit: CLI_PAGE })).done(j => {
            if (no !== cli.req) return;
            const rows = (j.data || []).slice().reverse();          // luma -> bago
            rows.forEach(r => cli.rows.set(r.log_id, r));
            cli.minId = rows.length ? rows[0].log_id : 0;
            cli.maxId = Math.max(j.max_id || 0, rows.length ? rows[rows.length - 1].log_id : 0);
            cli.more = !!j.has_more;
            linesEl.innerHTML = rows.length ? rows.map(lineHtml).join('') : '<div class="log-line log-line-none">No logs to show.</div>';
            consoleEl.scrollTop = consoleEl.scrollHeight;
        }).fail(() => { if (no === cli.req) linesEl.innerHTML = '<div class="log-line log-line-error">Could not load the logs.</div>'; })
          .always(() => { if (no === cli.req) { cli.loading = false; setTop(); } });
    }
    /* Mas lumang log kapag nasa itaas na ang scroll */
    function cliOlder() {
        if (cli.loading || !cli.more || cli.clipped || !cli.minId) return;
        if (cli.rows.size >= MAX_LINES) { cli.clipped = true; setTop(); return; }
        const no = cli.req;
        cli.loading = true; setTop();
        getJson(query({ mode: 'cli', limit: CLI_PAGE, before_id: cli.minId })).done(j => {
            if (no !== cli.req) return;
            const rows = (j.data || []).slice().reverse();
            if (!rows.length) { cli.more = false; return; }
            const before = consoleEl.scrollHeight;
            rows.forEach(r => cli.rows.set(r.log_id, r));
            cli.minId = rows[0].log_id;
            cli.more = !!j.has_more;
            linesEl.insertAdjacentHTML('afterbegin', rows.map(lineHtml).join(''));
            consoleEl.scrollTop += consoleEl.scrollHeight - before;   // manatili sa parehong linya
        }).always(() => { if (no === cli.req) { cli.loading = false; setTop(); } });
    }
    consoleEl.addEventListener('scroll', () => {
        if (consoleEl.scrollTop < 60) cliOlder();
        if (atBottom() && cli.unseen) { cli.unseen = 0; newPill.classList.add('d-none'); }
    });
    /* Bagong linya sa ibaba; kapag lampas MAX_LINES, alisin ang pinakaluma (clip) */
    function cliAppend(rows) {
        if (!rows.length) return;
        const stick = atBottom();
        if (linesEl.querySelector('.log-line-none')) linesEl.innerHTML = '';
        linesEl.insertAdjacentHTML('beforeend', rows.map(r => lineHtml(r).replace('class="log-line ', 'class="log-line log-line-new ')).join(''));
        rows.forEach(r => cli.rows.set(r.log_id, r));
        cli.maxId = Math.max(cli.maxId, rows[rows.length - 1].log_id);
        while (cli.rows.size > MAX_LINES && linesEl.firstElementChild) {
            const first = linesEl.firstElementChild;
            cli.rows.delete(Number(first.dataset.id));
            const h = first.offsetHeight;
            first.remove();
            if (!stick) consoleEl.scrollTop -= h;
            cli.clipped = true;
        }
        if (cli.clipped) { const f = linesEl.firstElementChild; cli.minId = f ? Number(f.dataset.id) : cli.minId; setTop(); }
        if (stick) consoleEl.scrollTop = consoleEl.scrollHeight;
        else {
            cli.unseen += rows.length;
            newPill.textContent = '↓ ' + cli.unseen + ' new log' + (cli.unseen === 1 ? '' : 's');
            newPill.classList.remove('d-none');
        }
    }
    newPill.addEventListener('click', () => { consoleEl.scrollTop = consoleEl.scrollHeight; cli.unseen = 0; newPill.classList.add('d-none'); });

    consoleEl.addEventListener('dblclick', function (e) {
        const line = e.target.closest('.log-line[data-id]');
        if (!line) return;
        const row = cli.rows.get(Number(line.dataset.id));
        if (window.getSelection) window.getSelection().removeAllRanges();   // ang double-click ay pumipili ng salita
        if (row) showLogDetails(row);
    });

    function setView(mode) {
        viewMode = mode === 'cli' ? 'cli' : 'table';
        try { localStorage.setItem('itsmLogsView', viewMode); } catch (err) { /* walang localStorage */ }
        applyViewClass();
        if (isCli()) cliReset(); else { newPill.classList.add('d-none'); table.ajax.reload(null, false); }
    }
    document.querySelectorAll('.log-view-btn').forEach(btn => {
        btn.addEventListener('click', function () { if (btn.dataset.view !== viewMode) setView(btn.dataset.view); });
    });
    if (isCli()) cliReset();
    // Search box: ilapat din sa CLI
    let searchTimer = null;
    table.on('search.dt', () => { if (!isCli()) return; clearTimeout(searchTimer); searchTimer = setTimeout(cliReset, 400); });

    /*
     * ------------------------------------------------------------------------
     *  LIVE (realtime): bagong log bawat POLL_MS
     * ------------------------------------------------------------------------
     *  Table: kapag nasa page 1 at pinakabago muna -> i-reload at iilawan ang
     *         bagong row. Kung hindi -> pill na "N new logs".
     *  CLI  : idinadagdag sa ibaba.
     *  Hindi tumatakbo habang naka-pause, nakatago ang tab, o may bukas na pop-up.
     * ------------------------------------------------------------------------
     */
    const liveBtn = document.getElementById('logLiveBtn');
    let live = true;
    try { live = localStorage.getItem('itsmLogsLive') !== '0'; } catch (err) { /* */ }
    let tableUnseen = 0;
    function setLive(on) {
        live = on;
        try { localStorage.setItem('itsmLogsLive', on ? '1' : '0'); } catch (err) { /* */ }
        liveBtn.classList.toggle('is-on', on);
        liveBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
        liveBtn.querySelector('.log-live-txt').textContent = on ? 'Live' : 'Paused';
        liveBtn.title = on ? 'New logs appear automatically. Click to pause.' : 'Paused. Click to show new logs automatically.';
    }
    setLive(live);
    liveBtn.addEventListener('click', () => { setLive(!live); if (live) { pending = true; catchUp(); } });

    /* Ilagay ang bagong rows sa kasalukuyang view */
    function applyRows(rows, maxId) {
        if (isCli()) { if (!cli.loading) cliAppend(rows.filter(r => r.log_id > cli.maxId)); return; }
        rows = rows.filter(r => r.log_id > lastId);
        if (!rows.length) { lastId = Math.max(lastId, maxId || 0); return; }
        lastId = Math.max(lastId, rows[rows.length - 1].log_id);
        const order = table.order()[0] || [];
        if (table.page() === 0 && order[0] === 0 && order[1] === 'desc' && !tableEl.querySelector('tr.log-row-selected')) {
            rows.forEach(r => flashIds.add(r.log_id));
            table.ajax.reload(null, false);
        } else {
            tableUnseen += rows.length;
            showTablePill();
        }
    }
    /* May filter / search: kunin sa server ang bagong log na TUMUTUGMA lang */
    let polling = false;
    function poll() {
        if (polling) return;
        const after = isCli() ? cli.maxId : lastId;
        if (!after) return;
        polling = true;
        getJson(query({ mode: 'poll', after_id: after, limit: 200 })).done(j => applyRows(j.data || [], j.max_id))
            .always(() => { polling = false; });
    }
    const noFilter = () => !filters.type && !filters.level && !filters.action && !filters.module && !filters.user
                        && !filters.date_from && !filters.date_to && !table.search();
    /*
     * REALTIME: long polling sa assets/js/logs_live.js (hindi na bawat 3s).
     * Bawat bagong log galing sa server: walang filter -> ilagay agad;
     * may filter -> isang maliit na request para sa tumutugma lang.
     * Habang naka-pause / nakatago ang tab / may bukas na pop-up: tandaan lang,
     * tapos isang habol kapag bumalik.
     */
    let pending = false;
    function onLive(rows, maxId) {
        if (!rows.length) return;
        if (!live || document.hidden || document.querySelector('.modal.show')) { pending = true; return; }
        if (noFilter()) applyRows(rows, maxId); else poll();
    }
    function catchUp() {
        if (pending && live && !document.hidden && !document.querySelector('.modal.show')) { pending = false; poll(); }
    }
    if (window.itsmLogsLive) {
        const unsub = window.itsmLogsLive.on(onLive);
        // Lipat ng page nang walang reload (page_nav.js): bitawan ang koneksyon
        if (window.itsmNav) window.itsmNav.onLeave(unsub);
    }
    else setInterval(() => { if (live && !document.hidden) poll(); }, POLL_MS);      // reserba kung wala ang hub
    document.addEventListener('visibilitychange', catchUp);
    document.addEventListener('hidden.bs.modal', catchUp);

    // Table: "N new logs" kapag wala sa page 1 / ibang sort
    const tablePill = document.createElement('button');
    tablePill.type = 'button';
    tablePill.className = 'log-table-new d-none';
    tableEl.insertAdjacentElement('beforebegin', tablePill);
    function showTablePill() {
        tablePill.textContent = '↑ ' + tableUnseen + ' new log' + (tableUnseen === 1 ? '' : 's') + ' — show';
        tablePill.classList.remove('d-none');
    }
    tablePill.addEventListener('click', () => {
        tableUnseen = 0;
        tablePill.classList.add('d-none');
        table.order([0, 'desc']).page(0).draw(false);
    });

    /* ---------- URI NG LOG: All / User Logs / System Logs ---------- */
    document.querySelectorAll('.log-type-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            document.querySelectorAll('.log-type-btn').forEach(b => b.classList.toggle('active', b === btn));
            filters.type = btn.dataset.type;
            refresh();
        });
    });

    /*
     * ------------------------------------------------------------------------
     *  setFilter()
     * ------------------------------------------------------------------------
     *  DATA   : name  - level | action | module | user | date
     *           value - napiling value ('' = lahat);  text - para sa chip
     *  OUTPUT : filters, marka sa header dropdown at sa Filters panel, chips,
     *           bilang sa Filters button, at reload (table o CLI).
     * ------------------------------------------------------------------------
     */
    const LABELS = { level: 'Level', date: 'Date', user: 'User', action: 'Action', module: 'Module' };
    function setFilter(name, value, text) {
        const holder = document.querySelector('.log-filter[data-filter="' + name + '"]');
        if (name === 'date') {
            const range = dateRange(value);
            filters.date_from = range.from;
            filters.date_to   = range.to;
            document.getElementById('logDateFrom').value = range.from;
            document.getElementById('logDateTo').value   = range.to;
            document.getElementById('logPaneFrom').value = range.from;
            document.getElementById('logPaneTo').value   = range.to;
            if (value === 'custom') {
                text = (range.from || '…') + ' to ' + (range.to || '…');
                if (!range.from && !range.to) value = '';
            }
            const ds = document.getElementById('logSel_date');
            ds.value = value;
            document.querySelectorAll('.log-pane-range').forEach(el => el.classList.toggle('d-none', value !== 'custom'));
            document.getElementById('logPaneApply').classList.toggle('d-none', value !== 'custom');
            if (value !== '' && !text) text = ds.options[ds.selectedIndex].text;
        } else {
            filters[name] = value;
            const sel = document.querySelector('.log-filter-select[data-filter="' + name + '"]');
            if (sel) {
                sel.value = value;
                if (value !== '' && !text) text = sel.options[sel.selectedIndex] ? sel.options[sel.selectedIndex].text : value;
            }
        }
        if (holder) {
            holder.classList.toggle('log-filter-on', value !== '');
            holder.querySelectorAll('[data-value]').forEach(item => item.classList.toggle('active', item.dataset.value === value));
        }
        if (value !== '') chipText[name] = LABELS[name] + ': ' + text; else delete chipText[name];
        const n = Object.keys(chipText).length;
        const badge = document.getElementById('logFilterN');
        badge.classList.toggle('d-none', !n);             // pulang tuldok kapag may filter
        document.getElementById('logFilterBtn').title = n ? 'Filters (' + n + ' on)' : 'Filters';
        document.getElementById('logFilterBtn').classList.toggle('is-on', n > 0);
        drawChips();
        refresh();
    }

    function ymd(date) {
        return date.getFullYear() + '-' + String(date.getMonth() + 1).padStart(2, '0') + '-' + String(date.getDate()).padStart(2, '0');
    }
    /* 'today' | 'yesterday' | '7' | '30' | 'custom' | ''  ->  { from, to } */
    function dateRange(value) {
        const today = new Date();
        const back = days => { const d = new Date(); d.setDate(d.getDate() - days); return d; };
        if (value === 'today')     return { from: ymd(today), to: ymd(today) };
        if (value === 'yesterday') return { from: ymd(back(1)), to: ymd(back(1)) };
        if (value === '7' || value === '30') return { from: ymd(back(parseInt(value, 10) - 1)), to: ymd(today) };
        if (value === 'custom') return { from: document.getElementById('logDateFrom').value, to: document.getElementById('logDateTo').value };
        return { from: '', to: '' };
    }

    /* Chips ng naka-apply na filters: "Level: Error ×" ... "Clear filters" */
    function drawChips() {
        const box = document.getElementById('logChips');
        const names = Object.keys(chipText);
        box.innerHTML = names.map(name =>
            '<span class="log-chip">' + esc(chipText[name])
            + '<button type="button" data-clear="' + esc(name) + '" aria-label="Remove filter">&times;</button></span>'
        ).join('') + (names.length > 1 ? '<button type="button" class="log-chip-clear" data-clear="*">Clear filters</button>' : '');
    }
    document.getElementById('logChips').addEventListener('click', function (e) {
        const btn = e.target.closest('[data-clear]');
        if (!btn) return;
        (btn.dataset.clear === '*' ? Object.keys(chipText) : [btn.dataset.clear]).forEach(name => setFilter(name, '', ''));
    });

    /* ---------- FILTERS PANEL (tabi ng search) ---------- */
    document.querySelectorAll('.log-filter-select').forEach(sel => sel.addEventListener('change', () => setFilter(sel.dataset.filter, sel.value, '')));
    document.getElementById('logSel_date').addEventListener('change', function () {
        if (this.value === 'custom') {
            document.querySelectorAll('.log-pane-range').forEach(el => el.classList.remove('d-none'));
            document.getElementById('logPaneApply').classList.remove('d-none');
            return;                                         // hintayin ang "Apply range"
        }
        setFilter('date', this.value, '');
    });
    document.getElementById('logPaneApply').addEventListener('click', () => {
        document.getElementById('logDateFrom').value = document.getElementById('logPaneFrom').value;
        document.getElementById('logDateTo').value   = document.getElementById('logPaneTo').value;
        setFilter('date', 'custom', '');
    });
    document.getElementById('logPaneClear').addEventListener('click', () => {
        Object.keys(chipText).forEach(name => setFilter(name, '', ''));
    });

    /*
     * ------------------------------------------------------------------------
     *  DROPDOWN SA HEADER (Date, Level)
     * ------------------------------------------------------------------------
     *  Nasa loob ng <th> ang dropdown at nagso-sort ang DataTables kapag
     *  na-click ang <th>, kaya pinapatigil dito ang click (capture).
     * ------------------------------------------------------------------------
     */
    function closeMenus(except) {
        document.querySelectorAll('.log-filter .inv-col-toggle[aria-expanded="true"]').forEach(btn => {
            if (btn !== except) bootstrap.Dropdown.getOrCreateInstance(btn).hide();
        });
    }
    document.addEventListener('click', function (e) {
        const holder = e.target.closest('.log-filter');
        if (!holder) return;
        const toggle = e.target.closest('.inv-col-toggle');
        const option = e.target.closest('[data-value]');
        const toggleBtn = holder.querySelector('.inv-col-toggle');
        e.stopPropagation();                     // huwag mag-sort
        if (toggle) {
            e.preventDefault();
            closeMenus(toggle);
            bootstrap.Dropdown.getOrCreateInstance(toggle, { autoClose: false, popperConfig: { strategy: 'fixed' } }).toggle();
        } else if (option) {
            e.preventDefault();
            bootstrap.Dropdown.getOrCreateInstance(toggleBtn).hide();
            setFilter(holder.dataset.filter, option.dataset.value, option.textContent.trim());
        } else if (e.target.id === 'logDateApply') {
            bootstrap.Dropdown.getOrCreateInstance(toggleBtn).hide();
            setFilter('date', 'custom', '');
        }
    }, true);
    ['keypress', 'keydown'].forEach(type => document.addEventListener(type, function (e) {
        if (e.target.closest('.log-filter')) e.stopPropagation();
        if (type === 'keydown' && e.key === 'Escape') closeMenus();
    }, true));
    document.addEventListener('click', function (e) { if (!e.target.closest('.log-filter')) closeMenus(); });

    /*
     * ------------------------------------------------------------------------
     *  showLogDetails()
     * ------------------------------------------------------------------------
     *  DATA   : row - isang log mula sa fetch_logs.php
     *  OUTPUT : Napunong #logDetailsModal (Changes table + teknikal na JSON)
     * ------------------------------------------------------------------------
     */
    function showLogDetails(row) {
        const set = (id, text) => { document.getElementById(id).textContent = text || '—'; };

        document.getElementById('logDType').innerHTML  = typeHtml(row);
        document.getElementById('logDLevel').innerHTML = levelHtml(row);
        document.getElementById('logDCount').textContent = row.occurrences > 1 ? 'Happened ' + row.occurrences + ' times' : '';

        set('logDDescription', row.description);
        set('logDDate', row.date + ' ' + row.time);
        set('logDFirst', row.first_seen);
        set('logDUser', row.user_name
            ? row.user_name + ' (' + (row.user_type || 'user') + ', ID ' + row.user_id + ')'
            : (row.log_type === 'system' ? 'System' : 'Guest (not logged in)'));
        set('logDPortal', row.portal ? nice(row.portal) + ' portal' : '');
        set('logDAction', nice(row.action));
        set('logDModule', nice(row.module));
        set('logDIp', row.ip_address);
        set('logDId', '#' + row.log_id);
        set('logDUrl', ((row.method || '') + ' ' + (row.url || '')).trim());
        set('logDAgent', row.user_agent);

        // Talaan ng binago: Record | Field | From | To
        let parsed = null;
        try { parsed = JSON.parse(row.details || ''); } catch (err) { parsed = null; }
        const changes = parsed && Array.isArray(parsed.changes) ? parsed.changes : [];
        const show = v => (v === null || v === undefined || v === '') ? '<span class="log-none">(blank)</span>' : esc(typeof v === 'object' ? JSON.stringify(v) : v);
        document.getElementById('logDChanges').innerHTML = changes.map(c =>
            '<div class="log-change"><div class="log-change-head"><span class="log-change-op log-op-' + esc(c.op) + '">' + esc(nice(c.op)) + '</span>' + esc(c.record) + '</div>'
            + (c.fields && c.fields.length
                ? '<table class="table table-sm mb-0 log-change-table"><thead><tr><th>Field</th><th>From</th><th>To</th></tr></thead><tbody>'
                  + c.fields.map(f => '<tr><td>' + esc(f.field) + '</td><td>' + show(f.from) + '</td><td>' + show(f.to) + '</td></tr>').join('')
                  + '</tbody></table>' : '')
            + '</div>').join('');
        document.getElementById('logDChangesWrap').classList.toggle('d-none', !changes.length);

        let details = row.details || '';
        try { details = JSON.stringify(JSON.parse(details), null, 2); } catch (err) { /* hindi JSON: ipakita kung ano */ }
        document.getElementById('logDDetails').textContent = details;
        document.getElementById('logDDetailsWrap').style.display = details ? '' : 'none';

        bootstrap.Modal.getOrCreateInstance(document.getElementById('logDetailsModal')).show();
    }


    // DOUBLE-click = detalye (single click = pumili lang ng row)
    $(tableEl).on('click', 'tbody tr', function () {
        tableEl.querySelectorAll('tr.log-row-selected').forEach(tr => tr.classList.remove('log-row-selected'));
        if (table.row(this).data()) this.classList.add('log-row-selected');
    });
    $(tableEl).on('dblclick', 'tbody tr', function () {
        const row = table.row(this).data();
        if (window.getSelection) window.getSelection().removeAllRanges();
        if (row) showLogDetails(row);
    });
});
