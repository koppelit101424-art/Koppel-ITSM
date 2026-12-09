<?php
/*
 * ============================================================================
 *  PURCHASING LMR - ACTIVITY REPORT NG LAHAT NG LMR (shared: user + admin)
 * ============================================================================
 *  ANO ITO : Iisang report ng lahat ng LMR na nakikita ng user:
 *              type=status -> isang row bawat pagbabago ng status
 *              type=all    -> isang row bawat activity (lahat ng pagbabago + comment)
 *              type=matrix -> isang row bawat item, petsa ng bawat status
 *                             (kapareho ng Export activity ng isang LMR)
 *  GAMIT   : POST ticket/export_purch_log.php  type, status, from, to, ids, csv=1
 *  DATA    : purch_fetch_rows() (saklaw ng user), purch_request_history_tb
 *  OUTPUT  : JSON { success, head, rows (200 pinakabago), total }  o CSV kapag csv=1
 * ============================================================================
 */

// Bawal buksan nang direkta: dapat dumaan sa placeholder ng user/ o admin/
if (!defined('ITSM_PORTAL') || !isset($conn)) {
    http_response_code(403);
    exit('Forbidden.');
}
require_once __DIR__ . '/../config/purchasing.php';
require_once __DIR__ . '/purch_table.php';

$fail = static function (int $code, string $m) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => $m]);
    exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $fail(405, 'Invalid request.');
$viewer = purch_viewer($conn);
if (!$viewer['user_id'])                                                     $fail(401, 'Your session has expired. Please log in again.');
if (!$viewer['can_export'] || !($viewer['is_purchasing'] || $viewer['enforced'])) $fail(403, purch_need_msg('purch.export'));

$type = in_array($_POST['type'] ?? '', ['status', 'all', 'matrix'], true) ? $_POST['type'] : 'status';
$want = $type === 'status' && in_array($_POST['status'] ?? '', purch_statuses(), true) ? $_POST['status'] : '';
$date = static function (string $k) use ($fail): string {
    $v = trim((string) ($_POST[$k] ?? ''));
    if ($v === '') return '';
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v) $fail(422, 'Invalid date.');
    return $v;
};
$from = $date('from');
$to   = $date('to');
if ($from !== '' && $to !== '' && $from > $to) $fail(422, '"From" must not be later than "To".');
$only = isset($_POST['ids']) ? array_flip(array_map('intval', explode(',', (string) $_POST['ids']))) : null;

$items = [];
foreach (purch_utf8(purch_fetch_rows($conn, $viewer)) as $r) {
    if ($only !== null && !isset($only[(int) $r['request_id']])) continue;
    $items[(int) $r['request_id']] = purch_item_data($r, $viewer);
}
// Petsa lang ang date_created ng LMR (walang oras): huwag ipakita ang 00:00
$when = static fn($v) => ($t = strtotime((string) $v)) ? date(substr((string) $v, 11, 8) === '' || substr((string) $v, 11, 8) === '00:00:00' ? 'm-d-Y' : 'm-d-Y H:i', $t) : '';
$key  = static fn($v, int $n) => sprintf('%012d%09d', (int) strtotime((string) $v), $n);
$in   = static fn($v) => ($d = substr((string) $v, 0, 10)) && ($from === '' || $d >= $from) && ($to === '' || $d <= $to);

/* ---------- HISTORY (pinakaluma muna) ---------- */
$hist = [];
foreach (array_chunk(array_keys($items), 1000) as $ids) {                      // mga int lang
    $res = $conn->query('SELECT h.history_id, h.request_id, h.comment, h.changes_json, h.date_created, u.fullname
                           FROM purch_request_history_tb h LEFT JOIN user_tb u ON u.user_id = h.changed_by
                          WHERE h.request_id IN (' . implode(',', $ids) . ') ORDER BY h.date_created, h.history_id');
    if (!$res) $fail(500, 'The report could not be loaded.');
    foreach (purch_utf8($res->fetch_all(MYSQLI_ASSOC)) as $h) {
        $c = json_decode((string) $h['changes_json'], true);
        $h['changes'] = is_array($c) ? array_filter($c, 'is_array') : [];
        $hist[(int) $h['request_id']][] = $h;
    }
}

$FIELD = ['lmr_no' => 'LMR No.', 'status' => 'Status', 'purchaser' => 'Assigned Purchaser', 'category' => 'Category', 'priority' => 'Urgency',
          'po_no' => 'PO Number', 'order_status' => 'Order Status', 'goods_received' => 'Goods Received'];
$val = static function (string $k, $v): string {
    $v = is_scalar($v) ? trim((string) $v) : '';
    return in_array($k, ['status', 'priority', 'order_status', 'goods_received'], true) && $v !== '' ? purch_label($v) : $v;
};
$base = static fn(array $d) => [$d['lmr_label'] ?? $d['lmr_no'], $d['id'],          // hindi pa approved: CMPNY-DEPT-YYMM-XXXXX (hindi REQ-…) $d['company'], $d['requestor'], $d['department'], $d['item'], $d['category'], $d['description'],
                                $d['quantity'], $d['uom'], $d['priority_label'], $d['needed'], $d['remarks'], $d['purchaser'], $d['po']];
$baseHead = ['LMR No.', 'Request ID', 'Company', 'Requested By', 'Department', 'Item', 'Category', 'Description',
             'Qty', 'UoM', 'Urgency', 'Date Needed', 'Remarks', 'Assigned To', 'PO No.'];
$rows = [];                                                                    // [sort, row]

if ($type === 'matrix') {
    $sts  = purch_statuses();
    $ords = array_values(array_diff(purch_order_statuses(), ['n/a']));
    $head = array_merge($baseHead, ['Date Created', 'Current Status', 'Order Status'], array_map('purch_label', $sts),
                        array_map(static fn($o) => $o === 'closed' ? 'Closed (order)' : purch_label($o), $ords),
                        ['Creation to Final PO (working days)', 'Creation to Closed (working days)']);
    foreach ($items as $id => $d) {
        if (!$in($d['created_raw'])) continue;                                 // petsa ng pagkagawa
        $at = ['pending' => [$d['created_raw']]];
        $ord = [];
        foreach ($hist[$id] ?? [] as $h) {
            if (isset($h['changes']['status']['new']))       $at[strtolower(trim((string) $h['changes']['status']['new']))][] = $h['date_created'];
            if (isset($h['changes']['order_status']['new'])) $ord[strtolower(trim((string) $h['changes']['order_status']['new']))][] = $h['date_created'];
        }
        $dates  = static fn($l) => implode("\n", array_map($when, $l ?? []));
        $final  = $at['final po approved'][0] ?? null;
        $closed = array_merge($at['closed'] ?? [], $ord['closed'] ?? []);
        sort($closed);
        $row = array_merge($base($d), [$when($d['created_raw']), $d['status_label'], $d['order_label']]);
        foreach ($sts as $s)  $row[] = $dates($at[$s] ?? []);
        foreach ($ords as $o) $row[] = $dates($ord[$o] ?? []);
        $row[] = $final ? purch_working_days($d['created_raw'], $final) : '';
        $row[] = $closed ? purch_working_days($d['created_raw'], $closed[0]) : '';
        $rows[] = [$key($d['created_raw'], $id), $row];
    }
} else {
    $head = array_merge(['Date', 'Changed By', 'Change', 'From', 'To', 'Comment'], $baseHead, ['Current Status', 'Order Status', 'Date Created']);
    foreach ($items as $id => $d) {
        $add = static function ($at, int $n, $by, $what, $old, $new, $note) use (&$rows, $d, $base, $when, $key) {
            $rows[] = [$key($at, $n),
                       array_merge([$when($at), $by, $what, $old, $new, $note], $base($d), [$d['status_label'], $d['order_label'], $when($d['created_raw'])])];
        };
        if ($in($d['created_raw']) && ($want === '' || $want === 'pending')) $add($d['created_raw'], 0, $d['prepared'], 'Created', '', 'Pending', '');
        foreach ($hist[$id] ?? [] as $h) {
            if (!$in($h['date_created'])) continue;
            $by = trim((string) $h['fullname']) ?: 'Unknown user';
            $note = trim((string) $h['comment']);
            $n = 0;
            foreach ($h['changes'] as $k => $c) {
                if ($type === 'status' && $k !== 'status') continue;
                if ($want !== '' && strtolower(trim((string) ($c['new'] ?? ''))) !== $want) continue;
                $add($h['date_created'], (int) $h['history_id'], $by, $FIELD[$k] ?? ucwords(str_replace('_', ' ', (string) $k)), $val((string) $k, $c['old'] ?? ''), $val((string) $k, $c['new'] ?? ''), $n++ ? '' : $note);
            }
            if ($type === 'all' && !$n && $note !== '') $add($h['date_created'], (int) $h['history_id'], $by, 'Comment', '', '', $note);
        }
    }
}
usort($rows, static fn($a, $b) => strcmp($b[0], $a[0]));                       // pinakabago muna
$rows = array_column($rows, 1);

if (empty($_POST['csv'])) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => true, 'head' => $head, 'rows' => array_slice($rows, 0, 200), 'total' => count($rows)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
if (function_exists('log_activity')) log_activity('export', 'purchasing', 'exported the Purchasing activity report (' . $type . ', ' . count($rows) . ' rows)');
while (ob_get_level() > 0) ob_end_clean();
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="Purchasing_' . ['status' => 'Status_Changes', 'all' => 'Activity_Log', 'matrix' => 'Dates_per_Status'][$type] . '_' . date('Y-m-d') . '.csv"');
$f = fopen('php://output', 'w');
fwrite($f, "\xEF\xBB\xBF");
fputcsv($f, $head);
// Text na mukhang formula: may ' sa unahan para hindi patakbuhin ng Excel
foreach ($rows as $r) fputcsv($f, array_map(static fn($v) => is_string($v) && preg_match('/^[=+@\t\r]|^-(?!\d)/', $v) ? "'" . $v : $v, $r));
fclose($f);
exit;
