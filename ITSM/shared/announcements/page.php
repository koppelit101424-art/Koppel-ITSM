<?php
/*
 * ============================================================================
 *  ANNOUNCEMENTS PAGE (shared: admin + user)
 * ============================================================================
 *  ANO ITO : Corporate news feed ng IT:
 *              - header + search + category chips (General, Maintenance, ...)
 *              - naka-pin = malaking "featured" card sa itaas
 *              - bawat announcement: category, Pinned / New, title, author,
 *                petsa ("2 days ago"), madaling basahin na text (Read more
 *                kapag mahaba), note, gallery ng larawan (lightbox), file cards
 *              - admin: New / Edit (pop-up, AJAX), Pin, Delete
 *                composer: formatting toolbar (bold, italic, list, quote, link ...)
 *                at Poll na parang Discord (tanong, hanggang 10 sagot na may emoji,
 *                tagal, multiple answers)
 *              - lahat: Acknowledge, comments, at pagboto sa poll
 *  GAMIT   : $anCanManage = true|false;  include .../shared/announcements/page.php;
 *            (admin/announcement/announcements.php, user/announcement/announcements.php)
 *  DATA    : shared/helpers/announcements.php ; Save: ?ajax=announcement_api (admin)
 *  OUTPUT  : HTML ng page. CSS: assets/css/announcements.css ; JS: assets/js/announcements.js
 * ============================================================================
 */
if (!isset($conn)) { http_response_code(403); exit('Forbidden.'); }
require_once __DIR__ . '/../helpers/announcements.php';

$anCanManage = !empty($anCanManage);
$anItems = an_list($conn);
$anCount = array_count_values(array_column($anItems, 'category'));
$anH = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="../assets/css/announcements.css">

<div class="an-page">
    <!-- ===== HEADER ===== -->
    <header class="an-head">
        <span class="an-head-icon"><i class="fa-solid fa-bullhorn"></i></span>
        <div class="min-w-0">
            <h4 class="an-h-title">Announcements</h4>
            <div class="an-h-sub">News, maintenance schedules and reminders from the IT Department.</div>
        </div>
        <?php if ($anCanManage): ?>
        <button type="button" class="btn btn-primary an-new-btn" data-an-act="new" data-perm="announce.manage"><i class="fa-solid fa-plus me-1"></i>New announcement</button>
        <?php endif; ?>
    </header>

    <!-- ===== SEARCH + CATEGORY ===== -->
    <div class="an-tools">
        <div class="an-search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input type="search" id="anSearch" placeholder="Search announcements…" aria-label="Search announcements" autocomplete="off">
        </div>
        <div class="an-chips" role="group" aria-label="Filter by category">
            <button type="button" class="an-chip active" data-an-cat="">All <span><?= count($anItems) ?></span></button>
            <?php foreach (an_categories() as $k => [$label, $icon]): ?>
            <button type="button" class="an-chip<?= empty($anCount[$k]) ? ' is-zero' : '' ?>" data-an-cat="<?= $k ?>"><i class="fa-solid <?= $icon ?>"></i><?= $anH($label) ?> <span><?= (int) ($anCount[$k] ?? 0) ?></span></button>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- ===== FEED ===== -->
    <div class="an-feed" id="anFeed" aria-live="polite"><?= an_feed_html($anItems, $anCanManage) ?></div>
    <!-- FRAME: 5 post bawat tingin (announcements.js) -->
    <nav class="an-pager d-none" id="anPager" aria-label="Announcement pages">
        <button type="button" id="anNewer"><i class="fa-solid fa-chevron-left"></i>Newer</button>
        <span id="anPageInfo" aria-live="polite"></span>
        <button type="button" id="anOlder">Older<i class="fa-solid fa-chevron-right"></i></button>
    </nav>
</div>

<!-- ===== LIGHTBOX (larawan) ===== -->
<div class="modal fade an-lightbox" id="anLightbox" tabindex="-1" aria-label="Image viewer" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content">
            <button type="button" class="an-lb-close" data-bs-dismiss="modal" aria-label="Close"><i class="fa-solid fa-xmark"></i></button>
            <button type="button" class="an-lb-nav prev" id="anLbPrev" aria-label="Previous image"><i class="fa-solid fa-chevron-left"></i></button>
            <img id="anLbImg" src="" alt="">
            <button type="button" class="an-lb-nav next" id="anLbNext" aria-label="Next image"><i class="fa-solid fa-chevron-right"></i></button>
            <div class="an-lb-cap"><span id="anLbName"></span><span id="anLbCount"></span></div>
        </div>
    </div>
</div>

<?php if ($anCanManage): ?>
<!-- ===== COMPOSER (New / Edit) ===== -->
<div class="modal fade" id="anComposer" tabindex="-1" aria-labelledby="anCTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content an-composer" id="anForm" novalidate data-no-guard>
            <div class="modal-header an-c-head">
                <span class="an-c-icon"><i class="fa-solid fa-bullhorn"></i></span>
                <div><h5 class="modal-title mb-0" id="anCTitle">New announcement</h5><div class="an-c-sub">Everyone in the system will see this on the Announcements page.</div></div>
                <button type="button" class="btn-close btn-close-white ms-auto" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body an-c-body">
                <input type="hidden" name="id" value="0">
                <div class="an-f" data-field="category">
                    <label class="an-label">Category</label>
                    <div class="an-cats" role="radiogroup" aria-label="Category">
                        <?php foreach (an_categories() as $k => [$label, $icon]): ?>
                        <label class="an-cat-opt"><input type="radio" name="category" value="<?= $k ?>"<?= $k === 'general' ? ' checked' : '' ?>><i class="fa-solid <?= $icon ?>"></i><?= $anH($label) ?></label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="an-f" data-field="title">
                    <label class="an-label" for="anFTitle">Title <span class="text-danger">*</span></label>
                    <input type="text" class="form-control form-control-lg" id="anFTitle" name="title" maxlength="150" placeholder="e.g. Scheduled network maintenance this Saturday">
                    <div class="an-err"></div>
                </div>
                <div class="an-f" data-field="body">
                    <div class="d-flex justify-content-between align-items-end"><label class="an-label" id="anFBodyLbl">Message <span class="text-danger">*</span></label><small class="text-muted"><span id="anFCount">0</span> / 10,000</small></div>
                    <!-- ===== EDITOR (formatting toolbar) ===== -->
                    <div class="an-rte-wrap">
                        <div class="an-tb" role="toolbar" aria-label="Formatting" id="anTb">
                            <select class="an-tb-block" data-rte="block" aria-label="Text style" title="Text style">
                                <option value="p">Normal text</option>
                                <option value="h3">Heading</option>
                                <option value="h4">Subheading</option>
                            </select>
                            <span class="an-tb-sep"></span>
                            <button type="button" data-rte="bold" title="Bold (Ctrl+B)" aria-label="Bold"><i class="fa-solid fa-bold"></i></button>
                            <button type="button" data-rte="italic" title="Italic (Ctrl+I)" aria-label="Italic"><i class="fa-solid fa-italic"></i></button>
                            <button type="button" data-rte="underline" title="Underline (Ctrl+U)" aria-label="Underline"><i class="fa-solid fa-underline"></i></button>
                            <button type="button" data-rte="strikeThrough" title="Strikethrough" aria-label="Strikethrough"><i class="fa-solid fa-strikethrough"></i></button>
                            <button type="button" data-rte="mark" title="Highlight" aria-label="Highlight"><i class="fa-solid fa-highlighter"></i></button>
                            <span class="an-tb-sep"></span>
                            <button type="button" data-rte="insertUnorderedList" title="Bulleted list" aria-label="Bulleted list"><i class="fa-solid fa-list-ul"></i></button>
                            <button type="button" data-rte="insertOrderedList" title="Numbered list" aria-label="Numbered list"><i class="fa-solid fa-list-ol"></i></button>
                            <button type="button" data-rte="quote" title="Quote" aria-label="Quote"><i class="fa-solid fa-quote-left"></i></button>
                            <span class="an-tb-sep"></span>
                            <button type="button" data-rte="link" title="Link (Ctrl+K)" aria-label="Insert link"><i class="fa-solid fa-link"></i></button>
                            <button type="button" data-rte="insertHorizontalRule" title="Divider" aria-label="Insert divider"><i class="fa-solid fa-minus"></i></button>
                            <button type="button" data-rte="clear" title="Clear formatting" aria-label="Clear formatting"><i class="fa-solid fa-text-slash"></i></button>
                            <span class="an-tb-sep"></span>
                            <button type="button" data-rte="undo" title="Undo (Ctrl+Z)" aria-label="Undo"><i class="fa-solid fa-rotate-left"></i></button>
                            <button type="button" data-rte="redo" title="Redo (Ctrl+Y)" aria-label="Redo"><i class="fa-solid fa-rotate-right"></i></button>
                        </div>
                        <div class="an-rte" id="anFBody" contenteditable="true" role="textbox" aria-multiline="true" aria-labelledby="anFBodyLbl"
                             data-placeholder="What do people need to know? When, who is affected, and what should they do?"></div>
                    </div>
                    <div class="an-hint">Select text, then use the toolbar. Type <b>@</b> to mention: everyone, me, a person (name or email), position, department, company or area. A poll alone is also okay.</div>
                    <div class="an-err"></div>
                </div>
                <div class="an-f" data-field="note">
                    <label class="an-label" for="anFNote">Note <span class="an-opt">optional</span></label>
                    <input type="text" class="form-control" id="anFNote" name="note" maxlength="255" placeholder="e.g. Contact local 123 for questions">
                    <div class="an-err"></div>
                </div>
                <div class="an-f" data-field="files">
                    <label class="an-label">Images &amp; files <span class="an-opt">optional · up to 10 · 10 MB each</span></label>
                    <ul class="an-c-files" id="anCFiles"></ul>
                    <label class="an-drop" id="anDrop" tabindex="0">
                        <input type="file" id="anFFiles" multiple hidden accept=".jpg,.jpeg,.png,.gif,.webp,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,.zip">
                        <i class="fa-solid fa-cloud-arrow-up"></i><span><b>Click to add</b> or drag files here</span>
                    </label>
                    <div class="an-err"></div>
                </div>
                <!-- ===== POLL (parang Discord) ===== -->
                <div class="an-f" data-field="poll">
                    <button type="button" class="an-poll-add" id="anPollAdd"><i class="fa-solid fa-square-poll-horizontal"></i>Add a poll</button>
                    <div class="an-pc d-none" id="anPollBox">
                        <div class="an-pc-head"><b><i class="fa-solid fa-square-poll-horizontal me-2"></i>Poll</b>
                            <button type="button" class="an-cf-x ms-auto" id="anPollDel" aria-label="Remove poll" title="Remove poll"><i class="fa-solid fa-trash-can"></i></button></div>
                        <div class="an-pc-lock d-none" id="anPollLock"><i class="fa-solid fa-lock"></i><span>This poll already has votes, so it can't be changed. You can remove it, or end it from the card.</span></div>
                        <div id="anPollEdit">
                            <label class="an-label" for="anPollQ">Question</label>
                            <input type="text" class="form-control" id="anPollQ" maxlength="300" placeholder="What question do you want to ask?">
                            <label class="an-label mt-3">Answers</label>
                            <ul class="an-pc-answers" id="anPollAns"></ul>
                            <button type="button" class="an-pc-more" id="anPollMore"><i class="fa-solid fa-plus"></i>Add another answer</button>
                            <div class="an-pc-row">
                                <label class="an-pc-dur"><span>Duration</span>
                                    <select class="form-select form-select-sm" id="anPollHours">
                                        <?php foreach (an_poll_hours() as $hv => $hl): ?><option value="<?= $hv ?>"<?= $hv === 24 ? ' selected' : '' ?>><?= $anH($hl) ?></option><?php endforeach; ?>
                                    </select>
                                </label>
                                <label class="an-pc-multi"><input class="form-check-input" type="checkbox" id="anPollMulti"> Allow multiple answers</label>
                            </div>
                        </div>
                    </div>
                    <div class="an-err"></div>
                </div>
                <div class="an-emoji-pop d-none" id="anEmojiPop" role="dialog" aria-label="Pick an emoji"></div>
                <label class="an-pin-opt"><input class="form-check-input" type="checkbox" name="pinned" value="1"> <span><b>Pin to the top</b><small>Shows as the featured announcement until unpinned.</small></span></label>
            </div>
            <div class="modal-footer an-c-foot">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary px-4" id="anSave"><i class="fa-solid fa-paper-plane me-1"></i><span>Post</span></button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>window.AN_CFG = { canManage: <?= $anCanManage ? 'true' : 'false' ?>, portal: '<?= defined('ITSM_PORTAL') && ITSM_PORTAL === 'admin' ? 'admin' : 'user' ?>',
    me: <?= json_encode(['id' => (int) ($_SESSION['user_id'] ?? 0), 'name' => (string) ($_SESSION['fullname'] ?? '')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?> };</script>
<script src="../assets/js/announcements.js"></script>
<script>
/* Galing sa notification (bell): ?ann=ID -> ipakita at i-highlight ang announcement na iyon */
(function () {
    const params = new URLSearchParams(location.search);
    const id = params.get('ann');
    if (!id) return;
    const go = () => {
        const c = window.AN_LIVE && AN_LIVE.reveal ? AN_LIVE.reveal(id) : document.querySelector('.an-card[data-an-id="' + CSS.escape(id) + '"]');
        if (!c) { window.showToast?.('That announcement was removed or is no longer available.', 'warning'); return; }
        c.scrollIntoView({ behavior: 'smooth', block: 'center' });
        c.classList.remove('is-flash'); void c.offsetWidth; c.classList.add('is-flash');
    };
    setTimeout(go, 250);                                  // pagkatapos mabuo ang feed
    params.delete('ann');
    history.replaceState(history.state, '', location.pathname + '?' + params.toString().replace(/%2F/gi, '/'));
})();
</script>
