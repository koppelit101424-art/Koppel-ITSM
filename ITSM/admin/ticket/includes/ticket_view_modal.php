<?php
/*
 * ============================================================================
 *  ADMIN VIEW TICKET POP-UP
 * ============================================================================
 *  ANO ITO : Pumapalit sa lumang page na ticket/view_ticket.php. Pattern na
 *            "agent workspace" ng help desk (Zendesk / Freshdesk / JSM):
 *              Header : ‹ › (ibang ticket sa listahan), ticket no., status,
 *                       priority, SLA countdown (o rating kapag closed)
 *              Kaliwa : Conversation (realtime) | Activity & internal notes
 *              Kanan  : Requester, Properties (status, assignee, category,
 *                       priority, urgency, impact), Request, Attachments
 *            Ang Change status at Assign ay nasa loob ng sidebar (hindi
 *            pangalawang modal). Walang laman ang HTML; pinupuno ng JS.
 *
 *  GAMIT   : include __DIR__ . '/ticket_view_modal.php';   (sa ticket_list.php)
 *            ATicketView.open(id, [ids ng listahan])  o  ?page=ticket/view_ticket&ticket_id=
 *            JS: assets/js/ticket_chat.js + assets/js/admin_ticket_view.js
 *            CSS: assets/css/ticket_view.css + assets/css/admin_tickets.css
 *
 *  DATA    : ?ajax=get_ticket, ?ajax=ticket_delta, ?ajax=get_messages, ?ajax=send_message
 *            ?page=ticket/includes/update_ticket_field  (status, fields, internal note)
 *            ?page=ticket/includes/reassign_ticket
 *            ../rt/sub (realtime hub)
 *
 *  OUTPUT  : HTML ng modal.
 * ============================================================================
 */
$tvAdmins = $tvAdmins ?? $conn->query("SELECT user_id, fullname FROM user_tb WHERE user_type = 'admin' ORDER BY fullname")->fetch_all(MYSQLI_ASSOC);
$tvH = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$tvMe = (int) $_SESSION['user_id'];
$tvInit = function ($name) {
    $o = '';
    foreach (array_slice(preg_split('/\s+/', trim((string) $name)), 0, 2) as $p) $o .= mb_strtoupper(mb_substr($p, 0, 1));
    return $o;
};
?>
<link rel="stylesheet" href="../assets/css/ticket_view.css?v=<?= @filemtime(__DIR__ . '/../../../assets/css/ticket_view.css') ?>">

<div class="modal fade" id="aTicketModal" tabindex="-1" aria-labelledby="tvTitle" aria-hidden="true">
    <!-- ‹ › nasa labas ng .modal-dialog para naka-fixed sa screen -->
    <button type="button" class="lmr-nav-btn lmr-nav-prev" id="atvPrev" title="Previous ticket (Alt + ←)" aria-label="Previous ticket"><i class="bi bi-chevron-left"></i></button>
    <button type="button" class="lmr-nav-btn lmr-nav-next" id="atvNext" title="Next ticket (Alt + →)" aria-label="Next ticket"><i class="bi bi-chevron-right"></i></button>

    <div class="modal-dialog modal-xl modal-dialog-centered atv-dialog">
        <div class="modal-content border-0 shadow-lg tv atv">

            <!-- HEADER -->
            <div class="modal-header tv-head">
                <div class="min-w-0 flex-grow-1">
                    <div class="tv-head-meta">
                        <span class="tv-no" id="tvNo">—</span>
                        <span class="lmr-status" id="tvStatus"></span>
                        <span class="atv-head-prio" id="atvPrio"></span>
                    </div>
                    <h5 class="modal-title text-truncate" id="tvTitle">Loading…</h5>
                </div>
                <!-- SLA timer + #/# (magkatabi sa kanan ng header) -->
                <div class="atv-head-right me-2">
                    <span class="atv-sla" id="atvSla" data-state="ok" title="Time left before the SLA resolution target"></span>
                    <span class="lmr-nav-counter" id="atvCounter"></span>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="tv-body atv-body">
                <!-- ===== KALIWA: CONVERSATION / ACTIVITY ===== -->
                <section class="tv-main">
                    <div class="tv-tabs" role="tablist">
                        <button type="button" class="tv-tab active" role="tab" aria-selected="true" data-tv-tab="chat">
                            <i class="fa-regular fa-comments"></i> Conversation <span class="tv-tab-count" id="tvChatCount">0</span>
                        </button>
                        <button type="button" class="tv-tab" role="tab" aria-selected="false" data-tv-tab="activity">
                            <i class="fa-solid fa-clock-rotate-left"></i> Activity &amp; notes <span class="tv-tab-count" id="tvLogCount">0</span>
                        </button>
                        <!-- Search at Pinned (ticket_chat.js) -->
                        <div class="tv-tools">
                            <button type="button" class="tv-tool" id="tvSearchBtn" title="Search in conversation" aria-label="Search in conversation"><i class="fa-solid fa-magnifying-glass"></i></button>
                            <div class="dropdown">
                                <button type="button" class="tv-tool" id="tvPinBtn" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" title="Pinned messages" aria-label="Pinned messages">
                                    <i class="fa-solid fa-thumbtack"></i><span class="tv-tool-count d-none" id="tvPinCount">0</span>
                                </button>
                                <div class="dropdown-menu dropdown-menu-end shadow tv-pins">
                                    <div class="tv-pins-head"><i class="fa-solid fa-thumbtack"></i> Pinned messages</div>
                                    <div class="tv-pins-list" id="tvPinList"></div>
                                </div>
                            </div>
                        </div>
                        <span class="tv-live" id="tvLive" data-state="off" title="Realtime connection">
                            <span class="tv-live-dot"></span><span class="tv-live-text">Offline</span>
                        </span>
                    </div>

                    <!-- CONVERSATION (ticket_chat.js) -->
                    <div class="tv-pane active" data-tv-pane="chat">
                        <!-- Search box + results (pumapalit sa thread habang naghahanap) -->
                        <div class="tv-searchbar d-none" id="tvSearchBar">
                            <i class="fa-solid fa-magnifying-glass"></i>
                            <input type="search" id="tvSearchInput" placeholder="Search messages and file names…" aria-label="Search messages" autocomplete="off">
                            <span class="tv-search-count" id="tvSearchCount"></span>
                            <button type="button" class="tv-icon-btn" id="tvSearchClose" title="Close search (Esc)" aria-label="Close search"><i class="fa-solid fa-xmark"></i></button>
                        </div>
                        <div class="tv-results d-none" id="tvResults" aria-live="polite"></div>
                        <div class="tv-thread" id="tvThread" aria-live="polite"></div>
                        <button type="button" class="tv-newpill d-none" id="tvNewPill"><i class="fa-solid fa-arrow-down"></i> New messages</button>

                        <!-- Request to reopen ng customer (gitna ng chat): Reopen / Decline (reason sa Decline lang; admin_ticket_view.js) -->
                        <div class="atv-reopen d-none" id="atvReopen" aria-live="polite"></div>

                        <form class="tv-composer-wrap" id="tvComposer" autocomplete="off" data-no-guard>
                            <div class="tv-replybar d-none" id="tvReplyBar">
                                <i class="fa-solid fa-reply"></i>
                                <div class="min-w-0 flex-grow-1">
                                    <div class="tv-replybar-name">Replying to <b id="tvReplyName"></b></div>
                                    <div class="tv-replybar-text" id="tvReplyText"></div>
                                </div>
                                <button type="button" class="tv-icon-btn" id="tvReplyCancel" aria-label="Cancel reply" title="Cancel reply"><i class="fa-solid fa-xmark"></i></button>
                            </div>
                            <ul class="tv-tray d-none" id="tvTray" aria-label="Files to send"></ul>
                            <div class="tv-composer">
                                <button type="button" class="tv-icon-btn tv-attach" id="tvAttach" aria-label="Attach files" title="Attach files (or paste / drop here)"><i class="fa-solid fa-paperclip"></i></button>
                                <input type="file" id="tvFileInput" multiple hidden accept=".jpg,.jpeg,.png,.gif,.webp,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,.zip">
                                <textarea id="tvMsg" rows="1" maxlength="5000" placeholder="Reply to the requester…" aria-label="Reply"></textarea>
                                <button type="submit" class="tv-send" id="tvSend" aria-label="Send" title="Send (Enter)"><i class="fa-solid fa-paper-plane"></i></button>
                            </div>
                        </form>
                        <div class="tv-composer-hint" id="tvHint">Enter to send · Shift + Enter for a new line · The requester gets an email</div>
                        <div class="tv-closed d-none" id="tvClosedNote"><i class="fa-solid fa-lock"></i> <span></span></div>
                    </div>

                    <!-- ACTIVITY + INTERNAL NOTES -->
                    <div class="tv-pane" data-tv-pane="activity">
                        <ol class="tv-timeline" id="tvTimeline"></ol>
                        <form class="atv-note" id="atvNoteForm" autocomplete="off" data-no-guard>
                            <div class="atv-note-label"><i class="fa-solid fa-lock"></i> Internal note · only IT staff can see this</div>
                            <div class="d-flex gap-2 align-items-end">
                                <textarea id="atvNote" rows="2" maxlength="2000" class="form-control" placeholder="Add an internal note…"></textarea>
                                <button type="submit" class="btn btn-warning btn-sm" id="atvNoteSave" disabled>Add note</button>
                            </div>
                        </form>
                    </div>
                </section>

                <!-- ===== KANAN: SIDEBAR ===== -->
                <aside class="tv-side">
                    <!-- Requester -->
                    <div class="tv-card atv-requester">
                        <button type="button" class="at-person w-100" id="atvRequester" title="View profile">
                            <span class="tk-avatar" id="atvReqAvatar">?</span>
                            <span class="min-w-0"><span class="at-person-name" id="atvReqName">—</span><span class="at-person-sub" id="atvReqSub"></span></span>
                        </button>
                    </div>

                    <!-- Rating (closed) -->
                    <div class="tv-rated d-none" id="tvRated"></div>

                    <!-- Properties -->
                    <div class="tv-card">
                        <div class="tv-card-title">Properties</div>
                        <div class="atv-props">
                            <div class="atv-prop">
                                <span class="atv-prop-label">Status</span>
                                <button type="button" class="at-chip-btn" id="atvStatusBtn" data-perm="atickets.update"></button>
                            </div>
                            <!-- Sagot ng customer: Resolved / Not resolved (admin_ticket_view.js) -->
                            <div class="atv-confirm d-none" id="atvConfirm"></div>
                            <!-- Change status (inline) -->
                            <div class="atv-panel d-none" id="atvStatusPanel">
                                <div class="lmr-status-options atv-status-options" id="atvStatusOptions" role="radiogroup" aria-label="New status"></div>
                                <textarea class="form-control form-control-sm mt-2" id="atvStatusComment" rows="2" maxlength="2000" placeholder="Reason / what was done (required)"></textarea>
                                <div class="form-check form-switch mt-2">
                                    <input class="form-check-input" type="checkbox" role="switch" id="atvStatusPublic" checked>
                                    <label class="form-check-label small" for="atvStatusPublic">Visible to the requester</label>
                                </div>
                                <div class="d-flex justify-content-end gap-2 mt-2">
                                    <button type="button" class="btn btn-light btn-sm" data-atv-cancel="status">Cancel</button>
                                    <button type="button" class="btn btn-primary btn-sm" id="atvStatusSave">Update status</button>
                                </div>
                            </div>

                            <div class="atv-prop">
                                <span class="atv-prop-label">Assignee</span>
                                <button type="button" class="at-chip-btn" id="atvAssignBtn" data-perm="atickets.reassign"></button>
                            </div>
                            <!-- Assign to me: sariling linya sa ilalim ng Assignee -->
                            <div class="atv-take-row">
                                <button type="button" class="btn btn-sm atv-take d-none" id="atvTake" data-perm="atickets.reassign"><i class="fa-solid fa-hand me-1"></i>Assign to me</button>
                            </div>
                            <!-- Assign (inline) -->
                            <div class="atv-panel d-none" id="atvAssignPanel">
                                <div class="at-search mb-2">
                                    <i class="fa-solid fa-magnifying-glass"></i>
                                    <input type="search" class="form-control form-control-sm" id="atvAssignSearch" placeholder="Search IT staff…" aria-label="Search IT staff">
                                </div>
                                <div class="at-people atv-people" id="atvAssignList" role="radiogroup" aria-label="Assign to">
                                    <label class="at-person-opt" data-name="unassigned">
                                        <input type="radio" name="atv_admin" value="0">
                                        <span class="tk-avatar at-none"><i class="fa-solid fa-user-slash"></i></span>
                                        <span class="flex-grow-1">Unassigned</span>
                                    </label>
                                    <?php foreach ($tvAdmins as $a): ?>
                                    <label class="at-person-opt" data-name="<?= $tvH(strtolower($a['fullname'])) ?>">
                                        <input type="radio" name="atv_admin" value="<?= (int) $a['user_id'] ?>">
                                        <span class="tk-avatar"><?= $tvH($tvInit($a['fullname'])) ?></span>
                                        <span class="flex-grow-1"><?= $tvH($a['fullname']) ?><?= (int) $a['user_id'] === $tvMe ? ' <small class="text-muted">(you)</small>' : '' ?></span>
                                    </label>
                                    <?php endforeach; ?>
                                </div>
                                <div class="at-hint" id="atvAssignHint"></div>
                                <div class="d-flex justify-content-end gap-2 mt-2">
                                    <button type="button" class="btn btn-light btn-sm" data-atv-cancel="assign">Cancel</button>
                                    <button type="button" class="btn btn-primary btn-sm" id="atvAssignSave" disabled>Assign</button>
                                </div>
                            </div>

                            <div class="atv-prop">
                                <label class="atv-prop-label" for="atvCategory">Category</label>
                                <select class="form-select form-select-sm atv-field" id="atvCategory" data-field="ticket_category" data-perm="atickets.update">
                                    <option value="incident">Incident</option><option value="service">Service</option>
                                    <option value="change">Change</option><option value="material">Material</option>
                                </select>
                            </div>
                            <div class="atv-prop">
                                <label class="atv-prop-label" for="atvPriority">Priority</label>
                                <select class="form-select form-select-sm atv-field" id="atvPriority" data-field="priority" data-perm="atickets.update">
                                    <option value="highest">Highest</option><option value="high">High</option>
                                    <option value="medium">Medium</option><option value="low">Low</option><option value="lowest">Lowest</option>
                                </select>
                            </div>
                            <div class="atv-prop">
                                <label class="atv-prop-label" for="atvUrgency">Urgency</label>
                                <select class="form-select form-select-sm atv-field" id="atvUrgency" data-field="urgency" data-perm="atickets.update">
                                    <option value="low">Low</option><option value="medium">Medium</option>
                                    <option value="high">High</option><option value="critical">Critical</option>
                                </select>
                            </div>
                            <div class="atv-prop">
                                <label class="atv-prop-label" for="atvImpact">Impact</label>
                                <select class="form-select form-select-sm atv-field" id="atvImpact" data-field="impact" data-perm="atickets.update">
                                    <option value="Individual">Individual</option><option value="Department">Department</option>
                                    <option value="Organization">Organization</option><option value="Extensive">Extensive</option>
                                </select>
                            </div>
                            <div class="atv-lock-note d-none" id="atvLockNote"><i class="fa-solid fa-circle-info"></i> <span></span></div>
                        </div>
                    </div>

                    <!-- Request -->
                    <div class="tv-card">
                        <div class="tv-card-title">Request</div>
                        <dl class="tv-dl" id="tvDetails"></dl>
                        <a class="btn btn-outline-primary btn-sm w-100 mt-2 d-none" id="atvLmr" data-perm="aitlmr.create"><i class="fa-solid fa-cart-plus me-1"></i> Create LMR for this ticket</a>
                    </div>

                    <!-- Attachments -->
                    <div class="tv-card">
                        <div class="tv-card-title">Attachments <span class="tv-tab-count" id="tvAttCount">0</span></div>
                        <ul class="tv-files" id="tvFiles"></ul>
                    </div>
                </aside>
            </div>

            <!-- ATTACHMENT PREVIEW (nasa loob ng pop-up) -->
            <div class="tv-viewer d-none" id="tvViewer" role="dialog" aria-label="Attachment preview">
                <div class="tv-viewer-bar">
                    <span class="text-truncate" id="tvViewerName"></span>
                    <a class="tv-viewer-btn" id="tvViewerDl" download title="Download"><i class="fa-solid fa-download"></i></a>
                    <button type="button" class="tv-viewer-btn" id="tvViewerClose" title="Close preview" aria-label="Close preview"><i class="fa-solid fa-xmark"></i></button>
                </div>
                <div class="tv-viewer-body" id="tvViewerBody"></div>
            </div>
        </div>
    </div>
</div>
<script src="../assets/js/ticket_chat.js?v=<?= @filemtime(__DIR__ . '/../../../assets/js/ticket_chat.js') ?>"></script>
<script src="../assets/js/admin_ticket_view.js?v=<?= @filemtime(__DIR__ . '/../../../assets/js/admin_ticket_view.js') ?>"></script>
