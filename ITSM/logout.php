<?php
/*
 * ============================================================================
 *  LOGOUT (/logout)
 * ============================================================================
 *  ANO ITO : Log out sa kahit aling portal. Ang Log out sa menu ay
 *            /admin/logout o /user/logout (may log at "View as" doon), kaya
 *            doon muna dumadaan kapag may naka-login.
 *  GAMIT   : buksan ang /logout
 *  DATA    : session cookies
 *  OUTPUT  : redirect
 * ============================================================================
 */
require_once __DIR__ . '/shared/deploy/slot.php';
require_once __DIR__ . '/shared/helpers/portal.php';

header('Cache-Control: no-store');
foreach (['admin', 'user'] as $p) {
    if (itsm_signed_in($p)) {
        header('Location: ' . itsm_url("$p/logout"));
        exit;
    }
}
itsm_session_kill('admin');
itsm_session_kill('user');
header('Location: ' . itsm_url('login'));
