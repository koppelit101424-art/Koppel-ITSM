<?php
/*
 * ============================================================================
 *  ASSIGNED TICKETS (admin)
 * ============================================================================
 *  ANO ITO : Mga ticket na naka-assign sa naka-login na IT staff. Ang mismong
 *            listahan ay nasa includes/ticket_list.php (kapareho ng All Tickets).
 *  GAMIT   : admin/index.php?page=ticket/assigned_tickets
 *  DATA    : includes/ticket_list.php ($tlScope = 'assigned')
 *  OUTPUT  : HTML ng page.
 * ============================================================================
 */
include __DIR__ . '/../../includes/auth.php';
include __DIR__ . '/../../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module): bawal tingnan -> lock, walang data
require_once __DIR__ . '/../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
if (!perm_allowed($conn, 'atickets.view_assigned', true)) {
    echo perm_page_lock('atickets.view_assigned', 'your assigned tickets');
    return;
}

$tlScope = 'assigned';
include __DIR__ . '/includes/ticket_list.php';
