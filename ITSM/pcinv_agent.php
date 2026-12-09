<?php
/*
 * ============================================================================
 *  PC INVENTORY - AGENT REPORT (walang login)
 * ============================================================================
 *  ANO ITO : Tinatawag ng agent (Koppel PC Monitor) sa bawat PC para iulat
 *            ang hostname, naka-login na user, IP, MAC, OS at specs. Ang
 *            enrollment token (Settings > PC Inventory) ang susi.
 *
 *  GAMIT   : POST ITSM/pcinv_agent.php   (Content-Type: application/json)
 *              header:  X-ITSM-Token: <token>     (o field na "token" sa JSON)
 *              body:    { hostname, mac, ip, os, user, domain, cpu, ram, disk,
 *                         serial, model, manufacturer, dtype, agent_ver,
 *                         cpu_pct, ram_total_mb, ram_used_mb, disks:[{drive,label,fs,size,free,avail,media,bus,model}],
 *                         internet, internet_ms, rename_result:{to,ok,msg} }
 *              ping:    { "ping": true }  = subukan lang ang token (walang save)
 *              enroll:  { "enroll": true, ...ulat }  (walang token) -> { key, state: approved|pending } (1.3.19)
 *                       pagkatapos: header X-ITSM-Device-Key: <key> sa halip na token
 *              poll:    { "poll": true, ask_mac, ask_host }  = may remote request ba? (1.3.13)
 *              answer:  { "answer": key, result: allow|deny|timeout|failed, msg, ask_mac, ask_host }
 *              (ulat -> may "can_ask": 1 sa sagot = puwedeng mag-poll ang agent dito)
 *
 *  DATA    : shared/helpers/pcinv.php -> pcinv_upsert_agent()
 *  OUTPUT  : JSON {"ok":true,"id":<pc_id>[,"cmd":{"rename":"NEWNAME"}]} / {"ok":true,"ping":true} o {"ok":false,"msg":"..."}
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
if ($_SERVER['REQUEST_METHOD'] !== 'POST') $out(405, ['ok' => false, 'msg' => 'POST only']);

$raw  = file_get_contents('php://input');
$data = json_decode((string) $raw, true);
if (!is_array($data)) $data = $_POST;

$token = (string) ($_SERVER['HTTP_X_ITSM_TOKEN'] ?? ($data['token'] ?? ''));
$dkey  = strtolower((string) ($_SERVER['HTTP_X_ITSM_DEVICE_KEY'] ?? ''));
$enroll = !empty($data['enroll']);
if ($dkey === '' && !$enroll && !preg_match('/^[A-Za-z0-9]{16,64}$/', $token)) $out(401, ['ok' => false, 'msg' => 'Bad token']);

require __DIR__ . '/includes/db.php';
mysqli_report(MYSQLI_REPORT_OFF);
require_once __DIR__ . '/shared/helpers/pcinv.php';

if (!pcinv_enabled($conn)) $out(403, ['ok' => false, 'msg' => 'PC Inventory is off']);

// 1.3.19: tatlong paraan ng pagkilala
//   a) X-ITSM-Device-Key = sariling key ng PC (galing sa auto-enroll)
//   b) { enroll: true, ...ulat } = walang token/key pa -> magparehistro, ibabalik ang key
//   c) X-ITSM-Token = lumang paraan (iisang token ng lahat)
$keyPc = 0;
if ($dkey !== '') {
    $dev = pcinv_key_device($conn, $dkey);
    if (!$dev) $out(401, ['ok' => false, 'msg' => 'Unknown device key', 'rekey' => true]);
    if ($dev['enroll_state'] === 'pending') $out(200, ['ok' => false, 'pending' => true, 'msg' => 'Waiting for approval in Koppel ITSM (PC Inventory)']);
    $keyPc = (int) $dev['pc_id'];
} elseif ($enroll) {
    unset($data['enroll'], $data['token']);
    $r = pcinv_enroll($conn, $data, (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if (!$r['ok']) $out($r['code'], ['ok' => false, 'msg' => $r['msg']]);
    $out(200, ['ok' => true, 'enrolled' => true, 'key' => $r['key'], 'state' => $r['state'], 'id' => $r['id']]
        + ($r['state'] === 'pending' ? ['msg' => 'Waiting for approval in Koppel ITSM (PC Inventory)'] : []));
} else {
    $good = pcinv_token($conn);
    if ($good === '' || !hash_equals($good, $token)) $out(401, ['ok' => false, 'msg' => 'Bad token']);
}

unset($data['token']);

// Ping: patunay lang na tama ang token / key at naka-ON ang module (walang ini-save).
if (!empty($data['ping'])) $out(200, ['ok' => true, 'ping' => true, 'can_enroll' => 1]);

// 1.3.12: remote na paalam kay user (poll kada ilang segundo / sagot ni user sa Koppel pop-up)
if (!empty($data['poll']) || !empty($data['answer'])) $out(200, ['ok' => true] + pcinv_ask_agent($conn, $data, $keyPc));
if (array_key_exists('ask_mac', $data) || array_key_exists('ask_host', $data)) $out(422, ['ok' => false, 'msg' => 'Not a report']);

$id = pcinv_upsert_agent($conn, $data, $keyPc);
if (!$id) $out(422, ['ok' => false, 'msg' => 'Need at least a MAC or hostname']);
$cmd = pcinv_agent_commands($conn, $id, $data);
// 1.3.18: may mas bagong Koppel PC Monitor dito -> sabihan ang agent na mag-update na (hindi na hihintayin ang 6 na oras)
$mf = @json_decode((string) @file_get_contents(dirname(__DIR__) . '/agent/manifest.json'), true);
$have = (string) ($data['agent_ver'] ?? '');
if (is_array($mf) && preg_match('/^\d+\.\d+\.\d+$/', (string) ($mf['version'] ?? '')) && preg_match('/^\d+\.\d+\.\d+/', $have)
    && version_compare($have, (string) $mf['version'], '<')) $cmd['update'] = (string) $mf['version'];
// can_ask: kaya ng server na ito ang remote na paalam (Koppel pop-up) -> saka lang magpo-poll ang agent
$out(200, ['ok' => true, 'id' => $id, 'can_ask' => 1] + ($cmd ? ['cmd' => $cmd] : []));
