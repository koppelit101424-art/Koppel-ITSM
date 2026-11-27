<?php
/*
 * ============================================================================
 *  PURCHASING LMR SETTINGS - REQUEST CATEGORIES (shared: user + admin)
 * ============================================================================
 *  ANO ITO : AJAX endpoint ng "Request Categories" sa LMR Settings pop-up
 *            (dating hiwalay na admin page: admin/ticket/lmr_category.php):
 *              GET  -> lahat ng category (+ default purchaser at kung ilang
 *                      LMR item ang gumagamit) at ang listahan ng purchasers
 *              POST -> create / update / delete
 *            Purchasing (o admin) lang ang puwede.
 *            Patakaran (kapareho ng dating add / edit page):
 *              - kailangan ang name (max 150), description at purchaser
 *              - Purchasing staff dapat ang purchaser
 *              - bawal ang kaparehong pangalan
 *            Dagdag: hindi puwedeng burahin ang category na may LMR na
 *            gumagamit (para hindi mawalan ng category ang mga iyon).
 *
 *  GAMIT   : Tinatawag ng assets/js/purch_lmr_settings.js, sa pamamagitan ng:
 *              user/ticket/includes/lmr_categories.php
 *              admin/ticket/includes/lmr_categories.php
 *            POST (JSON):
 *              { action: "create", name, description, purchaser_id }
 *              { action: "update", id, name, description, purchaser_id }
 *              { action: "delete", id }
 *
 *  DATA    : request_category_tb, user_tb, purch_request_tb (bilang ng gamit)
 *
 *  OUTPUT  : JSON { success, message, categories, purchasers }
 * ============================================================================
 */

// Bawal buksan nang direkta: dapat dumaan sa placeholder ng user/ o admin/
if (!defined('ITSM_PORTAL') || !isset($conn)) {
    http_response_code(403);
    exit('Forbidden.');
}

require_once __DIR__ . '/purch_table.php';     // purch_viewer(), purch_utf8()

header('Content-Type: application/json; charset=utf-8');

$reply = static function (int $code, array $data) {
    http_response_code($code);
    echo json_encode(purch_utf8($data), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

$viewer = purch_viewer($conn);
if (!$viewer['user_id'] || !$viewer['can_settings']) {   // Purchasing (dati) / Manage settings (Permissions)
    $reply(403, ['success' => false, 'message' => 'Only Purchasing can manage request categories.']);
}

/* Lahat ng category + bilang ng LMR item na gumagamit */
$listCategories = static function () use ($conn): array {
    $res = $conn->query("SELECT rc.category_id, rc.category_name, rc.category_description, rc.purchaser_id,
                                rc.date_created, u.fullname AS purchaser_name, u.company AS purchaser_company,
                                (SELECT COUNT(*) FROM purch_request_tb r WHERE r.category_id = rc.category_id) AS used
                         FROM request_category_tb rc
                         LEFT JOIN user_tb u ON u.user_id = rc.purchaser_id
                         ORDER BY rc.category_name ASC");
    $out = [];
    while ($res && $r = $res->fetch_assoc()) {
        $out[] = [
            'id'          => (int) $r['category_id'],
            'name'        => (string) $r['category_name'],
            'description' => (string) ($r['category_description'] ?? ''),
            'purchaser_id'=> (int) $r['purchaser_id'],
            'purchaser'   => trim((string) ($r['purchaser_name'] ?? '')),
            'purchaser_company' => trim((string) ($r['purchaser_company'] ?? '')),
            'used'        => (int) $r['used'],
            'created'     => $r['date_created'] ? date('M j, Y', strtotime($r['date_created'])) : '',
        ];
    }
    return $out;
};

/* Mga aktibong Purchasing staff (pagpipilian ng default purchaser) */
$listPurchasers = static function () use ($conn): array {
    $res = $conn->query("SELECT user_id, fullname, company FROM user_tb
                         WHERE " . purch_staff_sql() . " AND is_active = 1
                         ORDER BY company ASC, fullname ASC");
    $out = [];
    while ($res && $r = $res->fetch_assoc()) {
        $out[] = ['id' => (int) $r['user_id'], 'name' => trim((string) $r['fullname']), 'company' => trim((string) $r['company'])];
    }
    return $out;
};

$all = static fn(string $msg = '') => ['success' => true, 'message' => $msg,
                                       'categories' => $listCategories(), 'purchasers' => $listPurchasers()];

// ============================================================================
//  GET
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $reply(200, $all());
}

// ============================================================================
//  POST
// ============================================================================
$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) {
    $reply(400, ['success' => false, 'message' => 'Invalid request.']);
}
$action = (string) ($in['action'] ?? '');
$id     = (int) ($in['id'] ?? 0);

/* Kunin ang isang category (o 404) */
$getCategory = static function (int $id) use ($conn, $reply): array {
    $st = $conn->prepare("SELECT rc.category_id, rc.category_name,
                                 (SELECT COUNT(*) FROM purch_request_tb r WHERE r.category_id = rc.category_id) AS used
                          FROM request_category_tb rc WHERE rc.category_id = ?");
    $st->bind_param('i', $id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$row) {
        $reply(404, ['success' => false, 'message' => 'This category no longer exists. Please reload the list.']);
    }
    return $row;
};

// ---------------------------------------------------------------------------
//  DELETE (bawal kapag may LMR na gumagamit)
// ---------------------------------------------------------------------------
if ($action === 'delete') {
    $cat = $getCategory($id);
    if ((int) $cat['used'] > 0) {
        $reply(409, ['success' => false,
                     'message' => '"' . $cat['category_name'] . '" is used by ' . (int) $cat['used'] . ' LMR item(s), so it cannot be deleted. Rename it instead.']);
    }
    $st = $conn->prepare('DELETE FROM request_category_tb WHERE category_id = ?');
    $st->bind_param('i', $id);
    if (!$st->execute()) {
        $reply(500, ['success' => false, 'message' => 'Could not delete the category. Please try again.']);
    }
    $st->close();
    if (function_exists('log_activity')) {
        log_activity('delete', 'purchasing', 'deleted request category "' . $cat['category_name'] . '"', ['category_id' => $id]);
    }
    $reply(200, $all('Category "' . $cat['category_name'] . '" deleted.'));
}

if ($action !== 'create' && $action !== 'update') {
    $reply(400, ['success' => false, 'message' => 'Invalid request.']);
}

// ---------------------------------------------------------------------------
//  CREATE / UPDATE: validation
// ---------------------------------------------------------------------------
$name        = trim(preg_replace('/\s+/', ' ', (string) ($in['name'] ?? '')));
$description = trim((string) ($in['description'] ?? ''));
$purchaserId = (int) ($in['purchaser_id'] ?? 0);
$errors      = [];

if ($name === '')                      $errors['name'] = 'Category name is required.';
elseif (mb_strlen($name) > 150)        $errors['name'] = 'Category name must not exceed 150 characters.';
if ($description === '')               $errors['description'] = 'Description is required.';
elseif (mb_strlen($description) > 1000) $errors['description'] = 'Description must not exceed 1000 characters.';

if ($purchaserId <= 0) {
    $errors['purchaser_id'] = 'Choose a purchaser.';
} else {
    $st = $conn->prepare('SELECT 1 FROM user_tb WHERE user_id = ? AND ' . purch_staff_sql() . ' LIMIT 1');
    $st->bind_param('i', $purchaserId);
    $st->execute();
    if (!$st->get_result()->fetch_row()) {
        $errors['purchaser_id'] = 'The selected user is not a Purchasing staff member.';
    }
    $st->close();
}

if (!isset($errors['name'])) {
    $st = $conn->prepare('SELECT category_id FROM request_category_tb WHERE LOWER(TRIM(category_name)) = LOWER(?) AND category_id != ? LIMIT 1');
    $st->bind_param('si', $name, $id);
    $st->execute();
    if ($st->get_result()->fetch_row()) {
        $errors['name'] = 'A category with this name already exists.';
    }
    $st->close();
}

if ($errors) {
    $reply(422, ['success' => false, 'message' => reset($errors), 'errors' => $errors]);
}

if ($action === 'create') {
    $st = $conn->prepare('INSERT INTO request_category_tb (purchaser_id, category_name, category_description, status, date_created)
                          VALUES (?, ?, ?, 0, NOW())');                       // status 0: kapareho ng dating Add page
    $st->bind_param('iss', $purchaserId, $name, $description);
    if (!$st->execute()) {
        $reply(500, ['success' => false, 'message' => 'Could not add the category. Please try again.']);
    }
    $newId = $st->insert_id;
    $st->close();
    if (function_exists('log_activity')) {
        log_activity('create', 'purchasing', 'added request category "' . $name . '"', ['category_id' => $newId, 'purchaser_id' => $purchaserId]);
    }
    $reply(200, $all('Category "' . $name . '" added.') + ['id' => $newId]);
}

// update
$cat = $getCategory($id);
$st = $conn->prepare('UPDATE request_category_tb SET category_name = ?, category_description = ?, purchaser_id = ? WHERE category_id = ?');
$st->bind_param('ssii', $name, $description, $purchaserId, $id);
if (!$st->execute()) {
    $reply(500, ['success' => false, 'message' => 'Could not save the category. Please try again.']);
}
$st->close();
if (function_exists('log_activity')) {
    log_activity('update', 'purchasing', 'updated request category "' . $name . '"', ['category_id' => $id, 'old_name' => $cat['category_name'], 'purchaser_id' => $purchaserId]);
}
$reply(200, $all('Category "' . $name . '" saved.') + ['id' => $id]);
