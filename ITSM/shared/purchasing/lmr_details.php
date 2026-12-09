<?php
/*
 * ============================================================================
 *  PURCHASING LMR - DAGDAG NA DETALYE NG DETAILS POP-UP (shared: user + admin)
 * ============================================================================
 *  ANO ITO : AJAX endpoint ng mga tab sa Details pop-up (click sa row):
 *              "Items in this LMR" -> lahat ng item na kapareho ng LMR No.
 *              "Activity"          -> history ng mga pagbabago at comment
 *                                     ng buong LMR (pinakabago muna)
 *            Kapareho ng laman ng full page (view_request.php), pero
 *            sinusunod ang patakaran ng table (purch_fetch_rows): kung ano
 *            lang ang nakikita ng user sa listahan, iyon lang ang ibinabalik.
 *
 *            Dagdag (POST, para sa Activity tab):
 *              action=comment        -> magdagdag ng comment (kahit sinong
 *                                       nakakakita ng request)
 *              action=goods_received -> Confirm Goods Received (Yes / No +
 *                                       comment; kapag "Goods Received" ang
 *                                       Order Status), kapareho ng full page
 *
 *  GAMIT   : Tinatawag ng assets/js/purch_lmr.js, sa pamamagitan ng:
 *              user/ticket/includes/lmr_details.php
 *              admin/ticket/includes/lmr_details.php
 *            GET  ?id=<request_id>
 *            POST id, action=comment, comment
 *            POST id, action=goods_received, answer=yes|no, comment
 *
 *  DATA    : purch_request_tb, purch_request_history_tb, user_tb
 *
 *  OUTPUT  : JSON { success, message, lmr_no, items: [...], activity: [...],
 *                  goods: { pending, last: { answer, who, when } } }
 * ============================================================================
 */

// Bawal buksan nang direkta: dapat dumaan sa placeholder ng user/ o admin/
if (!defined('ITSM_PORTAL') || !isset($conn)) {
    http_response_code(403);
    exit('Forbidden.');
}

require_once __DIR__ . '/purch_table.php';     // purch_viewer(), purch_fetch_rows(), purch_utf8(), purch_label()

header('Content-Type: application/json; charset=utf-8');

$reply = static function (int $code, array $data) {
    http_response_code($code);
    echo json_encode(purch_utf8($data), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

$viewer = purch_viewer($conn);
$id     = (int) ($_REQUEST['id'] ?? 0);
if (!$viewer['user_id'] || $id <= 0) {
    $reply(400, ['success' => false, 'message' => 'Invalid request.']);
}

// Puwede ba niyang makita ang request na ito? (kapareho ng table)
$self = purch_fetch_rows($conn, $viewer, [$id]);
if (!$self) {
    $reply(404, ['success' => false, 'message' => 'This request was not found, or you do not have access to it.']);
}
$lmrNo   = (string) $self[0]['lmr_no'];                                   // susi (REQ-… habang hindi pa approved)
$lmrShow = purch_lmr_label($conn, $lmrNo);                                // ipinapakita: …-XXXXX (hindi REQ-…)

// ============================================================================
//  POST: comment / Confirm Goods Received (nagdadagdag sa history)
// ============================================================================
$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action  = (string) ($_POST['action'] ?? '');
    $comment = trim((string) ($_POST['comment'] ?? ''));
    $changes = [];

    if ($action === 'comment') {
        purch_need($conn, 'purch.comment');                              // Permissions: Comment
        if ($comment === '')              $reply(422, ['success' => false, 'message' => 'Write a comment first.']);
        if (mb_strlen($comment) > 2000)   $reply(422, ['success' => false, 'message' => 'The comment must not exceed 2000 characters.']);
        $message = 'Comment added.';
    } elseif ($action === 'goods_received') {
        purch_need($conn, 'purch.goods');                                // Permissions: Confirm goods received
        $answer = strtolower(trim((string) ($_POST['answer'] ?? '')));
        if (!in_array($answer, ['yes', 'no'], true)) $reply(422, ['success' => false, 'message' => 'Choose Yes or No.', 'errors' => ['answer' => 'Choose Yes or No.']]);
        if ($comment === '')                         $reply(422, ['success' => false, 'message' => 'Please enter your comments.', 'errors' => ['comment' => 'Please enter your comments.']]);
        if (mb_strlen($comment) > 2000)              $reply(422, ['success' => false, 'message' => 'The comment must not exceed 2000 characters.']);
        if (strtolower(trim((string) $self[0]['order_status'])) !== 'goods received') {
            $reply(409, ['success' => false, 'message' => 'This request is no longer marked as Goods Received.']);
        }
        $changes = ['goods_received' => ['old' => 'pending confirmation', 'new' => $answer]];   // kapareho ng full page
        $message = 'Goods received confirmation submitted.';
    } else {
        $reply(400, ['success' => false, 'message' => 'Invalid request.']);
    }

    $json = json_encode($changes ?: [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $me   = (int) $viewer['user_id'];
    $st   = $conn->prepare('INSERT INTO purch_request_history_tb (request_id, changed_by, comment, changes_json, date_created) VALUES (?, ?, ?, ?, NOW())');
    $ok   = $st && $st->bind_param('iiss', $id, $me, $comment, $json) && $st->execute();
    if (!$ok) {
        if (function_exists('log_system')) {
            log_system('error', 'purch_' . $action, 'Saving failed: ' . ($st ? $st->error : $conn->error), ['request_id' => $id], 'purchasing');
        }
        $reply(500, ['success' => false, 'message' => 'Could not save. Please try again.']);
    }
    $st->close();
    if (function_exists('log_activity')) {
        log_activity($action === 'comment' ? 'comment' : 'update', 'purchasing',
            ($action === 'comment' ? 'commented on ' : 'confirmed goods received (' . ($changes['goods_received']['new'] ?? '') . ') for ') . 'LMR ' . $lmrShow,
            ['request_id' => $id]);
    }
}

// ---------------------------------------------------------------------------
//  Items na kapareho ng LMR No. (nakikita lang ng user)
// ---------------------------------------------------------------------------
$st = $conn->prepare('SELECT request_id FROM purch_request_tb WHERE lmr_no = ? ORDER BY request_id ASC');
$st->bind_param('s', $lmrNo);
$st->execute();
$ids = array_map('intval', array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), 'request_id'));
$st->close();

$rows  = purch_fetch_rows($conn, $viewer, $ids);
usort($rows, static fn($a, $b) => (int) $a['request_id'] <=> (int) $b['request_id']);
$items = [];
foreach ($rows as $r) {
    $status = strtolower(trim((string) $r['status']));
    $prio   = strtolower(trim((string) ($r['priority'] ?? '')));
    $items[] = [
        'id'           => (int) $r['request_id'],
        'item'         => (string) $r['item'],
        'description'  => (string) ($r['description'] ?? ''),
        'quantity'     => (string) $r['quantity'],
        'uom'          => (string) $r['UoM'],
        'category'     => (string) ($r['category_name'] ?? ''),
        'status'       => $status,
        'status_label' => purch_label($status),
        'status_tone'  => purch_tone('status', $status),
        'priority_label' => $prio !== '' ? purch_label($prio) : '',
        'priority_tone'  => purch_tone('priority', $prio),
        'needed'       => purch_date($r['date_needed']),
        'po'           => (string) ($r['po_no'] ?? ''),
        'purchaser'    => (int) $r['purchaser_id'] === 1 ? 'Unassigned' : (string) ($r['purchaser_fullname'] ?? ''),
    ];
}

// ---------------------------------------------------------------------------
//  Activity ng mga item na iyon (pinakabago muna)
// ---------------------------------------------------------------------------
$FIELD = [
    'lmr_no' => 'LMR No.', 'status' => 'Status', 'purchaser' => 'Assigned Purchaser', 'category' => 'Category', 'priority' => 'Urgency',
    'po_no' => 'PO Number', 'order_status' => 'Order Status', 'goods_received' => 'Goods Received',
    // Edit LMR (edit_lmr.php)
    'uom' => 'Unit', 'date_needed' => 'Date Needed', 'project_customer' => 'Project / Customer', 'requestor' => 'Requestor Name',
];
$LABELLED = ['status', 'priority', 'order_status', 'goods_received'];    // lowercase na value -> "Final PO Approved"

$activity = [];
$visible  = array_column($items, 'id');
if ($visible) {
    $in  = implode(',', array_map('intval', $visible));                   // mga int lang
    $res = $conn->query("SELECT h.history_id, h.request_id, h.comment, h.changes_json, h.date_created,
                                u.fullname, r.item
                         FROM purch_request_history_tb h
                         LEFT JOIN user_tb u ON u.user_id = h.changed_by
                         LEFT JOIN purch_request_tb r ON r.request_id = h.request_id
                         WHERE h.request_id IN ($in)
                         ORDER BY h.date_created DESC, h.history_id DESC
                         LIMIT 300");
    while ($res && $h = $res->fetch_assoc()) {
        $changes = [];
        $json = json_decode((string) $h['changes_json'], true);
        foreach (is_array($json) ? $json : [] as $key => $ch) {
            if (!is_array($ch)) continue;
            $fmt = static function ($v) use ($key, $LABELLED) {
                $v = trim((string) $v);
                if ($v === '') return '';
                if ($key === 'lmr_no' && preg_match('/^REQ-\d+$/', $v)) return 'Not given yet';   // REQ-… = panloob na susi lang
                return in_array($key, $LABELLED, true) ? purch_label(strtolower($v)) : $v;
            };
            $changes[] = ['label' => $FIELD[$key] ?? ucwords(str_replace('_', ' ', (string) $key)),
                          'old' => $fmt($ch['old'] ?? ''), 'new' => $fmt($ch['new'] ?? '')];
        }
        $t = strtotime((string) $h['date_created']);
        $activity[] = [
            'id'         => (int) $h['history_id'],
            'request_id' => (int) $h['request_id'],
            'item'       => (string) ($h['item'] ?? ''),
            'who'        => trim((string) ($h['fullname'] ?? '')) ?: 'Unknown user',
            'when'       => $t ? date('M j, Y g:i A', $t) : '',
            'day'        => $t ? date('Y-m-d', $t) : '',
            'comment'    => trim((string) ($h['comment'] ?? '')),
            'changes'    => $changes,
        ];
    }
}

// ---------------------------------------------------------------------------
//  Goods Received ng item na ito: naghihintay ba ng confirmation? huling sagot?
// ---------------------------------------------------------------------------
$goods = ['pending' => strtolower(trim((string) $self[0]['order_status'])) === 'goods received', 'last' => null];
foreach ($activity as $a) {
    if ($a['request_id'] !== $id) continue;
    foreach ($a['changes'] as $c) {
        if ($c['label'] === 'Goods Received') {
            $goods['last'] = ['answer' => $c['new'], 'who' => $a['who'], 'when' => $a['when'], 'comment' => $a['comment']];
            break 2;
        }
    }
}

$reply(200, ['success' => true, 'message' => $message, 'lmr_no' => $lmrNo, 'lmr_label' => $lmrShow, 'items' => $items, 'activity' => $activity, 'goods' => $goods]);
