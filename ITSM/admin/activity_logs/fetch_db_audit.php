<?php
/*
 * ============================================================================
 *  FETCH DB AUDIT  (AJAX) - "Database" tab ng Logs page
 * ============================================================================
 *  ANO ITO : Mga ginawa sa MySQL mismo (galing sa MariaDB audit log):
 *            INSERT / UPDATE / DELETE, pagbago ng table (CREATE / ALTER ...),
 *            sign-in sa MySQL at maling password. Kasama kung aling MySQL
 *            account at aling ITSM user (tatak na /*ITSM u=.. n=..* /).
 *            Kinokopya ng root cron (scripts/db_audit_import.php) ang log file
 *            papunta sa database na itsm_audit bawat minuto; dito binabasa.
 *            Staging -> itsm_audit.log_staging, production -> log_production.
 *
 *  GAMIT   : index.php?ajax=fetch_db_audit   (kapareho ng permission ng Logs)
 *            Tinatawag ng assets/js/logs_db.js.
 *
 *  DATA    : GET kind      -> changes (insert/update/delete; default) | all |
 *                             insert | update | delete | schema | trigger | connect | failed | other
 *                mysql     -> MySQL account
 *                itsm      -> ITSM user_id, o "none" (walang tatak)
 *                table     -> pangalan ng table
 *                own=1     -> isama ang sulat sa activity_logs (default: nakatago;
 *                             nasa User Logs na ang mga iyon)
 *                date_from, date_to -> YYYY-MM-DD
 *                q         -> hanap (query, table, user)
 *                page, per -> paging (per: 25 | 50 | 100)
 *                mode      -> (wala) table | cli: mas luma (before_id) | poll: bago (after_id)
 *                opts=1    -> isama ang pagpipilian sa dropdowns
 *            Constant ITSM_AUDIT_DB (sa config) -> ibang database (pang-test).
 *
 *  OUTPUT  : JSON { ok, setup, rows: [...], total, more, page, per, latest, opts? }
 *            Hindi pa naka-setup: { ok:true, setup:false, message, command }
 *            Ang password / hash sa query ay tinatakpan (••••).
 * ============================================================================
 */

header('Content-Type: application/json; charset=utf-8');

// Sa ?ajax= ay wala pang $conn (index.php naglo-load lang nito para sa pages)
if (!isset($conn)) {
    include __DIR__ . '/../../includes/db.php';
}

require_once __DIR__ . '/../../shared/helpers/permissions.php';
$permDb = isset($conn) ? $conn : itsm_log_db();
if (!perm_allowed($permDb, 'logs.view', (($_SESSION['user_type'] ?? '') === 'admin'))) {
    http_response_code(403);
    $msg = perm_is_enforced($permDb, 'logs.view') ? perm_denied_message('logs.view') : 'Only admins can view the logs.';
    echo json_encode(['ok' => false, 'message' => $msg]);
    return;
}
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

// App account (hindi ang MySQL account ng user): ito lang ang may SELECT sa audit table
$adb = (class_exists('ItsmDb', false) && ($conn ?? null) instanceof ItsmDb) ? $conn->itsm_app() : ($conn ?? null);
if (!$adb) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Database connection failed.']);
    return;
}
$adb->set_charset('utf8mb4');

/* ---------- Aling table: staging o production ---------- */
$appDbName = (string) ($adb->query('SELECT DATABASE()')->fetch_row()[0] ?? '');
$env       = $appDbName === 'inventory_db' ? 'production' : 'staging';     // inventory_db_staging (at mga kopya) = staging
$auditDb   = defined('ITSM_AUDIT_DB') ? (string) ITSM_AUDIT_DB : 'itsm_audit';
$auditTbl  = 'log_' . $env;
$st = $adb->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?');
$st->bind_param('ss', $auditDb, $auditTbl);
$st->execute();
if (!$st->get_result()->fetch_row()) {
    echo json_encode([
        'ok' => true, 'setup' => false, 'env' => $env,
        'message' => 'Database logs are not set up yet on this server (or ITSM cannot read them yet).',
        'command' => 'sudo bash scripts/db_audit_setup.sh setup',
    ]);
    return;
}
$T = '`' . str_replace('`', '', $auditDb) . '`.`' . $auditTbl . '`';

/* ---------- Mga filter ---------- */
$get = static fn(string $k): string => is_string($_GET[$k] ?? null) ? trim($_GET[$k]) : '';
$where = []; $types = ''; $params = [];
$add = static function (string $sql, string $t = '', ...$v) use (&$where, &$types, &$params): void {
    $where[] = $sql; $types .= $t; array_push($params, ...$v);
};

$kinds = ['insert', 'update', 'delete', 'schema', 'trigger', 'connect', 'failed', 'other'];
$kind  = $get('kind') ?: 'changes';
if ($kind === 'changes')            $add("kind IN ('insert','update','delete')");
elseif (in_array($kind, $kinds, true)) $add('kind = ?', 's', $kind);

if ($get('mysql') !== '')            $add('mysql_user = ?', 's', $get('mysql'));
if ($get('itsm') === 'none')         $add('itsm_uid IS NULL');
elseif (ctype_digit($get('itsm')))   $add('itsm_uid = ?', 'i', (int) $get('itsm'));
if ($get('table') !== '')            $add('table_name = ?', 's', $get('table'));
// Sulat ng ITSM sa sarili niyang log (bawat page view): nakatago maliban kung own=1 o pinili ang table
elseif ($get('own') !== '1')         $add("table_name <> 'activity_logs'");
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $get('date_from'))) $add('ts >= ?', 's', $get('date_from') . ' 00:00:00');
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $get('date_to')))   $add('ts <= ?', 's', $get('date_to') . ' 23:59:59');
if (($q = $get('q')) !== '') {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $add('(query LIKE ? OR table_name LIKE ? OR itsm_name LIKE ? OR mysql_user LIKE ? OR client LIKE ?)', 'sssss', $like, $like, $like, $like, $like);
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$run = static function (string $sql, string $t, array $p) use ($adb) {
    $s = $adb->prepare($sql);
    if ($t !== '') $s->bind_param($t, ...$p);
    $s->execute();
    return $s->get_result();
};

/* ---------- Password / hash: huwag ipakita ---------- */
$redact = static function (string $s): string {
    $s = preg_replace('/\$2[abxy]\$\d\d\$[.\/A-Za-z0-9]{53}/', '••••', $s);
    $s = preg_replace('/\b[0-9a-f]{64}\b/i', '••••', $s);
    $s = preg_replace("/(IDENTIFIED\s+(?:VIA\s+\w+\s+)?(?:BY|USING)\s+(?:PASSWORD\s*)?\(?\s*)'(?:[^'\\\\]|\\\\.)*'/i", "$1'••••'", $s);
    $s = preg_replace("/((?:OLD_)?PASSWORD\s*\(\s*)'(?:[^'\\\\]|\\\\.)*'/i", "$1'••••'", $s);
    return preg_replace("/(\bSET\s+PASSWORD\b[^=]*=\s*)'(?:[^'\\\\]|\\\\.)*'/i", "$1'••••'", $s);
};

/* ---------- Isang row para sa JS ---------- */
$fmt = static fn(array $r): array => [
    'id' => (int) $r['id'], 'ts' => $r['ts'], 'mysql_user' => $r['mysql_user'], 'client' => $r['client'],
    'conn_id' => (int) $r['conn_id'], 'event' => $r['event'], 'db' => $r['db_name'], 'kind' => $r['kind'],
    'table' => $r['table_name'], 'itsm_uid' => $r['itsm_uid'] !== null ? (int) $r['itsm_uid'] : null,
    'itsm_name' => $r['itsm_name'], 'itsm_by' => $r['itsm_by'] !== null ? (int) $r['itsm_by'] : null,
    'portal' => $r['itsm_portal'], 'req' => $r['itsm_req'], 'query' => $redact((string) $r['query']),
    'retcode' => (int) $r['retcode'],
];
$COLS = 'id, ts, mysql_user, client, conn_id, event, db_name, kind, table_name, itsm_uid, itsm_name, itsm_by, itsm_portal, itsm_req, query, retcode';

/*
 * ---------- CLI VIEW: mode=cli (mas luma, before_id) / mode=poll (bago, after_id) ----------
 *  OUTPUT : cli  -> { rows: [...bago -> luma], more, max_id }
 *           poll -> { rows: [...luma -> bago], max_id }
 */
$mode = $get('mode');
if ($mode === 'cli' || $mode === 'poll') {
    $limit = min(500, max(1, (int) ($get('limit') ?: 300)));
    if ($mode === 'poll') { $add('id > ?', 'i', max(0, (int) $get('after_id'))); $ord = 'ASC'; }
    else { if (ctype_digit($get('before_id'))) $add('id < ?', 'i', (int) $get('before_id')); $ord = 'DESC'; }
    $whereSql = 'WHERE ' . implode(' AND ', $where);
    $res  = $run("SELECT $COLS FROM $T $whereSql ORDER BY id $ord LIMIT ?", $types . 'i', array_merge($params, [$limit + 1]));
    $rows = [];
    while ($r = $res->fetch_assoc()) $rows[] = $fmt($r);
    $more = count($rows) > $limit;
    $out  = ['ok' => true, 'setup' => true, 'env' => $env, 'rows' => array_slice($rows, 0, $limit), 'more' => $more,
             'max_id' => (int) $adb->query("SELECT COALESCE(MAX(id), 0) FROM $T")->fetch_row()[0],
             'latest' => $adb->query("SELECT MAX(ts) FROM $T")->fetch_row()[0]];
} else {
    $out = null;
}

/* ---------- Rows (Table view) ---------- */
if ($out === null) {
    $per  = in_array((int) $get('per'), [25, 50, 100], true) ? (int) $get('per') : 50;
    $page = max(1, (int) $get('page'));
    $res  = $run("SELECT $COLS FROM $T $whereSql ORDER BY ts DESC, id DESC LIMIT ?, ?", $types . 'ii', array_merge($params, [($page - 1) * $per, $per]));
    $rows = [];
    while ($r = $res->fetch_assoc()) $rows[] = $fmt($r);
    // Bilang: hanggang 10,000 lang (mabilis kahit malaki ang table)
    $CAP   = 10000;
    $total = (int) $run("SELECT COUNT(*) FROM (SELECT 1 FROM $T $whereSql LIMIT " . ($CAP + 1) . ') x', $types, $params)->fetch_row()[0];
    $out = [
        'ok' => true, 'setup' => true, 'env' => $env, 'rows' => $rows, 'page' => $page, 'per' => $per,
        'total' => min($total, $CAP), 'more' => $total > $CAP,
        'latest' => $adb->query("SELECT MAX(ts) FROM $T")->fetch_row()[0],
    ];
}

/* ---------- Pagpipilian sa dropdowns ---------- */
if ($get('opts') === '1') {
    $o = ['mysql' => [], 'itsm' => [], 'table' => []];
    $r = $adb->query("SELECT DISTINCT mysql_user FROM $T ORDER BY mysql_user LIMIT 300");
    while ($x = $r->fetch_row()) $o['mysql'][] = $x[0];
    $r = $adb->query("SELECT itsm_uid, MAX(itsm_name) FROM $T WHERE itsm_uid IS NOT NULL GROUP BY itsm_uid ORDER BY 2 LIMIT 500");
    while ($x = $r->fetch_row()) $o['itsm'][] = ['id' => (int) $x[0], 'name' => $x[1] !== '' ? $x[1] : ('User #' . $x[0])];
    $r = $adb->query("SELECT DISTINCT table_name FROM $T WHERE table_name <> '' ORDER BY table_name LIMIT 300");
    while ($x = $r->fetch_row()) $o['table'][] = $x[0];
    $out['opts'] = $o;
}

echo json_encode($out, JSON_INVALID_UTF8_SUBSTITUTE);
