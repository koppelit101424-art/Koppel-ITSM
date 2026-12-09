<?php
include __DIR__ . '/../../../includes/auth.php';
include __DIR__ . '/../../../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module): bawal tingnan -> lock, walang data
require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
if (!perm_allowed($conn, 'assets.delete', true)) {
    echo perm_page_lock('assets.delete', 'this page');
    return;
}

if (!isset($_GET['item_id'])) {
    echo "<script>window.location.href='?page=inventory/all_assets';</script>";
    exit;
}

$item_id = intval($_GET['item_id']);

/* 🔍 Check if item is currently issued (NOT returned) */
$check = $conn->prepare("
    SELECT transaction_id 
    FROM transaction_tb 
    WHERE item_id = ?
    AND (date_returned IS NULL OR date_returned = '' OR date_returned = '0000-00-00')
    LIMIT 1
");
$check->bind_param("i", $item_id);
$check->execute();
$check->store_result();

if ($check->num_rows > 0) {
    // ❌ BLOCK DELETE
    echo "<script>
        alert('Cannot delete item. It is currently issued to a user.');
        window.location.href='?page=inventory/all_assets';
    </script>";
    exit;
}
$check->close();

/* ARCHIVE (asset_ledger.php): ang Delete ay paglipat sa Archive; buo ang history */
require_once __DIR__ . '/../includes/asset_ledger.php';
if (asset_ready($conn)) {
    $uidA = (int) ($_SESSION['user_id'] ?? 0);
    $stmt = $conn->prepare("UPDATE item_tb SET is_archived = 1, archived_at = NOW(), archived_by = ? WHERE item_id = ?");
    $stmt->bind_param("ii", $uidA, $item_id);
    $stmt->execute();
    $stmt->close();
    echo "<script>
        alert('Item moved to the Archive.');
        window.location.href='?page=inventory/all_assets';
    </script>";
    exit;
}

/* ✅ Safe to delete */
require_once __DIR__ . '/../includes/item_groups.php';
$delGroup = null;
if (item_groups_ready($conn)) {
    $g = $conn->prepare("SELECT group_id FROM item_tb WHERE item_id = ?");
    $g->bind_param("i", $item_id);
    $g->execute();
    $delGroup = (int) ($g->get_result()->fetch_row()[0] ?? 0) ?: null;
    $g->close();
}
$stmt = $conn->prepare("DELETE FROM item_tb WHERE item_id = ?");
$stmt->bind_param("i", $item_id);
$stmt->execute();
$stmt->close();
item_group_cleanup($conn, $delGroup);   // group na wala nang unit: burahin din

echo "<script>
    alert('Item deleted successfully.');
    window.location.href='?page=inventory/all_assets';
</script>";

$conn->close();
?>