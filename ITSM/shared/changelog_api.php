<?php
/*
 * ============================================================================
 *  CHANGE LOGS - API (AJAX; admin sa staging lang)
 * ============================================================================
 *  ANO ITO : Laman ng form, at pagpapasa ng Save / Delete sa worker. Hindi
 *            nakakasulat ang web sa code, kaya ang worker ng Control Panel ang
 *            gumagawa ng file (scripts/deploy/changelog_jobs.php).
 *  GAMIT   : POST index.php?ajax=changelog  do=get | save | delete | job
 *              get    version ('' = bago)
 *              save   version, is_new, base, title, user_title, update, date, time, body
 *              delete version, base
 *              job    id
 *  DATA    : shared/changelogs/ ; deploy/lib.php (permission: deploy.commit)
 *  OUTPUT  : JSON { success, message, errors?, id?, html? }
 * ============================================================================
 */
if (!isset($conn)) include_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/deploy/lib.php';
require_once __DIR__ . '/changelog_view.php';
while (ob_get_level() > 0) ob_end_clean();
$out = static function (array $d, int $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$fail = static fn(string $m, int $code = 422, array $errors = []) => $out(['success' => false, 'message' => $m, 'errors' => (object) $errors], $code);
$me = (int) ($_SESSION['user_id'] ?? 0);
if ($me <= 0) $fail('Your session has expired. Please log in again.', 401);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $fail('Invalid request.', 405);
if (!dpw_can($conn, 'deploy.commit')) $fail(perm_denied_message('deploy.commit'), 403);
if (empty($_SESSION['deploy_csrf']) || !hash_equals($_SESSION['deploy_csrf'], (string) ($_POST['csrf'] ?? ''))) $fail('The page is out of date. Please reload it.', 403);
$do = (string) ($_POST['do'] ?? '');
$v  = (string) ($_POST['version'] ?? '');
$name = (string) ($_SESSION['fullname'] ?? '');
session_write_close();
$file = static fn(string $v) => changelog_dir() . "/changelog-$v.txt";
$known = preg_match('/^v\d{1,3}\.\d{2}$/D', $v) && is_file($file($v));

if ($do === 'get') {
    if ($v === '') {                                              // bago: susunod sa pinakamataas
        $last = changelog_load()[0]['version'] ?? 'v1.00';
        [$maj, $min] = array_map('intval', explode('.', ltrim($last, 'v')));
        $next = $min < 99 ? sprintf('v%d.%02d', $maj, $min + 1) : sprintf('v%d.00', $maj + 1);
        $now = new DateTime('now', new DateTimeZone(CHANGELOG_TIMEZONE));
        $out(['success' => true, 'entry' => ['version' => $next, 'is_new' => true, 'base' => '', 'title' => '', 'user_title' => '', 'update' => 'Minor', 'date' => $now->format('Y-m-d'), 'time' => '', 'body' => '', 'can_delete' => false]]);
    }
    if (!$known) $fail('This version was not found.', 404);
    $x = changelog_parse($file($v), $v);
    // Puwede lang burahin ang hindi pa naka-commit
    $s = json_decode((string) @file_get_contents(dpw_dir() . '/status.json'), true) ?: [];
    $isNew = false;
    foreach ($s['git']['files'] ?? [] as $f) if (($f['p'] ?? '') === "ITSM/shared/changelogs/changelog-$v.txt" && ($f['s'] ?? '') === 'added') $isNew = true;
    $out(['success' => true, 'entry' => ['version' => $v, 'is_new' => false, 'base' => md5_file($file($v)), 'title' => $x['title'], 'user_title' => $x['user_title'], 'update' => $x['update'],
        'date' => changelog_date($x, 'Y-m-d', 'Y-m-d'), 'time' => changelog_date($x, '', 'H:i'), 'body' => changelog_editor_html($x), 'can_delete' => $isNew]]);
}

if ($do === 'job') {
    $j = dpw_job((string) ($_POST['id'] ?? ''));
    if (!$j || (isset($j['by']) && (int) $j['by'] !== $me)) $fail('This job was not found.', 404);
    $r = ['success' => true, 'status' => $j['status'], 'message' => (string) ($j['message'] ?? ''), 'errors' => (object) ($j['result']['errors'] ?? [])];
    if ($j['status'] === 'done') { clearstatcache(); $r['html'] = changelog_view_html(changelog_load(), 'admin', true); }
    $out($r);
}

if ($do !== 'save' && $do !== 'delete') $fail('Invalid request.');
$p = ['base' => (string) ($_POST['base'] ?? '')];
if ($do === 'save') {
    foreach (['version', 'title', 'user_title', 'update', 'date', 'time', 'body'] as $k) $p[$k] = is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    $p['is_new'] = !empty($_POST['is_new']) ? '1' : '';
    [$x, $err] = changelog_input($p);
    if (!isset($err['version'])) {
        if ($p['is_new'] && is_file($file($x['version']))) $err['version'] = $x['version'] . ' already exists. Use Edit to change it.';
        if (!$p['is_new'] && !is_file($file($x['version']))) $fail('This version was not found.', 404);
    }
    if ($err) $fail('Please check the highlighted fields.', 422, $err);
    $p['version'] = $x['version'];
} else {
    if (!$known) $fail('This version was not found.', 404);
    $p['version'] = $v;
}
if (!dpw_gh($me)['ok']) $fail('Sign in with GitHub in the Control Panel first.', 403);
$w = dpw_worker();
if (!$w['setup'] || !$w['on']) $fail('The Control Panel worker is not running. Turn it on first.', 503);
foreach (dpw_jobs(3) as $j) if ($j['status'] === 'running') $fail('A Control Panel job is still running. Wait for it to finish.', 409);
$id = dpw_queue("changelog_$do", $p, $me, $name);
if ($id === '') $fail('The request could not be saved. Try again.', 500);
log_activity("changelog_$do", 'changelog', ($do === 'save' ? ($p['is_new'] ? 'added' : 'edited') : 'deleted') . ' the change log ' . $p['version'], ['job' => $id]);
$out(['success' => true, 'id' => $id]);
