<?php
/*
 * ============================================================================
 *  PLACEHOLDER (ADMIN PORTAL)
 *  Purchasing LMR - Attachments tab ng Details pop-up (AJAX)
 * ============================================================================
 *  ANO ITO : Manipis na placeholder lang ito. Ang totoong code ay nasa
 *            ITSM/shared/purchasing/lmr_attachments.php
 *            (iisang file para sa user at admin, para hindi doble ang code).
 *
 *  GAMIT   : fetch('ticket/includes/lmr_attachments.php')        (GET ?id= / POST multipart)
 *
 *  DATA    : Login check  -> ITSM/includes/auth.php
 *            Database     -> ITSM/includes/db.php  ($conn)
 *
 *  OUTPUT  : JSON ng shared file sa itaas.
 * ============================================================================
 */

require __DIR__ . '/../../../includes/auth.php';
require __DIR__ . '/../../../includes/db.php';

require __DIR__ . '/../../../shared/purchasing/lmr_attachments.php';
