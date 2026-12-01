<?php
/*
 * ============================================================================
 *  CONTROL PANEL - PAGE (admin, staging lang)
 * ============================================================================
 *  ANO ITO : Commit at pull request, kopya ng database, at release sa
 *            Production 1 / 2. Lahat ng gawain ay pop-up + AJAX; may hakbang at
 *            log habang tumatakbo. Ang worker ang gumagawa (scripts/deploy).
 *  GAMIT   : ?page=deploy
 *  DATA    : ?ajax=deploy
 *  OUTPUT  : HTML. Itsura: deploy.css ; galaw: deploy.js
 * ============================================================================
 */
if (!isset($conn)) { http_response_code(403); exit('Forbidden.'); }
require_once __DIR__ . '/lib.php';
if (!dpw_staging()) { echo '<div class="alert alert-info">The Control Panel is only on the staging admin portal.</div>'; return; }
if (!dpw_can($conn, 'deploy.view')) { echo perm_page_lock('deploy.view', 'the control panel'); return; }
$_SESSION['deploy_csrf'] = $_SESSION['deploy_csrf'] ?? bin2hex(random_bytes(16));
$dpB = ['csrf' => $_SESSION['deploy_csrf'], 'can' => ['commit' => dpw_can($conn, 'deploy.commit'), 'db' => dpw_can($conn, 'deploy.db'), 'release' => dpw_can($conn, 'deploy.release')],
        'cmd' => 'bash ' . dirname(__DIR__, 3) . '/scripts/deploy/worker.sh init'];
$head = static fn(string $ic, string $t, string $id) => '<div class="modal-header lmr-modal-head"><h5 class="modal-title mb-0" id="' . $id . '"><i class="bi ' . $ic . ' me-2"></i><span>' . $t . '</span></h5><button type="button" class="btn-close btn-close-white ms-auto" data-bs-dismiss="modal" aria-label="Close"></button></div>';
$prForm = static function (string $p) { ?>
    <div class="col-12"><label class="form-label" for="<?= $p ?>Title">Pull request title <span class="text-danger">*</span></label><input class="form-control" id="<?= $p ?>Title" name="pr_title" maxlength="120" required></div>
    <div class="col-12"><label class="form-label" for="<?= $p ?>Sum">What changed <span class="text-danger">*</span></label><textarea class="form-control" id="<?= $p ?>Sum" name="pr_summary" rows="4" maxlength="4000" required placeholder="- One change per line"></textarea></div>
    <div class="col-12"><div class="d-flex align-items-end"><label class="form-label" for="<?= $p ?>Test">How to test <small class="text-muted">(optional)</small></label><button type="button" class="btn btn-sm btn-light ms-auto mb-1" id="dpSuggest"><i class="bi bi-magic me-1"></i> Suggest text</button></div><textarea class="form-control" id="<?= $p ?>Test" name="pr_test" rows="2" maxlength="3000"></textarea><div class="form-text">Steps someone can follow to check that it works.</div></div>
    <div class="col-md-6"><label class="form-label" for="<?= $p ?>Db">Database changes</label><textarea class="form-control" id="<?= $p ?>Db" name="pr_db" rows="2" maxlength="2000" placeholder="None"></textarea><div class="form-text">Filled in for you. No need to change it.</div></div>
    <div class="col-md-6"><label class="form-label" for="<?= $p ?>Risk">Risk and rollback <small class="text-muted">(optional)</small></label><textarea class="form-control" id="<?= $p ?>Risk" name="pr_risk" rows="2" maxlength="2000"></textarea><div class="form-text">What could go wrong, and how to go back.</div></div>
    <div class="col-12 dp-checks">
        <label><input type="checkbox" class="form-check-input" name="ck_tested" value="1"> Tested on staging</label>
        <label><input type="checkbox" class="form-check-input" name="ck_additive" value="1"> Database changes only add</label>
        <label><input type="checkbox" class="form-check-input" name="ck_changelog" value="1"> Change log updated</label>
    </div>
<?php };
?>
<link rel="stylesheet" href="../assets/css/inventory_table.css">
<link rel="stylesheet" href="../assets/css/lmr_table.css">
<link rel="stylesheet" href="../assets/css/assets_page.css">
<link rel="stylesheet" href="../assets/css/deploy.css">

<div class="ap-head">
    <span class="ap-head-icon"><i class="bi bi-rocket-takeoff"></i></span>
    <div class="min-w-0"><h4 class="ap-title">Control Panel</h4><div class="ap-sub">Pull requests, staging database and production releases.</div></div>
    <div class="dp-tools">
        <div class="dropdown d-none" id="dpAcct"><button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle dp-acct" data-bs-toggle="dropdown" aria-expanded="false"><img alt="" width="20" height="20" id="dpAcctImg"><span id="dpAcctName"></span></button><div class="dropdown-menu dropdown-menu-end shadow p-3 dp-acct-menu" id="dpAcctMenu"></div></div>
        <span class="dp-worker" id="dpWorker" role="status"><i></i><span>Checking</span></span>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#dpGuide"><i class="bi bi-question-circle me-1"></i> How it works</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="dpRefresh"><i class="bi bi-arrow-clockwise me-1"></i> Refresh</button>
    </div>
</div>
<!-- GITHUB: kailangan bago ang lahat -->
<section class="card ap-card mb-3 d-none" id="dpLock"><div class="card-body" id="dpLockBody"></div></section>

<div id="dpMain" class="d-none">
<div id="dpAlerts"></div>

<!-- ENVIRONMENTS -->
<section class="dp-envs" id="dpEnvs" aria-label="Environments"></section>

<!-- RELEASE FLOW -->
<section class="card ap-card mb-3"><div class="card-body dp-flowbar">
    <ol class="dp-flow" id="dpFlow" aria-label="Release steps"></ol>
    <div class="dp-next" id="dpNext"></div>
</div></section>

<!-- HANDLERS -->
<div class="dp-grid mb-3">
    <section class="card ap-card"><div class="card-body" id="dpGit"></div></section>
    <section class="card ap-card"><div class="card-body" id="dpDb"></div></section>
    <section class="card ap-card"><div class="card-body" id="dpRel"></div></section>
</div>

<!-- HISTORY -->
<section class="card ap-card mb-4"><div class="card-body">
    <div class="dp-sec"><h6>History</h6><button type="button" class="btn btn-sm btn-light ms-auto d-none" id="dpMore">Show all</button></div>
    <div class="table-responsive"><table class="table dp-hist align-middle mb-0"><thead><tr><th>Job</th><th>Status</th><th>Result</th><th>By</th><th>Started</th><th>Time</th></tr></thead><tbody id="dpHist"></tbody></table></div>
</div></section>

</div><!-- /dpMain -->

<!-- ===== SIGN IN WITH GITHUB ===== -->
<div class="modal fade" id="dpGh" tabindex="-1" aria-labelledby="dpGhT" aria-hidden="true" data-bs-backdrop="static"><div class="modal-dialog modal-dialog-centered"><div class="modal-content border-0 shadow-lg">
    <?= $head('bi-github', 'Sign in with GitHub', 'dpGhT') ?>
    <div class="modal-body p-4 text-center" id="dpGhBody"></div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal" id="dpGhClose">Cancel</button></div>
</div></div></div>

<!-- ===== GITHUB APP SETUP ===== -->
<div class="modal fade" id="dpApp" tabindex="-1" aria-labelledby="dpAppT" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><form class="modal-content border-0 shadow-lg" id="dpAppForm" data-no-guard novalidate autocomplete="off">
    <?= $head('bi-gear', 'GitHub setup', 'dpAppT') ?>
    <div class="modal-body p-4">
        <p class="small">Do this once. GitHub needs to know this system before anyone can sign in.</p>
        <ol class="dp-setup">
            <li>Sign in to GitHub as the repository owner and open <a href="https://github.com/settings/apps/new" target="_blank" rel="noopener">New GitHub App</a>.</li>
            <li><b>Name:</b> any name, for example <code>Koppel ITSM Control Panel</code>. <b>Homepage URL:</b> the repository link.</li>
            <li>Check <b>Enable Device Flow</b>. Under Webhook, uncheck <b>Active</b>.</li>
            <li><b>Repository permissions:</b> Contents <b>Read and write</b>, Pull requests <b>Read and write</b>. Leave the rest.</li>
            <li><b>Where can this app be installed:</b> choose <b>Any account</b> if other GitHub accounts will sign in. Then <b>Create GitHub App</b>.</li>
            <li>Open <b>Install App</b>, install it on the owner account, and select <b>only</b> the ITSM repository.</li>
            <li>Copy the <b>Client ID</b> (not the App ID) and paste it here. No client secret or private key is needed.</li>
        </ol>
        <div class="row g-3">
            <div class="col-md-6"><label class="form-label" for="dpClient">Client ID</label><input class="form-control" id="dpClient" name="client_id" maxlength="40" autocomplete="off" spellcheck="false"></div>
            <div class="col-md-6"><label class="form-label" for="dpAppPass">Your ITSM password</label><input type="password" class="form-control" id="dpAppPass" name="password" autocomplete="current-password"></div>
        </div>
        <div class="small text-danger mt-3" id="dpAppErr" role="alert"></div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary" id="dpAppGo">Check and save</button></div>
</form></div></div>

<!-- ===== COMMIT + PULL REQUEST ===== -->
<div class="modal fade" id="dpCommit" tabindex="-1" aria-labelledby="dpCommitT" aria-hidden="true"><div class="modal-dialog modal-xl modal-dialog-scrollable"><form class="modal-content border-0 shadow-lg" id="dpCommitForm" data-no-guard novalidate>
    <?= $head('bi-git', 'Commit and pull request', 'dpCommitT') ?>
    <div class="modal-body p-0"><div class="dp-commit">
        <div class="dp-files">
            <div class="dp-files-top"><label class="mb-0"><input type="checkbox" class="form-check-input me-1" id="dpAll"> <span id="dpSel">0 selected</span></label><input type="search" class="form-control form-control-sm" id="dpFind" placeholder="Search files" aria-label="Search files"></div>
            <div class="dp-list" id="dpList"></div>
        </div>
        <div class="dp-side">
            <div class="dp-note" id="dpPrNote"></div>
            <div id="dpDiffBox" class="d-none"><div class="d-flex align-items-center gap-2 mb-2"><button type="button" class="btn btn-sm btn-light" id="dpDiffBack"><i class="bi bi-arrow-left me-1"></i> Back to the form</button><b class="text-truncate" id="dpDiffName"></b></div><pre class="dp-diff" id="dpDiff"></pre></div>
            <div id="dpFormBox">
                <div class="dp-sec"><h6>Commit</h6></div>
                <div class="row g-3">
                    <div class="col-md-5"><label class="form-label" for="dpType">Type <span class="text-danger">*</span></label><select class="form-select" id="dpType" name="type" required><?php foreach (['feat' => 'New feature', 'fix' => 'Bug fix', 'refactor' => 'Code cleanup', 'perf' => 'Faster', 'style' => 'Look only', 'docs' => 'Documents', 'chore' => 'Maintenance', 'revert' => 'Revert'] as $k => $l): ?><option value="<?= $k ?>"><?= $l ?> (<?= $k ?>)</option><?php endforeach; ?></select></div>
                    <div class="col-md-7"><label class="form-label" for="dpScope">Module</label><input class="form-control" id="dpScope" name="scope" maxlength="30" placeholder="tickets, lmr, assets"></div>
                    <div class="col-12"><label class="form-label" for="dpSubject">Short description <span class="text-danger">*</span></label><input class="form-control" id="dpSubject" name="subject" maxlength="100" required><div class="form-text" id="dpPreview"></div></div>
                    <div class="col-12"><label class="form-label" for="dpBody">Details</label><textarea class="form-control" id="dpBody" name="body" rows="2" maxlength="3000"></textarea></div>
                </div>
                <div class="dp-sec mt-4"><h6>Pull request</h6></div>
                <div class="row g-3"><?php $prForm('dpPr'); ?></div>
            </div>
        </div>
    </div></div>
    <div class="modal-footer"><span class="me-auto small text-danger" id="dpCommitErr" role="alert"></span><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary" id="dpCommitGo"><i class="bi bi-cloud-arrow-up me-1"></i> <span>Commit and push</span></button></div>
</form></div></div>

<!-- ===== KUMPIRMASYON (merge, copy, release, switch, transfer, roll back) ===== -->
<div class="modal fade" id="dpDo" tabindex="-1" aria-labelledby="dpDoT" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><form class="modal-content border-0 shadow-lg" id="dpDoForm" data-no-guard novalidate autocomplete="off">
    <?= $head('bi-shield-check', 'Confirm', 'dpDoT') ?>
    <div class="modal-body p-4"><div id="dpDoBody"></div>
        <div class="row g-3 mt-1" id="dpDoAuth">
            <div class="col-md-6" id="dpDoTypeBox"><label class="form-label" for="dpDoType">Type <code id="dpDoWord"></code> to confirm</label><input class="form-control" id="dpDoType" name="confirm" autocomplete="off" spellcheck="false"><div class="invalid-feedback"></div></div>
            <div class="col-md-6"><label class="form-label" for="dpDoPass">Your password</label><input type="password" class="form-control" id="dpDoPass" name="password" autocomplete="current-password"><div class="invalid-feedback"></div></div>
        </div>
        <div class="small text-danger mt-3" id="dpDoErr" role="alert"></div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary" id="dpDoGo">Continue</button></div>
</form></div></div>

<!-- ===== TAKBO NG GAWAIN ===== -->
<div class="modal fade" id="dpJob" tabindex="-1" aria-labelledby="dpJobT" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><div class="modal-content border-0 shadow-lg">
    <?= $head('bi-list-check', 'Job', 'dpJobT') ?>
    <div class="modal-body p-4"><div class="dp-result" id="dpJobRes" role="status"></div><ol class="dp-steps" id="dpSteps"></ol>
        <details class="dp-logbox"><summary>Log</summary><pre id="dpLog" tabindex="0"></pre></details></div>
    <div class="modal-footer"><span class="me-auto small text-muted" id="dpJobHint"></span><a class="btn btn-outline-primary d-none" id="dpJobLink" target="_blank" rel="noopener">Open pull request</a><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button></div>
</div></div></div>

<!-- ===== PAANO GUMAGANA ===== -->
<div class="modal fade" id="dpGuide" tabindex="-1" aria-labelledby="dpGuideT" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><div class="modal-content border-0 shadow-lg">
    <?= $head('bi-question-circle', 'How it works', 'dpGuideT') ?>
    <div class="modal-body p-4 dp-guide">
        <h6>Two productions, one link</h6><p>Production 1 and Production 2 are two copies of the code. One is live, the other is free. A release always goes to the free one, so users are not interrupted. The next release goes to the other one.</p>
        <h6>Moving users</h6><p>After the switch, new logins open the new version. People who are already logged in keep working on the old version and see a message to log in again. When nobody is left, or when you choose to, finish the transfer. The old production is then free.</p>
        <h6>Scheduling the switch</h6><p>Choose Schedule release to release the newest merge and make it live at 12:00 AM or another time. If a release is already Ready, choose Schedule switch. It runs by itself, even when your browser and computer are off. The server must be on. Choose Everyone now when nobody is working. If a check fails, the live production stays as it is. The result is shown at the top of this page. Change, Go live now and Cancel are there while it is waiting.</p>
        <h6>GitHub account</h6><p>When GitHub sign-in is on, everyone signs in with their own GitHub account. Pushes, pull requests and merges are made as that account. Without write access to the repository, nothing here can be used. Your GitHub password is never entered in ITSM.</p>
        <h6>One database</h6><p>Both productions use the same database, so a ticket or LMR created in one is in the other right away. Because two versions can use it at the same time, a release may only add tables, columns and indexes. Removing or renaming is blocked. Do it in a later release, when no version uses the old column.</p>
        <h6>Going back</h6><p>Roll back makes the previous production live again. The database keeps all data.</p>
        <h6>Copying production to staging</h6><p>Production is only read. The copy is prepared and checked in a separate database first. Staging is replaced only when every check passes, and a backup is made before that.</p>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button></div>
</div></div></div>

<script>window.DEPLOY = <?= json_encode($dpB, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS) ?>;</script>
<script src="../assets/js/deploy.js"></script>
