<?php
/*
 * ============================================================================
 *  ADMIN TICKET LIST (All Tickets + Assigned Tickets)
 * ============================================================================
 *  ANO ITO : Iisang listahan para sa dalawang page (dati ay magkahiwalay na
 *            magkaparehong kopya). Kapareho ng itsura ng IT LMR:
 *              [chips: Open | Unassigned | Mine | Resolved | Closed | Canceled | All]
 *              [search] [filter ▾] [⤢] ........ [Print] [Export CSV] [+ Create]
 *              table -> click sa row = View Ticket
 *              Status pill  -> "Change status" pop-up (ayon sa workflow)
 *              Assigned To  -> "Assign ticket" pop-up (may search)
 *
 *  GAMIT   : $tlScope = 'all' | 'assigned';
 *            include __DIR__ . '/includes/ticket_list.php';
 *            (ticket/all_tickets.php, ticket/assigned_tickets.php)
 *
 *  DATA    : ticket_tb + user_tb (iisang query), listahan ng admin
 *            Save: ?page=ticket/includes/update_ticket_field (status)
 *                  ?page=ticket/includes/reassign_ticket     (assign)
 *                  ?ajax=export_tickets                      (CSV)
 *
 *  OUTPUT  : HTML ng page + window.ATICKETS. JS: assets/js/admin_tickets.js
 *            CSS: inventory_table.css, lmr_table.css, my_tickets.css, admin_tickets.css
 * ============================================================================
 */
require_once __DIR__ . '/ticket_list_row.php';   // tl_maps(), tl_row_html()
require_once __DIR__ . '/../../../shared/helpers/realtime.php';
require_once __DIR__ . '/../../../shared/helpers/ticket_view.php';
tf_sweep($conn);   // automatic na status bago ipakita (fallback ng cron; ticket_flow.php)

$tlScope = ($tlScope ?? 'all') === 'assigned' ? 'assigned' : 'all';
$me      = (int) $_SESSION['user_id'];
$h       = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');

/* ---------- Mga IT staff (admin) ---------- */
$admins = $conn->query("SELECT user_id, fullname FROM user_tb WHERE user_type = 'admin' ORDER BY fullname")->fetch_all(MYSQLI_ASSOC);

/* ---------- Tickets ---------- */
$sql = "
    SELECT t.ticket_id, t.ticket_number, t.user_id, t.ticket_category, t.impact, t.priority,
           t.subject, t.subject_details, t.issue, t.status, t.assigned_to, t.date_created,
           u.fullname AS requester, u.department,
           a.fullname AS assignee, " . tl_confirm_col() . "
    FROM ticket_tb t
    LEFT JOIN user_tb u ON u.user_id = t.user_id
    LEFT JOIN user_tb a ON a.user_id = t.assigned_to AND a.user_type = 'admin'
    WHERE " . ($tlScope === 'assigned' ? 't.assigned_to = ?' : tf_visible_sql($conn, 't', $me)) . "
    ORDER BY
        CASE LOWER(t.status)
            WHEN 'waiting for support' THEN 1 WHEN 'reopened' THEN 1 WHEN 'waiting for customer' THEN 2
            WHEN 'in progress' THEN 3 WHEN 'pending' THEN 4 WHEN 'escalated' THEN 5
            WHEN 'resolved' THEN 6 WHEN 'canceled' THEN 7 WHEN 'closed' THEN 8 ELSE 99 END,
        CASE LOWER(t.priority)
            WHEN 'highest' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 WHEN 'low' THEN 4 WHEN 'lowest' THEN 5 ELSE 99 END,
        t.date_created DESC
";
$st = $conn->prepare($sql);
if ($tlScope === 'assigned') $st->bind_param('i', $me);
$st->execute();
$rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
$st->close();

/* ---------- Workflow, kulay, icon (ticket_list_row.php) ---------- */
extract(tl_maps());
/* ---------- Bilang ng chips ---------- */
$final  = ['resolved', 'closed', 'canceled'];
$counts = ['open' => 0, 'unassigned' => 0, 'mine' => 0, 'resolved' => 0, 'closed' => 0, 'canceled' => 0, 'archived' => 0, 'all' => count($rows)];
$subjects = [];
$archCut  = time() - tf_archive_days($conn) * 86400;               // Archived: walang galaw nang N araw
foreach ($rows as $r) {
    $s = strtolower((string) $r['status']);
    if (strtotime((string) $r['last_act']) < $archCut) { $counts['archived']++; }
    elseif (in_array($s, $final, true)) { $counts[$s]++; }
    else {
        $counts['open']++;
        if (empty($r['assigned_to'])) $counts['unassigned']++;
        if ((int) $r['assigned_to'] === $me) $counts['mine']++;
    }
    if ($r['subject'] !== '') $subjects[$r['subject']] = true;
}
ksort($subjects);

$title   = $tlScope === 'assigned' ? 'My Assigned Tickets' : (tf_sees_all($conn) ? 'All Tickets' : 'Triage & My Tickets');
$canReassign = perm_allowed($conn, 'atickets.reassign', true);
$canUpdate   = perm_allowed($conn, 'atickets.update', true);
$tlCtx = ['canReassign' => $canReassign, 'canUpdate' => $canUpdate, 'conn' => $conn,
          'me' => (int) ($_SESSION['user_id'] ?? 0)];                     // NEW / UPDATED ng user na ito
?>
<link rel="stylesheet" href="../assets/css/inventory_table.css">
<link rel="stylesheet" href="../assets/css/lmr_table.css">
<link rel="stylesheet" href="../assets/css/my_tickets.css?v=<?= @filemtime(__DIR__ . "/../../../assets/css/my_tickets.css") ?>">
<link rel="stylesheet" href="../assets/css/admin_tickets.css?v=<?= @filemtime(__DIR__ . '/../../../assets/css/admin_tickets.css') ?>">

<div class="at-page" data-scope="<?= $tlScope ?>">

<!-- ===== FILTER (dropdown; inililipat ng JS sa tabi ng search) ===== -->
<div class="dropdown d-inline-block" id="atFilterDropdown">
    <button type="button" class="inv-icon-btn position-relative" id="atFilterBtn"
            data-bs-toggle="dropdown" data-bs-auto-close="outside" data-bs-display="static" aria-expanded="false"
            aria-label="Filter" title="Filter">
        <i class="bi bi-funnel"></i>
        <span class="inv-filter-dot d-none" title="Filters applied"></span>
    </button>
    <div class="dropdown-menu shadow inv-filter-menu p-3">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <span class="fw-semibold text-primary"><i class="bi bi-funnel me-1"></i> Filter tickets</span>
            <a href="#" class="small text-decoration-none" id="atFilterReset">Reset</a>
        </div>
        <form id="atFilterForm" class="row g-2" data-no-guard>
            <div class="col-6">
                <label class="form-label" for="atFCategory">Category</label>
                <select id="atFCategory" name="category" class="form-select">
                    <option value="">Any</option>
                    <option value="incident">Incident</option>
                    <option value="service">Service</option>
                    <option value="change">Change</option>
                    <option value="material">Material</option>
                </select>
            </div>
            <div class="col-6">
                <label class="form-label" for="atFPriority">Priority</label>
                <select id="atFPriority" name="priority" class="form-select">
                    <option value="">Any</option>
                    <option value="highest">Highest</option>
                    <option value="high">High</option>
                    <option value="medium">Medium</option>
                    <option value="low">Low</option>
                    <option value="lowest">Lowest</option>
                </select>
            </div>
            <div class="col-6">
                <label class="form-label" for="atFImpact">Impact</label>
                <select id="atFImpact" name="impact" class="form-select">
                    <option value="">Any</option>
                    <option value="individual">Individual</option>
                    <option value="department">Department</option>
                    <option value="organization">Organization</option>
                </select>
            </div>
            <div class="col-6">
                <label class="form-label" for="atFStatus">Status</label>
                <select id="atFStatus" name="status" class="form-select">
                    <option value="">Any</option>
                    <?php foreach (array_keys($statusMeta) as $s): ?>
                        <option value="<?= $h($s) ?>"><?= $h(ucwords($s)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12">
                <label class="form-label" for="atFSubject">Subject</label>
                <select id="atFSubject" name="subject" class="form-select">
                    <option value="">Any</option>
                    <?php foreach (array_keys($subjects) as $s): ?>
                        <option value="<?= $h(strtolower($s)) ?>"><?= $h($s) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if ($tlScope === 'all'): ?>
            <div class="col-12">
                <label class="form-label" for="atFAssigned">Assigned To</label>
                <select id="atFAssigned" name="assigned" class="form-select">
                    <option value="">Anyone</option>
                    <option value="0">Unassigned</option>
                    <?php foreach ($admins as $a): ?>
                        <option value="<?= (int) $a['user_id'] ?>"><?= $h($a['fullname']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="col-6">
                <label class="form-label" for="atFFrom">Created From</label>
                <input type="date" id="atFFrom" name="from" class="form-control">
            </div>
            <div class="col-6">
                <label class="form-label" for="atFTo">Created To</label>
                <input type="date" id="atFTo" name="to" class="form-control">
            </div>
        </form>
        <div class="d-flex justify-content-end gap-2 mt-3">
            <button type="button" class="btn btn-light btn-sm" onclick="bootstrap.Dropdown.getOrCreateInstance(document.getElementById('atFilterBtn')).hide()">Cancel</button>
            <button type="submit" form="atFilterForm" class="btn btn-primary btn-sm"><i class="fas fa-search me-1"></i> Apply</button>
        </div>
    </div>
</div>

<!-- ===== COMPACT / EXPAND (assets/js/table_view_mode.js) ===== -->
<button type="button" class="inv-icon-btn inv-view-toggle" id="atViewToggle" data-view-for="ticketsTable"
        aria-label="Expand table" title="Expand table (show all columns)">
    <i class="bi bi-arrows-angle-expand"></i>
</button>

<!--
  ============================================================================
   QUEUE OVERVIEW (helpdesk style)
  ============================================================================
   ANO ITO : Itaas ng listahan:
               - header: title + Live (realtime) indicator
               - Open queue : bilang + bar ayon sa status (click = filter)
               - Needs attention: Unassigned, SLA breached, At risk,
                 High priority (click = filter)
               - Today / Mine: bagong ticket ngayon, mga sa akin
             Lahat ng bilang ay galing sa mga row ng table (admin_tickets.js),
             kaya kusang nag-a-update kasabay ng realtime.
   DATA    : data-at ng bawat row (status, assigned, priority, created, sla)
  ============================================================================
-->
<div class="at-head">
    <span class="at-head-icon"><i class="fa-solid fa-headset"></i></span>
    <div class="min-w-0">
        <h4 class="at-title"><?= $h($title) ?></h4>
        <div class="at-sub"><?= $tlScope === 'assigned' ? 'Tickets assigned to you.' : 'Every support request from users.' ?> Click a number to filter the list.</div>
    </div>
    <span class="at-live" id="atLive" data-state="off" title="Realtime updates"><span></span><b>Connecting…</b></span>
</div>

<div class="at-ov">
    <!-- OPEN QUEUE -->
    <section class="at-ov-card at-ov-queue">
        <div class="at-ov-top">
            <button type="button" class="at-ov-big" data-at-focus="open" title="Show all open tickets">
                <span class="at-ov-n" data-ov="open">—</span>
                <span class="at-ov-lbl">Open tickets</span>
            </button>
            <span class="at-ov-hint">by status</span>
        </div>
        <div class="at-qbar" id="atQBar" role="img" aria-label="Open tickets by status"></div>
        <div class="at-qlegend" id="atQLegend"></div>
    </section>

    <!-- NEEDS ATTENTION -->
    <section class="at-ov-card">
        <div class="at-ov-title"><i class="fa-solid fa-bell me-1"></i>Needs attention</div>
        <div class="at-att">
            <button type="button" class="at-att-item" data-at-focus="unassigned"><span class="at-att-ico t-amber"><i class="fa-solid fa-user-plus"></i></span><span class="at-att-lbl">Unassigned</span><b data-ov="unassigned">—</b><i class="fa-solid fa-chevron-right"></i></button>
            <button type="button" class="at-att-item" data-at-focus="breach"><span class="at-att-ico t-red"><i class="fa-solid fa-fire"></i></span><span class="at-att-lbl">SLA breached</span><b data-ov="breach">—</b><i class="fa-solid fa-chevron-right"></i></button>
            <button type="button" class="at-att-item" data-at-focus="risk"><span class="at-att-ico t-orange"><i class="fa-solid fa-hourglass-half"></i></span><span class="at-att-lbl">SLA at risk</span><b data-ov="risk">—</b><i class="fa-solid fa-chevron-right"></i></button>
            <button type="button" class="at-att-item" data-at-focus="reopen"><span class="at-att-ico t-amber"><i class="fa-solid fa-rotate-left"></i></span><span class="at-att-lbl">Reopen requests</span><b data-ov="reopen">—</b><i class="fa-solid fa-chevron-right"></i></button>
            <button type="button" class="at-att-item" data-at-focus="urgent"><span class="at-att-ico t-maroon"><i class="fa-solid fa-angles-up"></i></span><span class="at-att-lbl">High &amp; highest</span><b data-ov="urgent">—</b><i class="fa-solid fa-chevron-right"></i></button>
        </div>
    </section>

    <!-- TODAY / MINE -->
    <section class="at-ov-card at-ov-mini">
        <button type="button" class="at-mini" data-at-focus="today">
            <span class="at-mini-ico"><i class="fa-solid fa-calendar-plus"></i></span>
            <span><span class="at-ov-n sm" data-ov="today">—</span><span class="at-ov-lbl">New today</span></span>
        </button>
        <button type="button" class="at-mini" data-at-focus="mine">
            <span class="at-mini-ico"><i class="fa-solid fa-user-check"></i></span>
            <span><span class="at-ov-n sm" data-ov="mine">—</span><span class="at-ov-lbl">Open &amp; mine</span></span>
        </button>
    </section>
</div>

<!-- ===== TABLE ===== -->
<div class="card at-card mb-4">
    <div class="card-header d-none">
        <div id="atToolbarButtons" class="d-flex flex-wrap gap-2 justify-content-end">
            <button type="button" class="btn btn-sm btn-outline-secondary" data-at-action="print" title="Print the tickets shown in the table">
                <i class="fas fa-print me-1"></i> Print
            </button>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-at-action="export" title="Export the tickets shown in the table">
                <i class="fas fa-file-csv me-1"></i> Export CSV
            </button>
            <button type="button" class="btn btn-sm btn-primary" data-ticket-type="incident" data-perm="atickets.create">
                <i class="fas fa-plus me-1"></i> Create Ticket
            </button>
        </div>
    </div>

    <div class="card-body pt-3">
        <!-- Naka-apply na focus mula sa overview (hal. "SLA breached") -->
        <div class="at-focus d-none" id="atFocus">
            <span class="at-focus-lbl">Showing</span>
            <button type="button" class="at-focus-chip" id="atFocusChip" title="Show all again"><b></b><i class="fa-solid fa-xmark"></i></button>
        </div>
        <div class="lmr-filters mb-3" role="group" aria-label="Filter by status">
            <?php
            $chips = ['open' => 'Open', 'unassigned' => 'Unassigned'];
            if ($tlScope === 'all') $chips['mine'] = 'Assigned to me';
            $chips += ['resolved' => 'Resolved', 'closed' => 'Closed', 'canceled' => 'Canceled', 'archived' => 'Archived', 'all' => 'All'];
            foreach ($chips as $k => $label): ?>
                <button type="button" class="lmr-filter<?= $k === 'open' ? ' active' : '' ?>" data-group="<?= $k ?>"<?= $k === 'archived' ? ' title="No activity (status change, chat, note) for ' . tf_archive_days($conn) . ' days. Any new activity brings a ticket back."' : '' ?>>
                    <?php if ($k === 'archived'): ?><i class="fa-solid fa-box-archive me-1"></i><?php endif; ?>
                    <?= $h($label) ?> <span class="lmr-count" data-count="<?= $k ?>"><?= $counts[$k] ?></span>
                </button>
            <?php endforeach; ?>
        </div>

        <div class="at-table-wrap">
            <table id="ticketsTable" class="table inv-table align-middle at-table" data-view="compact">
                <thead>
                    <tr>
                        <th>Ticket</th>
                        <th>Requester</th>
                        <th>Subject</th>
                        <th>Category</th>
                        <th class="inv-xcol">Impact</th>
                        <th>Priority</th>
                        <th>Assigned To</th>
                        <th>Status</th>
                        <th>Created</th>
                        <th class="at-actions-cell"><span class="visually-hidden">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $t) echo tl_row_html($t, $tlCtx); ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- ============================================================================
     CHANGE STATUS POP-UP
     ============================================================================ -->
<div class="modal fade" id="atStatusModal" tabindex="-1" aria-labelledby="atStatusTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content border-0 shadow-lg at-modal" id="atStatusForm" novalidate>
            <div class="modal-header lmr-modal-head">
                <div class="min-w-0">
                    <h5 class="modal-title mb-0" id="atStatusTitle"><i class="fa-solid fa-flag me-2"></i>Change status</h5>
                    <div class="small text-white-50 text-truncate" id="atStatusSub">—</div>
                </div>
                <button type="button" class="btn-close btn-close-white ms-auto" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="at-current">Current status <span id="atStatusCurrent"></span></div>
                <label class="form-label fw-semibold mt-3">Move to <span class="text-danger">*</span></label>
                <div class="lmr-status-options" id="atStatusOptions" role="radiogroup" aria-label="New status"></div>
                <div class="at-feedback" data-for="status">Choose the new status.</div>

                <label class="form-label fw-semibold mt-3" for="atStatusComment">Reason / note <span class="text-danger">*</span></label>
                <textarea class="form-control" id="atStatusComment" rows="3" maxlength="2000" placeholder="What was done, or why the status is changing…"></textarea>
                <div class="at-feedback" data-for="comment">Please add a short reason.</div>

                <div class="form-check form-switch mt-3">
                    <input class="form-check-input" type="checkbox" role="switch" id="atStatusPublic" checked>
                    <label class="form-check-label" for="atStatusPublic">Visible to the requester <small class="text-muted">(shown in their Activity and email)</small></label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary px-4" id="atStatusSave">Update status</button>
            </div>
        </form>
    </div>
</div>

<!-- ============================================================================
     ASSIGN POP-UP
     ============================================================================ -->
<div class="modal fade" id="atAssignModal" tabindex="-1" aria-labelledby="atAssignTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content border-0 shadow-lg at-modal" id="atAssignForm" novalidate>
            <div class="modal-header lmr-modal-head">
                <div class="min-w-0">
                    <h5 class="modal-title mb-0" id="atAssignTitle"><i class="fa-solid fa-user-pen me-2"></i>Assign ticket</h5>
                    <div class="small text-white-50 text-truncate" id="atAssignSub">—</div>
                </div>
                <button type="button" class="btn-close btn-close-white ms-auto" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="at-search mb-2">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="search" class="form-control" id="atAssignSearch" placeholder="Search IT staff…" aria-label="Search IT staff">
                </div>
                <div class="at-people" id="atAssignList" role="radiogroup" aria-label="Assign to">
                    <label class="at-person-opt" data-name="unassigned">
                        <input type="radio" name="admin_id" value="0">
                        <span class="tk-avatar at-none"><i class="fa-solid fa-user-slash"></i></span>
                        <span class="flex-grow-1">Unassigned</span>
                    </label>
                    <?php foreach ($admins as $a): ?>
                    <label class="at-person-opt" data-name="<?= $h(strtolower($a['fullname'])) ?>">
                        <input type="radio" name="admin_id" value="<?= (int) $a['user_id'] ?>">
                        <span class="tk-avatar"><?= $h($initials($a['fullname'])) ?></span>
                        <span class="flex-grow-1"><?= $h($a['fullname']) ?><?= (int) $a['user_id'] === $me ? ' <small class="text-muted">(you)</small>' : '' ?></span>
                    </label>
                    <?php endforeach; ?>
                    <div class="at-people-empty d-none">No IT staff match your search.</div>
                </div>
                <div class="at-hint" id="atAssignHint"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary px-4" id="atAssignSave" disabled>Assign</button>
            </div>
        </form>
    </div>
</div>
</div>

<!-- CREATE TICKET POP-UP (ticket_form_modal.php + assets/js/ticket_create.js) -->
<?php if (perm_allowed($conn, 'atickets.create', true)) include __DIR__ . '/ticket_form_modal.php'; ?>

<!-- VIEW TICKET POP-UP (ticket_view_modal.php + assets/js/admin_ticket_view.js; realtime) -->
<?php $tvAdmins = $admins; include __DIR__ . '/ticket_view_modal.php'; ?>

<script>
window.ATICKETS = {
    scope: <?= json_encode($tlScope) ?>,
    me: <?= $me ?>,
    flow: <?= json_encode($statusFlow) ?>,
    meta: <?= json_encode($statusMeta) ?>,
    rank: <?= json_encode($statusRank) ?>,
    // Realtime ng listahan (bagong ticket / palit ng status o assignee mula sa iba)
    realtime: <?= json_encode(rt_sub_url(['tickets'], rt_token($me, ['tickets']))) ?>,
    openId: <?= (int) ($_GET['open'] ?? 0) ?>,
    serverTime: <?= time() ?>
};
</script>
<script src="../assets/js/table_view_mode.js"></script>
<script src="../assets/js/admin_tickets.js?v=<?= @filemtime(__DIR__ . "/../../../assets/js/admin_tickets.js") ?>"></script>
