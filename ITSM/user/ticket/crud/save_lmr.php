<?php
/*
 * ============================================================================
 *  SAVE IT LMR - END USER (AJAX)  - Create at Edit ng sariling LMR
 * ============================================================================
 *  ANO ITO : Sine-save ang Create / Edit LMR pop-up ng user portal
 *            (user/ticket/requests.php). Pumapalit sa lumang buong page na
 *            ticket/includes/add_request.php at edit_it_request.php.
 *            Para sa end user:
 *              - siya mismo ang Requestor (galing sa user_tb, hindi sa browser)
 *              - laging "Pending" ang bago; walang Status / Source / Purchaser
 *              - walang galaw sa stock ng Assets (ang IT ang mag-iissue sa
 *                Assets > Issue, doon nababawas)
 *              - Edit: sariling LMR lang, at Pending na item lang ang
 *                nababago; puwedeng magdagdag ng item
 *            Pagka-Create: email gaya ng dati (request_email_notification.php)
 *
 *  GAMIT   : POST index.php?ajax=save_lmr  (user portal)
 *              mode       = create | edit
 *              request_id = (edit) kahit anong item ng LMR
 *              ticket_ref = ticket number o id (optional)
 *              items[i][request_id|item|description|quantity|uom|date_needed|remarks]
 *
 *  DATA    : request_tb, user_tb, ticket_tb
 *
 *  OUTPUT  : JSON { success, message, lmr_no, errors: [...] }
 * ============================================================================
 */
include_once __DIR__ . '/../../includes/auth.php';
include_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../../admin/ticket/includes/lmr_helpers.php';   // lmr_json, lmr_rows, ...

if (empty($_SESSION['user_id'])) {
    lmr_json(['success' => false, 'message' => 'Your session has expired. Please log in again.'], 401);
}
lmr_stock_table($conn);                          // bago ang transaction (DDL = kusang commit)

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    lmr_json(['success' => false, 'message' => 'Invalid request.'], 405);
}

$me        = (int) $_SESSION['user_id'];
$mode      = ($_POST['mode'] ?? 'create') === 'edit' ? 'edit' : 'create';
$requestId = (int) ($_POST['request_id'] ?? 0);
$ticketRef = trim((string) ($_POST['ticket_ref'] ?? ''));
$items     = is_array($_POST['items'] ?? null) ? array_values($_POST['items']) : [];
$errors    = [];

// Requestor = ang naka-login
$st = $conn->prepare('SELECT fullname, department FROM user_tb WHERE user_id = ?');
$st->bind_param('i', $me);
$st->execute();
$u = $st->get_result()->fetch_assoc();
if (!$u) {
    lmr_json(['success' => false, 'message' => 'Your account was not found. Please log in again.'], 401);
}
$requestor  = mb_substr((string) $u['fullname'], 0, 100);
$department = mb_substr((string) $u['department'], 0, 70);

// Reference ticket (optional)
$ticketId = 0;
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

// PERMISSIONS (kapag naka-ON ang IT LMR): Create / Edit own
require_once __DIR__ . '/../../../shared/helpers/permissions.php';
perm_require($conn, $mode === 'edit' ? 'itlmr.edit_own' : 'itlmr.create');

// Edit: sariling LMR lang
$lmrNo   = '';
$oldById = [];
if ($mode === 'edit') {
    $old = lmr_rows($conn, [$requestId])[0] ?? null;
    if (!$old || (int) $old['created_by'] !== $me) {
        lmr_json(['success' => false, 'message' => 'You can only edit your own LMR.'], 403);
    }
    $lmrNo = (string) $old['lmr_no'];
    $st = $conn->prepare('SELECT request_id FROM request_tb WHERE lmr_no = ? AND created_by = ?');
    $st->bind_param('si', $lmrNo, $me);
    $st->execute();
    $ids = array_map(static fn($r) => (int) $r[0], $st->get_result()->fetch_all());
    foreach (lmr_rows($conn, $ids) as $r) {
        $oldById[(int) $r['request_id']] = $r;
    }
}

// Items
$clean = [];
foreach ($items as $i => $it) {
    if (!is_array($it)) {
        continue;
    }
    $n    = $i + 1;
    $rid  = $mode === 'edit' ? (int) ($it['request_id'] ?? 0) : 0;
    $item = trim((string) ($it['item'] ?? ''));
    $desc = trim((string) ($it['description'] ?? ''));
    $qty  = trim((string) ($it['quantity'] ?? ''));
    $uom  = trim((string) ($it['uom'] ?? ''));
    $date = trim((string) ($it['date_needed'] ?? ''));
    $rem  = trim((string) ($it['remarks'] ?? ''));

    if ($rid > 0) {
        if (!isset($oldById[$rid])) {
            $errors[] = "Item #$n no longer exists in this LMR. Please reload the page.";
            continue;
        }
        if (lmr_status_key($oldById[$rid]['status']) !== 'pending') {
            continue;                                // naproseso na: hindi na nababago
        }
    }
    if ($rid === 0 && $item === '' && $desc === '') {
        continue;                                    // blangkong bagong item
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

    $clean[] = ['rid' => $rid, 'item' => $item, 'desc' => $desc, 'qty' => (int) $qty, 'uom' => $uom,
                'date' => $date, 'remarks' => $rem];
}
if (!$clean && $mode === 'create') {
    $errors[] = 'Add at least one item.';
}
if ($errors) {
    lmr_json(['success' => false, 'message' => $errors[0] . (count($errors) > 1 ? ' (+' . (count($errors) - 1) . ' more)' : ''), 'errors' => $errors], 422);
}

$pending = lmr_statuses()['pending']['label'];
$ins = $conn->prepare("INSERT INTO request_tb
        (lmr_no, user_id, requestor, department, item, description, quantity, UoM,
         date_needed, remarks, status, date_created, date_updated, created_by, ticket_id)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), NOW(), ?, ?)");

$conn->begin_transaction();
try {
    if ($mode === 'create') {
        // LMR No (naka-lock: walang kapareho kahit sabay mag-save)
        $res   = $conn->query("SELECT MAX(CAST(SUBSTRING(lmr_no, 4) AS UNSIGNED)) AS max_id
                               FROM request_tb WHERE lmr_no LIKE 'IT-%' FOR UPDATE");
        $lmrNo = 'IT-' . str_pad((string) ((int) ($res->fetch_assoc()['max_id'] ?? 0) + 1), 6, '0', STR_PAD_LEFT);
    } else {
        // Ticket: para sa buong LMR (pending na item lang)
        $st = $conn->prepare("UPDATE request_tb SET ticket_id = ? WHERE lmr_no = ? AND created_by = ? AND LOWER(TRIM(status)) = 'pending'");
        $st->bind_param('isi', $ticketId, $lmrNo, $me);
        $st->execute();
    }

    $upd = $conn->prepare("UPDATE request_tb SET requestor = ?, department = ?, item = ?, description = ?, quantity = ?,
                               UoM = ?, date_needed = ?, remarks = ?, date_updated = NOW()
                           WHERE request_id = ? AND created_by = ? AND LOWER(TRIM(status)) = 'pending'");
    $added = 0;
    foreach ($clean as $c) {
        if ($c['rid'] > 0) {
            $upd->bind_param('ssssisssii', $requestor, $department, $c['item'], $c['desc'], $c['qty'],
                $c['uom'], $c['date'], $c['remarks'], $c['rid'], $me);
            if (!$upd->execute()) {
                throw new RuntimeException($upd->error);
            }
        } else {
            $ins->bind_param('sissssissssii', $lmrNo, $me, $requestor, $department, $c['item'], $c['desc'],
                $c['qty'], $c['uom'], $c['date'], $c['remarks'], $pending, $me, $ticketId);
            if (!$ins->execute()) {
                throw new RuntimeException($ins->error);
            }
            $added++;
        }
    }
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    log_system('error', $mode . '_failed', 'End-user IT LMR ' . $mode . ' failed: ' . $e->getMessage(), [], 'it_lmr');
    lmr_json(['success' => false, 'message' => 'Could not save the LMR. Nothing was saved — please try again.'], 500);
}

if ($mode === 'create') {
    log_activity('create', 'it_lmr', "created IT LMR $lmrNo (" . count($clean) . ' item' . (count($clean) > 1 ? 's' : '') . ')',
        ['lmr_no' => $lmrNo, 'portal' => 'user'], 'success');

    // Email gaya ng dati (request_email_notification.php)
    $lmr_no     = $lmrNo;
    $user_id    = $me;
    $validItems = array_map(static fn($c) => ['item' => $c['item'], 'desc' => $c['desc'], 'qty' => $c['qty'],
                                              'uom' => $c['uom'], 'date_needed' => $c['date'], 'status' => $pending], $clean);
    try {
        ob_start();
        include __DIR__ . '/../includes/request_email_notification.php';
        ob_end_clean();
    } catch (Throwable $e) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        log_system('warning', 'email_failed', "IT LMR $lmrNo email failed: " . $e->getMessage(), [], 'it_lmr');
    }

    lmr_json(['success' => true, 'lmr_no' => $lmrNo,
              'message' => "LMR $lmrNo submitted with " . count($clean) . ' item' . (count($clean) > 1 ? 's' : '') . '.']);
}

log_activity('update', 'it_lmr', "edited IT LMR $lmrNo" . ($added ? " ($added item" . ($added > 1 ? 's' : '') . ' added)' : ''),
    ['lmr_no' => $lmrNo, 'portal' => 'user'], 'success');
lmr_json(['success' => true, 'lmr_no' => $lmrNo,
          'message' => "LMR $lmrNo updated" . ($added ? " ($added item" . ($added > 1 ? 's' : '') . ' added)' : '') . '.']);
