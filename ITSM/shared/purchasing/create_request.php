<?php
/*
 * ============================================================================
 *  PURCHASING LMR - CREATE LMR (AJAX; shared: user + admin)
 * ============================================================================
 *  ANO ITO : Endpoint ng "Create LMR" pop-up sa Purchasing LMR page
 *            (dating hiwalay na page: shared/purchasing/add_request.php).
 *              GET  -> datos ng form: sino ang gumagawa, mga category (at
 *                      default purchaser), preview ng LMR No., mga limit
 *              POST -> i-save ang mga item (iisang LMR No.) + attachments
 *            Patakaran (kapareho ng dati):
 *              - bawat item: Item, Category, Description, Qty > 0, UoM,
 *                Date Needed; Remarks optional
 *              - purchaser = default purchaser ng category
 *              - status Pending, order status N/A, urgency Medium
 *              - attachments: max 10 file, 10 MB kabuuan, mga uri sa ibaba;
 *                naka-link sa unang item (request_id)
 *            Bago:
 *              - sa SERVER ginagawa ang LMR No. pag-save (may lock), kaya
 *                walang dobleng numero kahit sabay-sabay ang nagsa-submit
 *              - puwedeng i-type nang manual ang LMR No. (lmr_no); bawal
 *                kapag ginagamit na; GET ?check_lmr= para sa pag-check
 *                habang nagta-type
 *              - chine-check muna LAHAT ng attachment bago mag-save; kapag
 *                pumalya, walang naiiwang item o file
 *
 *  GAMIT   : Tinatawag ng assets/js/purch_lmr_create.js, sa pamamagitan ng:
 *              user/ticket/includes/create_purch_request.php
 *              admin/ticket/includes/create_purch_request.php
 *            POST (multipart/form-data):
 *              items[0][item], items[0][category_id], items[0][description],
 *              items[0][quantity], items[0][uom], items[0][date_needed],
 *              items[0][remarks], ...   attachments[] (files)
 *              lmr_no (optional: manual na LMR No.; blangko = automatic)
 *
 *  DATA    : user_tb, request_category_tb, purch_lmr_tb (isang row bawat
 *            LMR; shared/purchasing/lmr_schema.php), purch_request_tb (items),
 *            purch_request_attachments, ITSM/user/uploads/purchasing/
 *            LMR No.: shared/purchasing/lmr_prefix.php
 *
 *  OUTPUT  : JSON
 *              GET  { success, requester, categories, lmr_preview, limits }
 *              POST { success, message, lmr_no, ids }  o
 *                   { success:false, message, errors: { "items.0.uom": "...", "attachments": "..." } }
 * ============================================================================
 */

// Bawal buksan nang direkta: dapat dumaan sa placeholder ng user/ o admin/
if (!defined('ITSM_PORTAL') || !isset($conn)) {
    http_response_code(403);
    exit('Forbidden.');
}

mysqli_report(MYSQLI_REPORT_OFF);
require_once __DIR__ . '/purch_table.php';     // purch_utf8()
require_once __DIR__ . '/lmr_prefix.php';      // purch_next_lmr_no()
require_once __DIR__ . '/lmr_schema.php';      // isang row bawat LMR (purch_lmr_tb) + items

// PERMISSIONS (kapag naka-ON ang Purchasing LMR): Create (POST lang; ang GET ay check ng LMR No.)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    purch_need($conn, 'purch.create');
}

header('Content-Type: application/json; charset=utf-8');

$reply = static function (int $code, array $data) {
    http_response_code($code);
    echo json_encode(purch_utf8($data), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

const PURCH_MAX_ITEMS   = 50;
const PURCH_MAX_FILES   = 10;
const PURCH_MAX_TOTAL   = 10 * 1024 * 1024;      // 10 MB kabuuan
const PURCH_FILE_TYPES  = ['jpg', 'jpeg', 'png', 'pdf', 'doc', 'docx', 'csv', 'xls', 'xlsx', 'xlsm', 'xlsb', 'xlt', 'xltx', 'xltm', 'ods'];

$userId = (int) ($_SESSION['user_id'] ?? 0);
$st = $conn->prepare('SELECT fullname, department, area, company FROM user_tb WHERE user_id = ?');
$st->bind_param('i', $userId);
$st->execute();
$user = $st->get_result()->fetch_assoc();
$st->close();
if (!$userId || !$user) {
    $reply(401, ['success' => false, 'message' => 'Your session has expired. Please log in again.']);
}
$fullname   = trim((string) $user['fullname']);
$department = trim((string) $user['department']);
$company    = trim((string) $user['company']);
$area       = trim((string) $user['area']);

/* category_id => [name, description, purchaser_id, purchaser] */
$categories = [];
$res = $conn->query('SELECT rc.category_id, rc.category_name, rc.category_description, rc.purchaser_id, u.fullname AS purchaser
                     FROM request_category_tb rc LEFT JOIN user_tb u ON u.user_id = rc.purchaser_id
                     ORDER BY rc.category_name ASC');
while ($res && $r = $res->fetch_assoc()) {
    $categories[(int) $r['category_id']] = [
        'id'           => (int) $r['category_id'],
        'name'         => (string) $r['category_name'],
        'description'  => (string) ($r['category_description'] ?? ''),
        'purchaser_id' => (int) $r['purchaser_id'],
        'purchaser'    => trim((string) ($r['purchaser'] ?? '')),
    ];
}

/*
 * ----------------------------------------------------------------------------
 *  $checkLmr()  -> sinusuri ang LMR No. na manual na tinype
 * ----------------------------------------------------------------------------
 *  OUTPUT : [
 *    'lmr_no'   => 'KOP-PURCH-2611-00009' (naka-uppercase),
 *    'error'    => '' o dahilan kung bakit hindi puwede,
 *    'exists'   => ilang item na ang may ganitong LMR No. (0 = libre),
 *    'owner'    => sino ang gumawa (kapag ginagamit na),
 *    'series'   => 'KOP-PURCH-2611' (bago ang huling "-"),
 *    'seq'      => 9 (huling bahagi kapag numero; null kapag hindi),
 *    'next'     => susunod na automatic na numero ng series NGAYON,
 *    'is_auto'  => true kapag kapareho ng automatic
 *  ]
 * ----------------------------------------------------------------------------
 */
$checkLmr = static function (string $raw) use ($conn, $company, $department, $area): array {
    $no  = strtoupper(trim(preg_replace('/\s+/', '', $raw)));
    $out = ['lmr_no' => $no, 'error' => '', 'exists' => 0, 'owner' => '', 'series' => '', 'seq' => null, 'next' => null, 'is_auto' => false];
    if ($no === '') {
        $out['error'] = 'Enter an LMR number.';
        return $out;
    }
    if (mb_strlen($no) > 50 || !preg_match('/^[A-Z0-9]+(?:-[A-Z0-9]+)*$/', $no)) {
        $out['error'] = 'Use letters, numbers and single dashes only (max 50), e.g. KOP-SVC-2611-00012.';
        return $out;
    }
    $st = $conn->prepare('SELECT COUNT(*) AS n, MIN(requestor) AS owner FROM purch_request_tb WHERE lmr_no = ?');
    $st->bind_param('s', $no);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    $out['exists'] = (int) $row['n'];
    // Pangalan ng may-ari: Purchasing / admin lang (ang iba ay hindi nakakakita ng LMR ng ibang department)
    $out['owner']  = purch_viewer($conn)['is_purchasing'] ? trim((string) ($row['owner'] ?? '')) : '';
    if ($out['exists'] > 0) {
        $out['error'] = 'This LMR number is already used' . ($out['owner'] !== '' ? ' by ' . $out['owner'] : '') . ' (' . $out['exists'] . ' item' . ($out['exists'] === 1 ? '' : 's') . '). Choose another number.';
    }
    $cut = strrpos($no, '-');
    $out['series'] = $cut === false ? $no : substr($no, 0, $cut);
    $last = $cut === false ? '' : substr($no, $cut + 1);
    $out['seq']  = ctype_digit($last) ? (int) $last : null;
    $out['next'] = $cut === false ? null : purch_next_seq($conn, $out['series']);
    $out['is_auto'] = $no === purch_next_lmr_no($conn, $company, $department, $area)['lmr_no'];
    return $out;
};

// ============================================================================
//  GET ?check_lmr=... -> suriin ang manual na LMR No. (habang nagta-type)
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && isset($_GET['check_lmr'])) {
    $reply(200, ['success' => true, 'check' => $checkLmr((string) $_GET['check_lmr'])]);
}

// ============================================================================
//  GET -> datos ng form
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $reply(200, [
        'success'     => true,
        'requester'   => ['name' => $fullname, 'department' => $department, 'company' => $company, 'area' => $area],
        'categories'  => array_values($categories),
        'lmr_preview' => purch_next_lmr_no($conn, $company, $department, $area)['lmr_no'],
        'today'       => date('Y-m-d'),
        'limits'      => ['items' => PURCH_MAX_ITEMS, 'files' => PURCH_MAX_FILES, 'total_bytes' => PURCH_MAX_TOTAL, 'types' => PURCH_FILE_TYPES],
    ]);
}

// ============================================================================
//  POST -> validate lahat muna
// ============================================================================
if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    // Lampas sa post_max_size: walang dumating na laman
    $reply(413, ['success' => false, 'message' => 'The attachments are too large. The total must not exceed 10 MB.',
                 'errors' => ['attachments' => 'The total size of all attachments must not exceed 10 MB.']]);
}
if ($fullname === '' || $department === '') {
    $reply(422, ['success' => false, 'message' => 'Your account has no name or department. Please ask an admin to complete your profile.']);
}

$errors = [];
$valid  = [];
$rows   = is_array($_POST['items'] ?? null) ? array_values($_POST['items']) : [];
if (count($rows) > PURCH_MAX_ITEMS) {
    $reply(422, ['success' => false, 'message' => 'A maximum of ' . PURCH_MAX_ITEMS . ' items is allowed per LMR.']);
}

foreach ($rows as $i => $row) {
    $row  = is_array($row) ? $row : [];
    $item = trim((string) ($row['item'] ?? ''));
    $cid  = (int) ($row['category_id'] ?? 0);
    $desc = trim((string) ($row['description'] ?? ''));
    $qtyS = trim((string) ($row['quantity'] ?? ''));
    $uom  = trim((string) ($row['uom'] ?? ''));
    $need = trim((string) ($row['date_needed'] ?? ''));
    $rem  = trim((string) ($row['remarks'] ?? ''));
    $f    = static fn($k) => 'items.' . $i . '.' . $k;

    if ($item === '')                     $errors[$f('item')] = 'Item is required.';
    elseif (mb_strlen($item) > 70)        $errors[$f('item')] = 'Item must not exceed 70 characters.';
    if (!isset($categories[$cid]))        $errors[$f('category_id')] = 'Choose a category.';
    elseif ($categories[$cid]['purchaser_id'] <= 0) $errors[$f('category_id')] = 'This category has no purchaser yet. Please choose another or contact Purchasing.';
    if ($desc === '')                     $errors[$f('description')] = 'Description is required.';
    if (!is_numeric($qtyS) || (float) $qtyS <= 0) $errors[$f('quantity')] = 'Quantity must be greater than 0.';
    elseif ((float) $qtyS != (int) (float) $qtyS) $errors[$f('quantity')] = 'Quantity must be a whole number.';
    if ($uom === '')                      $errors[$f('uom')] = 'Unit of measure is required.';
    elseif (mb_strlen($uom) > 50)         $errors[$f('uom')] = 'Unit of measure must not exceed 50 characters.';
    $d = DateTime::createFromFormat('Y-m-d', $need);
    if (!$d || $d->format('Y-m-d') !== $need) $errors[$f('date_needed')] = 'Choose the date needed.';

    $valid[] = ['item' => $item, 'category_id' => $cid, 'purchaser_id' => $categories[$cid]['purchaser_id'] ?? 0,
                'desc' => $desc, 'qty' => (int) (float) $qtyS, 'uom' => $uom, 'date_needed' => $need, 'remarks' => $rem];
}
if (!$rows) {
    $errors['items'] = 'Add at least one item.';
}

// Manual na LMR No. (optional; blangko = automatic)
$manualLmr = trim((string) ($_POST['lmr_no'] ?? ''));
if ($manualLmr !== '' && !purch_can($conn, 'purch.edit_lmr_no')) {
    $errors['lmr_no'] = purch_need_msg('purch.edit_lmr_no');                  // Permissions: Change LMR number
} elseif ($manualLmr !== '') {
    $chk = $checkLmr($manualLmr);
    if ($chk['error'] !== '') {
        $errors['lmr_no'] = $chk['error'];
    }
    $manualLmr = $chk['lmr_no'];
}

// ---- Attachments: lahat ay chine-check BAGO mag-save ----
$files = [];
if (!empty($_FILES['attachments']) && is_array($_FILES['attachments']['name'])) {
    $total = 0;
    foreach ($_FILES['attachments']['name'] as $k => $name) {
        $err = $_FILES['attachments']['error'][$k];
        if ($err === UPLOAD_ERR_NO_FILE || $name === '') {
            continue;
        }
        $name = basename((string) $name);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) { $errors['attachments'] = '"' . $name . '" is too large.'; break; }
        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($_FILES['attachments']['tmp_name'][$k])) { $errors['attachments'] = 'Upload failed for "' . $name . '". Please try again.'; break; }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, PURCH_FILE_TYPES, true)) { $errors['attachments'] = '"' . $name . '" is not an allowed file type.'; break; }
        $total += (int) $_FILES['attachments']['size'][$k];
        $files[] = ['name' => $name, 'ext' => $ext, 'tmp' => $_FILES['attachments']['tmp_name'][$k]];
    }
    if (!isset($errors['attachments']) && count($files) > PURCH_MAX_FILES) $errors['attachments'] = 'A maximum of ' . PURCH_MAX_FILES . ' attachments is allowed.';
    if (!isset($errors['attachments']) && $total > PURCH_MAX_TOTAL)        $errors['attachments'] = 'The total size of all attachments must not exceed 10 MB.';
}

if ($errors) {
    $n = count($errors);
    $reply(422, ['success' => false, 'errors' => $errors,
                 'message' => $n === 1 ? reset($errors) : 'Please fix the ' . $n . ' highlighted fields.']);
}

// ============================================================================
//  SAVE: LMR No. (may lock) + mga item + attachments, iisang transaction
// ============================================================================
$uploadDir = dirname(__DIR__, 2) . '/user/uploads/purchasing/';
$dbDir     = 'uploads/purchasing/';
if ($files && !is_dir($uploadDir) && !mkdir($uploadDir, 0775, true)) {
    $reply(500, ['success' => false, 'message' => 'Unable to save attachments right now. Please try again later.']);
}

// Lock: iisang gumagawa ng LMR No. sa isang pagkakataon (hanggang 10 segundo)
// Bagong structure (LMR row + items). BAGO ang transaction: ang CREATE/ALTER
// ay kusang nagko-commit. false = lumang paraan (items lang), hindi pumapalya.
$useHeader = purch_lmr_schema($conn);

$lock = $conn->query("SELECT GET_LOCK('itsm_purch_lmr_no', 10)")->fetch_row()[0] ?? 0;
if ((int) $lock !== 1) {
    $reply(503, ['success' => false, 'message' => 'The system is busy creating another LMR. Please try again in a moment.']);
}

$moved = [];
$ids   = [];
$conn->begin_transaction();
try {
    if ($manualLmr !== '') {
        // Suriin ulit sa loob ng lock (baka may nauna habang nagta-type)
        $st = $conn->prepare('SELECT 1 FROM purch_request_tb WHERE lmr_no = ? LIMIT 1');
        $st->bind_param('s', $manualLmr);
        $st->execute();
        $taken = (bool) $st->get_result()->fetch_row();
        $st->close();
        if ($taken) {
            $conn->rollback();
            $conn->query("SELECT RELEASE_LOCK('itsm_purch_lmr_no')");
            $reply(422, ['success' => false, 'message' => 'LMR number ' . $manualLmr . ' was just used by another request. Choose another number.',
                         'errors' => ['lmr_no' => 'This LMR number was just used. Choose another number.']]);
        }
        $lmrNo = $manualLmr;
    } else {
        $lmrNo = purch_next_lmr_no($conn, $company, $department, $area)['lmr_no'];
    }

    // Isang row sa purch_lmr_tb para sa buong LMR (UNIQUE lmr_no: huling harang sa doble)
    $lmrId = null;
    if ($useHeader) {
        $lmrId = purch_lmr_header($conn, $lmrNo, ['created_by' => $userId, 'requestor' => $fullname,
                                                  'company' => $company, 'department' => $department, 'area' => $area]);
        if (!$lmrId) {
            $conn->rollback();
            $conn->query("SELECT RELEASE_LOCK('itsm_purch_lmr_no')");
            $reply(422, ['success' => false, 'message' => 'LMR number ' . $lmrNo . ' is already used. Choose another number.',
                         'errors' => ['lmr_no' => 'This LMR number is already used. Choose another number.']]);
        }
    }

    // Mga item (naka-reference sa LMR row; isinusulat pa rin ang lumang column para sa lumang code)
    $ins = $conn->prepare("INSERT INTO purch_request_tb
            (lmr_no, lmr_id, user_id, requestor, department, item, category_id, description, quantity, UoM, date_needed, remarks,
             status, order_status, date_created, date_updated, created_by, purchaser_id, po_no, priority)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending', 'N/A', NOW(), NOW(), ?, ?, '', 'Medium')");
    if (!$useHeader) {
        $ins = $conn->prepare("INSERT INTO purch_request_tb
            (lmr_no, user_id, requestor, department, item, category_id, description, quantity, UoM, date_needed, remarks,
             status, order_status, date_created, date_updated, created_by, purchaser_id, po_no, priority)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending', 'N/A', NOW(), NOW(), ?, ?, '', 'Medium')");
    }
    if (!$ins) throw new RuntimeException($conn->error);
    foreach ($valid as $v) {
        if ($useHeader) {
            $ins->bind_param('siisssisisssii', $lmrNo, $lmrId, $userId, $fullname, $department, $v['item'], $v['category_id'], $v['desc'],
                             $v['qty'], $v['uom'], $v['date_needed'], $v['remarks'], $userId, $v['purchaser_id']);
        } else {
            $ins->bind_param('sisssisisssii', $lmrNo, $userId, $fullname, $department, $v['item'], $v['category_id'], $v['desc'],
                             $v['qty'], $v['uom'], $v['date_needed'], $v['remarks'], $userId, $v['purchaser_id']);
        }
        if (!$ins->execute()) throw new RuntimeException($ins->error);
        $ids[] = (int) $ins->insert_id;
    }
    $ins->close();

    if ($files) {
        $att = $conn->prepare('INSERT INTO purch_request_attachments (request_id, file_name, file_path) VALUES (?, ?, ?)');
        if (!$att) throw new RuntimeException($conn->error);
        foreach ($files as $k => $file) {
            $newName = uniqid('lmr_', true) . '_' . $k . '.' . $file['ext'];
            if (!move_uploaded_file($file['tmp'], $uploadDir . $newName)) throw new RuntimeException('Could not move ' . $file['name']);
            $moved[] = $uploadDir . $newName;
            $path = $dbDir . $newName;
            $att->bind_param('iss', $ids[0], $file['name'], $path);
            if (!$att->execute()) throw new RuntimeException($att->error);
        }
        $att->close();
    }

    if (!$conn->commit()) throw new RuntimeException($conn->error);
} catch (Throwable $e) {
    $conn->rollback();
    foreach ($moved as $p) { @unlink($p); }                  // walang naiiwang file
    $conn->query("SELECT RELEASE_LOCK('itsm_purch_lmr_no')");
    if (function_exists('log_system')) {
        log_system('error', 'purch_create_lmr', 'Creating LMR failed: ' . $e->getMessage(), [], 'purchasing');
    }
    $reply(500, ['success' => false, 'message' => 'Could not create the LMR. Nothing was saved. Please try again.']);
}
$conn->query("SELECT RELEASE_LOCK('itsm_purch_lmr_no')");

if (function_exists('log_activity')) {
    log_activity('create', 'purchasing', 'created Purchasing LMR ' . $lmrNo . ' (' . count($ids) . ' item' . (count($ids) === 1 ? '' : 's') . ')',
                 ['lmr_no' => $lmrNo, 'manual_lmr_no' => $manualLmr !== '', 'request_ids' => $ids, 'attachments' => count($files)]);
}

$reply(200, [
    'success' => true,
    'message' => 'LMR ' . $lmrNo . ' created with ' . count($ids) . ' item' . (count($ids) === 1 ? '' : 's') . '.',
    'lmr_no'  => $lmrNo,
    'ids'     => $ids,
]);
