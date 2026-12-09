<?php
/*
 * ============================================================================
 *  RETURN ITEMS (ilang item ng isang issuance nang sabay) - AJAX SAVE
 * ============================================================================
 *  ANO ITO : "Return items" pop-up sa Issuance page (right-click sa issuance
 *            o sa item nito). Bawat napiling item ay dumadaan sa parehong
 *            tuntunin ng isahang Return (includes/return_line.php): buong
 *            balik, o hinahati kapag bahagya lang. Lahat o wala.
 *
 *  GAMIT   : POST index.php?ajax=return_items   (admin lang)
 *              date_returned, remarks (isang beses: sa issuance -> return_remarks)
 *              lines[i][transaction_id|quantity]
 *
 *  DATA    : transaction_tb, item_tb.quantity, request_issue_tb
 *  OUTPUT  : JSON { success, message, issuance_id, returned_ids: [...] }
 *            error -> { success: false, message, line }  (404/409/422/500)
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/../../../shared/helpers/permissions.php';
perm_require($conn, 'assets.return', true);            // pareho ng return_item.php
require_once __DIR__ . '/../includes/item_action_helpers.php';
require_once __DIR__ . '/../includes/return_line.php';
require_once __DIR__ . '/../../ticket/includes/lmr_helpers.php';

ob_start();
item_action_require_admin();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    item_action_respond(['success' => false, 'message' => 'Invalid request.'], 405);
}

$date    = trim((string) ($_POST['date_returned'] ?? ''));
$remarks = trim((string) ($_POST['remarks'] ?? ''));
$lines   = [];
foreach ((array) ($_POST['lines'] ?? []) as $l) {
    if (!is_array($l) || (int) ($l['transaction_id'] ?? 0) <= 0) continue;
    $lines[] = ['id' => (int) $l['transaction_id'], 'qty' => trim((string) ($l['quantity'] ?? ''))];
}
if (!item_action_valid_date($date)) {
    item_action_respond(['success' => false, 'message' => 'Date Returned is not a valid date.'], 422);
}
if (!$lines) {
    item_action_respond(['success' => false, 'message' => 'Choose at least one item to return.'], 422);
}

/* ---------- I-CHECK lahat muna ---------- */
$olds = [];
$seen = [];
foreach ($lines as $i => $l) {
    if (isset($seen[$l['id']])) continue;              // dobleng linya: isang beses lang
    $seen[$l['id']] = true;
    if (!preg_match('/^\d+$/', $l['qty'])) {
        item_action_respond(['success' => false, 'line' => $i, 'message' => 'Line ' . ($i + 1) . ': Quantity Returned must be a number.'], 422);
    }
    try {
        $olds[] = [return_line_check($conn, $l['id'], (int) $l['qty']), (int) $l['qty']];
    } catch (ReturnLineError $e) {
        item_action_respond(['success' => false, 'line' => $i, 'message' => $e->getMessage()], $e->getCode() ?: 422);
    }
}
$users = array_unique(array_map(static fn($o) => (int) $o[0]['user_id'], $olds));
// Iisang issuance ang lahat -> ang remarks ay sa issuance (isang beses), hindi sa bawat item
$issIds = array_unique(array_map(static fn($o) => (int) ($o[0]['issuance_id'] ?? 0), $olds));
$oneIss = count($issIds) === 1 && $issIds[0] > 0 ? $issIds[0] : 0;
if (count($users) > 1) {
    item_action_respond(['success' => false, 'message' => 'All items must be from the same user.'], 422);
}

/* ---------- I-SAVE (iisang transaction) ---------- */
lmr_stock_table($conn);                                // DDL bago ang transaction
$done = [];
item_action_db_strict(true);
try {
    $conn->begin_transaction();
    foreach ($olds as [$old, $qty]) {
        $done[] = [$old, $qty, return_line_write($conn, $old, $qty, $date, $oneIss ? '' : $remarks, $remarks)];
    }
    if ($oneIss) issuance_add_return_remarks($conn, $oneIss, $date, $remarks);
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    item_action_db_strict(false);
    log_system('error', 'sql_error', 'Return items failed: ' . $e->getMessage(), ['lines' => count($olds)], 'database');
    item_action_respond(['success' => false, 'message' => 'Return could not be saved. Nothing was saved; please try again.'], 500);
}
item_action_db_strict(false);

/* ---------- LOG AT SAGOT ---------- */
$labels = [];
$returnedIds = [];
$issuanceId = null;
foreach ($done as [$old, $qty, $w]) {
    $labels[] = $qty . ' × ' . itsm_log_label($old['item_name'] ?? 'item', (int) $old['item_id'])
              . ($w['partial'] ? ' (' . $w['left'] . ' still with the user)' : '');
    $returnedIds[] = $w['new_id'] ?: (int) $old['transaction_id'];
    $issuanceId ??= ((int) ($old['issuance_id'] ?? 0) ?: null);
}
$n = count($done);
log_activity('return', 'inventory', 'returned ' . implode(', ', array_slice($labels, 0, 15)) . ($n > 15 ? ', … (' . $n . ' items)' : ''),
    ['transaction_ids' => array_map(static fn($d) => (int) $d[0]['transaction_id'], $done), 'returned_ids' => $returnedIds,
     'issuance_id' => $issuanceId, 'date_returned' => $date], 'success');

item_action_respond([
    'success'      => true,
    'message'      => ($n === 1 ? '1 item' : "$n items") . ' returned. Stock updated.',
    'issuance_id'  => $issuanceId,
    'returned_ids' => $returnedIds,
]);
