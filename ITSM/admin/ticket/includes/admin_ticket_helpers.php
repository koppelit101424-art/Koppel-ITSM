<?php
/*
 * ============================================================================
 *  ADMIN TICKET VIEW HELPERS
 * ============================================================================
 *  ANO ITO : Para sa View Ticket pop-up ng admin (ticket_view_modal.php):
 *              atv_ticket($conn, $tid, $me)   -> ticket row o null (may access ba)
 *              atv_summary($conn, $row, $me)  -> detalye + permissions + SLA
 *              atv_flow($status)              -> mga status na puwedeng lipatan
 *            Gumagamit ng shared/helpers/ticket_view.php (tv_*) para sa chat,
 *            activity log (kasama ang internal notes) at realtime.
 *
 *  GAMIT   : require_once __DIR__ . '/admin_ticket_helpers.php';
 *            Access: "View all" -> lahat; "View assigned" -> naka-assign lang sa kanya.
 *
 *  DATA    : ticket_tb, user_tb, ticket_ratings, sla_settings, business_hours,
 *            working_days, holidays, ticket_logs
 *
 *  OUTPUT  : Mga array para sa json_encode.
 * ============================================================================
 */
require_once __DIR__ . '/../../../shared/helpers/permissions.php';
require_once __DIR__ . '/../../../shared/helpers/ticket_view.php';

function atv_flow(string $status) {
    $flow = [
        'waiting for support'  => ['waiting for customer', 'in progress', 'escalated', 'pending', 'canceled'],
        'pending'              => ['waiting for support', 'in progress', 'canceled', 'resolved', 'closed'],
        'waiting for customer' => ['waiting for support', 'in progress', 'escalated', 'pending', 'canceled', 'resolved', 'closed'],
        'in progress'          => ['waiting for customer', 'escalated', 'pending', 'canceled', 'resolved', 'closed'],
        'escalated'            => ['in progress', 'waiting for customer', 'pending', 'canceled', 'resolved', 'closed'],
        'canceled'             => ['closed', 'reopened'],
        'resolved'             => ['closed', 'reopened'],
        'reopened'             => ['waiting for support', 'waiting for customer', 'in progress', 'escalated', 'pending', 'canceled', 'resolved', 'closed'],
        'closed'               => [],
    ];
    return $flow[strtolower($status)] ?? [];
}

function atv_ticket(mysqli $conn, int $ticket_id, int $me) {
    $st = $conn->prepare("
        SELECT t.*, a.fullname AS assignee, u.department, u.email AS requester_email, r.rating, " . tf_confirm_sql('t') . " AS customer_confirm, " . tf_confirm_req_sql('t') . " AS confirm_asked
        FROM ticket_tb t
        LEFT JOIN user_tb a ON a.user_id = t.assigned_to
        LEFT JOIN user_tb u ON u.user_id = t.user_id
        LEFT JOIN ticket_ratings r ON r.ticket_id = t.ticket_id
        WHERE t.ticket_id = ?
        LIMIT 1
    ");
    $st->bind_param('i', $ticket_id);
    $st->execute();
    $t = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$t) return null;
    $t['confirm_mode'] = tf_confirm_mode($conn);   // Settings > Tickets
    $t['reopen']       = tf_reopen_info($conn, (int) $t['ticket_id']);   // Request to reopen ng customer
    // Nasa Triage: lahat ng IT; may assignee na: siya lang (Settings > Tickets; ticket_flow.php)
    return tf_can_see($conn, $t['assigned_to'], $me) ? $t : null;
}

function atv_summary(mysqli $conn, array $t, int $me) {
    $s      = tv_ticket_summary($t);
    $status = $s['status'];
    $closed = $status === 'closed';
    $mine   = (int) $t['assigned_to'] === $me;

    // SLA (pareho ng dating view_ticket.php): deadline = petsa ng ticket + oras ng priority
    $st = $conn->prepare('SELECT resolution_minutes FROM sla_settings WHERE priority = ? LIMIT 1');
    $st->bind_param('s', $t['priority']);
    $st->execute();
    $min = $st->get_result()->fetch_assoc()['resolution_minutes'] ?? null;
    $st->close();
    $slaHours = $min !== null ? $min / 60 : 48;
    $deadline = (new DateTime($t['date_created']))->modify('+' . round($slaHours * 60) . ' minutes');

    static $calendar = null;
    if ($calendar === null) {
        $bh = $conn->query('SELECT start_time, end_time FROM business_hours LIMIT 1');
        $bh = $bh ? $bh->fetch_assoc() : null;
        $wd = $conn->query('SELECT * FROM working_days WHERE id = 1');
        $wd = $wd ? $wd->fetch_assoc() : null;
        $hol = [];
        $res = $conn->query('SELECT holiday_date FROM holidays');
        if ($res) while ($r = $res->fetch_row()) $hol[] = $r[0];
        $calendar = [
            'start'    => $bh['start_time'] ?? '07:30:00',
            'end'      => $bh['end_time'] ?? '18:00:00',
            'days'     => $wd ?: [],
            'holidays' => $hol,
        ];
    }

    $s['can_ask'] = $s['can_ask'] && $mine && perm_allowed($conn, 'atickets.update', true);   // "Ask customer" (mode 'ask')
    $s['rating'] = 0;   // PRIVATE: hindi nakikita ng IT ang rating bawat ticket (CSAT / DSAT lang sa Performance)
    return $s + [
        'user_id'      => (int) $t['user_id'],
        'department'   => (string) ($t['department'] ?? ''),
        'email'        => (string) ($t['requester_email'] ?? ''),
        'assigned_id'  => (int) $t['assigned_to'],
        'urgency'      => strtolower((string) ($t['urgency'] ?? '')),
        'impact_key'   => strtolower((string) $t['impact']),
        'is_mine'      => $mine,
        // Resolved: kapag "Resolved" ang sagot ng customer lang (ticket_flow.php)
        'flow'         => tf_next_statuses($status, atv_flow($status), (string) $s['confirm'], (string) $s['confirm_mode']),
        'can_edit'     => !$closed && $mine && perm_allowed($conn, 'atickets.update', true),
        'can_status'   => !$closed && $mine && perm_allowed($conn, 'atickets.update', true),
        'can_reassign' => !$closed && perm_allowed($conn, 'atickets.reassign', true),
        'can_reply'    => !$closed && $s['chat_ok'] && perm_allowed($conn, 'atickets.reply', true),
        'chat_why'     => $s['chat_ok'] ? '' : str_replace('Chat opens once it is assigned to IT staff.', 'Assign it first (Assign to me) to start the chat.', $s['chat_why']),
        'can_note'     => perm_allowed($conn, 'atickets.update', true) || perm_allowed($conn, 'atickets.reply', true),
        // Request to reopen: ang naka-assign (o kahit sino kapag nasa Triage) ang magpapasya
        'can_decide_reopen' => !empty($s['reopen']['pending']) && ($mine || tf_is_unassigned($t['assigned_to']))
                               && perm_allowed($conn, 'atickets.update', true),
        'sla'          => [
            'deadline' => $deadline->format('Y-m-d\TH:i:s'),
            'hours'    => $slaHours,
        ] + $calendar,
    ];
}
