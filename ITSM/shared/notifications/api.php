<?php
/*
 * ============================================================================
 *  NOTIFICATIONS API (bell; admin at user portal)
 * ============================================================================
 *  ANO ITO : Listahan ng notifications ng naka-login na user, at "basa na".
 *  GAMIT   : GET  index.php?ajax=notifications            -> listahan + unread
 *            POST index.php?ajax=notifications  action=read  ids[]=5 | all=1 | group=it_lmr [refs[]=12]
 *            (dumadaan sa admin/index.php o user/index.php: naka-login na)
 *  DATA    : shared/helpers/notifications.php
 *  OUTPUT  : JSON { success, unread, counts: {it_lmr: 2, ...}, items: [ {id, type, title, body, read, ts, link} ] }
 * ============================================================================
 */
if (!isset($conn)) {                                   // pareho ng feedback_api.php
    include_once ITSM_PORTAL === 'admin' ? __DIR__ . '/../../includes/db.php' : __DIR__ . '/../../user/includes/db.php';
}
require_once __DIR__ . '/../helpers/notifications.php';
while (ob_get_level() > 0) ob_end_clean();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$uid    = (int) ($_SESSION['user_id'] ?? 0);
$portal = defined('ITSM_PORTAL') && ITSM_PORTAL === 'admin' ? 'admin' : 'user';
if ($uid <= 0) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Your session has expired. Please log in again.']);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'read') {
    // group + refs[] = binuksan ang record ; group lang = "Mark all as read" ng kategorya
    if (!empty($_POST['group'])) notif_mark_group_read($conn, $uid, (string) $_POST['group'], isset($_POST['refs']) ? array_slice((array) $_POST['refs'], 0, 300) : null);
    else notif_mark_read($conn, $uid, !empty($_POST['all']) ? 'all' : (array) ($_POST['ids'] ?? []));
}
echo json_encode(['success' => true] + notif_list($conn, $uid, 20, $portal), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
exit;
