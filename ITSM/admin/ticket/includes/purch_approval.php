<?php
/*
 * ============================================================================
 *  PLACEHOLDER (ADMIN PORTAL)
 *  Purchasing LMR - Approve / Sign at approval settings (AJAX)
 * ============================================================================
 *  ANO ITO : Manipis na placeholder lang ito. Ang totoong code ay nasa
 *            ITSM/shared/purchasing/purch_approval_api.php
 *            (iisang file para sa user at admin, para hindi doble ang code).
 *
 *  GAMIT   : ticket/includes/purch_approval.php?action=...  (galing sa purch_approval.js)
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

require __DIR__ . '/../../../shared/purchasing/purch_approval_api.php';
