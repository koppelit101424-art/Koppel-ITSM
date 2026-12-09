<?php
/*
 * ============================================================================
 *  USERS - INTEGRATIONS (AJAX, admin lang)
 * ============================================================================
 *  ANO ITO : Global settings ng Active Directory at Database (DBMS), at ang
 *            "Check" button sa Add / Edit user (sumusubok, walang sine-save).
 *            Ang mismong Save ng user ay nasa user_api.php (user_save), kasama
 *            ang integ_form_validate(): mali ang credentials = hindi mase-save.
 *              integ_settings       GET               -> kalagayan ng AD / DBMS
 *              integ_settings_save  POST what (ad | sso), on -> ON / OFF
 *              integ_test           POST what (ad | dbms) -> Test connection
 *              integ_check          POST what (ad | dbms), id, user, password -> subok lang
 *  GAMIT   : admin/index.php ($ajax_endpoints) ; assets/js/users_integrations.js
 *  DATA    : shared/helpers/integrations.php
 *  OUTPUT  : JSON { success, ok?, message?, state? }
 * ============================================================================
 */
if (!isset($conn)) include __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/../../../shared/helpers/integrations.php';
mysqli_report(MYSQLI_REPORT_OFF);
$json = static function (int $code, array $d) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$action = (string) ($_GET['ajax'] ?? '');
$me     = (int) ($_SESSION['user_id'] ?? 0);
if (($_SESSION['user_type'] ?? '') !== 'admin') $json(403, ['success' => false, 'message' => 'Only admins can change integrations.']);
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
integ_schema($conn);
$states = static fn() => ['ad' => integ_ad_state($conn), 'dbms' => integ_dbms_state($conn), 'sso' => integ_sso_state($conn),
    'counts' => $conn->query('SELECT COALESCE(SUM(ad_on), 0) AS ad, COALESCE(SUM(dbms_on), 0) AS dbms FROM user_integration_tb')->fetch_assoc()];

if ($action === 'integ_settings') $json(200, ['success' => true, 'state' => $states()]);

/* ---------- Global ON / OFF ---------- */
if ($action === 'integ_settings_save' && $isPost) {
    $what = ($_POST['what'] ?? '') === 'sso' ? 'sso' : 'ad';
    $on   = !empty($_POST['on']) && $_POST['on'] !== '0';
    if ($what === 'ad') {
        $s = integ_ad_state($conn);
        if ($on && !($s['ldap'] && $s['config'] && $s['tested'])) $json(422, ['success' => false, 'message' => 'Pass the Active Directory test first.']);
        integ_setting_set($conn, 'ad_enabled', $on ? '1' : '0', $me);
        $msg = $on ? 'Active Directory sign-in is on for users who have it.' : 'Active Directory sign-in is off. Everyone signs in with the ITSM password.';
    } elseif ($what === 'sso') {
        if ($on && !integ_sso_state($conn)['tested']) $json(422, ['success' => false, 'message' => 'Press Test from this PC on a domain PC first.']);
        integ_setting_set($conn, 'sso_enabled', $on ? '1' : '0', $me);
        $msg = $on ? 'Single sign-on is on. Linked users on domain PCs are signed in without a password.' : 'Single sign-on is off. Everyone uses the sign-in form.';
    }
    if (function_exists('log_activity')) log_activity('integration', 'users', ($on ? 'turned on ' : 'turned off ') . (['ad' => 'Active Directory sign-in', 'sso' => 'single sign-on'][$what]), [], 'warning');
    $json(200, ['success' => true, 'message' => $msg, 'state' => $states()]);
}

/* ---------- Test connection ---------- */
if ($action === 'integ_test' && $isPost) {
    $r = ($_POST['what'] ?? '') === 'dbms' ? integ_dbms_test($conn, $me) : integ_ad_test($conn, $me);
    $json(200, ['success' => true, 'ok' => $r['ok'], 'message' => $r['message'], 'state' => $states()]);
}

/* ---------- "Check" sa form (subok lang; walang sine-save, walang password na naiiwan) ---------- */
if ($action === 'integ_check' && $isPost) {
    $user = trim((string) ($_POST['user'] ?? ''));
    $pw   = (string) ($_POST['password'] ?? '');
    if (($_POST['what'] ?? '') === 'dbms') {
        if (!integ_dbms_valid_name($user)) $json(200, ['success' => true, 'ok' => false, 'message' => 'Enter the MySQL username.']);
        if ($pw === '') $json(200, ['success' => true, 'ok' => false, 'message' => 'Enter the MySQL password to check.']);
        $r = integ_dbms_try($user, $pw);
        $msg = ['ok' => 'MySQL account found. The username and password are correct.', 'bad' => 'MySQL did not accept this username and password. There is no such account, or the password is wrong.',
                'locked' => 'This MySQL account is locked.', 'down' => 'The MySQL server cannot be reached right now.'][$r];
        // Siya mismo ang magiging connection sa ITSM (shared/helpers/db_user.php): sapat ba ang access?
        if ($r === 'ok' && function_exists('itsm_dbu_access')) {
            $dbName = (string) (($x = $conn->query('SELECT DATABASE()')) ? $x->fetch_row()[0] : '');
            $miss = itsm_dbu_access($user, $pw, $dbName);
            if ($miss) $json(200, ['success' => true, 'ok' => false, 'message' => 'The password is correct, but this MySQL account cannot work in ITSM yet: '
                . ($miss === ['CONNECT'] ? "it has no access to the $dbName database" : 'it needs ' . implode(', ', $miss) . " on the $dbName database")
                . '. Ask the database admin to grant it. The user cannot sign in until then.']);
        }
        $json(200, ['success' => true, 'ok' => $r === 'ok', 'message' => $msg]);
    }
    $r = integ_ad_check_limited($conn, (int) ($_POST['id'] ?? 0), $user, $pw);   // may limit (hindi ma-lock sa AD)
    $json(200, ['success' => true, 'ok' => $r['ok'], 'message' => $r['msg']]);
}

$json(400, ['success' => false, 'message' => 'Invalid request.']);
