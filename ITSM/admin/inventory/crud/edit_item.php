<?php
/*
 * ============================================================================
 *  EDIT ITEM - AJAX SAVE
 * ============================================================================
 *  ANO ITO : Sine-save ang binagong item mula sa "Edit Item" pop-up nang
 *            hindi nagre-reload ang page.
 *
 *  GAMIT   : POST index.php?ajax=update_item   (FormData ng #editItemForm,
 *                                               admin lang)
 *            GET  ?page=inventory/crud/edit_item&item_id=5  -> lumang link:
 *                 bubuksan ang All Assets at ang Edit pop-up ng item na iyon
 *
 *  DATA    : $_POST: item_id, item_code, name, brand, model, serial_number,
 *            description, quantity, date_received, date_purchased (optional), type_id, condition,
 *            at specs (cpu, ram, rom, motherboard, os, key, antivirus,
 *            comp_name). Tables: item_tb, laptop_pc_specs.
 *
 *  OUTPUT  : JSON
 *              success -> { success: true, message, item_id, row_html }
 *              error   -> { success: false, message }  (403/404/409/422/500)
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module)
require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
perm_require($conn, 'assets.edit', true);
require_once __DIR__ . '/../includes/item_action_helpers.php';

// Lumang link (GET): ilipat sa All Assets at buksan ang pop-up
if (($_GET['ajax'] ?? '') !== 'update_item') {
    $id = (int) ($_GET['item_id'] ?? 0);
    echo "<script>location.replace('?page=inventory/all_assets&edit_item={$id}');</script>";
    return;
}

ob_start();
item_action_require_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    item_action_respond(['success' => false, 'message' => 'Invalid request.'], 405);
}

/* ---------- 1. BASAHIN AT I-CHECK ANG FORM ---------- */
$itemId = (int) ($_POST['item_id'] ?? 0);
$old    = $itemId > 0 ? item_action_find($conn, $itemId) : null;
if (!$old) {
    item_action_respond(['success' => false, 'message' => 'Item not found. It may have been deleted.'], 404);
}

$itemCode    = item_action_post('item_code');
$name        = item_action_post('name');
$brand       = item_action_post('brand');
$model       = item_action_post('model');
require_once __DIR__ . '/../includes/serial_helper.php';
$serial      = item_normalize_serial(item_action_post('serial_number'));   // blank / none -> "N/A"
$description = item_action_post('description');
$quantityRaw = item_action_post('quantity');
$dateRecv    = item_action_post('date_received');
require_once __DIR__ . '/../includes/item_purchased.php';
$hasPurch    = isset($_POST['date_purchased']) && item_purchased_ready($conn);   // lumang form = huwag galawin
$purchased   = item_action_post('date_purchased');
$typeId      = (int) item_action_post('type_id');
$conditionId = (int) item_action_post('condition');

$errors = [];
if ($name === '')  { $errors[] = 'Item is required.'; }
if ($brand === '') { $errors[] = 'Brand is required.'; }
if ($model === '') { $errors[] = 'Model is required.'; }
if (!preg_match('/^\d+$/', $quantityRaw)) { $errors[] = 'Quantity must be 0 or more.'; }
if (!item_action_valid_date($dateRecv))   { $errors[] = 'Date Received is not a valid date.'; }

if ($hasPurch && !item_purchased_valid($purchased)) { $errors[] = 'Date Purchased is not a valid date.'; }
$check = $conn->prepare('SELECT 1 FROM item_type WHERE type_id = ?');
$check->bind_param('i', $typeId);
$check->execute();
if (!$check->get_result()->fetch_row()) { $errors[] = 'Please select an Item Type.'; }

$check = $conn->prepare('SELECT 1 FROM item_condition_tb WHERE condition_id = ?');
$check->bind_param('i', $conditionId);
$check->execute();
if (!$check->get_result()->fetch_row()) { $errors[] = 'Please select a Condition.'; }

/*
 * GROUP (item_groups.php): group_id = ''    -> mag-isang item (walang group)
 *                          group_id = 'new' -> bagong group mula sa Item name + Type
 *                          group_id = 5     -> isama sa group 5 (sinusunod ang
 *                                              pangalan at Type ng group)
 * Walang group_id sa POST (lumang form): mananatili sa group kung tugma pa.
 */
require_once __DIR__ . '/../includes/item_groups.php';
$groupsOk   = item_groups_ready($conn);
$oldGroupId = $groupsOk ? ((int) ($old['group_id'] ?? 0) ?: null) : null;
$newGroupId = $oldGroupId;
$makeGroup  = false;
if ($groupsOk) {
    if (array_key_exists('group_id', $_POST)) {
        $gv = trim((string) $_POST['group_id']);
        if ($gv === '') {
            $newGroupId = null;
        } elseif ($gv === 'new') {
            $newGroupId = null;
            $makeGroup  = true;                      // gagawin sa loob ng transaction
        } elseif ($g = item_group_get($conn, (int) $gv)) {
            $newGroupId = (int) $g['group_id'];
            $name       = $g['group_name'];
            $typeId     = (int) $g['type_id'];
        } else {
            $errors[] = 'The selected group no longer exists.';
        }
    } elseif ($oldGroupId) {
        $g = item_group_get($conn, $oldGroupId);
        if (!$g || (int) $g['type_id'] !== $typeId || strcasecmp(trim($g['group_name']), $name) !== 0) $newGroupId = null;
    }
}

if ($errors) {
    item_action_respond(['success' => false, 'message' => implode(' ', $errors)], 422);
}

$quantity = (int) $quantityRaw;
if ($itemCode === '') {
    $itemCode = (string) $old['item_code'];          // walang laman = huwag palitan
}

// Serial: bawal ang kapareho ng ibang item (kapag binago lang, para hindi
// ma-block ang pag-edit ng mga lumang item na may dati nang doble)
$hasSerial = item_has_serial($serial);
if ($hasSerial && strcasecmp($serial, (string) $old['serial_number']) !== 0) {
    $check = $conn->prepare('SELECT item_code FROM item_tb WHERE serial_number = ? AND item_id <> ? LIMIT 1');
    $check->bind_param('si', $serial, $itemId);
    $check->execute();
    if ($dup = $check->get_result()->fetch_row()) {
        item_action_respond(['success' => false, 'message' => "Serial number already used by item {$dup[0]}."], 409);
    }
}

/* ---------- 2. I-SAVE (iisang transaction: item + specs) ---------- */
$specFields = ['cpu', 'ram', 'rom', 'motherboard', 'os', 'key', 'antivirus', 'comp_name'];
$spec = [];
foreach ($specFields as $field) {
    $spec[$field] = item_action_post($field);
}
$hasSpecInput = array_filter($spec, static fn($v) => $v !== '') !== [];

item_action_db_strict(true);
try {
    $conn->begin_transaction();

    $stmt = $conn->prepare(
        'UPDATE item_tb
            SET item_code = ?, name = ?, brand = ?, model = ?, serial_number = ?, description = ?,
                quantity = ?, date_received = ?, type_id = ?, condition_id = ?
          WHERE item_id = ?'
    );
    $stmt->bind_param('ssssssisiii', $itemCode, $name, $brand, $model, $serial, $description,
        $quantity, $dateRecv, $typeId, $conditionId, $itemId);
    $stmt->execute();
    $stmt->close();
    if ($hasPurch) item_purchased_save($conn, $itemId, $purchased);

    if ($groupsOk) {
        if ($makeGroup) {
            $newGroupId = item_group_create($conn, $typeId, $name, (int) ($_SESSION['user_id'] ?? 0) ?: null);
        }
        $stmt = $conn->prepare('UPDATE item_tb SET group_id = ? WHERE item_id = ?');
        $stmt->bind_param('ii', $newGroupId, $itemId);
        $stmt->execute();
        $stmt->close();
        if ($oldGroupId && $oldGroupId !== $newGroupId) item_group_cleanup($conn, $oldGroupId);
    }

    // Specs: i-save kapag may laman ang form, o kapag may dati nang specs
    // (para mabura rin kapag inalis ang laman)
    $check = $conn->prepare('SELECT 1 FROM laptop_pc_specs WHERE item_id = ?');
    $check->bind_param('i', $itemId);
    $check->execute();
    $hasSpecRow = (bool) $check->get_result()->fetch_row();
    $check->close();

    if ($hasSpecRow && isset($_POST['cpu'])) {
        $stmt = $conn->prepare(
            'UPDATE laptop_pc_specs
                SET cpu = ?, ram = ?, rom = ?, motherboard = ?, os = ?, `key` = ?, antivirus = ?, comp_name = ?
              WHERE item_id = ?'
        );
        $stmt->bind_param('ssssssssi', $spec['cpu'], $spec['ram'], $spec['rom'], $spec['motherboard'],
            $spec['os'], $spec['key'], $spec['antivirus'], $spec['comp_name'], $itemId);
        $stmt->execute();
        $stmt->close();
    } elseif (!$hasSpecRow && $hasSpecInput) {
        $stmt = $conn->prepare(
            'INSERT INTO laptop_pc_specs (item_id, cpu, ram, rom, motherboard, os, `key`, antivirus, comp_name)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->bind_param('issssssss', $itemId, $spec['cpu'], $spec['ram'], $spec['rom'], $spec['motherboard'],
            $spec['os'], $spec['key'], $spec['antivirus'], $spec['comp_name']);
        $stmt->execute();
        $stmt->close();
    }

    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    item_action_db_strict(false);
    log_system('error', 'sql_error', 'Edit item failed: ' . $e->getMessage(), ['item_id' => $itemId], 'database');
    item_action_respond(['success' => false, 'message' => 'Item could not be saved. Please try again.'], 500);
}
item_action_db_strict(false);

/* ---------- 3. LOG: ano ang binago (luma -> bago) ---------- */
$changes = [];
$compare = [
    'item_code' => $itemCode, 'name' => $name, 'brand' => $brand, 'model' => $model,
    'serial_number' => $serial, 'description' => $description, 'quantity' => $quantity,
    'date_received' => $dateRecv, 'type_id' => $typeId, 'condition_id' => $conditionId,
];
if ($groupsOk) { $compare['group_id'] = $newGroupId; }
if ($hasPurch) { $compare['date_purchased'] = $purchased; }
foreach ($compare as $field => $new) {
    if ((string) ($old[$field] ?? '') !== (string) $new) {
        $changes[$field] = ['from' => $old[$field] ?? null, 'to' => $new];
    }
}
log_activity('edit', 'inventory', 'updated ' . itsm_log_label($name, $itemId),
    ['item_id' => $itemId, 'item_code' => $itemCode, 'changes' => $changes ?: 'no item field changes (specs only or none)'], 'success');

item_action_respond([
    'success'  => true,
    'message'  => "Item updated successfully! Code: {$itemCode}",
    'item_id'  => $itemId,
    'row_html' => item_action_row_html($conn, $itemId),
    'group_id' => $newGroupId,
    // lumipat ng group / naging mag-isa: ire-refresh ng page ang table
    'group_changed' => $groupsOk && $oldGroupId !== $newGroupId,
]);
