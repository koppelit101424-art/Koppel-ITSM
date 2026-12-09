<?php
/*
 * ============================================================================
 *  IT LMR PAGE  (Request Management)
 * ============================================================================
 *  ANO ITO : Listahan ng lahat ng IT LMR request (request_tb). Lahat ng
 *            gawain ay pop-up (Bootstrap) + AJAX, walang lipat ng page:
 *              - Create LMR (maraming item)       -> ?ajax=save_request
 *              - Edit (isang item)                -> ?ajax=save_request
 *              - Change status (isa o marami)     -> ?ajax=update_status_lmr
 *              - Delete (isa o marami, may confirm) -> ?ajax=delete_requests
 *            May checkbox sa bawat row at bulk action bar sa ibaba
 *            (Change status / Print / CSV / Delete ng mga napili).
 *            Kapareho ng ibang table (Assets, Issuance, Desktops):
 *              [search] [filter ▾] [Compact | Expand] ...... [Print] [CSV] [+ Create]
 *              Click sa row -> Details pop-up na may ‹ › (at ← →)
 *              Compact -> LMR, Requestor (+dept), Item (+desc), Qty, Status, Needed
 *              Expand  -> + Department, Ticket, Description, UoM, Created,
 *                         Source, Purchaser, Remarks
 *
 *            Itaas: header, REQUEST PIPELINE (Pending -> Proceed Request ->
 *            Closed, at Ended: Rejected / Canceled; click = filter),
 *            NEEDS ACTION (Overdue, Due in 7 days, Pending 7+ days); skeleton
 *            habang nag-iinit ang table. Galaw: assets/js/lmr_page.js
 *
 *  GAMIT   : ?page=ticket/requests
 *            ?page=ticket/requests&create=1&ticket_id=725  -> bukas agad ang Create
 *            ?page=ticket/requests&edit=123                -> bukas agad ang Edit
 *
 *  DATA    : request_tb, ticket_tb, user_tb (listahan ng requestor)
 *            Itsura ng row: ticket/includes/lmr_helpers.php (lmr_row_html)
 *            JavaScript:    assets/js/lmr_requests.js
 *            Style:         assets/css/inventory_table.css + assets/css/lmr_table.css
 *
 *  OUTPUT  : HTML ng page.
 * ============================================================================
 */
include_once __DIR__ . '/../../includes/auth.php';
include_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/includes/lmr_helpers.php';

// PERMISSIONS (kapag naka-ON ang IT LMR): bawal tingnan -> lock, walang data
require_once __DIR__ . '/../../shared/helpers/permissions.php';
if (!perm_allowed($conn, 'aitlmr.view')) {
    echo perm_page_lock('aitlmr.view', 'the IT requests');
    return;
}

lmr_auto_close_pending($conn);   // Pending na N araw na (Age) -> Closed, may markang "From Pending"
$rows     = lmr_rows($conn);
$statuses = lmr_statuses();

// Bilang bawat status (para sa filter buttons)
$counts = array_fill_keys(array_keys($statuses), 0);
foreach ($rows as $r) {
    $k = lmr_status_key($r['status']);
    if (isset($counts[$k])) {
        $counts[$k]++;
    }
}

// Pagpipilian sa filter (galing sa mga row mismo)
$distinct = static function (array $rows, string $col): array {
    $v = array_values(array_unique(array_filter(array_map(static fn($r) => trim((string) $r[$col]), $rows), 'strlen')));
    natcasesort($v);
    return array_values($v);
};
$deptList      = $distinct($rows, 'request_department');
$requestorList = $distinct($rows, 'requestor');

// Mga pwedeng requestor
$users = [];
foreach ($conn->query("SELECT user_id, fullname, department FROM user_tb ORDER BY fullname ASC")->fetch_all(MYSQLI_ASSOC) as $u) {
    $users[] = ['id' => (int) $u['user_id'], 'name' => (string) $u['fullname'], 'dept' => (string) $u['department']];
}
$users      = lmr_utf8($users);
$purchasers = lmr_purchasers($conn);   // aktibong taga-Purchasing

// Suggestion sa Item at Item Description: mga item sa Assets (item_tb) na
// may type at stock. Stock = kabuuang quantity (ng parehong pangalan, o ng
// parehong pangalan + description). Kita na rito ang nabawas ng mga LMR.
$assetStock = lmr_asset_stock($conn);
$assetItems = $assetStock['items'];
$assetDescs = $assetStock['descs'];

// Silip sa susunod na LMR No (ang totoo ay ginagawa pagka-save)
$res = $conn->query("SELECT MAX(CAST(SUBSTRING(lmr_no, 4) AS UNSIGNED)) AS max_id FROM request_tb WHERE lmr_no LIKE 'IT-%'");
$nextLmr = 'IT-' . str_pad((string) ((int) ($res->fetch_assoc()['max_id'] ?? 0) + 1), 6, '0', STR_PAD_LEFT);

// Galing sa "Create LMR" ng isang ticket: ticket number para sa Reference Ticket
$ticketRef = '';
if (!empty($_GET['ticket_id'])) {
    $st = $conn->prepare('SELECT ticket_number FROM ticket_tb WHERE ticket_id = ?');
    $tid = (int) $_GET['ticket_id'];
    $st->bind_param('i', $tid);
    $st->execute();
    $ticketRef = (string) ($st->get_result()->fetch_assoc()['ticket_number'] ?? '');
}

$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$lmrNos = count(array_unique(array_filter(array_map(static fn($r) => (string) $r['lmr_no'], $rows), 'strlen')));
?>
<link rel="stylesheet" href="../assets/css/inventory_table.css">
<link rel="stylesheet" href="../assets/css/lmr_table.css">
<link rel="stylesheet" href="../assets/css/assets_page.css">
<link rel="stylesheet" href="../assets/css/lmr_page.css">
<link rel="stylesheet" href="../assets/css/lmr_approval.css">

<!--
  ============================================================================
   HEADER + REQUEST PIPELINE + NEEDS ACTION
  ============================================================================
   ANO ITO : Itaas ng IT LMR (hindi ang table). Ang mga bilang ay galing sa
             mga row ng table (lmr_page.js), kaya sumusunod sa bawat save.
             Pipeline stage = status chip ng table; Needs action = sariling
             filter (may "Showing: ... ✕").
  ============================================================================
-->
<div class="ap-head">
    <span class="ap-head-icon"><i class="fa-solid fa-cart-flatbed"></i></span>
    <div class="min-w-0">
        <h4 class="ap-title">IT LMR</h4>
        <div class="ap-sub"><span data-lp="lmrs"><?= $lmrNos ?></span> requests · <span data-lp="items"><?= count($rows) ?></span> items. Click a stage to filter the list.</div>
    </div>
</div>

<div class="lp-wrap">
    <!-- PIPELINE -->
    <section class="lp-card lp-pipe-card">
        <div class="lp-card-title"><i class="fa-solid fa-route me-1"></i>Request pipeline</div>
        <div class="lp-pipe" role="group" aria-label="Filter by stage">
            <?php foreach (['pending' => 'Waiting for review', 'proceed request' => 'Being processed', 'closed' => 'Done'] as $k => $hint): $s = $statuses[$k]; ?>
            <button type="button" class="lp-stage lp-t-<?= $h($s['tone']) ?>" data-lp-stage="<?= $h($k) ?>" title="<?= $h($hint) ?>">
                <span class="lp-stage-ico"><i class="fa-solid <?= $h($s['icon']) ?>"></i></span>
                <span class="lp-stage-n" data-lp-count="<?= $h($k) ?>"><?= (int) $counts[$k] ?></span>
                <span class="lp-stage-lbl"><?= $h($s['label']) ?></span>
                <span class="lp-stage-hint"><?= $h($hint) ?></span>
            </button>
            <?php endforeach; ?>
        </div>
        <div class="lp-ended">
            <span class="lp-ended-lbl">Ended</span>
            <?php foreach (['rejected', 'canceled'] as $k): $s = $statuses[$k]; ?>
            <button type="button" class="lp-end lp-t-<?= $h($s['tone']) ?>" data-lp-stage="<?= $h($k) ?>"><i class="fa-solid <?= $h($s['icon']) ?>"></i><?= $h($s['label']) ?><b data-lp-count="<?= $h($k) ?>"><?= (int) $counts[$k] ?></b></button>
            <?php endforeach; ?>
            <button type="button" class="lp-end lp-all" data-lp-stage=""><i class="fa-solid fa-layer-group"></i>All<b data-lp-count="">&nbsp;<?= count($rows) ?></b></button>
        </div>
        <!-- Lumang status sa database (hal. Received) na wala na sa listahan: lmr_page.js -->
        <div class="lp-legacy d-none" id="lpLegacy"><span class="lp-ended-lbl" title="Statuses from the old workflow">Older statuses</span><span id="lpLegacyList"></span></div>
    </section>

    <!-- NEEDS ACTION -->
    <section class="lp-card">
        <div class="lp-card-title"><i class="fa-solid fa-bell me-1"></i>Needs action</div>
        <div class="lp-acts">
            <button type="button" class="lp-act" data-lp-focus="overdue"><span class="lp-act-ico t-red"><i class="fa-solid fa-calendar-xmark"></i></span><span class="lp-act-txt"><b>Overdue</b><small>Past the needed date</small></span><b class="lp-act-n" data-lp-n="overdue">—</b></button>
            <button type="button" class="lp-act" data-lp-focus="soon"><span class="lp-act-ico t-amber"><i class="fa-solid fa-calendar-week"></i></span><span class="lp-act-txt"><b>Due in 7 days</b><small>Needed soon</small></span><b class="lp-act-n" data-lp-n="soon">—</b></button>
            <button type="button" class="lp-act" data-lp-focus="aging"><span class="lp-act-ico t-slate"><i class="fa-solid fa-hourglass-half"></i></span><span class="lp-act-txt"><b>Pending 7+ days</b><small>Still waiting for review</small></span><b class="lp-act-n" data-lp-n="aging">—</b></button>
        </div>
    </section>
</div>

<!-- ===== FILTER (dropdown; inililipat ng JS sa tabi ng search; sa browser lang, walang reload) ===== -->
<div class="dropdown d-inline-block" id="lmrFilterDropdown">
    <button type="button" class="inv-icon-btn position-relative" id="lmrFilterBtn"
            data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"
            aria-label="Filter" title="Filter">
        <i class="bi bi-funnel"></i>
        <span class="inv-filter-dot d-none" title="Filters applied"></span>
    </button>

    <div class="dropdown-menu shadow inv-filter-menu p-3">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <span class="fw-semibold text-primary"><i class="bi bi-funnel me-1"></i> Filter IT LMR</span>
            <a href="#" class="small text-decoration-none" id="lmrFilterReset">Reset</a>
        </div>

        <form id="lmrFilterForm" class="row g-2" data-no-guard>
            <div class="col-6">
                <label class="form-label" for="lmrFDept">Department</label>
                <select id="lmrFDept" name="department" class="form-select">
                    <option value="">All Departments</option>
                    <?php foreach ($deptList as $v): ?><option value="<?= $h($v) ?>"><?= $h($v) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="col-6">
                <label class="form-label" for="lmrFRequestor">Requestor</label>
                <select id="lmrFRequestor" name="requestor" class="form-select">
                    <option value="">All Requestors</option>
                    <?php foreach ($requestorList as $v): ?><option value="<?= $h($v) ?>"><?= $h($v) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="col-6">
                <label class="form-label" for="lmrFTicket">Reference Ticket</label>
                <select id="lmrFTicket" name="ticket" class="form-select">
                    <option value="">Any</option>
                    <option value="with">With ticket</option>
                    <option value="without">Without ticket</option>
                </select>
            </div>
            <div class="col-6"></div>
            <div class="col-6">
                <label class="form-label" for="lmrFCreatedFrom">Created From</label>
                <input type="date" id="lmrFCreatedFrom" name="created_from" class="form-control">
            </div>
            <div class="col-6">
                <label class="form-label" for="lmrFCreatedTo">Created To</label>
                <input type="date" id="lmrFCreatedTo" name="created_to" class="form-control">
            </div>
            <div class="col-6">
                <label class="form-label" for="lmrFNeededFrom">Needed From</label>
                <input type="date" id="lmrFNeededFrom" name="needed_from" class="form-control">
            </div>
            <div class="col-6">
                <label class="form-label" for="lmrFNeededTo">Needed To</label>
                <input type="date" id="lmrFNeededTo" name="needed_to" class="form-control">
            </div>
        </form>

        <div class="d-flex justify-content-end gap-2 mt-3">
            <button type="button" class="btn btn-light btn-sm" onclick="bootstrap.Dropdown.getOrCreateInstance(document.getElementById('lmrFilterBtn')).hide()">Cancel</button>
            <button type="submit" form="lmrFilterForm" class="btn btn-primary btn-sm">
                <i class="fas fa-search me-1"></i> Apply
            </button>
        </div>
    </div>
</div>

<!-- ===== COMPACT / EXPAND (assets/js/table_view_mode.js) ===== -->
<button type="button" class="inv-icon-btn inv-view-toggle" id="lmrViewToggle" data-view-for="requestsTable"
        aria-label="Expand table" title="Expand table (show all columns)">
    <i class="bi bi-arrows-angle-expand"></i>
</button>

<!-- ===== IT LMR TABLE ===== -->
<div class="card ap-card mb-4" data-table="requestsTable">
    <div class="card-header d-none">

        <!-- Inililipat ng JS sa kanan ng search bar -->
        <div id="lmrToolbarButtons" class="d-flex flex-wrap gap-2 justify-content-end">
            <button type="button" class="btn btn-sm btn-outline-secondary" data-lmr-page-action="print" title="Print the requests shown in the table">
                <i class="fas fa-print me-1"></i> Print
            </button>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-lmr-page-action="export" data-perm="aitlmr.export" title="Export the requests shown in the table">
                <i class="fas fa-file-csv me-1"></i> Export CSV
            </button>
            <?php if (($_SESSION['user_type'] ?? '') === 'admin'): ?>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="laSettingsBtn" title="Approvers and where signatures go on the form">
                <i class="bi bi-gear me-1"></i> Settings
            </button>
            <?php endif; ?>
            <button type="button" class="btn btn-sm btn-primary" data-lmr-page-action="create" data-perm="aitlmr.create">
                <i class="fas fa-plus me-1"></i> Create LMR
            </button>
        </div>
    </div>

    <div class="card-body">
        <!-- For Approval (Pending) | Active Requests | Closed | Archive (ayon sa Age = araw mula sa huling galaw): lmr_requests.js -->
        <?php
            $laPendRows = array_filter($rows, static fn($r) => lmr_status_key($r['status']) === 'pending');
            $laPendLmrs = count(array_unique(array_map(static fn($r) => (string) $r['lmr_no'], $laPendRows)));   // For Approval: isang row bawat LMR
            // Age + Archive: lampas sa N araw -> Closed (kung Closed) o Archive (kung hindi)
            $laDays = la_archive_days($conn);
            $laTabN = ['other' => 0, 'closed' => 0, 'archive' => 0];
            foreach ($rows as $r) {
                $b = lmr_bucket(lmr_status_key($r['status']), lmr_row_age($r), $laDays, (string) ($r['arch_flag'] ?? '') === '1');
                if (isset($laTabN[$b])) $laTabN[$b]++;
            }
        ?>
        <div class="la-tabs" role="tablist" aria-label="IT LMR lists">
            <button type="button" class="la-tab" role="tab" data-la-tab="approval" aria-selected="false"><i class="bi bi-pen"></i>For Approval<span class="la-tab-n" data-la-n="approval"><?= $laPendLmrs ?></span></button>
            <button type="button" class="la-tab" role="tab" data-la-tab="other" aria-selected="false"><i class="bi bi-arrow-repeat"></i>Active Requests<span class="la-tab-n" data-la-n="other"><?= $laTabN['other'] ?></span></button>
            <button type="button" class="la-tab" role="tab" data-la-tab="closed" aria-selected="false" title="Closed requests with no activity for <?= $laDays ?> days"><i class="bi bi-lock"></i>Closed<span class="la-tab-n" data-la-n="closed"><?= $laTabN['closed'] ?></span></button>
            <button type="button" class="la-tab" role="tab" data-la-tab="archive" aria-selected="false" title="Archived by hand, or not closed and no activity for <?= $laDays ?> days"><i class="bi bi-archive"></i>Archive<span class="la-tab-n" data-la-n="archive"><?= $laTabN['archive'] ?></span></button>
        </div>
        <p class="la-tab-note" id="laTabNote" hidden><i class="bi bi-info-circle"></i><span></span></p>
        <?php include __DIR__ . '/../inventory/includes/table_skeleton.php';   // skeleton habang nag-iinit ang table ?>
        <!-- Naka-apply na "Needs action" filter -->
        <div class="lp-focus d-none" id="lpFocus">
            <span>Showing</span>
            <button type="button" class="lp-focus-chip" id="lpFocusChip" title="Show all again"><b></b><i class="fa-solid fa-xmark"></i></button>
        </div>

        <!--
          FILTER NG STATUS (nakatago): ang Request pipeline sa itaas na ang
          pinipindot; ginagamit pa rin ng lmr_requests.js / lmr_page.js ang
          mga button na ito bilang "switch" ng status filter.
        -->
        <div class="lmr-filters d-none" role="group" aria-label="Filter by status" aria-hidden="true">
            <button type="button" class="lmr-filter active" data-status="">All <span class="lmr-count" data-count-for=""><?= count($rows) ?></span></button>
            <?php foreach ($statuses as $key => $s): ?>
                <button type="button" class="lmr-filter" data-status="<?= $h($key) ?>">
                    <?= $h($s['label']) ?> <span class="lmr-count" data-count-for="<?= $h($key) ?>"><?= $counts[$key] ?></span>
                </button>
            <?php endforeach; ?>
        </div>

        <div class="table-responsive lmr-table-wrap ap-table-wrap">
            <table id="requestsTable" class="table inv-table lmr-table align-middle" data-view="compact">
                <thead>
                    <tr>
                        <th class="inv-check-cell">
                            <input type="checkbox" class="form-check-input" id="lmrCheckAll" aria-label="Select all shown requests" title="Select all (filtered)">
                        </th>
                        <th>LMR</th>
                        <th>Requestor</th>
                        <th class="inv-xcol">Department</th>
                        <th class="inv-xcol">Ticket</th>
                        <th>Item</th>
                        <th class="inv-xcol">Description</th>
                        <th>Qty</th>
                        <th class="inv-xcol">UoM</th>
                        <th class="inv-xcol">Created</th>
                        <th>Status</th>
                        <th>Needed</th>
                        <th class="inv-xcol">Source</th>
                        <th class="inv-xcol">Purchaser</th>
                        <th class="inv-xcol">Remarks</th>
                        <th class="lmr-actions-cell"><span class="visually-hidden">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row) echo lmr_row_html($row); ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Right-click menu ng row -->
<div id="lmrContextMenu" class="lmr-context-menu" role="menu"></div>


<!--
  ============================================================================
   LMR DETAILS POP-UP (click sa row)
  ============================================================================
   ANO ITO : Detalye ng isang LMR item, kapareho ng Details ng Assets /
             Issuance / Desktops: may ‹ › (at ← →) para sa naunang /
             susunod na row ayon sa ayos ng table.
             3 panel: Status History (kaliwa) | Details (gitna) |
             Recommendations (kanan, parang comments ng Facebook, may
             comment box -> ?ajax=add_lmr_recommendation).
   DATA    : data-request ng row + ?ajax=get_lmr_details (history at
             recommendations). Binubuksan ng lmr_requests.js (openDetails).
  ============================================================================
-->
<div class="modal fade" id="lmrDetailsModal" tabindex="-1" aria-labelledby="lmrDetailsTitle" aria-hidden="true">
    <!-- ‹ › nasa labas ng .modal-dialog para naka-fixed sa screen -->
    <button type="button" id="lmrPrevBtn" class="lmr-nav-btn lmr-nav-prev" title="Previous (←)" aria-label="Previous request">
        <i class="bi bi-chevron-left"></i>
    </button>
    <button type="button" id="lmrNextBtn" class="lmr-nav-btn lmr-nav-next" title="Next (→)" aria-label="Next request">
        <i class="bi bi-chevron-right"></i>
    </button>

    <!-- 3 panel: [Status History] [Details] [Recommendations] (patong-patong sa maliit na screen) -->
    <div class="modal-dialog modal-dialog-centered lmr-d-dialog">
        <div class="lmr-d-layout">
            <!-- KALIWA: Status History (hiwalay na panel sa tabi ng Details) -->
            <!-- Nakatago kapag walang laman (pero laging kita ang button sa header); puwedeng i-minimize (lmr_recs.js: lmrSidePanel) -->
            <aside class="lmr-side lmr-side-history" id="lmrDHistPanel" aria-label="Status history" data-keep-button="1">
                <div class="lmr-side-head">
                    <i class="bi bi-clock-history me-2"></i>Status History <span class="lmr-side-count" id="lmrDHistCount"></span>
                    <button type="button" class="lmr-side-min ms-auto" data-lmr-side-toggle title="Hide" aria-label="Hide status history" aria-expanded="true">
                        <i class="bi bi-dash-lg"></i>
                    </button>
                </div>
                <div class="lmr-side-body">
                    <ul class="lmr-timeline" id="lmrDHistory"></ul>
                </div>
            </aside>

            <div class="modal-content border-0 shadow-lg lmr-d-main">
            <div class="modal-header lmr-modal-head">
                <div class="min-w-0">
                    <h5 class="modal-title mb-0 text-truncate" id="lmrDetailsTitle">—</h5>
                    <div class="small text-white-50 text-truncate" id="lmrDSub">—</div>
                </div>
                <span id="lmrNavCounter" class="lmr-nav-counter ms-auto me-3"></span>
                <!-- Kanang-itaas: ipakita / itago ang Status History at Recommendations (lmr_recs.js) -->
                <div class="lmr-foot-toggles me-2" role="group" aria-label="Side panels">
                    <button type="button" class="lmr-foot-toggle" data-lmr-side-toggle="lmrDHistPanel" title="Status History" aria-label="Status History" aria-pressed="true">
                        <i class="bi bi-clock-history"></i><span class="lmr-foot-count"></span>
                    </button>
                    <button type="button" class="lmr-foot-toggle" data-lmr-side-toggle="lmrDRecPanel" title="Recommendations" aria-label="Recommendations" aria-pressed="true">
                        <i class="bi bi-chat-left-text"></i><span class="lmr-foot-plus d-none" aria-hidden="true">+</span><span class="lmr-foot-count"></span>
                    </button>
                </div>
                <button type="button" class="btn-close btn-close-white m-0" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="modal-body p-4">
                <div class="lmr-d-user mb-4">
                    <div class="lmr-d-avatar"><i class="bi bi-person"></i></div>
                    <div class="min-w-0 flex-grow-1">
                        <div class="fw-semibold" data-f="requestor">—</div>
                        <div class="small text-muted" data-f="department">—</div>
                    </div>
                    <span class="lmr-status" id="lmrDStatus">—</span>
                </div>

                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="detail-card lmr-card p-3 rounded-3 bg-light-subtle h-100">
                            <h6 class="lmr-card-head"><i class="bi bi-box-seam me-2"></i>Item</h6>
                            <div class="lmr-field"><label>Item</label>        <p data-f="item"></p></div>
                            <div class="lmr-field"><label>Item Description</label> <p data-f="description"></p></div>
                            <div class="lmr-field"><label>Quantity</label>    <p data-f="qty"></p></div>
                            <div class="lmr-field"><label>Source</label>      <p data-f="source"></p></div>
                            <div class="lmr-field"><label>Request Type</label> <p data-f="request_type"></p></div>
                            <div class="lmr-field"><label>Date Purchased</label> <p data-f="old_purchased"></p></div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="detail-card lmr-card p-3 rounded-3 bg-light-subtle h-100">
                            <h6 class="lmr-card-head"><i class="bi bi-receipt me-2"></i>Request</h6>
                            <div class="lmr-field"><label>Reference Ticket</label> <p data-f="ticket"></p></div>
                            <div class="lmr-field"><label>Date Created</label>     <p data-f="created"></p></div>
                            <div class="lmr-field"><label>Date Needed</label>      <p data-f="needed"></p></div>
                            <div class="lmr-field"><label>Purchaser</label>        <p data-f="purchaser"></p></div>
                            <div class="lmr-field"><label>Created By</label>       <p data-f="created_by"></p></div>
                        </div>
                    </div>
                    <div class="col-12">
                        <div class="detail-card lmr-card p-3 rounded-3 bg-light-subtle">
                            <h6 class="lmr-card-head"><i class="bi bi-card-text me-2"></i>Remarks</h6>
                            <p class="mb-0" data-f="remarks" style="white-space: pre-wrap;"></p>
                        </div>
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <!-- Kaliwa: mga gawain (icon lang; kumikinang kapag itinapat ang mouse); kanan: Close -->
                <div class="lmr-icon-acts">
                <button type="button" class="lmr-icon-act lmr-act-blue" data-lmr-detail="edit" data-perm="aitlmr.edit" title="Edit" aria-label="Edit"><i class="bi bi-pencil-square"></i></button>
                <button type="button" class="lmr-icon-act lmr-act-amber" data-lmr-detail="status" data-perm="aitlmr.status" title="Change status" aria-label="Change status"><i class="bi bi-arrow-repeat"></i></button>
                <button type="button" class="lmr-icon-act lmr-act-slate" data-lmr-detail="print" data-perm="aitlmr.print" title="Print LMR" aria-label="Print LMR"><i class="bi bi-printer"></i></button>
                <button type="button" class="lmr-icon-act lmr-act-red" data-lmr-detail="delete" data-perm="aitlmr.delete" title="Delete" aria-label="Delete"><i class="bi bi-trash3"></i></button>
                </div>
                <button type="button" class="btn btn-outline-secondary ms-auto" data-bs-dismiss="modal">Close</button>
            </div>
        </div>

            <!-- KANAN: Recommendations (parang comments ng Facebook) -->
            <!-- Nakatago kapag walang laman (admin: buksan sa footer para makapag-post);
                 puwedeng i-minimize (lmr_recs.js: lmrSidePanel) -->
            <aside class="lmr-side lmr-side-recs" id="lmrDRecPanel" aria-label="Recommendations" data-can-post="1">
                <div class="lmr-side-head">
                    <i class="bi bi-chat-left-text me-2"></i>Recommendations <span class="lmr-side-count" id="lmrDRecCount"></span>
                    <button type="button" class="lmr-side-min ms-auto" data-lmr-side-toggle title="Hide" aria-label="Hide recommendations" aria-expanded="true">
                        <i class="bi bi-dash-lg"></i>
                    </button>
                </div>
                <div class="lmr-side-body">
                    <ul class="lmr-fb-list" id="lmrDRecs"></ul>
                </div>
                <!-- Parang comment box ng Facebook: Enter = post, Shift+Enter = bagong linya -->
                <form class="lmr-fb-compose" id="lmrDRecForm" data-no-guard data-perm="aitlmr.recommend" data-perm-mode="form">
                    <div class="lmr-fb-avatar lmr-fb-me" aria-hidden="true"><?= $h(implode('', array_map(static fn($w) => mb_strtoupper(mb_substr($w, 0, 1)), array_slice(preg_split('/\s+/', trim((string) ($_SESSION['fullname'] ?? 'Me'))) ?: ['?'], 0, 2)))) ?></div>
                    <div class="lmr-fb-input">
                        <textarea id="lmrDRecText" name="recommendation" rows="1" maxlength="2000" placeholder="Write a recommendation…" aria-label="Write a recommendation"></textarea>
                        <button type="submit" class="lmr-fb-send" title="Post (Enter)" aria-label="Post recommendation"><i class="bi bi-send-fill"></i></button>
                    </div>
                </form>
            </aside>
        </div>
    </div>
</div>


<!--
  ============================================================================
   CREATE / EDIT LMR POP-UP
  ============================================================================
   ANO ITO : Iisang pop-up para sa Create at Edit ng buong LMR.
               Itaas : LMR No, Requestor (type + suggestion; tugma sa pangalan
                       o department), Department (kusang napupuno),
                       Reference Ticket, Purchaser (type + suggestion; mga
                       taga-Purchasing lang)
               Items : kaliwa = listahan ng items; kanan = form ng napiling
                       item. Edit = lahat ng item ng LMR na iyon.
                       Item = type + suggestion mula sa Assets (puwede ang
                       sariling text). Item Description = suggestion din;
                       napupuno kapag pumili ng Item, at kabaligtaran.
                       Source = "From Assets stock" (babawas sa Assets pagka-
                       save; bawal lumampas sa stock) o "For purchase". Remove ng item na may laman = may
                       confirm pop-up; blangkong item = tanggal agad.
   DATA    : Binubuksan ng lmr_requests.js (openForm). Save -> ?ajax=save_request
             Suggestion: assets/js/itsm_combo.js (window.LMR.users / purchasers)
  ============================================================================
-->
<div class="modal fade" id="lmrFormModal" tabindex="-1" aria-labelledby="lmrFormTitle" aria-hidden="true"
     data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content border-0 shadow-lg" id="lmrForm" autocomplete="off" novalidate>
            <div class="modal-header lmr-modal-head">
                <h5 class="modal-title" id="lmrFormTitle"><i class="bi bi-cart-plus me-2"></i>Create LMR</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="modal-body p-4">
                <input type="hidden" name="mode" value="create">
                <input type="hidden" name="request_id" value="">

                <div class="alert alert-danger lmr-form-errors d-none" data-no-toast role="alert"></div>

                <div class="row g-3">
                    <div class="col-md-3">
                        <label class="form-label" for="lmrNo">LMR No.</label>
                        <input type="text" class="form-control" id="lmrNo" readonly tabindex="-1">
                        <div class="form-text lmr-no-hint">Assigned automatically when saved.</div>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label" for="lmrUser">Requestor <span class="text-danger">*</span></label>
                        <div class="itsm-combo" id="lmrUserCombo">
                            <input type="text" class="form-control" id="lmrUser" autocomplete="off" spellcheck="false"
                                   placeholder="Type a name or department"
                                   role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="lmrUserList">
                            <input type="hidden" name="user_id" value="">
                            <ul class="itsm-combo-list" id="lmrUserList" role="listbox"></ul>
                            <div class="invalid-feedback">Choose the requestor from the suggestions.</div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="lmrDept">Department</label>
                        <input type="text" class="form-control" id="lmrDept" readonly tabindex="-1" placeholder="Filled in from the requestor">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="lmrTicket">Reference Ticket</label>
                        <input type="text" class="form-control" id="lmrTicket" name="ticket_ref" placeholder="e.g. TICKET-00725" maxlength="50">
                    </div>
                    <div class="col-md-5">
                        <label class="form-label" for="lmrPurchaser">Purchaser</label>
                        <div class="itsm-combo" id="lmrPurchaserCombo">
                            <input type="text" class="form-control" id="lmrPurchaser" autocomplete="off" spellcheck="false"
                                   placeholder="Optional — type a Purchasing staff name"
                                   role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="lmrPurchaserList">
                            <input type="hidden" name="purchaser_id" value="">
                            <ul class="itsm-combo-list" id="lmrPurchaserList" role="listbox"></ul>
                            <div class="invalid-feedback">Choose a purchaser from the suggestions, or leave it blank.</div>
                        </div>
                    </div>
                </div>

                <!-- ITEMS: listahan sa kaliwa, form ng napiling item sa kanan -->
                <div class="lmr-items-head mt-4 mb-2">
                    <h6 class="mb-0">Items <span class="badge rounded-pill text-bg-light lmr-items-count">1</span></h6>
                </div>
                <div class="row g-3 lmr-items-layout">
                    <div class="col-md-4">
                        <div class="lmr-item-list" id="lmrItemList" role="tablist" aria-orientation="vertical" aria-label="Items"></div>
                        <button type="button" class="btn btn-outline-primary btn-sm w-100 mt-2 lmr-add-item">
                            <i class="fas fa-plus me-1"></i> Add item
                        </button>
                    </div>
                    <div class="col-md-8">
                        <div id="lmrItems" class="lmr-items"></div>
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary px-4 lmr-save-btn">Save</button>
            </div>
        </form>
    </div>
</div>

<!-- Form ng isang item (kanan) - kinokopya ng lmr_requests.js -->
<template id="lmrItemTemplate">
    <div class="lmr-item" role="tabpanel">
        <input type="hidden" data-field="request_id" value="">
        <div class="lmr-item-head">
            <span class="lmr-item-no">Item #1</span>
            <button type="button" class="btn btn-sm btn-link text-danger lmr-remove-item" aria-label="Remove this item">
                <i class="fas fa-trash me-1"></i>Remove
            </button>
        </div>
        <div class="row g-2">
            <div class="col-md-6">
                <label class="form-label">Item <span class="text-danger">*</span></label>
                <!-- Type + suggestion mula sa Assets; puwede rin ang item na wala pa sa Assets -->
                <div class="itsm-combo lmr-item-combo">
                    <input type="text" class="form-control" data-field="item" maxlength="70" required
                           autocomplete="off" placeholder="Type or choose from Assets"
                           role="combobox" aria-autocomplete="list" aria-expanded="false">
                    <ul class="itsm-combo-list" role="listbox"></ul>
                </div>
                <!-- Stock sa Assets: puwedeng i-issue o kailangang bilhin -->
                <div class="lmr-stock-hint" aria-live="polite"></div>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label">Qty <span class="text-danger">*</span></label>
                <input type="number" class="form-control" data-field="quantity" min="1" max="127" step="1" value="1" required>
                <!-- Mensahe kapag sobra sa stock (lmr_requests.js) -->
                <div class="invalid-feedback lmr-qty-error"></div>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label">UoM <span class="text-danger">*</span></label>
                <input type="text" class="form-control" data-field="uom" maxlength="50" value="pc" required list="lmrUomList">
            </div>
            <!-- Source: kunin sa stock ng Assets (babawas) o bibilhin -->
            <div class="col-12">
                <input type="hidden" data-field="source" value="purchase">
                <div class="lmr-source" role="radiogroup" aria-label="Source">
                    <span class="form-label mb-0 me-1">Source</span>
                    <button type="button" class="lmr-source-btn" data-source="stock" role="radio" aria-checked="false">
                        <i class="bi bi-box-seam me-1"></i>From Assets stock
                    </button>
                    <button type="button" class="lmr-source-btn" data-source="purchase" role="radio" aria-checked="true">
                        <i class="bi bi-cart me-1"></i>For purchase
                    </button>
                </div>
            </div>
            <div class="col-12">
                <label class="form-label">Item Description <span class="text-danger">*</span></label>
                <!-- Type + suggestion mula sa description ng items sa Assets; napupuno kapag pumili ng Item -->
                <div class="itsm-combo lmr-desc-combo">
                    <input type="text" class="form-control" data-field="description" maxlength="150" required
                           autocomplete="off" placeholder="Type or choose a description from Assets"
                           role="combobox" aria-autocomplete="list" aria-expanded="false">
                    <ul class="itsm-combo-list" role="listbox"></ul>
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label">Date Needed <span class="text-danger">*</span></label>
                <input type="date" class="form-control" data-field="date_needed" required>
            </div>
            <div class="col-md-6">
                <label class="form-label">Status</label>
                <select class="form-select" data-field="status">
                    <?php foreach ($statuses as $key => $s): ?>
                        <option value="<?= $h($key) ?>"><?= $h($s['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <!-- Uri ng request + Date Purchased ng dating unit: IT lang; ang petsa ay naka-print
                 sa LMR form. Kusang natutukoy ang dating unit ng requestor (lmr_requests.js) -->
            <div class="col-md-8">
                <span class="form-label d-block">Request Type <span class="text-danger lmr-type-req">*</span></span>
                <div class="d-flex flex-wrap gap-3 pt-1" role="radiogroup" aria-label="Request Type">
                    <?php foreach (request_types() as $key => $text): ?>
                        <div class="form-check mb-0">
                            <input class="form-check-input lmr-type" type="radio" value="<?= $h($key) ?>" required>
                            <label class="form-check-label"><?= $h($text) ?></label>
                        </div>
                    <?php endforeach; ?>
                </div>
                <input type="hidden" data-field="old_item_id" value="0">
            </div>
            <div class="col-md-4">
                <label class="form-label">Date Purchased</label>
                <input type="date" class="form-control" data-field="old_date_purchased" min="1990-01-01" max="<?= date('Y-m-d') ?>">
                <div class="form-text lmr-old-hint"></div>
            </div>
            <div class="col-12">
                <label class="form-label">Remarks</label>
                <textarea class="form-control" data-field="remarks" rows="3"></textarea>
            </div>
        </div>
    </div>
</template>
<datalist id="lmrUomList">
    <option value="pc"><option value="pcs"><option value="set"><option value="unit"><option value="box"><option value="pack"><option value="roll"><option value="meter">
</datalist>


<!--
  ============================================================================
   CHANGE STATUS POP-UP (isa o marami)
  ============================================================================
   DATA : Binubuksan ng lmr_requests.js (openStatus). Save -> ?ajax=update_status_lmr
  ============================================================================
-->
<div class="modal fade" id="lmrStatusModal" tabindex="-1" aria-labelledby="lmrStatusTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content border-0 shadow-lg" id="lmrStatusForm" data-perm="aitlmr.status" data-perm-mode="form">
            <div class="modal-header lmr-modal-head">
                <div class="min-w-0">
                    <h5 class="modal-title mb-0" id="lmrStatusTitle"><i class="bi bi-arrow-repeat me-2"></i>Change status</h5>
                    <div class="small text-white-50 text-truncate lmr-status-subtitle"></div>
                </div>
                <button type="button" class="btn-close btn-close-white m-0 ms-auto" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <label class="form-label">New status <span class="text-danger">*</span></label>
                <div class="lmr-status-options mb-3" role="radiogroup">
                    <?php foreach ($statuses as $key => $s): ?>
                        <label class="lmr-status-option lmr-tone-<?= $h($s['tone']) ?>">
                            <input type="radio" name="status" value="<?= $h($key) ?>" required>
                            <i class="fas <?= $h($s['icon']) ?>"></i>
                            <span><?= $h($s['label']) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <label class="form-label" for="lmrStatusComment">Remarks</label>
                <textarea class="form-control" id="lmrStatusComment" name="comment" rows="3" placeholder="Optional — saved in the request's status history"></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary px-4 lmr-status-save">Update status</button>
            </div>
        </form>
    </div>
</div>

<script>
/* Settings para sa assets/js/lmr_requests.js */
window.LMR = {
    me:           <?= (int) $_SESSION['user_id'] ?>,
    canDeleteAll: <?= ($_SESSION['user_type'] ?? '') === 'admin' ? 'true' : 'false' ?>,
    nextLmr:      <?= json_encode($nextLmr) ?>,
    ticketRef:    <?= json_encode($ticketRef) ?>,
    openCreate:   <?= !empty($_GET['create']) ? 'true' : 'false' ?>,
    openEdit:     <?= (int) ($_GET['edit'] ?? 0) ?>,
    users:        <?= json_encode($users, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>,
    purchasers:   <?= json_encode($purchasers, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>,
    assetItems:   <?= json_encode($assetItems, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>,
    assetDescs:   <?= json_encode($assetDescs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>,
    sigPage:      <?= json_encode(itsm_href('admin', 'signature')) ?>,
    sampleLmr:    <?= json_encode((string) ($rows[0]['lmr_no'] ?? '')) ?>,
    archiveDays:  <?= (int) $laDays ?>
};
</script>
<script src="../assets/js/table_view_mode.js"></script>
<script src="../assets/js/itsm_combo.js"></script>
<script src="../assets/js/lmr_recs.js"></script>
<script src="../assets/js/assets_page.js"></script>
<script src="../assets/js/lmr_requests.js"></script>
<script src="../assets/js/lmr_page.js"></script>
<?php include __DIR__ . '/includes/lmr_approval_modals.php';   // Approve / Sign + Settings (approvers, lugar ng signature) ?>
<script src="../assets/js/lmr_approval.js"></script>
<?php $conn->close(); ?>
