<?php
/*
 * ============================================================================
 *  REASSIGN TICKET (AJAX)
 * ============================================================================
 *  ANO ITO : Palit ng naka-assign na IT staff ng ticket (o Unassigned).
 *              - mula Triage / walang assigned papunta sa tao -> "in progress"
 *                (Assign, Assign to me)
 *              - pasa mula sa isang tao papunta sa iba        -> "escalated"
 *                (kapag aktibo pa ang ticket; hindi ang resolved / canceled)
 *              - Unassigned / ibinalik sa Triage              -> "waiting for support"
 *            (shared/helpers/ticket_flow.php: tf_is_unassigned)
 *            May log at email (pagkatapos sumagot sa browser).
 *  GAMIT   : POST ?page=ticket/includes/reassign_ticket  { ticket_id, admin_id }
 *            (assets/js/admin_tickets.js, admin_ticket_view.js)
 *  DATA    : ticket_tb, user_tb, ticket_logs
 *  OUTPUT  : JSON { success, message, assigned_id, assigned_name, status }
 * ============================================================================
 */
include __DIR__ . '/../../../includes/auth.php';
include __DIR__ . '/../../../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module)
require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
require_once __DIR__ . '/../../../shared/helpers/ticket_view.php';    // tv_notify (realtime)
require_once __DIR__ . '/../../../shared/helpers/ticket_flow.php';    // automatic na status
perm_require($conn, 'atickets.reassign', true);

$ticket_id = $_POST['ticket_id'] ?? null;
$admin_id  = $_POST['admin_id'] ?? null;
$changed_by = $_SESSION['user_id'] ?? 0;


/* =========================================
   EMAIL FUNCTION (DO NOT CHANGE STRUCTURE)
========================================= */
function sendTicketEmail($conn, $ticket_id, $field, $old_value, $new_value, $comment, $type) {

    $stmt = $conn->prepare("
        SELECT 
            t.ticket_number,
            t.subject,
            t.priority,
            t.ticket_category,
            u.fullname,
            u.email
        FROM ticket_tb t
        JOIN user_tb u ON t.user_id = u.user_id
        WHERE t.ticket_id = ?
    ");
    $stmt->bind_param("i", $ticket_id);
    $stmt->execute();
    $ticket = $stmt->get_result()->fetch_assoc();

    if (!$ticket) return;

    // REQUIRED VARIABLES for email file
    $ticket_number   = $ticket['ticket_number'];
    $subject         = $ticket['subject'];
    $priority        = $ticket['priority'];
    $ticket_category = $ticket['ticket_category'];
    $fullname        = $ticket['fullname'];
    $userEmail       = $ticket['email'];

    $email_type      = $type;
    $email_comment   = $comment;

    // ALSO PASS THESE (IMPORTANT FIX)
    $field      = $field;
    $old_value  = $old_value;
    $new_value  = $new_value;

    include __DIR__ . '/../crud/ticket_status_email.php';
}


/* =========================================
   MAIN LOGIC
   OUTPUT: JSON { success, message, assigned_id, assigned_name, status }
========================================= */
header('Content-Type: application/json; charset=utf-8');

$ticket_id = (int) $ticket_id;
$admin_id  = (int) $admin_id;                 // 0 = Unassigned

$st = $conn->prepare('SELECT assigned_to, status FROM ticket_tb WHERE ticket_id = ?');
$st->bind_param('i', $ticket_id);
$st->execute();
$current = $st->get_result()->fetch_assoc();
$st->close();

if (!$current) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Ticket not found.']);
    exit;
}
if (strtolower((string) $current['status']) === 'closed') {
    http_response_code(409);
    echo json_encode(['success' => false, 'message' => 'A closed ticket cannot be reassigned.']);
    exit;
}
/* Triage: kahit sino ay puwedeng mag-claim / mag-assign; may assignee na: siya lang ang makakapasa */
if (!tf_can_see($conn, $current['assigned_to'], (int) $_SESSION['user_id'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'This ticket is assigned to someone else.']);
    exit;
}

$userName = function ($id) use ($conn) {
    $st = $conn->prepare("SELECT fullname FROM user_tb WHERE user_id = ?");
    $st->bind_param('i', $id);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    return $r['fullname'] ?? null;
};

$was_unassigned  = tf_is_unassigned($current['assigned_to']);   // NULL / 0 / 1 (Triage)
$old_assigned_id = (int) $current['assigned_to'];
$old_status      = (string) $current['status'];
$old_name        = $old_assigned_id ? ($userName($old_assigned_id) ?? 'Unassigned') : 'Unassigned';

$old_lc   = strtolower($old_status);
$is_open  = !in_array($old_lc, tf_final_statuses(), true);
$action   = 'update';
if ($admin_id === 0 || $admin_id === TF_TRIAGE_ID) {
    // UNASSIGN / balik sa Triage
    if ($admin_id === TF_TRIAGE_ID) {
        $stmt = $conn->prepare("UPDATE ticket_tb SET assigned_to = ?, status = IF(LOWER(status) IN ('canceled','resolved','closed'), status, 'waiting for support') WHERE ticket_id = ?");
        $stmt->bind_param('ii', $admin_id, $ticket_id);
        $new_status = $is_open ? 'waiting for support' : $old_status;
        $new_name   = 'Triage';
    } else {
        $stmt = $conn->prepare("UPDATE ticket_tb SET assigned_to = NULL, status = IF(LOWER(status) IN ('canceled','resolved','closed'), status, 'waiting for support') WHERE ticket_id = ?");
        $stmt->bind_param('i', $ticket_id);
        $new_status = $is_open ? 'waiting for support' : $old_status;
        $new_name   = 'Unassigned';
    }
} else {
    // Admin lang ang puwedeng i-assign
    $st = $conn->prepare("SELECT fullname FROM user_tb WHERE user_id = ? AND user_type = 'admin'");
    $st->bind_param('i', $admin_id);
    $st->execute();
    $new_name = $st->get_result()->fetch_assoc()['fullname'] ?? null;
    $st->close();
    if ($new_name === null) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'Please choose a valid IT staff.']);
        exit;
    }
    if ($was_unassigned && $is_open) {
        // MULA TRIAGE -> TAO (Assign / Assign to me): in progress
        $stmt = $conn->prepare("UPDATE ticket_tb SET assigned_to = ?, status = 'in progress' WHERE ticket_id = ?");
        $new_status = 'in progress';
    } elseif (!$was_unassigned && $old_assigned_id !== $admin_id && $is_open) {
        // PASA SA IBANG TAO: escalated
        $stmt = $conn->prepare("UPDATE ticket_tb SET assigned_to = ?, status = 'escalated' WHERE ticket_id = ?");
        $new_status = 'escalated';
        $action     = 'escalated';
    } else {
        // Pareho ang tao, o tapos na ang ticket: assignee lang
        $stmt = $conn->prepare("UPDATE ticket_tb SET assigned_to = ? WHERE ticket_id = ?");
        $new_status = $old_status;
    }
    $stmt->bind_param('ii', $admin_id, $ticket_id);
}
$stmt->execute();
$stmt->close();

/* LOG + EMAIL: ASSIGNMENT CHANGE */
if ($old_name != $new_name) {
    $action_text = "$old_name transferred the ticket to $new_name";
    $stmt = $conn->prepare("
        INSERT INTO ticket_logs
        (ticket_id, changed_by, action_type, field_name, old_value, new_value, comment, created_at, is_public)
        VALUES (?, ?, 'update', 'assigned_to', ?, ?, ?, NOW(), 1)
    ");
    $stmt->bind_param("iisss", $ticket_id, $changed_by, $old_name, $new_name, $action_text);
    $stmt->execute();
    $stmt->close();
}

/* LOG: STATUS CHANGE */
if ($old_status != $new_status) {
    $stmt = $conn->prepare("
        INSERT INTO ticket_logs
        (ticket_id, changed_by, action_type, field_name, old_value, new_value, created_at, is_public)
        VALUES (?, ?, ?, 'status', ?, ?, NOW(), 1)
    ");
    $stmt->bind_param("iisss", $ticket_id, $changed_by, $action, $old_status, $new_status);
    $stmt->execute();
    $stmt->close();
}

tv_notify($ticket_id, 'ticket', $conn);

// Sagot muna sa browser, saka ang mga email (mabagal ang SMTP)
echo json_encode([
    'success'       => true,
    'message'       => $new_name === 'Unassigned' ? 'Ticket unassigned.' : "Ticket assigned to $new_name.",
    'assigned_id'   => $admin_id,
    'assigned_name' => $admin_id ? $new_name : '',
    'status'        => strtolower($new_status),
]);
if (function_exists('fastcgi_finish_request')) {
    session_write_close();
    fastcgi_finish_request();
}

if ($old_name != $new_name) {
    sendTicketEmail($conn, $ticket_id, 'assigned_to', $old_name, $new_name, $action_text, 'update');
}
if ($old_status != $new_status) {
    sendTicketEmail($conn, $ticket_id, 'status', $old_status, $new_status, '', 'update');
}
$conn->close();
exit;
