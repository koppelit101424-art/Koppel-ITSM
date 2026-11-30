<?php
/*
 * ============================================================================
 *  CREDENTIALS PAGE - TABLE, FILTERS, SEARCH, SORT
 * ============================================================================
 *  ANO ITO : Listahan ng mga account / login ng IT (parang password vault):
 *              - Category chips sa itaas (Firewall, CCTV / NVR, Printer...)
 *                -> puwedeng pumili ng marami; may bilang bawat isa
 *              - Search: system, description, username, link, remarks...
 *              - Filter icon (tabi ng search): may link / recovery email /
 *                remarks lang
 *              - ▾ sa header ng "Last Updated": filter ayon sa kailan huling
 *                binago (30 araw ... 1+ taon) at kung sino; may bilang ang
 *                bawat option (disabled kapag 0)
 *              - Sort: click sa header (System, Category, Username, Link,
 *                Recovery Email, Last Updated)
 *              - Password: nakatago; 👁 = ipakita (kusang tatago ulit
 *                pagkalipas ng 30 segundo), ⧉ = kopyahin. Kinukuha lang ito
 *                sa server kapag pinindot (wala sa HTML ng page) at nilo-log.
 *              - ⤢ / ⤡ (tabi ng filter): Compact (System, Category, Link,
 *                Last Updated) o Expand (lahat ng column); natatandaan
 *              - Click sa row: Details pop-up (AJAX; ‹ › sa susunod na row)
 *              - Add / Edit / Delete: sa pop-up din, walang lipat ng page
 *                (?add_cred=1 / ?edit_cred=5 = bukas agad ang pop-up)
 *              - ⋮ o right-click sa row: Details, Open link, Copy username /
 *                password, Edit / Delete (admin)
 *
 *            Itaas (password vault style): header, VAULT HEALTH (freshness
 *            bar ng password: <6 buwan / 6-12 buwan / 1+ taon) at NEEDS
 *            ATTENTION (1+ taon, walang recovery email, walang link);
 *            click = filter. Skeleton habang nag-iinit ang table.
 *            Galaw: assets/js/credentials_page.js ; itsura: credentials_page.css
 *
 *  GAMIT   : index.php?page=inventory/credentials
 *
 *  DATA    : credential_tb (includes/credential_data.php)
 *            AJAX: credential_secret, export_credentials, import_credentials
 *                  (includes/credential_api.php)
 *
 *  OUTPUT  : HTML ng page. Galaw: assets/js/credentials.js,
 *            itsura: assets/css/inventory_table.css + credentials.css
 * ============================================================================
 */
require_once __DIR__ . '/credential_data.php';
require_once __DIR__ . '/../../../shared/helpers/permissions.php';

// Bawal tingnan (kapag naka-ON ang Credentials sa Permissions): walang data na ipinapadala
if (!perm_allowed($conn, 'creds.view')) {
    echo perm_page_lock('creds.view', 'the credentials');
    return;
}

cred_schema($conn);
$isAdmin = ($_SESSION['user_type'] ?? '') === 'admin';
// Edit / Delete: admin lang (dati). Kapag naka-ON ang Credentials, ipinapakita sa
// lahat pero naka-gray (data-perm) para sa walang permission.
$showAdminActions = $isAdmin || perm_is_enforced($conn, 'creds.edit') || perm_is_enforced($conn, 'creds.delete');

$creds = [];
$res = $conn->query(cred_select_sql() . ' ORDER BY c.`system`, c.cred_id');
while ($res && $r = $res->fetch_assoc()) {
    $creds[] = $r;
}

// Bilang bawat category (para sa mga chip), sa ayos ng cred_categories()
$catCount = [];
foreach ($creds as $r) {
    $name = cred_category_info(trim((string) ($r['category'] ?? '')))[0];
    $catCount[$name] = ($catCount[$name] ?? 0) + 1;
}
$chips = [];   // lahat ng category (nakatago ang walang laman; binibilang ulit ng JS pagka-save)
foreach (array_merge(array_keys(cred_categories()), ['Uncategorized']) as $name) {
    $chips[$name] = [$catCount[$name] ?? 0, cred_category_info($name === 'Uncategorized' ? '' : $name)];
}

// Mga nag-update (para sa ▾ ng Last Updated)
$updaters = [];
foreach ($creds as $r) {
    $by = trim((string) ($r['updater_name'] ?? '')) ?: 'Unknown';
    $updaters[$by] = ($updaters[$by] ?? 0) + 1;
}
ksort($updaters, SORT_NATURAL | SORT_FLAG_CASE);
$e = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
?>
<link rel="stylesheet" href="../assets/css/inventory_table.css">
<link rel="stylesheet" href="../assets/css/credentials.css">
<link rel="stylesheet" href="../assets/css/assets_page.css">
<link rel="stylesheet" href="../assets/css/credentials_page.css">

<!--
  ============================================================================
   HEADER + VAULT HEALTH (password vault style; simple, navy at gray)
  ============================================================================
   ANO ITO : Gaano kabago ang mga password at alin ang kulang ng impormasyon.
             Galing sa mga row ng table (credentials_page.js): data-updated,
             data-has-recovery, data-has-link. Sumusunod pagka-save / import.
  ============================================================================
-->
<div class="ap-head">
    <span class="ap-head-icon"><i class="fa-solid fa-vault"></i></span>
    <div class="min-w-0">
        <h4 class="ap-title">Credentials</h4>
        <div class="ap-sub">Accounts and logins of IT systems. Passwords stay hidden until you show or copy them.</div>
    </div>
    <span class="cv-secure" title="Passwords are never part of this page; they are fetched only when you show or copy one, and each time is logged."><i class="fa-solid fa-shield-halved me-1"></i>Views and copies are logged</span>
</div>

<div class="cv-wrap">
    <!-- FRESHNESS -->
    <section class="cv-card">
        <div class="cv-title">Password freshness</div>
        <div class="cv-fresh-top">
            <span class="cv-big"><b data-cv="pct">—</b><small>%</small></span>
            <span class="cv-fresh-txt">of <b data-cv="total"><?= count($creds) ?></b> credentials were changed in the last 6 months</span>
        </div>
        <div class="cv-bar" id="cvBar" role="img" aria-label="Password age">
            <span class="cv-seg cv-s1" data-cv-w="fresh"></span><span class="cv-seg cv-s2" data-cv-w="mid"></span><span class="cv-seg cv-s3" data-cv-w="old"></span>
        </div>
        <div class="cv-legend">
            <button type="button" class="cv-leg" data-cv-when="180"><i class="cv-s1"></i>Last 6 months <b data-cv="fresh">—</b></button>
            <button type="button" class="cv-leg" data-cv-when="-180"><i class="cv-s2"></i>6+ months <b data-cv="stale">—</b></button>
            <button type="button" class="cv-leg" data-cv-when="-365"><i class="cv-s3"></i>1+ year <b data-cv="old">—</b></button>
        </div>
    </section>

    <!-- NEEDS ATTENTION -->
    <section class="cv-card">
        <div class="cv-title">Needs attention</div>
        <div class="cv-list">
            <button type="button" class="cv-item" data-cv-when="-365"><span class="cv-ico"><i class="fa-solid fa-clock-rotate-left"></i></span><span class="cv-item-txt"><b>Not changed in 1+ year</b><small>Consider rotating these passwords</small></span><b class="cv-n" data-cv="old">—</b></button>
            <button type="button" class="cv-item" data-cv-focus="norec"><span class="cv-ico"><i class="fa-solid fa-envelope-circle-check"></i></span><span class="cv-item-txt"><b>No recovery email</b><small>Hard to recover if locked out</small></span><b class="cv-n" data-cv="norec">—</b></button>
            <button type="button" class="cv-item" data-cv-focus="nolink"><span class="cv-ico"><i class="fa-solid fa-link-slash"></i></span><span class="cv-item-txt"><b>No link or host</b><small>Add where to sign in</small></span><b class="cv-n" data-cv="nolink">—</b></button>
        </div>
    </section>
</div>

<div class="card ap-card mb-4" data-table="credentialTable">
    <div class="card-header d-none"><!-- laman: inililipat ng credentials.js sa toolbar ng table -->

        <!-- Filter icon: inililipat ng credentials.js sa tabi ng search -->
        <div class="dropdown" id="credFilterWrap">
            <button type="button" class="inv-icon-btn position-relative" id="credFilterBtn" data-bs-toggle="dropdown"
                    data-bs-auto-close="outside" aria-expanded="false" aria-label="More filters" title="More filters">
                <i class="bi bi-funnel"></i><span class="inv-filter-dot d-none" id="credFilterDot"></span>
            </button>
            <div class="dropdown-menu shadow-sm p-3 cred-filter-menu">
                <div class="cred-filter-title">Show only credentials with</div>
                <div class="form-check form-switch">
                    <input class="form-check-input cred-has" type="checkbox" id="credHasLink" data-has="link">
                    <label class="form-check-label" for="credHasLink">A link or host</label>
                </div>
                <div class="form-check form-switch">
                    <input class="form-check-input cred-has" type="checkbox" id="credHasRecovery" data-has="recovery">
                    <label class="form-check-label" for="credHasRecovery">A recovery email</label>
                </div>
                <div class="form-check form-switch">
                    <input class="form-check-input cred-has" type="checkbox" id="credHasRemarks" data-has="remarks">
                    <label class="form-check-label" for="credHasRemarks">Remarks</label>
                </div>
                <hr class="my-2">
                <button type="button" class="btn btn-sm btn-link px-0 cred-clear-all">Clear all filters</button>
            </div>
        </div>

        <!-- Compact / Expand: inililipat ng credentials.js sa tabi ng filter icon
             Compact = System, Category, Link / Host, Last Updated
             Expand  = + Username, Password, Recovery Email -->
        <button type="button" class="inv-icon-btn inv-view-toggle" id="credViewToggle" data-view-for="credentialTable"
                aria-label="Expand table" title="Expand table (show all columns)">
            <i class="bi bi-arrows-angle-expand"></i>
        </button>

        <!-- Inililipat ng credentials.js sa kanan ng search bar -->
        <div id="credToolbarButtons" class="d-flex flex-wrap gap-2 justify-content-end align-items-center">
            <div id="credChips" class="d-flex flex-wrap gap-1 align-items-center"></div>
            <button type="button" id="credImportBtn" data-perm="creds.import" class="btn btn-sm btn-outline-secondary" title="Import from a CSV file (same columns as Export)">
                <i class="bi bi-upload me-1"></i> Import
            </button>
            <input type="file" id="credImportFile" accept=".csv" class="d-none">
            <button type="button" id="credExportBtn" data-perm="creds.export" class="btn btn-sm btn-outline-secondary" title="Export the credentials shown (filters applied) to CSV">
                <i class="fas fa-file-csv me-1"></i> Export CSV
            </button>
            <button type="button" id="credAddBtn" data-perm="creds.create" class="btn btn-sm btn-primary">
                <i class="fas fa-plus me-1"></i> Add Credential
            </button>
        </div>
    </div>

    <div class="card-body">
        <?php include __DIR__ . '/table_skeleton.php';   // skeleton habang nag-iinit ang table ?>
        <div class="pp-focus cv-focus d-none" id="cvFocus">
            <span>Showing</span>
            <button type="button" class="cv-focus-chip" id="cvFocusChip" title="Show all again"><b></b><i class="fa-solid fa-xmark"></i></button>
        </div>

        <!-- CATEGORY CHIPS (puwedeng marami; walang napili = All) -->
        <div class="cred-cats" role="group" aria-label="Filter by category">
            <button type="button" class="cred-cat-chip active" data-cat="">
                All <span class="cred-chip-count"><?= count($creds) ?></span>
            </button>
            <?php foreach ($chips as $name => [$count, $info]): ?>
                <button type="button" class="cred-cat-chip<?= $count ? '' : ' d-none' ?>" data-cat="<?= $e($name) ?>">
                    <i class="bi <?= $e($info[1]) ?> cred-chip-ico cred-ink-<?= $e($info[2]) ?>"></i><?= $e($name) ?>
                    <span class="cred-chip-count"><?= (int) $count ?></span>
                </button>
            <?php endforeach; ?>
        </div>

        <!--
          ======================================================================
           CREDENTIAL TABLE
          ======================================================================
           ANO ITO : ID (nakatago) | System | Category | Username | Password |
                     Link / Host | Recovery Email | Last Updated | ⋮ |
                     search text (nakatago)
           DATA    : cred_row_html() bawat row (credential_data.php)
          ======================================================================
        -->
        <div class="table-responsive ap-table-wrap">
            <table id="credentialTable" class="table inv-table cred-table align-middle w-100" data-view="compact">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>System</th>
                        <th>Category</th>
                        <th class="inv-xcol">Username</th>
                        <th class="inv-xcol">Password</th>
                        <th>Link / Host</th>
                        <th class="inv-xcol">Recovery Email</th>
                        <th>
                            <span class="inv-th">
                                <span class="inv-th-label">Last Updated</span>
                                <span class="dropdown inv-col-switch">
                                    <button type="button" class="inv-col-toggle" data-bs-toggle="dropdown" aria-expanded="false"
                                            aria-label="Filter by last updated" title="Filter by last updated">
                                        <i class="bi bi-chevron-down"></i>
                                    </button>
                                    <ul class="dropdown-menu dropdown-menu-end shadow-sm cred-upd-menu">
                                        <li class="cred-upd-intro">Show credentials by when they were last changed. The number is how many match.</li>
                                        <li><h6 class="dropdown-header">When</h6></li>
                                        <li><button type="button" class="dropdown-item cred-when active" data-when="">Any time <span class="cred-opt-n"></span></button></li>
                                        <li><button type="button" class="dropdown-item cred-when" data-when="30">Last 30 days <span class="cred-opt-n"></span></button></li>
                                        <li><button type="button" class="dropdown-item cred-when" data-when="90">Last 3 months <span class="cred-opt-n"></span></button></li>
                                        <li><button type="button" class="dropdown-item cred-when" data-when="180">Last 6 months <span class="cred-opt-n"></span></button></li>
                                        <li><button type="button" class="dropdown-item cred-when" data-when="-180">Not changed in 6+ months <span class="cred-opt-n"></span></button></li>
                                        <li><button type="button" class="dropdown-item cred-when" data-when="-365">Not changed in 1+ year <span class="cred-opt-n"></span></button></li>
                                        <li><hr class="dropdown-divider"></li>
                                        <li><h6 class="dropdown-header">Updated by</h6></li>
                                        <li><button type="button" class="dropdown-item cred-by-opt active" data-by="">Anyone <span class="cred-opt-n"></span></button></li>
                                        <?php foreach ($updaters as $name => $n): ?>
                                            <li><button type="button" class="dropdown-item cred-by-opt" data-by="<?= $e($name) ?>"><?= $e($name) ?> <span class="cred-opt-n"></span></button></li>
                                        <?php endforeach; ?>
                                    </ul>
                                </span>
                            </span>
                        </th>
                        <th class="cred-act-cell"><span class="visually-hidden">Actions</span></th>
                        <th>Search</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($creds as $r): ?>
                        <?= cred_row_html($r, $showAdminActions) ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include __DIR__ . '/credential_modal.php'; ?>

<script>window.CRED_IS_ADMIN = <?= perm_allowed($conn, 'creds.edit', $isAdmin) ? 'true' : 'false' ?>;</script>
<script src="../assets/js/table_view_mode.js"></script>
<script src="../assets/js/assets_page.js"></script>
<script src="../assets/js/credentials.js"></script>
<script src="../assets/js/credentials_page.js"></script>
