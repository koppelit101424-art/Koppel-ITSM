<?php
/*
 * ============================================================================
 *  SSO: SINO ANG NAKA-LOGIN SA WINDOWS NG PC NA ITO (admin lang)
 * ============================================================================
 *  ANO ITO : Para sa "Test from this PC" sa Users > Integrations. Ang Windows
 *            account ay galing sa Apache
 *            (Kerberos, mod_auth_gssapi) na nagpoprotekta sa ITSM/sso/ lang.
 *            Hindi nakikita ang password: username lang.
 *  GAMIT   : GET ITSM/sso/whoami.php?mode=test   (fetch na may cookies)
 *  DATA    : $_SERVER REMOTE_USER (Apache) ; admin session
 *  OUTPUT  : JSON { success, ok, display, message } ; tala sa integration_setting_tb
 * ============================================================================
 */
require_once __DIR__ . '/../shared/helpers/logger.php';
require_once __DIR__ . '/../shared/deploy/slot.php';
require_once __DIR__ . '/../shared/helpers/portal.php';
define('ITSM_PORTAL', 'admin');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$out = static function (int $code, array $d) { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; };

itsm_session_start('admin');
if (!itsm_session_ok('admin', $_SESSION) || ($_SESSION['user_type'] ?? '') !== 'admin') $out(403, ['success' => false, 'ok' => false, 'message' => 'Sign in to ITSM as an admin first.']);
include __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../shared/helpers/integrations.php';

$pr = integ_sso_principal();
$me = (int) $_SESSION['user_id'];
if (!$pr) {
    integ_setting_set($conn, 'sso_test_ok', '0', $me); integ_setting_set($conn, 'sso_test_msg', 'Not detected from this PC.', $me);
    $out(200, ['success' => true, 'ok' => false, 'message' => 'No Windows account was detected. This PC must be joined to the domain and signed in with a domain account, and ITSM must be opened by its name (http://itsm.koppel.local), not the IP address.']);
}
integ_setting_set($conn, 'sso_test_ok', (string) time(), $me);
integ_setting_set($conn, 'sso_test_msg', 'Detected ' . $pr['display'] . ' on the PC used for the test.', $me);
$out(200, ['success' => true, 'ok' => true, 'display' => $pr['display'], 'message' => 'Windows account detection works. This PC is signed in as ' . $pr['display'] . '.']);
