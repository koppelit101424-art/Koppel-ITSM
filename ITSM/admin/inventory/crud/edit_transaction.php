<?php
/*
 * ============================================================================
 *  EDIT TRANSACTION - AJAX SAVE
 * ============================================================================
 *  ANO ITO : Sine-save ang "Edit Transaction" pop-up sa Issuance page nang
 *            hindi nagre-reload. Parehong tuntunin ng dating form:
 *              - Reason (Issue; optional sa lumang record), Remarks (additional info), Action (issued/borrowed/returned), Quantity
 *              - Kapag ginawang "returned" at wala pang petsa ng balik,
 *                ngayong araw ang petsa
 *            Stock (item_tb.quantity) ay laging sumusunod:
 *              hawak ng user = issued/borrowed na hindi pa naibabalik
 *              hal. issued 2 -> returned  : stock +2
 *                   issued 2 -> issued 3  : stock -1 (bawal kapag kulang)
 *                   returned -> issued    : stock -qty (bawal kapag kulang)
 *            Ibinalik sa issued/borrowed: binubura ang petsa ng balik.
 *
 *  GAMIT   : POST index.php?ajax=update_transaction   (admin lang)
 *              transaction_id, reason, remarks, action, quantity
 *            GET  ?page=inventory/crud/edit_transaction&id=5 -> lumang link:
 *                 bubuksan ang Issuance at ang Edit pop-up
 *
 *  DATA    : transaction_tb, item_tb.quantity
 *
 *  OUTPUT  : JSON { success, message, transaction_id, row_html }
 *                 { success: false, message }  (403/404/405/422/500)
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module)
require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
perm_require($conn, 'tx.edit', true);
require_once __DIR__ . '/../includes/item_action_helpers.php';
require_once __DIR__ . '/../includes/trans_row.php';
require_once __DIR__ . '/../includes/issuance_helpers.php';

// Lumang link (GET): ilipat sa Issuance at buksan ang pop-up
if (($_GET['ajax'] ?? '') !== 'update_transaction') {
    $id = (int) ($_GET['id'] ?? 0);
    echo "<script>location.replace('?page=inventory/transactions&edit_transaction={$id}');</script>";
    return;
}

ob_start();
item_action_require_admin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    item_action_respond(['success' => false, 'message' => 'Invalid request.'], 405);
}

$id  = (int) ($_POST['transaction_id'] ?? 0);
$old = $id > 0 ? trans_find($conn, $id) : null;
if (!$old) {
    item_action_respond(['success' => false, 'message' => 'Transaction not found. It may have been deleted.'], 404);
}

$remarks     = trim((string) ($_POST['remarks'] ?? ''));
$action      = (string) ($_POST['action'] ?? '');
$quantityRaw = trim((string) ($_POST['quantity'] ?? ''));

$errors = [];
if (!in_array($action, ['issued', 'borrowed', 'returned'], true)) { $errors[] = 'Please choose an Action.'; }
if (!preg_match('/^\d+$/', $quantityRaw) || (int) $quantityRaw < 1) { $errors[] = 'Quantity must be 1 or more.'; }
if ($errors) {
    item_action_respond(['success' => false, 'message' => implode(' ', $errors)], 422);
}
$quantity = (int) $quantityRaw;

// Reason: walang ipinadala = dati pa rin; Borrow = walang reason
$reasonOk = issuance_reason_ready($conn);          // bago ang transaction (ALTER = kusang commit)
$reason   = issuance_reason_post() ?: (string) ($old['reason'] ?? '');
if ($action === 'borrowed') $reason = '';

// Petsa ng balik: dati pa rin (hal. "0000-00-00 00:00:00" = hindi pa naibabalik;
// NOT NULL ang column), maliban kung ginawang "returned" at wala pang petsa
$dateReturned = (string) $old['date_returned'];
if ($action === 'returned' && !trans_is_returned($old)) {
    $dateReturned = date('Y-m-d');                 // parehong dati: petsa lang
}
if ($action !== 'returned') {
    $dateReturned = '0000-00-00 00:00:00';         // hawak ulit ng user: hindi pa naibabalik
}

// Ilan ang hawak ng user bago at pagkatapos -> galaw ng stock
$heldBefore = ($old['action'] !== 'returned' && !trans_is_returned($old)) ? (int) $old['quantity'] : 0;
$heldAfter  = $action !== 'returned' ? $quantity : 0;
$delta      = $heldAfter - $heldBefore;           // + = bawas sa stock, - = balik sa stock
$itemId     = (int) $old['item_id'];

item_action_db_strict(true);
try {
    $conn->begin_transaction();

    if ($delta > 0) {
        $stmt = $conn->prepare('UPDATE item_tb SET quantity = quantity - ? WHERE item_id = ? AND quantity >= ?');
        $stmt->bind_param('iii', $delta, $itemId, $delta);
        $stmt->execute();
        $ok = $stmt->affected_rows === 1;
        $stmt->close();
        if (!$ok) {
            $conn->rollback();
            item_action_db_strict(false);
            $fresh = item_action_find($conn, $itemId);
            item_action_respond(['success' => false,
                'message' => 'Not enough stock for this change. Only ' . (int) ($fresh['quantity'] ?? 0) . ' left in Assets.'], 409);
        }
    } elseif ($delta < 0) {
        $back = -$delta;
        $stmt = $conn->prepare('UPDATE item_tb SET quantity = quantity + ? WHERE item_id = ?');
        $stmt->bind_param('ii', $back, $itemId);
        $stmt->execute();
        $stmt->close();
    }

    $stmt = $conn->prepare('UPDATE transaction_tb SET remarks = ?, action = ?, quantity = ?, date_returned = ? WHERE transaction_id = ?');
    $stmt->bind_param('ssisi', $remarks, $action, $quantity, $dateReturned, $id);
    $stmt->execute();
    $stmt->close();
    if ($reasonOk) {
        $stmt = $conn->prepare("UPDATE transaction_tb SET reason = NULLIF(?, ''), date_returned = date_returned WHERE transaction_id = ?");
        $stmt->bind_param('si', $reason, $id);
        $stmt->execute();
        $stmt->close();
    }

    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    item_action_db_strict(false);
    log_system('error', 'sql_error', 'Edit transaction failed: ' . $e->getMessage(), ['transaction_id' => $id], 'database');
    item_action_respond(['success' => false, 'message' => 'Transaction could not be saved. Please try again.'], 500);
}
item_action_db_strict(false);

// Log: ano ang binago
$changes = [];
foreach (['reason' => $reason, 'remarks' => $remarks, 'action' => $action, 'quantity' => $quantity] as $field => $new) {
    if ((string) ($old[$field] ?? '') !== (string) $new) {
        $changes[$field] = ['from' => $old[$field] ?? null, 'to' => $new];
    }
}
log_activity('edit', 'inventory', 'updated transaction #' . $id . ' (' . ($old['item_name'] ?? 'item') . ')',
    ['transaction_id' => $id, 'changes' => $changes ?: 'no changes', 'stock_change' => -$delta], 'success');

item_action_respond([
    'success'        => true,
    'message'        => "Transaction #{$id} updated." . ($delta < 0 ? ' Stock +' . (-$delta) . '.' : ($delta > 0 ? " Stock -{$delta}." : '')),
    'transaction_id' => $id,
    'row_html'       => trans_row_html_by_id($conn, $id),
]);
