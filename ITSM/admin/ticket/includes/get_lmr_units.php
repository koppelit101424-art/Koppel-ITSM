<?php
/*
 * ============================================================================
 *  GET LMR UNITS (AJAX, basa lang) - mga asset ng requestor (Create / Edit LMR)
 * ============================================================================
 *  ANO ITO : Mga asset na ibinigay sa isang user (hawak pa muna, saka ang
 *            naibalik na), para kusang matukoy ng form ang dating unit at ang Date
 *            Purchased nito (Defective Return / Replacement).
 *
 *  GAMIT   : GET ?ajax=get_lmr_units&user_id=12
 *
 *  DATA    : transaction_tb, item_tb
 *
 *  OUTPUT  : JSON { success, units: [{ id, name, label, held, purchased }] }
 *            purchased = 'YYYY-MM-DD' o '' (walang record)
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/lmr_helpers.php';

require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch ng IT LMR)
perm_require($conn, 'aitlmr.view');

if (empty($_SESSION['user_id'])) {
    lmr_json(['success' => false, 'message' => 'Your session has expired. Please log in again.'], 401);
}
$userId = (int) ($_GET['user_id'] ?? 0);
if ($userId <= 0) {
    lmr_json(['success' => false, 'message' => 'Choose the requestor first.'], 422);
}
if (!lmr_old_unit_ready($conn)) {
    lmr_json(['success' => true, 'units' => []]);
}

$st = $conn->prepare("SELECT i.item_id, i.item_code, i.name, i.brand, i.model, i.serial_number, i.date_purchased,
                             MAX(t.action IN ('issued', 'borrowed')) AS held
                      FROM transaction_tb t JOIN item_tb i ON i.item_id = t.item_id
                      WHERE t.user_id = ?
                      GROUP BY i.item_id, i.item_code, i.name, i.brand, i.model, i.serial_number, i.date_purchased
                      ORDER BY held DESC, i.name, i.item_code");
$st->bind_param('i', $userId);
$st->execute();
$units = [];
foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    $r = lmr_utf8($r);
    $units[] = ['id' => (int) $r['item_id'], 'name' => trim((string) $r['name']), 'label' => lmr_unit_label($r),
                'held' => (bool) $r['held'], 'purchased' => (string) ($r['date_purchased'] ?? '')];
}
lmr_json(['success' => true, 'units' => $units]);
