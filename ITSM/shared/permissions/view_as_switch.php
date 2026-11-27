<?php
/*
 * ============================================================================
 *  VIEW AS - LIPAT HABANG NAKA-POV (menu ng bar, parang Discord)
 * ============================================================================
 *  ANO ITO : Habang "Viewing as ...", puwedeng palitan ang ginagaya nang hindi
 *            bumabalik sa Permissions page:
 *              perm_pov_options GET  q?  -> positions, departments (may bilang
 *                                           at rank), users (kapag may q), at
 *                                           ang kasalukuyang napili
 *              perm_pov_switch  POST user_id?, roles JSON?, departments JSON?,
 *                                    portal?  -> { go: URL }
 *            Ang admin lang na nagsimula ng POV ang puwede (session imp).
 *  GAMIT   : index.php?ajax=perm_pov_options | perm_pov_switch (dalawang portal)
 *            Tinatawag ng bar sa assets/js/perm_gate.js
 *  DATA    : shared/helpers/impersonate.php (itsm_pov_spec, itsm_imp_token)
 *  OUTPUT  : JSON
 * ============================================================================
 */
if (!isset($conn)) {
    include __DIR__ . '/../../includes/db.php';
}
require_once __DIR__ . '/../helpers/permissions.php';
require_once __DIR__ . '/../helpers/text_utf8.php';
require_once __DIR__ . '/../helpers/impersonate.php';
mysqli_report(MYSQLI_REPORT_OFF);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$out = static function (int $code, array $d) { http_response_code($code); echo json_encode(itsm_utf8_deep($d), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit; };

$imp = itsm_imp_active();
if (!$imp || ($imp['by_type'] ?? '') !== 'admin') $out(403, ['success' => false, 'message' => 'Only an admin who started "View as" can switch.']);
perm_schema($conn);
$ajax = (string) ($_GET['ajax'] ?? '');

if ($ajax === 'perm_pov_options') {
    $q = trim((string) ($_GET['q'] ?? ''));
    $users = [];
    if (mb_strlen($q) >= 2) {
        $like = '%' . $q . '%';
        $st = $conn->prepare('SELECT user_id, fullname, user_type, TRIM(position), TRIM(department) FROM user_tb WHERE fullname LIKE ? OR emp_id LIKE ? ORDER BY is_active DESC, fullname LIMIT 15');
        $st->bind_param('ss', $like, $like);
        $st->execute();
        foreach ($st->get_result()->fetch_all() as [$id, $n, $t, $p, $d]) $users[] = ['id' => (int) $id, 'name' => $n, 'type' => strtolower((string) $t), 'sub' => trim($p . ' · ' . $d, ' ·')];
        $st->close();
        $out(200, ['success' => true, 'users' => $users]);
    }
    $pack = static fn(array $list) => array_values(array_map(static fn($x) => ['name' => $x[0], 'users' => $x[1], 'rank' => $x[2]], $list));
    $out(200, ['success' => true, 'positions' => $pack(itsm_pov_names($conn, 'position')), 'departments' => $pack(itsm_pov_names($conn, 'department')),
               'sel' => $imp['sel'] ?? null, 'portal' => defined('ITSM_PORTAL') ? ITSM_PORTAL : 'admin']);
}

if ($ajax === 'perm_pov_switch') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $out(405, ['success' => false, 'message' => 'Invalid request.']);
    [$spec, $err] = itsm_pov_spec($conn, $_POST);
    if (!$spec) $out(422, ['success' => false, 'message' => $err]);
    $token = itsm_imp_token($conn, ['id' => (int) $imp['by'], 'name' => (string) $imp['by_name'], 'type' => 'admin'], (int) $spec['user'],
                            ['override' => $spec['override'], 'user_type' => $spec['user_type'], 'label' => $spec['label'], 'sel' => $spec['sel']]);
    if (!$token) $out(500, ['success' => false, 'message' => 'Could not switch. Please try again.']);
    $here = defined('ITSM_PORTAL') ? ITSM_PORTAL : 'admin';
    if ($spec['portal'] === $here) {
        $go = 'index.php?imp=' . $token;                                   // parehong portal: palitan lang
    } else {
        itsm_imp_end();                                                    // ibang portal: ibalik muna ito
        $go = ($spec['portal'] === 'admin' ? '../admin/' : '../user/') . 'index.php?imp=' . $token;
    }
    if (function_exists('log_activity')) log_activity('view_as', 'permissions', 'switched "View as" to ' . $spec['label']);
    $out(200, ['success' => true, 'go' => $go]);
}
$out(400, ['success' => false, 'message' => 'Invalid request.']);
