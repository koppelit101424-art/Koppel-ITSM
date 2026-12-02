<?php
/*
 * ============================================================================
 *  ANNOUNCEMENT API (AJAX, admin)
 * ============================================================================
 *  ANO ITO : Pumalit sa lumang crud/add, edit, update at delete_announcement.php
 *            (walang reload; prepared statements; ligtas na file upload).
 *  GAMIT   : admin/index.php?ajax=announcement_api&action=...
 *              GET  feed                       -> { html }  (buong feed)
 *              GET  mentions                   -> { users, groups }  (dropdown ng @mention)
 *              POST save   (multipart)         -> id (0 = bago), title, body (HTML ng editor), note,
 *                                                 category, pinned, files[], remove[] (attachment id),
 *                                                 poll_on, poll_question, poll_answers[], poll_emojis[],
 *                                                 poll_hours, poll_multi, poll_remove,
 *                                                 send_email (bago lang: email sa lahat)
 *              POST pin    { id, pinned }
 *              POST delete { id }
 *  DATA    : announcement_tb, announcement_attachments (shared/helpers/announcements.php)
 *            Files: ITSM/uploads/announcements/
 *  OUTPUT  : JSON { success, message, html?, errors? }
 * ============================================================================
 */
include_once __DIR__ . '/../../includes/auth.php';
include_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../shared/helpers/permissions.php';
require_once __DIR__ . '/../../shared/helpers/announcements.php';

function an_json(array $d, int $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$uid = (int) ($_SESSION['user_id'] ?? 0);
if (!$uid) an_json(['success' => false, 'message' => 'Your session has expired. Please log in again.'], 401);
an_schema($conn);
$action = (string) ($_GET['action'] ?? '');

if ($action === 'feed') {
    if (!perm_allowed($conn, 'aannounce.view')) an_json(['success' => false, 'message' => perm_denied_message('aannounce.view')], 403);
    an_json(['success' => true, 'html' => an_feed_html(an_list($conn), perm_allowed($conn, 'announce.manage'))]);
}

/* ---------- @MENTION: listahan para sa dropdown ng composer ---------- */
if ($action === 'mentions') {
    if (!perm_allowed($conn, 'announce.manage')) an_json(['success' => false, 'message' => perm_denied_message('announce.manage')], 403);
    $d = an_mention_directory($conn);
    $groups = [];
    foreach ($d['groups'] as $col => $vals) foreach ($vals as $g) $groups[] = ['type' => $col, 'value' => $g['value'], 'count' => $g['count']];
    an_json(['success' => true,
             'users'  => array_values(array_map(fn($u) => ['id' => $u['id'], 'name' => $u['name'], 'email' => $u['email'],
                                                           'sub' => implode(' · ', array_filter([$u['position'], $u['department']]))], $d['users'])),
             'groups' => $groups]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') an_json(['success' => false, 'message' => 'Invalid request.'], 405);
perm_require($conn, 'announce.manage');
$in = $_POST ?: (json_decode(file_get_contents('php://input'), true) ?: []);
$feed = fn() => an_feed_html(an_list($conn), true);

$exists = function (int $id) use ($conn) {
    $st = $conn->prepare('SELECT 1 FROM announcement_tb WHERE announcement_id = ?');
    $st->bind_param('i', $id);
    $st->execute();
    $ok = (bool) $st->get_result()->num_rows;
    $st->close();
    return $ok;
};
$deleteFiles = function (array $rows) {
    foreach ($rows as $f) {
        $name = basename(str_replace('\\', '/', (string) $f['file_path']));
        foreach ([an_dir(), dirname(__DIR__) . '/announcement/uploads/announcements/', dirname(__DIR__) . '/announcement/uploads/'] as $d) {
            if ($name !== '' && is_file($d . $name)) @unlink($d . $name);
        }
    }
};

/* ---------- SAVE (bago o edit) ---------- */
if ($action === 'save') {
    // Lampas sa post_max_size: blangko ang $_POST at $_FILES, kaya sabihin nang malinaw
    if (!$_POST && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) an_json(['success' => false, 'message' => 'The files are too large together. Keep them under 250 MB, or post them in two announcements.'], 413);
    $id       = (int) ($in['id'] ?? 0);
    $title    = trim((string) ($in['title'] ?? ''));
    $body     = an_clean_html((string) ($in['body'] ?? ''), an_mention_directory($conn));   // formatted (ligtas na HTML; @mention sinuri sa user_tb)
    $plain    = an_plain(['html' => true, 'body' => $body]);
    $note     = trim((string) ($in['note'] ?? ''));
    $category = (string) ($in['category'] ?? 'general');
    $pinned   = !empty($in['pinned']) ? 1 : 0;
    $remove   = array_map('intval', (array) ($in['remove'] ?? []));
    $e = [];
    if ($title === '') $e['title'] = 'Please enter a title.';
    elseif (mb_strlen($title) > 150) $e['title'] = 'Use up to 150 characters.';
    if ($plain === '') $body = '';
    if (mb_strlen($plain) > 10000) $e['body'] = 'Too long (max 10,000 characters).';
    elseif (strlen($body) > 60000) $e['body'] = 'Too much formatting. Please shorten the message.';
    if (mb_strlen($note) > 255) $e['note'] = 'Use up to 255 characters.';
    if (!isset(an_categories()[$category])) $category = 'general';
    if ($id && !$exists($id)) an_json(['success' => false, 'message' => 'Announcement not found.'], 404);

    // ---------- POLL ----------
    // May boto na: hindi na mababago (parang Discord); pwedeng tanggalin lang.
    $oldPoll = null;
    if ($id) {
        $st = $conn->prepare('SELECT p.poll_id, (SELECT COUNT(*) FROM announcement_poll_votes v WHERE v.poll_id = p.poll_id) AS n
                              FROM announcement_polls p WHERE p.announcement_id = ?');
        $st->bind_param('i', $id);
        $st->execute();
        $oldPoll = $st->get_result()->fetch_assoc();
        $st->close();
    }
    $pollOn = !empty($in['poll_on']);
    $pollRemove = !empty($in['poll_remove']) || ($oldPoll && !$pollOn);
    $pollLocked = $oldPoll && (int) $oldPoll['n'] > 0 && !$pollRemove;
    $poll = null;
    if ($pollOn && !$pollLocked) {
        $q = trim((string) ($in['poll_question'] ?? ''));
        $ans = (array) ($in['poll_answers'] ?? []);
        $emo = (array) ($in['poll_emojis'] ?? []);
        $opts = [];
        foreach ($ans as $i => $label) {
            $label = trim((string) $label);
            if ($label === '') continue;
            if (mb_strlen($label) > 55) { $e['poll'] = 'Each answer can have up to 55 characters.'; break; }
            $opts[] = [$label, mb_substr(trim((string) ($emo[$i] ?? '')), 0, 8)];
        }
        $hours = (int) ($in['poll_hours'] ?? 24);
        if ($q === '') $e['poll'] = 'Please enter the poll question.';
        elseif (mb_strlen($q) > 300) $e['poll'] = 'The question can have up to 300 characters.';
        elseif (count($opts) < 2) $e['poll'] = 'Add at least 2 answers.';
        elseif (count($opts) > AN_POLL_MAX_ANSWERS) $e['poll'] = 'You can add up to ' . AN_POLL_MAX_ANSWERS . ' answers.';
        if (!isset(an_poll_hours()[$hours])) $hours = 24;
        $poll = ['q' => $q, 'opts' => $opts, 'hours' => $hours, 'multi' => !empty($in['poll_multi']) ? 1 : 0];
    }
    $hasPoll = $poll || $pollLocked;
    if ($body === '' && !$hasPoll && !isset($e['body'])) $e['body'] = 'Please write the announcement.';

    // Mga file (sinusuri bago mag-save)
    $uploads = [];
    if (!empty($_FILES['files']['name']) && is_array($_FILES['files']['name'])) {
        $f = $_FILES['files'];
        foreach ($f['name'] as $i => $name) {
            if ($f['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
            $ext = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));
            if ($f['error'][$i] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'][$i])) $e['files'] = '"' . $name . '" could not be uploaded. It may be too large.';
            elseif (!in_array($ext, AN_EXT_OK, true)) $e['files'] = '"' . $name . '" is not an allowed file type.';
            elseif (in_array($ext, AN_VIDEO_EXT, true) && $f['size'][$i] > AN_MAX_VIDEO) $e['files'] = '"' . $name . '" is larger than 100 MB.';
            elseif (!in_array($ext, AN_VIDEO_EXT, true) && $f['size'][$i] > AN_MAX_SIZE) $e['files'] = '"' . $name . '" is larger than 10 MB.';
            elseif (in_array($ext, AN_VIDEO_EXT, true) && strpos((string) @mime_content_type($f['tmp_name'][$i]), 'video/') !== 0) $e['files'] = '"' . $name . '" is not a valid video.';
            elseif (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true) && !@getimagesize($f['tmp_name'][$i])) $e['files'] = '"' . $name . '" is not a valid image.';
            else $uploads[] = ['name' => mb_substr(basename((string) $name), 0, 200), 'tmp' => $f['tmp_name'][$i], 'ext' => $ext];
        }
    }
    if (array_sum(array_map(static fn($u) => (int) @filesize($u['tmp']), $uploads)) > AN_MAX_TOTAL) $e['files'] = 'The files are too large together. Keep them under 250 MB, or post them in two announcements.';
    $have = 0;
    if ($id) {
        $st = $conn->prepare('SELECT COUNT(*) FROM announcement_attachments WHERE announcement_id = ?');
        $st->bind_param('i', $id);
        $st->execute();
        $have = (int) $st->get_result()->fetch_row()[0];
        $st->close();
    }
    if ($have - count($remove) + count($uploads) > AN_MAX_FILES) $e['files'] = 'You can attach up to ' . AN_MAX_FILES . ' files.';
    if ($e) an_json(['success' => false, 'message' => 'Please check the highlighted fields.', 'errors' => $e], 422);

    $dir = an_dir();
    if (!is_dir($dir) && @mkdir($dir, 0775, true)) @chmod($dir, 02775);
    $moved = [];
    try {
        $conn->begin_transaction();
        if ($id) {
            $st = $conn->prepare('UPDATE announcement_tb SET title = ?, description = ?, remarks = ?, category = ?, is_pinned = ?, body_html = 1 WHERE announcement_id = ?');
            $st->bind_param('ssssii', $title, $body, $note, $category, $pinned, $id);
        } else {
            $st = $conn->prepare('INSERT INTO announcement_tb (title, description, remarks, category, is_pinned, created_by, body_html) VALUES (?, ?, ?, ?, ?, ?, 1)');
            $st->bind_param('ssssii', $title, $body, $note, $category, $pinned, $uid);
        }
        $st->execute();
        if (!$id) $id = (int) $st->insert_id;
        $st->close();

        // Poll: palitan (walang boto pa) o tanggalin
        if ($oldPoll && ($pollRemove || $poll)) {
            $pid = (int) $oldPoll['poll_id'];
            $conn->query("DELETE FROM announcement_poll_votes WHERE poll_id = $pid");
            $conn->query("DELETE FROM announcement_poll_options WHERE poll_id = $pid");
            $conn->query("DELETE FROM announcement_polls WHERE poll_id = $pid");
        }
        if ($poll) {
            $st = $conn->prepare('INSERT INTO announcement_polls (announcement_id, question, allow_multi, ends_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? HOUR))');
            $st->bind_param('isii', $id, $poll['q'], $poll['multi'], $poll['hours']);
            $st->execute();
            $pid = (int) $st->insert_id;
            $st->close();
            $st = $conn->prepare('INSERT INTO announcement_poll_options (poll_id, label, emoji, sort_order) VALUES (?, ?, ?, ?)');
            foreach ($poll['opts'] as $k => [$label, $emoji]) {
                $st->bind_param('issi', $pid, $label, $emoji, $k);
                $st->execute();
            }
            $st->close();
        }

        if ($remove) {
            $ids = implode(',', $remove);
            $old = $conn->query("SELECT file_path FROM announcement_attachments WHERE announcement_id = $id AND attachment_id IN ($ids)")->fetch_all(MYSQLI_ASSOC);
            $conn->query("DELETE FROM announcement_attachments WHERE announcement_id = $id AND attachment_id IN ($ids)");
            $deleteFiles($old);
        }
        if ($uploads) {
            $st = $conn->prepare('INSERT INTO announcement_attachments (announcement_id, file_name, file_path) VALUES (?, ?, ?)');
            foreach ($uploads as $u) {
                $new = $id . '_' . bin2hex(random_bytes(6)) . '.' . $u['ext'];
                if (!move_uploaded_file($u['tmp'], $dir . $new)) throw new RuntimeException('Could not save "' . $u['name'] . '". Please try again.');
                @chmod($dir . $new, 0644);                 // mababasa ng web server (larawan / file)
                $moved[] = $dir . $new;
                $path = 'uploads/announcements/' . $new;
                $st->bind_param('iss', $id, $u['name'], $path);
                $st->execute();
            }
            $st->close();
        }
        $conn->commit();
    } catch (Throwable $ex) {
        $conn->rollback();
        foreach ($moved as $m) @unlink($m);
        an_json(['success' => false, 'message' => $ex instanceof RuntimeException ? $ex->getMessage() : 'Could not save the announcement.'], 500);
    }
    // BAGONG announcement (hindi edit): notification sa lahat ng aktibong user (bell)
    if (empty($in['id'])) {
        require_once __DIR__ . '/../../shared/helpers/notifications.php';
        notif_announcement_new($conn, $id, $title, (int) $uid);
    }
    // BAGONG announcement + naka-check ang "Email everyone": ipadala PAGKATAPOS sumagot (hindi naghihintay ang nag-post)
    if (empty($in['id']) && !empty($in['send_email'])) {
        require_once __DIR__ . '/../../shared/helpers/announcement_email.php';
        $to = ann_email_to($conn, $uid);
        $n  = ann_email_count($to);
        $msg = $n ? 'Announcement posted. Sending email to ' . $n . ($n === 1 ? ' person.' : ' people.') : 'Announcement posted. No email was sent: no one has a valid email.';
        ignore_user_abort(true);
        set_time_limit(0);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['success' => true, 'message' => $msg, 'id' => $id, 'html' => $feed()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        session_write_close();
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        if ($n) {
            [$sent, $failed] = ann_email_send($to, ['id' => $id, 'title' => $title, 'body' => $body, 'note' => $note,
                'category' => an_categories()[$category][0], 'by' => an_utf((string) ($_SESSION['fullname'] ?? 'IT')),
                'poll' => $poll['q'] ?? '', 'files' => count($uploads)]);
            log_activity('email', 'announcement', 'emailed the announcement "' . $title . '" to ' . $sent . ' people' . ($failed ? "; $failed were not sent" : ''),
                ['announcement_id' => $id, 'sent' => $sent, 'failed' => $failed], $failed ? 'warning' : 'success');
        }
        exit;
    }
    an_json(['success' => true, 'message' => !empty($in['id']) ? 'Announcement updated.' : 'Announcement posted.', 'id' => $id, 'html' => $feed()]);
}

/* ---------- PIN ---------- */
if ($action === 'pin') {
    $id = (int) ($in['id'] ?? 0);
    if (!$exists($id)) an_json(['success' => false, 'message' => 'Announcement not found.'], 404);
    $p = !empty($in['pinned']) ? 1 : 0;
    $st = $conn->prepare('UPDATE announcement_tb SET is_pinned = ? WHERE announcement_id = ?');
    $st->bind_param('ii', $p, $id);
    $st->execute();
    $st->close();
    an_json(['success' => true, 'message' => $p ? 'Pinned to the top.' : 'Unpinned.', 'html' => $feed()]);
}

/* ---------- DELETE ---------- */
if ($action === 'delete') {
    $id = (int) ($in['id'] ?? 0);
    if (!$exists($id)) an_json(['success' => false, 'message' => 'Announcement not found.'], 404);
    $old = $conn->query("SELECT file_path FROM announcement_attachments WHERE announcement_id = $id")->fetch_all(MYSQLI_ASSOC);
    $conn->query("DELETE FROM announcement_attachments WHERE announcement_id = $id");
    $conn->query("DELETE FROM announcement_ack WHERE announcement_id = $id");        // Acknowledge
    $conn->query("DELETE FROM announcement_seen WHERE announcement_id = $id");       // nakita na (New badge)
    $conn->query("DELETE FROM announcement_comments WHERE announcement_id = $id");   // comments
    foreach ($conn->query("SELECT poll_id FROM announcement_polls WHERE announcement_id = $id") as $pr) {   // poll
        $pid = (int) $pr['poll_id'];
        $conn->query("DELETE FROM announcement_poll_votes WHERE poll_id = $pid");
        $conn->query("DELETE FROM announcement_poll_options WHERE poll_id = $pid");
    }
    $conn->query("DELETE FROM announcement_polls WHERE announcement_id = $id");
    $st = $conn->prepare('DELETE FROM announcement_tb WHERE announcement_id = ?');
    $st->bind_param('i', $id);
    $st->execute();
    $st->close();
    $deleteFiles($old);
    require_once __DIR__ . '/../../shared/helpers/notifications.php';
    notif_delete_ref($conn, 'announcement', $id);                                    // bell: alisin na rin
    an_json(['success' => true, 'message' => 'Announcement deleted.', 'html' => $feed()]);
}

an_json(['success' => false, 'message' => 'Unknown action.'], 400);
