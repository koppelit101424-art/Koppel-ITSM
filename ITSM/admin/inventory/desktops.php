<?php
/*
 * ============================================================================
 *  DESKTOPS PAGE
 * ============================================================================
 *  ANO ITO : Listahan ng desktops: QR, User, Department, Position, PC Name.
 *            Lahat ng gawain ay pop-up + AJAX (walang reload):
 *              click ng row  -> Details (may ‹ › para sa susunod na row)
 *              Add Desktop   -> form pop-up
 *              Edit          -> form pop-up (mula sa Details o right-click)
 *              Re/assign     -> pop-up; isa o maraming napiling desktop
 *            May checkbox bawat row para sa bulk actions (ibabang bar).
 *            Itaas: header, stat cards (All / Assigned / Unassigned / No QR;
 *            click = filter), area chips; skeleton habang nag-iinit ang table.
 *
 *  GAMIT   : index.php?page=inventory/desktops
 *              &add_desktop=1      -> bukas agad ang Add pop-up
 *              &edit_desktop=5     -> bukas agad ang Edit ng desktop 5
 *              &assign_desktop=5   -> bukas agad ang Re/assign ng desktop 5
 *
 *  DATA    : includes/desktop_row.php (query + HTML ng row),
 *            desktop_area_tb (area filter)
 *
 *  OUTPUT  : HTML ng page. Galaw: assets/js/desktops.js (table),
 *            assets/js/desktops_page.js (stat cards), assets/js/assets_page.js (skeleton)
 *            CSS: inventory_table.css, desktops.css, assets_page.css
 * ============================================================================
 */
include __DIR__ . '/../../includes/auth.php';
include __DIR__ . '/../../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module): bawal tingnan -> lock, walang data
require_once __DIR__ . '/../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
if (!perm_allowed($conn, 'desktops.view', true)) {
    echo perm_page_lock('desktops.view', 'the desktops');
    return;
}
require_once __DIR__ . '/includes/desktop_row.php';

$result = $conn->query(desktop_base_sql() . ' ORDER BY d.desktop_id DESC');

// Area filter: lahat ng area + ilang desktop bawat isa
$areaResult = $conn->query('
    SELECT a.area, COUNT(d.desktop_id) AS total
    FROM desktop_area_tb a
    LEFT JOIN desktop_tb d ON d.desktop_area_id = a.desktop_area_id
    GROUP BY a.desktop_area_id, a.area
    ORDER BY a.desktop_area_id ASC
');
$totalDesktops = $result ? $result->num_rows : 0;

// Bilang para sa stat cards (binibilang ulit ng desktops_page.js kapag may nabago)
$dskC = $conn->query('SELECT COUNT(*) AS total,
                             COUNT(DISTINCT ud.desktop_id) AS assigned,
                             SUM(q.desktop_id IS NULL) AS noqr
                      FROM desktop_tb d
                      LEFT JOIN (SELECT DISTINCT desktop_id FROM user_desktop_tb) ud ON ud.desktop_id = d.desktop_id
                      LEFT JOIN (SELECT DISTINCT desktop_id FROM qr_desktop_tb) q ON q.desktop_id = d.desktop_id')->fetch_assoc();
$dskStats = [
    ''           => ['All desktops', (int) $dskC['total'],                          'fa-desktop',        'navy',  'Every desktop in the list'],
    'assigned'   => ['Assigned',     (int) $dskC['assigned'],                       'fa-user-check',     'green', 'Has a user'],
    'unassigned' => ['Unassigned',   (int) $dskC['total'] - (int) $dskC['assigned'], 'fa-user-slash',     'amber', 'No user yet'],
    'noqr'       => ['No QR code',   (int) $dskC['noqr'],                           'fa-qrcode',         'red',   'Needs a QR sticker (use Generate QR)'],
];
?>
<link rel="stylesheet" href="../assets/css/inventory_table.css">
<link rel="stylesheet" href="../assets/css/desktops.css">
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<link rel="stylesheet" href="../assets/css/assets_page.css">

<!-- ===== HEADER ===== -->
<div class="ap-head">
    <span class="ap-head-icon"><i class="fa-solid fa-desktop"></i></span>
    <div class="min-w-0">
        <h4 class="ap-title">Desktops</h4>
        <div class="ap-sub">Company PCs, who uses them, and their specs. Click a card or an area to filter the list.</div>
    </div>
</div>

<!-- ===== STAT CARDS (filter sa table; desktops_page.js) ===== -->
<div class="ap-stats ap-stats-4" role="group" aria-label="Filter desktops">
    <?php foreach ($dskStats as $key => [$label, $n, $icon, $tone, $hint]): ?>
    <button type="button" class="ap-stat ap-tone-<?= $tone ?><?= $key === '' ? ' active' : '' ?>" data-dsk-stat="<?= $key ?>" title="<?= htmlspecialchars($hint, ENT_QUOTES) ?>" aria-pressed="<?= $key === '' ? 'true' : 'false' ?>">
        <span class="ap-stat-ico"><i class="fa-solid <?= $icon ?>"></i></span>
        <span class="min-w-0 text-start">
            <span class="ap-stat-n" data-dsk-count="<?= $key ?>"><?= number_format($n) ?></span>
            <span class="ap-stat-label"><?= htmlspecialchars($label) ?></span>
        </span>
        <?php if ($key === 'noqr'): ?><span class="ap-stat-flag<?= $n ? '' : ' d-none' ?>" aria-hidden="true"></span><?php endif; ?>
    </button>
    <?php endforeach; ?>
</div>

<!-- ===== AREA FILTER (desktops.js; puwedeng marami) ===== -->
<div class="dsk-areas ap-types" role="group" aria-label="Filter by area">
    <button type="button" class="dsk-area active" data-area="">
        All areas <span class="dsk-area-count"><?= $totalDesktops ?></span>
    </button>
    <?php while ($areaResult && $a = $areaResult->fetch_assoc()): ?>
        <button type="button" class="dsk-area" data-area="<?= htmlspecialchars($a['area'], ENT_QUOTES) ?>">
            <?= htmlspecialchars($a['area']) ?> <span class="dsk-area-count"><?= (int) $a['total'] ?></span>
        </button>
    <?php endwhile; ?>
</div>

<div class="card ap-card mb-4" data-table="desktopTable">
    <div class="card-header d-none">

        <!-- Compact / Expand: inililipat ng desktops.js sa tabi ng search -->
        <button type="button" class="inv-icon-btn inv-view-toggle" id="dskViewToggle" data-view-for="desktopTable"
                aria-label="Expand table" title="Expand table (show all columns)">
            <i class="bi bi-arrows-angle-expand"></i>
        </button>

        <!-- Inililipat ng desktops.js sa kanan ng search bar -->
        <div id="dskToolbarButtons" class="d-flex flex-wrap gap-2 justify-content-end">
            <button type="button" id="dskQrBtn" data-perm="desktops.qr" class="btn btn-sm btn-outline-secondary" title="Create QR codes for desktops that have none">
                <span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span>
                <i class="fas fa-qrcode me-1"></i> Generate QR
            </button>
            <button type="button" id="dskExportBtn" data-perm="desktops.export" class="btn btn-sm btn-outline-secondary">
                <i class="fas fa-file-csv me-1"></i> Export CSV
            </button>
            <button type="button" id="dskAddBtn" data-perm="desktops.create" class="btn btn-sm btn-primary">
                <i class="fas fa-plus me-1"></i> Add Desktop
            </button>
        </div>
    </div>

    <div class="card-body">
        <?php include __DIR__ . '/includes/table_skeleton.php';   // skeleton habang nag-iinit ang table ?>

        <!--
          ======================================================================
           DESKTOP TABLE
          ======================================================================
           ANO ITO : select | QR | User | Department | Position | PC Name
                     Nakatago: id (default na sort, pinakabago muna),
                     area (para sa area filter), specs (para sa search:
                     CPU, RAM, IP, MAC, tag, atbp.)
           DATA    : desktop_row_html() bawat row
          ======================================================================
        -->
        <div class="table-responsive ap-table-wrap">
            <table id="desktopTable" class="table inv-table dsk-table align-middle" data-view="compact">
                <thead>
                    <tr>
                        <th class="inv-check-cell">
                            <input type="checkbox" class="form-check-input" id="dskCheckAll"
                                   aria-label="Select all desktops" title="Select all (filtered)">
                        </th>
                        <th>ID</th>
                        <th>QR</th>
                        <th>User</th>
                        <th>Department</th>
                        <th>Position</th>
                        <th>PC Name</th>
                        <th class="inv-xcol">Area</th>
                        <th class="inv-xcol">CPU</th>
                        <th class="inv-xcol">RAM</th>
                        <th class="inv-xcol">ROM</th>
                        <th class="inv-xcol">IP</th>
                        <th class="inv-xcol">MAC</th>
                        <th>Area</th>
                        <th>Specs</th>
                    </tr>
                </thead>
                <tbody>
                    <?php while ($result && $row = $result->fetch_assoc()): ?>
                        <?= desktop_row_html($row) ?>
                    <?php endwhile; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/desktop_modal.php'; ?>
<script src="../assets/js/table_view_mode.js"></script>
<script src="../assets/js/assets_page.js"></script>
<?php if (!empty($dskAssetOn)): ?>
<link rel="stylesheet" href="../assets/css/asset_tools.css">
<script src="../assets/js/asset_tools.js"></script>
<?php endif; ?>
<script src="../assets/js/desktops.js"></script>
<script src="../assets/js/desktops_page.js"></script>
