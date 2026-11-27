<?php
/*
 * ============================================================================
 *  RATE TICKET (AJAX) - CSAT ng sariling ticket
 * ============================================================================
 *  ANO ITO : Sine-save ang 1-5 star rating ng user. Pumapalit sa lumang
 *            POST "submit_rating" ng ticket/view.php.
 *            Sariling ticket lang, closed na, at isang beses lang.
 *  GAMIT   : POST ?ajax=rate_ticket   JSON { ticket_id, rating }
 *            (assets/js/ticket_view.js)
 *  DATA    : ticket_tb, ticket_ratings
 *  OUTPUT  : JSON { success, message, rating }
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
$rating    = (int) ($data['rating'] ?? 0);

if ($rating < 1 || $rating > 5) {
    tv_json(['success' => false, 'message' => 'Please choose 1 to 5 stars.'], 422);
}

$t = tv_own_ticket($conn, $ticket_id, (int) $_SESSION['user_id']);
if (!$t) {
    tv_json(['success' => false, 'message' => 'Ticket not found.'], 404);
}
if (strtolower((string) $t['status']) !== 'closed') {
    tv_json(['success' => false, 'message' => 'You can rate a ticket once it is closed.'], 409);
}
if (!empty($t['rating'])) {
    tv_json(['success' => false, 'message' => 'You already rated this ticket.'], 409);
}

$st = $conn->prepare('INSERT INTO ticket_ratings (ticket_id, rating) VALUES (?, ?)');
$st->bind_param('ii', $ticket_id, $rating);
if (!$st->execute()) {
    tv_json(['success' => false, 'message' => 'Could not save your rating. Please try again.'], 500);
}

tv_notify($ticket_id, 'ticket', $conn);
tv_json(['success' => true, 'message' => 'Thank you for your feedback!', 'rating' => $rating]);
