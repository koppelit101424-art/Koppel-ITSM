<?php
/*
 * ============================================================================
 *  PURCHASING LMR SETTINGS - MGA USER NG ISANG DEPARTMENT (shared: user + admin)
 * ============================================================================
 *  ANO ITO : AJAX endpoint ng "Users" pop-up sa LMR Settings:
 *              GET  -> mga user sa ilalim ng isang department / company /
 *                      branch (click sa "N users")
 *              POST -> ilipat ang mga napiling user sa ibang department
 *                      ("Move to another department")
 *            Tingnan: Purchasing o admin.  Ilipat: ADMIN LANG (ang department
 *            ang nagbibigay ng access, hal. "Purchasing", kaya hindi puwedeng
 *            ang Purchasing staff mismo ang maglipat).
 *
 *  GAMIT   : Tinatawag ng assets/js/purch_lmr_settings.js, sa pamamagitan ng:
 *              user/ticket/includes/lmr_dept_users.php
 *              admin/ticket/includes/lmr_dept_users.php
 *            GET  ?kind=department&key=service
 *            POST (JSON) { user_ids: [12, 34], department: "Sales" }
 *              + "dry_run": true -> walang inililipat; ibinabalik ang epekto
 *                sa LMR prefix ng mga user (para sa confirmation)
 *
 *  DATA    : user_tb (department, company, area, fullname, ...)
 *
 *  OUTPUT  : JSON
 *              GET  { success, kind, name, can_move, users: [...], departments: [...] }
 *              POST { success, message, moved, department }
 * ============================================================================
 */

// Bawal buksan nang direkta: dapat dumaan sa placeholder ng user/ o admin/
if (!defined('ITSM_PORTAL') || !isset($conn)) {
    http_response_code(403);
    exit('Forbidden.');
}

require_once __DIR__ . '/purch_table.php';     // purch_viewer(), purch_utf8()
require_once __DIR__ . '/lmr_prefix.php';      // purch_prefix_kinds(), purch_prefix_key()

header('Content-Type: application/json; charset=utf-8');

$reply = static function (int $code, array $data) {
    http_response_code($code);
    echo json_encode(purch_utf8($data), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

$viewer  = purch_viewer($conn);
$isAdmin = strcasecmp(trim((string) ($_SESSION['user_type'] ?? '')), 'admin') === 0;
if (!$viewer['user_id'] || !$viewer['can_settings']) {   // Purchasing (dati) / Manage settings (Permissions)
    $reply(403, ['success' => false, 'message' => 'Only Purchasing can view this list.']);
}

// Pang-tugma sa SQL: kapareho ng purch_prefix_key() (trim, iisang space, lowercase)
$keySql = static fn(string $col) => "LOWER(TRIM(REGEXP_REPLACE($col, '[[:space:]]+', ' ')))";

/* Lahat ng department (iisang pangalan bawat key: ang may pinakamaraming user) */
$departments = static function () use ($conn): array {
    $out = [];
    $res = $conn->query("SELECT TRIM(department) AS name, COUNT(*) AS c FROM user_tb
                         WHERE department IS NOT NULL AND TRIM(department) != ''
                         GROUP BY TRIM(department) ORDER BY c DESC");
    while ($res && $row = $res->fetch_assoc()) {
        $k = purch_prefix_key($row['name']);
        $out[$k] = $out[$k] ?? $row['name'];
    }
    // Kasama ang may abbreviation sa Settings kahit wala nang user (hal. nailipat
    // lahat), para hindi mawala ang tamang spelling kapag ibinalik
    $res = $conn->query("SELECT name_key, name FROM purch_lmr_prefix_tb WHERE kind = 'department'");
    while ($res && $row = $res->fetch_assoc()) {
        $out[$row['name_key']] = $out[$row['name_key']] ?? $row['name'];
    }
    natcasesort($out);
    return $out;                                       // key => pangalan
};

// ============================================================================
//  GET -> listahan ng user
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $kind = (string) ($_GET['kind'] ?? 'department');
    $key  = purch_prefix_key((string) ($_GET['key'] ?? ''));
    if (!in_array($kind, purch_prefix_kinds(), true) || $key === '') {
        $reply(400, ['success' => false, 'message' => 'Invalid request.']);
    }

    $st = $conn->prepare("SELECT user_id, emp_id, fullname, position, TRIM(department) AS department,
                                 TRIM(company) AS company, TRIM(area) AS area, user_type, is_active
                          FROM user_tb
                          WHERE {$keySql($kind)} = ?
                          ORDER BY is_active DESC, fullname ASC");
    $st->bind_param('s', $key);
    $st->execute();
    $users = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $u) {
        $users[] = [
            'id'         => (int) $u['user_id'],
            'emp_id'     => (string) $u['emp_id'],
            'name'       => trim((string) $u['fullname']),
            'position'   => trim((string) $u['position']),
            'department' => (string) $u['department'],
            'company'    => (string) $u['company'],
            'area'       => (string) $u['area'],
            'admin'      => strcasecmp(trim((string) $u['user_type']), 'admin') === 0,
            'active'     => (int) $u['is_active'] === 1,
        ];
    }
    $st->close();

    $depts = $departments();
    $name  = $kind === 'department' ? ($depts[$key] ?? ($users[0]['department'] ?? $key))
           : ($users[0][$kind === 'company' ? 'company' : 'area'] ?? $key);

    $reply(200, [
        'success'     => true,
        'kind'        => $kind,
        'name'        => $name,
        'can_move'    => $isAdmin,
        'users'       => $users,
        'departments' => array_values($depts),
    ]);
}

// ============================================================================
//  POST -> ilipat sa ibang department (admin lang)
// ============================================================================
if (!$isAdmin) {
    $reply(403, ['success' => false, 'message' => 'Only admins can move users to another department.']);
}

$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) {
    $reply(400, ['success' => false, 'message' => 'Invalid request.']);
}

$ids = array_values(array_unique(array_filter(array_map('intval', (array) ($in['user_ids'] ?? [])), static fn($i) => $i > 0)));
if (!$ids || count($ids) > 500) {
    $reply(422, ['success' => false, 'message' => 'Select at least one user (max 500).']);
}

$target = trim(preg_replace('/\s+/', ' ', (string) ($in['department'] ?? '')));
if ($target === '' || mb_strlen($target) > 100) {
    $reply(422, ['success' => false, 'message' => 'Enter a department name (max 100 characters).']);
}
// Kapag may kaparehong department na (iba lang ang laki ng titik / space), iyon ang gamitin
$depts  = $departments();
$isNew  = !isset($depts[purch_prefix_key($target)]);
$target = $depts[purch_prefix_key($target)] ?? $target;

// Mga user + dating department (para sa log)
$marks = implode(',', array_fill(0, count($ids), '?'));
$st = $conn->prepare("SELECT user_id, fullname, TRIM(department) AS department FROM user_tb WHERE user_id IN ($marks)");
$st->bind_param(str_repeat('i', count($ids)), ...$ids);
$st->execute();
$found = $st->get_result()->fetch_all(MYSQLI_ASSOC);
$st->close();
if (count($found) !== count($ids)) {
    $reply(404, ['success' => false, 'message' => 'Some of the selected users no longer exist. Please reload the list.']);
}

$moveIds = [];
$from    = [];
foreach ($found as $u) {
    if ((string) $u['department'] === $target) {
        continue;                                      // nandoon na
    }
    $moveIds[] = (int) $u['user_id'];
    $from[(string) $u['department']][] = trim((string) $u['fullname']) . '(' . (int) $u['user_id'] . ')';
}
if (!$moveIds) {
    $reply(200, ['success' => true, 'message' => 'The selected users are already in ' . $target . '.', 'moved' => 0, 'department' => $target]);
}

// DRY RUN (para sa confirmation pop-up): luma vs bagong LMR prefix ng mga user
if (!empty($in['dry_run'])) {
    $cfg   = purch_prefix_config($conn);
    $pairs = [];
    foreach (purch_prefix_user_groups($conn, $moveIds) as $g) {
        $pairs[] = [purch_lmr_prefix($conn, $g['company'], $g['department'], $g['area'], $cfg),
                    purch_lmr_prefix($conn, $g['company'], $target, $g['area'], $cfg), $g['users']];
    }
    $reply(200, ['success' => true, 'dry_run' => true, 'department' => $target, 'is_new' => $isNew,
                 'count' => count($moveIds), 'impact' => purch_prefix_impact($conn, $pairs)]);
}

$marks = implode(',', array_fill(0, count($moveIds), '?'));
$st = $conn->prepare("UPDATE user_tb SET department = ? WHERE user_id IN ($marks)");
$params = array_merge([$target], $moveIds);
$st->bind_param('s' . str_repeat('i', count($moveIds)), ...$params);
if (!$st->execute()) {
    if (function_exists('log_system')) {
        log_system('error', 'lmr_move_department', 'Moving users failed: ' . $st->error, [], 'purchasing');
    }
    $reply(500, ['success' => false, 'message' => 'Could not move the users. Please try again.']);
}
$moved = $st->affected_rows;
$st->close();

if (function_exists('log_activity')) {
    log_activity('update', 'organization', 'moved ' . count($moveIds) . ' user(s) to the ' . $target . ' department (Purchasing LMR Settings)', [
        'to'          => $target,
        'new_department' => $isNew,
        'from'        => $from,
    ]);
}

$reply(200, [
    'success'    => true,
    'message'    => count($moveIds) . ' user' . (count($moveIds) === 1 ? '' : 's') . ' moved to ' . $target . '.',
    'moved'      => $moved,
    'department' => $target,
]);
