<?php
/*
 * ============================================================================
 *  PLACEHOLDER (ADMIN PORTAL)
 *  Purchasing LMR - Edit LMR (AJAX; habang Pending)
 * ============================================================================
 *  ANO ITO : Manipis na placeholder lang ito. Ang totoong code ay nasa
 *            ITSM/shared/purchasing/edit_lmr.php
 *            (iisang file para sa user at admin, para hindi doble ang code).
 *
 *  GAMIT   : fetch('ticket/includes/edit_purch_lmr.php?id=<request_id>')   (GET / POST)
 *
 *  DATA    : Login check  -> ITSM/includes/auth.php
 *            Database     -> ITSM/includes/db.php  ($conn)
 *
 *  OUTPUT  : JSON ng shared file sa itaas.
 * ============================================================================
 */

require __DIR__ . '/../../../includes/auth.php';
require __DIR__ . '/../../../includes/db.php';

require __DIR__ . '/../../../shared/purchasing/edit_lmr.php';
