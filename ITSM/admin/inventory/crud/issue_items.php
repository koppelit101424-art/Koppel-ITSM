<?php
/*
 * ============================================================================
 *  ISSUE / BORROW ITEMS (maraming item sa iisang issuance) - AJAX SAVE
 * ============================================================================
 *  ANO ITO : Isang pagbibigay ng isa o maraming item sa isang user, hal.
 *            Juan Cruz: Laptop + Charger + Mouse -> ISS-2026-00012.
 *            Lahat o wala: kapag may isang linyang mali (kulang ang stock,
 *            hindi Pending ang LMR...), walang nase-save.
 *            Ang bawat linya ay dumadaan sa parehong tuntunin ng dating
 *            isahang Issue / Borrow (includes/hand_out_item.php).
 *
 *  GAMIT   : POST index.php?ajax=issue_items
 *              action       issued | borrowed
 *              user_id, action_date (YYYY-MM-DD),
 *              reason (Issue lang, REQUIRED: defective | replacement | new),
 *              remarks = additional info (sa issuance lang, hindi sa bawat item)
 *              lmr_status   bagong status ng mga naka-link na IT LMR (Issue)
 *              lines[i][item_id|quantity|lmr_request_id]
 *
 *  DATA    : includes/hand_out_item.php, includes/issuance_helpers.php,
 *            includes/inventory_row.php, includes/trans_row.php
 *
 *  OUTPUT  : JSON
 *    { success, message, issuance: {id, no} | null,
 *      lines: [ {transaction_id, item_id, quantity_left, item_row_html, trans_row_html} ] }
 *    error -> { success: false, message, line: <index> }   (422 / 404 / 409 / 500)
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/../../../shared/helpers/permissions.php';
perm_require($conn, 'assets.issue', true);           // pareho ng issue_item.php / borrow_item.php

require_once __DIR__ . '/../includes/hand_out_item.php';
require_once __DIR__ . '/../includes/issuance_helpers.php';
require_once __DIR__ . '/../includes/trans_row.php';

ob_start();
item_action_require_admin();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    item_action_respond(['success' => false, 'message' => 'Invalid request.'], 405);
}

const ISSUE_MAX_LINES = 100;

/* ---------- 1. BASAHIN ---------- */
$action  = ($_POST['action'] ?? 'issued') === 'borrowed' ? 'borrowed' : 'issued';
$isIssue = $action === 'issued';
$verb    = $isIssue ? 'issued' : 'borrowed';
$userId  = (int) ($_POST['user_id'] ?? 0);
$date    = item_action_post('action_date');
$remarks = item_action_post('remarks');
$reason  = $isIssue ? issuance_reason_post() : '';
$status  = (string) ($_POST['lmr_status'] ?? 'proceed request');

$lines = [];
foreach ((array) ($_POST['lines'] ?? []) as $l) {
    if (!is_array($l) || (int) ($l['item_id'] ?? 0) <= 0) continue;          // blangkong linya
    $lines[] = [
        'item_id'        => (int) $l['item_id'],
        'quantity'       => trim((string) ($l['quantity'] ?? '1')),
        'lmr_request_id' => (int) ($l['lmr_request_id'] ?? 0),
        'lmr_status'     => $status,
    ];
}

/* ---------- 2. I-CHECK (lahat muna) ---------- */
$uc = hand_out_user_check($conn, $userId, $isIssue);
$errors = $uc['error'] !== '' ? [$uc['error']] : [];
if (!item_action_valid_date($date)) $errors[] = ($isIssue ? 'Date Issued' : 'Date') . ' is not a valid date.';
if ($isIssue && $reason === '') $errors[] = 'Please choose the reason of issuance.';
if (!$lines) $errors[] = 'Add at least one item.';
if (count($lines) > ISSUE_MAX_LINES) $errors[] = 'Up to ' . ISSUE_MAX_LINES . ' items per issuance.';
if ($errors) {
    item_action_respond(['success' => false, 'message' => implode(' ', $errors)], 422);
}
$user = $uc['user'];

$checks = [];
$perItem = [];       // kabuuang qty bawat item (parehong item sa ilang linya)
foreach ($lines as $i => $l) {
    try {
        $c = hand_out_line_check($conn, $isIssue, $l);
    } catch (HandOutError $e) {
        item_action_respond(['success' => false, 'message' => 'Line ' . ($i + 1) . ': ' . $e->getMessage(), 'line' => $i], $e->getCode() ?: 422);
    }
    $iid = (int) $c['item']['item_id'];
    $perItem[$iid] = ($perItem[$iid] ?? 0) + $c['quantity'];
    $checks[] = $c;
}
// Parehong item sa ilang linya: hindi lalampas sa stock + reserba ng mga LMR nito
foreach ($perItem as $iid => $total) {
    $reserved = 0; $first = null;
    foreach ($checks as $i => $c) {
        if ((int) $c['item']['item_id'] !== $iid) continue;
        $first ??= $i;
        $reserved += $c['reserved_here'];
    }
    $avail = (int) $checks[$first]['item']['quantity'] + $reserved;
    if ($total > $avail) {
        $it = $checks[$first]['item'];
        item_action_respond(['success' => false, 'line' => $first,
            'message' => "Not enough stock for {$it['item_code']} ({$it['name']}): {$total} requested, only {$avail} left."], 409);
    }
}

/* ---------- 3. I-SAVE (iisang transaction) ---------- */
$now        = new DateTime('now', new DateTimeZone('Asia/Manila'));
$actionDate = $date . ' ' . $now->format('H:i:s');
$ready      = issuance_ready($conn);
issuance_reason_ready($conn);                        // bago ang transaction (ALTER = kusang commit)
$issuance   = null;
$written    = [];
$lmrDone    = [];

item_action_db_strict(true);
try {
    $conn->begin_transaction();
    if ($ready) {
        $issuance = issuance_create($conn, ['user_id' => $userId, 'action' => $action, 'action_date' => $actionDate, 'remarks' => $remarks, 'reason' => $reason]);
    }
    foreach ($checks as $i => $c) {
        try {
            // Remarks: nasa issuance (iisang form) lang; walang header (luma) -> sa item
            $written[$i] = hand_out_line_write($conn, $c, $action, $userId, $issuance ? '' : $remarks, $actionDate,
                $issuance['id'] ?? null, $lmrDone, $issuance['no'] ?? '', $issuance ? '' : $reason);
        } catch (HandOutError $e) {
            throw new HandOutError('Line ' . ($i + 1) . ': ' . $e->getMessage(), $e->getCode());
        }
    }
    $conn->commit();
} catch (HandOutError $e) {
    $conn->rollback();
    item_action_db_strict(false);
    item_action_respond(['success' => false, 'message' => $e->getMessage()], $e->getCode() ?: 409);
} catch (Throwable $e) {
    $conn->rollback();
    item_action_db_strict(false);
    log_system('error', 'sql_error', 'Issue items failed: ' . $e->getMessage(), ['user_id' => $userId, 'lines' => count($checks)], 'database');
    item_action_respond(['success' => false, 'message' => 'Could not save. Nothing was saved; please try again.'], 500);
}
item_action_db_strict(false);

/* ---------- 4. LOG AT SAGOT ---------- */
$out = [];
$labels = [];
$changedLmr = [];
foreach ($checks as $i => $c) {
    $iid = (int) $c['item']['item_id'];
    $fresh = item_action_find($conn, $iid);
    $out[] = [
        'transaction_id' => $written[$i]['transaction_id'],
        'item_id'        => $iid,
        'quantity_left'  => (int) ($fresh['quantity'] ?? 0),
        'item_row_html'  => item_action_row_html($conn, $iid),
        'trans_row_html' => trans_row_html_by_id($conn, $written[$i]['transaction_id']),
    ];
    $labels[] = $c['quantity'] . ' × ' . itsm_log_label($c['item']['name'], $iid) . ($c['lmr'] ? ' (IT LMR ' . $c['lmr']['lmr_no'] . ')' : '');
    if ($written[$i]['status_changed']) $changedLmr[] = $c['lmr']['lmr_no'];
}
$n = count($out);
$ref = $issuance ? $issuance['no'] . ': ' : '';
$statusLabel = $changedLmr ? lmr_statuses()[lmr_status_key($status)]['label'] : '';
log_activity($isIssue ? 'issue' : 'borrow', 'inventory',
    $ref . $verb . ' ' . implode(', ', array_slice($labels, 0, 15)) . ($n > 15 ? ', … (' . $n . ' items)' : '')
        . ' to ' . itsm_log_label($user['fullname'], $userId)
        . ($changedLmr ? '; IT LMR ' . implode(', ', array_unique($changedLmr)) . ' set to "' . $statusLabel . '"' : ''),
    ['issuance_id' => $issuance['id'] ?? null, 'issuance_no' => $issuance['no'] ?? null, 'user_id' => $userId,
     'transaction_ids' => array_column($out, 'transaction_id'), 'reason' => issuance_reason_label($reason), 'remarks' => $remarks], 'success');

item_action_respond([
    'success'  => true,
    'message'  => ($n === 1 ? '1 item' : "$n items") . " {$verb} to {$user['fullname']}" . ($issuance ? " ({$issuance['no']})" : '') . '.'
                  . ($changedLmr ? ' IT LMR ' . implode(', ', array_unique($changedLmr)) . " now {$statusLabel}." : ''),
    'issuance' => $issuance,
    'lines'    => $out,
]);
