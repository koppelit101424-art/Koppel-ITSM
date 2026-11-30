<?php
/*
 * ============================================================================
 *  PLACEHOLDER (ADMIN PORTAL)
 *  Purchasing LMR - update ng isang request (AJAX)
 * ============================================================================
 *  ANO ITO : Manipis na placeholder lang ito. Ang totoong code ay nasa
 *            ITSM/shared/purchasing/assign_request.php
 *            (iisang file para sa user at admin, para hindi doble ang code).
 *
 *  GAMIT   : POST ticket/includes/assign_request.php  (galing sa JavaScript ng LMR list)
 *
 *  DATA    : Login check  -> ITSM/includes/auth.php  (session ng admin portal)
 *            Database     -> ITSM/includes/db.php  ($conn)
 *
 *  OUTPUT  : Kung ano ang output ng shared file sa itaas.
 * ============================================================================
 */

require __DIR__ . '/../../../includes/auth.php';
require __DIR__ . '/../../../includes/db.php';

require __DIR__ . '/../../../shared/purchasing/assign_request.php';
