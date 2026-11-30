<?php
/*
 * ============================================================================
 *  PLACEHOLDER (ADMIN PORTAL)
 *  Purchasing LMR - delete (admin lang) (AJAX)
 * ============================================================================
 *  ANO ITO : Manipis na placeholder lang ito. Ang totoong code ay nasa
 *            ITSM/shared/purchasing/delete_lmr.php
 *            (admin lang; walang katumbas sa user portal).
 *
 *  GAMIT   : POST ticket/includes/delete_lmr.php  (galing sa purch_lmr.js)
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

require __DIR__ . '/../../../shared/purchasing/delete_lmr.php';
