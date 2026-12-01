<?php
/*
 * ============================================================================
 *  GET ITEM  (AJAX)
 * ============================================================================
 *  ANO ITO : Pinakabagong detalye ng isang item, para punuin ang Edit,
 *            Borrow at Issue pop-up. Galing sa database (hindi sa row ng
 *            table) para tama ang stock kahit may nagbago sa ibang tab.
 *
 *  GAMIT   : GET index.php?ajax=get_item&item_id=5   (admin lang)
 *
 *  DATA    : item_tb, laptop_pc_specs
 *
 *  OUTPUT  : JSON { success: true, item: {...}, specs: {...} | null }
 *            o    { success: false, message }  (403 / 404)
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module)
require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
perm_require($conn, 'assets.view', true);
require_once __DIR__ . '/item_action_helpers.php';

ob_start();
item_action_require_admin();

$itemId = (int) ($_GET['item_id'] ?? 0);
$item   = $itemId > 0 ? item_action_find($conn, $itemId) : null;

if (!$item) {
    item_action_respond(['success' => false, 'message' => 'Item not found. It may have been deleted.'], 404);
}

$stmt = $conn->prepare('SELECT cpu, ram, rom, motherboard, os, `key`, antivirus, comp_name FROM laptop_pc_specs WHERE item_id = ?');
$stmt->bind_param('i', $itemId);
$stmt->execute();
$specs = $stmt->get_result()->fetch_assoc() ?: null;
$stmt->close();

item_action_respond([
    'success' => true,
    'item'    => [
        'item_id'       => (int) $item['item_id'],
        'item_code'     => (string) $item['item_code'],
        'name'          => (string) $item['name'],
        'brand'         => (string) $item['brand'],
        'model'         => (string) $item['model'],
        'serial_number' => (string) $item['serial_number'],
        'description'   => (string) $item['description'],
        'quantity'      => (int) $item['quantity'],
        'date_received' => (string) $item['date_received'],
        'date_purchased'=> (string) ($item['date_purchased'] ?? ''),
        'type_id'       => (int) $item['type_id'],
        'condition_id'  => (int) $item['condition_id'],
    ],
    'specs'   => $specs,
]);
