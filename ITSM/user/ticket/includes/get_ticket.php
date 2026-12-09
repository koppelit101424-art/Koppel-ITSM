<?php
/*
 * ============================================================================
 *  GET TICKET (AJAX) - laman ng View Ticket pop-up
 * ============================================================================
 *  ANO ITO : Lahat ng kailangan ng pop-up sa iisang sagot: detalye,
 *            attachments, PINAKABAGONG page ng conversation (30; ang mas
 *            luma ay sa ?ajax=get_messages) at activity log.
 *            Sariling ticket lang (iba -> 404).
 *  GAMIT   : fetch('?ajax=get_ticket&ticket_id=5')   (assets/js/ticket_view.js)
 *  DATA    : ticket_view_helpers.php (ticket_tb, ticket_messages, ticket_logs, ...)
 *  OUTPUT  : JSON { success, ticket, attachments, messages, has_before,
 *                   msg_total, logs, cursor: { msg, log }, can_chat, me,
 *                   realtime: { url } }   (url ng realtime hub para sa EventSource)
 * ============================================================================
 */
include_once __DIR__ . '/../../includes/auth.php';
include_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../../shared/helpers/permissions.php';
require_once __DIR__ . '/ticket_view_helpers.php';

perm_require($conn, 'tickets.view_own');

$user_id   = (int) $_SESSION['user_id'];
$ticket_id = (int) ($_GET['ticket_id'] ?? 0);
tf_sweep($conn, $ticket_id);   // 10 minutong walang sagot ang customer -> waiting for customer (fallback ng cron)

$t = tv_own_ticket($conn, $ticket_id, $user_id);
if (!$t) {
    tv_json(['success' => false, 'message' => 'Ticket not found.'], 404);
}

// May access at nakita na ng user ang ticket: basa na (listahan at bell)
require_once __DIR__ . '/../../../shared/helpers/ticket_notify.php';
tn_mark_seen($conn, $user_id, $ticket_id);

$page  = tv_message_page($conn, $ticket_id, $user_id, 'latest');
$total = tv_message_total($conn, $ticket_id);
$logs  = tv_logs($conn, $ticket_id);

tv_json([
    'success'     => true,
    'ticket'      => tv_ticket_summary($t),
    'attachments' => tv_attachments($conn, $ticket_id),
    'messages'    => $page['messages'],
    'has_before'  => $page['has_before'],
    'pins'        => tv_pins($conn, $ticket_id, $user_id),
    'msg_total'   => $total['count'],
    'logs'        => $logs,
    'cursor'      => [
        'msg' => $total['max_id'],
        'log' => $logs ? end($logs)['id'] : 0,
    ],
    'can_chat'    => perm_allowed($conn, 'tickets.chat'),
    'me'          => $user_id,
    'realtime'    => tv_realtime($ticket_id, $user_id),
]);
