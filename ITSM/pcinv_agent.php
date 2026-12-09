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
if (!preg_match('/^[A-Za-z0-9]{16,64}$/', $token)) $out(401, ['ok' => false, 'msg' => 'Bad token']);

require __DIR__ . '/includes/db.php';
mysqli_report(MYSQLI_REPORT_OFF);
require_once __DIR__ . '/shared/helpers/pcinv.php';

if (!pcinv_enabled($conn)) $out(403, ['ok' => false, 'msg' => 'PC Inventory is off']);

$good = pcinv_token($conn);
if ($good === '' || !hash_equals($good, $token)) $out(401, ['ok' => false, 'msg' => 'Bad token']);

unset($data['token']);

// Ping: patunay lang na tama ang token at naka-ON ang module (walang ini-save).
// Ginagamit ng Koppel PC Monitor para i-match ang mga token sa tamang server.
if (!empty($data['ping'])) $out(200, ['ok' => true, 'ping' => true]);

$id = pcinv_upsert_agent($conn, $data);
if (!$id) $out(422, ['ok' => false, 'msg' => 'Need at least a MAC or hostname']);
$cmd = pcinv_agent_commands($conn, $id, $data);
$out(200, $cmd ? ['ok' => true, 'id' => $id, 'cmd' => $cmd] : ['ok' => true, 'id' => $id]);
