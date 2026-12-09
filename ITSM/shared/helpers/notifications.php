<?php
/*
 * ============================================================================
 *  NOTIFICATIONS (bell sa itaas; admin at user portal)
 * ============================================================================
 *  ANO ITO : Isang row bawat tatanggap sa notification_tb. Sa ngayon:
 *              announcement -> "Juan Cruz posted a new announcement: <title>"
 *            (para sa lahat ng aktibong user, maliban sa nag-post); tickets
 *            (ticket_notify.php); IT LMR, Purchasing LMR, Inventory (live.php)
 *            Kapag may bago, sinasabihan ang mga bukas na browser sa realtime
 *            hub (topic "notify"); ang bell ang kukuha ng sarili niyang listahan.
 *
 *  GAMIT   : require_once __DIR__ . '/../../shared/helpers/notifications.php';  (ayusin ang path)
 *            notif_ready($conn)                                -> naka-migrate na ba
 *            notif_announcement_new($conn, $annId, $title, $actorId) -> ilang tatanggap
 *            notif_list($conn, $userId, 20)                    -> ['unread' => 3, 'items' => [...]]
 *            notif_mark_read($conn, $userId, [5, 6] | 'all')
 *            notif_delete_ref($conn, 'announcement', $annId)  -> kapag binura ang pinagmulan
 *            notif_link($row, 'admin'|'user')                  -> URL ng notification
 *            notif_push($conn, [userIds], $type, $ref, $actor, $title, $body)
 *                -> isang notification bawat (user, type, ref); kapag mayroon na,
 *                   binubuhay ulit (hindi pa nababasa, bagong oras/teksto)
 *            notif_mark_ref_read($conn, $userId, 'ticket_%', $ticketId)
 *
 *  DATA    : notification_tb (scripts/migrate_notifications.php), user_tb
 *  OUTPUT  : Tingnan sa bawat function.
 * ============================================================================
 */
if (!function_exists('notif_ready')) {
    require_once __DIR__ . '/realtime.php';

    function notif_ready(mysqli $conn): bool
    {
        static $ready = null;
        if ($ready === null) {
            $r = $conn->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notification_tb'");
            $ready = $r && (int) $r->fetch_row()[0] > 0;
        }
        return $ready;
    }

    /*
     * Bagong announcement -> notification sa bawat aktibong user (hindi sa nag-post).
     * OUTPUT : bilang ng tatanggap (0 kapag hindi pa naka-migrate / pumalya;
     *          hindi nito pinipigilan ang pag-post)
     */
    function notif_announcement_new(mysqli $conn, int $annId, string $title, int $actorId): int
    {
        if (!notif_ready($conn) || $annId <= 0) return 0;
        try {
            $name = '';
            $s = $conn->prepare('SELECT fullname FROM user_tb WHERE user_id = ?');
            $s->bind_param('i', $actorId);
            $s->execute();
            $name = trim((string) ($s->get_result()->fetch_row()[0] ?? ''));
            $s->close();

            $t    = mb_substr(trim($title) !== '' ? trim($title) : 'New announcement', 0, 255);
            $body = mb_substr(($name !== '' ? $name : 'IT') . ' posted a new announcement', 0, 255);
            $s = $conn->prepare("INSERT IGNORE INTO notification_tb (user_id, type, ref_id, actor_id, title, body)
                                 SELECT user_id, 'announcement', ?, ?, ?, ? FROM user_tb WHERE is_active = 1 AND user_id <> ?");
            $s->bind_param('iissi', $annId, $actorId, $t, $body, $actorId);
            $s->execute();
            $n = $s->affected_rows;
            $s->close();
            rt_publish('notify', 'new', ['type' => 'announcement', 'id' => $annId]);   // bukas na browser: kunin ulit
            return max(0, $n);
        } catch (Throwable $e) {
            if (function_exists('log_system')) log_system('error', 'notify_failed', 'Announcement notification failed: ' . $e->getMessage(), ['announcement_id' => $annId], 'announcement');
            return 0;
        }
    }

    /*
     * Ipadala sa ilang user. Isang row bawat (user, type, ref): kapag mayroon na
     * (hal. bagong message sa parehong ticket), binubuhay ulit at umaakyat sa itaas.
     * OUTPUT : ilang user ang naabisuhan
     */
    function notif_push(mysqli $conn, array $userIds, string $type, int $refId, ?int $actorId, string $title, string $body): int
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn($u) => $u > 0 && $u !== (int) $actorId)));
        if (!notif_ready($conn) || !$userIds) return 0;
        try {
            $title = mb_substr($title, 0, 255);
            $body  = mb_substr($body, 0, 255);
            $s = $conn->prepare('INSERT INTO notification_tb (user_id, type, ref_id, actor_id, title, body) VALUES (?, ?, ?, ?, ?, ?)
                                 ON DUPLICATE KEY UPDATE is_read = 0, read_at = NULL, actor_id = VALUES(actor_id),
                                                         title = VALUES(title), body = VALUES(body), created_at = NOW()');
            foreach ($userIds as $u) {
                $s->bind_param('isiiss', $u, $type, $refId, $actorId, $title, $body);
                $s->execute();
            }
            $s->close();
            rt_publish('notify', 'new', ['type' => $type, 'id' => $refId]);
            return count($userIds);
        } catch (Throwable $e) {
            if (function_exists('log_system')) log_system('error', 'notify_failed', "Notification ($type) failed: " . $e->getMessage(), ['ref' => $refId], 'notifications');
            return 0;
        }
    }

    /* Basa na ang lahat ng notification ng user para sa isang pinagmulan (hal. binuksang ticket) */
    function notif_mark_ref_read(mysqli $conn, int $userId, string $typeLike, int $refId): void
    {
        if (!notif_ready($conn) || $userId <= 0) return;
        $s = $conn->prepare('UPDATE notification_tb SET is_read = 1, read_at = NOW() WHERE user_id = ? AND type LIKE ? AND ref_id = ? AND is_read = 0');
        $s->bind_param('isi', $userId, $typeLike, $refId);
        $s->execute();
        $s->close();
    }

    /* Burahin ang notifications ng isang pinagmulan (hal. binurang announcement) */
    function notif_delete_ref(mysqli $conn, string $type, int $refId): void
    {
        if (!notif_ready($conn)) return;
        $s = $conn->prepare('DELETE FROM notification_tb WHERE type = ? AND ref_id = ?');
        $s->bind_param('si', $type, $refId);
        $s->execute();
        $s->close();
        rt_publish('notify', 'removed', ['type' => $type, 'id' => $refId]);
    }

    /* Kategorya sa sidebar (badge) => mga uri ng notification */
    function notif_groups(): array
    {
        return [
            'announce' => ['announcement'],
            'ticket'   => ['ticket_new', 'ticket_msg', 'ticket_activity'],
            'it_lmr'   => ['it_lmr_new', 'it_lmr_activity'],
            'purch'    => ['purch_new', 'purch_activity'],
            'asset'    => ['asset_new'],
            'issued'   => ['asset_issued'],
            'feedback' => ['fb_new', 'fb_update'],
            'netmon'   => ['netmon_down', 'netmon_up', 'netmon_cert', 'netmon_domain'],    // Network Monitor (Down / Up ulit / malapit mag-expire)
        ];
    }

    /* Ilan ang hindi pa nababasa bawat kategorya */
    function notif_counts(mysqli $conn, int $userId): array
    {
        $out = array_fill_keys(array_keys(notif_groups()), 0);
        if (!notif_ready($conn) || $userId <= 0) return $out;
        $s = $conn->prepare('SELECT type, COUNT(*) FROM notification_tb WHERE user_id = ? AND is_read = 0 GROUP BY type');
        $s->bind_param('i', $userId);
        $s->execute();
        $by = array_column($s->get_result()->fetch_all(), 1, 0);
        $s->close();
        foreach (notif_groups() as $g => $types) foreach ($types as $t) $out[$g] += (int) ($by[$t] ?? 0);
        return $out;
    }

    /* Mga ref (hal. request_id) na hindi pa nababasa bawat kategorya: tatak na NEW sa row */
    function notif_unread_refs(mysqli $conn, int $userId): array
    {
        $out = [];
        if (!notif_ready($conn) || $userId <= 0) return $out;
        $s = $conn->prepare('SELECT type, ref_id FROM notification_tb WHERE user_id = ? AND is_read = 0 ORDER BY created_at DESC LIMIT 500');
        $s->bind_param('i', $userId);
        $s->execute();
        foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            foreach (notif_groups() as $g => $types) if (in_array($r['type'], $types, true)) $out[$g][] = (int) $r['ref_id'];
        }
        $s->close();
        return array_map(static fn($x) => array_values(array_unique($x)), $out);
    }

    /*
     * Basa na ang notifications ng isang kategorya.
     * $refs = null -> lahat ("Mark all as read") ; [ids] -> ang binuksang record lang
     */
    function notif_mark_group_read(mysqli $conn, int $userId, string $group, ?array $refs = null): void
    {
        $types = notif_groups()[$group] ?? [];
        if (!$types || !notif_ready($conn) || $userId <= 0) return;
        $refs = $refs === null ? null : array_values(array_filter(array_map('intval', $refs)));
        if ($refs === []) return;
        $s = $conn->prepare('UPDATE notification_tb SET is_read = 1, read_at = NOW() WHERE user_id = ? AND is_read = 0 AND type IN ('
                            . implode(',', array_fill(0, count($types), '?')) . ')' . ($refs === null ? '' : ' AND ref_id IN (' . implode(',', $refs) . ')'));      // mga int lang
        $s->bind_param('i' . str_repeat('s', count($types)), $userId, ...$types);
        $s->execute();
        $s->close();
    }

    /* URL ng notification ayon sa portal */
    function notif_link(array $n, string $portal): string
    {
        switch ($n['type']) {
            case 'announcement':
                return 'index.php?page=announcement/announcements&ann=' . (int) $n['ref_id'];
            case 'ticket_new':
            case 'ticket_msg':
            case 'ticket_activity':
                // Admin: All o Assigned Tickets (ayon sa access) na bukas ang ticket; User: My Tickets
                return $portal === 'admin'
                    ? 'index.php?page=ticket/view_ticket&ticket_id=' . (int) $n['ref_id']
                    : 'index.php?page=ticket/all_tickets&open=' . (int) $n['ref_id'];
        }
        switch ($n['type']) {
            case 'fb_new':
            case 'fb_update':
                return 'index.php?page=feedback&open=' . (int) $n['ref_id'];
            case 'it_lmr_new':
            case 'it_lmr_activity':
                return 'index.php?page=ticket/requests&open=' . (int) $n['ref_id'];
            case 'purch_new':
            case 'purch_activity':
                return 'index.php?page=ticket/purch_lmr&request_id=' . (int) $n['ref_id'];
            case 'asset_new':
                return 'index.php?page=inventory/all_assets';
            case 'netmon_down':
            case 'netmon_up':
            case 'netmon_cert':
            case 'netmon_domain':
                return $portal === 'admin' ? 'index.php?page=netmon/board&monitor=' . (int) $n['ref_id'] : 'index.php';
            case 'asset_issued':
                return $portal === 'admin' ? 'index.php?page=inventory/transactions' : 'index.php?page=transaction/transactions';
        }
        return 'index.php';
    }

    /*
     * Listahan para sa bell (pinakabago muna).
     * OUTPUT : ['unread' => int, 'items' => [ {id, type, title, body, read, time, ago, link} ]]
     */
    function notif_list(mysqli $conn, int $userId, int $limit = 20, string $portal = 'admin'): array
    {
        if (!notif_ready($conn) || $userId <= 0) return ['unread' => 0, 'items' => [], 'counts' => array_fill_keys(array_keys(notif_groups()), 0)];
        $s = $conn->prepare('SELECT COUNT(*) FROM notification_tb WHERE user_id = ? AND is_read = 0');
        $s->bind_param('i', $userId);
        $s->execute();
        $unread = (int) $s->get_result()->fetch_row()[0];
        $s->close();

        $limit = max(1, min(50, $limit));
        $s = $conn->prepare("SELECT n.*, UNIX_TIMESTAMP(n.created_at) ts FROM notification_tb n
                              WHERE n.user_id = ? ORDER BY n.created_at DESC, n.notif_id DESC LIMIT $limit");
        $s->bind_param('i', $userId);
        $s->execute();
        $items = [];
        foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $items[] = [
                'id'    => (int) $r['notif_id'],
                'type'  => (string) $r['type'],
                'ref'   => (int) $r['ref_id'],
                'title' => (string) $r['title'],
                'body'  => (string) ($r['body'] ?? ''),
                'read'  => (bool) $r['is_read'],
                'ts'    => (int) $r['ts'],
                'link'  => notif_link($r, $portal),
            ];
        }
        $s->close();
        return ['unread' => $unread, 'items' => $items, 'counts' => notif_counts($conn, $userId), 'refs' => (object) notif_unread_refs($conn, $userId)];
    }

    /* Basa na: ilang notification ($ids) o lahat ('all') ng user */
    function notif_mark_read(mysqli $conn, int $userId, $ids): int
    {
        if (!notif_ready($conn) || $userId <= 0) return 0;
        if ($ids === 'all') {
            $s = $conn->prepare('UPDATE notification_tb SET is_read = 1, read_at = NOW() WHERE user_id = ? AND is_read = 0');
            $s->bind_param('i', $userId);
        } else {
            $ids = array_values(array_filter(array_map('intval', (array) $ids)));
            if (!$ids) return 0;
            $s = $conn->prepare('UPDATE notification_tb SET is_read = 1, read_at = NOW() WHERE user_id = ? AND is_read = 0 AND notif_id IN ('
                                . implode(',', $ids) . ')');
            $s->bind_param('i', $userId);
        }
        $s->execute();
        $n = $s->affected_rows;
        $s->close();
        return max(0, $n);
    }
}
