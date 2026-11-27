<?php
/*
 * ============================================================================
 *  GET TICKET (ADMIN, AJAX) - laman ng View Ticket pop-up
 * ============================================================================
 *  ANO ITO : Detalye (kasama ang permissions, workflow at SLA), attachments,
 *            pinakabagong page ng conversation at buong activity log
 *            (kasama ang internal notes) ng isang ticket.
 *  GAMIT   : fetch('?ajax=get_ticket&ticket_id=5')   (assets/js/admin_ticket_view.js)
 *  DATA    : admin_ticket_helpers.php (atv_*), shared/helpers/ticket_view.php (tv_*)
 *  OUTPUT  : JSON { success, ticket, attachments, messages, has_before, msg_total,
 *                   logs, cursor: {msg, log}, me, realtime: {url} }
 * ============================================================================
 */
include __DIR__ . '/../../../includes/auth.php';
include __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/admin_ticket_helpers.php';

$me        = (int) $_SESSION['user_id'];
$ticket_id = (int) ($_GET['ticket_id'] ?? 0);
session_write_close();

$t = atv_ticket($conn, $ticket_id, $me);
if (!$t) {
    // Nakita na ng staff ang ticket: basa na (NEW / UPDATED sa listahan at sa bell)
require_once __DIR__ . '/../../../shared/helpers/ticket_notify.php';
tn_mark_seen($conn, $me, $ticket_id);

tv_json(['success' => false, 'message' => 'Ticket not found or you do not have access to it.'], 404);
}

$page  = tv_message_page($conn, $ticket_id, $me, 'latest');
$total = tv_message_total($conn, $ticket_id);
$logs  = tv_logs($conn, $ticket_id, 0, true);

tv_json([
    'success'     => true,
    'ticket'      => atv_summary($conn, $t, $me),
    'attachments' => tv_attachments($conn, $ticket_id),
    'messages'    => $page['messages'],
    'has_before'  => $page['has_before'],
    'pins'        => tv_pins($conn, $ticket_id, $me),
    'msg_total'   => $total['count'],
    'logs'        => $logs,
    'cursor'      => ['msg' => $total['max_id'], 'log' => $logs ? end($logs)['id'] : 0],
    'me'          => $me,
    'realtime'    => tv_realtime($ticket_id, $me),
]);
