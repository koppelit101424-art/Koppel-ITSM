<?php
/*
 * ============================================================================
 *  EXPORT TICKETS (CSV)
 * ============================================================================
 *  ANO ITO : CSV ng mga ticket na nakikita sa table (ayon sa filter / search),
 *            kasama ang "Action Taken" (lahat ng activity log ng ticket).
 *            Pumapalit sa lumang export sa browser na kasalukuyang page lang
 *            ang nakukuha at nagta-query ng log bawat row.
 *  GAMIT   : POST ?ajax=export_tickets   JSON { ids: [1,2,3] }
 *            (assets/js/admin_tickets.js)
 *  DATA    : ticket_tb, user_tb, ticket_logs (iisang query bawat isa)
 *            Kapag "View assigned" lang ang permission: sariling tickets lang.
 *  OUTPUT  : text/csv (UTF-8 na may BOM para sa Excel)
 * ============================================================================
 */
include __DIR__ . '/../../../includes/auth.php';
include __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/../../../shared/helpers/permissions.php';
require_once __DIR__ . '/../../../shared/helpers/ticket_flow.php';

$canAll = perm_allowed($conn, 'atickets.view_all', true);
if (!$canAll && !perm_allowed($conn, 'atickets.view_assigned', true)) {
    http_response_code(403);
    exit('Forbidden');
}

$data = json_decode(file_get_contents('php://input'), true) ?: [];
$ids  = array_values(array_unique(array_filter(array_map('intval', (array) ($data['ids'] ?? [])))));
$ids  = array_slice($ids, 0, 20000);
$me   = (int) $_SESSION['user_id'];

$tickets = [];
$logs    = [];
if ($ids) {
    $in  = implode(',', $ids);                   // puro int
    $own = ' AND ' . tf_visible_sql($conn, 't', $me);   // Triage o sa kanya (ticket_flow.php)
    $res = $conn->query("
        SELECT t.ticket_id, t.ticket_number, t.ticket_category, t.impact, t.priority, t.subject,
               t.subject_details, t.issue, t.status, t.date_created,
               u.fullname AS requester, a.fullname AS assignee
        FROM ticket_tb t
        LEFT JOIN user_tb u ON u.user_id = t.user_id
        LEFT JOIN user_tb a ON a.user_id = t.assigned_to
        WHERE t.ticket_id IN ($in) $own
    ");
    while ($r = $res->fetch_assoc()) $tickets[(int) $r['ticket_id']] = $r;

    $res = $conn->query("
        SELECT l.ticket_id, l.action_type, l.field_name, l.old_value, l.new_value, l.comment, l.created_at, u.fullname
        FROM ticket_logs l LEFT JOIN user_tb u ON u.user_id = l.changed_by
        WHERE l.ticket_id IN ($in)
        ORDER BY l.created_at ASC, l.log_id ASC
    ");
    while ($l = $res->fetch_assoc()) {
        $text = date('M d Y h:i A', strtotime($l['created_at'])) . ' - ';
        if ($l['action_type'] === 'assign') {
            $text .= 'Assigned to ' . $l['fullname'];
        } elseif ($l['action_type'] === 'escalated') {
            $text .= $l['fullname'] . ' escalated ticket';
        } else {
            $text .= $l['fullname'] . ' updated ' . $l['field_name'] . ' from ' . $l['old_value'] . ' to ' . $l['new_value'];
        }
        if (!empty($l['comment'])) $text .= "\nNote: " . $l['comment'];
        $logs[(int) $l['ticket_id']][] = $text;
    }
}

$file = 'IT Weekly Accomplishment Report ' . date('Y-m-d') . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $file . '"');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");
fputcsv($out, ['Ticket #', 'User', 'Category', 'Impact', 'Priority', 'Subject', 'Subject Details', 'Issue',
               'Assigned To', 'Status', 'Date', 'Time', 'Action Taken']);

// Parehong ayos ng table
foreach ($ids as $id) {
    if (!isset($tickets[$id])) continue;
    $t  = $tickets[$id];
    $ts = strtotime((string) $t['date_created']);
    $row = [
        $t['ticket_number'], $t['requester'], ucfirst((string) $t['ticket_category']), ucfirst((string) $t['impact']),
        ucfirst((string) $t['priority']), $t['subject'], trim((string) $t['subject_details']), $t['issue'],
        $t['assignee'] ?: 'Unassigned', ucwords((string) $t['status']),
        $ts ? date('m-d-Y', $ts) : '', $ts ? date('h:i A', $ts) : '',
        implode("\n", $logs[$id] ?? []),
    ];
    // Iwas formula injection sa Excel (=, +, -, @ sa simula)
    $row = array_map(fn($v) => preg_match('/^[=+\-@]/', (string) $v) ? "'" . $v : (string) $v, $row);
    fputcsv($out, $row);
}
fclose($out);
exit;
