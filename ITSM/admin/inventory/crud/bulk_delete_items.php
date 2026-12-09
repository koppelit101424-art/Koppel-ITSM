<?php
/*
 * ============================================================================
 *  BULK DELETE ITEMS (AJAX)
 * ============================================================================
 *  ANO ITO : "Delete" ng mga napiling item sa Inventory table. Parehong
 *            tuntunin ng iisang delete (crud/delete_item.php): hindi ginagalaw
 *            ang item na kasalukuyang naka-issue (hindi pa naibabalik).
 *
 *            ARCHIVE (asset_ledger.php): kapag handa ang asset ledger, ang
 *            Delete ay inililipat sa Archive (is_archived = 1). Buo ang item
 *            at ang buong history niya; puwedeng i-Restore. Ang tunay na
 *            pagbura ay para lang sa naka-Archive na (permanent=1).
 *
 *  GAMIT   : POST index.php?ajax=delete_items   body: item_ids[]=1&item_ids[]=2
 *            (+ permanent=1 mula sa Archive view)
 *            Tinatawag ng assets/js/inventory_bulk.js. Admin lang.
 *
 *  DATA    : item_tb, transaction_tb (para malaman kung naka-issue).
 *            Paalala: naka-CASCADE ang transaction_tb, kaya kasama ring
 *            nabubura ang lumang (naibalik na) transaction history ng item,
 *            gaya ng sa iisang delete.
 *
 *  OUTPUT  : JSON
 *              { success, message, deleted: [ids], skipped: [{id, code, reason}] }
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module)
require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
perm_require($conn, 'assets.delete', true);

/*
 * ----------------------------------------------------------------------------
 *  respond()  -> JSON + HTTP status, tapos hinto
 * ----------------------------------------------------------------------------
 */
function bulk_respond(array $data, int $status = 200): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    bulk_respond(['success' => false, 'message' => 'Invalid request.'], 405);
}

// Admin lang ang may delete (gaya ng right-click menu)
if (($_SESSION['user_type'] ?? '') !== 'admin') {
    bulk_respond(['success' => false, 'message' => 'Only admins can delete items.'], 403);
}

// Mga ID: numero lang, walang doble, max 500 bawat request
$ids = array_values(array_unique(array_filter(
    array_map('intval', (array) ($_POST['item_ids'] ?? [])),
    static fn($id) => $id > 0
)));

if (!$ids) {
    bulk_respond(['success' => false, 'message' => 'No items selected.'], 422);
}
if (count($ids) > 500) {
    bulk_respond(['success' => false, 'message' => 'Too many items at once (max 500).'], 422);
}

$checkIssued = $conn->prepare("
    SELECT 1 FROM transaction_tb
    WHERE item_id = ?
      AND (date_returned IS NULL OR date_returned = '' OR date_returned = '0000-00-00')
    LIMIT 1
");
// ARCHIVE (asset_ledger.php): BAGO ang mga prepare (ang CREATE / ALTER ay kusang nagko-commit)
require_once __DIR__ . '/../includes/asset_ledger.php';
$archiveMode = asset_ready($conn);
$permanent   = $archiveMode && ($_POST['permanent'] ?? '') === '1';

$getCode = $conn->prepare("SELECT * FROM item_tb WHERE item_id = ?");   // kasama ang group_id (item_groups.php)
$delete  = !$archiveMode || $permanent
    ? $conn->prepare("DELETE FROM item_tb WHERE item_id = ?" . ($permanent ? ' AND is_archived = 1' : ''))
    : $conn->prepare("UPDATE item_tb SET is_archived = 1, archived_at = NOW(), archived_by = " . (int) ($_SESSION['user_id'] ?? 0) . " WHERE item_id = ? AND is_archived = 0");

$deleted = [];
$skipped = [];
$touchedGroups = [];   // group_id ng mga nabura (buburahin ang group kapag wala nang unit)
$names   = [];      // item_id => "Pangalan(id)" (para sa log)

foreach ($ids as $id) {
    $getCode->bind_param('i', $id);
    $getCode->execute();
    $codeRow = $getCode->get_result()->fetch_assoc();

    if (!$codeRow) {
        $skipped[] = ['id' => $id, 'code' => '', 'reason' => 'Not found'];
        continue;
    }
    $names[$id] = itsm_log_label($codeRow['name'], $id);

    $checkIssued->bind_param('i', $id);
    $checkIssued->execute();
    if ($checkIssued->get_result()->num_rows > 0) {
        $skipped[] = ['id' => $id, 'code' => $codeRow['item_code'], 'reason' => 'Currently issued'];
        continue;
    }

    $delete->bind_param('i', $id);
    if ($delete->execute() && $delete->affected_rows > 0) {
        $deleted[] = $id;
        // (Archive: nasa group pa rin ang unit, kaya hindi binubura ang group)
        if (!empty($codeRow['group_id']) && (!$archiveMode || $permanent)) $touchedGroups[(int) $codeRow['group_id']] = true;
    } else {
        $skipped[] = ['id' => $id, 'code' => $codeRow['item_code'],
                      'reason' => $permanent ? 'Not in the archive' : ($archiveMode ? 'Already archived' : 'Could not delete')];
    }
}

// GROUP na wala nang laman: burahin din (item_groups.php)
if ($touchedGroups) {
    require_once __DIR__ . '/../includes/item_groups.php';
    foreach (array_keys($touchedGroups) as $gid) item_group_cleanup($conn, $gid);
}

// LOG: aling items ang nabura at alin ang hindi (at bakit)
if ($deleted || $skipped) {
    // "deleted Laptop(488), Mouse(490)"  o  "failed to delete Laptop(488) (Currently issued)"
    $list = static function (array $labels): string {
        return implode(', ', array_slice($labels, 0, 20)) . (count($labels) > 20 ? ', … (' . count($labels) . ' items)' : '');
    };
    $deletedNames = array_values(array_intersect_key($names, array_flip($deleted)));
    $skippedNames = array_map(
        static fn($s) => ($names[$s['id']] ?? itsm_log_label('', $s['id'], 'item')) . ' (' . $s['reason'] . ')',
        $skipped
    );
    $verb = ($archiveMode && !$permanent) ? 'archived' : 'deleted';
    log_activity('delete', 'inventory',
        $deleted
            ? $verb . ' ' . $list($deletedNames) . ($skipped ? '; skipped ' . $list($skippedNames) : '')
            : 'failed to ' . ($verb === 'archived' ? 'archive' : 'delete') . ' ' . $list($skippedNames),
        ['deleted_ids' => $deleted, 'skipped' => $skipped],
        $deleted ? ($skipped ? 'warning' : 'success') : 'warning');
}

$message = count($deleted) . ' item(s) ' . (($archiveMode && !$permanent) ? 'moved to the Archive.' : 'deleted.');
if ($skipped) {
    $message .= ' ' . count($skipped) . ' skipped (e.g. currently issued).';
}

bulk_respond([
    'success' => count($deleted) > 0,
    'message' => $message,
    'deleted' => $deleted,
    'skipped' => $skipped,
]);
