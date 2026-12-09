<?php
/*
 * ============================================================================
 *  PC INVENTORY - AJAX
 * ============================================================================
 *  ANO ITO : Data ng PC Inventory page.
 *              pcinv_list   GET                      -> lahat ng device + buod
 *              pcinv_get    GET  id                   -> detalye + credentials (walang password)
 *              pcinv_scan   POST                      -> Scan now (ARP + nmap kung meron)
 *              pcinv_save   POST id, fields...        -> edit (dtype, hostname, notes, rdp_port...)
 *              pcinv_delete POST id                   -> burahin
 *              pcinv_link   POST id, item_id          -> ikabit / tanggalin sa Asset
 *              pcinv_rename POST id, name             -> palitan ang Windows computer name (ang agent ang gagawa; '' = kanselahin)
 *              pcinv_rdp    GET  id                   -> download ng .rdp (naka-log) ; POST -> JSON lang (log)
 *                           mode=link id          -> koppel-rdp:// link, o {ask, req} kapag kailangang mag-Allow si user (1.3.12)
 *                           mode=status req       -> sending|waiting|denied|expired|failed|cancelled, o url pagka-Allow
 *                           mode=cancel req       -> itigil ang paghihintay
 *              pcinv_cred   POST op(list|save|delete|reveal), ...  -> credential vault (encrypted)
 *              pcinv_enroll POST id, op=approve       -> tanggapin ang PC na "Pending approval" (1.3.19)
 *  GAMIT   : admin/index.php $ajax_endpoints ; assets/js/pcinv.js
 *  DATA    : pcinv_* tables (shared/helpers/pcinv.php), items / laptop_pc_specs
 *  OUTPUT  : JSON { success, ... }  (maliban sa pcinv_rdp GET: .rdp file)
 * ============================================================================
 */
if (!isset($conn)) include __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../shared/helpers/pcinv.php';
require_once __DIR__ . '/../../shared/helpers/permissions.php';
mysqli_report(MYSQLI_REPORT_OFF);
pcinv_schema($conn);

$me  = (int) ($_SESSION['user_id'] ?? 0);
$act = $_GET['ajax'] ?? '';
$in  = json_decode(file_get_contents('php://input'), true) ?: $_POST;

$json = static function (int $code, array $d): void {
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
};
$need = static function (string $key) use ($conn, $json) {
    if (!perm_allowed($conn, $key, (($_SESSION['user_type'] ?? '') === 'admin'))) $json(403, ['success' => false, 'message' => perm_denied_message($key)]);
};
$h = static fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');

/* ---------------------------------------------------------------- LIST */
if ($act === 'pcinv_list') {
    $need('apcinv.view');
    pcinv_mark_offline($conn);
    $res = $conn->query("SELECT d.*, i.name AS item_name
        FROM pcinv_device_tb d
        LEFT JOIN item_tb i ON i.item_id = d.item_id
        ORDER BY d.online DESC, d.hostname = '' , d.hostname, d.ip");
    $rows = [];
    $on = 0;
    while ($r = $res->fetch_assoc()) {
        if ((int) $r['online'] === 1) $on++;
        $disks = json_decode((string) ($r['disks_json'] ?? ''), true) ?: [];
        $worst = null;
        $usb = 0;
        foreach ($disks as $k) {
            if (!empty($k['removable'])) { $usb++; continue; }          // flash drive: hindi kasama sa "fullest drive"
            if (($k['size'] ?? 0) > 0) { $p = (int) round(100 * (1 - $k['free'] / $k['size'])); $worst = max($worst ?? 0, $p); }
        }
        $live = (int) $r['online'] === 1;
        $rows[] = [
            'id' => (int) $r['pc_id'], 'hostname' => $r['hostname'], 'display_name' => $r['display_name'] ?? '',
            // Offline: walang live na CPU / RAM / GPU / Internet / USB (luma na ang huling ulat)
            'cpu_pct' => $r['cpu_pct'] === null || !$live ? null : (int) $r['cpu_pct'],
            'ram_pct' => $live && ($r['ram_total_mb'] ?? 0) > 0 ? (int) round(100 * $r['ram_used_mb'] / $r['ram_total_mb']) : null,
            'disk_pct' => $worst, 'internet' => $r['internet'] === null || !$live ? null : (int) $r['internet'],
            'gpu_pct' => $live && isset($r['gpu_pct']) ? (int) $r['gpu_pct'] : null, 'usb' => $live ? $usb : 0,
            'rename_state' => $r['rename_state'] ?? '', 'ip' => $r['ip'], 'mac' => $r['mac'],
            'vendor' => $r['vendor'], 'dtype' => $r['dtype'], 'os' => $r['os'], 'user' => $r['logged_user'],
            'domain' => $r['domain'], 'online' => (int) $r['online'], 'source' => $r['source'],
            'item_id' => (int) $r['item_id'], 'item_name' => $r['item_name'],
            'last_seen' => $r['last_seen'] ? date('M d, Y h:i A', strtotime($r['last_seen'])) : '',
            'last_report' => $r['last_report'] ? date('M d, Y h:i A', strtotime($r['last_report'])) : '',
            'rdp_port' => (int) $r['rdp_port'], 'rdp_enabled' => (int) $r['rdp_enabled'],
            'enroll_state' => $r['enroll_state'] ?? '', 'enroll_ip' => $r['enroll_ip'] ?? '',
        ];
    }
    $json(200, ['success' => true, 'rows' => $rows, 'summary' => ['total' => count($rows), 'online' => $on, 'offline' => count($rows) - $on],
        'can_scan' => perm_allowed($conn, 'apcinv.scan', true), 'can_edit' => perm_allowed($conn, 'apcinv.edit', true),
        'can_rdp' => perm_allowed($conn, 'apcinv.rdp', true), 'can_creds' => perm_allowed($conn, 'apcinv.creds', true),
        'enabled' => pcinv_enabled($conn)]);
}

/* ---------------------------------------------------------------- ENROLL (1.3.19)
 *  pcinv_enroll POST id, op = approve -> tanggapin ang PC na nagparehistro mula sa labas ng office network
 */
if ($act === 'pcinv_enroll') {
    $need('apcinv.edit');
    $id = (int) ($in['id'] ?? 0);
    if (($in['op'] ?? '') !== 'approve') $json(400, ['success' => false, 'message' => 'Unknown action.']);
    $st = $conn->prepare("UPDATE pcinv_device_tb SET enroll_state = 'approved' WHERE pc_id = ? AND enroll_state = 'pending'");
    $st->bind_param('i', $id); $st->execute(); $n = $st->affected_rows; $st->close();
    if (function_exists('log_activity') && $n) @log_activity('approve', 'pcinv', 'Approved PC (Koppel PC Monitor)', ['pc_id' => $id]);
    $json(200, ['success' => true, 'message' => $n ? 'PC approved. It will report in within a minute.' : 'Nothing to approve.']);
}

/* ---------------------------------------------------------------- GET (details) */
if ($act === 'pcinv_get') {
    $need('apcinv.view');
    pcinv_mark_offline($conn);
    $id = (int) ($_GET['id'] ?? 0);
    $st = $conn->prepare("SELECT d.*, i.name AS item_name FROM pcinv_device_tb d LEFT JOIN item_tb i ON i.item_id = d.item_id WHERE d.pc_id = ? LIMIT 1");
    $st->bind_param('i', $id); $st->execute();
    $d = $st->get_result()->fetch_assoc(); $st->close();
    if (!$d) $json(404, ['success' => false, 'message' => 'Device not found.']);
    // Credentials (walang password; may_reveal lang kung may perm)
    $creds = [];
    $cs = $conn->prepare("SELECT cred_id, label, username, note, use_remote, (secret_enc IS NOT NULL AND secret_enc <> '') AS has_secret FROM pcinv_cred_tb WHERE pc_id = ? ORDER BY cred_id");
    $cs->bind_param('i', $id); $cs->execute();
    foreach ($cs->get_result()->fetch_all(MYSQLI_ASSOC) as $c) {
        $creds[] = ['id' => (int) $c['cred_id'], 'label' => $c['label'], 'username' => $c['username'], 'note' => $c['note'],
                    'use_remote' => (int) $c['use_remote'], 'has_secret' => (int) $c['has_secret']];
    }
    if (!(int) $d['online']) $d['session_id'] = null;   // patay / walang network: walang session na masasalihan
    $d['remote_user'] = pcinv_remote_user($conn, $id, (string) $d['hostname'], $me, $rsrc);
    $d['remote_src'] = $rsrc;                                            // vault | ad | domain | local
    $d['local_admins'] = json_decode((string) ($d['local_admins_json'] ?? ''), true) ?: [];
    $d['domain_admins'] = json_decode((string) ($d['domain_admins_json'] ?? ''), true) ?: [];
    unset($d['local_admins_json'], $d['domain_admins_json']);
    $cs->close();
    // USB / flash drive history (huling 15)
    $usb = [];
    if ($conn->query("SHOW TABLES LIKE 'pcinv_usb_tb'")->num_rows) {
        $us = $conn->prepare("SELECT drive, label, model, size, user, seen_at FROM pcinv_usb_tb WHERE pc_id = ? ORDER BY usb_id DESC LIMIT 15");
        $us->bind_param('i', $id); $us->execute();
        foreach ($us->get_result()->fetch_all(MYSQLI_ASSOC) as $u)
            $usb[] = ['drive' => $u['drive'], 'label' => $u['label'], 'model' => $u['model'], 'size' => (float) $u['size'], 'user' => $u['user'],
                      'seen' => date('M d, Y h:i A', strtotime($u['seen_at']))];
        $us->close();
    }
    $json(200, ['success' => true, 'device' => $d, 'creds' => $creds, 'usb' => $usb,
        'can_edit' => perm_allowed($conn, 'apcinv.edit', true), 'can_rdp' => perm_allowed($conn, 'apcinv.rdp', true),
        'can_creds' => perm_allowed($conn, 'apcinv.creds', true)]);
}

/* ---------------------------------------------------------------- SCAN NOW */
if ($act === 'pcinv_scan') {
    $need('apcinv.scan');
    if (!pcinv_enabled($conn)) $json(400, ['success' => false, 'message' => 'Turn on PC Inventory in Settings first.']);
    $rows = pcinv_arp_scan();
    // nmap (kung meron) sa mga range
    $nmap = trim((string) @shell_exec('command -v nmap 2>/dev/null'));
    if ($nmap !== '') {
        foreach (pcinv_scan_ranges($conn) as $range) {
            if (!preg_match('~^\d{1,3}(\.\d{1,3}){3}(/\d{1,2}|-\d{1,3})?$~', $range)) continue;
            $out = (string) @shell_exec(escapeshellarg($nmap) . ' -sn -n --max-retries 1 ' . escapeshellarg($range) . ' 2>/dev/null');
            $ip = '';
            foreach (preg_split('/\r?\n/', $out) as $line) {
                if (preg_match('/report for .*?(\d{1,3}(?:\.\d{1,3}){3})/', $line, $m)) { $ip = $m[1]; $rows[] = ['ip' => $ip, 'mac' => '', 'hostname' => pcinv_rdns($ip)]; }
                elseif (preg_match('/MAC Address:\s*((?:[0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2})\s*(?:\(([^)]*)\))?/', $line, $m) && $ip !== '') $rows[] = ['ip' => $ip, 'mac' => $m[1], 'vendor' => trim($m[2] ?? '')];
            }
        }
    }
    $n = pcinv_upsert_scan($conn, $rows);
    pcinv_mark_offline($conn);
    $json(200, ['success' => true, 'message' => "Scan done. $n device(s) seen" . ($nmap === '' ? ' (ARP only; install nmap for active scan).' : '.'), 'found' => $n]);
}

/* ---------------------------------------------------------------- SAVE (edit) */
if ($act === 'pcinv_save') {
    $need('apcinv.edit');
    $id = (int) ($in['id'] ?? 0);
    if (!$id) $json(400, ['success' => false, 'message' => 'Missing device.']);
    $dtype = in_array($in['dtype'] ?? '', ['pc', 'laptop', 'printer', 'phone', 'server', 'other'], true) ? $in['dtype'] : 'pc';
    $host  = mb_substr(trim((string) ($in['hostname'] ?? '')), 0, 255);
    $disp  = mb_substr(trim((string) ($in['display_name'] ?? '')), 0, 150);
    $notes = mb_substr(trim((string) ($in['notes'] ?? '')), 0, 500);
    $port  = (int) ($in['rdp_port'] ?? 3389); if ($port < 1 || $port > 65535) $port = 3389;
    $rdpEn = !empty($in['rdp_enabled']) ? 1 : 0;
    // Hostname: ang agent ang may-ari (pinapalitan sa bawat ulat); para lang ito sa device na walang agent
    $st = $conn->prepare("UPDATE pcinv_device_tb SET dtype = ?, display_name = ?, hostname = IF(source = 'agent', hostname, ?), notes = ?, rdp_port = ?, rdp_enabled = ? WHERE pc_id = ?");
    $st->bind_param('ssssiii', $dtype, $disp, $host, $notes, $port, $rdpEn, $id);
    $st->execute(); $st->close();
    $json(200, ['success' => true, 'message' => 'Device updated.']);
}

/* ---------------------------------------------------------------- RENAME (Windows computer name) */
if ($act === 'pcinv_rename') {
    $need('apcinv.edit');
    $id   = (int) ($in['id'] ?? 0);
    $name = strtoupper(trim((string) ($in['name'] ?? '')));
    $st = $conn->prepare("SELECT source, hostname FROM pcinv_device_tb WHERE pc_id = ? LIMIT 1");
    $st->bind_param('i', $id); $st->execute();
    $d = $st->get_result()->fetch_assoc(); $st->close();
    if (!$d) $json(404, ['success' => false, 'message' => 'Device not found.']);
    if ($name === '') {
        $st = $conn->prepare("UPDATE pcinv_device_tb SET rename_to = '', rename_state = '', rename_msg = '', rename_at = NULL WHERE pc_id = ?");
        $st->bind_param('i', $id); $st->execute(); $st->close();
        $json(200, ['success' => true, 'message' => 'Rename cancelled.']);
    }
    if ($d['source'] !== 'agent') $json(400, ['success' => false, 'message' => 'Only PCs with Koppel PC Monitor installed can be renamed from here.']);
    if (!pcinv_valid_pcname($name)) $json(400, ['success' => false, 'message' => 'Use 1-15 letters, numbers or hyphens (not only numbers, no hyphen at the start or end).']);
    if (strcasecmp($name, (string) $d['hostname']) === 0) $json(400, ['success' => false, 'message' => 'That is already the computer name.']);
    $st = $conn->prepare("UPDATE pcinv_device_tb SET rename_to = ?, rename_state = 'pending', rename_msg = 'Waiting for the PC to report', rename_at = NOW() WHERE pc_id = ?");
    $st->bind_param('si', $name, $id); $st->execute(); $st->close();
    if (function_exists('log_activity')) @log_activity('update', 'pcinv_device', "Requested rename of {$d['hostname']} to $name", ['pc_id' => $id]);
    $json(200, ['success' => true, 'message' => "Rename to $name requested. The PC applies it on its next report (within a few minutes); a restart finishes it."]);
}

/* ---------------------------------------------------------------- DELETE */
if ($act === 'pcinv_delete') {
    $need('apcinv.edit');
    $id = (int) ($in['id'] ?? 0);
    $conn->query("DELETE FROM pcinv_cred_tb WHERE pc_id = $id");
    $conn->query("DELETE FROM pcinv_device_tb WHERE pc_id = $id");
    $json(200, ['success' => true, 'message' => 'Device removed.']);
}

/* ---------------------------------------------------------------- LINK ASSET */
if ($act === 'pcinv_link') {
    $need('apcinv.edit');
    // GET q=... : hanapin ang asset (para sa "Linked asset" na search)
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        $q = trim((string) ($_GET['q'] ?? ''));
        if (mb_strlen($q) < 1) $json(200, ['success' => true, 'rows' => []]);
        $like = '%' . $conn->real_escape_string($q) . '%';
        $st = $conn->prepare("SELECT item_id, name, serial_number FROM item_tb WHERE name LIKE ? OR serial_number LIKE ? ORDER BY name LIMIT 15");
        $st->bind_param('ss', $like, $like); $st->execute();
        $rows = [];
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) $rows[] = ['item_id' => (int) $r['item_id'], 'name' => $r['name'], 'serial' => $r['serial_number']];
        $st->close();
        $json(200, ['success' => true, 'rows' => $rows]);
    }
    $id   = (int) ($in['id'] ?? 0);
    $item = (int) ($in['item_id'] ?? 0) ?: null;
    $st = $conn->prepare("UPDATE pcinv_device_tb SET item_id = ? WHERE pc_id = ?");
    $st->bind_param('ii', $item, $id);
    $st->execute(); $st->close();
    $json(200, ['success' => true, 'message' => $item ? 'Linked to asset.' : 'Asset link removed.']);
}

/* ---------------------------------------------------------------- RDP
 *  pcinv_rdp&mode=link -> JSON { url: koppel-rdp://... } (Koppel PC Monitor 1.3.5+ sa PC ng IT;
 *                         shadow kapag may naka-login na user - hindi siya nalo-logout)
 *  pcinv_rdp -> .rdp file (pamalit; bagong session - nalo-logout ang user). Username = local admin ng PC na ire-remote
 *  (HOSTNAME\admin; "Use for remote" sa Passwords kung meron, kung wala ang iniulat
 *  ng Koppel PC Monitor). Password lang ang tina-type ng IT - hindi isinasama sa file.
 */
/** Mga naka-enable na local admin ng PC (mula sa agent) - pagpipilian kapag higit sa isa. */
function pcinv_local_admin_choices(string $json): array
{
    $out = [];
    foreach ((json_decode($json, true) ?: []) as $a) {
        $n = trim((string) ($a['name'] ?? ''));
        if ($n === '' || empty($a['enabled'])) continue;
        $out[] = ['name' => $n, 'signed_in' => !empty($a['signed_in']), 'builtin' => !empty($a['builtin'])];
    }
    return $out;
}
function pcinv_remote_user(mysqli $conn, int $pc, string $host, int $me = 0, ?string &$src = null, string $pick = ''): string
{
    $src = '';
    // 1) Vault: credential na naka-tsek ang "Use for remote" (manual na pinili ng IT)
    $st = $conn->prepare("SELECT username FROM pcinv_cred_tb WHERE pc_id = ? AND use_remote = 1 AND username <> '' ORDER BY cred_id LIMIT 1");
    $st->bind_param('i', $pc); $st->execute();
    $u = trim((string) ($st->get_result()->fetch_row()[0] ?? '')); $st->close();
    if ($u !== '') $src = 'vault';
    // 2) PC na naka-AD -> domain admin ang hihingin (KOPPEL\ ; ang PC ng IT ang nakakaalala ng huling username)
    if ($u === '') {
        $st = $conn->prepare("SELECT domain FROM pcinv_device_tb WHERE pc_id = ? LIMIT 1");
        $st->bind_param('i', $pc); $st->execute();
        $dom = pcinv_ad_domain((string) ($st->get_result()->fetch_row()[0] ?? '')); $st->close();
        if ($dom !== '') { $src = 'domain'; return strtoupper(explode('.', $dom)[0]) . '\\'; }
    }
    // 3) Workgroup: local admin na iniulat ng Koppel PC Monitor ng MISMONG PC (1.3.4+)
    if ($u === '') {
        $has = $conn->query("SHOW COLUMNS FROM pcinv_device_tb LIKE 'local_admin'");
        if ($has && $has->num_rows) {
            $st = $conn->prepare("SELECT local_admin, local_admins_json FROM pcinv_device_tb WHERE pc_id = ? LIMIT 1");
            $st->bind_param('i', $pc); $st->execute();
            $row = $st->get_result()->fetch_row() ?: ['', '']; $st->close();
            $u = trim((string) ($row[0] ?? ''));
            // Maraming admin sa PC -> ang IT ang pipili (cards sa page); dapat nasa listahan at naka-enable
            if ($pick !== '') {
                foreach (pcinv_local_admin_choices((string) ($row[1] ?? '')) as $a)
                    if (strcasecmp($a['name'], $pick) === 0) { $u = $a['name']; break; }
            }
            if ($u !== '') $src = 'local';
        }
    }
    if ($u === '') return '';
    // Local account -> HOSTNAME\user ng PC na ire-remote (hindi ng PC ng IT)
    if (strpos($u, '\\') === false && strpos($u, '@') === false && $host !== '') $u = $host . '\\' . $u;
    return $u;
}
/** Para sa .rdp: tanggalin ang mga character na hindi dapat nasa username. */
function pcinv_cmd_safe(string $s): string
{
    return preg_replace('/[^\p{L}\p{N}_.@\\\\ -]/u', '', $s);
}

if ($act === 'pcinv_rdp') {
    $need('apcinv.rdp');
    $mode = (string) ($_GET['mode'] ?? '');
    $id = (int) ($_GET['id'] ?? ($in['id'] ?? 0));
    // 1.3.12: mode=status / mode=cancel -> request na ginawa ng IT na ito (Koppel pop-up sa PC ni user)
    $ask = null;
    if ($mode === 'status' || $mode === 'cancel') {
        $ask = pcinv_ask_get($conn, (string) ($_GET['req'] ?? ($in['req'] ?? '')));
        if (!$ask || (int) $ask['user_id'] !== $me) $json(404, ['success' => false, 'message' => 'Request not found.']);
        if ($mode === 'cancel') {
            $st = $conn->prepare("UPDATE pcinv_remote_req_tb SET status = 'cancelled', answered_at = NOW() WHERE req_id = ? AND status IN ('pending','shown')");
            $rid = (int) $ask['req_id']; $st->bind_param('i', $rid); $st->execute(); $st->close();
            $json(200, ['success' => true]);
        }
        $id = (int) $ask['pc_id'];
        $wait = ['pending' => 'sending', 'shown' => 'waiting'];
        if (isset($wait[$ask['status']]))
            $json(200, ['success' => true, 'state' => $wait[$ask['status']], 'left' => max(0, PCINV_ASK_SECS + 20 - (int) $ask['age'])]);
        $why = ['denied' => 'The user declined the remote request.', 'expired' => 'The user did not answer in time.',
                'cancelled' => 'The request was cancelled.', 'failed' => 'The PC could not show the request' . ($ask['msg'] !== '' ? ': ' . $ask['msg'] : '.')];
        if ($ask['status'] !== 'allowed') $json(200, ['success' => true, 'state' => $ask['status'], 'message' => $why[$ask['status']] ?? 'Not allowed.']);
        // allowed -> isang beses lang gagamitin ang request
        $st = $conn->prepare("UPDATE pcinv_remote_req_tb SET status = 'used' WHERE req_id = ? AND status = 'allowed'");
        $rid = (int) $ask['req_id']; $st->bind_param('i', $rid); $st->execute(); $used = $st->affected_rows; $st->close();
        if (!$used) $json(200, ['success' => true, 'state' => 'used', 'message' => 'This request was already used. Click Connect again.']);
        $mode = 'link';
    }
    pcinv_mark_offline($conn);
    $st = $conn->prepare("SELECT ip, hostname, rdp_port, rdp_enabled, session_id, logged_user, online, agent_ver, domain FROM pcinv_device_tb WHERE pc_id = ? LIMIT 1");
    $st->bind_param('i', $id); $st->execute();
    $d = $st->get_result()->fetch_assoc(); $st->close();
    if (!$d) $json(404, ['success' => false, 'message' => 'Device not found.']);
    if (!(int) $d['rdp_enabled']) $json(400, ['success' => false, 'message' => 'RDP is turned off for this device.']);
    if (!(int) $d['online']) $json(400, ['success' => false, 'message' => 'This PC is offline (turned off or not connected to the network).']);
    if (trim((string) $d['ip']) === '') $json(400, ['success' => false, 'message' => 'This device has no IP address yet.']);
    $ip = $d['ip']; $port = (int) $d['rdp_port'] ?: 3389;
    // Log (sino, kailan, saan) - kapag ibinigay na ang link / file
    $logIt = static function () use ($conn, $id, $me, $ip): void {
        $lg = $conn->prepare("INSERT INTO pcinv_rdp_log_tb (pc_id, user_id, target_ip, created_at) VALUES (?, ?, ?, NOW())");
        $lg->bind_param('iis', $id, $me, $ip); $lg->execute(); $lg->close();
    };

    // Napiling admin (kapag maraming local admin ang PC)
    $pick = trim((string) ($_GET['admin'] ?? ($in['admin'] ?? '')));
    $ruser = pcinv_remote_user($conn, $id, (string) $d['hostname'], $me, $rsrc, $pick);
    $safe = static fn($s) => pcinv_cmd_safe((string) $s);
    $fbase = preg_replace('/[^A-Za-z0-9_.-]/', '', ($d['hostname'] ?: $ip));

    // mode=link (v1.3.5): koppel-rdp:// link para sa Koppel PC Monitor sa PC ng IT.
    // May naka-login na user -> shadow (hindi siya nalo-logout, mag-Allow muna siya).
    if ($mode === 'link') {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) $json(400, ['success' => false, 'message' => 'This device has no valid IP address.']);
        $sess = (int) ($d['session_id'] ?? 0);
        // Parang AnyDesk: kapag may naka-login, sasali lang sa screen niya - HINDI aagawin ang session
        if ($sess <= 0 && trim((string) $d['logged_user']) !== '')
            $json(400, ['success' => false, 'message' => 'Someone is signed in on this PC, but its Koppel PC Monitor is too old to share the screen. It updates by itself - try again later (needs 1.3.3+).']);
        // 1.3.12: Koppel pop-up muna sa PC ni user (pangalan ng IT + Allow/Deny); link pagka-Allow lang
        if ($sess > 0 && !$ask && pcinv_ask_supported((string) $d['agent_ver'])) {
            $key = pcinv_ask_create($conn, $id, $me);
            $json(200, ['success' => true, 'ask' => true, 'req' => $key, 'secs' => PCINV_ASK_SECS, 'signed_in' => (string) $d['logged_user']]);
        }
        $q = ['ip' => $ip, 'port' => $port, 'name' => preg_replace('/[^\p{L}\p{N}_.\- ]/u', '', (string) ($d['hostname'] ?: '')),
              'user' => $safe($ruser)];
        // 1.3.20: maraming naka-enable na local admin -> cards sa Connect dialog ng Koppel PC Monitor (IT ang pipili)
        if ($rsrc === 'local') {
            $st = $conn->prepare("SELECT local_admins_json FROM pcinv_device_tb WHERE pc_id = ? LIMIT 1");
            $st->bind_param('i', $id); $st->execute();
            $choices = pcinv_local_admin_choices((string) ($st->get_result()->fetch_row()[0] ?? '')); $st->close();
            if (count($choices) > 1) $q['admins'] = implode(',', array_map(static fn($a) => $safe($a['name']), array_slice($choices, 0, 8)));
        }
        if ($sess > 0) {
            $q['session'] = $sess;
            $who = trim((string) ($d['logged_user'] ?? ''));
            $dom = pcinv_ad_domain((string) ($d['domain'] ?? ''));
            if ($who !== '' && $dom !== '' && strpos($who, '\\') === false) $who = strtoupper(explode('.', $dom)[0]) . '\\' . $who;   // hal. KOPPEL\lcvillarin
            $q['signed_in'] = $safe($who);
            if ($dom !== '') $q['domain'] = 1;
        }
        $logIt();
        if (function_exists('log_activity')) @log_activity('remote', 'pcinv', $sess > 0 ? ($ask ? 'Connected to user session (allowed by user)' : 'Connected to user session (shadow)') : 'Connected RDP', ['pc_id' => $id, 'user' => $d['logged_user']]);
        $json(200, ['success' => true, 'url' => 'koppel-rdp://connect/?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986),
                    'shadow' => $sess > 0, 'user' => $ruser]);
    }

    // .rdp = bagong session -> malo-logout ang naka-login; hindi pinapayagan kapag may tao
    if (trim((string) $d['logged_user']) !== '') $json(400, ['success' => false, 'message' => 'Someone is signed in on this PC. Use Connect RDP to join their screen instead.']);
    $logIt();
    // .rdp file: naka-fill ang username (local admin ng PC na ito); password na lang ang hihingin
    $target = $ip . ':' . $port;
    $rdp = "full address:s:$target\r\nprompt for credentials:i:1\r\nenablecredsspsupport:i:1\r\nadministrative session:i:0\r\nscreen mode id:i:2\r\nredirectclipboard:i:1\r\nauthentication level:i:0\r\n"
         . ($ruser !== '' ? "username:s:" . $safe($ruser) . "\r\n" : '');
    while (ob_get_level() > 0) ob_end_clean();
    $fname = 'rdp-' . $fbase . '.rdp';
    header('Content-Type: application/x-rdp');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    header('Cache-Control: no-store');
    echo $rdp;
    exit;
}

/* ---------------------------------------------------------------- CREDENTIAL VAULT */
if ($act === 'pcinv_cred') {
    $op = (string) ($in['op'] ?? '');
    $pc = (int) ($in['pc_id'] ?? 0);

    if ($op === 'reveal') {
        $need('apcinv.creds');
        $cid = (int) ($in['cred_id'] ?? 0);
        $st = $conn->prepare("SELECT secret_enc FROM pcinv_cred_tb WHERE cred_id = ? LIMIT 1");
        $st->bind_param('i', $cid); $st->execute();
        $enc = $st->get_result()->fetch_row()[0] ?? null; $st->close();
        $pw = $enc ? netmon_decrypt($enc) : '';
        if (function_exists('log_activity')) @log_activity('reveal', 'pcinv_cred', 'Revealed a device password', ['cred_id' => $cid]);
        $json(200, ['success' => true, 'password' => (string) $pw]);
    }

    $need('apcinv.edit');   // save / delete: edit permission
    if (!netmon_key_ready()) $json(400, ['success' => false, 'message' => 'The encryption key is not set up yet, so passwords cannot be stored.']);

    if ($op === 'save') {
        $cid   = (int) ($in['cred_id'] ?? 0);
        $label = mb_substr(trim((string) ($in['label'] ?? '')), 0, 100);
        $user  = mb_substr(trim((string) ($in['username'] ?? '')), 0, 200);
        $note  = mb_substr(trim((string) ($in['note'] ?? '')), 0, 500);
        $pw    = (string) ($in['password'] ?? '');
        $rem   = !empty($in['use_remote']) ? 1 : 0;
        $now   = date('Y-m-d H:i:s');
        if ($cid) {
            if ($pw !== '') {
                $enc = netmon_encrypt($pw);
                $st = $conn->prepare("UPDATE pcinv_cred_tb SET label=?, username=?, note=?, secret_enc=?, updated_at=? WHERE cred_id=?");
                $st->bind_param('sssssi', $label, $user, $note, $enc, $now, $cid);
            } else {
                $st = $conn->prepare("UPDATE pcinv_cred_tb SET label=?, username=?, note=?, updated_at=? WHERE cred_id=?");
                $st->bind_param('ssssi', $label, $user, $note, $now, $cid);
            }
            $st->execute(); $st->close();
        } else {
            if (!$pc) $json(400, ['success' => false, 'message' => 'Missing device.']);
            $enc = $pw !== '' ? netmon_encrypt($pw) : null;
            $st = $conn->prepare("INSERT INTO pcinv_cred_tb (pc_id, label, username, secret_enc, note, created_by, created_at) VALUES (?,?,?,?,?,?,?)");
            $st->bind_param('issssis', $pc, $label, $user, $enc, $note, $me, $now);
            $st->execute(); $cid = (int) $st->insert_id; $st->close();
        }
        // "Use for remote": isa lang bawat PC
        $st = $conn->prepare("SELECT pc_id FROM pcinv_cred_tb WHERE cred_id = ? LIMIT 1");
        $st->bind_param('i', $cid); $st->execute();
        $cpc = (int) ($st->get_result()->fetch_row()[0] ?? 0); $st->close();
        if ($cpc) {
            if ($rem) { $st = $conn->prepare("UPDATE pcinv_cred_tb SET use_remote = (cred_id = ?) WHERE pc_id = ?"); $st->bind_param('ii', $cid, $cpc); }
            else { $st = $conn->prepare("UPDATE pcinv_cred_tb SET use_remote = 0 WHERE cred_id = ?"); $st->bind_param('i', $cid); }
            $st->execute(); $st->close();
        }
        $json(200, ['success' => true, 'message' => 'Credential saved.']);
    }
    if ($op === 'delete') {
        $cid = (int) ($in['cred_id'] ?? 0);
        $conn->query("DELETE FROM pcinv_cred_tb WHERE cred_id = $cid");
        $json(200, ['success' => true, 'message' => 'Credential removed.']);
    }
    $json(400, ['success' => false, 'message' => 'Unknown operation.']);
}

$json(400, ['success' => false, 'message' => 'Unknown action.']);
