<?php
/*
 * ============================================================================
 *  NETWORK MONITOR - PUSH (walang login)
 * ============================================================================
 *  ANO ITO : Tinatawag ng branch / server / script para sabihing buhay pa ito
 *            (Uptime Kuma "Push" monitor). Kapag walang dumating sa loob ng
 *            interval ng entry, gagawing Down ng worker.
 *            Ang token sa URL ang nagsisilbing susi (makikita sa Details ng
 *            entry; puwedeng palitan doon).
 *
 *  GAMIT   : GET o POST  ITSM/netmon_push.php?t=<token>&status=up&msg=OK&ping=12
 *              status : up (default) | down
 *              msg    : maikling mensahe (opsyonal, hanggang 250 letra)
 *              ping   : ms (opsyonal)
 *            hal.  curl -fsS "https://<server>/Koppel-ITSM/ITSM/netmon_push.php?t=abc123&msg=OK"
 *
 *  DATA    : netmon_monitor_tb (push_token, mtype = 'push', active = 1)
 *            -> netmon_state_tb (push_at, push_status, push_msg, push_ping, check_req)
 *
 *  OUTPUT  : JSON {"ok":true} o {"ok":false,"msg":"..."} (404 kapag mali ang token)
 * ============================================================================
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex');

$out = static function (int $code, array $j): void {
    http_response_code($code);
    echo json_encode($j);
    exit;
};
$in = static fn(string $k) => isset($_POST[$k]) ? (string) $_POST[$k] : (isset($_GET[$k]) ? (string) $_GET[$k] : '');

$token = $in('t') !== '' ? $in('t') : $in('token');
if (!preg_match('/^[A-Za-z0-9]{16,40}$/', $token)) $out(404, ['ok' => false, 'msg' => 'Unknown push token']);

$st = strtolower(trim($in('status')));
$status = in_array($st, ['down', '0', 'false', 'fail', 'error'], true) ? 0 : 1;
$msg = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $in('msg'))), 0, 250);
$ping = $in('ping');
$ping = is_numeric($ping) && (float) $ping >= 0 && (float) $ping < 3600000 ? round((float) $ping, 2) : null;

require __DIR__ . '/includes/db.php';
mysqli_report(MYSQLI_REPORT_OFF);

$q = $conn->prepare("SELECT monitor_id FROM netmon_monitor_tb WHERE push_token = ? AND mtype = 'push' AND active = 1 LIMIT 1");
if (!$q) $out(404, ['ok' => false, 'msg' => 'Unknown push token']);   // wala pang Network Monitor tables
$q->bind_param('s', $token);
$q->execute();
$row = $q->get_result()->fetch_assoc();
$q->close();
if (!$row) $out(404, ['ok' => false, 'msg' => 'Unknown push token']);
$id = (int) $row['monitor_id'];

// check_req = NOW(): susuriin agad ng worker (hindi na hihintayin ang interval)
$u = $conn->prepare('INSERT INTO netmon_state_tb (monitor_id, push_at, push_status, push_msg, push_ping, check_req) VALUES (?, NOW(), ?, ?, ?, NOW())
                     ON DUPLICATE KEY UPDATE push_at = NOW(), push_status = VALUES(push_status), push_msg = VALUES(push_msg), push_ping = VALUES(push_ping), check_req = NOW()');
$ok = $u && $u->bind_param('iisd', $id, $status, $msg, $ping) && $u->execute();
if ($u) $u->close();
$out($ok ? 200 : 500, $ok ? ['ok' => true] : ['ok' => false, 'msg' => 'Could not save']);
