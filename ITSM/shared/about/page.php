<?php
/*
 * ============================================================================
 *  ABOUT ITSM - PAGE (shared: user + admin)
 * ============================================================================
 *  ANO ITO : Ano ang ITSM, version, at portfolio ng bawat contributor (portrait card;
 *            pop-up: tungkol sa kanya, ambag, skills, GitHub). Admin na may
 *            Manage settings: Add / Edit / Remove (pop-up, AJAX).
 *  GAMIT   : ?page=about
 *  DATA    : lib.php ; version: shared/changelogs (changelog.php)
 *  OUTPUT  : HTML. Itsura: about.css ; galaw: about.js
 * ============================================================================
 */
if (!isset($conn)) { http_response_code(403); exit('Forbidden.'); }
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/../helpers/changelog.php';
ab_schema($conn);
$abE    = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$abAdmin = defined('ITSM_PORTAL') && ITSM_PORTAL === 'admin';
$abCan  = ab_can($conn);
$abVer  = changelog_load($abAdmin ? 'admin' : 'user')[0] ?? null;
?>
<link rel="stylesheet" href="../assets/css/lmr_table.css">
<link rel="stylesheet" href="../assets/css/assets_page.css">
<link rel="stylesheet" href="../assets/css/about.css">

<div class="ap-head">
    <span class="ap-head-icon"><i class="fa-solid fa-circle-info"></i></span>
    <div class="min-w-0"><h4 class="ap-title">About ITSM</h4><div class="ap-sub">The system and the people who built it.</div></div>
</div>

<section class="card ab-card mb-3"><div class="card-body ab-info">
    <img src="../assets/img/Koppel.png" alt="Koppel Inc">
    <div class="min-w-0">
        <h5>Koppel ITSM</h5>
        <p>The internal IT service system of Koppel and its affiliates for tickets, material requests, assets and announcements.</p>
        <?php if ($abVer): ?><div class="ab-ver"><span class="lmr-status lmr-tone-blue"><?= $abE($abVer['version']) ?></span><button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#changelogModal"><i class="fas fa-clock-rotate-left me-1"></i><?= $abAdmin ? 'Change Logs' : "What's New" ?></button></div><?php endif; ?>
    </div>
</div></section>

<section class="card ab-card mb-3"><div class="card-body">
    <div class="ab-sec"><h6>Contributors <span id="abCount"></span></h6>
        <?php if ($abCan): ?><button type="button" class="btn btn-sm btn-primary" id="abAdd"><i class="fas fa-plus me-1"></i> Add contributor</button><?php endif; ?></div>
    <div class="ab-grid" id="abGrid"></div>
</div></section>

<?php if ($abAdmin): ?>
<section class="card ab-card mb-4"><div class="card-body">
    <div class="ab-sec"><h6>Open-source components</h6></div>
    <div class="ab-tools"><?php foreach (['Bootstrap', 'Bootstrap Icons', 'Font Awesome Free', 'jQuery', 'DataTables', 'Driver.js', 'PHPMailer', 'PHP QR Code'] as $t): ?><span><?= $t ?></span><?php endforeach; ?></div>
</div></section>
<?php endif; ?>

<!-- ===== PROFILE POP-UP ===== -->
<div class="modal fade" id="abView" tabindex="-1" aria-labelledby="abVName" aria-hidden="true">
    <button type="button" class="lmr-nav-btn lmr-nav-prev" data-ab-step="-1" title="Previous (←)" aria-label="Previous contributor"><i class="bi bi-chevron-left"></i></button>
    <button type="button" class="lmr-nav-btn lmr-nav-next" data-ab-step="1" title="Next (→)" aria-label="Next contributor"><i class="bi bi-chevron-right"></i></button>
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><div class="modal-content border-0 shadow-lg">
        <div class="modal-header lmr-modal-head"><h5 class="modal-title mb-0"><i class="bi bi-person-badge me-2"></i>Profile</h5><span class="lmr-nav-counter ms-auto me-3" id="abVCount"></span><button type="button" class="btn-close btn-close-white m-0" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body p-4" id="abVBody"></div>
        <div class="modal-footer"><?php if ($abCan): ?><button type="button" class="btn btn-outline-primary me-auto" id="abVEdit"><i class="bi bi-pencil-square me-1"></i>Edit</button><?php endif; ?><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button></div>
    </div></div>
</div>

<?php if ($abCan): ?>
<!-- ===== ADD / EDIT POP-UP ===== -->
<div class="modal fade" id="abModal" tabindex="-1" aria-labelledby="abModalT" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><form class="modal-content border-0 shadow-lg" id="abForm" autocomplete="off" novalidate data-no-guard>
        <div class="modal-header lmr-modal-head"><h5 class="modal-title" id="abModalT">Add contributor</h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body p-4"><input type="hidden" name="id"><input type="hidden" name="gh_photo"><input type="hidden" name="no_photo">
            <div class="row g-4">
                <div class="col-md-4" data-f="photo"><span class="form-label d-block">Portrait</span>
                    <div class="ab-pick" id="abPick"></div>
                    <div class="d-grid gap-2 mt-2"><label class="btn btn-sm btn-outline-primary mb-0"><i class="bi bi-upload me-1"></i>Upload<input type="file" class="visually-hidden" id="abPhoto" name="photo" accept=".jpg,.jpeg,.png,.webp"></label><button type="button" class="btn btn-sm btn-outline-secondary" id="abNoPhoto">Remove portrait</button></div>
                    <div class="form-text">JPG, PNG or WEBP, up to 5 MB.</div><div class="ab-err"></div></div>
                <div class="col-md-8"><div class="row g-3">
                    <div class="col-12" data-f="name"><label class="form-label" for="abName">Name <span class="text-danger">*</span></label><input class="form-control" id="abName" name="name" maxlength="100" list="abUsers"><datalist id="abUsers"></datalist><div class="ab-err"></div></div>
                    <div class="col-8" data-f="role"><label class="form-label" for="abRole">Role <span class="text-danger">*</span></label><input class="form-control" id="abRole" name="role" maxlength="80" placeholder="e.g. Developer, Tester, Project lead"><div class="ab-err"></div></div>
                    <div class="col-4"><label class="form-label" for="abOrder">Order</label><input type="number" class="form-control" id="abOrder" name="sort_order" min="0" max="9999"></div>
                    <div class="col-12" data-f="contribution"><label class="form-label" for="abCon">Contribution to ITSM</label><input class="form-control" id="abCon" name="contribution" maxlength="300"><div class="ab-err"></div></div>
                    <div class="col-12" data-f="github"><label class="form-label" for="abGh">GitHub username</label><div class="input-group"><span class="input-group-text">github.com/</span><input class="form-control" id="abGh" name="github" maxlength="60"><button type="button" class="btn btn-outline-secondary" id="abGhGet">Get profile</button></div><div class="ab-err"></div><div class="ab-ghbox" id="abGhBox"></div><div class="form-check mt-2"><input type="checkbox" class="form-check-input" id="abRepos" name="show_repos" value="1"><label class="form-check-label small" for="abRepos">Show the latest public repositories</label></div></div>
                </div></div>
                <div class="col-12" data-f="bio"><label class="form-label" for="abBio">About</label><textarea class="form-control" id="abBio" name="bio" rows="4" maxlength="2000"></textarea><div class="ab-err"></div></div>
                <div class="col-12" data-f="skills"><label class="form-label" for="abSkills">Skills</label><input class="form-control" id="abSkills" name="skills" maxlength="300" placeholder="Separate with commas, e.g. PHP, MySQL, JavaScript"><div class="ab-err"></div></div>
            </div></div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-danger me-auto d-none" id="abDel">Remove</button><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary px-4" id="abSave">Save</button></div>
    </form></div>
</div>
<?php endif; ?>
<script>window.ABOUT = <?= json_encode(['items' => ab_list($conn), 'can' => $abCan], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script src="../assets/js/about.js"></script>
