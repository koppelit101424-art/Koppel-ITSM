<?php
/*
 * ============================================================================
 *  FEEDBACK - PAGE NG USER
 * ============================================================================
 *  ANO ITO : Mga report ko tungkol sa system (kaparehong ayos ng IT LMR):
 *            bilang sa itaas, table na may search at filter, "Send feedback"
 *            at Details na pop-up. Simpleng salita lang; AJAX ang lahat.
 *  GAMIT   : ?page=feedback  (user portal) ; &open=12 ; &create=1
 *  DATA    : lib.php ; ?ajax=feedback
 *  OUTPUT  : HTML. Galaw: feedback_form.js, feedback.js
 * ============================================================================
 */
if (!isset($conn)) { http_response_code(403); exit('Forbidden.'); }
require_once __DIR__ . '/lib.php';
fb_schema($conn);
$fbE = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="../assets/css/inventory_table.css">
<link rel="stylesheet" href="../assets/css/lmr_table.css">
<link rel="stylesheet" href="../assets/css/assets_page.css">
<link rel="stylesheet" href="../assets/css/purch_page.css">
<link rel="stylesheet" href="../assets/css/feedback.css">

<div class="ap-head">
    <span class="ap-head-icon"><i class="fa-solid fa-comment-dots"></i></span>
    <div class="min-w-0"><h4 class="ap-title">Feedback</h4><div class="ap-sub">Report a problem, share an idea or ask a question about this system.</div></div>
</div>

<div class="pp-kpis" role="group" aria-label="Quick filters">
    <?php foreach (['open' => ['fa-spinner', 'Open'], 'ask' => ['fa-circle-question', 'Waiting for your answer'], 'closed' => ['fa-circle-check', 'Finished'], '' => ['fa-layer-group', 'All']] as $k => [$ic, $lb]): ?>
    <button type="button" class="pp-kpi" data-fb-q="<?= $k ?>"><span class="pp-kpi-ico"><i class="fa-solid <?= $ic ?>"></i></span><span><b>0</b><small><?= $lb ?></small></span></button>
    <?php endforeach; ?>
</div>

<div class="dropdown d-inline-block" id="fbFilterDropdown">
    <button type="button" class="inv-icon-btn position-relative" id="fbFilterBtn" data-bs-toggle="dropdown" data-bs-auto-close="outside" data-bs-display="static" aria-expanded="false" aria-label="Filter" title="Filter"><i class="bi bi-funnel"></i><span class="inv-filter-dot d-none" title="Filters applied"></span></button>
    <div class="dropdown-menu shadow inv-filter-menu p-3">
        <div class="d-flex justify-content-between align-items-center mb-2"><span class="fw-semibold text-primary"><i class="bi bi-funnel me-1"></i> Filter Feedback</span><a href="#" class="small text-decoration-none" data-fb-reset>Reset</a></div>
        <form id="fbFilterForm" class="row g-2" data-no-guard>
            <div class="col-6"><label class="form-label" for="ffType">About</label><select class="form-select" id="ffType" name="type"><option value="">All</option><?php foreach (fb_types() as $k => $t): ?><option value="<?= $k ?>"><?= $fbE($t[0]) ?></option><?php endforeach; ?></select></div>
            <div class="col-6"><label class="form-label" for="ffStatus">Status</label><select class="form-select" id="ffStatus" name="status"><option value="">All</option><?php foreach (fb_statuses() as $k => $t): ?><option value="<?= $k ?>"><?= $fbE($t[0]) ?></option><?php endforeach; ?></select></div>
            <div class="col-12"><label class="form-label" for="ffArea">Where</label><select class="form-select" id="ffArea" name="area"><option value="">All</option><?php foreach (fb_areas('user') as $a): ?><option><?= $fbE($a) ?></option><?php endforeach; ?></select></div>
        </form>
        <div class="d-flex justify-content-end gap-2 mt-3"><button type="button" class="btn btn-light btn-sm" data-fb-close>Cancel</button><button type="submit" form="fbFilterForm" class="btn btn-primary btn-sm"><i class="fas fa-search me-1"></i> Apply</button></div>
    </div>
</div>

<div class="card ap-card mb-4" data-table="requestsTable">
    <div class="card-header d-none"><div id="fbToolbar" class="d-flex flex-wrap gap-2 justify-content-end"><button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#fbFormModal"><i class="fas fa-plus me-1"></i> Send feedback</button></div></div>
    <div class="card-body">
        <?php include __DIR__ . '/../../admin/inventory/includes/table_skeleton.php'; ?>
        <div class="lmr-table-wrap ap-table-wrap">
            <table id="requestsTable" class="table inv-table lmr-table align-middle"><thead><tr><th>Reference</th><th>Title</th><th>About</th><th>Where</th><th>Status</th><th>Created</th></tr></thead><tbody></tbody></table>
        </div>
    </div>
</div>

<?php include __DIR__ . '/form_modal.php'; ?>

<!-- ===== DETAILS POP-UP ===== -->
<div class="modal fade fb-details" id="fbView" tabindex="-1" aria-labelledby="fbVTitle" aria-hidden="true">
    <button type="button" class="lmr-nav-btn lmr-nav-prev" data-fb-step="-1" title="Previous (←)" aria-label="Previous"><i class="bi bi-chevron-left"></i></button>
    <button type="button" class="lmr-nav-btn lmr-nav-next" data-fb-step="1" title="Next (→)" aria-label="Next"><i class="bi bi-chevron-right"></i></button>
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><div class="modal-content border-0 shadow-lg">
        <div class="modal-header lmr-modal-head"><div class="min-w-0"><h5 class="modal-title mb-0 text-truncate" id="fbVTitle">—</h5><div class="small text-white-50 text-truncate" id="fbVSub"></div></div><span class="lmr-nav-counter ms-auto me-3" data-fb-counter></span><button type="button" class="btn-close btn-close-white m-0" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body p-4">
            <ol class="fb-steps" id="fbVSteps"></ol>
            <div class="fb-ask" id="fbVAsk" hidden></div>
            <div class="row g-3">
                <div class="col-md-7"><div class="detail-card lmr-card p-3 rounded-3 bg-light-subtle h-100"><h6 class="lmr-card-head"><i class="bi bi-card-text me-2"></i>Details</h6><div id="fbVText"></div><div class="fb-shots" id="fbVFiles"></div></div></div>
                <div class="col-md-5"><div class="detail-card lmr-card p-3 rounded-3 bg-light-subtle h-100"><h6 class="lmr-card-head"><i class="bi bi-info-circle me-2"></i>Report</h6><div id="fbVInfo"></div></div></div>
                <div class="col-12"><div class="detail-card lmr-card p-3 rounded-3 bg-light-subtle"><h6 class="lmr-card-head"><i class="bi bi-chat-left-text me-2"></i>Updates</h6><div class="fb-talk" id="fbVTalk"></div>
                    <form class="fb-reply" id="fbReply" data-no-guard><textarea class="form-control" rows="1" maxlength="2000" placeholder="Write a message…" aria-label="Write a message"></textarea><button type="submit" class="btn btn-primary">Send</button></form></div></div>
            </div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button></div>
    </div></div>
</div>
<script src="../assets/js/assets_page.js"></script>
<script src="../assets/js/feedback_form.js"></script>
<script src="../assets/js/feedback.js"></script>
