<?php
/*
 * ============================================================================
 *  HELP CENTER (shared: admin + user)
 * ============================================================================
 *  ANO ITO : Magtanong -> tugmang article at "Show me" (guided tour); listahan ng
 *            articles ayon sa kategorya. Admin: Insights (opinyon sa metrics),
 *            Manage (Users / IT / AI) at AI settings.
 *  GAMIT   : admin/help/center.php, user/help/center.php
 *  DATA    : shared/help/lib.php ; AJAX: index.php?ajax=help (api.php)
 *            CSS: assets/css/help.css ; JS: assets/js/help.js, assets/js/tours.js
 *  OUTPUT  : HTML ng page
 * ============================================================================
 */
if (!isset($conn)) { http_response_code(403); exit('Forbidden.'); }
require_once __DIR__ . '/lib.php';
$hcManage = help_can_manage($conn);
$hcList   = help_articles($conn);
$hcCfg    = help_ai_cfg($conn);
$hcE      = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$hcAdmin  = help_portal() === 'admin';
$hcBy     = [];
foreach ($hcList as $a) $hcBy[$a['audience']][$a['category']][] = $a;
// Ayos ng kategorya: pinakamadalas hanapin muna
$hcOrder = ['Tickets', 'IT LMR', 'Purchasing LMR', 'Inventory', 'Announcements', 'General', 'Administration'];
foreach ($hcBy as &$hcCats) {
    uksort($hcCats, static fn($x, $y) => [array_search($x, $hcOrder, true) === false ? 99 : array_search($x, $hcOrder, true), $x] <=> [array_search($y, $hcOrder, true) === false ? 99 : array_search($y, $hcOrder, true), $y]);
}
unset($hcCats);
$hcIcon = ['Tickets' => 'fa-ticket', 'IT LMR' => 'fa-file-lines', 'Purchasing LMR' => 'fa-cart-shopping', 'Inventory' => 'fa-boxes-stacked', 'Announcements' => 'fa-bullhorn', 'Administration' => 'fa-shield-halved', 'General' => 'fa-circle-info'];
?>
<link rel="stylesheet" href="../assets/css/lmr_table.css">
<link rel="stylesheet" href="../assets/css/help.css">
<div class="hc-page" id="hcPage">
    <header class="hc-hero">
        <h4>How can we help?</h4>
        <p>Ask in English or Tagalog, e.g. <b>pano mag create ng IT LMR?</b></p>
        <form class="hc-ask" id="hcAsk" data-no-guard autocomplete="off">
            <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
            <input type="text" id="hcQ" maxlength="300" placeholder="Type your question…" aria-label="Type your question">
            <button type="submit" class="btn btn-primary">Ask</button>
        </form>
        <div class="hc-ai-state"><i class="fa-solid fa-robot"></i><?= $hcCfg['enabled'] === '1' ? 'AI assistant is on. Answers come from the articles below.' : 'AI assistant is off. You will get the matching articles and guided tours.' ?></div>
    </header>

    <section class="hc-answer d-none" id="hcAnswer" aria-live="polite"></section>

    <?php if ($hcManage): ?>
    <div class="hc-tabs" role="tablist" aria-label="Help Center sections">
        <button type="button" class="hc-tab active" role="tab" aria-selected="true" data-hc-tab="read"><i class="fa-solid fa-book-open"></i>Articles</button>
        <button type="button" class="hc-tab" role="tab" aria-selected="false" data-hc-tab="insights"><i class="fa-solid fa-chart-line"></i>Insights</button>
        <button type="button" class="hc-tab" role="tab" aria-selected="false" data-hc-tab="manage"><i class="fa-solid fa-pen-to-square"></i>Manage</button>
        <button type="button" class="hc-tab" role="tab" aria-selected="false" data-hc-tab="ai"><i class="fa-solid fa-robot"></i>AI settings</button>
    </div>
    <?php endif; ?>

    <!-- ===== ARTICLES: kategorya sa kaliwa, listahan sa kanan ===== -->
    <div class="hc-pane active" data-hc-pane="read">
        <div class="hc-lib">
            <nav class="hc-nav" aria-label="Help categories">
                <?php $hcN = 0; foreach (['users' => 'For users', 'it' => 'For IT'] as $aud => $label): if (empty($hcBy[$aud])) continue; ?>
                <?php if ($hcAdmin): ?><div class="hc-nav-title"><?= $label ?></div><?php endif; ?>
                <?php foreach ($hcBy[$aud] as $cat => $list): ?>
                <button type="button" class="hc-nav-btn<?= $hcN === 0 ? ' active' : '' ?>" data-hc-cat="<?= $aud . '|' . $hcE($cat) ?>"<?= $hcN++ === 0 ? ' aria-current="true"' : '' ?>>
                    <i class="fa-solid <?= $hcIcon[$cat] ?? 'fa-circle-question' ?>"></i><span><?= $hcE($cat) ?></span><b><?= count($list) ?></b>
                </button>
                <?php endforeach; endforeach; ?>
            </nav>
            <div class="hc-main">
                <?php $hcN = 0; foreach (['users' => 'For users', 'it' => 'For IT'] as $aud => $label): foreach ($hcBy[$aud] ?? [] as $cat => $list): ?>
                <section class="hc-sec<?= $hcN++ === 0 ? ' active' : '' ?>" data-hc-sec="<?= $aud . '|' . $hcE($cat) ?>">
                    <h5><?= $hcE($cat) ?><?php if ($hcAdmin): ?><small><?= $label ?></small><?php endif; ?></h5>
                    <?php foreach ($list as $a): $sum = trim(preg_replace('/\s+/', ' ', preg_replace('/^\s*(\d+\.|-)\s*/m', '', str_replace('**', '', $a['body'])))); ?>
                    <div class="hc-row">
                        <button type="button" class="hc-row-main" data-hc-open="<?= (int) $a['article_id'] ?>"><b><?= $hcE($a['title']) ?></b><span><?= $hcE($sum) ?></span></button>
                        <?php if ($a['tour'] !== ''): ?><button type="button" class="hc-row-tour" data-hc-tour="<?= $hcE($a['tour']) ?>"><i class="fa-solid fa-play"></i>Show me</button><?php endif; ?>
                        <i class="fa-solid fa-chevron-right hc-row-go" aria-hidden="true"></i>
                    </div>
                    <?php endforeach; ?>
                </section>
                <?php endforeach; endforeach; ?>
                <?php if (!$hcList): ?><div class="hc-none">No articles yet.</div><?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($hcManage): ?>
    <!-- ===== INSIGHTS ===== -->
    <div class="hc-pane" data-hc-pane="insights"><div id="hcInsights" class="hc-loading">Loading…</div></div>

    <!-- ===== MANAGE ===== -->
    <div class="hc-pane" data-hc-pane="manage">
        <div class="hc-bar">
            <div class="hc-seg" role="group" aria-label="Audience">
                <button type="button" class="active" data-hc-aud="">All</button><button type="button" data-hc-aud="users">Users</button><button type="button" data-hc-aud="it">IT</button><button type="button" data-hc-aud="ai">AI</button>
            </div>
            <input type="search" class="form-control form-control-sm" id="hcFind" placeholder="Search articles…" aria-label="Search articles">
            <button type="button" class="btn btn-sm btn-primary ms-auto" id="hcNew"><i class="fa-solid fa-plus me-1"></i>New article</button>
        </div>
        <div class="table-responsive hc-card p-0"><table class="table align-middle mb-0 hc-table">
            <thead><tr><th>Title</th><th>For</th><th>Category</th><th>Tour</th><th class="text-end">Views</th><th class="text-end">Helpful</th><th></th></tr></thead>
            <tbody id="hcRows"></tbody></table></div>
    </div>

    <!-- ===== AI SETTINGS ===== -->
    <div class="hc-pane" data-hc-pane="ai">
        <form class="hc-card hc-ai-form" id="hcAiForm" data-no-guard>
            <div class="hc-ai-status" id="hcAiStatus">Checking…</div>
            <div class="hc-ai-restart d-none" id="hcAiRestart" role="status"></div>
            <label class="hc-switch"><input type="checkbox" name="enabled" value="1"><span><b>AI assistant</b><small>Writes the answer from the matching articles. Runs on this server only.</small></span></label>
            <label class="hc-switch"><input type="checkbox" name="insights" value="1"><span><b>AI insights</b><small>Opinions about the metrics. Only totals are given to the model, never names.</small></span></label>
            <div class="hc-ai-sec">Hardware <span class="hc-ai-tag">Needs restart</span></div>
            <div class="row g-3">
                <div class="col-md-6"><label class="form-label" for="hcAiDev">Run on</label><select class="form-select" id="hcAiDev" name="device"></select><div class="form-text" id="hcAiDevNote"></div></div>
                <div class="col-6 col-md-3"><label class="form-label" for="hcAiT">CPU threads</label><select class="form-select" id="hcAiT" name="threads"></select></div>
                <div class="col-6 col-md-3"><label class="form-label" for="hcAiL">Memory limit</label><select class="form-select" id="hcAiL" name="mem_limit"></select></div>
            </div>
            <div class="hc-ai-sec">Model and answers</div>
            <div class="row g-3">
                <div class="col-md-5"><label class="form-label" for="hcAiModel">Model</label><select class="form-select" id="hcAiModel" name="model"></select></div>
                <div class="col-md-7"><label class="form-label" for="hcAiUrl">Ollama address</label><input class="form-control" id="hcAiUrl" name="url" maxlength="120"></div>
                <div class="col-6 col-md"><label class="form-label" for="hcAiC">Context (tokens)</label><select class="form-select" id="hcAiC" name="ctx"></select></div>
                <div class="col-6 col-md"><label class="form-label" for="hcAiM">Answer length (tokens)</label><input type="number" class="form-control" id="hcAiM" name="max" min="50" max="1000"></div>
                <div class="col-6 col-md"><label class="form-label" for="hcAiS">Time limit (s)</label><input type="number" class="form-control" id="hcAiS" name="timeout" min="10" max="300"></div>
                <div class="col-6 col-md"><label class="form-label" for="hcAiK">Keep in memory</label><select class="form-select" id="hcAiK" name="keep"></select></div>
                <div class="col-6 col-md"><label class="form-label" for="hcAiF">Free memory (MB)</label><input type="number" class="form-control" id="hcAiF" name="min_mem" min="500" max="64000"></div>
            </div>
            <div class="form-text mt-2">The assistant can be turned on, and the model is loaded, only if at least this much memory is free. When it is off, no model runs. Only one question is answered at a time, so the rest of the system keeps running.</div>
            <div class="text-end mt-3"><button type="submit" class="btn btn-primary">Save settings</button></div>
        </form>
    </div>

    <!-- ===== EDIT ARTICLE POP-UP ===== -->
    <div class="modal fade" id="hcEdit" tabindex="-1" aria-labelledby="hcEditT" aria-hidden="true" data-bs-backdrop="static">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><form class="modal-content border-0 shadow-lg" id="hcForm" data-no-guard>
            <div class="modal-header lmr-modal-head"><h5 class="modal-title" id="hcEditT">Article</h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body p-4"><input type="hidden" name="id">
                <div class="row g-3">
                    <div class="col-md-8"><label class="form-label" for="hcFT">Title</label><input class="form-control" id="hcFT" name="title" maxlength="160" required></div>
                    <div class="col-md-4"><label class="form-label" for="hcFA">For</label><select class="form-select" id="hcFA" name="audience"><option value="users">Users (everyone)</option><option value="it">IT (admin portal)</option><option value="ai">AI only (no secrets)</option></select></div>
                    <div class="col-md-5"><label class="form-label" for="hcFC">Category</label><input class="form-control" id="hcFC" name="category" maxlength="60" list="hcCats" required><datalist id="hcCats"></datalist></div>
                    <div class="col-md-7"><label class="form-label" for="hcFTour">Guided tour</label><select class="form-select" id="hcFTour" name="tour"><option value="">None</option></select></div>
                    <div class="col-12"><label class="form-label" for="hcFB">Content</label><textarea class="form-control" id="hcFB" name="body" rows="10" maxlength="8000" required></textarea><div class="form-text">One line per paragraph. Start a line with <b>1.</b> for steps or <b>-</b> for bullets. Use **word** for bold.</div></div>
                    <div class="col-12"><label class="form-label" for="hcFK">Keywords</label><input class="form-control" id="hcFK" name="keywords" maxlength="500" placeholder="English and Tagalog words people may type"></div>
                    <div class="col-12"><label class="hc-switch"><input type="checkbox" name="is_active" value="1"><span><b>Published</b></span></label></div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-danger me-auto d-none" id="hcDel">Delete</button><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary px-4">Save</button></div>
        </form></div>
    </div>
    <?php endif; ?>

    <!-- ===== BASAHIN ANG ARTICLE ===== -->
    <div class="modal fade" id="hcRead" tabindex="-1" aria-labelledby="hcReadT" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><div class="modal-content border-0 shadow-lg">
            <div class="modal-header lmr-modal-head"><div class="min-w-0"><h5 class="modal-title mb-0" id="hcReadT"></h5><div class="small text-white-50" id="hcReadC"></div></div><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body p-4 hc-body" id="hcReadB"></div>
            <div class="modal-footer"><span class="me-auto hc-vote">Was this helpful? <button type="button" class="btn btn-sm btn-outline-secondary" data-hc-vote="1">Yes</button> <button type="button" class="btn btn-sm btn-outline-secondary" data-hc-vote="0">No</button></span><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button><button type="button" class="btn btn-primary d-none" id="hcReadTour"><i class="fa-solid fa-circle-play me-1"></i>Show me</button></div>
        </div></div>
    </div>
</div>
<script>
window.HELP = <?= json_encode(['articles' => array_map(static fn($a) => ['id' => (int) $a['article_id'], 'title' => $a['title'], 'category' => $a['category'], 'body' => $a['body'], 'tour' => $a['tour']], $hcList),
                               'manage' => $hcManage, 'ai' => $hcCfg['enabled'] === '1', 'ticket' => $hcAdmin ? '' : '?page=ticket/all_tickets'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
</script>
<script src="../assets/js/help.js"></script>
