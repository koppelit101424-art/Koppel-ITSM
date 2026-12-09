<?php
/*
 * ============================================================================
 *  VIEW AS USER = TUNAY NA POV (read-only)
 * ============================================================================
 *  ANO ITO : Para makita ng admin ang EKSAKTONG nakikita ng isang user:
 *            pansamantalang pumapasok ang session bilang ang user na iyon, sa
 *            portal niya (user -> User portal; agent / manager / admin ->
 *            Admin portal). Pareho ang data, sidebar at permissions.
 *              - READ-ONLY: walang maise-save (POST na hindi pang-basa = harang)
 *              - Logs: ang admin pa rin ang nakatala ("Admin (viewing as User)")
 *              - Kusang matatapos pagkalipas ng 30 minuto; may Exit sa bar
 *
 *  GAMIT   : 1. Permissions page -> ?ajax=perm_pov_start (user_id) -> URL na may
 *               isang-gamit na token (2 minuto)
 *            2. Pagbukas ng URL: itsm_imp_boot() sa includes/auth.php at
 *               user/includes/auth.php -> papalitan ang session
 *            3. Exit: ?ajax=perm_view_as_exit -> itsm_imp_end() -> balik
 *
 *  DATA    : system_settings perm_pov_<token>;  $_SESSION['imp'] =
 *              ['by', 'by_name', 'by_type', 'target', 'target_name', 'exp', 'orig']
 *
 *  OUTPUT  : Mga function lang.
 * ============================================================================
 */
if (!function_exists('itsm_imp_boot')) {

    if (!defined('ITSM_IMP_MINUTES')) define('ITSM_IMP_MINUTES', 30);

    function itsm_imp_active(): ?array
    {
        return (!empty($_SESSION['imp']) && is_array($_SESSION['imp'])) ? $_SESSION['imp'] : null;
    }

    /*
     * Gumawa ng token (tinatawag ng permissions_api; admin lang). OUTPUT: token
     *   $targetId  -> user na gagayahin (0 = "kunwaring user" na ang admin ang identity)
     *   $extra     -> ['override' => [...]|null, 'user_type' => 'user'|'agent', 'label' => '']
     */
    function itsm_imp_token(mysqli $conn, array $by, int $targetId, array $extra = []): ?string
    {
        $token = bin2hex(random_bytes(20));
        $val = json_encode(['by' => (int) $by['id'], 'by_name' => (string) $by['name'], 'by_type' => (string) $by['type'],
                            'target' => $targetId, 'exp' => time() + 120,
                            'override' => $extra['override'] ?? null, 'user_type' => $extra['user_type'] ?? null,
                            'label' => $extra['label'] ?? null, 'sel' => $extra['sel'] ?? null,
                            'back' => $extra['back'] ?? null]);   // page key na babalikan sa Exit (hal. feedback); wala = Permissions   // \u-escaped: ligtas sa latin1 na koneksyon (·, ñ)
        $key = 'perm_pov_' . $token;
        $st = $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)');
        $ok = $st && $st->bind_param('ss', $key, $val) && $st->execute();
        if ($st) $st->close();
        @$conn->query("DELETE FROM system_settings WHERE setting_key LIKE 'perm\\_pov\\_%' AND updated_at < NOW() - INTERVAL 10 MINUTE");
        return $ok ? $token : null;
    }

    /*
     * Mga kilalang pangalan (position / department) para sa menu: [lower => [name, users, rank]]
     */
    function itsm_pov_names(mysqli $conn, string $scope): array
    {
        $col = $scope === 'position' ? 'position' : 'department';
        $out = [];
        $res = $conn->query("SELECT TRIM($col), COUNT(*) FROM user_tb WHERE TRIM($col) <> '' GROUP BY TRIM($col)");
        while ($res && [$n, $c] = $res->fetch_row()) {
            $n = function_exists('itsm_utf8') ? itsm_utf8($n) : $n;
            if (!perm_is_blank_group($n)) $out[mb_strtolower($n)] = [$n, (int) $c, null];
        }
        $extra = ["SELECT TRIM(name) FROM perm_subject_tb WHERE scope = '$col'"];
        if ($col === 'department') $extra[] = "SELECT TRIM(dept_name) FROM master_file_deptlist WHERE TRIM(dept_name) <> ''";
        foreach ($extra as $sql) {
            $res = @$conn->query($sql);
            while ($res && [$n] = $res->fetch_row()) {
                $n = function_exists('itsm_utf8') ? itsm_utf8($n) : $n;
                if (!perm_is_blank_group($n)) $out[mb_strtolower($n)] ??= [$n, 0, null];
            }
        }
        if ($col === 'position') foreach (perm_rank_map($conn) as $k => $r) if (isset($out[$k])) $out[$k][2] = $r;
        uasort($out, static fn($a, $b) => (($a[2] ?? PHP_INT_MAX) <=> ($b[2] ?? PHP_INT_MAX)) ?: strcasecmp($a[0], $b[0]));
        return $out;
    }

    /*
     * Spec ng POV (pareho ng Permissions › View as): user_id?, roles JSON?, departments JSON?, portal?
     * OUTPUT: [spec | null, error]
     */
    function itsm_pov_spec(mysqli $conn, array $in): array
    {
        $u = null;
        $uid = (int) ($in['user_id'] ?? 0);
        if ($uid > 0) {
            $st = $conn->prepare('SELECT user_id, fullname, TRIM(position) p, TRIM(department) d, user_type FROM user_tb WHERE user_id = ?');
            $st->bind_param('i', $uid);
            $st->execute();
            $u = $st->get_result()->fetch_assoc();
            $st->close();
            if (!$u) return [null, 'This user was not found.'];
            $u['fullname'] = function_exists('itsm_utf8') ? itsm_utf8($u['fullname']) : $u['fullname'];
        }
        $pick = static function (string $scope, $json) use ($conn): array {
            $known = itsm_pov_names($conn, $scope);
            $out = [];
            foreach ((array) json_decode((string) $json, true) as $n) {
                if (is_string($n) && isset($known[mb_strtolower(trim($n))])) $out[] = $known[mb_strtolower(trim($n))][0];
            }
            return array_values(array_unique($out));
        };
        $rolesIn = $pick('position', $in['roles'] ?? '[]');
        $deptsIn = $pick('department', $in['departments'] ?? '[]');
        if (!$u && !$rolesIn && !$deptsIn) return [null, 'Pick a user, a position or a department.'];
        $roles = []; $extra = []; $depts = [];
        if ($u) {
            $ur    = perm_user_roles($conn, (int) $u['user_id'], perm_is_blank_group((string) $u['p']) ? '' : (string) $u['p']);
            $roles = array_column($ur, 'name');
            $extra = array_values(array_map(static fn($r) => $r['name'], array_filter($ur, static fn($r) => !$r['primary'])));
            $depts = perm_user_depts($conn, (int) $u['user_id'], perm_is_blank_group((string) $u['d']) ? '' : (string) $u['d']);
        }
        if ($rolesIn) { $roles = perm_sort_by_rank($conn, $rolesIn); $extra = []; }
        if ($deptsIn) $depts = $deptsIn;
        $isAdmin = $u ? in_array($u['user_type'], ['admin', 'agent', 'manager'], true) : (($in['portal'] ?? 'user') === 'admin');
        $parts = [];
        if ($rolesIn) $parts[] = implode(' + ', perm_sort_by_rank($conn, $rolesIn));
        if ($deptsIn) $parts[] = implode(' + ', $deptsIn);
        $label = $u ? $u['fullname'] . ($parts ? ' as ' . implode(' · ', $parts) : '') : implode(' · ', $parts);
        $exact = $u && !$rolesIn && !$deptsIn;
        return [[
            'user' => $u ? (int) $u['user_id'] : 0, 'label' => $label, 'portal' => $isAdmin ? 'admin' : 'user',
            'user_type' => $u ? $u['user_type'] : ($isAdmin ? 'agent' : 'user'),
            'override' => $exact ? null : ['user' => $u ? (int) $u['user_id'] : 0, 'user_name' => $u ? $u['fullname'] : '',
                                             'roles' => $roles, 'extra' => $extra, 'departments' => $depts],
            'sel' => ['user' => $u ? ['id' => (int) $u['user_id'], 'name' => $u['fullname'], 'type' => $u['user_type']] : null,
                      'roles' => $rolesIn, 'departments' => $deptsIn],
        ], null];
    }

    /* Ihinto: ibalik ang dating session (o burahin kapag wala). OUTPUT: URL pabalik */
    function itsm_imp_end(): string
    {
        $imp = itsm_imp_active();
        $page = is_string($imp['back'] ?? null) && preg_match('~^[a-z0-9_/]{1,60}(&[a-z_]+=\d{1,10})?$~', $imp['back']) ? $imp['back'] : 'organization/permissions';
        $back = (defined('ITSM_PORTAL') && ITSM_PORTAL === 'user' ? '../admin/' : '') . 'index.php?page=' . $page;
        if (!$imp) return $back;
        $orig = is_array($imp['orig'] ?? null) ? $imp['orig'] : [];
        $_SESSION = $orig;                                             // walang laman = naka-logout sa portal na ito
        if (!$orig && session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
        return $back;
    }

    /* Tinatawag sa auth.php pagkatapos ng session_start() */
    function itsm_imp_boot(): void
    {
        // 1) Simula: ?imp=<token>
        $tok = is_string($_GET['imp'] ?? null) ? preg_replace('/[^a-f0-9]/', '', $_GET['imp']) : '';
        if ($tok !== '' && strlen($tok) === 40 && ($db = itsm_log_db())) {
            $key = 'perm_pov_' . $tok;
            $st = $db->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?');
            $row = null;
            if ($st && $st->bind_param('s', $key) && $st->execute()) { $row = $st->get_result()->fetch_row(); $st->close(); }
            $del = $db->prepare('DELETE FROM system_settings WHERE setting_key = ?');           // isang gamit lang
            if ($del && $del->bind_param('s', $key)) { $del->execute(); $del->close(); }
            $t = $row ? json_decode((string) $row[0], true) : null;
            if (is_array($t) && (int) ($t['exp'] ?? 0) >= time()) {
                $u = null;
                $st = $db->prepare('SELECT user_id, fullname, user_type FROM user_tb WHERE user_id = ?');
                $tid = (int) $t['target'] ?: (int) $t['by'];                    // 0 = kunwaring user (admin ang identity)
                if ($st && $st->bind_param('i', $tid) && $st->execute()) { $u = $st->get_result()->fetch_assoc(); $st->close(); }
                if ($u) {
                    $virtual = (int) $t['target'] === 0;
                    $label = (string) ($t['label'] ?: $u['fullname']);
                    $orig = itsm_imp_active() ? ($_SESSION['imp']['orig'] ?? []) : $_SESSION;       // ang tunay na session dati
                    session_regenerate_id(true);
                    $_SESSION = [
                        'user_id' => (int) $u['user_id'],
                        'fullname' => $virtual ? $label : (string) $u['fullname'],
                        'user_type' => $virtual ? (string) ($t['user_type'] ?: 'user') : (string) $u['user_type'],
                        'LAST_ACTIVITY' => time(),
                        'imp' => ['by' => (int) $t['by'], 'by_name' => (string) $t['by_name'], 'by_type' => (string) $t['by_type'],
                                  'target' => $virtual ? 0 : (int) $u['user_id'], 'target_name' => $label,
                                  'override' => is_array($t['override'] ?? null) ? $t['override'] : null,
                                  'sel' => is_array($t['sel'] ?? null) ? $t['sel'] : null,
                                  'back' => is_string($t['back'] ?? null) ? $t['back'] : null,
                                  'exp' => time() + ITSM_IMP_MINUTES * 60, 'orig' => $orig],
                    ];
                    if (function_exists('log_activity')) log_activity('view_as', 'permissions', 'started viewing the ' . (ITSM_PORTAL === 'user' ? 'User' : 'Admin') . ' portal as ' . $label . ' (read-only)');
                }
            }
            $q = $_GET; unset($q['imp']);
            header('Location: index.php' . ($q ? '?' . http_build_query($q) : ''));
            exit;
        }

        $imp = itsm_imp_active();
        if (!$imp) return;

        // 2) Tapos na ang oras: ibalik
        if ((int) ($imp['exp'] ?? 0) < time()) {
            $back = itsm_imp_end();
            header('Location: ' . $back);
            exit;
        }

        // 3) READ-ONLY: harangin ang anumang nagbabago ng data
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $ajax = is_string($_GET['ajax'] ?? null) ? $_GET['ajax'] : '';
        $page = is_string($_GET['page'] ?? null) ? $_GET['page'] : '';
        $name = strtolower(basename($ajax !== '' ? $ajax : ($page !== '' ? $page : (string) ($_SERVER['SCRIPT_NAME'] ?? ''))));
        $readOk = in_array($ajax, ['perm_view_as_exit', 'perm_pov_switch', 'perm_pov_options', 'keepalive', 'ui_log', 'user_profile'], true)
               || preg_match('/^(fetch|get|check|search|load|list|count|preview)_/', $ajax);
        $writes = ($method !== 'GET' && !$readOk)
               || ($method === 'GET' && preg_match('/(^|_)(delete|remove)(_|$)/', $name));   // GET na pang-bura
        if (basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) === 'logout.php') {               // logout = Exit na lang
            $back = itsm_imp_end();
            header('Location: ' . $back);
            exit;
        }
        if ($writes) {
            $msg = 'Read-only: you are viewing as ' . $imp['target_name'] . '. Exit "View as" to make changes.';
            if ($ajax !== '' || stripos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'json') !== false || !empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'status' => 'error', 'message' => $msg, 'error' => $msg, 'read_only' => true]);
            } else {
                header('Location: index.php?' . http_build_query(['page' => $page !== '' ? $page : null, 'msg' => $msg, 'msg_type' => 'warning']));
            }
            exit;
        }
    }
}
