<?php
/*
 * ============================================================================
 *  PERMISSIONS - DATABASE + PAG-CHECK (engine)
 * ============================================================================
 *  ANO ITO : Saan naka-save ang mga permission at paano kinukuwenta ang
 *            resulta para sa isang user.
 *
 *            4 antas; ang PINAKAMALAPIT na may setting ang nasusunod:
 *              1. User        (Allow / Deny / Inherit)
 *              2. Position    (Allow / Deny / Inherit)
 *                 Parang roles sa Discord: position sa account + dagdag na
 *                 roles. May hierarchy (drag sa Permissions page); kapag
 *                 magkasalungat, ang MAS MATAAS na may setting ang nasusunod.
 *              3. Department  (Allow / wala) - department sa account + dagdag na
 *                 departments (perm_user_dept_tb); kahit ISA ang mag-allow = allow
 *              4. @default    (Allow / wala) - para sa LAHAT ng user (parang
 *                 @everyone ng Discord); dito bumabagsak ang walang setting
 *              wala sa apat   -> Not allowed
 *            GROUPS ng positions (perm_group_tb): pag-aayos lang. Ang mga
 *            position na nasa group ay laging MAS MATAAS sa hierarchy kaysa
 *            sa walang group (group 1 muna, saka group 2, ... saka ang iba).
 *            Halimbawa: Department = Allow, Position = Deny -> Deny.
 *                       Position = Deny, User = Allow       -> Allow.
 *
 *            Hindi kasama ang position / department na blangko o "N/A"
 *            (marami ang ganito; hindi sila iisang grupo).
 *
 *            PAGPAPATUPAD (bawat module may switch; naka-OFF sa simula):
 *              OFF -> gaya ng dati: ang lumang patakaran ($legacy) ang sinusunod
 *              ON  -> ang mga checkbox sa Permissions page ang sinusunod
 *            Laging puwede ng admin ang "Manage permissions" (hindi ma-lock out).
 *
 *            VIEW AS: makikita ng admin ang system na parang ibang role
 *            (perm_view_as_set). Lahat ng module ay parang naka-ON habang
 *            nagpe-preview, pero hindi lalampas sa tunay na kaya ng admin.
 *
 *  GAMIT   : require_once __DIR__ . '/permissions.php';   (shared/helpers)
 *            perm_schema($conn);                         -> gawa ng tables
 *            perm_effective($conn, $userId)              -> lahat ng key + dahilan
 *            itsm_can($conn, 'purch.create', $userId)    -> true / false (raw)
 *            perm_allowed($conn, 'creds.edit', $isAdmin) -> may switch + lumang patakaran
 *            perm_require($conn, 'creds.edit', $isAdmin) -> 403 JSON kapag bawal
 *            perm_page_lock('creds.view')                -> HTML ng "no permission"
 *            perm_boot_script($conn)                     -> <script> para sa perm_gate.js
 *
 *  DATA    : perm_rule_tb   (scope, scope_key, perm_key, effect)
 *            perm_preset_tb (mga preset na sine-save ng admin)
 *            perm_subject_tb (department / position na idinagdag sa page,
 *                             kahit wala pang user na may ganoong pangalan)
 *            perm_order_tb  (hierarchy ng positions: rank_no 1 = pinakamataas)
 *            perm_user_role_tb (dagdag na roles ng user)
 *            system_settings perm_enforced_modules, perm_viewas_<user_id>
 *            user_tb        (position, department ng user)
 *            Catalog: shared/config/permissions.php
 *
 *  OUTPUT  : Mga function lang.
 * ============================================================================
 */
require_once __DIR__ . '/../config/permissions.php';

if (!function_exists('perm_schema')) {

    /* Blangko / "N/A" na position o department: hindi grupo */
    function perm_is_blank_group(string $name): bool
    {
        $n = strtolower(trim($name));
        return $n === '' || $n === 'n/a' || $n === 'na' || $n === '-' || $n === 'none';
    }

    /*
     * ------------------------------------------------------------------------
     *  perm_schema()  -> gawa ng tables (isang beses; walang binubura)
     * ------------------------------------------------------------------------
     */
    function perm_schema(mysqli $conn): bool
    {
        static $ok = null;
        if ($ok !== null) return $ok;
        $conn->query("CREATE TABLE IF NOT EXISTS `perm_rule_tb` (
                `rule_id`    INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `scope`      VARCHAR(12)  NOT NULL,              -- department | position | user
                `scope_key`  VARCHAR(150) NOT NULL,              -- pangalan ng dept / position, o user_id
                `perm_key`   VARCHAR(60)  NOT NULL,
                `effect`     TINYINT(1)   NOT NULL,              -- 1 = allow, 0 = deny
                `updated_by` INT          NULL,
                `updated_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`rule_id`),
                UNIQUE KEY `uq_rule` (`scope`, `scope_key`, `perm_key`),
                KEY `idx_subject` (`scope`, `scope_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        $conn->query("CREATE TABLE IF NOT EXISTS `perm_preset_tb` (
                `preset_id`   INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `name`        VARCHAR(80)  NOT NULL,
                `description` VARCHAR(255) NOT NULL DEFAULT '',
                `perms`       TEXT         NOT NULL,             -- JSON: listahan ng key (Allow)
                `created_by`  INT          NULL,
                `created_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`preset_id`),
                UNIQUE KEY `uq_preset_name` (`name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        // Mga department / position na idinagdag sa Permissions page (kahit wala pang user)
        $conn->query("CREATE TABLE IF NOT EXISTS `perm_subject_tb` (
                `subject_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `scope`      VARCHAR(12)  NOT NULL,              -- department | position
                `name`       VARCHAR(150) NOT NULL,
                `created_by` INT          NULL,
                `created_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`subject_id`),
                UNIQUE KEY `uq_subject` (`scope`, `name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        // Hierarchy ng positions (1 = pinakamataas). Wala rito = nasa ibaba (A-Z)
        $conn->query("CREATE TABLE IF NOT EXISTS `perm_order_tb` (
                `scope`      VARCHAR(12)  NOT NULL,              -- position
                `name_key`   VARCHAR(150) NOT NULL,              -- LOWER(TRIM(pangalan))
                `name`       VARCHAR(150) NOT NULL,
                `rank_no`    INT UNSIGNED NOT NULL,
                `updated_by` INT          NULL,
                `updated_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`scope`, `name_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        // Dagdag na roles (position) ng user, bukod sa position sa account niya
        $conn->query("CREATE TABLE IF NOT EXISTS `perm_user_role_tb` (
                `user_id`    INT          NOT NULL,
                `role_name`  VARCHAR(150) NOT NULL,
                `created_by` INT          NULL,
                `created_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`user_id`, `role_name`),
                KEY `idx_role` (`role_name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        // Dagdag na departments ng user (para sa permissions lang; hindi binabago ang user_tb)
        $conn->query("CREATE TABLE IF NOT EXISTS `perm_user_dept_tb` (
                `user_id`    INT          NOT NULL,
                `dept_name`  VARCHAR(150) NOT NULL,
                `created_by` INT          NULL,
                `created_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`user_id`, `dept_name`),
                KEY `idx_dept` (`dept_name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        // Groups ng positions (pag-aayos lang; nasa itaas ng hierarchy ang mga miyembro)
        $conn->query("CREATE TABLE IF NOT EXISTS `perm_group_tb` (
                `group_id`   INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `name`       VARCHAR(100) NOT NULL,
                `rank_no`    INT UNSIGNED NOT NULL DEFAULT 0,
                `created_by` INT          NULL,
                `created_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`group_id`),
                UNIQUE KEY `uq_group_name` (`name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        $conn->query("CREATE TABLE IF NOT EXISTS `perm_group_member_tb` (
                `name_key`   VARCHAR(150) NOT NULL,              -- LOWER(TRIM(position))
                `group_id`   INT UNSIGNED NOT NULL,
                PRIMARY KEY (`name_key`),
                KEY `idx_group` (`group_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        $r1 = $conn->query("SHOW TABLES LIKE 'perm_rule_tb'");
        $r2 = $conn->query("SHOW TABLES LIKE 'perm_preset_tb'");
        $ok = $r1 && $r1->num_rows > 0 && $r2 && $r2->num_rows > 0;
        if (!$ok && function_exists('log_system')) {
            log_system('error', 'perm_schema', 'Permission tables unavailable: ' . $conn->error, [], 'permissions', true);
        }
        return $ok;
    }

    /*
     * ------------------------------------------------------------------------
     *  HIERARCHY NG POSITIONS + DAGDAG NA ROLES
     * ------------------------------------------------------------------------
     *  ANO ITO : Parang roles sa Discord. Ang user ay may position sa account
     *            niya + puwedeng dagdag na roles (ibang position). Kapag
     *            magkasalungat ang mga role, ang MAS MATAAS sa hierarchy na
     *            may setting (✓ o ✕) ang nasusunod.
     *  DATA    : perm_order_tb (rank_no: 1 = pinakamataas), perm_user_role_tb
     * ------------------------------------------------------------------------
     */

    /*
     * [lower(name) => rank]  (1 = pinakamataas; wala = nasa ibaba)
     * Positions: ang nasa group ay laging nauuna (ayos ng group, saka ayos sa loob),
     * saka ang walang group (ayos sa perm_order_tb).
     */
    function perm_rank_map(mysqli $conn, string $scope = 'position', bool $fresh = false): array
    {
        static $cache = [];
        if (isset($cache[$scope]) && !$fresh) return $cache[$scope];
        $raw = [];
        if (perm_schema($conn)) {
            $st = $conn->prepare('SELECT name_key, rank_no FROM perm_order_tb WHERE scope = ?');
            if ($st && $st->bind_param('s', $scope) && $st->execute()) {
                foreach ($st->get_result()->fetch_all() as [$k, $r]) $raw[$k] = (int) $r;
                $st->close();
            }
        }
        if ($scope !== 'position') return $cache[$scope] = $raw;
        $grp = perm_group_of($conn, $fresh);                           // [name_key => group rank]
        $keys = array_unique(array_merge(array_keys($raw), array_keys($grp)));
        usort($keys, static fn($a, $b) =>
            (($grp[$a] ?? PHP_INT_MAX) <=> ($grp[$b] ?? PHP_INT_MAX))
            ?: (($raw[$a] ?? PHP_INT_MAX) <=> ($raw[$b] ?? PHP_INT_MAX))
            ?: strcmp($a, $b));
        $out = [];
        foreach ($keys as $i => $k) $out[$k] = $i + 1;
        return $cache[$scope] = $out;
    }

    /* Group ng bawat position: [name_key => rank ng group] (wala = walang group) */
    function perm_group_of(mysqli $conn, bool $fresh = false): array
    {
        static $cache = null;
        if ($cache !== null && !$fresh) return $cache;
        $cache = [];
        $res = $conn->query('SELECT m.name_key, g.rank_no, g.group_id FROM perm_group_member_tb m JOIN perm_group_tb g ON g.group_id = m.group_id');
        while ($res && $r = $res->fetch_row()) $cache[$r[0]] = (int) $r[1] * 100000 + (int) $r[2];   // pantay na rank: ayon sa id
        return $cache;
    }

    /* Mga group (ayon sa ayos): [ ['id', 'name', 'rank', 'members' => [name_key...]], ... ] */
    function perm_groups(mysqli $conn): array
    {
        $out = [];
        if (!perm_schema($conn)) return $out;
        $res = $conn->query('SELECT group_id, name, rank_no FROM perm_group_tb ORDER BY rank_no, group_id');
        while ($res && $r = $res->fetch_assoc()) $out[(int) $r['group_id']] = ['id' => (int) $r['group_id'], 'name' => (string) $r['name'], 'rank' => (int) $r['rank_no'], 'members' => []];
        $res = $conn->query('SELECT name_key, group_id FROM perm_group_member_tb');
        while ($res && $r = $res->fetch_row()) if (isset($out[(int) $r[1]])) $out[(int) $r[1]]['members'][] = $r[0];
        return array_values($out);
    }

    /* Ayusin ang mga pangalan ayon sa hierarchy (walang rank = sa ibaba, A-Z) */
    function perm_sort_by_rank(mysqli $conn, array $names, string $scope = 'position'): array
    {
        $rank = perm_rank_map($conn, $scope);
        usort($names, static function ($a, $b) use ($rank) {
            $ra = $rank[strtolower(trim($a))] ?? PHP_INT_MAX;
            $rb = $rank[strtolower(trim($b))] ?? PHP_INT_MAX;
            return ($ra <=> $rb) ?: strcasecmp($a, $b);
        });
        return $names;
    }

    /*
     *  perm_user_roles()  -> lahat ng role ng user, ayon sa hierarchy
     *  OUTPUT : [ ['name' => 'Sales Engineer', 'primary' => true, 'rank' => 2|null], ... ]
     *           primary = position sa account ng user; ang iba ay dagdag na role
     */
    function perm_user_roles(mysqli $conn, int $userId, string $primary): array
    {
        $names = [];
        $extra = [];
        if (!perm_is_blank_group($primary)) $names[strtolower(trim($primary))] = trim($primary);
        $st = $conn->prepare('SELECT TRIM(role_name) FROM perm_user_role_tb WHERE user_id = ?');
        if ($st && $st->bind_param('i', $userId) && $st->execute()) {
            foreach ($st->get_result()->fetch_all() as [$n]) {
                $lk = strtolower((string) $n);
                if (perm_is_blank_group((string) $n) || isset($names[$lk])) continue;
                $names[$lk] = $n;
                $extra[$lk] = true;
            }
            $st->close();
        }
        return perm_role_list($conn, array_values($names), $extra);
    }

    /*
     *  perm_user_depts()  -> lahat ng department ng user (account + dagdag)
     *  OUTPUT : ['IT Department', 'Purchasing', ...]  (account muna)
     */
    function perm_user_depts(mysqli $conn, int $userId, string $primary): array
    {
        $out = [];
        if (!perm_is_blank_group($primary)) $out[strtolower(trim($primary))] = trim($primary);
        $st = $conn->prepare('SELECT TRIM(dept_name) FROM perm_user_dept_tb WHERE user_id = ? ORDER BY dept_name');
        if ($st && $st->bind_param('i', $userId) && $st->execute()) {
            foreach ($st->get_result()->fetch_all() as [$n]) {
                if (!perm_is_blank_group((string) $n)) $out[strtolower($n)] ??= $n;
            }
            $st->close();
        }
        return array_values($out);
    }

    /* Listahan ng role na may rank (para sa user o sa "View as") */
    function perm_role_list(mysqli $conn, array $names, array $extra = []): array
    {
        $rank = perm_rank_map($conn);
        $out = [];
        foreach (perm_sort_by_rank($conn, $names) as $n) {
            $lk = strtolower(trim($n));
            $out[] = ['name' => trim($n), 'primary' => !isset($extra[$lk]), 'rank' => $rank[$lk] ?? null];
        }
        return $out;
    }

    /* Rules ng isang scope para sa ilang pangalan: [lower(name) => [key => bool]] */
    function perm_rules_for(mysqli $conn, string $scope, array $names): array
    {
        $names = array_values(array_unique(array_filter(array_map('trim', array_map('strval', $names)),
                    static fn($n) => $n !== '' && !perm_is_blank_group($n))));
        if (!$names) return [];
        $in = implode(',', array_fill(0, count($names), '?'));
        $st = $conn->prepare("SELECT LOWER(TRIM(scope_key)) k, perm_key, effect FROM perm_rule_tb WHERE scope = ? AND TRIM(scope_key) IN ($in)");
        $params = array_merge([$scope], $names);
        $out = [];
        if ($st && $st->bind_param(str_repeat('s', count($params)), ...$params) && $st->execute()) {
            foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) $out[$r['k']][$r['perm_key']] = (int) $r['effect'] === 1;
            $st->close();
        }
        return $out;
    }

    /*
     * ------------------------------------------------------------------------
     *  perm_chain()  -> pagkakasunod ng pagsuri (pinakamalapit muna)
     * ------------------------------------------------------------------------
     *  DATA   : $userId (0 = walang User level), $roles = galing perm_user_roles()
     *           o perm_role_list() (naka-ayos na ayon sa hierarchy), $dept
     *  OUTPUT : [ [source, label, [key => bool]], ... ]
     *           User -> Position (taas pababa) -> Department
     * ------------------------------------------------------------------------
     */
    function perm_chain(mysqli $conn, int $userId, string $userName, array $roles, $dept): array
    {
        $chain = [];
        if ($userId > 0) {
            $ur = perm_rules_for($conn, 'user', [(string) $userId]);
            $chain[] = ['user', 'User: ' . $userName, $ur[(string) $userId] ?? []];
        }
        $rr = perm_rules_for($conn, 'position', array_column($roles, 'name'));
        $n  = count($roles);
        foreach ($roles as $i => $r) {
            $label = 'Position: ' . $r['name'];
            if ($n > 1) $label .= ' (role ' . ($i + 1) . ' of ' . $n . ($r['primary'] ? '' : ', assigned') . ')';
            $chain[] = ['position', $label, $rr[strtolower($r['name'])] ?? []];
        }
        // Department: isa o marami (Allow lang, kaya kahit alin ang mag-allow)
        $depts = array_values(array_filter(array_map('trim', (array) $dept), static fn($d) => !perm_is_blank_group((string) $d)));
        if ($depts) {
            $dr = perm_rules_for($conn, 'department', $depts);
            $nd = count($depts);
            foreach ($depts as $i => $d) {
                $chain[] = ['department', 'Department: ' . $d . ($nd > 1 && $i > 0 ? ' (assigned)' : ''), $dr[strtolower($d)] ?? []];
            }
        }
        // @default: para sa lahat (huling bagsakan kapag walang setting sa itaas)
        $chain[] = ['default', 'Default (@default)', perm_default_rules($conn)];
        return $chain;
    }

    /* Mga setting ng @default: [key => true] (Allow lang) */
    function perm_default_rules(mysqli $conn): array
    {
        static $cache = null;
        if ($cache !== null) return $cache;
        $cache = [];
        $res = $conn->query("SELECT perm_key FROM perm_rule_tb WHERE scope = 'default' AND effect = 1");
        while ($res && $r = $res->fetch_row()) $cache[$r[0]] = true;
        return $cache;
    }

    /* Resulta ng isang key mula sa chain */
    function perm_decide(string $key, array $chain): array
    {
        foreach ($chain as [$src, $label, $rules]) {
            if (array_key_exists($key, $rules)) return ['allow' => $rules[$key], 'source' => $src, 'from' => $label];
        }
        return ['allow' => false, 'source' => 'none', 'from' => 'Not set anywhere'];
    }

    /* Lahat ng key mula sa chain */
    function perm_decide_all(array $chain): array
    {
        $perms = [];
        foreach (array_keys(perm_keys()) as $key) $perms[$key] = perm_decide($key, $chain);
        return $perms;
    }

    /*
     * ------------------------------------------------------------------------
     *  perm_effective()  -> resulta ng bawat key para sa isang user
     * ------------------------------------------------------------------------
     *  OUTPUT : null kapag walang ganoong user; kung hindi:
     *           [ 'user' => [id, name, position, department, roles, ...],
     *             'perms' => [ key => ['allow' => bool,
     *                                  'source' => user|position|department|none,
     *                                  'from' => "Position: Sales Engineer"] ] ]
     * ------------------------------------------------------------------------
     */
    function perm_effective(mysqli $conn, int $userId): ?array
    {
        if ($userId <= 0 || !perm_schema($conn)) return null;
        $st = $conn->prepare('SELECT user_id, fullname, TRIM(position) AS position, TRIM(department) AS department,
                                     company, user_type, is_active FROM user_tb WHERE user_id = ?');
        $st->bind_param('i', $userId);
        $st->execute();
        $u = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$u) return null;

        $pos   = perm_is_blank_group((string) $u['position'])   ? '' : (string) $u['position'];
        $dept  = perm_is_blank_group((string) $u['department']) ? '' : (string) $u['department'];
        $name  = trim((string) $u['fullname']);
        $roles = perm_user_roles($conn, $userId, $pos);
        $depts = perm_user_depts($conn, $userId, $dept);
        $perms = perm_decide_all(perm_chain($conn, $userId, $name, $roles, $depts));

        return ['user' => [
                    'id' => (int) $u['user_id'], 'name' => $name,
                    'position' => (string) $u['position'], 'department' => (string) $u['department'],
                    'position_used' => $pos !== '', 'department_used' => $dept !== '',
                    'roles' => $roles, 'departments' => $depts,
                    'company' => (string) $u['company'], 'user_type' => (string) $u['user_type'],
                    'is_active' => (int) $u['is_active'] === 1,
                ], 'perms' => $perms];
    }

    /*
     * ------------------------------------------------------------------------
     *  itsm_can()  -> puwede ba ng user ang action na ito? (raw; walang switch)
     * ------------------------------------------------------------------------
     *  GAMIT  : itsm_can($conn, 'purch.create')            (user na naka-login)
     *           itsm_can($conn, 'purch.create', 25)
     *  OUTPUT : bool (hindi kilalang key = false). Naka-cache bawat request.
     *           Sa mga page, perm_allowed() ang gamitin (may switch + View as).
     * ------------------------------------------------------------------------
     */
    function itsm_can(mysqli $conn, string $key, ?int $userId = null): bool
    {
        static $cache = [];
        $userId = $userId ?? (int) ($_SESSION['user_id'] ?? 0);
        // "View as" na POV na may piniling positions / departments: iyon ang gamitin
        $ov = perm_session_override();
        if ($ov && $userId === (int) ($_SESSION['user_id'] ?? 0)) {
            if (!isset($cache['ov'])) $cache['ov'] = ['perms' => perm_override_perms($conn, $ov)];
            return (bool) ($cache['ov']['perms'][$key]['allow'] ?? false);
        }
        if (!isset($cache[$userId])) {
            $cache[$userId] = perm_effective($conn, $userId);
        }
        return (bool) ($cache[$userId]['perms'][$key]['allow'] ?? false);
    }

    /*
     * POV override (shared/helpers/impersonate.php): $_SESSION['imp']['override'] =
     *   ['user' => id|0, 'user_name' => '', 'roles' => [...], 'departments' => [...]]
     * Pagkakasunod: User (kung may user) -> Positions (hierarchy) -> Departments.
     */
    function perm_session_override(): ?array
    {
        $o = $_SESSION['imp']['override'] ?? null;
        return is_array($o) ? $o : null;
    }
    function perm_override_perms(mysqli $conn, array $o): array
    {
        if (!perm_schema($conn)) return [];
        $roles = perm_role_list($conn, array_values(array_filter((array) ($o['roles'] ?? []), 'is_string')),
                                array_flip(array_map('strtolower', (array) ($o['extra'] ?? []))));
        return perm_decide_all(perm_chain($conn, (int) ($o['user'] ?? 0), (string) ($o['user_name'] ?? ''), $roles, (array) ($o['departments'] ?? [])));
    }


    /* ========================================================================
     *  PAGPAPATUPAD
     * ====================================================================== */

    /* Module id ng isang key (hal. 'creds.edit' -> 'credentials') */
    function perm_module_of(string $key): string
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach (perm_catalog() as $portal) {
                foreach ($portal['modules'] as $mid => $mod) {
                    foreach (array_keys($mod['actions']) as $k) $map[$k] = $mid;
                }
            }
        }
        return $map[$key] ?? '';
    }

    /* Portal ng isang key ('user' | 'admin') */
    function perm_portal_of(string $key): string
    {
        foreach (perm_catalog() as $pid => $portal) {
            foreach ($portal['modules'] as $mod) if (isset($mod['actions'][$key])) return (string) $pid;
        }
        return '';
    }

    /*
     * ------------------------------------------------------------------------
     *  perm_settings()  -> mga switch + "View as" ng naka-login (isang query)
     * ------------------------------------------------------------------------
     *  DATA   : system_settings: perm_enforced_modules, perm_viewas_<user_id>
     *  OUTPUT : ['enforced' => [module ids], 'viewas' => null | [...]]
     * ------------------------------------------------------------------------
     */
    function perm_settings(mysqli $conn, bool $fresh = false): array
    {
        static $s = null;
        if ($s !== null && !$fresh) return $s;
        $s   = ['enforced' => [], 'viewas' => null];
        $uid = (int) ($_SESSION['user_id'] ?? 0);
        $vk  = 'perm_viewas_' . $uid;
        $st  = $conn->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('perm_enforced_modules', ?)");
        if ($st && $st->bind_param('s', $vk) && $st->execute()) {
            foreach ($st->get_result()->fetch_all() as [$k, $v]) {
                if ($k === 'perm_enforced_modules') {
                    $s['enforced'] = array_values(array_filter((array) json_decode((string) $v, true), 'is_string'));
                } elseif ($uid > 0) {
                    $va = json_decode((string) $v, true);
                    if (is_array($va) && (int) ($va['exp'] ?? 0) > time()) $s['viewas'] = $va;
                }
            }
            $st->close();
        }
        return $s;
    }

    /* Mga module na TALAGANG naka-ON (hindi apektado ng "View as") */
    function perm_enforced_real(mysqli $conn, bool $fresh = false): array
    {
        return perm_settings($conn, $fresh)['enforced'];
    }

    /* Lahat ng module id */
    function perm_all_modules(): array
    {
        $ids = [];
        foreach (perm_catalog() as $portal) foreach (array_keys($portal['modules']) as $mid) $ids[] = $mid;
        return $ids;
    }

    /* Mga module na naka-ON. Habang "View as": LAHAT (preview na parang naka-ON) */
    function perm_enforced(mysqli $conn, bool $fresh = false): array
    {
        $s = perm_settings($conn, $fresh);
        return $s['viewas'] ? perm_all_modules() : $s['enforced'];
    }

    function perm_set_enforced(mysqli $conn, array $mods): bool
    {
        $valid = array_flip(perm_all_modules());
        $mods = array_values(array_unique(array_filter($mods, static fn($m) => is_string($m) && isset($valid[$m]))));
        $j  = json_encode($mods);
        $st = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('perm_enforced_modules', ?)
                              ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $ok = $st && $st->bind_param('s', $j) && $st->execute();
        if ($st) $st->close();
        perm_settings($conn, true);
        return (bool) $ok;
    }

    function perm_is_enforced(mysqli $conn, string $key): bool
    {
        $mod = perm_module_of($key);
        return $mod !== '' && in_array($mod, perm_enforced($conn), true);
    }

    /*
     * ------------------------------------------------------------------------
     *  VIEW AS ROLE (parang "View server as role" ng Discord)
     * ------------------------------------------------------------------------
     *  ANO ITO : Makikita ng admin ang system na parang siya ay may ibang
     *            role(s) / department / user. Permissions LANG ang ginagaya:
     *              - lahat ng module ay parang naka-ON (preview)
     *              - hindi lalampas sa tunay na kaya ng admin (AND)
     *              - ang data (hal. "sariling request") ay sa admin pa rin
     *              - laging puwede ang "Manage permissions" ng admin at ang Exit
     *  DATA    : system_settings perm_viewas_<user_id> =
     *              { roles: [..], department: "", user: 0, user_name: "",
     *                label: "", exp: unix time }   (4 oras)
     *            Naka-key sa user_id kaya gumagana sa dalawang portal.
     * ------------------------------------------------------------------------
     */
    function perm_view_as(mysqli $conn): ?array
    {
        return perm_settings($conn)['viewas'];
    }

    /* Resulta ng bawat key para sa ginagayang role combo */
    function perm_view_as_perms(mysqli $conn): array
    {
        static $cache = null;
        if ($cache !== null) return $cache;
        $va = perm_view_as($conn);
        if (!$va || !perm_schema($conn)) return $cache = [];
        $roles = perm_role_list($conn, array_values(array_filter((array) ($va['roles'] ?? []), 'is_string')), array_flip(array_map('strtolower', (array) ($va['extra'] ?? []))));
        return $cache = perm_decide_all(perm_chain($conn, (int) ($va['user'] ?? 0), (string) ($va['user_name'] ?? ''), $roles, !empty($va['departments']) ? (array) $va['departments'] : (string) ($va['department'] ?? '')));
    }

    /* Simulan / ihinto ang "View as" (null = ihinto). OUTPUT: bool */
    function perm_view_as_set(mysqli $conn, ?array $spec): bool
    {
        $uid = (int) ($_SESSION['user_id'] ?? 0);
        if ($uid <= 0) return false;
        $k = 'perm_viewas_' . $uid;
        if ($spec === null) {
            $st = $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?');
            $ok = $st && $st->bind_param('s', $k) && $st->execute();
        } else {
            $spec['exp'] = time() + 4 * 3600;
            $j  = json_encode($spec, JSON_UNESCAPED_UNICODE);
            $st = $conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)
                                  ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
            $ok = $st && $st->bind_param('ss', $k, $j) && $st->execute();
        }
        if ($st) $st->close();
        perm_settings($conn, true);
        return (bool) $ok;
    }

    /* Tunay na sagot (walang "View as") */
    function perm_allowed_real(mysqli $conn, string $key, bool $legacy = true): bool
    {
        $mod = perm_module_of($key);
        if ($mod === '' || !in_array($mod, perm_enforced_real($conn), true)) return $legacy;
        if ($key === 'perms.manage' && ($_SESSION['user_type'] ?? '') === 'admin') return true;   // hindi ma-lock out
        return itsm_can($conn, $key);
    }

    /*
     * ------------------------------------------------------------------------
     *  perm_allowed()  -> ANG gamitin sa mga page at endpoint
     * ------------------------------------------------------------------------
     *  DATA   : $legacy = ang patakaran NGAYON (hal. $isAdmin, o true kapag
     *           lahat ay puwede). Ito ang sagot kapag naka-OFF ang module.
     *           Habang "View as": tunay na sagot AT sagot ng ginagayang role.
     *  OUTPUT : bool
     * ------------------------------------------------------------------------
     */
    function perm_allowed(mysqli $conn, string $key, bool $legacy = true): bool
    {
        $real = perm_allowed_real($conn, $key, $legacy);
        if (!perm_view_as($conn) || perm_module_of($key) === '') return $real;
        if ($key === 'perms.manage' && ($_SESSION['user_type'] ?? '') === 'admin') return true;   // laging makakabalik
        return $real && !empty(perm_view_as_perms($conn)[$key]['allow']);                      // hindi lalampas sa tunay
    }

    /* "You don't have permission to add credentials." */
    function perm_denied_message(string $key, bool $view = false): string
    {
        $cat = perm_catalog();
        foreach ($cat as $portal) {
            foreach ($portal['modules'] as $mod) {
                if (isset($mod['actions'][$key])) {
                    $a = $mod['actions'][$key];
                    return "You don't have permission to " . ($view ? 'view this' : 'do this')
                         . ' (' . $mod['label'] . ': ' . $a[0] . '). Ask your administrator if you need access.';
                }
            }
        }
        return "You don't have permission to do this.";
    }

    /*
     * ------------------------------------------------------------------------
     *  perm_require()  -> harang sa AJAX / POST (403 JSON) kapag bawal
     * ------------------------------------------------------------------------
     */
    function perm_require(mysqli $conn, string $key, bool $legacy = true): void
    {
        if (perm_allowed($conn, $key, $legacy)) return;
        if (function_exists('log_activity')) {
            log_activity('access_denied', 'permissions', 'was blocked (no permission): ' . (perm_keys()[$key] ?? $key), ['perm' => $key], 'warning');
        }
        if (!headers_sent()) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        $msg = perm_denied_message($key);
        echo json_encode(['success' => false, 'message' => $msg, 'error' => $msg, 'perm' => $key, 'no_permission' => true]);
        exit;
    }

    /*
     * ------------------------------------------------------------------------
     *  perm_page_lock()  -> HTML kapag bawal TINGNAN ang isang page / bahagi
     * ------------------------------------------------------------------------
     *  ANO ITO : Malabong "skeleton" (walang totoong data) + mensahe.
     *  OUTPUT : HTML string
     * ------------------------------------------------------------------------
     */
    function perm_page_lock(string $key, string $title = ''): string
    {
        $e = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $rows = '';
        for ($i = 0; $i < 7; $i++) {
            $rows .= '<div class="perm-skel-row"><span style="width:' . (18 + ($i * 7) % 20) . '%"></span><span style="width:' . (30 + ($i * 13) % 25) . '%"></span><span style="width:' . (12 + ($i * 5) % 12) . '%"></span></div>';
        }
        return '<div class="perm-lock-page" role="alert">'
             . '<div class="perm-skel" aria-hidden="true"><div class="perm-skel-head"></div>' . $rows . '</div>'
             . '<div class="perm-lock-card"><span class="perm-lock-ico"><i class="bi bi-lock-fill"></i></span>'
             . '<h5>You don\'t have permission to view this' . ($title !== '' ? ' ' . $e($title) : '') . '</h5>'
             . '<p>' . $e(perm_denied_message($key, true)) . '</p></div></div>';
    }

    /*
     * ------------------------------------------------------------------------
     *  perm_section_lock()  -> maliit na "no permission" para sa ISANG bahagi
     *                          ng page (hal. Users graphs sa Dashboard)
     * ------------------------------------------------------------------------
     */
    function perm_section_lock(string $key, string $title): string
    {
        $e = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
        return '<div class="perm-lock-section" role="note"><span class="perm-lock-ico"><i class="bi bi-lock-fill"></i></span>'
             . '<div><b>' . $e($title) . '</b><small>' . $e(perm_denied_message($key, true)) . '</small></div></div>';
    }

    /*
     * ------------------------------------------------------------------------
     *  perm_boot_script()  -> <script> para sa assets/js/perm_gate.js
     * ------------------------------------------------------------------------
     *  OUTPUT : window.ITSM_PERM_DENY = { key: "mensahe", ... }  (mga BAWAL lang,
     *           sa mga module na naka-ON). Walang laman = lahat gaya ng dati.
     * ------------------------------------------------------------------------
     */
    function perm_boot_script(mysqli $conn): string
    {
        $deny = [];
        // Isang SELECT lang kapag walang naka-ON (walang CREATE TABLE sa bawat page)
        if (!empty($_SESSION['user_id']) && perm_enforced($conn) && perm_schema($conn)) {
            foreach (array_keys(perm_keys()) as $k) {
                if (perm_is_enforced($conn, $k) && !perm_allowed($conn, $k, true)) {
                    $deny[$k] = perm_denied_message($k, perm_type($k) === 'view');
                }
            }
            // "View as": ipakita kung ano talaga ang makikita ng ginagaya. Ang
            // "Manage permissions" ng admin ay bukas pa rin sa server (Change / Exit
            // sa lilang bar), pero nakatago sa sidebar kapag wala sa ginagaya.
            if (perm_view_as($conn) && empty(perm_view_as_perms($conn)['perms.manage']['allow'])) {
                $deny['perms.manage'] = perm_denied_message('perms.manage');
            }
        }
        $f   = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
        // Sidebar: itago agad (bago pa tumakbo ang perm_gate.js) ang link na bawal
        $css = '';
        foreach (array_keys($deny) as $k) {
            if (preg_match('/^[a-z0-9_.]+$/', $k)) $css .= '#sidebar a[data-perm="' . $k . '"]{display:none!important}';
        }
        $out = ($css !== '' ? '<style id="permSidebarHide">' . $css . '</style>' : '')
             . '<script>window.ITSM_PERM_DENY = ' . json_encode((object) $deny, $f) . ';';
        // "View as" na tunay na POV (session ng ibang user, read-only)
        if (!empty($_SESSION['imp']['by'])) {
            $out .= 'window.ITSM_PERM_VIEWAS = ' . json_encode([
                'label'   => (string) ($_SESSION['imp']['target_name'] ?? 'user'),
                'switch'  => ($_SESSION['imp']['by_type'] ?? '') === 'admin',
                'minutes' => max(1, (int) ceil(((int) $_SESSION['imp']['exp'] - time()) / 60)),
                'admin'   => false,
                'pov'     => true,
                'denied'  => count(array_filter(array_keys($deny), static fn($k) => perm_portal_of($k) === (defined('ITSM_PORTAL') ? ITSM_PORTAL : ''))),
            ], $f) . ';';
            return $out . '</script>';
        }
        // "View as" banner (assets/js/perm_gate.js)
        $va = !empty($_SESSION['user_id']) ? perm_view_as($conn) : null;
        if ($va) {
            $out .= 'window.ITSM_PERM_VIEWAS = ' . json_encode([
                'label'   => (string) ($va['label'] ?? 'a role'),
                'minutes' => max(1, (int) ceil(((int) $va['exp'] - time()) / 60)),
                'admin'   => defined('ITSM_PORTAL') && ITSM_PORTAL === 'admin',
                'denied'  => count(array_filter(array_keys($deny), static fn($k) => perm_portal_of($k) === (defined('ITSM_PORTAL') ? ITSM_PORTAL : ''))),
            ], $f) . ';';
        }
        return $out . '</script>';
    }

    /* data-perm na attribute para sa HTML: <button <?= perm_attr('creds.edit') ?>> */
    function perm_attr(string $keys, string $mode = ''): string
    {
        return 'data-perm="' . htmlspecialchars($keys, ENT_QUOTES) . '"' . ($mode !== '' ? ' data-perm-mode="' . htmlspecialchars($mode, ENT_QUOTES) . '"' : '');
    }

    /*
     * ------------------------------------------------------------------------
     *  perm_impact()  -> ilang aktibong user ang puwede / hindi sa bawat key
     *                    ng module (para sa babala bago i-ON)
     * ------------------------------------------------------------------------
     */
    function perm_impact(mysqli $conn, string $moduleId): array
    {
        $keys = [];
        $portalOf = '';
        foreach (perm_catalog() as $pid => $portal) {
            if (isset($portal['modules'][$moduleId])) { $keys = array_keys($portal['modules'][$moduleId]['actions']); $portalOf = $pid; }
        }
        if (!$keys) return [];
        $where = $portalOf === 'admin' ? "AND user_type IN ('admin','agent','manager')" : '';
        $users = $conn->query("SELECT user_id, TRIM(position) p, TRIM(department) d FROM user_tb WHERE is_active = 1 $where")->fetch_all(MYSQLI_ASSOC);
        $rules = ['user' => [], 'position' => [], 'department' => [], 'default' => []];
        $in = "'" . implode("','", array_map([$conn, 'real_escape_string'], $keys)) . "'";
        $res = $conn->query("SELECT scope, LOWER(TRIM(scope_key)) k, perm_key, effect FROM perm_rule_tb WHERE perm_key IN ($in)");
        while ($res && $r = $res->fetch_assoc()) $rules[$r['scope']][$r['k']][$r['perm_key']] = (int) $r['effect'] === 1;
        // Dagdag na roles ng bawat user + hierarchy (pareho ng perm_chain())
        $extra = [];
        $res = $conn->query('SELECT user_id, LOWER(TRIM(role_name)) r FROM perm_user_role_tb');
        while ($res && $r = $res->fetch_assoc()) $extra[(int) $r['user_id']][] = $r['r'];
        $xdept = [];
        $res = $conn->query('SELECT user_id, LOWER(TRIM(dept_name)) d FROM perm_user_dept_tb');
        while ($res && $r = $res->fetch_assoc()) $xdept[(int) $r['user_id']][] = $r['d'];
        $rank = perm_rank_map($conn);
        $byRank = static fn($a, $b) => (($rank[$a] ?? PHP_INT_MAX) <=> ($rank[$b] ?? PHP_INT_MAX)) ?: strcmp($a, $b);
        $out = [];
        foreach ($keys as $key) $out[$key] = ['allowed' => 0, 'denied' => 0];
        $me = (int) ($_SESSION['user_id'] ?? 0);
        $mine = [];
        foreach ($users as $u) {
            $uid   = (int) $u['user_id'];
            $roles = perm_is_blank_group((string) $u['p']) ? [] : [strtolower($u['p'])];
            foreach ($extra[$uid] ?? [] as $x) if (!perm_is_blank_group($x) && !in_array($x, $roles, true)) $roles[] = $x;
            usort($roles, $byRank);
            $lv = [['user', (string) $uid]];
            foreach ($roles as $x) $lv[] = ['position', $x];
            if (!perm_is_blank_group((string) $u['d'])) $lv[] = ['department', strtolower($u['d'])];
            foreach ($xdept[$uid] ?? [] as $x) if (!perm_is_blank_group($x)) $lv[] = ['department', $x];
            $lv[] = ['default', '@default'];
            foreach ($keys as $key) {
                $allow = false;
                foreach ($lv as [$scope, $k]) {
                    if (isset($rules[$scope][$k][$key])) { $allow = $rules[$scope][$k][$key]; break; }
                }
                $out[$key][$allow ? 'allowed' : 'denied']++;
                if ($uid === $me) $mine[$key] = $allow;
            }
        }
        return ['keys' => $out, 'users' => count($users), 'portal' => $portalOf, 'mine' => $mine];
    }
}
