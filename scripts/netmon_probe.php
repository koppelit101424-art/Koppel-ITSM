<?php
/*
 * ============================================================================
 *  NETWORK MONITOR PROBE (isang check, hiwalay na proseso)
 * ============================================================================
 *  ANO ITO : Mga check na naghihintay (blocking), kaya pinapatakbo nang hiwalay
 *            ng scripts/netmon_worker.php para hindi mapahinto ang iba:
 *              dns       -> sariling DNS query (UDP) sa piniling DNS server
 *              mysql     -> login + SELECT/SHOW query
 *              redis     -> AUTH + PING
 *              smtp      -> banner 220 + EHLO (port 465 = TLS)
 *              snmp      -> SNMP v1/v2c GET ng isang OID
 *              mqtt      -> CONNECT (+ hintay ng mensahe sa topic kung may topic)
 *              sip       -> SIP OPTIONS (UDP)
 *              steam     -> A2S_INFO (UDP)
 *              websocket -> HTTP Upgrade, inaasahang 101
 *              service   -> systemctl is-active <unit>   (server na ito lang)
 *              docker    -> podman/docker inspect <name> (server na ito lang)
 *              rdap      -> petsa ng expiry ng domain (rdap.org)
 *
 *  GAMIT   : echo '<json ng monitor>' | php scripts/netmon_probe.php
 *            (ang worker ang nagpapadala; auth_pass ay nabuksan na)
 *  DATA    : stdin = JSON row ng netmon_monitor_tb (+ auth_pass)
 *  OUTPUT  : Isang linya ng JSON: {"ok":bool,"ping":ms|null,"msg":"...","cert":null|"Y-m-d H:i:s"}
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING & ~E_NOTICE);
require_once dirname(__DIR__) . '/ITSM/shared/helpers/netmon.php';

$m = json_decode((string) stream_get_contents(STDIN), true);
$out = static function (bool $ok, ?float $ping, string $msg, array $extra = []) {
    echo json_encode(['ok' => $ok, 'ping' => $ping === null ? null : round($ping, 2), 'msg' => mb_substr($msg, 0, 250)] + $extra, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
    exit(0);
};
if (!is_array($m)) $out(false, null, 'Bad input');

$t0 = microtime(true);
$ms = static fn() => (microtime(true) - $t0) * 1000;
$to = max(1, min(60, (int) ($m['timeout_s'] ?? 5)));
$host = (string) ($m['host'] ?? '');
$port = (int) ($m['port'] ?? 0);
$user = (string) ($m['auth_user'] ?? '');
$pass = (string) ($m['auth_pass'] ?? '');
$op = (string) ($m['expect_op'] ?? '');
$want = (string) ($m['expect_value'] ?? '');
$target = static fn(string $h) => filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? "[$h]" : $h;
$type = (string) ($m['mtype'] ?? '');
if (!in_array($type, ['service', 'docker', 'websocket', 'rdap'], true) && !netmon_valid_host($host)) $out(false, null, 'Invalid host');

/* Basa ng isang linya mula sa socket (may timeout) */
$readLine = static function ($s) { $l = fgets($s, 4096); return $l === false ? '' : rtrim($l, "\r\n"); };
$udp = static function (string $h, int $p, string $pkt, int $to) use ($target) {
    $s = @stream_socket_client('udp://' . $target($h) . ':' . $p, $en, $es, $to);
    if (!$s) return [null, $es ?: 'Cannot open UDP socket'];
    stream_set_timeout($s, $to);
    fwrite($s, $pkt);
    $r = fread($s, 65535);
    $meta = stream_get_meta_data($s);
    fclose($s);
    if ($r === false || $r === '' || !empty($meta['timed_out'])) return [null, 'No reply (timeout)'];
    return [$r, ''];
};

switch ($type) {

/* ------------------------------------------------------------------ DNS */
case 'dns': {
    $server = (string) ($m['dns_resolver'] ?? '');
    if ($server === '' && preg_match('/^\s*nameserver\s+(\S+)/m', (string) @file_get_contents('/etc/resolv.conf'), $mm)) $server = $mm[1];
    if ($server === '' || !filter_var($server, FILTER_VALIDATE_IP)) $server = '1.1.1.1';
    $types = ['A' => 1, 'NS' => 2, 'CNAME' => 5, 'SOA' => 6, 'PTR' => 12, 'MX' => 15, 'TXT' => 16, 'AAAA' => 28, 'SRV' => 33, 'CAA' => 257];
    $qt = (string) ($m['dns_type'] ?? 'A');
    $qname = $host;
    if ($qt === 'PTR' && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $qname = implode('.', array_reverse(explode('.', $host))) . '.in-addr.arpa';
    $id = random_int(0, 65535);
    $pkt = pack('nnnnnn', $id, 0x0100, 1, 0, 0, 0);
    foreach (explode('.', trim($qname, '.')) as $lab) $pkt .= chr(strlen($lab)) . $lab;
    $pkt .= "\0" . pack('nn', $types[$qt] ?? 1, 1);
    [$r, $err] = $udp($server, $port ?: 53, $pkt, $to);
    if ($r === null) $out(false, null, "DNS $server: $err");
    if (strlen($r) < 12) $out(false, $ms(), 'Bad DNS reply');
    $h = unpack('nid/nflags/nqd/nan/nns/nar', substr($r, 0, 12));
    $rcode = $h['flags'] & 0xF;
    if ($rcode !== 0) $out(false, $ms(), "DNS $server: " . ([1 => 'FORMERR', 2 => 'SERVFAIL', 3 => 'NXDOMAIN (not found)', 5 => 'REFUSED'][$rcode] ?? "error $rcode"));
    // Pangalan (may compression)
    $name = static function (string $r, int &$o) use (&$name): string {
        $parts = []; $jumped = false; $ret = 0; $guard = 0;
        while ($o < strlen($r) && $guard++ < 128) {
            $len = ord($r[$o]);
            if ($len === 0) { $o++; break; }
            if (($len & 0xC0) === 0xC0) { $ptr = ((($len & 0x3F) << 8) | ord($r[$o + 1])); if (!$jumped) $ret = $o + 2; $jumped = true; $o = $ptr; continue; }
            $parts[] = substr($r, $o + 1, $len); $o += $len + 1;
        }
        if ($jumped) $o = $ret;
        return implode('.', $parts);
    };
    $o = 12;
    for ($i = 0; $i < $h['qd']; $i++) { $name($r, $o); $o += 4; }
    $vals = [];
    for ($i = 0; $i < $h['an'] && $o < strlen($r); $i++) {
        $name($r, $o);
        $rr = unpack('ntype/nclass/Nttl/nlen', substr($r, $o, 10)); $o += 10;
        $rd = substr($r, $o, $rr['len']); $p = $o; $o += $rr['len'];
        if ($rr['type'] !== ($types[$qt] ?? 1)) { if ($rr['type'] === 5 && $qt !== 'CNAME') continue; }
        switch ($rr['type']) {
            case 1: $vals[] = inet_ntop($rd); break;
            case 28: $vals[] = inet_ntop($rd); break;
            case 2: case 5: case 12: $q = $p; $vals[] = $name($r, $q); break;
            case 15: $q = $p + 2; $vals[] = unpack('n', $rd)[1] . ' ' . $name($r, $q); break;
            case 16: $txt = ''; $k = 0; while ($k < strlen($rd)) { $l = ord($rd[$k]); $txt .= substr($rd, $k + 1, $l); $k += $l + 1; } $vals[] = $txt; break;
            case 33: $q = $p + 6; $u = unpack('npri/nw/nport', $rd); $vals[] = $u['pri'] . ' ' . $u['w'] . ' ' . $u['port'] . ' ' . $name($r, $q); break;
            case 6: $q = $p; $vals[] = $name($r, $q); break;
            default: $vals[] = bin2hex($rd);
        }
    }
    if (!$vals) $out(false, $ms(), "No $qt record for $qname");
    $got = implode(', ', $vals);
    if ($op !== '') { [$ok, $why] = netmon_expect($got, $op, $want); $out($ok, $ms(), "$qt $got" . ($ok ? '' : " · expected $op \"$want\"")); }
    $out(true, $ms(), "$qt $got");
}

/* ---------------------------------------------------------------- MySQL */
case 'mysql': {
    mysqli_report(MYSQLI_REPORT_OFF);
    $db = mysqli_init();
    $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, $to);
    if (defined('MYSQLI_OPT_READ_TIMEOUT')) $db->options(MYSQLI_OPT_READ_TIMEOUT, $to);
    if (!@$db->real_connect($host, $user, $pass, (string) ($m['db_name'] ?? '') ?: null, $port ?: 3306)) $out(false, null, 'MySQL: ' . ($db->connect_error ?: 'cannot connect'));
    $sql = trim((string) ($m['db_query'] ?? '')) ?: 'SELECT 1';
    if (!preg_match('/^\s*(SELECT|SHOW)\b/i', $sql)) $out(false, null, 'Only SELECT or SHOW queries are allowed');
    $res = $db->query($sql);
    if (!$res) $out(false, $ms(), 'Query failed: ' . $db->error);
    $row = $res instanceof mysqli_result ? $res->fetch_row() : null;
    $val = $row ? $row[0] : null;
    $ver = $db->server_info;
    $db->close();
    if ($op !== '') { [$ok, $why] = netmon_expect($val, $op, $want); $out($ok, $ms(), 'Result ' . $why); }
    $out(true, $ms(), 'Connected (' . $ver . ')' . ($row ? ' · result: ' . mb_substr((string) $val, 0, 60) : ''));
}

/* ---------------------------------------------------------------- Redis */
case 'redis': {
    $s = @stream_socket_client('tcp://' . $target($host) . ':' . ($port ?: 6379), $en, $es, $to);
    if (!$s) $out(false, null, 'Redis: ' . ($es ?: 'cannot connect'));
    stream_set_timeout($s, $to);
    $cmd = static function (array $a) use ($s) {
        $p = '*' . count($a) . "\r\n";
        foreach ($a as $x) $p .= '$' . strlen($x) . "\r\n" . $x . "\r\n";
        fwrite($s, $p);
        return rtrim((string) fgets($s, 4096), "\r\n");
    };
    if ($pass !== '') { $r = $cmd($user !== '' ? ['AUTH', $user, $pass] : ['AUTH', $pass]); if ($r === '' || $r[0] === '-') $out(false, $ms(), 'Redis AUTH failed: ' . ltrim($r, '-')); }
    $r = $cmd(['PING']);
    fclose($s);
    $out($r === '+PONG', $ms(), $r === '+PONG' ? 'PONG' : 'Redis: ' . ($r === '' ? 'no reply' : ltrim($r, '-+')));
}

/* ----------------------------------------------------------------- SMTP */
case 'smtp': {
    $p = $port ?: 25;
    $ctx = stream_context_create(['ssl' => ['verify_peer' => empty($m['ignore_tls']), 'verify_peer_name' => empty($m['ignore_tls']), 'capture_peer_cert' => true, 'SNI_enabled' => true, 'peer_name' => $host]]);
    $s = @stream_socket_client(($p === 465 ? 'ssl://' : 'tcp://') . $target($host) . ':' . $p, $en, $es, $to, STREAM_CLIENT_CONNECT, $ctx);
    if (!$s) $out(false, null, 'SMTP: ' . ($es ?: 'cannot connect'));
    stream_set_timeout($s, $to);
    $banner = $readLine($s);
    while (preg_match('/^\d{3}-/', $banner)) $banner = $readLine($s);
    if (strncmp($banner, '220', 3) !== 0) { fclose($s); $out(false, $ms(), 'SMTP banner: ' . ($banner ?: 'none')); }
    fwrite($s, "EHLO itsm-monitor\r\n");
    $l = $readLine($s);
    while (preg_match('/^\d{3}-/', $l)) $l = $readLine($s);
    $cert = null;
    if ($p === 465) { $pc = stream_context_get_params($s)['options']['ssl']['peer_certificate'] ?? null; if ($pc && ($x = openssl_x509_parse($pc))) $cert = date('Y-m-d H:i:s', $x['validTo_time_t']); }
    fwrite($s, "QUIT\r\n");
    fclose($s);
    $out(strncmp($l, '250', 3) === 0, $ms(), mb_substr($banner, 4, 120) ?: 'SMTP ready', ['cert' => $cert]);
}

/* ----------------------------------------------------------------- SNMP */
case 'snmp': {
    $tlv = static fn(int $t, string $v) => chr($t) . (strlen($v) < 128 ? chr(strlen($v)) : (strlen($v) < 256 ? "\x81" . chr(strlen($v)) : "\x82" . pack('n', strlen($v)))) . $v;
    $int = static function (int $n) use ($tlv) { $b = ''; do { $b = chr($n & 0xFF) . $b; $n >>= 8; } while ($n > 0); if (ord($b[0]) & 0x80) $b = "\0" . $b; return $tlv(0x02, $b); };
    $oidEnc = static function (string $oid) use ($tlv) {
        $p = array_map('intval', explode('.', trim($oid, '.')));
        $b = chr(40 * $p[0] + ($p[1] ?? 0));
        foreach (array_slice($p, 2) as $n) { $x = chr($n & 0x7F); $n >>= 7; while ($n > 0) { $x = chr(0x80 | ($n & 0x7F)) . $x; $n >>= 7; } $b .= $x; }
        return $tlv(0x06, $b);
    };
    $oid = (string) ($m['snmp_oid'] ?? '1.3.6.1.2.1.1.3.0');
    $ver = ($m['snmp_version'] ?? '2c') === '1' ? 0 : 1;
    $rid = random_int(1, 2000000000);
    $pdu = $tlv(0xA0, $int($rid) . $int(0) . $int(0) . $tlv(0x30, $tlv(0x30, $oidEnc($oid) . "\x05\x00")));
    $pkt = $tlv(0x30, $int($ver) . $tlv(0x04, (string) ($m['snmp_community'] ?? 'public')) . $pdu);
    [$r, $err] = $udp($host, $port ?: 161, $pkt, $to);
    if ($r === null) $out(false, null, 'SNMP: ' . $err);
    // Decode: kunin ang huling TLV ng varbind (value)
    $read = static function (string $b, int &$o): array {
        $t = ord($b[$o++]); $l = ord($b[$o++]);
        if ($l & 0x80) { $n = $l & 0x7F; $l = 0; for ($i = 0; $i < $n; $i++) $l = ($l << 8) | ord($b[$o++]); }
        $v = substr($b, $o, $l); $o += $l;
        return [$t, $v];
    };
    try {
        $o = 0; [, $msg] = $read($r, $o);
        $o = 0; $read($msg, $o); $read($msg, $o); [$pt, $pduR] = $read($msg, $o);
        $o = 0; $read($pduR, $o); [, $es] = $read($pduR, $o); $read($pduR, $o); [, $vbl] = $read($pduR, $o);
        $errStat = ord($es[strlen($es) - 1] ?? "\0");
        if ($errStat !== 0) $out(false, $ms(), 'SNMP error status ' . $errStat . ($errStat === 2 ? ' (no such name)' : ''));
        $o = 0; [, $vb] = $read($vbl, $o);
        $o = 0; $read($vb, $o); [$vt, $vv] = $read($vb, $o);
    } catch (Throwable $e) { $out(false, $ms(), 'SNMP: cannot read the reply'); }
    $num = static function (string $v) { $n = 0; foreach (str_split($v) as $c) $n = $n * 256 + ord($c); return $n; };
    switch ($vt) {
        case 0x02: $val = $num($vv); if (strlen($vv) && (ord($vv[0]) & 0x80)) $val -= 2 ** (8 * strlen($vv)); break;
        case 0x04: $val = ctype_print($vv) || $vv === '' ? $vv : bin2hex($vv); break;
        case 0x40: $val = strlen($vv) === 4 ? inet_ntop($vv) : bin2hex($vv); break;
        case 0x41: case 0x42: case 0x46: $val = $num($vv); break;
        case 0x43: $tk = $num($vv); $val = $tk; $nice = netmon_probe_dur((int) ($tk / 100)); break;
        case 0x06: $val = 'OID'; break;
        case 0x80: case 0x81: case 0x82: $out(false, $ms(), 'SNMP: no such object / instance for ' . $oid);
        default: $val = bin2hex($vv);
    }
    if ($op !== '') { [$ok, $why] = netmon_expect($val, $op, $want); $out($ok, $ms(), 'SNMP ' . $why); }
    $out(true, $ms(), 'SNMP ' . $oid . ' = ' . (isset($nice) ? $nice : mb_substr((string) $val, 0, 80)));
}

/* ----------------------------------------------------------------- MQTT */
case 'mqtt': {
    $s = @stream_socket_client('tcp://' . $target($host) . ':' . ($port ?: 1883), $en, $es, $to);
    if (!$s) $out(false, null, 'MQTT: ' . ($es ?: 'cannot connect'));
    stream_set_timeout($s, $to);
    $str = static fn(string $x) => pack('n', strlen($x)) . $x;
    $rl = static function (int $n) { $b = ''; do { $d = $n % 128; $n = intdiv($n, 128); if ($n > 0) $d |= 128; $b .= chr($d); } while ($n > 0); return $b; };
    $flags = 0x02 | ($user !== '' ? 0x80 : 0) | ($pass !== '' ? 0x40 : 0);
    $vh = $str('MQTT') . chr(4) . chr($flags) . pack('n', 30);
    $pl = $str('itsm-mon-' . bin2hex(random_bytes(4))) . ($user !== '' ? $str($user) : '') . ($pass !== '' ? $str($pass) : '');
    fwrite($s, "\x10" . $rl(strlen($vh . $pl)) . $vh . $pl);
    $ack = fread($s, 4);
    if (strlen((string) $ack) < 4 || ord($ack[0]) !== 0x20) { fclose($s); $out(false, null, 'MQTT: no CONNACK'); }
    $rc = ord($ack[3]);
    if ($rc !== 0) { fclose($s); $out(false, $ms(), 'MQTT refused: ' . ([1 => 'bad protocol', 2 => 'client id rejected', 3 => 'server unavailable', 4 => 'bad username or password', 5 => 'not authorized'][$rc] ?? "code $rc")); }
    $topic = (string) ($m['svc_name'] ?? '');
    if ($topic === '') { fwrite($s, "\xE0\x00"); fclose($s); $out(true, $ms(), 'MQTT connected'); }
    $sp = pack('n', 1) . $str($topic) . "\x00";
    fwrite($s, "\x82" . $rl(strlen($sp)) . $sp);
    $end = microtime(true) + $to;
    while (microtime(true) < $end) {
        $h = fread($s, 1);
        if ($h === '' || $h === false) break;
        $len = 0; $mul = 1; do { $d = ord(fread($s, 1)); $len += ($d & 127) * $mul; $mul *= 128; } while ($d & 128);
        $body = $len ? fread($s, $len) : '';
        if ((ord($h) & 0xF0) === 0x30) {
            $tl = unpack('n', substr($body, 0, 2))[1];
            $qos = (ord($h) >> 1) & 3;
            $msg = substr($body, 2 + $tl + ($qos ? 2 : 0));
            fwrite($s, "\xE0\x00"); fclose($s);
            if ($op !== '') { [$ok, $why] = netmon_expect($msg, $op, $want); $out($ok, $ms(), 'Topic ' . $why); }
            $out(true, $ms(), 'Topic ' . $topic . ': ' . mb_substr($msg, 0, 80));
        }
    }
    @fclose($s);
    $out(false, $ms(), 'MQTT: no message on "' . $topic . '" (needs a retained message or one sent within the timeout)');
}

/* ------------------------------------------------------------------ SIP */
case 'sip': {
    $p = $port ?: 5060;
    $tag = bin2hex(random_bytes(4)); $branch = 'z9hG4bK' . bin2hex(random_bytes(6)); $cid = bin2hex(random_bytes(8));
    $req = "OPTIONS sip:$host:$p SIP/2.0\r\nVia: SIP/2.0/UDP 0.0.0.0:5060;branch=$branch;rport\r\nMax-Forwards: 70\r\nTo: <sip:$host:$p>\r\n"
         . "From: <sip:itsm-monitor@$host>;tag=$tag\r\nCall-ID: $cid\r\nCSeq: 1 OPTIONS\r\nContact: <sip:itsm-monitor@0.0.0.0>\r\nAccept: application/sdp\r\nUser-Agent: ITSM-NetworkMonitor\r\nContent-Length: 0\r\n\r\n";
    [$r, $err] = $udp($host, $p, $req, $to);
    if ($r === null) $out(false, null, 'SIP: ' . $err);
    $line = strtok($r, "\r\n");
    $code = preg_match('#^SIP/2\.0 (\d{3})#', (string) $line, $mm) ? (int) $mm[1] : 0;
    $out($code >= 200 && $code < 300, $ms(), 'SIP ' . trim(substr((string) $line, 8)));
}

/* ---------------------------------------------------------------- Steam */
case 'steam': {
    $q = "\xFF\xFF\xFF\xFFTSource Engine Query\x00";
    [$r, $err] = $udp($host, $port ?: 27015, $q, $to);
    if ($r !== null && strlen($r) >= 9 && $r[4] === 'A') [$r, $err] = $udp($host, $port ?: 27015, $q . substr($r, 5, 4), $to);   // challenge
    if ($r === null) $out(false, null, 'Steam: ' . $err);
    if (strlen($r) < 6 || $r[4] !== 'I') $out(false, $ms(), 'Steam: unexpected reply');
    $o = 6; $rd = static function () use ($r, &$o) { $e = strpos($r, "\0", $o); $v = substr($r, $o, $e - $o); $o = $e + 1; return $v; };
    $name = $rd(); $map = $rd(); $rd(); $rd(); $o += 2;
    $players = ord($r[$o] ?? "\0"); $max = ord($r[$o + 1] ?? "\0");
    $out(true, $ms(), "$name · $map · $players/$max players");
}

/* ------------------------------------------------------------ Websocket */
case 'websocket': {
    $u = parse_url((string) ($m['url'] ?? ''));
    if (!$u || empty($u['host'])) $out(false, null, 'Invalid URL');
    $tls = strtolower($u['scheme'] ?? '') === 'wss';
    $p = (int) ($u['port'] ?? ($tls ? 443 : 80));
    $ctx = stream_context_create(['ssl' => ['verify_peer' => empty($m['ignore_tls']), 'verify_peer_name' => empty($m['ignore_tls']), 'capture_peer_cert' => true, 'SNI_enabled' => true, 'peer_name' => $u['host']]]);
    $s = @stream_socket_client(($tls ? 'ssl://' : 'tcp://') . $target($u['host']) . ':' . $p, $en, $es, $to, STREAM_CLIENT_CONNECT, $ctx);
    if (!$s) $out(false, null, 'Websocket: ' . ($es ?: 'cannot connect'));
    stream_set_timeout($s, $to);
    $path = ($u['path'] ?? '/') . (isset($u['query']) ? '?' . $u['query'] : '');
    fwrite($s, "GET $path HTTP/1.1\r\nHost: {$u['host']}:$p\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: " . base64_encode(random_bytes(16))
             . "\r\nSec-WebSocket-Version: 13\r\nUser-Agent: ITSM-NetworkMonitor\r\n\r\n");
    $line = $readLine($s);
    $cert = null;
    if ($tls) { $pc = stream_context_get_params($s)['options']['ssl']['peer_certificate'] ?? null; if ($pc && ($x = openssl_x509_parse($pc))) $cert = date('Y-m-d H:i:s', $x['validTo_time_t']); }
    fclose($s);
    $code = preg_match('#^HTTP/\S+ (\d{3})#', $line, $mm) ? (int) $mm[1] : 0;
    $out($code === 101, $ms(), $code ? trim(substr($line, 9)) : 'No HTTP reply', ['cert' => $cert]);
}

/* -------------------------------------------------------- System service */
case 'service': {
    $unit = (string) ($m['svc_name'] ?? '');
    if (!preg_match('/^[A-Za-z0-9@._:-]{1,150}$/', $unit)) $out(false, null, 'Invalid service name');
    $o = []; $rc = 0;
    exec('/usr/bin/systemctl is-active ' . escapeshellarg($unit) . ' 2>&1', $o, $rc);
    $st = trim(implode(' ', $o));
    $out($st === 'active', $ms(), $unit . ' is ' . ($st ?: 'unknown'));
}

/* ------------------------------------------------------------ Container */
case 'docker': {
    $name = (string) ($m['svc_name'] ?? '');
    if (!preg_match('/^[A-Za-z0-9@._:-]{1,150}$/', $name)) $out(false, null, 'Invalid container name');
    $bin = is_executable('/usr/bin/docker') ? '/usr/bin/docker' : (is_executable('/usr/bin/podman') ? '/usr/bin/podman' : '');
    if ($bin === '') $out(false, null, 'Docker / Podman is not installed on this server');
    $o = []; $rc = 0;
    exec($bin . ' inspect -f ' . escapeshellarg('{{.State.Status}}|{{if .State.Health}}{{.State.Health.Status}}{{end}}') . ' ' . escapeshellarg($name) . ' 2>&1', $o, $rc);
    $line = trim(implode(' ', $o));
    if ($rc !== 0) $out(false, $ms(), 'Container: ' . mb_substr($line ?: 'not found', 0, 150));
    [$state, $health] = array_pad(explode('|', $line, 2), 2, '');
    $ok = $state === 'running' && ($health === '' || $health === 'healthy' || $health === 'starting');
    $out($ok, $ms(), $name . ' is ' . $state . ($health !== '' ? " ($health)" : ''));
}

/* ------------------------------------------------- Domain expiry (RDAP) */
case 'rdap': {
    $dom = netmon_registrable_domain((string) ($m['domain'] ?? ''));
    if ($dom === null) $out(false, null, 'Not a domain name (IP addresses have no domain expiry)');
    $ch = curl_init('https://rdap.org/domain/' . rawurlencode($dom));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 4, CURLOPT_TIMEOUT => 20,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_HTTPHEADER => ['Accept: application/rdap+json'], CURLOPT_USERAGENT => 'ITSM-NetworkMonitor/1.0']);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $j = json_decode((string) $body, true);
    if ($code === 404) $out(false, null, "$dom: the registry has no RDAP data (e.g. many .ph domains)");
    if (!is_array($j)) $out(false, null, "$dom: RDAP lookup failed (HTTP $code)");
    foreach ((array) ($j['events'] ?? []) as $ev) {
        if (($ev['eventAction'] ?? '') === 'expiration' && ($tt = strtotime((string) $ev['eventDate']))) $out(true, null, $dom, ['expiry' => date('Y-m-d H:i:s', $tt)]);
    }
    $out(false, null, "$dom: no expiry date in RDAP");
}
}
$out(false, null, 'Unknown monitor type');

function netmon_probe_dur(int $s): string
{
    return $s >= 86400 ? floor($s / 86400) . 'd ' . floor(($s % 86400) / 3600) . 'h' : ($s >= 3600 ? floor($s / 3600) . 'h ' . floor(($s % 3600) / 60) . 'm' : floor($s / 60) . 'm ' . ($s % 60) . 's');
}
