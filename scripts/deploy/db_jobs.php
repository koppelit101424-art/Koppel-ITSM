<?php
/*
 * ============================================================================
 *  DEPLOY - KOPYA NG DATABASE (production -> staging)
 * ============================================================================
 *  ANO ITO : Binabasa lang ang production. Binubuo at sinusuri muna ang kopya sa
 *            HIWALAY na database; saka lang pinapalitan ang staging. Kapag may
 *            pumalya bago iyon, walang nagagalaw sa staging.
 *  GAMIT   : job_db_copy(), db_status()
 *  DATA    : dp_db_conf('prod'), dp_db_conf('staging')
 *  OUTPUT  : Backup ng staging sa ~/itsm_backups
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/* Staging-only na table na nakakabit sa ticket / LMR / asset ng staging: binubuo muli o nagsisimulang walang laman */
const DB_RESET = ['announcement_ack', 'announcement_comments', 'announcement_poll_options', 'announcement_poll_votes', 'announcement_polls', 'announcement_seen', 'audit_change_tb', 'issuance_tb',
    'item_group_tb', 'notification_tb', 'purch_deleted_tb', 'purch_lmr_tb', 'request_issue_tb', 'request_stock_tb', 'signature_qr_tokens', 'ticket_message_files', 'ticket_read_tb'];

function db_status(): array
{
    $m = dp_db('staging'); $s = dp_db_conf('staging')['db'];
    $pm = dp_db('prod');   $p = dp_db_conf('prod')['db'];
    $size = static function (mysqli $c, string $d) {
        $r = $c->query("SELECT COUNT(*) t, ROUND(SUM(DATA_LENGTH + INDEX_LENGTH) / 1048576, 1) mb FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$d'")->fetch_assoc();
        $n = [];
        foreach (['user_tb' => 'Users', 'ticket_tb' => 'Tickets', 'purch_request_tb' => 'Purchasing items', 'request_tb' => 'IT LMR', 'item_tb' => 'Assets'] as $t => $l) $n[$l] = (int) $c->query("SELECT COUNT(*) FROM `$d`.`$t`")->fetch_row()[0];
        return ['name' => $d, 'tables' => (int) $r['t'], 'mb' => (float) $r['mb'], 'rows' => $n];
    };
    $a = dp_schema($m, $s); $b = dp_schema($pm, $p);
    $d = dp_schema_diff($a, $b);
    $only = array_values(array_diff(array_keys($a['t']), array_keys($b['t'])));
    return ['staging' => $size($m, $s), 'prod' => $size($pm, $p), 'create' => $d['create'], 'changes' => array_column($d['sql'], 2), 'review' => $d['review'], 'extra' => $d['extra'],
            'keep' => array_values(array_diff($only, DB_RESET)), 'reset' => array_values(array_intersect($only, DB_RESET))];
}

function job_db_copy(array $p): array
{
    $S = dp_db_conf('staging')['db']; $P = dp_db_conf('prod')['db']; $T = $S . '_copy';
    $keepContent = !empty($p['keep_content']); $hideMail = !empty($p['hide_email']); $keepCreds = !empty($p['keep_creds']);
    $m = dp_db('staging');
    $old = null;
    $tmpDir = sys_get_temp_dir() . '/dpcopy' . bin2hex(random_bytes(5));
    mkdir($tmpDir, 0700);
    $dump = "$tmpDir/prod.sql"; $final = "$tmpDir/final.sql";
    try {
        $bak = DeployJob::step('Back up staging', static function () { $f = dp_backup('staging'); return basename($f); });
        DeployJob::step('Read production (read only)', static function () use ($P, $dump, $m, $T) {
            dp_dump('prod', $P, $dump, ['--skip-triggers', '--skip-lock-tables']);
            $m->query("DROP DATABASE IF EXISTS `$T`");
            $m->query("CREATE DATABASE `$T` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
            dp_load('staging', $T, $dump);
            return round(filesize($dump) / 1048576, 1) . ' MB';
        });
        $cnt = [];
        $tables = array_column($m->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$T' AND TABLE_TYPE = 'BASE TABLE'")->fetch_all(), 0);
        foreach ($tables as $t) $cnt[$t] = (int) $m->query("SELECT COUNT(*) FROM `$T`.`$t`")->fetch_row()[0];
        $only = array_values(array_diff(array_keys(dp_schema($m, $S)['t']), $tables));
        DeployJob::step('Run the staging migrations', static function () use ($m, $S, $T, $only, $keepContent) {
            // Content ng staging muna, para hindi na mag-seed ang mga migration
            if ($keepContent) foreach (array_diff($only, DB_RESET) as $t) {
                $m->select_db($T);
                $m->query(preg_replace('/ AUTO_INCREMENT=\d+/', '', $m->query("SHOW CREATE TABLE `$S`.`$t`")->fetch_row()[1]));
                $m->query("INSERT INTO `$T`.`$t` SELECT * FROM `$S`.`$t`");
            }
            return dp_migrate(dp_root(), 'staging', $T);
        });
        DeployJob::step('Match the staging structure', static function () use ($m, $S, $T) {
            $d = dp_schema_diff(dp_schema($m, $S), dp_schema($m, $T));
            if ($d['review']) throw new DeployFail('Needs a migration script: ' . implode(' | ', array_slice($d['review'], 0, 4)));
            $n = dp_schema_apply($m, $S, $T, $d);
            $d = dp_schema_diff(dp_schema($m, $S), dp_schema($m, $T));
            if ($d['create'] || $d['sql'] || $d['review']) throw new DeployFail('The structure is still different after the changes.');
            return $n;
        });
        DeployJob::step('Keep the staging settings', static function () use ($m, $S, $T, $keepCreds) {
            $n = 0;
            if ($m->query("SHOW TABLES FROM `$T` LIKE 'system_settings'")->num_rows) {
                $m->query("INSERT INTO `$T`.system_settings (setting_key, setting_value) SELECT s.setting_key, s.setting_value FROM `$S`.system_settings s LEFT JOIN `$T`.system_settings t ON t.setting_key = s.setting_key WHERE t.setting_key IS NULL");
                $n = $m->affected_rows;
                // Naka-Enforce na module at mga setting ng staging: huwag baguhin
                $m->query("UPDATE `$T`.system_settings t JOIN `$S`.system_settings s ON s.setting_key = t.setting_key SET t.setting_value = s.setting_value WHERE t.setting_key LIKE 'perm\\_%'");
            }
            if ($keepCreds) { $m->query("DELETE FROM `$T`.credential_tb"); $m->query("INSERT INTO `$T`.credential_tb SELECT * FROM `$S`.credential_tb"); }
            return "$n staging settings kept" . ($keepCreds ? ', production passwords not copied' : '');
        });
        if ($hideMail) DeployJob::step('Hide real email addresses', static function () use ($m, $T) {
            // Admin: totoo pa rin (login gamit ang email). Iba: hindi maipapadalhan.
            // date_hired = date_hired: ON UPDATE CURRENT_TIMESTAMP ang column (kung wala ito, napapalitan ang Date hired)
            $m->query("UPDATE `$T`.user_tb SET email = CONCAT('user', user_id, '@staging.invalid'), date_hired = date_hired WHERE user_type <> 'admin' AND TRIM(IFNULL(email, '')) <> ''");
            return $m->affected_rows . ' users';
        });
        DeployJob::step('Compare with production', static function () use ($m, $T, $cnt, $keepCreds) {
            foreach ($cnt as $t => $n) {
                if (in_array($t, ['system_settings', 'activity_logs'], true) || ($keepCreds && $t === 'credential_tb')) continue;
                $now = (int) $m->query("SELECT COUNT(*) FROM `$T`.`$t`")->fetch_row()[0];
                if ($now < $n) throw new DeployFail("$t has $now rows, production has $n.");
            }
            return count($cnt) . ' tables complete';
        });
        DeployJob::step('Replace staging', static function () use ($m, $S, $T, $final, &$old) {
            dp_dump('staging', $T, $final, ['--skip-triggers']);
            $old = true;
            file_put_contents($final, "SET FOREIGN_KEY_CHECKS=0;\n" . file_get_contents($final));
            dp_load('staging', $S, $final);
            dp_run(['php', dp_root() . '/ITSM/shared/helpers/audit_install.php'], ['env' => ['ITSM_CONFIG_DIR' => dp_conf_dir('staging', $S)], 'timeout' => 180]);
            return 'Audit triggers installed again';
        });
        return ['message' => "Staging now has a copy of production. Backup: $bak"];
    } catch (Throwable $e) {
        if ($old) {
            DeployJob::step('Put back the backup', static function () use ($S, $bak) {
                $f = dp_conf('backup_dir') . '/' . $bak; $sql = tempnam(sys_get_temp_dir(), 'dpr');
                dp_run(['gzip', '-dc', $f], ['out' => $sql, 'timeout' => 300]);
                dp_load('staging', $S, $sql);
                @unlink($sql);
            });
            throw new DeployFail($e->getMessage() . ' Staging was put back from the backup.');
        }
        throw new DeployFail($e->getMessage() . ' Staging was not changed.');
    } finally {
        try { $m->query("DROP DATABASE IF EXISTS `$T`"); } catch (Throwable $x) {}
        foreach ([$dump, $final] as $f) @unlink($f);
        @rmdir($tmpDir);
    }
}
