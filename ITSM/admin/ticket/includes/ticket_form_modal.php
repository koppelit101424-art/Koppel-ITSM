<?php
/*
 * ============================================================================
 *  CREATE TICKET POP-UP (admin)
 * ============================================================================
 *  ANO ITO : Bootstrap modal na pumapalit sa lumang page na
 *            ticket/crud/add_ticket.php. Kaparehong itsura ng Create Ticket
 *            ng end user (ticket_form.css), may dagdag para sa IT:
 *              1. Requestor (search ng user: pangalan / email / department)
 *              2. Uri: Incident / Service / Change / Material
 *              3. Topic -> 4. Option   5. Priority (may Highest) + Impact
 *              6. Description   7. Attachments (drag & drop, max 3)
 *  GAMIT   : include __DIR__ . '/ticket_form_modal.php';  (sa ticket_list.php)
 *            Buksan: <button data-ticket-type="incident">  o  ?create=incident
 *            JS: assets/js/ticket_create.js ; CSS: assets/css/ticket_form.css
 *  DATA    : user_tb (active na user, para sa requestor),
 *            ticket_subject + subject_details (JSON sa window.TICKET_FORM)
 *  OUTPUT  : HTML ng modal + window.TICKET_FORM; Save -> ?ajax=save_ticket
 *            (admin/ticket/crud/save_ticket.php)
 * ============================================================================
 */
$tfH = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');

// Mga requestor (active lang). May lumang pangalan na Latin-1 (hal. "ñ"): gawing UTF-8.
$tfUtf = fn($v) => mb_check_encoding((string) $v, 'UTF-8') ? (string) $v : mb_convert_encoding((string) $v, 'UTF-8', 'ISO-8859-1');
$tfUsers = [];
$res = $conn->query("SELECT user_id, fullname, email, department, company FROM user_tb
                     WHERE COALESCE(is_active, 1) = 1 AND TRIM(COALESCE(fullname, '')) <> '' ORDER BY fullname");
while ($r = $res->fetch_assoc()) {
    $tfUsers[] = ['id' => (int) $r['user_id'], 'name' => $tfUtf($r['fullname']), 'email' => $tfUtf($r['email']),
                  'dept' => $tfUtf($r['department']), 'company' => $tfUtf($r['company'])];
}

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
$tfIcon = function ($name) {
    $map = ['common' => 'fa-list-check', 'hardware' => 'fa-computer', 'software' => 'fa-window-maximize',
            'system' => 'fa-server', 'network' => 'fa-network-wired', 'email' => 'fa-envelope', 'print' => 'fa-print'];
    foreach ($map as $k => $icon) if (stripos($name, $k) !== false) return $icon;
    return 'fa-folder-open';
};
?>
<link rel="stylesheet" href="../assets/css/ticket_form.css">

<div class="modal fade" id="ticketCreateModal" tabindex="-1" aria-labelledby="tfTitle" aria-hidden="true"
     data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content border-0 shadow-lg tf" id="ticketCreateForm" enctype="multipart/form-data" autocomplete="off" novalidate data-no-guard>

            <!-- HEADER (nagbabago ang icon at title ayon sa uri) -->
            <div class="modal-header tf-head">
                <span class="tf-head-icon" id="tfHeadIcon"><i class="fa-solid fa-triangle-exclamation"></i></span>
                <div class="min-w-0">
                    <h5 class="modal-title mb-0" id="tfTitle">Report an Incident</h5>
                    <div class="tf-head-sub" id="tfSub">Log a ticket on behalf of a user.</div>
                </div>
                <button type="button" class="btn-close btn-close-white ms-auto" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="modal-body tf-body">
                <div class="alert alert-danger tf-errors d-none" data-no-toast role="alert"></div>

                <!-- 1. REQUESTOR -->
                <div class="tf-section" data-field="user_id">
                    <label class="tf-label" for="tfReqSearch"><span class="tf-step">1</span> Requestor <span class="tf-req">*</span></label>
                    <input type="hidden" name="user_id" id="tfReqId">
                    <div class="tf-person" id="tfReqPicked" hidden>
                        <span class="tk-avatar" id="tfReqAvatar"></span>
                        <span class="min-w-0 flex-grow-1">
                            <span class="tf-person-name" id="tfReqName"></span>
                            <span class="tf-person-meta" id="tfReqMeta"></span>
                        </span>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="tfReqChange"><i class="fa-solid fa-arrows-rotate me-1"></i>Change</button>
                    </div>
                    <div class="tf-combo" id="tfReqCombo">
                        <i class="fa-solid fa-magnifying-glass tf-combo-ico"></i>
                        <input type="search" class="form-control" id="tfReqSearch" placeholder="Search by name, email or department…"
                               role="combobox" aria-expanded="false" aria-controls="tfReqList" aria-autocomplete="list">
                        <ul class="tf-combo-list" id="tfReqList" role="listbox" hidden></ul>
                    </div>
                    <div class="tf-feedback"></div>
                </div>

                <!-- 2. URI NG REQUEST -->
                <div class="tf-types tf-types-4" role="radiogroup" aria-label="Type of request" data-field="ticket_category">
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
                    <label class="tf-type tk-c-material">
                        <input type="radio" name="ticket_category" value="material">
                        <i class="fa-solid fa-box"></i><span>Material</span>
                    </label>
                </div>

                <!-- 3. TUNGKOL SAAN -->
                <fieldset class="tf-section" data-field="subject_id">
                    <legend class="tf-label"><span class="tf-step">2</span> What is this about? <span class="tf-req">*</span></legend>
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

                <!-- 4. ANO ANG KAILANGAN -->
                <fieldset class="tf-section" data-field="subject_details_id">
                    <legend class="tf-label"><span class="tf-step">3</span> What does the user need? <span class="tf-req">*</span></legend>
                    <div class="tf-options" id="tfOptions">
                        <div class="tf-options-empty"><i class="fa-regular fa-hand-pointer"></i> Pick a topic above to see the options.</div>
                    </div>
                    <div class="tf-feedback"></div>
                </fieldset>

                <!-- 5. PRIORITY + IMPACT -->
                <div class="row g-3">
                    <fieldset class="col-md-7 tf-section" data-field="priority">
                        <legend class="tf-label"><span class="tf-step">4</span> Priority <span class="tf-req">*</span></legend>
                        <div class="tf-seg" role="radiogroup" aria-label="Priority">
                            <?php foreach (['highest' => 'Highest', 'high' => 'High', 'medium' => 'Medium', 'low' => 'Low', 'lowest' => 'Lowest'] as $v => $l): ?>
                            <label class="tf-seg-item tk-p-<?= $v ?>"><input type="radio" name="priority" value="<?= $v ?>"><span class="tf-dot"></span><?= $l ?></label>
                            <?php endforeach; ?>
                        </div>
                        <div class="tf-feedback"></div>
                    </fieldset>
                    <fieldset class="col-md-5 tf-section" data-field="impact">
                        <legend class="tf-label"><span class="tf-step">5</span> Impact <span class="tf-req">*</span></legend>
                        <div class="tf-seg" role="radiogroup" aria-label="Impact">
                            <label class="tf-seg-item" title="Individual"><input type="radio" name="impact" value="Individual" checked><i class="fa-solid fa-user"></i>Individual</label>
                            <label class="tf-seg-item" title="Department"><input type="radio" name="impact" value="Department"><i class="fa-solid fa-users"></i>Dept.</label>
                            <label class="tf-seg-item" title="Organization"><input type="radio" name="impact" value="Organization"><i class="fa-solid fa-building"></i>Company</label>
                        </div>
                        <div class="tf-feedback"></div>
                    </fieldset>
                </div>

                <!-- 6. DESCRIPTION -->
                <div class="tf-section" data-field="issue">
                    <label class="tf-label" for="tfIssue"><span class="tf-step">6</span> Description <span class="tf-req">*</span></label>
                    <textarea class="form-control" id="tfIssue" name="issue" rows="4" maxlength="5000"
                              placeholder="What the user reported, when it started, and any error message."></textarea>
                    <div class="d-flex justify-content-between">
                        <div class="tf-feedback"></div>
                        <div class="tf-count"><span id="tfCount">0</span> / 5000</div>
                    </div>
                </div>

                <!-- 7. ATTACHMENTS -->
                <div class="tf-section mb-0" data-field="attachments">
                    <label class="tf-label"><span class="tf-step">7</span> Attachments <span class="tf-opt">optional</span></label>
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
                    <i class="fa-regular fa-envelope text-muted"></i>
                    <small class="text-muted text-truncate">The requestor gets an email with the ticket number.</small>
                </div>
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary px-4" id="tfSubmit"><i class="fa-solid fa-plus me-1"></i> Create ticket</button>
            </div>
        </form>
    </div>
</div>

<script>
window.TICKET_FORM = {
    admin:      true,
    saveUrl:    '?ajax=save_ticket',
    users:      <?= json_encode($tfUsers, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    subjects:   <?= json_encode(array_values($tfSubjects), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    openCreate: <?= json_encode(in_array($_GET['create'] ?? '', ['incident', 'service', 'change', 'material'], true) ? $_GET['create'] : '') ?>
};
</script>
<script src="../assets/js/ticket_create.js"></script>
