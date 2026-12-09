<?php
/*
 * ============================================================================
 *  DB AUDIT IMPORT - MySQL audit log -> database na nababasa ng ITSM Logs
 * ============================================================================
 *  ANO ITO : Binabasa ang bagong linya ng MariaDB audit log (server_audit) at
 *            isinusulat sa database na itsm_audit, hiwalay bawat environment:
 *              inventory_db_staging -> itsm_audit.log_staging
 *              inventory_db         -> itsm_audit.log_production
 *              ibang database (warranty, mysql ...) -> hindi kinukuha
 *            Sign-in na walang database (password check ng ITSM) -> sa dalawa.
 *            Hindi kinukuha: DISCONNECT, at CONNECT ng app accounts mula sa
 *            localhost (bawat page = ilang connect; walang silbi sa log).
 *            Ang tatak na / *ITSM u=.. n=.. by=.. p=.. r=..* / ay hinihiwalay
 *            sa sariling column (ITSM user).
 *
 *  GAMIT   : Tumatakbo bawat minuto bilang root (/etc/cron.d/itsm-db-audit;
 *            ini-install ng scripts/db_audit_setup.sh sa
 *            /usr/local/libexec/itsm-db-audit-import.php).
 *              php itsm-db-audit-import.php            # isang takbo
 *              php itsm-db-audit-import.php --status   # huling takbo
 *            Pang-test: ITSM_AUDIT_CONF=<json> ITSM_AUDIT_STATE=<dir>
 *
 *  DATA    : /etc/itsm-db-audit/importer.json  (log, targets, quiet_connect, keep_days, cnf)
 *            /etc/itsm-db-audit/writer.cnf     (MySQL login ng itsm_audit_writer; root 600)
 *            /var/lib/itsm-db-audit/state.json (inode + offset ng nabasa na)
 *  OUTPUT  : Rows sa itsm_audit.log_*; walang output kapag tahimik.
 *            Ligtas ulitin: INSERT IGNORE + unique key; ang offset ay
 *            inuusad lang kapag naisulat na.
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') exit(1);

$confFile = getenv('ITSM_AUDIT_CONF') ?: '/etc/itsm-db-audit/importer.json';
$stateDir = getenv('ITSM_AUDIT_STATE') ?: '/var/lib/itsm-db-audit';
$conf = json_decode((string) @file_get_contents($confFile), true);
if (!is_array($conf)) { fwrite(STDERR, "Cannot read $confFile\n"); exit(1); }
$conf += ['log' => '/var/lib/mysql/server_audit.log', 'targets' => [], 'quiet_connect' => [], 'keep_days' => 180,
          'cnf' => '/etc/itsm-db-audit/writer.cnf', 'db' => 'itsm_audit', 'max_lines' => 200000];

if (!is_dir($stateDir)) mkdir($stateDir, 0700, true);
$stateFile = "$stateDir/state.json";
$state = json_decode((string) @file_get_contents($stateFile), true) ?: ['ino' => 0, 'off' => 0, 'purged' => '', 'last_run' => 0, 'last_rows' => 0];

if (in_array('--status', $argv, true)) {
    echo 'Last run : ', $state['last_run'] ? date('Y-m-d H:i:s', $state['last_run']) : 'never', "\n";
    echo 'Rows     : ', (int) ($state['last_rows'] ?? 0), " (last run)\n";
    echo 'Position : inode ', $state['ino'], ', byte ', $state['off'], "\n";
    if (!empty($state['error'])) echo 'Error    : ', $state['error'], "\n";
    exit(0);
}

// Isang takbo lang sa isang pagkakataon
$lock = fopen("$stateDir/import.lock", 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);

$save = static function (array $s) use ($stateFile): void {
    $tmp = "$stateFile.tmp";
    file_put_contents($tmp, json_encode($s));
    chmod($tmp, 0600);
    rename($tmp, $stateFile);
};

/* ---------- MySQL (writer account) ---------- */
$c = parse_ini_file($conf['cnf'], true, INI_SCANNER_RAW);
$cl = $c['client'] ?? [];
mysqli_report(MYSQLI_REPORT_OFF);
$db = @new mysqli($cl['host'] ?? 'localhost', $cl['user'] ?? '', trim((string) ($cl['password'] ?? ''), '"'), $conf['db'], (int) ($cl['port'] ?? 3306));
if ($db->connect_errno) { $state['error'] = 'MySQL: ' . $db->connect_error; $state['last_run'] = time(); $save($state); exit(1); }
$db->set_charset('utf8mb4');

/* ---------- Isang linya -> row ---------- */
// 20261207 15:17:23,host,user,client,connid,queryid,EVENT,db,'object',retcode
function audit_parse(string $line): ?array
{
    $p = explode(',', $line, 9);
    if (count($p) < 9 || !preg_match('/^(\d{4})(\d{2})(\d{2}) (\d{2}:\d{2}:\d{2})$/', $p[0], $t)) return null;
    [, , $user, $client, $conn, $qid, $ev, $dbn, $rest] = $p;
    $obj = $rest; $ret = 0;
    if (preg_match('/^(.*),(-?\d+)$/s', $rest, $x)) { $obj = $x[1]; $ret = (int) $x[2]; }
    $obj = trim($obj);
    if ($obj !== '' && $obj[0] === "'") $obj = substr($obj, 1, substr($obj, -1) === "'" && strlen($obj) > 1 ? -1 : null);   // naputol (1024): walang dulong '
    $obj = strtr($obj, ['\\n' => "\n", '\\r' => '', '\\t' => "\t", "\\'" => "'", '\\\\' => '\\']);
    $r = ['ts' => "$t[1]-$t[2]-$t[3] $t[4]", 'mysql_user' => substr($user, 0, 80), 'client' => substr($client, 0, 80),
          'conn_id' => (int) $conn, 'query_id' => (int) $qid, 'event' => substr($ev, 0, 20), 'db_name' => substr($dbn, 0, 64),
          'itsm_uid' => null, 'itsm_name' => '', 'itsm_by' => null, 'itsm_portal' => '', 'itsm_req' => '',
          'kind' => 'other', 'table_name' => '', 'query' => '', 'retcode' => $ret];
    if (preg_match('~^/\*ITSM ([^*]*)\*/\s*~', $obj, $m)) {
        $obj = (string) preg_replace('~^(?:/\*ITSM [^*]*\*/\s*)+~', '', $obj);     // isa o higit pang tatak
        foreach (explode(' ', trim($m[1])) as $kv) {
            [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
            if ($k === 'u') $r['itsm_uid'] = (int) $v;
            elseif ($k === 'n') $r['itsm_name'] = substr(str_replace('_', ' ', $v), 0, 80);
            elseif ($k === 'by') $r['itsm_by'] = (int) $v;
            elseif ($k === 'p') $r['itsm_portal'] = substr($v, 0, 10);
            elseif ($k === 'r') $r['itsm_req'] = substr($v, 0, 20);
        }
    }
    $r['query'] = $obj;
    if ($ev === 'CONNECT') $r['kind'] = 'connect';
    elseif ($ev === 'FAILED_CONNECT') $r['kind'] = 'failed';
    elseif (preg_match('/^\s*(INSERT|REPLACE|UPDATE|DELETE|CREATE|ALTER|DROP|RENAME|TRUNCATE)\b/i', $obj, $k)) {
        $w = strtoupper($k[1]);
        $r['kind'] = in_array($w, ['INSERT', 'REPLACE'], true) ? 'insert' : (in_array($w, ['UPDATE', 'DELETE'], true) ? strtolower($w) : 'schema');
        // Laman ng trigger (hal. audit_change_tb ... VALUES (@itsm_req, ... NEW.`x`)): hindi direktang ginawa ng tao
        if ($r['kind'] !== 'schema' && preg_match('/\b(?:NEW|OLD)\.`?\w/', $obj)) $r['kind'] = 'trigger';
        $id = '((?:`[^`]+`|\w+)(?:\.(?:`[^`]+`|\w+))?)';
        if (preg_match('/^\s*(?:INSERT|REPLACE)(?:\s+(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE))*\s+(?:INTO\s+)?' . $id
                     . '|^\s*UPDATE\s+(?:(?:LOW_PRIORITY|IGNORE)\s+)*' . $id
                     . '|^\s*DELETE\s+(?:(?:LOW_PRIORITY|QUICK|IGNORE)\s+)*(?:\w+\s+)?FROM\s+' . $id
                     . '|^\s*(?:CREATE|ALTER|DROP|TRUNCATE)\s+(?:OR\s+REPLACE\s+)?(?:TEMPORARY\s+)?(?:TABLE|TRIGGER|INDEX|VIEW)\s+(?:IF\s+(?:NOT\s+)?EXISTS\s+)?' . $id . '/i', $obj, $tm)) {
            $name = (string) (array_values(array_filter(array_slice($tm, 1), 'strlen'))[0] ?? '');
            $name = substr($name, (int) strrpos('.' . $name, '.'));          // db.table -> table
            $r['table_name'] = substr(trim($name, '`'), 0, 64);
        }
    }
    return $r;
}

/* ---------- Saan ilalagay ---------- */
$route = static function (array $r) use ($conf): array {
    if ($r['event'] === 'DISCONNECT') return [];
    // Network Monitor worker: resulta ng bawat check (libo-libo bawat araw), hindi gawa ng tao
    if (preg_match('/^netmon_(beat|state|stat)_tb$/', (string) ($r['table_name'] ?? ''))) return [];
    if ($r['kind'] === 'connect' && in_array($r['mysql_user'], $conf['quiet_connect'], true) && in_array($r['client'], ['localhost', '127.0.0.1', '::1'], true)) return [];
    if ($r['db_name'] === '') return in_array($r['kind'], ['connect', 'failed'], true) ? array_values($conf['targets']) : [];
    return isset($conf['targets'][$r['db_name']]) ? [$conf['targets'][$r['db_name']]] : [];
};

$cols = ['ts', 'mysql_user', 'client', 'conn_id', 'query_id', 'event', 'db_name', 'kind', 'table_name',
         'itsm_uid', 'itsm_name', 'itsm_by', 'itsm_portal', 'itsm_req', 'query', 'retcode'];
$flush = static function (array &$buf) use ($db, $cols): bool {
    foreach ($buf as $table => $rows) {
        if (!$rows || !preg_match('/^log_\w+$/', $table)) continue;
        foreach (array_chunk($rows, 300) as $chunk) {
            $vals = [];
            foreach ($chunk as $r) {
                $v = [];
                foreach ($cols as $k) $v[] = $r[$k] === null ? 'NULL' : (is_int($r[$k]) ? (string) $r[$k] : "'" . $db->real_escape_string((string) $r[$k]) . "'");
                $vals[] = '(' . implode(',', $v) . ')';
            }
            if (!$db->query("INSERT IGNORE INTO `$table` (" . implode(',', $cols) . ') VALUES ' . implode(',', $vals))) return false;
        }
    }
    $buf = [];
    return true;
};

/* ---------- Basahin ang file mula sa naiwang lugar ---------- */
$log = $conf['log'];
clearstatcache();
$cur = @stat($log);
if (!$cur) { $state['error'] = "Cannot read $log"; $state['last_run'] = time(); $save($state); exit(1); }
$plan = [];                                              // [file, inode, simula]
if ((int) $state['ino'] && (int) $state['ino'] !== (int) $cur['ino']) {
    // Na-rotate: tapusin muna ang lumang file (log.1, log.2 ...)
    for ($i = 1; $i <= 99 && is_file("$log.$i"); $i++) {
        $s = stat("$log.$i");
        if ((int) $s['ino'] === (int) $state['ino']) { $plan[] = ["$log.$i", (int) $s['ino'], (int) $state['off']]; break; }
    }
    $plan[] = [$log, (int) $cur['ino'], 0];
} else {
    $plan[] = [$log, (int) $cur['ino'], (int) $state['ino'] ? min((int) $state['off'], (int) $cur['size']) : 0];
}
if ((int) $state['ino'] === (int) $cur['ino'] && (int) $state['off'] > (int) $cur['size']) $plan = [[$log, (int) $cur['ino'], 0]];   // pinutol ang file

$total = 0; $budget = (int) $conf['max_lines']; $buf = [];
foreach ($plan as [$file, $ino, $off]) {
    $h = @fopen($file, 'r');
    if (!$h) continue;
    fseek($h, $off);
    $pos = $off;
    while ($budget > 0 && ($line = fgets($h)) !== false) {
        if (substr($line, -1) !== "\n") break;           // hindi pa buo ang linya: sa susunod na takbo
        $pos += strlen($line);
        $budget--;
        $r = audit_parse(rtrim($line, "\r\n"));
        if (!$r) continue;
        foreach ($route($r) as $t) { $buf[$t][] = $r; $total++; }
        if ($budget % 2000 === 0) {
            if (!$flush($buf)) { $state['error'] = 'Insert failed: ' . $db->error; $state['last_run'] = time(); $save($state); exit(1); }
            $state['ino'] = $ino; $state['off'] = $pos; $save($state);
        }
    }
    fclose($h);
    if (!$flush($buf)) { $state['error'] = 'Insert failed: ' . $db->error; $state['last_run'] = time(); $save($state); exit(1); }
    $state['ino'] = $ino; $state['off'] = $pos;
    $save($state);
    if ($budget <= 0) break;                             // ubos na: ituloy sa susunod na takbo (hindi lalaktawan ang lumang file)
}

/* ---------- Lumang rows: isang beses bawat araw ---------- */
$today = date('Y-m-d');
if (($state['purged'] ?? '') !== $today) {
    $keep = max(7, (int) $conf['keep_days']);
    foreach (array_unique(array_values($conf['targets'])) as $t) {
        if (!preg_match('/^log_\w+$/', $t)) continue;
        do { $db->query("DELETE FROM `$t` WHERE ts < NOW() - INTERVAL $keep DAY LIMIT 10000"); } while ($db->affected_rows > 0);
    }
    $state['purged'] = $today;
}
unset($state['error']);
$state['last_run'] = time(); $state['last_rows'] = $total;
$save($state);
