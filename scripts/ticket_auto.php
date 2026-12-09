<?php
/*
 * ============================================================================
 *  TICKET AUTO (cron, kada minuto)
 * ============================================================================
 *  ANO ITO : Mga automatic na status ng ticket na nakadepende sa oras:
 *              sumagot ang IT Support at walang sagot ang customer nang
 *              10 minuto -> "waiting for customer"
 *            (shared/helpers/ticket_flow.php: tf_sweep). Ligtas kahit sabay
 *            ang cron ng Production 1 at 2 o ang pagbukas ng page: kondisyonal
 *            na UPDATE, kaya isang beses lang napapalitan.
 *  GAMIT   : scripts/ticket_auto.sh run | install-cron | dry-run
 *            (o direkta: php scripts/ticket_auto.php [--dry-run])
 *  DATA    : ITSM/includes/db.php, ticket_tb, ticket_messages, ticket_logs
 *  OUTPUT  : Isang linya bawat napalitang ticket. Exit 0 kapag ok, 1 kapag
 *            walang DB.
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Manila');

$ROOT = dirname(__DIR__);
require $ROOT . '/ITSM/includes/db.php';
if (!isset($conn) || !($conn instanceof mysqli) || $conn->connect_errno) { fwrite(STDERR, "No database connection.\n"); exit(1); }
mysqli_report(MYSQLI_REPORT_OFF);
require_once $ROOT . '/ITSM/shared/helpers/ticket_view.php';   // tv_notify + ticket_flow.php

$say = static function (string $m): void { echo '[' . date('Y-m-d H:i:s') . '] ' . $m . "\n"; };

if (in_array('--dry-run', $argv, true)) {
    $c = tf_wait_candidates($conn);
    $say(count($c) . ' ticket(s) would change to waiting for customer' . ($c ? ': ' . implode(', ', array_column($c, 'ticket_id')) : '') . '.');
    exit(0);
}

foreach (tf_sweep($conn, 0, true) as $id) $say("Ticket $id -> waiting for customer (no reply for " . TF_WAIT_MIN . ' minutes).');
exit(0);
