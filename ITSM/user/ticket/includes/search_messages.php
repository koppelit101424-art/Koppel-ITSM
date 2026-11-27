<?php
/*
 * ============================================================================
 *  SEARCH MESSAGES (AJAX) - search sa conversation ng sariling ticket
 * ============================================================================
 *  ANO ITO : Hinahanap ang text (at pangalan ng file) sa LAHAT ng mensahe ng
 *            ticket, hindi lang sa nakikita sa screen. Sariling ticket lang.
 *  GAMIT   : fetch('?ajax=search_messages&ticket_id=5&q=printer')  (ticket_chat.js)
 *  DATA    : tv_search_messages()  (minimum 2 letra; hanggang 50, pinakabago muna)
 *  OUTPUT  : JSON { success, messages: [...] }
 * ============================================================================
 */
include_once __DIR__ . '/../../includes/auth.php';
include_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../../shared/helpers/permissions.php';
require_once __DIR__ . '/ticket_view_helpers.php';

perm_require($conn, 'tickets.view_own');
session_write_close();

$user_id   = (int) $_SESSION['user_id'];
$ticket_id = (int) ($_GET['ticket_id'] ?? 0);
if (!tv_own_ticket($conn, $ticket_id, $user_id)) {
    tv_json(['success' => false, 'message' => 'Ticket not found.'], 404);
}
tv_json(['success' => true, 'messages' => tv_search_messages($conn, $ticket_id, $user_id, (string) ($_GET['q'] ?? ''))]);
