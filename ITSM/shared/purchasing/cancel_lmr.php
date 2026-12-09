<?php
/*
 * ============================================================================
 *  PURCHASING LMR - CANCEL NG REQUESTOR (shared: user + admin)
 * ============================================================================
 *  ANO ITO : Kinakansela ng requestor (o ng gumawa) ang LMR habang PENDING pa.
 *            HINDI binubura: status lang ang nagiging "cancelled", kaya nasa
 *            listahan, print at history pa rin. Hindi na ito nababago pagkatapos.
 *              - Buong LMR : lahat ng item (na hindi pa cancelled) ay Pending dapat
 *              - Isang item: ang item na iyon lang ang dapat Pending
 *            Lahat o wala (iisang transaction).
 *
 *  GAMIT   : POST (purch_lmr.js), sa pamamagitan ng:
 *              user/ticket/includes/cancel_lmr.php
 *              admin/ticket/includes/cancel_lmr.php
 *
 *  DATA    : lmr_no; opsyonal: request_id (isang item lang), reason (max 500)
 *            purch_request_tb, purch_request_history_tb
 *
 *  OUTPUT  : JSON { success, message, ids }
 *            error -> { success: false, message } (401/403/404/409/422/500)
 * ============================================================================
 */

// Bawal buksan nang direkta: dapat dumaan sa placeholder ng user/ o admin/
if (!defined('ITSM_PORTAL') || !isset($conn)) {
    http_response_code(403);
    exit('Forbidden.');
}
require_once __DIR__ . '/../config/purchasing.php';
require_once __DIR__ . '/purch_table.php';     // purch_viewer(), purch_fetch_rows(), purch_need_msg()

$reply = static function (int $code, array $data) {
    if (ob_get_length()) ob_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$fail = static fn(int $code, string $msg) => $reply($code, ['success' => false, 'message' => $msg]);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $fail(405, 'Invalid request.');
$viewer = purch_viewer($conn);
$me     = (int) $viewer['user_id'];
if (!$me)                          $fail(401, 'You are not logged in.');
if (!$viewer['can_cancel_own'])    $fail(403, purch_need_msg('purch.cancel_own'));

$lmrNo  = trim((string) ($_POST['lmr_no'] ?? ''));
$one    = (int) ($_POST['request_id'] ?? 0);
$reason = trim((string) ($_POST['reason'] ?? ''));
if ($lmrNo === '')             $fail(422, 'LMR No. is required.');
if (mb_strlen($reason) > 500)  $fail(422, 'The reason must not exceed 500 characters.');

// Mga item na nakikita niya
$ids = array_map(static fn($r) => (int) $r['request_id'], purch_fetch_rows($conn, $viewer, [], [$lmrNo]));
if ($one) $ids = array_values(array_intersect($ids, [$one]));
if (!$ids) $fail(404, 'This LMR was not found, or you do not have access to it.');

$reportMode = (new mysqli_driver())->report_mode;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$done = [];
try {
    $conn->begin_transaction();
    // Buong LMR: LAHAT ng item nito (kahit hindi niya nakikita), para hindi kalahati lang ang makansela
    if ($one) {
        $st = $conn->prepare('SELECT request_id, user_id, created_by, item, status FROM purch_request_tb WHERE request_id = ? FOR UPDATE');
        $st->bind_param('i', $one);
    } else {
        $st = $conn->prepare('SELECT request_id, user_id, created_by, item, status FROM purch_request_tb WHERE TRIM(lmr_no) = ? ORDER BY request_id FOR UPDATE');
        $st->bind_param('s', $lmrNo);
    }
    $st->execute();
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $status = strtolower(trim((string) $r['status']));
        if ($status === 'cancelled') continue;
        if ((int) $r['created_by'] !== $me && (int) $r['user_id'] !== $me) {
            throw new DomainException('Only the requestor can cancel this ' . ($one ? 'item.' : 'LMR.'));
        }
        if ($status !== 'pending') {
            throw new RangeException(($one ? 'This item' : 'This LMR') . ' can no longer be cancelled: ' . $r['item'] . ' is already ' . purch_label($status) . '.');
        }
        $done[(int) $r['request_id']] = (string) $r['status'];
    }
    if (!$done) throw new RangeException(($one ? 'This item' : 'This LMR') . ' is already cancelled.');

    $up = $conn->prepare("UPDATE purch_request_tb SET status = 'cancelled' WHERE request_id = ?");
    $hi = $conn->prepare('INSERT INTO purch_request_history_tb (request_id, changed_by, comment, changes_json) VALUES (?, ?, ?, ?)');
    foreach ($done as $id => $old) {
        $up->bind_param('i', $id);
        $up->execute();
        $json = json_encode(['status' => ['old' => $old, 'new' => 'cancelled']], JSON_UNESCAPED_UNICODE);
        $hi->bind_param('iiss', $id, $me, $reason, $json);
        $hi->execute();
    }
    $conn->commit();
} catch (DomainException $e) {
    $conn->rollback();
    $fail(403, $e->getMessage());
} catch (RangeException $e) {
    $conn->rollback();
    $fail(409, $e->getMessage());
} catch (Throwable $e) {
    $conn->rollback();
    if (function_exists('log_system')) log_system('error', 'sql_error', 'Cancel LMR failed: ' . $e->getMessage(), ['lmr_no' => $lmrNo], 'purchasing');
    $fail(500, 'The LMR could not be cancelled. Nothing was changed; please try again.');
}
mysqli_report($reportMode);

$n = count($done);
if (function_exists('log_activity')) {
    log_activity('cancel', 'purchasing', 'cancelled ' . ($one ? '1 item of ' : '') . 'Purchasing LMR ' . purch_lmr_label($conn, $lmrNo), ['request_ids' => array_keys($done), 'reason' => $reason], 'warning');
}
$reply(200, ['success' => true, 'ids' => array_keys($done),
             'message' => purch_lmr_label($conn, $lmrNo) . ($one ? ': item cancelled.' : ' was cancelled (' . $n . ' item' . ($n === 1 ? '' : 's') . ').')]);
