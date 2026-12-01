<?php
/*
 * ============================================================================
 *  ADD ITEMS (isa o marami) - AJAX SAVE
 * ============================================================================
 *  ANO ITO : Save ng bagong "Add Item" pop-up:
 *              - SINGLE   : isang item; puwedeng mag-isa (walang group) o
 *                           isama sa group
 *              - MULTIPLE : maraming unit ng iisang uri (hal. 5 Keyboard na
 *                           iba-iba ang brand / model / serial) -> iisang group
 *            Lahat o wala: kapag may isang row na mali, walang nase-save.
 *
 *  GAMIT   : POST index.php?ajax=save_items  (FormData ng #addItemForm)
 *              mode           single | multiple
 *              type_id, name, date_received, date_purchased (optional), description, condition_id
 *              group_mode     none (mag-isa) | group (isama / gumawa ng group)
 *              absorb         1 = isama rin sa group ang mga mag-isang item na
 *                             pareho ang Item Type at Item name
 *              cpu ... comp_name   (specs, para sa lahat ng unit)
 *              rows[i][brand|model|serial|qty|notes]
 *
 *  DATA    : includes/item_insert.php, includes/item_groups.php,
 *            includes/inventory_row.php
 *
 *  OUTPUT  : JSON
 *    { success, message, group: {group_id, group_name, row_html} | null,
 *      group_created, absorbed, reload,
 *      items: [ {item_id, item_code, row_html}, ... ] }
 *    error -> { success: false, message, errors: { "rows.2.serial": "..." } }
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/../../../shared/helpers/permissions.php';
perm_require($conn, 'assets.create', true);

require_once __DIR__ . '/../includes/serial_helper.php';
require_once __DIR__ . '/../includes/item_groups.php';
require_once __DIR__ . '/../includes/item_insert.php';
require_once __DIR__ . '/../includes/inventory_row.php';

function bulk_respond(array $data, int $status = 200): void
{
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    bulk_respond(['success' => false, 'message' => 'Invalid request.'], 405);
}
ob_start();

const BULK_MAX_ROWS = 200;

/* ---------- 1. BASAHIN ---------- */
$mode      = ($_POST['mode'] ?? 'single') === 'multiple' ? 'multiple' : 'single';
$typeId    = (int) ($_POST['type_id'] ?? 0);
$name      = trim(preg_replace('/\s+/', ' ', (string) ($_POST['name'] ?? '')));
$date      = trim((string) ($_POST['date_received'] ?? ''));
$purchased = trim((string) ($_POST['date_purchased'] ?? ''));
$desc      = trim((string) ($_POST['description'] ?? ''));
$condId    = (int) ($_POST['condition_id'] ?? 1) ?: 1;
$groupMode = ($_POST['group_mode'] ?? 'group') === 'none' ? 'none' : 'group';
$absorb    = ($_POST['absorb'] ?? '1') === '1';
if ($mode === 'multiple') $groupMode = 'group';           // marami = laging group

$specs = [];
foreach (['cpu', 'ram', 'rom', 'motherboard', 'os', 'key', 'antivirus', 'comp_name'] as $k) {
    $specs[$k] = trim((string) ($_POST[$k] ?? ''));
}

$rows = [];
foreach ((array) ($_POST['rows'] ?? []) as $r) {
    if (!is_array($r)) continue;
    $row = [
        'brand'  => trim((string) ($r['brand'] ?? '')),
        'model'  => trim((string) ($r['model'] ?? '')),
        'serial' => trim((string) ($r['serial'] ?? '')),
        'qty'    => trim((string) ($r['qty'] ?? '1')),
        'notes'  => trim((string) ($r['notes'] ?? '')),
    ];
    if (implode('', $row) === '' || ($row['brand'] === '' && $row['model'] === '' && $row['serial'] === '' && $row['notes'] === '')) continue; // blangkong row
    $rows[] = $row;
}

/* ---------- 2. I-CHECK (lahat muna, bago mag-save) ---------- */
$errors = [];
if ($name === '') $errors['name'] = 'Item is required.';
$t = $conn->prepare('SELECT type_name FROM item_type WHERE type_id = ?');
$t->bind_param('i', $typeId);
$t->execute();
$typeName = $t->get_result()->fetch_row()[0] ?? null;
if ($typeName === null) $errors['type_id'] = 'Please select an Item Type.';
$dt = DateTime::createFromFormat('Y-m-d', $date);
if (!$dt || $dt->format('Y-m-d') !== $date) $errors['date_received'] = 'Date Received is not a valid date.';
if (!item_purchased_valid($purchased)) $errors['date_purchased'] = 'Date Purchased is not a valid date.';
$c = $conn->prepare('SELECT 1 FROM item_condition_tb WHERE condition_id = ?');
$c->bind_param('i', $condId);
$c->execute();
if (!$c->get_result()->fetch_row()) $errors['condition_id'] = 'Please select a Condition.';

if (!$rows) $errors['rows'] = 'Add at least one item.';
if (count($rows) > BULK_MAX_ROWS) $errors['rows'] = 'Up to ' . BULK_MAX_ROWS . ' items per save.';
if ($mode === 'single' && count($rows) > 1) $rows = array_slice($rows, 0, 1);

$seen = [];
foreach ($rows as $i => &$r) {
    $n = $i + 1;
    if ($r['brand'] === '') $errors["rows.$i.brand"] = "Row $n: Brand is required.";
    if ($r['model'] === '') $errors["rows.$i.model"] = "Row $n: Model is required.";
    if (!preg_match('/^\d+$/', $r['qty']) || (int) $r['qty'] < 1) $errors["rows.$i.qty"] = "Row $n: Quantity must be 1 or more.";
    $r['serial'] = item_normalize_serial($r['serial']);
    if (item_has_serial($r['serial'])) {
        $k = strtolower($r['serial']);
        if (isset($seen[$k])) $errors["rows.$i.serial"] = "Row $n: Serial {$r['serial']} is repeated (row " . ($seen[$k] + 1) . ').';
        $seen[$k] = $i;
        if ((int) $r['qty'] !== 1) $r['qty'] = '1';          // may serial = 1 unit
    }
}
unset($r);

// Serial na nasa database na
if ($seen) {
    $list = array_keys($seen);
    $ph = implode(',', array_fill(0, count($list), '?'));
    $s = $conn->prepare("SELECT LOWER(serial_number) s, item_code FROM item_tb WHERE LOWER(serial_number) IN ($ph)");
    $s->bind_param(str_repeat('s', count($list)), ...$list);
    $s->execute();
    foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $d) {
        $i = $seen[$d['s']];
        $errors["rows.$i.serial"] = 'Row ' . ($i + 1) . ": Serial {$rows[$i]['serial']} already exists (item {$d['item_code']}).";
    }
}

if ($errors) {
    bulk_respond(['success' => false, 'message' => implode(' ', array_values($errors)), 'errors' => $errors], 422);
}

/* ---------- 3. I-SAVE (iisang transaction) ---------- */
item_purchased_ready($conn);                         // bago ang transaction (ALTER = kusang commit)
$groupsOk  = item_groups_ready($conn);
$userId    = (int) ($_SESSION['user_id'] ?? 0) ?: null;
$saved     = [];
$groupId   = null;
$created   = false;
$absorbed  = 0;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $conn->begin_transaction();

    if ($groupsOk && $groupMode === 'group') {
        $existing = item_group_find($conn, $typeId, $name);
        if ($existing) {
            $groupId = (int) $existing['group_id'];
            $name    = $existing['group_name'];          // parehong baybay ng group
        } else {
            $groupId = item_group_create($conn, $typeId, $name, $userId);
            $created = true;
        }
        if ($absorb) $absorbed = item_group_absorb($conn, $groupId);
    }

    foreach ($rows as $i => $r) {
        $res = item_insert($conn, [
            'name'          => $name,
            'brand'         => $r['brand'],
            'model'         => $r['model'],
            'serial'        => $r['serial'],
            'description'   => $r['notes'] !== '' ? $r['notes'] : $desc,
            'quantity'      => (int) $r['qty'],
            'date_received' => $date,
            'date_purchased'=> $purchased,
            'type_id'       => $typeId,
            'condition_id'  => $condId,
            'group_id'      => $groupId,
            'specs'         => $specs,
        ], false);                                       // PNG ng QR: pagkatapos ng COMMIT
        if (!$res['ok']) throw new RuntimeException('Row ' . ($i + 1) . ': ' . $res['error']);
        $saved[] = $res;
    }

    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    mysqli_report(MYSQLI_REPORT_ERROR);   // balik sa karaniwang mode (gaya ng item_action_db_strict(false))
    if (function_exists('log_system')) {
        log_system('error', 'sql_error', 'Add items failed: ' . $e->getMessage(), ['name' => $name, 'rows' => count($rows)], 'database');
    }
    $msg = $e instanceof RuntimeException ? $e->getMessage() : 'Items could not be saved. Nothing was saved; please try again.';
    bulk_respond(['success' => false, 'message' => $msg], 500);
}
mysqli_report(MYSQLI_REPORT_ERROR);   // balik sa karaniwang mode (gaya ng item_action_db_strict(false))

foreach ($saved as $r) item_write_qr((int) $r['item_id']);

/* ---------- 4. SAGOT: mga bagong row para sa table ---------- */
$items = [];
$st = $conn->prepare(inventory_base_sql() . ' AND i.item_id = ?');
foreach ($saved as $r) {
    $id = (int) $r['item_id'];
    $st->bind_param('i', $id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $items[] = ['item_id' => $id, 'item_code' => $r['item_code'], 'row_html' => $row ? inventory_row_html($row) : ''];
}

$group = null;
if ($groupId) {
    $g = item_group_get($conn, $groupId);
    $g['type_name'] = $typeName;
    $group = ['group_id' => $groupId, 'group_name' => $g['group_name'], 'row_html' => inventory_group_row_html($g)];
}

$n = count($saved);
$codes = array_column($saved, 'item_code');
$message = $n === 1
    ? "Item added successfully! Code: {$codes[0]}"
    : "$n items added" . ($group ? " to {$group['group_name']}" : '') . '.';
if ($absorbed) $message .= " $absorbed existing item" . ($absorbed > 1 ? 's were' : ' was') . ' grouped too.';

if (function_exists('log_activity')) {
    log_activity('create', 'inventory',
        'added ' . $n . ' item' . ($n > 1 ? 's' : '') . ' (' . $name . ')' . ($group ? ' to group ' . $group['group_name'] : ''),
        ['item_codes' => $codes, 'group_id' => $groupId, 'group_created' => $created, 'absorbed' => $absorbed], 'success');
}

bulk_respond([
    'success'       => true,
    'message'       => $message,
    'group'         => $group,
    'group_created' => $created,
    'absorbed'      => $absorbed,
    'reload'        => $absorbed > 0,          // may mga dating row na lumipat sa group
    'items'         => $items,
]);
