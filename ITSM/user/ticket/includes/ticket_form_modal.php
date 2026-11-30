<?php
/*
 * ============================================================================
 *  CREATE TICKET POP-UP (end user)
 * ============================================================================
 *  ANO ITO : Bootstrap modal na pumapalit sa lumang page na
 *            ticket/includes/add.php. Pattern na "raise a request" ng
 *            service portal:
 *              1. Uri ng request (Incident / Service / Change)
 *              2. Tungkol saan (topic cards)  ->  3. Ano ang kailangan (options)
 *              4. Priority at Impact (segmented)
 *              5. Description  6. Attachments (drag & drop, max 3)
 *  GAMIT   : include 'ticket/includes/ticket_form_modal.php';  (sa all_tickets.php)
 *            Buksan: <button data-ticket-type="incident">  o  ?create=incident
 *            JS: assets/js/ticket_create.js ; CSS: assets/css/ticket_form.css
 *  DATA    : user_tb (pangalan at department ng naka-login),
 *            ticket_subject + subject_details (ipinapasa bilang JSON sa JS,
 *            kaya walang hiwalay na fetch kapag pumili ng topic)
 *  OUTPUT  : HTML ng modal + window.TICKET_FORM; Save -> ?ajax=save_ticket
 * ============================================================================
 */
$tfUid = (int) $_SESSION['user_id'];
$st = $conn->prepare('SELECT fullname, department FROM user_tb WHERE user_id = ?');
$st->bind_param('i', $tfUid);
$st->execute();
$tfMe = $st->get_result()->fetch_assoc() ?: ['fullname' => '', 'department' => ''];
$st->close();

// Topics at mga option nito
$tfSubjects = [];
$res = $conn->query('SELECT subject_id, subject, description FROM ticket_subject ORDER BY subject_id');
while ($r = $res->fetch_assoc()) {
    $tfSubjects[(int) $r['subject_id']] = ['id' => (int) $r['subject_id'], 'name' => $r['subject'], 'desc' => $r['description'], 'options' => []];
}
$res = $conn->query('SELECT subject_details_id, subject_id, name, description FROM subject_details ORDER BY subject_details_id');
while ($r = $res->fetch_assoc()) {
    if (isset($tfSubjects[(int) $r['subject_id']])) {
        $tfSubjects[(int) $r['subject_id']]['options'][] = ['id' => (int) $r['subject_details_id'], 'name' => $r['name'], 'desc' => $r['description']];
    }
}

// Icon ng topic ayon sa pangalan
$tfIcon = function ($name) {
    $map = ['common' => 'fa-list-check', 'hardware' => 'fa-computer', 'software' => 'fa-window-maximize',
            'system' => 'fa-server', 'network' => 'fa-network-wired', 'email' => 'fa-envelope', 'print' => 'fa-print'];
    foreach ($map as $k => $icon) if (stripos($name, $k) !== false) return $icon;
    return 'fa-folder-open';
};
$tfH = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="../assets/css/ticket_form.css">

<div class="modal fade" id="ticketCreateModal" tabindex="-1" aria-labelledby="tfTitle" aria-hidden="true"
     data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content border-0 shadow-lg tf" id="ticketCreateForm" enctype="multipart/form-data" autocomplete="off" novalidate>

            <!-- HEADER (nagbabago ang icon at title ayon sa uri) -->
            <div class="modal-header tf-head">
                <span class="tf-head-icon" id="tfHeadIcon"><i class="fa-solid fa-triangle-exclamation"></i></span>
                <div class="min-w-0">
                    <h5 class="modal-title mb-0" id="tfTitle">Report an Incident</h5>
                    <div class="tf-head-sub" id="tfSub">Tell us what is broken and we'll get it fixed.</div>
                </div>
                <button type="button" class="btn-close btn-close-white ms-auto" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="modal-body tf-body">
                <div class="alert alert-danger tf-errors d-none" data-no-toast role="alert"></div>

                <!-- 1. URI NG REQUEST -->
                <div class="tf-types" role="radiogroup" aria-label="Type of request" data-field="ticket_category">
                    <label class="tf-type tk-c-incident">
                        <input type="radio" name="ticket_category" value="incident">
                        <i class="fa-solid fa-triangle-exclamation"></i><span>Incident</span>
                    </label>
                    <label class="tf-type tk-c-service">
                        <input type="radio" name="ticket_category" value="service">
                        <i class="fa-solid fa-screwdriver-wrench"></i><span>Service</span>
                    </label>
                    <label class="tf-type tk-c-change">
                        <input type="radio" name="ticket_category" value="change">
                        <i class="fa-solid fa-arrows-rotate"></i><span>Change</span>
                    </label>
                </div>

                <!-- 2. TUNGKOL SAAN -->
                <fieldset class="tf-section" data-field="subject_id">
                    <legend class="tf-label"><span class="tf-step">1</span> What is this about? <span class="tf-req">*</span></legend>
                    <div class="tf-topics">
                        <?php foreach ($tfSubjects as $s): ?>
                        <label class="tf-topic" title="<?= $tfH($s['desc']) ?>">
                            <input type="radio" name="subject_id" value="<?= $s['id'] ?>">
                            <i class="fa-solid <?= $tfIcon($s['name']) ?>"></i>
                            <span><?= $tfH($s['name']) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="tf-feedback"></div>
                </fieldset>

                <!-- 3. ANO ANG KAILANGAN -->
                <fieldset class="tf-section" data-field="subject_details_id">
                    <legend class="tf-label"><span class="tf-step">2</span> What can we help you with? <span class="tf-req">*</span></legend>
                    <div class="tf-options" id="tfOptions">
                        <div class="tf-options-empty"><i class="fa-regular fa-hand-pointer"></i> Pick a topic above to see the options.</div>
                    </div>
                    <div class="tf-feedback"></div>
                </fieldset>

                <!-- 4. PRIORITY + IMPACT -->
                <div class="row g-3">
                    <fieldset class="col-md-6 tf-section" data-field="priority">
                        <legend class="tf-label"><span class="tf-step">3</span> Priority <span class="tf-req">*</span></legend>
                        <div class="tf-seg" role="radiogroup" aria-label="Priority">
                            <?php foreach (['high' => 'High', 'medium' => 'Medium', 'low' => 'Low', 'lowest' => 'Lowest'] as $v => $l): ?>
                            <label class="tf-seg-item tk-p-<?= $v ?>"><input type="radio" name="priority" value="<?= $v ?>"><span class="tf-dot"></span><?= $l ?></label>
                            <?php endforeach; ?>
                        </div>
                        <div class="tf-hint">High = you can't work at all. Low = it can wait.</div>
                        <div class="tf-feedback"></div>
                    </fieldset>
                    <fieldset class="col-md-6 tf-section" data-field="impact">
                        <legend class="tf-label"><span class="tf-step">4</span> Who is affected? <span class="tf-req">*</span></legend>
                        <div class="tf-seg" role="radiogroup" aria-label="Impact">
                            <label class="tf-seg-item"><input type="radio" name="impact" value="Individual" checked><i class="fa-solid fa-user"></i>Just me</label>
                            <label class="tf-seg-item"><input type="radio" name="impact" value="Department"><i class="fa-solid fa-users"></i>Department</label>
                            <label class="tf-seg-item"><input type="radio" name="impact" value="Organization"><i class="fa-solid fa-building"></i>Company</label>
                        </div>
                        <div class="tf-feedback"></div>
                    </fieldset>
                </div>

                <!-- 5. DESCRIPTION -->
                <div class="tf-section" data-field="issue">
                    <label class="tf-label" for="tfIssue"><span class="tf-step">5</span> Describe your concern <span class="tf-req">*</span></label>
                    <textarea class="form-control" id="tfIssue" name="issue" rows="4" maxlength="5000"
                              placeholder="What happened, when it started, and any error message you see."></textarea>
                    <div class="d-flex justify-content-between">
                        <div class="tf-feedback"></div>
                        <div class="tf-count"><span id="tfCount">0</span> / 5000</div>
                    </div>
                </div>

                <!-- 6. ATTACHMENTS -->
                <div class="tf-section mb-0" data-field="attachments">
                    <label class="tf-label"><span class="tf-step">6</span> Attachments <span class="tf-opt">optional</span></label>
                    <label class="tf-drop" id="tfDrop" tabindex="0">
                        <input type="file" id="tfFiles" multiple accept=".jpg,.jpeg,.png,.pdf,.doc,.docx" hidden>
                        <i class="fa-solid fa-cloud-arrow-up"></i>
                        <span><b>Click to upload</b> or drag files here</span>
                        <small>JPG, PNG, PDF, DOC, DOCX · up to 3 files · 10 MB each</small>
                    </label>
                    <ul class="tf-files" id="tfFileList"></ul>
                    <div class="tf-feedback"></div>
                </div>
            </div>

            <div class="modal-footer tf-foot">
                <div class="tf-me">
                    <span class="tk-avatar"><?= $tfH(mb_strtoupper(mb_substr((string) $tfMe['fullname'], 0, 1))) ?></span>
                    <span class="min-w-0">
                        <span class="d-block text-truncate">Submitting as <b><?= $tfH($tfMe['fullname']) ?></b></span>
                        <small class="text-muted d-block text-truncate"><?= $tfH($tfMe['department']) ?></small>
                    </span>
                </div>
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary px-4" id="tfSubmit"><i class="fa-solid fa-paper-plane me-1"></i> Submit ticket</button>
            </div>
        </form>
    </div>
</div>

<script>
window.TICKET_FORM = {
    subjects:   <?= json_encode(array_values($tfSubjects), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    openCreate: <?= json_encode(in_array($_GET['create'] ?? '', ['incident', 'service', 'change'], true) ? $_GET['create'] : '') ?>
};
</script>
<script src="../assets/js/ticket_create.js"></script>
