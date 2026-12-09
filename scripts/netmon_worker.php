<?php
/*
 * ============================================================================
 *  NETWORK MONITOR WORKER (tumatakbo palagi sa background)
 * ============================================================================
 *  ANO ITO : Ang tagasuri ng Network Monitor. Bawat segundo, tinitingnan kung
 *            aling entry ang dapat nang i-check (ayon sa interval / retry, o
 *            pinindot ang "Check now"), at sabay-sabay silang sinusuri:
 *              ping -> /usr/bin/ping, tcp -> socket, http/keyword/json -> curl_multi,
 *              dns/smtp/snmp/mysql/... -> scripts/netmon_probe.php,
 *              group -> galing sa mga miyembro, push -> may dumating ba sa
 *              ITSM/netmon_push.php, manual -> itinakda ng admin.
 *            Nagpapadala rin ng babala: ulit ng Down (resend), certificate
 *            at domain (RDAP, isang beses bawat araw) na malapit mag-expire.
 *            Isinusulat ang resulta (netmon_beat_tb, netmon_state_tb,
 *            netmon_stat_tb), ipinapadala sa page nang realtime (hub topic
 *            'netmon'), at nagpapadala ng notification kapag Down / Up ulit.
 *            Isa lang ang tumatakbo bawat database (MySQL GET_LOCK), kaya
 *            ligtas kahit dalawa ang code copy (Production 1 at 2).
 *
 *  GAMIT   : scripts/netmon.sh start | stop | status | ensure | install-cron
 *            (o direkta para sa test: php scripts/netmon_worker.php --once)
 *
 *  DATA    : ITSM/includes/db.php (app account ng config), netmon_* tables
 *            (ITSM/shared/helpers/netmon.php), .realtime/config.php (hub)
 *
 *  OUTPUT  : Log lines sa stdout (.realtime/netmon.log kapag galing sa netmon.sh).
 *            Exit 0 = itinigil; 1 = error sa DB (bubuhayin ulit ng cron 'ensure');
 *            3 = may iba nang tumatakbo para sa database na ito.
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');
set_time_limit(0);

$ROOT = dirname(__DIR__);
require $ROOT . '/ITSM/includes/db.php';
require_once $ROOT . '/ITSM/shared/helpers/netmon.php';
require_once $ROOT . '/ITSM/shared/helpers/realtime.php';
require_once $ROOT . '/ITSM/shared/helpers/notifications.php';
mysqli_report(MYSQLI_REPORT_OFF);

$ONCE = in_array('--once', $argv, true);          // isang ikot lang (test)
$say = static function (string $m): void { echo '[' . date('Y-m-d H:i:s') . '] ' . $m . "\n"; };

if (!netmon_schema($conn)) { $say('Cannot create the netmon tables: ' . $conn->error); exit(1); }
$dbName = (string) $conn->query('SELECT DATABASE()')->fetch_row()[0];
$lock = 'itsm_netmon_' . $dbName;
if ((int) $conn->query("SELECT GET_LOCK('" . $conn->real_escape_string($lock) . "', 0)")->fetch_row()[0] !== 1) {
    $say("Another worker is already running for $dbName.");
    exit(3);
}
$say("Network Monitor worker started (db $dbName, pid " . getmypid() . ').');

$stop = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT, SIGHUP] as $sig) pcntl_signal($sig, static function () use (&$stop) { $stop = true; });
}

$q = static function (string $sql) use ($conn, $say) {
    $r = $conn->query($sql);
    if ($r === false) {
        $say('DB error: ' . $conn->error);
        if (in_array($conn->errno, [2006, 2013], true) || !@$conn->ping()) { $say('Lost the database connection. Exiting (cron will restart).'); exit(1); }
    }
    return $r;
};
$dt = static fn(?float $t = null) => date('Y-m-d H:i:s', (int) ($t ?? time()));
$esc = static fn($v) => $v === null ? 'NULL' : "'" . $conn->real_escape_string((string) $v) . "'";
$num = static fn($v) => $v === null ? 'NULL' : (string) (0 + $v);

$multi = curl_multi_init();
$running = [];          // monitor_id => NetmonCheck
$curlOwner = [];        // spl_object_id(curl) => monitor_id
$pending = ['beats' => [], 'states' => [], 'stats' => [], 'rt' => [], 'notify' => []];
$lastFlush = 0.0;
$lastBeat = 0.0;
$pruned = '';
$MAX_PARALLEL = 48;
$mem = [];              // monitor_id => huling estado sa memory (bago pa maisulat sa DB)
$forceDue = [];         // group_id => true (nagbago ang isang miyembro: suriin agad ang grupo)
$rdapRun = [];          // monitor_id => NetmonCheck (domain expiry, RDAP)
$rdapCache = [];        // domain => [resulta, oras] (iisang lookup kahit maraming entry)

/* --------------------------------------------------------------------------
 * Resulta -> status (retries / pending / upside-down) -> ilagay sa pila
 * -------------------------------------------------------------------------- */
$record = static function (array $m, array $res, float $startedAt) use (&$pending, &$mem, &$forceDue, $dt) {
    $now = time();
    $id = (int) $m['monitor_id'];
    $mtype = (string) $m['mtype'];
    $prev = $m['status'] === null ? null : (int) $m['status'];
    $ok = (bool) $res['ok'];
    $msg = (string) $res['msg'];
    if (!empty($m['upside_down']) && !isset($res['maint']) && !in_array($mtype, ['group', 'manual'], true)) {
        $ok = !$ok; $msg = ($ok ? 'Upside down: ' : 'Upside down (reachable): ') . $msg;
    }
    $retries = in_array($mtype, ['group', 'manual'], true) ? 0 : (int) $m['retries'];
    $fails = (int) $m['fail_count'];
    if (isset($res['maint'])) {
        $status = NETMON_ST_MAINT; $fails = 0; $next = $now + (int) $m['interval_s'];
    } elseif ($ok) {
        $status = NETMON_ST_UP; $fails = 0; $next = $now + (int) $m['interval_s'];
    } else {
        $fails++;
        if ($fails <= $retries && $prev !== NETMON_ST_DOWN) { $status = NETMON_ST_PENDING; $next = $now + (int) $m['retry_s']; }
        else { $status = NETMON_ST_DOWN; $next = $now + (int) $m['interval_s']; }
    }
    $downCount = $status === NETMON_ST_DOWN ? (int) ($m['down_count'] ?? 0) + 1 : 0;
    // Push: ang susunod na tingin ay batay sa huling push (hindi sa oras ng check), para Down agad pagkalipas ng interval
    if ($mtype === 'push' && $status === NETMON_ST_UP && !empty($m['push_at'])) $next = max($now + 1, strtotime($m['push_at']) + (int) $m['interval_s'] + 11);
    // Mahalagang beat (incident): unang beat, o tunay na nagbago (hindi kasama ang Pending)
    if ($prev === null) $important = true;
    elseif ($status === NETMON_ST_PENDING) $important = false;
    elseif ($prev === NETMON_ST_PENDING) $important = ($status === NETMON_ST_DOWN);
    else $important = ($status !== $prev);
    $ping = ($status === NETMON_ST_UP || $status === NETMON_ST_PENDING) ? $res['ping'] : ($ok ? $res['ping'] : null);
    if ($status === NETMON_ST_MAINT) $ping = null;
    $at = $dt($now);

    // Certificate expiry: babala sa cert_days, 7, 3, 1 araw (isang beses bawat antas)
    $prevW = empty($m['cert_warned']) ? null : (int) $m['cert_warned'];
    $certWarn = null;                       // null = huwag galawin; 0 = burahin; n = antas
    if (!empty($res['cert'])) {
        $days = (int) floor((strtotime($res['cert']) - $now) / 86400);
        $lvl = netmon_warn_level($days, (int) ($m['cert_days'] ?? 14));
        if ($lvl === null || empty($m['cert_notify']) || empty($m['notify'])) {
            $certWarn = 0;
        } else {
            if ($prevW === null || $lvl < $prevW) {
                $pending['notify'][] = [$id, 'cert', (string) $m['name'], ($days < 0 ? 'The certificate EXPIRED ' . -$days . ' day(s) ago' : 'The certificate expires in ' . $days . ' day(s)') . ' · ' . date('M j, Y', strtotime($res['cert'])), null];
            }
            $certWarn = $lvl;
        }
    }

    $mem[$id] = ['status' => $status, 'fail_count' => $fails, 'next_check' => $dt($next), 'down_count' => $downCount,
                 'cert_warned' => $certWarn === null ? ($prevW ?? null) : ($certWarn ?: null),
                 'last_change' => ($important || $m['last_change'] === null) ? $at : $m['last_change'], 'started' => $dt($startedAt)];
    $pending['beats'][] = [$id, $status, $ping, $msg, $important ? 1 : 0, $at];
    $pending['states'][$id] = [$id, $status, $ping, $msg, $fails, $at, $dt($next),
                               ($important || $m['last_change'] === null) ? $at : $m['last_change'], $res['cert'] ?? null, $dt($startedAt),
                               $downCount, $certWarn];
    if ($important && !empty($m['parent_id'])) $forceDue[(int) $m['parent_id']] = true;
    if ($status === NETMON_ST_UP || $status === NETMON_ST_DOWN) {
        foreach (['h' => date('Y-m-d H:00:00', $now), 'd' => date('Y-m-d 00:00:00', $now)] as $p => $start) {
            $k = "$id|$p|$start";
            $s = $pending['stats'][$k] ?? [$id, $p, $start, 0, 0, 0.0, 0, null, null];
            if ($status === NETMON_ST_UP) $s[3]++; else $s[4]++;
            if ($ping !== null) { $s[5] += $ping; $s[6]++; $s[7] = $s[7] === null ? $ping : min($s[7], $ping); $s[8] = $s[8] === null ? $ping : max($s[8], $ping); }
            $pending['stats'][$k] = $s;
        }
    }
    $pending['rt'][] = ['id' => $id, 's' => $status, 'p' => $ping, 'm' => $msg, 't' => $at, 'i' => $important ? 1 : 0, 'n' => $dt($next)];
    if ($important && !empty($m['notify']) && $prev !== null && ($status === NETMON_ST_DOWN || ($status === NETMON_ST_UP && $prev === NETMON_ST_DOWN))) {
        $pending['notify'][] = [$id, $status === NETMON_ST_DOWN ? 'down' : 'up', (string) $m['name'], $msg, $m['last_change']];
    }
    // Resend: ulitin ang Down notification bawat X sunod-sunod na Down
    $every = (int) ($m['resend_every'] ?? 0);
    if (!$important && $status === NETMON_ST_DOWN && $every > 0 && !empty($m['notify']) && $downCount > 1 && ($downCount - 1) % $every === 0) {
        $pending['notify'][] = [$id, 'still', (string) $m['name'], $msg, $m['last_change']];
    }
    return $status;
};

/* --------------------------------------------------------------------------
 * Group: status galing sa mga miyembro (aktibo at na-check na)
 * -------------------------------------------------------------------------- */
$groupResult = static function (int $gid, array $monitors): array {
    $n = 0; $down = []; $pend = 0; $maint = 0;
    foreach ($monitors as $c) {
        if ((int) ($c['parent_id'] ?? 0) !== $gid || $c['status'] === null || $c['mtype'] === 'group') continue;
        $n++;
        $s = (int) $c['status'];
        if ($s === NETMON_ST_DOWN) $down[] = (string) $c['name'];
        elseif ($s === NETMON_ST_PENDING) $pend++;
        elseif ($s === NETMON_ST_MAINT) $maint++;
    }
    if ($n === 0) return ['ok' => true, 'ping' => null, 'msg' => 'No checked monitors in this group yet'];
    if ($down) return ['ok' => false, 'ping' => null, 'msg' => count($down) . " of $n down: " . implode(', ', array_slice($down, 0, 5)) . (count($down) > 5 ? '…' : '')];
    if ($maint === $n) return ['ok' => true, 'ping' => null, 'msg' => 'All members are under maintenance', 'maint' => 1];
    $up = $n - $pend - $maint;
    return ['ok' => true, 'ping' => null, 'msg' => ($up === $n ? "All $n up" : "$up of $n up") . ($pend ? " · $pend retrying" : '') . ($maint ? " · $maint in maintenance" : '')];
};

/* Push: may dumating ba sa loob ng interval (+10s palugit)? */
$pushResult = static function (array $m, int $now): array {
    if ($m['push_at'] === null) return ['ok' => false, 'ping' => null, 'msg' => 'No push received yet'];
    $age = $now - strtotime($m['push_at']);
    if ($age > (int) $m['interval_s'] + 10) return ['ok' => false, 'ping' => null, 'msg' => 'No push received for ' . netmon_human_secs($age)];
    $up = (int) $m['push_status'] !== 0;
    return ['ok' => $up, 'ping' => $m['push_ping'] === null ? null : round((float) $m['push_ping'], 2),
            'msg' => $m['push_msg'] !== '' && $m['push_msg'] !== null ? (string) $m['push_msg'] : ($up ? 'Push received' : 'Push reported DOWN')];
};

/* Domain expiry (RDAP) -> state + babala */
$applyDomain = static function (int $id, array $m, array $res) use (&$pending, $q, $esc, $dt) {
    $now = time();
    $exp = $res['ok'] ? ($res['expiry'] ?? null) : null;
    $prevW = empty($m['domain_warned']) ? null : (int) $m['domain_warned'];
    $warn = $prevW;
    if ($exp) {
        $days = (int) floor((strtotime($exp) - $now) / 86400);
        $lvl = netmon_warn_level($days, (int) ($m['domain_days'] ?? 30));
        if ($lvl !== null && ($prevW === null || $lvl < $prevW) && !empty($m['notify'])) {
            $pending['notify'][] = [$id, 'domain', (string) $m['name'], 'Domain ' . $res['msg'] . ($days < 0 ? ' EXPIRED ' . -$days . ' day(s) ago' : ' expires in ' . $days . ' day(s)') . ' · ' . date('M j, Y', strtotime($exp)), null];
        }
        $warn = $lvl;
    }
    $q('INSERT INTO netmon_state_tb (monitor_id, domain_expiry, domain_checked, domain_msg, domain_warned) VALUES ('
       . $id . ',' . $esc($exp) . ',' . $esc($dt($now)) . ',' . $esc(mb_substr((string) $res['msg'], 0, 250)) . ',' . ($warn === null ? 'NULL' : (int) $warn) . ')'
       . ' ON DUPLICATE KEY UPDATE domain_expiry = COALESCE(VALUES(domain_expiry), domain_expiry), domain_checked = VALUES(domain_checked),
              domain_msg = VALUES(domain_msg), domain_warned = VALUES(domain_warned)');
};

/* --------------------------------------------------------------------------
 * Isulat lahat sa DB (kaunting query: isang multi-row bawat table)
 * -------------------------------------------------------------------------- */
$flush = static function (bool $alive) use (&$pending, $q, $esc, $num, $dt, $conn, $say) {
    if ($pending['beats']) {
        $v = array_map(static fn($b) => '(' . (int) $b[0] . ',' . (int) $b[1] . ',' . $num($b[2]) . ',' . $esc($b[3]) . ',' . (int) $b[4] . ',' . $esc($b[5]) . ')', $pending['beats']);
        $q('INSERT INTO netmon_beat_tb (monitor_id, status, ping_ms, msg, important, beat_at) VALUES ' . implode(',', $v));
    }
    $states = $pending['states'];
    if ($alive) $states[0] = [0, 1, null, 'pid ' . getmypid() . ' · ' . gethostname(), 0, $dt(), null, null, null, null, 0, null];
    if ($states) {
        $v = array_map(static fn($s) => '(' . (int) $s[0] . ',' . $num($s[1]) . ',' . $num($s[2]) . ',' . $esc($s[3]) . ',' . (int) $s[4] . ',' . $esc($s[5]) . ','
                                         . $esc($s[6]) . ',' . $esc($s[7]) . ',' . $esc($s[8]) . ',' . $esc($s[9]) . ',' . (int) $s[10] . ',' . $num($s[11]) . ')', array_values($states));
        $q('INSERT INTO netmon_state_tb (monitor_id, status, ping_ms, msg, fail_count, last_check, next_check, last_change, cert_expiry, last_start, down_count, cert_warned) VALUES ' . implode(',', $v)
         . ' ON DUPLICATE KEY UPDATE status = VALUES(status), ping_ms = VALUES(ping_ms), msg = VALUES(msg), fail_count = VALUES(fail_count),
                last_check = VALUES(last_check), next_check = VALUES(next_check), last_change = VALUES(last_change),
                cert_expiry = COALESCE(VALUES(cert_expiry), cert_expiry), down_count = VALUES(down_count),
                cert_warned = IF(VALUES(cert_warned) IS NULL, cert_warned, NULLIF(VALUES(cert_warned), 0)),
                last_start = VALUES(last_start),
                check_req = IF(check_req IS NOT NULL AND VALUES(last_start) IS NOT NULL AND check_req > VALUES(last_start), check_req, NULL)');
    }
    if ($pending['stats']) {
        $v = array_map(static fn($s) => '(' . (int) $s[0] . ",'" . $s[1] . "'," . $esc($s[2]) . ',' . (int) $s[3] . ',' . (int) $s[4] . ',' . $num($s[5]) . ',' . (int) $s[6] . ',' . $num($s[7]) . ',' . $num($s[8]) . ')', array_values($pending['stats']));
        $q('INSERT INTO netmon_stat_tb (monitor_id, period, start_at, up, down, ping_sum, ping_n, ping_min, ping_max) VALUES ' . implode(',', $v)
         . ' ON DUPLICATE KEY UPDATE up = up + VALUES(up), down = down + VALUES(down), ping_sum = ping_sum + VALUES(ping_sum), ping_n = ping_n + VALUES(ping_n),
                ping_min = LEAST(COALESCE(ping_min, VALUES(ping_min)), COALESCE(VALUES(ping_min), ping_min)),
                ping_max = GREATEST(COALESCE(ping_max, VALUES(ping_max)), COALESCE(VALUES(ping_max), ping_max))');
    }
    if ($pending['rt']) rt_publish('netmon', 'beat', ['b' => $pending['rt']]);
    if ($pending['notify']) {
        $users = netmon_notify_users($conn);
        foreach ($pending['notify'] as [$id, $kind, $name, $msg, $since]) {
            $dur = $since ? netmon_human_secs(time() - strtotime($since)) : '';
            if ($kind === 'down') {
                notif_push($conn, $users, 'netmon_down', $id, null, '🔴 ' . $name . ' is DOWN', $msg);
            } elseif ($kind === 'still') {
                notif_push($conn, $users, 'netmon_down', $id, null, '🔴 ' . $name . ' is still DOWN', ($dur ? "Down for $dur · " : '') . $msg);
            } elseif ($kind === 'up') {
                notif_push($conn, $users, 'netmon_up', $id, null, '🟢 ' . $name . ' is back UP', ($dur ? "Was down for $dur · " : '') . $msg);
            } elseif ($kind === 'cert') {
                notif_push($conn, $users, 'netmon_cert', $id, null, '🔒 ' . $name . ': certificate expiring', $msg);
            } elseif ($kind === 'domain') {
                notif_push($conn, $users, 'netmon_domain', $id, null, '🌐 ' . $name . ': domain expiring', $msg);
            }
            $say(str_pad(strtoupper($kind), 6) . "#$id $name — $msg");
        }
    }
    $pending = ['beats' => [], 'states' => [], 'stats' => [], 'rt' => [], 'notify' => []];
};

/* Antas ng babala: pinakamaliit sa [limit, 7, 3, 1] na >= natitirang araw (null = malayo pa) */
function netmon_warn_level(int $days, int $limit): ?int
{
    $lv = array_unique(array_filter([$limit, 7, 3, 1], static fn($x) => $x <= $limit));
    sort($lv);
    foreach ($lv as $x) if ($days <= $x) return $x;
    return null;
}

function netmon_human_secs(int $s): string
{
    if ($s < 60) return $s . 's';
    if ($s < 3600) return floor($s / 60) . 'm ' . ($s % 60) . 's';
    if ($s < 86400) return floor($s / 3600) . 'h ' . floor(($s % 3600) / 60) . 'm';
    return floor($s / 86400) . 'd ' . floor(($s % 86400) / 3600) . 'h';
}

/* --------------------------------------------------------------------------
 * PANGUNAHING IKOT
 * -------------------------------------------------------------------------- */
$lastLoad = 0.0;
$monitors = [];
while (!$stop) {
    $t = microtime(true);
    $now = time();

    // 1) Listahan ng entry + huling estado (bawat segundo: kita agad ang Add / Edit / Pause)
    if ($t - $lastLoad >= 1.0) {
        $lastLoad = $t;
        $r = $q('SELECT m.*, s.status, s.fail_count, s.next_check, s.last_change, s.check_req, s.down_count, s.cert_warned,
                        s.push_at, s.push_status, s.push_msg, s.push_ping, s.domain_checked, s.domain_warned
                   FROM netmon_monitor_tb m LEFT JOIN netmon_state_tb s ON s.monitor_id = m.monitor_id
                  WHERE m.active = 1');
        $monitors = [];
        while ($r && ($row = $r->fetch_assoc())) {
            $row['fail_count'] = (int) ($row['fail_count'] ?? 0);
            $mid = (int) $row['monitor_id'];
            if (isset($mem[$mid])) {
                // Mas bago ang nasa memory kaysa sa DB (hindi pa naisusulat)
                $fresh = $row['check_req'] !== null && $row['check_req'] > $mem[$mid]['started'];   // bagong Check now / Edit / Resume / Push
                foreach (['status', 'next_check', 'last_change', 'down_count', 'cert_warned'] as $f) $row[$f] = $mem[$mid][$f];
                if (!$fresh) { $row['fail_count'] = $mem[$mid]['fail_count']; $row['check_req'] = null; }   // kapag bago: fail_count galing sa DB (na-reset ng page)
            }
            $monitors[(int) $row['monitor_id']] = $row;
        }
        foreach (array_keys($mem) as $mid) if (!isset($monitors[$mid])) unset($mem[$mid]);   // binura / naka-pause
        // 2) Simulan ang mga dapat nang i-check (mga Group sa huli, para bago na ang status ng miyembro)
        $groups = [];
        foreach ($monitors as $id => $m) {
            if (isset($running[$id])) continue;
            $mt = (string) $m['mtype'];
            if ($mt === 'group') { $groups[] = $id; continue; }
            $due = $m['next_check'] === null || strtotime($m['next_check']) <= $now || $m['check_req'] !== null;
            if (!$due) continue;
            if ($m['maint_until'] !== null && strtotime($m['maint_until']) > $now) {
                $st = $record($m, ['ok' => true, 'ping' => null, 'msg' => 'Under maintenance' . ($m['maint_note'] !== '' ? ': ' . $m['maint_note'] : ''), 'maint' => 1], $t);
                $monitors[$id]['status'] = $st;
                continue;
            }
            if ($mt === 'push') {
                // Bagong gawa at wala pang push: hintayin muna ang isang interval bago mag-Down
                if ($m['push_at'] === null && $now - strtotime((string) $m['created_at']) < (int) $m['interval_s'] && $m['next_check'] === null) continue;
                $monitors[$id]['status'] = $record($m, $pushResult($m, $now), $t);
                continue;
            }
            if ($mt === 'manual') {
                $ms = (int) $m['manual_status'];
                $monitors[$id]['status'] = $record($m, $ms === NETMON_ST_MAINT ? ['ok' => true, 'ping' => null, 'msg' => 'Set to maintenance manually', 'maint' => 1]
                                                        : ['ok' => $ms === NETMON_ST_UP, 'ping' => null, 'msg' => $ms === NETMON_ST_UP ? 'Set to Up manually' : 'Set to Down manually'], $t);
                continue;
            }
            if (count($running) >= $MAX_PARALLEL) continue;
            $c = NetmonCheck::start($m);
            if ($c->ch) { $c->addTo($multi); $curlOwner[spl_object_id($c->ch)] = $id; }
            $running[$id] = $c;
        }
        foreach ($groups as $id) {
            $m = $monitors[$id];
            $due = $m['next_check'] === null || strtotime($m['next_check']) <= $now || $m['check_req'] !== null || isset($forceDue[$id]);
            if (!$due) continue;
            unset($forceDue[$id]);
            if ($m['maint_until'] !== null && strtotime($m['maint_until']) > $now) {
                $record($m, ['ok' => true, 'ping' => null, 'msg' => 'Under maintenance' . ($m['maint_note'] !== '' ? ': ' . $m['maint_note'] : ''), 'maint' => 1], $t);
            } else {
                $record($m, $groupResult($id, $monitors), $t);
            }
        }
        // 2b) Domain expiry (RDAP): isang beses bawat araw bawat entry, 2 sabay lang
        foreach ($monitors as $id => $m) {
            if (count($rdapRun) >= 2) break;
            if (empty($m['domain_notify']) || isset($rdapRun[$id])) continue;
            if ($m['domain_checked'] !== null && strtotime($m['domain_checked']) > $now - 86400) continue;   // isang beses bawat araw
            $dom = netmon_registrable_domain((string) $m['host']);
            if ($dom === null) continue;                                                                      // IP: walang domain
            if (isset($rdapCache[$dom]) && $rdapCache[$dom][1] > $now - 3600) { $applyDomain($id, $m, $rdapCache[$dom][0]); continue; }
            $rdapRun[$id] = NetmonCheck::start(['monitor_id' => $id, 'mtype' => 'rdap', 'host' => '', 'domain' => $dom, 'timeout_s' => 20]);
        }
    }

    // 3) Galaw ng curl at silipin ang lahat ng tumatakbo
    $done = [];
    if ($curlOwner) {
        do { $st = curl_multi_exec($multi, $active); } while ($st === CURLM_CALL_MULTI_PERFORM);
        while ($info = curl_multi_info_read($multi)) {
            $oid = spl_object_id($info['handle']);
            if (isset($curlOwner[$oid])) { $done[$curlOwner[$oid]] = $info; unset($curlOwner[$oid]); }
        }
    }
    foreach ($running as $id => $c) {
        $isCurl = $c->ch !== null;
        $res = $c->poll($isCurl ? ($done[$id] ?? null) : null);
        if ($res === null) continue;
        if ($isCurl) foreach ($curlOwner as $oid => $mid) if ($mid === $id) unset($curlOwner[$oid]);
        unset($running[$id]);
        if (isset($monitors[$id])) $record($monitors[$id], $res, $c->t0);
    }

    foreach ($rdapRun as $id => $c) {
        $res = $c->poll();
        if ($res === null) continue;
        unset($rdapRun[$id]);
        $dom = netmon_registrable_domain((string) ($monitors[$id]['host'] ?? ''));
        if ($dom !== null) $rdapCache[$dom] = [$res, time()];
        if (isset($monitors[$id])) $applyDomain($id, $monitors[$id], $res);
    }

    // 4) Isulat: agad kapag may incident / Check now; kung hindi, bawat 5 segundo
    $urgent = false;
    foreach ($pending['beats'] as $b) if ($b[4]) { $urgent = true; break; }
    foreach ($pending['states'] as $sid => $s) if (!empty($monitors[$sid]['check_req'])) { $urgent = true; break; }
    $alive = ($t - $lastBeat) >= 10;
    if ($urgent || $alive || ($pending['beats'] && $t - $lastFlush >= 5)) {
        $flush($alive);
        $lastFlush = $t;
        if ($alive) $lastBeat = $t;
    }

    // 5) Linis ng luma: isang beses bawat araw
    if ($pruned !== date('Y-m-d') && date('H') >= '01' || $pruned === '') {
        $pruned = date('Y-m-d');
        $cut = $dt($now - NETMON_KEEP_BEATS * 86400);
        do { $q("DELETE FROM netmon_beat_tb WHERE beat_at < '$cut' LIMIT 5000"); } while ($conn->affected_rows > 0);
        $cut = $dt($now - NETMON_KEEP_HOURS * 86400);
        $q("DELETE FROM netmon_stat_tb WHERE period = 'h' AND start_at < '$cut'");
    }

    if ($ONCE && !$running && !$rdapRun && $lastFlush > 0) break;
    if ($ONCE && microtime(true) - $t > 60) break;

    // Hintay: hanggang 200ms (mas maaga kapag may sagot ang curl)
    if ($curlOwner) curl_multi_select($multi, 0.2); else usleep(200000);
}
// Tapusin ang naiwan
$flush(false);
$conn->query("UPDATE netmon_state_tb SET last_check = NULL, msg = 'stopped' WHERE monitor_id = 0");
curl_multi_close($multi);
$say('Network Monitor worker stopped.');
exit(0);
