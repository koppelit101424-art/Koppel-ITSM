<?php
/*
 * ============================================================================
 *  DELETE IT LMR (AJAX) - isa o marami
 * ============================================================================
 *  ANO ITO : Binubura ang mga napiling IT LMR request (right-click / ⋮
 *            Delete, at Delete sa bulk action bar ng ticket/requests.php).
 *            Pumapalit sa lumang crud/delete_request.php (GET link na
 *            tahimik na walang binubura kapag hindi ikaw ang gumawa).
 *
 *            Sino ang pwede:  admin       -> kahit anong request
 *                             agent/manager -> sariling gawa lang
 *            Ang hindi pwede ay nilalaktawan at sinasabi sa sagot.
 *
 *  GAMIT   : POST index.php?ajax=delete_requests   body: request_ids[]=5&request_ids[]=9
 *
 *  DATA    : request_tb, request_logs (binubura rin ang history ng status).
 *            Ang request_recommendations ay kusang nabubura (ON DELETE CASCADE).
 *
 *            Ibinabalik muna sa Assets ang stock na nabawas ng request.
 *
 *  OUTPUT  : JSON { success, message, deleted: [ids], skipped: [{ id, lmr_no, reason }],
 *                   assets: { items, descs } | null }
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/../includes/lmr_helpers.php';

require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch ng IT LMR)
perm_require($conn, 'aitlmr.delete');

// Dapat naka-login (hindi sapat ang auth.php kapag may ?page=login sa URL)
if (empty($_SESSION['user_id'])) {
    lmr_json(['success' => false, 'message' => 'Your session has expired. Please log in again.'], 401);
}

// Siguraduhing may request_stock_tb BAGO ang anumang transaction (ang
// CREATE TABLE ay kusang nagko-commit)
lmr_stock_table($conn);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    lmr_json(['success' => false, 'message' => 'Invalid request.'], 405);
}

$ids = array_values(array_unique(array_filter(
    array_map('intval', (array) ($_POST['request_ids'] ?? [])),
    static fn($id) => $id > 0
)));

if (!$ids) {
    lmr_json(['success' => false, 'message' => 'No request selected.'], 422);
}
if (count($ids) > 500) {
    lmr_json(['success' => false, 'message' => 'Too many requests at once (max 500).'], 422);
}

$rows = [];
foreach (lmr_rows($conn, $ids) as $r) {
    $rows[(int) $r['request_id']] = $r;
}

$deleted = [];
$skipped = [];
$labels  = [];
$returnedStock = [];

$delLogs = $conn->prepare('DELETE FROM request_logs WHERE request_id = ?');
$delLink = $conn->prepare('DELETE FROM request_issue_tb WHERE request_id = ?');   // link lang; buo pa ang Issuance
$delReq  = $conn->prepare('DELETE FROM request_tb WHERE request_id = ?');

foreach ($ids as $id) {
    $r = $rows[$id] ?? null;
    if (!$r) {
        $deleted[] = $id;           // wala na: alisin na rin sa table ng browser
        continue;
    }
    if (!lmr_can_delete($r)) {
        $skipped[] = ['id' => $id, 'lmr_no' => $r['lmr_no'], 'reason' => 'Only admins can delete LMRs created by others'];
        continue;
    }

    $conn->begin_transaction();
    try {
        // Ibalik muna sa Assets ang nabawas na stock
        $back = lmr_stock_return($conn, $id);
        if ($back) {
            $returnedStock[] = $back . ' × ' . $r['item'];
        }
        $delLogs->bind_param('i', $id);
        if (!$delLogs->execute()) {
            throw new RuntimeException($delLogs->error);
        }
        $delLink->bind_param('i', $id);
        if (!$delLink->execute()) {
            throw new RuntimeException($delLink->error);
        }
        $delReq->bind_param('i', $id);
        if (!$delReq->execute()) {
            throw new RuntimeException($delReq->error);
        }
        $conn->commit();
        $deleted[] = $id;
        $labels[]  = $r['lmr_no'] . ' (' . $r['item'] . ')';
    } catch (Throwable $e) {
        $conn->rollback();
        $skipped[] = ['id' => $id, 'lmr_no' => $r['lmr_no'], 'reason' => 'Could not delete'];
        log_system('error', 'delete_failed', 'Delete IT LMR #' . $id . ' failed: ' . $e->getMessage(), [], 'it_lmr');
    }
}

if ($labels || $skipped) {
    $list = static fn(array $l) => implode(', ', array_slice($l, 0, 20)) . (count($l) > 20 ? ', … (' . count($l) . ' items)' : '');
    log_activity('delete', 'it_lmr',
        $labels
            ? 'deleted IT LMR ' . $list($labels) . ($skipped ? '; skipped ' . count($skipped) : '')
              . ($returnedStock ? '; returned to Assets stock: ' . $list($returnedStock) : '')
            : 'failed to delete ' . count($skipped) . ' IT LMR request(s)',
        ['deleted_ids' => $deleted, 'skipped' => $skipped],
        $labels ? ($skipped ? 'warning' : 'success') : 'warning');
}

$n = count($deleted);
$message = $n . ' request' . ($n === 1 ? '' : 's') . ' deleted.';
if ($skipped) {
    $message .= ' ' . count($skipped) . ' skipped: ' . $skipped[0]['reason'] . '.';
}
if ($returnedStock) {
    $message .= ' Returned to Assets stock: ' . implode(', ', array_slice($returnedStock, 0, 5)) . (count($returnedStock) > 5 ? ', …' : '') . '.';
}

lmr_json([
    'success' => $n > 0,
    'message' => $message,
    'deleted' => $deleted,
    'skipped' => $skipped,
    'assets'  => $returnedStock ? lmr_asset_stock($conn, array_column($rows, 'item')) : null,
], $n > 0 ? 200 : 403);
