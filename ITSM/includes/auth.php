<?php
/*
 * ============================================================================
 *  PORTAL MARKER  (ITSM_PORTAL)
 * ============================================================================
 *  ANO ITO : Sinasabi kung aling portal ang tumatakbo: 'admin'.
 *            Ang mga page sa ITSM/shared/ ay ginagamit ng user at admin, kaya
 *            dito nila nalalaman kung sino ang tumawag sa kanila.
 *  GAMIT   : if (ITSM_PORTAL === 'admin') { ... }
 *  DATA    : Naka-set dito mismo. Ang file na ito ay kasama sa lahat ng page
 *            ng admin portal, kaya laging available ang ITSM_PORTAL.
 *  OUTPUT  : constant ITSM_PORTAL = 'admin'
 * ============================================================================
 */
if (!defined('ITSM_PORTAL')) {
    define('ITSM_PORTAL', 'admin');
}

/*
 * ============================================================================
 *  LOGGER
 * ============================================================================
 *  ANO ITO : Nagre-record ng user logs at system logs ng bawat request.
 *  GAMIT   : Kusa. Pwede ring tawagin: log_activity(), log_system().
 *  DATA    : shared/helpers/logger.php
 *  OUTPUT  : Mga row sa table na activity_logs (Admin > Logs).
 * ============================================================================
 */
require_once __DIR__ . '/../shared/helpers/logger.php';
// Production 1 / 2 (shared/deploy/slot.php): hiwalay ang session ng bawat isa,
// kaya kailangang mag-login ulit para makapasok sa bagong release.
require_once __DIR__ . '/../shared/deploy/slot.php';
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.gc_maxlifetime', 28800);
    $env = (strpos(__DIR__, 'staging') !== false) ? 'STG' : 'PRD';
    session_name("ITSM_{$env}" . itsm_slot_suffix() . "_ADMIN");        // cookie name: ITSM_STG_ADMIN
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/*
 * VIEW AS USER (tunay na POV, read-only): ?imp=<token> mula sa Permissions page,
 * at harang sa anumang pag-save habang tumitingin. shared/helpers/impersonate.php
 */
require_once __DIR__ . '/../shared/helpers/impersonate.php';
itsm_imp_boot();


$timeout = 19000000; // 15 minutes

itsm_slot_boot();

$currentPage = $_GET['page'] ?? '';

/* ALLOW LOGIN PAGE */
if ($currentPage == 'login') {
    return;
}

/* USER NOT LOGGED IN */
if (!isset($_SESSION['user_id'])) {
    header("Location: index.php?page=login");
    exit;
}

/* CHECK INACTIVITY */
if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY']) > $timeout) {

    log_activity('session_timeout', 'auth', 'was logged out of the Admin portal for inactivity', [], 'warning');

    session_unset();
    session_destroy();

    header("Location: index.php?page=login&msg=timeout");
    exit;
}

/* UPDATE ACTIVITY */
$_SESSION['LAST_ACTIVITY'] = time();

/* ROLE CHECK */
if (!in_array($_SESSION['user_type'] ?? '', ['admin','agent','manager'], true)) {

                                                                                                                                                                                                                                           log_activity('access_denied', 'auth', 'was blocked from the Admin portal (not admin / agent / manager)', [], 'warning');

    //session_unset();
    //session_destroy();

    header("Location: index.php?page=login");
    exit;
}