<?php
/*
 * ============================================================================
 *  PLACEHOLDER (ADMIN PORTAL)
 *  Purchasing LMR - listahan ng requests
 * ============================================================================
 *  ANO ITO : Manipis na placeholder lang ito. Ang totoong code ay nasa
 *            ITSM/shared/purchasing/lmr_list.php
 *            (iisang file para sa user at admin, para hindi doble ang code).
 *
 *  GAMIT   : index.php?page=ticket/purch_lmr
 *
 *  DATA    : Login check  -> ITSM/includes/auth.php  (session ng admin portal)
 *            Database     -> ITSM/includes/db.php  ($conn)
 *
 *  OUTPUT  : Kung ano ang output ng shared file sa itaas.
 * ============================================================================
 */

require __DIR__ . '/../../includes/auth.php';
require __DIR__ . '/../../includes/db.php';

require __DIR__ . '/../../shared/purchasing/lmr_list.php';
