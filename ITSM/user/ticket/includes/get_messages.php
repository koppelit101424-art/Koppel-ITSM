<?php
/*
 * ============================================================================
 *  GET MESSAGES (AJAX) - isang page ng conversation
 * ============================================================================
 *  ANO ITO : Para sa "Previous messages" / "Newer messages" at sa pag-click
 *            ng reply quote ng View Ticket pop-up. Hindi nilo-load ang buong
 *            chat nang sabay (Messenger style). Sariling ticket lang.
 *  GAMIT   : fetch('?ajax=get_messages&ticket_id=5&before=120')   // mas luma
 *            fetch('?ajax=get_messages&ticket_id=5&after=150')    // mas bago
 *            fetch('?ajax=get_messages&ticket_id=5&around=88')    // nasa gitna ang 88
 *            fetch('?ajax=get_messages&ticket_id=5')              // pinakabago
 *            (assets/js/ticket_view.js)
 *  DATA    : ticket_view_helpers.php -> tv_message_page()
 *  OUTPUT  : JSON { success, messages: [...pataas], has_before, has_after }
 * ============================================================================
 */
include_once __DIR__ . '/../../includes/auth.php';
include_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../../shared/helpers/permissions.php';
require_once __DIR__ . '/ticket_view_helpers.php';

perm_require($conn, 'tickets.view_own');

$user_id   = (int) $_SESSION['user_id'];
$ticket_id = (int) ($_GET['ticket_id'] ?? 0);

if (!tv_own_ticket($conn, $ticket_id, $user_id)) {
    tv_json(['success' => false, 'message' => 'Ticket not found.'], 404);
}

$mode = 'latest';
$id   = 0;
foreach (['before', 'after', 'around'] as $m) {
    if (!empty($_GET[$m])) { $mode = $m; $id = (int) $_GET[$m]; break; }
}

$page = tv_message_page($conn, $ticket_id, $user_id, $mode, $id, (int) ($_GET['limit'] ?? 30));
tv_json(['success' => true] + $page);
