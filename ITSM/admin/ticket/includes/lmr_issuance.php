<?php
/*
 * ============================================================================
 *  IT LMR - LINK / UNLINK ISSUANCE (AJAX)
 * ============================================================================
 *  ANO ITO : Para sa mga LMR item na in-issue sa Assets (right-click > Issue)
 *            nang hindi pa naka-link: ikabit ang Issuance sa LMR item, o
 *            tanggalin ang maling link. Ginagamit ng Details pop-up ng
 *            IT LMR (ticket/requests.php).
 *            Link: kapag may reserba pa ang LMR sa stock, ibinabalik ito
 *            (hanggang sa dami ng issuance) para hindi doble ang bawas.
 *            Unlink: link lang ang tinatanggal; walang galaw sa stock.
 *
 *  GAMIT   : POST ?ajax=lmr_issuance  action=link   request_id, transaction_id
 *            POST ?ajax=lmr_issuance  action=unlink request_id, transaction_id
 *
 *  DATA    : request_issue_tb, transaction_tb, request_stock_tb
 *
 *  OUTPUT  : JSON { success, message, rows: [{ id, html }], assets }
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/lmr_helpers.php';

require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch ng IT LMR)
perm_require($conn, 'aitlmr.issuance');

if (empty($_SESSION['user_id'])) {
    lmr_json(['success' => false, 'message' => 'Your session has expired. Please log in again.'], 401);
}
lmr_stock_table($conn);                 // bago ang transaction (DDL = kusang commit)

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    lmr_json(['success' => false, 'message' => 'Invalid request.'], 405);
}

$action = (string) ($_POST['action'] ?? '');
$reqId  = (int) ($_POST['request_id'] ?? 0);
$trnId  = (int) ($_POST['transaction_id'] ?? 0);

$req = lmr_rows($conn, [$reqId])[0] ?? null;
if (!$req) {
    lmr_json(['success' => false, 'message' => 'This request no longer exists. Please reload the page.'], 404);
}

$st = $conn->prepare("SELECT t.transaction_id, t.item_id, t.user_id, t.action, t.quantity, i.name
                      FROM transaction_tb t LEFT JOIN item_tb i ON i.item_id = t.item_id
                      WHERE t.transaction_id = ?");
$st->bind_param('i', $trnId);
$st->execute();
$trn = $st->get_result()->fetch_assoc();
if (!$trn || $trn['action'] !== 'issued') {
    lmr_json(['success' => false, 'message' => 'That issuance was not found.'], 404);
}

$label = $req['lmr_no'] . ' (' . $req['item'] . ')';
$released = [];

if ($action === 'link') {
    $conn->begin_transaction();
    try {
        if (!lmr_link_issue($conn, $reqId, $trnId)) {
            $conn->rollback();
            lmr_json(['success' => false, 'message' => 'Issuance #' . $trnId . ' is already linked to another LMR item.'], 409);
        }
        // May reserba pa: ibalik (hanggang sa dami ng issuance)
        $released = lmr_stock_release($conn, $reqId, (int) $trn['quantity'], (int) $trn['item_id']);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        log_system('error', 'link_failed', 'Link issuance #' . $trnId . ' to IT LMR #' . $reqId . ' failed: ' . $e->getMessage(), [], 'it_lmr');
        lmr_json(['success' => false, 'message' => 'Could not link. Please try again.'], 500);
    }
    $back = array_sum($released);
    log_activity('update', 'it_lmr', 'linked issuance #' . $trnId . ' (' . $trn['quantity'] . ' × ' . $trn['name'] . ') to IT LMR ' . $label
        . ($back ? "; released $back reserved" : ''),
        ['request_id' => $reqId, 'transaction_id' => $trnId, 'released' => $released], 'success');
    $message = 'Issuance #' . $trnId . ' linked to ' . $label . '.' . ($back ? " $back reserved returned to Assets (no double deduction)." : '');
} elseif ($action === 'unlink') {
    $st = $conn->prepare('DELETE FROM request_issue_tb WHERE request_id = ? AND transaction_id = ?');
    $st->bind_param('ii', $reqId, $trnId);
    $st->execute();
    if ($st->affected_rows < 1) {
        lmr_json(['success' => false, 'message' => 'That issuance is not linked to this item.'], 404);
    }
    log_activity('update', 'it_lmr', 'unlinked issuance #' . $trnId . ' from IT LMR ' . $label,
        ['request_id' => $reqId, 'transaction_id' => $trnId], 'success');
    $message = 'Issuance #' . $trnId . ' unlinked from ' . $label . '.';
} else {
    lmr_json(['success' => false, 'message' => 'Invalid action.'], 422);
}

$row = lmr_rows($conn, [$reqId])[0];
lmr_json([
    'success' => true,
    'message' => $message,
    'rows'    => [['id' => $reqId, 'html' => lmr_row_html($row)]],
    'assets'  => $released ? lmr_asset_stock($conn, [$req['item'], $trn['name']]) : null,
]);
