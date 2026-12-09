<?php
/*
 * ============================================================================
 *  CONFIRM TICKET (AJAX) - "Resolved" o "Not resolved" ng customer
 * ============================================================================
 *  ANO ITO : Sagot ng may-ari ng ticket kung naayos na ang problema (2 button
 *            sa View Ticket pop-up, laging nakalabas habang aktibo ang ticket).
 *              Resolved     -> puwede nang i-Resolve ni support
 *              Not resolved -> Close lang ang puwede
 *            Puwedeng palitan ang sagot hangga't aktibo ang ticket.
 *  GAMIT   : POST ?ajax=confirm_ticket   JSON { ticket_id, answer: 'resolved' | 'not resolved' }
 *            (assets/js/ticket_view.js)
 *  DATA    : shared/helpers/ticket_flow.php -> tf_confirm()
 *  OUTPUT  : JSON { success, message, confirm }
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
$answer    = strtolower(trim((string) ($data['answer'] ?? '')));
$uid       = (int) $_SESSION['user_id'];

if (!tv_own_ticket($conn, $ticket_id, $uid)) {
    tv_json(['success' => false, 'message' => 'Ticket not found.'], 404);
}

$err = tf_confirm($conn, $ticket_id, $uid, $answer);
if ($err !== '') {
    tv_json(['success' => false, 'message' => $err], 422);
}

tv_json([
    'success' => true,
    'message' => $answer === 'resolved' ? 'Thanks! IT Support will now finish your ticket.' : 'Thanks for letting us know. IT Support will follow up.',
    'confirm' => $answer,
]);
