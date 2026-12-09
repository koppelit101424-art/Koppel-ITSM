<?php
/*
 * ============================================================================
 *  NETWORK MONITOR - UPTIME BOARD  (Admin > Administration > Network Monitor)
 * ============================================================================
 *  ANO ITO : Grid ng lahat ng binabantayang internet ng branch at server:
 *            status (Up / Down / Pending / Maintenance / Paused), heartbeat bar,
 *            sparkline ng response time, uptime 24h / 30d. Realtime (hub topic
 *            'netmon'); kapag patay ang hub, nagre-refresh bawat 15 segundo.
 *            Pindutin ang card -> detalye (parang Uptime Kuma): chart ng
 *            response time, uptime 24h / 30d / 1y, cert expiry, mga event,
 *            details, notes at login details (naka-encrypt).
 *  GAMIT   : index.php?page=netmon/board[&monitor=5]   (admin lang)
 *  DATA    : AJAX netmon_* (admin/netmon/netmon_api.php)
 *  OUTPUT  : HTML. Galaw: assets/js/netmon.js ; itsura: assets/css/netmon.css
 * ============================================================================
 */
if (strcasecmp((string) ($_SESSION['user_type'] ?? ''), 'admin') !== 0) {
    echo '<div class="alert alert-danger m-3">Only admins can use the Network Monitor.</div>';
    return;
}
include_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../shared/helpers/netmon.php';
require_once __DIR__ . '/../../shared/helpers/permissions.php';
require_once __DIR__ . '/../../shared/helpers/realtime.php';
netmon_schema($conn);
if (!perm_allowed($conn, 'netmon.view', true)) { echo perm_page_lock('netmon.view', 'Network Monitor'); return; }
$nmMe = (int) ($_SESSION['user_id'] ?? 0);
$nmCfg = [
    'rt'     => rt_sub_url(['netmon'], rt_token($nmMe, ['netmon'])),
    'perms'  => ['create' => perm_allowed($conn, 'netmon.create', true), 'edit' => perm_allowed($conn, 'netmon.edit', true),
                 'delete' => perm_allowed($conn, 'netmon.delete', true), 'reveal' => perm_allowed($conn, 'netmon.reveal', true)],
    'open'   => (int) ($_GET['monitor'] ?? 0),
    'staging'=> strpos(__DIR__, 'staging') !== false,
    'typeGroups' => netmon_type_groups(),
];
$nmV = static fn(string $f) => @filemtime(__DIR__ . '/../../assets/' . $f);
?>
<link rel="stylesheet" href="../assets/css/netmon.css?v=<?= $nmV('css/netmon.css') ?>">

<div class="nm-page" id="nmPage">
    <!-- ===== ITAAS ===== -->
    <div class="nm-hero">
        <div class="nm-hero-txt">
            <h4 class="nm-title"><i class="bi bi-activity"></i>Network Monitor</h4>
            <p>Live uptime of the internet at each branch and of the servers inside Koppel. Each entry is checked every minute (or as set) and keeps its own notes and login details.</p>
        </div>
        <div class="nm-hero-side">
            <span class="nm-live" id="nmLive" data-state="connecting" title="Realtime updates"><i></i><span>Connecting…</span></span>
            <?php if ($nmCfg['perms']['create']): ?>
            <button type="button" class="btn nm-add" id="nmAddBtn"><i class="bi bi-plus-lg me-1"></i>Add monitor</button>
            <?php endif; ?>
        </div>
    </div>

    <!-- Babala: patay ang worker / walang key -->
    <div class="nm-warn d-none" id="nmSvcWarn" role="alert">
        <i class="bi bi-exclamation-octagon"></i>
        <div><b>The monitor service is not running.</b> Nothing is being checked, so the board may be out of date.
            <small>IT: on the server, run <code>scripts/netmon.sh start</code> once and <code>scripts/netmon.sh install-cron</code> so it starts by itself. <span data-nm-last></span></small></div>
    </div>
    <div class="nm-warn is-amber d-none" id="nmKeyWarn" role="alert">
        <i class="bi bi-key"></i>
        <div><b>Passwords cannot be saved yet.</b> The encryption key is missing.<small>IT: run <code>scripts/netmon.sh init</code> on the server (once). Other details can still be saved.</small></div>
    </div>

    <!-- ===== BOARD ===== -->
    <section id="nmBoard">
        <div class="nm-kpis" id="nmKpis">
            <button type="button" class="nm-kpi" data-kpi-filter="1"><span class="nm-kpi-dot is-up"></span><div><b data-kpi="up">0</b><small>Up</small></div></button>
            <button type="button" class="nm-kpi" data-kpi-filter="0"><span class="nm-kpi-dot is-down"></span><div><b data-kpi="down">0</b><small>Down</small></div></button>
            <button type="button" class="nm-kpi" data-kpi-filter="2"><span class="nm-kpi-dot is-pending"></span><div><b data-kpi="pending">0</b><small>Pending</small></div></button>
            <button type="button" class="nm-kpi" data-kpi-filter="3"><span class="nm-kpi-dot is-maint"></span><div><b data-kpi="maint">0</b><small>Maintenance</small></div></button>
            <button type="button" class="nm-kpi" data-kpi-filter="paused"><span class="nm-kpi-dot is-paused"></span><div><b data-kpi="paused">0</b><small>Paused</small></div></button>
            <div class="nm-kpi is-wide"><span class="nm-kpi-ico"><i class="bi bi-graph-up-arrow"></i></span><div><b data-kpi="uptime">—</b><small>Overall uptime (24h)</small></div></div>
        </div>

        <div class="nm-toolbar">
            <div class="nm-search"><i class="bi bi-search"></i><input type="search" class="form-control form-control-sm" id="nmSearch" placeholder="Search name, IP, location, ISP, tag…" autocomplete="off"></div>
            <div class="nm-chips" id="nmStatusChips" role="tablist" aria-label="Filter by status">
                <button type="button" class="nm-chip active" role="tab" aria-selected="true" data-status="">All <span data-chip-n="">0</span></button>
                <button type="button" class="nm-chip" role="tab" aria-selected="false" data-status="0"><i class="nm-dot is-down"></i>Down <span data-chip-n="0">0</span></button>
                <button type="button" class="nm-chip" role="tab" aria-selected="false" data-status="2"><i class="nm-dot is-pending"></i>Pending <span data-chip-n="2">0</span></button>
                <button type="button" class="nm-chip" role="tab" aria-selected="false" data-status="1"><i class="nm-dot is-up"></i>Up <span data-chip-n="1">0</span></button>
                <button type="button" class="nm-chip" role="tab" aria-selected="false" data-status="3"><i class="nm-dot is-maint"></i>Maintenance <span data-chip-n="3">0</span></button>
                <button type="button" class="nm-chip" role="tab" aria-selected="false" data-status="paused"><i class="nm-dot is-paused"></i>Paused <span data-chip-n="paused">0</span></button>
            </div>
            <div class="nm-tools">
                <select class="form-select form-select-sm" id="nmCat" aria-label="Group"><option value="">All groups</option></select>
                <div class="btn-group btn-group-sm" role="group" aria-label="View">
                    <button type="button" class="btn btn-outline-secondary active" aria-pressed="true" data-view="grid" title="Grid"><i class="bi bi-grid-3x2-gap"></i></button>
                    <button type="button" class="btn btn-outline-secondary" aria-pressed="false" data-view="list" title="Compact list"><i class="bi bi-list-ul"></i></button>
                </div>
                <div class="dropdown">
                    <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" title="Export / import"><i class="bi bi-arrow-down-up"></i></button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li><h6 class="dropdown-header">Export</h6></li>
                        <li><button type="button" class="dropdown-item" id="nmBackupBtn"><i class="bi bi-box-arrow-up me-2"></i>Backup file (to move to another server)…</button></li>
                        <li><button type="button" class="dropdown-item" id="nmExport"><i class="bi bi-filetype-csv me-2"></i>Spreadsheet (CSV, no passwords)</button></li>
                        <?php if ($nmCfg['perms']['create']): ?>
                        <li><hr class="dropdown-divider"></li>
                        <li><h6 class="dropdown-header">Import</h6></li>
                        <li><button type="button" class="dropdown-item" id="nmImportBtn"><i class="bi bi-box-arrow-in-down me-2"></i>Import from a backup file…</button></li>
                        <?php endif; ?>
                    </ul>
                </div>
            </div>
        </div>

        <div id="nmGroups" class="nm-groups" aria-live="polite">
            <div class="nm-loading"><span class="spinner-border spinner-border-sm me-2"></span>Loading monitors…</div>
        </div>
    </section>

    <!-- ===== DETALYE (pumapalit sa board) ===== -->
    <section id="nmDetail" class="nm-detail d-none" aria-live="polite"></section>
</div>

<!-- ===== ADD / EDIT ===== -->
<div class="modal fade" id="nmFormModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <form class="modal-content" id="nmForm" autocomplete="off" novalidate>
            <div class="modal-header nm-modal-head">
                <h5 class="modal-title" id="nmFormTitle">Add monitor</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <!-- Listahan ng lahat ng uri ("More"): pumapalit sa form, sa loob lang ng modal -->
                <div class="nm-type-page d-none" id="nmTypePage">
                    <div class="nm-type-page-head">
                        <button type="button" class="btn btn-sm btn-light" data-type-back><i class="bi bi-arrow-left me-1"></i>Back</button>
                        <b>Choose a monitor type</b>
                        <div class="nm-search ms-auto"><i class="bi bi-search"></i><input type="search" class="form-control form-control-sm" id="nmTypeSearch" placeholder="Search types…" autocomplete="off"></div>
                    </div>
                    <div id="nmTypeList"></div>
                </div>
                <div id="nmFormMain">
                <ul class="nav nav-tabs nm-form-tabs" role="tablist">
                    <li class="nav-item"><button class="nav-link active" type="button" data-bs-toggle="tab" data-bs-target="#nmTabMon" role="tab" aria-selected="true">Monitor</button></li>
                    <li class="nav-item"><button class="nav-link" type="button" data-bs-toggle="tab" data-bs-target="#nmTabCheck" role="tab" aria-selected="false">Checking &amp; alerts</button></li>
                    <li class="nav-item"><button class="nav-link" type="button" data-bs-toggle="tab" data-bs-target="#nmTabInfo" role="tab" aria-selected="false">Details &amp; notes</button></li>
                    <li class="nav-item"><button class="nav-link" type="button" data-bs-toggle="tab" data-bs-target="#nmTabLogin" role="tab" aria-selected="false">Login details <span class="badge rounded-pill text-bg-light" id="nmLoginCount">0</span></button></li>
                </ul>
                <div class="tab-content pt-3">
                    <!-- Monitor -->
                    <div class="tab-pane fade show active" id="nmTabMon" role="tabpanel">
                        <div class="row g-3">
                            <div class="col-12"><label class="form-label">Monitor type</label>
                                <div class="nm-types" id="nmTypeGrid" role="radiogroup" aria-label="Monitor type">
                                    <label><input type="radio" name="mtype" value="ping" checked><span><i class="bi bi-reception-4"></i><b>Ping</b><small>Is the IP reachable? Branch internet, routers</small></span></label>
                                    <label><input type="radio" name="mtype" value="tcp"><span><i class="bi bi-plug"></i><b>TCP port</b><small>Is a service port open? (3389, 22, 8291)</small></span></label>
                                    <label><input type="radio" name="mtype" value="http"><span><i class="bi bi-globe2"></i><b>HTTP(s)</b><small>Does a web page answer OK?</small></span></label>
                                    <label><input type="radio" name="mtype" value="keyword"><span><i class="bi bi-search"></i><b>Keyword</b><small>Does the page contain a word?</small></span></label>
                                    <label><input type="radio" name="mtype" value="dns"><span><i class="bi bi-signpost-split"></i><b>DNS</b><small>Does a domain name resolve?</small></span></label>
                                    <label class="nm-type-more"><input type="radio" name="mtype" value="" id="nmTypeMore"><span data-more-body><i class="bi bi-grid-3x3-gap"></i><b>More types</b><small>Group, Push, JSON, SNMP, MySQL…</small></span></label>
                                </div>
                                <div class="invalid-feedback d-block" data-err="mtype"></div>
                                <div class="nm-type-hint mt-1" id="nmTypeHint"></div></div>
                            <div class="col-md-7"><label class="form-label" for="nmName">Display name <span class="text-danger">*</span></label>
                                <input class="form-control" id="nmName" name="name" maxlength="120" placeholder="e.g. Cebu Branch – PLDT Fiber"><div class="invalid-feedback" data-err="name"></div></div>
                            <div class="col-md-5"><label class="form-label" for="nmCatIn">Category</label>
                                <div class="nm-combo" id="nmCatCombo">
                                    <input class="form-control" id="nmCatIn" name="category" maxlength="40" placeholder="Choose or type, e.g. Branch" autocomplete="off"
                                           role="combobox" aria-expanded="false" aria-controls="nmCatDrop" aria-autocomplete="list">
                                    <button type="button" class="nm-combo-btn" tabindex="-1" aria-label="Show categories" data-combo-toggle><i class="bi bi-chevron-down"></i></button>
                                    <ul class="nm-combo-list d-none" id="nmCatDrop" role="listbox"></ul>
                                </div>
                                <div class="form-text" id="nmCatHint"></div></div>

                            <div class="col-md-8" data-for="ping tcp dns smtp snmp mqtt redis sip steam mysql"><label class="form-label" for="nmHost"><span id="nmHostLbl">IP address or host name</span> <span class="text-danger">*</span></label>
                                <input class="form-control" id="nmHost" name="host" maxlength="255" placeholder="e.g. 112.198.10.25 or 192.168.10.1" spellcheck="false"><div class="invalid-feedback" data-err="host"></div></div>
                            <div class="col-md-4" data-for="tcp dns smtp snmp mqtt redis sip steam mysql"><label class="form-label" for="nmPort">Port <span class="text-danger" data-for="tcp">*</span></label>
                                <input class="form-control" id="nmPort" name="port" type="number" min="1" max="65535" placeholder="443"><div class="invalid-feedback" data-err="port"></div></div>
                            <div class="col-12" data-for="http keyword json websocket"><label class="form-label" for="nmUrl">URL <span class="text-danger">*</span></label>
                                <input class="form-control" id="nmUrl" name="url" maxlength="500" placeholder="https://192.168.1.10/ or https://mail.koppel.ph" spellcheck="false"><div class="invalid-feedback" data-err="url"></div></div>
                            <div class="col-md-8" data-for="keyword"><label class="form-label" for="nmKw">Keyword <span class="text-danger">*</span></label>
                                <input class="form-control" id="nmKw" name="keyword" maxlength="200" placeholder="Word that must be on the page (not case-sensitive)"><div class="invalid-feedback" data-err="keyword"></div></div>
                            <div class="col-md-4 d-flex align-items-end" data-for="keyword"><div class="form-check"><input class="form-check-input" type="checkbox" name="keyword_invert" value="1" id="nmKwInv"><label class="form-check-label" for="nmKwInv">Invert: Down if the word IS found</label></div></div>

                            <!-- DNS -->
                            <div class="col-md-4" data-for="dns"><label class="form-label" for="nmDnsType">Record type</label>
                                <select class="form-select" id="nmDnsType" name="dns_type"><?php foreach (['A', 'AAAA', 'CNAME', 'MX', 'NS', 'TXT', 'PTR', 'SOA', 'SRV', 'CAA'] as $x): ?><option><?= $x ?></option><?php endforeach; ?></select>
                                <div class="invalid-feedback" data-err="dns_type"></div></div>
                            <div class="col-md-8" data-for="dns"><label class="form-label" for="nmDnsRes">Resolver server</label>
                                <input class="form-control" id="nmDnsRes" name="dns_resolver" maxlength="100" placeholder="Blank = this server's DNS, or e.g. 1.1.1.1 / 192.168.1.10" spellcheck="false"><div class="invalid-feedback" data-err="dns_resolver"></div></div>

                            <!-- Service / container / MQTT topic -->
                            <div class="col-md-8" data-for="service docker mqtt"><label class="form-label" for="nmSvc"><span id="nmSvcLbl">Service name</span></label>
                                <input class="form-control" id="nmSvc" name="svc_name" maxlength="200" spellcheck="false"><div class="invalid-feedback" data-err="svc_name"></div></div>

                            <!-- MySQL -->
                            <div class="col-md-4" data-for="mysql"><label class="form-label" for="nmDbName">Database</label>
                                <input class="form-control" id="nmDbName" name="db_name" maxlength="120" placeholder="(optional)" spellcheck="false"></div>
                            <div class="col-12" data-for="mysql"><label class="form-label" for="nmDbQ">Query</label>
                                <input class="form-control font-monospace" id="nmDbQ" name="db_query" maxlength="2000" placeholder="Blank = SELECT 1. Only SELECT / SHOW." spellcheck="false"><div class="invalid-feedback" data-err="db_query"></div></div>

                            <!-- SNMP -->
                            <div class="col-md-4" data-for="snmp"><label class="form-label" for="nmSnmpC">Community</label>
                                <input class="form-control" id="nmSnmpC" name="snmp_community" maxlength="120" value="public" spellcheck="false"></div>
                            <div class="col-md-5" data-for="snmp"><label class="form-label" for="nmSnmpO">OID</label>
                                <input class="form-control font-monospace" id="nmSnmpO" name="snmp_oid" maxlength="200" value="1.3.6.1.2.1.1.3.0" spellcheck="false"><div class="invalid-feedback" data-err="snmp_oid"></div>
                                <div class="form-text">1.3.6.1.2.1.1.3.0 = uptime of the device</div></div>
                            <div class="col-md-3" data-for="snmp"><label class="form-label" for="nmSnmpV">Version</label>
                                <select class="form-select" id="nmSnmpV" name="snmp_version"><option value="2c">v2c</option><option value="1">v1</option></select></div>

                            <!-- JSON query / expected value -->
                            <div class="col-md-5" data-for="json"><label class="form-label" for="nmJsonPath">JSON path <span class="text-danger">*</span></label>
                                <input class="form-control font-monospace" id="nmJsonPath" name="json_path" maxlength="200" placeholder="e.g. status or data.items[0].state" spellcheck="false"><div class="invalid-feedback" data-err="json_path"></div></div>
                            <div class="col-md-3" data-for="json dns snmp mqtt mysql"><label class="form-label" for="nmExpOp"><span data-for="json">Condition</span><span data-for="dns snmp mqtt mysql">Expected value</span></label>
                                <select class="form-select" id="nmExpOp" name="expect_op">
                                    <option value="">— any reply —</option><option value="==">equals (==)</option><option value="!=">not equal (!=)</option><option value="contains">contains</option>
                                    <option value="<">less than (&lt;)</option><option value=">">greater than (&gt;)</option><option value="<=">at most (&lt;=)</option><option value=">=">at least (&gt;=)</option><option value="exists">exists</option>
                                </select><div class="invalid-feedback" data-err="expect_op"></div></div>
                            <div class="col-md-4" data-for="json dns snmp mqtt mysql"><label class="form-label" for="nmExpVal">Value</label>
                                <input class="form-control" id="nmExpVal" name="expect_value" maxlength="255" placeholder="e.g. ok, 192.168.1.5, 100" spellcheck="false"></div>

                            <!-- Login ng mismong check -->
                            <div class="col-md-6" data-for="http keyword json mysql mqtt"><label class="form-label" for="nmAuthU"><span data-for="http keyword json">Basic auth username</span><span data-for="mysql mqtt">Username</span></label>
                                <input class="form-control" id="nmAuthU" name="auth_user" maxlength="200" autocomplete="off" spellcheck="false"></div>
                            <div class="col-md-6" data-for="http keyword json mysql mqtt redis"><label class="form-label" for="nmAuthP">Password</label>
                                <input class="form-control" id="nmAuthP" name="auth_pass" type="password" maxlength="500" autocomplete="new-password"><div class="invalid-feedback" data-err="auth_pass"></div>
                                <div class="form-check small mt-1 d-none" id="nmAuthClrBox"><input class="form-check-input" type="checkbox" name="auth_pass_clear" value="1" id="nmAuthClr"><label class="form-check-label" for="nmAuthClr">Remove the saved password</label></div></div>

                            <!-- Push / Manual -->
                            <div class="col-12" data-for="push"><label class="form-label">Push URL</label>
                                <div class="nm-push-url" id="nmPushBox"></div></div>
                            <div class="col-md-6" data-for="manual"><label class="form-label" for="nmManual">Current status</label>
                                <select class="form-select" id="nmManual" name="manual_status"><option value="1">Up</option><option value="0">Down</option><option value="3">Maintenance</option></select>
                                <div class="form-text">Change it any time from the details page.</div></div>

                            <div class="col-md-6" data-for="ping tcp http keyword json dns docker service websocket push manual smtp snmp mqtt redis sip steam mysql"><label class="form-label" for="nmParent">Monitor group</label>
                                <div class="nm-combo" id="nmParentCombo">
                                    <input class="form-control" id="nmParent" name="parent_name" maxlength="120" placeholder="None — choose or type a group" autocomplete="off"
                                           role="combobox" aria-expanded="false" aria-controls="nmParentList" aria-autocomplete="list">
                                    <button type="button" class="nm-combo-btn" tabindex="-1" aria-label="Show groups" data-combo-toggle><i class="bi bi-chevron-down"></i></button>
                                    <ul class="nm-combo-list d-none" id="nmParentList" role="listbox"></ul>
                                </div>
                                <div class="form-text" id="nmParentHint">Pick a group, or type a new name to create it.</div>
                                <div class="invalid-feedback d-block" data-err="parent_id"></div></div>
                            <div class="col-12"><label class="form-label" for="nmDesc">Description</label>
                                <textarea class="form-control" id="nmDesc" name="description" rows="3" maxlength="5000" placeholder="Shown on the board. Markdown: **bold**, *italic*, `code`, [link](https://…), - list"></textarea></div>
                            <div class="col-12"><label class="form-label" for="nmTags">Tags</label>
                                <input class="form-control" id="nmTags" name="tags" maxlength="250" placeholder="Comma-separated, e.g. PLDT, Main line, Visayas"></div>
                        </div>
                    </div>
                    <!-- Checking -->
                    <div class="tab-pane fade" id="nmTabCheck" role="tabpanel">
                        <div class="row g-3">
                            <div class="col-sm-6 col-md-3"><label class="form-label" for="nmInt"><span data-for="push">Expect a push every</span><span data-for="ping tcp http keyword json dns docker service websocket group manual smtp snmp mqtt redis sip steam mysql">Check every</span></label>
                                <div class="input-group"><input class="form-control" id="nmInt" name="interval_s" type="number" min="20" max="86400" value="60"><span class="input-group-text">sec</span></div><div class="form-text">20 sec minimum</div></div>
                            <div class="col-sm-6 col-md-3" data-for="ping tcp http keyword json dns docker service websocket push smtp snmp mqtt redis sip steam mysql"><label class="form-label" for="nmRet">Retries</label>
                                <input class="form-control" id="nmRet" name="retries" type="number" min="0" max="10" value="1"><div class="form-text">Tries before it is Down</div></div>
                            <div class="col-sm-6 col-md-3" data-for="ping tcp http keyword json dns docker service websocket push smtp snmp mqtt redis sip steam mysql"><label class="form-label" for="nmRetS">Retry every</label>
                                <div class="input-group"><input class="form-control" id="nmRetS" name="retry_s" type="number" min="10" max="86400" value="20"><span class="input-group-text">sec</span></div></div>
                            <div class="col-sm-6 col-md-3" data-for="ping tcp http keyword json dns docker service websocket smtp snmp mqtt redis sip steam mysql"><label class="form-label" for="nmTo"><span data-for="ping">Overall timeout</span><span data-for="tcp http keyword json dns docker service websocket smtp snmp mqtt redis sip steam mysql">Timeout</span></label>
                                <div class="input-group"><input class="form-control" id="nmTo" name="timeout_s" type="number" min="1" max="60" value="5"><span class="input-group-text">sec</span></div></div>

                            <!-- Ping advanced -->
                            <div class="col-12" data-for="ping"><div class="nm-subhead">Ping</div></div>
                            <div class="col-sm-6 col-md-3" data-for="ping"><label class="form-label" for="nmPCount">Max packets</label>
                                <input class="form-control" id="nmPCount" name="ping_count" type="number" min="1" max="10" value="1"><div class="form-text">Pings per check (1–10)</div></div>
                            <div class="col-sm-6 col-md-3" data-for="ping"><label class="form-label" for="nmPSize">Packet size</label>
                                <div class="input-group"><input class="form-control" id="nmPSize" name="ping_size" type="number" min="16" max="1472" value="56"><span class="input-group-text">bytes</span></div></div>
                            <div class="col-sm-6 col-md-3" data-for="ping"><label class="form-label" for="nmPPer">Per-ping timeout</label>
                                <div class="input-group"><input class="form-control" id="nmPPer" name="ping_per_timeout" type="number" min="1" max="10" value="2"><span class="input-group-text">sec</span></div></div>
                            <div class="col-sm-6 col-md-3 d-flex align-items-end" data-for="ping"><div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="ping_numeric" value="1" id="nmPNum" checked><label class="form-check-label" for="nmPNum">Numeric output <small class="text-muted d-block">No reverse DNS lookups</small></label></div></div>

                            <!-- HTTP options -->
                            <div class="col-12" data-for="http keyword json websocket"><div class="nm-subhead">HTTP options</div></div>
                            <div class="col-sm-6 col-md-3" data-for="http keyword json"><label class="form-label" for="nmMethod">Method</label>
                                <select class="form-select" id="nmMethod" name="http_method"><?php foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'] as $x): ?><option><?= $x ?></option><?php endforeach; ?></select></div>
                            <div class="col-sm-6 col-md-3" data-for="http keyword json"><label class="form-label" for="nmRedir">Max redirects</label>
                                <input class="form-control" id="nmRedir" name="max_redirects" type="number" min="0" max="20" value="10"><div class="form-text">0 = do not follow</div></div>
                            <div class="col-md-6" data-for="http keyword json"><label class="form-label" for="nmCodes">Accepted status codes</label>
                                <input class="form-control" id="nmCodes" name="accepted_codes" maxlength="60" value="200-299"><div class="invalid-feedback" data-err="accepted_codes"></div></div>
                            <div class="col-md-6" data-for="http keyword json"><label class="form-label" for="nmBody">Body</label>
                                <textarea class="form-control font-monospace small" id="nmBody" name="http_body" rows="3" maxlength="20000" placeholder='e.g. {"key": "value"} (sent with POST / PUT / PATCH)' spellcheck="false"></textarea></div>
                            <div class="col-md-6" data-for="http keyword json"><label class="form-label" for="nmHdr">Headers (JSON)</label>
                                <textarea class="form-control font-monospace small" id="nmHdr" name="http_headers" rows="3" maxlength="5000" placeholder='{"Authorization": "Bearer …"}' spellcheck="false"></textarea><div class="invalid-feedback" data-err="http_headers"></div></div>
                            <div class="col-12" data-for="http keyword json websocket"><div class="form-check"><input class="form-check-input" type="checkbox" name="ignore_tls" value="1" id="nmTls"><label class="form-check-label" for="nmTls">Ignore TLS/SSL errors (self-signed certificate)</label></div></div>

                            <!-- Alerts -->
                            <div class="col-12"><div class="nm-subhead">Notifications</div></div>
                            <div class="col-md-7">
                                <div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="notify" value="1" id="nmNotify" checked><label class="form-check-label" for="nmNotify"><b>Notify admins</b> when it goes Down and when it is back Up</label></div></div>
                            <div class="col-md-5"><label class="form-label small mb-1" for="nmResend">Resend notification if Down X times in a row</label>
                                <div class="input-group input-group-sm"><input class="form-control" id="nmResend" name="resend_every" type="number" min="0" max="1000" value="0"><span class="input-group-text">checks</span></div>
                                <div class="form-text">0 = do not resend</div></div>
                            <div class="col-md-7" data-for="http keyword json websocket smtp">
                                <div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="cert_notify" value="1" id="nmCertN" checked><label class="form-check-label" for="nmCertN"><b>Certificate expiry notification</b></label></div></div>
                            <div class="col-md-5" data-for="http keyword json websocket smtp"><div class="input-group input-group-sm"><span class="input-group-text">Warn when</span><input class="form-control" name="cert_days" type="number" min="1" max="365" value="14"><span class="input-group-text">days left</span></div></div>
                            <div class="col-md-7" data-for="ping tcp http keyword json websocket dns smtp snmp mqtt redis sip steam mysql">
                                <div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="domain_notify" value="1" id="nmDomN"><label class="form-check-label" for="nmDomN"><b>Domain name expiry notification</b></label></div>
                                <div class="form-text" id="nmDomHint">Checked once a day using the public RDAP service (rdap.org). Works only for domain names, not IP addresses. Many .ph domains do not publish an expiry date.</div></div>
                            <div class="col-md-5" data-for="ping tcp http keyword json websocket dns smtp snmp mqtt redis sip steam mysql"><div class="input-group input-group-sm"><span class="input-group-text">Warn when</span><input class="form-control" name="domain_days" type="number" min="1" max="365" value="30"><span class="input-group-text">days left</span></div></div>
                            <div class="col-12 small text-muted">Warnings are sent at the number of days you set, then again at 7, 3 and 1 day left.</div>

                            <div class="col-12" data-for="ping tcp http keyword json dns docker service websocket push smtp snmp mqtt redis sip steam mysql">
                                <div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="upside_down" value="1" id="nmUpside"><label class="form-check-label" for="nmUpside"><b>Upside down mode</b> – flip the status: Up when it can NOT be reached (e.g. a backup line that should stay off)</label></div></div>
                            <div class="col-12" data-for="ping tcp http keyword json dns docker service websocket push smtp snmp mqtt redis sip steam mysql"><div class="nm-hint"><i class="bi bi-info-circle"></i>A failed check first shows <b class="text-warning">Pending</b> and is tried again after “Retry every”. It turns <b class="text-danger">Down</b> (and alerts) only when all retries fail.</div></div>
                            <div class="col-12" data-for="group"><div class="nm-hint"><i class="bi bi-info-circle"></i>A group is <b class="text-danger">Down</b> when any monitor inside it is Down, and <b class="text-success">Up</b> when all of them are up. Put monitors in it with their “Monitor group” setting.</div></div>
                        </div>
                    </div>
                    <!-- Details -->
                    <div class="tab-pane fade" id="nmTabInfo" role="tabpanel">
                        <div class="row g-3">
                            <div class="col-md-6"><label class="form-label" for="nmLoc">Location / address</label><input class="form-control" id="nmLoc" name="location" maxlength="200" placeholder="Branch address or rack / room"></div>
                            <div class="col-md-6"><label class="form-label" for="nmProv">ISP / provider</label><input class="form-control" id="nmProv" name="provider" maxlength="120" placeholder="PLDT, Globe, Converge…"></div>
                            <div class="col-md-4"><label class="form-label" for="nmAcct">Account / circuit no.</label><input class="form-control" id="nmAcct" name="account_no" maxlength="120"></div>
                            <div class="col-md-4"><label class="form-label" for="nmBw">Plan / bandwidth</label><input class="form-control" id="nmBw" name="bandwidth" maxlength="60" placeholder="e.g. 200 Mbps"></div>
                            <div class="col-md-4"><label class="form-label" for="nmContact">Contact / hotline</label><input class="form-control" id="nmContact" name="contact" maxlength="200" placeholder="Person, phone, ISP hotline"></div>
                            <div class="col-12"><label class="form-label" for="nmNotes">Notes &amp; information</label>
                                <textarea class="form-control" id="nmNotes" name="notes" rows="7" maxlength="20000" placeholder="Anything useful: equipment model, static IP block, gateway, how to reboot, who to call…"></textarea></div>
                        </div>
                    </div>
                    <!-- Logins -->
                    <div class="tab-pane fade" id="nmTabLogin" role="tabpanel">
                        <p class="text-muted small mb-2"><i class="bi bi-shield-lock me-1"></i>Passwords are encrypted. Leave a password blank to keep the saved one. Viewing or copying a password is recorded in Logs.</p>
                        <div class="invalid-feedback d-block mb-2" data-err="secrets"></div>
                        <div id="nmLogins" class="nm-logins-edit"></div>
                        <button type="button" class="btn btn-sm btn-outline-primary" id="nmAddLogin"><i class="bi bi-plus-lg me-1"></i>Add login</button>
                    </div>
                </div>
                </div><!-- /#nmFormMain -->
            </div>
            <div class="modal-footer">
                <span class="me-auto small text-muted" id="nmFormHint"></span>
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="nmSaveBtn"><i class="bi bi-check2 me-1"></i>Save</button>
            </div>
        </form>
    </div>
</div>

<!-- ===== MAINTENANCE ===== -->
<div class="modal fade" id="nmMaintModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" id="nmMaintForm">
            <div class="modal-header nm-modal-head"><h5 class="modal-title"><i class="bi bi-cone-striped me-2"></i>Maintenance</h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <p class="small text-muted">While in maintenance, this entry is not checked and sends no alerts. It shows as <b>Maintenance</b> on the board.</p>
                <label class="form-label">For how long?</label>
                <div class="nm-dur" role="radiogroup">
                    <?php foreach ([30 => '30 min', 60 => '1 hour', 120 => '2 hours', 240 => '4 hours', 480 => '8 hours', 1440 => '1 day'] as $m => $l): ?>
                        <label><input type="radio" name="minutes" value="<?= $m ?>" <?= $m === 60 ? 'checked' : '' ?>><span><?= $l ?></span></label>
                    <?php endforeach; ?>
                    <label><input type="radio" name="minutes" value="custom"><span>Until…</span></label>
                </div>
                <input type="datetime-local" class="form-control mt-2 d-none" name="until" id="nmMaintUntil">
                <label class="form-label mt-3" for="nmMaintNote">Reason (optional)</label>
                <input class="form-control" id="nmMaintNote" name="note" maxlength="200" placeholder="e.g. ISP scheduled repair, router replacement">
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Start maintenance</button></div>
        </form>
    </div>
</div>

<!-- ===== EXPORT (BACKUP FILE) ===== -->
<div class="modal fade" id="nmExpModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" id="nmExpForm" autocomplete="off" novalidate>
            <div class="modal-header nm-modal-head"><h5 class="modal-title"><i class="bi bi-box-arrow-up me-2"></i>Backup file</h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <p class="small text-muted">Download every setting, monitor group, description, notes and login details in one file. Open <b>Import</b> on the other server (e.g. Production) and choose this file. You do not need to type the entries again.</p>
                <label class="form-label">Which monitors?</label>
                <div class="nm-dur" role="radiogroup">
                    <label><input type="radio" name="which" value="all" checked><span>All (<b data-exp-all>0</b>)</span></label>
                    <label><input type="radio" name="which" value="shown"><span>Only the ones shown by the filter (<b data-exp-shown>0</b>)</span></label>
                </div>
                <div class="form-check form-switch mt-3">
                    <input class="form-check-input" type="checkbox" id="nmExpPw" name="secrets" value="1"<?= $nmCfg['perms']['reveal'] ? '' : ' disabled' ?>>
                    <label class="form-check-label" for="nmExpPw"><b>Include passwords</b><?= $nmCfg['perms']['reveal'] ? '' : ' <small class="text-muted">(you need the "Show / copy passwords" permission)</small>' ?></label>
                </div>
                <div class="d-none mt-2" id="nmExpPwBox">
                    <div class="nm-hint mb-2"><i class="bi bi-shield-lock"></i>The passwords are locked with a passphrase that you choose now. The other server asks for it during import. Without it, the passwords cannot be read, so keep it apart from the file.</div>
                    <div class="row g-2">
                        <div class="col-sm-6"><input class="form-control" type="password" name="passphrase" placeholder="Passphrase (8+ characters)" autocomplete="new-password"></div>
                        <div class="col-sm-6"><input class="form-control" type="password" name="passphrase2" placeholder="Type it again" autocomplete="new-password"></div>
                    </div>
                    <div class="invalid-feedback d-block" data-exp-err></div>
                </div>
                <p class="small text-muted mt-3 mb-0">History (heartbeats, uptime, incidents) is not included; the other server starts its own. Push monitors keep their push URL token when it is free there.</p>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary" id="nmExpGo"><i class="bi bi-download me-1"></i>Download</button></div>
        </form>
    </div>
</div>

<!-- ===== IMPORT ===== -->
<div class="modal fade" id="nmImpModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <form class="modal-content" id="nmImpForm" autocomplete="off" novalidate>
            <div class="modal-header nm-modal-head"><h5 class="modal-title"><i class="bi bi-box-arrow-in-down me-2"></i>Import monitors</h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <label class="form-label" for="nmImpFile">Backup file (.json from <b>Export → Backup file</b>)</label>
                <input class="form-control" type="file" id="nmImpFile" accept=".json,application/json">
                <div class="small text-muted mt-1" id="nmImpInfo"></div>
                <div class="d-none mt-3" id="nmImpPwBox">
                    <label class="form-label" for="nmImpPass">Passphrase <small class="text-muted">(this file has passwords)</small></label>
                    <input class="form-control" type="password" id="nmImpPass" placeholder="The passphrase used when the file was made; blank = import without passwords" autocomplete="off">
                    <div class="invalid-feedback d-block" data-imp-err></div>
                </div>
                <label class="form-label mt-3">If a monitor is already here (same type and address)</label>
                <div class="nm-dur" role="radiogroup" id="nmImpDup">
                    <label><input type="radio" name="dup" value="skip" checked><span>Skip it</span></label>
                    <?php if ($nmCfg['perms']['edit']): ?><label><input type="radio" name="dup" value="update"><span>Update it with the file</span></label><?php endif; ?>
                    <label><input type="radio" name="dup" value="copy"><span>Add it again</span></label>
                </div>
                <div id="nmImpPreview" class="mt-3"></div>
            </div>
            <div class="modal-footer">
                <span class="me-auto small text-muted" id="nmImpHint">Choose a file to see what will be imported.</span>
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="nmImpGo" disabled><i class="bi bi-check2 me-1"></i>Import</button>
            </div>
        </form>
    </div>
</div>

<div class="nm-tip" id="nmTip" role="tooltip" hidden></div>

<script>window.NM_CFG = <?= json_encode($nmCfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) ?>;</script>
<script src="../assets/js/netmon_chart.js?v=<?= $nmV('js/netmon_chart.js') ?>"></script>
<script src="../assets/js/netmon.js?v=<?= $nmV('js/netmon.js') ?>"></script>
