<?php
/*
 * ============================================================================
 *  AUDIT TRIGGERS  (dating value -> bagong value ng BAWAT pagbabago)
 * ============================================================================
 *  ANO ITO : Gumagawa ng MySQL triggers sa bawat table ng system. Kapag may
 *            nag-add / edit / delete ng row (kahit anong page o AJAX), ang
 *            trigger ang nagtatala sa audit_change_tb:
 *              I (add)    -> lahat ng value ng bagong row
 *              U (edit)   -> mga binagong column lang: [dati, bago]
 *              D (delete) -> lahat ng value ng nabura
 *            Ang logger (shared/helpers/logger.php) ang bumabasa nito sa dulo
 *            ng request at ginagawang detalyadong description:
 *              "Juan Cruz(12) updated Item Laptop(5): Serial number from
 *               "A1" to "B2"; Status from "Available" to "Issued""
 *
 *            KALIGTASAN:
 *              - Sikreto (password, token, hash, salt ...): "(changed)" lang;
 *                HINDI naitatala ang totoong value.
 *              - Bawat trigger ay may CONTINUE HANDLER: kapag pumalya ang
 *                pagtala, TULOY pa rin ang save ng user.
 *              - Walang kusang install sa page: tahasang utos lang
 *                (CLI sa ibaba). Kapag wala ang triggers, gumagana pa rin
 *                ang logs (gaya ng dati, mas kaunti lang ang detalye).
 *
 *  GAMIT   : php shared/helpers/audit_install.php            -> install / update
 *            php shared/helpers/audit_install.php --status   -> ilan ang naka-install
 *            php shared/helpers/audit_install.php --remove   -> tanggalin lahat
 *            audit_refresh_if_changed($conn)  -> i-update kapag may bagong column
 *                                                (tinatawag ng Logs page; HINDI
 *                                                nag-i-install kapag wala pa)
 *
 *  DATA    : information_schema (mga column ng bawat table)
 *            audit_change_tb (req_id = @itsm_req na sine-set ng includes/db.php)
 *            system_settings: audit_schema_hash
 *
 *  OUTPUT  : Triggers na itsm_audit_<table>_i / _u / _d
 * ============================================================================
 */

if (!function_exists('audit_install')) {

    /* Mga table na HINDI binabantayan (logs mismo, o sariling history na) */
    function audit_excluded_tables(): array
    {
        return ['activity_logs', 'audit_change_tb', 'ticket_logs', 'purch_request_history_tb', 'request_logs', 'user_tb_backup',
                'notification_tb', 'ticket_read_tb',
                'asset_move_tb',
                'netmon_state_tb', 'netmon_beat_tb', 'netmon_stat_tb'];   // Network Monitor: resulta ng bawat check (worker, bawat ilang segundo)   // asset_move_tb: sariling history ng assets (append-only; asset_ledger.php)   // ticket_read_tb: bawat pagbukas ng ticket (hindi pagbabago ng data)   // notifications: daan-daang row bawat announcement (may sariling log ang pinagmulan)
    }

    /* Column na sikreto: "(changed)" lang ang naitatala */
    function audit_is_secret(string $col): bool
    {
        return (bool) preg_match('/pass|pwd|token|secret|otp|csrf|api_?key|hash|salt/i', $col);
    }

    /* Column na hindi kailangang ipakita kapag nagbago (kusang petsa / gumawa) */
    function audit_is_noise(string $col, string $extra): bool
    {
        return (bool) preg_match('/^(updated_at|date_updated|updated_by|last_seen_at|last_activity)$/i', $col)
            || (stripos($extra, 'on update') !== false && stripos($col, 'update') !== false);
    }

    /* Gawin ang audit_change_tb kapag wala pa */
    function audit_schema(mysqli $conn): bool
    {
        return (bool) $conn->query("CREATE TABLE IF NOT EXISTS `audit_change_tb` (
                `change_id`  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `req_id`     VARCHAR(40)  NULL,                 -- @itsm_req (request ng app)
                `tbl`        VARCHAR(64)  NOT NULL,
                `pk`         VARCHAR(190) NULL,                 -- primary key ng row
                `nk`         VARCHAR(400) NULL,                 -- natural key (unique key) para sa delete + insert
                `op`         CHAR(1)      NOT NULL,             -- I | U | D
                `changes`    MEDIUMTEXT   NULL,                 -- JSON
                `created_at` DATETIME     NOT NULL,
                PRIMARY KEY (`change_id`),
                KEY `idx_req` (`req_id`),
                KEY `idx_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    }

    /*
     *  audit_tables()  -> [table => ['cols' => [[name, type, extra]], 'pk' => [..],
     *                                'auto' => bool, 'uniq' => [..] ]]
     */
    function audit_tables(mysqli $conn): array
    {
        $skip = array_flip(audit_excluded_tables());
        $out  = [];
        $res  = $conn->query("SELECT c.table_name, c.column_name, c.data_type, c.extra, c.column_key
                              FROM information_schema.columns c
                              JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name
                              WHERE c.table_schema = DATABASE() AND t.table_type = 'BASE TABLE'
                              ORDER BY c.table_name, c.ordinal_position");
        while ($res && $r = $res->fetch_row()) {
            [$t, $c, $type, $extra, $key] = $r;
            if (isset($skip[$t]) || !preg_match('/^\w+$/', $t) || !preg_match('/^\w+$/', $c)) continue;
            $out[$t]['cols'][] = [$c, strtolower($type), strtolower((string) $extra)];
            if ($key === 'PRI') $out[$t]['pk'][] = $c;
            if (stripos((string) $extra, 'auto_increment') !== false) $out[$t]['auto'] = true;
        }
        // Unang UNIQUE key (hindi primary) = natural key
        $res = $conn->query("SELECT table_name, index_name, GROUP_CONCAT(column_name ORDER BY seq_in_index) cols
                             FROM information_schema.statistics
                             WHERE table_schema = DATABASE() AND non_unique = 0 AND index_name <> 'PRIMARY'
                             GROUP BY table_name, index_name ORDER BY table_name, index_name");
        while ($res && $r = $res->fetch_row()) {
            if (isset($out[$r[0]]) && empty($out[$r[0]]['uniq'])) $out[$r[0]]['uniq'] = explode(',', $r[2]);
        }
        return $out;
    }

    /* Hash ng ayos ng mga table (para malaman kung may bagong column) */
    function audit_schema_hash(array $tables): string
    {
        return md5(json_encode($tables));
    }

    /* Value na itatala sa JSON (sikreto / mahabang text) */
    function audit_val(string $side, array $col, string $table = ''): string
    {
        [$name, $type] = $col;
        // system_settings: itago ang value kapag ang key ay mukhang sikreto
        if ($table === 'system_settings' && $name === 'setting_value') {
            return "IF($side.`setting_key` REGEXP 'pass|pwd|token|secret|otp|api_?key|hash|salt', '(hidden)', LEFT($side.`setting_value`, 500))";
        }
        if (audit_is_secret($name)) return "IF($side.`$name` IS NULL OR $side.`$name` = '', NULL, '(hidden)')";
        if (preg_match('/blob|binary/', $type)) return "IF($side.`$name` IS NULL, NULL, '(file data)')";
        if (preg_match('/text|char/', $type)) return "LEFT($side.`$name`, 500)";
        return "$side.`$name`";
    }

    /* SQL ng 3 trigger ng isang table */
    function audit_trigger_sql(string $t, array $info): array
    {
        $cols = $info['cols'];
        $pk   = $info['pk'] ?? [];
        // Natural key: unique key; kapag wala, ang primary key mismo (kung hindi auto)
        $nk   = $info['uniq'] ?? (empty($info['auto']) ? $pk : []);
        $key  = static fn(string $side, array $c) => $c ? 'CONCAT_WS(\'|\', ' . implode(', ', array_map(static fn($x) => "$side.`$x`", $c)) . ')' : 'NULL';

        $obj = static function (string $side) use ($cols, $t) {
            $parts = [];
            foreach ($cols as $c) $parts[] = "'" . $c[0] . "', " . audit_val($side, $c, $t);
            // JSON_OBJECT ay hanggang ~ 100 pares lang ang ligtas; hatiin kapag marami
            return 'JSON_OBJECT(' . implode(', ', $parts) . ')';
        };
        $diff = [];
        foreach ($cols as $c) {
            [$name, , $extra] = $c;
            if (audit_is_noise($name, $extra)) continue;
            $val = audit_is_secret($name) ? "'\"(changed)\"'" : 'JSON_ARRAY(' . audit_val('OLD', $c, $t) . ', ' . audit_val('NEW', $c, $t) . ')';
            $diff[] = "IF(NOT (OLD.`$name` <=> NEW.`$name`), CONCAT('\"$name\":', $val), NULL)";
        }
        $head = static fn(string $op, string $when) => "CREATE TRIGGER `itsm_audit_{$t}_{$op}` AFTER $when ON `$t` FOR EACH ROW BEGIN\n"
              . "  DECLARE c LONGTEXT DEFAULT NULL;\n"
              . "  DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN END;\n";
        $ins = static fn(string $side, string $op, string $changes) => "  INSERT INTO `audit_change_tb` (req_id, tbl, pk, nk, op, changes, created_at)\n"
              . "  VALUES (@itsm_req, '$t', " . $key($side, $pk) . ', ' . $key($side, $nk) . ", '$op', $changes, NOW());\n";

        $sql = [];
        $sql['i'] = $head('i', 'INSERT') . $ins('NEW', 'I', $obj('NEW')) . 'END';
        $sql['d'] = $head('d', 'DELETE') . $ins('OLD', 'D', $obj('OLD')) . 'END';
        if ($diff) {
            $sql['u'] = $head('u', 'UPDATE')
                      . '  SET c = CONCAT_WS(\',\', ' . implode(",\n    ", $diff) . ");\n"
                      . "  IF c IS NOT NULL AND c <> '' THEN\n"
                      . $ins('NEW', 'U', "CONCAT('{', c, '}')")
                      . "  END IF;\nEND";
        }
        return $sql;
    }

    /* Mga naka-install na trigger ng audit */
    function audit_installed(mysqli $conn): array
    {
        $out = [];
        $res = $conn->query("SELECT trigger_name FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name LIKE 'itsm\\_audit\\_%'");
        while ($res && $r = $res->fetch_row()) $out[] = $r[0];
        return $out;
    }

    /* Tanggalin lahat ng audit trigger. OUTPUT: bilang */
    function audit_uninstall(mysqli $conn): int
    {
        $n = 0;
        foreach (audit_installed($conn) as $name) {
            if ($conn->query('DROP TRIGGER IF EXISTS `' . str_replace('`', '', $name) . '`')) $n++;
        }
        $conn->query("DELETE FROM system_settings WHERE setting_key = 'audit_schema_hash'");
        return $n;
    }

    /*
     *  audit_install()  -> gawa / palit ng lahat ng trigger
     *  OUTPUT : ['ok' => bilang, 'failed' => [trigger => error], 'tables' => bilang]
     */
    function audit_install(mysqli $conn): array
    {
        if (!audit_schema($conn)) return ['ok' => 0, 'failed' => ['audit_change_tb' => $conn->error], 'tables' => 0];
        $tables = audit_tables($conn);
        $ok = 0;
        $failed = [];
        foreach (audit_installed($conn) as $name) $conn->query('DROP TRIGGER IF EXISTS `' . $name . '`');
        foreach ($tables as $t => $info) {
            foreach (audit_trigger_sql($t, $info) as $op => $sql) {
                if ($conn->query($sql)) $ok++;
                else $failed["itsm_audit_{$t}_{$op}"] = $conn->error;
            }
        }
        $hash = audit_schema_hash($tables);
        $st = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('audit_schema_hash', ?)
                              ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        if ($st && $st->bind_param('s', $hash)) $st->execute();
        return ['ok' => $ok, 'failed' => $failed, 'tables' => count($tables)];
    }

    /*
     *  audit_refresh_if_changed()  -> kapag NAKA-INSTALL na at may bagong
     *  table / column, i-update ang triggers. Walang gagawin kapag hindi pa
     *  naka-install (hindi kusang nag-i-install).
     */
    function audit_refresh_if_changed(mysqli $conn): ?array
    {
        if (!audit_installed($conn)) return null;
        $res = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'audit_schema_hash'");
        $old = $res ? ($res->fetch_row()[0] ?? '') : '';
        if ($old === audit_schema_hash(audit_tables($conn))) return null;
        return audit_install($conn);
    }
}
