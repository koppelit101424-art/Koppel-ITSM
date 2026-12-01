<?php
/*
 * ============================================================================
 *  EDIT ISSUANCE (buong issuance, hindi bawat item) - AJAX SAVE
 * ============================================================================
 *  ANO ITO : Ang pag-edit ng issuance ay sa issuance mismo (iisang form):
 *              - Issue / Borrow      -> header + lahat ng item na hawak pa ng user
 *              - Date Issued         -> header + lahat ng item (oras ay hindi binabago)
 *              - Reason (Issue lang) -> iisang reason ng issuance
 *              - Remarks             -> iisang remarks (additional info) ng issuance
 *              - Qty ng bawat item na hawak pa -> gumagalaw ang stock gaya ng
 *                dating Edit (dagdag = bawas sa stock; bawas = balik sa stock)
 *            Ang naibalik na ay hindi na binabago dito. Lahat o wala.
 *
 *  GAMIT   : POST index.php?ajax=update_issuance   (admin lang)
 *              issuance_id, action (issued|borrowed), action_date (YYYY-MM-DD),
 *              reason, remarks, lines[i][transaction_id|quantity]
 *
 *  DATA    : issuance_tb, transaction_tb, item_tb.quantity
 *  OUTPUT  : JSON { success, message, issuance_id }
 *            error -> { success: false, message, line }  (404/409/422/500)
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/../../../shared/helpers/permissions.php';
perm_require($conn, 'tx.edit', true);                  // pareho ng Edit sa right-click menu
require_once __DIR__ . '/../includes/item_action_helpers.php';
require_once __DIR__ . '/../includes/trans_row.php';
require_once __DIR__ . '/../includes/issuance_helpers.php';

ob_start();
item_action_require_admin();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    item_action_respond(['success' => false, 'message' => 'Invalid request.'], 405);
}

$id  = (int) ($_POST['issuance_id'] ?? 0);
$hdr = issuance_ready($conn) && $id > 0 ? issuance_get($conn, $id) : null;
if (!$hdr) {
    item_action_respond(['success' => false, 'message' => 'Issuance not found. It may have been deleted.'], 404);
}
$action  = (string) ($_POST['action'] ?? '');
$date    = trim((string) ($_POST['action_date'] ?? ''));
$remarks = trim((string) ($_POST['remarks'] ?? ''));

// Reason: walang ipinadala = dati pa rin; Borrow = walang reason
$reasonOk = issuance_reason_ready($conn);              // bago ang transaction (ALTER = kusang commit)
$reason   = issuance_reason_post() ?: (string) ($hdr['reason'] ?? '');
if ($action === 'borrowed') $reason = '';

$errors = [];
if (!in_array($action, ['issued', 'borrowed'], true)) $errors[] = 'Please choose Issue or Borrow.';
if (!item_action_valid_date($date)) $errors[] = 'Date is not a valid date.';
if ($errors) item_action_respond(['success' => false, 'message' => implode(' ', $errors)], 422);

// Mga item ng issuance
$st = $conn->prepare('SELECT t.*, i.name AS item_name, i.item_code FROM transaction_tb t LEFT JOIN item_tb i ON i.item_id = t.item_id
                       WHERE t.issuance_id = ? ORDER BY t.transaction_id');
$st->bind_param('i', $id);
$st->execute();
$rows = [];
foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) $rows[(int) $r['transaction_id']] = $r;

// Bagong qty ng mga item na hawak pa
$newQty = [];
foreach ((array) ($_POST['lines'] ?? []) as $i => $l) {
    $tid = (int) ($l['transaction_id'] ?? 0);
    $raw = trim((string) ($l['quantity'] ?? ''));
    if (!isset($rows[$tid])) {
        item_action_respond(['success' => false, 'line' => $i, 'message' => 'An item does not belong to this issuance. Please reload the page.'], 422);
    }
    $r = $rows[$tid];
    $open = $r['action'] !== 'returned' && !trans_is_returned($r);
    if (!$open) continue;                                   // naibalik na: hindi binabago
    if (!preg_match('/^\d+$/', $raw) || (int) $raw < 1) {
        item_action_respond(['success' => false, 'line' => $i, 'message' => ($r['item_name'] ?? 'Item') . ': Quantity must be 1 or more (use Return for items given back).'], 422);
    }
    $newQty[$tid] = (int) $raw;
}

/* ---------- I-SAVE (iisang transaction) ---------- */
$stockMoves = [];
item_action_db_strict(true);
try {
    $conn->begin_transaction();

    // Header: Issue/Borrow, petsa (oras ay dati pa rin), remarks
    $time = substr((string) $hdr['action_date'], 11, 8) ?: '00:00:00';
    $when = $date . ' ' . $time;
    $s = $conn->prepare('UPDATE issuance_tb SET action = ?, action_date = ?, remarks = ? WHERE issuance_id = ?');
    $s->bind_param('sssi', $action, $when, $remarks, $id);
    $s->execute();
    $s->close();
    if ($reasonOk) {
        $s = $conn->prepare("UPDATE issuance_tb SET reason = NULLIF(?, '') WHERE issuance_id = ?");
        $s->bind_param('si', $reason, $id);
        $s->execute();
        $s->close();
    }

    // Petsa ng LAHAT ng item (date_returned ay hindi gagalaw: ON UPDATE)
    $s = $conn->prepare("UPDATE transaction_tb SET action_date = CONCAT(?, ' ', TIME(action_date)), date_returned = date_returned WHERE issuance_id = ?");
    $s->bind_param('si', $date, $id);
    $s->execute();
    $s->close();

    foreach ($newQty as $tid => $qty) {
        $r = $rows[$tid];
        $delta  = $qty - (int) $r['quantity'];             // + = bawas sa stock, - = balik sa stock
        $itemId = (int) $r['item_id'];
        if ($delta > 0) {
            $s = $conn->prepare('UPDATE item_tb SET quantity = quantity - ? WHERE item_id = ? AND quantity >= ?');
            $s->bind_param('iii', $delta, $itemId, $delta);
            $s->execute();
            $ok = $s->affected_rows === 1;
            $s->close();
            if (!$ok) {
                $fresh = item_action_find($conn, $itemId);
                throw new RangeException(($r['item_name'] ?? 'Item') . ' (' . ($r['item_code'] ?? '') . '): not enough stock to add '
                    . $delta . '. Only ' . (int) ($fresh['quantity'] ?? 0) . ' left in Assets.');
            }
        } elseif ($delta < 0) {
            $back = -$delta;
            $s = $conn->prepare('UPDATE item_tb SET quantity = quantity + ? WHERE item_id = ?');
            $s->bind_param('ii', $back, $itemId);
            $s->execute();
            $s->close();
        }
        if ($delta) $stockMoves[$r['item_code'] ?? $itemId] = -$delta;

        $s = $conn->prepare('UPDATE transaction_tb SET action = ?, quantity = ?, date_returned = date_returned WHERE transaction_id = ?');
        $s->bind_param('sii', $action, $qty, $tid);
        $s->execute();
        $s->close();
    }

    $conn->commit();
} catch (RangeException $e) {
    $conn->rollback();
    item_action_db_strict(false);
    item_action_respond(['success' => false, 'message' => $e->getMessage()], 409);
} catch (Throwable $e) {
    $conn->rollback();
    item_action_db_strict(false);
    log_system('error', 'sql_error', 'Edit issuance failed: ' . $e->getMessage(), ['issuance_id' => $id], 'database');
    item_action_respond(['success' => false, 'message' => 'Issuance could not be saved. Nothing was changed; please try again.'], 500);
}
item_action_db_strict(false);

/* ---------- LOG AT SAGOT ---------- */
$changes = [];
if ($hdr['action'] !== $action) $changes['action'] = ['from' => $hdr['action'], 'to' => $action];
if (substr((string) $hdr['action_date'], 0, 10) !== $date) $changes['date'] = ['from' => substr((string) $hdr['action_date'], 0, 10), 'to' => $date];
if ((string) ($hdr['reason'] ?? '') !== $reason) $changes['reason'] = ['from' => issuance_reason_label($hdr['reason'] ?? ''), 'to' => issuance_reason_label($reason)];
if ((string) $hdr['remarks'] !== $remarks) $changes['remarks'] = ['from' => $hdr['remarks'], 'to' => $remarks];
foreach ($newQty as $tid => $qty) {
    if ((int) $rows[$tid]['quantity'] !== $qty) $changes['qty #' . $tid] = ['from' => (int) $rows[$tid]['quantity'], 'to' => $qty];
}
log_activity('edit', 'inventory', 'updated issuance ' . $hdr['issuance_no'] . ' (' . count($rows) . ' items)',
    ['issuance_id' => $id, 'changes' => $changes ?: 'no changes', 'stock_change' => $stockMoves], 'success');

item_action_respond([
    'success'     => true,
    'message'     => $hdr['issuance_no'] . ' updated.' . ($stockMoves ? ' Stock updated in Assets.' : ''),
    'issuance_id' => $id,
]);
