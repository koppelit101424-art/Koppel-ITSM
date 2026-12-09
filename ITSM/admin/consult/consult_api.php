<?php
/*
 * ============================================================================
 *  SYSTEM CONSULTATIONS - AJAX (admin lang)
 * ============================================================================
 *  ANO ITO : Data ng System Consultations page at ng Consultation mode.
 *              consult_list        GET                    -> listahan (+ bilang ng notes)
 *              consult_get         GET  id                -> detalye + notes (bawat page)
 *              consult_meta        GET                    -> users, versions, types (para sa form)
 *              consult_save        POST id?, fields...    -> gawa / baguhin
 *              consult_status      POST id, status        -> Scheduled / Ongoing / Completed / Cancelled
 *              consult_delete      POST id                -> burahin (pati notes)
 *              consult_start       POST id                -> pasok sa Consultation mode
 *              consult_exit        POST                   -> labas
 *              consult_notes       GET  page_key          -> notes ng aktibong konsultasyon sa page na ito
 *              consult_note_save   POST id?, page_key, page_title, url, context, x, y, w, h, vw, comment, tag
 *              consult_note_status POST id, status (open|resolved)
 *              consult_note_delete POST id
 *            Pinapayagan ng harang ng Consultation mode ang lahat ng consult_*.
 *  GAMIT   : admin/index.php $ajax_endpoints ; assets/js/consultations.js, consult_mode.js
 *  DATA    : consult_tb, consult_note_tb (shared/helpers/consult.php), user_tb,
 *            shared/helpers/changelog.php (mga version)
 *  OUTPUT  : JSON { success, message?, ... }
 * ============================================================================
 */
if (!isset($conn)) include __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../shared/helpers/consult.php';
mysqli_report(MYSQLI_REPORT_OFF);

$json = static function (int $code, array $d): void {
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
if (strcasecmp((string) ($_SESSION['user_type'] ?? ''), 'admin') !== 0) $json(403, ['success' => false, 'message' => 'Only admins can use System Consultations.']);
if (!consult_schema($conn)) $json(500, ['success' => false, 'message' => 'The consultation tables could not be created.']);

$action = (string) ($_GET['ajax'] ?? '');
$post   = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$me     = (int) ($_SESSION['user_id'] ?? 0);
$in     = static fn(string $k, int $max = 0) => $max ? mb_substr(trim((string) ($_POST[$k] ?? '')), 0, $max) : trim((string) ($_POST[$k] ?? ''));
$needPost = static function () use ($post, $json) { if (!$post) $json(405, ['success' => false, 'message' => 'Invalid request.']); };
$log = static function (string $act, string $msg, array $ctx = []) { if (function_exists('log_activity')) log_activity($act, 'consultations', $msg, $ctx); };

/* Isang konsultasyon (array para sa JS) */
$row = static function (array $r): array {
    $att = json_decode((string) ($r['attendees'] ?? ''), true);
    return [
        'id' => (int) $r['consult_id'], 'code' => (string) $r['code'], 'title' => (string) $r['title'],
        'type' => (string) $r['consult_type'], 'type_label' => consult_types()[$r['consult_type']] ?? ucfirst((string) $r['consult_type']),
        'date' => (string) $r['consult_date'], 'date_label' => date('M j, Y', strtotime((string) $r['consult_date'])),
        'time_start' => $r['time_start'] ? substr((string) $r['time_start'], 0, 5) : '', 'time_end' => $r['time_end'] ? substr((string) $r['time_end'], 0, 5) : '',
        'version' => (string) $r['system_version'], 'environment' => (string) $r['environment'],
        'facilitator_id' => (int) $r['facilitator_id'], 'facilitator' => (string) ($r['facilitator'] ?? ''),
        'attendees' => is_array($att) ? $att : [],
        'agenda' => (string) $r['agenda'], 'summary' => (string) $r['summary'], 'action_items' => (string) $r['action_items'],
        'status' => (string) $r['status'], 'status_label' => consult_statuses()[$r['status']] ?? ucfirst((string) $r['status']),
        'notes_open' => (int) ($r['n_open'] ?? 0), 'notes_resolved' => (int) ($r['n_done'] ?? 0),
        'created_by' => (string) ($r['creator'] ?? ''), 'created_at' => (string) $r['created_at'],
    ];
};
$baseSql = "SELECT c.*, f.fullname facilitator, u.fullname creator,
                   (SELECT COUNT(*) FROM consult_note_tb n WHERE n.consult_id = c.consult_id AND n.status = 'open') n_open,
                   (SELECT COUNT(*) FROM consult_note_tb n WHERE n.consult_id = c.consult_id AND n.status = 'resolved') n_done
              FROM consult_tb c LEFT JOIN user_tb f ON f.user_id = c.facilitator_id LEFT JOIN user_tb u ON u.user_id = c.created_by";
$getOne = static function (int $id) use ($conn, $baseSql, $row): ?array {
    $st = $conn->prepare($baseSql . ' WHERE c.consult_id = ?');
    $st->bind_param('i', $id);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    return $r ? $row($r) : null;
};
$noteRow = static fn(array $n) => [
    'id' => (int) $n['note_id'], 'page_key' => (string) $n['page_key'], 'page_title' => (string) $n['page_title'], 'url' => (string) $n['url'],
    'context' => (string) $n['context'], 'anchor' => (string) ($n['anchor'] ?? ''), 'target' => json_decode((string) ($n['target'] ?? ''), true) ?: null, 'x' => (int) $n['box_x'], 'y' => (int) $n['box_y'], 'w' => (int) $n['box_w'], 'h' => (int) $n['box_h'],
    'vw' => (int) $n['view_w'], 'comment' => (string) $n['comment'], 'tag' => (string) $n['tag'], 'status' => (string) $n['status'],
    'by' => (string) ($n['author'] ?? ''), 'mine' => (int) $n['created_by'] === (int) ($_SESSION['user_id'] ?? 0),
    'at' => date('M j, Y g:i A', strtotime((string) $n['created_at'])),
];

// ============================================================================
//  LISTAHAN / DETALYE / META
// ============================================================================
if ($action === 'consult_list') {
    $res = $conn->query($baseSql . ' ORDER BY c.consult_date DESC, c.consult_id DESC');
    $json(200, ['success' => true, 'items' => array_map($row, $res ? $res->fetch_all(MYSQLI_ASSOC) : []), 'active' => consult_active()]);
}
if ($action === 'consult_get') {
    $c = $getOne((int) ($_GET['id'] ?? 0));
    if (!$c) $json(404, ['success' => false, 'message' => 'This consultation was not found.']);
    $st = $conn->prepare('SELECT n.*, u.fullname author FROM consult_note_tb n LEFT JOIN user_tb u ON u.user_id = n.created_by WHERE n.consult_id = ? ORDER BY n.page_title, n.box_y, n.note_id');
    $st->bind_param('i', $c['id']);
    $st->execute();
    $json(200, ['success' => true, 'item' => $c, 'notes' => array_map($noteRow, $st->get_result()->fetch_all(MYSQLI_ASSOC))]);
}
if ($action === 'consult_meta') {
    $users = [];
    $res = $conn->query('SELECT user_id, fullname, department, position FROM user_tb WHERE is_active = 1 ORDER BY fullname');
    while ($res && $u = $res->fetch_assoc()) $users[] = ['id' => (int) $u['user_id'], 'name' => (string) $u['fullname'], 'dept' => (string) $u['department'], 'pos' => (string) $u['position']];
    $versions = [];
    if (is_file(__DIR__ . '/../../shared/helpers/changelog.php')) {
        require_once __DIR__ . '/../../shared/helpers/changelog.php';
        foreach (changelog_load() as $v) if (!empty($v['version'])) $versions[] = (string) $v['version'];
    }
    require_once __DIR__ . '/../../shared/deploy/slot.php';
    $env = strpos(__DIR__, 'staging') !== false ? 'staging' : (function_exists('itsm_slot') ? 'production-' . itsm_slot() : 'production');
    $json(200, ['success' => true, 'users' => $users, 'versions' => array_values(array_unique($versions)), 'environment' => $env,
                'types' => consult_types(), 'statuses' => consult_statuses(), 'tags' => consult_tags(), 'next_code' => consult_next_code($conn), 'me' => $me]);
}

// ============================================================================
//  GAWA / BAGUHIN / STATUS / BURA
// ============================================================================
if ($action === 'consult_save') {
    $needPost();
    $id = (int) ($_POST['id'] ?? 0);
    $f = ['title' => $in('title', 150), 'type' => $in('type', 30), 'date' => $in('date', 10), 'ts' => $in('time_start', 5), 'te' => $in('time_end', 5),
          'version' => $in('version', 30), 'env' => $in('environment', 30), 'fac' => (int) ($_POST['facilitator_id'] ?? 0),
          'agenda' => $in('agenda', 5000), 'summary' => $in('summary', 10000), 'actions' => $in('action_items', 5000), 'status' => $in('status', 12)];
    $err = [];
    if ($f['title'] === '') $err['title'] = 'Enter the topic of the consultation.';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['date']) || !strtotime($f['date'])) $err['date'] = 'Choose the consultation date.';
    if (!isset(consult_types()[$f['type']])) $err['type'] = 'Choose a type.';
    if (!isset(consult_statuses()[$f['status']])) $f['status'] = 'scheduled';
    foreach (['ts' => 'time_start', 'te' => 'time_end'] as $k => $name) if ($f[$k] !== '' && !preg_match('/^\d{2}:\d{2}$/', $f[$k])) $err[$name] = 'Use a valid time.';
    if ($f['ts'] !== '' && $f['te'] !== '' && $f['te'] < $f['ts']) $err['time_end'] = 'The end time is before the start time.';
    $att = json_decode((string) ($_POST['attendees'] ?? '[]'), true);
    $clean = [];
    foreach (is_array($att) ? array_slice($att, 0, 50) : [] as $a) {
        $nm = mb_substr(trim((string) ($a['name'] ?? '')), 0, 120);
        if ($nm !== '') $clean[] = ['id' => (int) ($a['id'] ?? 0), 'name' => $nm];
    }
    if ($err) $json(422, ['success' => false, 'message' => 'Please check the highlighted fields.', 'errors' => $err]);
    $attJ = json_encode($clean, JSON_UNESCAPED_UNICODE);
    $ts = $f['ts'] !== '' ? $f['ts'] : null; $te = $f['te'] !== '' ? $f['te'] : null; $fac = $f['fac'] ?: null;
    if ($id) {
        if (!$getOne($id)) $json(404, ['success' => false, 'message' => 'This consultation was not found.']);
        $st = $conn->prepare('UPDATE consult_tb SET title = ?, consult_type = ?, consult_date = ?, time_start = ?, time_end = ?, system_version = ?, environment = ?,
                              facilitator_id = ?, attendees = ?, agenda = ?, summary = ?, action_items = ?, status = ?, updated_at = NOW() WHERE consult_id = ?');
        $st->bind_param('sssssssisssssi', $f['title'], $f['type'], $f['date'], $ts, $te, $f['version'], $f['env'], $fac, $attJ, $f['agenda'], $f['summary'], $f['actions'], $f['status'], $id);
        if (!$st->execute()) $json(500, ['success' => false, 'message' => 'Could not save. Please try again.']);
        $c = $getOne($id);
        $log('edit', 'updated consultation ' . $c['code'] . ' "' . $c['title'] . '"', ['consult_id' => $id]);
        $json(200, ['success' => true, 'item' => $c, 'message' => $c['code'] . ' saved.']);
    }
    for ($try = 0; $try < 3; $try++) {                                // iwas doble ng code kapag sabay
        $code = consult_next_code($conn, $f['date']);
        $st = $conn->prepare('INSERT INTO consult_tb (code, title, consult_type, consult_date, time_start, time_end, system_version, environment, facilitator_id,
                              attendees, agenda, summary, action_items, status, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $st->bind_param('ssssssssisssssi', $code, $f['title'], $f['type'], $f['date'], $ts, $te, $f['version'], $f['env'], $fac, $attJ, $f['agenda'], $f['summary'], $f['actions'], $f['status'], $me);
        if ($st->execute()) {
            $c = $getOne((int) $conn->insert_id);
            $log('add', 'created consultation ' . $c['code'] . ' "' . $c['title'] . '"', ['consult_id' => $c['id']]);
            $json(200, ['success' => true, 'item' => $c, 'message' => $c['code'] . ' created.']);
        }
        if ($conn->errno !== 1062) break;
    }
    $json(500, ['success' => false, 'message' => 'Could not save. Please try again.']);
}
if ($action === 'consult_status') {
    $needPost();
    $id = (int) ($_POST['id'] ?? 0);
    $s  = (string) ($_POST['status'] ?? '');
    $c  = $getOne($id);
    if (!$c || !isset(consult_statuses()[$s])) $json(422, ['success' => false, 'message' => 'Invalid request.']);
    $st = $conn->prepare('UPDATE consult_tb SET status = ?, updated_at = NOW() WHERE consult_id = ?');
    $st->bind_param('si', $s, $id);
    $st->execute();
    $log('edit', 'set consultation ' . $c['code'] . ' to ' . consult_statuses()[$s], ['consult_id' => $id]);
    $json(200, ['success' => true, 'item' => $getOne($id), 'message' => $c['code'] . ' is now ' . consult_statuses()[$s] . '.']);
}
if ($action === 'consult_delete') {
    $needPost();
    $id = (int) ($_POST['id'] ?? 0);
    $c  = $getOne($id);
    if (!$c) $json(404, ['success' => false, 'message' => 'This consultation was not found.']);
    $conn->query('DELETE FROM consult_note_tb WHERE consult_id = ' . $id);
    $conn->query('DELETE FROM consult_tb WHERE consult_id = ' . $id);
    if ((int) (consult_active()['id'] ?? 0) === $id) unset($_SESSION['consult']);
    $log('delete', 'deleted consultation ' . $c['code'] . ' "' . $c['title'] . '" and its ' . ($c['notes_open'] + $c['notes_resolved']) . ' note(s)', ['consult_id' => $id]);
    $json(200, ['success' => true, 'message' => $c['code'] . ' deleted.']);
}

// ============================================================================
//  CONSULTATION MODE
// ============================================================================
if ($action === 'consult_start') {
    $needPost();
    if (!empty($_SESSION['imp'])) $json(409, ['success' => false, 'message' => 'Exit "View as" first.']);
    $c = $getOne((int) ($_POST['id'] ?? 0));
    if (!$c) $json(404, ['success' => false, 'message' => 'This consultation was not found.']);
    if (in_array($c['status'], ['completed', 'cancelled'], true)) $json(409, ['success' => false, 'message' => $c['code'] . ' is ' . strtolower($c['status_label']) . '. Reopen it first.']);
    if ($c['status'] === 'scheduled') $conn->query("UPDATE consult_tb SET status = 'ongoing', updated_at = NOW() WHERE consult_id = " . $c['id']);
    $_SESSION['consult'] = ['id' => $c['id'], 'code' => $c['code'], 'title' => $c['title'], 'started' => time()];
    $log('consult_start', 'started consultation mode for ' . $c['code'] . ' (nothing is saved while on)', ['consult_id' => $c['id']]);
    $json(200, ['success' => true, 'message' => 'Consultation mode is on. You can go anywhere; nothing is saved.', 'active' => $_SESSION['consult']]);
}
if ($action === 'consult_exit') {
    $needPost();
    $c = consult_active();
    unset($_SESSION['consult']);
    if ($c) $log('consult_exit', 'exited consultation mode for ' . $c['code'], ['consult_id' => $c['id']]);
    $json(200, ['success' => true, 'message' => 'Consultation mode is off.', 'id' => $c['id'] ?? 0]);
}

// ============================================================================
//  NOTES (kahon + comment) ng aktibong konsultasyon
// ============================================================================
$active = consult_active();
$noteFind = static function (int $id) use ($conn): ?array {
    $r = $conn->query('SELECT n.*, u.fullname author FROM consult_note_tb n LEFT JOIN user_tb u ON u.user_id = n.created_by WHERE n.note_id = ' . $id)->fetch_assoc();
    return $r ?: null;
};
if ($action === 'consult_notes') {
    $cid = (int) ($_GET['consult_id'] ?? ($active['id'] ?? 0));
    if (!$cid) $json(200, ['success' => true, 'notes' => [], 'pages' => []]);
    $key = (string) ($_GET['page_key'] ?? '');
    $st = $conn->prepare('SELECT n.*, u.fullname author FROM consult_note_tb n LEFT JOIN user_tb u ON u.user_id = n.created_by WHERE n.consult_id = ? AND n.page_key = ? ORDER BY n.box_y, n.note_id');
    $st->bind_param('is', $cid, $key);
    $st->execute();
    $notes = array_map($noteRow, $st->get_result()->fetch_all(MYSQLI_ASSOC));
    $pages = [];                                                     // iba pang page na may notes
    $st = $conn->prepare("SELECT page_key, MAX(page_title) t, MIN(url) u, SUM(status = 'open') o, COUNT(*) n FROM consult_note_tb WHERE consult_id = ? GROUP BY page_key ORDER BY t");
    $st->bind_param('i', $cid);
    $st->execute();
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $p) $pages[] = ['page_key' => $p['page_key'], 'title' => $p['t'], 'url' => $p['u'], 'open' => (int) $p['o'], 'total' => (int) $p['n']];
    $json(200, ['success' => true, 'notes' => $notes, 'pages' => $pages]);
}
if ($action === 'consult_note_save') {
    $needPost();
    if (!$active) $json(409, ['success' => false, 'message' => 'Consultation mode is off.']);
    $id = (int) ($_POST['id'] ?? 0);
    $comment = $in('comment', 4000);
    $tag = isset(consult_tags()[$_POST['tag'] ?? '']) ? (string) $_POST['tag'] : 'note';
    if ($comment === '') $json(422, ['success' => false, 'message' => 'Write a comment.', 'errors' => ['comment' => 'Write a comment.']]);
    if ($id) {
        $n = $noteFind($id);
        if (!$n || (int) $n['consult_id'] !== (int) $active['id']) $json(404, ['success' => false, 'message' => 'This note was not found.']);
        $st = $conn->prepare('UPDATE consult_note_tb SET comment = ?, tag = ?, updated_at = NOW() WHERE note_id = ?');
        $st->bind_param('ssi', $comment, $tag, $id);
        $st->execute();
        $json(200, ['success' => true, 'note' => $noteRow($noteFind($id)), 'message' => 'Note saved.']);
    }
    $g = static fn(string $k, int $lo, int $hi) => max($lo, min($hi, (int) round((float) ($_POST[$k] ?? 0))));
    $x = $g('x', -2000, 20000); $y = $g('y', -2000, 200000); $w = $g('w', 8, 20000); $h = $g('h', 8, 200000); $vw = $g('vw', 0, 20000);
    $pk = mb_substr((string) ($_POST['page_key'] ?? ''), 0, 120);
    $pt = $in('page_title', 150); $url = $in('url', 500); $ctx = $in('context', 150);
    $anc = preg_match('/^modal:.{1,110}$/u', (string) ($_POST['anchor'] ?? '')) ? mb_substr((string) $_POST['anchor'], 0, 120) : '';   // pop-up ('' = page)
    $tgt = consult_clean_target((string) ($_POST['target'] ?? ''));       // nakadikit sa element (mark_anchor.js)
    $cid = (int) $active['id'];
    $st = $conn->prepare('INSERT INTO consult_note_tb (consult_id, page_key, page_title, url, context, anchor, target, box_x, box_y, box_w, box_h, view_w, comment, tag, created_by)
                          VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $st->bind_param('issssssiiiiissi', $cid, $pk, $pt, $url, $ctx, $anc, $tgt, $x, $y, $w, $h, $vw, $comment, $tag, $me);
    if (!$st->execute()) $json(500, ['success' => false, 'message' => 'Could not save the note.']);
    $json(200, ['success' => true, 'note' => $noteRow($noteFind((int) $conn->insert_id)), 'message' => 'Note added.']);
}
if ($action === 'consult_note_status' || $action === 'consult_note_delete') {
    $needPost();
    $n = $noteFind((int) ($_POST['id'] ?? 0));
    if (!$n) $json(404, ['success' => false, 'message' => 'This note was not found.']);
    if ($action === 'consult_note_delete') {
        $conn->query('DELETE FROM consult_note_tb WHERE note_id = ' . (int) $n['note_id']);
        $json(200, ['success' => true, 'message' => 'Note deleted.']);
    }
    $s = ($_POST['status'] ?? '') === 'resolved' ? 'resolved' : 'open';
    $st = $conn->prepare('UPDATE consult_note_tb SET status = ?, updated_at = NOW() WHERE note_id = ?');
    $id = (int) $n['note_id'];
    $st->bind_param('si', $s, $id);
    $st->execute();
    $json(200, ['success' => true, 'note' => $noteRow($noteFind($id)), 'message' => $s === 'resolved' ? 'Marked as resolved.' : 'Reopened.']);
}

$json(400, ['success' => false, 'message' => 'Invalid request.']);
