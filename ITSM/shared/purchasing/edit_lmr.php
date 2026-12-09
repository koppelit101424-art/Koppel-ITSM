<?php
/*
 * ============================================================================
 *  PURCHASING LMR - EDIT NG BUONG LMR HABANG PENDING (AJAX; shared: user + admin)
 * ============================================================================
 *  ANO ITO : Endpoint ng "Edit LMR" (ang Create LMR pop-up sa edit mode).
 *              GET  ?id=<request_id> -> datos ng form + laman ng LMR
 *              POST                  -> i-save ang mga pagbabago
 *            Patakaran (pe_edit_why()):
 *              - ang gumawa o ang requestor lang; Permissions: purch.edit_own
 *              - LAHAT ng item ay Pending pa, at walang pirma ng Approver
 *              - hindi galing sa IT LMR (ang IT LMR form ang pinipirmahan)
 *            Kapag may totoong pagbabago at may mga pumirma na (Prepared /
 *            Checked / Recommended / Noted by): BINUBURA ang mga pirma at
 *            kailangang pumirma ulit (iba na ang laman na pinirmahan nila).
 *            Nakatala sa history kung sino ang pumirma at kailan. Ang mga
 *            "Ask for signature" na napirmahan na ay ibinabalik sa pending.
 *            Walang pagbabago = walang ginagalaw (hindi nabubura ang pirma).
 *            Hindi binabago: LMR No. / REQ, status, purchaser (maliban kung
 *            pinalitan ang category), attachments (nasa Attachments tab).
 *            Inalis na item: may kopya sa purch_deleted_tb (gaya ng Delete).
 *
 *  GAMIT   : assets/js/purch_lmr_create.js (window.purchEditLmr), sa pamamagitan ng:
 *              user/ticket/includes/edit_purch_lmr.php
 *              admin/ticket/includes/edit_purch_lmr.php
 *            POST (form-data): id (request_id ng kahit anong item ng LMR),
 *              items[i][request_id] (blangko = bagong item), items[i][item],
 *              [category_id], [description], [quantity], [uom], [date_needed], [remarks],
 *              requestor_name, requestor_id, department (blangko = ang gumawa),
 *              project_customer
 *
 *  DATA    : purch_lmr_tb, purch_request_tb, purch_request_history_tb,
 *            purch_approval_tb, purch_sig_request_tb, purch_request_attachments,
 *            po_attachment, purch_deleted_tb
 *
 *  OUTPUT  : JSON
 *              GET  { success, departments, categories, limits, today, edit: {...} }
 *              POST { success, message, ids, removed, reset: [mga pirmang binura] }
 *                   { success:false, message, errors: { "items.0.uom": "..." } }
 * ============================================================================
 */

// Bawal buksan nang direkta: dapat dumaan sa placeholder ng user/ o admin/
if (!defined('ITSM_PORTAL') || !isset($conn)) {
    http_response_code(403);
    exit('Forbidden.');
}

mysqli_report(MYSQLI_REPORT_OFF);
require_once __DIR__ . '/purch_table.php';      // purch_viewer(), purch_fetch_rows(), purch_utf8()
require_once __DIR__ . '/lmr_schema.php';
require_once __DIR__ . '/lmr_number.php';       // purch_lmr_label()
require_once __DIR__ . '/purch_approval.php';   // pa_schema(), pa_stages(), pa_it_source(), pa_sig_dir()

header('Content-Type: application/json; charset=utf-8');
$reply = static function (int $code, array $data) {
    if (ob_get_length()) ob_clean();
    http_response_code($code);
    echo json_encode(purch_utf8($data), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$fail = static fn(int $code, string $msg, array $extra = []) => $reply($code, ['success' => false, 'message' => $msg] + $extra);

const PE_MAX_ITEMS = 50;                            // kapareho ng create_request.php

$viewer = purch_viewer($conn);
$me     = (int) $viewer['user_id'];
if (!$me) $fail(401, 'Your session has expired. Please log in again.');
if (!purch_can($conn, 'purch.edit_own')) $fail(403, purch_need_msg('purch.edit_own'));
if (!purch_lmr_schema($conn)) $fail(503, 'Editing is not available right now. Please contact IT.');
pa_schema($conn);                                   // DDL bago ang transaction

/*
 * ----------------------------------------------------------------------------
 *  pe_edit_why()  -> bakit hindi puwedeng i-edit ('' = puwede)
 * ----------------------------------------------------------------------------
 *  DATA    : $items = lahat ng item ng LMR (purch_request_tb rows), $lmrId
 *  OUTPUT  : string
 * ----------------------------------------------------------------------------
 */
function pe_edit_why(mysqli $conn, array $items, int $lmrId, int $me): string
{
    if ($lmrId <= 0) return 'This older LMR cannot be edited.';
    $items = array_filter($items, static fn($r) => strtolower(trim((string) $r['status'])) !== 'cancelled');   // na-cancel na item: hindi kasama
    if (!$items) return 'All items of this LMR are cancelled.';
    $own = false;
    foreach ($items as $r) {
        if ((int) $r['created_by'] === $me || (int) $r['user_id'] === $me) $own = true;
        if (strtolower(trim((string) $r['status'])) !== 'pending') return 'Only an LMR whose items are all Pending can be edited.';
    }
    if (!$own) return 'Only the person who created the LMR or the requestor can edit it.';
    $st = $conn->prepare("SELECT 1 FROM purch_approval_tb WHERE lmr_id = ? AND stage = 'approve' LIMIT 1");
    $st->bind_param('i', $lmrId);
    $st->execute();
    if ($st->get_result()->fetch_row()) return 'This LMR is already approved.';
    $it = pa_it_source($conn, $lmrId);
    if ($it !== '') return 'This LMR was made from IT LMR ' . $it . '. Its signed form is the IT LMR, so it cannot be edited here.';
    return '';
}

/* ---------- Aling LMR (galing sa request_id ng kahit anong item) ---------- */
$reqId0 = (int) ($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['id'] ?? 0) : ($_GET['id'] ?? 0));
$seen   = $reqId0 > 0 ? purch_fetch_rows($conn, $viewer, [$reqId0]) : [];      // nakikita ba ng user
if (!$seen) $fail(404, 'This LMR was not found, or you do not have access to it.');
$lmrId = (int) ($seen[0]['lmr_id'] ?? 0);
if ($lmrId <= 0) $fail(422, 'This older LMR cannot be edited.');

$loadItems = static function (bool $lock) use ($conn, $lmrId): array {
    $st = $conn->prepare('SELECT * FROM purch_request_tb WHERE lmr_id = ? ORDER BY request_id' . ($lock ? ' FOR UPDATE' : ''));
    $st->bind_param('i', $lmrId);
    $st->execute();
    return $st->get_result()->fetch_all(MYSQLI_ASSOC);
};
$loadHead = static function (bool $lock) use ($conn, $lmrId): array {
    $st = $conn->prepare('SELECT * FROM purch_lmr_tb WHERE lmr_id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $st->bind_param('i', $lmrId);
    $st->execute();
    return $st->get_result()->fetch_assoc() ?: [];
};
$loadSigs = static function (bool $lock) use ($conn, $lmrId): array {
    $st = $conn->prepare('SELECT id, stage, user_id, signer_name, sig_file, signed_at FROM purch_approval_tb WHERE lmr_id = ? ORDER BY signed_at' . ($lock ? ' FOR UPDATE' : ''));
    $st->bind_param('i', $lmrId);
    $st->execute();
    return $st->get_result()->fetch_all(MYSQLI_ASSOC);
};

/* Mga item na hindi pa na-cancel (ang na-cancel ay hindi ipinapakita at hindi ginagalaw) */
$live = static fn(array $rows) => array_values(array_filter($rows, static fn($r) => strtolower(trim((string) $r['status'])) !== 'cancelled'));
$items = $live($loadItems(false));
$head  = $loadHead(false);
$why   = pe_edit_why($conn, $items, $lmrId, $me);
if ($why !== '') $fail(409, $why, ['why' => $why]);

/* category_id => [name, purchaser_id, purchaser] */
$categories = [];
$res = $conn->query('SELECT rc.category_id, rc.category_name, rc.category_description, rc.purchaser_id, u.fullname AS purchaser
                     FROM request_category_tb rc LEFT JOIN user_tb u ON u.user_id = rc.purchaser_id ORDER BY rc.category_name ASC');
while ($res && $r = $res->fetch_assoc()) {
    $categories[(int) $r['category_id']] = ['id' => (int) $r['category_id'], 'name' => (string) $r['category_name'],
        'description' => (string) ($r['category_description'] ?? ''), 'purchaser_id' => (int) $r['purchaser_id'],
        'purchaser' => trim((string) ($r['purchaser'] ?? ''))];
}
$departments = [];
$res = $conn->query("SELECT DISTINCT TRIM(department) AS d FROM user_tb WHERE is_active = 1 AND TRIM(COALESCE(department, '')) NOT IN ('', 'N/A', '-') ORDER BY 1");
while ($res && $r = $res->fetch_row()) $departments[mb_strtolower($r[0])] = $r[0];

/* Gumawa ng LMR (Prepared by) */
$creatorId = (int) ($head['created_by'] ?? $items[0]['created_by']);
$st = $conn->prepare('SELECT fullname, department, company, area FROM user_tb WHERE user_id = ?');
$st->bind_param('i', $creatorId);
$st->execute();
$creator = $st->get_result()->fetch_assoc() ?: ['fullname' => '', 'department' => '', 'company' => '', 'area' => ''];
$creatorName = trim((string) $creator['fullname']);
if (trim((string) $creator['department']) !== '') $departments[mb_strtolower(trim((string) $creator['department']))] = trim((string) $creator['department']);
$curDept = trim((string) ($head['department'] ?? $items[0]['department']));
if ($curDept !== '') $departments[mb_strtolower($curDept)] = $curDept;

$stages = pa_stages();
$sigView = static fn(array $s) => ['stage' => $s['stage'], 'label' => $stages[$s['stage']]['label'] ?? $s['stage'],
                                   'name' => (string) $s['signer_name'], 'at' => date('M j, Y g:i A', strtotime((string) $s['signed_at']))];

// ============================================================================
//  GET -> datos ng form at laman ng LMR
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $reqUserId = (int) $items[0]['user_id'];
    $st = $conn->prepare('SELECT fullname, company FROM user_tb WHERE user_id = ?');
    $st->bind_param('i', $reqUserId);
    $st->execute();
    $ru = $st->get_result()->fetch_assoc() ?: [];
    $reqName = trim((string) ($head['requestor'] ?? '')) ?: trim((string) $items[0]['requestor']);
    $reply(200, [
        'success'     => true,
        'departments' => array_values($departments),
        'categories'  => array_values($categories),
        'today'       => date('Y-m-d'),
        'limits'      => ['items' => PE_MAX_ITEMS],
        'edit'        => [
            'id'        => $reqId0,
            'lmr_id'    => $lmrId,
            'lmr_label' => purch_lmr_label($conn, (string) $items[0]['lmr_no']),
            'creator'   => ['id' => $creatorId, 'name' => $creatorName, 'department' => trim((string) $creator['department']), 'company' => trim((string) $creator['company'])],
            // Ang requestor ngayon (id = 0 kapag tinype lang ang pangalan noong ginawa)
            // id = may account na requestor (hindi ang gumawa); 0 = ang gumawa mismo o tinype lang ang pangalan
            'requestor' => ['id' => ($reqUserId !== $creatorId ? $reqUserId : 0), 'name' => $reqName,
                            'department' => $curDept, 'company' => trim((string) ($head['company'] ?? '')) ?: trim((string) ($ru['company'] ?? ''))],
            'project'   => (string) ($head['project_customer'] ?? ''),
            'items'     => array_map(static fn($r) => [
                'request_id' => (int) $r['request_id'], 'item' => (string) $r['item'], 'category_id' => (string) (int) $r['category_id'],
                'description' => (string) $r['description'], 'quantity' => (string) (int) $r['quantity'], 'uom' => (string) $r['UoM'],
                'date_needed' => substr((string) $r['date_needed'], 0, 10), 'remarks' => (string) ($r['remarks'] ?? '')], $items),
            'signatures' => array_map($sigView, $loadSigs(false)),
        ],
    ]);
}

// ============================================================================
//  POST -> validate (kapareho ng create_request.php)
// ============================================================================
$errors = [];
$rows   = is_array($_POST['items'] ?? null) ? array_values($_POST['items']) : [];
if (!$rows) $errors['items'] = 'Add at least one item.';
if (count($rows) > PE_MAX_ITEMS) $fail(422, 'A maximum of ' . PE_MAX_ITEMS . ' items is allowed per LMR.');
$byId  = [];
foreach ($items as $r) $byId[(int) $r['request_id']] = $r;
$valid = [];
foreach ($rows as $i => $row) {
    $row  = is_array($row) ? $row : [];
    $rid  = (int) ($row['request_id'] ?? 0);
    $item = trim((string) ($row['item'] ?? ''));
    $cid  = (int) ($row['category_id'] ?? 0);
    $desc = trim((string) ($row['description'] ?? ''));
    $qtyS = trim((string) ($row['quantity'] ?? ''));
    $uom  = trim((string) ($row['uom'] ?? ''));
    $need = trim((string) ($row['date_needed'] ?? ''));
    $rem  = trim((string) ($row['remarks'] ?? ''));
    $f    = static fn($k) => 'items.' . $i . '.' . $k;
    if ($rid > 0 && !isset($byId[$rid])) $fail(409, 'This LMR was changed by someone else. Close the form and open it again.');
    $oldCat = $rid > 0 ? (int) $byId[$rid]['category_id'] : 0;

    if ($item === '')                     $errors[$f('item')] = 'Item is required.';
    elseif (mb_strlen($item) > 70)        $errors[$f('item')] = 'Item must not exceed 70 characters.';
    if (!isset($categories[$cid]))        $errors[$f('category_id')] = 'Choose a category.';
    elseif ($cid !== $oldCat && $categories[$cid]['purchaser_id'] <= 0) $errors[$f('category_id')] = 'This category has no purchaser yet. Please choose another or contact Purchasing.';
    if ($desc === '')                     $errors[$f('description')] = 'Description is required.';
    if (!is_numeric($qtyS) || (float) $qtyS <= 0) $errors[$f('quantity')] = 'Quantity must be greater than 0.';
    elseif ((float) $qtyS != (int) (float) $qtyS) $errors[$f('quantity')] = 'Quantity must be a whole number.';
    if ($uom === '')                      $errors[$f('uom')] = 'Unit of measure is required.';
    elseif (mb_strlen($uom) > 50)         $errors[$f('uom')] = 'Unit of measure must not exceed 50 characters.';
    $d = DateTime::createFromFormat('Y-m-d', $need);
    if (!$d || $d->format('Y-m-d') !== $need) $errors[$f('date_needed')] = 'Choose the date needed.';
    $valid[] = ['rid' => $rid, 'item' => $item, 'category_id' => $cid, 'desc' => $desc, 'qty' => (int) (float) $qtyS,
                'uom' => $uom, 'date_needed' => $need, 'remarks' => $rem];
}
$keepIds = array_values(array_filter(array_column($valid, 'rid')));
if (count($keepIds) !== count(array_unique($keepIds))) $fail(422, 'The same item was sent twice. Close the form and open it again.');

$project = trim(preg_replace('/\s+/u', ' ', (string) ($_POST['project_customer'] ?? '')) ?? '');
if (mb_strlen($project) > 150) $errors['project_customer'] = 'Project / Customer must not exceed 150 characters.';

/* Requestor (blangko = ang gumawa ng LMR, gaya ng Create) */
$reqUser = $creatorId; $reqName = $creatorName; $reqDept = trim((string) $creator['department']);
$reqCompany = trim((string) $creator['company']); $reqArea = trim((string) $creator['area']);
$inName = trim(preg_replace('/\s+/u', ' ', (string) ($_POST['requestor_name'] ?? '')) ?? '');
$inDept = trim((string) ($_POST['department'] ?? ''));
$inId   = (int) ($_POST['requestor_id'] ?? 0);
$curReq = (int) $items[0]['user_id'];
if ($inId > 0 && $inId === $curReq) {
    // Hindi pinalitan ang requestor: ang nakatala sa LMR ang gagamitin (hindi ang kasalukuyang pangalan sa Users)
    $reqUser = $curReq;
    $reqName = trim((string) ($head['requestor'] ?? '')) ?: trim((string) $items[0]['requestor']);
    $reqCompany = trim((string) ($head['company'] ?? ''));
    $reqArea = trim((string) ($head['area'] ?? ''));
} elseif ($inId > 0) {
    $st = $conn->prepare('SELECT fullname, company, area FROM user_tb WHERE user_id = ? AND (is_active = 1 OR user_id = ?)');
    $st->bind_param('ii', $inId, $curReq);
    $st->execute();
    $u = $st->get_result()->fetch_assoc();
    if (!$u) $errors['requestor'] = 'The selected requestor is no longer active. Choose another.';
    else { $reqUser = $inId; $reqName = trim((string) $u['fullname']); $reqCompany = trim((string) $u['company']); $reqArea = trim((string) $u['area']); }
} elseif ($inName !== '' && mb_strtolower($inName) !== mb_strtolower($creatorName)) {
    $reqName = $inName;                                                          // tinype lang: walang account
}
if (mb_strlen($reqName) > 100) $errors['requestor'] = 'Requestor Name must not exceed 100 characters.';
if ($inDept !== '') {
    if (isset($departments[mb_strtolower($inDept)])) $reqDept = $departments[mb_strtolower($inDept)];
    else $errors['requestor'] = 'Choose a department from the list.';
}
$prepared = ($reqUser !== $creatorId || $reqName !== $creatorName) ? $creatorName : '';
if ($prepared !== '' && !purch_lmr_has_prepared($conn)) $fail(503, 'The requestor cannot be changed right now. Please contact IT.');

if ($errors) {
    $n = count($errors);
    $reply(422, ['success' => false, 'errors' => $errors, 'message' => $n === 1 ? reset($errors) : 'Please fix the ' . $n . ' highlighted fields.']);
}

// ============================================================================
//  SAVE: iisang transaction; naka-lock ang LMR (sabay na Approve = isa lang ang tuloy)
// ============================================================================
$catName = static fn(int $id) => $categories[$id]['name'] ?? ('#' . $id);
$fmtDate = static fn(string $d) => $d !== '' && strpos($d, '0000') !== 0 ? date('M j, Y', strtotime($d)) : '';
$hasProject = purch_lmr_has_project($conn);
// Lalagyan ng kopya ng inalis na item (kapareho ng delete_lmr.php). BAGO ang transaction: ang CREATE ay kusang nagko-commit
$conn->query("CREATE TABLE IF NOT EXISTS `purch_deleted_tb` (
        `deleted_id`  INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `lmr_no`      VARCHAR(50)  NOT NULL,
        `request_ids` TEXT         NOT NULL,
        `data_json`   LONGTEXT     NOT NULL,
        `reason`      VARCHAR(500) NOT NULL,
        `deleted_by`  INT          NOT NULL,
        `deleted_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`deleted_id`),
        KEY `idx_lmr_no` (`lmr_no`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
$deleted = []; $resetSigs = []; $newIds = []; $removed = []; $changedAny = false;
$mode = (new mysqli_driver())->report_mode;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $conn->begin_transaction();
    $head  = $loadHead(true);                                    // lock: kasabay na Edit / Approve ay naghihintay
    $items = $live($loadItems(true));
    $sigs  = $loadSigs(true);
    $why   = pe_edit_why($conn, $items, $lmrId, $me);
    if ($why !== '') throw new RangeException($why);
    $byId = [];
    foreach ($items as $r) $byId[(int) $r['request_id']] = $r;
    foreach ($keepIds as $rid) if (!isset($byId[$rid])) throw new RangeException('This LMR was changed by someone else. Close the form and open it again.');

    // ---- Mga pagbabago ng buong LMR (sa history ng bawat item) ----
    $lmrCh = [];
    $oldReq = trim((string) ($head['requestor'] ?? '')) ?: trim((string) $items[0]['requestor']);
    if ($oldReq !== $reqName || (int) $items[0]['user_id'] !== $reqUser) $lmrCh['requestor'] = ['old' => $oldReq, 'new' => $reqName];
    $oldDept = trim((string) ($head['department'] ?? '')) ?: trim((string) $items[0]['department']);
    if ($oldDept !== $reqDept) $lmrCh['department'] = ['old' => $oldDept, 'new' => $reqDept];
    if ($hasProject && trim((string) ($head['project_customer'] ?? '')) !== $project) $lmrCh['project_customer'] = ['old' => (string) ($head['project_customer'] ?? ''), 'new' => $project];

    // ---- Mga item: binago / bago / inalis ----
    $itemCh = [];                                                // request_id => changes
    foreach ($valid as $v) {
        if ($v['rid'] <= 0) continue;
        $o = $byId[$v['rid']];
        $ch = [];
        if ((string) $o['item'] !== $v['item'])                     $ch['item']        = ['old' => (string) $o['item'], 'new' => $v['item']];
        if ((int) $o['category_id'] !== $v['category_id'])          $ch['category']    = ['old' => $catName((int) $o['category_id']), 'new' => $catName($v['category_id'])];
        if ((string) $o['description'] !== $v['desc'])              $ch['description'] = ['old' => (string) $o['description'], 'new' => $v['desc']];
        if ((int) $o['quantity'] !== $v['qty'])                     $ch['quantity']    = ['old' => (string) (int) $o['quantity'], 'new' => (string) $v['qty']];
        if ((string) $o['UoM'] !== $v['uom'])                       $ch['uom']         = ['old' => (string) $o['UoM'], 'new' => $v['uom']];
        if (substr((string) $o['date_needed'], 0, 10) !== $v['date_needed']) $ch['date_needed'] = ['old' => $fmtDate((string) $o['date_needed']), 'new' => $fmtDate($v['date_needed'])];
        if (trim((string) ($o['remarks'] ?? '')) !== $v['remarks']) $ch['remarks']     = ['old' => (string) ($o['remarks'] ?? ''), 'new' => $v['remarks']];
        if ($ch) $itemCh[$v['rid']] = $ch;
    }
    $removed  = array_values(array_diff(array_keys($byId), $keepIds));
    $hasNew   = count($valid) > count($keepIds);
    $changedAny = $lmrCh || $itemCh || $removed || $hasNew;
    if (!$changedAny) {
        $conn->rollback();
        mysqli_report($mode);
        $reply(200, ['success' => true, 'unchanged' => true, 'message' => 'No changes to save.', 'ids' => $keepIds, 'removed' => [], 'reset' => []]);
    }

    $keep0 = $keepIds[0] ?? 0;                                  // unang natitirang item (attachments, talaan)
    $first = $items[0];

    // ---- LMR row: kapag may binago lang sa requestor / department / project ----
    $whoCh = isset($lmrCh['requestor']) || isset($lmrCh['department']);
    if ($whoCh) {
        $st = $conn->prepare('UPDATE purch_lmr_tb SET requestor = ?, company = ?, department = ?, area = ? WHERE lmr_id = ?');
        $st->bind_param('ssssi', $reqName, $reqCompany, $reqDept, $reqArea, $lmrId);
        $st->execute();
        if (purch_lmr_has_prepared($conn)) {
            $st = $conn->prepare('UPDATE purch_lmr_tb SET prepared_by = ? WHERE lmr_id = ?');
            $st->bind_param('si', $prepared, $lmrId);
            $st->execute();
        }
    } else {
        // Hindi pinalitan: manatili ang nakatala sa mga item (user_id, pangalan, department)
        $reqUser = (int) $first['user_id'];
        $reqName = (string) $first['requestor'];
        $reqDept = (string) $first['department'];
    }
    if ($hasProject && isset($lmrCh['project_customer'])) {
        $st = $conn->prepare('UPDATE purch_lmr_tb SET project_customer = ? WHERE lmr_id = ?');
        $st->bind_param('si', $project, $lmrId);
        $st->execute();
    }

    // ---- Mga item na natira (binago) ----
    $up = $conn->prepare('UPDATE purch_request_tb SET user_id = ?, requestor = ?, department = ?, item = ?, category_id = ?, description = ?,
                                 quantity = ?, UoM = ?, date_needed = ?, remarks = ?, purchaser_id = ?, date_updated = NOW() WHERE request_id = ?');
    foreach ($valid as $v) {
        if ($v['rid'] <= 0) continue;
        $o = $byId[$v['rid']];
        if (!isset($itemCh[$v['rid']]) && !$lmrCh) continue;
        // Purchaser: napapalitan lang kapag pinalitan ang category (para hindi mabura ang assign ng Purchasing)
        $pid = (int) $o['category_id'] !== $v['category_id'] ? (int) $categories[$v['category_id']]['purchaser_id'] : (int) $o['purchaser_id'];
        $up->bind_param('isssisisssii', $reqUser, $reqName, $reqDept, $v['item'], $v['category_id'], $v['desc'],
                        $v['qty'], $v['uom'], $v['date_needed'], $v['remarks'], $pid, $v['rid']);
        $up->execute();
    }

    // ---- Bagong item (gaya ng Create: Pending, N/A, purchaser ng category) ----
    $ins = $conn->prepare("INSERT INTO purch_request_tb
            (lmr_no, lmr_id, user_id, requestor, department, item, category_id, description, quantity, UoM, date_needed, remarks,
             status, order_status, date_created, date_updated, created_by, purchaser_id, po_no, priority)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending', 'N/A', NOW(), NOW(), ?, ?, '', ?)");
    $lmrNo = (string) $first['lmr_no'];
    $prio  = (string) ($first['priority'] ?: 'Medium');
    foreach ($valid as $v) {
        if ($v['rid'] > 0) continue;
        $pid = (int) $categories[$v['category_id']]['purchaser_id'];
        $ins->bind_param('siisssisisssiis', $lmrNo, $lmrId, $reqUser, $reqName, $reqDept, $v['item'], $v['category_id'], $v['desc'],
                         $v['qty'], $v['uom'], $v['date_needed'], $v['remarks'], $creatorId, $pid, $prio);
        $ins->execute();
        $newIds[] = (int) $ins->insert_id;
    }
    if (!$keep0 && $newIds) $keep0 = $newIds[0];

    // ---- Inalis na item: kopya muna (purch_deleted_tb), tapos ilipat ang attachments ----
    if ($removed) {
        $in = implode(',', array_map('intval', $removed));
        $get = static fn(string $sql) => $conn->query($sql)->fetch_all(MYSQLI_ASSOC);
        $copy = ['purch_request_tb' => array_values(array_intersect_key($byId, array_flip($removed))),
                 'purch_request_history_tb' => $get("SELECT * FROM purch_request_history_tb WHERE request_id IN ($in)"),
                 'purch_request_attachments' => $get("SELECT * FROM purch_request_attachments WHERE request_id IN ($in)"),
                 'po_attachment' => $get("SELECT * FROM po_attachment WHERE request_id IN ($in)")];
        if ($conn->query("SHOW TABLES LIKE 'purch_deleted_tb'")->num_rows) {
            $json = json_encode(purch_utf8($copy), JSON_UNESCAPED_UNICODE);
            $reason = 'Removed while editing the LMR';
            $st = $conn->prepare('INSERT INTO purch_deleted_tb (lmr_no, request_ids, data_json, reason, deleted_by) VALUES (?, ?, ?, ?, ?)');
            $st->bind_param('ssssi', $lmrNo, $in, $json, $reason, $me);
            $st->execute();
        }
        $conn->query("UPDATE purch_request_attachments SET request_id = $keep0 WHERE request_id IN ($in)");
        $conn->query("UPDATE po_attachment SET request_id = $keep0 WHERE request_id IN ($in)");
        $conn->query("DELETE FROM purch_request_history_tb WHERE request_id IN ($in)");
        $conn->query("DELETE FROM purch_request_tb WHERE request_id IN ($in)");
    }

    // ---- Mga pirma: iba na ang laman -> burahin, pipirma ulit ----
    if ($sigs) {
        $conn->query('DELETE FROM purch_approval_tb WHERE lmr_id = ' . $lmrId);
        $conn->query("UPDATE purch_sig_request_tb SET status = 'pending', done_at = NULL WHERE lmr_id = $lmrId AND status = 'signed'");
        foreach ($sigs as $s) {
            $resetSigs[] = $sigView($s);
            if ((string) $s['sig_file'] !== '') $deleted[] = pa_sig_dir() . basename((string) $s['sig_file']);
        }
    }

    // ---- History ----
    $hi = $conn->prepare('INSERT INTO purch_request_history_tb (request_id, changed_by, comment, changes_json) VALUES (?, ?, ?, ?)');
    $addHist = static function (int $rid, string $comment, array $ch) use ($hi, $me) {
        $json = json_encode($ch ?: new stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $hi->bind_param('iiss', $rid, $me, $comment, $json);
        $hi->execute();
    };
    foreach ($keepIds as $rid) {
        $ch = ($itemCh[$rid] ?? []) + $lmrCh;
        if ($ch) $addHist($rid, 'Edited the LMR while Pending.', $ch);
    }
    foreach ($newIds as $rid) $addHist($rid, 'Added this item while editing the LMR.', []);
    $notes = [];
    if ($removed) $notes[] = 'Removed ' . count($removed) . ' item' . (count($removed) === 1 ? '' : 's') . ': '
                           . implode(', ', array_map(static fn($id) => '"' . $byId[$id]['item'] . '"', $removed)) . '.';
    if ($resetSigs) {
        $notes[] = 'The LMR was changed, so these signatures were removed and must be signed again: '
                 . implode('; ', array_map(static fn($s) => $s['label'] . ' - ' . $s['name'] . ' (' . $s['at'] . ')', $resetSigs)) . '.';
    }
    if ($notes && $keep0) {
        $sigCh = [];
        foreach ($resetSigs as $s) $sigCh[$s['label']] = ['old' => 'Signed by ' . $s['name'] . ', ' . $s['at'], 'new' => 'Removed (sign again)'];
        $addHist($keep0, implode(' ', $notes), $sigCh);
    }

    $conn->commit();
} catch (RangeException $e) {
    $conn->rollback();
    mysqli_report($mode);
    $fail(409, $e->getMessage(), ['why' => $e->getMessage()]);
} catch (Throwable $e) {
    $conn->rollback();
    mysqli_report($mode);
    if (function_exists('log_system')) log_system('error', 'purch_edit_lmr', 'Editing LMR failed: ' . $e->getMessage(), ['lmr_id' => $lmrId], 'purchasing');
    // 1213 = deadlock (hal. sabay na Approve): walang nabago
    $fail(500, ($e instanceof mysqli_sql_exception && $e->getCode() === 1213)
        ? 'Someone else changed this LMR at the same time. Nothing was saved. Please open it again.'
        : 'Could not save the changes. Nothing was saved. Please try again.');
}
mysqli_report($mode);
foreach ($deleted as $p) { if (is_file($p)) @unlink($p); }      // pagkatapos ng commit lang

$label = purch_lmr_label($conn, $lmrNo);
if (function_exists('log_activity')) {
    log_activity('update', 'purchasing', 'edited Purchasing LMR ' . $label, [
        'lmr_id' => $lmrId, 'changed_items' => array_keys($itemCh), 'lmr_changes' => $lmrCh, 'added' => $newIds,
        'removed' => $removed, 'signatures_reset' => $resetSigs]);
}
$reply(200, [
    'success' => true,
    'message' => 'LMR ' . $label . ' saved.' . ($resetSigs ? ' ' . count($resetSigs) . ' signature' . (count($resetSigs) === 1 ? ' was' : 's were') . ' removed and must be signed again.' : ''),
    'ids'     => array_merge($keepIds, $newIds),
    'removed' => $removed,
    'reset'   => $resetSigs,
]);
