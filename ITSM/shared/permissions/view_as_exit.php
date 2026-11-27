<?php
/*
 * ============================================================================
 *  VIEW AS - EXIT (ihinto ang preview)
 * ============================================================================
 *  ANO ITO : Ibinabalik sa tunay na permission ang naka-login na user.
 *            WALANG permission check: laging makakalabas kahit naka-lock
 *            ang lahat habang nagpe-preview.
 *  GAMIT   : POST index.php?ajax=perm_view_as_exit   (admin at user portal)
 *            Tinatawag ng banner sa assets/js/perm_gate.js
 *  DATA    : system_settings perm_viewas_<user_id>
 *  OUTPUT  : JSON { success, message }
 * ============================================================================
 */
if (!isset($conn)) {
    include __DIR__ . '/../../includes/db.php';
}
require_once __DIR__ . '/../helpers/permissions.php';
mysqli_report(MYSQLI_REPORT_OFF);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request.']);
    exit;
}
// Tunay na POV: ibalik ang dating session at pumunta sa Permissions page
require_once __DIR__ . '/../helpers/impersonate.php';
if (itsm_imp_active()) {
    $who = $_SESSION['imp']['target_name'] ?? 'user';
    if (function_exists('log_activity')) log_activity('view_as', 'permissions', 'stopped viewing as ' . $who);
    $go = itsm_imp_end();
    echo json_encode(['success' => true, 'message' => 'Back to your own account.', 'go' => $go]);
    exit;
}
$was = perm_view_as($conn);
$ok  = perm_view_as_set($conn, null);
if ($ok && $was && function_exists('log_activity')) {
    log_activity('view_as', 'permissions', 'stopped viewing the system as ' . ($was['label'] ?? 'a role'), [], 'info');
}
http_response_code($ok ? 200 : 500);
echo json_encode(['success' => $ok, 'message' => $ok ? 'Back to your own permissions.' : 'Could not stop the preview. Please try again.']);
