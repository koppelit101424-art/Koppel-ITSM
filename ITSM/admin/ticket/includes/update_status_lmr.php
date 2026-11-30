<?php
/*
 * ============================================================================
 *  CHANGE IT LMR STATUS (AJAX) - isa o marami
 * ============================================================================
 *  ANO ITO : Pinapalitan ang status ng isa o maraming IT LMR request
 *            (Change Status pop-up at bulk action bar sa ticket/requests.php).
 *            Bawat pagbabago ay naka-record sa request_logs.
 *            Rejected / Canceled: ibinabalik sa Assets ang nabawas na stock
 *            (lmr_stock.php). Hindi ito kusang kinukuha ulit kapag ibinalik
 *            sa ibang status (gamitin ang Edit).
 *
 *  GAMIT   : POST index.php?ajax=update_status_lmr
 *              request_ids[] = 5, 9, ...   (o request_id = 5)
 *              status        = pending | proceed request | on stock | closed |
 *                              rejected | canceled
 *              comment       = remarks (optional)
 *
 *  DATA    : request_tb, request_logs
 *
 *  OUTPUT  : JSON { success, message, updated: [ids], rows: [{ id, html }] }
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/lmr_helpers.php';

require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch ng IT LMR)
perm_require($conn, 'aitlmr.status');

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

$ids = (array) ($_POST['request_ids'] ?? ($_POST['request_id'] ?? []));
$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($id) => $id > 0)));

$statuses = lmr_statuses();
$key      = lmr_status_key($_POST['status'] ?? '');
$comment  = trim((string) ($_POST['comment'] ?? ''));

if (!$ids) {
    lmr_json(['success' => false, 'message' => 'No request selected.'], 422);
}
if (count($ids) > 500) {
    lmr_json(['success' => false, 'message' => 'Too many requests at once (max 500).'], 422);
}
if (!isset($statuses[$key])) {
    lmr_json(['success' => false, 'message' => 'Please choose a valid status.'], 422);
}

$label = $statuses[$key]['label'];
$me    = (int) $_SESSION['user_id'];
$rows  = lmr_rows($conn, $ids);

$update = $conn->prepare("UPDATE request_tb
    SET status = ?, closed_date = IF(? = 'closed' AND closed_date IS NULL, NOW(), closed_date)
    WHERE request_id = ?");
$log = $conn->prepare('INSERT INTO request_logs (request_id, changed_by, old_status, new_status, comment) VALUES (?, ?, ?, ?, ?)');

$updated = [];
$labels  = [];
$returnedStock = [];                        // "2 × Laptop" na naibalik sa Assets
$notRetaken    = 0;
$conn->begin_transaction();
try {
    foreach ($rows as $r) {
        $id = (int) $r['request_id'];
        if (lmr_status_key($r['status']) === $key) {
            continue;                       // pareho na: walang babaguhin
        }
        $update->bind_param('ssi', $label, $key, $id);
        if (!$update->execute()) {
            throw new RuntimeException($update->error);
        }

        // Rejected / Canceled: ibalik sa Assets ang nabawas na stock
        if (in_array($key, ['rejected', 'canceled'], true)) {
            $back = lmr_stock_return($conn, $id);
            if ($back) {
                $returnedStock[] = $back . ' × ' . $r['item'];
            }
        } elseif ((int) ($r['stock_taken'] ?? 0) === 0
                  && in_array(lmr_status_key($r['status']), ['rejected', 'canceled'], true)) {
            $notRetaken++;               // dating naibalik: hindi kusang kinukuha ulit
        }

        $old = (string) $r['status'];
        $log->bind_param('iisss', $id, $me, $old, $label, $comment);
        if (!$log->execute()) {
            throw new RuntimeException($log->error);
        }

        $updated[] = $id;
        $labels[]  = $r['lmr_no'] . ' (' . $r['item'] . ')';
    }
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    log_system('error', 'status_failed', 'IT LMR status change failed: ' . $e->getMessage(), [], 'it_lmr');
    lmr_json(['success' => false, 'message' => 'Could not change the status. Nothing was changed — please try again.'], 500);
}

if ($updated) {
    log_activity('status', 'it_lmr',
        'set IT LMR status to "' . $label . '" for ' . implode(', ', array_slice($labels, 0, 20)) . (count($labels) > 20 ? ', … (' . count($labels) . ' items)' : '')
        . ($returnedStock ? '; returned to Assets stock: ' . implode(', ', $returnedStock) : ''),
        ['request_ids' => $updated, 'status' => $label, 'comment' => $comment, 'stock_returned' => $returnedStock], 'success');
}

$missing = count($ids) - count($rows);
$same    = count($rows) - count($updated);

$message = count($updated) . ' request' . (count($updated) === 1 ? '' : 's') . ' set to ' . $label . '.';
if ($same)    $message .= " $same already had this status.";
if ($missing) $message .= " $missing no longer exist" . ($missing === 1 ? 's' : '') . '.';
if ($returnedStock) $message .= ' Returned to Assets stock: ' . implode(', ', array_slice($returnedStock, 0, 5)) . (count($returnedStock) > 5 ? ', …' : '') . '.';
if ($notRetaken)    $message .= ' Stock is not taken again automatically — use Edit and choose "From Assets stock" if needed.';

$out = array_map(static fn($r) => ['id' => (int) $r['request_id'], 'html' => lmr_row_html($r)], lmr_rows($conn, $updated));

lmr_json([
    'success' => (bool) $updated || $same > 0,
    'message' => $message,
    'updated' => $updated,
    'rows'    => $out,
    'assets'  => $returnedStock ? lmr_asset_stock($conn, array_column($rows, 'item')) : null,
]);
