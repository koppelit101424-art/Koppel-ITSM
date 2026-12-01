<?php
/*
 * ============================================================================
 *  ISSUANCE RECORD
 * ============================================================================
 *  ANO ITO : Listahan ng lahat ng issue / borrow / return ng items.
 *
 *  GAMIT   : ?page=inventory/transactions
 *              [search] [filter ▾] [Compact | Expand] ....... [Print] [Export CSV]
 *            Click sa row = details; right-click (admin) = Edit / Return / Print.
 *            Checkbox = pumili ng ilang record -> bulk bar: Select all,
 *            Unselect all, Print selected, Export selected (CSV).
 *
 *            Itaas: header, stat cards (All / Issued / Borrowed / Returned /
 *            This month), type chips, naka-apply na filter; skeleton habang
 *            nag-iinit ang table (includes/issuance_header.php).
 *
 *  DATA    : GET ?user, item, brand, type, status, date_from, date_to
 *            (filter sa server); rows mula sa includes/trans_row.php
 *
 *  OUTPUT  : DataTable. Mga column:
 *              Compact -> ID, User, Item, [Code ▾], Qty, Date, Returned/Status
 *                         (ang ▾ = Code | Brand | Model | Serial)
 *              Expand  -> ID, User, Item, Code, Brand, Model, Serial, Qty,
 *                         Date, Returned, Status
 * ============================================================================
 */
include __DIR__ . '/../../includes/auth.php';
include __DIR__ . '/../../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module): bawal tingnan -> lock, walang data
require_once __DIR__ . '/../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
if (!perm_allowed($conn, 'tx.view', true)) {
    echo perm_page_lock('tx.view', 'the issuances');
    return;
}
require_once __DIR__ . '/includes/trans_row.php';

$filterUser   = trim((string) ($_GET['user'] ?? ''));
$filterItem   = trim((string) ($_GET['item'] ?? ''));
$filterBrand  = trim((string) ($_GET['brand'] ?? ''));
$filterType   = trim((string) ($_GET['type'] ?? ''));
$filterStatus = trim((string) ($_GET['status'] ?? ''));
$dateFrom     = trim((string) ($_GET['date_from'] ?? ''));
$dateTo       = trim((string) ($_GET['date_to'] ?? ''));

// ===== Pagpipilian sa filter =====
$pluck = static function (mysqli $conn, string $sql): array {
    $out = [];
    if ($q = $conn->query($sql)) {
        while ($r = $q->fetch_row()) {
            if ((string) $r[0] !== '') { $out[] = (string) $r[0]; }
        }
    }
    return $out;
};
$usersArr  = $pluck($conn, 'SELECT DISTINCT u.fullname FROM transaction_tb t JOIN user_tb u ON u.user_id = t.user_id ORDER BY u.fullname');
$itemsArr  = $pluck($conn, 'SELECT DISTINCT name FROM item_tb ORDER BY name');
$brandsArr = $pluck($conn, 'SELECT DISTINCT brand FROM item_tb ORDER BY brand');
$typesArr  = $pluck($conn, 'SELECT type_name FROM item_type ORDER BY type_name');

// ===== Query na may filter =====
$sql    = trans_base_sql();
$params = [];
$types  = '';
$add = static function (string $cond, array $values) use (&$sql, &$params, &$types) {
    $sql .= ' AND ' . $cond;
    foreach ($values as $v) { $params[] = $v; $types .= 's'; }
};
if ($filterUser !== '')   { $add('u.fullname = ?', [$filterUser]); }
if ($filterItem !== '')   { $add('i.name = ?', [$filterItem]); }
if ($filterBrand !== '')  { $add('i.brand = ?', [$filterBrand]); }
if ($filterType !== '')   { $add('ty.type_name = ?', [$filterType]); }
if ($filterStatus !== '') { $add('t.action = ?', [$filterStatus]); }
if ($dateFrom !== '')     { $add('DATE(t.action_date) >= ?', [$dateFrom]); }
if ($dateTo !== '')       { $add('DATE(t.action_date) <= ?', [$dateTo]); }
$sql .= ' ORDER BY t.transaction_id DESC';

$stmt = $conn->prepare($sql);
if ($params) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$result = $stmt->get_result();

$filtersActive = ($filterUser || $filterItem || $filterBrand || $filterType || $filterStatus || $dateFrom || $dateTo);
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$opt = static function (array $list, string $current) use ($h): string {
    $out = '';
    foreach ($list as $v) {
        $out .= '<option value="' . $h($v) . '"' . ($current === $v ? ' selected' : '') . '>' . $h($v) . '</option>';
    }
    return $out;
};
?>
<link rel="stylesheet" href="../assets/css/inventory_table.css">
<link rel="stylesheet" href="../assets/css/issuance.css">
<?php include __DIR__ . '/includes/issuance_header.php';   // header, stat cards, type chips, naka-apply na filter ?>

<!-- ===== FILTER (dropdown; inililipat ng JS sa tabi ng search) ===== -->
<div class="dropdown d-inline-block" id="trnFilterDropdown">
    <button type="button" class="inv-icon-btn position-relative" id="trnFilterBtn"
            data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"
            aria-label="Filter" title="Filter">
        <i class="bi bi-funnel"></i>
        <?php if ($filtersActive): ?><span class="inv-filter-dot" title="Filters applied"></span><?php endif; ?>
    </button>

    <div class="dropdown-menu shadow inv-filter-menu p-3">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <span class="fw-semibold text-primary"><i class="bi bi-funnel me-1"></i> Filter Issuance</span>
            <a href="?page=inventory/transactions" class="small text-decoration-none">Reset</a>
        </div>

        <form id="trnFilterForm" method="GET" class="row g-2">
            <input type="hidden" name="page" value="inventory/transactions">

            <div class="col-6">
                <label class="form-label">User</label>
                <select name="user" class="form-select"><option value="">All Users</option><?= $opt($usersArr, $filterUser) ?></select>
            </div>
            <div class="col-6">
                <label class="form-label">Item</label>
                <select name="item" class="form-select"><option value="">All Items</option><?= $opt($itemsArr, $filterItem) ?></select>
            </div>
            <div class="col-6">
                <label class="form-label">Brand</label>
                <select name="brand" class="form-select"><option value="">All Brands</option><?= $opt($brandsArr, $filterBrand) ?></select>
            </div>
            <div class="col-6">
                <label class="form-label">Type</label>
                <select name="type" class="form-select"><option value="">All Types</option><?= $opt($typesArr, $filterType) ?></select>
            </div>
            <div class="col-6">
                <label class="form-label">Status</label>
                <select name="status" class="form-select">
                    <option value="">All Status</option>
                    <?php foreach (['issued' => 'Issued', 'borrowed' => 'Borrowed', 'returned' => 'Returned'] as $k => $label): ?>
                        <option value="<?= $k ?>" <?= $filterStatus === $k ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6"></div>
            <div class="col-6">
                <label class="form-label">Date From</label>
                <input type="date" name="date_from" class="form-control" value="<?= $h($dateFrom) ?>">
            </div>
            <div class="col-6">
                <label class="form-label">Date To</label>
                <input type="date" name="date_to" class="form-control" value="<?= $h($dateTo) ?>">
            </div>
        </form>

        <div class="d-flex justify-content-end gap-2 mt-3">
            <button type="button" class="btn btn-light btn-sm" onclick="bootstrap.Dropdown.getOrCreateInstance(document.getElementById('trnFilterBtn')).hide()">Cancel</button>
            <button type="submit" form="trnFilterForm" class="btn btn-primary btn-sm">
                <i class="fas fa-search me-1"></i> Apply
            </button>
        </div>
    </div>
</div>

<!-- ===== COMPACT / EXPAND (assets/js/table_view_mode.js) ===== -->
<button type="button" class="inv-icon-btn inv-view-toggle" id="trnViewToggle" data-view-for="transactionTable"
        aria-label="Expand table" title="Expand table (show all columns)">
    <i class="bi bi-arrows-angle-expand"></i>
</button>

<!-- ===== ISSUANCE TABLE ===== -->
<div class="card ap-card mb-4" data-table="transactionTable">
    <div class="card-header d-none">

        <!-- Inililipat ng JS sa kanan ng search bar -->
        <div id="trnToolbarButtons" class="d-flex flex-wrap gap-2 justify-content-end">
            <button type="button" id="trnPrintBtn" data-perm="tx.print" class="btn btn-sm btn-outline-secondary">
                <i class="fas fa-print me-1"></i> Print
            </button>
            <button type="button" id="trnExportBtn" data-perm="tx.export" class="btn btn-sm btn-outline-secondary">
                <i class="fas fa-file-csv me-1"></i> Export CSV
            </button>
            <?php if (($_SESSION['user_type'] ?? '') === 'admin'): ?>
            <!-- Bagong issuance (isa o maraming item): includes/issue_items_modal.php -->
            <button type="button" id="trnNewBtn" data-perm="assets.issue" class="btn btn-sm btn-primary" onclick="window.openIssueItems && openIssueItems('issue', [])">
                <i class="fas fa-plus me-1"></i> New Issuance
            </button>
            <?php endif; ?>
        </div>
    </div>

    <div class="card-body">
        <?php include __DIR__ . '/includes/table_skeleton.php';   // skeleton habang nag-iinit ang table ?>
        <div class="table-responsive ap-table-wrap">
            <table id="transactionTable" class="table inv-table trn-table align-middle" data-view="compact" data-show-item="code">
                <thead>
                    <tr>
                        <th class="inv-check-cell">
                            <input type="checkbox" class="form-check-input" id="trnCheckAll"
                                   aria-label="Select all records" title="Select all (filtered)">
                        </th>
                        <th>ID</th>
                        <th>User</th>
                        <th>Item</th>
                        <th class="inv-ccol" data-col="switch">
                            <span class="inv-th">
                                <span class="inv-th-label">Code</span>
                                <span class="dropdown inv-col-switch">
                                    <button type="button" class="inv-col-toggle trn-col-toggle"
                                            aria-expanded="false" aria-label="Change column" title="Change column">
                                        <i class="bi bi-chevron-down"></i>
                                    </button>
                                    <ul class="dropdown-menu dropdown-menu-end shadow-sm"><li><button type="button" class="dropdown-item active" data-show="code">Code</button></li><li><button type="button" class="dropdown-item" data-show="brand">Brand</button></li><li><button type="button" class="dropdown-item" data-show="model">Model</button></li><li><button type="button" class="dropdown-item" data-show="serial">Serial</button></li></ul>
                                </span>
                            </span>
                        </th>
                        <th class="inv-xcol">Code</th>
                        <th class="inv-xcol">Brand</th>
                        <th class="inv-xcol">Model</th>
                        <th class="inv-xcol">Serial</th>
                        <th>Qty</th>
                        <th>Date</th>
                        <th class="inv-ccol">Returned / Status</th>
                        <th class="inv-xcol">Returned</th>
                        <th class="inv-xcol">Status</th>
                        <th>Extra</th>
                    </tr>
                </thead>
                <?php
                /*
                 * ISSUANCE (includes/issuance_helpers.php): ang mga item ng iisang
                 * pagbibigay (2 o higit pa) ay iisang row; nasa <template> ang mga
                 * item at lumalabas sa ilalim kapag pinindot (assets/js/issuance.js).
                 * Ang dating record / isang item = sariling row (may Issuance No.).
                 */
                require_once __DIR__ . '/includes/issuance_helpers.php';
                $trnRows = $result->fetch_all(MYSQLI_ASSOC);
                $trnHdr  = [];
                if (issuance_ready($conn)) {
                    $ids = array_values(array_unique(array_filter(array_map(static fn($r) => (int) ($r['issuance_id'] ?? 0), $trnRows))));
                    if ($ids) {
                        $res = $conn->query('SELECT s.*, u.fullname FROM issuance_tb s LEFT JOIN user_tb u ON u.user_id = s.user_id
                                              WHERE s.issuance_id IN (' . implode(',', $ids) . ')');
                        while ($res && $h = $res->fetch_assoc()) $trnHdr[(int) $h['issuance_id']] = $h;
                    }
                }
                $trnByIss = [];
                foreach ($trnRows as &$r) {
                    $iid = (int) ($r['issuance_id'] ?? 0);
                    if ($iid && isset($trnHdr[$iid])) {
                        $r['issuance_no']             = $trnHdr[$iid]['issuance_no'];
                        $r['issuance_remarks']        = $trnHdr[$iid]['remarks'] ?? '';          // iisang remarks ng form
                        $r['issuance_reason']         = $trnHdr[$iid]['reason'] ?? '';           // reason ng form
                        $r['issuance_return_remarks'] = $trnHdr[$iid]['return_remarks'] ?? '';
                        $r['issuance_action']         = $trnHdr[$iid]['action'];                  // para sa Edit Issuance
                        $r['issuance_date']           = substr((string) $trnHdr[$iid]['action_date'], 0, 10);
                        $trnByIss[$iid][] = $r;
                    }
                }
                unset($r);
                $trnDone = [];
                ?>
                <tbody>
                    <?php foreach ($trnRows as $row):
                        $iid = (int) ($row['issuance_id'] ?? 0);
                        if ($iid && count($trnByIss[$iid] ?? []) > 1) {
                            if (isset($trnDone[$iid])) continue;
                            $trnDone[$iid] = true;
                            echo trans_issuance_row_html($trnHdr[$iid], $trnByIss[$iid]);
                            continue;
                        }
                        echo trans_row_html($row);
                    endforeach; ?>
                </tbody>
            </table>
            <?php foreach ($trnDone as $iid => $_): ?>
                <?= trans_issuance_lines_html($iid, implode('', array_map('trans_row_html', $trnByIss[$iid]))) ?>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/trans_modal.php'; ?>
<?php if (isset($_SESSION['user_type']) && $_SESSION['user_type'] === 'admin'): ?>
    <?php include __DIR__ . '/includes/trans_menu.php'; ?>
    <?php include __DIR__ . '/includes/trans_action_modals.php'; // Edit / Return pop-up ?>
    <?php include __DIR__ . '/includes/issue_items_modal.php';   // New Issuance (isa o maraming item) ?>
<?php endif; ?>

<script src="../assets/js/table_view_mode.js"></script>
<script src="../assets/js/assets_page.js"></script>
<script src="../assets/js/issuance.js"></script>
