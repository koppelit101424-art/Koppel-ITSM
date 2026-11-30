<?php
/*
 * ============================================================================
 *  ADD ITEM - AJAX SAVE
 * ============================================================================
 *  ANO ITO : Sine-save ang bagong item mula sa "Add New Item" pop-up nang
 *            hindi nagre-reload ang page.
 *
 *  GAMIT   : POST index.php?ajax=save_item   (FormData ng #addItemForm)
 *            GET  ?page=inventory/crud/add_item  -> bubuksan ang pop-up sa
 *                 All Assets (para sa mga lumang link)
 *
 *  DATA    : $_POST ng form. Ang pag-save mismo: add_item_sql.php.
 *            Ang bagong row: includes/inventory_row.php
 *
 *  OUTPUT  : JSON
 *              success -> { success: true, message, item_code, name, brand, row_html }
 *              error   -> { success: false, message }   (HTTP 422 / 405 / 500)
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module)
require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
perm_require($conn, 'assets.create', true);

// Lumang link (GET): ilipat sa All Assets at buksan ang pop-up
if (($_GET['ajax'] ?? '') !== 'save_item') {
    echo "<script>location.replace('?page=inventory/all_assets&add_item=1');</script>";
    return;
}

/*
 * ----------------------------------------------------------------------------
 *  respond()
 * ----------------------------------------------------------------------------
 *  ANO ITO : Nagpapadala ng JSON at humihinto. Tinatapon muna ang anumang
 *            ligaw na output para malinis na JSON lang ang lumabas.
 *  OUTPUT  : JSON + HTTP status code
 * ----------------------------------------------------------------------------
 */
function respond(array $data, int $status = 200): void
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
    respond(['success' => false, 'message' => 'Invalid request.'], 405);
}

ob_start();

$message = '';
$addItemReturnOnSuccess = true;      // sabihan ang add_item_sql.php na huwag mag-redirect
include __DIR__ . '/add_item_sql.php';

if (empty($savedItemId)) {
    $error = trim(str_replace('❌', '', $message)) ?: 'Item could not be saved. Please try again.';
    respond(['success' => false, 'message' => $error], 422);
}

// Kunin ulit ang item gamit ang parehong query ng table, para pareho ang row
require_once __DIR__ . '/../includes/inventory_row.php';

$stmt = $conn->prepare(inventory_base_sql() . ' AND i.item_id = ?');
$stmt->bind_param('i', $savedItemId);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();

respond([
    'success'   => true,
    'message'   => "Item added successfully! Code: {$savedItemCode}",
    'item_code' => $savedItemCode,
    'name'      => trim((string) ($row['name'] ?? '')),
    'brand'     => trim((string) ($row['brand'] ?? '')),
    'row_html'  => $row ? inventory_row_html($row) : '',
]);
