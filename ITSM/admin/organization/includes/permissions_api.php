<?php
/*
 * ============================================================================
 *  PERMISSIONS - AJAX (admin lang)
 * ============================================================================
 *  ANO ITO : Lahat ng data ng Permissions page:
 *              perm_subjects  GET  type=department|position  -> listahan + bilang
 *                             GET  type=user&q=juan          -> hanap ng user
 *              perm_rules     GET  scope, key                -> naka-set + minana
 *              perm_save      POST scope, key, rules (JSON {key: 1|0})
 *                                  -> pinapalitan LAHAT ng rule ng subject
 *              perm_presets   GET                            -> built-in + naka-save
 *              perm_preset_save   POST name, description, perms (JSON [keys])
 *              perm_preset_delete POST id
 *              perm_check     GET  user_id                   -> resulta + dahilan
 *              perm_impact    GET  module   -> ilang user ang puwede / hindi (bago i-ON)
 *              perm_enforce   POST module, on (1|0) -> switch ng pagpapatupad
 *              perm_impact_portal  GET  portal -> bawat module: may pinapayagan ba
 *              perm_enforce_portal POST portal, on -> ON / OFF lahat ng module ng portal
 *              perm_subject_add    POST scope (department|position), name
 *                                  -> magdagdag (kahit wala pang user)
 *              perm_subject_remove POST scope, key
 *                                  -> alisin ang idinagdag (0 user lang) + mga setting nito
 *              perm_order_save     POST order (JSON [pangalan, ...] taas pababa)
 *                                  -> hierarchy ng positions (drag & drop)
 *              perm_user_roles     POST user_id, roles (JSON [pangalan, ...])
 *                                  -> dagdag na roles ng user (bukod sa position niya)
 *              perm_preview        GET  roles (JSON), department, user_id
 *                                  -> resulta ng role combo (para sa "View as")
 *              perm_subject_users  GET  scope, key -> mga user na may ganitong position / department
 *              perm_subject_rename POST scope, key, name -> palitan ang pangalan (pati sa account ng users)
 *              perm_subject_delete POST scope, key[, confirm=1] -> burahin; walang confirm = listahan ng apektado
 *              perm_group_save     POST op=create|rename|delete|add|remove|move, ... -> groups ng positions
 *              @default (scope=default, key=@default): Allow lang; para sa lahat ng user
 *              perm_view_as        POST mode=roles (roles JSON, department) | mode=user (user_id)
 *                                  -> simulan ang "View as" (exit: shared/permissions/view_as_exit.php)
 *
 *  GAMIT   : Nakarehistro sa $ajax_endpoints ng admin/index.php.
 *            Tinatawag ng assets/js/permissions.js.
 *
 *  DATA    : perm_rule_tb, perm_preset_tb, perm_subject_tb, user_tb,
 *            perm_order_tb, perm_user_role_tb, system_settings (perm_viewas_*),
 *            master_file_deptlist (opisyal na listahan ng department)
 *            shared/helpers/permissions.php, shared/config/permissions.php
 *
 *  OUTPUT  : JSON { success, message?, ... }
 * ============================================================================
 */
if (!isset($conn)) {
    include __DIR__ . '/../../../includes/db.php';
}
require_once __DIR__ . '/../../../shared/helpers/permissions.php';
mysqli_report(MYSQLI_REPORT_OFF);

$json = static function (int $code, array $data) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

// Dati: admin lang. Kapag naka-ON ang System: "Manage permissions" (laging puwede ang admin)
if (!perm_allowed($conn, 'perms.manage', (($_SESSION['user_type'] ?? '') === 'admin'))) {
    $json(403, ['success' => false, 'message' => perm_is_enforced($conn, 'perms.manage') ? perm_denied_message('perms.manage') : 'Only admins can manage permissions.']);
}
if (!perm_schema($conn)) {
    $json(500, ['success' => false, 'message' => 'The permission tables could not be created. Please check the database rights.']);
}

$action = (string) ($_GET['ajax'] ?? '');
$SCOPES = ['department', 'position', 'user', 'default'];
$me     = (int) ($_SESSION['user_id'] ?? 0);

/* Bilang ng rule bawat subject ng isang scope: [scope_key(lower) => [allow, deny]] */
$ruleCounts = static function (string $scope) use ($conn): array {
    $st = $conn->prepare('SELECT TRIM(scope_key) k, SUM(effect = 1) a, SUM(effect = 0) d FROM perm_rule_tb WHERE scope = ? GROUP BY TRIM(scope_key)');
    $st->bind_param('s', $scope);
    $st->execute();
    $out = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $out[strtolower($r['k'])] = [(int) $r['a'], (int) $r['d'], $r['k']];
    }
    $st->close();
    return $out;
};

/* Totoong pangalan ng subject (o null kapag wala / blangko) */
$subjectInfo = static function (string $scope, string $key) use ($conn): ?array {
    if ($scope === 'default') {                                       // @default: lahat ng user
        $n = (int) $conn->query('SELECT COUNT(*) FROM user_tb WHERE is_active = 1')->fetch_row()[0];
        return ['key' => '@default', 'name' => '@default', 'users' => $n, 'is_default' => true];
    }
    if ($scope === 'user') {
        $id = (int) $key;
        $st = $conn->prepare('SELECT user_id, fullname, TRIM(position) p, TRIM(department) d, company, is_active, user_type FROM user_tb WHERE user_id = ?');
        $st->bind_param('i', $id);
        $st->execute();
        $u = $st->get_result()->fetch_assoc();
        $st->close();
        return $u ? ['key' => (string) $u['user_id'], 'name' => trim((string) $u['fullname']), 'position' => $u['p'],
                     'department' => $u['d'], 'company' => $u['company'], 'active' => (int) $u['is_active'] === 1, 'users' => 1,
                     'user_type' => strtolower(trim((string) $u['user_type']))] : null;
    }
    $key = trim($key);
    if (perm_is_blank_group($key)) return null;
    $col = $scope === 'position' ? 'position' : 'department';
    $st = $conn->prepare("SELECT TRIM($col) n, COUNT(*) c FROM user_tb WHERE TRIM($col) = ? GROUP BY TRIM($col)");
    $st->bind_param('s', $key);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    if ($r) return ['key' => $r['n'], 'name' => $r['n'], 'users' => (int) $r['c']];
    // Dagdag na role lang ng ilang user (wala nang may ganitong position sa account)
    if ($scope === 'position') {
        $st = $conn->prepare('SELECT TRIM(role_name) n FROM perm_user_role_tb WHERE TRIM(role_name) = ? LIMIT 1');
        $st->bind_param('s', $key);
        $st->execute();
        $r = $st->get_result()->fetch_assoc();
        $st->close();
        $st2 = $conn->prepare('SELECT 1 FROM perm_subject_tb WHERE scope = ? AND TRIM(name) = ? LIMIT 1');
        $st2->bind_param('ss', $scope, $key);
        $st2->execute();
        $isAdded = (bool) $st2->get_result()->fetch_row();
        $st2->close();
        if ($r && !$isAdded) return ['key' => $r['n'], 'name' => $r['n'], 'users' => 0];
    }
    // Idinagdag sa page na ito (wala pang user)
    $st = $conn->prepare('SELECT TRIM(name) n FROM perm_subject_tb WHERE scope = ? AND TRIM(name) = ? LIMIT 1');
    $st->bind_param('ss', $scope, $key);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    if ($r) return ['key' => $r['n'], 'name' => $r['n'], 'users' => 0, 'added' => true];
    // Opisyal na department (master_file_deptlist) na wala pang user
    if ($scope === 'department') {
        $st = $conn->prepare('SELECT TRIM(dept_name) n FROM master_file_deptlist WHERE TRIM(dept_name) = ? LIMIT 1');
        $st->bind_param('s', $key);
        $st->execute();
        $r = $st->get_result()->fetch_assoc();
        $st->close();
        if ($r) return ['key' => $r['n'], 'name' => $r['n'], 'users' => 0];
    }
    // Wala nang user pero may naiwang rule: puwede pa ring buksan para linisin
    $st = $conn->prepare('SELECT TRIM(scope_key) n FROM perm_rule_tb WHERE scope = ? AND TRIM(scope_key) = ? LIMIT 1');
    $st->bind_param('ss', $scope, $key);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    return $r ? ['key' => $r['n'], 'name' => $r['n'], 'users' => 0] : null;
};

/* Ilang user ang may position bilang DAGDAG na role: [lower(name) => [bilang, pangalan]] */
$extraCounts = static function () use ($conn): array {
    $out = [];
    $res = $conn->query('SELECT TRIM(role_name) n, COUNT(*) c FROM perm_user_role_tb GROUP BY TRIM(role_name)');
    while ($res && $r = $res->fetch_assoc()) $out[strtolower($r['n'])] = [(int) $r['c'], $r['n']];
    return $out;
};

/* Pangalan ng mga position na kilala (para sa dagdag na role / View as): [lower => pangalan] */
$validRoles = static function (array $names) use ($subjectInfo): array {
    $out = [];
    foreach ($names as $n) {
        if (!is_string($n) || perm_is_blank_group($n) || mb_strlen($n) > 150) continue;
        $i = $subjectInfo('position', $n);
        if ($i) $out[strtolower($i['key'])] = $i['key'];
    }
    return $out;
};

/* Mga rule ng isang subject: [perm_key => 1|0] */
$subjectRules = static function (string $scope, string $key) use ($conn): array {
    $st = $conn->prepare('SELECT perm_key, effect FROM perm_rule_tb WHERE scope = ? AND TRIM(scope_key) = TRIM(?)');
    $st->bind_param('ss', $scope, $key);
    $st->execute();
    $out = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) $out[$r['perm_key']] = (int) $r['effect'];
    $st->close();
    return $out;
};

// ============================================================================
//  LISTAHAN NG SUBJECT
// ============================================================================
if ($action === 'perm_subjects') {
    $type = (string) ($_GET['type'] ?? '');
    if ($type === 'user') {
        $q    = trim((string) ($_GET['q'] ?? ''));
        $only = !empty($_GET['with_rules']);
        $like = '%' . $q . '%';
        $sql  = "SELECT u.user_id, u.fullname, TRIM(u.position) p, TRIM(u.department) d, u.is_active, u.user_type,
                        (SELECT COUNT(*) FROM perm_rule_tb r WHERE r.scope = 'user' AND r.scope_key = CAST(u.user_id AS CHAR)) n
                 FROM user_tb u
                 WHERE (u.fullname LIKE ? OR u.position LIKE ? OR u.department LIKE ? OR u.emp_id LIKE ?)"
              . ($only ? " AND EXISTS (SELECT 1 FROM perm_rule_tb r2 WHERE r2.scope = 'user' AND r2.scope_key = CAST(u.user_id AS CHAR))" : '')
              . ' ORDER BY n DESC, u.is_active DESC, u.fullname LIMIT 40';
        $st = $conn->prepare($sql);
        $st->bind_param('ssss', $like, $like, $like, $like);
        $st->execute();
        $list = [];
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $u) {
            $list[] = ['key' => (string) $u['user_id'], 'name' => trim((string) $u['fullname']),
                       'sub' => trim($u['p'] . ' · ' . $u['d'], ' ·'), 'active' => (int) $u['is_active'] === 1, 'rules' => (int) $u['n'],
                       'user_type' => strtolower(trim((string) $u['user_type']))];
        }
        $st->close();
        $total = (int) $conn->query("SELECT COUNT(DISTINCT scope_key) FROM perm_rule_tb WHERE scope = 'user'")->fetch_row()[0];
        $json(200, ['success' => true, 'items' => $list, 'with_rules' => $total]);
    }
    if (!in_array($type, ['department', 'position'], true)) $json(400, ['success' => false, 'message' => 'Invalid request.']);

    $counts = $ruleCounts($type);
    $res = $conn->query("SELECT TRIM($type) n, COUNT(*) c, SUM(is_active = 1) a FROM user_tb GROUP BY TRIM($type) ORDER BY n");
    $list = [];
    $seen = [];
    while ($res && $r = $res->fetch_assoc()) {
        if (perm_is_blank_group((string) $r['n'])) continue;
        $lk = strtolower($r['n']);
        $seen[$lk] = true;
        [$a, $d] = $counts[$lk] ?? [0, 0];
        $list[] = ['key' => $r['n'], 'name' => $r['n'], 'users' => (int) $r['c'], 'active' => (int) $r['a'], 'allow' => $a, 'deny' => $d];
    }
    // Idinagdag sa page (perm_subject_tb), at opisyal na department na wala pang user
    $extra = [];
    $st = $conn->prepare('SELECT TRIM(name) n FROM perm_subject_tb WHERE scope = ?');
    $st->bind_param('s', $type);
    $st->execute();
    foreach ($st->get_result()->fetch_all() as [$n]) $extra[strtolower($n)] = [$n, true];
    $st->close();
    if ($type === 'department') {
        $res = $conn->query('SELECT TRIM(dept_name) FROM master_file_deptlist WHERE TRIM(dept_name) <> \'\'');
        while ($res && [$n] = $res->fetch_row()) {
            if (!isset($extra[strtolower($n)])) $extra[strtolower($n)] = [$n, false];
        }
    }
    foreach ($counts as $lk => [$a, $d, $name]) {                     // may rule pero wala nang user
        if (!isset($extra[$lk])) $extra[$lk] = [$name, false];
    }
    $xc = $type === 'position' ? $extraCounts() : [];
    foreach ($xc as $lk => [$c, $name]) {                              // dagdag na role lang
        if (!isset($extra[$lk])) $extra[$lk] = [$name, false];
    }
    $addedSet = [];
    foreach ($extra as $lk => [$name, $added]) {
        if ($added) $addedSet[$lk] = true;
        if (isset($seen[$lk]) || perm_is_blank_group($name)) continue;
        [$a, $d] = $counts[$lk] ?? [0, 0];
        $list[] = ['key' => $name, 'name' => $name, 'users' => 0, 'active' => 0, 'allow' => $a, 'deny' => $d, 'added' => $added];
    }
    $rank = $type === 'position' ? perm_rank_map($conn, 'position', true) : [];
    $gMap = [];                                                       // name_key => group_id
    $groups = $type === 'position' ? perm_groups($conn) : [];
    foreach ($groups as $g) foreach ($g['members'] as $mk) $gMap[$mk] = $g['id'];
    foreach ($list as &$it) {
        $lk = strtolower($it['name']);
        $it['added'] = isset($addedSet[$lk]);
        if ($type === 'position') {
            $it['extra'] = $xc[$lk][0] ?? 0;                           // may dagdag na role na ganito
            $it['rank']  = $rank[$lk] ?? null;
            $it['group'] = $gMap[$lk] ?? 0;
        }
    }
    unset($it);
    // Positions: ayon sa hierarchy (walang rank = sa ibaba, A-Z). Departments: A-Z
    usort($list, static fn($x, $y) => ((($x['rank'] ?? PHP_INT_MAX) <=> ($y['rank'] ?? PHP_INT_MAX)) ?: strcasecmp($x['name'], $y['name'])));
    $dc = $conn->query("SELECT SUM(effect = 1) FROM perm_rule_tb WHERE scope = 'default'")->fetch_row()[0];
    $json(200, ['success' => true, 'items' => $list, 'ranked' => count($rank),
                'groups' => array_map(static fn($g) => ['id' => $g['id'], 'name' => $g['name']], $groups),
                'default' => ['allow' => (int) $dc]]);
}

// ============================================================================
//  RULES NG ISANG SUBJECT (+ ang minana, para sa User)
// ============================================================================
if ($action === 'perm_rules') {
    $scope = (string) ($_GET['scope'] ?? '');
    $key   = (string) ($_GET['key'] ?? '');
    if (!in_array($scope, $SCOPES, true)) $json(400, ['success' => false, 'message' => 'Invalid request.']);
    $info = $subjectInfo($scope, $key);
    if (!$info) $json(404, ['success' => false, 'message' => 'This ' . $scope . ' was not found.']);

    $inherited = (object) [];
    if ($scope === 'user') {
        // Ang makukuha ng user kung WALANG sariling setting: position, saka department
        // Lahat ng role (position + dagdag) ayon sa hierarchy, saka department
        $pos   = perm_is_blank_group((string) $info['position'])   ? '' : $info['position'];
        $dept  = perm_is_blank_group((string) $info['department']) ? '' : $info['department'];
        $roles = perm_user_roles($conn, (int) $info['key'], $pos);
        $depts = perm_user_depts($conn, (int) $info['key'], $dept);
        $chain = perm_chain($conn, 0, '', $roles, $depts);
        $inh = [];
        foreach (array_keys(perm_keys()) as $k) {
            $d = perm_decide($k, $chain);
            if ($d['source'] !== 'none') $inh[$k] = ['allow' => $d['allow'], 'from' => $d['from']];
        }
        $inherited = (object) $inh;
        $info['roles'] = $roles;
        $info['departments'] = $depts;
        $info['position_used']   = $pos !== '';
        $info['department_used'] = $dept !== '';
    }
    if ($scope === 'position') {
        $lk = strtolower($info['key']);
        $info['rank']  = perm_rank_map($conn)[$lk] ?? null;
        $info['extra'] = $extraCounts()[$lk][0] ?? 0;
    }
    $json(200, ['success' => true, 'subject' => $info, 'rules' => (object) $subjectRules($scope, $info['key']), 'inherited' => $inherited]);
}

// ============================================================================
//  SAVE (pinapalitan ang lahat ng rule ng subject)
// ============================================================================
if ($action === 'perm_save') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') $json(405, ['success' => false, 'message' => 'Invalid request.']);
    $scope = (string) ($_POST['scope'] ?? '');
    if (!in_array($scope, $SCOPES, true)) $json(400, ['success' => false, 'message' => 'Invalid request.']);
    $info = $subjectInfo($scope, (string) ($_POST['key'] ?? ''));
    if (!$info) $json(404, ['success' => false, 'message' => 'This ' . $scope . ' was not found.']);
    $rules = json_decode((string) ($_POST['rules'] ?? ''), true);
    if (!is_array($rules)) $json(422, ['success' => false, 'message' => 'Invalid permissions data.']);

    $valid = perm_keys();
    $clean = [];
    foreach ($rules as $k => $v) {
        if (!isset($valid[$k])) continue;                              // hindi kilalang key
        $v = (int) $v;
        if ($v !== 0 && $v !== 1) continue;
        if (($scope === 'department' || $scope === 'default') && $v === 0) continue;   // department / @default: Allow lang
        $clean[$k] = $v;
    }

    $key = $info['key'];
    $conn->begin_transaction();
    try {
        $st = $conn->prepare('DELETE FROM perm_rule_tb WHERE scope = ? AND TRIM(scope_key) = TRIM(?)');
        if (!$st || !$st->bind_param('ss', $scope, $key) || !$st->execute()) throw new RuntimeException($conn->error);
        $st->close();
        if ($clean) {
            $st = $conn->prepare('INSERT INTO perm_rule_tb (scope, scope_key, perm_key, effect, updated_by) VALUES (?, ?, ?, ?, ?)');
            if (!$st) throw new RuntimeException($conn->error);
            foreach ($clean as $k => $v) {
                $st->bind_param('sssii', $scope, $key, $k, $v, $me);
                if (!$st->execute()) throw new RuntimeException($st->error);
            }
            $st->close();
        }
        if (!$conn->commit()) throw new RuntimeException($conn->error);
    } catch (Throwable $e) {
        $conn->rollback();
        if (function_exists('log_system')) log_system('error', 'perm_save', 'Saving permissions failed: ' . $e->getMessage(), ['scope' => $scope], 'permissions');
        $json(500, ['success' => false, 'message' => 'Could not save. Nothing was changed. Please try again.']);
    }

    $allow = count(array_filter($clean, static fn($v) => $v === 1));
    $deny  = count($clean) - $allow;
    $label = $scope === 'default' ? '@default' : ucfirst($scope) . ' "' . $info['name'] . '"';
    if (function_exists('log_activity')) {
        log_activity('edit', 'permissions', 'updated permissions of ' . $label . ': ' . $allow . ' allowed, ' . $deny . ' denied',
                     ['scope' => $scope, 'key' => $key, 'allowed' => $allow, 'denied' => $deny]);
    }
    $json(200, ['success' => true, 'message' => 'Permissions of ' . $label . ' saved.', 'allow' => $allow, 'deny' => $deny]);
}

// ============================================================================
//  PRESETS
// ============================================================================
if ($action === 'perm_presets') {
    $list = [];
    foreach (perm_builtin_presets() as $id => [$name, $desc, $perms]) {
        $list[] = ['id' => 'b:' . $id, 'name' => $name, 'description' => $desc, 'perms' => array_values($perms), 'builtin' => true];
    }
    $valid = perm_keys();
    $res = $conn->query('SELECT p.preset_id, p.name, p.description, p.perms, u.fullname FROM perm_preset_tb p
                         LEFT JOIN user_tb u ON u.user_id = p.created_by ORDER BY p.name');
    while ($res && $r = $res->fetch_assoc()) {
        $perms = array_values(array_filter((array) json_decode((string) $r['perms'], true), static fn($k) => is_string($k) && isset($valid[$k])));
        $list[] = ['id' => 'c:' . $r['preset_id'], 'name' => $r['name'], 'description' => $r['description'],
                   'perms' => $perms, 'builtin' => false, 'by' => trim((string) ($r['fullname'] ?? ''))];
    }
    $json(200, ['success' => true, 'items' => $list]);
}

if ($action === 'perm_preset_save') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') $json(405, ['success' => false, 'message' => 'Invalid request.']);
    $name = trim((string) ($_POST['name'] ?? ''));
    $desc = trim((string) ($_POST['description'] ?? ''));
    $perms = json_decode((string) ($_POST['perms'] ?? ''), true);
    if ($name === '' || mb_strlen($name) > 80) $json(422, ['success' => false, 'message' => 'Enter a preset name (up to 80 characters).', 'errors' => ['name' => 'Enter a preset name (up to 80 characters).']]);
    if (mb_strlen($desc) > 255) $desc = mb_substr($desc, 0, 255);
    $valid = perm_keys();
    $perms = array_values(array_unique(array_filter((array) $perms, static fn($k) => is_string($k) && isset($valid[$k]))));
    if (!$perms) $json(422, ['success' => false, 'message' => 'The preset has no allowed actions. Tick at least one first.']);
    foreach (perm_builtin_presets() as [$bName]) {
        if (strcasecmp($bName, $name) === 0) $json(422, ['success' => false, 'message' => 'A built-in preset already uses that name.', 'errors' => ['name' => 'A built-in preset already uses that name.']]);
    }
    $j  = json_encode($perms);
    $st = $conn->prepare('INSERT INTO perm_preset_tb (name, description, perms, created_by) VALUES (?, ?, ?, ?)
                          ON DUPLICATE KEY UPDATE description = VALUES(description), perms = VALUES(perms)');
    $ok = $st && $st->bind_param('sssi', $name, $desc, $j, $me) && $st->execute();
    if (!$ok) $json(500, ['success' => false, 'message' => 'Could not save the preset. Please try again.']);
    $updated = $st->affected_rows === 2;                               // ON DUPLICATE KEY: 2 = napalitan
    $st->close();
    if (function_exists('log_activity')) log_activity($updated ? 'edit' : 'add', 'permissions', ($updated ? 'updated' : 'saved') . ' the permission preset "' . $name . '" (' . count($perms) . ' actions)');
    $json(200, ['success' => true, 'message' => 'Preset "' . $name . '" ' . ($updated ? 'updated.' : 'saved.')]);
}

if ($action === 'perm_preset_delete') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') $json(405, ['success' => false, 'message' => 'Invalid request.']);
    $id = (int) preg_replace('/^c:/', '', (string) ($_POST['id'] ?? ''));
    $st = $conn->prepare('SELECT name FROM perm_preset_tb WHERE preset_id = ?');
    $st->bind_param('i', $id);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$r) $json(404, ['success' => false, 'message' => 'This preset no longer exists.']);
    $st = $conn->prepare('DELETE FROM perm_preset_tb WHERE preset_id = ?');
    $st->bind_param('i', $id);
    $st->execute();
    $st->close();
    if (function_exists('log_activity')) log_activity('delete', 'permissions', 'deleted the permission preset "' . $r['name'] . '"');
    $json(200, ['success' => true, 'message' => 'Preset "' . $r['name'] . '" deleted.']);
}

// ============================================================================
//  ENFORCE SWITCH BAWAT MODULE
// ============================================================================
if ($action === 'perm_impact') {
    $mod = (string) ($_GET['module'] ?? '');
    $imp = perm_impact($conn, $mod);
    if (!$imp) $json(404, ['success' => false, 'message' => 'Unknown module.']);
    $json(200, ['success' => true] + $imp);
}
if ($action === 'perm_enforce') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') $json(405, ['success' => false, 'message' => 'Invalid request.']);
    $mod = (string) ($_POST['module'] ?? '');
    $on  = ($_POST['on'] ?? '') === '1';
    if (!perm_impact($conn, $mod)) $json(404, ['success' => false, 'message' => 'Unknown module.']);
    $list = perm_enforced_real($conn, true);                            // hindi ang preview ng "View as"
    $list = $on ? array_merge($list, [$mod]) : array_diff($list, [$mod]);
    if (!perm_set_enforced($conn, $list)) $json(500, ['success' => false, 'message' => 'Could not change the switch. Please try again.']);
    $label = $mod;
    foreach (perm_catalog() as $portal) if (isset($portal['modules'][$mod])) $label = $portal['label'] . ' › ' . $portal['modules'][$mod]['label'];
    if (function_exists('log_activity')) {
        log_activity('edit', 'permissions', ($on ? 'turned ON' : 'turned OFF') . ' permission enforcement for ' . $label, ['module' => $mod], $on ? 'warning' : 'info');
    }
    $json(200, ['success' => true, 'enforced' => perm_enforced_real($conn), 'message' => $label . ($on ? ' now follows the permission settings.' : ' works like before (not enforced).')]);
}

// ============================================================================
//  ENFORCE ALL bawat portal (lahat ng module ng User o Admin portal)
//    perm_impact_portal GET  portal          -> bawat module: may pinapayagan ba, at ikaw
//    perm_enforce_portal POST portal, on     -> ON / OFF ang lahat ng module ng portal
// ============================================================================
if ($action === 'perm_impact_portal' || $action === 'perm_enforce_portal') {
    $pid = (string) ($_REQUEST['portal'] ?? '');
    $cat = perm_catalog();
    if (!isset($cat[$pid])) $json(404, ['success' => false, 'message' => 'Unknown portal.']);
    $mods = array_keys($cat[$pid]['modules']);
    if ($action === 'perm_impact_portal') {
        $out = [];
        foreach ($mods as $mid) {
            $imp = perm_impact($conn, $mid);
            $anyone = false; $mineView = true; $users = $imp['users'] ?? 0;
            foreach ($cat[$pid]['modules'][$mid]['actions'] as $k => [$label, $type]) {
                if (($imp['keys'][$k]['allowed'] ?? 0) > 0) $anyone = true;
                if ($type === 'view' && array_key_exists($k, $imp['mine'] ?? []) && !$imp['mine'][$k]) $mineView = false;
            }
            $out[] = ['module' => $mid, 'label' => $cat[$pid]['modules'][$mid]['label'], 'anyone' => $anyone, 'my_view' => $mineView, 'users' => $users];
        }
        $json(200, ['success' => true, 'portal' => $pid, 'label' => $cat[$pid]['label'], 'modules' => $out]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') $json(405, ['success' => false, 'message' => 'Invalid request.']);
    $on   = ($_POST['on'] ?? '') === '1';
    $list = perm_enforced_real($conn, true);
    $list = $on ? array_merge($list, $mods) : array_diff($list, $mods);
    if (!perm_set_enforced($conn, $list)) $json(500, ['success' => false, 'message' => 'Could not change the switches. Please try again.']);
    if (function_exists('log_activity')) {
        log_activity('edit', 'permissions', ($on ? 'turned ON' : 'turned OFF') . ' permission enforcement for ALL modules of the ' . $cat[$pid]['label']
            . ' (' . implode(', ', array_map(static fn($m) => $cat[$pid]['modules'][$m]['label'], $mods)) . ')', ['portal' => $pid], $on ? 'warning' : 'info');
    }
    $json(200, ['success' => true, 'enforced' => perm_enforced_real($conn),
                'message' => $cat[$pid]['label'] . ($on ? ': every module now follows the permission settings.' : ': every module works like before (not enforced).')]);
}

// ============================================================================
//  MAGDAGDAG / MAG-ALIS NG DEPARTMENT O POSITION
// ============================================================================
if ($action === 'perm_subject_add') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') $json(405, ['success' => false, 'message' => 'Invalid request.']);
    $scope = (string) ($_POST['scope'] ?? '');
    if (!in_array($scope, ['department', 'position'], true)) $json(400, ['success' => false, 'message' => 'Invalid request.']);
    $name = preg_replace('/\s+/u', ' ', trim((string) ($_POST['name'] ?? '')));
    $what = $scope === 'department' ? 'department' : 'position';
    if ($name === '')                 $json(422, ['success' => false, 'message' => 'Enter the ' . $what . ' name.', 'errors' => ['name' => 'Enter the ' . $what . ' name.']]);
    if (mb_strlen($name) > 100)       $json(422, ['success' => false, 'message' => 'Use 100 characters or fewer.', 'errors' => ['name' => 'Use 100 characters or fewer.']]);
    if (perm_is_blank_group($name))   $json(422, ['success' => false, 'message' => '"' . $name . '" cannot be used as a ' . $what . '.', 'errors' => ['name' => '"' . $name . '" cannot be used as a ' . $what . '.']]);

    $existing = $subjectInfo($scope, $name);                         // meron na (users, idinagdag, o master list)
    if ($existing) {
        $json(200, ['success' => true, 'exists' => true, 'key' => $existing['key'],
                    'message' => ucfirst($what) . ' "' . $existing['name'] . '" already exists' . ($existing['users'] ? ' (' . $existing['users'] . ' users)' : '') . '. Opened it.']);
    }
    $st = $conn->prepare('INSERT INTO perm_subject_tb (scope, name, created_by) VALUES (?, ?, ?)');
    $ok = $st && $st->bind_param('ssi', $scope, $name, $me) && $st->execute();
    if (!$ok) {
        if (function_exists('log_system')) log_system('error', 'perm_subject_add', 'Adding failed: ' . ($st ? $st->error : $conn->error), ['scope' => $scope], 'permissions');
        $json(500, ['success' => false, 'message' => 'Could not add. Please try again.']);
    }
    $st->close();
    if (function_exists('log_activity')) log_activity('add', 'permissions', 'added the ' . $what . ' "' . $name . '" to Permissions', ['scope' => $scope]);
    $json(200, ['success' => true, 'key' => $name, 'message' => ucfirst($what) . ' "' . $name . '" added. Tick what it can do, then save.']);
}

if ($action === 'perm_subject_remove') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') $json(405, ['success' => false, 'message' => 'Invalid request.']);
    $scope = (string) ($_POST['scope'] ?? '');
    if (!in_array($scope, ['department', 'position'], true)) $json(400, ['success' => false, 'message' => 'Invalid request.']);
    $info = $subjectInfo($scope, (string) ($_POST['key'] ?? ''));
    if (!$info || empty($info['added'])) $json(404, ['success' => false, 'message' => 'Only names added on this page can be removed.']);
    if ($info['users'] > 0) $json(409, ['success' => false, 'message' => 'This ' . $scope . ' now has users, so it cannot be removed.']);
    $key = $info['key'];
    $conn->begin_transaction();
    $ok = true;
    foreach (['DELETE FROM perm_rule_tb WHERE scope = ? AND TRIM(scope_key) = ?', 'DELETE FROM perm_subject_tb WHERE scope = ? AND TRIM(name) = ?',
              'DELETE FROM perm_order_tb WHERE scope = ? AND name_key = LOWER(?)'] as $sql) {
        $st = $conn->prepare($sql);
        $ok = $ok && $st && $st->bind_param('ss', $scope, $key) && $st->execute();
        if ($st) $st->close();
    }
    if ($scope === 'department') {                                     // pati bilang dagdag na department ng mga user
        $st = $conn->prepare('DELETE FROM perm_user_dept_tb WHERE TRIM(dept_name) = ?');
        $ok = $ok && $st && $st->bind_param('s', $key) && $st->execute();
        if ($st) $st->close();
    }
    if ($scope === 'position') {                                       // pati bilang dagdag na role ng mga user
        $st = $conn->prepare('DELETE FROM perm_user_role_tb WHERE TRIM(role_name) = ?');
        $ok = $ok && $st && $st->bind_param('s', $key) && $st->execute();
        if ($st) $st->close();
    }
    if (!$ok || !$conn->commit()) {
        $conn->rollback();
        $json(500, ['success' => false, 'message' => 'Could not remove. Nothing was changed.']);
    }
    if (function_exists('log_activity')) log_activity('delete', 'permissions', 'removed the ' . $scope . ' "' . $key . '" and its settings from Permissions', ['scope' => $scope]);
    $json(200, ['success' => true, 'message' => ucfirst($scope) . ' "' . $key . '" removed.']);
}

// ============================================================================
//  HIERARCHY NG POSITIONS (drag & drop; taas = mas mataas ang priority)
// ============================================================================
if ($action === 'perm_order_save') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') $json(405, ['success' => false, 'message' => 'Invalid request.']);
    $order = json_decode((string) ($_POST['order'] ?? ''), true);
    if (!is_array($order) || count($order) > 3000) $json(422, ['success' => false, 'message' => 'Invalid order data.']);
    $clean = [];
    foreach ($order as $n) {
        if (!is_string($n)) continue;
        $n = trim($n);
        if ($n === '' || perm_is_blank_group($n) || mb_strlen($n) > 150) continue;
        $clean[strtolower($n)] ??= $n;                                 // walang doble
    }
    if (!$clean) $json(422, ['success' => false, 'message' => 'Nothing to save.']);
    $scope = 'position';
    $conn->begin_transaction();
    try {
        $st = $conn->prepare('DELETE FROM perm_order_tb WHERE scope = ?');
        if (!$st || !$st->bind_param('s', $scope) || !$st->execute()) throw new RuntimeException($conn->error);
        $st->close();
        $st = $conn->prepare('INSERT INTO perm_order_tb (scope, name_key, name, rank_no, updated_by) VALUES (?, ?, ?, ?, ?)');
        if (!$st) throw new RuntimeException($conn->error);
        $i = 0;
        foreach ($clean as $lk => $n) {
            $i++;
            $st->bind_param('sssii', $scope, $lk, $n, $i, $me);
            if (!$st->execute()) throw new RuntimeException($st->error);
        }
        $st->close();
        if (!$conn->commit()) throw new RuntimeException($conn->error);
    } catch (Throwable $e) {
        $conn->rollback();
        if (function_exists('log_system')) log_system('error', 'perm_order_save', 'Saving the position order failed: ' . $e->getMessage(), [], 'permissions');
        $json(500, ['success' => false, 'message' => 'Could not save the order. Nothing was changed.']);
    }
    $moved = trim((string) ($_POST['moved'] ?? ''));
    if (function_exists('log_activity')) {
        log_activity('edit', 'permissions', 'changed the position hierarchy' . ($moved !== '' ? ' (moved "' . mb_substr($moved, 0, 150) . '")' : '') . '; top 3: ' . implode(' > ', array_slice(array_values($clean), 0, 3)),
                     ['count' => count($clean)]);
    }
    $json(200, ['success' => true, 'message' => 'Position order saved. Higher positions win when a user\'s roles disagree.']);
}

// ============================================================================
//  DAGDAG NA ROLES NG USER (bukod sa position sa account niya)
// ============================================================================
if ($action === 'perm_user_roles') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') $json(405, ['success' => false, 'message' => 'Invalid request.']);
    $info = $subjectInfo('user', (string) ($_POST['user_id'] ?? ''));
    if (!$info) $json(404, ['success' => false, 'message' => 'This user was not found.']);
    $names = json_decode((string) ($_POST['roles'] ?? ''), true);
    if (!is_array($names) || count($names) > 20) $json(422, ['success' => false, 'message' => 'A user can have up to 20 extra roles.']);
    $roles = $validRoles($names);
    unset($roles[strtolower(trim((string) $info['position']))]);       // ang position sa account ay kasama na
    $uid = (int) $info['key'];
    $conn->begin_transaction();
    try {
        $st = $conn->prepare('DELETE FROM perm_user_role_tb WHERE user_id = ?');
        if (!$st || !$st->bind_param('i', $uid) || !$st->execute()) throw new RuntimeException($conn->error);
        $st->close();
        if ($roles) {
            $st = $conn->prepare('INSERT INTO perm_user_role_tb (user_id, role_name, created_by) VALUES (?, ?, ?)');
            if (!$st) throw new RuntimeException($conn->error);
            foreach ($roles as $n) {
                $st->bind_param('isi', $uid, $n, $me);
                if (!$st->execute()) throw new RuntimeException($st->error);
            }
            $st->close();
        }
        if (!$conn->commit()) throw new RuntimeException($conn->error);
    } catch (Throwable $e) {
        $conn->rollback();
        if (function_exists('log_system')) log_system('error', 'perm_user_roles', 'Saving extra roles failed: ' . $e->getMessage(), [], 'permissions');
        $json(500, ['success' => false, 'message' => 'Could not save the roles. Nothing was changed.']);
    }
    if (function_exists('log_activity')) {
        log_activity('edit', 'permissions', 'set the extra roles of User "' . $info['name'] . '": ' . ($roles ? implode(', ', $roles) : 'none'), ['user_id' => $uid]);
    }
    $json(200, ['success' => true, 'message' => 'Roles of ' . $info['name'] . ' saved.',
                'roles' => perm_user_roles($conn, $uid, perm_is_blank_group((string) $info['position']) ? '' : (string) $info['position'])]);
}

// ============================================================================
//  VIEW AS (parang "View server as role" ng Discord)
// ============================================================================
/* Ano ang gagayahin: [spec, error]. Galing sa GET (preview) o POST (simulan) */
$viewAsSpec = static function (array $in) use ($conn, $subjectInfo, $validRoles): array {
    /*
     * Isang anyo para sa lahat (puwedeng pagsamahin):
     *   user_id      -> (opsyonal) user na gagayahin
     *   roles        -> (opsyonal) JSON [positions]  -> PAPALIT sa positions ng user
     *   departments  -> (opsyonal) JSON [departments] (o "department") -> PAPALIT
     *   portal       -> user | admin (kapag walang user)
     * Pagkakasunod ng permissions: User -> Positions (hierarchy) -> Departments.
     */
    $u = null;
    if (trim((string) ($in['user_id'] ?? '')) !== '') {
        $u = $subjectInfo('user', (string) $in['user_id']);
        if (!$u) return [null, 'This user was not found.'];
    }
    $rolesIn = $validRoles((array) json_decode((string) ($in['roles'] ?? '[]'), true));
    $deptsIn = [];
    $rawDepts = json_decode((string) ($in['departments'] ?? '[]'), true);
    if (!is_array($rawDepts)) $rawDepts = [];
    if (trim((string) ($in['department'] ?? '')) !== '') $rawDepts[] = (string) $in['department'];
    foreach ($rawDepts as $d) {
        if (!is_string($d) || trim($d) === '') continue;
        $di = $subjectInfo('department', $d);
        if (!$di) return [null, 'The department "' . $d . '" was not found.'];
        $deptsIn[strtolower($di['key'])] = $di['key'];
    }
    $deptsIn = array_values($deptsIn);
    if (!$u && !$rolesIn && !$deptsIn) return [null, 'Pick a user, a position or a department.'];

    $roles = []; $extra = []; $depts = [];
    if ($u) {
        $pos   = perm_is_blank_group((string) $u['position'])   ? '' : (string) $u['position'];
        $dept  = perm_is_blank_group((string) $u['department']) ? '' : (string) $u['department'];
        $ur    = perm_user_roles($conn, (int) $u['key'], $pos);
        $roles = array_column($ur, 'name');
        $extra = array_values(array_map(static fn($r) => $r['name'], array_filter($ur, static fn($r) => !$r['primary'])));
        $depts = perm_user_depts($conn, (int) $u['key'], $dept);
    }
    if ($rolesIn) { $roles = perm_sort_by_rank($conn, array_values($rolesIn)); $extra = []; }
    if ($deptsIn) { $depts = $deptsIn; }
    $isAdminType = $u ? in_array($u['user_type'] ?? '', ['admin', 'agent', 'manager'], true) : (($in['portal'] ?? 'user') === 'admin');

    $parts = [];
    if ($rolesIn) $parts[] = implode(' + ', perm_sort_by_rank($conn, array_values($rolesIn)));
    if ($deptsIn) $parts[] = implode(' + ', $deptsIn);
    $label = $u ? $u['name'] . ($parts ? ' as ' . implode(' · ', $parts) : '') : implode(' · ', $parts);
    $exact = $u && !$rolesIn && !$deptsIn;                                       // eksaktong user (walang papalit)
    return [[
        'user' => $u ? (int) $u['key'] : 0, 'user_name' => $u ? $u['name'] : '',
        'roles' => $roles, 'extra' => $extra, 'departments' => $depts, 'department' => $depts[0] ?? '',
        'label' => $label, 'portal' => $isAdminType ? 'admin' : 'user',
        'user_type' => $u ? ($u['user_type'] ?? 'user') : ($isAdminType ? 'agent' : 'user'),
        'override' => $exact ? null : ['user' => $u ? (int) $u['key'] : 0, 'user_name' => $u ? $u['name'] : '',
                                         'roles' => $roles, 'extra' => $extra, 'departments' => $depts],
        'mode' => $u ? 'user' : 'roles',
    ], null];
};

if ($action === 'perm_preview') {
    [$spec, $err] = $viewAsSpec($_GET);
    if (!$spec) $json(422, ['success' => false, 'message' => $err]);
    $roles = perm_role_list($conn, $spec['roles'], array_flip(array_map('strtolower', $spec['extra'])));
    $perms = perm_decide_all(perm_chain($conn, $spec['user'], $spec['user_name'], $roles, $spec['departments']));
    $json(200, ['success' => true, 'label' => $spec['label'], 'roles' => $roles, 'departments' => $spec['departments'],
                'portal' => $spec['portal'], 'perms' => $perms]);
}

// ============================================================================
//  VIEW AS USER = TUNAY NA POV (read-only; shared/helpers/impersonate.php)
//    POST user_id -> { go: URL ng portal ng user na may isang-gamit na token }
//    Admin lang (hindi puwedeng gamitin ng ibang may "Manage permissions",
//    para hindi makapasok sa mas mataas na account).
// ============================================================================
if ($action === 'perm_pov_start') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') $json(405, ['success' => false, 'message' => 'Invalid request.']);
    require_once __DIR__ . '/../../../shared/helpers/impersonate.php';
    if (($_SESSION['user_type'] ?? '') !== 'admin' || itsm_imp_active()) $json(403, ['success' => false, 'message' => 'Only admins can use View as.']);
    [$spec, $err] = $viewAsSpec($_POST);
    if (!$spec) $json(422, ['success' => false, 'message' => $err]);
    $token = itsm_imp_token($conn, ['id' => $me, 'name' => (string) ($_SESSION['fullname'] ?? 'Admin'), 'type' => 'admin'], (int) $spec['user'],
                            ['override' => $spec['override'], 'user_type' => $spec['user_type'], 'label' => $spec['label'],
                             'sel' => ['user' => $spec['user'] ? ['id' => $spec['user'], 'name' => $spec['user_name'], 'type' => $spec['user_type']] : null,
                                       'roles' => (array) json_decode((string) ($_POST['roles'] ?? '[]'), true),
                                       'departments' => (array) json_decode((string) ($_POST['departments'] ?? '[]'), true)]]);
    if (!$token) $json(500, ['success' => false, 'message' => 'Could not start. Please try again.']);
    perm_view_as_set($conn, null);                                      // ihinto ang dating preview
    $admin = $spec['portal'] === 'admin';
    if (function_exists('log_activity')) log_activity('view_as', 'permissions', 'opened the ' . ($admin ? 'Admin' : 'User') . ' portal as ' . $spec['label'] . ' to see exactly what they see (read-only)');
    $json(200, ['success' => true, 'go' => ($admin ? 'index.php' : '../user/index.php') . '?imp=' . $token,
                'message' => 'Opening the ' . ($admin ? 'Admin' : 'User') . ' portal as ' . $spec['label'] . '...']);
}

if ($action === 'perm_view_as') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') $json(405, ['success' => false, 'message' => 'Invalid request.']);
    [$spec, $err] = $viewAsSpec($_POST);
    if (!$spec) $json(422, ['success' => false, 'message' => $err]);
    if (!perm_view_as_set($conn, $spec)) $json(500, ['success' => false, 'message' => 'Could not start the preview. Please try again.']);
    if (function_exists('log_activity')) log_activity('view_as', 'permissions', 'started viewing the system as ' . $spec['label'], ['mode' => $spec['mode']], 'info');
    $json(200, ['success' => true, 'message' => 'Now viewing as ' . $spec['label'] . '.', 'go' => 'index.php']);
}

// ============================================================================
//  CHECK ACCESS (resulta + dahilan para sa isang user)
// ============================================================================
// ============================================================================
//  MGA USER NG ISANG POSITION / DEPARTMENT (modal ng "N users")
// ============================================================================
if ($action === 'perm_subject_users') {
    $scope = (string) ($_GET['scope'] ?? '');
    $key   = trim((string) ($_GET['key'] ?? ''));
    if (!in_array($scope, ['department', 'position', 'default'], true)) $json(400, ['success' => false, 'message' => 'Invalid request.']);
    $out = [];
    if ($scope === 'default') {
        $res = $conn->query('SELECT user_id, fullname, emp_id, TRIM(position) p, TRIM(department) d, is_active, user_type FROM user_tb WHERE is_active = 1 ORDER BY fullname');
        while ($res && $u = $res->fetch_assoc()) $out[] = $u + ['via' => 'account'];
    } else {
        $col = $scope === 'position' ? 'position' : 'department';
        $st = $conn->prepare("SELECT user_id, fullname, emp_id, TRIM(position) p, TRIM(department) d, is_active, user_type FROM user_tb WHERE TRIM($col) = ? ORDER BY is_active DESC, fullname");
        $st->bind_param('s', $key);
        $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $u) $out[] = $u + ['via' => 'account'];
        $st->close();
        $xt = $scope === 'position' ? ['perm_user_role_tb', 'role_name'] : ['perm_user_dept_tb', 'dept_name'];
        $st = $conn->prepare("SELECT u.user_id, u.fullname, u.emp_id, TRIM(u.position) p, TRIM(u.department) d, u.is_active, u.user_type
                                FROM {$xt[0]} x JOIN user_tb u ON u.user_id = x.user_id WHERE TRIM(x.{$xt[1]}) = ? ORDER BY u.fullname");
        $st->bind_param('s', $key);
        $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $u) $out[] = $u + ['via' => 'extra'];
        $st->close();
    }
    $json(200, ['success' => true, 'users' => array_map(static fn($u) => [
        'id' => (int) $u['user_id'], 'name' => trim((string) $u['fullname']), 'emp_id' => (string) $u['emp_id'],
        'position' => (string) $u['p'], 'department' => (string) $u['d'], 'active' => (int) $u['is_active'] === 1,
        'user_type' => strtolower(trim((string) $u['user_type'])), 'via' => $u['via']], $out)]);
}

// ============================================================================
//  PALITAN ANG PANGALAN (position / department): pati sa account ng LAHAT ng user
// ============================================================================
/* Lahat ng lugar ng pangalan: [sql, types-builder]. $old / $new = pangalan */
$renameSqls = static function (string $scope): array {
    if ($scope === 'position') return [
        ["UPDATE user_tb SET position = ? WHERE TRIM(position) = ?", 'nn'],
        ["UPDATE perm_rule_tb SET scope_key = ? WHERE scope = 'position' AND TRIM(scope_key) = ?", 'nn'],
        ["UPDATE perm_subject_tb SET name = ? WHERE scope = 'position' AND TRIM(name) = ?", 'nn'],
        ["UPDATE perm_user_role_tb SET role_name = ? WHERE TRIM(role_name) = ?", 'nn'],
        ["UPDATE perm_order_tb SET name = ?, name_key = LOWER(?) WHERE scope = 'position' AND name_key = LOWER(?)", 'nno'],
        ["UPDATE perm_group_member_tb SET name_key = LOWER(?) WHERE name_key = LOWER(?)", 'no'],
    ];
    return [
        ["UPDATE user_tb SET department = ? WHERE TRIM(department) = ?", 'nn'],
        ["UPDATE perm_rule_tb SET scope_key = ? WHERE scope = 'department' AND TRIM(scope_key) = ?", 'nn'],
        ["UPDATE perm_subject_tb SET name = ? WHERE scope = 'department' AND TRIM(name) = ?", 'nn'],
        ["UPDATE perm_user_dept_tb SET dept_name = ? WHERE TRIM(dept_name) = ?", 'nn'],
        ["UPDATE master_file_deptlist SET dept_name = ? WHERE TRIM(dept_name) = ?", 'nn'],
        ["UPDATE purch_dept_head_tb SET department = ?, dept_key = LOWER(?) WHERE dept_key = LOWER(?)", 'nno'],
        ["UPDATE purch_lmr_prefix_tb SET name = ?, name_key = LOWER(?) WHERE kind = 'department' AND name_key = LOWER(?)", 'nno'],
    ];
};
$tableExists = static function (string $sql) use ($conn): bool {
    if (!preg_match('/^(?:UPDATE|DELETE FROM)\s+(\w+)/', $sql, $m)) return true;
    static $cache = [];
    return $cache[$m[1]] ??= (bool) $conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($m[1]) . "'")->num_rows;
};

if ($action === 'perm_subject_rename') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') $json(405, ['success' => false, 'message' => 'Invalid request.']);
    $scope = (string) ($_POST['scope'] ?? '');
    if (!in_array($scope, ['department', 'position'], true)) $json(400, ['success' => false, 'message' => 'Invalid request.']);
    $info = $subjectInfo($scope, (string) ($_POST['key'] ?? ''));
    if (!$info) $json(404, ['success' => false, 'message' => 'This ' . $scope . ' was not found.']);
    $old  = $info['key'];
    $new  = preg_replace('/\s+/u', ' ', trim((string) ($_POST['name'] ?? '')));
    if ($new === '' || mb_strlen($new) > 100) $json(422, ['success' => false, 'message' => 'Enter a name of up to 100 characters.', 'errors' => ['name' => 'Enter a name of up to 100 characters.']]);
    if (perm_is_blank_group($new)) $json(422, ['success' => false, 'message' => '"' . $new . '" cannot be used.', 'errors' => ['name' => '"' . $new . '" cannot be used.']]);
    if ($new === $old) $json(200, ['success' => true, 'key' => $old, 'message' => 'No change.']);
    if (strcasecmp($new, $old) !== 0 && $subjectInfo($scope, $new)) {
        $json(409, ['success' => false, 'message' => 'A ' . $scope . ' named "' . $new . '" already exists.', 'errors' => ['name' => 'This name already exists.']]);
    }
    $conn->begin_transaction();
    $n = 0;
    try {
        foreach ($renameSqls($scope) as [$sql, $pat]) {
            if (!$tableExists($sql)) continue;
            $vals = array_map(static fn($c) => $c === 'n' ? $new : $old, str_split($pat));
            $vals[count($vals) - 1] = $old;                             // huli laging ang luma (WHERE)
            if ($pat === 'nno') $vals = [$new, $new, $old];
            if ($pat === 'no')  $vals = [$new, $old];
            $st = $conn->prepare($sql);
            if (!$st || !$st->bind_param(str_repeat('s', count($vals)), ...$vals) || !$st->execute()) throw new RuntimeException($conn->error);
            if (strpos($sql, 'UPDATE user_tb') === 0) $n = $st->affected_rows;
            $st->close();
        }
        if (!$conn->commit()) throw new RuntimeException($conn->error);
    } catch (Throwable $e) {
        $conn->rollback();
        if (function_exists('log_system')) log_system('error', 'perm_subject_rename', 'Rename failed: ' . $e->getMessage(), ['scope' => $scope], 'permissions');
        $json(500, ['success' => false, 'message' => 'Could not rename. Nothing was changed.']);
    }
    if (function_exists('log_activity')) log_activity('edit', 'permissions', 'renamed the ' . $scope . ' "' . $old . '" to "' . $new . '" (' . $n . ' user accounts updated)', ['scope' => $scope, 'old' => $old, 'new' => $new]);
    $json(200, ['success' => true, 'key' => $new, 'users' => $n, 'message' => ucfirst($scope) . ' renamed to "' . $new . '". ' . $n . ' user account' . ($n === 1 ? '' : 's') . ' updated.']);
}

// ============================================================================
//  BURAHIN (position / department): blangko sa account ng users + lahat ng setting
// ============================================================================
if ($action === 'perm_subject_delete') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') $json(405, ['success' => false, 'message' => 'Invalid request.']);
    $scope = (string) ($_POST['scope'] ?? '');
    if (!in_array($scope, ['department', 'position'], true)) $json(400, ['success' => false, 'message' => 'Invalid request.']);
    $info = $subjectInfo($scope, (string) ($_POST['key'] ?? ''));
    if (!$info) $json(404, ['success' => false, 'message' => 'This ' . $scope . ' was not found.']);
    $key = $info['key'];
    $col = $scope === 'position' ? 'position' : 'department';
    $xt  = $scope === 'position' ? ['perm_user_role_tb', 'role_name'] : ['perm_user_dept_tb', 'dept_name'];
    // Mga apektadong user (account + dagdag)
    $st = $conn->prepare("SELECT u.user_id, u.fullname, u.is_active, 'account' via FROM user_tb u WHERE TRIM(u.$col) = ?
                          UNION SELECT u.user_id, u.fullname, u.is_active, 'extra' FROM {$xt[0]} x JOIN user_tb u ON u.user_id = x.user_id WHERE TRIM(x.{$xt[1]}) = ?
                          ORDER BY fullname");
    $st->bind_param('ss', $key, $key);
    $st->execute();
    $users = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    if (empty($_POST['confirm'])) {
        $json(200, ['success' => true, 'preview' => true, 'key' => $key, 'rules' => count($subjectRules($scope, $key)),
                    'users' => array_map(static fn($u) => ['id' => (int) $u['user_id'], 'name' => trim((string) $u['fullname']), 'active' => (int) $u['is_active'] === 1, 'via' => $u['via']], $users)]);
    }
    $sqls = [
        ["UPDATE user_tb SET $col = '' WHERE TRIM($col) = ?", 1],
        ["DELETE FROM perm_rule_tb WHERE scope = '$scope' AND TRIM(scope_key) = ?", 1],
        ["DELETE FROM perm_subject_tb WHERE scope = '$scope' AND TRIM(name) = ?", 1],
        ["DELETE FROM {$xt[0]} WHERE TRIM({$xt[1]}) = ?", 1],
    ];
    if ($scope === 'position') {
        $sqls[] = ["DELETE FROM perm_order_tb WHERE scope = 'position' AND name_key = LOWER(?)", 1];
        $sqls[] = ["DELETE FROM perm_group_member_tb WHERE name_key = LOWER(?)", 1];
    } else {
        $sqls[] = ["DELETE FROM master_file_deptlist WHERE TRIM(dept_name) = ?", 1];
        $sqls[] = ["DELETE FROM purch_dept_head_tb WHERE dept_key = LOWER(?)", 1];
    }
    $conn->begin_transaction();
    $n = 0;
    try {
        foreach ($sqls as [$sql]) {
            if (!$tableExists($sql)) continue;
            $st = $conn->prepare($sql);
            if (!$st || !$st->bind_param('s', $key) || !$st->execute()) throw new RuntimeException($conn->error);
            if (strpos($sql, 'UPDATE user_tb') === 0) $n = $st->affected_rows;
            $st->close();
        }
        if (!$conn->commit()) throw new RuntimeException($conn->error);
    } catch (Throwable $e) {
        $conn->rollback();
        if (function_exists('log_system')) log_system('error', 'perm_subject_delete', 'Delete failed: ' . $e->getMessage(), ['scope' => $scope], 'permissions');
        $json(500, ['success' => false, 'message' => 'Could not delete. Nothing was changed.']);
    }
    if (function_exists('log_activity')) log_activity('delete', 'permissions', 'deleted the ' . $scope . ' "' . $key . '": cleared on ' . $n . ' user account(s), settings removed',
                                                      ['scope' => $scope, 'key' => $key, 'users' => array_column($users, 'user_id')], 'warning');
    $json(200, ['success' => true, 'users' => $n, 'message' => ucfirst($scope) . ' "' . $key . '" deleted. ' . $n . ' user' . ($n === 1 ? ' has' : 's have') . ' no ' . $scope . ' now.']);
}

// ============================================================================
//  GROUPS NG POSITIONS (pag-aayos lang; nasa itaas ng hierarchy ang mga miyembro)
//  op=create (name, names JSON) | rename (id, name) | delete (id) |
//     add (id, names JSON) | remove (names JSON) | move (id, dir=up|down)
// ============================================================================
if ($action === 'perm_group_save') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') $json(405, ['success' => false, 'message' => 'Invalid request.']);
    $op    = (string) ($_POST['op'] ?? '');
    $id    = (int) ($_POST['id'] ?? 0);
    $name  = preg_replace('/\s+/u', ' ', trim((string) ($_POST['name'] ?? '')));
    $names = json_decode((string) ($_POST['names'] ?? '[]'), true);
    $keys  = [];
    foreach (is_array($names) ? $names : [] as $nm) {
        if (is_string($nm) && !perm_is_blank_group($nm) && mb_strlen($nm) <= 150) $keys[strtolower(trim($nm))] = true;
    }
    $keys = array_keys($keys);
    $group = null;
    if ($id) {
        $r = $conn->query('SELECT group_id, name, rank_no FROM perm_group_tb WHERE group_id = ' . $id)->fetch_assoc();
        if (!$r) $json(404, ['success' => false, 'message' => 'This group no longer exists.']);
        $group = $r;
    }
    $bad = static fn() => $json(422, ['success' => false, 'message' => 'Enter a group name of up to 100 characters.', 'errors' => ['name' => 'Enter a group name of up to 100 characters.']]);
    $setMembers = static function (int $gid, array $keys) use ($conn) {
        $st = $conn->prepare('REPLACE INTO perm_group_member_tb (name_key, group_id) VALUES (?, ?)');
        foreach ($keys as $k) { $st->bind_param('si', $k, $gid); $st->execute(); }
    };
    if ($op === 'create') {
        if ($name === '' || mb_strlen($name) > 100) $bad();
        if (!$keys) $json(422, ['success' => false, 'message' => 'Select at least one position.']);
        $rank = (int) $conn->query('SELECT COALESCE(MAX(rank_no), 0) + 1 FROM perm_group_tb')->fetch_row()[0];
        $st = $conn->prepare('INSERT INTO perm_group_tb (name, rank_no, created_by) VALUES (?, ?, ?)');
        if (!$st->bind_param('sii', $name, $rank, $me) || !$st->execute()) $json(409, ['success' => false, 'message' => 'A group named "' . $name . '" already exists.', 'errors' => ['name' => 'This name already exists.']]);
        $setMembers((int) $conn->insert_id, $keys);
        $msg = 'Group "' . $name . '" created with ' . count($keys) . ' position' . (count($keys) === 1 ? '' : 's') . '.';
    } elseif ($op === 'rename' && $group) {
        if ($name === '' || mb_strlen($name) > 100) $bad();
        $st = $conn->prepare('UPDATE perm_group_tb SET name = ? WHERE group_id = ?');
        if (!$st->bind_param('si', $name, $id) || !$st->execute()) $json(409, ['success' => false, 'message' => 'A group named "' . $name . '" already exists.', 'errors' => ['name' => 'This name already exists.']]);
        $msg = 'Group renamed to "' . $name . '".';
    } elseif ($op === 'delete' && $group) {
        $conn->query('DELETE FROM perm_group_member_tb WHERE group_id = ' . $id);
        $conn->query('DELETE FROM perm_group_tb WHERE group_id = ' . $id);
        $msg = 'Group "' . $group['name'] . '" removed. Its positions are back with the others.';
    } elseif ($op === 'add' && $group) {
        if (!$keys) $json(422, ['success' => false, 'message' => 'Select at least one position.']);
        $setMembers($id, $keys);
        $msg = count($keys) . ' position' . (count($keys) === 1 ? '' : 's') . ' moved to "' . $group['name'] . '".';
    } elseif ($op === 'remove') {
        if (!$keys) $json(422, ['success' => false, 'message' => 'Select at least one position.']);
        $in = implode(',', array_fill(0, count($keys), '?'));
        $st = $conn->prepare("DELETE FROM perm_group_member_tb WHERE name_key IN ($in)");
        $st->bind_param(str_repeat('s', count($keys)), ...$keys);
        $st->execute();
        $msg = count($keys) . ' position' . (count($keys) === 1 ? '' : 's') . ' removed from the group.';
    } elseif ($op === 'move' && $group) {
        $all = $conn->query('SELECT group_id FROM perm_group_tb ORDER BY rank_no, group_id')->fetch_all();
        $ids = array_map(static fn($r) => (int) $r[0], $all);
        $i = array_search($id, $ids, true);
        $j = ($_POST['dir'] ?? '') === 'up' ? $i - 1 : $i + 1;
        if ($j >= 0 && $j < count($ids)) { [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]]; }
        $st = $conn->prepare('UPDATE perm_group_tb SET rank_no = ? WHERE group_id = ?');
        foreach ($ids as $n => $gid) { $r = $n + 1; $st->bind_param('ii', $r, $gid); $st->execute(); }
        $msg = 'Group order saved.';
    } else {
        $json(400, ['success' => false, 'message' => 'Invalid request.']);
    }
    // Isulat ang bagong buong ayos sa perm_order_tb (group muna), para pareho sa engine
    $order = perm_rank_map($conn, 'position', true);
    $names = [];
    $res = $conn->query("SELECT name_key, name FROM perm_order_tb WHERE scope = 'position'");
    while ($res && $r = $res->fetch_row()) $names[$r[0]] = $r[1];
    $res = $conn->query("SELECT DISTINCT LOWER(TRIM(position)), TRIM(position) FROM user_tb UNION SELECT LOWER(TRIM(name)), TRIM(name) FROM perm_subject_tb WHERE scope = 'position'");
    while ($res && $r = $res->fetch_row()) $names[$r[0]] ??= $r[1];          // tamang laki ng letra
    $conn->query("DELETE FROM perm_order_tb WHERE scope = 'position'");
    $st = $conn->prepare("INSERT INTO perm_order_tb (scope, name_key, name, rank_no, updated_by) VALUES ('position', ?, ?, ?, ?)");
    foreach ($order as $k => $r) { $nm = $names[$k] ?? $k; $st->bind_param('ssii', $k, $nm, $r, $me); $st->execute(); }
    if (function_exists('log_activity')) log_activity('edit', 'permissions', 'position groups: ' . $msg, ['op' => $op]);
    $json(200, ['success' => true, 'message' => $msg]);
}

if ($action === 'perm_check') {
    $eff = perm_effective($conn, (int) ($_GET['user_id'] ?? 0));
    if (!$eff) $json(404, ['success' => false, 'message' => 'This user was not found.']);
    $json(200, ['success' => true] + $eff);
}

$json(400, ['success' => false, 'message' => 'Invalid request.']);
