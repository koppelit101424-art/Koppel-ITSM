<?php
include __DIR__ . '/../../includes/auth.php';
include __DIR__ . '/../../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module): bawal tingnan -> lock, walang data
require_once __DIR__ . '/../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
if (!perm_allowed($conn, 'assets.view', true)) {
    echo perm_page_lock('assets.view', 'the assets');
    return;
}
include __DIR__ . '/includes/inv_sql.php';
?>
<!-- <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet"/>

<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script> -->
<!-- FILTER -->
<?php include __DIR__ . '/includes/assets_header.php';   // header, stat cards, type chips, naka-apply na filter ?>
<?php
/*
 * ============================================================================
 *  INVENTORY FILTER (dropdown)
 * ============================================================================
 *  ANO ITO : Ang dating "Inventory Filter" card, ngayon ay dropdown na
 *            bumubukas sa filter icon sa tabi ng search bar.
 *  GAMIT   : Ililipat ng JS (initComplete) ang #invFilterDropdown sa tabi
 *            ng search input ng table.
 *  DATA    : GET ?item, brand, type, status, condition, date_from, date_to
 *            (binabasa ng includes/inv_sql.php, hindi binago)
 *  OUTPUT  : Nagre-reload ang page na naka-filter. May tuldok sa icon kapag
 *            may naka-apply na filter.
 * ============================================================================
 */
$invFiltersActive = ($filterItem || $filterBrand || $filterType || $filterStatus
                     || $filterCondition || $dateFrom || $dateTo);
?>

<div class="dropdown d-inline-block" id="invFilterDropdown">
    <button type="button" class="inv-icon-btn position-relative" id="invFilterBtn"
            data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"
            aria-label="Filter" title="Filter">
        <i class="bi bi-funnel"></i>
        <?php if ($invFiltersActive): ?><span class="inv-filter-dot" title="Filters applied"></span><?php endif; ?>
    </button>

    <div class="dropdown-menu shadow inv-filter-menu p-3">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <span class="fw-semibold text-primary"><i class="bi bi-funnel me-1"></i> Filter Inventory</span>
            <a href="?page=inventory/all_assets&amp;kind=<?= htmlspecialchars($filterKind) ?>" class="small text-decoration-none">Reset</a>
        </div>

    <form id="filterForm" method="GET" class="row g-2">
      <input type="hidden" name="page" value="inventory/all_assets">
      <input type="hidden" name="kind" value="<?= htmlspecialchars($filterKind) ?>"><!-- tab: Equipment | Consumables -->

      <!-- Item -->
      <div class="col-6">
        <label class="form-label">Item</label>
        <select name="item" class="form-select searchable">
          <option value="">All Items</option>
          <?php foreach($itemsArr as $item): ?>
            <option value="<?= htmlspecialchars($item) ?>" <?= $filterItem == $item ? 'selected' : '' ?>>
              <?= htmlspecialchars($item) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <!-- Brand -->
      <div class="col-6">
        <label class="form-label">Brand</label>
        <select name="brand" class="form-select searchable">
          <option value="">All Brands</option>
          <?php foreach($brandsArr as $brand): ?>
            <option value="<?= htmlspecialchars($brand) ?>" <?= $filterBrand == $brand ? 'selected' : '' ?>>
              <?= htmlspecialchars($brand) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <!-- Type -->
      <div class="col-6">
        <label class="form-label">Type</label>
        <select name="type" class="form-select">
          <option value="">All Types</option>
          <?php foreach($typesArr as $type): ?>
            <option value="<?= $type['type_id'] ?>" <?= $filterType == $type['type_id'] ? 'selected' : '' ?>>
              <?= $type['type_name'] ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <!-- Status -->
      <div class="col-6">
        <label class="form-label">Status</label>
        <select name="status" class="form-select">
          <option value="">All Status</option>
          <?php if (!empty($assetOn)): /* asset_ledger.php: lahat ng status */ ?>
            <?php foreach (asset_states() as $stKey => [$stLabel]):
                // Tab: walang "Consumed" sa Equipment; stock / consumed / archived lang sa Consumables
                if ($filterKind === 'equipment' && $stKey === 'consumed') continue;
                if ($filterKind === 'consumables' && !in_array($stKey, ['stock', 'consumed', 'archived'], true)) continue; ?>
            <option value="<?= $stKey ?>" <?= $filterStatus === $stKey ? 'selected' : '' ?>><?= htmlspecialchars($stLabel) ?></option>
            <?php endforeach; ?>
            <?php if ($filterKind !== 'consumables'): ?>
            <option value="use" <?= $filterStatus=='use'?'selected':'' ?>>In use (all)</option>
            <option value="attention" <?= $filterStatus=='attention'?'selected':'' ?>>Needs attention</option>
            <?php endif; ?>
          <?php else: ?>
          <option value="stock" <?= $filterStatus=='stock'?'selected':'' ?>>In Stock</option>
          <option value="use" <?= $filterStatus=='use'?'selected':'' ?>>In Use</option>
          <option value="consumed" <?= $filterStatus=='consumed'?'selected':'' ?>>Consumed</option>
          <?php endif; ?>
          <option value="low" <?= $filterStatus=='low'?'selected':'' ?>>Low stock</option>
        </select>
      </div>
      <?php if (!empty($assetOn)): ?>
      <!-- Location (desktop_area_tb; asset_ledger.php) -->
      <div class="col-6">
        <label class="form-label">Location</label>
        <select name="location" class="form-select">
          <option value="">All Locations</option>
          <?php foreach ($conn->query('SELECT desktop_area_id, area FROM desktop_area_tb ORDER BY area') as $locRow): ?>
          <option value="<?= (int) $locRow['desktop_area_id'] ?>" <?= (string) $filterLocation === (string) $locRow['desktop_area_id'] ? 'selected' : '' ?>><?= htmlspecialchars($locRow['area']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <?php endif; ?>
    <!-- Condition -->
    <div class="col-6">
        <label class="form-label">Condition</label>
        <select name="condition" class="form-select">
            <option value="">All Conditions</option>
            <?php

            $conditionsArr = [];
            $condQuery = $conn->query("SELECT condition_id, condition_name FROM item_condition_tb ORDER BY condition_name ASC");
            while($c = $condQuery->fetch_assoc()){
                $conditionsArr[] = $c;
            }
            foreach($conditionsArr as $cond): ?>
                <option value="<?= $cond['condition_id'] ?>" <?= ($filterCondition == $cond['condition_id']) ? 'selected' : '' ?>>
                    <?= $cond['condition_name'] ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
      <!-- Date From -->
      <div class="col-6">
        <label class="form-label">Date From</label>
        <input type="date" name="date_from" class="form-control" value="<?= $dateFrom ?>">
      </div>

      <!-- Date To -->
      <div class="col-6">
        <label class="form-label">Date To</label>
        <input type="date" name="date_to" class="form-control" value="<?= $dateTo ?>">
      </div>
    </form>

        <div class="d-flex justify-content-end gap-2 mt-3">
            <button type="button" class="btn btn-light btn-sm" onclick="bootstrap.Dropdown.getOrCreateInstance(document.getElementById('invFilterBtn')).hide()">Cancel</button>
            <button type="submit" form="filterForm" class="btn btn-primary btn-sm">
                <i class="fas fa-search me-1"></i> Apply
            </button>
        </div>
    </div>
</div>

<!-- Compact / Expand (assets/js/table_view_mode.js); inililipat sa tabi ng filter -->
<button type="button" class="inv-icon-btn inv-view-toggle" id="invViewToggle" data-view-for="inventoryTable"
        aria-label="Expand table" title="Expand table (show all columns)">
    <i class="bi bi-arrows-angle-expand"></i>
</button>

<!-- Inventory -->
<div class="card ap-card mb-4" data-table="inventoryTable">
    <div class="card-header d-none">
        <div>
            <!-- Inililipat ng JS (initComplete) sa kanan ng search bar -->
            <div id="invToolbarButtons" class="d-flex flex-wrap gap-2 justify-content-end">
                <button type="button" onclick="printInventory()" class="btn btn-sm btn-outline-secondary">
                    <i class="fas fa-print me-1"></i> Print
                </button>
                <button type="button" onclick="exportInventoryCSV()" data-perm="assets.export" class="btn btn-sm btn-outline-secondary">
                    <i class="fas fa-file-csv me-1"></i> Export CSV
                </button>
                <button type="button" onclick="printQRStickers()" class="btn btn-sm btn-outline-secondary">
                    <i class="fas fa-qrcode me-1"></i> Print QR Codes
                </button>
                <button type="button" id="addItemBtn" data-perm="assets.create" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#addItemModal">
                    <i class="fas fa-plus me-1"></i> Add Item
                </button>
            </div>
            <!-- <a href="inv/print_inventory.php" class="btn btn-sm btn-outline-primary">
                <i class="fas fa-file-csv me-1"></i> Export CSV
            </a> -->
        </div>
    </div>
    <div class="card-body">
        <?php include __DIR__ . '/includes/table_skeleton.php';   // skeleton habang nag-iinit ang table ?>
        <div class="table-responsive ap-table-wrap">
            <!--
              ======================================================================
               INVENTORY TABLE
              ======================================================================
               ANO ITO : Listahan ng items: QR, Item, Brand, Qty, Received,
                         Status. Ang "QR" at "Brand" ay may maliit na dropdown
                         sa header; ang napili ang nagiging laman ng column:
                           QR    -> ID | QR | Code   (ID ang default at sort)
                           Brand -> Brand | Model | Serial Number |
                                    Description | Type | Condition
               DATA    : $result (inv_sql.php); bawat row ay galing sa
                         inventory_row_html() (includes/inventory_row.php)
               OUTPUT  : DataTable; kasama sa search ang lahat (hal. serial
                         number kahit Brand ang nakikita).
              ======================================================================
            -->
            <table id="inventoryTable" class="table inv-table align-middle" data-show-qr="id" data-show-brand="brand" data-view="compact">
                <thead>
                    <tr>
                        <th data-col="select" class="inv-check-cell">
                            <input type="checkbox" class="form-check-input" id="invCheckAll"
                                   aria-label="Select all items" title="Select all (filtered)">
                        </th>
                        <th data-col="qr" class="inv-ccol">
                            <span class="inv-th">
                                <span class="inv-th-label">ID</span>
                                <span class="dropdown inv-col-switch">
                                    <button type="button" class="inv-col-toggle" data-group="qr"
                                            aria-expanded="false" aria-label="Change column" title="Change column">
                                        <i class="bi bi-chevron-down"></i>
                                    </button>
                                    <ul class="dropdown-menu dropdown-menu-end shadow-sm"><li><button type="button" class="dropdown-item active" data-show="id">ID</button></li><li><button type="button" class="dropdown-item" data-show="qr">QR</button></li><li><button type="button" class="dropdown-item" data-show="code">Code</button></li></ul>
                                </span>
                            </span>
                        </th>
                        <th class="inv-xcol">QR</th>
                        <th class="inv-xcol">Code</th>
                        <th data-col="item">Item</th>
                        <th data-col="brand" class="inv-ccol">
                            <span class="inv-th">
                                <span class="inv-th-label">Brand</span>
                                <span class="dropdown inv-col-switch">
                                    <button type="button" class="inv-col-toggle" data-group="brand"
                                            aria-expanded="false" aria-label="Change column" title="Change column">
                                        <i class="bi bi-chevron-down"></i>
                                    </button>
                                    <ul class="dropdown-menu dropdown-menu-end shadow-sm"><li><button type="button" class="dropdown-item active" data-show="brand">Brand</button></li><li><button type="button" class="dropdown-item" data-show="model">Model</button></li><li><button type="button" class="dropdown-item" data-show="serial">Serial Number</button></li><li><hr class="dropdown-divider"></li><li><button type="button" class="dropdown-item" data-show="desc">Description</button></li><li><button type="button" class="dropdown-item" data-show="type">Type</button></li><li><button type="button" class="dropdown-item" data-show="condition">Condition</button></li></ul>
                                </span>
                            </span>
                        </th>
                        <th class="inv-xcol">Brand</th>
                        <th class="inv-xcol">Model</th>
                        <th class="inv-xcol">Serial No.</th>
                        <th data-col="qty">Qty</th>
                        <th data-col="received">Received</th>
                        <th data-col="status">Status</th>
                        <th class="inv-xcol">Condition</th>
                    </tr>
                </thead>
                <?php
                /*
                 * GROUPS (includes/item_groups.php): ang mga unit ng iisang
                 * group (hal. 12 Keyboard) ay iisang row sa table; nasa
                 * <template> ang mga unit at lumalabas sa ilalim kapag pinindot
                 * (assets/js/inventory_groups.js). Ang walang group = sariling row.
                 * Ang filter (Item, Brand, Status...) ay sa unit pa rin.
                 */
                require_once __DIR__ . '/includes/item_groups.php';
                $invGroups = [];
                foreach (item_group_list($conn) as $g) $invGroups[$g['group_id']] = $g;
                $invUnits   = [];      // group_id => HTML ng mga unit
                $invEntries = [];      // pagkakasunod sa table: ['g', id] o ['i', html]
                $invSeen = [];          // isang beses lang bawat item (hal. may 2 QR row ang item)
                while ($row = $result->fetch_assoc()) {
                    if (isset($invSeen[$row['item_id']])) continue;
                    $invSeen[$row['item_id']] = true;
                    $gid = (int) ($row['group_id'] ?? 0);
                    if ($gid && isset($invGroups[$gid])) {
                        if (!isset($invUnits[$gid])) { $invUnits[$gid] = ''; $invEntries[] = ['g', $gid]; }
                        $invUnits[$gid] .= inventory_row_html($row);
                    } else {
                        $invEntries[] = ['i', inventory_row_html($row)];
                    }
                }
                ?>
                <tbody>
                    <?php foreach ($invEntries as [$kind, $v]): ?>
                        <?= $kind === 'g' ? inventory_group_row_html($invGroups[$v]) : $v ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php foreach ($invUnits as $gid => $html): ?>
                <?= inventory_group_units_html($gid, $html) ?>
            <?php endforeach; ?>

        </div>
        
    </div>
         
</div>
<?php if (isset($_SESSION['user_type']) && $_SESSION['user_type'] === 'admin'): ?>
    <?php include "inventory/includes/context_menu.php"; ?>
    <?php include __DIR__ . '/includes/item_action_modals.php'; // Edit / Borrow / Issue pop-up ?>
    <?php include __DIR__ . '/includes/issue_items_modal.php';  // Issue / Borrow ng isa o maraming item ?>
<?php endif; ?>
<?php include __DIR__ . '/includes/inv_modal.php'; ?>
<?php if (!empty($assetOn)): ?>
<?php include __DIR__ . '/includes/asset_modals.php';   // Change status / location / desktop ?>
<link rel="stylesheet" href="../assets/css/asset_tools.css">
<script src="../assets/js/asset_tools.js"></script>
<?php endif; ?>
<link rel="stylesheet" href="../assets/css/inventory_table.css">
<script>
/*
 * ============================================================================
 *  INVENTORY TABLE SETTINGS (para sa inv_js.php)
 * ============================================================================
 *  ANO ITO : Mga column ng bagong table, by name (hindi by number), at ang
 *            DataTables options na gagamitin ng inv_js.php sa page na ito.
 *  OUTPUT  : window.invTableOptions
 * ============================================================================
 */
// (xqr, xcode, xbrand, xmodel, xserial, xcondition = Expand lang; table_view_mode.js)
window.INVENTORY_COLUMNS = ['select','qr','xqr','xcode','item','brand','xbrand','xmodel','xserial',
                            'qty','received','status','xcondition'];
window.invTableOptions = {
    pageLength: 25,
    lengthMenu: [10, 25, 50, 100, 250, 500, 1000, 3000, 5000],
    // Checkbox column: walang sort at hindi kasama sa search. Ang pag-click sa
    // header nito ay Select all / Unselect all (assets/js/inventory_bulk.js).
    columns: INVENTORY_COLUMNS.map(name => name === 'select'
        ? { name, orderable: false, searchable: false, className: 'inv-check-cell' }
        : { name }),
    order: [[1, 'desc']],       // ID (pinakabagong item muna)
    autoWidth: false,

    // Itaas: [search sa kaliwa] .......... [Add Item sa kanan]
    // (walang "Show # entries"; nasa ibaba na iyon, sa info text)
    dom: "<'row mb-3 align-items-center g-2'<'col-lg-5'f><'col-lg-7 inv-toolbar'>>" +
         "<'row dt-row'<'col-12'tr>>" +
         "<'row mt-2 align-items-center'<'col-md-5'i><'col-md-7'p>>",

    /*
     * ------------------------------------------------------------------------
     *  INFO NA MAY PAGE-SIZE DROPDOWN
     * ------------------------------------------------------------------------
     *  ANO ITO : "[25 ▾] Showing 26 to 50 of 299 entries" - ang dropdown sa
     *            kaliwa ay ilang row bawat page (dating "Show # entries").
     *  DATA    : start, end, max (lahat), total (pagkatapos ng search),
     *            at ang lengthMenu sa itaas
     *  OUTPUT  : HTML ng info text (numero lang ang laman, walang user text)
     * ------------------------------------------------------------------------
     */
    // Ilipat sa itaas ng table:
    //   kaliwa : [search] [filter icon]
    //   kanan  : [Print] [Export CSV] [Print QR Codes] [Add Item]
    initComplete: function () {
        const wrap    = document.getElementById('inventoryTable_wrapper');
        const buttons = document.getElementById('invToolbarButtons');
        const slot    = wrap.querySelector('.inv-toolbar');
        if (buttons && slot) slot.appendChild(buttons);

        const filter = document.getElementById('invFilterDropdown');
        const label  = wrap.querySelector('.dataTables_filter label');
        if (filter && label) label.after(filter);

        const toggle = document.getElementById('invViewToggle');      // Compact / Expand
        if (toggle && filter) filter.after(toggle);
    },

    infoCallback: function (settings, start, end, max, total) {
        const api = this.api();
        const len = api.page.len();
        const sizes = settings.aLengthMenu.flat ? settings.aLengthMenu.flat() : settings.aLengthMenu;
        const options = [...new Set(sizes)].filter(n => n > 0).map(n =>
            `<option value="${n}"${n === len ? ' selected' : ''}>${n}</option>`).join('');
        const select = `<select class="form-select form-select-sm inv-len-select" aria-label="Rows per page">${options}</select>`;

        // [25 ▾] Showing 26 to 50 of 299 entries
        if (total === 0) {
            return `${select} No entries`;
        }
        const filtered = total !== max ? ` <span class="text-muted">(filtered from ${max})</span>` : '';
        return `${select} Showing ${start} to ${end} of ${total} entries${filtered}`;
    },
    language: {
        search: '',
        searchPlaceholder: 'Search items, codes, serials...',
        emptyTable: 'No items found'
    }
};
</script>
<script src="../assets/js/table_view_mode.js"></script>
<script src="../assets/js/assets_page.js"></script>
<!-- Groups: buod ng bawat group (bago ang DataTable) + bukas/sara ng mga unit -->
<script src="../assets/js/inventory_groups.js"></script>
<?php include __DIR__ . '/includes/inv_js.php'; ?>
<script src="../assets/js/inventory_table.js"></script>
<script>window.INV_CAN_DELETE = <?= json_encode(($_SESSION['user_type'] ?? '') === 'admin') ?>;
// ASSET LEDGER (asset_ledger.php): Archive sa halip na Delete; Archive view = status=archived
window.INV_ASSET_ON = <?= json_encode(!empty($assetOn)) ?>;
// TAB (inv_sql.php): equipment | consumables | all. Ang bagong / binagong item na
// hindi bagay sa tab ay inaalis sa table at sinasabi kung saang tab ito makikita
window.INV_KIND = <?= json_encode($filterKind) ?>;
window.INV_ARCHIVE_VIEW = <?= json_encode(!empty($assetOn) && $filterStatus === 'archived') ?>;</script>
<script src="../assets/js/inventory_bulk.js"></script>
<script>
// Pagpili sa dropdown sa "[25 ▾] Showing ..." -> ilang row bawat page
document.addEventListener('change', function (e) {
    if (e.target.classList.contains('inv-len-select') && window.inventoryTable) {
        window.inventoryTable.page.len(parseInt(e.target.value, 10)).draw();
    }
});
</script>
<!--// $(document).ready(function() {

// // SELECT2
// $('.searchable').select2({
//     placeholder: "Select option",
//     allowClear: true,
//     width: '100%'
// }); -->
<!-- <script>
function printInventory() {

    let table = document.getElementById("inventoryTable").outerHTML;

    let printWindow = window.open('', '', 'width=1000,height=700');

    printWindow.document.write(`
        <html>
        <head>
            <title>Inventory Report</title>
            <style>
                body{
                    font-family: Arial;
                    padding:20px;
                }
                h2{
                    text-align:center;
                    margin-bottom:20px;
                }
                table{
                    width:100%;
                    border-collapse:collapse;
                }
                th, td{
                    border:1px solid #000;
                    padding:8px;
                    text-align:left;
                }
                th{
                    background:#f2f2f2;
                }
            </style>
        </head>
        <body>

        <h2>Inventory Report</h2>

        ${table}

        </body>
        </html>
    `);

    printWindow.document.close();
    printWindow.print();
}
</script> -->
<script>
/*
 * ============================================================================
 *  invReportRows(rows)
 * ============================================================================
 *  ANO ITO : Mga row na isasama sa Print / Export CSV / Print QR Codes.
 *  DATA    : rows - array ng <tr> (hal. mga napili sa bulk bar); kapag wala,
 *            LAHAT ng naka-filter / naka-search na row (lahat ng page).
 *  OUTPUT  : array ng <tr>
 * ============================================================================
 */
function invReportRows(rows) {
    if (Array.isArray(rows)) return rows;
    // Mga unit (kasama ang nasa loob ng group), hindi ang row ng group
    if (window.invUnits) return window.invUnits({ search: 'applied', order: 'applied' });
    if (window.inventoryTable) {
        return window.inventoryTable.rows({ search: 'applied', order: 'applied' }).nodes().toArray();
    }
    return Array.from(document.querySelectorAll("#inventoryTable tbody tr"));
}
</script>
<script>
function printInventory(rowsArg) {

    const rows = invReportRows(rowsArg);

    // helper to mimic nl2br(htmlspecialchars())
    function formatDescription(text) {
        if (!text) return "";

        const div = document.createElement("div");
        div.innerText = text; // escapes HTML like htmlspecialchars

        return div.innerHTML.replace(/\n/g, "<br>"); // nl2br
    }

    let html = `
    <h2 style="text-align:center;">Inventory Report</h2>

    <table border="1" cellspacing="0" cellpadding="6" width="100%">
    <thead>
        <tr>
            <th>Code</th>
            <th>Item</th>
            <th>Brand</th>
            <th>Model</th>
            <th>Serial</th>
            <th>Description / Specifications</th>
            <th>Qty</th>
            <th>Date Received</th>
      
        </tr>
    </thead>
    <tbody>
    `;

    rows.forEach(row => {

        const code = row.dataset.code || "";
        const item = row.dataset.name || "";
        const brand = row.dataset.brand || "";
        const model = row.dataset.model || "";
        const serial = row.dataset.serial || "";
        const desc = row.dataset.desc || "";
        const qty = row.dataset.qty || "";
        const received = row.dataset.received || "";

        const cpu = row.dataset.cpu || "";
        const ram = row.dataset.ram || "";
        const rom = row.dataset.rom || "";
        const motherboard = row.dataset.motherboard || "";
        const os = row.dataset.os || "";
        const key = row.dataset.key || "";
        const antivirus = row.dataset.antivirus || "";
        const compname = row.dataset.compname || "";

        const status = row.dataset.status || "";

        // format description like PHP nl2br(htmlspecialchars())
        let description = formatDescription(desc);

        if (cpu || ram || rom || motherboard || os || key || antivirus || compname) {
            description += `
            <br><b>Specifications:</b>
            ${cpu ? `<br>CPU: ${cpu}` : ""}
            ${ram ? `<br>RAM: ${ram}` : ""}
            ${rom ? `<br>ROM: ${rom}` : ""}
            ${motherboard ? `<br>Motherboard: ${motherboard}` : ""}
            ${os ? `<br>OS: ${os}` : ""}
            ${key ? `<br>Key: ${key}` : ""}
            ${antivirus ? `<br>Antivirus: ${antivirus}` : ""}
            ${compname ? `<br>Computer Name: ${compname}` : ""}
            `;
        }

        html += `
        <tr>
            <td>${code}</td>
            <td>${item}</td>
            <td>${brand}</td>
            <td>${model}</td>
            <td>${serial}</td>
            <td>${description}</td>
            <td>${qty}</td>
            <td>${received}</td>
        </tr>
        `;
    });

    html += "</tbody></table>";

    const win = window.open("", "", "width=1200,height=700");

    win.document.write(`
    <html>
    <head>
        <title>Inventory Report</title>
        <style>
            body{font-family:Arial;padding:20px}
            h2{text-align:center;margin-bottom:20px}
            table{border-collapse:collapse;width:100%;font-size:12px}
            th,td{
                border:1px solid #000;
                padding:6px;
                text-align:left;
                vertical-align:top;
            }
            th{background:#eee}
        </style>
    </head>
    <body>
        ${html}
    </body>
    </html>
    `);

    win.document.close();
    win.print();
}
</script>
<!-- print qr -->
 <script>
function printQRStickers(rowsArg) {

    const rows = invReportRows(rowsArg);

    let content = "";

    rows.forEach(row => {

        const qr = row.dataset.qr;
        const code = row.dataset.code || "";
        const name = row.dataset.name || "";

        if (!qr) return;

        content += `
        <div class="sticker">
            <img src="inventory/${qr}" class="qr">
            <div class="label">
                <strong>${code}</strong><br>
                ${name}
            </div>
        </div>
        `;
    });

    const win = window.open("", "", "");

    win.document.write(`
    <html>
    <head>
        <title>QR Stickers</title>
        <style>
            @page {
                size: 6in 6in;
                margin: 0;
            }

            body {
                margin: 0;
                padding: 0;
                font-family: Arial;
            }

            .sticker {
                width: 6in;
                height: 6in;
                display: flex;
                flex-direction: column;
                justify-content: center;
                align-items: center;
                text-align: center;
                border: 1px solid black;
            }

            .qr {
                width: 4in;
                height: 4in;
                object-fit: contain;
            }

            .label {
                margin-top: 5px;
                font-size: 45px;
            }
        </style>
    </head>
    <body>
        ${content}
    </body>
    </html>
    `);

    win.document.close();
    win.print();
}
</script>
<!-- Export CSV -->
<script>
function exportInventoryCSV(rowsArg) {
    if (window.itsmPermGuard && !window.itsmPermGuard('assets.export')) return;   // Permissions: Export
    const rows = invReportRows(rowsArg);

    // Header for CSV
    const headers = ["Code", "Item", "Brand", "Model", "Serial", "Description / Specifications", "Qty", "Date Received"];
    const csv = [headers.join(",")];

    rows.forEach(row => {
        const code = `"${row.dataset.code || ""}"`;
        const item = `"${row.dataset.name || ""}"`;
        const brand = `"${row.dataset.brand || ""}"`;
        const model = `"${row.dataset.model || ""}"`;
        const serial = `"${row.dataset.serial || ""}"`;

        let description = row.dataset.desc || "";

        const cpu = row.dataset.cpu || "";
        const ram = row.dataset.ram || "";
        const rom = row.dataset.rom || "";
        const motherboard = row.dataset.motherboard || "";
        const os = row.dataset.os || "";
        const key = row.dataset.key || "";
        const antivirus = row.dataset.antivirus || "";
        const compname = row.dataset.compname || "";

        if (cpu || ram || rom || motherboard || os || key || antivirus || compname) {
            description += `\nSpecifications:`;
            if(cpu) description += ` CPU: ${cpu}`;
            if(ram) description += ` RAM: ${ram}`;
            if(rom) description += ` ROM: ${rom}`;
            if(motherboard) description += ` Motherboard: ${motherboard}`;
            if(os) description += ` OS: ${os}`;
            if(key) description += ` Key: ${key}`;
            if(antivirus) description += ` Antivirus: ${antivirus}`;
            if(compname) description += ` Computer Name: ${compname}`;
        }

        description = `"${description.replace(/"/g, '""')}"`; // escape double quotes for CSV

        const qty = `"${row.dataset.qty || ""}"`;
        const received = `"${row.dataset.received || ""}"`;

        csv.push([code, item, brand, model, serial, description, qty, received].join(","));
    });

    // Create a Blob and download
    const blob = new Blob([csv.join("\n")], { type: "text/csv;charset=utf-8;" });
    const link = document.createElement("a");
    link.href = URL.createObjectURL(blob);
    link.download = `inventory_export_${new Date().toISOString().slice(0,10)}.csv`;
    link.click();
}
</script>

<?php // Add New Item pop-up (form + autocomplete)
include __DIR__ . '/includes/add_item_modal.php'; ?>
