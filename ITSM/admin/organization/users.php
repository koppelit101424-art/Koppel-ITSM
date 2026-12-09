<?php
/*
 * ============================================================================
 *  USERS PAGE - TABLE, FILTERS, SEARCH, SORT, POP-UP FORMS
 * ============================================================================
 *  ANO ITO : Listahan ng lahat ng user account (kapareho ng disenyo ng ibang
 *            table: Credentials, Inventory):
 *              - Company chips sa itaas (puwedeng marami; may bilang)
 *              - Search: pangalan, Emp ID, email, position, department...
 *              - Filter icon (tabi ng search): Department, Area, User type,
 *                Date hired, Email (may / wala)
 *              - ☐ bawat row + bulk bar sa ibaba: Print, Export, Enable,
 *                Disable, Delete ng mga napili
 *              - ▾ sa header ng "Status": Active / Resigned / Disabled (may bilang)
 *              - Sort: click sa header
 *              - ⤢ / ⤡: Compact (Name, Position, Department, Company, Status)
 *                o Expand (+ Emp ID, Email, Area, Type, Date Hired)
 *              - Click sa row: Profile (parang social media); ⋮ > Account details
 *              - ⋮ / right-click: Details, Edit, Change password,
 *                Enable / Disable, Delete
 *              - Add / Edit / Change password: pop-up (walang lipat ng page)
 *                (?add_user=1, ?edit_user=5, ?pw_user=5 = bukas agad ang pop-up)
 *              - Export CSV / Print: ang naka-filter (lahat ng page)
 *
 *  GAMIT   : index.php?page=organization/users
 *
 *  DATA    : user_tb (includes/user_data.php)
 *            AJAX: user_get, user_check_empid, user_save, user_password,
 *                  user_status, user_delete (includes/user_api.php)
 *
 *  OUTPUT  : HTML ng page. Galaw: assets/js/users.js,
 *            itsura: assets/css/inventory_table.css + users.css
 * ============================================================================
 */
include __DIR__ . '/../../includes/auth.php';
include __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../shared/helpers/permissions.php';
require_once __DIR__ . '/includes/user_data.php';

// Bawal tingnan (kapag naka-ON ang Organization sa Permissions): walang data
if (!perm_allowed($conn, 'users.view', true)) {
    echo perm_page_lock('users.view', 'the users');
    return;
}
$isAdmin = ($_SESSION['user_type'] ?? '') === 'admin';
// Edit / Password / Status / Delete: admin lang (dati). Kapag naka-ON ang Organization,
// ipinapakita sa lahat pero naka-gray (data-perm) para sa walang permission.
$showActions = $isAdmin || perm_is_enforced($conn, 'users.edit') || perm_is_enforced($conn, 'users.delete') || perm_is_enforced($conn, 'users.password');

$users = [];
$res = $conn->query('SELECT user_id, emp_id, fullname, position, email, department, company, area, user_type,
                            date_hired, date_resigned, is_active FROM user_tb ORDER BY fullname');
$extras = user_extras($conn);                                      // dagdag na positions / departments
while ($res && $r = $res->fetch_assoc()) {
    $r['extra_pos']  = $extras[(int) $r['user_id']]['pos'] ?? [];
    $r['extra_dept'] = $extras[(int) $r['user_id']]['dept'] ?? [];
    $users[] = $r;
}
$lists = user_lists($conn);
$e = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);

// Bilang bawat company (chips) at bawat status (▾ ng Status)
$compCount = [];
foreach ($users as $u) {
    $c = trim((string) $u['company']) ?: '(none)';
    $compCount[$c] = ($compCount[$c] ?? 0) + 1;
}
uksort($compCount, static fn($a, $b) => $compCount[$b] <=> $compCount[$a] ?: strcasecmp($a, $b));
?>
<link rel="stylesheet" href="../assets/css/inventory_table.css">
<link rel="stylesheet" href="../assets/css/users.css">
<link rel="stylesheet" href="../assets/css/user_profile.css"><!-- ‹ › ng pop-up (kasama rin sa admin) -->
<link rel="stylesheet" href="../assets/css/assets_page.css">
<link rel="stylesheet" href="../assets/css/users_page.css">

<!--
  ============================================================================
   HEADER + DIRECTORY OVERVIEW (simple, navy at gray)
  ============================================================================
   ANO ITO : Mga bilang ng tao sa system (click = filter) at bar ayon sa
             company (pumalit sa company chips; puwedeng marami).
             Galing sa mga row ng table (users_page.js): data-status, data-type,
             data-company, data-hired, data-has-email. Sumusunod pagka-save.
  ============================================================================
-->
<div class="ap-head">
    <span class="ap-head-icon"><i class="fa-solid fa-users"></i></span>
    <div class="min-w-0">
        <h4 class="ap-title">Users</h4>
        <div class="ap-sub">Everyone who can log in to the ITSM. Click a number to filter, or a user to open the profile.</div>
    </div>
</div>

<div class="uo-stats" role="group" aria-label="Quick filters">
    <button type="button" class="uo-stat" data-uo="all"><span class="uo-ico"><i class="fa-solid fa-users"></i></span><span><b data-uo-n="all">—</b><small>All users</small></span></button>
    <button type="button" class="uo-stat" data-uo="active"><span class="uo-ico"><i class="fa-solid fa-user-check"></i></span><span><b data-uo-n="active">—</b><small>Active</small></span></button>
    <button type="button" class="uo-stat" data-uo="resigned"><span class="uo-ico"><i class="fa-solid fa-user-clock"></i></span><span><b data-uo-n="resigned">—</b><small>Resigned</small></span></button>
    <button type="button" class="uo-stat" data-uo="disabled"><span class="uo-ico"><i class="fa-solid fa-user-slash"></i></span><span><b data-uo-n="disabled">—</b><small>Disabled</small></span></button>
    <button type="button" class="uo-stat" data-uo="admin"><span class="uo-ico"><i class="fa-solid fa-user-shield"></i></span><span><b data-uo-n="admin">—</b><small>IT admins</small></span></button>
    <button type="button" class="uo-stat" data-uo="new"><span class="uo-ico"><i class="fa-solid fa-user-plus"></i></span><span><b data-uo-n="new">—</b><small>Hired in 30 days</small></span></button>
    <button type="button" class="uo-stat uo-warn" data-uo="noemail"><span class="uo-ico"><i class="fa-solid fa-envelope-open"></i></span><span><b data-uo-n="noemail">—</b><small>No email</small></span></button>
</div>

<section class="uo-card">
    <div class="uo-card-head">
        <span class="uo-title">By company</span>
        <span class="uo-hint">Click to filter; pick more than one to compare</span>
    </div>
    <div class="uo-bar" id="uoBar" role="img" aria-label="Users by company"></div>
    <div class="uo-legend" id="uoLegend"></div>
</section>

<div class="card ap-card mb-4 usr-page" data-table="usersTable">
    <div class="card-header d-none"><!-- laman: inililipat ng users.js sa toolbar ng table -->

        <!-- Filter icon: inililipat ng users.js sa tabi ng search -->
        <div class="dropdown" id="usrFilterWrap">
            <button type="button" class="inv-icon-btn position-relative" id="usrFilterBtn" data-bs-toggle="dropdown"
                    data-bs-auto-close="outside" aria-expanded="false" aria-label="More filters" title="More filters">
                <i class="bi bi-funnel"></i><span class="inv-filter-dot d-none" id="usrFilterDot"></span>
            </button>
            <div class="dropdown-menu shadow-sm p-3 usr-filter-menu">
                <div class="row g-2">
                    <div class="col-12">
                        <label class="form-label" for="usrFDepartment">Department</label>
                        <select class="form-select form-select-sm usr-f" id="usrFDepartment" data-f="department" data-label="Department">
                            <option value="">All departments</option>
                            <?php foreach ($lists['department'] as $v): ?><option value="<?= $e($v) ?>"><?= $e($v) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label" for="usrFArea2">Area</label>
                        <select class="form-select form-select-sm usr-f" id="usrFArea2" data-f="area" data-label="Area">
                            <option value="">All areas</option>
                            <?php foreach ($lists['area'] as $v): ?><option value="<?= $e($v) ?>"><?= $e($v) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label" for="usrFType2">User type</label>
                        <select class="form-select form-select-sm usr-f" id="usrFType2" data-f="type" data-label="Type">
                            <option value="">All types</option>
                            <?php foreach (user_types() as $k => $t): ?><option value="<?= $e($k) ?>"><?= $e($t) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label" for="usrFFrom">Hired from</label>
                        <input type="date" class="form-control form-control-sm usr-f" id="usrFFrom" data-f="from" data-label="Hired from">
                    </div>
                    <div class="col-6">
                        <label class="form-label" for="usrFTo">Hired to</label>
                        <input type="date" class="form-control form-control-sm usr-f" id="usrFTo" data-f="to" data-label="Hired to">
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="usrFEmailF">Email</label>
                        <select class="form-select form-select-sm usr-f" id="usrFEmailF" data-f="email" data-label="Email">
                            <option value="">Any</option>
                            <option value="with">With an email</option>
                            <option value="without">Without an email</option>
                        </select>
                    </div>
                </div>
                <hr class="my-2">
                <button type="button" class="btn btn-sm btn-link px-0 usr-clear-all">Clear all filters</button>
            </div>
        </div>

        <!-- Compact / Expand (tabi ng filter icon) -->
        <button type="button" class="inv-icon-btn inv-view-toggle" id="usrViewToggle" data-view-for="usersTable"
                aria-label="Expand table" title="Expand table (show all columns)">
            <i class="bi bi-arrows-angle-expand"></i>
        </button>

        <!-- Inililipat ng users.js sa kanan ng search bar -->
        <div id="usrToolbarButtons" class="d-flex flex-wrap gap-2 justify-content-end align-items-center">
            <div id="usrChips" class="d-flex flex-wrap gap-1 align-items-center"></div>
            <?php if ($isAdmin): ?>
            <button type="button" id="usrIntegBtn" class="btn btn-sm btn-outline-secondary" title="Active Directory sign-in and database access check">
                <i class="bi bi-plug me-1"></i> Integrations
            </button>
            <?php endif; ?>
            <button type="button" id="usrPrintBtn" data-perm="users.export" class="btn btn-sm btn-outline-secondary" title="Print the users shown (filters applied)">
                <i class="bi bi-printer me-1"></i> Print
            </button>
            <button type="button" id="usrExportBtn" data-perm="users.export" class="btn btn-sm btn-outline-secondary" title="Export the users shown (filters applied) to CSV">
                <i class="fas fa-file-csv me-1"></i> Export CSV
            </button>
            <button type="button" id="usrAddBtn" data-perm="users.create" class="btn btn-sm btn-primary">
                <i class="fas fa-plus me-1"></i> Add User
            </button>
        </div>
    </div>

    <div class="card-body">
        <?php include __DIR__ . '/../inventory/includes/table_skeleton.php';   // skeleton habang nag-iinit ang table ?>
        <div class="uo-focus d-none" id="uoFocus">
            <span>Showing</span>
            <button type="button" class="uo-focus-chip" id="uoFocusChip" title="Show all again"><b></b><i class="fa-solid fa-xmark"></i></button>
        </div>

        <!-- COMPANY CHIPS (nakatago): ang "By company" bar sa itaas na ang pinipindot; "switch" pa rin ng users.js -->
        <div class="usr-chips-row d-none" role="group" aria-label="Filter by company" aria-hidden="true">
            <button type="button" class="usr-chip active" data-comp="">All <span class="usr-chip-count"><?= count($users) ?></span></button>
            <?php foreach ($compCount as $name => $n): ?>
                <button type="button" class="usr-chip" data-comp="<?= $e($name) ?>"><i class="bi bi-building"></i><?= $e($name) ?> <span class="usr-chip-count"><?= (int) $n ?></span></button>
            <?php endforeach; ?>
        </div>

        <!--
          ======================================================================
           USERS TABLE
          ======================================================================
           ANO ITO : ☐ | ID (nakatago) | Name | Emp ID | Email | Position | Department |
                     Company | Area | Type | Date Hired | Status ▾ | ⋮ | search (nakatago)
           DATA    : user_row_html() bawat row (includes/user_data.php)
          ======================================================================
        -->
        <div class="table-responsive ap-table-wrap">
            <table id="usersTable" class="table inv-table usr-table align-middle w-100" data-view="compact">
                <thead>
                    <tr>
                        <th class="inv-check-cell">
                            <input type="checkbox" class="form-check-input" id="usrCheckAll" aria-label="Select all users" title="Select all (filtered)">
                        </th>
                        <th>ID</th>
                        <th>Name</th>
                        <th class="inv-xcol">Emp ID</th>
                        <th class="inv-xcol">Email</th>
                        <th>Position</th>
                        <th>Department</th>
                        <th>Company</th>
                        <th class="inv-xcol">Area</th>
                        <th class="inv-xcol">Type</th>
                        <th class="inv-xcol">Date Hired</th>
                        <th>
                            <span class="inv-th">
                                <span class="inv-th-label">Status</span>
                                <span class="dropdown inv-col-switch">
                                    <button type="button" class="inv-col-toggle usr-status-toggle" aria-expanded="false"
                                            aria-label="Filter by status" title="Filter by status">
                                        <i class="bi bi-chevron-down"></i>
                                    </button>
                                    <ul class="dropdown-menu dropdown-menu-end shadow-sm usr-status-menu">
                                        <li><button type="button" class="dropdown-item usr-st active" data-st="">Any status <span class="usr-opt-n"></span></button></li>
                                        <li><hr class="dropdown-divider"></li>
                                        <li><button type="button" class="dropdown-item usr-st" data-st="active">Active <span class="usr-opt-n"></span></button></li>
                                        <li><button type="button" class="dropdown-item usr-st" data-st="resigned">Resigned <span class="usr-opt-n"></span></button></li>
                                        <li><button type="button" class="dropdown-item usr-st" data-st="disabled">Disabled <span class="usr-opt-n"></span></button></li>
                                    </ul>
                                </span>
                            </span>
                        </th>
                        <th class="usr-act-cell"><span class="visually-hidden">Actions</span></th>
                        <th>Search</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $u): ?>
                        <?= user_row_html($u, $showActions) ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/user_modals.php'; ?>

<script>window.USR_ME = <?= (int) ($_SESSION['user_id'] ?? 0) ?>; window.USR_ACTIONS = <?= $showActions ? 'true' : 'false' ?>;</script>
<script src="../assets/js/table_view_mode.js"></script>
<script src="../assets/js/assets_page.js"></script>
<script src="../assets/js/users.js"></script>
<?php if ($isAdmin): ?><script src="../assets/js/users_integrations.js"></script><?php endif; ?>
<script src="../assets/js/users_page.js"></script>
