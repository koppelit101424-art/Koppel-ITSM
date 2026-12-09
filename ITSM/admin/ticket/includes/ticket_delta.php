<?php
/*
 * ============================================================================
 *  TICKET DELTA (ADMIN, AJAX) - mga bago mula sa cursor
 * ============================================================================
 *  ANO ITO : Tinatawag ng admin View Ticket pop-up kapag may signal mula sa
 *            realtime hub, at tuwing kumokonekta ulit (para walang ma-miss).
 *  GAMIT   : fetch('?ajax=ticket_delta&ticket_id=5&msg=120&log=300')
 *  DATA    : tv_delta(... staff = true), atv_summary()
 *  OUTPUT  : JSON { success, messages, logs, cursor, ticket, realtime }
 * ============================================================================
 */
include __DIR__ . '/../../../includes/auth.php';
include __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/admin_ticket_helpers.php';

$me        = (int) $_SESSION['user_id'];
$ticket_id = (int) ($_GET['ticket_id'] ?? 0);
tf_sweep($conn, $ticket_id);   // 10 minutong walang sagot ang customer -> waiting for customer (fallback ng cron)
session_write_close();

$t = atv_ticket($conn, $ticket_id, $me);
if (!$t) {
    tv_json(['success' => false, 'message' => 'Ticket not found or you do not have access to it.'], 404);
}

// May access at nakita na ng staff ang ticket: basa na (listahan at bell)
require_once __DIR__ . '/../../../shared/helpers/ticket_notify.php';
tn_mark_seen($conn, $me, $ticket_id);
$delta = tv_delta($conn, $ticket_id, $me, (int) ($_GET['msg'] ?? 0), (int) ($_GET['log'] ?? 0), true);
tv_json(['success' => true, 'ticket' => atv_summary($conn, $t, $me), 'realtime' => tv_realtime($ticket_id, $me)] + $delta);
