<?php
/*
 * ============================================================================
 *  PURCHASING LMR - POP-UP NG APPROVE / SIGN + SETTINGS PANES
 * ============================================================================
 *  ANO ITO : 1. Approve / Sign: buod ng LMR, piliin ang signature, silip ng
 *               "signature over printed name", tapos Approve (o Reject).
 *               Hakbang (hindi galing sa IT LMR): Prepared by (gumawa) ->
 *               Checked by (department head) -> Approver -> Canvassed by ->
 *               Canvassed approved by. Galing sa IT LMR: Approver agad.
 *            2. Settings panes (admin): Approvers (+ Department heads) at
 *               Signature placement.
 *               Isinisingit sa Purchasing LMR Settings (lmr_list.php):
 *                 $paPart = 'nav'   -> mga button sa sidebar
 *                 $paPart = 'panes' -> mga section
 *                 $paPart = 'modal' -> Approve pop-up
 *  GAMIT   : include sa shared/purchasing/lmr_list.php ; galaw: assets/js/purch_approval.js
 *  DATA    : ticket/includes/purch_approval.php (state, lmr, sign, reject, set_approver, set_head, save_map)
 *  OUTPUT  : HTML lang.
 * ============================================================================
 */
$paPart = $paPart ?? 'modal';
$paMe   = htmlspecialchars((string) ($_SESSION['fullname'] ?? ''), ENT_QUOTES, 'UTF-8');
$paLists = [
    'recommend'  => ['Recommended by', 'Optional. Signs RECOMMENDED BY any time before the LMR is approved. The Approver does not wait for it.', 'bi-hand-thumbs-up'],
    'noted'      => ['Noted by', 'Optional. Signs NOTED BY any time before the LMR is approved. The Approver does not wait for it.', 'bi-eye'],
    'approve'    => ['Approvers', 'Required. Every new LMR stays in Pending, with no LMR No., until one of them approves and signs (APPROVED BY). Purchasing can already work on it (Checking requirements up to Final PO), but cannot close it.', 'bi-check2-circle'],
    'canvass'    => ['Canvassed by', 'Optional. Signs CANVASSED BY once the LMR is in Canvassing up to Draft PO Approved.', 'bi-search'],
    'canvass_ok' => ['Canvassed approved by', 'Optional. Signs CANVASSED APPROVED BY after Canvassed by.', 'bi-patch-check'],
];
?>
<?php if ($paPart === 'nav'): ?>
                        <div class="ps-nav-group">Approval</div>
                        <button type="button" class="ps-nav-item" data-pane="pa_approvers">
                            <i class="bi bi-people"></i><span>Approvers</span>
                            <span class="ps-nav-badge is-warn d-none" id="paNavWarn" title="No Approver yet: approval is off">!</span>
                        </button>
                        <button type="button" class="ps-nav-item" data-pane="pa_map">
                            <i class="bi bi-arrows-move"></i><span>Signature placement</span>
                        </button>
<?php elseif ($paPart === 'panes'): ?>
                        <!-- ===== PANE: APPROVERS (admin) ===== -->
                        <section class="ps-pane" data-pane="pa_approvers" aria-labelledby="paPaneApprovers">
                            <header class="ps-pane-head">
                                <div>
                                    <h6 class="ps-pane-title" id="paPaneApprovers">Approvers</h6>
                                    <p class="ps-pane-desc">Who signs each LMR. Check a user to add them. Changes save right away.</p>
                                </div>
                            </header>
                            <div class="pa-off" id="paOff" hidden>
                                <i class="bi bi-exclamation-triangle"></i>
                                <div><b>Approval is off.</b> Add at least one Approver. Until then, Purchasing can move Pending LMRs without a signature.</div>
                            </div>
                            <div class="la-lists pa-lists">
                                <?php foreach ($paLists as $k => [$t, $d, $ic]): ?>
                                <div class="la-list" data-la-list="<?= $k ?>">
                                    <div class="la-list-head">
                                        <span class="la-list-ico"><i class="bi <?= $ic ?>"></i></span>
                                        <div><b><?= $t ?><?= $k === 'approve' ? ' <span class="text-danger">*</span>' : '' ?></b><small><?= $d ?></small></div>
                                        <span class="la-count" data-la-count="<?= $k ?>">0</span>
                                    </div>
                                    <div class="la-pick">
                                        <i class="bi bi-search"></i>
                                        <input type="text" class="form-control la-pick-input" placeholder="Search a user to add…" autocomplete="off"
                                               role="combobox" aria-expanded="false" aria-controls="paDrop_<?= $k ?>" aria-label="Search users for <?= $t ?>">
                                        <div class="la-drop" id="paDrop_<?= $k ?>" role="listbox" aria-multiselectable="true" hidden></div>
                                    </div>
                                    <div class="la-chosen" data-la-chosen="<?= $k ?>"></div>
                                </div>
                                <?php endforeach; ?>
                            </div>

                            <!-- Checked by: department head ng bawat department -->
                            <div class="pa-heads" id="paHeads">
                                <div class="pa-heads-head">
                                    <span class="la-list-ico"><i class="bi bi-person-badge"></i></span>
                                    <div>
                                        <b>Prepared by &amp; Checked by</b>
                                        <small>Optional. For LMRs created in Purchasing LMR (not from an IT LMR). <b>Prepared by</b> is the person who created the LMR. <b>Checked by</b> is the head of the LMR's department. They can sign any time before approval; the Approver does not wait for them.</small>
                                    </div>
                                    <span class="pa-heads-none" id="paHeadsNone" hidden></span>
                                </div>
                                <!-- Kaliwa: mga department ; Kanan: mga user (check = head, uncheck = tanggal) -->
                                <div class="pa-hd">
                                    <aside class="pa-hd-side" aria-label="Departments">
                                        <div class="pa-hd-search">
                                            <i class="bi bi-search"></i>
                                            <input type="search" class="form-control form-control-sm" id="paHeadFilter" placeholder="Search departments…" autocomplete="off" aria-label="Search departments">
                                        </div>
                                        <div class="pa-hd-tabs" role="tablist" aria-label="Show">
                                            <button type="button" class="pa-hd-tab active" data-hd-show="all" role="tab" aria-selected="true">All <span id="paHdAll">0</span></button>
                                            <button type="button" class="pa-hd-tab" data-hd-show="none" role="tab" aria-selected="false">No head <span id="paHdNone">0</span></button>
                                        </div>
                                        <div class="pa-hd-depts" id="paHeadDepts" role="listbox" aria-label="Departments">
                                            <div class="la-empty"><span class="spinner-border spinner-border-sm"></span>Loading…</div>
                                        </div>
                                    </aside>
                                    <section class="pa-hd-main" aria-live="polite">
                                        <div class="pa-hd-top">
                                            <span class="pa-hd-ico"><i class="bi bi-building"></i></span>
                                            <div class="min-w-0">
                                                <b id="paHeadTitle">Choose a department</b>
                                                <small id="paHeadSub">Pick a department on the left to see its people.</small>
                                            </div>
                                        </div>
                                        <div class="pa-hd-search">
                                            <i class="bi bi-search"></i>
                                            <input type="search" class="form-control form-control-sm" id="paHeadPick" placeholder="Search people…" autocomplete="off" aria-label="Search people" disabled>
                                        </div>
                                        <div class="pa-hd-users" id="paHeadUsers" role="listbox" aria-multiselectable="true" aria-label="People"></div>
                                    </section>
                                </div>
                            </div>

                            <ul class="pa-rules">
                                <li><i class="bi bi-eye"></i><span><b>Purchasing staff</b> see only the LMRs assigned to them. <b>Admins</b> see all.</span></li>
                                <li><i class="bi bi-hourglass-split"></i><span><b>Pending</b> LMRs are shown only to the creator, the department head and the Approvers (and to the requestor).</span></li>
                                <li><i class="bi bi-skip-forward"></i><span>A department with no head skips <b>Checked by</b>. LMRs from an IT LMR skip both (the IT signatures are already on the form).</span></li>
                                <li><i class="bi bi-pen"></i><span>Signers need a saved signature in <b>My Signatures</b>.</span></li>
                            </ul>
                        </section>

                        <!-- ===== PANE: SIGNATURE PLACEMENT (admin) ===== -->
                        <section class="ps-pane" data-pane="pa_map" aria-labelledby="paPaneMap">
                            <header class="ps-pane-head">
                                <div>
                                    <h6 class="ps-pane-title" id="paPaneMap">Signature placement</h6>
                                    <p class="ps-pane-desc"><i class="bi bi-hand-index me-1"></i>Drag each box to where the signature goes. Drag the dot at the corner to change its size. Pink lines show when boxes line up or are evenly spaced. Shift+click several boxes to line them up from the bar on top. This is the real form, with the latest LMR as a sample.</p>
                                </div>
                                <div class="la-map-btns">
                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="paMapReset"><i class="bi bi-arrow-counterclockwise me-1"></i>Default</button>
                                    <button type="button" class="btn btn-sm btn-primary" id="paMapSave" disabled><i class="bi bi-check2 me-1"></i>Save placement</button>
                                </div>
                            </header>
                            <div class="la-map-frame pa-map-frame">
                                <div class="la-map-load" id="paMapLoad"><span class="spinner-border spinner-border-sm"></span>Loading the form…</div>
                                <iframe id="paMapFrame" title="Purchasing LMR form: signature placement" tabindex="0"></iframe>
                            </div>
                        </section>
<?php else: ?>
<!-- ===== APPROVE / SIGN o REJECT (Purchasing LMR) ===== -->
<div class="modal fade" id="paApproveModal" tabindex="-1" aria-labelledby="paApproveTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered la-approve-dialog">
        <form class="modal-content la-modal" id="paApproveForm" novalidate data-no-guard>
            <div class="modal-header">
                <div>
                    <h5 class="modal-title" id="paApproveTitle">Approve</h5>
                    <div class="la-steps" id="paSteps" aria-label="Approval steps"></div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="la-sum" id="paSum"><div class="la-sigs-load"><span class="spinner-border spinner-border-sm"></span>Loading…</div></div>
                <div class="la-prev-sign d-none" id="paPrevSign"></div>

                <div id="paSignPart">
                    <div class="la-sec-title">Your signature</div>
                    <div class="la-sigs" id="paSigs" role="radiogroup" aria-label="Choose your signature"></div>
                    <div class="la-nosig d-none" id="paNoSig">
                        <i class="bi bi-pen"></i>
                        <div><b>You have no signature yet.</b><span>Add one in My Signatures, then come back here.</span></div>
                        <a class="btn btn-sm btn-outline-primary" id="paAddSig" href="index.php?page=signature" target="_blank" rel="noopener">Add my signature</a>
                    </div>


                    <!-- Signature over printed name: naka-check = may pangalan sa ilalim (puwedeng palitan) -->
                    <div class="la-name-opt">
                        <div class="form-check form-switch m-0">
                            <input class="form-check-input" type="checkbox" role="switch" id="paShowName" checked>
                            <label class="form-check-label" for="paShowName">Signature over printed name</label>
                        </div>
                        <div class="la-name-field" id="paNameField">
                            <input type="text" class="form-control form-control-sm" id="paPrintName" maxlength="150" value="<?= $paMe ?>"
                                   data-default="<?= $paMe ?>" placeholder="Name to print under your signature" aria-label="Printed name" autocomplete="off" spellcheck="false">
                            <button type="button" class="btn btn-sm btn-link la-name-reset" id="paNameReset" hidden title="Use my full name"><i class="bi bi-arrow-counterclockwise me-1"></i>Full name</button>
                        </div>
                    </div>

                    <div class="la-sec-title">On the form</div>
                    <div class="la-paper">
                        <span class="la-paper-box" id="paPaperBox">APPROVED BY:</span>
                        <div class="la-paper-sig">
                            <img id="paPaperImg" alt="">
                            <span class="la-paper-name" id="paPaperName"><?= $paMe ?></span>
                        </div>
                    </div>
                </div>

                <div id="paRejPart" class="la-rej-part" hidden>
                    <label class="form-label fw-semibold" for="paRejReason">Reason for rejecting <span class="text-danger">*</span></label>
                    <textarea class="form-control" id="paRejReason" rows="3" maxlength="1000" placeholder="Why is this LMR rejected?"></textarea>
                    <div class="form-text">All Pending items of this LMR become Rejected. The requestor gets an email.</div>
                </div>
                <p class="la-err d-none" id="paApproveErr" role="alert"></p>
            </div>
            <div class="modal-footer la-foot">
                <button type="button" class="btn btn-outline-danger me-auto" id="paRejectBtn"><i class="bi bi-x-lg me-1"></i>Reject</button>
                <button type="button" class="btn btn-outline-secondary" id="paCancelBtn" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary px-4" id="paApproveBtn" disabled><i class="bi bi-check2 me-1"></i>Approve</button>
            </div>
        </form>
    </div>
</div>

<!--
  ============================================================================
   ASK FOR SIGNATURE: hilingin sa isang tiyak na user na pumirma sa isang hakbang
  ============================================================================
   ANO ITO : Pumili ng pirma (hal. Canvassed by) at ng tao, may note. Lalabas sa
             "For My Signature" tab niya. Nakalista rin ang mga nakabinbing hiling
             (may Cancel). Hindi kasama ang Approved by (Approvers lang).
   DATA    : purch_approval_api.php ask_info / ask / ask_cancel ; galaw: purch_approval.js
  ============================================================================
-->
<div class="modal fade" id="paAskModal" tabindex="-1" aria-labelledby="paAskTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content border-0 shadow-lg" id="paAskForm" novalidate autocomplete="off">
            <div class="modal-header lmr-modal-head">
                <h5 class="modal-title mb-0" id="paAskTitle"><i class="bi bi-pen me-2"></i>Ask for signature</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="pa-ask-lmr" id="paAskLmr"></div>
                <div class="pa-ask-pending d-none" id="paAskPending"></div>
                <div id="paAskBody">
                    <label class="form-label fw-semibold mb-1">Which signature? <span class="text-danger">*</span></label>
                    <div class="pa-ask-stages" id="paAskStages" role="radiogroup" aria-label="Signature"></div>
                    <div class="invalid-feedback d-block" id="paAskStageErr"></div>

                    <label class="form-label fw-semibold mb-1 mt-3" for="paAskFind">Who signs it? <span class="text-danger">*</span></label>
                    <div class="pa-ask-picked d-none" id="paAskPicked"></div>
                    <div class="la-pick" id="paAskPickBox">
                        <i class="bi bi-search"></i>
                        <input type="text" class="form-control la-pick-input" id="paAskFind" placeholder="Search a user by name, department or position…" autocomplete="off"
                               role="combobox" aria-expanded="false" aria-controls="paAskDrop">
                        <div class="la-drop" id="paAskDrop" role="listbox" hidden></div>
                    </div>
                    <div class="invalid-feedback d-block" id="paAskUserErr"></div>

                    <label class="form-label fw-semibold mb-1 mt-2" for="paAskNote">Note <small class="text-muted fw-normal">(optional)</small></label>
                    <textarea class="form-control" id="paAskNote" rows="2" maxlength="300" placeholder="e.g., Please sign as Canvassed by, you did the canvass for this LMR."></textarea>
                    <div class="form-text">They get a notification, and the LMR shows in their <b>For My Signature</b> tab.</div>
                </div>
                <div class="pa-ask-none d-none" id="paAskNone"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
                <button type="submit" class="btn btn-primary" id="paAskSend">
                    <span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span><i class="bi bi-send me-1"></i>Send request
                </button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>
