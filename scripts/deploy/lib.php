<?php
/*
 * ============================================================================
 *  DEPLOY - LIB (worker lang; hindi kailanman tinatawag ng browser)
 * ============================================================================
 *  ANO ITO : Mga tulong ng worker: config, pagtakbo ng command (walang shell,
 *            array ang arguments), job log, at database connection.
 *  GAMIT   : require __DIR__ . '/lib.php';   (worker.php)
 *  DATA    : <root>/.deploy/config.php  (ginawa ng worker.sh init)
 *  OUTPUT  : mga function lang
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

class DeployFail extends RuntimeException {}

function dp_root(): string { return rtrim(getenv('ITSM_DEPLOY_ROOT') ?: dirname(__DIR__, 2), '/'); }
function dp_dir(): string { return dp_root() . '/.deploy'; }
function dp_conf(string $k = '')
{
    static $c = null;
    if ($c === null) {
        $f = dp_dir() . '/config.php';
        $c = (is_file($f) ? (array) include $f : []) + [
            'remote' => 'origin', 'base' => 'main', 'github' => 'koppelit101424-art/Koppel-ITSM',
            'staging_db' => '/var/www/koppel-itsm-config/staging/db.php',
            'prod_db'    => '/var/www/koppel-itsm-config/production/db.php',
            'prod_db_v1' => '/var/www/html/Koppel-ITSM/ITSM/includes/db.php',
            'prod_dir'   => '/var/www/html/Koppel-ITSM',          // bago i-setup ang dalawang production
            'slot_base'  => '/var/www/html/Koppel-ITSM-',         // + 1 / 2
            'slots_dir'  => '/var/www/koppel-itsm-slots',         // mga flag ng router
            'url'        => 'https://127.0.0.1/Koppel-ITSM',
            'backup_dir' => (getenv('HOME') ?: '/home/administrator') . '/itsm_backups',
        ];
    }
    return $k === '' ? $c : ($c[$k] ?? null);
}

/* ---------------------------------------------------------------------------
 *  JOB: estado + log (binabasa ng web)
 * ------------------------------------------------------------------------- */
final class DeployJob
{
    public static array $j = [];
    public static function path(string $id, string $ext): string { return dp_dir() . "/jobs/$id.$ext"; }
    public static function save(): void
    {
        if (empty(self::$j['id'])) return;
        dp_write(self::path(self::$j['id'], 'json'), json_encode(self::$j, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
    public static function log(string $t): void
    {
        $t = preg_replace('~gh[opsu]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}~', '***', rtrim($t));
        $t = preg_replace('~//[^/@\s:]+:[^/@\s]+@~', '//***@', $t);
        if (empty(self::$j['id'])) { fwrite(STDERR, $t . "\n"); return; }
        @file_put_contents(self::path(self::$j['id'], 'log'), '[' . date('H:i:s') . '] ' . $t . "\n", FILE_APPEND);
    }
    /* Isang hakbang: nagtatala ng simula / tapos / pumalya */
    public static function step(string $name, callable $fn)
    {
        self::$j['steps'][] = ['name' => $name, 'status' => 'running', 'at' => time()];
        $i = count(self::$j['steps']) - 1;
        self::log('== ' . $name);
        self::save();
        $t = microtime(true);
        try {
            $r = $fn();
            self::$j['steps'][$i]['status'] = 'done';
            if (is_string($r) && $r !== '') { self::$j['steps'][$i]['note'] = mb_substr($r, 0, 200); self::log('   ' . $r); }
            return $r;
        } catch (Throwable $e) {
            self::$j['steps'][$i]['status'] = 'failed';
            self::$j['steps'][$i]['note']   = mb_substr($e->getMessage(), 0, 300);
            throw $e;
        } finally {
            self::$j['steps'][$i]['ms'] = (int) ((microtime(true) - $t) * 1000);
            self::save();
        }
    }
}
function dp_write(string $f, string $data): void
{
    $tmp = $f . '.tmp' . getmypid();
    file_put_contents($tmp, $data);
    chmod($tmp, 0640);
    @chgrp($tmp, filegroup(dirname($f)));
    rename($tmp, $f);
}

/* ---------------------------------------------------------------------------
 *  COMMAND (array lang: walang shell, walang injection)
 *  $o: cwd, in (file), out (file), env, timeout, ok (mga exit code na ayos lang)
 * ------------------------------------------------------------------------- */
function dp_run(array $cmd, array $o = []): array
{
    $env = ['HOME' => getenv('HOME') ?: '/home/administrator', 'PATH' => '/usr/local/bin:/usr/bin:/bin:/usr/sbin', 'LANG' => 'C.UTF-8',
            'GIT_TERMINAL_PROMPT' => '0', 'GIT_EDITOR' => 'true', 'GH_PROMPT_DISABLED' => '1', 'NO_COLOR' => '1'];
    foreach (['XDG_RUNTIME_DIR', 'DBUS_SESSION_BUS_ADDRESS'] as $k) if (getenv($k)) $env[$k] = getenv($k);
    if (empty($env['DBUS_SESSION_BUS_ADDRESS']) && is_dir($d = '/run/user/' . posix_getuid())) $env += ['XDG_RUNTIME_DIR' => $d, 'DBUS_SESSION_BUS_ADDRESS' => "unix:path=$d/bus"];
    // git: account LANG ng gumagawa (DeployAuth). Walang account = walang bisa; hindi ginagamit ang login ng server.
    if ($cmd[0] === 'git') $env = ['ITSM_GH_TOKEN' => DeployAuth::$token !== '' ? DeployAuth::$token : 'none'] + array_diff_key($env, ['XDG_RUNTIME_DIR' => 1, 'DBUS_SESSION_BUS_ADDRESS' => 1]);
    $env = ($o['env'] ?? []) + $env;
    $errF = tempnam(sys_get_temp_dir(), 'dpe');
    $outF = $o['out'] ?? tempnam(sys_get_temp_dir(), 'dpo');
    $p = proc_open($cmd, [0 => ['file', $o['in'] ?? '/dev/null', 'r'], 1 => ['file', $outF, 'w'], 2 => ['file', $errF, 'w']], $pipes, $o['cwd'] ?? dp_root(), $env);
    if (!is_resource($p)) throw new DeployFail('Could not start: ' . $cmd[0]);
    $end = time() + ($o['timeout'] ?? 120);
    while (($s = proc_get_status($p))['running']) {
        if (time() > $end) { proc_terminate($p, 9); proc_close($p); @unlink($errF); throw new DeployFail($cmd[0] . ' took too long and was stopped.'); }
        usleep(40000);
    }
    $code = $s['exitcode'];
    proc_close($p);
    $err = (string) file_get_contents($errF);
    @unlink($errF);
    $out = '';
    if (empty($o['out'])) { $out = (string) file_get_contents($outF); @unlink($outF); }
    if (!in_array($code, $o['ok'] ?? [0], true)) {
        $m = trim($err) !== '' ? trim($err) : trim($out);
        DeployJob::log($m);
        throw new DeployFail($o['fail'] ?? ($cmd[0] . ' ' . ($cmd[1] ?? '') . ' failed: ' . mb_substr($m, -300)));
    }
    return [$out, $err, $code];
}
function dp_git(array $args, array $o = []): string
{
    $pre = ['git', '-c', 'core.quotepath=off', '-c', 'core.askPass=', '-c', 'credential.helper=', '-c', 'credential.helper=!f() { test "$1" = get && echo username=x-access-token && echo "password=$ITSM_GH_TOKEN"; }; f'];
    if (DeployAuth::$login !== '') array_push($pre, '-c', 'user.name=' . DeployAuth::$name, '-c', 'user.email=' . DeployAuth::$email);
    return dp_run(array_merge($pre, $args), $o)[0];
}

/* ---------------------------------------------------------------------------
 *  DATABASE ($which: staging | prod)
 * ------------------------------------------------------------------------- */
function dp_db_conf(string $which): array
{
    $f = dp_conf($which === 'prod' ? 'prod_db' : 'staging_db');
    // Kapag hindi na root ang web (scripts/db_accounts_setup.sh): db_admin.php = root, para sa worker lang
    $adm = dirname($f) . '/db_admin.php';
    if (is_readable($adm)) $f = $adm;
    elseif ($which === 'prod' && !is_readable($f)) $f = dp_conf('prod_db_v1');
    if (!is_readable($f)) throw new DeployFail("The $which database settings cannot be read.");
    $v = [];
    foreach (token_get_all((string) file_get_contents($f)) as $t) $tok[] = $t;           // mga comment ay hindi binabasa
    for ($i = 0; $i < count($tok); $i++) {
        if (is_array($tok[$i]) && $tok[$i][0] === T_VARIABLE) {
            for ($j = $i + 1; is_array($tok[$j] ?? null) && $tok[$j][0] === T_WHITESPACE; $j++);
            if (($tok[$j] ?? '') !== '=') continue;
            for ($j++; is_array($tok[$j] ?? null) && $tok[$j][0] === T_WHITESPACE; $j++);
            if (is_array($tok[$j] ?? null) && $tok[$j][0] === T_CONSTANT_ENCAPSED_STRING) $v[ltrim($tok[$i][1], '$')] = stripcslashes(substr($tok[$j][1], 1, -1));
        }
    }
    $c = ['host' => $v['host'] ?? '', 'user' => $v['user'] ?? '', 'pass' => $v['pass'] ?? '', 'db' => $v['db'] ?? ''];
    if (!preg_match('/^[A-Za-z0-9_]+$/', $c['db'])) throw new DeployFail("The $which database name is not valid.");
    $isStaging = stripos($c['db'], 'staging') !== false;
    if (($which === 'staging') !== $isStaging) throw new DeployFail("Stopped: the $which settings point to the database \"{$c['db']}\".");
    return $c;
}
function dp_db(string $which, string $use = ''): mysqli
{
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $c = dp_db_conf($which);
    $m = new mysqli($c['host'], $c['user'], $c['pass'], $use ?: $c['db']);
    $m->set_charset('utf8mb4');
    return $m;
}
/* Pansamantalang login file ng mysql / mysqldump (hindi nakikita sa ps) */
function dp_mycnf(string $which): string
{
    $c = dp_db_conf($which);
    $f = tempnam(sys_get_temp_dir(), 'dpc');                                            // 0600
    file_put_contents($f, "[client]\nhost={$c['host']}\nuser={$c['user']}\npassword=\"" . addcslashes($c['pass'], '"\\') . "\"\ndefault-character-set=utf8mb4\n");
    register_shutdown_function(static function () use ($f) { @unlink($f); });
    return $f;
}
function dp_dump(string $which, string $db, string $file, array $extra = []): void
{
    $old = umask(077);
    try { dp_run(array_merge(['mysqldump', '--defaults-extra-file=' . dp_mycnf($which), '--single-transaction', '--quick', '--hex-blob'], $extra, [$db]), ['out' => $file, 'timeout' => 900]); }
    finally { umask($old); }
    $f = fopen($file, 'r'); fseek($f, -min(200, filesize($file)), SEEK_END); $tail = stream_get_contents($f); fclose($f);
    if (strpos($tail, 'Dump completed') === false) throw new DeployFail('The database dump is not complete.');
}
function dp_load(string $which, string $db, string $file): void
{
    dp_run(['mysql', '--defaults-extra-file=' . dp_mycnf($which), $db], ['in' => $file, 'timeout' => 900]);
}
function dp_backup(string $which): string
{
    $dir = dp_conf('backup_dir');
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $c = dp_db_conf($which);
    $f = "$dir/{$c['db']}_" . date('Ymd_His') . '.sql';
    dp_dump($which, $c['db'], $f, ['--triggers', '--routines']);
    dp_run(['gzip', '-f', $f]);
    chmod("$f.gz", 0600);
    return "$f.gz";
}

/* ---------------------------------------------------------------------------
 *  STRUCTURE: from -> to (dagdag lang; ang iba ay "review")
 *  OUTPUT : ['create' => [table], 'sql' => [[table, sql, label]], 'review' => [text]]
 * ------------------------------------------------------------------------- */
function dp_schema(mysqli $m, string $db): array
{
    $q = static fn(string $s) => $m->query($s)->fetch_all(MYSQLI_ASSOC);
    $d = "'" . $m->real_escape_string($db) . "'";
    $o = ['t' => [], 'i' => [], 'views' => []];
    foreach ($q("SELECT TABLE_NAME t, TABLE_TYPE y FROM information_schema.TABLES WHERE TABLE_SCHEMA = $d") as $r) { if ($r['y'] === 'BASE TABLE') $o['t'][$r['t']] = []; else $o['views'][] = $r['t']; }
    foreach ($q("SELECT TABLE_NAME t, COLUMN_NAME c, COLUMN_TYPE ty, IS_NULLABLE n, COLUMN_DEFAULT d, EXTRA e, CHARACTER_SET_NAME cs, COLLATION_NAME co FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = $d ORDER BY TABLE_NAME, ORDINAL_POSITION") as $r)
        if (isset($o['t'][$r['t']])) $o['t'][$r['t']][$r['c']] = ['ty' => $r['ty'], 'n' => $r['n'], 'd' => $r['d'], 'e' => $r['e'], 'co' => $r['co']];
    foreach ($q("SELECT TABLE_NAME t, INDEX_NAME i, NON_UNIQUE nu, GROUP_CONCAT(CONCAT('`', COLUMN_NAME, '`', IF(SUB_PART IS NULL, '', CONCAT('(', SUB_PART, ')'))) ORDER BY SEQ_IN_INDEX) c, MAX(INDEX_TYPE) y FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = $d GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE") as $r)
        $o['i'][$r['t']][$r['i']] = ['u' => !$r['nu'], 'c' => $r['c'], 'y' => $r['y']];
    return $o;
}
function dp_col_sql(string $c, array $x, ?string $keepDefault = null): string
{
    $def = $keepDefault ?? $x['d'];
    return "`$c` {$x['ty']}" . ($x['co'] !== null ? " COLLATE {$x['co']}" : '') . ($x['n'] === 'NO' ? ' NOT NULL' : ' NULL') . ($def !== null ? ' DEFAULT ' . $def : '') . ($x['e'] !== '' ? ' ' . $x['e'] : '');
}
/* Mas malawak ba ang bago (walang mawawalang data, gagana pa ang lumang code) */
function dp_widens(array $a, array $b): bool
{
    if ($a['n'] === 'YES' && $b['n'] === 'NO') return false;
    $x = strtolower($a['ty']); $y = strtolower($b['ty']);
    if ($x === $y) return true;
    if (preg_match('/^varchar\((\d+)\)$/', $x, $p)) {
        if (preg_match('/^varchar\((\d+)\)$/', $y, $r)) return (int) $r[1] >= (int) $p[1];
        return in_array($y, ['text', 'mediumtext', 'longtext'], true);
    }
    $rank = ['tinytext' => 1, 'text' => 2, 'mediumtext' => 3, 'longtext' => 4];
    if (isset($rank[$x], $rank[$y])) return $rank[$y] >= $rank[$x];
    if (preg_match('/^(tinyint|smallint|mediumint|int|bigint)(?:\(\d+\))?( unsigned)?$/', $x, $p) && preg_match('/^(tinyint|smallint|mediumint|int|bigint)(?:\(\d+\))?( unsigned)?$/', $y, $r)) {
        $n = ['tinyint' => 1, 'smallint' => 2, 'mediumint' => 3, 'int' => 4, 'bigint' => 5];
        return ($p[2] ?? '') === ($r[2] ?? '') && $n[$r[1]] >= $n[$p[1]];
    }
    if (preg_match('/^enum\((.*)\)$/', $x, $p) && preg_match('/^enum\((.*)\)$/', $y, $r)) return !array_diff(str_getcsv($p[1], ',', "'"), str_getcsv($r[1], ',', "'"));
    return false;
}
function dp_schema_diff(array $from, array $to, string $fromDb = ''): array
{
    $o = ['create' => [], 'sql' => [], 'review' => [], 'extra' => []];
    foreach ($from['t'] as $t => $cols) {
        if (!isset($to['t'][$t])) { $o['create'][] = $t; continue; }
        $prev = '';
        $new  = array_diff_key($cols, $to['t'][$t]);
        $gone = array_diff_key($to['t'][$t], $cols);
        foreach (array_keys($gone) as $c) $o['extra'][] = "$t.$c";
        if ($new && $gone) $o['review'][] = "$t: " . implode(', ', array_keys($gone)) . ' is only in the target and ' . implode(', ', array_keys($new)) . ' is new. This may be a renamed column.';
        foreach ($cols as $c => $x) {
            if (!isset($to['t'][$t][$c])) {
                if (stripos($x['e'], 'auto_increment') !== false) $o['review'][] = "$t.$c: a new auto-increment column must be added by hand.";
                elseif ($x['n'] === 'NO' && $x['d'] === null && stripos($x['e'], 'GENERATED') === false) $o['review'][] = "$t.$c: NOT NULL without a default would break the version that is still running.";
                else $o['sql'][] = [$t, "ADD COLUMN " . dp_col_sql($c, $x) . ($prev !== '' ? " AFTER `$prev`" : ' FIRST'), "$t.$c (new column)"];
            } else {
                $y = $to['t'][$t][$c];
                if ($y['ty'] !== $x['ty'] || $y['n'] !== $x['n'] || $y['d'] !== $x['d'] || $y['e'] !== $x['e']) {
                    // Nawala ang default: itago ang dati para gumana pa ang lumang code
                    $keep = $x['d'] === null && $y['d'] !== null && $x['n'] === 'NO' ? $y['d'] : null;
                    $same = $keep !== null && $y['ty'] === $x['ty'] && $y['n'] === $x['n'] && $y['e'] === $x['e'];
                    if ($same) { /* default lang ang naiba: iwan */ }
                    elseif ($y['e'] === $x['e'] && dp_widens($y, $x)) $o['sql'][] = [$t, "MODIFY COLUMN " . dp_col_sql($c, $x, $keep), "$t.$c: {$y['ty']} to {$x['ty']}"];
                    else $o['review'][] = "$t.$c: {$y['ty']}" . ($y['n'] === 'YES' ? ' NULL' : ' NOT NULL') . " to {$x['ty']}" . ($x['n'] === 'YES' ? ' NULL' : ' NOT NULL') . ' is not a safe change.';
                }
            }
            $prev = $c;
        }
        foreach ($from['i'][$t] ?? [] as $n => $ix) {
            $cur = $to['i'][$t][$n] ?? null;
            if ($cur === null) {
                if ($n === 'PRIMARY') $o['review'][] = "$t: the primary key is different.";
                elseif ($ix['u'] && array_intersect(explode(',', preg_replace('/\(\d+\)|`/', '', $ix['c'])), array_keys($to['t'][$t]))) $o['review'][] = "$t.$n: a new unique rule on existing columns can block the version that is still running.";
                else $o['sql'][] = [$t, 'ADD ' . ($ix['u'] ? 'UNIQUE ' : ($ix['y'] === 'FULLTEXT' ? 'FULLTEXT ' : '')) . "KEY `$n` ({$ix['c']})", "$t.$n (index)"];
            } elseif ($cur !== $ix) $o['review'][] = "$t.$n: the index is different.";
        }
    }
    foreach (array_diff(array_keys($to['t']), array_keys($from['t'])) as $t) $o['extra'][] = $t;
    if ($o['create'] && array_diff(array_keys($to['t']), array_keys($from['t']))) $o['review'][] = 'Tables only in the target (' . implode(', ', array_diff(array_keys($to['t']), array_keys($from['t']))) . ') together with new tables. This may be a renamed table.';
    return $o;
}
/* Ilapat ang mga dagdag. $review=true: pinapayagan ang review (staging copy lang). */
function dp_schema_apply(mysqli $m, string $fromDb, string $toDb, array $d): string
{
    $m->select_db($toDb);
    foreach ($d['create'] as $t) {
        $sql = $m->query("SHOW CREATE TABLE `$fromDb`.`$t`")->fetch_row()[1];
        $sql = preg_replace('/ AUTO_INCREMENT=\d+/', '', $sql);
        $m->query('SET FOREIGN_KEY_CHECKS=0');
        $m->query(preg_replace('/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', $sql));
        $m->query('SET FOREIGN_KEY_CHECKS=1');
        DeployJob::log("   + table $t");
    }
    foreach ($d['sql'] as [$t, $s, $l]) { $m->query("ALTER TABLE `$t` $s"); DeployJob::log("   + $l"); }
    return count($d['create']) . ' new tables, ' . count($d['sql']) . ' column and index changes';
}
/* Pansamantalang config folder na nakaturo sa ibang database (ITSM_CONFIG_DIR) */
function dp_conf_dir(string $which, string $db): string
{
    $c = dp_db_conf($which);
    $base = sys_get_temp_dir() . '/dpconf' . bin2hex(random_bytes(6));
    $dir  = $base . '/' . ($which === 'prod' ? 'production' : 'staging');
    mkdir($base, 0700); mkdir($dir, 0700);
    file_put_contents("$dir/db.php", '<?php $host=' . var_export($c['host'], true) . ';$user=' . var_export($c['user'], true) . ';$pass=' . var_export($c['pass'], true) . ';$db=' . var_export($db, true)
        . ';mysqli_report(MYSQLI_REPORT_OFF);$conn=new mysqli($host,$user,$pass,$db);if($conn->connect_error)die("Connection failed");');
    file_put_contents("$dir/mail.php", "<?php return [];");                              // walang email habang nagmi-migrate
    chmod("$dir/db.php", 0600);
    register_shutdown_function(static function () use ($base, $dir) { @unlink("$dir/db.php"); @unlink("$dir/mail.php"); @rmdir($dir); @rmdir($base); });
    return $dir;
}
/* Mga migration ng app ($code = ugat ng code): schema functions, migrate_*.php */
function dp_migrate(string $code, string $which, string $db): string
{
    $env = ['ITSM_CONFIG_DIR' => dp_conf_dir($which, $db)];
    $n = 0;
    dp_run(['php', "$code/scripts/deploy/schema_boot.php", $db], ['env' => $env, 'cwd' => $code, 'timeout' => 300]);
    foreach (['migrate_item_groups', 'migrate_issuance', 'migrate_notifications', 'migrate_ticket_read', 'migrate_permissions'] as $s) {
        $f = "$code/scripts/$s.php";
        if (!is_file($f)) continue;
        $a = ['php', $f];
        if ($s === 'migrate_permissions') $a[] = '--apply';
        if ($which === 'prod') $a[] = '--allow-non-staging';
        [$o] = dp_run($a, ['env' => $env, 'cwd' => $code, 'timeout' => 600]);
        DeployJob::log("   $s: " . (trim(strrchr("\n" . trim($o), "\n")) ?: 'ok'));
        $n++;
    }
    return "$n migration scripts";
}
