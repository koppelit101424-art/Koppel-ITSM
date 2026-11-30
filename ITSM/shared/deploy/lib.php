<?php
/*
 * ============================================================================
 *  CONTROL PANEL - LIB (web)
 * ============================================================================
 *  ANO ITO : Nag-iiwan ng utos para sa worker (scripts/deploy/worker.php) at
 *            binabasa ang resulta. Walang command na pinapatakbo ang web.
 *  GAMIT   : dpw_can(), dpw_queue(), dpw_status(), dpw_jobs(), dpw_job()
 *  DATA    : <root>/.deploy  (in/ lang ang nasusulatan ng web)
 *  OUTPUT  : mga function lang
 * ============================================================================
 */
require_once __DIR__ . '/../helpers/permissions.php';

if (!function_exists('dpw_dir')) {
    function dpw_dir(): string { return (getenv('ITSM_DEPLOY_ROOT') ?: dirname(__DIR__, 3)) . '/.deploy'; }
    function dpw_staging(): bool { return basename(itsm_config_dir()) === 'staging'; }
    function dpw_can(mysqli $conn, string $key): bool
    {
        if (!dpw_staging() || !defined('ITSM_PORTAL') || ITSM_PORTAL !== 'admin') return false;
        if (perm_view_as($conn) || !empty($_SESSION['imp'])) return false;                      // hindi habang "View as"
        return ($_SESSION['user_type'] ?? '') === 'admin' && perm_allowed($conn, $key, true);
    }
    /* [permission, kailangan ba ang password, dapat i-type] */
    function dpw_actions(): array
    {
        return ['refresh' => ['deploy.view', false, ''], 'diff' => ['deploy.view', false, ''], 'preflight' => ['deploy.view', false, ''],
                'commit' => ['deploy.commit', false, ''], 'push' => ['deploy.commit', false, ''], 'sync' => ['deploy.commit', false, ''], 'merge' => ['deploy.commit', true, ''],
                'db_copy' => ['deploy.db', true, 'COPY TO STAGING'],
                'preview' => ['deploy.release', false, ''], 'release' => ['deploy.release', true, 'RELEASE'], 'switch' => ['deploy.release', true, 'SWITCH'],
                'transfer' => ['deploy.release', true, 'TRANSFER'], 'rollback' => ['deploy.release', true, 'ROLL BACK'],
                // schedule: RELEASE o SWITCH ang ita-type (api.php)
                'schedule' => ['deploy.release', true, ''], 'unschedule' => ['deploy.release', false, '']];
    }
    function dpw_worker(): array
    {
        clearstatcache();
        $b = (int) @filemtime(dpw_dir() . '/jobs/.beat');
        $busy = false;
        foreach (dpw_jobs(1) as $j) $busy = ($j['status'] ?? '') === 'running';
        return ['setup' => is_dir(dpw_dir() . '/in') && is_writable(dpw_dir() . '/in'), 'on' => $busy || time() - $b < 150, 'beat' => $b];
    }
    function dpw_status(): array
    {
        @touch(dpw_dir() . '/in/.viewing');
        $s = json_decode((string) @file_get_contents(dpw_dir() . '/status.json'), true) ?: [];
        $s['schedule'] = json_decode((string) @file_get_contents(dpw_dir() . '/schedule.json'), true) ?: null;
        unset($s['schedule']['params']);
        $s['now'] = time();
        return $s;
    }
    function dpw_jobs(int $max = 30): array
    {
        $f = glob(dpw_dir() . '/jobs/*.json') ?: [];
        rsort($f);
        $o = [];
        foreach ($f as $x) {
            $j = json_decode((string) @file_get_contents($x), true);
            if (!is_array($j) || in_array($j['action'] ?? '', ['refresh', 'diff', 'preview', 'preflight'], true)) continue;
            unset($j['result']);
            $o[] = $j;
            if (count($o) >= $max) break;
        }
        return $o;
    }
    function dpw_job(string $id, int $from = 0): ?array
    {
        if (!preg_match('/^\d{14}-[0-9a-f]{8}$/', $id)) return null;
        $j = json_decode((string) @file_get_contents(dpw_dir() . "/jobs/$id.json"), true);
        if (!is_array($j)) return is_file(dpw_dir() . "/in/$id.json") ? ['id' => $id, 'status' => 'queued', 'steps' => [], 'message' => '', 'log' => ''] : null;
        $j['log'] = in_array($j['action'] ?? '', ['refresh', 'diff', 'preview', 'preflight'], true) ? '' : mb_strcut((string) @file_get_contents(dpw_dir() . "/jobs/$id.log"), max(0, $from), 200000, 'UTF-8');
        return $j;
    }
    function dpw_queue(string $action, array $params, int $by, string $name): string
    {
        $in = dpw_dir() . '/in';
        if (count(glob("$in/*.json") ?: []) >= 10) return '';
        $id = (new DateTime('now', new DateTimeZone('Asia/Manila')))->format('YmdHis') . '-' . bin2hex(random_bytes(4));
        $tmp = "$in/.$id.tmp";
        if (file_put_contents($tmp, json_encode(['action' => $action, 'params' => $params, 'by' => $by, 'by_name' => $name, 'at' => time()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) === false) return '';
        chmod($tmp, 0640);
        return rename($tmp, "$in/$id.json") ? $id : '';
    }
}
