<?php
/*
 * ============================================================================
 *  WELCOME / QUICK VIEW - data
 * ============================================================================
 *  ANO ITO : Mga importanteng bagay ng naka-login na user: mga kailangang gawin
 *            (may bilang at link) at pinakabagong announcements. Basa lang.
 *            Ang walang permission ay hindi kasama.
 *  GAMIT   : GET ?ajax=get_welcome   (admin/index.php, user/index.php)
 *  DATA    : ticket_tb, ticket_ratings, request_tb, announcement_tb, notification_tb
 *  OUTPUT  : JSON { success, name, todo: [ {icon, tone, title, sub, href} ],
 *                   news: [ {title, ts, isNew, href} ] }
 * ============================================================================
 */
if (!isset($conn)) {
    include_once ITSM_PORTAL === 'admin' ? __DIR__ . '/../../includes/db.php' : __DIR__ . '/../../user/includes/db.php';
}
require_once __DIR__ . '/../helpers/permissions.php';
require_once __DIR__ . '/../helpers/notifications.php';
require_once __DIR__ . '/../helpers/text_utf8.php';
mysqli_report(MYSQLI_REPORT_OFF);
while (ob_get_level() > 0) ob_end_clean();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$uid    = (int) ($_SESSION['user_id'] ?? 0);
$portal = ITSM_PORTAL;
$admin  = $portal === 'admin';
$can    = static fn(string $k): bool => perm_allowed($conn, $k);
$href   = static fn(string $page): string => itsm_href($portal, $page);
$s      = static fn(int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);

/* [bilang, unang id] ; ang SQL ay COUNT(...), MIN(...) at isang ? (user_id) kung kailangan */
$count = static function (string $sql, bool $mine = true) use ($conn, $uid): array {
    $st = $conn->prepare($sql);
    if (!$st) return [0, 0];
    if ($mine) $st->bind_param('i', $uid);
    if (!$st->execute()) return [0, 0];
    $r = $st->get_result()->fetch_row();
    $st->close();
    return [(int) ($r[0] ?? 0), (int) ($r[1] ?? 0)];
};
$todo = [];
$add = static function (string $icon, string $tone, string $title, string $sub, string $href) use (&$todo) {
    $todo[] = ['icon' => $icon, 'tone' => $tone, 'title' => $title, 'sub' => $sub, 'href' => $href];
};
$open  = "LOWER(status) NOT IN ('resolved', 'closed', 'canceled')";
$new   = notif_counts($conn, $uid);

if ($admin) {
    if ($can('atickets.view_assigned')) {
        [$n, $id] = $count("SELECT COUNT(*), MIN(ticket_id) FROM ticket_tb WHERE assigned_to = ? AND $open");
        if ($n) {
            [$old] = $count("SELECT COUNT(*) FROM ticket_tb WHERE assigned_to = ? AND $open AND date_created < NOW() - INTERVAL 3 DAY");
            $add('bi-person-check', $old ? 'red' : 'blue', $s($n, 'open ticket is assigned to you', 'open tickets are assigned to you'), $old ? $s($old, 'is older than 3 days', 'are older than 3 days') : '', $href('ticket/assigned_tickets'));
        }
    }
    if ($can('atickets.view_all')) {
        [$n] = $count("SELECT COUNT(*) FROM ticket_tb WHERE (assigned_to IS NULL OR assigned_to = 0) AND $open", false);
        if ($n) $add('bi-inbox', 'amber', $s($n, 'ticket has no one assigned', 'tickets have no one assigned'), '', $href('ticket/all_tickets'));
    }
    if ($can('aitlmr.view')) {
        [$n] = $count("SELECT COUNT(*) FROM request_tb WHERE LOWER(TRIM(status)) = 'pending'", false);
        if ($n) {
            [$old] = $count("SELECT COUNT(*) FROM request_tb WHERE LOWER(TRIM(status)) = 'pending' AND date_created < CURDATE() - INTERVAL 7 DAY", false);
            $add('bi-file-earmark-text', $old ? 'amber' : 'blue', $s($n, 'IT LMR item is pending', 'IT LMR items are pending'), $old ? $s($old, 'has waited over 7 days', 'have waited over 7 days') : '', $href('ticket/requests'));
        }
    }
    if ($new['purch'] && $can('apurch.view')) $add('bi-cart3', 'blue', $s($new['purch'], 'new Purchasing LMR update', 'new Purchasing LMR updates'), '', $href('ticket/purch_lmr'));
    if ($new['feedback'] && $can('afeedback.view')) $add('bi-bug', 'blue', $s($new['feedback'], 'new issue update', 'new issue updates'), '', $href('feedback'));
} else {
    if ($can('tickets.view_own')) {
        $one = static fn(int $n, int $id): string => $href('ticket/all_tickets') . ($n === 1 ? '?open=' . $id : '');
        [$n, $id] = $count("SELECT COUNT(*), MIN(ticket_id) FROM ticket_tb WHERE user_id = ? AND LOWER(status) = 'resolved'");
        if ($n) $add('bi-check2-circle', 'green', $s($n, 'ticket is resolved', 'tickets are resolved'), 'Check that it works, then close it', $one($n, $id));
        [$n, $id] = $count("SELECT COUNT(*), MAX(ref_id) FROM notification_tb WHERE user_id = ? AND is_read = 0 AND type = 'ticket_msg'");
        if ($n) $add('bi-chat-dots', 'blue', $n === 1 ? 'IT replied to your ticket' : "IT replied to $n of your tickets", '', $one($n, $id));
        [$n, $id] = $count("SELECT COUNT(*), MIN(ticket_id) FROM ticket_tb WHERE user_id = ? AND $open");
        if ($n) $add('bi-ticket-perforated', 'blue', $s($n, 'open ticket', 'open tickets'), 'IT is working on it', $one($n, $id));
        // Mga tanong ng rating sa usapan na wala pang sagot (shared/helpers/ticket_flow.php)
        $csat = $conn->query("SHOW TABLES LIKE 'ticket_csat_tb'");
        if ($csat && $csat->num_rows) {
            [$n, $id] = $count("SELECT COUNT(DISTINCT m.ticket_id), MIN(m.ticket_id) FROM ticket_messages m
                                 JOIN ticket_tb t ON t.ticket_id = m.ticket_id
                                 LEFT JOIN ticket_csat_tb c ON c.message_id = m.message_id
                                 WHERE t.user_id = ? AND m.kind = 'rate' AND c.csat_id IS NULL AND m.created_at >= NOW() - INTERVAL 30 DAY");
            if ($n) $add('bi-star', 'amber', $s($n, 'ticket to rate', 'tickets to rate'), 'Tell IT how it went', $one($n, $id));
        }
    }
    if ($can('itlmr.view_own')) {
        [$n] = $count("SELECT COUNT(DISTINCT lmr_no) FROM request_tb WHERE user_id = ? AND LOWER(TRIM(status)) NOT IN ('received', 'closed', 'canceled', 'cancelled', 'rejected')");
        if ($n) $add('bi-file-earmark-text', 'blue', $s($n, 'IT LMR in progress', 'IT LMRs in progress'), '', $href('ticket/requests'));
    }
    if ($new['purch'] && ($can('purch.view_own') || $can('purch.view_dept') || $can('purch.view_group') || $can('purch.view_all')))
        $add('bi-cart3', 'blue', $s($new['purch'], 'new Purchasing LMR update', 'new Purchasing LMR updates'), '', $href('ticket/purch_lmr'));
    if ($new['issued'] && $can('mytx.view')) $add('bi-laptop', 'blue', $s($new['issued'], 'item was issued to you', 'items were issued to you'), '', $href('transaction/transactions'));
    if ($new['feedback']) $add('bi-chat-square-text', 'blue', $s($new['feedback'], 'update on your feedback', 'updates on your feedback'), '', $href('feedback'));
}

/* ---------- ANNOUNCEMENTS: 2 pinakabago ---------- */
$news = [];
if ($can($admin ? 'aannounce.view' : 'announce.view')) {
    $unread = notif_unread_refs($conn, $uid)['announce'] ?? [];
    $r = $conn->query('SELECT announcement_id, title, UNIX_TIMESTAMP(date_created) ts FROM announcement_tb ORDER BY date_created DESC, announcement_id DESC LIMIT 2');
    while ($r && ($a = $r->fetch_assoc())) {
        $news[] = ['title' => itsm_utf8($a['title']) ?: 'Announcement', 'ts' => (int) $a['ts'], 'isNew' => in_array((int) $a['announcement_id'], $unread, true),
                   'href' => $href('announcement/announcements') . '?ann=' . (int) $a['announcement_id']];
    }
}

/* Unang pangalan: "Juan Cruz" o "CRUZ, JUAN" -> "Juan" */
$name  = trim((string) itsm_utf8((string) ($_SESSION['fullname'] ?? '')));
$name  = strpos($name, ',') !== false ? trim(substr($name, strpos($name, ',') + 1)) : $name;
$first = preg_split('/\s+/u', $name)[0] ?? '';
if ($first !== '' && mb_strtoupper($first) === $first) $first = mb_convert_case($first, MB_CASE_TITLE, 'UTF-8');

echo json_encode(['success' => true, 'name' => $first, 'todo' => array_slice($todo, 0, 5), 'news' => $news], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
exit;
