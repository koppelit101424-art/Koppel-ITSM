<?php
/*
 * ============================================================================
 *  PURCHASING LMR - UPDATE NG BUONG LMR (shared: user + admin)
 * ============================================================================
 *  ANO ITO : AJAX endpoint ng "Update LMR" (All items): iisang update para sa
 *            LAHAT ng item ng isang LMR, kaya pare-pareho ang status nila.
 *              - Ang mga field lang na ipinadala ang binabago; ang iba ay
 *                mananatili sa dating halaga ng bawat item.
 *              - Closed / Cancelled na item: hindi ginagalaw.
 *              - Lahat o wala (iisang transaction).
 *              - Iisang email bawat LMR (hindi isa bawat item).
 *            Ang update ng ISANG item ay nasa assign_request.php pa rin.
 *
 *  GAMIT   : POST (purch_lmr.js), sa pamamagitan ng:
 *              user/ticket/includes/update_lmr.php
 *              admin/ticket/includes/update_lmr.php
 *
 *  DATA    : lmr_no; opsyonal: status, purchaser_id, priority, category_id,
 *            order_status, po_no, comment
 *            Final PO Approved: kailangan ang PO No. (puwedeng ang dati na ng
 *            item). Ibang status: blangko ang PO at N/A ang Order Status.
 *
 *  OUTPUT  : JSON { success, message, ids: [binago], skipped: ilang Closed / Cancelled }
 *            error -> { success: false, message } (400/403/404/422/500)
 * ============================================================================
 */

// Bawal buksan nang direkta: dapat dumaan sa placeholder ng user/ o admin/
if (!defined('ITSM_PORTAL') || !isset($conn)) {
    http_response_code(403);
    exit('Forbidden.');
}

require_once __DIR__ . '/../config/purchasing.php';
require_once __DIR__ . '/lmr_number.php';      // LMR series number pagka-approve
require_once __DIR__ . '/status_email.php';
require_once __DIR__ . '/purch_table.php';     // purch_viewer(), purch_fetch_rows(), purch_need_msg()
require_once __DIR__ . '/purch_approval.php';  // pa_gate(): Pending -> kailangan ng pirma ng Approver

$reply = static function (int $code, array $data) {
    if (ob_get_length()) ob_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$fail = static fn(int $code, string $msg) => $reply($code, ['success' => false, 'message' => $msg]);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $fail(405, 'Invalid request.');
$viewer = purch_viewer($conn);
if (!$viewer['user_id'])      $fail(401, 'You are not logged in.');
if (!$viewer['can_update'])   $fail(403, purch_need_msg('purch.update'));

/* ---------- MGA IPINADALA (wala = huwag galawin) ---------- */
$FINAL = 'final po approved';
$lmrNo = trim((string) ($_POST['lmr_no'] ?? ''));
$get   = static fn($k) => isset($_POST[$k]) && trim((string) $_POST[$k]) !== '' ? trim((string) $_POST[$k]) : null;
$status   = $get('status') !== null ? strtolower($get('status')) : null;
$priority = $get('priority') !== null ? strtolower($get('priority')) : null;
$order    = $get('order_status') !== null ? strtolower($get('order_status')) : null;
$po       = $get('po_no');
$pid      = $get('purchaser_id');
$catId    = isset($_POST['category_id']) ? (int) $_POST['category_id'] : null;      // 0 = N/A
$comment  = trim((string) ($_POST['comment'] ?? ''));

if ($lmrNo === '')                                                            $fail(422, 'LMR No. is required.');
if (mb_strlen($comment) > 1000)                                               $fail(422, 'Comment cannot exceed 1000 characters.');
if ($po !== null && mb_strlen($po) > 100)                                     $fail(422, 'PO Number must not exceed 100 characters.');
if ($status !== null && !in_array($status, purch_selectable_statuses(), true)) $fail(422, 'Invalid status.');
if ($priority !== null && !in_array($priority, purch_priorities(), true))     $fail(422, 'Invalid urgency.');
if ($order !== null && !in_array($order, purch_order_statuses(), true))       $fail(422, 'Invalid order status.');

$nameOf = static function (int $id) use ($conn): string {                      // pangalan ng purchaser (history)
    if ($id <= 1) return 'Unassigned';
    $s = $conn->prepare('SELECT fullname FROM user_tb WHERE user_id = ?');
    $s->bind_param('i', $id);
    $s->execute();
    return (string) ($s->get_result()->fetch_row()[0] ?? 'Unassigned');
};
$catOf = static function (int $id) use ($conn): ?string {                      // null = walang ganitong category
    if ($id <= 0) return 'N/A';
    $s = $conn->prepare('SELECT category_name FROM request_category_tb WHERE category_id = ?');
    $s->bind_param('i', $id);
    $s->execute();
    $r = $s->get_result()->fetch_row();
    return $r ? (string) $r[0] : null;
};
if ($pid !== null) {
    if (!ctype_digit($pid) || (int) $pid < 1) $fail(422, 'Invalid purchaser.');
    $pid = (int) $pid;
    if ($pid > 1) {
        $s = $conn->prepare('SELECT user_id FROM user_tb WHERE user_id = ? AND ' . purch_staff_sql() . ' LIMIT 1');
        $s->bind_param('i', $pid);
        $s->execute();
        if (!$s->get_result()->num_rows) $fail(422, 'Selected purchaser is not a valid Purchasing user.');
    }
}
if ($catId !== null && $catOf($catId) === null) $fail(422, 'Invalid category.');

/* ---------- MGA ITEM NG LMR (nakikita lang ng user) ---------- */
$ids = array_map(static fn($r) => (int) $r['request_id'], purch_fetch_rows($conn, $viewer, [], [$lmrNo]));
if (!$ids) $fail(404, 'This LMR was not found, or you do not have access to it.');
if (($status !== null || $order !== null) && ($gate = pa_gate($conn, $ids, $status, $order)) !== '') $fail(409, $gate);   // hindi pa approved: bawal i-Close

/* ---------- I-SAVE (iisang transaction) ---------- */
$done = [];            // request_id => [luma, bago, changes]
$skipped = 0;
$names = [];
$cats = [];
$reportMode = (new mysqli_driver())->report_mode;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    if (!purch_number_lock($conn)) throw new RangeException('The system is busy assigning another LMR number. Please try again.');
    $conn->begin_transaction();
    $rows = $conn->query('SELECT request_id, user_id, item, status, purchaser_id, priority, category_id, order_status, po_no
                            FROM purch_request_tb WHERE request_id IN (' . implode(',', $ids) . ') ORDER BY request_id FOR UPDATE')
                 ->fetch_all(MYSQLI_ASSOC);

    $hi = $conn->prepare('INSERT INTO purch_request_history_tb (request_id, changed_by, comment, changes_json) VALUES (?, ?, ?, ?)');

    foreach ($rows as $r) {
        $id = (int) $r['request_id'];
        $oldStatus = strtolower(trim((string) $r['status']));
        $oldOrder  = strtolower(trim((string) $r['order_status'])) ?: 'n/a';
        $oldPo     = trim((string) $r['po_no']);
        $oldPrio   = strtolower(trim((string) $r['priority']));
        $oldPid    = (int) $r['purchaser_id'];
        $oldCat    = (int) $r['category_id'];
        if (!in_array($oldStatus, purch_selectable_statuses(), true)) { $skipped++; continue; }      // Closed / Cancelled

        $n = ['status' => $status ?? $oldStatus, 'purchaser_id' => $pid ?? $oldPid, 'priority' => $priority ?? $oldPrio,
              'category_id' => $catId ?? $oldCat, 'order_status' => $oldOrder, 'po_no' => $oldPo];
        if ($n['status'] === $FINAL) {
            $n['po_no']        = $po ?? $oldPo;
            $n['order_status'] = $order ?? ($oldStatus === $FINAL ? $oldOrder : 'n/a');              // dating Order Status ay hindi nare-reset
            if ($n['po_no'] === '' && ($status !== null || $po !== null || $order !== null)) {
                throw new RangeException('PO Number is required for Final PO Approved (' . $r['item'] . ').');
            }
        } elseif ($status !== null) {                                                                // inilabas sa Final PO
            $n['po_no'] = '';
            $n['order_status'] = 'n/a';
        }

        $ch = [];
        if ($n['status'] !== $oldStatus)      $ch['status']       = ['old' => $r['status'], 'new' => $n['status']];
        if ($n['purchaser_id'] !== $oldPid)   $ch['purchaser']    = ['old' => $names[$oldPid] ??= $nameOf($oldPid), 'new' => $names[$n['purchaser_id']] ??= $nameOf($n['purchaser_id'])];
        if ($n['priority'] !== $oldPrio)      $ch['priority']     = ['old' => $r['priority'], 'new' => $n['priority']];
        if ($n['category_id'] !== $oldCat)    $ch['category']     = ['old' => $cats[$oldCat] ??= ($catOf($oldCat) ?? 'N/A'), 'new' => $cats[$n['category_id']] ??= $catOf($n['category_id'])];
        if ($n['order_status'] !== $oldOrder) $ch['order_status'] = ['old' => $r['order_status'], 'new' => $n['order_status']];
        if ($n['po_no'] !== $oldPo)           $ch['po_no']        = ['old' => $oldPo, 'new' => $n['po_no']];
        if (!$ch && $comment === '') continue;                                                       // ganito na ang item

        if ($ch) {
            // Mga nagbagong column lang ang isinusulat
            $set = [];
            $val = [];
            foreach (array_keys($ch) as $k) {
                $col   = ['purchaser' => 'purchaser_id', 'category' => 'category_id'][$k] ?? $k;
                $set[] = "`$col` = ?";
                $val[] = $n[$col];
            }
            $val[] = $id;
            $up = $conn->prepare('UPDATE purch_request_tb SET ' . implode(', ', $set) . ' WHERE request_id = ?');
            $up->bind_param(str_repeat('s', count($val)), ...$val);
            $up->execute();
        }
        $json = json_encode($ch, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $hi->bind_param('iiss', $id, $viewer['user_id'], $comment, $json);
        $hi->execute();
        $done[$id] = ['old' => $r, 'new' => $n, 'changes' => $ch, 'oldStatus' => $oldStatus, 'oldOrder' => $oldOrder];
    }
    if (!$done) throw new RangeException($skipped && $skipped === count($rows) ? 'All items of this LMR are closed or cancelled. They can no longer be updated.' : 'No changes or comment were provided.');
    $newNo = purch_assign_numbers($conn, array_keys($done), (int) $viewer['user_id']);      // REQ-… -> opisyal na LMR No.
    $conn->commit();
    purch_number_unlock($conn);
} catch (RangeException $e) {
    $conn->rollback();
    purch_number_unlock($conn);
    $fail(422, $e->getMessage());
} catch (Throwable $e) {
    $conn->rollback();
    purch_number_unlock($conn);
    if (function_exists('log_system')) log_system('error', 'sql_error', 'Update LMR failed: ' . $e->getMessage(), ['lmr_no' => $lmrNo], 'purchasing');
    $fail(500, 'The LMR could not be updated. Nothing was changed; please try again.');
}
mysqli_report($reportMode);

/*
 * ---------- EMAIL (pagkatapos ma-save; hindi nito binabawi ang save) ----------
 * Parehong patakaran ng assign_request.php, pero pinagsama: isang email bawat
 * (requestor, purchaser, status), kasama ang listahan ng mga item.
 */
$mails = [];
foreach ($done as $id => $d) {
    $notify = '';
    if ($d['new']['status'] !== $d['oldStatus'] && in_array($d['new']['status'], ['pending', 'lmr approved', 'final po approved', 'rejected'], true)) $notify = $d['new']['status'];
    if ($d['new']['order_status'] !== $d['oldOrder'] && in_array($d['new']['order_status'], ['goods received', 'closed'], true))     $notify = $d['new']['order_status'];
    if ($notify === '' || (int) $d['old']['user_id'] <= 0) continue;
    $mails[$d['old']['user_id'] . '|' . $d['new']['purchaser_id'] . '|' . $notify][$id] = $d;
}
$sent = 0;
foreach ($mails as $key => $group) {
    [$requestorId, $purchaserId, $notify] = explode('|', $key, 3);
    // Parehong pagbabago sa lahat -> isang linya; magkaiba -> may pangalan ng item
    $changes = count($group) > 1
        ? ['items_updated' => ['old' => '-', 'new' => count($group) . ' items: ' . implode(', ', array_map(static fn($d) => trim((string) $d['old']['item']), $group))]]
        : [];
    foreach (['status', 'purchaser', 'priority', 'category', 'order_status', 'po_no'] as $f) {
        $vals = array_map(static fn($d) => $d['changes'][$f] ?? null, $group);
        if (count(array_unique(array_map('json_encode', $vals))) === 1) {
            if (reset($vals)) $changes[$f] = reset($vals);
            continue;
        }
        $no = 0;
        foreach ($vals as $id => $v) {
            $no++;
            if ($v) $changes[$f . '_(item_' . $no . ')'] = $v;                  // label ng email: "Status (item 2)"
        }
    }
    if (sendPurchRequestStatusEmail($conn, array_key_first($group), (int) $requestorId, $notify, $changes, $comment, (int) $purchaserId)) $sent++;
}

$n = count($done);
$lmrNo = $newNo[$lmrNo] ?? purch_lmr_label($conn, $lmrNo);         // hindi pa approved: …-XXXXX (hindi REQ-…)
if (function_exists('log_activity')) {
    log_activity('update', 'purchasing', 'updated ' . $n . ' item(s) of LMR ' . $lmrNo, ['request_ids' => array_keys($done)]);
}
$reply(200, [
    'success'     => true,
    'message'     => ($newNo ? 'LMR number assigned: ' . implode(', ', $newNo) . '. ' : '') . $lmrNo . ': ' . $n . ' item' . ($n === 1 ? '' : 's') . ' updated.' . ($skipped ? ' ' . $skipped . ' closed or cancelled item' . ($skipped === 1 ? ' was' : 's were') . ' not changed.' : ''),
    'ids'         => array_keys($done),
    'skipped'     => $skipped,
    'emails_sent' => $sent,
]);
