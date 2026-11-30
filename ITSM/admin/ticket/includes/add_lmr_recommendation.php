<?php
/*
 * ============================================================================
 *  ADD LMR RECOMMENDATION (AJAX)
 * ============================================================================
 *  ANO ITO : Nagdadagdag ng recommendation sa isang IT LMR mula sa comment
 *            box (parang Facebook) sa kanan ng Details pop-up ng
 *            ticket/requests.php. Walang reload; ibinabalik ang bagong
 *            listahan para mapalitan agad.
 *
 *  GAMIT   : POST ?ajax=add_lmr_recommendation
 *              request_id     = 123
 *              recommendation = "Use the spare unit in Sucat"
 *
 *  DATA    : request_recommendations (request_id, recommendation, recommended_by)
 *
 *  OUTPUT  : JSON { success, message, recommendations: [{ when, by, text }] }
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/lmr_helpers.php';

require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch ng IT LMR)
perm_require($conn, 'aitlmr.recommend');

if (empty($_SESSION['user_id'])) {
    lmr_json(['success' => false, 'message' => 'Your session has expired. Please log in again.'], 401);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    lmr_json(['success' => false, 'message' => 'Invalid request.'], 405);
}

$me   = (int) $_SESSION['user_id'];
$id   = (int) ($_POST['request_id'] ?? 0);
$text = trim((string) ($_POST['recommendation'] ?? ''));

if ($text === '') {
    lmr_json(['success' => false, 'message' => 'Please write a recommendation.'], 422);
}
if (mb_strlen($text) > 2000) {
    lmr_json(['success' => false, 'message' => 'The recommendation is too long (2000 characters max).'], 422);
}

$st = $conn->prepare('SELECT lmr_no FROM request_tb WHERE request_id = ?');
$st->bind_param('i', $id);
$st->execute();
$lmr = $st->get_result()->fetch_assoc();
if (!$lmr) {
    lmr_json(['success' => false, 'message' => 'This request was not found. It may have been deleted.'], 404);
}

$st = $conn->prepare('INSERT INTO request_recommendations (request_id, recommendation, recommended_by) VALUES (?, ?, ?)');
$st->bind_param('isi', $id, $text, $me);
if (!$st->execute()) {
    lmr_json(['success' => false, 'message' => 'Could not save the recommendation. Please try again.'], 500);
}
if (function_exists('log_activity')) {
    log_activity('create', 'it_lmr', 'added a recommendation to IT LMR ' . $lmr['lmr_no'], ['request_id' => $id]);
}

// Bagong listahan (pinakabago muna)
$when = static fn($v) => $v ? date('M d, Y h:i A', strtotime($v)) : '';
$recs = [];
$st = $conn->prepare('SELECT r.recommendation, r.created_at, u.fullname
                      FROM request_recommendations r LEFT JOIN user_tb u ON u.user_id = r.recommended_by
                      WHERE r.request_id = ? ORDER BY r.created_at DESC');
$st->bind_param('i', $id);
$st->execute();
foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    $recs[] = ['when' => $when($r['created_at']), 'by' => (string) ($r['fullname'] ?? ''), 'text' => (string) $r['recommendation']];
}

lmr_json(lmr_utf8(['success' => true, 'message' => 'Recommendation posted.', 'recommendations' => $recs]));
