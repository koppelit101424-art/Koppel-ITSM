<?php
/*
 * ============================================================================
 *  PURCHASING LMR - LISTAHAN NG REQUESTS (shared: user + admin)
 * ============================================================================
 *  ANO ITO : Ang buong "Purchasing LMR" page, kapareho ng itsura ng IT LMR:
 *              [search] [filter ▾] [⤢ Compact | Expand] ...... [CSV] [+ Create LMR]
 *              + Create LMR -> pop-up (assets/js/purch_lmr_create.js)
 *              Status chips na may bilang (All, Not Final PO, Pending, ...)
 *              Click sa row -> Details pop-up na may ‹ › (at ← →):
 *                detalye ng request; Purchasing: Update Request (purchaser,
 *                category, urgency, status, order status, PO, comment)
 *              ⋮ ng bawat row: View, Open full page, Edit, Print LMR
 *              Purchasing: ⚙ Settings -> format ng LMR number at mga
 *                abbreviation (shared/purchasing/lmr_settings.php)
 *              Purchasing: checkbox -> bulk bar sa ibaba (Update selected,
 *                Export selected, ...) -> Bulk Update pop-up
 *            Walang reload: pagka-save, kinukuha ang bagong row sa server
 *            (ticket/includes/purch_rows.php) at pinapalitan sa table.
 *            Iisang file na ito para sa user at admin portal.
 *            Itaas (hindi ang table): header, KPI (In progress, Urgent, Overdue,
 *            Assigned to me) at PROCUREMENT TRACKER: Sourcing (status) at
 *            Order & payment (order status); click = filter. Galaw:
 *            assets/js/purch_page.js ; skeleton habang nag-iinit ang table.
 *
 *  GAMIT   : Hindi direktang binubuksan. Tinatawag ng placeholder:
 *              user/ticket/purch_lmr.php    (?page=ticket/purch_lmr)
 *              admin/ticket/purch_lmr.php   (?page=ticket/purch_lmr)
 *
 *  DATA    : purch_request_tb, user_tb, request_category_tb
 *            Rows / patakaran : shared/purchasing/purch_table.php
 *            Save (isa)       : ticket/includes/assign_request.php
 *            Save (marami)    : ticket/includes/bulk_update_requests.php
 *            JS / Style       : assets/js/purch_lmr.js,
 *                               assets/css/inventory_table.css + lmr_table.css
 *
 *  OUTPUT  : HTML ng page. Ano ang nakikita:
 *              admin portal        -> lahat ng request, lahat ng company
 *              Purchasing (user)   -> request ng mga company sa parehong grupo
 *              ibang department    -> request lang ng sariling department
 * ============================================================================
 */

// Bawal buksan nang direkta: dapat dumaan sa placeholder ng user/ o admin/
// (sila ang nagpapatakbo ng login check at database connection).
if (!defined('ITSM_PORTAL') || !isset($conn)) {
    http_response_code(403);
    exit('Forbidden.');
}

require_once __DIR__ . '/purch_table.php';
require_once __DIR__ . '/purch_approval.php';
// Naka-ON ang approval: ang pirma (Approve) ang nagpapalit ng Pending -> LMR Approved, kaya wala sila sa dropdown
$paStatusOpts = pa_active($conn) ? array_values(array_diff(purch_selectable_statuses(), pa_signed_statuses())) : purch_selectable_statuses();

$viewer = purch_viewer($conn);

// PERMISSIONS: walang permission na makakita (naka-ON ang Purchasing LMR) -> lock, walang data
if (($viewer['scope'] ?? '') === 'none') {
    echo perm_page_lock(purch_pkey('purch.view_own'), 'purchase requests');
    return;
}
// Settings: Purchasing (dati) o may "Manage settings" kapag naka-ON
$showSettings = $viewer['is_purchasing'] || (!empty($viewer['enforced']) && $viewer['can_settings']);

$rows   = purch_fetch_rows($conn, $viewer);        // mga item
$groups = purch_group_rows($rows);                 // isang row bawat LMR
$h      = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

// Bilang bawat status (status chips): ilang LMR ang may item na ganitong status
$statusKeys = purch_statuses();
$counts     = array_fill_keys($statusKeys, 0);
$notFinal   = 0;
foreach ($groups as $items) {
    $st = array_unique(array_map(static fn($r) => strtolower(trim((string) $r['status'])), $items));
    foreach ($st as $k) {
        if (isset($counts[$k])) $counts[$k]++;
    }
    if (array_diff($st, ['final po approved'])) $notFinal++;
}

// Pagpipilian sa filter at sa mga pop-up
$categories = $conn->query('SELECT category_id, category_name FROM request_category_tb ORDER BY category_name ASC')->fetch_all(MYSQLI_ASSOC);
$departments = array_column($conn->query("SELECT DISTINCT department FROM purch_request_tb
                                          WHERE department IS NOT NULL AND TRIM(department) != '' ORDER BY department ASC")->fetch_all(MYSQLI_ASSOC), 'department');
$companies = array_column($conn->query("SELECT DISTINCT company FROM user_tb
                                        WHERE company IS NOT NULL AND TRIM(company) != '' ORDER BY company ASC")->fetch_all(MYSQLI_ASSOC), 'company');
$purchasers = $viewer['is_purchasing']
    ? $conn->query("SELECT user_id, fullname, company FROM user_tb
                    WHERE " . purch_staff_sql() . " AND is_active = 1 ORDER BY company ASC, fullname ASC")->fetch_all(MYSQLI_ASSOC)
    : [];

// <option> ng mga purchaser, nakagrupo ayon sa company (<optgroup>), para
// pangalan lang ang nasa option at hindi naiipit ang text sa dropdown
$purchaserOptions = (static function (array $list) use ($h): string {
    $groups = [];
    foreach ($list as $p) {
        $groups[trim((string) $p['company']) ?: 'Other'][] = $p;
    }
    $html = '';
    foreach ($groups as $company => $people) {
        $html .= '<optgroup label="' . $h($company) . '">';
        foreach ($people as $p) {
            $html .= '<option value="' . (int) $p['user_id'] . '">' . $h(trim((string) $p['fullname'])) . '</option>';
        }
        $html .= '</optgroup>';
    }
    return $html;
})($purchasers);

/*
 * REQUEST VIEW: bawat purchaser (filter ▾). Purchasing staff + sinumang may
 * nakatalagang item sa listahan (kahit inactive o lumipat na ng department).
 * OUTPUT : $viewPeople = [ company => [user_id => pangalan] ]
 */
$viewPeople = [];
$meStaff = false;                                   // purchaser ba ang user (para sa "Assigned to Me" agad)
if ($viewer['has_tools']) {
    $seenIds = array_filter(array_unique(array_map(static fn($r) => (int) $r['purchaser_id'], $rows)), static fn($i) => $i > 1);
    $res = $conn->query('SELECT user_id, fullname, company FROM user_tb WHERE ((' . purch_staff_sql() . ') AND is_active = 1)'
                      . ($seenIds ? ' OR user_id IN (' . implode(',', $seenIds) . ')' : '') . ' ORDER BY company, fullname');   // mga int lang
    foreach ($res ? purch_utf8($res->fetch_all(MYSQLI_ASSOC)) : [] as $p) {
        if ((int) $p['user_id'] === (int) $viewer['user_id']) $meStaff = true;
        else $viewPeople[trim((string) $p['company']) ?: 'Other'][(int) $p['user_id']] = trim((string) $p['fullname']);
    }
}
?>
<link rel="stylesheet" href="../assets/css/inventory_table.css">
<link rel="stylesheet" href="../assets/css/lmr_table.css">
<link rel="stylesheet" href="../assets/css/assets_page.css">
<link rel="stylesheet" href="../assets/css/purch_page.css">
<link rel="stylesheet" href="../assets/css/lmr_approval.css">   <!-- Approve pop-up (kapareho ng IT LMR) -->
<link rel="stylesheet" href="../assets/css/purch_approval.css">
<link rel="stylesheet" href="../assets/css/lmr_form_viewer.css">   <!-- live na LMR form (galing sa IT LMR) -->

<?php
/*
 * ============================================================================
 *  HEADER + KPI + PROCUREMENT TRACKER (hindi ang table)
 * ============================================================================
 *  ANO ITO : Bilang ng LMR (hindi item) sa bawat yugto ng pagbili:
 *              Sourcing       -> status: Pending ... Final PO Approved
 *              Order & payment -> order status: Order Acknowledged ... Payment Issued
 *              Ended          -> Rejected, Closed
 *            Ang bilang ay galing sa mga row ng table (purch_page.js), kaya
 *            sumusunod sa bawat save at sa filter ▾ (hal. company).
 * ============================================================================
 */
$ppSourcing = ['pending' => 'fa-inbox', 'lmr approved' => 'fa-thumbs-up', 'checking requirements' => 'fa-list-check', 'canvassing' => 'fa-magnifying-glass-dollar',
               'negotiation' => 'fa-handshake', 'draft po under discussion' => 'fa-file-pen', 'draft po approved' => 'fa-file-circle-check',
               'final po approved' => 'fa-stamp'];
$ppOrder    = ['order acknowledged' => 'fa-clipboard-check', 'goods received' => 'fa-truck-ramp-box',
               'payment processing' => 'fa-money-bill-transfer', 'payment issued' => 'fa-circle-dollar-to-slot'];
?>
<!-- ===== LISTAHAN (itinatago habang bukas ang isang LMR) ===== -->
<div id="purchListView">
<div class="ap-head">
    <span class="ap-head-icon"><i class="fa-solid fa-cart-shopping"></i></span>
    <div class="min-w-0">
        <h4 class="ap-title">Purchasing LMR</h4>
        <div class="ap-sub"><span data-pp="lmrs"><?= count($groups) ?></span> requests · <span data-pp="items"><?= count($rows) ?></span> items. Follow each request from sourcing to payment; click a step to filter.</div>
    </div>
</div>

<!-- KPI -->
<div class="pp-kpis" role="group" aria-label="Quick filters">
    <button type="button" class="pp-kpi pp-t-green" data-pp-focus="open" title="LMR Approved to Draft PO Approved"><span class="pp-kpi-ico"><i class="fa-solid fa-folder-open"></i></span><span><b data-pp-n="open">—</b><small>Open (LMR Approved to Draft PO)</small></span></button>
    <button type="button" class="pp-kpi pp-t-blue" data-pp-focus="active"><span class="pp-kpi-ico"><i class="fa-solid fa-spinner"></i></span><span><b data-pp-n="active">—</b><small>In progress</small></span></button>
    <button type="button" class="pp-kpi pp-t-red" data-pp-focus="urgent"><span class="pp-kpi-ico"><i class="fa-solid fa-bolt"></i></span><span><b data-pp-n="urgent">—</b><small>Urgent, in progress</small></span></button>
    <button type="button" class="pp-kpi pp-t-amber" data-pp-focus="overdue"><span class="pp-kpi-ico"><i class="fa-solid fa-calendar-xmark"></i></span><span><b data-pp-n="overdue">—</b><small>Past needed date</small></span></button>
    <?php if ($viewer['is_purchasing']): ?>
    <button type="button" class="pp-kpi pp-t-navy" data-pp-focus="mine"><span class="pp-kpi-ico"><i class="fa-solid fa-user-check"></i></span><span><b data-pp-n="mine">—</b><small>Assigned to me</small></span></button>
    <?php endif; ?>
</div>

<!-- PROCUREMENT TRACKER: naka-collapse sa simula (purch_page.js); kita pa rin ang naka-filter na status -->
<section class="pp-card is-collapsed" id="ppCard">
    <button type="button" class="pp-toggle" id="ppToggle" aria-expanded="false" aria-controls="ppBody">
        <i class="fa-solid fa-chevron-right pp-chev" aria-hidden="true"></i>
        <span class="pp-toggle-title">Status tracker</span>
        <span class="pp-now" id="ppNow">All requests</span>
        <span class="pp-toggle-act" id="ppToggleAct">Show</span>
    </button>
    <div class="pp-body" id="ppBody" hidden>
    <div class="pp-phase">
        <div class="pp-phase-head"><span class="pp-phase-no">1</span>Sourcing <small>status</small></div>
        <ol class="pp-track" style="--n: <?= count($ppSourcing) ?>">
            <?php foreach ($ppSourcing as $k => $icon): ?>
            <li><button type="button" class="pp-step pp-tone-<?= purch_tone('status', $k) ?>" data-pp-status="<?= $h($k) ?>" title="<?= $h(purch_label($k)) ?>">
                <span class="pp-dot"><i class="fa-solid <?= $icon ?>"></i></span>
                <b class="pp-step-n" data-pp-count="s:<?= $h($k) ?>"><?= (int) ($counts[$k] ?? 0) ?></b>
                <span class="pp-step-lbl"><?= $h(purch_label($k)) ?></span>
            </button></li>
            <?php endforeach; ?>
        </ol>
    </div>
    <div class="pp-phase">
        <div class="pp-phase-head"><span class="pp-phase-no">2</span>Order &amp; payment <small>order status, after Final PO</small></div>
        <ol class="pp-track pp-track-sm" style="--n: <?= count($ppOrder) ?>">
            <?php foreach ($ppOrder as $k => $icon): ?>
            <li><button type="button" class="pp-step pp-tone-<?= purch_tone('order', $k) ?>" data-pp-order="<?= $h($k) ?>" title="<?= $h(purch_label($k)) ?>">
                <span class="pp-dot"><i class="fa-solid <?= $icon ?>"></i></span>
                <b class="pp-step-n" data-pp-count="o:<?= $h($k) ?>">—</b>
                <span class="pp-step-lbl"><?= $h(purch_label($k)) ?></span>
            </button></li>
            <?php endforeach; ?>
        </ol>
    </div>
    <div class="pp-ended">
        <span class="pp-ended-lbl">Ended</span>
        <button type="button" class="pp-end pp-tone-red" data-pp-status="rejected"><i class="fa-solid fa-circle-xmark"></i>Rejected<b data-pp-count="s:rejected"><?= (int) ($counts['rejected'] ?? 0) ?></b></button>
        <button type="button" class="pp-end pp-tone-slate" data-pp-status="closed"><i class="fa-solid fa-lock"></i>Closed<b data-pp-count="s:closed"><?= (int) ($counts['closed'] ?? 0) ?></b></button>
        <button type="button" class="pp-end pp-tone-slate" data-pp-status="cancelled" title="Cancelled by the requestor"><i class="fa-solid fa-ban"></i>Cancelled<b data-pp-count="s:cancelled"><?= (int) ($counts['cancelled'] ?? 0) ?></b></button>
        <button type="button" class="pp-end pp-all" data-pp-status=""><i class="fa-solid fa-layer-group"></i>All requests<b data-pp-count="all"><?= count($groups) ?></b></button>
    </div>
    </div>
</section>

<!-- ===== FILTER (dropdown; inililipat ng JS sa tabi ng search; sa browser lang, walang reload) ===== -->
<div class="dropdown d-inline-block" id="purchFilterDropdown">
    <button type="button" class="inv-icon-btn position-relative" id="purchFilterBtn"
            data-bs-toggle="dropdown" data-bs-auto-close="outside" data-bs-display="static" aria-expanded="false"
            aria-label="Filter" title="Filter">
        <i class="bi bi-funnel"></i>
        <span class="inv-filter-dot d-none" title="Filters applied"></span>
    </button>

    <div class="dropdown-menu shadow inv-filter-menu p-3" style="top: 100%; left: 0; margin-top: .25rem;">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <span class="fw-semibold text-primary"><i class="bi bi-funnel me-1"></i> Filter Purchasing LMR</span>
            <a href="#" class="small text-decoration-none" id="purchFilterReset">Reset</a>
        </div>

        <form id="purchFilterForm" class="row g-2" data-no-guard>
            <?php if ($viewer['has_tools']): ?>
                <div class="col-6">
                    <label class="form-label" for="pfView">Request View</label>
                    <select id="pfView" name="view" class="form-select">
                        <option value=""><?= $viewer['is_admin'] ? 'All Requests' : 'All my requests' ?></option>
                        <option value="assigned">Assigned to Me</option>
                        <?php if ($viewer['is_admin']):   // admin lang: lahat ng purchaser (staff: sa kanya lang ang nakikita) ?>
                        <option value="unassigned">Unassigned</option>
                        <?php foreach ($viewPeople as $co => $people): ?>
                        <optgroup label="Assigned to: <?= $h($co) ?>">
                            <?php foreach ($people as $pid => $pname): ?>
                            <option value="<?= (int) $pid ?>"><?= $h($pname) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </select>
                </div>
                <div class="col-6">
                    <label class="form-label" for="pfCompany">Company</label>
                    <select id="pfCompany" name="company" class="form-select">
                        <option value="">All Companies</option>
                        <?php foreach ($companies as $c): ?>
                            <option value="<?= $h(strtolower(trim($c))) ?>"><?= $h($c) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12">
                    <label class="form-label" for="pfDept">Department</label>
                    <select id="pfDept" name="department" class="form-select">
                        <option value="">All Departments</option>
                        <?php foreach ($departments as $d): ?>
                            <option value="<?= $h(strtolower(trim($d))) ?>"><?= $h($d) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <div class="col-6">
                <label class="form-label" for="pfPriority">Urgency</label>
                <select id="pfPriority" name="priority" class="form-select">
                    <option value="">All</option>
                    <?= purch_options(purch_priorities()) ?>
                </select>
            </div>
            <div class="col-6">
                <label class="form-label" for="pfOrder">Order Status</label>
                <select id="pfOrder" name="order_status" class="form-select">
                    <option value="">All Order Status</option>
                    <?= purch_options(purch_order_statuses()) ?>
                </select>
            </div>
            <div class="col-12">
                <label class="form-label" for="pfCategory">Category</label>
                <select id="pfCategory" name="category" class="form-select">
                    <option value="">All Categories</option>
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= (int) $c['category_id'] ?>"><?= $h($c['category_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6">
                <label class="form-label" for="pfFrom">Created From</label>
                <input type="date" id="pfFrom" name="created_from" class="form-control">
            </div>
            <div class="col-6">
                <label class="form-label" for="pfTo">Created To</label>
                <input type="date" id="pfTo" name="created_to" class="form-control">
            </div>
        </form>

        <div class="d-flex justify-content-end gap-2 mt-3">
            <button type="button" class="btn btn-light btn-sm" onclick="bootstrap.Dropdown.getOrCreateInstance(document.getElementById('purchFilterBtn')).hide()">Cancel</button>
            <button type="submit" form="purchFilterForm" class="btn btn-primary btn-sm">
                <i class="fas fa-search me-1"></i> Apply
            </button>
        </div>
    </div>
</div>

<!-- ===== COMPACT / EXPAND (assets/js/table_view_mode.js) ===== -->
<button type="button" class="inv-icon-btn inv-view-toggle" id="purchViewToggle" data-view-for="requestsTable"
        aria-label="Expand table" title="Expand table (show all columns)">
    <i class="bi bi-arrows-angle-expand"></i>
</button>

<!-- ===== PURCHASING LMR TABLE ===== -->
<div class="card ap-card mb-4 purch-card" data-table="requestsTable">
    <div class="card-header d-none">

        <!-- Inililipat ng JS sa kanan ng search bar -->
        <div id="purchToolbarButtons" class="d-flex flex-wrap gap-2 justify-content-end">
            <?php if ($viewer['is_purchasing'] || !empty($viewer['enforced'])): ?>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="purchSettingsBtn"<?= purch_perm_attr('purch.settings') ?>
                        data-bs-toggle="modal" data-bs-target="#purchSettingsModal" title="LMR number format and prefixes">
                    <i class="bi bi-gear me-1"></i> Settings
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-purch-page="export"<?= purch_perm_attr('purch.export') ?> title="Export the requests shown in the table">
                    <i class="fas fa-file-csv me-1"></i> Export CSV
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#purchReportModal"<?= purch_perm_attr('purch.export') ?> title="Status changes and activity of all LMRs">
                    <i class="bi bi-clock-history me-1"></i> Activity report
                </button>
            <?php endif; ?>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-purch-page="print"<?= purch_perm_attr('purch.print') ?> title="Print the LMR forms shown in the table">
                <i class="fas fa-print me-1"></i> Print LMR
            </button>
            <button type="button" class="btn btn-sm btn-primary" id="purchCreateBtn"<?= purch_perm_attr('purch.create') ?>
                    data-bs-toggle="modal" data-bs-target="#purchCreateModal">
                <i class="fas fa-plus me-1"></i> Create LMR
            </button>
        </div>
    </div>

    <div class="card-body">
        <!--
          TABS (isang LMR = isang tab; assets/js/purch_tabs.js, tugma sa purch_tab_of()):
            Pending   -> may item na Pending (pirma pa)
            Active    -> hindi pa tapos at may galaw sa loob ng 30 araw (susi: 'ongoing')
            Rejected  -> lahat ng item ay Rejected / Cancelled
            Closed    -> tapos na: Closed (status o order status)
            Archived  -> hindi pa tapos at 30 araw nang walang galaw (purch_archive_days)
          Ang nakikita ay ayon pa rin sa saklaw ng user (staff: naka-assign lang; admin: lahat).
        -->
        <?php
            $ptN = ['pending' => 0, 'ongoing' => 0, 'rejected' => 0, 'closed' => 0, 'archived' => 0, 'mine' => 0];
            $ptDays = purch_archive_days();
            $ptMe = (int) $viewer['user_id'];
            foreach ($groups as $items) {
                $ptN[purch_tab_of($items)]++;
                if (array_filter($viewer['pa']['asked'][(int) ($items[0]['lmr_id'] ?? 0)] ?? [], static fn($u) => in_array($ptMe, $u, true))) $ptN['mine']++;   // For My Signature
            }
        ?>
        <div class="la-tabs purch-tabbar">
        <div class="purch-tablist" role="tablist" aria-label="Purchasing LMR lists" id="purchTabs">
            <button type="button" class="la-tab" role="tab" data-pt-tab="pending" aria-selected="false" title="Waiting for signatures (Prepared by, Checked by, Approver)"><i class="bi bi-hourglass-split"></i>Pending<span class="la-tab-n" data-pt-n="pending"><?= $ptN['pending'] ?></span></button>
            <button type="button" class="la-tab" role="tab" data-pt-tab="ongoing" aria-selected="false" title="Not closed and updated in the last <?= $ptDays ?> days"><i class="bi bi-arrow-repeat"></i>Active Requests<span class="la-tab-n" data-pt-n="ongoing"><?= $ptN['ongoing'] ?></span></button>
            <button type="button" class="la-tab" role="tab" data-pt-tab="rejected" aria-selected="false" title="Rejected or cancelled"><i class="bi bi-x-circle"></i>Rejected<span class="la-tab-n" data-pt-n="rejected"><?= $ptN['rejected'] ?></span></button>
            <button type="button" class="la-tab" role="tab" data-pt-tab="closed" aria-selected="false" title="Finished requests (Closed)"><i class="bi bi-lock"></i>Closed<span class="la-tab-n" data-pt-n="closed"><?= $ptN['closed'] ?></span></button>
            <button type="button" class="la-tab" role="tab" data-pt-tab="archived" aria-selected="false" title="Not closed and no update for <?= $ptDays ?> days or more"><i class="bi bi-archive"></i>Archived<span class="la-tab-n" data-pt-n="archived"><?= $ptN['archived'] ?></span></button>
            <button type="button" class="la-tab pt-tab-mine" role="tab" data-pt-tab="mine" aria-selected="false" title="Someone asked you to sign these LMRs"><i class="bi bi-pen"></i>For My Signature<span class="la-tab-n<?= $ptN['mine'] ? ' is-hot' : '' ?>" data-pt-n="mine"><?= $ptN['mine'] ?></span></button>
        </div>
        <!-- Isang button: Expand all LMRs <-> Collapse all LMRs (mga LMR na may maraming item; purch_lmr.js) -->
        <div class="purch-allbtns" id="purchAllBtns">
            <button type="button" id="purchAllToggle" aria-pressed="false"><i class="bi bi-arrows-expand"></i><span>Expand all LMRs</span></button>
        </div>
        </div>
        <p class="la-tab-note" id="purchTabNote" hidden><i class="bi bi-info-circle"></i><span></span></p>
        <?php include __DIR__ . '/../../admin/inventory/includes/table_skeleton.php';   // skeleton habang nag-iinit ang table ?>
        <!-- Naka-apply na quick filter / yugto -->
        <div class="pp-focus d-none" id="ppFocus">
            <span>Showing</span>
            <button type="button" class="pp-focus-chip" id="ppFocusChip" title="Show all again"><b></b><i class="fa-solid fa-xmark"></i></button>
        </div>

        <!--
          FILTER NG STATUS (nakatago): ang Procurement tracker sa itaas na ang
          pinipindot; ginagamit pa rin ng purch_lmr.js / purch_page.js ang mga
          button na ito bilang "switch" ng status filter.
        -->
        <div class="lmr-filters d-none" role="group" aria-label="Filter by status" aria-hidden="true">
            <button type="button" class="lmr-filter active" data-status="">All <span class="lmr-count" data-count-for=""><?= count($groups) ?></span></button>
            <button type="button" class="lmr-filter" data-status="not_final" title="Every status except Final PO Approved">
                Not Final PO <span class="lmr-count" data-count-for="not_final"><?= $notFinal ?></span>
            </button>
            <?php foreach ($statusKeys as $k): ?>
                <button type="button" class="lmr-filter" data-status="<?= $h($k) ?>">
                    <?= $h(purch_label($k)) ?> <span class="lmr-count" data-count-for="<?= $h($k) ?>"><?= $counts[$k] ?></span>
                </button>
            <?php endforeach; ?>
        </div>


        <div class="lmr-table-wrap purch-table-wrap ap-table-wrap"><!-- walang .table-responsive: table lang ang may scroll -->
            <table id="requestsTable" class="table inv-table lmr-table align-middle" data-view="compact">
                <thead>
                    <tr>
                        <?php if ($viewer['is_purchasing']): ?>
                            <th class="inv-check-cell">
                                <input type="checkbox" class="form-check-input" id="purchCheckAll" aria-label="Select all shown requests" title="Select all (filtered)">
                            </th>
                        <?php endif; ?>
                        <th>LMR</th>
                        <th>Requester</th>
                        <th class="inv-xcol">Department</th>
                        <th>Item(s)</th>
                        <th class="inv-xcol">Category</th>
                        <th class="inv-xcol">Description</th>
                        <th class="inv-xcol">Qty / Items</th>
                        <th class="inv-xcol">PO</th>
                        <th>Assigned to</th>
                        <th>Urgency</th>
                        <th>Status</th>
                        <th class="inv-xcol">Order Status</th>
                        <th class="inv-xcol">Created</th>
                        <th>Days</th>
                        <th>Needed</th>
                        <th class="lmr-actions-cell"><span class="visually-hidden">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($groups as $items) echo purch_lmr_row_html($items, $viewer); ?>
                </tbody>
            </table>
        </div>
    </div>
</div>


</div><!-- /#purchListView -->

<!--
  ============================================================================
   DETAILS (buong page; click sa row, walang reload)
  ============================================================================
   ANO ITO : Pumapalit sa listahan (#purchListView). Nasa itaas: Back at
             ‹ Previous | Next › (susunod na LMR row). Dalawang tingin:
               All items  -> buong LMR; "Update LMR" = lahat ng item
               Isang item -> "Update Item" = item na iyon lang
             Order Status at PO No: Final PO Approved lang; iba = N/A.
   DATA    : data-items ng row; Save -> ticket/includes/update_lmr.php (lahat)
             o assign_request.php (isang item). URL: &lmr=<LMR No.>[&item=<id>]
  ============================================================================
-->
<section id="purchView" class="pd-page d-none" aria-labelledby="purchDTitle">
    <header class="pd-top">
        <button type="button" class="btn pd-top-btn pd-back" id="purchBackBtn"><i class="bi bi-arrow-left"></i><span>Back</span></button>
        <div class="pd-top-title">
            <h4 id="purchDTitle" tabindex="-1">—</h4>
            <div class="pd-top-sub text-truncate" id="purchDSub">—</div>
        </div>
        <div class="pd-top-acts">
            <a class="btn pd-top-btn" id="purchDExport"<?= purch_perm_attr('purch.export') ?> href="#" target="_blank" rel="noopener" title="Export activity (CSV)"><i class="bi bi-filetype-csv"></i><span>Export activity</span></a>
            <button type="button" class="btn pd-top-btn" id="purchDPrint"<?= purch_perm_attr('purch.print') ?> title="Print LMR"><i class="bi bi-printer"></i><span>Print LMR</span></button>
            <button type="button" class="btn pd-top-btn pd-top-danger d-none" id="purchDCancel" data-no-guard<?= purch_perm_attr('purch.cancel_own') ?> title="Cancel LMR"><i class="bi bi-slash-circle"></i><span>Cancel LMR</span></button>
            <?php if ($viewer['can_delete']): ?><button type="button" class="btn pd-top-btn pd-top-danger" id="purchDDelete" data-no-guard title="Delete LMR"><i class="bi bi-trash"></i><span>Delete LMR</span></button><?php endif; ?>
            <a class="btn pd-top-btn" id="purchDEdit" href="#" title="Edit"><i class="bi bi-pencil-square"></i><span>Edit</span></a>
        </div>
        <nav class="pd-top-nav" aria-label="Browse LMRs">
            <button type="button" class="btn pd-top-btn" id="purchPrevBtn" title="Previous LMR (←)"><i class="bi bi-chevron-left"></i><span>Previous</span></button>
            <span id="purchNavCounter" class="pd-top-count" aria-live="polite"></span>
            <button type="button" class="btn pd-top-btn" id="purchNextBtn" title="Next LMR (→)"><span>Next</span><i class="bi bi-chevron-right"></i></button>
        </nav>
    </header>

    <div class="pd-shell<?= $viewer['is_purchasing'] ? ' has-side' : '' ?>">
        <!-- ===== MAIN: detalye ng LMR / item ===== -->
        <div class="pd-canvas">
                <!-- ===== 1. SINO + STATUS ===== -->
                <section class="pd-card pd-hero">
                    <div class="pd-avatar" id="purchDAvatar" aria-hidden="true"><i class="bi bi-person"></i></div>
                    <div class="min-w-0 flex-grow-1">
                        <div class="pd-hero-name text-truncate" data-f="requestor">—</div>
                        <div class="pd-hero-sub text-truncate">
                            <i class="bi bi-building me-1"></i><span data-f="company">—</span>
                            <span class="pd-dot">•</span>
                            <i class="bi bi-diagram-3 me-1"></i><span data-f="department">—</span>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap gap-2 justify-content-end">
                        <span class="lmr-status" id="purchDPriority"></span>
                        <span class="lmr-status" id="purchDStatus">—</span>
                    </div>
                </section>

                <!-- ===== ALIN ANG TINITINGNAN: buong LMR o isang item (kapag maraming item) ===== -->
                <nav class="pd-scope d-none" id="purchScope" aria-label="Items in this LMR"></nav>

                <!-- ===== 2. PROGRESS (stepper ng status; Order steps kapag Final PO na) ===== -->
                <section class="pd-card">
                    <div class="pd-card-head">
                        <span class="pd-chip"><i class="bi bi-signpost-split"></i></span>Progress
                        <span class="pd-card-meta" id="purchStepMeta"></span>
                    </div>
                    <ol class="pd-steps" id="purchSteps">
                        <?php
                        $stepShort = [
                            'pending' => 'Pending', 'lmr approved' => 'LMR Approved', 'checking requirements' => 'Checking Req.', 'canvassing' => 'Canvassing',
                            'negotiation' => 'Negotiation', 'draft po under discussion' => 'Draft PO', 'draft po approved' => 'Draft PO Approved',
                            'final po approved' => 'Final PO Approved',
                        ];
                        foreach ($stepShort as $k => $lbl): ?>
                            <li class="pd-step" data-step="<?= $h($k) ?>" title="<?= $h(purch_label($k)) ?>"><span class="pd-step-dot"></span><span class="pd-step-lbl"><?= $h($lbl) ?></span></li>
                        <?php endforeach; ?>
                    </ol>
                    <ol class="pd-steps pd-steps-order d-none" id="purchOrderSteps">
                        <?php foreach (array_diff(purch_order_statuses(), ['n/a']) as $k): ?>
                            <li class="pd-step" data-step="<?= $h($k) ?>"><span class="pd-step-dot"></span><span class="pd-step-lbl"><?= $h(purch_label($k)) ?></span></li>
                        <?php endforeach; ?>
                    </ol>
                    <div class="pd-flag d-none" id="purchFlag"></div>
                </section>

                <!-- ===== TABS (nakasulat ang pangalan; may bilang) ===== -->
                <div class="pd-tabs" role="tablist" aria-label="Request sections">
                    <button type="button" class="pd-tab active" role="tab" id="pdTabDetails" data-ptab="details" aria-selected="true" aria-controls="pdPaneDetails">
                        <i class="bi bi-card-list"></i><span>Details</span>
                    </button>
                    <button type="button" class="pd-tab" role="tab" id="pdTabFiles" data-ptab="files" aria-selected="false" aria-controls="pdPaneFiles" tabindex="-1">
                        <i class="bi bi-paperclip"></i><span>Attachments</span><span class="pd-tab-count" id="pdCountFiles">–</span>
                    </button>
                    <button type="button" class="pd-tab" role="tab" id="pdTabActivity" data-ptab="activity" aria-selected="false" aria-controls="pdPaneActivity" tabindex="-1">
                        <i class="bi bi-clock-history"></i><span>Activity</span><span class="pd-tab-count" id="pdCountActivity">–</span>
                    </button>
                </div>

                <!-- ===== TAB: DETAILS ===== -->
                <div class="pd-pane active" id="pdPaneDetails" role="tabpanel" aria-labelledby="pdTabDetails" data-ppane="details">
                    <!-- Paalala: naghihintay ng Goods Received confirmation -->
                    <div class="pd-goods-notice d-none" id="pdGoodsNotice">
                        <i class="bi bi-box-seam"></i>
                        <div class="flex-grow-1" id="pdGoodsNoticeText"></div>
                        <button type="button" class="btn btn-success" id="pdGoodsJump"><i class="bi bi-check2-circle me-1"></i>Confirm now</button>
                    </div>
                    <!-- ===== 3. MAHAHALAGANG NUMERO ===== -->
                    <div class="pd-facts">
                        <div class="pd-card pd-fact">
                            <span class="pd-chip"><i class="bi bi-box"></i></span>
                            <div class="min-w-0"><div class="pd-lbl" id="purchQtyLbl">Quantity</div><div class="pd-fact-val text-truncate" data-f="qty">—</div></div>
                        </div>
                        <div class="pd-card pd-fact">
                            <span class="pd-chip"><i class="bi bi-calendar-event"></i></span>
                            <div class="min-w-0"><div class="pd-lbl">Date Needed</div><div class="pd-fact-val" data-f="needed">—</div></div>
                        </div>
                        <div class="pd-card pd-fact">
                            <span class="pd-chip"><i class="bi bi-calendar-plus"></i></span>
                            <div class="min-w-0"><div class="pd-lbl">Date Created</div><div class="pd-fact-val" data-f="created">—</div></div>
                        </div>
                        <div class="pd-card pd-fact" id="purchDaysFact">
                            <span class="pd-chip"><i class="bi bi-hourglass-split"></i></span>
                            <div class="min-w-0"><div class="pd-lbl">Days Elapsed</div><div class="pd-fact-val" data-f="days">—</div></div>
                        </div>
                    </div>

                    <!-- ===== LMR FORM (kapareho ng nakalagay sa print; para sa buong LMR) ===== -->
                    <section class="pd-card">
                        <div class="pd-card-head"><span class="pd-chip"><i class="bi bi-file-earmark-text"></i></span>LMR Form Details</div>
                        <div class="pd-kv pd-form">
                            <div class="pd-kv-item"><span class="pd-lbl">Requisitioning Dept</span><span class="pd-kv-val" data-f="department">—</span></div>
                            <div class="pd-kv-item"><span class="pd-lbl">Requestor Name</span><span class="pd-kv-val" data-f="form_requestor">—</span></div>
                            <div class="pd-kv-item"><span class="pd-lbl">Project / Customer</span><span class="pd-kv-val" data-f="project">—</span></div>
                            <div class="pd-kv-item"><span class="pd-lbl">Prepared By</span><span class="pd-kv-val" data-f="prepared">—</span></div>
                        </div>
                    </section>

                    <!-- ===== MGA ITEM NG LMR (tingin na "All items"; click -> item na iyon) ===== -->
                    <section class="pd-card p-0" data-scope="lmr">
                        <div class="pd-card-head pd-items-head"><span class="pd-chip"><i class="bi bi-boxes"></i></span>Items in this LMR
                            <span class="pd-card-meta">Click an item to view or update only that item</span></div>
                        <div class="pd-litems" id="pdItemsList" role="list"></div>
                    </section>

                    <!-- ===== 4. DETALYE NG REQUEST (basa lang) + Purchasing (ibang department) ===== -->
                    <div class="pd-grid<?= $viewer['is_purchasing'] ? '' : ' pd-grid-side' ?>" data-scope="item">
                        <section class="pd-card">
                            <div class="pd-card-head"><span class="pd-chip"><i class="bi bi-box-seam"></i></span>Request Details</div>
                            <div class="pd-kv">
                                <div class="pd-kv-item pd-kv-wide">
                                    <span class="pd-lbl">Item</span>
                                    <span class="pd-kv-val pd-kv-big" data-f="item">—</span>
                                </div>
                                <div class="pd-kv-item">
                                    <span class="pd-lbl">Category</span>
                                    <span class="pd-kv-val" data-f="category">—</span>
                                </div>
                            </div>
                        </section>

                        <?php if (!$viewer['is_purchasing']): ?>
                            <section class="pd-card">
                                <div class="pd-card-head"><span class="pd-chip"><i class="bi bi-cart-check"></i></span>Purchasing</div>
                                <dl class="pd-dl">
                                    <dt>Assigned Purchaser</dt> <dd data-f="purchaser">—</dd>
                                    <dt>PO Number</dt>          <dd data-f="po">—</dd>
                                    <dt>Order Status</dt>       <dd data-f="order">—</dd>
                                </dl>
                            </section>
                        <?php endif; ?>
                    </div>

                    <!-- ===== 5. DESCRIPTION + REMARKS (magkatabing card) ===== -->
                    <div class="pd-grid pd-grid-2" data-scope="item">
                        <section class="pd-card pd-note">
                            <div class="pd-card-head"><span class="pd-chip"><i class="bi bi-card-text"></i></span>Description</div>
                            <div class="pd-note-body pd-pre" data-f="description">—</div>
                        </section>
                        <section class="pd-card pd-note">
                            <div class="pd-card-head"><span class="pd-chip pd-chip-amber"><i class="bi bi-chat-left-text"></i></span>Remarks</div>
                            <div class="pd-note-body pd-pre" data-f="remarks">—</div>
                        </section>
                    </div>
                </div>

                <!-- ===== TAB: ATTACHMENTS (attachments + PO attachments ng buong LMR) ===== -->
                <div class="pd-pane" id="pdPaneFiles" role="tabpanel" aria-labelledby="pdTabFiles" data-ppane="files">
                    <section class="pd-card pd-files-card" data-files-kind="attachment">
                        <div class="pd-files-head">
                            <div class="pd-card-head mb-0"><span class="pd-chip"><i class="bi bi-paperclip"></i></span>Attachments
                                <span class="pd-files-count" data-files-count>0</span></div>
                            <button type="button" class="btn btn-sm pd-add-btn" data-files-add="attachment"<?= purch_perm_attr('purch.attach') ?>><i class="bi bi-plus-lg me-1"></i>Add attachments</button>
                        </div>
                        <div class="pd-files-intro">Files for this LMR, e.g. quotations, photos or specs.</div>

                        <!-- Upload (sa loob ng tab; walang bagong pop-up) -->
                        <div class="pd-uploader d-none" data-files-uploader>
                            <label class="pd-drop">
                                <i class="bi bi-cloud-arrow-up"></i>
                                <span><b>Drop files here</b> or <u>browse</u></span>
                                <small>Up to 10 files · 10 MB total · PDF, images, Word, Excel, CSV</small>
                                <input type="file" multiple class="visually-hidden" data-files-input>
                            </label>
                            <ul class="pd-up-list" data-files-picked></ul>
                            <div class="pd-up-err" data-files-err role="alert"></div>
                            <div class="pd-up-foot">
                                <span class="pd-up-target" data-files-target></span>
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-files-cancel>Cancel</button>
                                <button type="button" class="btn btn-sm btn-primary pd-up-go" data-files-go disabled><i class="bi bi-upload me-1"></i>Upload</button>
                            </div>
                        </div>

                        <ul class="pd-fcards" data-files-list aria-label="Attachments"></ul>
                    </section>

                    <section class="pd-card pd-files-card" data-files-kind="po">
                        <div class="pd-files-head">
                            <div class="pd-card-head mb-0"><span class="pd-chip"><i class="bi bi-receipt"></i></span>PO Attachments
                                <span class="pd-files-count" data-files-count>0</span></div>
                            <?php if ($viewer['is_purchasing'] || $viewer['can_attach_po']): ?><button type="button" class="btn btn-sm pd-add-btn" data-files-add="po"<?= purch_perm_attr('purch.attach_po') ?>><i class="bi bi-plus-lg me-1"></i>Add PO attachment</button><?php endif; ?>
                        </div>
                        <div class="pd-files-intro">Purchase order files uploaded by Purchasing.</div>

                        <!-- Upload (sa loob ng tab; walang bagong pop-up) -->
                        <div class="pd-uploader d-none" data-files-uploader>
                            <label class="pd-drop">
                                <i class="bi bi-cloud-arrow-up"></i>
                                <span><b>Drop files here</b> or <u>browse</u></span>
                                <small>Up to 10 files · 10 MB total · PDF, images, Word, Excel, CSV</small>
                                <input type="file" multiple class="visually-hidden" data-files-input>
                            </label>
                            <ul class="pd-up-list" data-files-picked></ul>
                            <div class="pd-up-err" data-files-err role="alert"></div>
                            <div class="pd-up-foot">
                                <span class="pd-up-target" data-files-target></span>
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-files-cancel>Cancel</button>
                                <button type="button" class="btn btn-sm btn-primary pd-up-go" data-files-go disabled><i class="bi bi-upload me-1"></i>Upload</button>
                            </div>
                        </div>

                        <ul class="pd-fcards" data-files-list aria-label="PO Attachments"></ul>
                    </section>

                </div>

                <!-- ===== TAB: ACTIVITY (mga pagbabago at comment ng buong LMR) ===== -->
                <div class="pd-pane" id="pdPaneActivity" role="tabpanel" aria-labelledby="pdTabActivity" data-ppane="activity">
                    <!-- ===== CONFIRM GOODS RECEIVED (kapag "Goods Received" ang Order Status) ===== -->
                    <section class="pd-card pd-goods d-none" id="pdGoods"<?= purch_perm_attr('purch.goods', 'form') ?> aria-labelledby="pdGoodsTitle">
                        <div class="pd-goods-head">
                            <span class="pd-goods-icon"><i class="bi bi-box-seam"></i></span>
                            <div>
                                <div class="pd-goods-title" id="pdGoodsTitle">Confirm Goods Received</div>
                                <div class="pd-goods-sub">Purchasing marked this item as received. Did you get it?</div>
                            </div>
                        </div>
                        <div class="pd-goods-last d-none" id="pdGoodsLast"></div>
                        <div class="pd-goods-choices" role="radiogroup" aria-label="Did you receive the item?">
                            <button type="button" class="pd-goods-choice is-yes" data-goods="yes" role="radio" aria-checked="false">
                                <i class="bi bi-check-circle"></i><span><b>Yes</b>, I received it</span>
                            </button>
                            <button type="button" class="pd-goods-choice is-no" data-goods="no" role="radio" aria-checked="false">
                                <i class="bi bi-x-circle"></i><span><b>No</b>, there is a problem</span>
                            </button>
                        </div>
                        <label class="pd-goods-lbl" for="pdGoodsComment">Comments <span class="text-danger">*</span></label>
                        <textarea id="pdGoodsComment" class="form-control" rows="3" maxlength="2000"
                                  placeholder="e.g. Received complete and in good condition / Missing 2 pcs, box damaged…"></textarea>
                        <div class="pd-goods-foot">
                            <span class="pd-goods-err" id="pdGoodsErr" role="alert"></span>
                            <button type="button" class="btn btn-success pd-goods-go" id="pdGoodsSubmit" disabled><i class="bi bi-send me-1"></i>Submit confirmation</button>
                        </div>
                    </section>

                    <!-- ===== ADD A COMMENT ===== -->
                    <section class="pd-card pd-compose"<?= purch_perm_attr('purch.comment', 'form') ?>>
                        <label class="pd-compose-lbl" for="pdComment"><i class="bi bi-chat-left-text me-1"></i>Add a comment</label>
                        <textarea id="pdComment" class="form-control" rows="2" maxlength="2000" placeholder="Write a note or question about this item…"></textarea>
                        <div class="pd-compose-foot">
                            <span class="pd-compose-help">Everyone who can view this LMR will see it in the activity.</span>
                            <button type="button" class="btn btn-primary pd-compose-go" id="pdCommentPost" disabled><i class="bi bi-send me-1"></i>Post comment</button>
                        </div>
                    </section>

                    <section class="pd-card">
                        <div class="pd-pane-intro mb-2">
                            <i class="bi bi-info-circle me-1"></i>Changes and comments for every item in <b data-f-lmr>this LMR</b>, newest first.
                        </div>
                        <ol class="pd-timeline" id="pdActivityList"></ol>
                    </section>
                </div>
        </div><!-- /.pd-canvas -->

        <?php if ($viewer['is_purchasing']): ?>
        <!-- ===== SIDE PANEL: Update Request (Purchasing lang) ===== -->
        <aside class="pd-panel" aria-labelledby="purchPanelTitle">
            <div class="pd-panel-head">
                <h6 class="mb-0" id="purchPanelTitle"><i class="bi bi-pencil-square me-2"></i><span>Update Request</span></h6>
                <div class="small text-white-50" id="purchPanelSub">Changes are saved to the request history</div>
            </div>
            <div class="pd-panel-body">
                <!-- Kanino mag-a-apply ang Save (kapag maraming item ang LMR) -->
                <div class="pd-apply d-none" id="purchApply" role="group" aria-label="Apply changes to">
                    <button type="button" class="pd-apply-btn" data-apply="lmr"><i class="bi bi-boxes"></i><span>All items</span></button>
                    <button type="button" class="pd-apply-btn" data-apply="item"><i class="bi bi-box"></i><span>This item only</span></button>
                </div>
                <div class="pd-apply-note d-none" id="purchApplyNote"></div>
                <!-- Closed (o ibang status na hindi mapipili): basa lang -->
                <div class="alert alert-secondary py-2 small mb-3 d-none" id="purchLocked" data-no-toast>
                    <i class="bi bi-lock me-1"></i>This request is <b id="purchLockedStatus">Closed</b>. It can no longer be updated here.
                </div>
                <div class="row g-3 purch-form" id="purchUpdateFields">
                    <div class="col-12"><div class="pd-group-lbl"><i class="bi bi-person-check me-1"></i>Assignment</div></div>
                    <div class="col-12">
                        <!-- Label + "Assign to me" sa iisang linya; buong lapad ang dropdown -->
                        <div class="pd-label-row">
                            <label class="form-label mb-0" for="purchPurchaser">Assigned Purchaser</label>
                            <button type="button" id="purchAssignMe" class="pd-link-btn"<?= purch_perm_attr('purch.assign_self') ?>><i class="bi bi-person-plus me-1"></i>Assign to me</button>
                        </div>
                        <select id="purchPurchaser" class="form-select">
                            <option value="1">Unassigned</option>
                            <?= $purchaserOptions ?>
                        </select>
                    </div>
                    <div class="col-sm-7">
                        <label class="form-label" for="purchCategory">Category</label>
                        <select id="purchCategory" class="form-select">
                            <option value="">N/A</option>
                            <?php foreach ($categories as $c): ?>
                                <option value="<?= (int) $c['category_id'] ?>"><?= $h($c['category_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-sm-5">
                        <label class="form-label" for="purchPriority">Urgency</label>
                        <select id="purchPriority" class="form-select"><?= purch_options(purch_priorities()) ?></select>
                    </div>
                    <div class="col-12"><div class="pd-group-lbl"><i class="bi bi-signpost-split me-1"></i>Progress</div></div>
                    <div class="col-12">
                        <label class="form-label" for="purchStatus">Status</label>
                        <select id="purchStatus" class="form-select"><?= purch_options($paStatusOpts) ?></select>
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label" for="purchOrderStatus">Order Status</label>
                        <select id="purchOrderStatus" class="form-select" disabled><?= purch_options(purch_order_statuses()) ?></select>
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label" for="purchPO">PO Number</label>
                        <input type="text" id="purchPO" class="form-control" maxlength="100" disabled
                               placeholder="Required for Final PO">
                    </div>
                    <div class="col-12 pd-hint"><i class="bi bi-info-circle me-1"></i>Order Status and PO Number unlock when the status is <b>Final PO Approved</b>.</div>
                    <div class="col-12"><div class="pd-group-lbl"><i class="bi bi-chat-dots me-1"></i>Note</div></div>
                    <div class="col-12">
                        <label class="form-label" for="purchComment">Comment <span class="text-muted fw-normal">(optional)</span></label>
                        <textarea id="purchComment" class="form-control" rows="3" maxlength="1000"
                                  placeholder="Saved in the request history"></textarea>
                    </div>
                </div>
            </div>
            <div class="pd-panel-foot">
                <!-- Bakit naka-disable / may hindi pa naka-save (purch_lmr.js: checkSave) -->
                <div class="pd-save-hint" id="purchSaveHint" aria-live="polite"></div>
                <button type="button" id="purchSave" class="btn btn-primary w-100" disabled><i class="fas fa-save me-1"></i>Save Changes</button>
            </div>
        </aside>
        <?php endif; ?>
    </div>
</section>

<!--
  ============================================================================
   CANCEL LMR POP-UP (requestor / gumawa; habang Pending)
  ============================================================================
   DATA : Save -> ticket/includes/cancel_lmr.php (status = cancelled; hindi burado)
  ============================================================================
-->
<div class="modal fade" id="purchCancelModal" tabindex="-1" aria-labelledby="purchCancelTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content border-0 shadow-lg" id="purchCancelForm" data-no-guard>
            <div class="modal-header lmr-modal-head">
                <h5 class="modal-title mb-0" id="purchCancelTitle"><i class="bi bi-slash-circle me-2"></i><span>Cancel LMR</span></h5>
                <button type="button" class="btn-close btn-close-white m-0 ms-auto" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <p class="mb-3" id="purchCancelText"></p>
                <label class="form-label" for="purchCancelReason">Reason <span class="text-muted fw-normal">(optional)</span></label>
                <textarea id="purchCancelReason" class="form-control" rows="3" maxlength="500" placeholder="e.g. No longer needed, duplicate request…"></textarea>
                <div class="form-text"><i class="bi bi-info-circle me-1"></i>It is not deleted. It stays in the list and history as <b>Cancelled</b>, and this cannot be undone.</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary me-auto" data-bs-dismiss="modal">Keep it</button>
                <button type="submit" class="btn btn-danger px-4" id="purchCancelSave"><i class="bi bi-slash-circle me-1"></i><span>Cancel LMR</span></button>
            </div>
        </form>
    </div>
</div>

<?php if ($viewer['can_delete']): ?>
<!--
  ============================================================================
   DELETE LMR POP-UP (admin lang)
  ============================================================================
   DATA : Save -> admin/ticket/includes/delete_lmr.php (may kopya sa purch_deleted_tb)
  ============================================================================
-->
<div class="modal fade" id="purchDeleteModal" tabindex="-1" aria-labelledby="purchDeleteTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content border-0 shadow-lg" id="purchDeleteForm" data-no-guard autocomplete="off">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title mb-0" id="purchDeleteTitle"><i class="bi bi-trash me-2"></i><span>Delete LMR</span></h5>
                <button type="button" class="btn-close btn-close-white m-0 ms-auto" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <p class="mb-3" id="purchDeleteText"></p>
                <div class="alert alert-warning py-2 small" data-no-toast><i class="bi bi-exclamation-triangle me-1"></i>It will be removed from the list, history and reports. To only stop a request, use <b>Cancel</b> or <b>Rejected</b> instead.</div>
                <label class="form-label" for="purchDeleteReason">Reason <span class="text-danger">*</span></label>
                <textarea id="purchDeleteReason" class="form-control mb-3" rows="2" maxlength="500" placeholder="e.g. Test entry, duplicate record…"></textarea>
                <label class="form-label" for="purchDeleteConfirm">Type <b id="purchDeleteNo"></b> to confirm</label>
                <input type="text" id="purchDeleteConfirm" class="form-control" maxlength="50" spellcheck="false">
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary me-auto" data-bs-dismiss="modal">Keep it</button>
                <button type="submit" class="btn btn-danger px-4" id="purchDeleteSave" disabled><i class="bi bi-trash me-1"></i><span>Delete LMR</span></button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($viewer['is_purchasing']): ?>
<?php if ($viewer['is_purchasing'] || !empty($viewer['enforced'])): ?>
<!--
  ============================================================================
   ACTIVITY REPORT POP-UP (lahat ng LMR sa iisang view)
  ============================================================================
   DATA : ticket/export_purch_log.php (assets/js/purch_report.js)
  ============================================================================
-->
<div class="modal fade" id="purchReportModal" tabindex="-1" aria-labelledby="purchReportTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content border-0 shadow-lg" id="purchReportForm" data-no-guard>
            <div class="modal-header lmr-modal-head">
                <div class="min-w-0">
                    <h5 class="modal-title mb-0" id="purchReportTitle"><i class="bi bi-clock-history me-2"></i>Activity report</h5>
                    <div class="small text-white-50">All LMRs in one report</div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="row g-2 align-items-end">
                    <div class="col-6 col-lg-2"><label class="form-label" for="prType">Report</label>
                        <select class="form-select" id="prType" name="type">
                            <option value="status">Status changes</option>
                            <option value="all">All activity</option>
                            <option value="matrix">Dates per status</option>
                        </select></div>
                    <div class="col-6 col-lg-2"><label class="form-label" for="prStatus">Changed to</label>
                        <select class="form-select" id="prStatus" name="status"><option value="">Any status</option><?= purch_options(purch_statuses()) ?></select></div>
                    <div class="col-6 col-lg-2"><label class="form-label" for="prFrom">From</label><input type="date" class="form-control" id="prFrom" name="from"></div>
                    <div class="col-6 col-lg-2"><label class="form-label" for="prTo">To</label><input type="date" class="form-control" id="prTo" name="to"></div>
                    <div class="col-12 col-lg-4"><label class="form-label" for="prScope">LMRs</label>
                        <select class="form-select" id="prScope" name="scope">
                            <option value="all">All LMRs I can see</option>
                            <option value="shown">Only the LMRs shown in the table (current filters)</option>
                        </select></div>
                </div>
                <div class="d-flex justify-content-between mt-3 mb-2 small text-muted"><span id="prInfo" role="status"></span></div>
                <div class="table-responsive" style="max-height: 52vh"><table class="table table-sm table-hover align-middle mb-0" style="font-size: .85rem"><thead class="table-light" style="position: sticky; top: 0; z-index: 1"><tr id="prHead"></tr></thead><tbody id="prRows"></tbody></table></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
                <button type="submit" class="btn btn-primary px-4" id="prExport"><i class="bi bi-filetype-csv me-1"></i>Export CSV</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!--
  ============================================================================
   BULK UPDATE POP-UP (mga napili)
  ============================================================================
   DATA : Binubuksan ng bulk bar (purch_lmr.js).
          Save -> ticket/includes/bulk_update_requests.php
  ============================================================================
-->
<div class="modal fade" id="purchBulkModal" tabindex="-1" aria-labelledby="purchBulkTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <form class="modal-content border-0 shadow-lg" id="purchBulkForm" data-no-guard<?= purch_perm_attr('purch.bulk_update', 'form') ?>>
            <div class="modal-header lmr-modal-head">
                <div class="min-w-0">
                    <h5 class="modal-title mb-0" id="purchBulkTitle"><i class="bi bi-pencil-square me-2"></i>Bulk Update</h5>
                    <div class="small text-white-50"><b id="purchBulkCount">0</b> selected request(s)</div>
                </div>
                <button type="button" class="btn-close btn-close-white m-0 ms-auto" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="alert alert-warning py-2 small d-none" id="purchBulkMixed" data-no-toast>
                    <i class="bi bi-exclamation-triangle me-1"></i>The selected requests have different details (purchaser, category, urgency, status, order status or PO).
                </div>
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label" for="bulkPurchaser">Assigned Purchaser</label>
                        <select id="bulkPurchaser" class="form-select">
                            <option value="">No Change</option>
                            <option value="1">Unassigned</option>
                            <?= $purchaserOptions ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="bulkCategory">Category</label>
                        <select id="bulkCategory" class="form-select">
                            <option value="">No Change</option>
                            <?php foreach ($categories as $c): ?>
                                <option value="<?= (int) $c['category_id'] ?>"><?= $h($c['category_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="bulkPriority">Urgency</label>
                        <select id="bulkPriority" class="form-select">
                            <option value="">No Change</option>
                            <?= purch_options(purch_priorities()) ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="bulkStatus">Status</label>
                        <select id="bulkStatus" class="form-select">
                            <option value="">No Change</option>
                            <?= purch_options($paStatusOpts) ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="bulkOrderStatus">Order Status</label>
                        <select id="bulkOrderStatus" class="form-select" disabled>
                            <option value="">No Change</option>
                            <?= purch_options(purch_order_statuses()) ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="bulkPO">PO Number</label>
                        <input type="text" id="bulkPO" class="form-control" maxlength="100" disabled
                               placeholder="Required for Final PO Approved">
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="bulkComment">Comment <span class="text-muted fw-normal">(optional)</span></label>
                        <textarea id="bulkComment" class="form-control" rows="3" maxlength="1000"
                                  placeholder="Added to the history of every selected request"></textarea>
                    </div>
                </div>
                <div class="form-text mt-2">All fields start on <b>No Change</b>; only the fields you change are updated.</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary me-auto" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary px-4" id="purchBulkSave"><i class="fas fa-save me-1"></i>Update Selected</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>



<!--
  ============================================================================
   CREATE LMR POP-UP (+ Create LMR sa toolbar; lahat ng user)
  ============================================================================
   ANO ITO : Gumawa ng Purchasing LMR nang walang reload:
               1. Requisitioning Dept, Requestor Name, Project / Customer,
                  Prepared By (kapareho ng print) + preview ng LMR No. (sa server ginagawa ang
                  totoong numero pag-submit)
               2. Items (gaya ng IT LMR): listahan sa kaliwa, form ng
                  napiling item sa kanan (Item, Category, Qty, UoM, Date
                  Needed, Description, Remarks); Add / Duplicate / Remove
               3. Attachments: drag & drop, may bilang at laki
               4. Submit -> idinadagdag agad sa table ang mga bagong row
   DATA    : GET / POST ticket/includes/create_purch_request.php
             JS: assets/js/purch_lmr_create.js
  ============================================================================
-->
<div class="modal fade" id="purchCreateModal" tabindex="-1" aria-labelledby="pcrTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl">
        <form class="modal-content border-0 shadow-lg" id="pcrForm" novalidate data-no-guard>
            <div class="modal-header lmr-modal-head">
                <div class="min-w-0">
                    <h5 class="modal-title mb-0" id="pcrTitle"><i class="bi bi-cart-plus me-2"></i>Create Purchasing LMR</h5>
                    <div class="small text-white-50" id="pcrSub">Add one or more items. They share one LMR number.</div>
                </div>
                <button type="button" class="btn-close btn-close-white m-0 ms-auto" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="modal-body pcr-canvas">
                <div class="ps-loading" id="pcrLoading"><span class="spinner-border spinner-border-sm me-2"></span>Loading…</div>

                <div class="d-none" id="pcrBody">
                    <!-- ===== ITAAS: SINO + LMR NO. ===== -->
                    <section class="pcr-card pcr-top">
                        <!-- Requestor: ✎ -> text input na may suggestions -> ✔ / ✕ -->
                        <div class="pcr-who">
                            <span class="pcr-avatar" id="pcrAvatar" aria-hidden="true">?</span>
                            <div class="pcr-req-view min-w-0" id="pcrReqView">
                                <div class="pcr-req-col min-w-0">
                                    <div class="pcr-lbl">Requestor Name <span class="pcr-lmr-badge d-none" id="pcrReqBadge">For someone else</span></div>
                                    <div class="pcr-who-name" id="pcrName">—</div>
                                </div>
                                <div class="pcr-req-col min-w-0">
                                    <div class="pcr-lbl">Requisitioning Dept</div>
                                    <div class="pcr-who-name" id="pcrDept">—</div>
                                </div>
                                <div class="pcr-req-col min-w-0">
                                    <div class="pcr-lbl">Company</div>
                                    <div class="pcr-who-name" id="pcrCompany">—</div>
                                </div>
                                <div class="pcr-req-acts">
                                    <button type="button" class="pcr-lmr-icon" id="pcrReqEdit" title="Change the requestor" aria-label="Change the requestor name and department"><i class="bi bi-pencil-square"></i></button>
                                    <button type="button" class="pcr-lmr-icon d-none" id="pcrReqReset" title="Go back to my name" aria-label="Go back to my name"><i class="bi bi-arrow-counterclockwise"></i></button>
                                </div>
                            </div>
                            <div class="pcr-req-editor d-none" id="pcrReqEditor">
                                <div class="pcr-combo">
                                    <label class="pcr-lbl" for="pcrReqName">Requestor Name</label>
                                    <input type="text" class="form-control form-control-sm" id="pcrReqName" maxlength="100" autocomplete="off" spellcheck="false" placeholder="Type a name…"
                                           role="combobox" aria-expanded="false" aria-autocomplete="list" aria-controls="pcrReqNameList" aria-describedby="pcrReqErr">
                                    <div class="pcr-combo-list d-none" id="pcrReqNameList" role="listbox" aria-label="Name suggestions"></div>
                                </div>
                                <div class="pcr-combo">
                                    <label class="pcr-lbl" for="pcrReqDept">Requisitioning Dept</label>
                                    <input type="text" class="form-control form-control-sm" id="pcrReqDept" maxlength="100" autocomplete="off" spellcheck="false" placeholder="Choose a department"
                                           role="combobox" aria-expanded="false" aria-autocomplete="list" aria-controls="pcrReqDeptList" aria-describedby="pcrReqErr">
                                    <div class="pcr-combo-list d-none" id="pcrReqDeptList" role="listbox" aria-label="Department suggestions"></div>
                                </div>
                                <div class="pcr-req-acts">
                                    <button type="button" class="pcr-lmr-icon is-ok" id="pcrReqSave" title="Save (Enter)" aria-label="Save the requestor"><i class="bi bi-check-lg"></i></button>
                                    <button type="button" class="pcr-lmr-icon is-cancel" id="pcrReqCancel" title="Cancel (Esc)" aria-label="Cancel"><i class="bi bi-x-lg"></i></button>
                                </div>
                                <div class="pcr-file-err" id="pcrReqErr" role="alert"></div>
                            </div>
                        </div>
                        <!-- LMR No.: automatic; ✎ -> babala -> manual na pag-edit (✔ / ✕) -->
                        <div class="pcr-lmr">
                            <span class="pcr-lmr-lbl">LMR No. <span class="pcr-lmr-badge d-none" id="pcrLmrBadge">Manual</span></span>
                            <div class="pcr-lmr-view" id="pcrLmrView">
                                <button type="button" class="pcr-lmr-icon" id="pcrLmrEdit"<?= purch_perm_attr('purch.edit_lmr_no') ?> title="Edit the LMR number" aria-label="Edit the LMR number"><i class="bi bi-pencil-square"></i></button>
                                <span class="pcr-lmr-no" id="pcrLmrNo">—</span>
                                <button type="button" class="pcr-lmr-icon d-none" id="pcrLmrReset" title="Go back to the automatic number" aria-label="Go back to the automatic number"><i class="bi bi-arrow-counterclockwise"></i></button>
                            </div>
                            <div class="pcr-lmr-editor d-none" id="pcrLmrEditor">
                                <input type="text" class="form-control form-control-sm" id="pcrLmrInput" maxlength="50" autocomplete="off" spellcheck="false"
                                       aria-label="LMR number" aria-describedby="pcrLmrHelp">
                                <button type="button" class="pcr-lmr-icon is-ok" id="pcrLmrSave" title="Use this number (Enter)" aria-label="Use this LMR number"><i class="bi bi-check-lg"></i></button>
                                <button type="button" class="pcr-lmr-icon is-cancel" id="pcrLmrCancel" title="Cancel (Esc)" aria-label="Cancel editing"><i class="bi bi-x-lg"></i></button>
                            </div>
                            <span class="pcr-lmr-help" id="pcrLmrHelp" aria-live="polite"><i class="bi bi-info-circle me-1"></i>The LMR series number is given when the request becomes LMR Approved.</span>
                        </div>
                        <!-- Project / Customer: para sa buong LMR; lumalabas sa print form -->
                        <div class="pcr-formgrid">
                            <label class="pcr-lbl" for="pcrProject">Project / Customer <span class="pcr-optional">optional</span></label>
                            <div class="pcr-project-in"><i class="bi bi-briefcase" aria-hidden="true"></i>
                                <input type="text" class="form-control form-control-sm" id="pcrProject" maxlength="150" autocomplete="off"
                                       placeholder="e.g. SM Aura – chiller repair. Leave blank if none." aria-describedby="pcrProjectErr"></div>
                            <div class="pcr-file-err" id="pcrProjectErr" role="alert"></div>
                        </div>
                    </section>

                    <!-- ===== ITEMS: listahan sa kaliwa, form ng napiling item sa kanan (gaya ng IT LMR) ===== -->
                    <div class="pcr-items-head">
                        <h6 class="pcr-section-title mb-0">Items <span class="pcr-count" id="pcrItemCount">0</span></h6>
                        <div class="pcr-section-sub">Fields with <span class="text-danger">*</span> are required. Click an item on the left to edit it.</div>
                    </div>
                    <div class="pcr-items-layout">
                        <div class="pcr-nav-col">
                            <div class="pcr-nav" id="pcrItemNav" role="tablist" aria-orientation="vertical" aria-label="Items"></div>
                            <button type="button" class="pcr-add" id="pcrAdd">
                                <i class="bi bi-plus-circle"></i><span>Add item</span>
                            </button>
                        </div>
                        <div class="pcr-form-col">
                            <div id="pcrItems" class="pcr-items"></div>
                        </div>
                    </div>

                    <!-- ===== ATTACHMENTS (para sa buong LMR) ===== -->
                    <section class="pcr-card pcr-attach">
                        <div class="pcr-card-head"><i class="bi bi-paperclip"></i>Attachments <span class="pcr-optional">optional</span></div>
                        <div class="pcr-attach-grid">
                            <label class="pcr-drop" id="pcrDrop" for="pcrFiles">
                                <i class="bi bi-cloud-arrow-up"></i>
                                <span><b>Drop files here</b> or <u>browse</u></span>
                                <small id="pcrFileRules">Up to 10 files · 10 MB total</small>
                                <input type="file" id="pcrFiles" multiple class="visually-hidden">
                            </label>
                            <div class="min-w-0">
                                <!-- Pahalang na listahan ng file (may mini preview) -->
                                <div class="pcr-files-wrap">
                                    <button type="button" class="pcr-files-arrow is-prev d-none" id="pcrFilePrev" aria-label="Scroll attachments left"><i class="bi bi-chevron-left"></i></button>
                                    <ul class="pcr-files" id="pcrFileList" aria-label="Attached files"></ul>
                                    <button type="button" class="pcr-files-arrow is-next d-none" id="pcrFileNext" aria-label="Scroll attachments right"><i class="bi bi-chevron-right"></i></button>
                                </div>
                                <div class="pcr-files-empty" id="pcrFilesEmpty">No files attached. Add quotations, photos or specs if you have them.</div>
                                <div class="pcr-files-foot">
                                    <div class="pcr-meter" id="pcrMeter" aria-hidden="true"><span></span></div>
                                    <span class="pcr-file-stats" id="pcrFileStats"></span>
                                </div>
                                <div class="pcr-file-err" id="pcrFileErr" role="alert"></div>
                            </div>
                        </div>
                    </section>
                </div>
            </div>

            <div class="modal-footer">
                <div class="pcr-prepared me-auto"><span class="pcr-lbl">Prepared by</span><b id="pcrPrepared">—</b></div>
                <div class="pcr-foot-info" id="pcrFootInfo"></div>
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary ps-save" id="pcrSubmit" disabled><i class="bi bi-send me-1"></i>Submit LMR</button>
            </div>
        </form>
    </div>
</div>

<?php if ($showSettings): ?>
<!--
  ============================================================================
   LMR SETTINGS POP-UP (⚙ Settings sa toolbar; Purchasing lang)
  ============================================================================
   ANO ITO : Settings na may sidebar (search + kategorya):
               LMR NUMBER : Number Format, Prefixes
               REQUESTS   : Request Categories (dating admin page na
                            ticket/lmr_category; add / edit / delete dito na)
             Format ng LMR number:  CMPY-DEPT-YYMM-XXXXX
               - switch: isama o hindi ang company abbreviation
               - abbreviation ng bawat company / department / branch
                 (DISTINCT mula sa user_tb), naka-input sa kanan
               - live preview ng LMR number
               - click sa "N users" -> listahan ng user; admin: right-click /
                 ⋮ -> "Move to another department"
   DATA    : GET / POST ticket/includes/lmr_settings.php
             Users: GET / POST ticket/includes/lmr_dept_users.php
             Categories: GET / POST ticket/includes/lmr_categories.php
             JS: assets/js/purch_lmr_settings.js
  ============================================================================
-->
<div class="modal fade" id="purchSettingsModal" tabindex="-1" aria-labelledby="psTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header lmr-modal-head">
                <div class="min-w-0">
                    <h5 class="modal-title mb-0" id="psTitle"><i class="bi bi-gear me-2"></i>Purchasing LMR Settings</h5>
                    <div class="small text-white-50">LMR number format, prefixes<?= !empty($viewer['is_admin']) ? ', request categories, approvers and signatures' : ' and request categories' ?></div>
                </div>
                <button type="button" class="btn-close btn-close-white m-0 ms-auto" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="modal-body p-0 ps-shell">
                <!-- ===== SIDEBAR: search + mga kategorya ng settings ===== -->
                <nav class="ps-nav" aria-label="Settings sections">
                    <div class="ps-nav-search">
                        <i class="bi bi-search"></i>
                        <input type="search" id="psNavSearch" class="form-control form-control-sm" placeholder="Search settings…"
                               aria-label="Search settings, departments, companies, branches or categories" autocomplete="off">
                    </div>

                    <!-- Resulta ng search (pumapalit sa menu habang may hinahanap) -->
                    <div class="ps-nav-results d-none" id="psNavResults" role="listbox" aria-label="Search results"></div>

                    <div class="ps-nav-menu" id="psNavMenu">
                        <div class="ps-nav-group">LMR Number</div>
                        <button type="button" class="ps-nav-item active" data-pane="format" aria-current="page">
                            <i class="bi bi-hash"></i><span>Number Format</span>
                        </button>
                        <button type="button" class="ps-nav-item" data-pane="prefixes">
                            <i class="bi bi-tags"></i><span>Prefixes</span>
                            <span class="ps-nav-badge is-warn d-none" id="psNavMissing" title="Departments without a prefix">0</span>
                        </button>

                        <div class="ps-nav-group">Requests</div>
                        <button type="button" class="ps-nav-item" data-pane="categories">
                            <i class="bi bi-collection"></i><span>Request Categories</span>
                            <span class="ps-nav-badge" id="psNavCatCount">0</span>
                        </button>
                        <?php if (!empty($viewer['is_admin'])) { $paPart = 'nav'; include __DIR__ . '/purch_approval_modals.php'; }   // Approvers + lugar ng pirma (admin) ?>
                    </div>

                    <div class="ps-nav-foot">
                        <i class="bi bi-info-circle me-1"></i>LMR number changes are saved with <b>Save Settings</b>. Category changes are saved right away.
                    </div>
                </nav>

                <!-- ===== LAMAN ===== -->
                <div class="ps-content ps-canvas">
                    <div class="ps-loading" id="psLoading"><span class="spinner-border spinner-border-sm me-2"></span>Loading settings…</div>

                    <div class="d-none" id="psBody">
                        <!-- ===== PANE: NUMBER FORMAT ===== -->
                        <section class="ps-pane active" data-pane="format" aria-labelledby="psPaneFormat">
                            <header class="ps-pane-head">
                                <div>
                                    <h6 class="ps-pane-title" id="psPaneFormat">Number Format</h6>
                                    <p class="ps-pane-desc">How new LMR numbers are built: <code>CMPY-DEPT-YYMM-XXXXX</code></p>
                                </div>
                            </header>
                            <div class="ps-format-grid">
                        <section class="ps-card">
                            <div class="ps-card-head"><span class="ps-chip"><i class="bi bi-eye"></i></span>Live Preview</div>

                            <!-- Live preview: [CMPY]-[DEPT]-[YYMM]-[XXXXX] -->
                            <div class="ps-preview" id="psPreview" aria-live="polite">
                                <span class="ps-seg ps-seg-cmpy" data-seg="cmpy"><b></b><small>Company</small></span>
                                <span class="ps-sep" data-sep="cmpy">-</span>
                                <span class="ps-seg ps-seg-dept" data-seg="dept"><b></b><small>Department</small></span>
                                <span class="ps-sep">-</span>
                                <span class="ps-seg ps-seg-date" data-seg="date"><b></b><small>YYMM</small></span>
                                <span class="ps-sep">-</span>
                                <span class="ps-seg ps-seg-seq" data-seg="seq"><b>00001</b><small>Sequence</small></span>
                            </div>
                            <div class="ps-preview-note" id="psPreviewNote"></div>

                            <div class="ps-preview-as">
                                <div class="ps-lbl mb-1">Preview as</div>
                                <select id="psPrevCompany" class="form-select form-select-sm" aria-label="Preview company"></select>
                                <select id="psPrevDept" class="form-select form-select-sm" aria-label="Preview department"></select>
                                <select id="psPrevArea" class="form-select form-select-sm" aria-label="Preview branch"></select>
                            </div>
                        </section>

                        <section class="ps-card">
                            <div class="ps-card-head"><span class="ps-chip"><i class="bi bi-toggles"></i></span>Options</div>

                            <label class="ps-switch" for="psIncludeCompany">
                                <span class="min-w-0">
                                    <span class="ps-switch-title">Include company prefix</span>
                                    <span class="ps-switch-sub">Adds the company part at the start: <b>KOP</b>-SVC-2611-00001</span>
                                </span>
                                <span class="form-check form-switch m-0">
                                    <input class="form-check-input" type="checkbox" role="switch" id="psIncludeCompany">
                                </span>
                            </label>

                            <div class="ps-field">
                                <label class="ps-lbl" for="psDefaultDept">Default department prefix</label>
                                <input type="text" id="psDefaultDept" class="form-control ps-abbr" maxlength="10" autocomplete="off" spellcheck="false">
                                <div class="ps-help">Used when a department has no prefix.</div>
                            </div>
                        </section>

                        <div class="ps-notice">
                            <i class="bi bi-info-circle"></i>
                            <div>Changing a prefix or the switch may <b>start a new sequence at 00001</b> or <b>continue an existing one</b>.
                                 Existing LMR numbers are not changed.</div>
                        </div>
                            </div>
                        </section>

                        <!-- ===== PANE: PREFIXES ===== -->
                        <section class="ps-pane" data-pane="prefixes" aria-labelledby="psPanePrefixes">
                            <header class="ps-pane-head">
                                <div>
                                    <h6 class="ps-pane-title" id="psPanePrefixes">Prefixes</h6>
                                    <p class="ps-pane-desc">The short code of each department, company and branch in the LMR number.</p>
                                </div>
                                <!-- Maliit na preview (sabay sa Number Format) -->
                                <div class="ps-preview ps-preview-mini" aria-hidden="true">
                                    <span class="ps-seg ps-seg-cmpy" data-seg="cmpy"><b></b></span>
                                    <span class="ps-sep" data-sep="cmpy">-</span>
                                    <span class="ps-seg ps-seg-dept" data-seg="dept"><b></b></span>
                                    <span class="ps-sep">-</span>
                                    <span class="ps-seg ps-seg-date" data-seg="date"><b></b></span>
                                    <span class="ps-sep">-</span>
                                    <span class="ps-seg ps-seg-seq" data-seg="seq"><b>00001</b></span>
                                </div>
                            </header>
                            <section class="ps-card ps-main">
                        <div class="ps-main-top">
                            <div class="ps-tabs" role="tablist" aria-label="Prefix lists">
                                <button type="button" class="ps-tab active" role="tab" data-kind="department" aria-selected="true">
                                    <i class="bi bi-diagram-3"></i>Departments <span class="ps-count" data-count="department">0</span>
                                </button>
                                <button type="button" class="ps-tab" role="tab" data-kind="company" aria-selected="false">
                                    <i class="bi bi-building"></i>Companies <span class="ps-count" data-count="company">0</span>
                                </button>
                                <button type="button" class="ps-tab" role="tab" data-kind="area" aria-selected="false">
                                    <i class="bi bi-geo-alt"></i>Branches <span class="ps-count" data-count="area">0</span>
                                </button>
                            </div>
                            <div class="ps-tools">
                                <div class="ps-search">
                                    <i class="bi bi-search"></i>
                                    <input type="search" id="psSearch" class="form-control form-control-sm" placeholder="Search…" aria-label="Search list" autocomplete="off">
                                </div>
                                <button type="button" class="ps-filter" id="psMissingOnly" aria-pressed="false" title="Show only the ones without a prefix">
                                    <i class="bi bi-exclamation-circle"></i>Not set <span id="psMissingCount">0</span>
                                </button>
                            </div>
                        </div>
                        <div class="ps-kind-help" id="psKindHelp"></div>

                        <div class="ps-list-head"><span>Name</span><span>Prefix</span></div>
                        <div class="ps-list" id="psList" role="list"></div>
                    </section>
                        </section>

                        <!-- ===== PANE: REQUEST CATEGORIES ===== -->
                        <section class="ps-pane" data-pane="categories" aria-labelledby="psPaneCats">
                            <header class="ps-pane-head">
                                <div>
                                    <h6 class="ps-pane-title" id="psPaneCats">Request Categories</h6>
                                    <p class="ps-pane-desc">Requestors pick a category when they create an LMR. The category sets the default purchaser.</p>
                                </div>
                                <button type="button" class="btn btn-primary btn-sm ps-save" id="pcAdd"><i class="bi bi-plus-lg me-1"></i>Add Category</button>
                            </header>
                            <section class="ps-card ps-main">
                                <div class="ps-main-top">
                                    <div class="ps-search flex-grow-1">
                                        <i class="bi bi-search"></i>
                                        <input type="search" id="pcSearch" class="form-control form-control-sm" placeholder="Search name or description…" aria-label="Search categories" autocomplete="off">
                                    </div>
                                    <select id="pcPurchaserFilter" class="form-select form-select-sm ps-cat-filter" aria-label="Filter by purchaser">
                                        <option value="">All purchasers</option>
                                    </select>
                                </div>
                                <div class="ps-list-head"><span>Category</span><span class="ps-cat-head-right">Default purchaser</span></div>
                                <div class="ps-list" id="pcList" role="list"></div>
                            </section>
                        </section>
                        <?php if (!empty($viewer['is_admin'])) { $paPart = 'panes'; include __DIR__ . '/purch_approval_modals.php'; } ?>
                    </div>
                </div>
            </div>

            <!--
              ===== CATEGORY EDITOR (Add / Edit) =====
              Overlay din sa loob ng Settings pop-up (gaya ng Users pop-up).
            -->
            <div class="ps-sheet d-none" id="pcSheet" role="dialog" aria-modal="true" aria-labelledby="pcSheetTitle">
                <div class="ps-sheet-backdrop" data-pc-close></div>
                <form class="ps-sheet-card ps-sheet-sm" id="pcForm" novalidate data-no-guard>
                    <div class="ps-sheet-head">
                        <span class="ps-chip"><i class="bi bi-collection"></i></span>
                        <div class="min-w-0 flex-grow-1">
                            <div class="ps-sheet-title" id="pcSheetTitle">Add Category</div>
                            <div class="ps-sheet-sub" id="pcSheetSub">Requestors will see it when creating an LMR.</div>
                        </div>
                        <button type="button" class="btn-close" data-pc-close aria-label="Close"></button>
                    </div>
                    <div class="ps-sheet-body">
                        <div class="mb-3">
                            <label class="ps-lbl mb-1" for="pcName">Category name <span class="text-danger">*</span></label>
                            <input type="text" id="pcName" class="form-control" maxlength="150" required autocomplete="off">
                            <div class="invalid-feedback" id="pcNameErr">Category name is required.</div>
                        </div>
                        <div class="mb-3">
                            <label class="ps-lbl mb-1" for="pcDesc">Description <span class="text-danger">*</span></label>
                            <textarea id="pcDesc" class="form-control" rows="3" maxlength="1000" required
                                      placeholder="What kind of items belong here? This helps requestors choose."></textarea>
                            <div class="invalid-feedback">Description is required.</div>
                        </div>
                        <div class="mb-1">
                            <label class="ps-lbl mb-1" for="pcPurchaser">Default purchaser <span class="text-danger">*</span></label>
                            <select id="pcPurchaser" class="form-select" required></select>
                            <div class="invalid-feedback">Choose a purchaser.</div>
                            <div class="ps-help">New LMRs in this category are assigned to this purchaser first.</div>
                        </div>
                        <div class="ps-cat-usage d-none" id="pcUsage"></div>
                    </div>
                    <div class="ps-sheet-actions">
                        <button type="button" class="btn btn-outline-secondary" data-pc-close>Cancel</button>
                        <button type="submit" class="btn btn-primary ps-save" id="pcSave"><i class="fas fa-save me-1"></i>Save Category</button>
                    </div>
                </form>
            </div>

            <!--
              ===== USERS POP-UP (click sa "N users") =====
              Nasa LOOB ng Settings pop-up (hindi hiwalay na Bootstrap modal,
              para hindi mag-agawan ng focus ang dalawang modal).
              Admin: piliin / right-click / ⋮ -> "Move to another department"
            -->
            <div class="ps-sheet d-none" id="psSheet" role="dialog" aria-modal="true" aria-labelledby="psSheetTitle">
                <div class="ps-sheet-backdrop" data-sheet-close></div>
                <div class="ps-sheet-card">
                    <div class="ps-sheet-head">
                        <span class="ps-chip" id="psSheetIcon"><i class="bi bi-people"></i></span>
                        <div class="min-w-0 flex-grow-1">
                            <div class="ps-sheet-title text-truncate" id="psSheetTitle">Users</div>
                            <div class="ps-sheet-sub" id="psSheetSub">—</div>
                        </div>
                        <button type="button" class="btn-close" data-sheet-close aria-label="Close users list"></button>
                    </div>

                    <div class="ps-sheet-tools">
                        <div class="ps-search flex-grow-1">
                            <i class="bi bi-search"></i>
                            <input type="search" id="psUserSearch" class="form-control form-control-sm" placeholder="Search name, position, employee ID…" aria-label="Search users" autocomplete="off">
                        </div>
                        <div class="ps-seg-btns" role="group" aria-label="Filter users">
                            <button type="button" class="active" data-ufilter="all">All</button>
                            <button type="button" data-ufilter="active">Active</button>
                            <button type="button" data-ufilter="inactive">Inactive</button>
                        </div>
                    </div>
                    <div class="ps-sheet-tip" id="psSheetTip"></div>

                    <div class="ps-ulist-head" id="psUListHead">
                        <label class="ps-ucheck" title="Select all shown"><input type="checkbox" class="form-check-input" id="psUCheckAll" aria-label="Select all shown users"></label>
                        <span>User</span><span class="ms-auto">Employee ID</span>
                    </div>
                    <div class="ps-ulist" id="psUList" role="list"></div>

                    <!-- Admin: bar ng mga napili / panel ng paglipat -->
                    <div class="ps-sheet-foot" id="psSheetFoot">
                        <div class="ps-selbar" id="psSelBar">
                            <span><b id="psSelCount">0</b> selected</span>
                            <button type="button" class="btn btn-sm btn-link text-decoration-none" id="psSelClear">Clear</button>
                            <button type="button" class="btn btn-sm btn-primary ms-auto ps-save" id="psMoveOpen">
                                <i class="bi bi-box-arrow-right me-1"></i>Move to another department…
                            </button>
                        </div>
                        <div class="ps-move d-none" id="psMove">
                            <label class="ps-lbl" for="psMoveTo">Move <b id="psMoveWho">0 users</b> to department</label>
                            <div class="ps-move-row">
                                <input type="text" id="psMoveTo" class="form-control" list="psDeptOptions" maxlength="100"
                                       placeholder="Choose or type a department" autocomplete="off">
                                <datalist id="psDeptOptions"></datalist>
                                <button type="button" class="btn btn-outline-secondary" id="psMoveCancel">Cancel</button>
                                <button type="button" class="btn btn-primary ps-save" id="psMoveGo" disabled><i class="bi bi-check2 me-1"></i>Move</button>
                            </div>
                            <div class="ps-move-hint" id="psMoveHint"></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Right-click menu ng user (admin) -->
            <div class="ps-cm" id="psCm" role="menu" aria-hidden="true">
                <div class="ps-cm-title" id="psCmTitle">User</div>
                <button type="button" role="menuitem" data-cm="move"><i class="bi bi-box-arrow-right"></i><span id="psCmMoveLbl">Move to another department…</span></button>
                <button type="button" role="menuitem" data-cm="select"><i class="bi bi-check2-square"></i><span id="psCmSelLbl">Select</span></button>
                <hr>
                <button type="button" role="menuitem" data-cm="copy"><i class="bi bi-clipboard"></i>Copy name</button>
            </div>

            <div class="modal-footer">
                <div class="ps-hint me-auto" id="psHint" aria-live="polite"></div>
                <div class="ps-hint me-auto d-none" id="psCatNote"><i class="bi bi-check2-circle me-1"></i>Category changes are saved right away.</div>
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary ps-save" id="psSave" disabled><i class="fas fa-save me-1"></i>Save Settings</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php $paPart = 'modal'; include __DIR__ . '/purch_approval_modals.php';   // Approve / Sign pop-up ?>
<script>
/* Settings para sa assets/js/purch_lmr.js */
window.PURCH = {
    me:             <?= (int) $viewer['user_id'] ?>,
    // Purchaser: naka-"Assigned to Me" agad ang Request View (puwedeng palitan sa All Requests)
    mineFirst:      <?= $meStaff ? 'true' : 'false' ?>,
    now:            <?= time() ?>,                 // oras ng server (live: ?since=)
    canDelete:      <?= $viewer['can_delete'] ? 'true' : 'false' ?>,      // admin lang
    openStatuses:   <?= json_encode(purch_open_statuses()) ?>,
    archiveDays:    <?= (int) purch_archive_days() ?>,                    // purch_tabs.js: Archived
    isPurchasing:   <?= $viewer['is_purchasing'] ? 'true' : 'false' ?>,
    // Naka-select agad ang sariling company; HINDI kapag lahat ng company ang nakikita (natatago ang LMR ng iba)
    defaultCompany: <?= json_encode($viewer['has_tools'] && ($viewer['scope'] ?? '') !== 'all' ? strtolower(trim($viewer['company'])) : '') ?>,
    // Unang preview sa LMR Settings: sariling company at department
    myCompany:      <?= json_encode($viewer['company'], JSON_INVALID_UTF8_SUBSTITUTE) ?>,
    myDepartment:   <?= json_encode($viewer['department'], JSON_INVALID_UTF8_SUBSTITUTE) ?>,
    // Permissions (data-perm sa mga button na ginagawa ng JS; '' = walang harang)
    perm: <?= json_encode(['bulk' => purch_pkey('purch.bulk_update'), 'export' => purch_pkey('purch.export'),
                           'comment' => purch_pkey('purch.comment'), 'print' => purch_pkey('purch.print'), 'cancel' => purch_pkey('purch.cancel_own'),
                           'update' => purch_pkey('purch.update'), 'edit' => purch_pkey('purch.edit_own'), 'lmrNo' => purch_pkey('purch.edit_lmr_no')]) ?>
};
</script>
<script src="../assets/js/table_view_mode.js"></script>
<script src="../assets/js/assets_page.js"></script>
<script src="../assets/js/lmr_form_viewer.js"></script>   <!-- live na LMR form: mini preview + viewer -->
<script src="../assets/js/purch_lmr.js"></script>
<script src="../assets/js/purch_page.js"></script>
<script src="../assets/js/purch_tabs.js"></script>
<script src="../assets/js/purch_lmr_create.js"></script>
<script src="../assets/js/purch_report.js"></script>
<?php if ($showSettings): ?>
<script src="../assets/js/purch_lmr_settings.js"></script>
<?php endif; ?>
<script src="../assets/js/purch_approval.js"></script>
<?php $conn->close(); ?>
