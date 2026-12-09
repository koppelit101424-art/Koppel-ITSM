<?php
/*
 * ============================================================================
 *  RATE TICKET (AJAX) - CSAT ng sariling ticket
 * ============================================================================
 *  ANO ITO : Sagot sa tanong na "How was your experience?" sa usapan
 *            (ticket_messages.kind = 'rate'). Tuwing resolved / closed ay may
 *            bagong tanong (shared/helpers/ticket_flow.php), kaya puwedeng
 *            ilang rating ang isang ticket; isang sagot bawat tanong.
 *            Sariling ticket lang.
 *  GAMIT   : POST ?ajax=rate_ticket   JSON { ticket_id, prompt_id, rating, comment }
 *            (assets/js/ticket_view.js -> ticket_chat.js rate card)
 *  DATA    : ticket_csat_tb (bago), ticket_ratings (pinakabago bawat ticket)
 *  OUTPUT  : JSON { success, message, rate: {rating, comment, when, agent} }
 * ============================================================================
 */
include_once __DIR__ . '/../../includes/auth.php';
include_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../../shared/helpers/permissions.php';
require_once __DIR__ . '/../includes/ticket_view_helpers.php';

perm_require($conn, 'tickets.view_own');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    tv_json(['success' => false, 'message' => 'Invalid request.'], 405);
}

$data      = json_decode(file_get_contents('php://input'), true) ?: $_POST;
$ticket_id = (int) ($data['ticket_id'] ?? 0);
$prompt_id = (int) ($data['prompt_id'] ?? 0);
$rating    = (int) ($data['rating'] ?? 0);
$comment   = trim((string) ($data['comment'] ?? ''));
$uid       = (int) $_SESSION['user_id'];

$t = tv_own_ticket($conn, $ticket_id, $uid);
if (!$t) {
    tv_json(['success' => false, 'message' => 'Ticket not found.'], 404);
}

$err = tf_rate($conn, $ticket_id, $prompt_id, $uid, $rating, $comment);
if ($err !== '') {
    tv_json(['success' => false, 'message' => $err], 422);
}

$rate = tf_ratings_for($conn, [$prompt_id], $uid)[$prompt_id] ?? null;
tv_notify($ticket_id, 'ticket', $conn);
tv_json(['success' => true, 'message' => 'Thank you for your feedback!', 'rate' => $rate]);
