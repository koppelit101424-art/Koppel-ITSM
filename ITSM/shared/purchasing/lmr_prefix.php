<?php
/*
 * ============================================================================
 *  PURCHASING LMR - PREFIX NG LMR NUMBER (shared: user + admin)
 * ============================================================================
 *  ANO ITO : Iisang lugar ng paggawa ng LMR number. Galing na sa database
 *            ang mga abbreviation (dati naka-hardcode sa add_request.php):
 *
 *              CMPY-DEPT-YYMM-XXXXX     hal.  KOP-SVC-2611-00012
 *              DEPT-YYMM-XXXXX          kapag naka-OFF ang "Include company"
 *
 *              CMPY  -> abbreviation ng company ng gumawa (kapag walang
 *                       naka-set: hindi isinasama)
 *              DEPT  -> abbreviation ng department; kapag may abbreviation
 *                       ang branch / area ng user (hal. Cebu -> CEB), iyon
 *                       ang gamit; kapag wala pareho -> "Default" (PURCH)
 *              YYMM  -> taon + buwan ngayon
 *              XXXXX -> susunod na numero para sa EKSAKTONG prefix na ito
 *                       (kaya bagong prefix = magsisimula sa 00001)
 *
 *  GAMIT   : require_once __DIR__ . '/lmr_prefix.php';
 *            $lmr = purch_next_lmr_no($conn, $company, $department, $area);
 *            echo $lmr['lmr_no'];                       // KOP-SVC-2611-00012
 *            purch_prefix_settings($conn);              // para sa Settings
 *
 *  DATA    : purch_lmr_prefix_tb (kusang ginagawa + nilalagyan ng dating
 *              hardcoded na value sa unang takbo)
 *            system_settings: purch_lmr_include_company ('1' / '0'),
 *                             purch_lmr_default_dept   (hal. 'PURCH')
 *            purch_request_tb.lmr_no (pang-hanap ng huling numero)
 *
 *  OUTPUT  : Mga function lang (walang output kapag in-include).
 * ============================================================================
 */

if (!function_exists('purch_prefix_table')) {

    /*
     * ------------------------------------------------------------------------
     *  purch_prefix_kinds()  -> mga uri ng abbreviation
     * ------------------------------------------------------------------------
     */
    function purch_prefix_kinds(): array
    {
        return ['company', 'department', 'area'];
    }

    /* Pang-tugma ng pangalan: "Purchasing " at "PURCHASING" = iisa */
    function purch_prefix_key(?string $name): string
    {
        return mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $name)), 'UTF-8');
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_prefix_clean()  -> ayusin at i-validate ang abbreviation
     * ------------------------------------------------------------------------
     *  DATA   : text na tinype (hal. " kop ")
     *  OUTPUT : "KOP"; '' kapag blangko; null kapag HINDI valid
     *           Valid: A-Z, 0-9 at "-" (hindi sa simula/dulo), hanggang 10.
     *           Bawal ang % at _ (wildcard sa LIKE ng paghahanap ng numero).
     * ------------------------------------------------------------------------
     */
    function purch_prefix_clean(?string $abbr): ?string
    {
        $abbr = strtoupper(trim((string) $abbr));
        if ($abbr === '') {
            return '';
        }
        return preg_match('/^[A-Z0-9](?:[A-Z0-9-]{0,8}[A-Z0-9])?$/', $abbr) ? $abbr : null;
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_prefix_seed()  -> dating hardcoded na abbreviation
     * ------------------------------------------------------------------------
     *  ANO ITO : Ang mga value ng add_request.php bago nagkaroon ng Settings.
     *            Gamit sa: (1) unang laman ng purch_lmr_prefix_tb, at
     *            (2) fallback kapag hindi mabasa ang table (hal. walang
     *            CREATE na karapatan ang DB user) - para hindi maging
     *            "PURCH" ang lahat ng bagong LMR number.
     *  OUTPUT : ['department' => ['Marketing' => 'MKTG', ...], 'area' => [...], 'company' => [...]]
     * ------------------------------------------------------------------------
     */
    function purch_prefix_seed(): array
    {
        return [
            'department' => [
                'Marketing' => 'MKTG', 'Sales' => 'SD', 'Service' => 'SVC', 'PDED' => 'PDED',
                'PDED OEM' => 'PDED', 'PDED Design' => 'PDED', 'Purchasing' => 'PUR',
                'Accounting' => 'ACTG', 'Accounting & Finance' => 'ACTG', 'Information Technology' => 'IT',
                'Human Resource' => 'HR', 'HR' => 'HR', 'Logistic' => 'LOGI', 'Warehouse' => 'LOGI',
                'Sucat Warehouse' => 'LOGI', 'Canlubang Warehouse' => 'LOGI', 'Import' => 'IMP',
                'QA/QC' => 'QA', 'Quality Assurance' => 'QA', 'Production' => 'PROD',
                'Credit & Collection' => 'CNC', 'Plant Engineering' => 'PE',
                'A/C Operations' => 'AC-OPS', 'A/C Sales' => 'AC-SLS', 'A/C Service' => 'AC-SVC', 'Engineering' => 'ENG',
                'Executive' => 'EXEC', 'Finance' => 'FIN', 'HEEC Accounting' => 'HACTG', 'HEEC Service' => 'HSVC',
                'Information Technology & Purchasing' => 'ITP', 'IT Department' => 'IT', 'I.T Department' => 'IT',
                'Koppel CS' => 'KCS', 'Koppel Service' => 'KSVC', 'Legal' => 'LGL', 'Operations' => 'OPS', 'Parts' => 'PRT',
                'Refrigeration' => 'REF', 'Testing & Commissioning' => 'TCOM', 'Traffic' => 'TRAF', 'Treasury' => 'TRSY', 'VRF' => 'VRF',
            ],
            'area' => [
                'Cebu' => 'CEB', 'Iloilo' => 'ILO', 'Davao' => 'DAV', 'CDO' => 'CDO',
                'Cagayan De Oro' => 'CDO', 'Tarlac' => 'TAR',
            ],
            // Dati: pangalan mismo ng affiliate ang prefix
            'company' => ['Koppel Inc.' => 'KOP', 'HEEC' => 'HEEC', 'HIMC' => 'HIMC', 'HI-AIRE' => 'HI-AIRE'],
        ];
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_prefix_table()  -> siguraduhing may table + default settings
     * ------------------------------------------------------------------------
     *  ANO ITO : Kapag WALA pa ang table: ginagawa ito at nilalagyan ng
     *            dating hardcoded na abbreviation, para pareho ang LMR number
     *            sa unang deploy. Isang beses lang bawat request.
     * ------------------------------------------------------------------------
     */
    function purch_prefix_table(mysqli $conn): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        $r = $conn->query("SHOW TABLES LIKE 'purch_lmr_prefix_tb'");
        if ($r && $r->num_rows === 0) {
            $ok = $conn->query("CREATE TABLE IF NOT EXISTS `purch_lmr_prefix_tb` (
                    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `kind`       VARCHAR(20)  NOT NULL,              -- company / department / area
                    `name_key`   VARCHAR(150) NOT NULL,              -- lowercase + trim (pang-tugma)
                    `name`       VARCHAR(150) NOT NULL,              -- pangalan na nakikita
                    `abbr`       VARCHAR(10)  NOT NULL,
                    `updated_by` INT          NULL,
                    `updated_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `kind_name` (`kind`, `name_key`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

            if ($ok) {
                $seed = purch_prefix_seed();
                $st = $conn->prepare('INSERT IGNORE INTO purch_lmr_prefix_tb (kind, name_key, name, abbr) VALUES (?, ?, ?, ?)');
                foreach ($seed as $kind => $list) {
                    foreach ($list as $name => $abbr) {
                        $key = purch_prefix_key($name);
                        $st->bind_param('ssss', $kind, $key, $name, $abbr);
                        $st->execute();
                    }
                }
                $st->close();
            } elseif (function_exists('log_system')) {
                log_system('error', 'purch_prefix_table', 'Could not create purch_lmr_prefix_tb: ' . $conn->error, [], 'purchasing', true);
            }
        }

        // Default na settings (hindi pinapalitan kapag mayroon na)
        $conn->query("INSERT IGNORE INTO system_settings (setting_key, setting_value) VALUES
                        ('purch_lmr_include_company', '1'),
                        ('purch_lmr_default_dept', 'PURCH')");
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_prefix_config()  -> toggle + default + lahat ng abbreviation
     * ------------------------------------------------------------------------
     *  OUTPUT : [
     *             'include_company' => true,
     *             'default_dept'    => 'PURCH',
     *             'map'             => ['department' => ['service' => 'SVC', ...], 'company' => [...], 'area' => [...]],
     *           ]
     * ------------------------------------------------------------------------
     */
    function purch_prefix_config(mysqli $conn): array
    {
        purch_prefix_table($conn);

        $cfg = ['include_company' => true, 'default_dept' => 'PURCH', 'map' => array_fill_keys(purch_prefix_kinds(), [])];

        $res = $conn->query("SELECT setting_key, setting_value FROM system_settings
                             WHERE setting_key IN ('purch_lmr_include_company', 'purch_lmr_default_dept')");
        while ($res && $row = $res->fetch_assoc()) {
            if ($row['setting_key'] === 'purch_lmr_include_company') {
                $cfg['include_company'] = $row['setting_value'] === '1';
            } elseif (($clean = purch_prefix_clean($row['setting_value'])) !== null && $clean !== '') {
                $cfg['default_dept'] = $clean;
            }
        }

        $res = $conn->query('SELECT kind, name_key, abbr FROM purch_lmr_prefix_tb');
        if (!$res) {
            // Hindi mabasa ang table: gamitin ang dating hardcoded (hindi "PURCH" lahat)
            foreach (purch_prefix_seed() as $kind => $list) {
                foreach ($list as $name => $abbr) {
                    $cfg['map'][$kind][purch_prefix_key($name)] = $abbr;
                }
            }
            if (function_exists('log_system')) {
                log_system('warning', 'purch_prefix_config', 'purch_lmr_prefix_tb unreadable; using built-in LMR abbreviations: ' . $conn->error, [], 'purchasing', true);
            }
            return $cfg;
        }
        while ($row = $res->fetch_assoc()) {
            if (isset($cfg['map'][$row['kind']])) {
                $cfg['map'][$row['kind']][$row['name_key']] = $row['abbr'];
            }
        }
        return $cfg;
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_lmr_prefix()  -> "KOP-SVC-2611" (walang numero)
     * ------------------------------------------------------------------------
     *  DATA   : company, department, area ng GUMAWA ng request
     *           $cfg (optional) mula sa purch_prefix_config()
     *  OUTPUT : prefix na may YYMM
     * ------------------------------------------------------------------------
     */
    function purch_lmr_prefix(mysqli $conn, ?string $company, ?string $department, ?string $area, ?array $cfg = null): string
    {
        $cfg  = $cfg ?? purch_prefix_config($conn);
        $map  = $cfg['map'];
        $dept = $map['area'][purch_prefix_key($area)]               // branch muna (hal. Cebu -> CEB)
             ?? $map['department'][purch_prefix_key($department)]
             ?? $cfg['default_dept'];

        $parts = [];
        $cmpy  = $map['company'][purch_prefix_key($company)] ?? '';
        if ($cfg['include_company'] && $cmpy !== '') {
            $parts[] = $cmpy;
        }
        $parts[] = $dept;
        $parts[] = date('ym');
        return implode('-', $parts);
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_next_lmr_no()  -> susunod na LMR number
     * ------------------------------------------------------------------------
     *  OUTPUT : ['lmr_no' => 'KOP-SVC-2611-00012', 'prefix' => 'KOP-SVC-2611', 'seq' => 12]
     *           (Ang numero ay para sa eksaktong prefix lang; ang "%" at "_"
     *            ay bawal sa abbreviation kaya ligtas ang LIKE.)
     * ------------------------------------------------------------------------
     */
    function purch_next_lmr_no(mysqli $conn, ?string $company, ?string $department, ?string $area): array
    {
        $prefix = purch_lmr_prefix($conn, $company, $department, $area);
        $seq    = purch_next_seq($conn, $prefix);
        return ['lmr_no' => $prefix . '-' . str_pad((string) $seq, 5, '0', STR_PAD_LEFT), 'prefix' => $prefix, 'seq' => $seq];
    }

    /* Susunod na numero ng isang prefix (1 kapag wala pang LMR na ganito) */
    function purch_next_seq(mysqli $conn, string $prefix): int
    {
        $st = $conn->prepare("SELECT MAX(CAST(SUBSTRING_INDEX(lmr_no, '-', -1) AS UNSIGNED)) AS max_id
                              FROM purch_request_tb
                              WHERE lmr_no LIKE CONCAT(?, '-%')");
        $st->bind_param('s', $prefix);
        $st->execute();
        $max = (int) ($st->get_result()->fetch_assoc()['max_id'] ?? 0);
        $st->close();
        // Binura ng admin (delete_lmr.php): huwag gamitin ulit ang numero
        $r = $conn->query("SHOW TABLES LIKE 'purch_deleted_tb'");
        if ($r && $r->num_rows) {
            $st = $conn->prepare("SELECT MAX(CAST(SUBSTRING_INDEX(lmr_no, '-', -1) AS UNSIGNED)) FROM purch_deleted_tb WHERE lmr_no LIKE CONCAT(?, '-%')");
            $st->bind_param('s', $prefix);
            $st->execute();
            $max = max($max, (int) ($st->get_result()->fetch_row()[0] ?? 0));
            $st->close();
        }
        return $max + 1;
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_prefix_impact()  -> aling prefix ang magbabago (para sa confirm)
     * ------------------------------------------------------------------------
     *  ANO ITO : Para sa confirmation bago mag-save (Settings o paglipat ng
     *            department): pinagsasama ang mga user na pareho ang luma at
     *            bagong prefix, at tinitingnan kung ang BAGONG prefix ay
     *              'restart'  -> wala pang LMR ngayong buwan: 00001
     *              'continue' -> may LMR na: tuloy sa susunod na numero
     *  DATA    : $pairs - [[luma, bago, bilang ng user], ...]
     *  OUTPUT  : [['old_prefix','new_prefix','users','old_next','new_next','status'], ...]
     *            (pinakamaraming user muna; walang kasama kapag pareho)
     * ------------------------------------------------------------------------
     */
    function purch_prefix_impact(mysqli $conn, array $pairs): array
    {
        $groups = [];
        foreach ($pairs as [$old, $new, $n]) {
            if ($old === $new) {
                continue;
            }
            $k = $old . '|' . $new;
            $groups[$k] = $groups[$k] ?? ['old_prefix' => $old, 'new_prefix' => $new, 'users' => 0];
            $groups[$k]['users'] += (int) $n;
        }
        $seq = [];
        foreach ($groups as &$g) {
            $seq[$g['old_prefix']] = $seq[$g['old_prefix']] ?? purch_next_seq($conn, $g['old_prefix']);
            $seq[$g['new_prefix']] = $seq[$g['new_prefix']] ?? purch_next_seq($conn, $g['new_prefix']);
            $g['old_next'] = $seq[$g['old_prefix']];
            $g['new_next'] = $seq[$g['new_prefix']];
            $g['status']   = $g['new_next'] > 1 ? 'continue' : 'restart';
        }
        unset($g);
        usort($groups, static fn($a, $b) => $b['users'] <=> $a['users']);
        return $groups;
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_prefix_user_groups()  -> mga ACTIVE na user, pinagsama ayon sa
     *                                 company + department + branch
     * ------------------------------------------------------------------------
     *  DATA   : $ids (optional) - ilang user lang
     *  OUTPUT : [['company','department','area','users'], ...]
     * ------------------------------------------------------------------------
     */
    function purch_prefix_user_groups(mysqli $conn, array $ids = []): array
    {
        $ids   = array_values(array_filter(array_map('intval', $ids), static fn($i) => $i > 0));
        $where = $ids ? 'user_id IN (' . implode(',', $ids) . ')' : 'is_active = 1';      // mga int lang
        $res   = $conn->query("SELECT TRIM(company) AS company, TRIM(department) AS department, TRIM(area) AS area, COUNT(*) AS users
                               FROM user_tb WHERE $where
                               GROUP BY TRIM(company), TRIM(department), TRIM(area)");
        return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_prefix_settings()  -> data ng Settings pop-up
     * ------------------------------------------------------------------------
     *  ANO ITO : Lahat ng DISTINCT na company / department / area ng mga
     *            user (pinagsama ang "Purchasing" at "Purchasing "), kasama
     *            ang bilang ng user at ang naka-save na abbreviation. Kasama
     *            rin ang naka-save na wala nang user (users = 0).
     *  OUTPUT : ['include_company' => bool, 'default_dept' => 'PURCH',
     *            'lists' => ['company' => [['name','key','users','abbr'], ...], ...]]
     * ------------------------------------------------------------------------
     */
    function purch_prefix_settings(mysqli $conn): array
    {
        $cfg   = purch_prefix_config($conn);
        $lists = [];

        $names = [];
        $res = $conn->query('SELECT kind, name_key, name FROM purch_lmr_prefix_tb');
        while ($res && $row = $res->fetch_assoc()) {
            $names[$row['kind']][$row['name_key']] = $row['name'];
        }

        foreach (purch_prefix_kinds() as $kind) {
            $col   = $kind;                                           // company / department / area (column ng user_tb)
            $items = [];
            $res = $conn->query("SELECT TRIM($col) AS name, COUNT(*) AS users
                                 FROM user_tb
                                 WHERE $col IS NOT NULL AND TRIM($col) != ''
                                 GROUP BY LOWER(TRIM($col)), TRIM($col)
                                 ORDER BY users DESC");
            while ($res && $row = $res->fetch_assoc()) {
                $key = purch_prefix_key($row['name']);
                if (!isset($items[$key])) {
                    $items[$key] = ['name' => $row['name'], 'key' => $key, 'users' => 0];   // pinakamaraming user ang pangalan
                }
                $items[$key]['users'] += (int) $row['users'];
            }
            foreach ($names[$kind] ?? [] as $key => $name) {
                $items[$key] = $items[$key] ?? ['name' => $name, 'key' => $key, 'users' => 0];
            }
            foreach ($items as $key => &$it) {
                $it['abbr'] = $cfg['map'][$kind][$key] ?? '';
            }
            unset($it);
            uasort($items, static fn($a, $b) => strcasecmp($a['name'], $b['name']));
            $lists[$kind] = array_values($items);
        }

        return ['include_company' => $cfg['include_company'], 'default_dept' => $cfg['default_dept'], 'lists' => $lists];
    }
}
