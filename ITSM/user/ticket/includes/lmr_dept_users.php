<?php
/*
 * ============================================================================
 *  PLACEHOLDER (USER PORTAL)
 *  Purchasing LMR - Users ng department sa LMR Settings (AJAX)
 * ============================================================================
 *  ANO ITO : Manipis na placeholder lang ito. Ang totoong code ay nasa
 *            ITSM/shared/purchasing/lmr_dept_users.php
 *            (iisang file para sa user at admin, para hindi doble ang code).
 *
 *  GAMIT   : fetch('ticket/includes/lmr_dept_users.php')        (GET / POST JSON)
 *
 *  DATA    : Login check  -> user/includes/auth.php
 *            Database     -> user/includes/db.php  ($conn)
 *
 *  OUTPUT  : JSON ng shared file sa itaas.
 * ============================================================================
 */

require __DIR__ . '/../../includes/auth.php';
require __DIR__ . '/../../includes/db.php';

require __DIR__ . '/../../../shared/purchasing/lmr_dept_users.php';
