<?php
/*
 * ============================================================================
 *  VIEW TICKET POP-UP (end user)
 * ============================================================================
 *  ANO ITO : Bootstrap modal na pumapalit sa lumang page na ticket/view.php.
 *            Pattern na "requester ticket view" ng help desk (Zendesk /
 *            Freshdesk / JSM):
 *              Header : ticket no., status, subject
 *              Kaliwa : Conversation (realtime) | Activity (timeline)
 *              Kanan  : Rating (kapag closed), Details, Attachments
 *            Walang laman ang HTML na ito; lahat ay pinupuno ng JS.
 *  GAMIT   : include 'ticket/includes/ticket_view_modal.php';  (sa all_tickets.php)
 *            Buksan: TicketView.open(<ticket_id>)  o  ?open=<ticket_id>
 *            JS: assets/js/ticket_view.js ; CSS: assets/css/ticket_view.css
 *  DATA    : ?ajax=get_ticket      (unang laman)
 *            ../rt/sub             (realtime hub; scripts/realtime_hub.php)
 *            ?ajax=ticket_delta    (mga bago kapag may signal)
 *            ?ajax=send_message, ?ajax=rate_ticket
 *  OUTPUT  : HTML ng modal + window.TICKET_VIEW
 * ============================================================================
 */
?>
<link rel="stylesheet" href="../assets/css/ticket_view.css?v=<?= @filemtime(__DIR__ . '/../../../assets/css/ticket_view.css') ?>">

<div class="modal fade" id="ticketViewModal" tabindex="-1" aria-labelledby="tvTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg tv">

            <!-- HEADER -->
            <div class="modal-header tv-head">
                <div class="min-w-0 flex-grow-1">
                    <div class="tv-head-meta">
                        <span class="tv-no" id="tvNo">—</span>
                        <span class="lmr-status" id="tvStatus"></span>
                    </div>
                    <h5 class="modal-title text-truncate" id="tvTitle">Loading…</h5>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="tv-body">
                <!-- ===== KALIWA: CONVERSATION / ACTIVITY ===== -->
                <section class="tv-main">
                    <div class="tv-tabs" role="tablist">
                        <button type="button" class="tv-tab active" role="tab" aria-selected="true" data-tv-tab="chat">
                            <i class="fa-regular fa-comments"></i> Conversation <span class="tv-tab-count" id="tvChatCount">0</span>
                        </button>
                        <button type="button" class="tv-tab" role="tab" aria-selected="false" data-tv-tab="activity">
                            <i class="fa-solid fa-clock-rotate-left"></i> Activity <span class="tv-tab-count" id="tvLogCount">0</span>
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

                    <!-- CONVERSATION -->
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

                        <!-- Naayos na ba? 2 button ng customer (ticket_view.js; ticket_flow.php) -->
                        <div class="tv-confirm d-none" id="tvConfirm" aria-live="polite"></div>

                        <!-- Request to reopen (resolved / closed; may reason) - ticket_view.js; ticket_flow.php -->
                        <div class="tv-reopen d-none" id="tvReopen" aria-live="polite"></div>

                        <form class="tv-composer-wrap" id="tvComposer" autocomplete="off" data-no-guard>
                            <!-- Sinasagot na mensahe (lumalabas kapag pinindot ang reply) -->
                            <div class="tv-replybar d-none" id="tvReplyBar">
                                <i class="fa-solid fa-reply"></i>
                                <div class="min-w-0 flex-grow-1">
                                    <div class="tv-replybar-name">Replying to <b id="tvReplyName"></b></div>
                                    <div class="tv-replybar-text" id="tvReplyText"></div>
                                </div>
                                <button type="button" class="tv-icon-btn" id="tvReplyCancel" aria-label="Cancel reply" title="Cancel reply"><i class="fa-solid fa-xmark"></i></button>
                            </div>

                            <!-- Mga file bago i-send (paste / drag / paperclip): pahalang na scroll -->
                            <ul class="tv-tray d-none" id="tvTray" aria-label="Files to send"></ul>

                            <div class="tv-composer">
                                <button type="button" class="tv-icon-btn tv-attach" id="tvAttach" aria-label="Attach files" title="Attach files (or paste / drop here)"><i class="fa-solid fa-paperclip"></i></button>
                                <input type="file" id="tvFileInput" multiple hidden
                                       accept=".jpg,.jpeg,.png,.gif,.webp,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,.zip">
                                <textarea id="tvMsg" rows="1" maxlength="5000" placeholder="Write a message to IT Support…" aria-label="Message"></textarea>
                                <button type="submit" class="tv-send" id="tvSend" aria-label="Send" title="Send (Enter)"><i class="fa-solid fa-paper-plane"></i></button>
                            </div>
                        </form>
                        <div class="tv-composer-hint" id="tvHint">Enter to send · Shift + Enter for a new line · Paste or drop images and files</div>
                        <div class="tv-closed d-none" id="tvClosedNote"><i class="fa-solid fa-lock"></i> <span></span></div>
                    </div>

                    <!-- ACTIVITY -->
                    <div class="tv-pane" data-tv-pane="activity">
                        <ol class="tv-timeline" id="tvTimeline"></ol>
                    </div>
                </section>

                <!-- ===== KANAN: RATING, DETAILS, ATTACHMENTS ===== -->
                <aside class="tv-side">
                    <div class="tv-rate d-none" id="tvRate">
                        <div class="tv-rate-title">How did we do?</div>
                        <div class="tv-stars" id="tvStars" role="radiogroup" aria-label="Rating">
                            <?php for ($i = 1; $i <= 5; $i++): ?>
                            <button type="button" class="tv-star" data-v="<?= $i ?>" role="radio" aria-checked="false" aria-label="<?= $i ?> star<?= $i > 1 ? 's' : '' ?>"><i class="fa-solid fa-star"></i></button>
                            <?php endfor; ?>
                        </div>
                        <div class="tv-rate-label" id="tvRateLabel">Tap a star to rate</div>
                        <button type="button" class="btn btn-primary btn-sm w-100 mt-2" id="tvRateBtn" disabled>Submit rating</button>
                    </div>
                    <div class="tv-rated d-none" id="tvRated"></div>

                    <div class="tv-card">
                        <div class="tv-card-title">Details</div>
                        <dl class="tv-dl" id="tvDetails"></dl>
                    </div>

                    <div class="tv-card">
                        <div class="tv-card-title">Attachments <span class="tv-tab-count" id="tvAttCount">0</span></div>
                        <ul class="tv-files" id="tvFiles"></ul>
                    </div>
                </aside>
            </div>

            <!-- ATTACHMENT PREVIEW (nasa loob ng pop-up; hindi pangalawang modal) -->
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

<script>
window.TICKET_VIEW = { openId: <?= (int) ($_GET['open'] ?? 0) ?> };
</script>
<script src="../assets/js/ticket_chat.js?v=<?= @filemtime(__DIR__ . '/../../../assets/js/ticket_chat.js') ?>"></script>
<script src="../assets/js/ticket_view.js?v=<?= @filemtime(__DIR__ . '/../../../assets/js/ticket_view.js') ?>"></script>
