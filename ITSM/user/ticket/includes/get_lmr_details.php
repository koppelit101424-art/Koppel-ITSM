<?php
/*
 * ============================================================================
 *  GET LMR DETAILS - END USER (AJAX, basa lang)
 * ============================================================================
 *  ANO ITO : Dagdag na detalye ng sariling IT LMR para sa Details pop-up ng
 *            user/ticket/requests.php: status history, recommendations at
 *            mga na-issue mula sa Assets. Kapareho ng admin
 *            (admin/ticket/includes/get_lmr_details.php) pero:
 *              - sariling LMR lang (siya ang requestor o siya ang gumawa)
 *              - walang "candidates" (ang IT lang ang nagli-link ng issuance)
 *
 *  GAMIT   : GET ?ajax=get_lmr_details&request_id=123   (user portal)
 *
 *  DATA    : request_tb, request_logs, request_recommendations,
 *            request_issue_tb + transaction_tb + item_tb, user_tb
 *
 *  OUTPUT  : JSON { success, created_by, history: [{ when, by, from, to,
 *            comment }], recommendations: [{ when, by, text }],
 *            issuances: [{ id, action, date, returned, qty, item, code }] }
 * ============================================================================
 */
include_once __DIR__ . '/../../includes/auth.php';
include_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../../admin/ticket/includes/lmr_helpers.php';

require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch ng IT LMR)
perm_require($conn, 'itlmr.view_own');

if (empty($_SESSION['user_id'])) {
    lmr_json(['success' => false, 'message' => 'Your session has expired. Please log in again.'], 401);
}

$me = (int) $_SESSION['user_id'];
$id = (int) ($_GET['request_id'] ?? 0);
if ($id <= 0) {
    lmr_json(['success' => false, 'message' => 'Invalid request.'], 422);
}

$when = static fn($v) => $v ? date('M d, Y h:i A', strtotime($v)) : '';
lmr_stock_table($conn);

// Sariling LMR lang
$st = $conn->prepare('SELECT u.fullname FROM request_tb r LEFT JOIN user_tb u ON u.user_id = r.created_by
                      WHERE r.request_id = ? AND (r.user_id = ? OR r.created_by = ?)');
$st->bind_param('iii', $id, $me, $me);
$st->execute();
$req = $st->get_result()->fetch_assoc();
if (!$req) {
    lmr_json(['success' => false, 'message' => 'This request was not found.'], 404);
}

// Status history (pinakabago muna)
$history = [];
$st = $conn->prepare('SELECT l.old_status, l.new_status, l.comment, l.created_at, u.fullname
                      FROM request_logs l LEFT JOIN user_tb u ON u.user_id = l.changed_by
                      WHERE l.request_id = ? ORDER BY l.created_at DESC, l.log_id DESC');
$st->bind_param('i', $id);
$st->execute();
foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $l) {
    $history[] = [
        'when'    => $when($l['created_at']),
        'by'      => (string) ($l['fullname'] ?? ''),
        'from'    => lmr_status_label((string) $l['old_status']),
        'to'      => lmr_status_label((string) $l['new_status']),
        'comment' => (string) ($l['comment'] ?? ''),
    ];
}

// Recommendations
$recs = [];
$st = $conn->prepare('SELECT r.recommendation, r.created_at, u.fullname
                      FROM request_recommendations r LEFT JOIN user_tb u ON u.user_id = r.recommended_by
                      WHERE r.request_id = ? ORDER BY r.created_at DESC');
$st->bind_param('i', $id);
$st->execute();
foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    $recs[] = [
        'when' => $when($r['created_at']),
        'by'   => (string) ($r['fullname'] ?? ''),
        'text' => (string) $r['recommendation'],
    ];
}

// Na-issue mula sa Assets (naka-link sa LMR na ito)
$issuances = [];
$st = $conn->prepare('SELECT t.transaction_id, t.action, t.action_date, t.date_returned, t.quantity, i.name, i.brand, i.model, i.item_code
                      FROM request_issue_tb ri JOIN transaction_tb t ON t.transaction_id = ri.transaction_id
                      LEFT JOIN item_tb i ON i.item_id = t.item_id
                      WHERE ri.request_id = ? ORDER BY t.action_date');
$st->bind_param('i', $id);
$st->execute();
foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $t) {
    $issuances[] = [
        'id'       => (int) $t['transaction_id'],
        'action'   => (string) ($t['action'] ?? 'issued'),
        'returned' => !empty($t['date_returned']) && strpos((string) $t['date_returned'], '0000') !== 0
                      ? date('M d, Y', strtotime((string) $t['date_returned'])) : '',
        'date'     => $t['action_date'] ? date('M d, Y', strtotime($t['action_date'])) : '',
        'qty'      => (int) $t['quantity'],
        'item'     => implode(' ', array_unique(array_filter(array_map('trim', [(string) $t['name'], (string) $t['brand'], (string) $t['model']]),
                          static fn($v) => $v !== '' && strtoupper($v) !== 'N/A'))),
        'code'     => (string) $t['item_code'],
    ];
}

lmr_json(lmr_utf8([
    'success'         => true,
    'created_by'      => (string) ($req['fullname'] ?? ''),
    'history'         => $history,
    'recommendations' => $recs,
    'issuances'       => $issuances,
]));
