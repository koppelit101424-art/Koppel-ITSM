<?php
/*
 * ============================================================================
 *  RETURN ITEM - AJAX SAVE
 * ============================================================================
 *  ANO ITO : Sine-save ang "Return Item" pop-up sa Issuance page nang hindi
 *            nagre-reload. Parehong tuntunin ng dating form:
 *              - transaction -> action "returned", quantity = ibinalik,
 *                date_returned, remarks
 *              - stock ng item + ibinalik na quantity
 *            Dagdag na bantay: bawal ibalik ulit ang naibalik na
 *            (para hindi madoble ang stock).
 *            Bahagya lang ang ibinalik (hal. 1 sa 3): hinahati ang record -
 *              orihinal -> naiwan sa user (issued, qty 2)
 *              bagong row -> returned (qty 1, may date_returned)
 *            para hindi mawala ang tala ng hawak pa ng user. Sumusunod din
 *            ang link sa IT LMR (request_issue_tb).
 *
 *  GAMIT   : POST index.php?ajax=return_transaction   (admin lang)
 *              transaction_id, quantity_returned, date_returned, remarks
 *            GET  ?page=inventory/crud/return_item&id=5 -> lumang link:
 *                 bubuksan ang Issuance at ang Return pop-up
 *
 *  DATA    : transaction_tb, item_tb.quantity
 *
 *  OUTPUT  : JSON { success, message, transaction_id, row_html,
 *                   extra_rows_html: [ bagong "returned" na row (kapag hinati) ] }
 *                 { success: false, message }  (403/404/405/409/422/500)
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module)
require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
perm_require($conn, 'assets.return', true);
require_once __DIR__ . '/../includes/item_action_helpers.php';
require_once __DIR__ . '/../includes/trans_row.php';
require_once __DIR__ . '/../../ticket/includes/lmr_helpers.php';   // link sa IT LMR

// Lumang link (GET): ilipat sa Issuance at buksan ang pop-up
if (($_GET['ajax'] ?? '') !== 'return_transaction') {
    $id = (int) ($_GET['id'] ?? 0);
    echo "<script>location.replace('?page=inventory/transactions&return_transaction={$id}');</script>";
    return;
}

ob_start();
item_action_require_admin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    item_action_respond(['success' => false, 'message' => 'Invalid request.'], 405);
}

require_once __DIR__ . '/../includes/return_line.php';   // iisang tuntunin ng Return (isa o marami)

$id      = (int) ($_POST['transaction_id'] ?? 0);
$qtyRaw  = trim((string) ($_POST['quantity_returned'] ?? ''));
$date    = trim((string) ($_POST['date_returned'] ?? ''));
$remarks = trim((string) ($_POST['remarks'] ?? ''));

$old = $id > 0 ? trans_find($conn, $id) : null;
if (!$old) {
    item_action_respond(['success' => false, 'message' => 'Transaction not found. It may have been deleted.'], 404);
}
if (trans_is_returned($old) || $old['action'] === 'returned') {
    item_action_respond(['success' => false, 'message' => 'This item was already returned.'], 409);
}
$max = (int) $old['quantity'];
$errors = [];
if (!preg_match('/^\d+$/', $qtyRaw) || (int) $qtyRaw < 1 || (int) $qtyRaw > $max) {
    $errors[] = "Quantity Returned must be from 1 to {$max}.";
}
if (!item_action_valid_date($date)) { $errors[] = 'Date Returned is not a valid date.'; }
if ($errors) {
    item_action_respond(['success' => false, 'message' => implode(' ', $errors)], 422);
}
$qty    = (int) $qtyRaw;
$itemId = (int) $old['item_id'];
lmr_stock_table($conn);                     // bago ang transaction (DDL = kusang commit)

// Iisang transaction: record + stock
item_action_db_strict(true);
try {
    $conn->begin_transaction();
    $w = return_line_write($conn, $old, $qty, $date, $remarks);
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    item_action_db_strict(false);
    log_system('error', 'sql_error', 'Return item failed: ' . $e->getMessage(), ['transaction_id' => $id], 'database');
    item_action_respond(['success' => false, 'message' => 'Return could not be saved. Please try again.'], 500);
}
item_action_db_strict(false);
$partial = $w['partial'];
$newId   = $w['new_id'];

log_activity('return', 'inventory', 'returned ' . $qty . ' × ' . itsm_log_label($old['item_name'] ?? 'item', $itemId) . " from transaction #{$id}"
    . ($partial ? ' (' . ($max - $qty) . ' still with the user; returned part is #' . $newId . ')' : ''),
    ['transaction_id' => $id, 'item_id' => $itemId, 'quantity' => $qty, 'date_returned' => $date,
     'partial' => $partial, 'returned_transaction_id' => $newId ?: null], 'success');

item_action_respond([
    'success'         => true,
    'message'         => ($old['item_name'] ?? 'Item') . " returned (qty {$qty}). Stock +{$qty}."
                         . ($partial ? ' ' . ($max - $qty) . ' still with the user.' : ''),
    'transaction_id'  => $id,
    'row_html'        => trans_row_html_by_id($conn, $id),
    'extra_rows_html' => $newId ? [trans_row_html_by_id($conn, $newId)] : [],
]);
