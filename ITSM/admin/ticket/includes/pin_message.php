<?php
/*
 * ============================================================================
 *  PIN MESSAGE (ADMIN, AJAX) - pin / unpin ng mensahe
 * ============================================================================
 *  ANO ITO : Pin o unpin ng mensahe sa admin View Ticket pop-up. Kailangan ang
 *            "Chat / reply" na permission; hindi kapag closed na ang ticket.
 *  GAMIT   : POST ?ajax=pin_message  JSON { ticket_id, message_id, pin: 1 | 0 }
 *  DATA    : tv_set_pin(), tv_pins()
 *  OUTPUT  : JSON { success, pins: [...], notice: {...} | null }  (notice = "X pinned a message")
 * ============================================================================
 */
include __DIR__ . '/../../../includes/auth.php';
include __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/admin_ticket_helpers.php';

perm_require($conn, 'atickets.reply', true);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') tv_json(['success' => false, 'message' => 'Invalid request.'], 405);

$data      = json_decode(file_get_contents('php://input'), true) ?: $_POST;
$me        = (int) $_SESSION['user_id'];
$ticket_id = (int) ($data['ticket_id'] ?? 0);
$t = atv_ticket($conn, $ticket_id, $me);
if (!$t) tv_json(['success' => false, 'message' => 'Ticket not found.'], 404);
if (strtolower((string) $t['status']) === 'closed') tv_json(['success' => false, 'message' => 'This ticket is closed.'], 409);
if ($err = tv_set_pin($conn, $ticket_id, (int) ($data['message_id'] ?? 0), $me, !empty($data['pin']), 'admin', $notice_id)) {
    tv_json(['success' => false, 'message' => $err], 422);
}
tv_notify($ticket_id, 'pin', $conn);
$notice = $notice_id ? tv_fetch_messages($conn, $ticket_id, $me, 'm.message_id = ?', $notice_id, 'ASC', 1) : [];
tv_json(['success' => true, 'pins' => tv_pins($conn, $ticket_id, $me), 'notice' => $notice[0] ?? null]);
