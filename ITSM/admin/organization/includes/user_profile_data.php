<?php
/*
 * ============================================================================
 *  USER PROFILE - AJAX DATA
 * ============================================================================
 *  ANO ITO : Laman ng "user profile" pop-up (assets/js/user_profile.js):
 *            impormasyon ng user, kasaysayan ng issued / borrowed na items,
 *            at mga naka-assign na desktop.
 *
 *  GAMIT   : GET index.php?ajax=user_profile&user_id=5   (admin lang)
 *
 *  DATA    : user_tb, transaction_tb + item_tb, user_desktop_tb + desktop_tb
 *            (+ desktop_area_tb)
 *
 *  OUTPUT  : JSON
 *              { success: true, user: {...}, history: [...], desktops: [...] }
 *              { success: false, message }   (403 / 404)
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module)
require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
perm_require($conn, 'users.view', true);

ob_start();

function user_profile_respond(array $data, int $status = 200): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    require_once __DIR__ . '/../../../shared/helpers/text_utf8.php';
    echo json_encode(itsm_utf8_deep($data), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);   // ñ / é: hindi "�"
    exit;
}

if (($_SESSION['user_type'] ?? '') !== 'admin') {
    user_profile_respond(['success' => false, 'message' => 'Only admins can view user profiles.'], 403);
}

$userId = (int) ($_GET['user_id'] ?? $_POST['user_id'] ?? 0);

// ===== User =====
$stmt = $conn->prepare('
    SELECT user_id, emp_id, fullname, position, email, department, company, area,
           user_type, date_hired, date_resigned, is_active
    FROM user_tb WHERE user_id = ?
');
$stmt->bind_param('i', $userId);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user) {
    user_profile_respond(['success' => false, 'message' => 'User not found.'], 404);
}

$fmtDate = static function ($v, string $format = 'M d, Y'): string {
    $v = (string) ($v ?? '');
    if ($v === '' || strpos($v, '0000-00-00') === 0) {
        return '';
    }
    $ts = strtotime($v);
    return $ts ? date($format, $ts) : '';
};

// Lahat ng position at department (account muna, saka ang dagdag para sa permissions)
$user['positions']   = trim((string) $user['position']) !== '' ? [trim((string) $user['position'])] : [];
$user['departments'] = trim((string) $user['department']) !== '' ? [trim((string) $user['department'])] : [];
foreach (['positions' => 'SELECT TRIM(role_name) FROM perm_user_role_tb WHERE user_id = ? ORDER BY 1',
          'departments' => 'SELECT TRIM(dept_name) FROM perm_user_dept_tb WHERE user_id = ? ORDER BY 1'] as $k => $sql) {
    $x = @$conn->prepare($sql);                                         // walang table pa = walang dagdag
    if (!$x) continue;
    $x->bind_param('i', $userId);
    $x->execute();
    foreach ($x->get_result()->fetch_all() as [$n]) {
        if (!in_array(mb_strtolower($n), array_map('mb_strtolower', $user[$k]), true)) $user[$k][] = $n;
    }
    $x->close();
}

$user['is_active']     = (int) $user['is_active'] === 1;
$user['date_hired']    = $fmtDate($user['date_hired']);
$user['date_resigned'] = $fmtDate($user['date_resigned']);

// ===== Issued / Borrowed history =====
$stmt = $conn->prepare('
    SELECT t.transaction_id, t.action, t.quantity, t.action_date, t.date_returned, t.remarks,
           i.item_id, i.item_code, i.name, i.brand, i.model, i.serial_number
    FROM transaction_tb t
    INNER JOIN item_tb i ON t.item_id = i.item_id
    WHERE t.user_id = ?
    ORDER BY t.action_date DESC, t.transaction_id DESC
');
$stmt->bind_param('i', $userId);
$stmt->execute();
$history = [];
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    $returned  = $fmtDate($r['date_returned'], 'm-d-Y');
    $history[] = [
        'transaction_id' => (int) $r['transaction_id'],
        'action'         => (string) $r['action'],
        'quantity'       => (int) $r['quantity'],
        'date'           => $fmtDate($r['action_date'], 'm-d-Y'),
        'returned'       => $returned,
        'in_use'         => $returned === '' && $r['action'] !== 'returned',
        'remarks'        => (string) ($r['remarks'] ?? ''),
        'item_code'      => (string) $r['item_code'],
        'name'           => (string) $r['name'],
        'brand'          => (string) $r['brand'],
        'model'          => (string) $r['model'],
        'serial'         => (string) $r['serial_number'],
    ];
}
$stmt->close();

// ===== Assigned desktops =====
$stmt = $conn->prepare('
    SELECT d.*, ud.date_created AS assigned_date, a.area AS area_name, q.qr_code_path
    FROM user_desktop_tb ud
    INNER JOIN desktop_tb d          ON ud.desktop_id = d.desktop_id
    LEFT JOIN desktop_area_tb a      ON a.desktop_area_id = d.desktop_area_id
    LEFT JOIN qr_desktop_tb q        ON q.desktop_id = d.desktop_id
    WHERE ud.user_id = ?
    ORDER BY ud.date_created DESC
');
$stmt->bind_param('i', $userId);
$stmt->execute();
$desktops = [];
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $d) {
    $desktops[] = [
        'desktop_id'  => (int) $d['desktop_id'],
        'computer'    => (string) ($d['computer_name'] ?? ''),
        'area'        => (string) ($d['area_name'] ?? ''),
        'qr'          => (string) ($d['qr_code_path'] ?? ''),
        'assigned'    => $fmtDate($d['assigned_date'], 'm-d-Y'),
        'cpu'         => (string) ($d['cpu'] ?? ''),
        'ram'         => (string) ($d['ram'] ?? ''),
        'rom'         => (string) ($d['rom_w_serial'] ?? ''),
        'motherboard' => (string) ($d['motherboard'] ?? ''),
        'monitor'     => (string) ($d['monitor_w_serial'] ?? ''),
        'ip'          => (string) ($d['ip_address'] ?? ''),
        'mac'         => (string) ($d['mac_address'] ?? ''),
        'windows_key' => (string) ($d['windows_key'] ?? ''),
        'antivirus'   => (string) ($d['antivirus'] ?? ''),
        'tag'         => (string) ($d['tag_number'] ?? ''),
        'keyboard'    => (string) ($d['keyboard'] ?? ''),
        'mouse'       => (string) ($d['mouse'] ?? ''),
        'avr'         => (string) ($d['avr'] ?? ''),
        'remarks'     => (string) ($d['remarks'] ?? ''),
    ];
}
$stmt->close();

user_profile_respond([
    'success'  => true,
    'user'     => $user,
    'history'  => $history,
    'desktops' => $desktops,
]);
