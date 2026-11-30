<?php
/*
 * ============================================================================
 *  ANNOUNCEMENTS (end user)
 * ============================================================================
 *  ANO ITO : Manipis na pasukan; ang buong page ay nasa
 *            shared/announcements/page.php. Basa lang (walang New / Edit).
 *  GAMIT   : user/index.php?page=announcement/announcements  (unang page pagka-login)
 *  DATA    : shared/helpers/announcements.php
 *  OUTPUT  : HTML ng page
 * ============================================================================
 */
include_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
if (!perm_allowed($conn, 'announce.view')) {
    echo perm_page_lock('announce.view', 'the announcements');
    return;
}
$anCanManage = false;
include __DIR__ . '/../../shared/announcements/page.php';
