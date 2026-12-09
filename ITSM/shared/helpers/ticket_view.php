<?php
/*
 * ============================================================================
 *  TICKET VIEW HELPERS (user at admin)
 * ============================================================================
 *  ANO ITO : Iisang lugar ng mga query para sa View Ticket pop-up ng user
 *            portal AT ng admin, para pareho ang data ng get_ticket,
 *            ticket_delta, get_messages, send_message at rate_ticket:
 *              tv_json($data, $code)              -> JSON + exit
 *              tv_own_ticket($conn, $tid, $uid)   -> ticket row o null (SARILI lang)
 *              tv_ticket_summary($row)            -> mga detalye para sa sidebar
 *              tv_messages($conn, $tid, $uid, $after) -> mga mensahe (id > $after)
 *              tv_message_page($conn, $tid, $uid, mode, id, limit) -> isang page ng chat
 *              tv_message_total($conn, $tid)      -> bilang at pinakabagong id
 *              tv_logs($conn, $tid, $after, $staff) -> activity log (id > $after)
 *                  $staff = true: kasama ang internal notes (admin)
 *              tv_delta($conn, $tid, $uid, $msg, $log, $staff) -> mga bago mula sa cursor (+ pins)
 *              tv_search_messages($conn, $tid, $uid, $q) -> search sa lahat ng mensahe
 *              tv_pins($conn, $tid, $uid) / tv_set_pin(...) -> pinned messages
 *  GAMIT   : require_once __DIR__ . '/../../shared/helpers/ticket_view.php';  (ayusin ang path)
 *  DATA    : ticket_tb, user_tb, ticket_ratings, ticket_messages, ticket_logs,
 *            ticket_attachments
 *  OUTPUT  : Mga array na diretsong ipinapasa sa json_encode.
 *            Ang mga text ay HINDI escaped dito; ang JS ang nag-e-escape.
 * ============================================================================
 */

require_once __DIR__ . '/ticket_chat.php';   // reply_to + files ng chat
require_once __DIR__ . '/realtime.php';      // token at publish ng realtime hub
require_once __DIR__ . '/ticket_flow.php';   // lock ng chat, automatic na status, rating

function tv_json(array $data, int $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// Ticket ng naka-login lang (iba -> null, kaya 404/403 ang sagot ng endpoint)
function tv_own_ticket(mysqli $conn, int $ticket_id, int $user_id) {
    $st = $conn->prepare("
        SELECT t.*, a.fullname AS assignee, r.rating, " . tf_confirm_sql('t') . " AS customer_confirm, " . tf_confirm_req_sql('t') . " AS confirm_asked
        FROM ticket_tb t
        LEFT JOIN user_tb a ON t.assigned_to = a.user_id
        LEFT JOIN ticket_ratings r ON r.ticket_id = t.ticket_id
        WHERE t.ticket_id = ? AND t.user_id = ?
        LIMIT 1
    ");
    $st->bind_param('ii', $ticket_id, $user_id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if ($row) {
        $row['confirm_mode'] = tf_confirm_mode($conn);   // Settings > Tickets
        $row['reopen']       = tf_reopen_info($conn, (int) $row['ticket_id']);   // Request to reopen
    }
    return $row ?: null;
}

function tv_status_tone(string $status) {
    $tones = [
        'waiting for support'  => 'blue',  'in progress' => 'blue', 'escalated' => 'blue', 'reopened' => 'blue',
        'waiting for customer' => 'amber', 'pending'     => 'amber',
        'resolved' => 'green', 'closed' => 'slate', 'canceled' => 'gray',
    ];
    return $tones[strtolower($status)] ?? 'blue';
}

function tv_ticket_summary(array $t) {
    $status = strtolower((string) $t['status']);
    $ts     = strtotime((string) $t['date_created']);
    return [
        'id'              => (int) $t['ticket_id'],
        'number'          => (string) $t['ticket_number'],
        'subject'         => (string) $t['subject'],
        'subject_details' => trim((string) $t['subject_details']),
        'issue'           => trim((string) $t['issue']),
        'category'        => strtolower((string) $t['ticket_category']),
        'priority'        => strtolower((string) ($t['priority'] ?: 'medium')),
        'impact'          => (string) $t['impact'],
        'status'          => $status,
        'status_tone'     => tv_status_tone($status),
        'assignee'        => (string) ($t['assignee'] ?? ''),
        'requester'       => (string) $t['fullname'],
        'created'         => $ts ? date('M d, Y h:i A', $ts) : '',
        'rating'          => (int) ($t['rating'] ?? 0),
        'can_rate'        => false,                     // nasa usapan na ang rating (kind 'rate')
        'is_closed'       => in_array($status, ['closed', 'canceled'], true),
    ] + (static function () use ($t, $status) {
        $c = tf_chat_state($status, $t['assigned_to'] ?? null);   // lock ng chat (ticket_flow.php)
        return ['chat_ok' => $c['ok'], 'chat_why' => $c['why'],
                // Sagot ng customer (Resolved / Not resolved) at kung may 2 button (Settings > Tickets)
                'confirm'      => strtolower((string) ($t['customer_confirm'] ?? '')),
                'confirm_mode' => (string) ($t['confirm_mode'] ?? 'always'),
                'can_confirm'  => ($t['confirm_mode'] ?? 'always') !== 'off' && in_array($status, tf_confirm_statuses(), true)
                                  && (($t['confirm_mode'] ?? 'always') === 'always' || (int) ($t['confirm_asked'] ?? 0) > 0),
                'can_ask'      => ($t['confirm_mode'] ?? '') === 'ask' && in_array($status, tf_confirm_statuses(), true),
                // Request to reopen (resolved / closed): nakabinbin at huling desisyon ng IT
                'can_reopen'   => in_array($status, tf_reopen_statuses(), true),
                'reopen'       => $t['reopen'] ?? ['pending' => null, 'last' => null]];
    })();
}

function tv_attachments(mysqli $conn, int $ticket_id) {
    $st = $conn->prepare('SELECT attachment_id, file_name, file_path FROM ticket_attachments WHERE ticket_id = ? ORDER BY attachment_id');
    $st->bind_param('i', $ticket_id);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return array_map(function ($a) {
        $ext = strtolower(pathinfo((string) $a['file_path'], PATHINFO_EXTENSION));
        return [
            'name' => (string) $a['file_name'],
            'url'  => '../' . ltrim((string) $a['file_path'], '/'),
            'kind' => in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true) ? 'image' : ($ext === 'pdf' ? 'pdf' : 'file'),
        ];
    }, $rows);
}

// Mga mensahe na mas bago sa $after (pataas). Gamit ng stream at send.
function tv_messages(mysqli $conn, int $ticket_id, int $user_id, int $after = 0) {
    return tv_fetch_messages($conn, $ticket_id, $user_id, 'm.message_id > ?', $after, 'ASC', 0);
}

/*
 * Isang "page" ng conversation (Messenger style: hindi lahat ay nilo-load):
 *   mode latest           -> pinakabagong $limit
 *   mode before (id)      -> $limit bago ang id
 *   mode after  (id)      -> $limit pagkatapos ng id
 *   mode around (id)      -> nasa gitna ang id (para sa click sa reply quote)
 * OUTPUT: ['messages' => [...pataas], 'has_before' => bool, 'has_after' => bool]
 */
function tv_message_page(mysqli $conn, int $ticket_id, int $user_id, string $mode, int $id = 0, int $limit = 30) {
    $limit = max(5, min(100, $limit));
    if ($mode === 'before' && $id > 0) {
        $rows = array_reverse(tv_fetch_messages($conn, $ticket_id, $user_id, 'm.message_id < ?', $id, 'DESC', $limit));
    } elseif ($mode === 'after' && $id > 0) {
        $rows = tv_fetch_messages($conn, $ticket_id, $user_id, 'm.message_id > ?', $id, 'ASC', $limit);
    } elseif ($mode === 'around' && $id > 0) {
        $half = intdiv($limit, 2);
        $old  = array_reverse(tv_fetch_messages($conn, $ticket_id, $user_id, 'm.message_id <= ?', $id, 'DESC', $half + 1));
        $new  = tv_fetch_messages($conn, $ticket_id, $user_id, 'm.message_id > ?', $id, 'ASC', $limit - count($old));
        $rows = array_merge($old, $new);
    } else {
        $rows = array_reverse(tv_fetch_messages($conn, $ticket_id, $user_id, 'm.message_id > ?', 0, 'DESC', $limit));
    }

    $has_before = $has_after = false;
    if ($rows) {
        $first = $rows[0]['id'];
        $last  = end($rows)['id'];
        $st = $conn->prepare('SELECT
                (SELECT COUNT(*) FROM ticket_messages WHERE ticket_id = ? AND message_id < ?),
                (SELECT COUNT(*) FROM ticket_messages WHERE ticket_id = ? AND message_id > ?)');
        $st->bind_param('iiii', $ticket_id, $first, $ticket_id, $last);
        $st->execute();
        [$b, $a] = $st->get_result()->fetch_row();
        $st->close();
        $has_before = $b > 0;
        $has_after  = $a > 0;
    }
    return ['messages' => $rows, 'has_before' => $has_before, 'has_after' => $has_after];
}

function tv_message_total(mysqli $conn, int $ticket_id) {
    $st = $conn->prepare('SELECT COUNT(*), COALESCE(MAX(message_id), 0) FROM ticket_messages WHERE ticket_id = ?');
    $st->bind_param('i', $ticket_id);
    $st->execute();
    [$n, $max] = $st->get_result()->fetch_row();
    $st->close();
    return ['count' => (int) $n, 'max_id' => (int) $max];
}

// Iisang query + format ng mensahe (files, reply quote). $limit = 0 -> walang limit.
function tv_fetch_messages(mysqli $conn, int $ticket_id, int $user_id, string $cond, int $id, string $order, int $limit) {
    tc_schema($conn);
    $order = $order === 'DESC' ? 'DESC' : 'ASC';
    $sql = "
        SELECT m.message_id, m.sender_id, m.sender_role, m.message, m.reply_to, m.created_at, m.pinned_at, m.kind, u.fullname
        FROM ticket_messages m
        LEFT JOIN user_tb u ON u.user_id = m.sender_id
        WHERE m.ticket_id = ? AND $cond
        ORDER BY m.message_id $order" . ($limit > 0 ? ' LIMIT ' . (int) $limit : '');
    $st = $conn->prepare($sql);
    $st->bind_param('ii', $ticket_id, $id);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return tv_format_messages($conn, $rows, $user_id);
}

// Ayos ng mensahe para sa browser (files, reply quote, oras). $rows = mula sa ticket_messages + fullname
function tv_format_messages(mysqli $conn, array $rows, int $user_id) {
    if (!$rows) return [];
    $files   = tc_files_for($conn, array_column($rows, 'message_id'));
    $replies = tc_replies_for($conn, array_column($rows, 'reply_to'));
    $rateIds = array_column(array_filter($rows, static fn($m) => ($m['kind'] ?? '') === 'rate'), 'message_id');
    $rates   = $rateIds ? tf_ratings_for($conn, $rateIds, $user_id) : [];   // sagot sa tanong ng rating (sariling rating lang)

    return array_map(function ($m) use ($user_id, $files, $replies, $rates) {
        $ts    = strtotime((string) $m['created_at']);
        $reply = $replies[(int) $m['reply_to']] ?? null;
        if ($reply) {
            $reply['name'] = $reply['sender_id'] === $user_id ? 'You' : $reply['name'];
            unset($reply['sender_id']);
        }
        $out = [
            'id'    => (int) $m['message_id'],
            'sender_id' => (int) $m['sender_id'],
            'mine'  => (int) $m['sender_id'] === $user_id,
            'name'  => (int) $m['sender_id'] === $user_id ? 'You' : ((string) $m['fullname'] ?: 'IT Support'),
            'role'  => (string) $m['sender_role'],
            'text'  => (string) $m['message'],
            'reply' => $reply,
            'files' => $files[(int) $m['message_id']] ?? [],
            'day'   => $ts ? date('Y-m-d', $ts) : '',
            'date'  => $ts ? date('M d, Y', $ts) : '',
            'time'  => $ts ? date('h:i A', $ts) : '',
        ];
        if (!empty($m['kind'])) $out['kind'] = (string) $m['kind'];   // system notice (hal. 'pin', 'rate')
        if (($m['kind'] ?? '') === 'rate') $out['rate'] = $rates[(int) $m['message_id']] ?? null;
        if (!empty($m['pinned_at'])) {
            $pts = strtotime((string) $m['pinned_at']);
            $out['pinned_at'] = $pts ? date('M d, Y h:i A', $pts) : '';
            $out['pinned_by'] = (string) ($m['pinned_name'] ?? '');
        }
        return $out;
    }, $rows);
}

// Search sa LAHAT ng mensahe ng ticket (text at pangalan ng file). Pinakabago muna.
function tv_search_messages(mysqli $conn, int $ticket_id, int $user_id, string $q, int $limit = 50) {
    tc_schema($conn);
    $q = trim($q);
    if (mb_strlen($q) < 2) return [];
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $st = $conn->prepare("
        SELECT m.message_id, m.sender_id, m.sender_role, m.message, m.reply_to, m.created_at, m.pinned_at, u.fullname
        FROM ticket_messages m
        LEFT JOIN user_tb u ON u.user_id = m.sender_id
        WHERE m.ticket_id = ? AND m.kind IS NULL
          AND (m.message LIKE ? OR EXISTS (SELECT 1 FROM ticket_message_files f WHERE f.message_id = m.message_id AND f.file_name LIKE ?))
        ORDER BY m.message_id DESC
        LIMIT " . max(1, min(100, $limit)));
    $st->bind_param('iss', $ticket_id, $like, $like);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return tv_format_messages($conn, $rows, $user_id);
}

// Mga naka-pin na mensahe (pinakabagong na-pin muna)
function tv_pins(mysqli $conn, int $ticket_id, int $user_id) {
    tc_schema($conn);
    $st = $conn->prepare("
        SELECT m.message_id, m.sender_id, m.sender_role, m.message, m.reply_to, m.created_at, m.pinned_at,
               u.fullname, p.fullname AS pinned_name
        FROM ticket_messages m
        LEFT JOIN user_tb u ON u.user_id = m.sender_id
        LEFT JOIN user_tb p ON p.user_id = m.pinned_by
        WHERE m.ticket_id = ? AND m.pinned_at IS NOT NULL AND m.kind IS NULL
        ORDER BY m.pinned_at DESC
        LIMIT 50
    ");
    $st->bind_param('i', $ticket_id);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return tv_format_messages($conn, $rows, $user_id);
}

// Pin / unpin. Ibinabalik ang error message, o '' kapag ok.
// Sa bagong pin: may notice sa gitna ng thread ("X pinned a message"), parang Discord.
function tv_set_pin(mysqli $conn, int $ticket_id, int $message_id, int $user_id, bool $pin, string $role = 'user', ?int &$notice_id = null) {
    tc_schema($conn);
    $notice_id = null;
    $st = $conn->prepare('SELECT 1 FROM ticket_messages WHERE message_id = ? AND ticket_id = ? AND kind IS NULL');
    $st->bind_param('ii', $message_id, $ticket_id);
    $st->execute();
    $found = (bool) $st->get_result()->num_rows;
    $st->close();
    if (!$found) return 'Message not found.';

    if ($pin) {
        $st = $conn->prepare('SELECT COUNT(*) FROM ticket_messages WHERE ticket_id = ? AND pinned_at IS NOT NULL');
        $st->bind_param('i', $ticket_id);
        $st->execute();
        $count = (int) $st->get_result()->fetch_row()[0];
        $st->close();
        if ($count >= 50) return 'You can pin up to 50 messages.';
        $st = $conn->prepare('UPDATE ticket_messages SET pinned_at = NOW(), pinned_by = ? WHERE message_id = ? AND ticket_id = ? AND pinned_at IS NULL');
        $st->bind_param('iii', $user_id, $message_id, $ticket_id);
        $st->execute();
        $changed = $st->affected_rows > 0;
        $st->close();
        if ($changed) {
            $role = $role === 'admin' ? 'admin' : 'user';
            $st = $conn->prepare("INSERT INTO ticket_messages (ticket_id, sender_id, sender_role, message, reply_to, kind, created_at) VALUES (?, ?, ?, '', ?, 'pin', NOW())");
            $st->bind_param('iisi', $ticket_id, $user_id, $role, $message_id);
            $st->execute();
            $notice_id = (int) $st->insert_id;
            $st->close();
        }
    } else {
        $st = $conn->prepare('UPDATE ticket_messages SET pinned_at = NULL, pinned_by = NULL WHERE message_id = ? AND ticket_id = ?');
        $st->bind_param('ii', $message_id, $ticket_id);
        $st->execute();
        $st->close();
    }
    return '';
}

// Activity log: lahat ng pagbabago; ang comment ay ipinapakita lang kapag public.
// Ang private na "comment" entry ay hindi isinasama.
function tv_logs(mysqli $conn, int $ticket_id, int $after = 0, bool $staff = false) {
    $st = $conn->prepare("
        SELECT l.log_id, l.changed_by, l.action_type, l.field_name, l.old_value, l.new_value, l.comment, l.is_public, l.created_at, u.fullname
        FROM ticket_logs l
        LEFT JOIN user_tb u ON u.user_id = l.changed_by
        WHERE l.ticket_id = ? AND l.log_id > ?
        ORDER BY l.log_id ASC
    ");
    $st->bind_param('ii', $ticket_id, $after);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $labels = ['assigned_to' => 'assignee', 'ticket_category' => 'category', 'customer_confirm' => 'customer answer',
               'reopen_request' => 'reopen request', 'reopen_decision' => 'reopen request'];
    $out = [];
    foreach ($rows as $l) {
        $public  = (int) $l['is_public'] === 1;
        $comment = ($public || $staff) ? trim((string) $l['comment']) : '';
        $isNote  = $l['action_type'] === 'comment' || $l['field_name'] === 'comment';
        $ts      = strtotime((string) $l['created_at']);
        $entry   = [
            'id'      => (int) $l['log_id'],
            'skip'    => $isNote && $comment === '',          // para gumalaw pa rin ang cursor
            'kind'    => $isNote ? 'note' : ($l['field_name'] === 'assigned_to' ? 'assign' : ($l['field_name'] === 'status' ? 'status' : 'field')),
            'who'     => (int) $l['changed_by'] === 0 ? 'System' : (string) ($l['fullname'] ?: 'IT Support'),   // 0 = automatic (ticket_flow.php)
            'field'   => $labels[$l['field_name']] ?? str_replace('_', ' ', (string) $l['field_name']),
            'from'    => (string) $l['old_value'],
            'to'      => (string) $l['new_value'],
            'comment' => $comment,
            'private' => $staff && !$public,                 // internal note (admin lang ang nakakakita)
            'when'    => $ts ? date('M d, Y h:i A', $ts) : '',
        ];
        $out[] = $entry;
    }
    return $out;
}

// Lahat ng tanong ng rating ng ticket at ang sagot: [{id, rate|null}]
// PRIVATE: may laman ang rate para sa nag-rate lang ($viewer); null sa IT
function tv_rates(mysqli $conn, int $ticket_id, int $viewer) {
    tc_schema($conn);
    $st = $conn->prepare("SELECT message_id FROM ticket_messages WHERE ticket_id = ? AND kind = 'rate' ORDER BY message_id");
    $st->bind_param('i', $ticket_id);
    $st->execute();
    $ids = array_map('intval', array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), 'message_id'));
    $st->close();
    $r = tf_ratings_for($conn, $ids, $viewer);
    return array_map(static fn($id) => ['id' => $id, 'rate' => $r[$id] ?? null], $ids);
}

// Lahat ng bago mula sa cursor (para sa realtime sync at reconnect)
function tv_delta(mysqli $conn, int $ticket_id, int $user_id, int $msg_after, int $log_after, bool $staff = false) {
    $msgs = tv_messages($conn, $ticket_id, $user_id, $msg_after);
    $logs = tv_logs($conn, $ticket_id, $log_after, $staff);
    return [
        'messages' => $msgs,
        'logs'     => $logs,
        'pins'     => tv_pins($conn, $ticket_id, $user_id),
        'rates'    => tv_rates($conn, $ticket_id, $user_id),   // estado ng mga tanong ng rating (sariling rating lang)
        'cursor'   => [
            'msg' => $msgs ? end($msgs)['id'] : $msg_after,
            'log' => $logs ? end($logs)['id'] : $log_after,
        ],
    ];
}

// Realtime: topic ng ticket + token + URL para sa EventSource
function tv_realtime(int $ticket_id, int $user_id) {
    $topics = ['ticket.' . $ticket_id];
    $token  = rt_token($user_id, $topics);
    return ['url' => rt_sub_url($topics, $token)];
}

// Signal sa lahat ng nakabukas ng ticket (user at admin): may bago.
// Kasama ang listahan ng admin ("tickets") at ang My Tickets ng may-ari ("user.<id>").
function tv_notify(int $ticket_id, string $kind = 'any', ?mysqli $conn = null) {
    rt_publish('ticket.' . $ticket_id, 'sync', ['k' => $kind]);
    rt_publish('tickets', 'changed', ['id' => $ticket_id, 'k' => $kind]);
    if ($conn) {
        $st = $conn->prepare('SELECT user_id FROM ticket_tb WHERE ticket_id = ?');
        $st->bind_param('i', $ticket_id);
        $st->execute();
        $owner = (int) ($st->get_result()->fetch_row()[0] ?? 0);
        $st->close();
        if ($owner) rt_publish('user.' . $owner, 'changed', ['id' => $ticket_id, 'k' => $kind]);

        // Bell: bagong ticket / message / activity (shared/helpers/ticket_notify.php)
        require_once __DIR__ . '/ticket_notify.php';
        tn_event($conn, $ticket_id, $kind);
    }
}
