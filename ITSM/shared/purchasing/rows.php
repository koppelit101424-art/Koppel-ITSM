<?php
/*
 * ============================================================================
 *  PURCHASING LMR - BAGONG ROWS (AJAX, basa lang)
 * ============================================================================
 *  ANO ITO : Ibinabalik ang bagong <tr> ng mga LMR ng ilang item (isang row
 *            bawat LMR, kasama ang LAHAT ng item nito), para mapalitan ang
 *            row sa table pagka-save (Details, Bulk Update, Create) nang
 *            walang reload. Parehong patakaran ng page kung sino ang makakakita
 *            (purch_fetch_rows), kaya walang row na hindi dapat makita.
 *
 *  GAMIT   : GET ticket/includes/purch_rows.php?ids=12,13
 *            (dumadaan sa placeholder ng user/ o admin/)
 *
 *  DATA    : purch_request_tb (shared/purchasing/purch_table.php)
 *
 *  OUTPUT  : JSON { success, rows: { "KOP-SVC-2611-00012": "<tr>…</tr>", ... },
 *                   missing: [item ids na hindi na makita / nabura] }
 * ============================================================================
 */
if (!defined('ITSM_PORTAL') || !isset($conn)) {
    http_response_code(403);
    exit('Forbidden.');
}
require_once __DIR__ . '/purch_table.php';

header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Your session has expired. Please log in again.']);
    exit;
}

$ids = array_slice(array_values(array_filter(array_map('intval', explode(',', (string) ($_GET['ids'] ?? ''))))), 0, 1000);

// ?since=<unix>: mga nabago / nabura mula noon (habol ng live_tables.js pagkaputol ng koneksyon)
$now   = time();
$since = (int) ($_GET['since'] ?? 0);
if ($since > 0 && $since > $now - 86400) {
    $st = $conn->prepare('SELECT request_id FROM purch_request_tb WHERE date_updated >= FROM_UNIXTIME(?) LIMIT 800');
    $st->bind_param('i', $since);
    $st->execute();
    $ids = array_merge($ids, array_map('intval', array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), 'request_id')));
    $st->close();
    $r = $conn->query("SHOW TABLES LIKE 'purch_deleted_tb'");
    if ($r && $r->num_rows) {
        $st = $conn->prepare('SELECT request_ids FROM purch_deleted_tb WHERE deleted_at >= FROM_UNIXTIME(?)');
        $st->bind_param('i', $since);
        $st->execute();
        foreach ($st->get_result()->fetch_all() as $d) $ids = array_merge($ids, array_map('intval', explode(',', $d[0])));
        $st->close();
    }
    $ids = array_values(array_unique($ids));
}
if (!$ids) {
    echo json_encode(['success' => true, 'rows' => (object) [], 'missing' => [], 'now' => $now]);
    exit;
}

$viewer = purch_viewer($conn);

// Mga LMR ng mga binagong item -> ibalik ang BUONG LMR row (isang row bawat LMR)
$lmrNos = [];
$st = $conn->prepare('SELECT DISTINCT TRIM(lmr_no) FROM purch_request_tb WHERE request_id IN (' . implode(',', $ids) . ')');   // mga int lang
$st->execute();
foreach ($st->get_result()->fetch_all() as $r) $lmrNos[] = $r[0];
$st->close();

$rows = [];
$seen = [];
if ($lmrNos) {
    foreach (purch_group_rows(purch_fetch_rows($conn, $viewer, [], $lmrNos)) as $lmr => $items) {
        $rows[(string) $lmr] = purch_lmr_row_html($items, $viewer);
        foreach ($items as $it) $seen[] = (int) $it['request_id'];
    }
}

echo json_encode([
    'success' => true,
    'rows'    => (object) $rows,                                 // LMR No. => <tr>
    'missing' => array_values(array_diff($ids, $seen)),          // hindi na makita (hal. nabura)
    'now'     => $now,
], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
