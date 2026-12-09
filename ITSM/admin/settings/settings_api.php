<?php
/*
 * ============================================================================
 *  SETTINGS API (AJAX)
 * ============================================================================
 *  ANO ITO : Save ng bawat section ng Settings page (walang page reload).
 *            Bawat action ay may sariling validation; hindi na nagagalaw ng
 *            isang section ang iba (dati, iisang POST ang humahawak ng lahat).
 *  GAMIT   : POST admin/index.php?ajax=settings_api   JSON { action, ... }
 *              save_tickets   { ticket_confirm_mode: always|ask|off, ticket_not_resolved: close|reopen,
 *                               ticket_visibility: assigned|all, ticket_assign_mode: claim|round_robin,
 *                               ticket_rr_staff: {user_id: user_id}, ticket_archive_days: 1-3650 }
 *              save_general   { low_stock_threshold, auto_archive_days, default_item_type,
 *                               borrow_limit, require_approval }
 *              save_pcinv     { pcinv_enabled, pcinv_scan_ranges, pcinv_offline_mins, pcinv_auto_enroll, pcinv_enroll_nets }
 *              pcinv_token    { }  -> { token }
 *              save_email     { email_borrow_subject, email_borrow_body,
 *                               email_return_subject, email_return_body }
 *              save_sla       { sla: {priority: {response, resolution}}, days: {monday: 1, ...},
 *                               start: "07:30", end: "18:00" }
 *              add_holiday    { date: "2026-12-25", desc }
 *              delete_holiday { id }
 *  DATA    : system_settings, sla_settings, business_hours, working_days, holidays
 *  OUTPUT  : JSON { success, message, errors?: {field: msg}, holidays?: [...] }
 * ============================================================================
 */
include_once __DIR__ . '/../../includes/auth.php';
include_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../shared/helpers/permissions.php';
require_once __DIR__ . '/settings_helpers.php';

function st_json(array $data, int $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (empty($_SESSION['user_id'])) st_json(['success' => false, 'message' => 'Your session has expired. Please log in again.'], 401);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') st_json(['success' => false, 'message' => 'Invalid request.'], 405);
perm_require($conn, 'settings.manage', (($_SESSION['user_type'] ?? '') === 'admin'));

$in     = json_decode(file_get_contents('php://input'), true) ?: $_POST;
$action = (string) ($in['action'] ?? '');
st_schema($conn);

function st_save_keys(mysqli $conn, array $pairs) {
    $st = $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)
                          ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
    foreach ($pairs as $k => $v) {
        $v = (string) $v;
        $st->bind_param('ss', $k, $v);
        $st->execute();
    }
    $st->close();
}
$int = function ($v) { return is_numeric($v) && (int) $v == $v ? (int) $v : null; };

/* ---------- INVENTORY & BORROWING ---------- */
if ($action === 'save_general') {
    $e = [];
    $low  = $int($in['low_stock_threshold'] ?? null);
    $arch = $int($in['auto_archive_days'] ?? null);
    $lim  = $int($in['borrow_limit'] ?? null);
    $type = $int($in['default_item_type'] ?? null);
    if ($low === null || $low < 0 || $low > 100000)   $e['low_stock_threshold'] = 'Enter 0 or more.';
    if ($arch === null || $arch < 30 || $arch > 36500) $e['auto_archive_days']  = 'Enter between 30 and 36,500 days.';
    if ($lim === null || $lim < 1 || $lim > 1000)      $e['borrow_limit']       = 'Enter between 1 and 1,000.';
    if ($type !== null && $type > 0) {
        $st = $conn->prepare('SELECT 1 FROM item_type WHERE type_id = ?');
        $st->bind_param('i', $type);
        $st->execute();
        if (!$st->get_result()->num_rows) $e['default_item_type'] = 'Choose a valid item type.';
        $st->close();
    } else {
        $e['default_item_type'] = 'Choose an item type.';
    }
    if ($e) st_json(['success' => false, 'message' => 'Please check the highlighted fields.', 'errors' => $e], 422);
    st_save_keys($conn, [
        'low_stock_threshold' => $low, 'auto_archive_days' => $arch, 'default_item_type' => $type,
        'borrow_limit' => $lim, 'require_approval' => !empty($in['require_approval']) ? 1 : 0,
    ]);
    st_json(['success' => true, 'message' => 'Inventory settings saved.']);
}

/* ---------- TICKETS: kumpirmasyon ng customer (shared/helpers/ticket_flow.php) ---------- */
if ($action === 'save_tickets') {
    $mode = (string) ($in['ticket_confirm_mode'] ?? '');
    $nr   = (string) ($in['ticket_not_resolved'] ?? '');
    $vis  = (string) ($in['ticket_visibility'] ?? '');
    $am   = (string) ($in['ticket_assign_mode'] ?? '');
    $arch = $int($in['ticket_archive_days'] ?? '');
    require_once __DIR__ . '/../../shared/helpers/ticket_flow.php';
    $staff = array_keys(tf_it_staff($conn));
    $rr    = array_values(array_intersect($staff, array_map('intval', array_values((array) ($in['ticket_rr_staff'] ?? [])))));
    sort($rr);
    $e = [];
    if (!in_array($mode, ['always', 'ask', 'off'], true)) $e['ticket_confirm_mode'] = 'Choose an option.';
    if (!in_array($nr, ['close', 'reopen'], true))        $e['ticket_not_resolved'] = 'Choose an option.';
    if (!in_array($vis, ['assigned', 'all'], true))       $e['ticket_visibility'] = 'Choose an option.';
    if (!in_array($am, ['claim', 'round_robin'], true))   $e['ticket_assign_mode'] = 'Choose an option.';
    if ($arch === null || $arch < 1 || $arch > 3650)       $e['ticket_archive_days'] = 'Enter 1 to 3650 days.';
    if ($am === 'round_robin' && !$rr)                     $e['ticket_rr_staff'] = 'Choose at least one person.';
    if ($e) st_json(['success' => false, 'message' => 'Please check the highlighted fields.', 'errors' => $e], 422);
    st_save_keys($conn, ['ticket_confirm_mode' => $mode, 'ticket_not_resolved' => $nr, 'ticket_visibility' => $vis,
                         'ticket_assign_mode' => $am, 'ticket_archive_days' => $arch,
                         'ticket_rr_staff' => count($rr) === count($staff) ? '' : implode(',', $rr)]);   // '' = lahat
    st_json(['success' => true, 'message' => 'Ticket settings saved.']);
}

/* ---------- PC INVENTORY ---------- */
if ($action === 'save_pcinv') {
    require_once __DIR__ . '/../../shared/helpers/pcinv.php';
    $en   = !empty($in['pcinv_enabled']) ? 1 : 0;
    $off  = $int($in['pcinv_offline_mins'] ?? '');
    // Linisin ang ranges: isa bawat linya, alisin ang walang laman
    $ranges = array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', (string) ($in['pcinv_scan_ranges'] ?? '')))));
    $bad = [];
    foreach ($ranges as $r) {
        if (!preg_match('~^\d{1,3}(\.\d{1,3}){3}(/\d{1,2}|-\d{1,3})?$~', $r)) $bad[] = $r;
    }
    $auto = !empty($in['pcinv_auto_enroll']) ? 1 : 0;
    $nets = array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', (string) ($in['pcinv_enroll_nets'] ?? '')))));
    $badN = [];
    foreach ($nets as $r) {
        if (!preg_match('~^\d{1,3}(\.\d{1,3}){3}(/\d{1,2}|-\d{1,3})?$~', $r)) $badN[] = $r;
    }
    $e = [];
    if ($off === null || $off < 1 || $off > 1440) $e['pcinv_offline_mins'] = 'Enter 1 to 1440 minutes.';
    if ($bad) $e['pcinv_scan_ranges'] = 'Not a valid range: ' . htmlspecialchars(implode(', ', array_slice($bad, 0, 3)));
    if ($badN) $e['pcinv_enroll_nets'] = 'Not a valid range: ' . htmlspecialchars(implode(', ', array_slice($badN, 0, 3)));
    if ($e) st_json(['success' => false, 'message' => 'Please check the highlighted fields.', 'errors' => $e], 422);
    st_save_keys($conn, ['pcinv_enabled' => $en, 'pcinv_offline_mins' => $off, 'pcinv_scan_ranges' => implode("\n", $ranges),
                         'pcinv_auto_enroll' => $auto, 'pcinv_enroll_nets' => implode("\n", $nets)]);
    st_json(['success' => true, 'message' => 'PC Inventory settings saved.']);
}

/* Generate / regenerate ang agent enrollment token (hiwalay sa save; agad na nakaimbak) */
if ($action === 'pcinv_token') {
    require_once __DIR__ . '/../../shared/helpers/pcinv.php';
    if (!netmon_key_ready()) st_json(['success' => false, 'message' => 'The encryption key is not set up yet.'], 400);
    $tok = bin2hex(random_bytes(20));
    if (!pcinv_token_set($conn, $tok)) st_json(['success' => false, 'message' => 'Could not save the token.'], 500);
    st_json(['success' => true, 'message' => 'A new agent token was generated.', 'token' => $tok]);
}

/* ---------- EMAIL TEMPLATES ---------- */
if ($action === 'save_email') {
    $e = [];
    $vals = [];
    foreach (['email_borrow_subject' => 200, 'email_return_subject' => 200, 'email_borrow_body' => 5000, 'email_return_body' => 5000] as $k => $max) {
        $v = trim((string) ($in[$k] ?? ''));
        if ($v === '') $e[$k] = 'This field is required.';
        elseif (mb_strlen($v) > $max) $e[$k] = 'Too long (max ' . number_format($max) . ' characters).';
        $vals[$k] = $v;
    }
    if ($e) st_json(['success' => false, 'message' => 'Please check the highlighted fields.', 'errors' => $e], 422);
    st_save_keys($conn, $vals);
    st_json(['success' => true, 'message' => 'Email templates saved.']);
}

/* ---------- SLA TARGETS + BUSINESS CALENDAR + HOLIDAYS (st_*_sla / st_*_holiday sa settings_helpers.php) ---------- */
if ($action === 'save_sla') {
    $e = st_save_sla($conn, $in);
    if ($e) st_json(['success' => false, 'message' => 'Please check the highlighted fields.', 'errors' => $e], 422);
    st_json(['success' => true, 'message' => 'SLA and business hours saved.']);
}
if ($action === 'add_holiday') {
    [$code, $e] = st_add_holiday($conn, $in);
    if ($code) st_json(['success' => false, 'message' => $code === 409 ? 'That date is already a holiday.' : 'Please check the highlighted fields.', 'errors' => $e], $code);
    st_json(['success' => true, 'message' => 'Holiday added.', 'holidays' => st_holidays($conn)]);
}
if ($action === 'delete_holiday') {
    st_delete_holiday($conn, (int) ($in['id'] ?? 0));
    st_json(['success' => true, 'message' => 'Holiday removed.', 'holidays' => st_holidays($conn)]);
}

st_json(['success' => false, 'message' => 'Unknown action.'], 400);
