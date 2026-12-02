<?php
/*
 * ============================================================================
 *  DEPLOY - WORKER
 * ============================================================================
 *  ANO ITO : Tumatakbo bilang administrator (crontab, kada minuto, isa-isa lang).
 *            Kinukuha ang mga utos na iniwan ng Control Panel sa .deploy/in,
 *            ginagawa, at isinusulat ang resulta sa .deploy/jobs at status.json.
 *            Ang browser / apache ay HINDI nakakapagpatakbo ng command: ang mga
 *            pangalan lang sa DP_ACTIONS ang tinatanggap at sinusuri ulit dito.
 *  GAMIT   : php worker.php [--for=58]   (tingnan: worker.sh)
 *  DATA    : .deploy/in/<id>.json
 *  OUTPUT  : .deploy/jobs/<id>.json + .log ; .deploy/status.json
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
date_default_timezone_set('Asia/Manila');
error_reporting(E_ALL);
set_error_handler(static function ($n, $m, $f, $l) { if (!(error_reporting() & $n)) return false; throw new ErrorException($m, 0, $n, $f, $l); });
foreach (['lib', 'git_jobs', 'db_jobs', 'release_jobs', 'schedule_jobs', 'github_jobs', 'changelog_jobs'] as $f) require __DIR__ . "/$f.php";

const DP_QUIET = ['refresh', 'diff', 'preview', 'preflight', 'gh_config', 'gh_login', 'gh_cancel', 'gh_logout', 'gh_check', 'changelog_save', 'changelog_delete'];      // wala sa History
const DP_ACTIONS = ['refresh' => 'job_refresh', 'diff' => 'job_diff', 'commit' => 'job_commit', 'push' => 'job_push', 'sync' => 'job_sync', 'merge' => 'job_merge', 'db_copy' => 'job_db_copy',
    'preflight' => 'job_preflight', 'release' => 'job_release', 'switch' => 'job_switch', 'transfer' => 'job_transfer', 'rollback' => 'job_rollback', 'preview' => 'job_preview', 'tag' => 'job_tag', 'quickfix_check' => 'job_quickfix_check', 'quickfix' => 'job_quickfix',
    'changelog_save' => 'job_changelog_save', 'changelog_delete' => 'job_changelog_delete',
    'schedule' => 'job_schedule', 'reschedule' => 'job_reschedule', 'schedule_now' => 'job_schedule_now', 'unschedule' => 'job_unschedule',
    'gh_config' => 'job_gh_config', 'gh_login' => 'job_gh_login', 'gh_cancel' => 'job_gh_cancel', 'gh_logout' => 'job_gh_logout', 'gh_check' => 'job_gh_check'];

function job_refresh(array $p): array { dp_status(true); return ['message' => 'Updated.']; }
function dp_status(bool $full): void
{
    static $s = [], $tF = 0;
    // Sa loop: account ng huling tumitingin sa panel (kung may access). Sa gawain: account ng gumawa.
    $own = DeployAuth::$token === '';
    if ($own && !ga_on()) ga_server();
    elseif ($own) ga_use((int) trim((string) @file_get_contents(dp_dir() . '/in/.viewing', false, null, 0, 12)));
    // May bagong tumitingin na may account: huwag nang hintayin ang 60 segundo
    static $who = '';
    $now = DeployAuth::$uid . (DeployAuth::$token !== '' ? '+' : '-');
    if ($now !== $who) { $who = $now; $tF = 0; }
    if ($full || time() - $tF > 60) {
        $tF = time();
        $t = static function (callable $f) { try { return $f(); } catch (Throwable $e) { return ['error' => mb_substr($e->getMessage(), 0, 300)]; } };
        if (!ga_on() && DeployAuth::$token !== '') { try { $s['private'] = !empty(ga_repo('GET', '')['private']); } catch (Throwable $e) {} }
        if ($own && DeployAuth::$uid) { $a = ga_verify(DeployAuth::$uid); if (empty($a['ok']) || !empty($a['offline'])) DeployAuth::clear(); }      // tinanggalan ba ng access
        $s['git']   = $t(static fn() => git_status(DeployAuth::$token !== ''));
        $s['pr']    = $t(static fn() => git_pr());
        $s['db']    = $t(static fn() => db_status());
        // Version tags + mungkahing susunod (para sa form ng merge)
        try {
            if (DeployAuth::$token !== '') {
                $tags = tags_remote();
                $s['tags'] = array_filter($tags, static fn($k) => (bool) preg_match(TAG_RE, (string) $k), ARRAY_FILTER_USE_KEY);
                uksort($s['tags'], static fn($a, $b) => version_compare(ltrim($b, 'v'), ltrim($a, 'v')));
                $s['base_tag'] = release_tag_at((string) ($s['git']['base']['sha'] ?? ''), $tags);
                $s['log_version'] = release_log_version('HEAD');
                $s['next_version'] = release_next_version($s['log_version'], $tags, '');
            }
        } catch (Throwable $e) {}
    } else { try { $s['git'] = git_status(false) + ['error' => '']; } catch (Throwable $e) {} }
    if ($own) DeployAuth::clear();
    try { $s['slots'] = slots_status(); } catch (Throwable $e) { $s['slots'] = ['setup' => false, 'error' => $e->getMessage()]; }
    $s['at'] = time();
    $s['github'] = dp_conf('github');
    dp_write(dp_dir() . '/status.json', json_encode($s, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}
function dp_take(string $file): void
{
    $id  = basename($file, '.json');
    $raw = is_link($file) || filesize($file) > 300000 ? '' : (string) file_get_contents($file);
    @unlink($file);
    $r = json_decode($raw, true);
    if (!preg_match('/^\d{14}-[0-9a-f]{8}$/', $id) || is_file(DeployJob::path($id, 'json')) || !is_array($r) || !isset(DP_ACTIONS[$r['action'] ?? ''])) return;
    if (time() - (int) ($r['at'] ?? 0) > 600) return;                                           // luma na (patay ang worker noon)
    dp_exec($id, $r['action'], DP_ACTIONS[$r['action']], (array) ($r['params'] ?? []), (int) ($r['by'] ?? 0), mb_substr((string) ($r['by_name'] ?? ''), 0, 100));
}
/* Patakbuhin ang isang gawain at itala ang resulta */
function dp_exec(string $id, string $action, callable $fn, array $params, int $by, string $name): void
{
    DeployJob::$j = ['id' => $id, 'action' => $action, 'by' => $by, 'by_name' => $name, 'at' => time(), 'status' => 'running', 'steps' => [], 'message' => '', 'result' => null];
    DeployJob::save();
    touch(DeployJob::path($id, 'log')); chmod(DeployJob::path($id, 'log'), 0640); @chgrp(DeployJob::path($id, 'log'), filegroup(dp_dir() . '/jobs'));
    try {
        ga_gate($action, $by);
        DeployJob::$j['gh'] = DeployAuth::$login;
        sched_guard($action);
        $res = $fn($params + ['_by' => $by, '_by_name' => $name]);
        DeployJob::$j['status']  = 'done';
        DeployJob::$j['message'] = (string) ($res['message'] ?? 'Done.');
        DeployJob::$j['result']  = $res;
    } catch (Throwable $e) {
        DeployJob::$j['status']  = 'failed';
        DeployJob::$j['message'] = mb_substr($e->getMessage(), 0, 900);
        DeployJob::log('FAILED: ' . $e->getMessage() . ($e instanceof DeployFail ? '' : ' @ ' . basename($e->getFile()) . ':' . $e->getLine()));
    }
    DeployJob::$j['ended'] = time();
    DeployJob::save();
    DeployJob::$j = [];
    if (!in_array($action, DP_QUIET, true)) dp_status(true);
    DeployAuth::clear();
}
/* May naka-schedule na bang oras na? */
function dp_due(): void
{
    $s = sched_get();
    if (!$s || time() < (int) $s['run_at']) return;
    sched_set(null);                                                                            // isang beses lang, kahit pumalya
    dp_exec(date('YmdHis') . '-' . bin2hex(random_bytes(4)), 'scheduled', static fn(array $p) => job_scheduled($s), [], (int) $s['by'], (string) $s['by_name']);
}

if (!is_file(dp_dir() . '/config.php')) { fwrite(STDERR, "Run: scripts/deploy/worker.sh init\n"); exit(1); }
$lock = fopen(dp_dir() . '/worker.lock', 'ce');
if (!flock($lock, LOCK_EX | LOCK_NB)) exit(0);
umask(0027);
foreach (glob(dp_dir() . '/jobs/*.json') ?: [] as $f) {                                         // naputol (restart ng server)
    $j = json_decode((string) file_get_contents($f), true);
    if (($j['status'] ?? '') === 'running') { $j['status'] = 'failed'; $j['message'] = 'The worker stopped while this was running. Check the log before trying again.'; $j['ended'] = time(); dp_write($f, json_encode($j)); }
    if (time() - filemtime($f) > 86400 * 180 || (in_array($j['action'] ?? '', DP_QUIET, true) && time() - filemtime($f) > 3600)) { @unlink($f); @unlink(substr($f, 0, -4) . 'log'); }
}
$for = preg_match('/--for=(\d+)/', implode(' ', $argv), $m) ? (int) $m[1] : 0;
$end = time() + $for;
$last = 0;
try { ga_public(0, null); } catch (Throwable $e) {}                                              // naka-ON ba ang GitHub sign-in (para sa web)
try { slots_tidy(); } catch (Throwable $e) {}
do {
    touch(dp_dir() . '/jobs/.beat'); @chmod(dp_dir() . '/jobs/.beat', 0640); @chgrp(dp_dir() . '/jobs/.beat', filegroup(dp_dir() . '/jobs'));
    $q = glob(dp_dir() . '/in/*.json') ?: [];
    sort($q);
    foreach ($q as $f) dp_take($f);
    try { if (ga_on()) ga_poll(); } catch (Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); }
    dp_due();
    clearstatcache();
    $seen = (int) @filemtime(dp_dir() . '/in/.viewing');
    if (time() - $last > (time() - $seen < 60 ? 10 : 300)) { $last = time(); try { dp_status(false); } catch (Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); } }
    if ($for) usleep(700000);
} while (time() < $end);
