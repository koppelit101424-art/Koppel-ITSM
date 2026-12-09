<?php
/*
 * ============================================================================
 *  NETWORK MONITOR - INCIDENTS  (Admin > Administration > Network Monitor > Incidents)
 * ============================================================================
 *  ANO ITO : Timeline ng lahat ng pagbabago ng status (Down, balik Up,
 *            Maintenance) ng mga branch at server, may tagal ng bawat isa at
 *            alin ang Down pa ngayon. Para sa report sa ISP at sa management.
 *  GAMIT   : index.php?page=netmon/incidents[&monitor=5]   (admin lang)
 *  DATA    : AJAX netmon_events, netmon_list (admin/netmon/netmon_api.php)
 *  OUTPUT  : HTML. Galaw: assets/js/netmon_incidents.js ; itsura: assets/css/netmon.css
 * ============================================================================
 */
if (strcasecmp((string) ($_SESSION['user_type'] ?? ''), 'admin') !== 0) {
    echo '<div class="alert alert-danger m-3">Only admins can use the Network Monitor.</div>';
    return;
}
include_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../shared/helpers/netmon.php';
require_once __DIR__ . '/../../shared/helpers/permissions.php';
netmon_schema($conn);
if (!perm_allowed($conn, 'netmon.view', true)) { echo perm_page_lock('netmon.view', 'Network Monitor'); return; }
$nmV = static fn(string $f) => @filemtime(__DIR__ . '/../../assets/' . $f);
?>
<link rel="stylesheet" href="../assets/css/netmon.css?v=<?= $nmV('css/netmon.css') ?>">

<div class="nm-page" id="nmIncPage">
    <div class="nm-hero">
        <div class="nm-hero-txt">
            <h4 class="nm-title"><i class="bi bi-exclamation-diamond"></i>Incidents</h4>
            <p>Every time a branch line or server went down, came back up, or was put under maintenance, with how long it lasted. History is kept for <?= (int) NETMON_KEEP_BEATS ?> days.</p>
        </div>
        <a class="btn nm-add" href="?page=netmon/board"><i class="bi bi-broadcast-pin me-1"></i>Uptime Board</a>
    </div>

    <div class="nm-kpis">
        <div class="nm-kpi"><span class="nm-kpi-dot is-down"></span><div><b data-k="ongoing">—</b><small>Down right now</small></div></div>
        <div class="nm-kpi"><span class="nm-kpi-ico"><i class="bi bi-lightning"></i></span><div><b data-k="downs">—</b><small>Outages in range</small></div></div>
        <div class="nm-kpi"><span class="nm-kpi-ico"><i class="bi bi-hdd-network"></i></span><div><b data-k="monitors">—</b><small>Entries affected</small></div></div>
        <div class="nm-kpi"><span class="nm-kpi-ico"><i class="bi bi-hourglass-split"></i></span><div><b data-k="total">—</b><small>Total downtime (shown)</small></div></div>
    </div>

    <div class="nm-toolbar">
        <div class="nm-search"><i class="bi bi-search"></i><input type="search" class="form-control form-control-sm" id="nmIncQ" placeholder="Search name, IP, message…" autocomplete="off"></div>
        <div class="nm-chips" id="nmIncStatus" role="tablist" aria-label="Filter by status">
            <button type="button" class="nm-chip active" role="tab" aria-selected="true" data-status="">All</button>
            <button type="button" class="nm-chip" role="tab" aria-selected="false" data-status="0"><i class="nm-dot is-down"></i>Down</button>
            <button type="button" class="nm-chip" role="tab" aria-selected="false" data-status="1"><i class="nm-dot is-up"></i>Back up</button>
            <button type="button" class="nm-chip" role="tab" aria-selected="false" data-status="3"><i class="nm-dot is-maint"></i>Maintenance</button>
        </div>
        <div class="nm-tools">
            <select class="form-select form-select-sm" id="nmIncMon" aria-label="Monitor"><option value="0">All monitors</option></select>
            <select class="form-select form-select-sm" id="nmIncDays" aria-label="Range">
                <option value="1">Last 24 hours</option><option value="7" selected>Last 7 days</option><option value="30">Last 30 days</option>
            </select>
        </div>
    </div>

    <div id="nmIncList" aria-live="polite"><div class="nm-loading"><span class="spinner-border spinner-border-sm me-2"></span>Loading…</div></div>
    <div class="text-center my-3"><button type="button" class="btn btn-sm btn-outline-secondary d-none" id="nmIncMore">Load more</button></div>
</div>

<script>window.NM_INC = <?= json_encode(['monitor' => (int) ($_GET['monitor'] ?? 0)]) ?>;</script>
<script src="../assets/js/netmon_chart.js?v=<?= $nmV('js/netmon_chart.js') ?>"></script>
<script src="../assets/js/netmon_incidents.js?v=<?= $nmV('js/netmon_incidents.js') ?>"></script>
