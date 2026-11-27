<?php
/*
 * ============================================================================
 *  ALL TICKETS (admin)
 * ============================================================================
 *  ANO ITO : Lahat ng ticket. Ang mismong listahan (table, filter, Change
 *            status at Assign pop-up) ay nasa includes/ticket_list.php,
 *            na ginagamit din ng Assigned Tickets.
 *  GAMIT   : admin/index.php?page=ticket/all_tickets
 *  DATA    : includes/ticket_list.php ($tlScope = 'all')
 *  OUTPUT  : HTML ng page.
 * ============================================================================
 */
include __DIR__ . '/../../includes/auth.php';
include __DIR__ . '/../../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module): bawal tingnan -> lock, walang data
require_once __DIR__ . '/../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
if (!perm_allowed($conn, 'atickets.view_all', true)) {
    echo perm_page_lock('atickets.view_all', 'the tickets');
    return;
}

$tlScope = 'all';
include __DIR__ . '/includes/ticket_list.php';
