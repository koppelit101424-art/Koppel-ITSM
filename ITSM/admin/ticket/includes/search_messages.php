<?php
/*
 * ============================================================================
 *  SEARCH MESSAGES (ADMIN, AJAX) - search sa conversation ng ticket
 * ============================================================================
 *  ANO ITO : Kapareho ng user portal: hinahanap ang text at pangalan ng file sa
 *            LAHAT ng mensahe ng ticket.
 *  GAMIT   : fetch('?ajax=search_messages&ticket_id=5&q=printer')
 *  DATA    : atv_ticket() (access), tv_search_messages()
 *  OUTPUT  : JSON { success, messages: [...] }
 * ============================================================================
 */
include __DIR__ . '/../../../includes/auth.php';
include __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/admin_ticket_helpers.php';

$me        = (int) $_SESSION['user_id'];
$ticket_id = (int) ($_GET['ticket_id'] ?? 0);
session_write_close();
if (!atv_ticket($conn, $ticket_id, $me)) {
    tv_json(['success' => false, 'message' => 'Ticket not found.'], 404);
}
tv_json(['success' => true, 'messages' => tv_search_messages($conn, $ticket_id, $me, (string) ($_GET['q'] ?? ''))]);
