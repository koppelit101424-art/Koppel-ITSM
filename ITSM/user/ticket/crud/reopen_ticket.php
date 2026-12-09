<?php
/*
 * ============================================================================
 *  REOPEN TICKET (AJAX) - "Request to reopen" ng customer
 * ============================================================================
 *  ANO ITO : Humihiling ang may-ari na buksan ulit ang resolved / closed na
 *            ticket. Kailangan ng reason (para hindi magamit na pang-skip ng
 *            pila). Ang IT Support ang magre-Reopen o magde-Decline, may reason din.
 *  GAMIT   : POST ?ajax=reopen_ticket   JSON { ticket_id, reason }
 *            (assets/js/ticket_view.js)
 *  DATA    : shared/helpers/ticket_flow.php -> tf_reopen_request()
 *  OUTPUT  : JSON { success, message }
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
$uid       = (int) $_SESSION['user_id'];

if (!tv_own_ticket($conn, $ticket_id, $uid)) {
    tv_json(['success' => false, 'message' => 'Ticket not found.'], 404);
}

$err = tf_reopen_request($conn, $ticket_id, $uid, (string) ($data['reason'] ?? ''));
if ($err !== '') {
    tv_json(['success' => false, 'message' => $err], 422);
}

tv_json(['success' => true, 'message' => 'Request sent. IT Support will review it and reply.']);
