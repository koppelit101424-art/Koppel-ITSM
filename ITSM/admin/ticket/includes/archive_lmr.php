<?php
/*
 * ============================================================================
 *  PLACEHOLDER (ADMIN PORTAL)
 *  Purchasing LMR - Archive / Unarchive (right-click menu)
 * ============================================================================
 *  ANO ITO : Manipis na placeholder lang ito. Ang totoong code ay nasa
 *            ITSM/shared/purchasing/archive_lmr.php
 *  GAMIT   : POST ticket/includes/archive_lmr.php  (lmr_no, do=archive|unarchive)
 *  DATA    : Login check + database ng portal na ito
 *  OUTPUT  : Kung ano ang output ng shared file sa itaas.
 * ============================================================================
 */

require __DIR__ . '/../../../includes/auth.php';
require __DIR__ . '/../../../includes/db.php';

require __DIR__ . '/../../../shared/purchasing/archive_lmr.php';
