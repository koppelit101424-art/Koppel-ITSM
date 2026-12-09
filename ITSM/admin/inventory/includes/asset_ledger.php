<?php
/*
 * ============================================================================
 *  ASSET LEDGER  (history, status, location ng bawat asset)
 * ============================================================================
 *  ANO ITO : Ang "buhay" ng bawat item at desktop sa iisang lugar:
 *
 *            1. asset_move_tb  -> HISTORY (append-only: dagdag lang, walang
 *               ine-edit o binubura). Bawat issue, borrow, return, palit ng
 *               stock, status, location, condition, pag-install sa desktop,
 *               assign ng desktop, archive ... ay isang row.
 *               Ang MySQL TRIGGERS ang nagsusulat dito, kaya kahit ang
 *               lumang code (Production 1, iisang database) ay naitatala.
 *               Walang FK sa item_tb / user_tb at may kopya ng pangalan
 *               (item_label, user_label), kaya buo pa rin ang history kahit
 *               mabura ang item o user.
 *
 *            2. Bagong column (dagdag lang, NULL ang default):
 *               item_tb.lifecycle        NULL | repair | missing | retired | disposed
 *               item_tb.location_id      -> desktop_area_tb (Koppel, HIMC, ...)
 *               item_tb.parent_desktop_id-> desktop_tb (part na nakakabit sa PC)
 *               item_tb.is_archived      -> 1 = nasa Archive (dating "Delete")
 *               item_type.tracking_mode  NULL (asset) | consumable
 *
 *            3. STATUS (hindi naka-save; kinukuwenta tuwing babasahin, kaya
 *               hindi lumilihis kahit lumang code ang nag-issue / return):
 *               archived > lifecycle > consumable > In Stock > Deployed /
 *               Borrowed (may hawak) > Installed (nasa desktop) > No record
 *
 *            4. Audit tables (asset_audit_tb, asset_audit_scan_tb) para sa
 *               physical audit (scan ng QR). Tingnan: asset_audit.php
 *
 *  GAMIT   : require_once __DIR__ . '/asset_ledger.php';
 *            asset_ready($conn)              -> true kapag handa (gumagawa
 *                                               kapag wala pa; isang beses)
 *            asset_schema($conn)             -> tables + columns + triggers
 *                                               + backfill (schema_boot)
 *            asset_ctx($conn, 'note')        -> remarks na isasama sa susunod
 *                                               na history row (trigger)
 *            asset_base_joins() / asset_state_sql() / asset_state_label()
 *            asset_history($conn, 'item'|'desktop'|'user', id)
 *
 *  DATA    : item_tb, transaction_tb, issuance_tb, user_tb, desktop_tb,
 *            user_desktop_tb, desktop_area_tb, item_condition_tb, item_type
 *            @itsm_req / @itsm_uid (sine-set ng includes/db.php)
 *
 *  OUTPUT  : Tingnan sa bawat function.
 * ============================================================================
 */
require_once __DIR__ . '/../../../shared/helpers/schema_column.php';

if (!function_exists('asset_ready')) {

    /* Bersyon ng structure. Palitan kapag may binago sa triggers / tables. */
    function asset_schema_version(): string
    {
        return '2026-12-07.3';
    }

    /*
     * ------------------------------------------------------------------------
     *  asset_ready()  -> handa na ba ang ledger (gumagawa kapag wala pa)
     * ------------------------------------------------------------------------
     *  ANO ITO : Mabilis na tingin sa system_settings (iisang query). Kapag
     *            luma o wala, tinatawag ang asset_schema() isang beses.
     *            MAHALAGA: tawagin BAGO ang begin_transaction() (ang CREATE /
     *            ALTER ay kusang nagko-commit).
     *  OUTPUT  : bool
     * ------------------------------------------------------------------------
     */
    function asset_ready(mysqli $conn): bool
    {
        static $ready = null;
        if ($ready !== null) return $ready;
        $ver = static function () use ($conn): string {
            $r = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'asset_schema_v'");
            return $r ? (string) ($r->fetch_row()[0] ?? '') : '';
        };
        $locked = false;
        try {
            if ($ver() === asset_schema_version()) return $ready = true;
            // Iisang request lang ang gagawa (Production 1 at 2 ay iisang DB)
            $l = $conn->query("SELECT GET_LOCK('itsm_asset_schema', 60)");
            $locked = $l && (int) ($l->fetch_row()[0] ?? 0) === 1;
            if ($ver() === asset_schema_version()) return $ready = true;   // natapos ng iba habang naghihintay
            return $ready = asset_schema($conn);
        } catch (Throwable $e) {
            if (function_exists('log_system')) log_system('error', 'asset_schema', 'Asset ledger not ready: ' . $e->getMessage(), [], 'database');
            return $ready = false;
        } finally {
            if ($locked) { try { $conn->query("SELECT RELEASE_LOCK('itsm_asset_schema')"); } catch (Throwable $e) {} }
        }
    }

    /*
     * ------------------------------------------------------------------------
     *  asset_schema()  -> tables, columns, triggers, backfill (dagdag lang)
     * ------------------------------------------------------------------------
     *  ANO ITO : Puwedeng ulitin. Walang binubura o binabago na dating data
     *            (maliban sa tracking_mode ng "Consumables" na type 8, na
     *            dati nang nakasulat sa code bilang consumable).
     *  OUTPUT  : bool (true = ayos lahat)
     * ------------------------------------------------------------------------
     */
    function asset_schema(mysqli $conn): bool
    {
        $q = static function (string $sql) use ($conn): bool {
            try { return (bool) $conn->query($sql); } catch (Throwable $e) { return false; }
        };

        $ok = $q("CREATE TABLE IF NOT EXISTS `asset_move_tb` (
                `move_id`      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `item_id`      INT NULL,                 -- item_tb (walang FK: buo pa rin kahit mabura)
                `desktop_id`   INT NULL,                 -- desktop_tb
                `action`       VARCHAR(30) NOT NULL,     -- received, issued, borrowed, returned, stock, ...
                `qty`          INT NULL,
                `from_user_id` INT NULL,
                `to_user_id`   INT NULL,
                `from_val`     VARCHAR(255) NULL,        -- dating value (status, location, stock ...)
                `to_val`       VARCHAR(255) NULL,        -- bagong value
                `item_label`   VARCHAR(255) NULL,        -- kopya: code · pangalan · brand model · SN
                `user_label`   VARCHAR(190) NULL,        -- kopya ng pangalan ng user
                `ref_type`     VARCHAR(20) NULL,         -- tx | audit
                `ref_id`       INT NULL,
                `note`         TEXT NULL,
                `req_id`       VARCHAR(40) NULL,         -- @itsm_req (iisang request)
                `by_user_id`   INT NULL,                 -- @itsm_uid (sino ang gumawa)
                `happened_at`  DATETIME NOT NULL,        -- kailan nangyari (petsa ng issue / return ...)
                `created_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `source`       VARCHAR(10) NOT NULL DEFAULT 'app',   -- app | backfill
                PRIMARY KEY (`move_id`),
                KEY `idx_am_item` (`item_id`, `happened_at`),
                KEY `idx_am_desktop` (`desktop_id`, `happened_at`),
                KEY `idx_am_to_user` (`to_user_id`),
                KEY `idx_am_from_user` (`from_user_id`),
                KEY `idx_am_req` (`req_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
            COMMENT='History ng assets (append-only). Sinusulat ng triggers itsm_asset_*'");

        $ok = $q("CREATE TABLE IF NOT EXISTS `asset_audit_tb` (
                `audit_id`    INT NOT NULL AUTO_INCREMENT,
                `title`       VARCHAR(150) NOT NULL,
                `location_id` INT NULL,                  -- NULL = lahat ng location
                `type_id`     INT NULL,                  -- NULL = lahat ng type
                `with_desktops` TINYINT(1) NOT NULL DEFAULT 1,
                `status`      VARCHAR(10) NOT NULL DEFAULT 'open',   -- open | closed
                `note`        TEXT NULL,
                `created_by`  INT NULL,
                `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `closed_by`   INT NULL,
                `closed_at`   DATETIME NULL,
                PRIMARY KEY (`audit_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
            COMMENT='Physical audit (scan ng QR). Mga scan: asset_audit_scan_tb'") && $ok;

        $ok = $q("CREATE TABLE IF NOT EXISTS `asset_audit_scan_tb` (
                `scan_id`     INT NOT NULL AUTO_INCREMENT,
                `audit_id`    INT NOT NULL,
                `item_id`     INT NULL,
                `desktop_id`  INT NULL,
                `result`      VARCHAR(20) NOT NULL,      -- found | moved | unexpected
                `note`        VARCHAR(255) NULL,
                `scanned_by`  INT NULL,
                `scanned_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`scan_id`),
                UNIQUE KEY `uq_audit_item` (`audit_id`, `item_id`),
                UNIQUE KEY `uq_audit_desktop` (`audit_id`, `desktop_id`),
                KEY `idx_scan_audit` (`audit_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci") && $ok;

        $ok = itsm_column($conn, 'item_tb', 'lifecycle', 'VARCHAR(20) NULL DEFAULT NULL') && $ok;
        $ok = itsm_column($conn, 'item_tb', 'location_id', 'INT NULL DEFAULT NULL') && $ok;
        $ok = itsm_column($conn, 'item_tb', 'parent_desktop_id', 'INT NULL DEFAULT NULL') && $ok;
        $ok = itsm_column($conn, 'item_tb', 'is_archived', 'TINYINT(1) NOT NULL DEFAULT 0') && $ok;
        $ok = itsm_column($conn, 'item_tb', 'archived_at', 'DATETIME NULL DEFAULT NULL') && $ok;
        $ok = itsm_column($conn, 'item_tb', 'archived_by', 'INT NULL DEFAULT NULL') && $ok;
        $ok = itsm_column($conn, 'item_type', 'tracking_mode', 'VARCHAR(12) NULL DEFAULT NULL') && $ok;
        if (!$ok) return false;

        // Consumables (type 8): dati nang consumable sa code (inventory_status)
        $q("UPDATE item_type SET tracking_mode = 'consumable' WHERE type_id = 8 AND tracking_mode IS NULL");

        // History ng dating records (isang beses lang)
        $done = $conn->query("SELECT 1 FROM asset_move_tb WHERE source = 'backfill' LIMIT 1");
        if ($done && $done->num_rows === 0) asset_backfill($conn);
        // (2026-12-07.3) backfill na "returned" na mas maaga sa issue (petsa lang): itama ang pagkakasunod
        $q("UPDATE asset_move_tb m JOIN transaction_tb t ON t.transaction_id = m.ref_id
            SET m.happened_at = t.action_date
            WHERE m.source = 'backfill' AND m.action = 'returned' AND m.ref_type = 'tx'
              AND t.action_date > '1971-01-01' AND m.happened_at < t.action_date");

        $t = asset_triggers_install($conn);
        if ($t['failed']) {
            if (function_exists('log_system')) log_system('error', 'asset_schema', 'Asset triggers failed', $t['failed'], 'database');
            return false;
        }

        $v = $conn->real_escape_string(asset_schema_version());
        $q("INSERT INTO system_settings (setting_key, setting_value) VALUES ('asset_schema_v', '$v')
            ON DUPLICATE KEY UPDATE setting_value = '$v'");
        return true;
    }

    /*
     * ------------------------------------------------------------------------
     *  Pangalan ng item / desktop sa SQL (para sa item_label)
     *  hal. "LT0200 · Laptop · Lenovo T14 · SN PF2X..."
     * ------------------------------------------------------------------------
     */
    function asset_item_label_sql(string $a): string
    {
        return "LEFT(CONCAT_WS(' · ', NULLIF(NULLIF($a.item_code, 'N/A'), ''), $a.name,
                    NULLIF(TRIM(CONCAT_WS(' ', $a.brand, $a.model)), ''),
                    IF(IFNULL($a.serial_number, '') <> '', CONCAT('SN ', $a.serial_number), NULL)), 255)";
    }

    function asset_desktop_label_sql(string $a): string
    {
        return "LEFT(CONCAT_WS(' · ', NULLIF($a.tag_number, ''), NULLIF($a.computer_name, '')), 255)";
    }

    /*
     * ------------------------------------------------------------------------
     *  asset_trigger_sql()  -> [pangalan => CREATE TRIGGER ...]
     * ------------------------------------------------------------------------
     *  ANO ITO : Mga AFTER trigger (itsm_asset_*), hiwalay sa audit triggers
     *            (itsm_audit_*). May CONTINUE HANDLER ang bawat isa: kapag
     *            pumalya ang pagtala, TULOY pa rin ang save ng user.
     *            Variables (sine-set ng PHP; NULL kapag lumang code):
     *              @itsm_req   iisang request   @itsm_uid  sino ang gumawa
     *              @asset_note remarks          @asset_quiet  1 = huwag itala
     *                                           ang edit ng issued row (partial return)
     * ------------------------------------------------------------------------
     */
    function asset_trigger_sql(bool $hasIssuance = false): array
    {
        $itemL = static fn(string $id) => '(SELECT ' . asset_item_label_sql('x') . " FROM item_tb x WHERE x.item_id = $id)";
        $userL = static fn(string $id) => "(SELECT LEFT(u.fullname, 190) FROM user_tb u WHERE u.user_id = $id)";
        $dskL  = static fn(string $id) => '(SELECT ' . asset_desktop_label_sql('d') . " FROM desktop_tb d WHERE d.desktop_id = $id)";
        $areaL = static fn(string $id) => "(SELECT a.area FROM desktop_area_tb a WHERE a.desktop_area_id = $id)";
        $condL = static fn(string $id) => "(SELECT c.condition_name FROM item_condition_tb c WHERE c.condition_id = $id)";
        $note  = "NULLIF(@asset_note, '')";

        // INSERT INTO asset_move_tb (...) VALUES (...);  ang req_id at by_user_id ay laging kasama
        $ins = static function (array $c): string {
            $c += ['req_id' => '@itsm_req', 'by_user_id' => '@itsm_uid'];
            return '  INSERT INTO asset_move_tb (`' . implode('`, `', array_keys($c)) . '`) VALUES (' . implode(', ', $c) . ");\n";
        };
        $head = static fn(string $name, string $when, string $table) =>
            "CREATE TRIGGER `$name` AFTER $when ON `$table` FOR EACH ROW BEGIN\n"
          . "  DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN END;\n";
        $chg = static fn(string $col) => "NOT (OLD.`$col` <=> NEW.`$col`)";

        $sql = [];

        // Petsa ng pagbalik: petsa lang (00:00) ang ini-input. Ngayong araw -> oras ngayon;
        // hindi kailanman mas maaga sa pag-issue (para tama ang pagkakasunod sa History)
        $retAt = "IF(TIME(NEW.date_returned) = '00:00:00' AND DATE(NEW.date_returned) = CURDATE(), NOW(),
                     GREATEST(NEW.date_returned, IF(NEW.action_date > '1971-01-01', NEW.action_date, NEW.date_returned)))";

        /* ---------------- transaction_tb (issue / borrow / return) ---------------- */
        // Remarks ng issuance (iisa bawat issuance; issuance_tb) kapag walang remarks ang row
        $issNote = $hasIssuance
            ? ", (SELECT NULLIF(CONCAT_WS(' · ', s.issuance_no, NULLIF(s.remarks, '')), '') FROM issuance_tb s WHERE s.issuance_id = NEW.issuance_id)"
            : '';
        $sql['itsm_asset_tx_i'] = $head('itsm_asset_tx_i', 'INSERT', 'transaction_tb')
            . $ins([
                'item_id' => 'NEW.item_id', 'action' => 'NEW.action', 'qty' => 'NEW.quantity',
                'from_user_id' => "IF(NEW.action = 'returned', NEW.user_id, NULL)",
                'to_user_id'   => "IF(NEW.action = 'returned', NULL, NEW.user_id)",
                'item_label' => $itemL('NEW.item_id'), 'user_label' => $userL('NEW.user_id'),
                'ref_type' => "'tx'", 'ref_id' => 'NEW.transaction_id',
                'note' => "COALESCE($note, NULLIF(NEW.remarks, '')" . ($hasIssuance ? " $issNote" : '') . ')',
                'happened_at' => "IF(NEW.action = 'returned' AND NEW.date_returned > '1971-01-01', $retAt, IF(NEW.action_date > '1971-01-01', NEW.action_date, NOW()))",
            ]) . 'END';

        $txCommon = ['item_id' => 'NEW.item_id', 'item_label' => $itemL('NEW.item_id'), 'ref_type' => "'tx'", 'ref_id' => 'NEW.transaction_id'];
        $sql['itsm_asset_tx_u'] = $head('itsm_asset_tx_u', 'UPDATE', 'transaction_tb')
            . "  IF OLD.action <> 'returned' AND NEW.action = 'returned' THEN\n"
            . $ins($txCommon + [
                'action' => "'returned'", 'qty' => 'NEW.quantity', 'from_user_id' => 'NEW.user_id', 'user_label' => $userL('NEW.user_id'),
                'note' => "COALESCE($note, NULLIF(NEW.remarks, ''))",
                'happened_at' => "IF(NEW.date_returned > '1971-01-01', $retAt, NOW())",
            ])
            . "  ELSEIF OLD.action = 'returned' AND NEW.action <> 'returned' THEN\n"
            . $ins($txCommon + [
                'action' => "'return_undone'", 'qty' => 'NEW.quantity', 'to_user_id' => 'NEW.user_id', 'user_label' => $userL('NEW.user_id'),
                'note' => $note, 'happened_at' => 'NOW()',
            ])
            . "  ELSEIF @asset_quiet IS NULL AND (" . $chg('quantity') . ' OR ' . $chg('user_id') . ' OR ' . $chg('action') . ' OR ' . $chg('item_id') . " OR DATE(OLD.action_date) <> DATE(NEW.action_date)) THEN\n"
            . $ins($txCommon + [
                'action' => "'tx_edited'", 'qty' => 'NEW.quantity', 'from_user_id' => 'OLD.user_id', 'to_user_id' => 'NEW.user_id',
                'user_label' => $userL('NEW.user_id'),
                'from_val' => "CONCAT(OLD.action, ' x', OLD.quantity, ' on ', DATE_FORMAT(OLD.action_date, '%m-%d-%Y'))",
                'to_val'   => "CONCAT(NEW.action, ' x', NEW.quantity, ' on ', DATE_FORMAT(NEW.action_date, '%m-%d-%Y'))",
                'note' => $note, 'happened_at' => 'NOW()',
            ])
            . "  END IF;\nEND";

        $sql['itsm_asset_tx_d'] = $head('itsm_asset_tx_d', 'DELETE', 'transaction_tb')
            . $ins([
                'item_id' => 'OLD.item_id', 'action' => "'tx_deleted'", 'qty' => 'OLD.quantity',
                'from_user_id' => 'OLD.user_id', 'item_label' => $itemL('OLD.item_id'), 'user_label' => $userL('OLD.user_id'),
                'from_val' => 'OLD.action', 'ref_type' => "'tx'", 'ref_id' => 'OLD.transaction_id', 'note' => $note, 'happened_at' => 'NOW()',
            ]) . 'END';

        /* ---------------- item_tb ---------------- */
        $newL = asset_item_label_sql('NEW');
        $oldL = asset_item_label_sql('OLD');
        $sql['itsm_asset_item_i'] = $head('itsm_asset_item_i', 'INSERT', 'item_tb')
            . $ins([
                'item_id' => 'NEW.item_id', 'action' => "'received'", 'qty' => 'NEW.quantity', 'to_val' => 'NEW.quantity',
                'item_label' => $newL, 'note' => $note, 'happened_at' => 'NOW()',
            ]) . 'END';

        $ev = static function (string $cond, array $c) use ($ins, $newL, $note): string {
            return "  IF $cond THEN\n" . $ins($c + ['item_id' => 'NEW.item_id', 'item_label' => $newL, 'note' => $note, 'happened_at' => 'NOW()']) . "  END IF;\n";
        };
        $sql['itsm_asset_item_u'] = $head('itsm_asset_item_u', 'UPDATE', 'item_tb')
            . $ev($chg('quantity'), ['action' => "'stock'", 'qty' => 'NEW.quantity - OLD.quantity', 'from_val' => 'OLD.quantity', 'to_val' => 'NEW.quantity'])
            . $ev($chg('condition_id'), ['action' => "'condition'", 'from_val' => $condL('OLD.condition_id'), 'to_val' => $condL('NEW.condition_id')])
            . $ev($chg('lifecycle'), ['action' => "'lifecycle'", 'from_val' => 'OLD.lifecycle', 'to_val' => 'NEW.lifecycle'])
            . $ev($chg('location_id'), ['action' => "'location'", 'from_val' => $areaL('OLD.location_id'), 'to_val' => $areaL('NEW.location_id')])
            . $ev($chg('parent_desktop_id'), ['action' => "IF(NEW.parent_desktop_id IS NULL, 'removed', 'installed')",
                    'desktop_id' => 'COALESCE(NEW.parent_desktop_id, OLD.parent_desktop_id)',
                    'from_val' => $dskL('OLD.parent_desktop_id'), 'to_val' => $dskL('NEW.parent_desktop_id')])
            . $ev($chg('is_archived'), ['action' => "IF(NEW.is_archived = 1, 'archived', 'restored')"])
            . $ev('(' . implode(' OR ', array_map($chg, ['item_code', 'name', 'brand', 'model', 'serial_number'])) . ')',
                    ['action' => "'details'", 'from_val' => $oldL, 'to_val' => $newL])
            . 'END';

        $sql['itsm_asset_item_d'] = $head('itsm_asset_item_d', 'DELETE', 'item_tb')
            . $ins(['item_id' => 'OLD.item_id', 'action' => "'deleted'", 'qty' => 'OLD.quantity', 'item_label' => $oldL, 'note' => $note, 'happened_at' => 'NOW()'])
            . 'END';

        /* ---------------- desktops ---------------- */
        $sql['itsm_asset_udesk_i'] = $head('itsm_asset_udesk_i', 'INSERT', 'user_desktop_tb')
            . $ins(['desktop_id' => 'NEW.desktop_id', 'action' => "'desktop_assigned'", 'to_user_id' => 'NEW.user_id',
                    'item_label' => $dskL('NEW.desktop_id'), 'user_label' => $userL('NEW.user_id'), 'note' => $note, 'happened_at' => 'NOW()'])
            . 'END';
        $sql['itsm_asset_udesk_d'] = $head('itsm_asset_udesk_d', 'DELETE', 'user_desktop_tb')
            . $ins(['desktop_id' => 'OLD.desktop_id', 'action' => "'desktop_unassigned'", 'from_user_id' => 'OLD.user_id',
                    'item_label' => $dskL('OLD.desktop_id'), 'user_label' => $userL('OLD.user_id'), 'note' => $note, 'happened_at' => 'NOW()'])
            . 'END';

        $dNew = asset_desktop_label_sql('NEW');
        $sql['itsm_asset_desk_i'] = $head('itsm_asset_desk_i', 'INSERT', 'desktop_tb')
            . $ins(['desktop_id' => 'NEW.desktop_id', 'action' => "'desktop_added'", 'item_label' => $dNew,
                    'to_val' => $areaL('NEW.desktop_area_id'), 'note' => $note, 'happened_at' => 'NOW()'])
            . 'END';
        $parts = ['cpu' => 'CPU', 'ram' => 'RAM', 'rom_w_serial' => 'Storage', 'motherboard' => 'Motherboard', 'monitor_w_serial' => 'Monitor',
                  'avr' => 'AVR', 'mouse' => 'Mouse', 'keyboard' => 'Keyboard'];
        $body = '';
        foreach ($parts as $col => $label) {
            $body .= "  IF " . $chg($col) . " THEN\n"
                   . $ins(['desktop_id' => 'NEW.desktop_id', 'action' => "'desktop_part'", 'item_label' => $dNew,
                           'from_val' => "LEFT(OLD.`$col`, 255)", 'to_val' => "LEFT(NEW.`$col`, 255)",
                           'note' => "CONCAT('$label', IFNULL(CONCAT(' — ', $note), ''))", 'happened_at' => 'NOW()'])
                   . "  END IF;\n";
        }
        $body .= "  IF " . $chg('desktop_area_id') . " THEN\n"
               . $ins(['desktop_id' => 'NEW.desktop_id', 'action' => "'location'", 'item_label' => $dNew,
                       'from_val' => $areaL('OLD.desktop_area_id'), 'to_val' => $areaL('NEW.desktop_area_id'), 'note' => $note, 'happened_at' => 'NOW()'])
               . "  END IF;\n";
        $sql['itsm_asset_desk_u'] = $head('itsm_asset_desk_u', 'UPDATE', 'desktop_tb') . $body . 'END';
        $sql['itsm_asset_desk_d'] = $head('itsm_asset_desk_d', 'DELETE', 'desktop_tb')
            . $ins(['desktop_id' => 'OLD.desktop_id', 'action' => "'desktop_deleted'", 'item_label' => asset_desktop_label_sql('OLD'),
                    'note' => $note, 'happened_at' => 'NOW()'])
            . 'END';

        return $sql;
    }

    /*
     * ------------------------------------------------------------------------
     *  asset_triggers_install()  -> gawa / palit ng lahat ng itsm_asset_*
     *  OUTPUT : ['ok' => bilang, 'failed' => [pangalan => error]]
     * ------------------------------------------------------------------------
     */
    function asset_triggers_install(mysqli $conn): array
    {
        $ok = 0;
        $failed = [];
        $hasIss = (bool) $conn->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                                         AND TABLE_NAME = 'transaction_tb' AND COLUMN_NAME = 'issuance_id'")->num_rows
               && (bool) $conn->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                                         AND TABLE_NAME = 'issuance_tb' AND COLUMN_NAME = 'issuance_no'")->num_rows;
        foreach (asset_trigger_sql($hasIss) as $name => $sql) {
            try {
                $conn->query("DROP TRIGGER IF EXISTS `$name`");
                if ($conn->query($sql)) { $ok++; continue; }
                $failed[$name] = $conn->error;
            } catch (Throwable $e) {
                $failed[$name] = $e->getMessage();
            }
        }
        return ['ok' => $ok, 'failed' => $failed];
    }

    /*
     * ------------------------------------------------------------------------
     *  asset_backfill()  -> history ng mga dating record (isang beses)
     * ------------------------------------------------------------------------
     *  ANO ITO : Bumubuo ng history mula sa kasalukuyang data. Walang
     *            hinuhulaan: ang nakatala lang ang isinasama.
     *              - item_tb          -> "received" (petsa ng Received)
     *              - transaction_tb   -> issued / borrowed (action_date);
     *                                    kapag returned, may hiwalay na
     *                                    "returned" (date_returned)
     *              - desktop_tb       -> "desktop_added"
     *              - user_desktop_tb  -> "desktop_assigned"
     *            Ang remarks ng returned na row ay remarks ng pagbalik (dati
     *            nang napapalitan), kaya sa "returned" ito inilalagay.
     *  OUTPUT  : bilang ng naidagdag
     * ------------------------------------------------------------------------
     */
    function asset_backfill(mysqli $conn): int
    {
        $L = asset_item_label_sql('i');
        $n = 0;
        $run = static function (string $sql) use ($conn, &$n): void {
            if ($conn->query($sql)) $n += max(0, $conn->affected_rows);
            else throw new RuntimeException('Backfill failed: ' . $conn->error);
        };
        $hasIss = (bool) $conn->query("SHOW COLUMNS FROM transaction_tb LIKE 'issuance_id'")->num_rows;

        $run("INSERT INTO asset_move_tb (item_id, action, qty, to_val, item_label, note, happened_at, source)
              SELECT i.item_id, 'received', NULL, NULL, $L, 'Added to inventory',
                     COALESCE(i.date_received, i.created_at, NOW()), 'backfill'
              FROM item_tb i");

        $issAction = $hasIss ? "COALESCE(s.action, 'issued')" : "'issued'";
        $issJoin   = $hasIss ? 'LEFT JOIN issuance_tb s ON s.issuance_id = t.issuance_id' : '';
        $run("INSERT INTO asset_move_tb (item_id, action, qty, to_user_id, item_label, user_label, ref_type, ref_id, note, happened_at, source)
              SELECT t.item_id, IF(t.action = 'borrowed', 'borrowed', IF(t.action = 'issued', 'issued', $issAction)), t.quantity, t.user_id,
                     $L, LEFT(u.fullname, 190), 'tx', t.transaction_id,
                     IF(t.action = 'returned', NULL, NULLIF(t.remarks, '')),
                     IF(t.action_date > '1971-01-01', t.action_date, NOW()), 'backfill'
              FROM transaction_tb t
              LEFT JOIN item_tb i ON i.item_id = t.item_id
              LEFT JOIN user_tb u ON u.user_id = t.user_id
              $issJoin");

        $run("INSERT INTO asset_move_tb (item_id, action, qty, from_user_id, item_label, user_label, ref_type, ref_id, note, happened_at, source)
              SELECT t.item_id, 'returned', t.quantity, t.user_id, $L, LEFT(u.fullname, 190), 'tx', t.transaction_id,
                     NULLIF(t.remarks, ''),
                     IF(t.date_returned > '1971-01-01', GREATEST(t.date_returned, IF(t.action_date > '1971-01-01', t.action_date, t.date_returned)),
                        IF(t.action_date > '1971-01-01', t.action_date, NOW())), 'backfill'
              FROM transaction_tb t
              LEFT JOIN item_tb i ON i.item_id = t.item_id
              LEFT JOIN user_tb u ON u.user_id = t.user_id
              WHERE t.action = 'returned'");

        $D = asset_desktop_label_sql('d');
        $run("INSERT INTO asset_move_tb (desktop_id, action, item_label, to_val, happened_at, source)
              SELECT d.desktop_id, 'desktop_added', $D, a.area, COALESCE(d.date_created, NOW()), 'backfill'
              FROM desktop_tb d LEFT JOIN desktop_area_tb a ON a.desktop_area_id = d.desktop_area_id");
        $run("INSERT INTO asset_move_tb (desktop_id, action, to_user_id, item_label, user_label, happened_at, source)
              SELECT ud.desktop_id, 'desktop_assigned', ud.user_id, $D, LEFT(u.fullname, 190), COALESCE(ud.date_created, NOW()), 'backfill'
              FROM user_desktop_tb ud
              LEFT JOIN desktop_tb d ON d.desktop_id = ud.desktop_id
              LEFT JOIN user_tb u ON u.user_id = ud.user_id");
        return $n;
    }

    /*
     * ------------------------------------------------------------------------
     *  asset_ctx()  -> remarks / tahimik para sa susunod na history row
     * ------------------------------------------------------------------------
     *  GAMIT   : asset_ctx($conn, 'Sent to Acer service center');  ... UPDATE ...
     *            asset_ctx($conn);   // linisin
     *            asset_ctx($conn, null, true);  // huwag itala ang edit ng tx row
     * ------------------------------------------------------------------------
     */
    function asset_ctx(mysqli $conn, ?string $note = null, bool $quiet = false): void
    {
        $n = ($note === null || trim($note) === '') ? 'NULL' : "'" . $conn->real_escape_string(mb_substr(trim($note), 0, 2000)) . "'";
        $conn->query("SET @asset_note = $n, @asset_quiet = " . ($quiet ? '1' : 'NULL'));
    }

    /*
     * ------------------------------------------------------------------------
     *  STATUS (iisang tuntunin para sa table, filter, stat cards, audit)
     * ------------------------------------------------------------------------
     *  asset_base_joins() -> JOIN ng may hawak (ah, ahu), location (aloc),
     *                        desktop (apd). Kailangan ang alias "i" (item_tb)
     *                        at "t" (item_type).
     *  asset_state_sql()  -> CASE ... END  (key ng status)
     * ------------------------------------------------------------------------
     */
    function asset_base_joins(): string
    {
        return " LEFT JOIN (SELECT item_id, COUNT(*) open_n, SUM(quantity) open_qty,
                                  SUBSTRING_INDEX(GROUP_CONCAT(user_id ORDER BY transaction_id DESC), ',', 1) holder_id,
                                  SUBSTRING_INDEX(GROUP_CONCAT(action ORDER BY transaction_id DESC), ',', 1) holder_action,
                                  MAX(action_date) holder_since
                             FROM transaction_tb WHERE action IN ('issued', 'borrowed') GROUP BY item_id) ah ON ah.item_id = i.item_id
                 LEFT JOIN user_tb ahu ON ahu.user_id = ah.holder_id
                 LEFT JOIN desktop_area_tb aloc ON aloc.desktop_area_id = i.location_id
                 LEFT JOIN desktop_tb apd ON apd.desktop_id = i.parent_desktop_id ";
    }

    /* Mga column na idinadagdag sa SELECT (kasama ng asset_base_joins) */
    function asset_select_cols(): string
    {
        return ', ' . asset_state_sql() . " AS asset_state,
                 ah.open_n, ah.open_qty, ah.holder_id, ah.holder_action, ah.holder_since, ahu.fullname AS holder_name,
                 aloc.area AS location_name, " . asset_desktop_label_sql('apd') . ' AS parent_desktop_label,
                 ' . asset_tracking_sql() . ' AS tracking_mode ';
    }

    function asset_tracking_sql(): string
    {
        return "COALESCE(t.tracking_mode, IF(i.type_id = 8, 'consumable', 'asset'))";
    }

    function asset_state_sql(): string
    {
        return "(CASE
                    WHEN IFNULL(i.is_archived, 0) = 1 THEN 'archived'
                    WHEN i.lifecycle IN ('repair', 'missing', 'retired', 'disposed') THEN i.lifecycle
                    WHEN i.condition_id = 4 THEN 'disposed'
                    WHEN " . asset_tracking_sql() . " = 'consumable' THEN IF(i.quantity > 0, 'stock', 'consumed')
                    WHEN i.quantity > 0 THEN 'stock'
                    WHEN IFNULL(ah.open_n, 0) > 0 THEN IF(ah.holder_action = 'borrowed', 'borrowed', 'deployed')
                    WHEN i.parent_desktop_id IS NOT NULL THEN 'installed'
                    ELSE 'unknown'
                 END)";
    }

    /* Lahat ng status: key => [label, paliwanag] (ayos = ayos ng filter) */
    function asset_states(): array
    {
        return [
            'stock'     => ['In Stock',  'Available in storage'],
            'deployed'  => ['Deployed',  'Issued to a user'],
            'borrowed'  => ['Borrowed',  'Lent to a user (to be returned)'],
            'installed' => ['Installed', 'Part of a desktop'],
            'consumed'  => ['Consumed',  'Supplies used up'],
            'repair'    => ['In Repair', 'Sent for repair / checking'],
            'missing'   => ['Missing',   'Cannot be found'],
            'retired'   => ['Retired',   'No longer used, kept'],
            'disposed'  => ['Disposed',  'Thrown away / sold / donated'],
            'unknown'   => ['No record', 'Quantity 0 but no one holds it'],
            'archived'  => ['Archived',  'Removed from the list (history kept)'],
        ];
    }

    function asset_state_label(string $key): string
    {
        return asset_states()[$key][0] ?? ucfirst($key);
    }

    /* Mga status na puwedeng piliin ng user (lifecycle). '' = normal */
    function asset_lifecycles(): array
    {
        return ['' => 'Normal (in use / in stock)', 'repair' => 'In Repair', 'missing' => 'Missing', 'retired' => 'Retired', 'disposed' => 'Disposed'];
    }

    /*
     * ------------------------------------------------------------------------
     *  asset_history()  -> timeline ng isang item / desktop / user
     * ------------------------------------------------------------------------
     *  DATA    : asset_move_tb (+ pangalan ng gumawa)
     *  OUTPUT  : [ ['id','at','action','title','detail','note','by','item','qty'], ... ]
     *            pinakabago muna. Ang "stock" na galing sa iisang request ng
     *            issue / return ay hindi na isinasama (doble).
     * ------------------------------------------------------------------------
     */
    function asset_history(mysqli $conn, string $kind, int $id, int $limit = 300): array
    {
        $where = ['item' => 'm.item_id = ?', 'desktop' => 'm.desktop_id = ?', 'user' => '(m.to_user_id = ? OR m.from_user_id = ?)'][$kind] ?? null;
        if (!$where || $id <= 0) return [];
        $sql = "SELECT m.*, b.fullname AS by_name FROM asset_move_tb m
                LEFT JOIN user_tb b ON b.user_id = m.by_user_id
                WHERE $where ORDER BY m.happened_at DESC, m.move_id DESC LIMIT " . (int) $limit;
        $st = $conn->prepare($sql);
        if ($kind === 'user') $st->bind_param('ii', $id, $id); else $st->bind_param('i', $id);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();

        // Request na may issue / return ng parehong item: huwag nang ipakita ang "stock"
        $txReq = [];
        foreach ($rows as $r) {
            if (in_array($r['action'], ['issued', 'borrowed', 'returned', 'return_undone', 'tx_edited', 'tx_deleted', 'installed', 'removed'], true) && $r['req_id']) {
                $txReq[$r['req_id'] . '|' . $r['item_id']] = true;
            }
        }
        $out = [];
        foreach ($rows as $r) {
            if ($r['action'] === 'stock' && $r['req_id'] && isset($txReq[$r['req_id'] . '|' . $r['item_id']])) continue;
            if ($kind === 'user' && $r['action'] === 'stock') continue;
            $out[] = asset_history_row($r, $kind);
        }
        return $out;
    }

    /* Isang row ng history -> text na madaling basahin */
    function asset_history_row(array $r, string $kind = 'item'): array
    {
        $u    = (string) ($r['user_label'] ?? '');
        $from = (string) ($r['from_val'] ?? '');
        $to   = (string) ($r['to_val'] ?? '');
        $qty  = $r['qty'] !== null ? (int) $r['qty'] : null;
        $x    = ($qty !== null && $qty > 1) ? " ($qty)" : '';
        $life = static fn($v) => $v === '' ? 'Normal' : asset_state_label($v);
        $dash = static fn($v) => $v === '' ? '—' : $v;

        [$icon, $title, $detail] = match ($r['action']) {
            'received'           => ['box-arrow-in-down', 'Added to inventory', $qty !== null ? "Quantity $qty" : ''],
            'issued'             => ['person-check', "Issued to $u$x", ''],
            'borrowed'           => ['hand-index', "Borrowed by $u$x", ''],
            'returned'           => ['arrow-return-left', "Returned by $u$x", ''],
            'return_undone'      => ['arrow-counterclockwise', "Return undone — back with $u", ''],
            'tx_edited'          => ['pencil', 'Issuance edited', "$from → $to"],
            'tx_deleted'         => ['trash', 'Issuance record deleted', $u !== '' ? "Was with $u ($from)" : $from],
            'stock'              => ['boxes', 'Stock changed', "$from → $to"],
            'condition'          => ['clipboard-pulse', 'Condition changed', $dash($from) . ' → ' . $dash($to)],
            'lifecycle'          => ['flag', 'Status: ' . $life($to), 'Was ' . $life($from)],
            'location'           => ['geo-alt', 'Moved to ' . $dash($to), $from !== '' ? "From $from" : ''],
            'installed'          => ['pc-display', 'Installed in ' . $dash($to), $from !== '' ? "Removed from $from" : ''],
            'removed'            => ['box-arrow-up', 'Removed from ' . $dash($from), ''],
            'archived'           => ['archive', 'Archived', ''],
            'restored'           => ['arrow-up-circle', 'Restored from archive', ''],
            'details'            => ['pencil-square', 'Details edited', "$from → $to"],
            'deleted'            => ['trash', 'Deleted permanently', ''],
            'desktop_added'      => ['pc-display', 'Desktop added', $to !== '' ? "Area: $to" : ''],
            'desktop_assigned'   => ['person-check', "Assigned to $u", ''],
            'desktop_unassigned' => ['person-dash', "Unassigned from $u", ''],
            'desktop_part'       => ['cpu', 'Part changed', $dash($from) . ' → ' . $dash($to)],
            'desktop_deleted'    => ['trash', 'Desktop deleted', ''],
            'audit_found'        => ['qr-code-scan', 'Found in audit', $to],
            'audit_missing'      => ['question-circle', 'Not found in audit', $to],
            default              => ['dot', ucfirst(str_replace('_', ' ', (string) $r['action'])), "$from → $to"],
        };
        // Sa history ng USER: "Issued Laptop ..." (ang item ang mahalaga)
        if ($kind === 'user') {
            $title = match ($r['action']) {
                'issued' => 'Received (issued)', 'borrowed' => 'Borrowed', 'returned' => 'Returned',
                'desktop_assigned' => 'Desktop assigned', 'desktop_unassigned' => 'Desktop unassigned',
                'tx_edited' => 'Issuance edited', 'tx_deleted' => 'Issuance record deleted', default => $title,
            } . $x;
        }
        $at = (string) $r['happened_at'];
        return [
            'id'     => (int) $r['move_id'],
            'at'     => $at,
            'date'   => substr($at, 11) === '00:00:00' ? date('m-d-Y', strtotime($at)) : date('m-d-Y g:i A', strtotime($at)),
            'action' => (string) $r['action'],
            'icon'   => $icon,
            'title'  => $title,
            'detail' => $detail,
            'note'   => (string) ($r['note'] ?? ''),
            'by'     => (string) ($r['by_name'] ?? ''),
            'item'   => (string) ($r['item_label'] ?? ''),
            'item_id'=> $r['item_id'] !== null ? (int) $r['item_id'] : null,
            'desktop_id' => $r['desktop_id'] !== null ? (int) $r['desktop_id'] : null,
            'source' => (string) $r['source'],
        ];
    }

    /*
     * ------------------------------------------------------------------------
     *  asset_previous_holder()  -> huling nagbalik ng item (para sa Issue)
     *  OUTPUT : ['name' => 'Lester Delesmo', 'date' => '11-20-2026'] o null
     * ------------------------------------------------------------------------
     */
    function asset_previous_holder(mysqli $conn, int $itemId): ?array
    {
        $st = $conn->prepare("SELECT user_label, happened_at FROM asset_move_tb
                              WHERE item_id = ? AND action = 'returned' ORDER BY happened_at DESC, move_id DESC LIMIT 1");
        $st->bind_param('i', $itemId);
        $st->execute();
        $r = $st->get_result()->fetch_assoc();
        $st->close();
        return $r ? ['name' => (string) $r['user_label'], 'date' => date('m-d-Y', strtotime($r['happened_at']))] : null;
    }
}
