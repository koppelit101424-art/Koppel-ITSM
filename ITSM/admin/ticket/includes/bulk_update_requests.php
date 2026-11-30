<?php
/*
 * ============================================================================
 *  PLACEHOLDER (ADMIN PORTAL)
 *  Purchasing LMR - bulk update (AJAX)
 * ============================================================================
 *  ANO ITO : Manipis na placeholder lang ito. Ang totoong code ay nasa
 *            ITSM/shared/purchasing/bulk_update_requests.php
 *            (iisang file para sa user at admin, para hindi doble ang code).
 *
 *  GAMIT   : POST ticket/includes/bulk_update_requests.php  (galing sa JavaScript ng LMR list)
 *
 *  DATA    : Login check  -> ITSM/includes/auth.php  (session ng admin portal)
 *            Database     -> ITSM/includes/db.php  ($conn)
 *
 *  OUTPUT  : Kung ano ang output ng shared file sa itaas.
 * ============================================================================
 */

// Saluhin ang kahit anong ligaw na output para malinis na JSON lang ang lumabas
ob_start();

require __DIR__ . '/../../../includes/auth.php';
require __DIR__ . '/../../../includes/db.php';

require __DIR__ . '/../../../shared/purchasing/bulk_update_requests.php';
