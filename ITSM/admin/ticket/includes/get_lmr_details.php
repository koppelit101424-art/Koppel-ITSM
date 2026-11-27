<?php
/*
 * ============================================================================
 *  GET LMR DETAILS (AJAX, basa lang)
 * ============================================================================
 *  ANO ITO : Dagdag na detalye ng isang IT LMR para sa Details pop-up ng
 *            ticket/requests.php: status history at recommendations.
 *            (Ang pangunahing detalye ay nasa data-request na ng row.)
 *
 *  GAMIT   : GET ?ajax=get_lmr_details&request_id=123
 *
 *  DATA    : request_logs, request_recommendations, user_tb
 *
 *  OUTPUT  : JSON { success, created_by, history: [{ when, by, from, to,
 *            comment }], recommendations: [{ when, by, text }],
 *            issuances: [{ id, action, date, returned, qty, item, code }]  (naka-link),
 *            candidates: [{ ... , match, suggested }]   (puwedeng i-link:
 *            issuance sa requestor na wala pang LMR; tugma muna) }
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/lmr_helpers.php';

require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch ng IT LMR)
perm_require($conn, 'aitlmr.view');

if (empty($_SESSION['user_id'])) {
    lmr_json(['success' => false, 'message' => 'Your session has expired. Please log in again.'], 401);
}

$id = (int) ($_GET['request_id'] ?? 0);
if ($id <= 0) {
    lmr_json(['success' => false, 'message' => 'Invalid request.'], 422);
}

$when = static fn($v) => $v ? date('M d, Y h:i A', strtotime($v)) : '';
lmr_stock_table($conn);

// Gumawa ng request
$st = $conn->prepare('SELECT u.fullname FROM request_tb r LEFT JOIN user_tb u ON u.user_id = r.created_by WHERE r.request_id = ?');
$st->bind_param('i', $id);
$st->execute();
$req = $st->get_result()->fetch_assoc();
if (!$req) {
    lmr_json(['success' => false, 'message' => 'This request was not found. It may have been deleted.'], 404);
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

// ---------------------------------------------------------------------------
//  ISSUANCE (Assets > Issue): naka-link, at mga puwedeng i-link
// ---------------------------------------------------------------------------
$lmr = lmr_rows($conn, [$id])[0] ?? null;
$trnRow = static fn($t) => [
    'id'   => (int) $t['transaction_id'],
    'action'   => (string) ($t['action'] ?? 'issued'),
    'returned' => !empty($t['date_returned']) && strpos((string) $t['date_returned'], '0000') !== 0
                  ? date('M d, Y', strtotime((string) $t['date_returned'])) : '',
    'date' => $t['action_date'] ? date('M d, Y', strtotime($t['action_date'])) : '',
    'qty'  => (int) $t['quantity'],
    // Pangalan + brand + model, walang ulit (hal. "Cmos Battery" lang kapag pareho)
    'item' => implode(' ', array_unique(array_filter(array_map('trim', [(string) $t['name'], (string) $t['brand'], (string) $t['model']]),
                  static fn($v) => $v !== '' && strtoupper($v) !== 'N/A'))),
    'code' => (string) $t['item_code'],
];
$issuances = [];
$st = $conn->prepare('SELECT t.transaction_id, t.action, t.action_date, t.date_returned, t.quantity, i.name, i.brand, i.model, i.item_code
                      FROM request_issue_tb ri JOIN transaction_tb t ON t.transaction_id = ri.transaction_id
                      LEFT JOIN item_tb i ON i.item_id = t.item_id
                      WHERE ri.request_id = ? ORDER BY t.action_date');
$st->bind_param('i', $id);
$st->execute();
foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $t) {
    $issuances[] = $trnRow($t);
}

$candidates = [];
if ($lmr && (int) $lmr['user_id'] > 0) {
    $uid = (int) $lmr['user_id'];
    $st = $conn->prepare("SELECT t.transaction_id, t.action_date, t.quantity, i.name, i.brand, i.model, i.item_code, i.description
                          FROM transaction_tb t LEFT JOIN item_tb i ON i.item_id = t.item_id
                          LEFT JOIN request_issue_tb ri ON ri.transaction_id = t.transaction_id
                          WHERE t.user_id = ? AND t.action = 'issued' AND ri.id IS NULL
                          ORDER BY t.action_date DESC LIMIT 200");
    $st->bind_param('i', $uid);
    $st->execute();
    $name    = mb_strtolower(trim(lmr_utf8((string) $lmr['item'])));
    $desc    = mb_strtolower(lmr_desc_norm($lmr['description']));
    $created = (string) $lmr['date_created'];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $t) {
        $tName = mb_strtolower(trim(lmr_utf8((string) $t['name'])));
        $match = 0;
        if ($tName !== '' && $tName === $name) {
            $match = mb_strtolower(lmr_desc_norm($t['description'])) === $desc ? 3 : 2;
        } elseif ($tName !== '' && $name !== '' && (str_contains($name, $tName) || str_contains($tName, $name))) {
            $match = 1;
        }
        $after = substr((string) $t['action_date'], 0, 10) >= $created;
        $c = $trnRow($t) + ['match' => $match, 'after' => $after];
        $c['score'] = $match * 10 + ($after ? 5 : 0);
        // Layo (araw) mula sa petsa ng LMR: mas malapit = mas malamang
        $c['gap'] = abs((int) ((strtotime((string) $t['action_date']) - strtotime($created)) / 86400));
        $candidates[] = $c;
    }
    // Pinakatugma, tapos pinakamalapit sa petsa ng LMR
    usort($candidates, static fn($a, $b) => [$b['score'], $a['gap']] <=> [$a['score'], $b['gap']]);
    $candidates = array_slice($candidates, 0, 15);
    foreach ($candidates as $i => &$c) {
        $c['suggested'] = $i === 0 && $c['match'] >= 2 && $c['after'];
        unset($c['score'], $c['gap']);
    }
    unset($c);
}

lmr_json(lmr_utf8([
    'success'         => true,
    'issuances'       => $issuances,
    'candidates'      => $candidates,
    'created_by'      => (string) ($req['fullname'] ?? ''),
    'history'         => $history,
    'recommendations' => $recs,
]));
