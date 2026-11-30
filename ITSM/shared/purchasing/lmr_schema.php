<?php
/*
 * ============================================================================
 *  PURCHASING LMR - STRUCTURE NG DATABASE: LMR (header) + ITEMS
 * ============================================================================
 *  ANO ITO : Isang row bawat LMR, at ang mga item ay naka-reference dito:
 *
 *              purch_lmr_tb (BAGO)                purch_request_tb (items)
 *              ─────────────────────              ─────────────────────────
 *              lmr_id  (PK)          ◄─────────── lmr_id   (BAGONG column)
 *              lmr_no  (UNIQUE)                   request_id, item, qty, ...
 *              created_by, requestor,             status, purchaser, PO, ...
 *              company, department, area,         (per item pa rin: puwedeng
 *              date_created                        magkaiba sa iisang LMR)
 *
 *            Dagdag lang ang lahat: HINDI binubura o binabago ang lumang
 *            column (lmr_no, requestor, department, created_by, date_created
 *            ay patuloy na isinusulat sa bawat item), kaya gumagana pa rin
 *            ang lumang code at puwedeng ibalik anumang oras.
 *
 *            purch_lmr_schema():
 *              1. Kapag wala pa: ginagawa ang table + column (isang beses)
 *              2. Backfill: bawat item na walang lmr_id ay ikinakabit sa LMR
 *                 row ng kanyang lmr_no (ginagawa kapag wala pa; ang may-ari
 *                 ay ang UNANG gumawa ng item na iyon). Kasama rito ang
 *                 lumang data at anumang item na ginawa ng lumang paraan.
 *
 *  GAMIT   : require_once __DIR__ . '/lmr_schema.php';
 *            if (purch_lmr_schema($conn)) { ... bagong structure ... }
 *            purch_lmr_header($conn, $lmrNo, [...])  -> lmr_id (bagong LMR)
 *
 *  DATA    : purch_lmr_tb, purch_request_tb
 *
 *  OUTPUT  : Mga function lang. Ibinabalik ng purch_lmr_schema() kung
 *            magagamit ang bagong structure (false = lumang paraan muna).
 * ============================================================================
 */

if (!function_exists('purch_lmr_schema')) {

    /*
     * ------------------------------------------------------------------------
     *  purch_lmr_schema()  -> siguraduhing handa ang structure + backfill
     * ------------------------------------------------------------------------
     *  OUTPUT : true kapag may purch_lmr_tb at purch_request_tb.lmr_id
     * ------------------------------------------------------------------------
     */
    function purch_lmr_schema(mysqli $conn): bool
    {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }

        $has = static function (string $sql) use ($conn): bool {
            $r = $conn->query($sql);
            return $r && $r->num_rows > 0;
        };

        // 1. Table (isang row bawat LMR)
        if (!$has("SHOW TABLES LIKE 'purch_lmr_tb'")) {
            $conn->query("CREATE TABLE IF NOT EXISTS `purch_lmr_tb` (
                    `lmr_id`       INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `lmr_no`       VARCHAR(50)  NOT NULL,
                    `created_by`   INT          NULL,
                    `requestor`    VARCHAR(150) NULL,
                    `company`      VARCHAR(50)  NULL,
                    `department`   VARCHAR(100) NULL,
                    `area`         VARCHAR(150) NULL,
                    `date_created` DATETIME     NULL,
                    `created_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`lmr_id`),
                    UNIQUE KEY `uq_lmr_no` (`lmr_no`),
                    KEY `idx_created_by` (`created_by`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        }
        // 2. Column sa items
        if ($has("SHOW TABLES LIKE 'purch_lmr_tb'") && !$has("SHOW COLUMNS FROM `purch_request_tb` LIKE 'lmr_id'")) {
            $conn->query("ALTER TABLE `purch_request_tb` ADD COLUMN `lmr_id` INT UNSIGNED NULL DEFAULT NULL AFTER `lmr_no`, ADD INDEX `idx_lmr_id` (`lmr_id`)");
        }

        // Project / Customer ng buong LMR (optional; naka-print sa form). Dagdag na column lang.
        if ($has("SHOW TABLES LIKE 'purch_lmr_tb'") && !purch_lmr_has_project($conn)) {
            $conn->query("ALTER TABLE `purch_lmr_tb` ADD COLUMN `project_customer` VARCHAR(150) NULL DEFAULT NULL AFTER `area`");
            purch_lmr_has_project($conn, true);
        }
        // Prepared by: may laman LANG kapag iba ang requestor sa gumawa ng LMR
        if ($has("SHOW TABLES LIKE 'purch_lmr_tb'") && !purch_lmr_has_prepared($conn)) {
            $conn->query("ALTER TABLE `purch_lmr_tb` ADD COLUMN `prepared_by` VARCHAR(150) NULL DEFAULT NULL AFTER `project_customer`");
            purch_lmr_has_prepared($conn, true);
        }

        // Reference habang hindi pa approved (REQ-000203). lmr_no = ref_no -> wala pang opisyal na LMR No.
        if ($has("SHOW TABLES LIKE 'purch_lmr_tb'") && !purch_lmr_has_ref($conn)) {
            $conn->query("ALTER TABLE `purch_lmr_tb` ADD COLUMN `ref_no` VARCHAR(20) NULL DEFAULT NULL AFTER `lmr_no`, ADD UNIQUE KEY `uq_ref_no` (`ref_no`)");
            purch_lmr_has_ref($conn, true);
        }

        $ok = $has("SHOW TABLES LIKE 'purch_lmr_tb'") && $has("SHOW COLUMNS FROM `purch_request_tb` LIKE 'lmr_id'");
        if (!$ok) {
            if (function_exists('log_system')) {
                log_system('error', 'purch_lmr_schema', 'LMR header structure unavailable (no CREATE/ALTER rights?): ' . $conn->error, [], 'purchasing', true);
            }
            return $ok;
        }

        // 3. Backfill: mga item na wala pang lmr_id (mabilis kapag wala)
        if ($has("SELECT 1 FROM `purch_request_tb` WHERE `lmr_id` IS NULL AND TRIM(`lmr_no`) != '' LIMIT 1")) {
            purch_lmr_backfill($conn);
        }
        return $ok;
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_lmr_has_project()  -> may column na project_customer na ba
     * ------------------------------------------------------------------------
     */
    function purch_lmr_has_project(mysqli $conn, bool $fresh = false): bool
    {
        static $has = null;
        if ($has === null || $fresh) {
            $r   = $conn->query("SHOW COLUMNS FROM `purch_lmr_tb` LIKE 'project_customer'");
            $has = $r && $r->num_rows > 0;
        }
        return $has;
    }

    /* May column na ref_no na ba (reference bago ma-approve) */
    function purch_lmr_has_ref(mysqli $conn, bool $fresh = false): bool
    {
        static $has = null;
        if ($has === null || $fresh) {
            $r   = $conn->query("SHOW COLUMNS FROM `purch_lmr_tb` LIKE 'ref_no'");
            $has = $r && $r->num_rows > 0;
        }
        return $has;
    }

    /* May column na prepared_by na ba (pangalan ng gumawa kapag iba ang requestor) */
    function purch_lmr_has_prepared(mysqli $conn, bool $fresh = false): bool
    {
        static $has = null;
        if ($has === null || $fresh) {
            $r   = $conn->query("SHOW COLUMNS FROM `purch_lmr_tb` LIKE 'prepared_by'");
            $has = $r && $r->num_rows > 0;
        }
        return $has;
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_lmr_backfill()  -> ikabit ang mga item na walang lmr_id
     * ------------------------------------------------------------------------
     *  ANO ITO : Para sa bawat lmr_no na may item na walang lmr_id:
     *              - kapag wala pang LMR row: gumawa (may-ari = UNANG item)
     *              - itakda ang lmr_id ng mga item
     *            INSERT IGNORE + UNIQUE(lmr_no): ligtas kahit sabay tumakbo.
     * ------------------------------------------------------------------------
     */
    function purch_lmr_backfill(mysqli $conn): void
    {
        // Itala muna ang mga LMR No. na may item ng MAGKAIBANG tao (pagsasamahin
        // sa iisang LMR; may-ari = unang gumawa), para makita sa System Logs
        $res = $conn->query("SELECT TRIM(lmr_no) AS lmr_no, COUNT(DISTINCT created_by) AS people
                             FROM purch_request_tb WHERE lmr_id IS NULL AND TRIM(lmr_no) != ''
                             GROUP BY TRIM(lmr_no) HAVING COUNT(DISTINCT created_by) > 1");
        $shared = $res ? array_column($res->fetch_all(MYSQLI_ASSOC), 'lmr_no') : [];
        if ($shared && function_exists('log_system')) {
            log_system('warning', 'purch_lmr_backfill_shared', count($shared) . ' LMR number(s) had items from different requesters and were merged under the first requester: '
                       . implode(', ', array_slice($shared, 0, 50)), ['lmr_no' => $shared], 'purchasing');
        }

        // Gumawa ng LMR row mula sa UNANG item ng bawat lmr_no na wala pa
        $conn->query("INSERT IGNORE INTO purch_lmr_tb (lmr_no, created_by, requestor, company, department, area, date_created)
                      SELECT TRIM(r.lmr_no), r.created_by, r.requestor, u.company, r.department, u.area, r.date_created
                      FROM purch_request_tb r
                      JOIN (SELECT MIN(request_id) AS first_id FROM purch_request_tb
                            WHERE lmr_id IS NULL AND TRIM(lmr_no) != '' GROUP BY TRIM(lmr_no)) f ON f.first_id = r.request_id
                      LEFT JOIN user_tb u ON u.user_id = r.created_by
                      LEFT JOIN purch_lmr_tb h ON h.lmr_no = TRIM(r.lmr_no)
                      WHERE h.lmr_id IS NULL");
        // Ikabit ang mga item
        $conn->query("UPDATE purch_request_tb r
                      JOIN purch_lmr_tb h ON h.lmr_no = TRIM(r.lmr_no)
                      SET r.lmr_id = h.lmr_id
                      WHERE r.lmr_id IS NULL");
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_lmr_header()  -> gumawa ng LMR row para sa bagong LMR
     * ------------------------------------------------------------------------
     *  DATA   : $h = [created_by, requestor, company, department, area, project_customer, prepared_by]
     *  OUTPUT : lmr_id; 0 kapag hindi nagawa (hal. ginagamit na ang lmr_no)
     * ------------------------------------------------------------------------
     */
    function purch_lmr_header(mysqli $conn, string $lmrNo, array $h): int
    {
        $st = $conn->prepare('INSERT INTO purch_lmr_tb (lmr_no, created_by, requestor, company, department, area, date_created)
                              VALUES (?, ?, ?, ?, ?, ?, NOW())');
        if (!$st) {
            return 0;
        }
        $by = (int) ($h['created_by'] ?? 0);
        $rq = (string) ($h['requestor'] ?? '');
        $co = (string) ($h['company'] ?? '');
        $de = (string) ($h['department'] ?? '');
        $ar = (string) ($h['area'] ?? '');
        $st->bind_param('sissss', $lmrNo, $by, $rq, $co, $de, $ar);
        $ok = $st->execute();
        $id = $ok ? (int) $st->insert_id : 0;
        $st->close();

        $project = trim((string) ($h['project_customer'] ?? ''));
        if ($id && $project !== '' && purch_lmr_has_project($conn)) {
            $st = $conn->prepare('UPDATE purch_lmr_tb SET project_customer = ? WHERE lmr_id = ?');
            if (!$st || !$st->bind_param('si', $project, $id) || !$st->execute()) {
                throw new RuntimeException('project_customer: ' . $conn->error);      // buong LMR ay ibabalik (rollback)
            }
            $st->close();
        }
        $prepared = trim((string) ($h['prepared_by'] ?? ''));
        if ($id && $prepared !== '') {
            $st = $conn->prepare('UPDATE purch_lmr_tb SET prepared_by = ? WHERE lmr_id = ?');
            if (!$st || !$st->bind_param('si', $prepared, $id) || !$st->execute()) {
                throw new RuntimeException('prepared_by: ' . $conn->error);
            }
            $st->close();
        }
        return $id;
    }
}
