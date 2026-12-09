<?php
/*
 * ============================================================================
 *  FEEDBACK - SEND POP-UP (shared: user + admin)
 * ============================================================================
 *  ANO ITO : Iisang form: user = "Send feedback" (simpleng salita),
 *            admin = "Create issue" (dev terms). AJAX; walang lipat ng page.
 *  GAMIT   : include __DIR__ . '/form_modal.php';  + assets/js/feedback_form.js
 *            Buksan: data-bs-target="#fbFormModal"
 *  DATA    : lib.php ; POST ?ajax=feedback action=submit
 *  OUTPUT  : HTML ng #fbFormModal + window.FB
 * ============================================================================
 */
$fbDev = fb_is_admin();
$fbT   = $fbDev
    ? ['Create issue', 'Report a bug or request a change in this system.', 'Type', 'Title', 'Component', 'Impact', 'Attachments', 'Create issue']
    : ['Send feedback', 'Tell us what is not working or what we can make better.', 'What is it about?', 'Short title', 'Where in the system?', 'How does it affect your work?', 'Screenshot', 'Send feedback'];
?>
<div class="modal fade" id="fbFormModal" tabindex="-1" aria-labelledby="fbFormTitle" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content border-0 shadow-lg" id="fbForm" autocomplete="off" novalidate data-no-guard>
            <div class="modal-header lmr-modal-head">
                <div class="min-w-0">
                    <h5 class="modal-title mb-0" id="fbFormTitle"><i class="bi <?= $fbDev ? 'bi-bug' : 'bi-chat-square-text' ?> me-2"></i><?= $fbT[0] ?></h5>
                    <div class="small text-white-50"><?= $fbT[1] ?></div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-3">
                    <fieldset class="col-12 fb-f">
                        <legend class="form-label"><?= $fbT[2] ?> <span class="text-danger">*</span></legend>
                        <div class="fb-types">
                            <?php foreach (fb_types() as $k => [$label, $sub, $icon, $dev]): ?>
                            <label class="fb-type" title="<?= $fbE($sub) ?>"><input type="radio" name="type" value="<?= $k ?>"><i class="fa-solid <?= $icon ?>"></i><span><?= $fbE($fbDev ? $dev : $label) ?></span></label>
                            <?php endforeach; ?>
                        </div>
                        <div class="fb-err" data-err="type" role="alert"></div>
                    </fieldset>
                    <div class="col-md-7 fb-f"><label class="form-label" for="fbTitle"><?= $fbT[3] ?> <span class="text-danger">*</span></label>
                        <input class="form-control" id="fbTitle" name="title" maxlength="150"><div class="fb-err" data-err="title" role="alert"></div></div>
                    <div class="col-md-5 fb-f"><label class="form-label" for="fbArea"><?= $fbT[4] ?> <span class="text-danger">*</span></label>
                        <select class="form-select" id="fbArea" name="area"><option value="">Choose…</option><?php foreach (fb_areas($fbDev ? 'admin' : 'user') as $a): ?><option><?= $fbE($a) ?></option><?php endforeach; ?></select><div class="fb-err" data-err="area" role="alert"></div></div>
                    <div class="col-12 fb-f"><label class="form-label" for="fbDetails"><span id="fbDetailsL">Details</span> <span class="text-danger">*</span></label>
                        <textarea class="form-control" id="fbDetails" name="details" rows="4" maxlength="4000"></textarea><div class="fb-err" data-err="details" role="alert"></div></div>
                    <div class="col-md-6 fb-f" data-for="bug"><label class="form-label" for="fbExpected"><?= $fbDev ? 'Expected behavior' : 'What did you expect to happen?' ?></label>
                        <textarea class="form-control" id="fbExpected" name="expected" rows="2" maxlength="2000"></textarea><div class="fb-err" data-err="expected" role="alert"></div></div>
                    <div class="col-md-6 fb-f" data-for="bug"><label class="form-label" for="fbImpact"><?= $fbT[5] ?> <span class="text-danger">*</span></label>
                        <select class="form-select" id="fbImpact" name="impact"><option value="">Choose…</option><?php foreach (fb_impacts() as $k => [$label]): ?><option value="<?= $k ?>"><?= $fbE($label) ?></option><?php endforeach; ?></select><div class="fb-err" data-err="impact" role="alert"></div></div>
                    <!-- Ituro sa mismong page: kahon + comment habang umiikot (assets/js/feedback_mark.js) -->
                    <div class="col-12 fb-f">
                        <div class="fb-markbox">
                            <span class="fb-markbox-ico"><i class="bi bi-bounding-box"></i></span>
                            <div class="fb-markbox-txt"><b><?= $fbDev ? 'Mark it on the page' : 'Show us where' ?></b>
                                <small>Go to any page and draw a box around the problem (right-click and drag, or use the Box tool), then add a short note. Your form stays filled in.</small></div>
                            <button type="button" class="btn btn-outline-primary btn-sm" id="fbMarkStart"><i class="bi bi-cursor me-1"></i>Mark on the page</button>
                        </div>
                        <ul class="fb-marks" id="fbMarkList"></ul>
                    </div>
                    <div class="col-12 fb-f"><span class="form-label d-block"><?= $fbT[6] ?></span>
                        <label class="fb-drop" id="fbDrop"><i class="bi bi-cloud-arrow-up"></i><span><b>Choose files</b>, drop them here, or paste with Ctrl + V</span><input type="file" id="fbFiles" accept=".jpg,.jpeg,.png,.gif,.webp,.pdf" multiple class="visually-hidden"></label>
                        <ul class="fb-files" id="fbFileList"></ul>
                        <div class="fb-err" data-err="files" role="alert"></div>
                        <div class="form-text">Images or PDF, up to <?= FB_MAX_FILES ?> files, 10 MB each. Hide passwords and private information first. Your name, the page you came from, browser and screen size are included.</div></div>
                </div>
            </div>
            <div class="modal-footer">
                <?php if (!$fbDev): ?><span class="small text-muted me-auto">Computer, printer, internet or account problem? <a href="?page=ticket/all_tickets" data-fb-ticket>Create a ticket</a></span><?php endif; ?>
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary px-4" id="fbSend"><?= $fbT[7] ?></button>
            </div>
        </form>
    </div>
</div>
<script>window.FB = <?= json_encode(['dev' => $fbDev, 'maxFiles' => FB_MAX_FILES, 'statuses' => array_map(static fn($s) => $s[0], fb_statuses())], JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
