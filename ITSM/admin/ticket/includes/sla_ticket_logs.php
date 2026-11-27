<?php
/*
 * ============================================================================
 *  SLA TICKET LOGS (AJAX)
 * ============================================================================
 *  ANO ITO : Listahan ng ticket ng isang IT staff (Met o Failed SLA) para sa
 *            detalye pop-up ng SLA page, kasama ang status timeline.
 *            Iisang computation sa SLA page (sla_engine.php), kaya tugma ang bilang.
 *  GAMIT   : GET ?ajax=sla_ticket_logs&admin=<user_id>&type=met|not_met&start=YYYY-MM-DD&end=YYYY-MM-DD
 *  DATA    : sla_engine.php -> sla_tickets(..., withLogs = true)
 *  OUTPUT  : JSON { success, tickets: [{id, number, priority, subject, details, issue,
 *                   created, response_min, resolution_min, target_*, *_met, met,
 *                   rating, logs: [{from, to, when, minutes}] }] }
 * ============================================================================
 */
include __DIR__ . '/../../../includes/auth.php';
include __DIR__ . '/../../../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module)
require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
perm_require($conn, 'sla.view', true);
require_once __DIR__ . '/sla_engine.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$okDate = function ($d) { $x = DateTime::createFromFormat('!Y-m-d', (string) $d); return $x && $x->format('Y-m-d') === $d ? $d : null; };
$start  = $okDate($_GET['start'] ?? '') ?? date('Y-m-01');
$end    = $okDate($_GET['end'] ?? '') ?? date('Y-m-d');
$admin  = (int) ($_GET['admin'] ?? 0);
$type   = in_array($_GET['type'] ?? '', ['met', 'not_met'], true) ? $_GET['type'] : 'all';

$rows = sla_tickets($conn, $start, $end, $admin, true);
if ($type !== 'all') $rows = array_values(array_filter($rows, fn($r) => $type === 'met' ? $r['met'] : !$r['met']));

// Lumang pangalan na Latin-1 (hal. "ñ")
$utf = fn($v) => mb_check_encoding((string) $v, 'UTF-8') ? (string) $v : mb_convert_encoding((string) $v, 'UTF-8', 'ISO-8859-1');
foreach ($rows as &$r) foreach (['subject', 'details', 'issue', 'admin'] as $k) $r[$k] = $utf($r[$k]);
unset($r);

echo json_encode(['success' => true, 'tickets' => $rows], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
