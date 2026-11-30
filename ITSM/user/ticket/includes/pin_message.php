<?php
/*
 * ============================================================================
 *  PIN MESSAGE (AJAX) - pin / unpin ng mensahe sa sariling ticket
 * ============================================================================
 *  ANO ITO : Pin o unpin ng isang mensahe (parang Messenger / Discord).
 *            Sariling ticket lang, at hindi kapag closed / canceled na.
 *            Pagkatapos: realtime signal para makita agad ng IT.
 *  GAMIT   : POST ?ajax=pin_message  JSON { ticket_id, message_id, pin: 1 | 0 }
 *  DATA    : ticket_messages.pinned_at / pinned_by (tv_set_pin)
 *  OUTPUT  : JSON { success, pins: [...], notice: {...} | null }  (notice = "X pinned a message")
 * ============================================================================
 */
include_once __DIR__ . '/../../includes/auth.php';
include_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../../shared/helpers/permissions.php';
require_once __DIR__ . '/ticket_view_helpers.php';

perm_require($conn, 'tickets.chat');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') tv_json(['success' => false, 'message' => 'Invalid request.'], 405);

$data      = json_decode(file_get_contents('php://input'), true) ?: $_POST;
$user_id   = (int) $_SESSION['user_id'];
$ticket_id = (int) ($data['ticket_id'] ?? 0);
$t = tv_own_ticket($conn, $ticket_id, $user_id);
if (!$t) tv_json(['success' => false, 'message' => 'Ticket not found.'], 404);
if (in_array(strtolower((string) $t['status']), ['closed', 'canceled'], true)) {
    tv_json(['success' => false, 'message' => 'This ticket is already ' . strtolower($t['status']) . '.'], 409);
}
if ($err = tv_set_pin($conn, $ticket_id, (int) ($data['message_id'] ?? 0), $user_id, !empty($data['pin']), 'user', $notice_id)) {
    tv_json(['success' => false, 'message' => $err], 422);
}
tv_notify($ticket_id, 'pin', $conn);
$notice = $notice_id ? tv_fetch_messages($conn, $ticket_id, $user_id, 'm.message_id = ?', $notice_id, 'ASC', 1) : [];
tv_json(['success' => true, 'pins' => tv_pins($conn, $ticket_id, $user_id), 'notice' => $notice[0] ?? null]);
