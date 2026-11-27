<?php
/*
 * ============================================================================
 *  ASSIGN DESKTOPS - AJAX (isa o marami)
 * ============================================================================
 *  ANO ITO : Ina-assign / nire-reassign ang isa o maraming desktop sa isang
 *            user, o tinatanggal ang assignment. Isang user lang bawat
 *            desktop (binubura muna ang luma bago ilagay ang bago).
 *
 *  GAMIT   : POST index.php?ajax=assign_desktops
 *              desktop_ids[] = 5, 9, ...
 *              user_id       = 12        (assign / reassign)
 *              unassign      = 1         (tanggalin ang user; walang user_id)
 *
 *  DATA    : user_desktop_tb (user_id, desktop_id), user_tb (aktibo lang)
 *
 *  OUTPUT  : JSON
 *              success -> { success: true, message, rows: { "5": "<tr>..", ... } }
 *              error   -> { success: false, message }   (HTTP 405 / 422 / 500)
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module)
require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
perm_require($conn, 'desktops.assign', true);
require_once __DIR__ . '/../includes/desktop_row.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    desktop_respond(['success' => false, 'message' => 'Invalid request.'], 405);
}

ob_start();

// ===== Mga desktop =====
$ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['desktop_ids'] ?? [])))));
if (!$ids) {
    desktop_respond(['success' => false, 'message' => 'No desktop selected.'], 422);
}
if (count($ids) > 1000) {
    desktop_respond(['success' => false, 'message' => 'Too many desktops selected at once.'], 422);
}

// Tanging totoong desktops lang
$marks = implode(',', array_fill(0, count($ids), '?'));
$stmt  = $conn->prepare("SELECT desktop_id, computer_name FROM desktop_tb WHERE desktop_id IN ($marks)");
$stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
$stmt->execute();
$names = [];
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    $names[(int) $r['desktop_id']] = $r['computer_name'];
}
$stmt->close();
$ids = array_keys($names);
if (!$ids) {
    desktop_respond(['success' => false, 'message' => 'Selected desktops were not found.'], 422);
}

$unassign = !empty($_POST['unassign']);
$userId   = (int) ($_POST['user_id'] ?? 0);
$userName = '';

if (!$unassign) {
    $u = $conn->prepare('SELECT fullname FROM user_tb WHERE user_id = ? AND is_active = 1');
    $u->bind_param('i', $userId);
    $u->execute();
    $userName = (string) ($u->get_result()->fetch_row()[0] ?? '');
    $u->close();
    if ($userName === '') {
        desktop_respond(['success' => false, 'message' => 'Please select an active user.'], 422);
    }
}

// ===== Isang transaction para lahat o wala =====
// (Hindi nag-e-exception ang mysqli dito, kaya sinusuri ang bawat execute.)
$conn->begin_transaction();
$ok  = true;
$del = $conn->prepare('DELETE FROM user_desktop_tb WHERE desktop_id = ?');
$ins = $unassign ? null
     : $conn->prepare('INSERT INTO user_desktop_tb (user_id, desktop_id, date_created) VALUES (?, ?, NOW())');

foreach ($ids as $id) {
    $del->bind_param('i', $id);
    if (!$del->execute()) { $ok = false; break; }

    if ($ins) {
        $ins->bind_param('ii', $userId, $id);
        if (!$ins->execute()) { $ok = false; break; }
    }
}

if (!$ok) {
    $conn->rollback();
    desktop_respond(['success' => false, 'message' => 'Assignment could not be saved. Please try again.'], 500);
}
$conn->commit();

// ===== Log =====
$n     = count($ids);
$label = $n === 1 ? 'desktop ' . itsm_log_label($names[$ids[0]], $ids[0]) : "{$n} desktops";
if ($unassign) {
    log_activity('unassign', 'inventory', "removed the user of {$label}", ['desktop_ids' => $ids], 'success');
    $message = $n === 1 ? "User removed from {$names[$ids[0]]}." : "User removed from {$n} desktops.";
} else {
    log_activity('assign', 'inventory', "assigned {$label} to " . itsm_log_label($userName, $userId),
        ['desktop_ids' => $ids, 'user_id' => $userId], 'success');
    $message = $n === 1 ? "{$names[$ids[0]]} assigned to {$userName}." : "{$n} desktops assigned to {$userName}.";
}

// ===== Bagong rows para sa table =====
$rows = [];
foreach ($ids as $id) {
    $rows[(string) $id] = desktop_row_html_by_id($conn, $id);
}

desktop_respond(['success' => true, 'message' => $message, 'rows' => $rows]);
