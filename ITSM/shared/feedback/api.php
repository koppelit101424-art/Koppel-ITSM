<?php
/*
 * ============================================================================
 *  FEEDBACK - API (AJAX; user + admin)
 * ============================================================================
 *  ANO ITO : USER  : submit | mine | get | reply | confirm (naayos na ba)
 *            ADMIN : list | aget | update | message (reply / note)
 *            DEV   : gh_info | gh_draft | gh_create | gh_link | gh_unlink | gh_refresh | gh_state
 *            GET ?file=ID -> screenshot / attachment (may-ari o admin lang)
 *  GAMIT   : POST index.php?ajax=feedback  action=...
 *  DATA    : lib.php, github.php
 *  OUTPUT  : JSON { success, message?, ... }
 * ============================================================================
 */
if (!isset($conn)) {
    include_once ITSM_PORTAL === 'admin' ? __DIR__ . '/../../includes/db.php' : __DIR__ . '/../../user/includes/db.php';
}
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/github.php';
require_once __DIR__ . '/../helpers/consult.php';   // consult_clean_target(): target ng marka (mark_anchor.js)
while (ob_get_level() > 0) ob_end_clean();
$out = static function (array $d, int $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$fail = static fn(string $m, int $code = 422, array $errors = []) => $out(['success' => false, 'message' => $m, 'errors' => $errors], $code);

$me = (int) ($_SESSION['user_id'] ?? 0);
if ($me <= 0) $fail('Your session has expired. Please log in again.', 401);
fb_schema($conn);
$portal = fb_is_admin() ? 'admin' : 'user';
$canView = fb_can($conn, 'afeedback.view');
$row = static function (int $id) use ($conn): ?array { return $id > 0 ? (fb_rows($conn, 'f.feedback_id = ' . $id, 1)[0] ?? null) : null; };

/* ---------- FILE ---------- */
if (isset($_GET['file'])) {
    $GLOBALS['ITSM_LOG']['handled'] = true;
    $f = $conn->query('SELECT x.*, f.user_id FROM feedback_file_tb x JOIN feedback_tb f ON f.feedback_id = x.feedback_id WHERE x.file_id = ' . (int) $_GET['file'])->fetch_assoc();
    $path = $f ? __DIR__ . '/../../uploads/feedback/' . basename($f['file_path']) : '';
    if (!$f || !($canView || (int) $f['user_id'] === $me) || !is_file($path)) { http_response_code(404); exit('File not found.'); }
    $inline = in_array($f['mime'], ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'], true);
    header('Content-Type: ' . ($inline ? $f['mime'] : 'application/octet-stream'));
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; sandbox");
    header('Cache-Control: private, max-age=3600');
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $f['file_name']) . '"');
    readfile($path);
    exit;
}
/* ---------- MARKA ("Show on page"): GET ?mark=ID -> kahon + comment (may-ari o admin lang) ---------- */
if (isset($_GET['mark'])) {
    fb_mark_schema($conn);
    $m = $conn->query('SELECT m.*, f.user_id, f.title FROM feedback_mark_tb m JOIN feedback_tb f ON f.feedback_id = m.feedback_id WHERE m.mark_id = ' . (int) $_GET['mark'])->fetch_assoc();
    if (!$m || !($canView || (int) $m['user_id'] === $me)) $fail('This mark was not found.', 404);
    $all = $conn->query('SELECT mark_id FROM feedback_mark_tb WHERE feedback_id = ' . (int) $m['feedback_id'] . ' ORDER BY mark_id')->fetch_all();
    $no = array_search((int) $m['mark_id'], array_map(static fn($x) => (int) $x[0], $all), true);
    $out(['success' => true, 'mark' => ['id' => (int) $m['mark_id'], 'no' => $no + 1, 'of' => count($all), 'ref' => fb_ref((int) $m['feedback_id']),
          'feedback_id' => (int) $m['feedback_id'], 'title' => fb_utf8($m['title']), 'context' => fb_utf8($m['context']), 'anchor' => (string) ($m['anchor'] ?? ''),
          'target' => json_decode((string) ($m['target'] ?? ''), true) ?: null, 'comment' => fb_utf8($m['comment']),
          'x' => (int) $m['box_x'], 'y' => (int) $m['box_y'], 'w' => (int) $m['box_w'], 'h' => (int) $m['box_h'], 'vw' => (int) $m['view_w']]]);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $fail('Invalid request.', 405);
if (empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) $fail('The files are too large. Please remove some and try again.', 413);
$action = (string) ($_POST['action'] ?? '');
$txt = static fn(string $k, int $max): string => mb_substr(trim(str_replace("\r\n", "\n", (string) ($_POST[$k] ?? ''))), 0, $max + 1);
$id  = (int) ($_POST['id'] ?? 0);

/* ======================= USER ======================= */
if ($action === 'submit') {
    $type = (string) ($_POST['type'] ?? '');
    $title = preg_replace('/\s+/u', ' ', $txt('title', 150));
    $details = $txt('details', 4000);
    $expected = $txt('expected', 2000);
    $impact = (string) ($_POST['impact'] ?? '');
    $area = (string) ($_POST['area'] ?? '');
    $e = [];
    if (!isset(fb_types()[$type]))                          $e['type'] = 'Choose what your message is about.';
    if ($title === '' || mb_strlen($title) < 5)             $e['title'] = 'Write a short title (at least 5 characters).';
    elseif (mb_strlen($title) > 150)                        $e['title'] = 'The title is too long (max 150 characters).';
    if (mb_strlen($details) < 10)                           $e['details'] = 'Please tell us a little more (at least 10 characters).';
    elseif (mb_strlen($details) > 4000)                     $e['details'] = 'This is too long (max 4,000 characters).';
    if (mb_strlen($expected) > 2000)                        $e['expected'] = 'This is too long (max 2,000 characters).';
    if ($type === 'bug' && !isset(fb_impacts()[$impact]))   $e['impact'] = 'Choose how this affects your work.';
    if (!in_array($area, fb_areas($portal), true))          $e['area'] = 'Choose where it happened.';
    if ($type !== 'bug') { $impact = ''; $expected = ''; }
    // Mga file: lahat ay sinusuri bago mag-save
    $files = [];
    foreach ((array) ($_FILES['files']['name'] ?? []) as $i => $name) {
        $err = $_FILES['files']['error'][$i];
        if ($err === UPLOAD_ERR_NO_FILE) continue;
        $tmp = $_FILES['files']['tmp_name'][$i];
        $ext = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));
        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($tmp) || $_FILES['files']['size'][$i] > FB_MAX_SIZE) { $e['files'] = 'Each file must be 10 MB or smaller.'; break; }
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        $okMime = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'pdf' => 'application/pdf'];
        if (!isset($okMime[$ext]) || $okMime[$ext] !== $mime) { $e['files'] = 'Only images (JPG, PNG, GIF, WEBP) and PDF files can be added.'; break; }
        $files[] = [$tmp, mb_substr(basename((string) $name), 0, 200), $ext, $mime];
    }
    if (count($files) > FB_MAX_FILES) $e['files'] = 'You can add up to ' . FB_MAX_FILES . ' files.';
    // Marka sa page (Mark on the page): hanggang 20
    $marks = [];
    $rawM = json_decode((string) ($_POST['marks'] ?? '[]'), true);
    foreach (is_array($rawM) ? array_slice($rawM, 0, 20) : [] as $mk) {
        if (!is_array($mk)) continue;
        $n = static fn($k, $lo, $hi) => max($lo, min($hi, (int) round((float) ($mk[$k] ?? 0))));
        $marks[] = [mb_substr(preg_replace('~[^a-z0-9_/]~', '', (string) ($mk['page_key'] ?? '')), 0, 120), mb_substr(trim((string) ($mk['page_title'] ?? '')), 0, 150),
                    mb_substr((string) ($mk['url'] ?? ''), 0, 500), mb_substr(trim((string) ($mk['context'] ?? '')), 0, 150),
                    preg_match('/^modal:.{1,110}$/u', (string) ($mk['anchor'] ?? '')) ? mb_substr((string) $mk['anchor'], 0, 120) : '',
                    consult_clean_target(json_encode($mk['target'] ?? null)),     // nakadikit sa element (mark_anchor.js)
                    $n('x', -2000, 20000), $n('y', -2000, 200000), $n('w', 8, 20000), $n('h', 8, 200000), $n('vw', 0, 20000), mb_substr(trim((string) ($mk['comment'] ?? '')), 0, 1000)];
    }
    if ($marks) fb_mark_schema($conn);                                   // DDL bago ang transaction
    if ($e) $fail(reset($e), 422, $e);
    if ((int) $conn->query("SELECT COUNT(*) FROM feedback_tb WHERE user_id = $me AND created_at > NOW() - INTERVAL 1 HOUR")->fetch_row()[0] >= 10)
        $fail('You have sent many messages in the last hour. Please try again later.', 429);

    // Kusang isinasama (ipinapakita sa user bago ipadala)
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    $browser = preg_match('~(Edg|OPR|Firefox|Chrome|Version)/([\d]+)~', $ua, $m) ? (['Edg' => 'Edge', 'OPR' => 'Opera', 'Version' => 'Safari'][$m[1]] ?? $m[1]) . ' ' . $m[2] : 'Unknown';
    if (strpos($ua, 'Edg/') !== false && preg_match('~Edg/(\d+)~', $ua, $m)) $browser = 'Edge ' . $m[1];
    $os = strpos($ua, 'Android') !== false ? 'Android' : (preg_match('~iPhone|iPad~', $ua) ? 'iOS' : (strpos($ua, 'Windows') !== false ? 'Windows' : (strpos($ua, 'Mac OS') !== false ? 'macOS' : (strpos($ua, 'Linux') !== false ? 'Linux' : 'Unknown'))));
    $page = (string) ($_POST['from'] ?? '');
    $ctx = json_encode(['portal' => $portal, 'page' => preg_match('~^[a-z_/]{1,60}$~', $page) ? $page : '', 'browser' => $browser, 'os' => $os,
                        'viewport' => preg_match('~^\d{2,5}x\d{2,5}$~', (string) ($_POST['viewport'] ?? '')) ? $_POST['viewport'] : '']);
    $sev = fb_impacts()[$impact][1] ?? '';
    $dir = __DIR__ . '/../../uploads/feedback/';
    if ($files && !is_dir($dir) && !@mkdir($dir, 0775, true)) $fail('The files could not be saved. Please try again without them.', 500);
    $moved = [];
    $mode = (new mysqli_driver())->report_mode;
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    try {
        $conn->begin_transaction();
        $s = $conn->prepare('INSERT INTO feedback_tb (user_id, type, title, details, expected, impact, area, context_json, severity) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $s->bind_param('issssssss', $me, $type, $title, $details, $expected, $impact, $area, $ctx, $sev);
        $s->execute();
        $id = (int) $s->insert_id;
        if ($marks) {
            $sm = $conn->prepare('INSERT INTO feedback_mark_tb (feedback_id, portal, page_key, page_title, url, context, anchor, target, box_x, box_y, box_w, box_h, view_w, comment) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($marks as [$pk, $pt, $url, $cx, $an, $tg, $mx, $my, $mw, $mh, $vw, $cm]) {
                if (!preg_match('~^index\.php\?~', $url)) $url = 'index.php?page=' . $pk;   // sariling page lang (walang ibang host)
                $sm->bind_param('isssssssiiiiis', $id, $portal, $pk, $pt, $url, $cx, $an, $tg, $mx, $my, $mw, $mh, $vw, $cm);
                $sm->execute();
            }
        }
        $s = $conn->prepare('INSERT INTO feedback_file_tb (feedback_id, file_name, file_path, mime) VALUES (?, ?, ?, ?)');
        foreach ($files as [$tmp, $name, $ext, $mime]) {
            $new = bin2hex(random_bytes(20)) . '.' . $ext;
            if (!move_uploaded_file($tmp, $dir . $new)) throw new RuntimeException('file');
            $moved[] = $dir . $new;
            $s->bind_param('isss', $id, $name, $new, $mime);
            $s->execute();
        }
        $conn->commit();
    } catch (Throwable $x) {
        $conn->rollback();
        foreach ($moved as $p) @unlink($p);
        if (function_exists('log_system')) log_system('error', 'feedback_submit', 'Feedback was not saved: ' . $x->getMessage(), [], 'feedback');
        $fail('Your message could not be sent. Please try again.', 500);
    }
    mysqli_report($mode);
    $who = trim((string) ($_SESSION['fullname'] ?? '')) ?: 'A user';
    notif_push($conn, fb_staff($conn), 'fb_new', $id, $me, fb_ref($id) . ' · ' . $title, $who . ' sent: ' . fb_types()[$type][3]);
    if (function_exists('log_activity')) log_activity('add', 'feedback', 'sent feedback ' . fb_ref($id) . ' (' . fb_types()[$type][3] . ')', ['feedback_id' => $id]);
    $out(['success' => true, 'message' => 'Thank you! We received your message.', 'item' => fb_for_user($row($id))]);
}

if ($action === 'mine') $out(['success' => true, 'items' => array_map('fb_for_user', fb_rows($conn, 'f.user_id = ' . $me, 200))]);

if (in_array($action, ['get', 'reply', 'confirm'], true)) {
    $r = $row($id);
    if (!$r || (int) $r['user_id'] !== $me) $fail('This report was not found.', 404);
    if ($action === 'reply' || $action === 'confirm') {
        $body = $txt('body', 2000);
        if (mb_strlen($body) > 2000) $fail('The message is too long (max 2,000 characters).');
        if ($action === 'reply' && $body === '') $fail('Write a message first.');
        if ($action === 'confirm') {
            if ($r['status'] !== 'resolved') $fail('This report is not marked as done.');
            $ok = !empty($_POST['ok']);
            if (!$ok) $conn->query("UPDATE feedback_tb SET status = 'triaged' WHERE feedback_id = $id");
            fb_message($conn, $id, $me, 'event', $ok ? 'Confirmed that this is working now.' : 'Said that this is still happening.');
        }
        if ($body !== '') fb_message($conn, $id, $me, 'reply', $body);
        $note = $action === 'reply' ? 'replied' : (!empty($ok) ? 'confirmed it is working' : 'said it is still happening');
        notif_push($conn, (int) $r['assigned_to'] ? [(int) $r['assigned_to']] : fb_staff($conn), 'fb_new', $id, $me, fb_ref($id) . ' · ' . $r['title'], (trim((string) ($_SESSION['fullname'] ?? '')) ?: 'The reporter') . ' ' . $note);
        $r = $row($id);
    }
    $out(['success' => true, 'item' => fb_for_user($r), 'details' => $r['details'], 'expected' => (string) $r['expected'], 'impact' => fb_impacts()[$r['impact']][0] ?? '',
          'files' => fb_files($conn, $id), 'marks' => fb_marks($conn, $id), 'messages' => fb_messages($conn, $id, false),
          'confirmed' => !empty($r['confirmed'])]);
}

/* ======================= ADMIN / DEV ======================= */
if (!$canView) $fail('You do not have permission to do this.', 403);
$need = static function (string $k) use ($conn, $fail) { if (!fb_can($conn, $k)) $fail("You don't have permission to do this.", 403); };
$full = static function (int $id) use ($conn, $row): array {
    $r = $row($id);
    return ['success' => true, 'item' => fb_for_admin($r), 'details' => $r['details'], 'expected' => (string) $r['expected'], 'impact' => fb_impacts()[$r['impact']][0] ?? '',
            'context' => json_decode((string) $r['context_json'], true) ?: [], 'files' => fb_files($conn, $id), 'marks' => fb_marks($conn, $id), 'messages' => fb_messages($conn, $id, true),
            'repo' => fb_gh_config()['repo'], 'gh_checked' => fb_when($r['gh_checked'])];
};
if ($action === 'list') $out(['success' => true, 'items' => array_map('fb_for_admin', fb_rows($conn))]);

/*
 * SHOW ON PAGE mula sa ADMIN, para sa markang ginawa sa USER PORTAL:
 * hiwalay ang session ng dalawang portal, kaya binubuksan ang user portal
 * BILANG ang nag-report ("View as", read-only; shared/helpers/impersonate.php),
 * diretso sa page + pop-up ng marka (?fb_mark=). Sa parehong portal: diretsong link.
 */
if ($action === 'mark_open') {
    fb_mark_schema($conn);
    $mk = $conn->query('SELECT m.mark_id, m.portal, m.page_key, m.url, f.user_id FROM feedback_mark_tb m JOIN feedback_tb f ON f.feedback_id = m.feedback_id WHERE m.mark_id = ' . (int) ($_POST['mark'] ?? 0))->fetch_assoc();
    if (!$mk) $fail('This mark was not found.', 404);
    $url = preg_match('~^index\.php\?~', (string) $mk['url']) ? (string) $mk['url'] : 'index.php?page=' . $mk['page_key'];
    $url .= '&fb_mark=' . (int) $mk['mark_id'];
    if ($mk['portal'] === $portal) $out(['success' => true, 'go' => $url]);
    require_once __DIR__ . '/../helpers/impersonate.php';
    if ($portal !== 'admin' || $mk['portal'] !== 'user' || strcasecmp((string) ($_SESSION['user_type'] ?? ''), 'admin') !== 0 || itsm_imp_active())
        $fail('This mark is in the ' . $mk['portal'] . ' portal. Open it there.', 409);
    $u = $conn->query('SELECT user_id, fullname, user_type, is_active FROM user_tb WHERE user_id = ' . (int) $mk['user_id'])->fetch_assoc();
    $fbId = (int) ($conn->query('SELECT feedback_id FROM feedback_mark_tb WHERE mark_id = ' . (int) $mk['mark_id'])->fetch_row()[0] ?? 0);
    if (!$u || (int) $u['is_active'] !== 1) $fail('The person who reported this can no longer sign in, so their view cannot be opened.', 409);
    $token = itsm_imp_token($conn, ['id' => $me, 'name' => (string) ($_SESSION['fullname'] ?? 'Admin'), 'type' => 'admin'], (int) $u['user_id'],
                            ['label' => (string) $u['fullname'], 'user_type' => (string) $u['user_type'],
                             'back' => 'feedback&open=' . (int) $fbId]);   // Exit -> balik sa issue
    if (!$token) $fail('Could not open their view. Please try again.', 500);
    if (function_exists('log_activity')) log_activity('view_as', 'feedback', 'opened the User portal as ' . $u['fullname'] . ' (read-only) to see a mark of ' . fb_ref($fbId), ['mark_id' => (int) $mk['mark_id']]);
    $out(['success' => true, 'go' => '../user/' . $url . '&imp=' . $token, 'as' => (string) $u['fullname']]);
}
$r = $row($id);
if ($action === 'gh_info') $out(['success' => true, 'info' => fb_gh_info()]);
if (!$r) $fail('This report was not found.', 404);
$ref = fb_ref($id);
$done = static function (string $m = '') use ($out, $full, $id) { $out($full($id) + ['message' => $m]); };

if ($action === 'aget') $done();

if ($action === 'update') {
    $need('afeedback.manage');
    $n = [];
    foreach (['type' => array_keys(fb_types()), 'status' => array_keys(fb_statuses()), 'severity' => array_merge([''], array_keys(fb_severities())), 'priority' => array_merge([''], fb_priorities()), 'area' => fb_areas('admin')] as $k => $ok) {
        if (!isset($_POST[$k])) continue;
        $v = (string) $_POST[$k];
        if (!in_array($v, $ok, true)) $fail('Choose a valid ' . ($k === 'area' ? 'component' : $k) . '.');
        if ($v !== (string) $r[$k]) $n[$k] = $v;
    }
    if (isset($_POST['assigned_to'])) {
        $a = (int) $_POST['assigned_to'];
        if ($a && !in_array($a, fb_staff($conn), true)) $fail('Choose a valid assignee.');
        if ($a !== (int) $r['assigned_to']) $n['assigned_to'] = $a ?: null;
    }
    if (isset($_POST['duplicate_of'])) {
        $dup = (int) preg_replace('/\D/', '', (string) $_POST['duplicate_of']);
        if (($n['status'] ?? $r['status']) !== 'duplicate') $dup = 0;
        elseif (!$dup || $dup === $id || !$row($dup)) $fail('Enter the reference of the original report, e.g. FB-00012.');
        if ($dup !== (int) $r['duplicate_of']) $n['duplicate_of'] = $dup ?: null;
    }
    if (!$n) $fail('Nothing was changed.');
    $set = implode(', ', array_map(static fn($k) => "`$k` = ?", array_keys($n)));
    $val = array_values($n);
    $val[] = $id;
    $s = $conn->prepare("UPDATE feedback_tb SET $set WHERE feedback_id = ?");
    if (!$s || !$s->bind_param(str_repeat('s', count($val)), ...$val) || !$s->execute()) $fail('The changes could not be saved.', 500);
    $lbl = static function (string $k, $v) use ($conn) {
        if ($k === 'status') return fb_statuses()[$v][1];
        if ($k === 'type') return fb_types()[$v][3];
        if ($k === 'assigned_to') return $v ? (string) ($conn->query('SELECT fullname FROM user_tb WHERE user_id = ' . (int) $v)->fetch_row()[0] ?? '') : 'Unassigned';
        if ($k === 'duplicate_of') return $v ? fb_ref((int) $v) : 'None';
        return $v === '' ? 'None' : ucfirst((string) $v);
    };
    $log = [];
    foreach ($n as $k => $v) $log[] = ucwords(str_replace('_', ' ', $k === 'area' ? 'component' : $k)) . ': ' . $lbl($k, $v);
    fb_message($conn, $id, $me, 'log', implode("\n", fb_utf8($log)));
    if (isset($n['status'])) {                                       // sa user: simpleng salita
        $word = fb_statuses()[$n['status']][0];
        fb_message($conn, $id, $me, 'event', 'Status: ' . $word);
        if ($word !== fb_statuses()[$r['status']][0]) notif_push($conn, [(int) $r['user_id']], 'fb_update', $id, $me, $ref . ' · ' . $r['title'], 'Your report is now: ' . $word);
    }
    if (!empty($n['assigned_to'])) notif_push($conn, [(int) $n['assigned_to']], 'fb_new', $id, $me, $ref . ' · ' . $r['title'], 'This report was assigned to you');
    if (function_exists('log_activity')) log_activity('edit', 'feedback', 'updated ' . $ref . ' (' . implode('; ', $log) . ')', ['feedback_id' => $id]);
    $done('Changes saved.');
}
if ($action === 'message') {
    $need('afeedback.manage');
    $kind = ($_POST['kind'] ?? '') === 'note' ? 'note' : 'reply';
    $body = $txt('body', 4000);
    if ($body === '') $fail('Write a message first.');
    if (mb_strlen($body) > 4000) $fail('The message is too long (max 4,000 characters).');
    fb_message($conn, $id, $me, $kind, $body);
    if ($kind === 'reply') notif_push($conn, [(int) $r['user_id']], 'fb_update', $id, $me, $ref . ' · ' . $r['title'], 'The IT team replied to your report');
    $done($kind === 'reply' ? 'Reply sent.' : 'Note added.');
}

/* ---------- GITHUB ---------- */
$need('afeedback.repo');
$saveGh = static function (?int $no, string $state) use ($conn, $id) {
    $s = $conn->prepare('UPDATE feedback_tb SET gh_number = ?, gh_state = ?, gh_checked = NOW() WHERE feedback_id = ?');
    $s->bind_param('isi', $no, $state, $id);
    $s->execute();
};
if ($action === 'gh_draft') $out(['success' => true, 'draft' => fb_gh_draft($conn, $r), 'info' => fb_gh_info()]);
if ($action === 'gh_create') {
    if ((int) $r['gh_number']) $fail('This report already has a GitHub issue.');
    $title = fb_gh_clean($conn, preg_replace('/\s+/u', ' ', $txt('title', 200)));
    $body  = fb_gh_clean($conn, $txt('body', 12000));
    $label = in_array($_POST['label'] ?? '', ['bug', 'enhancement', 'question', 'documentation'], true) ? $_POST['label'] : '';
    if ($title === '' || $body === '') $fail('Enter the issue title and description.');
    $info = fb_gh_info();
    if (!$info['connected']) $fail($info['error'] ?: 'GitHub is not connected.');
    if ($info['public'] && empty($_POST['public_ok'])) $fail('Confirm that the text can be read by anyone on the internet.');
    $lock = $conn->query("SELECT GET_LOCK('itsm_fb_gh_$id', 0)");
    if (!$lock || (int) $lock->fetch_row()[0] !== 1) $fail('This issue is already being created.');
    [$no, $state, $err] = fb_gh_create($id, $title, $body, $label);
    if ($no) { $saveGh($no, $state); fb_message($conn, $id, $me, 'log', 'GitHub issue: #' . $no); }
    $conn->query("DO RELEASE_LOCK('itsm_fb_gh_$id')");
    if (!$no) {
        if (function_exists('log_system')) log_system('warning', 'feedback_github', 'GitHub issue was not created for ' . $ref . ': ' . $err, [], 'feedback');
        $fail($err . ' Nothing was lost; you can try again.', 502);
    }
    if (function_exists('log_activity')) log_activity('add', 'feedback', 'created GitHub issue #' . $no . ' for ' . $ref, ['feedback_id' => $id]);
    $done('GitHub issue #' . $no . ' created.');
}
if ($action === 'gh_link') {                                          // gawa na sa GitHub: ikabit ang numero
    $no = (int) preg_replace('~^.*?(\d+)/?$~', '$1', trim((string) ($_POST['number'] ?? '')));
    if ($no < 1) $fail('Enter the issue number, e.g. 12.');
    $state = 'open';
    if (fb_gh_config()['token'] !== '') { [$state, $err] = fb_gh_issue($no); if ($err !== '') $fail($err); }
    $saveGh($no, $state);
    fb_message($conn, $id, $me, 'log', 'GitHub issue linked: #' . $no);
    $done('Linked to issue #' . $no . '.');
}
if (!(int) $r['gh_number']) $fail('This report has no GitHub issue yet.');
if ($action === 'gh_unlink') { $saveGh(null, ''); fb_message($conn, $id, $me, 'log', 'GitHub issue unlinked: #' . (int) $r['gh_number']); $done('Unlinked. The issue on GitHub was not changed.'); }
if ($action === 'gh_refresh') {
    [$state, $err] = fb_gh_issue((int) $r['gh_number']);
    if ($err !== '') $fail($err);
    $saveGh((int) $r['gh_number'], $state);
    $done('GitHub status: ' . ucfirst($state) . '.');
}
if ($action === 'gh_state') {
    $to = ($_POST['to'] ?? '') === 'open' ? 'open' : 'closed';
    if (($err = fb_gh_set_state((int) $r['gh_number'], $to)) !== '') $fail($err);
    $saveGh((int) $r['gh_number'], $to);
    fb_message($conn, $id, $me, 'log', 'GitHub issue #' . (int) $r['gh_number'] . ': ' . $to);
    $done('Issue ' . ($to === 'open' ? 'reopened' : 'closed') . ' on GitHub.');
}
$fail('Invalid request.', 400);
