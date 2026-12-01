<?php
/*
 * ============================================================================
 *  SAVE IT LMR (AJAX)  - Create at Edit ng buong LMR (maraming item)
 * ============================================================================
 *  ANO ITO : Sine-save ang laman ng "Create LMR" / "Edit LMR" pop-up sa
 *            IT LMR page (ticket/requests.php). Pumapalit sa lumang
 *            crud/add_request.php at crud/edit_request.php na buong page.
 *
 *  GAMIT   : POST index.php?ajax=save_request
 *              mode         = create | edit
 *              request_id   = (edit lang) kahit anong item ng LMR na ie-edit
 *              user_id      = requestor (user_tb)
 *              purchaser_id = Purchasing user (user_tb); optional, 0 = wala
 *              ticket_ref   = ticket number (TICKET-00725) o ticket id; optional
 *              items[i][request_id|item|description|quantity|uom|date_needed|remarks|status|source|
 *                       request_type|old_item_id|old_date_purchased]
 *                request_type = defective | replacement | new (required sa bagong
 *                    item; optional sa dati). new = walang lumang unit at petsa
 *                old_item_id = lumang unit (asset ng requestor; kusang natutukoy)
 *                old_date_purchased = ini-type ng IT; hindi sine-save kapag may
 *                    Date Purchased na ang asset (doon kinukuha). Kapag wala pa,
 *                    inilalagay din sa item_tb.date_purchased ng old_item_id
 *                source = stock    -> kukunin sa stock ng Assets (babawas sa item_tb;
 *                                     error kapag kulang - hindi mase-save)
 *                         purchase -> bibilhin (walang bawas)
 *                         ''       -> hindi pa alam (lumang item; walang babaguhin)
 *                May naka-link na Issuance: ang reserba ay qty − na-issue na.
 *                Rejected / Canceled ay hindi humahawak ng stock (ibinabalik).
 *            Create: 1 o higit pang item.
 *            Edit  : lahat ng item ng LMR. May request_id = babaguhin;
 *                    walang request_id = bagong item sa parehong LMR No.
 *                    Ang Requestor, Ticket at Purchaser ay para sa buong LMR.
 *
 *  DATA    : request_tb, user_tb (pangalan at department ng requestor,
 *            purchaser na taga-Purchasing),
 *            ticket_tb (reference ticket), request_logs (kapag nagbago ang
 *            status). Ang LMR No ay ginagawa DITO (IT-xxxxxx), hindi galing
 *            sa browser, para walang dobleng numero.
 *
 *  OUTPUT  : JSON { success, message, mode, lmr_no, rows: [{ id, html }],
 *                   assets: { items, descs } (bagong stock para sa suggestion),
 *                   errors: [ ... ], item_errors: { i: { field, message } } }
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/../includes/lmr_helpers.php';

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

$mode      = ($_POST['mode'] ?? 'create') === 'edit' ? 'edit' : 'create';
require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch ng IT LMR)
perm_require($conn, $mode === 'edit' ? 'aitlmr.edit' : 'aitlmr.create');
$requestId = (int) ($_POST['request_id'] ?? 0);
$userId    = (int) ($_POST['user_id'] ?? 0);
$purchId   = (int) ($_POST['purchaser_id'] ?? 0);
$ticketRef = trim((string) ($_POST['ticket_ref'] ?? ''));
$items     = is_array($_POST['items'] ?? null) ? array_values($_POST['items']) : [];
$statuses  = lmr_statuses();
$errors    = [];

// ---------------------------------------------------------------------------
//  REQUESTOR (galing sa user_tb, hindi sa browser)
// ---------------------------------------------------------------------------
$requestor = $department = '';
if ($userId <= 0) {
    $errors[] = 'Please select the requestor.';
} else {
    $st = $conn->prepare('SELECT fullname, department FROM user_tb WHERE user_id = ?');
    $st->bind_param('i', $userId);
    $st->execute();
    $u = $st->get_result()->fetch_assoc();
    if (!$u) {
        $errors[] = 'The selected requestor was not found.';
    } else {
        $requestor  = mb_substr((string) $u['fullname'], 0, 100);
        $department = mb_substr((string) $u['department'], 0, 70);
    }
}

// ---------------------------------------------------------------------------
//  PURCHASER (optional): dapat taga-Purchasing department
// ---------------------------------------------------------------------------
if ($purchId > 0 && !lmr_is_purchaser($conn, $purchId)) {
    $errors[] = 'The selected purchaser is not a Purchasing user.';
}
$purchaserId = $purchId > 0 ? $purchId : null;

// ---------------------------------------------------------------------------
//  REFERENCE TICKET (optional): "TICKET-00725" o "725"
// ---------------------------------------------------------------------------
$ticketId = null;
if ($ticketRef !== '') {
    $st = $conn->prepare('SELECT ticket_id FROM ticket_tb WHERE ticket_number = ? OR ticket_id = ? LIMIT 1');
    $asId = ctype_digit($ticketRef) ? (int) $ticketRef : 0;
    $st->bind_param('si', $ticketRef, $asId);
    $st->execute();
    $t = $st->get_result()->fetch_assoc();
    if ($t) {
        $ticketId = (int) $t['ticket_id'];
    } else {
        $errors[] = 'Reference ticket "' . $ticketRef . '" was not found.';
    }
}

// ---------------------------------------------------------------------------
//  ITEMS
// ---------------------------------------------------------------------------
// Edit: ang LMR na ie-edit at ang mga item nito
$old = null;
$oldById = [];
if ($mode === 'edit') {
    $old = lmr_rows($conn, [$requestId])[0] ?? null;
    if (!$old) {
        lmr_json(['success' => false, 'message' => 'This request no longer exists. Please reload the page.'], 404);
    }
    $st = $conn->prepare('SELECT request_id FROM request_tb WHERE lmr_no = ?');
    $st->bind_param('s', $old['lmr_no']);
    $st->execute();
    $groupIds = array_map(static fn($r) => (int) $r[0], $st->get_result()->fetch_all());
    foreach (lmr_rows($conn, $groupIds) as $r) {
        $oldById[(int) $r['request_id']] = $r;
    }
}

$clean = [];
foreach ($items as $i => $it) {
    if (!is_array($it)) {
        continue;
    }
    $n    = $i + 1;
    $item = trim((string) ($it['item'] ?? ''));
    $desc = trim((string) ($it['description'] ?? ''));
    $qty  = trim((string) ($it['quantity'] ?? ''));
    $uom  = trim((string) ($it['uom'] ?? ''));
    $date = trim((string) ($it['date_needed'] ?? ''));
    $rem  = trim((string) ($it['remarks'] ?? ''));
    $stat = lmr_status_key($it['status'] ?? 'pending');
    $src  = in_array($it['source'] ?? '', ['stock', 'purchase'], true) ? $it['source'] : '';   // '' = hindi pa alam (luma)
    $rid  = $mode === 'edit' ? (int) ($it['request_id'] ?? 0) : 0;

    // Item na hindi kasama sa LMR na ito (hal. nabura na ng iba)
    if ($rid > 0 && !isset($oldById[$rid])) {
        $errors[] = "Item #$n no longer exists in this LMR. Please reload the page.";
        continue;
    }
    // Buong blangkong bagong item: laktawan
    if ($rid === 0 && $item === '' && $desc === '') {
        continue;
    }

    $label = "Item #$n" . ($item !== '' ? " ($item)" : '');
    if ($item === '')                    $errors[] = "$label: item name is required.";
    elseif (mb_strlen($item) > 70)       $errors[] = "$label: item name is too long (max 70 characters).";
    if ($desc === '')                    $errors[] = "$label: item description is required.";
    elseif (mb_strlen($desc) > 150)      $errors[] = "$label: item description is too long (max 150 characters).";
    if (!ctype_digit($qty) || (int) $qty < 1 || (int) $qty > 127)
                                         $errors[] = "$label: quantity must be a whole number from 1 to 127.";
    if ($uom === '')                     $errors[] = "$label: unit of measurement is required.";
    elseif (mb_strlen($uom) > 50)        $errors[] = "$label: unit of measurement is too long (max 50 characters).";
    $d = DateTime::createFromFormat('Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date) $errors[] = "$label: date needed is required.";
    // Lumang status (hal. "Received") ay tanggap lang sa item na dati nang ganoon
    if (!isset($statuses[$stat]) && ($rid === 0 || lmr_status_key($oldById[$rid]['status']) !== $stat)) {
        $errors[] = "$label: invalid status.";
    }

    // Lumang unit (optional). Walang ipinadala (lumang form) = huwag galawin
    $hasOld  = isset($it['old_item_id']) && lmr_old_unit_ready($conn);
    $oldItem = (int) ($it['old_item_id'] ?? 0);
    $oldDate = trim((string) ($it['old_date_purchased'] ?? ''));
    // Uri ng request: walang ipinadala = dati pa rin (o wala)
    $type = (string) ($it['request_type'] ?? '');
    if (!isset(request_types()[$type])) $type = (string) ($oldById[$rid]['request_type'] ?? '');
    if ($hasOld && $rid === 0 && $type === '') $errors[] = "$label: choose the request type.";
    if ($type === 'new') { $oldItem = 0; $oldDate = ''; }
    if ($hasOld) {
        $od = DateTime::createFromFormat('Y-m-d', $oldDate);
        if ($oldDate !== '' && (!$od || $od->format('Y-m-d') !== $oldDate || $oldDate > date('Y-m-d') || $oldDate < '1990-01-01')) {
            $errors[] = "$label: date purchased is not a valid date.";
        }
        if ($oldItem > 0) {
            $same = $rid > 0 && (int) ($oldById[$rid]['old_item_id'] ?? 0) === $oldItem
                    && (int) $oldById[$rid]['user_id'] === $userId;      // dati nang napili
            $st = $conn->prepare('SELECT i.date_purchased, EXISTS (SELECT 1 FROM transaction_tb t WHERE t.item_id = i.item_id AND t.user_id = ?) AS own
                                  FROM item_tb i WHERE i.item_id = ?');
            $st->bind_param('ii', $userId, $oldItem);
            $st->execute();
            $unit = $st->get_result()->fetch_assoc();
            if (!$same && (!$unit || !$unit['own'])) {
                $errors[] = "$label: the old unit is not one of the requestor's assets.";
            }
            if (!empty($unit['date_purchased'])) $oldDate = '';          // ang petsa ay nasa asset
        }
    }

    $clean[] = [
        'has_old' => $hasOld, 'type' => $type, 'old_item' => $oldItem, 'old_date' => $oldDate,
        'n'    => $n, 'i' => $i, 'label' => $label,
        'rid'  => $rid,
        'item' => $item, 'desc' => $desc, 'qty' => (int) $qty, 'uom' => $uom,
        'date' => $date, 'remarks' => $rem, 'status' => $stat, 'source' => $src,
    ];
}

if (!$clean) {
    $errors[] = 'Add at least one item.';
}

if ($errors) {
    lmr_json(['success' => false, 'message' => $errors[0] . (count($errors) > 1 ? ' (+' . (count($errors) - 1) . ' more)' : ''), 'errors' => $errors], 422);
}

$me = (int) $_SESSION['user_id'];

// ---------------------------------------------------------------------------
//  STOCK SA ASSETS
// ---------------------------------------------------------------------------
$stockErrors = [];                                 // mensahe
$itemErrors  = [];                                 // para markahan ang Qty sa form
$stockLog    = [];                                 // para sa User Logs

/* Kukunin ba sa stock? (source = stock at hindi Rejected / Canceled) */
$wantsStock = static fn(array $c, string $statusKey) =>
    $c['source'] === 'stock' && !in_array($statusKey, ['rejected', 'canceled'], true);

/* Bawasan ang stock para sa isang item; itala ang error kapag kulang */
$takeStock = static function (array $c, int $requestId) use ($conn, &$stockErrors, &$itemErrors, &$stockLog) {
    try {
        lmr_stock_take($conn, $requestId, $c['item'], $c['desc'], $c['qty']);
        $stockLog[] = $c['qty'] . ' × ' . $c['item'];
    } catch (LmrStockError $e) {
        $msg = $e->getMessage() === 'not in Assets'
            ? '"' . $c['item'] . '" is not in Assets. Choose "For purchase".'
            : ($e->available > 0
                ? 'Only ' . $e->available . ' available in Assets. Lower the quantity or choose "For purchase".'
                : 'Out of stock in Assets. Choose "For purchase".');
        $stockErrors[] = $c['label'] . ': ' . $msg;
        $itemErrors[$c['i']] = ['field' => 'quantity', 'message' => $msg, 'available' => $e->available];
    }
};

/* Kulang ang stock: ibalik lahat at sabihin kung alin */
$failStock = static function () use ($conn, &$stockErrors, &$itemErrors, $clean) {
    $conn->rollback();
    lmr_json([
        'success'     => false,
        'message'     => $stockErrors[0] . (count($stockErrors) > 1 ? ' (+' . (count($stockErrors) - 1) . ' more)' : ''),
        'errors'      => $stockErrors,
        'item_errors' => $itemErrors,
        'assets'      => lmr_asset_stock($conn, array_column($clean, 'item')),   // pinakabagong stock
    ], 422);
};

/*
 * I-save ang lumang unit ng isang item (sa loob ng transaction).
 * May napiling asset na WALANG Date Purchased: doon din ilalagay ang petsang
 * ini-type ng IT. Hindi pinapalitan ang petsang nasa asset na.
 */
$assetDates = [];                                  // para sa User Logs at mensahe
$saveOld = static function (array $c, int $requestId) use ($conn, &$assetDates) {
    if (!$c['has_old']) return;
    $st = $conn->prepare("UPDATE request_tb SET request_type = NULLIF(?, ''), old_item_id = NULLIF(?, 0), old_date_purchased = NULLIF(?, '') WHERE request_id = ?");
    $st->bind_param('sisi', $c['type'], $c['old_item'], $c['old_date'], $requestId);
    if (!$st->execute()) {
        throw new RuntimeException($st->error);
    }
    if ($c['old_item'] > 0 && $c['old_date'] !== '') {
        $st = $conn->prepare('UPDATE item_tb SET date_purchased = ? WHERE item_id = ? AND date_purchased IS NULL');
        $st->bind_param('si', $c['old_date'], $c['old_item']);
        if (!$st->execute()) {
            throw new RuntimeException($st->error);
        }
        if ($st->affected_rows === 1) {
            $assetDates[$c['old_item']] = $c['old_date'];
        }
    }
};

/* Dagdag sa log: alin asset ang nalagyan ng Date Purchased */
$assetDateLog = static function () use (&$assetDates): string {
    $t = [];
    foreach ($assetDates as $id => $d) $t[] = "#$id = $d";
    return $t ? '; Date Purchased saved in Assets: ' . implode(', ', $t) : '';
};

/* Bagong stock (para sa suggestion sa browser) ng mga item na nagalaw */
$assetsFor = static fn(array $names) => lmr_asset_stock($conn, $names);

// ===========================================================================
//  CREATE
// ===========================================================================
if ($mode === 'create') {
    $conn->begin_transaction();
    try {
        // Susunod na LMR No (naka-lock para walang kapareho kahit sabay mag-save)
        $res = $conn->query("SELECT MAX(CAST(SUBSTRING(lmr_no, 4) AS UNSIGNED)) AS max_id
                             FROM request_tb WHERE lmr_no LIKE 'IT-%' FOR UPDATE");
        $max   = (int) ($res->fetch_assoc()['max_id'] ?? 0);
        $lmrNo = 'IT-' . str_pad((string) ($max + 1), 6, '0', STR_PAD_LEFT);

        $st = $conn->prepare("INSERT INTO request_tb
            (lmr_no, user_id, requestor, department, item, description, quantity, UoM,
             date_needed, remarks, status, date_created, date_updated, created_by, ticket_id, purchaser_id, source)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), NOW(), ?, ?, ?, NULLIF(?, ''))");

        $newIds = [];
        foreach ($clean as $c) {
            $statusLabel = $statuses[$c['status']]['label'];
            $st->bind_param('sissssissssiiis',
                $lmrNo, $userId, $requestor, $department, $c['item'], $c['desc'], $c['qty'], $c['uom'],
                $c['date'], $c['remarks'], $statusLabel, $me, $ticketId, $purchaserId, $c['source']);
            if (!$st->execute()) {
                throw new RuntimeException($st->error);
            }
            $newId = (int) $conn->insert_id;
            $newIds[] = $newId;
            $saveOld($c, $newId);
            if ($wantsStock($c, $c['status'])) {
                $takeStock($c, $newId);
            }
        }
        if ($stockErrors) {
            $failStock();
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        log_system('error', 'create_failed', 'Create IT LMR failed: ' . $e->getMessage(), [], 'it_lmr');
        lmr_json(['success' => false, 'message' => 'Could not save the LMR. Nothing was saved — please try again.'], 500);
    }

    log_activity('create', 'it_lmr', "created IT LMR $lmrNo (" . count($newIds) . ' item' . (count($newIds) > 1 ? 's' : '') . ") for $requestor" . $assetDateLog()
        . ($stockLog ? '; taken from Assets stock: ' . implode(', ', $stockLog) : ''),
        ['lmr_no' => $lmrNo, 'request_ids' => $newIds, 'stock_taken' => $stockLog], 'success');

    $rows = array_map(static fn($r) => ['id' => (int) $r['request_id'], 'html' => lmr_row_html($r)], lmr_rows($conn, $newIds));
    lmr_json([
        'success' => true,
        'mode'    => 'create',
        'lmr_no'  => $lmrNo,
        'message' => "LMR $lmrNo created with " . count($newIds) . ' item' . (count($newIds) > 1 ? 's' : '') . '.'
                     . ($stockLog ? ' Taken from Assets stock: ' . implode(', ', $stockLog) . '.' : ''),
        'rows'    => $rows,
        'assets'  => $assetsFor(array_column($clean, 'item')),
    ]);
}

// ===========================================================================
//  EDIT (buong LMR)
// ===========================================================================
$lmrNo   = (string) $old['lmr_no'];
$changes = [];                                     // para sa log
$touched = [];

$conn->begin_transaction();
try {
    // Requestor, Ticket at Purchaser: para sa lahat ng item ng LMR
    $st = $conn->prepare('UPDATE request_tb SET user_id = ?, requestor = ?, department = ?, ticket_id = ?, purchaser_id = ?
                          WHERE lmr_no = ?');
    $st->bind_param('issiis', $userId, $requestor, $department, $ticketId, $purchaserId, $lmrNo);
    if (!$st->execute()) {
        throw new RuntimeException($st->error);
    }

    $upd = $conn->prepare("UPDATE request_tb SET
            item = ?, description = ?, quantity = ?, UoM = ?, date_needed = ?, remarks = ?, status = ?,
            closed_date = IF(? = 'closed' AND closed_date IS NULL, NOW(), closed_date),
            source = IF(? = '', source, ?)
        WHERE request_id = ?");
    $ins = $conn->prepare("INSERT INTO request_tb
            (lmr_no, user_id, requestor, department, item, description, quantity, UoM,
             date_needed, remarks, status, date_created, date_updated, created_by, ticket_id, purchaser_id, source)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), NOW(), ?, ?, ?, NULLIF(?, ''))");
    $lg  = $conn->prepare('INSERT INTO request_logs (request_id, changed_by, old_status, new_status, comment) VALUES (?, ?, ?, ?, ?)');
    $logComment = 'Changed via Edit LMR';

    foreach ($clean as $c) {
        if ($c['rid'] > 0) {
            $prev = $oldById[$c['rid']];
            // Lumang status na wala na sa listahan: panatilihin
            $statusLabel = isset($statuses[$c['status']]) ? $statuses[$c['status']]['label'] : $prev['status'];
            $newKey = lmr_status_key($statusLabel);
            $upd->bind_param('ssisssssssi', $c['item'], $c['desc'], $c['qty'], $c['uom'], $c['date'],
                $c['remarks'], $statusLabel, $newKey, $c['source'], $c['source'], $c['rid']);
            if (!$upd->execute()) {
                throw new RuntimeException($upd->error);
            }
            if ($newKey !== lmr_status_key($prev['status'])) {
                $lg->bind_param('iisss', $c['rid'], $me, $prev['status'], $statusLabel, $logComment);
                $lg->execute();
            }
            // Stock: ibalik muna ang dating nabawas, tapos kunin ulit ayon sa
            // bagong laman (net = tamang bilang; ang sariling bawas ay
            // nagagamit ulit kaya hindi nagkukulang nang mali)
            $returned = lmr_stock_return($conn, $c['rid']);
            // Na-issue na ang bahagi (right-click > Issue): ang natitira lang ang ireserba
            $issued = (int) ($prev['issued_qty'] ?? 0);
            $c['qty'] = max(0, $c['qty'] - $issued);
            if ($c['source'] === '' && (int) ($prev['stock_taken'] ?? 0) > 0) {
                $c['source'] = 'stock';      // hindi binago sa form: panatilihin ang reserba
            }
            if ($c['qty'] > 0 && $wantsStock($c, $newKey)) {
                $before = count($stockLog);
                $takeStock($c, $c['rid']);
                // Walang nagbago (parehong item at qty): huwag nang i-log
                if (count($stockLog) > $before && $returned === $c['qty'] && $prev['item'] === $c['item']) {
                    array_pop($stockLog);
                } elseif (count($stockLog) > $before && $returned) {
                    $stockLog[count($stockLog) - 1] .= ' (was ' . $returned . ')';
                }
            } elseif ($returned) {
                $stockLog[] = 'returned ' . $returned . ' × ' . $prev['item'];
            }
            $saveOld($c, $c['rid']);
            $touched[] = $c['rid'];
        } else {
            $statusLabel = $statuses[$c['status']]['label'];
            $ins->bind_param('sissssissssiiis', $lmrNo, $userId, $requestor, $department, $c['item'], $c['desc'],
                $c['qty'], $c['uom'], $c['date'], $c['remarks'], $statusLabel, $me, $ticketId, $purchaserId, $c['source']);
            if (!$ins->execute()) {
                throw new RuntimeException($ins->error);
            }
            $newId = (int) $conn->insert_id;
            $touched[] = $newId;
            $saveOld($c, $newId);
            $changes[] = 'added ' . $c['item'];
            if ($wantsStock($c, $c['status'])) {
                $takeStock($c, $newId);
            }
        }
    }
    if ($stockErrors) {
        $failStock();
    }
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    log_system('error', 'update_failed', 'Edit IT LMR ' . $lmrNo . ' failed: ' . $e->getMessage(), [], 'it_lmr');
    lmr_json(['success' => false, 'message' => 'Could not save the changes. Nothing was saved — please try again.'], 500);
}

$added = count($changes);
log_activity('update', 'it_lmr', "edited IT LMR $lmrNo (" . count($touched) . ' item' . (count($touched) > 1 ? 's' : '')
    . ($added ? ", $added added" : '') . ')' . ($stockLog ? '; Assets stock: ' . implode(', ', $stockLog) : '') . $assetDateLog(),
    ['lmr_no' => $lmrNo, 'request_ids' => $touched, 'purchaser_id' => $purchaserId, 'stock' => $stockLog], 'success');

// Lahat ng item ng LMR (nagbago ang Requestor / Ticket / Purchaser ng lahat)
$allIds = array_unique(array_merge(array_keys($oldById), $touched));
$rows = array_map(static fn($r) => ['id' => (int) $r['request_id'], 'html' => lmr_row_html($r)], lmr_rows($conn, $allIds));
lmr_json([
    'success' => true,
    'mode'    => 'edit',
    'lmr_no'  => $lmrNo,
    'message' => "LMR $lmrNo updated" . ($added ? " ($added item" . ($added > 1 ? 's' : '') . ' added)' : '') . '.',
    'rows'    => $rows,
    'assets'  => $assetsFor(array_merge(array_column($clean, 'item'), array_column($oldById, 'item'))),
]);
