<?php
/*
 * ============================================================================
 *  IT LMR - POP-UP NG APPROVAL AT SETTINGS
 * ============================================================================
 *  ANO ITO : 1. Approve / Sign: buod ng LMR, piliin ang signature, silip ng
 *               "signature over printed name", tapos Approve.
 *            2. Settings (admin): Approvers (Pre-approver / IT Supervisor,
 *               may hanap na may checkbox), Signature placement (drag & drop
 *               sa mismong form, sa iframe) at Age & archive (ilang araw).
 *  GAMIT   : include sa ticket/requests.php ; galaw: assets/js/lmr_approval.js
 *  DATA    : ?ajax=lmr_approval (state, approve, set_approver, save_map, save_archive)
 *  OUTPUT  : HTML ng mga modal.
 * ============================================================================
 */
$laMe = htmlspecialchars((string) ($_SESSION['fullname'] ?? ''), ENT_QUOTES, 'UTF-8');
?>
<!-- ===== DETAILS: APPROVE / SIGN o REJECT (iisang pop-up) ===== -->
<div class="modal fade" id="laApproveModal" tabindex="-1" aria-labelledby="laApproveTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered la-approve-dialog">
        <form class="modal-content la-modal" id="laApproveForm" novalidate data-no-guard>
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="laApproveTitle">Details</h5>
                    <div class="la-steps" aria-label="Approval steps">
                        <span class="la-step" data-la-step="pre"><b>1</b>Pre-approve</span>
                        <span class="la-step-line"></span>
                        <span class="la-step" data-la-step="sup"><b>2</b>IT Supervisor</span>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="la-sum" id="laSum"></div>
                <div class="la-prev-sign d-none" id="laPrevSign"></div>

                <!-- Approve / Sign -->
                <div id="laSignPart">
                    <div class="la-sec-title">Your signature</div>
                    <div class="la-sigs" id="laSigs" role="radiogroup" aria-label="Choose your signature"></div>
                    <div class="la-nosig d-none" id="laNoSig">
                        <i class="bi bi-pen"></i>
                        <div><b>You have no signature yet.</b><span>Add one in My Signatures, then come back here.</span></div>
                        <a class="btn btn-sm btn-outline-primary" id="laAddSig" href="#" target="_blank" rel="noopener">Add my signature</a>
                    </div>


                    <!-- Signature over printed name: naka-check = may pangalan sa ilalim (puwedeng palitan) -->
                    <div class="la-name-opt">
                        <div class="form-check form-switch m-0">
                            <input class="form-check-input" type="checkbox" role="switch" id="laShowName" checked>
                            <label class="form-check-label" for="laShowName">Signature over printed name</label>
                        </div>
                        <div class="la-name-field" id="laNameField">
                            <input type="text" class="form-control form-control-sm" id="laPrintName" maxlength="150" value="<?= $laMe ?>"
                                   data-default="<?= $laMe ?>" placeholder="Name to print under your signature" aria-label="Printed name" autocomplete="off" spellcheck="false">
                            <button type="button" class="btn btn-sm btn-link la-name-reset" id="laNameReset" hidden title="Use my full name"><i class="bi bi-arrow-counterclockwise me-1"></i>Full name</button>
                        </div>
                    </div>

                    <div class="la-sec-title">On the form</div>
                    <div class="la-paper">
                        <span class="la-paper-box" id="laPaperBox">PREPARED BY:</span>
                        <div class="la-paper-sig">
                            <img id="laPaperImg" alt="">
                            <span class="la-paper-name" id="laPaperName"><?= $laMe ?></span>
                        </div>
                    </div>
                </div>

                <!-- Reject: lalabas pagpindot ng Reject -->
                <div id="laRejPart" class="la-rej-part" hidden>
                    <label class="form-label fw-semibold" for="laRejReason">Reason for rejecting <span class="text-danger">*</span></label>
                    <textarea class="form-control" id="laRejReason" rows="3" maxlength="500" placeholder="Why is this LMR rejected?"></textarea>
                    <div class="form-text">The status becomes Rejected. Stock taken from Assets for this LMR is returned.</div>
                </div>
                <p class="la-err d-none" id="laApproveErr" role="alert"></p>
            </div>
            <div class="modal-footer la-foot">
                <button type="button" class="btn btn-outline-danger me-auto" id="laRejectBtn"><i class="bi bi-x-lg me-1"></i>Reject</button>
                <button type="button" class="btn btn-outline-secondary" id="laCancelBtn" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary px-4" id="laApproveBtn"><i class="bi bi-check2 me-1"></i>Approve</button>
            </div>
        </form>
    </div>
</div>

<?php if (($_SESSION['user_type'] ?? '') === 'admin'): ?>
<!-- ===== SETTINGS (admin) ===== -->
<div class="modal fade" id="laSettingsModal" tabindex="-1" aria-labelledby="laSettingsTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl la-settings-dialog">
        <div class="modal-content la-modal">
            <div class="modal-header">
                <h5 class="modal-title" id="laSettingsTitle"><i class="bi bi-gear me-2"></i>IT LMR settings</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="la-set-tabs" role="tablist">
                <button type="button" class="la-set-tab active" role="tab" data-la-set="approvers" aria-selected="true"><i class="bi bi-people"></i>Approvers</button>
                <button type="button" class="la-set-tab" role="tab" data-la-set="map" aria-selected="false"><i class="bi bi-arrows-move"></i>Signature placement</button>
                <button type="button" class="la-set-tab" role="tab" data-la-set="archive" aria-selected="false"><i class="bi bi-archive"></i>Age &amp; archive</button>
            </div>
            <div class="modal-body">
                <!-- APPROVERS -->
                <section class="la-set-pane" data-la-pane="approvers">
                    <p class="la-help">Check the users who can sign each step. Changes save right away.</p>
                    <div class="la-lists">
                        <?php foreach (['pre' => ['Pre-approvers', 'Sign first, in the PREPARED BY area.', 'bi-check2-circle'], 'sup' => ['IT Supervisors', 'Sign second, in the CHECKED BY area. The LMR then becomes Proceed Request.', 'bi-patch-check']] as $k => [$t, $d, $ic]): ?>
                        <div class="la-list" data-la-list="<?= $k ?>">
                            <div class="la-list-head">
                                <span class="la-list-ico"><i class="bi <?= $ic ?>"></i></span>
                                <div><b><?= $t ?></b><small><?= $d ?></small></div>
                                <span class="la-count" data-la-count="<?= $k ?>">0</span>
                            </div>
                            <div class="la-pick">
                                <i class="bi bi-search"></i>
                                <input type="text" class="form-control la-pick-input" placeholder="Search a user to add…" autocomplete="off"
                                       role="combobox" aria-expanded="false" aria-controls="laDrop_<?= $k ?>" aria-label="Search users for <?= $t ?>">
                                <div class="la-drop" id="laDrop_<?= $k ?>" role="listbox" aria-multiselectable="true" hidden></div>
                            </div>
                            <div class="la-chosen" data-la-chosen="<?= $k ?>"></div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </section>

                <!-- AGE & ARCHIVE -->
                <section class="la-set-pane" data-la-pane="archive" hidden>
                    <form class="la-arch" id="laArchForm" novalidate data-no-guard>
                        <label class="form-label fw-semibold" for="laArchDays">Move requests with no activity after</label>
                        <div class="la-arch-row">
                            <div class="input-group la-arch-input">
                                <input type="number" class="form-control" id="laArchDays" min="1" max="365" step="1" required inputmode="numeric" aria-describedby="laArchHelp">
                                <span class="input-group-text">days</span>
                            </div>
                            <button type="submit" class="btn btn-primary" id="laArchSave" disabled><i class="bi bi-check2 me-1"></i>Save</button>
                        </div>
                        <ul class="la-arch-help" id="laArchHelp">
                            <li><i class="bi bi-lock"></i><span><b>Closed</b> tab: closed requests with no activity for this long.</span></li>
                            <li><i class="bi bi-archive"></i><span><b>Archive</b> tab: requests that are not closed and have no activity for this long. They keep their status for tracking.</span></li>
                            <li><i class="bi bi-hourglass-bottom"></i><span>Pending requests with no activity for this long are closed and marked <b>From Pending</b>.</span></li>
                            <li><i class="bi bi-activity"></i><span>Activity is the last thing done on the LMR No.: status change, edit, approval or signature, issue or return, Purchasing LMR, archive or unarchive.</span></li>
                        </ul>
                        <p class="la-err d-none" id="laArchErr" role="alert"></p>
                    </form>
                </section>

                <!-- SIGNATURE PLACEMENT -->
                <section class="la-set-pane" data-la-pane="map" hidden>
                    <div class="la-map-bar">
                        <p class="la-help mb-0"><i class="bi bi-hand-index me-1"></i>Drag each box to where the signature should be. Drag the dot at the corner to change its size. Pink lines show when boxes line up or are evenly spaced. Shift+click several boxes to line them up from the bar on top. This is the real form, with the latest LMR as a sample.</p>
                        <div class="la-map-btns">
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="laMapReset"><i class="bi bi-arrow-counterclockwise me-1"></i>Default</button>
                            <button type="button" class="btn btn-sm btn-primary" id="laMapSave" disabled><i class="bi bi-check2 me-1"></i>Save placement</button>
                        </div>
                    </div>
                    <div class="la-map-frame">
                        <div class="la-map-load" id="laMapLoad"><span class="spinner-border spinner-border-sm"></span>Loading the form…</div>
                        <iframe id="laMapFrame" title="IT LMR form: signature placement" tabindex="0"></iframe>
                    </div>
                </section>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>
