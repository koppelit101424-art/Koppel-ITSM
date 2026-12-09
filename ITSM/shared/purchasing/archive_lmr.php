<?php
/*
 * ============================================================================
 *  PURCHASING LMR - ARCHIVE / UNARCHIVE (manual, right-click menu)
 * ============================================================================
 *  ANO ITO : Archive   -> ilipat ang buong LMR sa Archived tab (kahit may galaw
 *                         pa), hanggang i-Unarchive.
 *            Unarchive -> alisin sa Archived (manual man o dahil 30 araw nang
 *                         walang galaw). Naitatala sa history, kaya bagong
 *                         galaw ito: babalik sa Active Requests.
 *            Hindi para sa tapos na (Closed / Rejected / Cancelled).
 *            Purchasing / admin na may "Update request" lang.
 *  GAMIT   : POST (purch_lmr.js) lmr_no, do=archive|unarchive, sa pamamagitan ng
 *              user/ticket/includes/archive_lmr.php
 *              admin/ticket/includes/archive_lmr.php
 *  DATA    : purch_lmr_tb.archived_at / archived_by (additive na column),
 *            purch_request_history_tb (talaan), purch_request_tb.date_updated (live)
 *  OUTPUT  : JSON { success, message, ids }
 * ============================================================================
 */

// Bawal buksan nang direkta: dapat dumaan sa placeholder ng user/ o admin/
if (!defined('ITSM_PORTAL') || !isset($conn)) {
    http_response_code(403);
    exit('Forbidden.');
}
require_once __DIR__ . '/purch_table.php';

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
if (!$me)                       $fail(401, 'You are not logged in.');
if (empty($viewer['can_archive'])) $fail(403, $viewer['is_purchasing'] ? purch_need_msg('purch.update') : 'Only Purchasing can archive LMRs.');

$lmrNo = trim((string) ($_POST['lmr_no'] ?? ''));
$do    = (string) ($_POST['do'] ?? '');
if ($lmrNo === '' || !in_array($do, ['archive', 'unarchive'], true)) $fail(422, 'Invalid request.');
if (!purch_archive_col($conn, true)) $fail(500, 'Could not prepare the archive. Please try again.');   // bago ang transaction

// Mga item na nakikita niya
$rows = purch_fetch_rows($conn, $viewer, [], [$lmrNo]);
if (!$rows) $fail(404, 'This LMR was not found, or you do not have access to it.');
$lmrId = (int) ($rows[0]['lmr_id'] ?? 0);
if ($lmrId <= 0) $fail(422, 'This LMR cannot be archived.');
$items = array_map(static fn($r) => purch_item_data($r + ['lmr_label' => null], $viewer), $rows);
$tab   = purch_tab_of($items);
$ids   = array_map(static fn($r) => (int) $r['request_id'], $rows);

if ($do === 'archive') {
    if (in_array($tab, ['closed', 'rejected'], true)) $fail(409, 'Closed or rejected LMRs cannot be archived.');
    if (!empty($rows[0]['archived_at']))              $fail(409, 'This LMR is already archived.');
} elseif ($tab !== 'archived') {
    $fail(409, 'This LMR is not archived.');
}

$reportMode = (new mysqli_driver())->report_mode;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $conn->begin_transaction();
    if ($do === 'archive') {
        $st = $conn->prepare('UPDATE purch_lmr_tb SET archived_at = NOW(), archived_by = ? WHERE lmr_id = ?');
        $st->bind_param('ii', $me, $lmrId);
    } else {
        $st = $conn->prepare('UPDATE purch_lmr_tb SET archived_at = NULL, archived_by = NULL WHERE lmr_id = ?');
        $st->bind_param('i', $lmrId);
    }
    $st->execute();
    // Talaan (Activity) + galaw: Unarchive = bagong galaw -> Active Requests
    $note = $do === 'archive' ? 'Archived.' : 'Unarchived. Moved back to Active Requests.';
    $hi = $conn->prepare("INSERT INTO purch_request_history_tb (request_id, changed_by, comment, changes_json) VALUES (?, ?, ?, '{}')");
    $hi->bind_param('iis', $ids[0], $me, $note);
    $hi->execute();
    // Para makita agad ng iba (live_tables.js)
    $in = implode(',', array_map('intval', $ids));
    $conn->query("UPDATE purch_request_tb SET date_updated = NOW() WHERE request_id IN ($in)");
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    mysqli_report($reportMode);
    error_log('archive_lmr: ' . $e->getMessage());
    $fail(500, 'Could not save. Please try again.');
}
mysqli_report($reportMode);

$label = purch_lmr_label($conn, trim((string) ($rows[0]['lmr_no'] ?? $lmrNo)));   // …-XXXXX habang hindi pa approved
$reply(200, ['success' => true, 'ids' => $ids,
             'message' => $do === 'archive' ? "$label was archived." : "$label was moved back to Active Requests."]);
