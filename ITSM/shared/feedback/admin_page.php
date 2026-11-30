<?php
/*
 * ============================================================================
 *  FEEDBACK - PAGE NG ADMIN / DEV (issue triage)
 * ============================================================================
 *  ANO ITO : Issue tracker ng system (kaparehong ayos ng ibang list page):
 *            bilang, table na may search at filter, Create issue at Details na
 *            pop-up (triage, usapan, environment, GitHub). AJAX ang lahat.
 *  GAMIT   : ?page=feedback  (admin portal) ; &open=12 ; &create=1
 *  DATA    : lib.php, github.php ; ?ajax=feedback
 *  OUTPUT  : HTML. Galaw: feedback_form.js, feedback_admin.js
 * ============================================================================
 */
if (!isset($conn)) { http_response_code(403); exit('Forbidden.'); }
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/github.php';
fb_schema($conn);
if (!fb_can($conn, 'afeedback.view')) { echo perm_page_lock('afeedback.view', 'the issues'); return; }
$fbE = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$opt = static function (array $list, ?string $none = null) use ($fbE) { $h = $none !== null ? '<option value="">' . $fbE($none) . '</option>' : ''; foreach ($list as $k => $v) $h .= '<option value="' . $fbE($k) . '">' . $fbE($v) . '</option>'; return $h; };
$types = array_map(static fn($t) => $t[3], fb_types());
$stats = array_map(static fn($t) => $t[1], fb_statuses());
$sevs  = array_map(static fn($t) => $t[0], fb_severities());
$ids   = fb_staff($conn);
$people = [];
foreach ($ids ? fb_utf8($conn->query('SELECT user_id, fullname FROM user_tb WHERE user_id IN (' . implode(',', $ids) . ') ORDER BY fullname')->fetch_all(MYSQLI_ASSOC)) : [] as $p) $people[$p['user_id']] = $p['fullname'];
$areas = fb_areas('admin');
$areas = array_combine($areas, $areas);
?>
<link rel="stylesheet" href="../assets/css/inventory_table.css">
<link rel="stylesheet" href="../assets/css/lmr_table.css">
<link rel="stylesheet" href="../assets/css/assets_page.css">
<link rel="stylesheet" href="../assets/css/purch_page.css">
<link rel="stylesheet" href="../assets/css/feedback.css">

<div class="ap-head">
    <span class="ap-head-icon"><i class="fa-solid fa-bug"></i></span>
    <div class="min-w-0"><h4 class="ap-title">Issues</h4><div class="ap-sub">Bugs, enhancements, UX reports and questions about this system.</div></div>
</div>

<div class="pp-kpis" role="group" aria-label="Quick filters">
    <?php foreach (['new' => ['fa-inbox', 'New'], 'bugs' => ['fa-bug', 'Open bugs'], 'critical' => ['fa-bolt', 'Open critical'], 'mine' => ['fa-user-check', 'Assigned to me'], 'nogh' => ['fa-code-branch', 'Open, no GitHub issue']] as $k => [$ic, $lb]): ?>
    <button type="button" class="pp-kpi<?= $k === 'critical' ? ' pp-t-red' : '' ?>" data-fb-q="<?= $k ?>"><span class="pp-kpi-ico"><i class="fa-solid <?= $ic ?>"></i></span><span><b>0</b><small><?= $lb ?></small></span></button>
    <?php endforeach; ?>
</div>

<div class="dropdown d-inline-block" id="fbFilterDropdown">
    <button type="button" class="inv-icon-btn position-relative" id="fbFilterBtn" data-bs-toggle="dropdown" data-bs-auto-close="outside" data-bs-display="static" aria-expanded="false" aria-label="Filter" title="Filter"><i class="bi bi-funnel"></i><span class="inv-filter-dot d-none" title="Filters applied"></span></button>
    <div class="dropdown-menu shadow inv-filter-menu p-3">
        <div class="d-flex justify-content-between align-items-center mb-2"><span class="fw-semibold text-primary"><i class="bi bi-funnel me-1"></i> Filter Issues</span><a href="#" class="small text-decoration-none" data-fb-reset>Reset</a></div>
        <form id="fbFilterForm" class="row g-2" data-no-guard>
            <div class="col-6"><label class="form-label" for="ffStatus">Status</label><select class="form-select" id="ffStatus" name="status"><option value="open">All open</option><option value="">All</option><?= $opt($stats) ?></select></div>
            <div class="col-6"><label class="form-label" for="ffType">Type</label><select class="form-select" id="ffType" name="type"><?= $opt($types, 'All') ?></select></div>
            <div class="col-6"><label class="form-label" for="ffSev">Severity</label><select class="form-select" id="ffSev" name="severity"><?= $opt($sevs, 'All') ?></select></div>
            <div class="col-6"><label class="form-label" for="ffWho">Assignee</label><select class="form-select" id="ffWho" name="assigned_to"><option value="">All</option><option value="0">Unassigned</option><?= $opt($people) ?></select></div>
            <div class="col-12"><label class="form-label" for="ffArea">Component</label><select class="form-select" id="ffArea" name="area"><?= $opt($areas, 'All') ?></select></div>
        </form>
        <div class="d-flex justify-content-end gap-2 mt-3"><button type="button" class="btn btn-light btn-sm" data-fb-close>Cancel</button><button type="submit" form="fbFilterForm" class="btn btn-primary btn-sm"><i class="fas fa-search me-1"></i> Apply</button></div>
    </div>
</div>

<div class="card ap-card mb-4" data-table="requestsTable">
    <div class="card-header d-none"><div id="fbToolbar" class="d-flex flex-wrap gap-2 justify-content-end"><button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#fbFormModal"><i class="fas fa-plus me-1"></i> Create issue</button></div></div>
    <div class="card-body">
        <?php include __DIR__ . '/../../admin/inventory/includes/table_skeleton.php'; ?>
        <div class="lmr-table-wrap ap-table-wrap">
            <table id="requestsTable" class="table inv-table lmr-table align-middle"><thead><tr><th>Ref</th><th>Title</th><th>Type</th><th>Severity</th><th>Priority</th><th>Status</th><th>Component</th><th>Assignee</th><th>GitHub</th><th>Created</th></tr></thead><tbody></tbody></table>
        </div>
    </div>
</div>

<?php include __DIR__ . '/form_modal.php'; ?>

<!-- ===== DETAILS POP-UP ===== -->
<div class="modal fade fb-details" id="faView" tabindex="-1" aria-labelledby="faTitle" aria-hidden="true">
    <button type="button" class="lmr-nav-btn lmr-nav-prev" data-fb-step="-1" title="Previous (←)" aria-label="Previous issue"><i class="bi bi-chevron-left"></i></button>
    <button type="button" class="lmr-nav-btn lmr-nav-next" data-fb-step="1" title="Next (→)" aria-label="Next issue"><i class="bi bi-chevron-right"></i></button>
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable"><div class="modal-content border-0 shadow-lg">
        <div class="modal-header lmr-modal-head"><div class="min-w-0"><h5 class="modal-title mb-0 text-truncate" id="faTitle">—</h5><div class="small text-white-50 text-truncate" id="faSub"></div></div><span class="lmr-nav-counter ms-auto me-3" data-fb-counter></span><button type="button" class="btn-close btn-close-white m-0" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body p-4"><div class="row g-3">
            <div class="col-lg-7 d-flex flex-column gap-3">
                <div class="detail-card lmr-card p-3 rounded-3 bg-light-subtle"><h6 class="lmr-card-head"><i class="bi bi-card-text me-2"></i>Description</h6><div id="faText"></div><div class="fb-shots" id="faFiles"></div></div>
                <div class="detail-card lmr-card p-3 rounded-3 bg-light-subtle"><h6 class="lmr-card-head"><i class="bi bi-clock-history me-2"></i>Activity</h6><div class="fb-talk" id="faTalk"></div>
                    <form class="fb-reply-dev" id="faReply" data-no-guard>
                        <div class="btn-group btn-group-sm mb-2" role="group" aria-label="Message type"><button type="button" class="btn btn-outline-primary active" data-kind="reply">Reply to reporter</button><button type="button" class="btn btn-outline-primary" data-kind="note">Internal note</button></div>
                        <textarea class="form-control" rows="3" maxlength="4000" aria-label="Message" placeholder="Write a message…"></textarea><div class="text-end mt-2"><button type="submit" class="btn btn-primary btn-sm">Send reply</button></div></form></div>
            </div>
            <div class="col-lg-5 d-flex flex-column gap-3">
                <form id="faEdit" class="detail-card lmr-card p-3 rounded-3 bg-light-subtle" data-no-guard><h6 class="lmr-card-head"><i class="bi bi-sliders me-2"></i>Triage</h6>
                    <div class="row g-2">
                        <div class="col-6"><label class="form-label" for="feStatus">Status</label><select class="form-select" id="feStatus" name="status"><?= $opt($stats) ?></select></div>
                        <div class="col-6"><label class="form-label" for="feType">Type</label><select class="form-select" id="feType" name="type"><?= $opt($types) ?></select></div>
                        <div class="col-6"><label class="form-label" for="feSev">Severity</label><select class="form-select" id="feSev" name="severity"><?= $opt($sevs, 'None') ?></select></div>
                        <div class="col-6"><label class="form-label" for="fePri">Priority</label><select class="form-select" id="fePri" name="priority"><?= $opt(array_combine(fb_priorities(), ['P0 (now)', 'P1 (next)', 'P2 (planned)', 'P3 (backlog)']), 'None') ?></select></div>
                        <div class="col-6"><label class="form-label" for="feArea">Component</label><select class="form-select" id="feArea" name="area"><?= $opt($areas) ?></select></div>
                        <div class="col-6"><label class="form-label" for="feWho">Assignee</label><select class="form-select" id="feWho" name="assigned_to"><option value="0">Unassigned</option><?= $opt($people) ?></select></div>
                        <div class="col-12 fb-dup" hidden><label class="form-label" for="feDup">Duplicate of</label><input class="form-control" id="feDup" name="duplicate_of" placeholder="FB-00012"></div>
                    </div>
                    <div class="d-flex align-items-center justify-content-between mt-3"><span class="small text-muted">Reporter sees: <b id="faUserWord"></b></span><button type="submit" class="btn btn-primary btn-sm" id="faSave" disabled><i class="fas fa-save me-1"></i>Save Changes</button></div></form>
                <div class="detail-card lmr-card p-3 rounded-3 bg-light-subtle"><h6 class="lmr-card-head"><i class="bi bi-github me-2"></i>GitHub issue</h6><div id="faGh"></div></div>
                <div class="detail-card lmr-card p-3 rounded-3 bg-light-subtle"><h6 class="lmr-card-head"><i class="bi bi-person me-2"></i>Reporter and environment</h6><div class="row g-2" id="faEnv"></div></div>
            </div>
        </div></div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button></div>
    </div></div>
</div>

<!-- ===== GITHUB POP-UP ===== -->
<div class="modal fade" id="faGhModal" tabindex="-1" aria-labelledby="faGhT" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><form class="modal-content border-0 shadow-lg" id="faGhForm" data-no-guard>
        <div class="modal-header lmr-modal-head"><div class="min-w-0"><h5 class="modal-title mb-0" id="faGhT"><i class="bi bi-github me-2"></i>Create GitHub issue</h5><div class="small text-white-50" id="faGhRepo"></div></div><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body p-4">
            <div class="alert alert-warning small" id="faGhWarn" data-no-toast role="status"></div>
            <div class="row g-3">
                <div class="col-md-9"><label class="form-label" for="ghTitle">Title <span class="text-danger">*</span></label><input class="form-control" id="ghTitle" name="title" maxlength="200" required></div>
                <div class="col-md-3"><label class="form-label" for="ghLabel">Label</label><select class="form-select" id="ghLabel" name="label"><option value="">None</option><option>bug</option><option>enhancement</option><option>question</option><option>documentation</option></select></div>
                <div class="col-12"><label class="form-label" for="ghBody">Body (Markdown) <span class="text-danger">*</span></label><textarea class="form-control font-monospace" id="ghBody" name="body" rows="12" maxlength="12000" required></textarea></div>
                <div class="col-12" id="faGhOkWrap"><div class="form-check"><input type="checkbox" class="form-check-input" id="ghOk" name="public_ok" value="1"><label class="form-check-label" for="ghOk">I checked the text. It has no names, passwords or internal information.</label></div></div>
            </div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary px-4" id="faGhGo">Create issue</button></div>
    </form></div>
</div>
<script>window.FBA = <?= json_encode(['me' => (int) ($_SESSION['user_id'] ?? 0), 'canManage' => fb_can($conn, 'afeedback.manage'), 'canRepo' => fb_can($conn, 'afeedback.repo'),
    'sev' => fb_severities(), 'userWord' => array_map(static fn($s) => $s[0], fb_statuses())], JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script src="../assets/js/assets_page.js"></script>
<script src="../assets/js/feedback_form.js"></script>
<script src="../assets/js/feedback_admin.js"></script>
