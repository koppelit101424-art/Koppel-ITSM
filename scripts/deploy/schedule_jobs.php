<?php
/*
 * ============================================================================
 *  DEPLOY - NAKA-SCHEDULE NA RELEASE (Asia/Manila)
 * ============================================================================
 *  ANO ITO : Isang release o switch na tatakbo sa takdang oras (Asia/Manila),
 *            kahit sarado ang browser. Sinusuri ULIT ang lahat pagdating ng oras;
 *            kapag may nagbago sa GitHub o may harang, hindi tutuloy.
 *              release         ilagay lang sa standby (HINDI pa live)
 *              release_switch  ilagay sa standby, tapos gawing live
 *              switch          ilipat ang users sa nakahanda na
 *  GAMIT   : job_schedule(), job_reschedule(), job_schedule_now(), job_unschedule(), job_scheduled(), sched_guard()
 *  DATA    : .deploy/schedule.json (isa lang sa isang panahon; worker ang sumusulat)
 *  OUTPUT  : Nagta-throw ng DeployFail kapag hindi puwede.
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const SCHED_TZ    = 'Asia/Manila';
const SCHED_GRACE = 900;            // patay ang server sa oras na iyon: hanggang 15 minuto lang puwedeng humabol
const SCHED_MIN   = 120;            // pinakamaaga: 2 minuto mula ngayon
const SCHED_MAX   = 5184000;        // 60 araw

function sched_file(): string { return dp_dir() . '/schedule.json'; }
function sched_get(): ?array { clearstatcache(); $s = json_decode((string) @file_get_contents(sched_file()), true); return is_array($s) && !empty($s['run_at']) ? $s : null; }
function sched_set(?array $s): void
{
    if ($s === null) { @unlink(sched_file()); clearstatcache(); if (is_file(sched_file())) throw new DeployFail('The schedule could not be removed.'); return; }
    dp_write(sched_file(), json_encode($s, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}
function sched_text(int $t): string { return (new DateTime('@' . $t))->setTimezone(new DateTimeZone(SCHED_TZ))->format('M j, Y g:i A') . ' (Manila time)'; }
function sched_label(array $s): string
{
    $sw = 'make it live (' . (($s['mode'] ?? '') === 'gradual' ? 'users move gradually' : 'everyone moves') . ')';
    return ['release' => "release to Production {$s['slot']}", 'release_switch' => "release to Production {$s['slot']} and $sw", 'switch' => "switch to Production {$s['slot']} and $sw"][$s['kind']];
}
/* "2026-12-02T18:00" na oras sa Manila -> timestamp (hindi umaasa sa oras ng browser o server) */
function sched_parse(string $v): int
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $v)) throw new DeployFail('Choose the date and time.');
    $d = DateTime::createFromFormat('!Y-m-d\TH:i', $v, new DateTimeZone(SCHED_TZ));
    if (!$d || $d->format('Y-m-d\TH:i') !== $v) throw new DeployFail('The date and time is not valid.');
    return $d->getTimestamp();
}
/* Oras na pinili: 2 minuto hanggang 60 araw mula ngayon */
function sched_at(array $p): int
{
    $at = sched_parse((string) ($p['run_at'] ?? ''));
    if ($at < time() + SCHED_MIN) throw new DeployFail('Choose a time at least 2 minutes from now (Manila time).');
    if ($at > time() + SCHED_MAX) throw new DeployFail('Choose a time within 60 days.');
    return $at;
}
/* Habang may naka-schedule: bawal ang gawaing makakabago sa sinuring release */
function sched_guard(string $action): void
{
    if (in_array($action, ['release', 'switch', 'rollback', 'merge', 'schedule'], true) && ($s = sched_get()))
        throw new DeployFail('Already scheduled: ' . sched_label($s) . ' on ' . sched_text((int) $s['run_at']) . '. Cancel it first.');
}
function job_schedule(array $p): array
{
    $kind = (string) ($p['kind'] ?? '');
    if (!in_array($kind, ['release', 'switch'], true)) throw new DeployFail('Choose what to schedule.');
    $at = sched_at($p);
    slot_need();
    $a = slot_active(); $n = 3 - $a;
    $s = ['run_at' => $at, 'slot' => $n, 'by' => (int) ($p['_by'] ?? 0), 'by_name' => (string) ($p['_by_name'] ?? ''), 'made_at' => time(), 'mode' => '', 'params' => []];
    $mode = (string) ($p[$kind === 'release' ? 'after' : 'mode'] ?? '');
    if (!in_array($mode, $kind === 'release' ? ['', 'gradual', 'now'] : ['gradual', 'now'], true)) throw new DeployFail('Choose how to move the users.');
    if ($mode === 'gradual' && !slot_can_gradual($a)) throw new DeployFail('The version that is live now cannot run together with the new one. Choose "Everyone now".');
    if ($kind === 'release') {
        $pf = DeployJob::step('Check the release', static fn() => release_preflight(true));
        if ($pf['block']) throw new DeployFail(implode(' ', $pf['block']));
        if (($p['sha'] ?? '') !== $pf['sha']) throw new DeployFail('GitHub has a newer commit than the one you reviewed. Check the release again.');
        $ver = trim((string) ($p['version'] ?? ''));
        release_check_version($ver, $pf['sha'], tags_remote());
        if ($pf['warn'] && empty($p['ack'])) throw new DeployFail('Confirm the warnings first.');
        $s['kind']   = $mode === '' ? 'release' : 'release_switch';
        $s['mode']   = $mode;
        $s['sha']    = substr($pf['sha'], 0, 7);
        $s['version'] = $ver;
        $s['params'] = ['sha' => $pf['sha'], 'version' => $ver, 'ack' => !empty($p['ack']) ? '1' : '', 'copy_content' => !empty($p['copy_content']) ? '1' : '', '_sched_warn' => array_values($pf['warn'])];
    } else {
        if ((int) slot_state()['ready'] !== $n || (int) ($p['slot'] ?? 0) !== $n) throw new DeployFail("Production $n is not ready. Release to it first.");
        $s['kind'] = 'switch'; $s['mode'] = $mode;
        $s['sha']  = substr(slot_info($n)['sha'], 0, 7);
        $s['version'] = slot_info($n)['version'];
        $s['params'] = ['sha' => slot_info($n)['sha']];
    }
    DeployJob::step('Save the schedule', static function () use ($s) { sched_set($s); return sched_text($s['run_at']); });
    return ['message' => 'Scheduled: ' . sched_label($s) . ' on ' . sched_text($at) . '.'];
}
/* Ang schedule na nakikita ng pumindot (made_at), para hindi mabago ang iba */
function sched_mine(array $p): array
{
    $s = sched_get();
    if (!$s) throw new DeployFail('Nothing is scheduled.');
    if ((string) ($p['made_at'] ?? '') !== (string) $s['made_at']) throw new DeployFail('The schedule was changed. Check it again.');
    return $s;
}
/* Baguhin ang oras at kung magiging live; ang sinuring version ay hindi nagbabago */
function job_reschedule(array $p): array
{
    $s = sched_mine($p); $at = sched_at($p);
    $mode = (string) ($p['mode'] ?? '');
    if (!in_array($mode, $s['kind'] === 'switch' ? ['gradual', 'now'] : ['', 'gradual', 'now'], true)) throw new DeployFail('Choose how to move the users.');
    if ($mode === 'gradual' && !slot_can_gradual(slot_active())) throw new DeployFail('The version that is live now cannot run together with the new one. Choose "Everyone now".');
    $s['run_at'] = $at; $s['mode'] = $mode;
    if ($s['kind'] !== 'switch') $s['kind'] = $mode === '' ? 'release' : 'release_switch';
    $s['by'] = (int) ($p['_by'] ?? 0); $s['by_name'] = (string) ($p['_by_name'] ?? ''); $s['made_at'] = time();
    DeployJob::step('Save the schedule', static function () use ($s) { sched_set($s); return sched_text($s['run_at']); });
    return ['message' => 'Changed: ' . sched_label($s) . ' on ' . sched_text($at) . '.'];
}
/* Huwag nang hintayin ang oras: gawing live ngayon (kaparehong pagsusuri) */
function job_schedule_now(array $p): array
{
    $s = sched_mine($p);
    if ($s['kind'] === 'release') $s = ['kind' => 'release_switch', 'mode' => 'now'] + $s;
    $s['run_at'] = time();
    $s['by'] = (int) ($p['_by'] ?? 0); $s['by_name'] = (string) ($p['_by_name'] ?? '');
    sched_set($s);
    return ['message' => 'Started: ' . sched_label($s) . '. See History for the result.'];
}
function job_unschedule(array $p): array
{
    $s = sched_get();
    if (!$s) throw new DeployFail('Nothing is scheduled.');
    sched_set(null);
    return ['message' => 'Cancelled: ' . sched_label($s) . ' on ' . sched_text((int) $s['run_at']) . '.'];
}
function job_scheduled(array $s): array
{
    DeployJob::log('Scheduled by ' . $s['by_name'] . ' on ' . sched_text((int) $s['made_at']) . ' for ' . sched_text((int) $s['run_at']) . ': ' . sched_label($s));
    if (time() - (int) $s['run_at'] > SCHED_GRACE) throw new DeployFail('Missed: ' . sched_label($s) . ' on ' . sched_text((int) $s['run_at']) . '. The server or worker was off, so nothing was changed.');
    $n = (int) $s['slot'];
    if (3 - slot_active() !== $n) throw new DeployFail('The live production changed after this was scheduled. Nothing was changed.');
    $by = ['_by_name' => (string) $s['by_name']];
    if ($s['kind'] !== 'switch') $r = job_release($s['params'] + ['_sched_warn' => []] + $by);
    elseif (slot_info($n)['sha'] !== $s['params']['sha']) throw new DeployFail("Production $n has a different version than the one you scheduled. Nothing was changed.");
    if ($s['kind'] !== 'release') {
        // Walang nakabantay sa oras na ito: hanggang 3 subok kung hindi sumagot ang site (wala pang nagagalaw)
        DeployJob::step("Check Production $n before the switch", static function () use ($n) {
            for ($i = 1; ; $i++) {
                try { return slot_health($n, true); }
                catch (DeployFail $e) { if ($i >= 3) throw new DeployFail(rtrim($e->getMessage(), ' .') . '. Users were not moved.'); DeployJob::log("   try $i: " . $e->getMessage()); sleep(20); }
            }
        });
        try { $r = job_switch(['mode' => $s['mode'], 'slot' => $n] + $by); }
        catch (Throwable $e) { throw new DeployFail(($s['kind'] === 'release_switch' ? "Production $n has the new version, but users were not moved. " : '') . $e->getMessage()); }
    }
    return ['message' => $r['message']];
}
