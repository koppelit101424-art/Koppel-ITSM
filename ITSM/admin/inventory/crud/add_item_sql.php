<?php
/*
 * ============================================================================
 *  ADD ITEM SQL (luma: isang item mula sa form)
 * ============================================================================
 *  ANO ITO : Sine-save ang isang item mula sa $_POST. Ginagamit ng
 *            crud/add_item.php (AJAX), crud/copy_item.php at
 *            crud/add_item_w_scanner.php. Ang mismong insert (code, QR,
 *            specs) ay nasa includes/item_insert.php.
 *
 *            GROUP: kapag may group na ng parehong Item Type at Item name
 *            (hal. "Keyboard"), doon kusang isasama ang bagong item.
 *
 *  GAMIT   : include 'add_item_sql.php';
 *            Bago i-include: $addItemReturnOnSuccess = true  -> walang redirect
 *
 *  DATA    : $_POST: name, brand, model, serial_number, description, quantity,
 *            date_received, type_id, cpu ... comp_name
 *  OUTPUT  : $type_result (para sa dropdown ng form), $message (error),
 *            $savedItemId / $savedItemCode (AJAX), o redirect sa All Assets
 * ============================================================================
 */
$message = "";

// ===== Item types (para sa dropdown ng form) =====
$type_result = $conn->query("SELECT type_id, type_name FROM item_type ORDER BY type_name ASC");

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    require_once __DIR__ . '/../includes/item_groups.php';
    require_once __DIR__ . '/../includes/item_insert.php';
    item_purchased_ready($conn);

    $name   = trim((string) ($_POST['name'] ?? ''));
    $typeId = (int) ($_POST['type_id'] ?? 0);

    // Kusang group: may group na ng ganitong item -> doon isama
    $groupId = null;
    if (item_groups_ready($conn) && $name !== '' && $typeId > 0 && ($g = item_group_find($conn, $typeId, $name))) {
        $groupId = (int) $g['group_id'];
        $name    = $g['group_name'];                 // pareho ang baybay ng group
    }

    $specs = [];
    foreach (['cpu', 'ram', 'rom', 'motherboard', 'os', 'key', 'antivirus', 'comp_name'] as $k) {
        $specs[$k] = $_POST[$k] ?? '';
    }

    $res = item_insert($conn, [
        'name'          => $name,
        'brand'         => $_POST['brand'] ?? '',
        'model'         => $_POST['model'] ?? '',
        'serial'        => $_POST['serial_number'] ?? '',
        'description'   => $_POST['description'] ?? '',
        'quantity'      => (int) ($_POST['quantity'] ?? 1),
        'date_received' => $_POST['date_received'] ?? date('Y-m-d'),
        'date_purchased'=> item_purchased_valid($_POST['date_purchased'] ?? '') ? trim((string) ($_POST['date_purchased'] ?? '')) : '',
        'type_id'       => $typeId,
        'group_id'      => $groupId,
        'specs'         => $specs,
    ]);

    if (!$res['ok']) {
        $message = "❌ " . $res['error'];
        return;
    }

    $item_id   = $res['item_id'];
    $item_code = $res['item_code'];

    /*
     * AJAX save (crud/add_item.php naka-set ang $addItemReturnOnSuccess):
     * bumalik lang na may $item_id at $item_code, walang redirect.
     * Ang copy_item.php ay hindi nagse-set nito, kaya redirect pa rin doon.
     */
    if (!empty($addItemReturnOnSuccess)) {
        $savedItemId   = $item_id;
        $savedItemCode = $item_code;
        return;
    }

    echo "<script>
        window.location.href='?page=inventory/all_assets&msg=" . urlencode("Item added successfully! Code: $item_code") . "';
    </script>";
    exit();
}
?>
