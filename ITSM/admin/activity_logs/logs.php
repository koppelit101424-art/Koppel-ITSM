<?php
/*
 * ============================================================================
 *  LOGS PAGE  (User Logs + System Logs)
 * ============================================================================
 *  ANO ITO : Listahan ng lahat ng nangyari sa system:
 *              User Logs   - ginawa ng users (login, logout, add, edit,
 *                            delete, export, print, pagbukas ng page...)
 *              System Logs - error at output ng system (PHP / SQL error,
 *                            email sent / failed, HTTP error, slow request...)
 *
 *  GAMIT   : Admin > Administration > Logs   (?page=logs, admin lang)
 *            - All / User Logs / System Logs  -> filter ayon sa uri
 *            - Dropdown sa dulo ng header     -> filter ng column na iyon
 *              (Date, Level, User, Action, Module)
 *            - Search box                     -> hanap sa lahat ng column
 *            - Click ng row                   -> buong detalye ng log
 *            - Database                       -> ginawa sa MySQL mismo (audit log;
 *              admin/activity_logs/fetch_db_audit.php + assets/js/logs_db.js)
 *            - Table / CLI (sa tabi ng Refresh) -> itsura ng listahan:
 *              karaniwang table, o simpleng console (isang linya ng text
 *              bawat log, walang table). Natatandaan ng browser ang pinili.
 *
 *  DATA    : table na activity_logs (sinusulatan ng shared/helpers/logger.php).
 *            Rows: index.php?ajax=fetch_logs (admin/activity_logs/fetch_logs.php).
 *            Pagpipilian sa dropdowns: DISTINCT na action / module / user.
 *
 *  OUTPUT  : HTML ng page. Ang table ay binubuo ng assets/js/logs.js.
 * ============================================================================
 */

// Dati: admin lang. Kapag naka-ON ang System sa Permissions: "View logs"
require_once __DIR__ . '/../../shared/helpers/permissions.php';
if (!perm_allowed($conn ?? itsm_log_db(), 'logs.view', (($_SESSION['user_type'] ?? '') === 'admin'))) {
    echo perm_is_enforced($conn ?? itsm_log_db(), 'logs.view') ? perm_page_lock('logs.view', 'the logs')
        : '<div class="alert alert-danger m-3" data-no-toast>Only admins can view the logs.</div>';
    return;
}

// Connection ng logger ang gamit (utf8mb4), hindi ang $conn ng page (latin1),
// para tama ang basa sa mga letra gaya ng "ñ" at "—".
$logDb = itsm_log_db();
if (!$logDb) {
    echo '<div class="alert alert-danger m-3" data-no-toast>Could not connect to the database.</div>';
    return;
}
itsm_log_create_table($logDb);   // siguradong may table kahit wala pang log (at TEXT na description)

// Audit triggers: kapag naka-install na at may bagong table / column, i-update
// (hindi nag-i-install kapag wala pa; tingnan shared/helpers/audit_triggers.php)
require_once __DIR__ . '/../../shared/helpers/audit_triggers.php';
if ($conn ?? null) { audit_refresh_if_changed($conn); }

$logTable = '`' . ITSM_LOG_TABLE . '`';
$e = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);

/* ---------- PAGPIPILIAN SA MGA DROPDOWN NG HEADER ---------- */
$logActions = [];
$result = $logDb->query("SELECT DISTINCT action FROM $logTable WHERE action <> '' ORDER BY action");
while ($row = $result->fetch_row()) {
    $logActions[$row[0]] = ucfirst(str_replace('_', ' ', $row[0]));
}

$logModules = [];
$result = $logDb->query("SELECT DISTINCT module FROM $logTable WHERE module <> '' ORDER BY module");
while ($row = $result->fetch_row()) {
    $logModules[$row[0]] = ucfirst(str_replace('_', ' ', $row[0]));
}

$logUsers = ['none' => 'No user (guest / system)'];
$result = $logDb->query("SELECT user_id, MAX(user_name) AS user_name FROM $logTable
                        WHERE user_id IS NOT NULL GROUP BY user_id ORDER BY user_name");
while ($row = $result->fetch_assoc()) {
    $logUsers[$row['user_id']] = $row['user_name'] ?: ('User #' . $row['user_id']);
}

$logLevels = ['info' => 'Info', 'success' => 'Success', 'warning' => 'Warning', 'error' => 'Error'];

/*
 * ----------------------------------------------------------------------------
 *  $logHeader()
 * ----------------------------------------------------------------------------
 *  ANO ITO : Gumagawa ng laman ng isang <th> sa ayos na:
 *              [sort icon] Pangalan ............ [dropdown ▾]
 *  DATA    : $label  - pangalan ng column
 *            $filter - pangalan ng filter (level, action, module, user)
 *            $all    - text ng "lahat" (hal. "All levels")
 *            $options - value => label
 *  OUTPUT  : HTML string
 * ----------------------------------------------------------------------------
 */
$logHeader = static function (string $label, string $filter, string $all, array $options) use ($e): string {
    $html = '<span class="inv-th"><span class="inv-th-label">' . $e($label) . '</span>'
          . '<span class="dropdown inv-col-switch log-filter" data-filter="' . $e($filter) . '" data-label="' . $e($label) . '">'
          . '<button type="button" class="inv-col-toggle" aria-expanded="false"'
          . ' aria-label="Filter by ' . $e(strtolower($label)) . '" title="Filter by ' . $e(strtolower($label)) . '">'
          . '<i class="bi bi-chevron-down"></i></button>'
          . '<ul class="dropdown-menu dropdown-menu-end shadow-sm log-filter-menu">'
          . '<li><button type="button" class="dropdown-item active" data-value="">' . $e($all) . '</button></li>'
          . '<li><hr class="dropdown-divider"></li>';
    foreach ($options as $value => $text) {
        $html .= '<li><button type="button" class="dropdown-item" data-value="' . $e($value) . '">' . $e($text) . '</button></li>';
    }
    return $html . '</ul></span></span>';
};
?>
<link rel="stylesheet" href="../assets/css/inventory_table.css">
<link rel="stylesheet" href="../assets/css/logs.css">

<div class="card shadow-sm rounded-3 mb-4">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2 bg-white border-bottom-0">
        <div>
            <h5 class="mb-0 text-primary fw-semibold">Logs</h5>
            <small class="text-muted">All user activity and system output</small>
        </div>

        <!-- URI NG LOG: All / User Logs / System Logs (may bilang ayon sa filter) -->
        <div class="btn-group log-type-tabs" role="group" aria-label="Log type">
            <button type="button" class="btn btn-sm log-type-btn active" data-type="">
                All <span class="log-count" data-count="all">0</span>
            </button>
            <button type="button" class="btn btn-sm log-type-btn" data-type="user">
                <i class="bi bi-person me-1"></i>User Logs <span class="log-count" data-count="user">0</span>
            </button>
            <button type="button" class="btn btn-sm log-type-btn" data-type="system">
                <i class="bi bi-cpu me-1"></i>System Logs <span class="log-count" data-count="system">0</span>
            </button>
            <!-- Hindi .log-type-btn (iyon ay sa logs.js); assets/js/logs_db.js ang may hawak -->
            <button type="button" class="btn btn-sm log-db-btn" id="logDbBtn" title="What happened in MySQL itself (from the MySQL audit log)">
                <i class="bi bi-database me-1"></i>Database
            </button>
        </div>
    </div>

    <!--
      ==========================================================================
       DATABASE LOGS (nakatago hangga't hindi pinipili ang "Database")
      ==========================================================================
       ANO ITO : INSERT / UPDATE / DELETE, pagbago ng table, at sign-in sa
                 MySQL, galing sa MariaDB audit log. Kasama ang MySQL account
                 at ang ITSM user na gumawa.
       DATA    : index.php?ajax=fetch_db_audit (admin/activity_logs/fetch_db_audit.php)
       OUTPUT  : Table + paging; click ng row = buong query (#dbAuditModal)
      ==========================================================================
    -->
    <div class="card-body d-none" id="dbAuditView">
        <div class="db-audit-bar d-flex flex-wrap gap-2 align-items-end mb-2">
            <div>
                <label class="form-label" for="dbaKind">Show</label>
                <select class="form-select form-select-sm" id="dbaKind">
                    <option value="changes">Data changes (insert, update, delete)</option>
                    <option value="insert">Inserts</option>
                    <option value="update">Updates</option>
                    <option value="delete">Deletes</option>
                    <option value="schema">Table changes (create, alter, drop)</option>
                    <option value="trigger">Automatic changes (audit triggers)</option>
                    <option value="connect">MySQL sign-ins</option>
                    <option value="failed">Failed MySQL sign-ins</option>
                    <option value="all">Everything</option>
                </select>
            </div>
            <div>
                <label class="form-label" for="dbaMysql">MySQL account</label>
                <select class="form-select form-select-sm" id="dbaMysql"><option value="">All accounts</option></select>
            </div>
            <div>
                <label class="form-label" for="dbaItsm">ITSM user</label>
                <select class="form-select form-select-sm" id="dbaItsm"><option value="">All users</option><option value="none">No ITSM user (outside ITSM)</option></select>
            </div>
            <div>
                <label class="form-label" for="dbaTable">Table</label>
                <select class="form-select form-select-sm" id="dbaTable"><option value="">All tables</option></select>
            </div>
            <div>
                <label class="form-label" for="dbaFrom">From</label>
                <input type="date" class="form-control form-control-sm" id="dbaFrom">
            </div>
            <div>
                <label class="form-label" for="dbaTo">To</label>
                <input type="date" class="form-control form-control-sm" id="dbaTo">
            </div>
            <div class="flex-grow-1">
                <label class="form-label" for="dbaSearch">Search</label>
                <input type="search" class="form-control form-control-sm" id="dbaSearch" placeholder="Query, table or user">
            </div>
            <div class="form-check form-check-inline mb-1 me-0" title="ITSM writes a line to activity_logs on every page view. Those are already in User Logs.">
                <input class="form-check-input" type="checkbox" id="dbaOwn">
                <label class="form-check-label small" for="dbaOwn">Show log writes</label>
            </div>
            <div class="d-flex gap-1">
                <button type="button" class="btn btn-sm btn-outline-secondary" id="dbaClear" title="Clear filters"><i class="bi bi-x-lg"></i></button>
                <button type="button" class="btn btn-sm btn-outline-primary" id="dbaRefresh" title="Refresh"><i class="bi bi-arrow-clockwise"></i></button>
            </div>
            <!-- Table / CLI (localStorage "itsmDbLogsView") -->
            <div class="btn-group log-view-switch" role="group" aria-label="View mode">
                <button type="button" class="btn btn-sm dba-view-btn active" data-dba-view="table" title="Table view"><i class="bi bi-table me-1"></i>Table</button>
                <button type="button" class="btn btn-sm dba-view-btn" data-dba-view="cli" title="CLI (console) view"><i class="bi bi-terminal me-1"></i>CLI</button>
            </div>
        </div>
        <div class="small text-muted mb-2" id="dbaNote">
            Copied from the MySQL audit log about once a minute.
            Values sent separately by ITSM show as <code>?</code>; the matching entry in User Logs has them.
            ITSM's own writes to its log (every page view) are hidden unless you tick <em>Show log writes</em>.
        </div>
        <div id="dbaSetup" class="alert alert-info d-none" data-no-toast></div>
        <div class="table-responsive">
            <table class="table inv-table log-table db-audit-table align-middle w-100">
                <thead>
                    <tr><th>Date / Time</th><th>MySQL account</th><th>ITSM user</th><th>Action</th><th>Table</th><th>Query</th></tr>
                </thead>
                <tbody id="dbaRows"><tr><td colspan="6" class="text-center text-muted py-4">Loading...</td></tr></tbody>
            </table>
        </div>
        <!-- CLI: luma sa itaas, bago sa ibaba; scroll pataas = mas luma; click ng linya = detalye -->
        <div class="log-console dba-console" id="dbaConsole" role="log" aria-live="polite">
            <div class="log-console-top" id="dbaConsoleTop"></div>
            <div class="log-console-lines" id="dbaConsoleLines"></div>
        </div>
        <button type="button" class="log-console-new d-none" id="dbaConsoleNew"></button>
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-2 dba-pager">
            <small class="text-muted" id="dbaInfo"></small>
            <div class="d-flex align-items-center gap-2">
                <select class="form-select form-select-sm w-auto" id="dbaPer" aria-label="Rows per page">
                    <option value="25">25</option><option value="50" selected>50</option><option value="100">100</option>
                </select>
                <div class="btn-group">
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="dbaPrev"><i class="bi bi-chevron-left"></i></button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="dbaNext"><i class="bi bi-chevron-right"></i></button>
                </div>
            </div>
        </div>
    </div>

    <!-- Kapag CLI view, nilalagyan ng JS ng class na "log-view-cli" ang #logsView
         (nakatago ang table; #logConsole ang nakikita) -->
    <div class="card-body" id="logsView">

        <!--
          ==================================================================
           FILTERS (tabi ng search bar; para sa Table at CLI)
          ==================================================================
           ANO ITO : Level, Date, User, Action, Module sa iisang panel.
                     Kapareho ng dropdown sa header ng Date at Level.
           OUTPUT  : setFilter() sa assets/js/logs.js
          ==================================================================
        -->
        <div id="logFilterWrap" class="dropdown log-filter-panel">
            <button type="button" class="inv-icon-btn position-relative" id="logFilterBtn"
                    data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="Filters" title="Filters">
                <i class="bi bi-funnel"></i><span class="inv-filter-dot d-none" id="logFilterN"></span>
            </button>
            <div class="dropdown-menu shadow log-filter-pane p-3">
                <div class="row g-2">
                    <div class="col-6">
                        <label class="form-label" for="logSel_level">Level</label>
                        <select class="form-select form-select-sm log-filter-select" id="logSel_level" data-filter="level" data-label="Level">
                            <option value="">All levels</option>
                            <?php foreach ($logLevels as $v => $t): ?><option value="<?= $e($v) ?>"><?= $e($t) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label" for="logSel_date">Date</label>
                        <select class="form-select form-select-sm" id="logSel_date">
                            <option value="">All time</option><option value="today">Today</option><option value="yesterday">Yesterday</option>
                            <option value="7">Last 7 days</option><option value="30">Last 30 days</option><option value="custom">Custom range...</option>
                        </select>
                    </div>
                    <div class="col-6 d-none log-pane-range"><label class="form-label" for="logPaneFrom">From</label><input type="date" class="form-control form-control-sm" id="logPaneFrom"></div>
                    <div class="col-6 d-none log-pane-range"><label class="form-label" for="logPaneTo">To</label><input type="date" class="form-control form-control-sm" id="logPaneTo"></div>
                    <?php foreach ([['user', 'User', 'All users', $logUsers], ['action', 'Action', 'All actions', $logActions], ['module', 'Module', 'All modules', $logModules]] as [$f, $lbl, $all, $opts]): ?>
                        <div class="col-12">
                            <label class="form-label" for="logSel_<?= $f ?>"><?= $e($lbl) ?></label>
                            <select class="form-select form-select-sm log-filter-select" id="logSel_<?= $f ?>" data-filter="<?= $f ?>" data-label="<?= $e($lbl) ?>">
                                <option value=""><?= $e($all) ?></option>
                                <?php foreach ($opts as $v => $t): ?><option value="<?= $e($v) ?>"><?= $e($t) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="d-flex justify-content-between align-items-center mt-3">
                    <button type="button" class="btn btn-sm btn-link text-muted px-0" id="logPaneClear">Clear all</button>
                    <button type="button" class="btn btn-sm btn-primary d-none" id="logPaneApply">Apply range</button>
                </div>
            </div>
        </div>

        <!-- Inililipat ng JS (assets/js/logs.js) sa kanan ng search bar -->
        <div id="logToolbarButtons" class="d-flex flex-wrap gap-2 justify-content-end align-items-center">
            <div id="logChips" class="d-flex flex-wrap gap-1 align-items-center"></div>

            <!--
              ==================================================================
               VIEW MODE: Table / CLI
              ==================================================================
               ANO ITO : Pagpili ng itsura ng listahan ng logs.
                           Table - karaniwang table (pills, icons)
                           CLI   - simpleng console, walang table:
                                   [petsa oras] [User/INFO]: mensahe
               GAMIT   : Click. Pareho ang data, search at paging sa dalawang
                         view. Ang filter sa header ng column (Date, Level,
                         User, Action, Module) ay sa Table view pinipili;
                         nananatili itong naka-apply sa CLI view.
               DATA    : localStorage "itsmLogsView" (table | cli)
               OUTPUT  : setView() sa assets/js/logs.js
              ==================================================================
            -->
            <div class="btn-group log-view-switch" role="group" aria-label="View mode">
                <button type="button" class="btn btn-sm log-view-btn active" data-view="table" title="Table view">
                    <i class="bi bi-table me-1"></i>Table
                </button>
                <button type="button" class="btn btn-sm log-view-btn" data-view="cli" title="CLI (console) view">
                    <i class="bi bi-terminal me-1"></i>CLI
                </button>
            </div>
            <!-- LIVE: kusang lumalabas ang bagong log (pindot = pause / resume) -->
            <button type="button" id="logLiveBtn" class="btn btn-sm log-live-btn is-on" aria-pressed="true" title="New logs appear automatically. Click to pause.">
                <span class="log-live-dot"></span><span class="log-live-txt">Live</span>
            </button>
            <!-- FLOAT: maliit na live logs box sa kanang ibaba (assets/js/logs_float.js) -->
            <button type="button" id="logFloatBtn" class="btn btn-sm log-float-btn" title="Show live logs in a small box at the lower right, on every page">
                <i class="bi bi-pip me-1"></i>Float
            </button>
        </div>

        <div class="table-responsive">
            <!--
              ======================================================================
               LOGS TABLE
              ======================================================================
               ANO ITO : Date / Time | Level | Description (buong detalye ng ginawa:
                         sino, ano, saan, dating value -> bagong value).
                         Header: [sort icon] Pangalan ........ [dropdown ▾ = filter]
                         Isang linya bawat row; double-click = detalye.
                         Realtime: kusang lumalabas ang bagong log (Live).
               DATA    : index.php?ajax=fetch_logs (server-side; assets/js/logs.js)
               OUTPUT  : DataTable; click ng row = detalye (#logDetailsModal)
              ======================================================================
            -->
            <table id="logsTable" class="table inv-table log-table align-middle w-100">
                <thead>
                    <tr>
                        <th>
                            <span class="inv-th">
                                <span class="inv-th-label">Date / Time</span>
                                <span class="dropdown inv-col-switch log-filter" data-filter="date" data-label="Date">
                                    <button type="button" class="inv-col-toggle" aria-expanded="false"
                                            aria-label="Filter by date" title="Filter by date">
                                        <i class="bi bi-chevron-down"></i>
                                    </button>
                                    <ul class="dropdown-menu shadow-sm log-filter-menu">
                                        <li><button type="button" class="dropdown-item active" data-value="">All time</button></li>
                                        <li><hr class="dropdown-divider"></li>
                                        <li><button type="button" class="dropdown-item" data-value="today">Today</button></li>
                                        <li><button type="button" class="dropdown-item" data-value="yesterday">Yesterday</button></li>
                                        <li><button type="button" class="dropdown-item" data-value="7">Last 7 days</button></li>
                                        <li><button type="button" class="dropdown-item" data-value="30">Last 30 days</button></li>
                                        <li><hr class="dropdown-divider"></li>
                                        <li class="px-3 py-1 log-date-range">
                                            <label class="form-label" for="logDateFrom">From</label>
                                            <input type="date" id="logDateFrom" class="form-control form-control-sm mb-2">
                                            <label class="form-label" for="logDateTo">To</label>
                                            <input type="date" id="logDateTo" class="form-control form-control-sm mb-2">
                                            <button type="button" id="logDateApply" class="btn btn-primary btn-sm w-100">Apply range</button>
                                        </li>
                                    </ul>
                                </span>
                            </span>
                        </th>
                        <th><?= $logHeader('Level', 'level', 'All levels', $logLevels) ?></th>
                        <th>Description</th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
</div>

<!--
  ============================================================================
   LOG DETAILS MODAL
  ============================================================================
   ANO ITO : Buong detalye ng isang log (lumalabas kapag na-click ang row).
   DATA    : Row ng DataTable (galing sa fetch_logs.php); pinupuno ng
             showLogDetails() sa assets/js/logs.js.
   OUTPUT  : Modal #logDetailsModal
  ============================================================================
-->
<div class="modal fade" id="logDetailsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-gradient-primary text-white py-3 px-4">
                <h5 class="modal-title fw-bold"><i class="bi bi-journal-text me-2"></i>Log Details</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                    <span id="logDType"></span>
                    <span id="logDLevel"></span>
                    <span id="logDCount" class="log-times"></span>
                </div>
                <p id="logDDescription" class="log-detail-desc mb-3"></p>

                <div class="row g-3 log-detail-grid">
                    <div class="col-md-6"><label>Date / Time</label><p id="logDDate"></p></div>
                    <div class="col-md-6"><label>First seen</label><p id="logDFirst"></p></div>
                    <div class="col-md-6"><label>User</label><p id="logDUser"></p></div>
                    <div class="col-md-6"><label>Portal</label><p id="logDPortal"></p></div>
                    <div class="col-md-6"><label>Action</label><p id="logDAction"></p></div>
                    <div class="col-md-6"><label>Module</label><p id="logDModule"></p></div>
                    <div class="col-md-6"><label>IP Address</label><p id="logDIp"></p></div>
                    <div class="col-md-6"><label>Log ID</label><p id="logDId"></p></div>
                    <div class="col-12"><label>Request</label><p id="logDUrl" class="log-mono"></p></div>
                    <div class="col-12"><label>Browser</label><p id="logDAgent" class="text-muted small"></p></div>
                    <div class="col-12 d-none" id="logDChangesWrap">
                        <label>Changes</label>
                        <div id="logDChanges" class="log-changes"></div>
                    </div>
                    <div class="col-12" id="logDDetailsWrap">
                        <label>Technical details</label>
                        <pre id="logDDetails" class="log-detail-json mb-0"></pre>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- DATABASE LOG DETAILS: buong query ng isang row (assets/js/logs_db.js) -->
<div class="modal fade" id="dbAuditModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-gradient-primary text-white py-3 px-4">
                <h5 class="modal-title fw-bold"><i class="bi bi-database me-2"></i>Database Log</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-3 log-detail-grid" id="dbaDetail"></div>
                <label class="form-label mt-3">Query</label>
                <pre id="dbaQuery" class="log-detail-json mb-0"></pre>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script src="../assets/js/logs.js"></script>
<script src="../assets/js/logs_db.js"></script>
