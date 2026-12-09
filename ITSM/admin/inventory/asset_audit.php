<?php
/*
 * ============================================================================
 *  AUDIT & CHECK  (?page=inventory/asset_audit)
 * ============================================================================
 *  ANO ITO : Isang page para matiyak na tama ang records ng assets:
 *              1. Physical audit  - mag-ikot, i-scan ang QR (o i-type ang
 *                 code / serial). Lalabas kung alin ang Found, Not found
 *                 yet at Not on this list. Sa dulo, puwedeng i-Mark as
 *                 Missing ang hindi nakita.
 *              2. Data check      - listahan ng records na hindi tugma
 *                 (hal. Qty 0 pero walang may hawak; hawak ng resigned na
 *                 user; doble na serial / code). Bawat isa may paliwanag.
 *              3. Item types      - alin ang "consumable" (nauubos) at alin
 *                 ang asset (binabalik / sinusubaybayan).
 *
 *  GAMIT   : Sidebar > Inventory > Audit & Check   (permission: assets.audit)
 *            Scanner (USB / Bluetooth) = parang keyboard: i-scan lang habang
 *            naka-focus ang Scan box. Camera: sa browser na may BarcodeDetector.
 *
 *  DATA    : includes/asset_api.php (asset_audit_*, asset_check, asset_type_mode)
 *            includes/asset_ledger.php
 *  OUTPUT  : HTML. Galaw: assets/js/asset_audit.js ; itsura: assets/css/asset_tools.css
 * ============================================================================
 */
include __DIR__ . '/../../includes/auth.php';
include __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../shared/helpers/permissions.php';
if (!perm_allowed($conn, 'assets.audit', true)) {
    echo perm_page_lock('assets.audit', 'Audit & Check');
    return;
}
require_once __DIR__ . '/includes/asset_ledger.php';
$assetOn = asset_ready($conn);
$aaH = static fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
if (!$assetOn) {
    echo '<div class="alert alert-warning m-3">Asset history could not be set up. Please contact the system administrator (see System Logs).</div>';
    return;
}
$aaLocs  = $conn->query('SELECT desktop_area_id id, area FROM desktop_area_tb ORDER BY area')->fetch_all(MYSQLI_ASSOC);
$aaTypes = $conn->query("SELECT t.type_id, t.type_name, t.description, COALESCE(t.tracking_mode, IF(t.type_id = 8, 'consumable', 'asset')) mode,
                                (SELECT COUNT(*) FROM item_tb i WHERE i.type_id = t.type_id AND IFNULL(i.is_archived, 0) = 0) n
                         FROM item_type t ORDER BY t.type_name")->fetch_all(MYSQLI_ASSOC);
?>
<link rel="stylesheet" href="../assets/css/assets_page.css">
<link rel="stylesheet" href="../assets/css/inventory_table.css">
<link rel="stylesheet" href="../assets/css/asset_tools.css">

<div class="ap-head">
    <span class="ap-head-icon"><i class="bi bi-clipboard-check"></i></span>
    <div class="min-w-0">
        <h4 class="ap-title">Audit &amp; Check</h4>
        <div class="ap-sub">Check that every asset is where the records say it is, and fix records that do not add up.</div>
    </div>
</div>

<ul class="nav nav-tabs aa-tabs mb-3" role="tablist">
    <li class="nav-item" role="presentation">
        <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#aaTabAudit" type="button" role="tab"><i class="bi bi-qr-code-scan me-1"></i>Physical audit</button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link" data-bs-toggle="tab" data-bs-target="#aaTabCheck" type="button" role="tab" id="aaCheckTabBtn"><i class="bi bi-ui-checks me-1"></i>Data check <span class="badge rounded-pill text-bg-danger ms-1 d-none" id="aaCheckBadge"></span></button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link" data-bs-toggle="tab" data-bs-target="#aaTabTypes" type="button" role="tab"><i class="bi bi-tags me-1"></i>Item types</button>
    </li>
</ul>

<div class="tab-content">

    <!-- ================================================================
         1. PHYSICAL AUDIT
         ================================================================ -->
    <div class="tab-pane fade show active" id="aaTabAudit" role="tabpanel">

        <!-- Listahan + Start (nakatago habang may bukas na audit) -->
        <div id="aaHome">
            <div class="row g-3">
                <div class="col-lg-5">
                    <form class="aa-card" id="aaStartForm">
                        <h6 class="fw-bold mb-1"><i class="bi bi-play-circle me-1"></i>Start an audit</h6>
                        <p class="small text-muted">Pick what you will check, then walk around and scan each QR sticker.
                            Items without a location yet: audit by location with “Update location” on, and the scans fill it in.</p>
                        <div class="mb-2">
                            <label class="form-label small fw-semibold" for="aaTitle">Name</label>
                            <input class="form-control" id="aaTitle" name="title" maxlength="150" placeholder="e.g. HIMC IT room — Dec 2026">
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <label class="form-label small fw-semibold" for="aaLoc">Location</label>
                                <select class="form-select" id="aaLoc" name="location_id">
                                    <option value="">All locations</option>
                                    <?php foreach ($aaLocs as $l): ?><option value="<?= (int) $l['id'] ?>"><?= $aaH($l['area']) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6">
                                <label class="form-label small fw-semibold" for="aaType">Type</label>
                                <select class="form-select" id="aaType" name="type_id">
                                    <option value="">All types</option>
                                    <?php foreach ($aaTypes as $t): if ($t['mode'] === 'consumable') continue; ?><option value="<?= (int) $t['type_id'] ?>"><?= $aaH($t['type_name']) ?></option><?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" id="aaWithDesk" name="with_desktops" value="1" checked>
                            <label class="form-check-label small" for="aaWithDesk">Include desktops (scan the desktop QR)</label>
                        </div>
                        <button type="submit" class="btn btn-primary w-100"><i class="bi bi-qr-code-scan me-1"></i>Start audit</button>
                    </form>
                </div>
                <div class="col-lg-7">
                    <div class="aa-card h-100">
                        <h6 class="fw-bold mb-2"><i class="bi bi-list-check me-1"></i>Audits</h6>
                        <div class="table-responsive aa-list">
                            <table class="table table-sm table-hover align-middle mb-0">
                                <thead><tr><th>Name</th><th>Location / type</th><th class="text-end">Scans</th><th>Status</th><th>Started</th></tr></thead>
                                <tbody id="aaAuditRows"><tr><td colspan="5" class="text-muted">Loading…</td></tr></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Isang audit -->
        <div id="aaRun" class="d-none">
            <div class="d-flex align-items-center gap-2 mb-3 flex-wrap">
                <button type="button" class="btn btn-sm btn-outline-secondary" id="aaBack"><i class="bi bi-arrow-left me-1"></i>All audits</button>
                <h5 class="mb-0 fw-bold" id="aaRunTitle">—</h5>
                <span class="badge text-bg-light border" id="aaRunScope">—</span>
                <span class="badge" id="aaRunStatus">—</span>
                <button type="button" class="btn btn-sm btn-success ms-auto" id="aaFinishBtn"><i class="bi bi-flag-fill me-1"></i>Finish audit</button>
            </div>

            <div class="aa-nums mb-2">
                <div class="aa-num"><b id="aaNExpected">0</b><span>Expected</span></div>
                <div class="aa-num aa-ok"><b id="aaNFound">0</b><span>Found</span></div>
                <div class="aa-num aa-bad"><b id="aaNMissing">0</b><span>Not found yet</span></div>
                <div class="aa-num aa-warn"><b id="aaNOther">0</b><span>Not on this list / other area</span></div>
            </div>
            <div class="progress aa-progress mb-3"><div class="progress-bar bg-success" id="aaBar" style="width:0%"></div></div>

            <div class="row g-3">
                <div class="col-lg-5">
                    <div class="aa-card mb-3" id="aaScanCard">
                        <label class="form-label fw-semibold" for="aaCode"><i class="bi bi-upc-scan me-1"></i>Scan QR, or type code / serial / tag</label>
                        <form class="aa-scan" id="aaScanForm" autocomplete="off">
                            <input class="form-control" id="aaCode" placeholder="Scan here…" autofocus>
                            <button class="btn btn-primary" type="submit"><i class="bi bi-arrow-return-left"></i></button>
                            <button class="btn btn-outline-primary d-none" type="button" id="aaCamBtn" title="Use camera"><i class="bi bi-camera"></i></button>
                        </form>
                        <video id="aaCam" class="aa-camera mt-2 d-none" playsinline muted></video>
                        <div class="form-check mt-2 d-none" id="aaSetLocWrap">
                            <input class="form-check-input" type="checkbox" id="aaSetLoc" checked>
                            <label class="form-check-label small" for="aaSetLoc">Update the item's location to <b id="aaSetLocName"></b> when it is recorded elsewhere</label>
                        </div>
                        <div id="aaChoices" class="mt-2"></div>
                        <div id="aaLast" class="mt-2 small"></div>
                    </div>
                    <div class="aa-card">
                        <h6 class="fw-bold mb-2">Scans</h6>
                        <ul class="aa-feed" id="aaFeed"></ul>
                    </div>
                </div>
                <div class="col-lg-7">
                    <div class="aa-card mb-3">
                        <div class="d-flex align-items-center mb-2">
                            <h6 class="fw-bold mb-0 text-danger"><i class="bi bi-question-circle me-1"></i>Not found yet</h6>
                            <span class="small text-muted ms-2">(checked ones will be marked Missing when you finish)</span>
                        </div>
                        <div class="aa-list">
                            <table class="table table-sm align-middle mb-0">
                                <thead><tr><th style="width:2rem"><input type="checkbox" class="form-check-input" id="aaMissAll" checked aria-label="Select all"></th><th>Item</th><th>Status / with</th></tr></thead>
                                <tbody id="aaMissRows"></tbody>
                            </table>
                        </div>
                        <div id="aaDeskMiss" class="small mt-2"></div>
                    </div>
                    <div class="aa-card">
                        <h6 class="fw-bold mb-2 text-success"><i class="bi bi-check2-circle me-1"></i>Found</h6>
                        <div class="aa-list">
                            <table class="table table-sm align-middle mb-0"><tbody id="aaFoundRows"></tbody></table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ================================================================
         2. DATA CHECK
         ================================================================ -->
    <div class="tab-pane fade" id="aaTabCheck" role="tabpanel">
        <div class="d-flex align-items-center mb-2">
            <p class="text-muted small mb-0">Records that do not add up. Fix the red ones first. Click a group to see the items.</p>
            <button type="button" class="btn btn-sm btn-outline-primary ms-auto" id="aaCheckRun"><i class="bi bi-arrow-clockwise me-1"></i>Check again</button>
        </div>
        <div id="aaChecks"><div class="text-muted">Loading…</div></div>
    </div>

    <!-- ================================================================
         3. ITEM TYPES (tracking)
         ================================================================ -->
    <div class="tab-pane fade" id="aaTabTypes" role="tabpanel">
        <div class="aa-card" style="max-width: 760px;">
            <p class="small text-muted">
                <b>Asset</b>: each unit is tracked (who has it, where it is, returned or not).
                <b>Consumable</b>: supplies that get used up (ink, paper). Issuing one does not make anyone accountable,
                and quantity 0 means “used up”, not “missing”.
            </p>
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>Type</th><th class="text-end">Items</th><th style="width: 12rem">Tracking</th></tr></thead>
                <tbody>
                <?php foreach ($aaTypes as $t): ?>
                    <tr>
                        <td><b><?= $aaH($t['type_name']) ?></b><div class="small text-muted"><?= $aaH($t['description']) ?></div></td>
                        <td class="text-end"><?= (int) $t['n'] ?></td>
                        <td>
                            <select class="form-select form-select-sm aa-type-mode" data-type-id="<?= (int) $t['type_id'] ?>" aria-label="Tracking of <?= $aaH($t['type_name']) ?>">
                                <option value="asset"<?= $t['mode'] === 'asset' ? ' selected' : '' ?>>Asset (tracked)</option>
                                <option value="consumable"<?= $t['mode'] === 'consumable' ? ' selected' : '' ?>>Consumable</option>
                            </select>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Tapusin ang audit -->
<div class="modal fade" id="aaFinishModal" tabindex="-1" aria-labelledby="aaFinishTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header">
                <h5 class="modal-title" id="aaFinishTitle"><i class="bi bi-flag-fill me-2 text-success"></i>Finish audit</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p id="aaFinishText" class="mb-2"></p>
                <label class="form-label small fw-semibold" for="aaFinishNote">Note (optional)</label>
                <textarea class="form-control" id="aaFinishNote" rows="2" maxlength="1000" placeholder="e.g. Room 2 cabinet was locked"></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Keep scanning</button>
                <button type="button" class="btn btn-success" id="aaFinishGo">Finish</button>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/asset_modals.php';   // "Status…" sa Data check ?>
<script src="../assets/js/asset_tools.js"></script>
<script src="../assets/js/asset_audit.js"></script>
