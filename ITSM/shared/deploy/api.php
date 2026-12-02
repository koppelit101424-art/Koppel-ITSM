<?php
/*
 * ============================================================================
 *  CONTROL PANEL - API (AJAX; admin sa staging lang)
 * ============================================================================
 *  GAMIT   : POST index.php?ajax=deploy  do=state | job | run
 *            run: action=<dpw_actions()> + fields (params) + password + confirm
 *  DATA    : lib.php
 *  OUTPUT  : JSON { success, message, ... }
 * ============================================================================
 */
if (!isset($conn)) include_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/lib.php';
while (ob_get_level() > 0) ob_end_clean();
$out = static function (array $d, int $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$fail = static fn(string $m, int $code = 422, string $field = '') => $out(['success' => false, 'message' => $m, 'field' => $field], $code);
$me = (int) ($_SESSION['user_id'] ?? 0);
if ($me <= 0) $fail('Your session has expired. Please log in again.', 401);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $fail('Invalid request.', 405);
if (!dpw_can($conn, 'deploy.view')) $fail("You don't have permission to do this.", 403);
// CSRF: token ng page (sa session)
if (empty($_SESSION['deploy_csrf']) || !hash_equals($_SESSION['deploy_csrf'], (string) ($_POST['csrf'] ?? ''))) $fail('The page is out of date. Please reload it.', 403);
$name = (string) ($_SESSION['fullname'] ?? '');
$do = (string) ($_POST['do'] ?? '');

$gh = dpw_gh($me);

if ($do === 'state') {
    session_write_close();
    // Walang GitHub account na may access: walang ibang ipinapakita
    $out(['success' => true, 'worker' => dpw_worker(), 'gh' => $gh] + ($gh['ok'] ? ['status' => dpw_status($me), 'jobs' => dpw_jobs()] : ['status' => ['now' => time()], 'jobs' => []]));
}
if ($do === 'job') {
    session_write_close();
    $j = dpw_job((string) ($_POST['id'] ?? ''));
    if (!$j) $fail('This job was not found.', 404);
    $mine = (int) ($j['by'] ?? 0) === $me;
    if (!$gh['ok'] && !$mine && $j['status'] !== 'queued') $fail('Sign in with GitHub first.', 403);
    if (!$mine) unset($j['result']);                                       // code ng sign-in, preview: sa gumawa lang
    $out(['success' => true, 'job' => $j]);
}
if ($do !== 'run') $fail('Invalid request.');
$a = (string) ($_POST['action'] ?? '');
$act = dpw_actions()[$a] ?? null;
if (!$act) $fail('Invalid request.');
if (!dpw_can($conn, $act[0])) $fail(perm_denied_message($act[0]), 403);
if (strncmp($a, 'gh_', 3) !== 0 && !$gh['ok']) $fail('Sign in with a GitHub account that can write to the repository first.', 403);
$w = dpw_worker();
if (!$w['setup'] || !$w['on']) $fail('The worker is not running. Turn it on first.', 503);
if ($act[2] !== '' && trim((string) ($_POST['confirm'] ?? '')) !== $act[2]) $fail('Type ' . $act[2] . ' to confirm.', 422, 'confirm');
if ($a === 'schedule') {
    $word = ($_POST['kind'] ?? '') === 'switch' ? 'SWITCH' : 'RELEASE';
    if (trim((string) ($_POST['confirm'] ?? '')) !== $word) $fail("Type $word to confirm.", 422, 'confirm');
}
if ($act[1]) {
    $_SESSION['deploy_try'] = array_values(array_filter((array) ($_SESSION['deploy_try'] ?? []), static fn($t) => time() - $t < 600));
    if (count($_SESSION['deploy_try']) >= 5) $fail('Too many wrong passwords. Try again in 10 minutes.', 429, 'password');
    $s = $conn->prepare('SELECT password FROM user_tb WHERE user_id = ? AND is_active = 1');
    $s->bind_param('i', $me);
    $s->execute();
    $h = (string) ($s->get_result()->fetch_row()[0] ?? '');
    if ($h === '' || !password_verify((string) ($_POST['password'] ?? ''), $h)) { $_SESSION['deploy_try'][] = time(); log_activity('deploy_denied', 'deploy', 'entered a wrong password in the Control Panel', ['action' => $a], 'warning'); $fail('Your password is not correct.', 422, 'password'); }
}
// Isang gawain lang sa isang oras (maliban sa basa lang)
if (!in_array($a, array_merge(DPW_QUIET, ['unschedule']), true)) foreach (dpw_jobs(3) as $j) if ($j['status'] === 'running') $fail('Another job is still running. Wait for it to finish.', 409);
$params = [];
foreach (['file', 'type', 'scope', 'subject', 'body', 'pr_title', 'pr_summary', 'pr_test', 'pr_db', 'pr_risk', 'ck_tested', 'ck_additive', 'ck_changelog', 'number', 'sha', 'keep_content', 'hide_email', 'keep_creds', 'ack', 'copy_content', 'mode', 'slot', 'kind', 'run_at', 'made_at', 'after', 'client_id', 'version', 'notes'] as $k)
    if (isset($_POST[$k]) && is_string($_POST[$k])) $params[$k] = mb_substr($_POST[$k], 0, 5000);
if (isset($_POST['files'])) $params['files'] = array_values(array_filter((array) json_decode((string) $_POST['files'], true), 'is_string'));
$id = dpw_queue($a, $params, $me, $name);
if ($id === '') $fail('The request could not be saved. Try again.', 500);
if (!in_array($a, ['refresh', 'diff', 'preflight', 'quickfix_check'], true)) log_activity('deploy_' . $a, 'deploy', 'started "' . $a . '" in the Control Panel', ['job' => $id], 'warning');
$out(['success' => true, 'id' => $id]);
