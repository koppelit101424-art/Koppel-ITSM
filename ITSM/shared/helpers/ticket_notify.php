<?php
/*
 * ============================================================================
 *  TICKET NOTIFY + READ STATE (bell at "NEW / UPDATED" sa ticket list)
 * ============================================================================
 *  ANO ITO : 1. Notifications (bell) ng tickets:
 *               ticket_new      -> bagong ticket: lahat ng staff na may access
 *                                  (All Tickets, o siya ang assigned)
 *               ticket_msg      -> bagong message sa conversation:
 *                                  galing sa requester -> assigned staff
 *                                  (Triage / wala pang assigned -> staff na may access);
 *                                  galing sa staff -> requester (+ assigned)
 *               ticket_activity -> status / priority / reassign / rating:
 *                                  requester + assigned (hindi ang gumawa)
 *               Isang notification bawat ticket bawat uri (umaakyat sa itaas
 *               kapag may bago), kaya hindi bumabaha ang bell.
 *            2. Read state ng staff bawat ticket (ticket_read_tb):
 *               new     -> hindi pa nabubuksan (ticket na mas bago sa
 *                          'ticket_read_since'; ang dati ay itinuturing nang nabasa)
 *               updated -> may bagong message / activity mula sa iba mula
 *                          nang huling buksan
 *               Kapag binuksan ang ticket: basa na (pati ang bell ng ticket na iyon).
 *
 *  GAMIT   : require_once __DIR__ . '/../../shared/helpers/ticket_notify.php';   (ayusin ang path)
 *            tn_event($conn, $ticketId, 'new'|'msg'|'ticket'|'log', $actorId)
 *                (tinatawag ng tv_notify() sa shared/helpers/ticket_view.php)
 *            tn_mark_seen($conn, $userId, $ticketId)     // binuksan ang ticket
 *            tn_state($conn, $userId, $ticketId)         // 'new' | 'updated' | ''
 *
 *  DATA    : ticket_tb, ticket_messages, ticket_logs, user_tb, ticket_read_tb,
 *            system_settings ('ticket_read_since'), notification_tb
 *            (scripts/migrate_ticket_read.php, scripts/migrate_notifications.php)
 *  OUTPUT  : Tingnan sa bawat function. Hindi nagta-throw (hindi dapat
 *            mapigilan ang pag-save ng ticket dahil sa notification).
 * ============================================================================
 */
if (!function_exists('tn_event')) {
    require_once __DIR__ . '/notifications.php';
    require_once __DIR__ . '/permissions.php';

    // Default na assignee ng bagong ticket (save_ticket.php): ibig sabihin ay wala pang humahawak
    if (!defined('TN_TRIAGE_ID')) define('TN_TRIAGE_ID', 1);

    function tn_ready(mysqli $conn): bool
    {
        static $ready = null;
        if ($ready === null) {
            $r = $conn->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ticket_read_tb'");
            $ready = $r && (int) $r->fetch_row()[0] > 0;
        }
        return $ready;
    }

    function tn_ticket(mysqli $conn, int $id): ?array
    {
        $s = $conn->prepare('SELECT ticket_id, ticket_number, user_id, subject, status, assigned_to FROM ticket_tb WHERE ticket_id = ?');
        $s->bind_param('i', $id);
        $s->execute();
        $t = $s->get_result()->fetch_assoc();
        $s->close();
        return $t ?: null;
    }

    function tn_name(mysqli $conn, ?int $uid): string
    {
        if (!$uid) return 'Someone';
        $s = $conn->prepare('SELECT fullname FROM user_tb WHERE user_id = ?');
        $s->bind_param('i', $uid);
        $s->execute();
        $n = trim((string) ($s->get_result()->fetch_row()[0] ?? ''));
        $s->close();
        return $n !== '' ? $n : 'Someone';
    }

    /*
     * Staff na may access sa ticket: aktibong admin / agent / manager na
     * nakakakita ng All Tickets, o siya ang assigned (Assigned Tickets).
     * Kapag naka-OFF ang Permissions ng Tickets: lahat ng staff (gaya ng dati).
     */
    function tn_staff(mysqli $conn, array $t): array
    {
        $res = $conn->query("SELECT user_id FROM user_tb WHERE is_active = 1 AND user_type IN ('admin', 'agent', 'manager')");
        $ids = array_map('intval', array_column($res ? $res->fetch_all(MYSQLI_ASSOC) : [], 'user_id'));
        // Settings > Tickets "assigned": may assignee na -> siya lang ang aabisuhan (ticket_flow.php)
        require_once __DIR__ . '/ticket_flow.php';
        if (tf_visibility_mode($conn) === 'assigned' && !tf_is_unassigned($t['assigned_to'] ?? 0)) {
            $assigned = (int) $t['assigned_to'];
            return in_array($assigned, $ids, true) ? [$assigned] : [];
        }
        $enforced = function_exists('perm_module_of') && in_array(perm_module_of('atickets.view_all'), perm_enforced_real($conn), true);
        if (!$enforced) return $ids;
        $assigned = (int) ($t['assigned_to'] ?? 0);
        return array_values(array_filter($ids, static fn($u) => itsm_can($conn, 'atickets.view_all', $u)
            || ($u === $assigned && itsm_can($conn, 'atickets.view_assigned', $u))));
    }

    function tn_label(array $t): string
    {
        $no = trim((string) ($t['ticket_number'] ?? '')) ?: ('#' . (int) $t['ticket_id']);
        $sub = trim((string) ($t['subject'] ?? ''));
        return $no . ($sub !== '' ? ' · ' . $sub : '');
    }

    /*
     * ------------------------------------------------------------------------
     *  tn_event() - isang pangyayari sa ticket -> notifications
     * ------------------------------------------------------------------------
     *  DATA   : $kind - new | msg | ticket | log  (pin / iba: walang notification)
     *           $actorId - sino ang gumawa (karaniwang $_SESSION['user_id'])
     * ------------------------------------------------------------------------
     */
    function tn_event(mysqli $conn, int $ticketId, string $kind, ?int $actorId = null): void
    {
        try {
            if (!notif_ready($conn) || !in_array($kind, ['new', 'msg', 'ticket', 'log'], true)) return;
            $t = tn_ticket($conn, $ticketId);
            if (!$t) return;
            $actorId   = $actorId ?? (int) ($_SESSION['user_id'] ?? 0);
            $requester = (int) $t['user_id'];
            $assigned  = (int) $t['assigned_to'];
            if ($assigned === TN_TRIAGE_ID) $assigned = 0;            // Triage = wala pang humahawak
            $who       = tn_name($conn, $actorId);
            $label     = tn_label($t);

            if ($kind === 'new') {
                notif_push($conn, tn_staff($conn, $t), 'ticket_new', $ticketId, $actorId, $label,
                    ($actorId === $requester || !$actorId ? tn_name($conn, $requester) : $who) . ' submitted a new ticket');
                return;
            }

            if ($kind === 'msg') {
                // Ang pinakabagong message ng gumawa (hindi system notice)
                $s = $conn->prepare("SELECT sender_id, sender_role, message FROM ticket_messages
                                      WHERE ticket_id = ? AND (kind IS NULL OR kind = '') ORDER BY message_id DESC LIMIT 1");
                $s->bind_param('i', $ticketId);
                $s->execute();
                $m = $s->get_result()->fetch_assoc();
                $s->close();
                if (!$m) return;
                $sender = (int) $m['sender_id'];
                $snip = trim(preg_replace('/\s+/', ' ', strip_tags((string) $m['message'])));
                if (mb_strlen($snip) > 80) $snip = rtrim(mb_substr($snip, 0, 80)) . '…';
                $fromRequester = $m['sender_role'] === 'user' || $sender === $requester;
                $to = $fromRequester
                    ? ($assigned ? [$assigned] : tn_staff($conn, $t))
                    : [$requester, $assigned];
                notif_push($conn, $to, 'ticket_msg', $ticketId, $sender, $label . ($snip !== '' ? ' — "' . $snip . '"' : ''),
                    tn_name($conn, $sender) . ' sent a message');
                return;
            }

            // ticket / log: ang pagbabagong KAKAGAWA lang ng actor (hindi lumang log)
            $handlers = $assigned ? [$assigned] : tn_staff($conn, $t);
            $s = $conn->prepare("SELECT action_type, field_name, new_value, is_public FROM ticket_logs
                                  WHERE ticket_id = ? AND changed_by = ? AND created_at >= NOW() - INTERVAL 10 SECOND
                                  ORDER BY log_id DESC LIMIT 1");
            $s->bind_param('ii', $ticketId, $actorId);
            $s->execute();
            $l = $s->get_result()->fetch_assoc();
            $s->close();
            if (!$l) {                                                // walang log: rating ng requester
                if ($kind === 'ticket' && $actorId === $requester) {
                    notif_push($conn, $handlers, 'ticket_activity', $ticketId, $actorId, $label, $who . ' rated the ticket');
                }
                return;
            }
            $field = (string) $l['field_name'];
            $val   = trim((string) $l['new_value']);
            if ($l['action_type'] === 'comment' || $field === 'comment') {
                $private = (int) $l['is_public'] !== 1;               // internal note: HINDI sa requester
                notif_push($conn, $private ? $handlers : [$requester, $assigned], 'ticket_activity', $ticketId, $actorId, $label,
                    $who . ($private ? ' added an internal note' : ' added a note'));
                return;
            }
            switch ($field) {
                case 'status':      $what = 'changed the status to ' . ucwords($val); break;
                case 'assigned_to': $what = 'assigned the ticket to ' . ($val !== '' ? $val : 'someone'); break;
                case 'priority':    $what = 'changed the priority to ' . ucfirst($val); break;
                case 'reopen_request':  $what = 'asked to reopen the ticket'; break;
                case 'reopen_decision': $what = strtolower($val) === 'declined' ? 'declined the request to reopen' : 'reopened the ticket'; break;
                default:            $what = 'updated the ' . str_replace(['ticket_', '_'], ['', ' '], $field);
            }
            notif_push($conn, $actorId === $requester ? $handlers : [$requester, $assigned], 'ticket_activity', $ticketId, $actorId, $label, $who . ' ' . $what);
        } catch (Throwable $e) {
            if (function_exists('log_system')) log_system('error', 'notify_failed', 'Ticket notification failed: ' . $e->getMessage(), ['ticket_id' => $ticketId, 'kind' => $kind], 'tickets');
        }
    }

    /* Binuksan ng user ang ticket: basa na (read state + bell ng ticket na ito) */
    function tn_mark_seen(mysqli $conn, int $userId, int $ticketId): void
    {
        if ($userId <= 0 || $ticketId <= 0) return;
        try {
            if (tn_ready($conn)) {
                $s = $conn->prepare('INSERT INTO ticket_read_tb (user_id, ticket_id, seen_at) VALUES (?, ?, NOW())
                                     ON DUPLICATE KEY UPDATE seen_at = NOW()');
                $s->bind_param('ii', $userId, $ticketId);
                $s->execute();
                $s->close();
            }
            notif_mark_ref_read($conn, $userId, 'ticket\_%', $ticketId);
            tn_state_reset($conn);
        } catch (Throwable $e) { /* hindi dapat pumigil sa pagbukas */ }
    }

    /*
     * Read state ng LAHAT ng ticket para sa isang user (isang beses bawat request).
     * OUTPUT : [ticket_id => 'new' | 'updated'] (wala sa listahan = nabasa na)
     */
    function tn_state_map(mysqli $conn, int $userId, bool $fresh = false): array
    {
        static $cache = [];
        if ($userId === -1) { $cache = []; return []; }              // tn_state_reset()
        if (!$fresh && isset($cache[$userId])) return $cache[$userId];
        $out = [];
        if (!tn_ready($conn) || $userId <= 0) return $cache[$userId] = $out;
        $since = (string) ($conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'ticket_read_since'")->fetch_row()[0] ?? '');
        if ($since === '') return $cache[$userId] = $out;

        $seen = [];
        $s = $conn->prepare('SELECT ticket_id, seen_at FROM ticket_read_tb WHERE user_id = ?');
        $s->bind_param('i', $userId);
        $s->execute();
        foreach ($s->get_result()->fetch_all() as [$tid, $at]) $seen[(int) $tid] = $at;
        $s->close();

        // Huling galaw ng IBA (message o pampublikong pagbabago) bawat ticket
        $act = [];
        $s = $conn->prepare("SELECT ticket_id, MAX(created_at) FROM ticket_messages WHERE sender_id <> ? AND (kind IS NULL OR kind = '') GROUP BY ticket_id");
        $s->bind_param('i', $userId);
        $s->execute();
        foreach ($s->get_result()->fetch_all() as [$tid, $at]) $act[(int) $tid] = $at;
        $s->close();
        $s = $conn->prepare("SELECT ticket_id, MAX(created_at) FROM ticket_logs WHERE changed_by <> ? GROUP BY ticket_id");
        $s->bind_param('i', $userId);
        $s->execute();
        foreach ($s->get_result()->fetch_all() as [$tid, $at]) $act[(int) $tid] = max($act[(int) $tid] ?? '', $at);
        $s->close();

        foreach ($conn->query('SELECT ticket_id, date_created, user_id FROM ticket_tb')->fetch_all() as [$tid, $created, $owner]) {
            $tid = (int) $tid;
            $mark = $seen[$tid] ?? ($created < $since ? $since : null);   // dating ticket: nabasa na hanggang 'since'
            if ($mark === null) {
                if ((int) $owner !== $userId) $out[$tid] = 'new';
            } elseif (isset($act[$tid]) && $act[$tid] > $mark) {
                $out[$tid] = 'updated';
            }
        }
        return $cache[$userId] = $out;
    }

    function tn_state(mysqli $conn, int $userId, int $ticketId, bool $fresh = false): string
    {
        return tn_state_map($conn, $userId, $fresh)[$ticketId] ?? '';
    }

    /* Burahin ang cache ng read state (hal. pagkatapos ng tn_mark_seen sa parehong request) */
    function tn_state_reset(mysqli $conn): void
    {
        tn_state_map($conn, -1);
    }
}
