<?php
/*
 * ============================================================================
 *  PORTAL MARKER  (ITSM_PORTAL)
 * ============================================================================
 *  ANO ITO : Sinasabi kung aling portal ang tumatakbo: 'user'.
 *            Ang mga page sa ITSM/shared/ ay ginagamit ng user at admin, kaya
 *            dito nila nalalaman kung sino ang tumawag sa kanila.
 *  GAMIT   : if (ITSM_PORTAL === 'admin') { ... }
 *  DATA    : Naka-set dito mismo. Ang file na ito ay kasama sa lahat ng page
 *            ng user portal, kaya laging available ang ITSM_PORTAL.
 *  OUTPUT  : constant ITSM_PORTAL = 'user'
 * ============================================================================
 */
if (!defined('ITSM_PORTAL')) {
    define('ITSM_PORTAL', 'user');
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
require_once __DIR__ . '/../../shared/helpers/logger.php';

// Production 1 / 2 (shared/deploy/slot.php): hiwalay ang session ng bawat isa,
// kaya kailangang mag-login ulit para makapasok sa bagong release.
require_once __DIR__ . '/../../shared/deploy/slot.php';
require_once __DIR__ . '/../../shared/helpers/portal.php';
itsm_session_start('user');

/*
 * VIEW AS USER (tunay na POV, read-only): ?imp=<token> mula sa Permissions page,
 * at harang sa anumang pag-save habang tumitingin. shared/helpers/impersonate.php
 */
require_once __DIR__ . '/../../shared/helpers/impersonate.php';
itsm_imp_boot();

itsm_slot_boot();

/* HINDI NAKA-LOGIN (bookmark, link sa email, lumang URL) -> iisang login page */
if (empty($_SESSION['user_id'])) {
    itsm_to_login();
}

/* MATAGAL NA WALANG GINAGAWA (itsm_portal_timeout) */
if (isset($_SESSION['LAST_ACTIVITY']) && (time() - $_SESSION['LAST_ACTIVITY']) > itsm_portal_timeout('user')) {

    log_activity('session_timeout', 'auth', 'was logged out of the User portal for inactivity', [], 'warning');

    session_unset();
    session_destroy();
    itsm_to_login('timeout');
}

/* UPDATE ACTIVITY */
$_SESSION['LAST_ACTIVITY'] = time();
