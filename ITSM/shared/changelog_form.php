<?php
/*
 * ============================================================================
 *  CHANGE LOG FORM (New version / Edit)
 * ============================================================================
 *  ANO ITO : Pop-up form ng change log, kapareho ng Announcements (formatting
 *            toolbar). Heading = section (New, Improve, Fix ...); bawat bullet ay
 *            may "Who sees this": Admin only, Everyone, o Users only.
 *  GAMIT   : include ng changelog_modal.php (staging admin na may permission lang)
 *  DATA    : ?ajax=changelog (changelog_api.php)
 *  OUTPUT  : HTML. Galaw: assets/js/changelog_form.js + rich_editor.js
 * ============================================================================
 */
if (empty($clCan)) return;
require_once __DIR__ . '/helpers/rich_toolbar.php';
$_SESSION['deploy_csrf'] = $_SESSION['deploy_csrf'] ?? bin2hex(random_bytes(16));
$clExtra = '<span class="an-tb-sep"></span><select class="an-tb-block" id="clFFor" aria-label="Who sees this" title="Who sees the selected lines"><option value="admin">Admin only</option><option value="all">Everyone</option><option value="user">Users only</option></select>';
?>
<link rel="stylesheet" href="../assets/css/announcements.css">
<style>
#clForm .cl-secs { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem; margin-bottom: .5rem; font-size: .78rem; color: #64748b; }
#clForm .cl-secs button { border: 0; padding: .2rem .65rem; font-size: .75rem; text-transform: none; }
#clFBody h3 { font-size: 1rem; color: #1E3A8A; padding-bottom: .2rem; border-bottom: 1px solid #e5e7eb; }
#clFBody [data-for="all"]::before, #clFBody [data-for="user"]::before { display: inline-block; font-size: .62rem; font-style: normal; font-weight: 700; padding: 0 .4rem; margin-right: .4rem; border-radius: 999px; vertical-align: middle; }
#clFBody [data-for="all"]::before  { content: "Everyone"; background: #dcfce7; color: #166534; }
#clFBody [data-for="user"]::before { content: "Users"; background: #e0f2fe; color: #075985; }
</style>
<div class="modal fade" id="clForm" tabindex="-1" aria-labelledby="clFTitleH" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content an-composer" novalidate data-no-guard data-csrf="<?= htmlspecialchars($_SESSION['deploy_csrf'], ENT_QUOTES) ?>">
            <div class="modal-header an-c-head">
                <span class="an-c-icon"><i class="fas fa-clock-rotate-left"></i></span>
                <div><h5 class="modal-title mb-0" id="clFTitleH">New version</h5><div class="an-c-sub">Saved on staging. Commit it in the Control Panel to include it in a release.</div></div>
                <button type="button" class="btn-close btn-close-white ms-auto" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body an-c-body">
                <input type="hidden" name="is_new" value=""><input type="hidden" name="base" value="">
                <div class="row">
                    <div class="col-sm-3 an-f" data-field="version"><label class="an-label" for="clFVer">Version <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="clFVer" name="version" maxlength="8" autocomplete="off" spellcheck="false" placeholder="v2.01"><div class="an-err"></div></div>
                    <div class="col-sm-3 an-f" data-field="update"><label class="an-label" for="clFUpd">Update</label>
                        <select class="form-select" id="clFUpd" name="update"><option value="Minor">Minor</option><option value="Major">Major</option><option value="">No label</option></select><div class="an-err"></div></div>
                    <div class="col-sm-6 an-f" data-field="date"><label class="an-label" for="clFDate">Date <span class="text-danger">*</span> and time <span class="an-opt">optional</span></label>
                        <div class="d-flex gap-2"><input type="date" class="form-control" id="clFDate" name="date"><input type="time" class="form-control" name="time" aria-label="Time"></div><div class="an-err"></div></div>
                </div>
                <div class="an-f" data-field="title"><label class="an-label" for="clFTitle">Title <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="clFTitle" name="title" maxlength="150" placeholder="e.g. Faster tickets and fixes"><div class="an-err"></div></div>
                <div class="an-f" data-field="user_title"><label class="an-label" for="clFUsers">Title for users <span class="an-opt">optional</span></label>
                    <input type="text" class="form-control" id="clFUsers" name="user_title" maxlength="150" placeholder="Shown in What's New. Same as the title if blank."><div class="an-err"></div></div>
                <div class="an-f mb-0" data-field="body">
                    <label class="an-label" id="clFBodyLbl">Changes <span class="text-danger">*</span></label>
                    <div class="cl-secs"><span>Add section:</span><?php foreach (['New', 'Improve', 'Fix', 'Security', 'Removed'] as $clS): [$clC, $clI] = changelog_badge($clS); ?><button type="button" class="cl-badge <?= $clC ?>" data-cl-sec="<?= $clS ?>"><i class="fas <?= $clI ?>"></i><?= $clS ?></button><?php endforeach; ?></div>
                    <div class="an-rte-wrap">
                        <?= rich_toolbar('clTb', ['p' => 'Normal text', 'h3' => 'Section', 'h4' => 'Subheading'], $clExtra) ?>
                        <div class="an-rte" id="clFBody" contenteditable="true" role="textbox" aria-multiline="true" aria-labelledby="clFBodyLbl" data-placeholder="Add a section, then write one change per bullet."></div>
                    </div>
                    <div class="an-hint">Select one or more lines, then choose who sees them at the end of the toolbar. Users see only Everyone and Users only, in What's New.</div>
                    <div class="an-err"></div>
                </div>
            </div>
            <div class="modal-footer an-c-foot">
                <button type="button" class="btn btn-outline-danger me-auto d-none" id="clFDel"><i class="fas fa-trash me-1"></i>Delete</button>
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary px-4" id="clFSave">Save</button>
            </div>
        </form>
    </div>
</div>
<script src="../assets/js/rich_editor.js"></script>
<script src="../assets/js/changelog_form.js" defer></script>
