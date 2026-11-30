<?php
/*
 * ============================================================================
 *  ANNOUNCEMENT FEEDBACK API (AJAX, admin + user)
 * ============================================================================
 *  ANO ITO : Acknowledge (parang Like) at Comments ng announcement.
 *            Lahat ng nakakakita ng Announcements ay pwedeng mag-Acknowledge
 *            at mag-comment. Delete ng comment: sariling comment lang, o
 *            kahit ano kapag admin na may "announce.manage".
 *  GAMIT   : index.php?ajax=announcement_feedback&action=...   (admin o user)
 *              POST seen           { ids[] }                (nakita na: mawawala ang "New")
 *              POST ack            { id, on (1|0) }
 *              POST comment        { id, body }
 *              POST delete_comment { comment_id }
 *              POST vote           { poll_id, options[] }   (palit ng boto)
 *              POST unvote         { poll_id }
 *              POST end_poll       { poll_id }               (admin: announce.manage)
 *  DATA    : announcement_ack, announcement_comments (shared/helpers/announcements.php)
 *  OUTPUT  : JSON { success, message, id, html }   html = bagong an_social_html() ng card
 *            (poll: html = bagong an_poll_html())
 * ============================================================================
 */
if (!isset($conn)) {
    include_once ITSM_PORTAL === 'admin' ? __DIR__ . '/../../includes/db.php' : __DIR__ . '/../../user/includes/db.php';
}
require_once __DIR__ . '/../helpers/permissions.php';
require_once __DIR__ . '/../helpers/announcements.php';

function anf_json(array $d, int $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$uid = (int) ($_SESSION['user_id'] ?? 0);
if (!$uid) anf_json(['success' => false, 'message' => 'Your session has expired. Please log in again.'], 401);

$isAdmin   = defined('ITSM_PORTAL') && ITSM_PORTAL === 'admin';
$viewPerm  = $isAdmin ? 'aannounce.view' : 'announce.view';
if (!perm_allowed($conn, $viewPerm)) anf_json(['success' => false, 'message' => perm_denied_message($viewPerm)], 403);
$canManage = $isAdmin && perm_allowed($conn, 'announce.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') anf_json(['success' => false, 'message' => 'Invalid request.'], 405);
an_schema($conn);
$action = (string) ($_GET['action'] ?? '');
$in = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);

// Bagong HTML ng ibaba ng card (bilang, buttons, comments)
$social = function (int $id) use ($conn, $canManage) {
    $a = an_list($conn, $id);
    return $a ? an_social_html($a[0], $canManage) : '';
};
$exists = function (int $id) use ($conn) {
    $st = $conn->prepare('SELECT 1 FROM announcement_tb WHERE announcement_id = ?');
    $st->bind_param('i', $id);
    $st->execute();
    $ok = (bool) $st->get_result()->num_rows;
    $st->close();
    return $ok;
};

/* ---------- NAKITA NA (walang "New") ---------- */
if ($action === 'seen') {
    $GLOBALS['ITSM_LOG']['handled'] = true;                                          // hindi kailangan sa User Logs
    if (!empty($_SESSION['imp'])) anf_json(['success' => true, 'ids' => []]);       // admin na naka-"View as": hindi ang user ang nakakita
    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', (array) ($in['ids'] ?? [])), static fn($i) => $i > 0))), 0, 50);
    if ($ids) {
        $conn->query("INSERT IGNORE INTO announcement_seen (announcement_id, user_id)
                      SELECT announcement_id, $uid FROM announcement_tb WHERE announcement_id IN (" . implode(',', $ids) . ')');   // mga int lang
    }
    anf_json(['success' => true, 'ids' => $ids]);
}

/* ---------- ACKNOWLEDGE (on / off) ---------- */
if ($action === 'ack') {
    $id = (int) ($in['id'] ?? 0);
    if (!$exists($id)) anf_json(['success' => false, 'message' => 'Announcement not found.'], 404);
    if (!empty($in['on'])) {
        $st = $conn->prepare('INSERT IGNORE INTO announcement_ack (announcement_id, user_id) VALUES (?, ?)');
    } else {
        $st = $conn->prepare('DELETE FROM announcement_ack WHERE announcement_id = ? AND user_id = ?');
    }
    $st->bind_param('ii', $id, $uid);
    $st->execute();
    $st->close();
    anf_json(['success' => true, 'message' => !empty($in['on']) ? 'Acknowledged.' : 'Acknowledgement removed.', 'id' => $id, 'html' => $social($id)]);
}

/* ---------- MAG-COMMENT ---------- */
if ($action === 'comment') {
    $id   = (int) ($in['id'] ?? 0);
    $body = trim((string) ($in['body'] ?? ''));
    if ($body === '') anf_json(['success' => false, 'message' => 'Please write a comment.'], 422);
    if (mb_strlen($body) > 2000) anf_json(['success' => false, 'message' => 'Comment is too long (max 2,000 characters).'], 422);
    if (!$exists($id)) anf_json(['success' => false, 'message' => 'Announcement not found.'], 404);
    $st = $conn->prepare('INSERT INTO announcement_comments (announcement_id, user_id, body) VALUES (?, ?, ?)');
    $st->bind_param('iis', $id, $uid, $body);
    $st->execute();
    $st->close();
    anf_json(['success' => true, 'message' => 'Comment posted.', 'id' => $id, 'html' => $social($id)]);
}

/* ---------- BURAHIN ANG COMMENT ---------- */
if ($action === 'delete_comment') {
    $cid = (int) ($in['comment_id'] ?? 0);
    $st = $conn->prepare('SELECT announcement_id, user_id FROM announcement_comments WHERE comment_id = ?');
    $st->bind_param('i', $cid);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$row) anf_json(['success' => false, 'message' => 'Comment not found.'], 404);
    if ((int) $row['user_id'] !== $uid && !$canManage) anf_json(['success' => false, 'message' => 'You can only delete your own comments.'], 403);
    $st = $conn->prepare('DELETE FROM announcement_comments WHERE comment_id = ?');
    $st->bind_param('i', $cid);
    $st->execute();
    $st->close();
    $id = (int) $row['announcement_id'];
    anf_json(['success' => true, 'message' => 'Comment deleted.', 'id' => $id, 'html' => $social($id)]);
}

/* ---------- POLL: VOTE / UNVOTE / END ---------- */
if (in_array($action, ['vote', 'unvote', 'end_poll'], true)) {
    $pid = (int) ($in['poll_id'] ?? 0);
    $st = $conn->prepare('SELECT announcement_id, allow_multi, (closed_at IS NOT NULL OR ends_at <= NOW()) AS ended FROM announcement_polls WHERE poll_id = ?');
    $st->bind_param('i', $pid);
    $st->execute();
    $poll = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$poll) anf_json(['success' => false, 'message' => 'Poll not found.'], 404);
    $aid = (int) $poll['announcement_id'];
    $pollHtml = function () use ($conn, $aid, $canManage) {
        $a = an_list($conn, $aid);
        return $a ? an_poll_html($a[0], $canManage) : '';
    };
    if ((int) $poll['ended']) anf_json(['success' => false, 'message' => 'This poll has ended.', 'html' => $pollHtml()], 409);

    if ($action === 'end_poll') {
        if (!$canManage) anf_json(['success' => false, 'message' => perm_denied_message('announce.manage')], 403);
        $st = $conn->prepare('UPDATE announcement_polls SET closed_at = NOW() WHERE poll_id = ?');
        $st->bind_param('i', $pid);
        $st->execute();
        $st->close();
        anf_json(['success' => true, 'message' => 'Poll ended.', 'id' => $aid, 'html' => $pollHtml()]);
    }

    $picked = [];
    if ($action === 'vote') {
        $want = array_values(array_unique(array_filter(array_map('intval', (array) ($in['options'] ?? [])))));
        if ($want) {
            $st = $conn->prepare('SELECT option_id FROM announcement_poll_options WHERE poll_id = ?');
            $st->bind_param('i', $pid);
            $st->execute();
            $valid = array_map('intval', array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), 'option_id'));
            $st->close();
            $picked = array_values(array_intersect($want, $valid));
        }
        if (!$picked) anf_json(['success' => false, 'message' => 'Please choose an answer.'], 422);
        if (!(int) $poll['allow_multi'] && count($picked) > 1) anf_json(['success' => false, 'message' => 'This poll allows only one answer.'], 422);
    }
    $conn->begin_transaction();
    $st = $conn->prepare('DELETE FROM announcement_poll_votes WHERE poll_id = ? AND user_id = ?');
    $st->bind_param('ii', $pid, $uid);
    $st->execute();
    $st->close();
    if ($picked) {
        $st = $conn->prepare('INSERT INTO announcement_poll_votes (poll_id, option_id, user_id) VALUES (?, ?, ?)');
        foreach ($picked as $oid) {
            $st->bind_param('iii', $pid, $oid, $uid);
            $st->execute();
        }
        $st->close();
    }
    $conn->commit();
    anf_json(['success' => true, 'message' => $picked ? 'Vote saved.' : 'Vote removed.', 'id' => $aid, 'html' => $pollHtml()]);
}

anf_json(['success' => false, 'message' => 'Unknown action.'], 400);
