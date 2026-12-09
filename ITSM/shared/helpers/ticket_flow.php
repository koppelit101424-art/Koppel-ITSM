<?php
/*
 * ============================================================================
 *  TICKET FLOW - mga automatic na status, lock ng chat at rating
 * ============================================================================
 *  ANO ITO : Iisang lugar ng mga patakaran ng ticket (standard na ticketing):
 *              - Triage / walang assigned + "waiting for support" -> bawal pa ang chat
 *              - canceled / resolved / closed                     -> bawal ang chat
 *              - reopened                                        -> puwede ulit
 *              - assign mula Triage papunta sa tao               -> "in progress"
 *              - pasa mula sa isang tao papunta sa iba            -> "escalated"
 *              - sumagot ang IT at walang sagot ang customer
 *                nang TF_WAIT_MIN minuto                          -> "waiting for customer"
 *              - sumagot ang customer habang "waiting for customer" -> "in progress"
 *              - tuwing resolved / closed                         -> tanong sa usapan:
 *                "How was your experience?" (1-5 stars + comment), isang beses
 *                bawat ikot (resolved tapos closed = iisang tanong lang)
 *            Puwede pa ring palitan ng kamay ang status; ang automatic ay
 *            nangyayari lang sa mga sandaling nasa itaas.
 *  GAMIT   : require_once .../shared/helpers/ticket_flow.php;
 *              tf_chat_state($status, $assigned)          -> ['ok' => bool, 'why' => text]
 *              tf_is_unassigned($assigned)                -> bool (NULL, 0, 1 = Triage)
 *              tf_after_status($conn, $tid, $old, $new)   -> pagkatapos ng palit ng status
 *              tf_customer_replied($conn, $tid, $uid)     -> sa send_message ng user
 *              tf_sweep($conn, $tid = 0, $email = false)  -> 10-minutong patakaran (email: cron lang)
 *                (cron: scripts/ticket_auto.sh; fallback: pagbukas ng ticket / listahan)
 *              tf_set_status($conn, $tid, $from, $to, $by, $comment, $action) -> palit + log
 *              tf_rate($conn, $tid, $promptId, $uid, $rating, $comment) -> save ng rating
 *              tf_confirm($conn, $tid, $uid, 'resolved'|'not resolved') -> sagot ng customer
 *              tf_confirm_sql('t')                        -> SQL ng huling sagot (column)
 *              tf_status_block($status, $confirm)         -> bawal ba ang status? ('' = ok)
 *              tf_next_statuses / tf_status_check         -> status ayon sa sagot ng customer
 *              tf_sees_all / tf_can_see / tf_visible_sql  -> sino ang nakakakita ng ticket
 *
 *            KUMPIRMASYON NG CUSTOMER (2 button: Resolved / Not resolved).
 *            Admin > Settings > Tickets (system_settings):
 *              ticket_confirm_mode  always (default) -> laging nakalabas habang aktibo
 *                                   ask              -> kapag pinindot ni IT ang "Ask customer"
 *                                   off              -> walang button; malaya ang Resolve
 *              ticket_not_resolved  close (default)  -> "Not resolved" = Close lang
 *                                   reopen           -> "Not resolved" = balik sa In progress
 *            Kapag always / ask:
 *              - "Resolved"     -> puwede nang i-Resolve ni support
 *              - "Not resolved" / walang sagot -> Close lang (hindi Resolved)
 *            Bawat ikot: nagsisimula ulit pagka-reopen.
 *              tf_ratings_for($conn, $messageIds, $viewer) -> [message_id => rating row]
 *                (PRIVATE: ang nag-rate lang ang nakakakita; ang IT ay sa CSAT / DSAT
 *                 ng Performance page lang, hindi bawat ticket)
 *  DATA    : ticket_tb, ticket_logs, ticket_messages (kind 'rate' = tanong ng rating),
 *            ticket_csat_tb (bago; isang row bawat rating), ticket_ratings (luma;
 *            pinakabagong rating bawat ticket, para sa SLA / insights)
 *  OUTPUT  : Tingnan ang bawat function.
 * ============================================================================
 */

if (!defined('TF_TRIAGE_ID')) define('TF_TRIAGE_ID', 1);       // user "Triage" (pareho ng TN_TRIAGE_ID)
if (!defined('TF_WAIT_MIN'))  define('TF_WAIT_MIN', 10);       // minuto bago "waiting for customer"
if (!defined('TF_SYSTEM_NOTE')) define('TF_SYSTEM_NOTE', 'Automatic');   // simula ng comment ng system sa ticket_logs

/* Mga status na "tapos na" (bawal ang chat) at mga "aktibo" */
function tf_final_statuses(): array { return ['canceled', 'resolved', 'closed']; }
function tf_active_statuses(): array { return ['in progress', 'escalated', 'reopened', 'waiting for customer', 'pending']; }

function tf_is_unassigned($assigned): bool
{
    $a = (int) $assigned;
    return $a === 0 || $a === TF_TRIAGE_ID;
}

/*
 * Puwede bang mag-chat? (pareho sa user at IT; sinusuri din sa send_message)
 * OUTPUT: ['ok' => bool, 'why' => paliwanag kapag bawal]
 */
function tf_chat_state(string $status, $assigned): array
{
    $s = strtolower(trim($status));
    if ($s === 'canceled') return ['ok' => false, 'why' => 'This ticket was canceled. Chat is closed.'];
    if ($s === 'resolved') return ['ok' => false, 'why' => 'This ticket is resolved. Chat is closed unless the ticket is reopened.'];
    if ($s === 'closed')   return ['ok' => false, 'why' => 'This ticket is closed. Chat is closed unless the ticket is reopened.'];
    if ($s === 'waiting for support' && tf_is_unassigned($assigned)) {
        return ['ok' => false, 'why' => 'This ticket is still in Triage. Chat opens once it is assigned to IT staff.'];
    }
    return ['ok' => true, 'why' => ''];
}

/* ------------------------------------------------------------------ SCHEMA */
function tf_schema(mysqli $conn): bool
{
    static $ok = null;
    if ($ok !== null) return $ok;
    $r = $conn->query("SHOW TABLES LIKE 'ticket_csat_tb'");
    if ($r && $r->num_rows) return $ok = true;
    return $ok = (bool) $conn->query("CREATE TABLE IF NOT EXISTS ticket_csat_tb (
        csat_id    INT AUTO_INCREMENT PRIMARY KEY,
        ticket_id  INT NOT NULL,
        message_id INT NOT NULL,                    -- ang tanong (ticket_messages.kind = 'rate')
        user_id    INT NOT NULL,                    -- ang nag-rate (may-ari ng ticket)
        agent_id   INT NULL,                        -- naka-assign noong na-resolve / na-close
        status     VARCHAR(30) NOT NULL DEFAULT '', -- resolved / closed noong tinanong
        rating     TINYINT NOT NULL,
        comment    TEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_prompt (message_id),
        KEY ticket_id (ticket_id),
        KEY agent_id (agent_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
}

/* ------------------------------------------------------------------ STATUS */
/*
 * Palit ng status na KONDISYONAL (para ligtas kahit sabay ang cron at page):
 * UPDATE ... WHERE status = $from. May log, realtime, bell at email.
 * OUTPUT: true kapag talagang napalitan.
 */
function tf_set_status(mysqli $conn, int $tid, string $from, string $to, int $by, string $comment = '', string $action = 'update', bool $email = true): bool
{
    $st = $conn->prepare('UPDATE ticket_tb SET status = ? WHERE ticket_id = ? AND LOWER(status) = ?');
    $fromL = strtolower($from);
    $st->bind_param('sis', $to, $tid, $fromL);
    $st->execute();
    $done = $st->affected_rows > 0;
    $st->close();
    if (!$done) return false;

    $cm = $comment === '' ? null : $comment;
    $lg = $conn->prepare("INSERT INTO ticket_logs (ticket_id, changed_by, action_type, field_name, old_value, new_value, comment, created_at, is_public)
                          VALUES (?, ?, ?, 'status', ?, ?, ?, NOW(), 1)");
    $lg->bind_param('iissss', $tid, $by, $action, $from, $to, $cm);
    $lg->execute();
    $lg->close();

    tf_after_status($conn, $tid, $from, $to);
    if (function_exists('tv_notify')) tv_notify($tid, 'ticket', $conn);
    if ($email) tf_email($conn, $tid, 'status', $from, $to, '');
    return true;
}

/*
 * Pagkatapos ng anumang palit ng status (manual o automatic).
 * Ngayon: tanong ng rating kapag resolved / closed.
 */
function tf_after_status(mysqli $conn, int $tid, string $old, string $new): void
{
    $new = strtolower(trim($new));
    if (in_array($new, ['resolved', 'closed'], true) && strtolower(trim($old)) !== $new) tf_ask_rating($conn, $tid, $new);
}

/*
 * Tanong ng rating sa usapan (ticket_messages.kind = 'rate').
 * Isang tanong bawat ikot: kapag may tanong na mula nang huling buksan ulit
 * (status na hindi resolved/closed/canceled), wala nang bago.
 */
function tf_ask_rating(mysqli $conn, int $tid, string $status): ?int
{
    if (!tf_schema($conn)) return null;
    if (function_exists('tc_schema')) tc_schema($conn);

    $st = $conn->prepare("SELECT message_id, created_at FROM ticket_messages WHERE ticket_id = ? AND kind = 'rate' ORDER BY message_id DESC LIMIT 1");
    $st->bind_param('i', $tid);
    $st->execute();
    $last = $st->get_result()->fetch_assoc();
    $st->close();
    if ($last) {
        // May bagong ikot ba? (status log papunta sa hindi tapos, pagkatapos ng huling tanong)
        $st = $conn->prepare("SELECT 1 FROM ticket_logs WHERE ticket_id = ? AND field_name = 'status'
                                AND LOWER(new_value) NOT IN ('resolved', 'closed', 'canceled') AND created_at > ? LIMIT 1");
        $st->bind_param('is', $tid, $last['created_at']);
        $st->execute();
        $reopened = (bool) $st->get_result()->num_rows;
        $st->close();
        if (!$reopened) return null;
    }

    $st = $conn->prepare('SELECT assigned_to FROM ticket_tb WHERE ticket_id = ?');
    $st->bind_param('i', $tid);
    $st->execute();
    $agent = (int) ($st->get_result()->fetch_row()[0] ?? 0);
    $st->close();
    $sender = tf_is_unassigned($agent) ? TF_TRIAGE_ID : $agent;

    $text = 'How was your experience? Please rate the support you got for this ticket.';
    $st = $conn->prepare("INSERT INTO ticket_messages (ticket_id, sender_id, sender_role, message, created_at, kind) VALUES (?, ?, 'admin', ?, NOW(), 'rate')");
    $st->bind_param('iis', $tid, $sender, $text);
    $ok = $st->execute();
    $id = $ok ? (int) $st->insert_id : null;
    $st->close();
    return $id;
}

/* [message_id => ['rating', 'comment', 'when', 'agent']]
 * PRIVATE: ang rating ng $viewer lang (ang customer na nag-rate). Ang IT ay walang
 * nakikitang rating bawat ticket, para malayang makapag-rate ang customer. */
function tf_ratings_for(mysqli $conn, array $ids, int $viewer): array
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids || $viewer <= 0 || !tf_schema($conn)) return [];
    $out = [];
    $res = $conn->query('SELECT c.message_id, c.rating, c.comment, c.created_at, c.status, a.fullname AS agent
                         FROM ticket_csat_tb c LEFT JOIN user_tb a ON a.user_id = c.agent_id
                         WHERE c.user_id = ' . (int) $viewer . ' AND c.message_id IN (' . implode(',', $ids) . ')');
    foreach ($res ? $res->fetch_all(MYSQLI_ASSOC) : [] as $r) {
        $ts = strtotime((string) $r['created_at']);
        $out[(int) $r['message_id']] = ['rating' => (int) $r['rating'], 'comment' => (string) $r['comment'],
            'when' => $ts ? date('M d, Y h:i A', $ts) : '', 'agent' => (string) ($r['agent'] ?? ''), 'status' => (string) $r['status']];
    }
    return $out;
}

/*
 * Save ng rating ng customer sa isang tanong.
 * OUTPUT: '' kapag ok, o mensahe ng error.
 */
function tf_rate(mysqli $conn, int $tid, int $promptId, int $uid, int $rating, string $comment): string
{
    if ($rating < 1 || $rating > 5) return 'Please choose 1 to 5 stars.';
    if (mb_strlen($comment) > 1000) return 'Comment is too long (max 1,000 characters).';
    if (!tf_schema($conn)) return 'Could not save your rating. Please try again.';

    $st = $conn->prepare("SELECT m.message_id, t.assigned_to, t.status FROM ticket_messages m JOIN ticket_tb t ON t.ticket_id = m.ticket_id
                          WHERE m.message_id = ? AND m.ticket_id = ? AND m.kind = 'rate' AND t.user_id = ?");
    $st->bind_param('iii', $promptId, $tid, $uid);
    $st->execute();
    $p = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$p) return 'Rating request not found.';

    $agent = tf_is_unassigned($p['assigned_to']) ? null : (int) $p['assigned_to'];
    $status = strtolower((string) $p['status']);
    $cm = trim($comment) === '' ? null : trim($comment);
    $st = $conn->prepare('INSERT IGNORE INTO ticket_csat_tb (ticket_id, message_id, user_id, agent_id, status, rating, comment, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())');
    $st->bind_param('iiiisis', $tid, $promptId, $uid, $agent, $status, $rating, $cm);
    $st->execute();
    $added = $st->affected_rows > 0;
    $st->close();
    if (!$added) return 'You already rated this.';

    // Luma: pinakabagong rating bawat ticket (SLA, insights, reports)
    $st = $conn->prepare('INSERT INTO ticket_ratings (ticket_id, rating, created_at) VALUES (?, ?, NOW())
                          ON DUPLICATE KEY UPDATE rating = VALUES(rating), created_at = VALUES(created_at)');
    $st->bind_param('ii', $tid, $rating);
    $st->execute();
    $st->close();
    return '';
}

/* ------------------------------------------------------------------ CUSTOMER CONFIRM */
/* Setting mula sa system_settings (may cache bawat request) */
function tf_setting(mysqli $conn, string $key, string $default): string
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        $res = @$conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'ticket\\_%'");
        foreach ($res ? $res->fetch_all() : [] as [$k, $v]) $cache[$k] = (string) $v;
    }
    return $cache[$key] ?? $default;
}
function tf_confirm_mode(mysqli $conn): string
{
    $m = tf_setting($conn, 'ticket_confirm_mode', 'always');
    return in_array($m, ['always', 'ask', 'off'], true) ? $m : 'always';
}
function tf_not_resolved_mode(mysqli $conn): string
{
    return tf_setting($conn, 'ticket_not_resolved', 'close') === 'reopen' ? 'reopen' : 'close';
}

/* Mga status na may 2 button ang customer */
function tf_confirm_statuses(): array { return ['in progress', 'escalated', 'reopened', 'waiting for customer', 'pending']; }

/* SQL (column) ng huling sagot ng customer sa ikot na ito; $t = alias ng ticket_tb
 * Ikot = mula sa huling reopen, o sa huling "Ask customer" ni IT (bagong tanong = bagong sagot) */
function tf_confirm_sql(string $t = 't'): string
{
    return "(SELECT LOWER(cf.new_value) FROM ticket_logs cf
             WHERE cf.ticket_id = $t.ticket_id AND cf.field_name = 'customer_confirm'
               AND cf.created_at >= COALESCE((SELECT MAX(ro.created_at) FROM ticket_logs ro WHERE ro.ticket_id = $t.ticket_id
                                              AND (ro.field_name = 'confirm_request'
                                                   OR (ro.field_name = 'status' AND LOWER(ro.new_value) = 'reopened'))), '1000-01-01')
               AND cf.log_id > COALESCE((SELECT MAX(rq.log_id) FROM ticket_logs rq WHERE rq.ticket_id = $t.ticket_id AND rq.field_name = 'confirm_request'), 0)
             ORDER BY cf.log_id DESC LIMIT 1)";
}

/* SQL (column): tinanong na ba ni IT ang customer sa ikot na ito? (mode 'ask') */
function tf_confirm_req_sql(string $t = 't'): string
{
    return "(SELECT COUNT(*) FROM ticket_logs cq
             WHERE cq.ticket_id = $t.ticket_id AND cq.field_name = 'confirm_request'
               AND cq.created_at >= COALESCE((SELECT MAX(ro.created_at) FROM ticket_logs ro WHERE ro.ticket_id = $t.ticket_id
                                              AND ro.field_name = 'status' AND LOWER(ro.new_value) = 'reopened'), '1000-01-01'))";
}

/* May 2 button ba ang customer ngayon? $row = ticket row na may confirm_asked */
function tf_buttons_on(mysqli $conn, string $status, $asked): bool
{
    $mode = tf_confirm_mode($conn);
    if ($mode === 'off' || !in_array(strtolower($status), tf_confirm_statuses(), true)) return false;
    return $mode === 'always' || (int) $asked > 0;
}

/*
 * IT: "Ask customer to confirm" (mode 'ask'). May log at notice sa usapan.
 * OUTPUT: '' kapag ok, o mensahe ng error.
 */
function tf_ask_confirm(mysqli $conn, int $tid, int $by): string
{
    if (tf_confirm_mode($conn) !== 'ask') return 'Asking the customer is turned off in Settings.';
    $st = $conn->prepare('SELECT status FROM ticket_tb WHERE ticket_id = ?');
    $st->bind_param('i', $tid);
    $st->execute();
    $s = strtolower((string) ($st->get_result()->fetch_row()[0] ?? ''));
    $st->close();
    if (!in_array($s, tf_confirm_statuses(), true)) return 'You can ask while the ticket is being worked on.';
    $lg = $conn->prepare("INSERT INTO ticket_logs (ticket_id, changed_by, action_type, field_name, old_value, new_value, comment, created_at, is_public)
                          VALUES (?, ?, 'update', 'confirm_request', '', 'Asked', 'IT Support asked the customer if the problem is fixed.', NOW(), 1)");
    $lg->bind_param('ii', $tid, $by);
    $lg->execute();
    $lg->close();
    if (function_exists('tc_schema')) tc_schema($conn);
    $m = $conn->prepare("INSERT INTO ticket_messages (ticket_id, sender_id, sender_role, message, created_at, kind) VALUES (?, ?, 'admin', 'ask', NOW(), 'confirm')");
    $m->bind_param('ii', $tid, $by);
    $m->execute();
    $m->close();
    if (function_exists('tv_notify')) tv_notify($tid, 'log', $conn);
    return '';
}

function tf_confirm_of(mysqli $conn, int $tid): string
{
    $res = $conn->query('SELECT ' . tf_confirm_sql('t') . ' FROM ticket_tb t WHERE t.ticket_id = ' . (int) $tid);
    return (string) ($res ? ($res->fetch_row()[0] ?? '') : '');
}

/*
 * Mga status na puwede kapag may sagot na ang customer (habang bukas pa ang ticket)
 *   Resolved     -> pending, resolved, escalated, in progress   (walang closed / canceled)
 *   Not resolved -> closed, pending, escalated, in progress     (walang resolved)
 * OUTPUT: listahan, o null kapag walang sagot / naka-OFF / tapos na ang ticket
 */
function tf_answer_statuses(string $current, string $confirm, string $mode = 'always'): ?array
{
    $current = strtolower(trim($current));
    if ($mode === 'off' || in_array($current, tf_final_statuses(), true)) return null;
    $map = [
        'resolved'     => ['in progress', 'escalated', 'pending', 'resolved'],
        'not resolved' => ['in progress', 'escalated', 'pending', 'closed'],
    ];
    if (!isset($map[$confirm])) return null;
    return array_values(array_filter($map[$confirm], static fn($x) => $x !== $current));
}

/* Susunod na status (pop-up ng Change status). $flow = karaniwang workflow mula sa $current */
function tf_next_statuses(string $current, array $flow, string $confirm, string $mode = 'always'): array
{
    $fixed = tf_answer_statuses($current, $confirm, $mode);
    if ($fixed !== null) return $fixed;
    return array_values(array_filter($flow, static fn($x) => tf_status_block($x, $confirm, $mode) === ''));
}

/* Bawal ba ang bagong status? '' = ok, o ang dahilan.  $mode = tf_confirm_mode()
 * $current = kasalukuyang status (para sa listahan ng tf_answer_statuses) */
function tf_status_block(string $new, string $confirm, string $mode = 'always', string $current = ''): string
{
    $new = strtolower(trim($new));
    if ($mode === 'off') return '';
    $fixed = $current !== '' ? tf_answer_statuses($current, $confirm, $mode) : null;
    if ($fixed !== null && !in_array($new, $fixed, true)) {
        return $confirm === 'resolved'
            ? 'The customer said the problem is resolved. Choose In progress, Escalated, Pending or Resolved.'
            : 'The customer said the problem is not resolved. Choose In progress, Escalated, Pending or Closed.';
    }
    if ($new !== 'resolved' || $confirm === 'resolved') return '';
    return $confirm === 'not resolved'
        ? 'The customer said the problem is not resolved. Ask again after fixing it, or close the ticket.'
        : 'Wait for the customer to mark the ticket as Resolved first. Until then, it can only be closed.';
}

/* Server check bago mag-save ng status (update_ticket_field / update_ticket_status). '' = ok */
function tf_status_check(mysqli $conn, int $tid, string $new): string
{
    $res = $conn->query('SELECT t.status, ' . tf_confirm_sql('t') . ' FROM ticket_tb t WHERE t.ticket_id = ' . $tid);
    $row = $res ? $res->fetch_row() : null;
    if (!$row) return '';
    return tf_status_block($new, (string) ($row[1] ?? ''), tf_confirm_mode($conn), strtolower((string) $row[0]));
}

/*
 * Sagot ng customer. May log (Activity), notice sa usapan (kind 'confirm') at
 * realtime. "Not resolved" habang waiting for customer -> in progress.
 * OUTPUT: '' kapag ok, o mensahe ng error.
 */
function tf_confirm(mysqli $conn, int $tid, int $uid, string $answer): string
{
    $answer = strtolower(trim($answer));
    if (!in_array($answer, ['resolved', 'not resolved'], true)) return 'Please choose Resolved or Not resolved.';
    $st = $conn->prepare('SELECT status, user_id FROM ticket_tb WHERE ticket_id = ?');
    $st->bind_param('i', $tid);
    $st->execute();
    $t = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$t || (int) $t['user_id'] !== $uid) return 'Ticket not found.';
    $status = strtolower((string) $t['status']);
    if (!in_array($status, tf_confirm_statuses(), true)) return 'You can answer this while IT Support is working on the ticket.';
    $res = $conn->query('SELECT ' . tf_confirm_req_sql('t') . ' FROM ticket_tb t WHERE t.ticket_id = ' . (int) $tid);
    if (!tf_buttons_on($conn, $status, $res ? (int) $res->fetch_row()[0] : 0)) return 'This ticket is not asking for your answer right now.';
    $old = tf_confirm_of($conn, $tid);
    if ($old === $answer) return '';

    $label = $answer === 'resolved' ? 'Resolved' : 'Not resolved';
    $oldL  = $old === '' ? '' : ($old === 'resolved' ? 'Resolved' : 'Not resolved');
    $note  = $answer === 'resolved' ? 'The customer confirmed the problem is resolved.' : 'The customer said the problem is not resolved.';
    $lg = $conn->prepare("INSERT INTO ticket_logs (ticket_id, changed_by, action_type, field_name, old_value, new_value, comment, created_at, is_public)
                          VALUES (?, ?, 'update', 'customer_confirm', ?, ?, ?, NOW(), 1)");
    $lg->bind_param('iisss', $tid, $uid, $oldL, $label, $note);
    $lg->execute();
    $lg->close();

    if (function_exists('tc_schema')) tc_schema($conn);
    $m = $conn->prepare("INSERT INTO ticket_messages (ticket_id, sender_id, sender_role, message, created_at, kind) VALUES (?, ?, 'user', ?, NOW(), 'confirm')");
    $m->bind_param('iis', $tid, $uid, $answer);
    $m->execute();
    $m->close();

    if ($answer === 'not resolved') {
        // Setting: "reopen" -> balik sa In progress (tuloy ang trabaho); "close" -> waiting for customer -> in progress lang
        if (tf_not_resolved_mode($conn) === 'reopen' && $status !== 'in progress') {
            tf_set_status($conn, $tid, $status, 'in progress', $uid, TF_SYSTEM_NOTE . ': the customer said the problem is not resolved.', 'update', false);
        } else {
            tf_customer_replied($conn, $tid, $uid);
        }
    }
    if (function_exists('tv_notify')) tv_notify($tid, 'log', $conn);
    return '';
}

/* ------------------------------------------------------------------ CUSTOMER REPLY */
/* Sumagot ang customer habang "waiting for customer" -> "in progress" */
function tf_customer_replied(mysqli $conn, int $tid, int $uid): void
{
    $st = $conn->prepare('SELECT status FROM ticket_tb WHERE ticket_id = ?');
    $st->bind_param('i', $tid);
    $st->execute();
    $s = strtolower((string) ($st->get_result()->fetch_row()[0] ?? ''));
    $st->close();
    if ($s === 'waiting for customer') {
        tf_set_status($conn, $tid, 'waiting for customer', 'in progress', $uid, TF_SYSTEM_NOTE . ': the customer replied.', 'update', false);
    }
}

/* ------------------------------------------------------------------ 10-MINUTE RULE */
/*
 * Mga ticket na sumagot ang IT (huling tunay na mensahe ay galing sa IT),
 * TF_WAIT_MIN minuto na ang lumipas, at walang palit ng status pagkatapos ng
 * mensaheng iyon (para mananaig ang palit ng kamay).
 * Sa SQL ang oras (NOW() ng DB), hindi sa PHP.
 * OUTPUT: [ticket_id, ...] na kandidato   ($tid > 0 = iyon lang)
 */
function tf_wait_candidates(mysqli $conn, int $tid = 0): array
{
    if (function_exists('tc_schema')) tc_schema($conn);
    $one = $tid > 0 ? ' AND t.ticket_id = ' . (int) $tid : '';
    $sql = "SELECT t.ticket_id, LOWER(t.status) AS status
            FROM ticket_tb t
            JOIN (SELECT ticket_id, MAX(message_id) AS mid FROM ticket_messages
                  WHERE (kind IS NULL OR kind = '') GROUP BY ticket_id) lm ON lm.ticket_id = t.ticket_id
            JOIN ticket_messages m ON m.message_id = lm.mid
            WHERE LOWER(t.status) IN ('in progress', 'escalated', 'reopened')$one
              AND m.sender_role = 'admin' AND m.sender_id <> t.user_id
              AND m.created_at <= NOW() - INTERVAL " . (int) TF_WAIT_MIN . " MINUTE
              AND NOT EXISTS (SELECT 1 FROM ticket_logs l WHERE l.ticket_id = t.ticket_id
                              AND l.field_name = 'status' AND l.created_at >= m.created_at)";
    $res = $conn->query($sql);
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

/* Gawin ang 10-minutong patakaran. OUTPUT: [ticket_id, ...] na napalitan
 * $email = true sa cron lang (mabagal ang SMTP; huwag sa pagbukas ng page) */
function tf_sweep(mysqli $conn, int $tid = 0, bool $email = false): array
{
    $done = [];
    foreach (tf_wait_candidates($conn, $tid) as $c) {
        try {
            if (tf_set_status($conn, (int) $c['ticket_id'], (string) $c['status'], 'waiting for customer', 0,
                    TF_SYSTEM_NOTE . ': no reply from the customer for ' . TF_WAIT_MIN . ' minutes after IT Support replied.', 'update', $email)) {
                $done[] = (int) $c['ticket_id'];
            }
        } catch (Throwable $e) {
            if (function_exists('log_system')) log_system('error', 'ticket_auto', 'Auto status failed: ' . $e->getMessage(), ['ticket_id' => (int) $c['ticket_id']], 'tickets');
        }
    }
    return $done;
}

/* ------------------------------------------------------------------ EMAIL */
/* Email sa requester (parehong template ng manual na palit). Hindi pumipigil kapag pumalya. */
function tf_email(mysqli $conn, int $ticket_id, ?string $field, $old_value, $new_value, string $comment, string $email_type = 'update'): void
{
    try {
        $st = $conn->prepare('SELECT t.ticket_number, t.subject, t.priority, t.ticket_category, u.fullname, u.email
                              FROM ticket_tb t JOIN user_tb u ON t.user_id = u.user_id WHERE t.ticket_id = ?');
        $st->bind_param('i', $ticket_id);
        $st->execute();
        $t = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$t || trim((string) $t['email']) === '') return;
        $ticket_number   = $t['ticket_number'];
        $subject         = $t['subject'];
        $priority        = $t['priority'];
        $ticket_category = $t['ticket_category'];
        $fullname        = $t['fullname'];
        $userEmail       = $t['email'];
        $email_comment   = $comment;
        include __DIR__ . '/../../admin/ticket/crud/ticket_status_email.php';
    } catch (Throwable $e) {
        if (function_exists('log_system')) log_system('error', 'ticket_auto', 'Status email failed: ' . $e->getMessage(), ['ticket_id' => $ticket_id], 'tickets');
    }
}

/*
 * ----------------------------------------------------------------------------
 *  SINO ANG NAKAKAKITA NG TICKET (admin side)
 * ----------------------------------------------------------------------------
 *  Admin > Settings > Tickets: ticket_visibility
 *    assigned (default) -> nasa Triage / walang assignee: LAHAT ng IT (para ma-claim);
 *                          may assignee na: SIYA LANG ang nakakakita
 *    all                -> dating patakaran (atickets.view_all = lahat)
 * ----------------------------------------------------------------------------
 */
function tf_visibility_mode(mysqli $conn): string
{
    return tf_setting($conn, 'ticket_visibility', 'assigned') === 'all' ? 'all' : 'assigned';
}

/* Nakikita ba niya ang LAHAT ng ticket? */
function tf_sees_all(mysqli $conn): bool
{
    if (tf_visibility_mode($conn) !== 'all') return false;
    return !function_exists('perm_allowed') || perm_allowed($conn, 'atickets.view_all', true);
}

/* Nakikita ba ng $me ang ticket na naka-assign sa $assigned? */
function tf_can_see(mysqli $conn, $assigned, int $me): bool
{
    if (tf_sees_all($conn)) return true;
    $any = !function_exists('perm_allowed')
        || perm_allowed($conn, 'atickets.view_all', true) || perm_allowed($conn, 'atickets.view_assigned', true);
    if (!$any) return false;
    return tf_is_unassigned($assigned) || (int) $assigned === $me;
}

/* SQL na kondisyon (walang WHERE / AND). '1=1' kapag lahat ay nakikita */
function tf_visible_sql(mysqli $conn, string $a, int $me): string
{
    if (tf_sees_all($conn)) return '1=1';
    return "($a.assigned_to IS NULL OR $a.assigned_to IN (0, " . TF_TRIAGE_ID . ") OR $a.assigned_to = " . (int) $me . ')';
}

/*
 * ----------------------------------------------------------------------------
 *  PAG-ASSIGN NG BAGONG TICKET (Admin > Settings > Tickets)
 * ----------------------------------------------------------------------------
 *  ticket_assign_mode  claim (default)  -> nasa Triage; kahit sino ay puwedeng mag-claim
 *                      round_robin      -> kusang naka-assign sa susunod na IT staff
 *  ticket_rr_staff     "444,446,..."    -> kasali sa ikot ('' = lahat ng aktibong IT staff)
 *  ticket_rr_last      user_id          -> huling nabigyan (para sa susunod)
 *  GAMIT : tf_auto_assign($conn, $ticket_id)  -> pagkatapos ma-save ang bagong ticket
 *          (user/admin save_ticket.php, user ai_ticket.php), BAGO ang tn_event('new')
 * ----------------------------------------------------------------------------
 */
function tf_assign_mode(mysqli $conn): string
{
    return tf_setting($conn, 'ticket_assign_mode', 'claim') === 'round_robin' ? 'round_robin' : 'claim';
}

/* Mga aktibong IT staff (admin), wala ang Triage. OUTPUT: [user_id => fullname] */
function tf_it_staff(mysqli $conn): array
{
    $out = [];
    $res = $conn->query("SELECT user_id, fullname FROM user_tb WHERE user_type = 'admin' AND is_active = 1
                         AND user_id <> " . TF_TRIAGE_ID . " ORDER BY fullname");
    foreach ($res ? $res->fetch_all(MYSQLI_ASSOC) : [] as $r) $out[(int) $r['user_id']] = (string) $r['fullname'];
    return $out;
}

/* Kasali sa ikot (naka-sort ayon sa user_id para pareho ang ayos) */
function tf_rr_pool(mysqli $conn): array
{
    $staff = array_keys(tf_it_staff($conn));
    $pick  = array_filter(array_map('intval', explode(',', tf_setting($conn, 'ticket_rr_staff', ''))));
    $pool  = $pick ? array_values(array_intersect($staff, $pick)) : $staff;
    sort($pool);
    return $pool;
}

/* Round robin: i-assign ang bagong ticket. OUTPUT: user_id na nabigyan, o 0 (claim mode / walang staff) */
function tf_auto_assign(mysqli $conn, int $tid): int
{
    if (tf_assign_mode($conn) !== 'round_robin') return 0;
    $pool = tf_rr_pool($conn);
    if (!$pool) return 0;

    $conn->query("SELECT GET_LOCK('itsm_ticket_rr', 5)");          // sabay na ticket: hindi pareho ang tao
    try {
        $r = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'ticket_rr_last'");
        $last = (int) ($r ? ($r->fetch_row()[0] ?? 0) : 0);
        $next = $pool[0];
        foreach ($pool as $id) if ($id > $last) { $next = $id; break; }

        $st = $conn->prepare("UPDATE ticket_tb SET assigned_to = ?, status = 'in progress'
                              WHERE ticket_id = ? AND assigned_to IN (0, " . TF_TRIAGE_ID . ") AND LOWER(status) = 'waiting for support'");
        $st->bind_param('ii', $next, $tid);
        $st->execute();
        $done = $st->affected_rows > 0;
        $st->close();
        if (!$done) return 0;

        $v = (string) $next;
        $st = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('ticket_rr_last', ?)
                              ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $st->bind_param('s', $v);
        $st->execute();
        $st->close();
    } finally {
        $conn->query("SELECT RELEASE_LOCK('itsm_ticket_rr')");
    }

    // Activity (changed_by 0 = System), gaya ng log ng reassign_ticket.php
    $name = tf_it_staff($conn)[$next] ?? 'IT staff';
    $old  = 'Triage';
    $txt  = "Round robin assigned the ticket to $name";
    $lg = $conn->prepare("INSERT INTO ticket_logs (ticket_id, changed_by, action_type, field_name, old_value, new_value, comment, created_at, is_public)
                          VALUES (?, 0, 'update', 'assigned_to', ?, ?, ?, NOW(), 1)");
    $lg->bind_param('isss', $tid, $old, $name, $txt);
    $lg->execute();
    $lg->close();
    $lg = $conn->prepare("INSERT INTO ticket_logs (ticket_id, changed_by, action_type, field_name, old_value, new_value, created_at, is_public)
                          VALUES (?, 0, 'update', 'status', 'waiting for support', 'in progress', NOW(), 1)");
    $lg->bind_param('i', $tid);
    $lg->execute();
    $lg->close();
    return $next;
}

/*
 * ----------------------------------------------------------------------------
 *  REQUEST TO REOPEN (customer) -> REOPEN o DECLINE (IT Support), laging may reason
 * ----------------------------------------------------------------------------
 *  Bakit may reason: para hindi magamit ang reopen na pang-skip ng pila ng ticket.
 *  Reason ng IT: sa Decline lang kailangan (Reopen = walang reason).
 *  DATA : ticket_logs field_name 'reopen_request'  (changed_by = customer, comment = reason)
 *                     field_name 'reopen_decision' (new_value Reopened | Declined, comment = reason)
 *         ticket_messages kind 'reopen' (notice sa usapan): "request|reopened|declined\n<reason>"
 *  Nakabinbin = may reopen_request na mas bago sa huling reopen_decision.
 * ----------------------------------------------------------------------------
 */
const TF_REOPEN_MIN = 10;   // pinakamaikling reason (letra)

function tf_reopen_statuses(): array { return ['resolved', 'closed']; }

/* SQL (column): reason ng nakabinbing request, o NULL. $t = alias ng ticket_tb */
function tf_reopen_sql(string $t = 't'): string
{
    return "(SELECT rq.comment FROM ticket_logs rq
             WHERE rq.ticket_id = $t.ticket_id AND rq.field_name = 'reopen_request'
               AND rq.log_id > COALESCE((SELECT MAX(dc.log_id) FROM ticket_logs dc WHERE dc.ticket_id = $t.ticket_id AND dc.field_name = 'reopen_decision'), 0)
             ORDER BY rq.log_id DESC LIMIT 1)";
}

/* Kalagayan ng reopen ng isang ticket. OUTPUT: ['pending' => [reason, at, by] | null, 'last' => [decision, reason, at, by] | null] */
function tf_reopen_info(mysqli $conn, int $tid): array
{
    $out = ['pending' => null, 'last' => null];
    $st = $conn->prepare("SELECT l.field_name, l.new_value, l.comment, l.created_at, COALESCE(u.fullname, 'System') AS name
                          FROM ticket_logs l LEFT JOIN user_tb u ON u.user_id = l.changed_by
                          WHERE l.ticket_id = ? AND l.field_name IN ('reopen_request', 'reopen_decision')
                          ORDER BY l.log_id DESC LIMIT 20");
    $st->bind_param('i', $tid);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    $fmt = static fn($d) => ($x = strtotime((string) $d)) ? date('M d, Y h:i A', $x) : '';
    foreach ($rows as $r) {                                   // pinakabago muna
        if ($r['field_name'] === 'reopen_decision') {             // huling desisyon; mas luma pa rito: tapos na
            $out['last'] = ['decision' => strtolower((string) $r['new_value']), 'reason' => (string) $r['comment'],
                            'at' => $fmt($r['created_at']), 'by' => (string) $r['name']];
            break;
        }
        $out['pending'] = $out['pending'] ?? ['reason' => (string) $r['comment'], 'at' => $fmt($r['created_at']), 'by' => (string) $r['name']];
    }
    return $out;
}

/* Notice sa usapan (kind 'reopen') */
function tf_reopen_notice(mysqli $conn, int $tid, int $by, string $role, string $what, string $reason): void
{
    if (function_exists('tc_schema')) tc_schema($conn);
    $text = $what . "\n" . $reason;
    $m = $conn->prepare("INSERT INTO ticket_messages (ticket_id, sender_id, sender_role, message, created_at, kind) VALUES (?, ?, ?, ?, NOW(), 'reopen')");
    $m->bind_param('iiss', $tid, $by, $role, $text);
    $m->execute();
    $m->close();
}

/* Customer: humiling na buksan ulit. OUTPUT: '' kapag ok, o error */
function tf_reopen_request(mysqli $conn, int $tid, int $uid, string $reason): string
{
    $reason = trim(preg_replace('/\s+/u', ' ', $reason));
    if (mb_strlen($reason) < TF_REOPEN_MIN) return 'Please tell IT Support why the ticket should be reopened (at least ' . TF_REOPEN_MIN . ' characters).';
    if (mb_strlen($reason) > 1000) return 'Please keep the reason under 1000 characters.';
    $st = $conn->prepare('SELECT status, user_id FROM ticket_tb WHERE ticket_id = ?');
    $st->bind_param('i', $tid);
    $st->execute();
    $t = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$t || (int) $t['user_id'] !== $uid) return 'Ticket not found.';
    if (!in_array(strtolower((string) $t['status']), tf_reopen_statuses(), true)) return 'Only a resolved or closed ticket can be reopened.';
    if (tf_reopen_info($conn, $tid)['pending']) return 'You already asked to reopen this ticket. Please wait for IT Support.';

    $lg = $conn->prepare("INSERT INTO ticket_logs (ticket_id, changed_by, action_type, field_name, old_value, new_value, comment, created_at, is_public)
                          VALUES (?, ?, 'update', 'reopen_request', '', 'Requested', ?, NOW(), 1)");
    $lg->bind_param('iis', $tid, $uid, $reason);
    $lg->execute();
    $lg->close();
    tf_reopen_notice($conn, $tid, $uid, 'user', 'request', $reason);
    if (function_exists('tv_notify')) tv_notify($tid, 'log', $conn);   // bell: sa naka-assign (o sa lahat kapag Triage)
    return '';
}

/* IT Support: Reopen (walang kailangang reason) o Decline (laging may reason). OUTPUT: '' kapag ok, o error */
function tf_reopen_decide(mysqli $conn, int $tid, int $by, string $decision, string $reason): string
{
    $decision = strtolower(trim($decision));
    if (!in_array($decision, ['reopen', 'decline'], true)) return 'Choose Reopen or Decline.';
    $reason = trim(preg_replace('/\s+/u', ' ', $reason));
    if ($decision === 'decline' && mb_strlen($reason) < TF_REOPEN_MIN) return 'Please tell the customer why it was declined (at least ' . TF_REOPEN_MIN . ' characters).';
    if (mb_strlen($reason) > 1000) return 'Please keep the reason under 1000 characters.';
    if (!tf_reopen_info($conn, $tid)['pending']) return 'There is no reopen request waiting on this ticket.';
    $st = $conn->prepare('SELECT status FROM ticket_tb WHERE ticket_id = ?');
    $st->bind_param('i', $tid);
    $st->execute();
    $status = strtolower((string) ($st->get_result()->fetch_row()[0] ?? ''));
    $st->close();
    if ($decision === 'reopen' && !in_array($status, tf_reopen_statuses(), true)) return 'This ticket is no longer resolved or closed.';

    $label = $decision === 'reopen' ? 'Reopened' : 'Declined';
    $lg = $conn->prepare("INSERT INTO ticket_logs (ticket_id, changed_by, action_type, field_name, old_value, new_value, comment, created_at, is_public)
                          VALUES (?, ?, 'update', 'reopen_decision', 'Requested', ?, ?, NOW(), 1)");
    $lg->bind_param('iiss', $tid, $by, $label, $reason);
    $lg->execute();
    $lg->close();
    tf_reopen_notice($conn, $tid, $by, 'admin', $decision === 'reopen' ? 'reopened' : 'declined', $reason);

    if ($decision === 'reopen') {
        // Bagong ikot: bukas ulit ang chat, bagong rating at bagong Resolved / Not resolved (may email)
        tf_set_status($conn, $tid, $status, 'reopened', $by, 'Reopen request approved' . ($reason !== '' ? ': ' . $reason : '.'), 'update', true);
    } elseif (function_exists('tv_notify')) {
        tv_notify($tid, 'log', $conn);                         // bell sa customer: declined
    }
    return '';
}

/*
 * ----------------------------------------------------------------------------
 *  ARCHIVED: walang galaw (status, chat, note, atbp.) sa loob ng N araw
 *  Admin > Settings > Tickets: ticket_archive_days (default 30)
 *  Kusang lalabas ulit sa listahan kapag may bagong galaw.
 * ----------------------------------------------------------------------------
 */
function tf_archive_days(mysqli $conn): int
{
    $d = (int) tf_setting($conn, 'ticket_archive_days', '30');
    return $d >= 1 && $d <= 3650 ? $d : 30;
}

/* SQL (column): petsa ng huling galaw ng ticket */
function tf_last_act_sql(string $t = 't'): string
{
    return "GREATEST($t.date_created,
                COALESCE((SELECT MAX(la.created_at) FROM ticket_logs la WHERE la.ticket_id = $t.ticket_id), $t.date_created),
                COALESCE((SELECT MAX(lm.created_at) FROM ticket_messages lm WHERE lm.ticket_id = $t.ticket_id), $t.date_created))";
}
