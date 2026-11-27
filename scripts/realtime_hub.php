<?php
/*
 * ============================================================================
 *  REALTIME HUB (Server-Sent Events, pub/sub)
 * ============================================================================
 *  ANO ITO : Iisang magaan na process na may hawak ng LAHAT ng bukas na
 *            realtime connection ng browser (parang Mercure / Pusher, pero
 *            maliit at walang dagdag na library). Event-driven (stream_select):
 *            walang polling, walang naka-babad na PHP-FPM worker, walang DB.
 *
 *              Browser  --GET /sub?topics=ticket.5&token=..-->  Hub  (bukas na stream)
 *              PHP app  --POST /pub {topic, event, data}----->  Hub  --> lahat ng
 *                                                                     naka-subscribe
 *
 *            Signal lang ang ipinapadala (hal. "may bago sa ticket 5"); ang
 *            browser ang kumukuha ng data sa sarili nitong endpoint (may sariling
 *            permission check). Walang sensitibong data na dumadaan dito.
 *
 *  GAMIT   : php scripts/realtime_hub.php            (kadalasan sa realtime_hub.sh)
 *            Browser: Apache .htaccess proxy  /ITSM/rt/sub  ->  127.0.0.1:<port>/sub
 *            Publish: ITSM/shared/helpers/realtime.php -> rt_publish()
 *
 *  DATA    : .realtime/config.php  ['port' => 8790, 'key' => '<hex>']
 *            (ginagawa ng: scripts/realtime_hub.sh init)
 *
 *  OUTPUT  : HTTP sa 127.0.0.1:<port>
 *              GET  /sub     -> text/event-stream (token: HMAC ng user + topics + expiry)
 *              POST /pub     -> 204  (X-Hub-Key; hindi puwede mula sa proxy)
 *              GET  /health  -> 200 JSON (bilang ng connection; lokal lang)
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

error_reporting(E_ALL & ~E_NOTICE);
set_time_limit(0);
date_default_timezone_set('Asia/Manila');

$root = dirname(__DIR__);
$cfg  = @include $root . '/.realtime/config.php';
if (!is_array($cfg) || empty($cfg['key']) || empty($cfg['port'])) {
    fwrite(STDERR, "Missing .realtime/config.php. Run: scripts/realtime_hub.sh init\n");
    exit(1);
}
$KEY          = (string) $cfg['key'];
$PORT         = (int) $cfg['port'];
$MAX_CLIENTS  = (int) ($cfg['max_clients'] ?? 900);    // mas mababa sa limit ng select() / ulimit -n (1024)
$HEARTBEAT    = 20;          // segundo: ": ping" para hindi maputol ng proxy
$MAX_HEADER   = 16384;
$MAX_BODY     = 65536;
$MAX_OUTBUF   = 262144;      // mabagal na client -> putulin

function hub_log($msg) { echo date('Y-m-d H:i:s') . ' ' . $msg . "\n"; }

$server = @stream_socket_server("tcp://127.0.0.1:$PORT", $errno, $errstr);
if (!$server) { hub_log("Cannot listen on 127.0.0.1:$PORT ($errstr)"); exit(1); }
stream_set_blocking($server, false);
hub_log("Realtime hub listening on 127.0.0.1:$PORT");

$running = true;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT] as $sig) pcntl_signal($sig, function () use (&$running) { $running = false; });
}

/*
 * $clients[id] = [
 *   'sock' => resource, 'in' => string, 'out' => string,
 *   'mode' => 'http' | 'sse', 'topics' => [topic => true], 'since' => time
 * ]
 */
$clients = [];
$topics  = [];        // topic => [client id => true]
$nextId  = 1;
$lastBeat = time();

function b64url_decode($s) { return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }

// Token: base64url(json {u, t:[topics], e}) . "." . base64url(hmac)
function verify_token($token, $key) {
    $parts = explode('.', (string) $token);
    if (count($parts) !== 2) return null;
    $sig = hash_hmac('sha256', $parts[0], $key, true);
    if (!hash_equals($sig, b64url_decode($parts[1]))) return null;
    $p = json_decode(b64url_decode($parts[0]), true);
    if (!is_array($p) || empty($p['t']) || (int) ($p['e'] ?? 0) < time()) return null;
    return $p;
}

function respond(&$c, $status, $body = '', $type = 'text/plain') {
    $c['out'] .= "HTTP/1.1 $status\r\nContent-Type: $type\r\nContent-Length: " . strlen($body) .
                 "\r\nConnection: close\r\nCache-Control: no-store\r\n\r\n" . $body;
    $c['close_after'] = true;
}

function drop($id) {
    global $clients, $topics;
    if (!isset($clients[$id])) return;
    foreach (array_keys($clients[$id]['topics']) as $t) {
        unset($topics[$t][$id]);
        if (empty($topics[$t])) unset($topics[$t]);
    }
    @fclose($clients[$id]['sock']);
    unset($clients[$id]);
}

function handle_request($id) {
    global $clients, $topics, $KEY, $MAX_HEADER, $MAX_BODY;
    $c = &$clients[$id];
    $end = strpos($c['in'], "\r\n\r\n");
    if ($end === false) {
        if (strlen($c['in']) > $MAX_HEADER) { respond($c, '431 Request Header Fields Too Large'); }
        return;
    }
    $head  = substr($c['in'], 0, $end);
    $lines = explode("\r\n", $head);
    $req   = explode(' ', array_shift($lines));
    $method = strtoupper($req[0] ?? '');
    $target = $req[1] ?? '/';
    $hdr = [];
    foreach ($lines as $l) {
        $p = strpos($l, ':');
        if ($p) $hdr[strtolower(trim(substr($l, 0, $p)))] = trim(substr($l, $p + 1));
    }
    $len = (int) ($hdr['content-length'] ?? 0);
    if ($len > $MAX_BODY) { respond($c, '413 Payload Too Large'); return; }
    if (strlen($c['in']) < $end + 4 + $len) return;               // hintayin ang buong body
    $body = substr($c['in'], $end + 4, $len);
    $c['in'] = '';

    $path = parse_url($target, PHP_URL_PATH);
    parse_str((string) parse_url($target, PHP_URL_QUERY), $q);
    $proxied = isset($hdr['x-forwarded-for']) || isset($hdr['x-forwarded-host']);

    // ---------- PUBLISH (lokal lang, may key) ----------
    if ($method === 'POST' && $path === '/pub') {
        if ($proxied || !hash_equals($KEY, (string) ($hdr['x-hub-key'] ?? ''))) { respond($c, '403 Forbidden'); return; }
        $msg = json_decode($body, true);
        $topic = (string) ($msg['topic'] ?? '');
        $event = preg_replace('/[^a-z0-9_.-]/i', '', (string) ($msg['event'] ?? 'sync')) ?: 'sync';
        if ($topic === '') { respond($c, '400 Bad Request'); return; }
        $frame = "event: $event\ndata: " . json_encode($msg['data'] ?? new stdClass(), JSON_UNESCAPED_UNICODE) . "\n\n";
        foreach (array_keys($topics[$topic] ?? []) as $sid) {
            if (isset($clients[$sid])) $clients[$sid]['out'] .= $frame;
        }
        respond($c, '204 No Content');
        return;
    }

    // ---------- HEALTH (lokal lang) ----------
    if ($method === 'GET' && $path === '/health') {
        if ($proxied) { respond($c, '404 Not Found'); return; }
        $subs = 0;
        foreach ($clients as $x) if ($x['mode'] === 'sse') $subs++;
        respond($c, '200 OK', json_encode(['ok' => true, 'subscribers' => $subs, 'topics' => count($topics), 'mem' => memory_get_usage(true)]), 'application/json');
        return;
    }

    // ---------- SUBSCRIBE (galing sa browser, dumaan sa Apache) ----------
    if ($method === 'GET' && $path === '/sub') {
        $p = verify_token($q['token'] ?? '', $KEY);
        if (!$p) { respond($c, '401 Unauthorized', 'invalid or expired token'); return; }
        $want = array_filter(explode(',', (string) ($q['topics'] ?? '')));
        $allowed = array_values(array_intersect($want ?: $p['t'], $p['t']));
        if (!$allowed) { respond($c, '403 Forbidden'); return; }
        $c['mode'] = 'sse';
        foreach ($allowed as $t) { $c['topics'][$t] = true; $topics[$t][$id] = true; }
        $c['out'] .= "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream; charset=utf-8\r\n" .
                     "Cache-Control: no-cache, no-transform\r\nX-Accel-Buffering: no\r\nConnection: close\r\n\r\n" .
                     "retry: 2000\n\nevent: ready\ndata: {}\n\n";
        return;
    }

    respond($c, '404 Not Found');
}

while ($running) {
    $read = [$server];
    $write = [];
    foreach ($clients as $id => $c) {
        $read[] = $c['sock'];
        if ($c['out'] !== '') $write[] = $c['sock'];
    }
    $except = null;
    $n = @stream_select($read, $write, $except, 5);
    if ($n === false) { if (!$running) break; continue; }

    // Bagong connection
    if (in_array($server, $read, true)) {
        while (($sock = @stream_socket_accept($server, 0)) !== false) {
            if (count($clients) >= $MAX_CLIENTS) { @fwrite($sock, "HTTP/1.1 503 Service Unavailable\r\nContent-Length: 0\r\nConnection: close\r\n\r\n"); @fclose($sock); continue; }
            stream_set_blocking($sock, false);
            $clients[$nextId] = ['sock' => $sock, 'in' => '', 'out' => '', 'mode' => 'http', 'topics' => [], 'since' => time()];
            $nextId++;
        }
        $read = array_filter($read, fn($s) => $s !== $server);
    }

    $byRes = [];
    foreach ($clients as $id => $c) $byRes[(int) $c['sock']] = $id;

    foreach ($read as $s) {
        $id = $byRes[(int) $s] ?? null;
        if ($id === null) continue;
        $data = @fread($s, 8192);
        if ($data === '' || $data === false) {
            if (feof($s)) { drop($id); continue; }
            continue;
        }
        if ($clients[$id]['mode'] === 'http') {
            $clients[$id]['in'] .= $data;
            handle_request($id);
        }
        // (ang SSE client ay hindi dapat magpadala; binabalewala)
    }

    foreach ($write as $s) {
        $id = $byRes[(int) $s] ?? null;
        if ($id === null || !isset($clients[$id])) continue;
        $w = @fwrite($s, $clients[$id]['out']);
        if ($w === false) { drop($id); continue; }
        $clients[$id]['out'] = (string) substr($clients[$id]['out'], $w);
        if ($clients[$id]['out'] === '' && !empty($clients[$id]['close_after'])) drop($id);
    }

    // Heartbeat + linis ng mabagal / sirang client + lumang http na walang request
    if (time() - $lastBeat >= $HEARTBEAT) {
        $lastBeat = time();
        foreach ($clients as $id => $c) {
            if ($c['mode'] === 'sse') {
                if (strlen($c['out']) > $MAX_OUTBUF) { drop($id); continue; }
                $clients[$id]['out'] .= ": ping\n\n";
            } elseif (time() - $c['since'] > 30) {
                drop($id);
            }
        }
    }
}

foreach (array_keys($clients) as $id) drop($id);
@fclose($server);
hub_log('Realtime hub stopped');
