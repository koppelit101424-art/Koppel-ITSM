<?php
/*
 * ============================================================================
 *  SAVE DESKTOP - AJAX (Add / Edit)
 * ============================================================================
 *  ANO ITO : Sine-save ang Add Desktop o Edit Desktop pop-up nang walang
 *            reload. Walang desktop_id = bago (may kasamang QR agad);
 *            may desktop_id = update.
 *
 *  GAMIT   : POST index.php?ajax=save_desktop   (FormData ng #desktopForm)
 *
 *  DATA    : $_POST: desktop_id (edit lang), cpu*, ram*, computer_name*,
 *            desktop_area_id*, rom_w_serial, motherboard, monitor_w_serial,
 *            avr, mouse, keyboard, ip_address, mac_address, windows_key,
 *            antivirus, tag_number, remarks          (* = required)
 *
 *  OUTPUT  : JSON
 *              success -> { success: true, message, desktop_id, mode, row_html }
 *              error   -> { success: false, message }   (HTTP 405 / 404 / 422 / 500)
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/../includes/desktop_row.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    desktop_respond(['success' => false, 'message' => 'Invalid request.'], 405);
}

ob_start();

// ===== Mga field (pangalan => max na haba ayon sa desktop_tb) =====
$fields = [
    'cpu' => 255, 'ram' => 255, 'rom_w_serial' => 255, 'motherboard' => 255,
    'monitor_w_serial' => 255, 'avr' => 255, 'mouse' => 255, 'keyboard' => 255,
    'ip_address' => 15, 'mac_address' => 17, 'computer_name' => 255,
    'windows_key' => 255, 'antivirus' => 255, 'tag_number' => 255, 'remarks' => 65535,
];
$labels = [
    'ip_address' => 'IP Address', 'mac_address' => 'MAC Address', 'computer_name' => 'PC Name',
];

$v = [];
foreach ($fields as $name => $max) {
    $v[$name] = trim((string) ($_POST[$name] ?? ''));
    if (mb_strlen($v[$name]) > $max) {
        $label = $labels[$name] ?? ucwords(str_replace('_', ' ', $name));
        desktop_respond(['success' => false, 'message' => "{$label} is too long (max {$max} characters)."], 422);
    }
}

$desktopId = (int) ($_POST['desktop_id'] ?? 0);
// PERMISSIONS (kapag naka-ON ang Desktops): Add / Edit
require_once __DIR__ . '/../../../shared/helpers/permissions.php';
perm_require($conn, $desktopId > 0 ? 'desktops.edit' : 'desktops.create');
$areaId    = (int) ($_POST['desktop_area_id'] ?? 0);
$isEdit    = $desktopId > 0;

if ($v['cpu'] === '' || $v['ram'] === '' || $v['computer_name'] === '') {
    desktop_respond(['success' => false, 'message' => 'CPU, RAM and PC Name are required.'], 422);
}

// Area: dapat totoong area
$chk = $conn->prepare('SELECT area FROM desktop_area_tb WHERE desktop_area_id = ?');
$chk->bind_param('i', $areaId);
$chk->execute();
if (!$chk->get_result()->fetch_row()) {
    desktop_respond(['success' => false, 'message' => 'Please select an area.'], 422);
}
$chk->close();

// ===== EDIT =====
if ($isEdit) {
    $old = $conn->prepare('SELECT * FROM desktop_tb WHERE desktop_id = ?');
    $old->bind_param('i', $desktopId);
    $old->execute();
    $before = $old->get_result()->fetch_assoc();
    $old->close();
    if (!$before) {
        desktop_respond(['success' => false, 'message' => 'Desktop not found. It may have been deleted.'], 404);
    }

    $stmt = $conn->prepare('
        UPDATE desktop_tb SET
            cpu = ?, ram = ?, rom_w_serial = ?, motherboard = ?, monitor_w_serial = ?,
            avr = ?, mouse = ?, keyboard = ?, ip_address = ?, mac_address = ?,
            computer_name = ?, windows_key = ?, antivirus = ?, tag_number = ?,
            desktop_area_id = ?, remarks = ?
        WHERE desktop_id = ?
    ');
    $stmt->bind_param(
        'ssssssssssssssisi',
        $v['cpu'], $v['ram'], $v['rom_w_serial'], $v['motherboard'], $v['monitor_w_serial'],
        $v['avr'], $v['mouse'], $v['keyboard'], $v['ip_address'], $v['mac_address'],
        $v['computer_name'], $v['windows_key'], $v['antivirus'], $v['tag_number'],
        $areaId, $v['remarks'], $desktopId
    );
    if (!$stmt->execute()) {
        desktop_respond(['success' => false, 'message' => 'Desktop could not be saved. Please try again.'], 500);
    }
    $stmt->close();

    // Log: ano ang nagbago
    $after   = $v + ['desktop_area_id' => $areaId];
    $changes = [];
    foreach ($after as $field => $new) {
        if ((string) ($before[$field] ?? '') !== (string) $new) {
            $changes[$field] = ['from' => $before[$field], 'to' => $new];
        }
    }
    log_activity('edit', 'inventory', 'updated desktop ' . itsm_log_label($v['computer_name'], $desktopId),
        ['desktop_id' => $desktopId, 'changes' => $changes ?: 'no changes'], 'success');

    desktop_respond([
        'success'    => true,
        'mode'       => 'edit',
        'message'    => "Desktop {$v['computer_name']} updated.",
        'desktop_id' => $desktopId,
        'row_html'   => desktop_row_html_by_id($conn, $desktopId),
    ]);
}

// ===== ADD =====
$stmt = $conn->prepare('
    INSERT INTO desktop_tb (
        cpu, ram, rom_w_serial, motherboard, monitor_w_serial,
        avr, mouse, keyboard, ip_address, mac_address,
        computer_name, windows_key, antivirus, tag_number, desktop_area_id, remarks, date_created
    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
');
$stmt->bind_param(
    'ssssssssssssssis',
    $v['cpu'], $v['ram'], $v['rom_w_serial'], $v['motherboard'], $v['monitor_w_serial'],
    $v['avr'], $v['mouse'], $v['keyboard'], $v['ip_address'], $v['mac_address'],
    $v['computer_name'], $v['windows_key'], $v['antivirus'], $v['tag_number'],
    $areaId, $v['remarks']
);
if (!$stmt->execute()) {
    desktop_respond(['success' => false, 'message' => 'Desktop could not be saved. Please try again.'], 500);
}
$desktopId = (int) $stmt->insert_id;
$stmt->close();

/*
 * ----------------------------------------------------------------------------
 *  QR NG BAGONG DESKTOP
 * ----------------------------------------------------------------------------
 *  ANO ITO : Ginagawa agad ang QR (kapareho ng generate_desktop_qr.php),
 *            para hindi "No QR" ang bagong row.
 *  OUTPUT  : PNG sa qrcodes/desktop_qrcodes/ + row sa qr_desktop_tb.
 *            Kapag pumalya, naka-save pa rin ang desktop (babala lang).
 * ----------------------------------------------------------------------------
 */
$qrWarning = '';
require_once __DIR__ . '/../../../phpqrcode/qrlib.php';

$qrValue    = 'http://115.88.1.63/koppel-itsm/ITSM/admin/desktop_view.php?id=' . $desktopId;
$qrCodePath = 'desktop_qrcodes/desktop_' . $desktopId . '.png';
$qrFile     = __DIR__ . '/../qrcodes/' . $qrCodePath;

if (!is_dir(dirname($qrFile))) {
    @mkdir(dirname($qrFile), 0775, true);
}
QRcode::png($qrValue, $qrFile, QR_ECLEVEL_L, 5);

if (file_exists($qrFile)) {
    $q = $conn->prepare('INSERT INTO qr_desktop_tb (desktop_id, qr_code_path, qr_value, created_at) VALUES (?, ?, ?, NOW())');
    $q->bind_param('iss', $desktopId, $qrCodePath, $qrValue);
    if (!$q->execute()) {
        $qrWarning = ' (QR could not be saved; use Generate QR.)';
    }
    $q->close();
} else {
    $qrWarning = ' (QR image could not be created; use Generate QR.)';
}

log_activity('add', 'inventory', 'added desktop ' . itsm_log_label($v['computer_name'], $desktopId),
    ['desktop_id' => $desktopId, 'area_id' => $areaId], 'success');

desktop_respond([
    'success'    => true,
    'mode'       => 'add',
    'message'    => "Desktop {$v['computer_name']} added." . $qrWarning,
    'warning'    => $qrWarning !== '',
    'desktop_id' => $desktopId,
    'row_html'   => desktop_row_html_by_id($conn, $desktopId),
]);
