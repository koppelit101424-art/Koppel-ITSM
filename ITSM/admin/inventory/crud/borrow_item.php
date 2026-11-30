<?php
/*
 * ============================================================================
 *  BORROW ITEM - AJAX SAVE
 * ============================================================================
 *  ANO ITO : Sine-save ang borrow mula sa pop-up nang hindi nagre-reload ang
 *            page. Ang mismong proseso ay nasa includes/hand_out_item.php.
 *
 *  GAMIT   : POST index.php?ajax=borrow_item   (FormData ng #handOutForm,
 *                                             admin lang)
 *            GET  ?page=inventory/crud/borrow_item&item_id=5  -> lumang link:
 *                 bubuksan ang All Assets at ang pop-up ng item na iyon
 *
 *  DATA    : $_POST: item_id, user_id, quantity, remarks, action_date
 *
 *  OUTPUT  : JSON (tingnan ang hand_out_item.php)
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module)
require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
perm_require($conn, 'assets.issue', true);
require_once __DIR__ . '/../includes/hand_out_item.php';

// Lumang link (GET): ilipat sa All Assets at buksan ang pop-up
if (($_GET['ajax'] ?? '') !== 'borrow_item') {
    $id = (int) ($_GET['item_id'] ?? 0);
    echo "<script>location.replace('?page=inventory/all_assets&borrow_item={$id}');</script>";
    return;
}

hand_out_item($conn, 'borrowed');
