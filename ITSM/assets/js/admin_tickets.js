/*
 * ============================================================================
 *  ADMIN TICKETS (All / Assigned) - galaw
 * ============================================================================
 *  ANO ITO : Galaw ng admin/ticket/includes/ticket_list.php:
 *              1. DataTable + status chips (may bilang) + filter ▾ + Compact/Expand
 *                 [search] [filter ▾] [⤢] ........ [Print] [Export CSV] [+ Create]
 *              2. Click sa row -> View Ticket pop-up (admin_ticket_view.js)
 *              3. Status pill -> "Change status" pop-up (workflow + reason)
 *              4. Assigned To -> "Assign ticket" pop-up (may search)
 *                 Pagka-save: na-a-update ang row, walang reload.
 *              5. Print / Export CSV ng mga ticket na nakikita (lahat ng page)
 *              6. Realtime: bagong ticket / palit ng status o assignee mula sa
 *                 iba ay lumalabas agad (realtime hub; ?ajax=ticket_row)
 *
 *  GAMIT   : <script src="../assets/js/admin_tickets.js"></script>
 *            pagkatapos ng window.ATICKETS at table_view_mode.js.
 *            Kailangan: jQuery, DataTables, Bootstrap, toast.js (showToast),
 *            user_profile.js (itsmUserProfile; opsyonal).
 *
 *  DATA    : data-at (JSON) ng bawat <tr>
 *            POST ?page=ticket/includes/update_ticket_field  {ticket_id, field:'status', value, comment, is_public}
 *            POST ?page=ticket/includes/reassign_ticket      ticket_id, admin_id
 *            POST ?ajax=export_tickets                       {ids}
 *
 *  OUTPUT  : Walang return. Table, pop-ups, toast.
 * ============================================================================
 */
jQuery(function ($) {
    const tableEl = document.getElementById('ticketsTable');
    if (!tableEl) return;

    const cfg   = window.ATICKETS || { flow: {}, meta: {}, rank: {} };
    const toast = (m, t) => window.showToast ? showToast(m, t) : alert(m);
    const esc   = s => String(s == null ? '' : s).replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const cap   = s => String(s || '').replace(/\b\w/g, c => c.toUpperCase());
    const initials = n => String(n || '').trim().split(/\s+/).slice(0, 2).map(p => p[0] || '').join('').toUpperCase();
    // Naka-cache ang na-parse na data ng row (binabasa ito ng filter sa bawat draw)
    const rowData = tr => {
        const raw = tr.dataset.at;
        if (tr._atRaw === raw) return tr._at;
        try { tr._at = JSON.parse(raw); } catch (_) { tr._at = null; }
        tr._atRaw = raw;
        return tr._at;
    };
    const setData = (tr, d) => { tr.dataset.at = JSON.stringify(d); };
    const FINAL = ['resolved', 'closed', 'canceled'];
    // Archived = walang galaw nang N araw (Settings > Tickets); hindi kasama sa ibang chip
    const groupOf = d => d.archived ? 'archived' : (FINAL.includes(d.status) ? d.status : 'open');

    // =====================================================================
    //  1. DATATABLE + FILTER
    // =====================================================================
    const COL = { ticket: 0, requester: 1, subject: 2, category: 3, impact: 4, priority: 5, assigned: 6, status: 7, created: 8, actions: 9 };

    const table = $(tableEl).DataTable({
        pageLength: 25,
        lengthMenu: [10, 25, 50, 100, 250, 500],
        // Pareho ng ayos ng server (status, priority, petsa) para tama ang puwesto ng bagong ticket
        order: [[COL.status, 'asc'], [COL.priority, 'desc'], [COL.created, 'desc']],
        autoWidth: false,
        columnDefs: [{ targets: COL.actions, orderable: false, searchable: false }],
        dom: "<'row mb-3 align-items-center g-2'<'col-lg-6'f><'col-lg-6 inv-toolbar'>>" +
             "<'row dt-row'<'col-12'tr>>" +
             "<'row mt-2 align-items-center'<'col-md-5'i><'col-md-7'p>>",
        language: {
            search: '',
            searchPlaceholder: 'Search ticket no., requester, subject…',
            emptyTable: cfg.scope === 'assigned' ? 'No tickets are assigned to you.' : 'No tickets yet.',
            zeroRecords: 'No tickets match your search or filter.'
        },
        initComplete: function () {
            const wrap  = document.getElementById('ticketsTable_wrapper');
            const slot  = wrap.querySelector('.inv-toolbar');
            const lbl   = wrap.querySelector('.dataTables_filter label');
            const btns  = document.getElementById('atToolbarButtons');
            const fdrop = document.getElementById('atFilterDropdown');
            const vtog  = document.getElementById('atViewToggle');
            if (btns && slot) slot.appendChild(btns);
            if (lbl && fdrop) { lbl.after(fdrop); if (vtog) fdrop.after(vtog); }
        },
        infoCallback: function (settings, start, end, max, total) {
            const len = this.api().page.len();
            const options = settings.aLengthMenu.map(n => `<option value="${n}"${n === len ? ' selected' : ''}>${n}</option>`).join('');
            const select = `<select class="form-select form-select-sm inv-len-select" aria-label="Rows per page">${options}</select>`;
            if (total === 0) return `${select} No entries`;
            const filtered = total !== max ? ` <span class="text-muted">(filtered from ${max})</span>` : '';
            return `${select} Showing ${start} to ${end} of ${total} entries${filtered}`;
        }
    });
    $(document).on('change', '#ticketsTable_wrapper .inv-len-select', function () {
        table.page.len(parseInt(this.value, 10)).draw();
    });

    let group = 'open';
    let extra = {};
    let focus = null;          // {key, label, test(d)} mula sa Queue overview
    $.fn.dataTable.ext.search.push(function (settings, data, index) {
        if (settings.nTable !== tableEl) return true;
        const tr = settings.aoData[index] && settings.aoData[index].nTr;
        const d = tr && rowData(tr);
        if (!d) return false;
        const g = groupOf(d);
        if (group === 'open' && g !== 'open') return false;
        if (group === 'unassigned' && (g !== 'open' || d.assigned)) return false;
        if (group === 'mine' && (g !== 'open' || d.assigned !== cfg.me)) return false;
        if ((FINAL.includes(group) || group === 'archived') && g !== group) return false;
        if (extra.category && d.category !== extra.category) return false;
        if (extra.priority && d.priority !== extra.priority) return false;
        if (extra.impact && d.impact !== extra.impact) return false;
        if (extra.status && d.status !== extra.status) return false;
        if (extra.subject && String(d.subject).toLowerCase() !== extra.subject) return false;
        if (extra.assigned !== undefined && String(d.assigned || 0) !== extra.assigned) return false;
        if (extra.from && (!d.created || d.created < extra.from)) return false;
        if (extra.to && (!d.created || d.created > extra.to)) return false;
        if (focus && !focus.test(d)) return false;
        return true;
    });

    function setGroup(g) {
        document.querySelectorAll('.at-page .lmr-filter').forEach(b => b.classList.toggle('active', b.dataset.group === g));
        group = g;
    }
    document.querySelectorAll('.at-page .lmr-filter').forEach(btn => btn.addEventListener('click', () => {
        setFocus(null, false);
        setGroup(btn.dataset.group);
        table.draw();
    }));

    // =====================================================================
    //  QUEUE OVERVIEW (itaas ng table): bilang + click = filter
    // =====================================================================
    const OPEN_SEGS = [   // [key, label, kulay, mga status]
        ['new',      'New / waiting',        '#3b82f6', ['waiting for support', 'reopened']],
        ['progress', 'In progress',          '#1E3A8A', ['in progress']],
        ['customer', 'Waiting for customer', '#f59e0b', ['waiting for customer']],
        ['pending',  'Pending',              '#a855f7', ['pending']],
        ['escalated','Escalated',            '#dc2626', ['escalated']]
    ];
    const today = () => { const n = new Date(); return `${n.getFullYear()}-${String(n.getMonth() + 1).padStart(2, '0')}-${String(n.getDate()).padStart(2, '0')}`; };
    const isOpen = d => groupOf(d) === 'open';
    const FOCUS = {
        breach: ['SLA breached', d => isOpen(d) && d.sla === 'breach', 'open'],
        risk:   ['SLA at risk', d => isOpen(d) && d.sla === 'risk', 'open'],
        urgent: ['High & highest priority', d => isOpen(d) && (d.priority === 'high' || d.priority === 'highest'), 'open'],
        today:  ['New today', d => d.created === today(), 'all'],
        mine:   ['Open & assigned to me', d => isOpen(d) && d.assigned === cfg.me, 'open'],
        reopen: ['Reopen requests', d => !!d.reopen, 'all']
    };
    OPEN_SEGS.forEach(([k, label, , sts]) => { FOCUS['st-' + k] = [label, d => sts.includes(d.status), 'open']; });

    const focusBox = document.getElementById('atFocus');
    function setFocus(key, draw = true) {
        const f = key && FOCUS[key];
        focus = f ? { key, label: f[0], test: f[1] } : null;
        if (f) setGroup(f[2]);
        if (focusBox) {
            focusBox.classList.toggle('d-none', !focus);
            if (focus) focusBox.querySelector('b').textContent = focus.label;
        }
        document.querySelectorAll('[data-at-focus]').forEach(b => b.classList.toggle('active', !!focus && b.dataset.atFocus === key));
        if (draw) table.draw();
    }
    document.addEventListener('click', e => {
        const b = e.target.closest('[data-at-focus]');
        if (!b) return;
        const k = b.dataset.atFocus;
        if (focus && focus.key === k) { setFocus(null); return; }            // i-click ulit = alisin
        if (k === 'open' || k === 'unassigned' || (k === 'mine' && document.querySelector('.lmr-filter[data-group="mine"]'))) {
            setFocus(null, false); setGroup(k); table.draw();
            document.querySelectorAll('[data-at-focus]').forEach(x => x.classList.toggle('active', x === b));
            return;
        }
        setFocus(k);
        document.getElementById('ticketsTable_wrapper')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });
    const focusChip = document.getElementById('atFocusChip');
    if (focusChip) focusChip.addEventListener('click', () => setFocus(null));

    function renderOverview(rows) {
        const n = { open: 0, unassigned: 0, breach: 0, risk: 0, urgent: 0, today: 0, mine: 0, reopen: 0 };
        const seg = {};
        const t = today();
        rows.forEach(d => {
            if (d.created === t) n.today++;
            if (d.reopen) n.reopen++;
            if (!isOpen(d)) return;
            n.open++;
            if (!d.assigned) n.unassigned++;
            if (d.sla === 'breach') n.breach++;
            if (d.sla === 'risk') n.risk++;
            if (d.priority === 'high' || d.priority === 'highest') n.urgent++;
            if (d.assigned === cfg.me) n.mine++;
            const s = OPEN_SEGS.find(x => x[3].includes(d.status));
            if (s) seg[s[0]] = (seg[s[0]] || 0) + 1;
        });
        document.querySelectorAll('[data-ov]').forEach(el => {
            const v = n[el.dataset.ov] ?? 0;
            el.textContent = v;
            const item = el.closest('.at-att-item');
            if (item) item.classList.toggle('is-zero', !v);
        });
        const bar = document.getElementById('atQBar'), legend = document.getElementById('atQLegend');
        if (bar && legend) {
            const total = n.open || 1;
            bar.innerHTML = n.open
                ? OPEN_SEGS.filter(x => seg[x[0]]).map(([k, label, c]) =>
                    `<button type="button" class="at-qseg" data-at-focus="st-${k}" style="flex:${seg[k]};--c:${c}" title="${label}: ${seg[k]} (${Math.round(seg[k] / total * 100)}%)"></button>`).join('')
                : '<span class="at-qempty">No open tickets 🎉</span>';
            legend.innerHTML = OPEN_SEGS.map(([k, label, c]) =>
                `<button type="button" class="at-qleg${seg[k] ? '' : ' is-zero'}" data-at-focus="st-${k}" style="--c:${c}"><i></i>${label}<b>${seg[k] || 0}</b></button>`).join('');
            if (focus) document.querySelectorAll('[data-at-focus]').forEach(b => b.classList.toggle('active', b.dataset.atFocus === focus.key));
        }
    }

    const filterForm = document.getElementById('atFilterForm');
    const filterBtn  = document.getElementById('atFilterBtn');
    function applyFilter() {
        extra = {};
        new FormData(filterForm).forEach((v, k) => { if (String(v).trim() !== '') extra[k] = String(v); });
        filterBtn.querySelector('.inv-filter-dot').classList.toggle('d-none', !Object.keys(extra).length);
        table.draw();
    }
    filterForm.addEventListener('submit', e => { e.preventDefault(); applyFilter(); bootstrap.Dropdown.getOrCreateInstance(filterBtn).hide(); });
    document.getElementById('atFilterReset').addEventListener('click', e => { e.preventDefault(); filterForm.reset(); applyFilter(); });

    function recount() {
        const c = { open: 0, unassigned: 0, mine: 0, resolved: 0, closed: 0, canceled: 0, archived: 0, all: 0 };
        table.rows().nodes().each(tr => {
            const d = rowData(tr);
            if (!d) return;
            c.all++;
            const g = groupOf(d);
            if (g === 'open') {
                c.open++;
                if (!d.assigned) c.unassigned++;
                if (d.assigned === cfg.me) c.mine++;
            } else c[g]++;
        });
        document.querySelectorAll('.at-page [data-count]').forEach(el => { el.textContent = c[el.dataset.count] ?? 0; });
        renderOverview(table.rows().nodes().toArray().map(rowData).filter(Boolean));
    }

    // =====================================================================
    //  2. CLICK SA ROW -> VIEW TICKET POP-UP (‹ › = ibang ticket sa listahan)
    // =====================================================================
    const visibleIds = () => table.rows({ search: 'applied', order: 'applied' }).nodes().toArray()
        .map(tr => +tr.dataset.ticketId).filter(Boolean);
    function openTicket(id) {
        if (window.ATicketView) ATicketView.open(id, visibleIds());
        else window.location.href = '?page=ticket/view_ticket&ticket_id=' + id;
    }
    // Binuksan ang ticket (pati sa ‹ › ng View Ticket): wala nang NEW / UPDATED
    let viewingId = 0;                                       // ticket na bukas ngayon sa pop-up
    function clearUnread(tr) {
        if (!tr || !tr.dataset.read) return;
        tr.classList.remove('tk-unread', 'tk-unread-new', 'tk-unread-updated');
        delete tr.dataset.read;
        tr.querySelector('.tk-new-badge')?.remove();
    }
    document.addEventListener('ticket:opened', e => {
        viewingId = +(e.detail || {}).id || 0;
        // Lahat ng page ng table (hindi lang ang nakikita)
        clearUnread(table.rows().nodes().toArray().find(tr => +tr.dataset.ticketId === viewingId));
    });
    document.addEventListener('ticket:closed', () => { viewingId = 0; });
    $(tableEl).on('click', 'tbody tr', function (e) {
        if (e.target.closest('button, a, .dropdown, input, select')) return;
        const id = +this.dataset.ticketId;
        if (id) openTicket(id);
    });
    // ⋮ menu ng row: pinupunan lang kapag binuksan (hindi na nasa HTML ng bawat row)
    tableEl.addEventListener('show.bs.dropdown', e => {
        const menu = e.target.closest('.dropdown') && e.target.closest('.dropdown').querySelector('.dropdown-menu[data-uid]');
        const tr = e.target.closest('tr');
        if (!menu || !tr) return;
        const d = rowData(tr) || {};
        menu.innerHTML =
            '<li><button type="button" class="dropdown-item" data-at-open><i class="fa-regular fa-eye me-2"></i>View ticket</button></li>' +
            (d.status !== 'closed'
                ? '<li><button type="button" class="dropdown-item" data-at-status data-perm="atickets.update"><i class="fa-solid fa-flag me-2"></i>Change status</button></li>' +
                  '<li><button type="button" class="dropdown-item" data-at-assign data-perm="atickets.reassign"><i class="fa-solid fa-user-pen me-2"></i>Assign / reassign</button></li>'
                : '') +
            `<li><button type="button" class="dropdown-item" data-at-profile="${+menu.dataset.uid || 0}"><i class="fa-regular fa-id-badge me-2"></i>Requester profile</button></li>`;
        if (window.itsmPermGate) itsmPermGate(menu);
    });
    $(tableEl).on('click', '[data-at-open]', function (e) {
        e.preventDefault();
        const tr = this.closest('tr');
        if (tr) openTicket(+tr.dataset.ticketId);
    });
    $(document).on('click', '.at-page [data-at-profile]', function (e) {
        e.preventDefault();
        const id = +this.dataset.atProfile;
        if (id && window.itsmUserProfile) itsmUserProfile.open(id);
    });

    // Update ng cells pagkatapos mag-save (walang reload)
    function renderRow(tr, d) {
        setData(tr, d);
        const closed = d.status === 'closed';
        const meta = cfg.meta[d.status] || ['blue', 'fa-circle'];
        const sCell = tr.querySelector('.at-status-cell');
        const sBtn = sCell.querySelector('[data-at-status]');
        sBtn.innerHTML = `<span class="lmr-status lmr-tone-${meta[0]}"><i class="fa-solid ${meta[1]} me-1"></i>${esc(cap(d.status))}</span>` +
            (closed ? '' : '<i class="fa-solid fa-chevron-down at-caret"></i>');
        sBtn.disabled = closed;
        sCell.dataset.order = cfg.rank[d.status] || 99;

        const aCell = tr.querySelector('.at-assign-cell');
        const aBtn = aCell.querySelector('[data-at-assign]');
        aBtn.innerHTML = (d.assignee
            ? `<span class="tk-who"><span class="tk-avatar">${esc(initials(d.assignee))}</span><span class="at-name">${esc(d.assignee)}</span></span>`
            : '<span class="tk-who is-none"><span class="tk-avatar"><i class="fa-solid fa-user-plus"></i></span>Unassigned</span>') +
            (closed ? '' : '<i class="fa-solid fa-chevron-down at-caret"></i>');
        aBtn.disabled = closed;
        aCell.dataset.order = d.assignee || '~';

        // Assigned Tickets: alisin kapag hindi na sa akin
        if (cfg.scope === 'assigned' && d.assigned !== cfg.me) {
            table.row(tr).remove().draw(false);
        } else {
            table.row(tr).invalidate('dom').draw(false);
            tr.classList.remove('at-flash'); void tr.offsetWidth; tr.classList.add('at-flash');
        }
        recount();
    }

    const postJson = (url, body) => fetch(url, {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(body)
    });
    async function readJson(res, fallback) {
        let d;
        try { d = JSON.parse(await res.text()); } catch (_) { throw new Error(res.redirected ? 'Your session has expired. Please log in again.' : fallback); }
        if (!res.ok || !d.success) throw new Error(d.message || fallback);
        return d;
    }

    // =====================================================================
    //  3. CHANGE STATUS POP-UP
    // =====================================================================
    const sModalEl = document.getElementById('atStatusModal');
    const sModal   = bootstrap.Modal.getOrCreateInstance(sModalEl);
    const sOpts    = document.getElementById('atStatusOptions');
    const sComment = document.getElementById('atStatusComment');
    let sRow = null;

    function openStatus(tr) {
        const d = rowData(tr);
        if (!d || d.status === 'closed') return;
        sRow = tr;
        const meta = cfg.meta[d.status] || ['blue', 'fa-circle'];
        document.getElementById('atStatusSub').textContent = `${d.number} · ${d.subject}`;
        document.getElementById('atStatusCurrent').innerHTML = `<span class="lmr-status lmr-tone-${meta[0]}">${esc(cap(d.status))}</span>`;
        const next = Array.isArray(d.next) ? d.next : (cfg.flow[d.status] || []);   // ayon sa sagot ng customer (server)
        sOpts.innerHTML = next.length ? next.map(s => {
            const m = cfg.meta[s] || ['blue', 'fa-circle'];
            return `<label class="lmr-status-option lmr-tone-${m[0]}">
                        <input type="radio" name="at_status" value="${esc(s)}">
                        <i class="fa-solid ${m[1]}"></i> ${esc(cap(s))}
                    </label>`;
        }).join('') : '<div class="text-muted small">No other status is available from here.</div>';
        sOpts.classList.remove('is-invalid');
        sComment.value = '';
        sComment.classList.remove('is-invalid');
        document.getElementById('atStatusPublic').checked = true;
        sModalEl.querySelectorAll('.at-feedback').forEach(f => f.classList.remove('show'));
        sModal.show();
    }
    sOpts.addEventListener('change', () => { sOpts.classList.remove('is-invalid'); sModalEl.querySelector('[data-for="status"]').classList.remove('show'); });
    sComment.addEventListener('input', () => { sComment.classList.remove('is-invalid'); sModalEl.querySelector('[data-for="comment"]').classList.remove('show'); });
    sModalEl.addEventListener('shown.bs.modal', () => { const f = sOpts.querySelector('input'); if (f) f.focus(); });

    document.getElementById('atStatusForm').addEventListener('submit', e => {
        e.preventDefault();
        if (!sRow) return;
        const d = rowData(sRow);
        const picked = sOpts.querySelector('input:checked');
        const comment = sComment.value.trim();
        let ok = true;
        if (!picked) { sOpts.classList.add('is-invalid'); sModalEl.querySelector('[data-for="status"]').classList.add('show'); ok = false; }
        if (!comment) { sComment.classList.add('is-invalid'); sModalEl.querySelector('[data-for="comment"]').classList.add('show'); ok = false; }
        if (!ok) return;

        const btn = document.getElementById('atStatusSave');
        window.itsmBusy && itsmBusy(btn, true);
        const tr = sRow;
        postJson('?page=ticket/includes/update_ticket_field', {
            ticket_id: d.id, field: 'status', value: picked.value, comment,
            is_public: document.getElementById('atStatusPublic').checked ? 1 : 0
        })
            .then(res => readJson(res, 'Could not update the status.'))
            .then(() => {
                sModal.hide();
                renderRow(tr, Object.assign({}, d, { status: picked.value, next: null, archived: false }));
                toast(`${d.number} is now ${cap(picked.value)}.`, 'success');
            })
            .catch(err => toast(err.message, 'danger'))
            .finally(() => { window.itsmBusy && itsmBusy(btn, false); });
    });

    // =====================================================================
    //  4. ASSIGN POP-UP
    // =====================================================================
    const aModalEl = document.getElementById('atAssignModal');
    const aModal   = bootstrap.Modal.getOrCreateInstance(aModalEl);
    const aList    = document.getElementById('atAssignList');
    const aSearch  = document.getElementById('atAssignSearch');
    const aSave    = document.getElementById('atAssignSave');
    const aHint    = document.getElementById('atAssignHint');
    let aRow = null;

    function openAssign(tr) {
        const d = rowData(tr);
        if (!d || d.status === 'closed') return;
        aRow = tr;
        document.getElementById('atAssignSub').textContent = `${d.number} · ${d.subject}`;
        aSearch.value = '';
        filterPeople('');
        aList.querySelectorAll('.at-person-opt').forEach(l => {
            const inp = l.querySelector('input');
            const cur = +inp.value === (d.assigned || 0);
            l.classList.toggle('is-current', cur);
            inp.checked = cur;
        });
        aSave.disabled = true;
        aHint.innerHTML = '';
        aModal.show();
    }
    function filterPeople(q) {
        q = q.trim().toLowerCase();
        let shown = 0;
        aList.querySelectorAll('.at-person-opt').forEach(l => {
            const on = !q || l.dataset.name.includes(q);
            l.classList.toggle('d-none', !on);
            if (on) shown++;
        });
        aList.querySelector('.at-people-empty').classList.toggle('d-none', shown > 0);
    }
    aSearch.addEventListener('input', () => filterPeople(aSearch.value));
    aSearch.addEventListener('keydown', e => {
        if (e.key === 'Enter') { e.preventDefault(); const first = aList.querySelector('.at-person-opt:not(.d-none) input'); if (first) { first.checked = true; first.dispatchEvent(new Event('change', { bubbles: true })); } }
    });
    aModalEl.addEventListener('shown.bs.modal', () => aSearch.focus());
    aList.addEventListener('change', () => {
        const d = rowData(aRow);
        const v = +(aList.querySelector('input:checked') || {}).value || 0;
        aSave.disabled = v === (d.assigned || 0);
        aSave.textContent = v ? 'Assign' : 'Unassign';
        aHint.innerHTML = !d.assigned && v ? '<i class="fa-solid fa-circle-info"></i>Status will change to <b>In Progress</b>.'
            : d.assigned && !v ? '<i class="fa-solid fa-circle-info"></i>Status will change to <b>Waiting For Support</b>.' : '';
    });

    document.getElementById('atAssignForm').addEventListener('submit', e => {
        e.preventDefault();
        if (!aRow || aSave.disabled) return;
        const d = rowData(aRow);
        const v = +(aList.querySelector('input:checked') || {}).value || 0;
        const tr = aRow;
        window.itsmBusy && itsmBusy(aSave, true);
        fetch('?page=ticket/includes/reassign_ticket', {
            method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' },
            body: new URLSearchParams({ ticket_id: d.id, admin_id: v })
        })
            .then(res => readJson(res, 'Could not update the assignment.'))
            .then(r => {
                aModal.hide();
                renderRow(tr, Object.assign({}, d, { assigned: r.assigned_id, assignee: r.assigned_name, status: r.status || d.status, next: null, archived: false }));
                toast(`${d.number}: ${r.message}`, 'success');
            })
            .catch(err => toast(err.message, 'danger'))
            .finally(() => { window.itsmBusy && itsmBusy(aSave, false); });
    });

    // Mga button sa row (chip o ⋮ menu)
    $(tableEl).on('click', '[data-at-status]', function (e) {
        e.preventDefault(); e.stopPropagation();
        if (!this.classList.contains('perm-locked')) openStatus(this.closest('tr'));
    });
    $(tableEl).on('click', '[data-at-assign]', function (e) {
        e.preventDefault(); e.stopPropagation();
        if (!this.classList.contains('perm-locked')) openAssign(this.closest('tr'));
    });

    // =====================================================================
    //  5. PRINT / EXPORT (mga nakikita ayon sa filter, lahat ng page)
    // =====================================================================
    const visibleRows = () => table.rows({ search: 'applied', order: 'applied' }).nodes().toArray();

    function printTickets() {
        const rows = visibleRows();
        if (!rows.length) { toast('No tickets to print.', 'warning'); return; }
        const body = rows.map(tr => {
            const d = rowData(tr);
            const c = tr.cells;
            return `<tr><td>${esc(d.number)}</td><td>${esc(d.requester)}</td><td>${esc(cap(d.category))}</td><td>${esc(cap(d.impact))}</td>
                    <td>${esc(cap(d.priority))}</td><td>${esc(d.subject)}</td><td>${esc(d.assignee || 'Unassigned')}</td>
                    <td>${esc(cap(d.status))}</td><td>${esc(c[COL.created].innerText.replace(/\s+/g, ' ').trim())}</td></tr>`;
        }).join('');
        const w = window.open('', '', 'width=1200,height=700');
        if (!w) { toast('Please allow pop-ups to print.', 'warning'); return; }
        w.document.write(`<html><head><title>Ticket Report</title><style>
            body{font-family:Arial,sans-serif;padding:20px;font-size:12px}h2{text-align:center;margin:0 0 4px}
            .meta{text-align:center;color:#555;margin-bottom:12px}table{border-collapse:collapse;width:100%}
            th,td{border:1px solid #999;padding:5px 6px;text-align:left}th{background:#e9edf2}</style></head><body>
            <h2>Ticket Report</h2><div class="meta">${rows.length} ticket(s) · printed ${new Date().toLocaleString()}</div>
            <table><thead><tr><th>Ticket #</th><th>User</th><th>Category</th><th>Impact</th><th>Priority</th><th>Subject</th>
            <th>Assigned To</th><th>Status</th><th>Created</th></tr></thead><tbody>${body}</tbody></table></body></html>`);
        w.document.close();
        w.focus();
        w.print();
    }

    function exportCsv(btn) {
        const ids = visibleRows().map(tr => (rowData(tr) || {}).id).filter(Boolean);
        if (!ids.length) { toast('No tickets to export.', 'warning'); return; }
        window.itsmBusy && itsmBusy(btn, true);
        postJson('?ajax=export_tickets', { ids })
            .then(async res => {
                if (!res.ok) throw new Error('Could not export the tickets.');
                const blob = await res.blob();
                const name = (/filename="([^"]+)"/.exec(res.headers.get('Content-Disposition') || '') || [])[1] || 'tickets.csv';
                const a = document.createElement('a');
                a.href = URL.createObjectURL(blob);
                a.download = name;
                document.body.appendChild(a);
                a.click();
                a.remove();
                setTimeout(() => URL.revokeObjectURL(a.href), 2000);
                toast(`Exported ${ids.length} ticket(s).`, 'success');
            })
            .catch(err => toast(err.message, 'danger'))
            .finally(() => { window.itsmBusy && itsmBusy(btn, false); });
    }

    document.addEventListener('click', e => {
        const b = e.target.closest('[data-at-action]');
        if (!b || b.classList.contains('perm-locked')) return;
        if (b.dataset.atAction === 'print') printTickets();
        if (b.dataset.atAction === 'export') exportCsv(b);
    });

    // =====================================================================
    //  6. REALTIME NG LISTAHAN (realtime hub; walang polling)
    //     Signal "changed" {id} -> kunin ang bagong itsura ng row na iyon.
    //     Nakatago ang tab -> sarado; pagbalik -> kunin ang mga nagbago mula noon.
    // =====================================================================
    const pendingIds = new Set();
    let flushTimer = null, lastSync = cfg.serverTime || Math.floor(Date.now() / 1000), es = null, hiddenSince = 0;

    function applyRow(id, html) {
        const old = table.rows().nodes().toArray().find(tr => +tr.dataset.ticketId === +id);
        if (!html) { if (old) table.row(old).remove(); return; }
        const tmp = document.createElement('tbody');
        tmp.innerHTML = html.trim();
        const tr = tmp.querySelector('tr');
        if (!tr) return;
        if (+id === viewingId && !document.hidden) clearUnread(tr);   // bukas ngayon: hindi na "UPDATED"
        if (old) {
            // Sa parehong puwesto: palitan ang laman at data, saka basahin ulit ng DataTables
            old.dataset.at = tr.dataset.at;
            old.innerHTML = tr.innerHTML;
            // NEW / UPDATED (ticket_notify.php): sundin ang bagong row
            old.classList.remove('tk-unread', 'tk-unread-new', 'tk-unread-updated');
            tr.classList.forEach(c => { if (c.startsWith('tk-unread')) old.classList.add(c); });
            if (tr.dataset.read) old.dataset.read = tr.dataset.read; else delete old.dataset.read;
            table.row(old).invalidate('dom');
            old.classList.remove('at-flash'); void old.offsetWidth; old.classList.add('at-flash');
        } else {
            table.row.add(tr);
            tr.classList.add('at-flash');
        }
    }
    function refreshRows(ids) {
        ids.forEach(id => {
            fetch(`?ajax=ticket_row&id=${id}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(res => res.json())
                .then(d => { if (d.success) { applyRow(id, d.html); table.draw(false); recount(); } })
                .catch(() => {});
        });
    }
    function queueRow(id) {
        pendingIds.add(+id);
        clearTimeout(flushTimer);
        flushTimer = setTimeout(() => { const ids = [...pendingIds]; pendingIds.clear(); refreshRows(ids); }, 300);
    }
    function syncSince() {
        fetch(`?ajax=ticket_row&since=${lastSync}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(res => res.json())
            .then(d => {
                if (!d.success) return;
                lastSync = d.now || lastSync;
                d.rows.forEach(r => applyRow(r.id, r.html));
                if (d.rows.length) { table.draw(false); recount(); }
            })
            .catch(() => {});
    }
    // "Live" na pill sa header (realtime ng listahan)
    function setLive(state) {
        const el = document.getElementById('atLive');
        if (!el) return;
        el.dataset.state = state;
        el.querySelector('b').textContent = state === 'on' ? 'Live' : state === 'connecting' ? 'Connecting…' : state === 'paused' ? 'Paused' : 'Offline';
        el.title = state === 'on' ? 'New tickets and changes appear automatically' : state === 'paused' ? 'Paused while this tab is hidden' : 'Realtime is not connected; reload to refresh';
    }
    function connectList() {
        if (!cfg.realtime) { setLive('off'); return; }
        if (es || document.hidden) return;
        es = new EventSource(cfg.realtime);
        setLive('connecting');
        es.addEventListener('ready', () => { setLive('on'); if (hiddenSince) { hiddenSince = 0; syncSince(); } });
        es.addEventListener('changed', e => { try { queueRow(JSON.parse(e.data).id); } catch (_) {} });
        es.onerror = () => {
            setLive(es && es.readyState === EventSource.CLOSED ? 'off' : 'connecting');
            if (es && es.readyState === EventSource.CLOSED) {
                es.close(); es = null; hiddenSince = hiddenSince || Date.now();
                setTimeout(connectList, 15000);
            }
        };
    }
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) { if (es) { es.close(); es = null; } hiddenSince = Date.now(); setLive('paused'); }
        else connectList();
    });
    connectList();
    recount();                 // unang laman ng Queue overview

    // Binago mula sa View Ticket pop-up
    document.addEventListener('aticket:changed', e => { if (e.detail && e.detail.id) queueRow(e.detail.id); });

    // ?page=ticket/view_ticket&ticket_id=5 -> bukas agad ang pop-up
    if (cfg.openId) setTimeout(() => openTicket(cfg.openId), 0);

    // Walang Open: ipakita agad ang lahat (para hindi mukhang walang laman)
    const openCount = +(document.querySelector('.at-page [data-count="open"]') || {}).textContent || 0;
    if (!openCount) document.querySelector('.at-page .lmr-filter[data-group="all"]').click();
    else table.draw();
});
