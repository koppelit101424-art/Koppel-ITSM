<?php
/*
 * ============================================================================
 *  PURCHASING LMR - DELETE (ADMIN LANG)
 * ============================================================================
 *  ANO ITO : Binubura ng admin ang buong LMR o isang item, anuman ang status.
 *            Ang mga user ay Cancel lang (cancel_lmr.php).
 *              - Kailangan ang dahilan, at i-type ang LMR No. para makumpirma
 *              - May kopya muna sa purch_deleted_tb (LMR, item, history,
 *                attachment records) para maibalik ng IT kung nagkamali
 *              - Hindi binubura ang mga file ng attachment sa server
 *              - Isang item lang: ang attachments ay lilipat sa natitirang item
 *              - Hindi na magagamit ulit ng automatic ang LMR No. (lmr_prefix.php)
 *            Lahat o wala (iisang transaction).
 *
 *  GAMIT   : POST (purch_lmr.js), sa pamamagitan ng:
 *              admin/ticket/includes/delete_lmr.php   (walang katumbas sa user portal)
 *
 *  DATA    : lmr_no, confirm (dapat kapareho ng lmr_no), reason (required, max 500);
 *            opsyonal: request_id (isang item lang)
 *
 *  OUTPUT  : JSON { success, message, ids: [binura] }
 *            error -> { success: false, message } (401/403/404/422/500)
 * ============================================================================
 */

// Bawal buksan nang direkta: dapat dumaan sa placeholder ng admin/
if (!defined('ITSM_PORTAL') || !isset($conn)) {
    http_response_code(403);
    exit('Forbidden.');
}
require_once __DIR__ . '/../config/purchasing.php';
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
$me = (int) ($_SESSION['user_id'] ?? 0);
if (!$me) $fail(401, 'You are not logged in.');

// ADMIN LANG: admin portal + user_type "admin" sa DATABASE (hindi lang sa session)
$st = $conn->prepare("SELECT 1 FROM user_tb WHERE user_id = ? AND is_active = 1 AND LOWER(TRIM(user_type)) = 'admin'");
$st->bind_param('i', $me);
$st->execute();
if (ITSM_PORTAL !== 'admin' || !$st->get_result()->num_rows) $fail(403, 'Only administrators can delete an LMR.');
$st->close();

$lmrNo  = trim((string) ($_POST['lmr_no'] ?? ''));
$one    = (int) ($_POST['request_id'] ?? 0);
$reason = trim((string) ($_POST['reason'] ?? ''));
if ($lmrNo === '')                                                                  $fail(422, 'LMR No. is required.');
// Ipinapakitang LMR No. (hindi pa approved: CMPNY-DEPT-YYMM-XXXXX, hindi REQ-…); iyon ang tina-type ng user
$lmrLabel = purch_lmr_label($conn, $lmrNo);
$typed    = trim((string) ($_POST['confirm'] ?? ''));
if (strcasecmp($typed, $lmrLabel) !== 0 && strcasecmp($typed, $lmrNo) !== 0)        $fail(422, 'Type the LMR No. exactly to confirm.');
if ($reason === '')                                                                 $fail(422, 'Please enter the reason.');
if (mb_strlen($reason) > 500)                                                       $fail(422, 'The reason must not exceed 500 characters.');

$viewer  = purch_viewer($conn);
$visible = array_map(static fn($r) => (int) $r['request_id'], purch_fetch_rows($conn, $viewer, [], [$lmrNo]));
if (!$visible || ($one && !in_array($one, $visible, true))) $fail(404, 'This LMR was not found, or you do not have access to it.');

$reportMode = (new mysqli_driver())->report_mode;
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    // Lalagyan ng kopya ng binura (BAGO ang transaction: ang CREATE ay kusang nagko-commit)
    $conn->query("CREATE TABLE IF NOT EXISTS `purch_deleted_tb` (
            `deleted_id`  INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `lmr_no`      VARCHAR(50)  NOT NULL,
            `request_ids` TEXT         NOT NULL,
            `data_json`   LONGTEXT     NOT NULL,
            `reason`      VARCHAR(500) NOT NULL,
            `deleted_by`  INT          NOT NULL,
            `deleted_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`deleted_id`),
            KEY `idx_lmr_no` (`lmr_no`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    $conn->begin_transaction();
    $st = $conn->prepare('SELECT * FROM purch_request_tb WHERE TRIM(lmr_no) = ? ORDER BY request_id FOR UPDATE');
    $st->bind_param('s', $lmrNo);
    $st->execute();
    $all  = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $rows = $one ? array_values(array_filter($all, static fn($r) => (int) $r['request_id'] === $one)) : $all;
    if (!$rows) throw new RangeException('This LMR was not found. It may have been deleted already.');
    $ids  = array_map(static fn($r) => (int) $r['request_id'], $rows);
    $left = array_values(array_diff(array_map(static fn($r) => (int) $r['request_id'], $all), $ids));      // matitirang item
    $in   = implode(',', $ids);                                                                            // mga int lang

    // Kopya
    $get  = static fn(string $sql) => $conn->query($sql)->fetch_all(MYSQLI_ASSOC);
    $lmrIds = implode(',', array_unique(array_filter(array_map(static fn($r) => (int) ($r['lmr_id'] ?? 0), $rows)))) ?: '0';
    $copy = [
        'purch_lmr_tb'              => $get("SELECT * FROM purch_lmr_tb WHERE lmr_id IN ($lmrIds)"),
        'purch_request_tb'          => $rows,
        'purch_request_history_tb'  => $get("SELECT * FROM purch_request_history_tb WHERE request_id IN ($in)"),
        'purch_request_attachments' => $get("SELECT * FROM purch_request_attachments WHERE request_id IN ($in)"),
        'po_attachment'             => $get("SELECT * FROM po_attachment WHERE request_id IN ($in)"),
    ];
    $json = json_encode(purch_utf8($copy), JSON_UNESCAPED_UNICODE);
    if ($json === false) throw new RuntimeException('snapshot: ' . json_last_error_msg());
    $st = $conn->prepare('INSERT INTO purch_deleted_tb (lmr_no, request_ids, data_json, reason, deleted_by) VALUES (?, ?, ?, ?, ?)');
    $st->bind_param('ssssi', $lmrNo, $in, $json, $reason, $me);
    $st->execute();

    if ($left) {
        // Isang item lang: ang attachments ng LMR ay sa natitirang item na
        $keep = $left[0];
        $conn->query("UPDATE purch_request_attachments SET request_id = $keep WHERE request_id IN ($in)");
        $conn->query("UPDATE po_attachment SET request_id = $keep WHERE request_id IN ($in)");
        $note = 'Deleted the item "' . $rows[0]['item'] . '". Reason: ' . $reason;
        $st = $conn->prepare("INSERT INTO purch_request_history_tb (request_id, changed_by, comment, changes_json) VALUES (?, ?, ?, '{}')");
        $st->bind_param('iis', $keep, $me, $note);
        $st->execute();
    } else {
        $conn->query("DELETE FROM purch_request_attachments WHERE request_id IN ($in)");
        $conn->query("DELETE FROM po_attachment WHERE request_id IN ($in)");
    }
    $conn->query("DELETE FROM purch_request_history_tb WHERE request_id IN ($in)");
    $conn->query("DELETE FROM purch_request_tb WHERE request_id IN ($in)");
    if (!$left) $conn->query("DELETE FROM purch_lmr_tb WHERE lmr_id IN ($lmrIds)");
    $conn->commit();
} catch (RangeException $e) {
    $conn->rollback();
    $fail(404, $e->getMessage());
} catch (Throwable $e) {
    $conn->rollback();
    if (function_exists('log_system')) log_system('error', 'sql_error', 'Delete LMR failed: ' . $e->getMessage(), ['lmr_no' => $lmrNo], 'purchasing');
    $fail(500, 'The LMR could not be deleted. Nothing was changed; please try again.');
}
mysqli_report($reportMode);

$n = count($ids);
if (function_exists('log_activity')) {
    log_activity('delete', 'purchasing', 'deleted ' . ($left ? '1 item of ' : '') . 'Purchasing LMR ' . $lmrLabel . ' (' . $n . ' item' . ($n === 1 ? '' : 's') . ')',
        ['request_ids' => $ids, 'items' => array_column($rows, 'item'), 'reason' => $reason], 'warning');
}
$reply(200, ['success' => true, 'ids' => $ids, 'message' => $lmrLabel . ($left ? ': item deleted.' : ' was deleted (' . $n . ' item' . ($n === 1 ? '' : 's') . ').')]);
