<?php
/*
 * ============================================================================
 *  TICKET ROW (ADMIN, AJAX) - isang row ng listahan
 * ============================================================================
 *  ANO ITO : Kapag may signal ang realtime hub na nagbago o nadagdag ang isang
 *            ticket, kinukuha ng listahan ang bagong itsura ng row na iyon
 *            (parehong template ng unang load: ticket_list_row.php).
 *  GAMIT   : fetch('?ajax=ticket_row&id=5')             // isang ticket
 *            fetch('?ajax=ticket_row&since=1764100000')  // lahat ng nagbago mula noon
 *            (assets/js/admin_tickets.js; ang "since" ay para pagbalik sa tab)
 *  DATA    : ticket_tb + user_tb (tl_select_sql); ticket_logs para sa "since"
 *  OUTPUT  : JSON { success, html }                 (isang ticket; '' kapag walang access)
 *            JSON { success, rows: [{id, html}], now } (since)
 * ============================================================================
 */
include __DIR__ . '/../../../includes/auth.php';
include __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/../../../shared/helpers/permissions.php';
require_once __DIR__ . '/ticket_list_row.php';
require_once __DIR__ . '/../../../shared/helpers/ticket_flow.php';

header('Content-Type: application/json; charset=utf-8');
$me = (int) $_SESSION['user_id'];
session_write_close();

$canAll = perm_allowed($conn, 'atickets.view_all', true);
if (!$canAll && !perm_allowed($conn, 'atickets.view_assigned', true)) {
    http_response_code(403);
    echo json_encode(['success' => false]);
    exit;
}

$ctx = [
    'canReassign' => perm_allowed($conn, 'atickets.reassign', true),
    'canUpdate'   => perm_allowed($conn, 'atickets.update', true),
    'conn'        => $conn,                                   // SLA state ng open ticket (tl_sla_state)
    'me'          => $me,                                     // NEW / UPDATED ng user na ito
];
$visible = fn($t) => $t && tf_can_see($conn, $t['assigned_to'], $me);   // Triage o sa kanya (ticket_flow.php)

// Lahat ng nagbago mula sa "since" (bagong ticket o may bagong log)
if (isset($_GET['since'])) {
    // Sa SQL ang paghahambing (FROM_UNIXTIME) para pareho ang timezone ng nakaimbak na petsa
    $since = max(0, (int) $_GET['since'] - 5);
    $st = $conn->prepare('SELECT ticket_id FROM ticket_logs WHERE created_at >= FROM_UNIXTIME(?)
                          UNION SELECT ticket_id FROM ticket_messages WHERE created_at >= FROM_UNIXTIME(?)
                          UNION SELECT ticket_id FROM ticket_tb WHERE date_created >= FROM_UNIXTIME(?) LIMIT 500');
    $st->bind_param('iii', $since, $since, $since);
    $st->execute();
    $ids = array_map('intval', array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), 'ticket_id'));
    $st->close();
    $rows = [];
    if ($ids) {
        $res = $conn->query(tl_select_sql() . ' WHERE t.ticket_id IN (' . implode(',', $ids) . ')');
        while ($t = $res->fetch_assoc()) {
            $rows[] = ['id' => (int) $t['ticket_id'], 'html' => $visible($t) ? tl_row_html($t, $ctx) : ''];
        }
    }
    echo json_encode(['success' => true, 'rows' => $rows, 'now' => time()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$id = (int) ($_GET['id'] ?? 0);
$st = $conn->prepare(tl_select_sql() . ' WHERE t.ticket_id = ?');
$st->bind_param('i', $id);
$st->execute();
$t = $st->get_result()->fetch_assoc();
$st->close();

echo json_encode(['success' => true, 'html' => $visible($t) ? tl_row_html($t, $ctx) : ''], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
