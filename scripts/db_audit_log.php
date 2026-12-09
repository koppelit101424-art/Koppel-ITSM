<?php
/*
 * ============================================================================
 *  DB AUDIT LOG - basahin ang MySQL audit log (server_audit) nang maayos
 * ============================================================================
 *  ANO ITO : Ang MariaDB audit log (/var/lib/mysql/server_audit.log*) ay hindi
 *            nakikita sa MySQL Workbench (error log lang ang "Server Logs"
 *            doon). Ito ang listahan ng sign-in at INSERT / UPDATE / DELETE,
 *            kasama ang ITSM user mula sa tatak na /*ITSM u=.. n=..* / .
 *
 *  GAMIT   : sudo php scripts/db_audit_log.php                  # huling 50
 *            sudo php scripts/db_audit_log.php -n 200
 *            sudo php scripts/db_audit_log.php --user reynier162000
 *            sudo php scripts/db_audit_log.php --itsm 628       # ITSM user_id
 *            sudo php scripts/db_audit_log.php --date 20261207  # isang araw
 *            sudo php scripts/db_audit_log.php --event CONNECT  # CONNECT | QUERY | FAILED_CONNECT ...
 *            sudo php scripts/db_audit_log.php --db inventory_db_staging
 *            sudo php scripts/db_audit_log.php --find "user_tb"
 *            (puwedeng pagsamahin; --all = kasama ang lumang file .1 .. .20)
 *
 *  DATA    : /var/lib/mysql/server_audit.log (+ .1 ... kapag --all)
 *  OUTPUT  : Talaan sa terminal: oras | MySQL user | event | database | ITSM user | query
 *            Binabasa lang; walang binabago.
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') exit;
$o = getopt('n:', ['user:', 'itsm:', 'date:', 'event:', 'db:', 'find:', 'all', 'file:', 'help']);
if (isset($o['help'])) { preg_match('/GAMIT\s*:(.*?)\*\s+DATA/s', (string) file_get_contents(__FILE__), $m); echo preg_replace('/^\s*\*\s?/m', '', $m[1] ?? ''), "\n"; exit; }
$base = $o['file'] ?? '/var/lib/mysql/server_audit.log';
if (!is_readable($base)) { fwrite(STDERR, "Cannot read $base. Run with sudo.\n"); exit(1); }
$files = [$base];
if (isset($o['all'])) { for ($i = 1; $i <= 99 && is_file("$base.$i"); $i++) $files[] = "$base.$i"; $files = array_reverse($files); }
$limit = max(1, (int) ($o['n'] ?? 50));

$rows = [];
foreach ($files as $f) {
    $h = fopen($f, 'r');
    while (($line = fgets($h)) !== false) {
        // 20261207 14:58:07,host,user,client,connid,queryid,EVENT,db,'object',retcode
        $p = explode(',', rtrim($line, "\r\n"), 9);
        if (count($p) < 9) continue;
        [$ts, , $user, $client, $conn, , $ev, $db, $rest] = $p;
        $obj = $rest; $ret = '';
        if (preg_match('/^(.*),(-?\d+)$/s', $rest, $x)) { $obj = $x[1]; $ret = $x[2]; }
        $obj = trim($obj);
        if (strlen($obj) > 1 && $obj[0] === "'" && substr($obj, -1) === "'") $obj = stripcslashes(substr($obj, 1, -1));
        $itsm = '';
        if (preg_match('~/\*ITSM ([^*]*)\*/\s*~', $obj, $t)) {
            $obj = str_replace($t[0], '', $obj);
            parse_str(str_replace(' ', '&', $t[1]), $kv);
            $itsm = ($kv['u'] ?? '?') . (isset($kv['n']) ? ' ' . str_replace('_', ' ', $kv['n']) : '') . (isset($kv['by']) ? ' (view as by ' . $kv['by'] . ')' : '');
        }
        if (isset($o['user']) && strcasecmp($user, $o['user']) !== 0) continue;
        if (isset($o['itsm']) && strpos($itsm . ' ', $o['itsm'] . ' ') !== 0) continue;
        if (isset($o['date']) && strpos($ts, $o['date']) !== 0) continue;
        if (isset($o['event']) && stripos($ev, $o['event']) === false) continue;
        if (isset($o['db']) && strcasecmp($db, $o['db']) !== 0) continue;
        if (isset($o['find']) && stripos($obj, $o['find']) === false) continue;
        $rows[] = [$ts, $user . '@' . $client, $ev . ($ret !== '' && $ret !== '0' ? " (err $ret)" : ''), $db, $itsm, preg_replace('/\s+/', ' ', $obj)];
        if (count($rows) > $limit * 4) $rows = array_slice($rows, -$limit);
    }
    fclose($h);
}
$rows = array_slice($rows, -$limit);
if (!$rows) { echo "No matching entries.\n"; exit; }
$w = (int) (getenv('COLUMNS') ?: 200);
printf("%-17s  %-24s  %-26s  %-22s  %-22s  %s\n", 'TIME', 'MYSQL USER', 'EVENT', 'DATABASE', 'ITSM USER', 'QUERY');
foreach ($rows as [$ts, $u, $ev, $db, $itsm, $q]) {
    $head = sprintf("%-17s  %-24s  %-26s  %-22s  %-22s  ", $ts, mb_strimwidth($u, 0, 24, '…'), mb_strimwidth($ev, 0, 26, '…'), mb_strimwidth($db, 0, 22, '…'), mb_strimwidth($itsm, 0, 22, '…'));
    echo $head, mb_strimwidth($q, 0, max(40, $w - strlen($head)), '…'), "\n";
}
