<?php
/*
 * ============================================================================
 *  GET MESSAGES (ADMIN, AJAX) - isang page ng conversation
 * ============================================================================
 *  ANO ITO : Previous / Newer messages at pag-click ng reply quote sa admin
 *            View Ticket pop-up (kapareho ng user portal).
 *  GAMIT   : fetch('?ajax=get_messages&ticket_id=5&before=120')  (after= / around= / wala)
 *  DATA    : tv_message_page()
 *  OUTPUT  : JSON { success, messages, has_before, has_after }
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
$mode = 'latest';
$id   = 0;
foreach (['before', 'after', 'around'] as $m) {
    if (!empty($_GET[$m])) { $mode = $m; $id = (int) $_GET[$m]; break; }
}
tv_json(['success' => true] + tv_message_page($conn, $ticket_id, $me, $mode, $id, (int) ($_GET['limit'] ?? 30)));
