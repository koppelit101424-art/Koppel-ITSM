<?php
/*
 * ============================================================================
 *  NETWORK MONITOR - AJAX
 * ============================================================================
 *  ANO ITO : Data ng Network Monitor (Uptime board, detalye, Incidents).
 *              netmon_list     GET                         -> lahat ng entry + huling 60 beat + uptime 24h/30d
 *              netmon_get      GET  id                     -> detalye + login details (walang password) + uptime + events
 *              netmon_chart    GET  id, range              -> 1h|3h|6h|24h (bawat check) | 7d|30d (bawat oras)
 *              netmon_events   GET  monitor?, status?, q?, offset? -> Incidents (Down / Up / Maintenance + gaano katagal)
 *              netmon_save     POST id?, fields..., secrets(JSON) -> Add / Edit
 *              netmon_clone    POST id                     -> kopya (naka-Pause)
 *              netmon_delete   POST id                     -> burahin (pati history)
 *              netmon_pause    POST id, active(0|1)        -> Pause / Resume
 *              netmon_maint    POST id, minutes | until, note | clear=1 -> Maintenance
 *              netmon_check    POST id                     -> "Check now" (gagawin ng worker sa loob ng ~1s)
 *              netmon_manual   POST id, status(0|1|3)      -> Manual type: Down / Up / Maintenance
 *              netmon_push_token POST id                   -> bagong Push token (luma = hindi na gagana)
 *              netmon_export   POST ids?, secrets(0|1), passphrase -> backup file (JSON) para sa ibang server
 *              netmon_import   POST data(JSON text), passphrase?, dup(skip|update|copy), apply(0|1)
 *                                                          -> preview (apply=0) o gawin na (apply=1)
 *              netmon_secret   GET  sid, purpose(view|copy) -> password (naitatala sa Logs)
 *            Walang ping / check na tumatakbo rito: ang worker lang
 *            (scripts/netmon_worker.php) ang sumusuri.
 *  GAMIT   : admin/index.php $ajax_endpoints ; assets/js/netmon.js, netmon_incidents.js
 *  DATA    : netmon_* tables (shared/helpers/netmon.php), user_tb
 *  OUTPUT  : JSON { success, message?, ... }
 * ============================================================================
 */
if (!isset($conn)) include __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../shared/helpers/netmon.php';
require_once __DIR__ . '/../../shared/helpers/permissions.php';
require_once __DIR__ . '/../../shared/helpers/notifications.php';
require_once __DIR__ . '/../../shared/helpers/portal.php';
mysqli_report(MYSQLI_REPORT_OFF);

$json = static function (int $code, array $d): void {
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$isAdmin = strcasecmp((string) ($_SESSION['user_type'] ?? ''), 'admin') === 0;
if (!$isAdmin) $json(403, ['success' => false, 'message' => 'Only admins can use the Network Monitor.']);
if (!netmon_schema($conn)) $json(500, ['success' => false, 'message' => 'The Network Monitor tables could not be created.']);

$action = (string) ($_GET['ajax'] ?? '');
$post   = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$me     = (int) ($_SESSION['user_id'] ?? 0);
$now    = date('Y-m-d H:i:s');
$needPost = static function () use ($post, $json) { if (!$post) $json(405, ['success' => false, 'message' => 'Invalid request.']); };
$log = static function (string $act, string $msg, array $ctx = []) { if (function_exists('log_activity')) log_activity($act, 'netmon', $msg, $ctx); };
$need = static function (string $key) use ($conn, $isAdmin) { perm_require($conn, $key, $isAdmin); };
$f = static fn($v) => $v === null ? null : round((float) $v, 2);

/* Uptime at average ping mula sa buod (netmon_stat_tb) */
$uptimes = static function (array $ids) use ($conn): array {
    $out = [];
    if (!$ids) return $out;
    $in = implode(',', array_map('intval', $ids));
    $h24 = date('Y-m-d H:00:00', time() - 23 * 3600);
    $d30 = date('Y-m-d 00:00:00', strtotime('-29 days'));
    $d365 = date('Y-m-d 00:00:00', strtotime('-364 days'));
    $r = $conn->query("SELECT monitor_id,
            SUM(CASE WHEN period = 'h' AND start_at >= '$h24' THEN up END) u24, SUM(CASE WHEN period = 'h' AND start_at >= '$h24' THEN down END) d24,
            SUM(CASE WHEN period = 'h' AND start_at >= '$h24' THEN ping_sum END) ps24, SUM(CASE WHEN period = 'h' AND start_at >= '$h24' THEN ping_n END) pn24,
            SUM(CASE WHEN period = 'd' AND start_at >= '$d30' THEN up END) u30, SUM(CASE WHEN period = 'd' AND start_at >= '$d30' THEN down END) d30,
            SUM(CASE WHEN period = 'd' THEN up END) u365, SUM(CASE WHEN period = 'd' THEN down END) d365
          FROM netmon_stat_tb WHERE monitor_id IN ($in) AND start_at >= '$d365' GROUP BY monitor_id");
    $pct = static fn($u, $d) => ((int) $u + (int) $d) > 0 ? round(100 * (int) $u / ((int) $u + (int) $d), 2) : null;
    while ($r && ($x = $r->fetch_assoc())) {
        $out[(int) $x['monitor_id']] = [
            'up24' => $pct($x['u24'], $x['d24']), 'up30' => $pct($x['u30'], $x['d30']), 'up365' => $pct($x['u365'], $x['d365']),
            'avg24' => (int) $x['pn24'] > 0 ? round($x['ps24'] / $x['pn24'], 2) : null,
        ];
    }
    return $out;
};

/* Isang entry (array para sa JS) */
$row = static function (array $m) use ($f): array {
    $tags = array_values(array_filter(array_map('trim', explode(',', (string) $m['tags']))));
    return [
        'id' => (int) $m['monitor_id'], 'name' => (string) $m['name'], 'type' => (string) $m['mtype'],
        'type_label' => netmon_types()[$m['mtype']] ?? $m['mtype'],
        'host' => (string) $m['host'], 'port' => $m['port'] === null ? null : (int) $m['port'], 'url' => (string) $m['url'],
        'target' => netmon_target($m),
        'keyword' => (string) $m['keyword'], 'keyword_invert' => (int) $m['keyword_invert'], 'accepted_codes' => (string) $m['accepted_codes'],
        'ignore_tls' => (int) $m['ignore_tls'], 'interval_s' => (int) $m['interval_s'], 'retries' => (int) $m['retries'],
        'retry_s' => (int) $m['retry_s'], 'timeout_s' => (int) $m['timeout_s'], 'upside_down' => (int) $m['upside_down'],
        'category' => (string) $m['category'], 'location' => (string) $m['location'], 'provider' => (string) $m['provider'],
        'account_no' => (string) $m['account_no'], 'bandwidth' => (string) $m['bandwidth'], 'contact' => (string) $m['contact'],
        'tags' => $tags, 'notify' => (int) $m['notify'], 'active' => (int) $m['active'],
        'maint_until' => $m['maint_until'] && strtotime($m['maint_until']) > time() ? (string) $m['maint_until'] : null, 'maint_note' => (string) $m['maint_note'],
        'status' => $m['status'] === null ? null : (int) $m['status'], 'ping' => $f($m['ping_ms']), 'msg' => (string) ($m['msg'] ?? ''),
        'last_check' => $m['last_check'], 'next_check' => $m['next_check'], 'last_change' => $m['last_change'],
        'cert_expiry' => $m['cert_expiry'], 'check_req' => $m['check_req'] !== null,
        'created_at' => (string) $m['created_at'], 'updated_at' => $m['updated_at'],
        // v2 (mga setting na parang Uptime Kuma)
        'parent_id' => (int) ($m['parent_id'] ?? 0) ?: null, 'description' => (string) ($m['description'] ?? ''),
        'resend_every' => (int) $m['resend_every'],
        'ping_count' => (int) $m['ping_count'], 'ping_size' => (int) $m['ping_size'], 'ping_per_timeout' => (int) $m['ping_per_timeout'], 'ping_numeric' => (int) $m['ping_numeric'],
        'http_method' => (string) $m['http_method'], 'http_body' => (string) ($m['http_body'] ?? ''), 'http_headers' => (string) ($m['http_headers'] ?? ''),
        'max_redirects' => (int) $m['max_redirects'], 'auth_user' => (string) $m['auth_user'], 'has_auth_pass' => (string) ($m['auth_pass_enc'] ?? '') !== '',
        'json_path' => (string) $m['json_path'], 'expect_op' => (string) $m['expect_op'], 'expect_value' => (string) $m['expect_value'],
        'dns_resolver' => (string) $m['dns_resolver'], 'dns_type' => (string) $m['dns_type'], 'svc_name' => (string) $m['svc_name'],
        'db_name' => (string) $m['db_name'], 'db_query' => (string) ($m['db_query'] ?? ''),
        'snmp_community' => (string) $m['snmp_community'], 'snmp_oid' => (string) $m['snmp_oid'], 'snmp_version' => (string) $m['snmp_version'],
        'push_token' => $m['mtype'] === 'push' ? (string) $m['push_token'] : '',
        'push_url' => $m['mtype'] === 'push' && $m['push_token'] !== '' ? itsm_full_url('ITSM/netmon_push.php?t=' . $m['push_token']) : '',
        'push_at' => $m['push_at'] ?? null, 'manual_status' => (int) $m['manual_status'],
        'cert_notify' => (int) $m['cert_notify'], 'cert_days' => (int) $m['cert_days'],
        'domain_notify' => (int) $m['domain_notify'], 'domain_days' => (int) $m['domain_days'],
        'domain_expiry' => $m['domain_expiry'] ?? null, 'domain_checked' => $m['domain_checked'] ?? null, 'domain_msg' => (string) ($m['domain_msg'] ?? ''),
        'domain_name' => netmon_registrable_domain((string) $m['host']),
    ];
};
/* Ano ang sinusuri (ipinapakita sa card) */
function netmon_target(array $m): string
{
    switch ($m['mtype']) {
        case 'tcp': case 'smtp': case 'snmp': case 'mqtt': case 'redis': case 'sip': case 'steam': case 'mysql':
            return (filter_var($m['host'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '[' . $m['host'] . ']' : $m['host']) . ':' . (int) $m['port'];
        case 'http': case 'keyword': case 'json': case 'websocket':
            return (string) $m['url'];
        case 'dns':      return $m['host'] . ' (' . $m['dns_type'] . ')';
        case 'service':  return 'service ' . $m['svc_name'];
        case 'docker':   return 'container ' . $m['svc_name'];
        case 'group':    return 'Group';
        case 'push':     return 'Push (passive)';
        case 'manual':   return 'Manual';
    }
    return (string) $m['host'];
}
$baseSql = 'SELECT m.*, s.status, s.ping_ms, s.msg, s.last_check, s.next_check, s.last_change, s.cert_expiry, s.check_req,
                   s.domain_expiry, s.domain_checked, s.domain_msg, s.push_at
              FROM netmon_monitor_tb m LEFT JOIN netmon_state_tb s ON s.monitor_id = m.monitor_id';
$getOne = static function (int $id) use ($conn, $baseSql): ?array {
    $st = $conn->prepare($baseSql . ' WHERE m.monitor_id = ?');
    $st->bind_param('i', $id);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    return $r ?: null;
};
$recentBeats = static function (int $id, int $n = 60) use ($conn, $f): array {
    $st = $conn->prepare('SELECT status, ping_ms, beat_at, msg FROM netmon_beat_tb WHERE monitor_id = ? ORDER BY beat_at DESC, beat_id DESC LIMIT ?');
    $st->bind_param('ii', $id, $n);
    $st->execute();
    $res = $st->get_result();
    $out = [];
    while ($b = $res->fetch_row()) $out[] = [(int) $b[0], $f($b[1]), $b[2], $b[3]];
    $st->close();
    return array_reverse($out);
};
$checkNow = static function (int $id) use ($conn, $now) {
    $st = $conn->prepare('INSERT INTO netmon_state_tb (monitor_id, check_req) VALUES (?, ?) ON DUPLICATE KEY UPDATE check_req = VALUES(check_req)');
    $st->bind_param('is', $id, $now);
    $st->execute();
    $st->close();
};

switch ($action) {

    /* ================================================================ */
    case 'netmon_list':
        $need('netmon.view');
        $r = $conn->query($baseSql . ' ORDER BY m.category, m.name');
        $list = [];
        $ids = [];
        while ($r && ($m = $r->fetch_assoc())) { $list[] = $row($m); $ids[] = (int) $m['monitor_id']; }
        $up = $uptimes($ids);
        $nSec = [];
        $rs = $conn->query('SELECT monitor_id, COUNT(*) FROM netmon_secret_tb GROUP BY monitor_id');
        while ($rs && ($x = $rs->fetch_row())) $nSec[(int) $x[0]] = (int) $x[1];
        foreach ($list as &$m) {
            $m += $up[$m['id']] ?? ['up24' => null, 'up30' => null, 'up365' => null, 'avg24' => null];
            $m['beats'] = $recentBeats($m['id'], 60);
            $m['n_logins'] = $nSec[$m['id']] ?? 0;
        }
        unset($m);
        $json(200, ['success' => true, 'monitors' => $list, 'service' => netmon_service($conn), 'key_ready' => netmon_key_ready(),
                    'categories' => netmon_categories(), 'types' => netmon_types(), 'type_groups' => netmon_type_groups(), 'server_time' => $now]);

    /* ================================================================ */
    case 'netmon_get':
        $need('netmon.view');
        $id = (int) ($_GET['id'] ?? 0);
        $m = $getOne($id);
        if (!$m) $json(404, ['success' => false, 'message' => 'This entry no longer exists.']);
        $out = $row($m) + ($uptimes([$id])[$id] ?? ['up24' => null, 'up30' => null, 'up365' => null, 'avg24' => null]);
        $out['notes'] = (string) $m['notes'];
        $out['beats'] = $recentBeats($id, 100);
        $who = $conn->query('SELECT user_id, fullname FROM user_tb WHERE user_id IN (' . (int) $m['created_by'] . ',' . (int) $m['updated_by'] . ')');
        $names = [];
        while ($who && ($x = $who->fetch_row())) $names[(int) $x[0]] = (string) $x[1];
        $out['created_by'] = $names[(int) $m['created_by']] ?? '';
        $out['updated_by'] = $names[(int) $m['updated_by']] ?? '';
        $sec = [];
        $st = $conn->prepare('SELECT secret_id, label, username, url, note, secret_enc IS NOT NULL AND secret_enc <> "" has_pw, updated_at, created_at FROM netmon_secret_tb WHERE monitor_id = ? ORDER BY secret_id');
        $st->bind_param('i', $id);
        $st->execute();
        $res = $st->get_result();
        while ($s = $res->fetch_assoc()) {
            $sec[] = ['id' => (int) $s['secret_id'], 'label' => (string) $s['label'], 'username' => (string) $s['username'], 'url' => (string) $s['url'],
                      'note' => (string) $s['note'], 'has_pw' => (int) $s['has_pw'] === 1, 'updated' => (string) ($s['updated_at'] ?: $s['created_at'])];
        }
        $st->close();
        $out['logins'] = $sec;
        $ev = [];
        $st = $conn->prepare('SELECT status, msg, beat_at, ping_ms FROM netmon_beat_tb WHERE monitor_id = ? AND important = 1 ORDER BY beat_at DESC, beat_id DESC LIMIT 25');
        $st->bind_param('i', $id);
        $st->execute();
        $res = $st->get_result();
        while ($e = $res->fetch_row()) $ev[] = ['status' => (int) $e[0], 'msg' => (string) $e[1], 'at' => (string) $e[2], 'ping' => $f($e[3])];
        $st->close();
        $out['events'] = $ev;
        // Group: mga miyembro ; miyembro: pangalan ng grupo
        $out['children'] = [];
        if ($m['mtype'] === 'group') {
            $r = $conn->query('SELECT m.monitor_id, m.name, m.mtype, m.active, s.status, s.msg FROM netmon_monitor_tb m LEFT JOIN netmon_state_tb s ON s.monitor_id = m.monitor_id WHERE m.parent_id = ' . $id . ' ORDER BY m.name');
            while ($r && ($x = $r->fetch_assoc())) $out['children'][] = ['id' => (int) $x['monitor_id'], 'name' => (string) $x['name'], 'type' => (string) $x['mtype'],
                                                                         'active' => (int) $x['active'], 'status' => $x['status'] === null ? null : (int) $x['status'], 'msg' => (string) ($x['msg'] ?? '')];
        }
        $out['parent_name'] = '';
        if ($out['parent_id']) { $r = $conn->query('SELECT name FROM netmon_monitor_tb WHERE monitor_id = ' . (int) $out['parent_id']); if ($r && ($x = $r->fetch_row())) $out['parent_name'] = (string) $x[0]; }
        if (function_exists('notif_mark_ref_read')) notif_mark_ref_read($conn, $me, 'netmon_%', $id);   // binuksan = nabasa na ang Down / Up nito
        $json(200, ['success' => true, 'monitor' => $out, 'key_ready' => netmon_key_ready(), 'can_reveal' => perm_allowed($conn, 'netmon.reveal', $isAdmin)]);

    /* ================================================================ */
    case 'netmon_chart':
        $need('netmon.view');
        $id = (int) ($_GET['id'] ?? 0);
        $range = (string) ($_GET['range'] ?? '24h');
        $hours = ['1h' => 1, '3h' => 3, '6h' => 6, '24h' => 24, '7d' => 168, '30d' => 720][$range] ?? 24;
        $from = date('Y-m-d H:i:s', time() - $hours * 3600);
        $pts = [];
        if ($hours <= 24) {
            $st = $conn->prepare('SELECT beat_at, ping_ms, status FROM netmon_beat_tb WHERE monitor_id = ? AND beat_at >= ? ORDER BY beat_at, beat_id');
            $st->bind_param('is', $id, $from);
            $st->execute();
            $res = $st->get_result();
            while ($p = $res->fetch_row()) $pts[] = [$p[0], $f($p[1]), (int) $p[2]];
            $st->close();
            $json(200, ['success' => true, 'mode' => 'beats', 'from' => $from, 'to' => $now, 'points' => $pts]);
        }
        $from = date('Y-m-d H:00:00', time() - $hours * 3600);
        $st = $conn->prepare("SELECT start_at, ping_sum, ping_n, ping_min, ping_max, up, down FROM netmon_stat_tb WHERE monitor_id = ? AND period = 'h' AND start_at >= ? ORDER BY start_at");
        $st->bind_param('is', $id, $from);
        $st->execute();
        $res = $st->get_result();
        while ($p = $res->fetch_row()) {
            $pts[] = [$p[0], (int) $p[2] > 0 ? round($p[1] / $p[2], 2) : null, (int) $p[6] > 0 ? 0 : 1, $f($p[3]), $f($p[4]), (int) $p[5], (int) $p[6]];
        }
        $st->close();
        $json(200, ['success' => true, 'mode' => 'hours', 'from' => $from, 'to' => $now, 'points' => $pts]);

    /* ================================================================ */
    case 'netmon_events':
        $need('netmon.view');
        $mid = (int) ($_GET['monitor'] ?? 0);
        $stf = (string) ($_GET['status'] ?? '');
        $qs = trim((string) ($_GET['q'] ?? ''));
        $off = max(0, (int) ($_GET['offset'] ?? 0));
        $days = max(1, min(NETMON_KEEP_BEATS, (int) ($_GET['days'] ?? 30)));
        $from = date('Y-m-d H:i:s', time() - $days * 86400);
        $w = ["x.beat_at >= '$from'"];
        if ($mid > 0) $w[] = 'x.monitor_id = ' . $mid;
        if (in_array($stf, ['0', '1', '3'], true)) $w[] = 'x.status = ' . (int) $stf;
        if ($qs !== '') $w[] = "(m.name LIKE '%" . $conn->real_escape_string(addcslashes($qs, '%_')) . "%' OR m.host LIKE '%" . $conn->real_escape_string(addcslashes($qs, '%_')) . "%' OR x.msg LIKE '%" . $conn->real_escape_string(addcslashes($qs, '%_')) . "%')";
        $sql = "SELECT x.*, m.name, m.category, m.host, m.mtype, m.active FROM (
                    SELECT b.beat_id, b.monitor_id, b.status, b.msg, b.beat_at,
                           LEAD(b.beat_at) OVER (PARTITION BY b.monitor_id ORDER BY b.beat_at, b.beat_id) next_at,
                           LAG(b.beat_id) OVER (PARTITION BY b.monitor_id ORDER BY b.beat_at, b.beat_id) prev_id
                      FROM netmon_beat_tb b WHERE b.important = 1) x
                  JOIN netmon_monitor_tb m ON m.monitor_id = x.monitor_id
                 WHERE " . implode(' AND ', $w) . ' ORDER BY x.beat_at DESC, x.beat_id DESC LIMIT 101 OFFSET ' . $off;
        $r = $conn->query($sql);
        if (!$r) $json(500, ['success' => false, 'message' => 'Could not load incidents.']);
        $ev = [];
        while ($e = $r->fetch_assoc()) {
            $end = $e['next_at'];
            $ev[] = ['id' => (int) $e['beat_id'], 'monitor_id' => (int) $e['monitor_id'], 'name' => (string) $e['name'], 'category' => (string) $e['category'],
                     'host' => (string) $e['host'], 'status' => (int) $e['status'], 'msg' => (string) $e['msg'], 'at' => (string) $e['beat_at'],
                     'until' => $end, 'secs' => (strtotime($end ?: $now) - strtotime($e['beat_at'])), 'ongoing' => $end === null,
                     'first' => $e['prev_id'] === null, 'paused' => (int) $e['active'] === 0];
        }
        $more = count($ev) > 100;
        if ($more) array_pop($ev);
        // Buod (pareho ng filter ng petsa)
        $sum = $conn->query("SELECT SUM(status = 0) downs, COUNT(DISTINCT CASE WHEN status = 0 THEN monitor_id END) mons FROM netmon_beat_tb WHERE important = 1 AND beat_at >= '$from'" . ($mid > 0 ? ' AND monitor_id = ' . $mid : ''))->fetch_assoc();
        $json(200, ['success' => true, 'events' => $ev, 'more' => $more, 'summary' => ['downs' => (int) $sum['downs'], 'monitors' => (int) $sum['mons']]]);

    /* ================================================================ */
    case 'netmon_save':
        $needPost();
        $id = (int) ($_POST['id'] ?? 0);
        $need($id > 0 ? 'netmon.edit' : 'netmon.create');
        [$d, $err] = netmon_clean_input($_POST);
        $secrets = json_decode((string) ($_POST['secrets'] ?? '[]'), true);
        if (!is_array($secrets)) $secrets = [];
        $secrets = array_slice($secrets, 0, 30);
        $needKey = false;
        foreach ($secrets as $i => $s) {
            if (!is_array($s)) { unset($secrets[$i]); continue; }
            if (!empty($s['delete'])) continue;
            if (trim((string) ($s['label'] ?? '')) === '' && trim((string) ($s['username'] ?? '')) === '' && (string) ($s['password'] ?? '') === '') { unset($secrets[$i]); continue; }
            if ((string) ($s['password'] ?? '') !== '') $needKey = true;
        }
        if ($needKey && !netmon_key_ready()) $err['secrets'] = 'Passwords cannot be saved yet: the encryption key is missing. Ask IT to run: scripts/netmon.sh init';
        if ($err) $json(422, ['success' => false, 'message' => 'Please check the highlighted fields.', 'errors' => $err]);
        $old = $id > 0 ? $getOne($id) : null;
        if ($id > 0 && !$old) $json(404, ['success' => false, 'message' => 'This entry no longer exists.']);

        // Monitor group ayon sa pangalan (form): hanapin ang Group; kapag wala pa, gagawin
        $newGroup = '';
        if (array_key_exists('parent_name', $_POST)) {
            $gname = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $_POST['parent_name'])), 0, 120);
            $d['parent_id'] = null;
            if ($gname !== '' && $d['mtype'] !== 'group') {
                $st = $conn->prepare("SELECT monitor_id FROM netmon_monitor_tb WHERE mtype = 'group' AND LOWER(name) = LOWER(?) ORDER BY monitor_id LIMIT 1");
                $st->bind_param('s', $gname);
                $st->execute();
                $g = $st->get_result()->fetch_row();
                $st->close();
                if ($g) {
                    $d['parent_id'] = (int) $g[0];
                } else {
                    if (!perm_allowed($conn, 'netmon.create', $isAdmin)) $json(422, ['success' => false, 'message' => 'Please check the highlighted fields.', 'errors' => ['parent_id' => 'There is no group named “' . $gname . '”, and you cannot add new ones.']]);
                    [$gd] = netmon_clean_input(['name' => $gname, 'mtype' => 'group', 'category' => $d['category'], 'interval_s' => 60, 'notify' => $d['notify'], 'cert_notify' => 1]);
                    $gid = netmon_write($conn, $gd, 0, $me, $now);
                    if (!$gid) $json(500, ['success' => false, 'message' => 'Could not create the group. ' . $conn->error]);
                    $d['parent_id'] = $gid;
                    $newGroup = $gname;
                    $log('create', 'added network monitor group "' . $gname . '" (while saving "' . $d['name'] . '")', ['monitor_id' => $gid]);
                }
            }
        }
        // Group (parent): dapat totoong Group at hindi ang sarili
        if ($d['parent_id']) {
            $pr = $conn->query('SELECT mtype FROM netmon_monitor_tb WHERE monitor_id = ' . (int) $d['parent_id'])->fetch_row();
            if (!$pr || $pr[0] !== 'group' || (int) $d['parent_id'] === $id) $json(422, ['success' => false, 'message' => 'Please check the highlighted fields.', 'errors' => ['parent_id' => 'Choose an existing group.']]);
        }
        if ($old && $old['mtype'] === 'group' && $d['mtype'] !== 'group') {
            $nk = (int) $conn->query('SELECT COUNT(*) FROM netmon_monitor_tb WHERE parent_id = ' . $id)->fetch_row()[0];
            if ($nk > 0) $json(422, ['success' => false, 'message' => 'Please check the highlighted fields.', 'errors' => ['mtype' => "This group still has $nk monitor(s). Move them out first."]]);
        }
        // Password ng HTTP basic auth / MySQL / Redis / MQTT (naka-encrypt; blangko = huwag palitan)
        $authPw = (string) ($_POST['auth_pass'] ?? '');
        if ($authPw !== '' && !netmon_key_ready()) $json(422, ['success' => false, 'message' => 'Please check the highlighted fields.', 'errors' => ['auth_pass' => 'Passwords cannot be saved yet: the encryption key is missing. Ask IT to run: scripts/netmon.sh init']]);

        [$cols] = netmon_columns();
        $extra = [];
        // Push token: gagawa kapag Push at wala pa
        if ($d['mtype'] === 'push' && (!$old || (string) $old['push_token'] === '')) $extra['push_token'] = netmon_new_token();
        if ($authPw !== '') $extra['auth_pass_enc'] = netmon_encrypt(mb_substr($authPw, 0, 500));
        elseif (!empty($_POST['auth_pass_clear'])) $extra['auth_pass_enc'] = null;
        $nid = netmon_write($conn, $d, $id, $me, $now, $extra);
        if (!$nid) $json(500, ['success' => false, 'message' => 'Could not save. ' . $conn->error]);
        $id = $nid;

        // Login details
        $nSec = 0;
        foreach ($secrets as $s) {
            $sid = (int) ($s['id'] ?? 0);
            if (!empty($s['delete'])) {
                if ($sid > 0) { $st = $conn->prepare('DELETE FROM netmon_secret_tb WHERE secret_id = ? AND monitor_id = ?'); $st->bind_param('ii', $sid, $id); $st->execute(); $st->close(); $nSec++; }
                continue;
            }
            $label = mb_substr(trim((string) ($s['label'] ?? '')), 0, 100);
            $user  = mb_substr(trim((string) ($s['username'] ?? '')), 0, 200);
            $url   = mb_substr(trim((string) ($s['url'] ?? '')), 0, 500);
            $note  = mb_substr(trim((string) ($s['note'] ?? '')), 0, 500);
            $pw    = (string) ($s['password'] ?? '');
            $enc   = $pw !== '' ? netmon_encrypt(mb_substr($pw, 0, 500)) : null;
            if ($sid > 0) {
                if ($enc !== null) {
                    $st = $conn->prepare('UPDATE netmon_secret_tb SET label = ?, username = ?, url = ?, note = ?, secret_enc = ?, updated_at = ? WHERE secret_id = ? AND monitor_id = ?');
                    $st->bind_param('ssssssii', $label, $user, $url, $note, $enc, $now, $sid, $id);
                } elseif (!empty($s['clear_pw'])) {
                    $st = $conn->prepare('UPDATE netmon_secret_tb SET label = ?, username = ?, url = ?, note = ?, secret_enc = NULL, updated_at = ? WHERE secret_id = ? AND monitor_id = ?');
                    $st->bind_param('sssssii', $label, $user, $url, $note, $now, $sid, $id);
                } else {
                    $st = $conn->prepare('UPDATE netmon_secret_tb SET label = ?, username = ?, url = ?, note = ?, updated_at = IF(label <> ? OR username <> ? OR url <> ? OR note <> ?, ?, updated_at) WHERE secret_id = ? AND monitor_id = ?');
                    $st->bind_param('sssssssssii', $label, $user, $url, $note, $label, $user, $url, $note, $now, $sid, $id);
                }
            } else {
                $st = $conn->prepare('INSERT INTO netmon_secret_tb (monitor_id, label, username, secret_enc, url, note, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                $st->bind_param('isssssis', $id, $label, $user, $enc, $url, $note, $me, $now);
            }
            $st->execute();
            if ($st->affected_rows > 0) $nSec++;
            $st->close();
        }

        // Nagbago ang sinusuri -> i-check agad (at burahin ang lumang cert / domain na impormasyon)
        $infoCols = ['name', 'category', 'location', 'provider', 'account_no', 'bandwidth', 'contact', 'tags', 'notes', 'notify', 'description',
                     'resend_every', 'cert_notify', 'cert_days', 'domain_notify', 'domain_days', 'parent_id'];
        $checkChanged = !$old || $authPw !== '' || !empty($_POST['auth_pass_clear']);
        if ($old) foreach ($cols as $c) if (!in_array($c, $infoCols, true) && $c !== 'push_token' && $c !== 'auth_pass_enc' && (string) $old[$c] !== (string) $d[$c]) { $checkChanged = true; break; }
        if ($checkChanged) {
            $conn->query('UPDATE netmon_state_tb SET fail_count = 0, down_count = 0 WHERE monitor_id = ' . $id);
            $checkNow($id);
        }
        if ($old && ($old['mtype'] !== $d['mtype'] || $old['host'] !== $d['host'] || $old['url'] !== $d['url'] || (string) $old['port'] !== (string) $d['port'])) {
            $conn->query('UPDATE netmon_state_tb SET cert_expiry = NULL, cert_warned = NULL, domain_checked = NULL, domain_expiry = NULL, domain_warned = NULL, domain_msg = \'\' WHERE monitor_id = ' . $id);
        } elseif ($old && ((int) $old['domain_notify'] !== $d['domain_notify'] || (int) $old['domain_days'] !== $d['domain_days'])) {
            $conn->query('UPDATE netmon_state_tb SET domain_checked = NULL, domain_warned = NULL WHERE monitor_id = ' . $id);
        } elseif ($old && (int) $old['cert_days'] !== $d['cert_days']) {
            $conn->query('UPDATE netmon_state_tb SET cert_warned = NULL WHERE monitor_id = ' . $id);
        }
        if ($old) {
            $changed = [];
            foreach ($cols as $c) if ($c !== 'push_token' && $c !== 'auth_pass_enc' && (string) $old[$c] !== (string) $d[$c]) $changed[] = $c;
            if ($authPw !== '') $changed[] = 'password';
            $log('update', 'updated network monitor "' . $d['name'] . '"' . ($changed ? ' (' . implode(', ', $changed) . ')' : '') . ($nSec ? " and $nSec login detail(s)" : ''), ['monitor_id' => $id]);
        } else {
            $log('create', 'added network monitor "' . $d['name'] . '" (' . (netmon_types()[$d['mtype']] ?? $d['mtype']) . ': ' . ($d['url'] ?: $d['host'] ?: $d['svc_name']) . ')', ['monitor_id' => $id]);
        }
        $m = $getOne($id);
        $json(200, ['success' => true, 'message' => ($old ? 'Saved.' : 'Added. The first check runs in a moment.') . ($newGroup !== '' ? ' New group “' . $newGroup . '” created.' : ''), 'id' => $id, 'monitor' => $row($m) + ['beats' => $recentBeats($id)] + ($uptimes([$id])[$id] ?? [])]);

    /* ================================================================ */
    case 'netmon_clone':
        $needPost();
        $need('netmon.create');
        $id = (int) ($_POST['id'] ?? 0);
        $m = $getOne($id);
        if (!$m) $json(404, ['success' => false, 'message' => 'This entry no longer exists.']);
        $name = mb_substr('Copy of ' . $m['name'], 0, 120);
        // Lahat ng setting ay kinokopya maliban sa pangalan, push token at maintenance
        $skip = ['monitor_id', 'name', 'active', 'created_by', 'created_at', 'updated_by', 'updated_at', 'push_token', 'maint_until', 'maint_note'];
        $cc = [];
        $rc = $conn->query('SHOW COLUMNS FROM netmon_monitor_tb');
        while ($rc && ($x = $rc->fetch_row())) if (!in_array($x[0], $skip, true)) $cc[] = '`' . $x[0] . '`';
        $tok = $m['mtype'] === 'push' ? netmon_new_token() : '';
        $st = $conn->prepare('INSERT INTO netmon_monitor_tb (name, push_token, active, created_by, created_at, ' . implode(', ', $cc) . ')
                              SELECT ?, ?, 0, ?, ?, ' . implode(', ', $cc) . ' FROM netmon_monitor_tb WHERE monitor_id = ?');
        $st->bind_param('ssisi', $name, $tok, $me, $now, $id);
        if (!$st->execute()) $json(500, ['success' => false, 'message' => 'Could not copy.']);
        $nid = (int) $conn->insert_id;
        $st->close();
        $log('create', 'copied network monitor "' . $m['name'] . '" as "' . $name . '" (paused)', ['monitor_id' => $nid, 'from' => $id]);
        $json(200, ['success' => true, 'message' => 'Copied (paused). Edit it, then press Resume.', 'id' => $nid]);

    /* ================================================================ */
    case 'netmon_delete':
        $needPost();
        $need('netmon.delete');
        $id = (int) ($_POST['id'] ?? 0);
        $m = $getOne($id);
        if (!$m) $json(404, ['success' => false, 'message' => 'This entry no longer exists.']);
        foreach (['netmon_secret_tb', 'netmon_state_tb', 'netmon_stat_tb'] as $t) $conn->query("DELETE FROM $t WHERE monitor_id = $id");
        $conn->query("UPDATE netmon_monitor_tb SET parent_id = NULL WHERE parent_id = $id");   // Group: mananatili ang mga miyembro
        do { $conn->query("DELETE FROM netmon_beat_tb WHERE monitor_id = $id LIMIT 20000"); } while ($conn->affected_rows > 0);
        $conn->query("DELETE FROM netmon_monitor_tb WHERE monitor_id = $id");
        if (function_exists('notif_delete_ref')) foreach (['netmon_down', 'netmon_up', 'netmon_cert', 'netmon_domain'] as $nt) notif_delete_ref($conn, $nt, $id);
        $log('delete', 'deleted network monitor "' . $m['name'] . '" (' . ($m['url'] ?: $m['host']) . ') and its history', ['monitor_id' => $id]);
        $json(200, ['success' => true, 'message' => 'Deleted.']);

    /* ================================================================ */
    case 'netmon_pause':
        $needPost();
        $need('netmon.edit');
        $id = (int) ($_POST['id'] ?? 0);
        $on = (int) (($_POST['active'] ?? '1') === '1');
        $m = $getOne($id);
        if (!$m) $json(404, ['success' => false, 'message' => 'This entry no longer exists.']);
        $st = $conn->prepare('UPDATE netmon_monitor_tb SET active = ?, updated_by = ?, updated_at = ? WHERE monitor_id = ?');
        $st->bind_param('iisi', $on, $me, $now, $id);
        $st->execute();
        $st->close();
        if ($on) { $conn->query('UPDATE netmon_state_tb SET fail_count = 0 WHERE monitor_id = ' . $id); $checkNow($id); }
        $log('status', ($on ? 'resumed' : 'paused') . ' network monitor "' . $m['name'] . '"', ['monitor_id' => $id]);
        $json(200, ['success' => true, 'message' => $on ? 'Resumed.' : 'Paused. No checks or alerts until you resume it.']);

    /* ================================================================ */
    case 'netmon_maint':
        $needPost();
        $need('netmon.edit');
        $id = (int) ($_POST['id'] ?? 0);
        $m = $getOne($id);
        if (!$m) $json(404, ['success' => false, 'message' => 'This entry no longer exists.']);
        if (!empty($_POST['clear'])) {
            $st = $conn->prepare("UPDATE netmon_monitor_tb SET maint_until = NULL, maint_note = '', updated_by = ?, updated_at = ? WHERE monitor_id = ?");
            $st->bind_param('isi', $me, $now, $id);
            $st->execute();
            $checkNow($id);
            $log('status', 'ended maintenance of network monitor "' . $m['name'] . '"', ['monitor_id' => $id]);
            $json(200, ['success' => true, 'message' => 'Maintenance ended.']);
        }
        $until = (string) ($_POST['until'] ?? '');
        $mins = (int) ($_POST['minutes'] ?? 0);
        $ts = $until !== '' ? strtotime($until) : ($mins > 0 ? time() + $mins * 60 : false);
        if (!$ts || $ts <= time() || $ts > time() + 31 * 86400) $json(422, ['success' => false, 'message' => 'Choose an end time within the next 31 days.']);
        $u = date('Y-m-d H:i:s', $ts);
        $note = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 200);
        $st = $conn->prepare('UPDATE netmon_monitor_tb SET maint_until = ?, maint_note = ?, updated_by = ?, updated_at = ? WHERE monitor_id = ?');
        $st->bind_param('ssisi', $u, $note, $me, $now, $id);
        $st->execute();
        $checkNow($id);
        $log('status', 'set maintenance on network monitor "' . $m['name'] . '" until ' . date('M j, g:i A', $ts) . ($note !== '' ? " ($note)" : ''), ['monitor_id' => $id]);
        $json(200, ['success' => true, 'message' => 'Maintenance until ' . date('M j, g:i A', $ts) . '. No alerts until then.']);

    /* ================================================================ */
    case 'netmon_check':
        $needPost();
        $need('netmon.view');
        $id = (int) ($_POST['id'] ?? 0);
        if (!$getOne($id)) $json(404, ['success' => false, 'message' => 'This entry no longer exists.']);
        $checkNow($id);
        $svc = netmon_service($conn);
        $json(200, ['success' => true, 'running' => $svc['running'],
                    'message' => $svc['running'] ? 'Checking now…' : 'Queued, but the monitor service is not running. It will check when the service starts.']);

    /* ================================================================ */
    case 'netmon_manual':
        $needPost();
        $need('netmon.edit');
        $id = (int) ($_POST['id'] ?? 0);
        $stv = (int) ($_POST['status'] ?? -1);
        $m = $getOne($id);
        if (!$m || $m['mtype'] !== 'manual') $json(404, ['success' => false, 'message' => 'This entry no longer exists or is not a Manual monitor.']);
        if (!in_array($stv, [NETMON_ST_DOWN, NETMON_ST_UP, NETMON_ST_MAINT], true)) $json(422, ['success' => false, 'message' => 'Choose Up, Down or Maintenance.']);
        $st = $conn->prepare('UPDATE netmon_monitor_tb SET manual_status = ?, updated_by = ?, updated_at = ? WHERE monitor_id = ?');
        $st->bind_param('iisi', $stv, $me, $now, $id);
        $st->execute();
        $st->close();
        $checkNow($id);
        $log('status', 'set network monitor "' . $m['name'] . '" to ' . netmon_status_label($stv) . ' (manual)', ['monitor_id' => $id]);
        $json(200, ['success' => true, 'message' => 'Set to ' . netmon_status_label($stv) . '.']);

    /* ================================================================ */
    case 'netmon_push_token':
        $needPost();
        $need('netmon.edit');
        $id = (int) ($_POST['id'] ?? 0);
        $m = $getOne($id);
        if (!$m || $m['mtype'] !== 'push') $json(404, ['success' => false, 'message' => 'This entry no longer exists or is not a Push monitor.']);
        $tok = netmon_new_token();
        $st = $conn->prepare('UPDATE netmon_monitor_tb SET push_token = ?, updated_by = ?, updated_at = ? WHERE monitor_id = ?');
        $st->bind_param('sisi', $tok, $me, $now, $id);
        $st->execute();
        $st->close();
        $log('update', 'made a new push URL for network monitor "' . $m['name'] . '" (the old URL stops working)', ['monitor_id' => $id]);
        $json(200, ['success' => true, 'message' => 'New push URL made. Update the script or device that calls it.', 'push_url' => itsm_full_url('ITSM/netmon_push.php?t=' . $tok)]);

    /* ================================================================ */
    /*  EXPORT: lahat ng setting, group, notes at login details.          */
    /*  Passwords: kasama lang kapag pinili + may passphrase (naka-lock).   */
    /* ================================================================ */
    case 'netmon_export':
        $needPost();
        $need('netmon.view');
        $withPw = !empty($_POST['secrets']);
        $pass = (string) ($_POST['passphrase'] ?? '');
        if ($withPw) {
            $need('netmon.reveal');
            if (mb_strlen($pass) < 8) $json(422, ['success' => false, 'message' => 'Use a passphrase of at least 8 characters to protect the passwords.']);
            if (!netmon_key_ready()) $json(409, ['success' => false, 'message' => 'The encryption key is missing on this server, so the saved passwords cannot be read.']);
        }
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) ($_POST['ids'] ?? '')))));
        $r = $conn->query('SELECT * FROM netmon_monitor_tb' . ($ids ? ' WHERE monitor_id IN (' . implode(',', $ids) . ')' : '') . ' ORDER BY mtype <> "group", category, name');
        [$cols] = netmon_columns();
        $mons = []; $byId = [];
        while ($r && ($m = $r->fetch_assoc())) {
            $x = ['ref' => (int) $m['monitor_id'], 'parent_ref' => (int) ($m['parent_id'] ?? 0) ?: null];
            foreach ($cols as $c) if ($c !== 'parent_id') $x[$c] = $m[$c];
            $x['active'] = (int) $m['active'];
            $x['push_token'] = (string) $m['push_token'];
            $x['has_auth_pass'] = (string) ($m['auth_pass_enc'] ?? '') !== '';
            $x['logins'] = [];
            $mons[] = $x;
            $byId[(int) $m['monitor_id']] = ['i' => count($mons) - 1, 'auth' => $m['auth_pass_enc']];
        }
        // Kasama ang group ng napiling entry kahit hindi napili ang group mismo
        if ($ids) foreach ($mons as &$x) if ($x['parent_ref'] && !isset($byId[$x['parent_ref']])) $x['parent_ref'] = null;
        unset($x);
        $sec = [];
        if ($byId) {
            $rs = $conn->query('SELECT monitor_id, label, username, url, note, secret_enc FROM netmon_secret_tb WHERE monitor_id IN (' . implode(',', array_keys($byId)) . ') ORDER BY secret_id');
            while ($rs && ($l = $rs->fetch_assoc())) {
                $mid = (int) $l['monitor_id'];
                $i = $byId[$mid]['i'];
                $hasPw = (string) ($l['secret_enc'] ?? '') !== '';
                $mons[$i]['logins'][] = ['label' => (string) $l['label'], 'username' => (string) $l['username'], 'url' => (string) $l['url'], 'note' => (string) $l['note'], 'has_password' => $hasPw];
                if ($withPw) $sec[$mid]['logins'][count($mons[$i]['logins']) - 1] = $hasPw ? netmon_decrypt($l['secret_enc']) : null;
            }
            if ($withPw) foreach ($byId as $mid => $b) if ((string) ($b['auth'] ?? '') !== '') $sec[$mid]['auth'] = netmon_decrypt($b['auth']);
        }
        $file = ['format' => 'itsm-netmon', 'version' => 1, 'exported_at' => $now, 'from' => (strpos(__DIR__, 'staging') !== false ? 'staging' : 'production') . ' · ' . gethostname(),
                 'count' => count($mons), 'monitors' => $mons];
        if ($withPw) $file['secrets'] = netmon_pack_secrets($sec, $pass);
        $nPw = 0; foreach ($sec as $x) $nPw += count(array_filter($x['logins'] ?? [], static fn($v) => $v !== null)) + (isset($x['auth']) ? 1 : 0);
        $log('export', 'exported ' . count($mons) . ' network monitor(s) to a backup file' . ($withPw ? " with $nPw password(s) (passphrase-protected)" : ' without passwords'), ['count' => count($mons)]);
        $json(200, ['success' => true, 'file' => $file, 'name' => 'network_monitors_' . date('Y-m-d_His') . '.json']);

    /* ================================================================ */
    /*  IMPORT: preview muna (apply=0), saka gawin (apply=1)              */
    /* ================================================================ */
    case 'netmon_import':
        $needPost();
        $need('netmon.create');
        $raw = (string) ($_POST['data'] ?? '');
        if ($raw === '' || strlen($raw) > 8 * 1048576) $json(422, ['success' => false, 'message' => 'Choose a backup file (up to 8 MB).']);
        $file = json_decode($raw, true);
        if (!is_array($file) || ($file['format'] ?? '') !== 'itsm-netmon' || !is_array($file['monitors'] ?? null)) $json(422, ['success' => false, 'message' => 'This is not a Network Monitor backup file.']);
        if ((int) ($file['version'] ?? 0) > 1) $json(422, ['success' => false, 'message' => 'This backup was made by a newer version of the ITSM. Update this server first.']);
        $list = array_slice(array_values(array_filter($file['monitors'], 'is_array')), 0, 2000);
        $dup = in_array($_POST['dup'] ?? '', ['skip', 'update', 'copy'], true) ? $_POST['dup'] : 'skip';
        if ($dup === 'update') $need('netmon.edit');
        $apply = !empty($_POST['apply']);
        // Passwords
        $hasSec = is_array($file['secrets'] ?? null);
        $pass = (string) ($_POST['passphrase'] ?? '');
        $sec = [];
        $secNote = '';
        if ($hasSec && $pass !== '') {
            $sec = netmon_unpack_secrets($file['secrets'], $pass);
            if ($sec === null) $json(422, ['success' => false, 'message' => 'Wrong passphrase. The passwords in this file cannot be opened with it.', 'field' => 'passphrase']);
            if (!netmon_key_ready()) { $sec = []; $secNote = 'The encryption key is missing on this server, so passwords will NOT be imported (other details will).'; }
        } elseif ($hasSec) {
            $secNote = 'No passphrase given: the passwords in this file will not be imported.';
        }
        // Mga entry na narito na: hanapin ayon sa uri + target (o pangalan para sa group / push / manual)
        $key = static function (array $m): string {
            $t = (string) $m['mtype'];
            if (in_array($t, ['group', 'push', 'manual'], true)) return $t . '|' . mb_strtolower(trim((string) $m['name']));
            if (in_array($t, ['http', 'keyword', 'json', 'websocket'], true)) return $t . '|' . strtolower(trim((string) $m['url'])) . ($t === 'keyword' ? '|' . $m['keyword'] : '') . ($t === 'json' ? '|' . $m['json_path'] : '');
            if (in_array($t, ['service', 'docker'], true)) return $t . '|' . $m['svc_name'];
            return $t . '|' . strtolower((string) $m['host']) . '|' . (int) $m['port'] . ($t === 'dns' ? '|' . $m['dns_type'] : '');
        };
        $exist = [];
        $r = $conn->query('SELECT * FROM netmon_monitor_tb');
        while ($r && ($m = $r->fetch_assoc())) $exist[$key($m)] = $m;
        $tokens = [];
        $r = $conn->query("SELECT push_token FROM netmon_monitor_tb WHERE push_token <> ''");
        while ($r && ($x = $r->fetch_row())) $tokens[$x[0]] = true;

        // Group muna, para makuha ang bagong ID bago ang mga miyembro
        usort($list, static fn($a, $b) => (($b['mtype'] ?? '') === 'group') <=> (($a['mtype'] ?? '') === 'group'));
        $map = [];           // ref sa file -> monitor_id dito
        $rows = []; $cnt = ['new' => 0, 'update' => 0, 'skip' => 0, 'error' => 0];
        $nPw = 0; $nLogin = 0;
        $seen = [];
        foreach ($list as $rec) {
            $ref = (int) ($rec['ref'] ?? 0);
            $pref = (int) ($rec['parent_ref'] ?? 0);
            $in = $rec;
            if (is_array($in['tags'] ?? null)) $in['tags'] = implode(', ', $in['tags']);
            $in['parent_id'] = 0;
            [$d, $err] = netmon_clean_input($in);
            $show = ['name' => (string) ($rec['name'] ?? '(no name)'), 'type' => netmon_types()[$d['mtype']] ?? (string) ($rec['mtype'] ?? '?'), 'target' => $err ? '' : netmon_target($d + ['dns_type' => 'A'])];
            if ($err) { $cnt['error']++; $rows[] = $show + ['action' => 'error', 'why' => implode(' ', $err)]; continue; }
            $k = $key($d);
            if (isset($seen[$k])) { $cnt['skip']++; $rows[] = $show + ['action' => 'skip', 'why' => 'Same as another entry in this file']; continue; }
            $seen[$k] = true;
            $match = $exist[$k] ?? null;
            $action = $match ? ($dup === 'update' ? 'update' : ($dup === 'copy' ? 'new' : 'skip')) : 'new';
            $why = $match ? ($action === 'skip' ? 'Already here as “' . $match['name'] . '”' : ($action === 'update' ? 'Updates “' . $match['name'] . '”' : 'Added again (a copy)')) : '';
            // Group: dapat nasa file din (o na-import / narito na)
            if ($pref) {
                if (isset($map[$pref])) $d['parent_id'] = $map[$pref];
                elseif ($apply === false && in_array($pref, array_column($list, 'ref'), true)) $d['parent_id'] = null;   // preview: makikilala pagkagawa
                else { $d['parent_id'] = null; $why = trim($why . ' · its group is not in the file'); }
            }
            $cnt[$action]++;
            $rows[] = $show + ['action' => $action, 'why' => $why];
            if ($action === 'skip') { if ($ref) $map[$ref] = (int) $match['monitor_id']; continue; }
            if (!$apply) { if ($ref) $map[$ref] = -$ref; continue; }

            // ---- isulat ----
            $extra = ['active' => isset($rec['active']) ? ((int) $rec['active'] ? 1 : 0) : 1];
            $s = $sec[$ref] ?? $sec[(string) $ref] ?? [];
            if (isset($s['auth']) && $s['auth'] !== null && $s['auth'] !== '') { $extra['auth_pass_enc'] = netmon_encrypt((string) $s['auth']); $nPw++; }
            $id = 0;
            if ($action === 'update') {
                $id = (int) $match['monitor_id'];
                if ($d['mtype'] === 'push' && (string) $match['push_token'] === '') $extra['push_token'] = netmon_new_token();
            } elseif ($d['mtype'] === 'push') {
                $t = (string) ($rec['push_token'] ?? '');
                $extra['push_token'] = preg_match('/^[A-Za-z0-9]{16,40}$/', $t) && !isset($tokens[$t]) ? $t : netmon_new_token();
                $tokens[$extra['push_token']] = true;
            }
            $nid = netmon_write($conn, $d, $id, $me, $now, $extra);
            if (!$nid) { $cnt[$action]--; $cnt['error']++; $rows[count($rows) - 1]['action'] = 'error'; $rows[count($rows) - 1]['why'] = 'Could not save: ' . $conn->error; continue; }
            if ($ref) $map[$ref] = $nid;
            $exist[$k] = ['monitor_id' => $nid, 'name' => $d['name'], 'push_token' => $extra['push_token'] ?? ''] + $d;
            if ($action === 'update') { $conn->query('UPDATE netmon_state_tb SET fail_count = 0, down_count = 0 WHERE monitor_id = ' . $nid); $checkNow($nid); }
            // Login details: idagdag ang wala pa (pareho ang label + username = iisa)
            $have = [];
            $rs = $conn->query('SELECT secret_id, label, username, secret_enc FROM netmon_secret_tb WHERE monitor_id = ' . $nid);
            while ($rs && ($l = $rs->fetch_assoc())) $have[mb_strtolower($l['label'] . '|' . $l['username'])] = $l;
            foreach (array_slice((array) ($rec['logins'] ?? []), 0, 30) as $li => $l) {
                if (!is_array($l)) continue;
                $label = mb_substr(trim((string) ($l['label'] ?? '')), 0, 100);
                $user = mb_substr(trim((string) ($l['username'] ?? '')), 0, 200);
                $url = mb_substr(trim((string) ($l['url'] ?? '')), 0, 500);
                $note = mb_substr(trim((string) ($l['note'] ?? '')), 0, 500);
                if ($label === '' && $user === '') continue;
                $pw = $s['logins'][$li] ?? null;
                $enc = $pw !== null && $pw !== '' ? netmon_encrypt(mb_substr((string) $pw, 0, 500)) : null;
                $hk = mb_strtolower($label . '|' . $user);
                if (isset($have[$hk])) {
                    if ($enc !== null) { $st = $conn->prepare('UPDATE netmon_secret_tb SET secret_enc = ?, url = ?, note = ?, updated_at = ? WHERE secret_id = ?'); $sid = (int) $have[$hk]['secret_id']; $st->bind_param('ssssi', $enc, $url, $note, $now, $sid); $st->execute(); $st->close(); $nPw++; }
                    continue;
                }
                $st = $conn->prepare('INSERT INTO netmon_secret_tb (monitor_id, label, username, secret_enc, url, note, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                $st->bind_param('isssssis', $nid, $label, $user, $enc, $url, $note, $me, $now);
                if ($st->execute()) { $nLogin++; if ($enc !== null) $nPw++; }
                $st->close();
            }
        }
        if (!$apply) {
            $json(200, ['success' => true, 'preview' => true, 'rows' => $rows, 'counts' => $cnt, 'has_secrets' => $hasSec, 'secrets_ok' => $hasSec && $sec !== [] , 'note' => $secNote,
                        'from' => (string) ($file['from'] ?? ''), 'exported_at' => (string) ($file['exported_at'] ?? '')]);
        }
        $log('import', 'imported network monitors from a backup file (' . ($file['from'] ?? 'unknown') . '): ' . $cnt['new'] . ' added, ' . $cnt['update'] . ' updated, ' . $cnt['skip'] . ' skipped, ' . $cnt['error'] . ' with errors'
             . ($nLogin ? ", $nLogin login(s)" : '') . ($nPw ? ", $nPw password(s)" : ''), $cnt);
        $json(200, ['success' => true, 'rows' => $rows, 'counts' => $cnt, 'note' => $secNote,
                    'message' => $cnt['new'] . ' added, ' . $cnt['update'] . ' updated, ' . $cnt['skip'] . ' skipped' . ($cnt['error'] ? ', ' . $cnt['error'] . ' could not be imported' : '') . '.']);

    /* ================================================================ */
    case 'netmon_secret':
        $need('netmon.reveal');
        $sid = (int) ($_GET['sid'] ?? 0);
        $purpose = ($_GET['purpose'] ?? '') === 'copy' ? 'copy' : 'view';
        $st = $conn->prepare('SELECT s.secret_enc, s.label, s.username, m.name FROM netmon_secret_tb s JOIN netmon_monitor_tb m ON m.monitor_id = s.monitor_id WHERE s.secret_id = ?');
        $st->bind_param('i', $sid);
        $st->execute();
        $s = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$s) $json(404, ['success' => false, 'message' => 'This login no longer exists.']);
        if (!netmon_key_ready()) $json(409, ['success' => false, 'message' => 'The encryption key is missing on this server, so the password cannot be read.']);
        $pw = netmon_decrypt($s['secret_enc']);
        if ($pw === null) $json(409, ['success' => false, 'message' => 'This password cannot be read with the current key (it was saved with a different key).']);
        $log($purpose, ($purpose === 'copy' ? 'copied' : 'viewed') . ' the password of "' . ($s['label'] ?: $s['username']) . '" for network monitor "' . $s['name'] . '"', ['secret_id' => $sid]);
        $json(200, ['success' => true, 'b64' => base64_encode($pw)]);
}

$json(400, ['success' => false, 'message' => 'Unknown action.']);
