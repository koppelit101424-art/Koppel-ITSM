<?php
/*
 * ============================================================================
 *  TICKET DELTA (AJAX) - mga bago sa ticket mula sa cursor
 * ============================================================================
 *  ANO ITO : Tinatawag ng View Ticket pop-up kapag may signal mula sa realtime
 *            hub ("may bago"), at tuwing kumokonekta ulit (para walang ma-miss).
 *            Sariling ticket lang.
 *  GAMIT   : fetch('?ajax=ticket_delta&ticket_id=5&msg=120&log=300')
 *            (assets/js/ticket_chat.js -> TicketLive)
 *  DATA    : shared/helpers/ticket_view.php -> tv_delta(), tv_ticket_summary()
 *  OUTPUT  : JSON { success, messages, logs, cursor: {msg, log}, ticket }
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
tf_sweep($conn, $ticket_id);   // 10 minutong walang sagot ang customer -> waiting for customer (fallback ng cron)

$t = tv_own_ticket($conn, $ticket_id, $user_id);
if (!$t) {
    tv_json(['success' => false, 'message' => 'Ticket not found.'], 404);
}

// May access at nakita na ng user ang ticket: basa na (listahan at bell)
require_once __DIR__ . '/../../../shared/helpers/ticket_notify.php';
tn_mark_seen($conn, $user_id, $ticket_id);

$delta = tv_delta($conn, $ticket_id, $user_id, (int) ($_GET['msg'] ?? 0), (int) ($_GET['log'] ?? 0));
tv_json(['success' => true, 'ticket' => tv_ticket_summary($t), 'realtime' => tv_realtime($ticket_id, $user_id)] + $delta);
