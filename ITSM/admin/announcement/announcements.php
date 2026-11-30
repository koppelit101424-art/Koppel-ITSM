<?php
/*
 * ============================================================================
 *  ANNOUNCEMENTS (admin)
 * ============================================================================
 *  ANO ITO : Manipis na pasukan; ang buong page ay nasa
 *            shared/announcements/page.php (iisang itsura sa admin at user).
 *            Dito: may New / Edit / Pin / Delete kapag may "announce.manage".
 *  GAMIT   : admin/index.php?page=announcement/announcements
 *  DATA    : shared/helpers/announcements.php ; Save: ?ajax=announcement_api
 *  OUTPUT  : HTML ng page
 * ============================================================================
 */
include_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
if (!perm_allowed($conn, 'aannounce.view')) {
    echo perm_page_lock('aannounce.view', 'the announcements');
    return;
}
$anCanManage = perm_allowed($conn, 'announce.manage');
include __DIR__ . '/../../shared/announcements/page.php';
