<?php
/*
 * ============================================================================
 *  FETCH LOGS  (AJAX)
 * ============================================================================
 *  ANO ITO : Nagbibigay ng rows para sa table ng Logs page. Sa server
 *            ginagawa ang search, filter, sort at paging dahil pwedeng
 *            umabot ng daan-daang libong row ang logs.
 *
 *  GAMIT   : index.php?ajax=fetch_logs   (admin lang; tinatawag ng
 *            assets/js/logs.js sa pamamagitan ng DataTables "serverSide")
 *
 *  DATA    : table na activity_logs, gamit ang itsm_log_db() (connection ng
 *            logger). Mga pwedeng ipasa sa URL:
 *              draw, start, length, search[value], order[0][column|dir]
 *                                      -> galing sa DataTables
 *              type      -> user | system        (walang laman = lahat)
 *              level     -> info | success | warning | error
 *              action    -> hal. login, delete, sql_error
 *              module    -> hal. auth, inventory, php
 *              user      -> user_id, o "none" (walang naka-login)
 *              date_from, date_to -> YYYY-MM-DD
 *
 *              mode      -> (wala)  table: paging ng DataTables
 *                           poll    realtime: mga log na log_id > after_id
 *                           cli     console: pinakabago pababa, log_id < before_id
 *              after_id, before_id, limit (para sa poll / cli)
 *
 *  OUTPUT  : JSON { draw, recordsTotal, recordsFiltered, data: [...],
 *                   counts: { all, user, system }, max_id }
 *            poll: { data: [...luma -> bago], max_id }
 *            cli : { data: [...bago -> luma], has_more }
 *            Ang "counts" ay bilang bawat uri (para sa All / User / System
 *            na buttons), ayon sa kasalukuyang filter at search.
 * ============================================================================
 */

header('Content-Type: application/json; charset=utf-8');

// Dati: admin lang. Kapag naka-ON ang System sa Permissions: "View logs"
require_once __DIR__ . '/../../shared/helpers/permissions.php';
$permDb = isset($conn) ? $conn : itsm_log_db();
if (!perm_allowed($permDb, 'logs.view', (($_SESSION['user_type'] ?? '') === 'admin'))) {
    http_response_code(403);
    $msg = perm_is_enforced($permDb, 'logs.view') ? perm_denied_message('logs.view') : 'Only admins can view the logs.';
    echo json_encode(['error' => $msg, 'message' => $msg]);
    return;
}

// Connection ng logger ang gamit (utf8mb4), hindi ang $conn ng page (latin1),
// para tama ang basa sa mga letra gaya ng "ñ" at "—".
$conn = itsm_log_db();
if (!$conn) {
    http_response_code(500);
    echo json_encode(['error' => 'Database connection failed.']);
    return;
}
itsm_log_create_table($conn);   // siguradong may table kahit wala pang log

$table = '`' . ITSM_LOG_TABLE . '`';

/* ---------- MGA FILTER ---------- */
$get = static fn(string $key): string => is_string($_GET[$key] ?? null) ? trim($_GET[$key]) : '';

$where  = [];      // mga kondisyon (maliban sa "type")
$types  = '';
$params = [];

foreach (['level', 'action', 'module'] as $column) {
    if ($get($column) !== '') {
        $where[]  = "$column = ?";
        $types   .= 's';
        $params[] = $get($column);
    }
}

if ($get('user') === 'none') {
    $where[] = 'user_id IS NULL';
} elseif (ctype_digit($get('user'))) {
    $where[]  = 'user_id = ?';
    $types   .= 'i';
    $params[] = (int) $get('user');
}

if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $get('date_from'))) {
    $where[]  = 'last_seen_at >= ?';
    $types   .= 's';
    $params[] = $get('date_from') . ' 00:00:00';
}
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $get('date_to'))) {
    $where[]  = 'last_seen_at <= ?';
    $types   .= 's';
    $params[] = $get('date_to') . ' 23:59:59';
}

$search = is_string($_GET['search']['value'] ?? null) ? trim($_GET['search']['value']) : '';
if ($search !== '') {
    $searchIn = ['description', 'user_name', 'action', 'module', 'ip_address', 'url', 'details'];
    $where[]  = '(' . implode(' OR ', array_map(static fn($c) => "$c LIKE ?", $searchIn)) . ')';
    $like     = '%' . addcslashes($search, '%_\\') . '%';
    foreach ($searchIn as $_) {
        $types   .= 's';
        $params[] = $like;
    }
}

/* Pang-query: prepare + bind + execute, ibinabalik ang result */
$run = static function (string $sql, string $types, array $params) use ($conn) {
    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    return $stmt->get_result();
};

$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

/* Isang row para sa JS */
$fmt = static function (array $row): array {
    return [
        'log_id'      => (int) $row['log_id'],
        'date'        => date('M d, Y', strtotime($row['last_seen_at'])),
        'time'        => date('h:i:s A', strtotime($row['last_seen_at'])),
        'timestamp'   => date('Y-m-d H:i:s', strtotime($row['last_seen_at'])),   // para sa CLI view
        'first_seen'  => date('M d, Y h:i:s A', strtotime($row['created_at'])),
        'log_type'    => $row['log_type'],
        'level'       => $row['level'],
        'action'      => $row['action'],
        'module'      => $row['module'],
        'description' => $row['description'],
        'details'     => $row['details'],
        'user_id'     => $row['user_id'] !== null ? (int) $row['user_id'] : null,
        'user_name'   => $row['user_name'],
        'user_type'   => $row['user_type'],
        'portal'      => $row['portal'],
        'ip_address'  => $row['ip_address'],
        'user_agent'  => $row['user_agent'],
        'method'      => $row['method'],
        'url'         => $row['url'],
        'occurrences' => (int) $row['occurrences'],
    ];
};

/*
 * ---------- REALTIME: LONG POLLING (mode=wait) ----------
 *  ANO ITO : Hindi tinatanong bawat ilang segundo. Ang request ay NAGHIHINTAY
 *            (hanggang ~25s) at sumasagot AGAD kapag may bagong log. Binabantayan
 *            ang maliit na signal file ng logger (itsm_log_signal()), hindi ang
 *            database; DB check lang kapag gumalaw ang signal (at bawat 5s bilang
 *            reserba). Isang tab lang bawat browser ang gumagawa nito
 *            (assets/js/logs_live.js), at ibinabahagi sa ibang tab.
 *  DATA    : after_id (huling nakita)
 *  OUTPUT  : { data: [...bagong log, luma -> bago; WALANG filter], max_id }
 *            Walang bago pagkatapos ng 25s: { data: [], max_id }
 */
$mode = $get('mode');
if ($mode === 'wait') {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // huwag harangan ang ibang request ng user
    $GLOBALS['ITSM_LOG']['long_wait'] = true;                              // hindi "slow request"
    ignore_user_abort(false);
    $after  = max(0, (int) ($_GET['after_id'] ?? 0));
    $maxId  = static fn() => (int) $conn->query("SELECT COALESCE(MAX(log_id), 0) FROM $table")->fetch_row()[0];
    $sig    = itsm_log_signal_file();
    $read   = static function () use ($sig) { clearstatcache(true, $sig); return @file_get_contents($sig) ?: ''; };
    $last   = $read();
    $end    = microtime(true) + 25;
    $nextDb = 0;
    $max    = $maxId();
    while ($max <= $after && microtime(true) < $end) {
        usleep(250000);
        $now = $read();
        if ($now !== $last || microtime(true) >= $nextDb) {        // gumalaw ang signal, o reserbang check
            $last   = $now;
            $nextDb = microtime(true) + 5;
            $max    = $maxId();
        }
        if (connection_aborted()) exit;
    }
    $rows = [];
    if ($max > $after) {
        $st = $conn->prepare("SELECT * FROM $table WHERE log_id > ? ORDER BY log_id ASC LIMIT 100");
        $st->bind_param('i', $after);
        $st->execute();
        $res = $st->get_result();
        while ($row = $res->fetch_assoc()) $rows[] = $fmt($row);
    }
    echo json_encode(['data' => $rows, 'max_id' => $max], JSON_INVALID_UTF8_SUBSTITUTE);
    return;
}

/* ---------- REALTIME (poll) at CLI (history) ---------- */
if ($mode === 'poll' || $mode === 'cli') {
    $type = $get('type');
    if ($type === 'user' || $type === 'system') {
        $where[]  = 'log_type = ?';
        $types   .= 's';
        $params[] = $type;
    }
    $limit = min(500, max(1, (int) ($_GET['limit'] ?? 300)));
    if ($mode === 'poll') {
        $where[]  = 'log_id > ?';
        $types   .= 'i';
        $params[] = max(0, (int) ($_GET['after_id'] ?? 0));
        $order    = 'ASC';
    } else {
        if (ctype_digit($get('before_id'))) {
            $where[]  = 'log_id < ?';
            $types   .= 'i';
            $params[] = (int) $get('before_id');
        }
        $order = 'DESC';
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $result = $run("SELECT * FROM $table $whereSql ORDER BY log_id $order LIMIT ?", $types . 'i', array_merge($params, [$limit + 1]));
    $rows = [];
    while ($row = $result->fetch_assoc()) $rows[] = $fmt($row);
    $more = count($rows) > $limit;
    $rows = array_slice($rows, 0, $limit);
    echo json_encode([
        'data'     => $rows,
        'has_more' => $more,
        'max_id'   => (int) $conn->query("SELECT COALESCE(MAX(log_id), 0) FROM $table")->fetch_row()[0],
    ], JSON_INVALID_UTF8_SUBSTITUTE);
    return;
}

/* ---------- BILANG BAWAT URI (All / User / System) ---------- */
$counts = ['all' => 0, 'user' => 0, 'system' => 0];
$result = $run("SELECT log_type, COUNT(*) AS total FROM $table $whereSql GROUP BY log_type", $types, $params);
while ($row = $result->fetch_assoc()) {
    if (isset($counts[$row['log_type']])) {
        $counts[$row['log_type']] = (int) $row['total'];
    }
    $counts['all'] += (int) $row['total'];
}

/* ---------- ROWS ---------- */
$type = $get('type');
if ($type === 'user' || $type === 'system') {
    $where[]  = 'log_type = ?';
    $types   .= 's';
    $params[] = $type;
    $whereSql = 'WHERE ' . implode(' AND ', $where);
    $filtered = $counts[$type];
} else {
    $filtered = $counts['all'];
}

// Ayos ng column sa table (assets/js/logs.js) => column sa database
$sortable = ['last_seen_at', 'level', 'description'];
$sortBy   = $sortable[(int) ($_GET['order'][0]['column'] ?? 0)] ?? 'last_seen_at';
$sortDir  = strtolower((string) ($_GET['order'][0]['dir'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';

$start  = max(0, (int) ($_GET['start'] ?? 0));
$length = min(500, max(1, (int) ($_GET['length'] ?? 25)));

$result = $run(
    "SELECT * FROM $table $whereSql ORDER BY $sortBy $sortDir, log_id $sortDir LIMIT ?, ?",
    $types . 'ii',
    array_merge($params, [$start, $length])
);

$data = [];
while ($row = $result->fetch_assoc()) {
    $data[] = $fmt($row);
}

$total = (int) $conn->query("SELECT COUNT(*) FROM $table")->fetch_row()[0];

echo json_encode([
    'draw'            => (int) ($_GET['draw'] ?? 0),
    'recordsTotal'    => $total,
    'recordsFiltered' => $filtered,
    'data'            => $data,
    'counts'          => $counts,
    'max_id'          => (int) $conn->query("SELECT COALESCE(MAX(log_id), 0) FROM $table")->fetch_row()[0],
], JSON_INVALID_UTF8_SUBSTITUTE);
