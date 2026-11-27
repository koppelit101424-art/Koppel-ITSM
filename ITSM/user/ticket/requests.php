<?php
/*
 * ============================================================================
 *  IT LMR - END USER (user portal)
 * ============================================================================
 *  ANO ITO : Listahan ng sariling IT LMR, kapareho ng itsura ng admin IT LMR
 *            page (admin/ticket/requests.php) pero pang-end user lang:
 *              [search] [filter ▾] [Compact | Expand] .................. [+ Create LMR]
 *              Status chips na may bilang (All, Pending, Proceed Request, ...)
 *              Click sa row -> Details pop-up na may ‹ › (at ← →):
 *                item, request, remarks, na-issue mula sa Assets,
 *                status history at recommendations (basa lang)
 *              ⋮ ng bawat row: View, Edit (sariling Pending lang),
 *                Print LMR (Proceed Request lang)
 *            Ang Create LMR at Edit ay Bootstrap pop-up (assets/js/user_lmr.js):
 *            listahan ng items sa kaliwa, form ng napiling item sa kanan.
 *            WALANG stock, Source, Purchaser, Change status, Delete at
 *            bulk actions para sa end user.
 *            Itaas (hindi ang table): header, KPI (In progress, Ready to
 *            issue, Needed this week) at PROGRESS TRACKER (Pending -> Proceed
 *            Request -> On Stock -> Closed; Ended). Click = filter.
 *            Galaw: assets/js/user_lmr_page.js ; style: purch_page.css (pp-*).
 *
 *  GAMIT   : ?page=ticket/requests
 *            ?page=ticket/requests&create=1[&ticket_id=725] -> bukas agad ang Create
 *            ?page=ticket/requests&edit=123                -> bukas agad ang Edit
 *
 *  DATA    : request_tb (sariling LMR; lmr_rows()), ticket_tb, item_tb (pangalan lang)
 *            Details -> ?ajax=get_lmr_details (ticket/includes/get_lmr_details.php)
 *            Save    -> ?ajax=save_lmr        (ticket/crud/save_lmr.php)
 *            JS      -> assets/js/user_lmr_table.js (table + Details)
 *                       assets/js/user_lmr.js       (Create / Edit)
 *            Style   -> assets/css/inventory_table.css + assets/css/lmr_table.css
 *
 *  OUTPUT  : HTML ng page.
 * ============================================================================
 */
include 'includes/auth.php';
include 'includes/db.php';
require_once __DIR__ . '/../../admin/ticket/includes/lmr_helpers.php';

// PERMISSIONS (kapag naka-ON ang IT LMR): bawal tingnan -> lock, walang data
require_once __DIR__ . '/../../shared/helpers/permissions.php';
if (!perm_allowed($conn, 'itlmr.view_own')) {
    echo perm_page_lock('itlmr.view_own', 'your IT requests');
    return;
}

$me = (int) $_SESSION['user_id'];
$h  = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

// Para sa pop-up: pangalan at department ng user (siya ang Requestor)
$st = $conn->prepare('SELECT fullname, department FROM user_tb WHERE user_id = ?');
$st->bind_param('i', $me);
$st->execute();
$meRow = lmr_utf8($st->get_result()->fetch_assoc() ?: ['fullname' => '', 'department' => '']);

// Silip sa susunod na LMR No (ang totoo ay ginagawa pagka-save)
$res = $conn->query("SELECT MAX(CAST(SUBSTRING(lmr_no, 4) AS UNSIGNED)) AS max_id FROM request_tb WHERE lmr_no LIKE 'IT-%'");
$nextLmr = 'IT-' . str_pad((string) ((int) ($res->fetch_assoc()['max_id'] ?? 0) + 1), 6, '0', STR_PAD_LEFT);

// Suggestion ng Item: pangalan at type lang - WALANG stock para sa end user
$assetItems = array_map(static fn($a) => ['id' => $a['id'], 'name' => $a['name'], 'dept' => $a['dept']],
                        lmr_asset_stock($conn)['items']);

// Galing sa ticket ("Create LMR" ng isang ticket): ticket number
$ticketRef = '';
if (!empty($_GET['ticket_id'])) {
    $st = $conn->prepare('SELECT ticket_number FROM ticket_tb WHERE ticket_id = ?');
    $tid = (int) $_GET['ticket_id'];
    $st->bind_param('i', $tid);
    $st->execute();
    $ticketRef = (string) ($st->get_result()->fetch_assoc()['ticket_number'] ?? '');
}

// Sariling LMR (siya ang requestor)
$st = $conn->prepare('SELECT request_id FROM request_tb WHERE user_id = ?');
$st->bind_param('i', $me);
$st->execute();
$ids  = array_map(static fn($r) => (int) $r[0], $st->get_result()->fetch_all());
$rows = $ids ? lmr_rows($conn, $ids) : [];

$statuses = lmr_statuses();
$counts   = array_fill_keys(array_keys($statuses), 0);
foreach ($rows as $r) {
    $k = lmr_status_key($r['status']);
    if (isset($counts[$k])) $counts[$k]++;
}

/*
 * ----------------------------------------------------------------------------
 *  $ulmrRow()  -> <tr> ng isang LMR item (end user)
 * ----------------------------------------------------------------------------
 *  DATA   : isang row mula sa lmr_rows()
 *  OUTPUT : <tr> na may data-ulmr (JSON) para sa Details, Edit, Print at CSV.
 *           Ayos ng column (tugma sa COLUMNS ng user_lmr_table.js):
 *             LMR, Item (+desc), Department X, Ticket X, Description X,
 *             Qty, UoM X, Created, Status, Needed, Remarks X, [⋮]
 *           (X = Expand lang)
 * ----------------------------------------------------------------------------
 */
$ulmrRow = static function (array $row) use ($h, $me, $statuses): string {
    $row   = lmr_utf8($row);
    $id    = (int) $row['request_id'];
    $key   = lmr_status_key($row['status']);
    $tone  = $statuses[$key]['tone'] ?? lmr_legacy_tone($key);
    $label = lmr_status_label($row['status']);
    $iso   = static fn($d) => ($d && strpos($d, '0000') !== 0) ? date('Y-m-d', strtotime($d)) : '';
    $mine  = (int) $row['created_by'] === $me;          // ikaw ang gumawa (tugma sa save_lmr.php)

    $data = [
        'id'           => $id,
        'lmr_no'       => (string) $row['lmr_no'],
        'requestor'    => (string) $row['requestor'],
        'department'   => (string) $row['request_department'],
        'ticket_id'    => (int) $row['ticket_id'],
        'ticket'       => (string) ($row['t_number'] ?? ''),
        'item'         => (string) $row['item'],
        'description'  => (string) $row['description'],
        'quantity'     => (int) $row['quantity'],
        'uom'          => (string) $row['UoM'],
        'date_needed'  => $iso($row['date_needed']),
        'needed'       => lmr_date($row['date_needed']),
        'created'      => lmr_date($row['date_created']),
        'created_iso'  => $iso($row['date_created']),
        'remarks'      => (string) $row['remarks'],
        'status'       => $key,
        'status_label' => $label,
        'issued_qty'   => (int) ($row['issued_qty'] ?? 0),
        'mine'         => $mine,
        'can_edit'     => $mine && $key === 'pending',
        'can_print'    => $key === 'proceed request',
    ];
    $json = $h(json_encode($data, JSON_UNESCAPED_UNICODE));

    $dash    = '<span class="text-muted">—</span>';
    $desc    = $h($row['description']);
    $remarks = trim((string) $row['remarks']);
    $ticket  = $row['t_number']
        ? '<a href="?page=ticket/view&ticket_id=' . (int) $row['ticket_id'] . '" class="lmr-ticket-link">' . $h($row['t_number']) . '</a>'
        : $dash;

    $menu = '<li><a class="dropdown-item" href="#" data-ulmr-action="view"><i class="fas fa-eye me-2 text-secondary"></i>View</a></li>'
          . ($data['can_edit'] ? '<li><a class="dropdown-item" data-perm="itlmr.edit_own" href="#" data-ulmr-action="edit"><i class="fas fa-pen me-2 text-primary"></i>Edit</a></li>' : '')
          . ($data['can_print'] ? '<li><a class="dropdown-item" data-perm="itlmr.print" href="#" data-ulmr-action="print"><i class="fas fa-print me-2 text-secondary"></i>Print LMR</a></li>' : '');

    return '<tr data-request-id="' . $id . '" data-lmr-no="' . $h($row['lmr_no']) . '" data-status="' . $h($key) . '" data-ulmr="' . $json . '">'
        . '<td data-order="' . $id . '"><span class="lmr-no">' . $h($row['lmr_no']) . '</span></td>'
        . '<td><span class="fw-medium">' . $h($row['item']) . '</span>' . ($desc !== '' ? '<div class="lmr-sub lmr-desc" title="' . $desc . '">' . $desc . '</div>' : '') . '</td>'
        . '<td class="inv-xcol">' . ($row['request_department'] !== '' ? $h($row['request_department']) : $dash) . '</td>'
        . '<td class="inv-xcol" data-order="' . (int) $row['ticket_id'] . '">' . $ticket . '</td>'
        . '<td class="inv-xcol"><span class="lmr-desc" title="' . $desc . '">' . $desc . '</span></td>'
        . '<td class="text-end" data-order="' . (int) $row['quantity'] . '">' . (int) $row['quantity'] . '<span class="lmr-uom-inline"> ' . $h($row['UoM']) . '</span></td>'
        . '<td class="inv-xcol">' . $h($row['UoM']) . '</td>'
        . '<td data-order="' . $data['created_iso'] . '">' . $data['created'] . '</td>'
        . '<td data-order="' . $h($label) . '"><span class="lmr-status lmr-tone-' . $tone . '">' . $h($label) . '</span></td>'
        . '<td data-order="' . $data['date_needed'] . '">' . $data['needed'] . '</td>'
        . '<td class="inv-xcol">' . ($remarks !== '' ? '<span class="lmr-desc" title="' . $h($remarks) . '">' . $h($remarks) . '</span>' : $dash) . '</td>'
        . '<td class="lmr-actions-cell">'
        .   '<div class="dropdown">'
        .     '<button type="button" class="lmr-act-btn" data-bs-toggle="dropdown" data-bs-popper-config=\'{"strategy":"fixed"}\' aria-expanded="false" aria-label="Actions for ' . $h($row['lmr_no']) . '" title="Actions"><i class="bi bi-three-dots-vertical"></i></button>'
        .     '<ul class="dropdown-menu dropdown-menu-end shadow-sm">' . $menu . '</ul>'
        .   '</div>'
        . '</td>'
        . '</tr>';
};
?>
<link rel="stylesheet" href="../assets/css/inventory_table.css">
<link rel="stylesheet" href="../assets/css/lmr_table.css">
<link rel="stylesheet" href="../assets/css/assets_page.css">
<link rel="stylesheet" href="../assets/css/purch_page.css">
<style>
/* Filter ▾: hindi naiipit. Ang search / filter / toolbar ng DataTables ay nasa
   labas ng scroll; ang table lang (.dt-row) ang may pahalang na scroll.
   Laging pababa bumubukas ang filter (data-bs-display="static"). */
.lmr-table-wrap .dt-row > div { overflow-x: auto; }
#lmrFilterDropdown .inv-filter-menu { top: 100%; left: 0; margin-top: .25rem; z-index: 1060; }
</style>

<!-- ===== FILTER (dropdown; inililipat ng JS sa tabi ng search; sa browser lang, walang reload) ===== -->
<div class="dropdown d-inline-block" id="lmrFilterDropdown">
    <button type="button" class="inv-icon-btn position-relative" id="lmrFilterBtn"
            data-bs-toggle="dropdown" data-bs-auto-close="outside" data-bs-display="static" aria-expanded="false"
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
            <div class="col-12">
                <label class="form-label" for="lmrFTicket">Reference Ticket</label>
                <select id="lmrFTicket" name="ticket" class="form-select">
                    <option value="">Any</option>
                    <option value="with">With ticket</option>
                    <option value="without">Without ticket</option>
                </select>
            </div>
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

<!--
  ============================================================================
   HEADER + KPI + PROGRESS TRACKER (hindi ang table)
  ============================================================================
   ANO ITO : Nasaan na ang mga request ko? Bilang ng item bawat yugto.
             Galing sa mga row ng table (user_lmr_page.js), kaya sumusunod
             sa bawat save. Simple, navy at gray (kapareho ng Purchasing LMR).
  ============================================================================
-->
<?php $ulSteps = ['pending' => ['fa-inbox', 'Waiting for IT review'], 'proceed request' => ['fa-gears', 'Being processed'],
                  'on stock' => ['fa-box-open', 'Ready to issue'], 'closed' => ['fa-flag-checkered', 'Done']]; ?>
<div class="ap-head">
    <span class="ap-head-icon"><i class="fa-solid fa-cart-flatbed"></i></span>
    <div class="min-w-0">
        <h4 class="ap-title">My IT requests</h4>
        <div class="ap-sub"><span data-ul="lmrs"><?= count(array_unique(array_map(static fn($r) => (string) $r['lmr_no'], $rows))) ?></span> requests · <span data-ul="items"><?= count($rows) ?></span> items. See where each request is; click a step to filter.</div>
    </div>
</div>

<div class="pp-kpis" role="group" aria-label="Quick filters">
    <button type="button" class="pp-kpi" data-ul-focus="active"><span class="pp-kpi-ico"><i class="fa-solid fa-spinner"></i></span><span><b data-ul-n="active">—</b><small>In progress</small></span></button>
    <button type="button" class="pp-kpi" data-ul-focus="ready"><span class="pp-kpi-ico"><i class="fa-solid fa-box-open"></i></span><span><b data-ul-n="ready">—</b><small>Ready to issue</small></span></button>
    <button type="button" class="pp-kpi pp-t-amber" data-ul-focus="soon"><span class="pp-kpi-ico"><i class="fa-solid fa-calendar-week"></i></span><span><b data-ul-n="soon">—</b><small>Needed within 7 days</small></span></button>
</div>

<section class="pp-card">
    <div class="pp-phase">
        <div class="pp-phase-head"><span class="pp-phase-no"><i class="fa-solid fa-route" style="font-size:.6rem"></i></span>Request progress <small>status of each item</small></div>
        <ol class="pp-track" style="--n: <?= count($ulSteps) ?>">
            <?php foreach ($ulSteps as $k => [$icon, $hint]): ?>
            <li><button type="button" class="pp-step" data-ul-status="<?= $h($k) ?>" title="<?= $h($statuses[$k]['label']) ?>">
                <span class="pp-dot"><i class="fa-solid <?= $icon ?>"></i></span>
                <b class="pp-step-n" data-ul-count="<?= $h($k) ?>"><?= (int) ($counts[$k] ?? 0) ?></b>
                <span class="pp-step-lbl"><?= $h($statuses[$k]['label']) ?></span>
                <span class="pp-step-hint"><?= $h($hint) ?></span>
            </button></li>
            <?php endforeach; ?>
        </ol>
    </div>
    <div class="pp-ended">
        <span class="pp-ended-lbl">Ended</span>
        <?php foreach (['rejected' => 'fa-circle-xmark', 'canceled' => 'fa-ban'] as $k => $icon): ?>
        <button type="button" class="pp-end" data-ul-status="<?= $h($k) ?>"><i class="fa-solid <?= $icon ?>"></i><?= $h($statuses[$k]['label']) ?><b data-ul-count="<?= $h($k) ?>"><?= (int) ($counts[$k] ?? 0) ?></b></button>
        <?php endforeach; ?>
        <span id="ulLegacy"></span>
        <button type="button" class="pp-end pp-all" data-ul-status=""><i class="fa-solid fa-layer-group"></i>All items<b data-ul-count=""><?= count($rows) ?></b></button>
    </div>
</section>

<!-- ===== IT LMR TABLE ===== -->
<div class="card ap-card mb-4" data-table="requestsTable">
    <div class="card-header d-none">

        <!-- Inililipat ng JS sa kanan ng search bar -->
        <div id="lmrToolbarButtons" class="d-flex flex-wrap gap-2 justify-content-end">
            <button type="button" class="btn btn-sm btn-primary" data-ulmr="create" data-perm="itlmr.create">
                <i class="fas fa-plus me-1"></i> Create LMR
            </button>
        </div>
    </div>

    <div class="card-body">
        <?php include __DIR__ . '/../../admin/inventory/includes/table_skeleton.php';   // skeleton habang nag-iinit ang table ?>
        <div class="pp-focus d-none" id="ulFocus">
            <span>Showing</span>
            <button type="button" class="pp-focus-chip" id="ulFocusChip" title="Show all again"><b></b><i class="fa-solid fa-xmark"></i></button>
        </div>

        <!--
          FILTER NG STATUS (nakatago): ang Progress tracker sa itaas na ang
          pinipindot; "switch" pa rin ito ng status filter ng user_lmr_table.js.
        -->
        <div class="lmr-filters d-none" role="group" aria-label="Filter by status" aria-hidden="true">
            <button type="button" class="lmr-filter active" data-status="">All <span class="lmr-count"><?= count($rows) ?></span></button>
            <?php foreach ($statuses as $key => $s): ?>
                <button type="button" class="lmr-filter" data-status="<?= $h($key) ?>">
                    <?= $h($s['label']) ?> <span class="lmr-count"><?= $counts[$key] ?></span>
                </button>
            <?php endforeach; ?>
        </div>

        <div class="lmr-table-wrap ap-table-wrap"><!-- walang .table-responsive dito: ang table lang ang may scroll (CSS sa itaas) -->
            <table id="requestsTable" class="table inv-table lmr-table align-middle" data-view="compact">
                <thead>
                    <tr>
                        <th>LMR</th>
                        <th>Item</th>
                        <th class="inv-xcol">Department</th>
                        <th class="inv-xcol">Ticket</th>
                        <th class="inv-xcol">Description</th>
                        <th>Qty</th>
                        <th class="inv-xcol">UoM</th>
                        <th>Created</th>
                        <th>Status</th>
                        <th>Needed</th>
                        <th class="inv-xcol">Remarks</th>
                        <th class="lmr-actions-cell"><span class="visually-hidden">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row) echo $ulmrRow($row); ?>
                </tbody>
            </table>
        </div>
    </div>
</div>


<!--
  ============================================================================
   LMR DETAILS POP-UP (click sa row) - basa lang
  ============================================================================
   ANO ITO : Detalye ng sariling LMR item, kapareho ng Details ng admin:
             may ‹ › (at ← →) para sa naunang / susunod na row.
   DATA    : data-ulmr ng row + ?ajax=get_lmr_details (history,
             recommendations, na-issue). Binubuksan ng user_lmr_table.js.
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
                            <div class="lmr-field"><label>Item</label>             <p data-f="item"></p></div>
                            <div class="lmr-field"><label>Item Description</label> <p data-f="description"></p></div>
                            <div class="lmr-field"><label>Quantity</label>         <p data-f="qty"></p></div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="detail-card lmr-card p-3 rounded-3 bg-light-subtle h-100">
                            <h6 class="lmr-card-head"><i class="bi bi-receipt me-2"></i>Request</h6>
                            <div class="lmr-field"><label>Reference Ticket</label> <p data-f="ticket"></p></div>
                            <div class="lmr-field"><label>Date Created</label>     <p data-f="created"></p></div>
                            <div class="lmr-field"><label>Date Needed</label>      <p data-f="needed"></p></div>
                            <div class="lmr-field"><label>Created By</label>       <p data-f="created_by"></p></div>
                        </div>
                    </div>
                    <div class="col-12">
                        <div class="detail-card lmr-card p-3 rounded-3 bg-light-subtle">
                            <h6 class="lmr-card-head"><i class="bi bi-card-text me-2"></i>Remarks</h6>
                            <p class="mb-0" data-f="remarks" style="white-space: pre-wrap;"></p>
                        </div>
                    </div>
                    <div class="col-12">
                        <div class="detail-card lmr-card p-3 rounded-3 bg-light-subtle">
                            <h6 class="lmr-card-head"><i class="bi bi-box-arrow-up-right me-2"></i>Issued to you</h6>
                            <ul class="lmr-issue-list" id="lmrDIssued"></ul>
                        </div>
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <!-- Kaliwa: mga gawain (icon lang; kumikinang kapag itinapat ang mouse); kanan: Close -->
                <div class="lmr-icon-acts">
                <button type="button" class="lmr-icon-act lmr-act-blue" data-ulmr-detail="edit" data-perm="itlmr.edit_own" title="Edit" aria-label="Edit"><i class="bi bi-pencil-square"></i></button>
                <button type="button" class="lmr-icon-act lmr-act-slate" data-ulmr-detail="print" data-perm="itlmr.print" title="Print LMR" aria-label="Print LMR"><i class="bi bi-printer"></i></button>
                </div>
                <button type="button" class="btn btn-outline-secondary ms-auto" data-bs-dismiss="modal">Close</button>
            </div>
        </div>

            <!-- KANAN: Recommendations (parang comments ng Facebook) -->
            <!-- Nakatago kapag walang laman (admin: buksan sa footer para makapag-post);
                 puwedeng i-minimize (lmr_recs.js: lmrSidePanel) -->
            <aside class="lmr-side lmr-side-recs" id="lmrDRecPanel" aria-label="Recommendations">
                <div class="lmr-side-head">
                    <i class="bi bi-chat-left-text me-2"></i>Recommendations <span class="lmr-side-count" id="lmrDRecCount"></span>
                    <button type="button" class="lmr-side-min ms-auto" data-lmr-side-toggle title="Hide" aria-label="Hide recommendations" aria-expanded="true">
                        <i class="bi bi-dash-lg"></i>
                    </button>
                </div>
                <div class="lmr-side-body">
                    <ul class="lmr-fb-list" id="lmrDRecs"></ul>
                </div>
            </aside>
        </div>
    </div>
</div>


<!--
  ============================================================================
   CREATE / EDIT LMR POP-UP (end user)
  ============================================================================
   ANO ITO : Iisang pop-up para sa Create at Edit ng sariling LMR.
               Itaas : LMR No (auto), Requestor at Department (ikaw),
                       Reference Ticket (optional)
               Items : kaliwa = listahan; kanan = form ng napiling item.
                       Walang stock / Source / Status para sa end user.
   DATA    : assets/js/user_lmr.js ; Save -> ?ajax=save_lmr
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
                    <div class="col-md-3">
                        <label class="form-label" for="lmrReq">Requestor</label>
                        <input type="text" class="form-control" id="lmrReq" readonly tabindex="-1" value="<?= $h($meRow['fullname']) ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="lmrDept">Department</label>
                        <input type="text" class="form-control" id="lmrDept" readonly tabindex="-1" value="<?= $h($meRow['department']) ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="lmrTicket">Reference Ticket</label>
                        <input type="text" class="form-control" id="lmrTicket" name="ticket_ref" placeholder="e.g. TICKET-00725" maxlength="50">
                    </div>
                </div>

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
                <button type="submit" class="btn btn-primary px-4 lmr-save-btn">Submit LMR</button>
            </div>
        </form>
    </div>
</div>

<!-- Form ng isang item (kanan) - kinokopya ng user_lmr.js -->
<template id="lmrItemTemplate">
    <div class="lmr-item" role="tabpanel">
        <input type="hidden" data-field="request_id" value="">
        <div class="lmr-item-head">
            <span class="lmr-item-no">Item #1</span>
            <span class="lmr-item-lock text-muted small d-none"><i class="bi bi-lock me-1"></i>Already processed — cannot be changed</span>
            <button type="button" class="btn btn-sm btn-link text-danger lmr-remove-item" aria-label="Remove this item">
                <i class="fas fa-trash me-1"></i>Remove
            </button>
        </div>
        <div class="row g-2">
            <div class="col-md-6">
                <label class="form-label">Item <span class="text-danger">*</span></label>
                <!-- Type + suggestion (pangalan lang mula sa Assets) -->
                <div class="itsm-combo lmr-item-combo">
                    <input type="text" class="form-control" data-field="item" maxlength="70" required
                           autocomplete="off" placeholder="Type the item you need"
                           role="combobox" aria-autocomplete="list" aria-expanded="false">
                    <ul class="itsm-combo-list" role="listbox"></ul>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label">Qty <span class="text-danger">*</span></label>
                <input type="number" class="form-control" data-field="quantity" min="1" max="127" step="1" value="1" required>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label">UoM <span class="text-danger">*</span></label>
                <input type="text" class="form-control" data-field="uom" maxlength="50" value="pc" required list="lmrUomList">
            </div>
            <div class="col-12">
                <label class="form-label">Item Description <span class="text-danger">*</span></label>
                <input type="text" class="form-control" data-field="description" maxlength="150" required
                       placeholder="Brand, model, size, color, or what it is for">
            </div>
            <div class="col-md-6">
                <label class="form-label">Date Needed <span class="text-danger">*</span></label>
                <input type="date" class="form-control" data-field="date_needed" required>
            </div>
            <div class="col-md-6">
                <label class="form-label">Status</label>
                <input type="text" class="form-control lmr-item-status" readonly tabindex="-1" value="Pending">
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

<script>
/* Settings para sa assets/js/user_lmr.js (walang stock para sa end user) */
window.ULMR = {
    nextLmr:    <?= json_encode($nextLmr) ?>,
    ticketRef:  <?= json_encode($ticketRef) ?>,
    openCreate: <?= !empty($_GET['create']) ? 'true' : 'false' ?>,
    openEdit:   <?= (int) ($_GET['edit'] ?? 0) ?>,
    assetItems: <?= json_encode(lmr_utf8($assetItems), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>
};
</script>
<script src="../assets/js/table_view_mode.js"></script>
<script src="../assets/js/itsm_combo.js"></script>
<script src="../assets/js/user_lmr.js"></script>
<script src="../assets/js/lmr_recs.js"></script>
<script src="../assets/js/assets_page.js"></script>
<script src="../assets/js/user_lmr_table.js"></script>
<script src="../assets/js/user_lmr_page.js"></script>
<?php $conn->close(); ?>
