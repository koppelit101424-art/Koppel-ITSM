<?php
/*
 * ============================================================================
 *  IT LMR APPROVAL API (AJAX)
 * ============================================================================
 *  ANO ITO : Approve (Pre-approver / IT Supervisor, may signature) at ang
 *            Settings ng IT LMR (listahan ng approver + lugar ng signature).
 *  GAMIT   : index.php?ajax=lmr_approval&action=...
 *              GET  state        -> approvers, users, map, my signatures, puwede bang mag-manage
 *              GET  rows         -> bagong HTML ng mga Pending row (pagkatapos baguhin ang approvers)
 *              GET  prefill      -> lmr_no: laman ng Create Purchasing LMR (Purchase button sa Active)
 *              GET  form_pdf     -> lmr_no: PDF ng IT LMR form na may pirma (attachment; &dl=1 = download)
 *              POST approve      -> lmr_no, stage (pre|sup), sig_id
 *              POST reject       -> lmr_no, reason   (approver ng kasalukuyang hakbang)
 *              POST set_approver -> stage, user_id, on (1|0)      (admin)
 *              POST save_map     -> map (JSON)                     (admin)
 *              POST save_archive -> days (1-365): age bago mapunta sa Closed / Archive (admin);
 *                                   ang Pending na lampas na ay nagiging Closed (From Pending)
 *  DATA    : shared/helpers/lmr_approval.php, request_tb, user_tb
 *  OUTPUT  : JSON { success, message?, ... , rows?: [{ id, html }] }
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/lmr_helpers.php';
require_once __DIR__ . '/../../../shared/helpers/permissions.php';
require_once __DIR__ . '/../../../shared/helpers/lmr_approval.php';

if (empty($_SESSION['user_id'])) {
    lmr_json(['success' => false, 'message' => 'Your session has expired. Please log in again.'], 401);
}
perm_require($conn, 'aitlmr.view');
la_schema($conn);

$me     = (int) $_SESSION['user_id'];
$manage = ($_SESSION['user_type'] ?? '') === 'admin';
$action = (string) ($_GET['action'] ?? $_POST['action'] ?? 'state');
$post   = $_SERVER['REQUEST_METHOD'] === 'POST';

/* ---------- STATE (settings pop-up at Approve pop-up) ---------- */
if ($action === 'state') {
    $users = [];
    $res = $conn->query('SELECT user_id, fullname, department, position FROM user_tb WHERE is_active = 1 ORDER BY fullname');
    while ($res && $u = $res->fetch_assoc()) {
        $users[] = ['id' => (int) $u['user_id'], 'name' => (string) $u['fullname'], 'dept' => (string) $u['department'], 'pos' => (string) $u['position']];
    }
    lmr_json([
        'success'   => true,
        'manage'    => $manage,
        'approvers' => la_approvers($conn),
        'users'     => $manage ? lmr_utf8($users) : [],
        'map'       => la_map($conn),
        'map_default' => la_map_default(),
        'archive_days' => la_archive_days($conn),
        'mine'      => ['pre' => la_can($conn, $me, 'pre'), 'sup' => la_can($conn, $me, 'sup')],
        'sigs'      => sig_list($conn, $me),
    ]);
}

/* ---------- ROWS ng For Approval (pagkatapos baguhin ang approvers: tamang button) ---------- */
if ($action === 'rows') {
    $rows = array_filter(lmr_rows($conn), static fn($r) => lmr_status_key($r['status']) === 'pending');
    lmr_json(['success' => true, 'rows' => array_values(array_map(static fn($x) => ['id' => (int) $x['request_id'], 'html' => lmr_row_html($x)], $rows))]);
}

/* ---------- PURCHASE: laman ng Create Purchasing LMR ---------- */
if ($action === 'prefill') {
    $lmr = trim((string) ($_GET['lmr_no'] ?? ''));
    $st = $conn->prepare('SELECT request_id FROM request_tb WHERE lmr_no = ?');
    $st->bind_param('s', $lmr);
    $st->execute();
    $ids = array_map('intval', array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), 'request_id'));
    if ($lmr === '' || !$ids) lmr_json(['success' => false, 'message' => 'This IT LMR no longer exists.'], 404);
    $rows = array_reverse(lmr_rows($conn, $ids));                 // ayos ng pagkagawa
    $open = array_values(array_filter($rows, static fn($r) => !in_array(lmr_status_key($r['status']), ['pending', 'closed', 'rejected', 'canceled'], true)));
    // Bibilhin: hindi galing sa Assets (walang reserba / hindi na-issue); kapag wala, lahat ng bukas pa
    $buy = array_values(array_filter($open, static function ($r) {
        $d = ['quantity' => $r['quantity'], 'issued_qty' => $r['issued_qty'], 'returned_qty' => $r['returned_qty'], 'stock_taken' => $r['stock_taken'], 'source' => $r['source']];
        return !in_array(lmr_source_info($d)['key'], ['issued', 'reserved'], true);
    })) ?: $open;
    if (!$buy) lmr_json(['success' => false, 'message' => "$lmr has no active items to purchase."], 422);
    $u = null;
    $uid = (int) $buy[0]['user_id'];
    if ($uid > 0) $u = $conn->query('SELECT user_id, fullname, department, company FROM user_tb WHERE user_id = ' . $uid)->fetch_assoc();
    $cat = $conn->query("SELECT category_id FROM request_category_tb WHERE category_name LIKE '%IT Equipment%' ORDER BY category_id LIMIT 1");
    $catId = $cat && ($c = $cat->fetch_row()) ? (int) $c[0] : 0;
    lmr_json(['success' => true,
        'lmr_no'    => $lmr,
        'requestor' => ['id' => (int) ($u['user_id'] ?? 0), 'name' => (string) ($u['fullname'] ?? $buy[0]['requestor']),
                        'department' => (string) ($u['department'] ?? $buy[0]['request_department']), 'company' => (string) ($u['company'] ?? '')],
        'items'     => lmr_utf8(array_map(static fn($r) => [
            'item' => (string) $r['item'], 'description' => (string) $r['description'], 'quantity' => (int) $r['quantity'],
            'uom' => (string) $r['UoM'], 'date_needed' => (string) $r['date_needed'], 'remarks' => (string) $r['remarks'],
            'category_id' => $catId ?: '',
        ], $buy)),
        'file'      => ['name' => $lmr . '_IT_LMR_form.pdf', 'url' => '?ajax=lmr_approval&action=form_pdf&lmr_no=' . rawurlencode($lmr)],
    ]);
}

/* ---------- PDF ng IT LMR form (may pirma) ---------- */
if ($action === 'form_pdf') {
    if (!perm_allowed($conn, 'aitlmr.print')) lmr_json(['success' => false, 'message' => 'You do not have permission to print IT LMR forms.'], 403);
    require_once __DIR__ . '/../../../shared/helpers/lmr_form_pdf.php';
    require_once __DIR__ . '/../../../shared/helpers/it_user.php';
    $lmr = trim((string) ($_GET['lmr_no'] ?? ''));
    $pdf = $lmr !== '' ? lmr_form_pdf($conn, $lmr, itsm_is_it_user($conn, $me)) : null;
    if ($pdf === null) lmr_json(['success' => false, 'message' => 'Could not make the form for this LMR.'], 404);
    $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $lmr) . '_IT_LMR_form.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . (!empty($_GET['dl']) ? 'attachment' : 'inline') . '; filename="' . $name . '"');
    header('Content-Length: ' . strlen($pdf));
    header('Cache-Control: private, no-store');
    echo $pdf;
    exit;
}

if (!$post) lmr_json(['success' => false, 'message' => 'Invalid request.'], 405);

/* ---------- ARCHIVE / UNARCHIVE (right-click; buong LMR No.) ----------
 * archive   -> Archive tab hanggang i-Unarchive (Pending: sa For Approval pa rin; Closed: sa Closed)
 * unarchive -> balik sa Active: Age mula ngayon (kahit kusang na-archive dahil luma na)
 * Tala sa request_logs ng bawat item (Details > history). */
if ($action === 'archive' || $action === 'unarchive') {
    if (!perm_allowed($conn, 'aitlmr.status')) lmr_json(['success' => false, 'message' => 'You do not have permission to update IT LMRs.'], 403);
    $lmr = trim((string) ($_POST['lmr_no'] ?? ''));
    $st = $conn->prepare('SELECT request_id, status FROM request_tb WHERE lmr_no = ?');
    $st->bind_param('s', $lmr);
    $st->execute();
    $items = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    if ($lmr === '' || !$items) lmr_json(['success' => false, 'message' => 'This IT LMR no longer exists.'], 404);
    if (!lmr_archive_schema($conn)) lmr_json(['success' => false, 'message' => 'Could not prepare the archive. Please try again.'], 500);
    $on = $action === 'archive' ? 1 : 0;
    $st = $conn->prepare('INSERT INTO lmr_archive_tb (lmr_no, archived, changed_at, changed_by) VALUES (?, ?, NOW(), ?)
                          ON DUPLICATE KEY UPDATE archived = VALUES(archived), changed_at = NOW(), changed_by = VALUES(changed_by)');
    $st->bind_param('sii', $lmr, $on, $me);
    if (!$st->execute()) lmr_json(['success' => false, 'message' => 'Could not save. Please try again.'], 500);
    $note = $on ? 'Archived.' : 'Unarchived. Moved back to Active Requests.';
    $log = $conn->prepare('INSERT INTO request_logs (request_id, changed_by, old_status, new_status, comment) VALUES (?, ?, ?, ?, ?)');
    foreach ($items as $it) {
        $rid = (int) $it['request_id']; $s = (string) $it['status'];
        $log->bind_param('iisss', $rid, $me, $s, $s, $note);
        $log->execute();
    }
    $ids = array_map(static fn($r) => (int) $r['request_id'], $items);
    lmr_json(['success' => true, 'message' => $on ? "$lmr was archived." : "$lmr was moved back to Active Requests.",
              'rows' => array_values(array_map(static fn($x) => ['id' => (int) $x['request_id'], 'html' => lmr_row_html($x)], lmr_rows($conn, $ids)))]);
}

/* ---------- APPROVE ---------- */
if ($action === 'approve') {
    $lmr   = trim((string) ($_POST['lmr_no'] ?? ''));
    $stage = (string) ($_POST['stage'] ?? '');
    $sig   = (int) ($_POST['sig_id'] ?? 0);
    if ($lmr === '') lmr_json(['success' => false, 'message' => 'No LMR selected.'], 422);
    $r = la_sign($conn, $lmr, $stage, $me, $sig, ['show_name' => $_POST['show_name'] ?? '1', 'print_name' => $_POST['print_name'] ?? '']);
    $ids = $r['ids'] ?? [];
    if (!$r['ok']) {
        // ibalik pa rin ang pinakabagong rows (hal. may naunang nag-sign)
        if (!empty($r['refresh'])) {
            $st = $conn->prepare('SELECT request_id FROM request_tb WHERE lmr_no = ?');
            $st->bind_param('s', $lmr);
            $st->execute();
            $ids = array_map('intval', array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), 'request_id'));
        }
        lmr_json(['success' => false, 'message' => $r['error'],
                  'rows' => array_map(static fn($x) => ['id' => (int) $x['request_id'], 'html' => lmr_row_html($x)], $ids ? lmr_rows($conn, $ids) : [])], 422);
    }
    $label = la_stages()[$stage]['label'];
    log_activity('approve', 'it_lmr', ($stage === 'sup' ? 'approved and signed IT LMR ' : 'pre-approved and signed IT LMR ') . $lmr
        . ($stage === 'sup' ? ' as IT Supervisor (status set to Proceed Request)' : ''), ['lmr_no' => $lmr, 'stage' => $stage], 'success');
    lmr_json([
        'success' => true,
        'message' => $stage === 'sup' ? "$lmr approved. Status is now Proceed Request." : "$lmr pre-approved. Waiting for the IT Supervisor.",
        'rows'    => array_map(static fn($x) => ['id' => (int) $x['request_id'], 'html' => lmr_row_html($x)], lmr_rows($conn, $ids)),
        'stage'   => $stage,
        'label'   => $label,
    ]);
}

/* ---------- REJECT (approver ng kasalukuyang hakbang) ---------- */
if ($action === 'reject') {
    $lmr = trim((string) ($_POST['lmr_no'] ?? ''));
    if ($lmr === '') lmr_json(['success' => false, 'message' => 'No LMR selected.'], 422);
    $r = la_reject($conn, $lmr, $me, (string) ($_POST['reason'] ?? ''));
    if (!$r['ok']) lmr_json(['success' => false, 'message' => $r['error']], 422);
    log_activity('reject', 'it_lmr', 'rejected IT LMR ' . $lmr . ' as ' . la_stages()[$r['stage']]['label'] . ': ' . trim((string) $_POST['reason'])
        . ($r['stock'] ? '; returned to Assets stock: ' . implode(', ', $r['stock']) : ''), ['lmr_no' => $lmr, 'stage' => $r['stage']], 'success');
    lmr_json([
        'success' => true,
        'message' => "$lmr rejected." . ($r['stock'] ? ' Returned to Assets stock: ' . implode(', ', $r['stock']) . '.' : ''),
        'rows'    => array_map(static fn($x) => ['id' => (int) $x['request_id'], 'html' => lmr_row_html($x)], lmr_rows($conn, $r['ids'])),
    ]);
}

/* ---------- SETTINGS (admin lang) ---------- */
if (!$manage) lmr_json(['success' => false, 'message' => 'Only admins can change IT LMR approval settings.'], 403);

if ($action === 'set_approver') {
    $stage = (string) ($_POST['stage'] ?? '');
    $uid   = (int) ($_POST['user_id'] ?? 0);
    $on    = ($_POST['on'] ?? '') === '1';
    if (!isset(la_stages()[$stage])) lmr_json(['success' => false, 'message' => 'Unknown list.'], 422);
    $u = $conn->query('SELECT fullname FROM user_tb WHERE is_active = 1 AND user_id = ' . $uid)->fetch_assoc();
    if (!$u) lmr_json(['success' => false, 'message' => 'That user was not found or is disabled.'], 422);
    if (!la_set_approver($conn, $stage, $uid, $on, $me)) lmr_json(['success' => false, 'message' => 'Could not save. Please try again.'], 500);
    $label = la_stages()[$stage]['label'];
    log_activity('settings', 'it_lmr', ($on ? 'added ' : 'removed ') . $u['fullname'] . ($on ? ' to' : ' from') . ' the IT LMR ' . $label . ' list',
        ['stage' => $stage, 'user_id' => $uid, 'on' => $on], 'success');
    lmr_json(['success' => true, 'message' => $u['fullname'] . ($on ? ' can now sign as ' : ' can no longer sign as ') . $label . '.', 'approvers' => la_approvers($conn)]);
}

if ($action === 'save_map') {
    $in = json_decode((string) ($_POST['map'] ?? ''), true);
    $r  = la_map_save($conn, is_array($in) ? $in : [], $me);
    if (!$r['ok']) lmr_json(['success' => false, 'message' => $r['error']], 422);
    log_activity('settings', 'it_lmr', 'changed where signatures appear on the IT LMR form', ['map' => $r['map']], 'success');
    lmr_json(['success' => true, 'message' => 'Signature placement saved.', 'map' => $r['map']]);
}

if ($action === 'save_archive') {
    $r = la_archive_days_save($conn, $_POST['days'] ?? '', $me);
    if (!$r['ok']) lmr_json(['success' => false, 'message' => $r['error']], 422);
    log_activity('settings', 'it_lmr', 'set IT LMR archive age to ' . $r['days'] . ' days', ['days' => $r['days']], 'success');
    $closed = lmr_auto_close_pending($conn, $r['days']);       // Pending na lampas na -> Closed (From Pending)
    lmr_json(['success' => true,
              'message' => 'Saved. Requests older than ' . $r['days'] . ' days go to Closed or Archive.'
                         . ($closed ? ' ' . count($closed) . ' pending item(s) were closed.' : ''),
              'days' => $r['days'],
              'rows' => array_map(static fn($x) => ['id' => (int) $x['request_id'], 'html' => lmr_row_html($x)], $closed ? lmr_rows($conn, $closed) : [])]);
}

lmr_json(['success' => false, 'message' => 'Unknown action.'], 400);
