<?php
/*
 * ============================================================================
 *  IT LMR - STOCK SA ASSETS
 * ============================================================================
 *  ANO ITO : Pagbawas at pagbalik ng stock sa Assets (item_tb.quantity) para
 *            sa mga IT LMR item na "From Assets stock" (reserba), at ang
 *            link ng LMR item sa Issuance (transaction_tb) kapag in-issue
 *            mula sa Assets (right-click > Issue, o "Link issuance"):
 *              - Create / Edit (source = stock)        -> babawas
 *              - Delete, Rejected, Canceled, Edit qty  -> ibabalik
 *            Naka-record sa request_stock_tb kung ilan at saang asset
 *            (item_id) kinuha, para eksakto ang pagbalik.
 *            Ang reserba ay hindi Issuance: walang row sa transaction_tb.
 *            Kapag in-issue para sa LMR item: ibinabalik muna ang reserba
 *            (lmr_stock_release) bago ibawas ang issue, kaya isang beses
 *            lang nababawas. Link: request_issue_tb.
 *            request_tb.source = 'stock' | 'purchase' | NULL (luma; hindi alam)
 *
 *  GAMIT   : require_once __DIR__ . '/lmr_stock.php';
 *              lmr_stock_table($conn);   // BAGO ang begin_transaction()
 *              lmr_stock_take($conn, $requestId, $item, $desc, $qty);  // sa loob ng transaction
 *              lmr_stock_return($conn, $requestId);                     // sa loob ng transaction
 *              lmr_stock_taken($conn, [ids]);   // [request_id => qty]
 *              lmr_stock_release($conn, $requestId, $qty, $itemId); // bahagi ng reserba
 *              lmr_link_issue($conn, $requestId, $transactionId);   // i-link sa Issuance
 *              lmr_asset_stock($conn, [names]); // stock para sa suggestion
 *
 *  DATA    : item_tb (name, description, quantity), request_stock_tb
 *            Pagtutugma: kapag tugma ang description sa isang description
 *            ng item sa Assets -> ang mga asset lang na iyon ang
 *            babawasan; kung hindi -> lahat ng asset na may parehong
 *            pangalan. (Kapareho ng badge sa form.)
 *
 *  OUTPUT  : Tingnan ang bawat function. lmr_stock_take() ay nag-e-error
 *            (LmrStockError) kapag kulang ang stock.
 * ============================================================================
 */

require_once __DIR__ . '/lmr_helpers.php';     // lmr_utf8()

if (!function_exists('lmr_stock_take')) {

    /* Error kapag kulang ang stock (may ->available) */
    class LmrStockError extends RuntimeException
    {
        public int $available = 0;
    }

    /*
     * Gawin ang request_stock_tb kung wala pa (kagaya ng Logs table).
     * MAHALAGA: tawagin ito BAGO ang begin_transaction(). Ang CREATE TABLE
     * (kahit "IF NOT EXISTS") ay kusang nagko-commit sa MySQL, kaya kapag
     * nasa loob ng transaction ay hindi na mababawi ang nauna.
     */
    function lmr_stock_table(mysqli $conn): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $has = static function (string $table) use ($conn): bool {
            $r = $conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($table) . "'");   // hindi nagko-commit
            return $r && $r->num_rows > 0;
        };
        if (!$has('request_stock_tb')) {
            $conn->query("CREATE TABLE IF NOT EXISTS `request_stock_tb` (
                    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `request_id` INT          NOT NULL,
                    `item_id`    INT          NOT NULL,
                    `quantity`   INT          NOT NULL,
                    `created_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `request_id` (`request_id`),
                    KEY `item_id` (`item_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        }
        // Link ng LMR item sa Issuance (isang issuance = isang LMR item lang)
        if (!$has('request_issue_tb')) {
            $conn->query("CREATE TABLE IF NOT EXISTS `request_issue_tb` (
                    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `request_id`     INT          NOT NULL,
                    `transaction_id` INT          NOT NULL,
                    `linked_by`      INT          NULL,
                    `created_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `transaction_id` (`transaction_id`),
                    KEY `request_id` (`request_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        }
        // Source ng item: stock / purchase (NULL = luma, hindi alam)
        $col = $conn->query("SHOW COLUMNS FROM `request_tb` LIKE 'source'");
        if ($col && $col->num_rows === 0) {
            $conn->query("ALTER TABLE `request_tb` ADD COLUMN IF NOT EXISTS `source` VARCHAR(10) NULL DEFAULT NULL AFTER `status`");
        }
        // Hindi nagawa (hal. walang CREATE / ALTER na karapatan ang DB user):
        // itala, dahil walang lalabas na row sa IT LMR kapag kulang ang table
        $missing = array_filter(['request_stock_tb', 'request_issue_tb'], static fn($t) => !$has($t));
        $col = $conn->query("SHOW COLUMNS FROM `request_tb` LIKE 'source'");
        if (!$col || $col->num_rows === 0) {
            $missing[] = 'request_tb.source';
        }
        if ($missing && function_exists('log_system')) {
            log_system('error', 'schema_missing', 'IT LMR: could not create ' . implode(', ', $missing) . ': ' . $conn->error, [], 'it_lmr');
        }
        lmr_old_unit_ready($conn);      // request_tb.old_item_id / old_date_purchased (bago rin ang transaction)
        $done = true;
    }

    /* Description sa isang linya, hanggang 150 character (laki ng request_tb.description) */
    function lmr_desc_norm(?string $desc): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', lmr_utf8((string) $desc))), 0, 150);
    }

    /*
     * ------------------------------------------------------------------------
     *  lmr_stock_pool()  -> mga asset na puwedeng bawasan (naka-lock)
     * ------------------------------------------------------------------------
     *  DATA   : $item, $desc (galing sa form)
     *  OUTPUT : [ ['item_id' => 5, 'quantity' => 3], ... ] (pinakamarami muna);
     *           [] kapag wala sa Assets ang pangalan
     * ------------------------------------------------------------------------
     */
    function lmr_stock_pool(mysqli $conn, string $item, string $desc): array
    {
        $st = $conn->prepare('SELECT item_id, quantity, description FROM item_tb WHERE TRIM(name) = ? FOR UPDATE');
        $name = trim($item);
        $st->bind_param('s', $name);
        $st->execute();
        $all = $st->get_result()->fetch_all(MYSQLI_ASSOC);

        $want    = mb_strtolower(lmr_desc_norm($desc));
        $variant = array_values(array_filter($all, static fn($r) => $want !== '' && mb_strtolower(lmr_desc_norm($r['description'])) === $want));
        $pool    = $variant ?: $all;

        usort($pool, static fn($a, $b) => (int) $b['quantity'] <=> (int) $a['quantity']);
        return $pool;
    }

    /*
     * ------------------------------------------------------------------------
     *  lmr_stock_take()  -> bawasan ang stock para sa isang request
     * ------------------------------------------------------------------------
     *  DATA   : $requestId, $item, $desc, $qty  (dapat nasa transaction)
     *  OUTPUT : Walang return kapag OK. LmrStockError kapag wala sa Assets o
     *           kulang ang stock (->available = ilan ang meron).
     * ------------------------------------------------------------------------
     */
    function lmr_stock_take(mysqli $conn, int $requestId, string $item, string $desc, int $qty): void
    {
        if ($qty <= 0) {
            return;
        }
        $pool = lmr_stock_pool($conn, $item, $desc);
        if (!$pool) {
            $e = new LmrStockError('not in Assets');
            $e->available = 0;
            throw $e;
        }
        $available = array_sum(array_map(static fn($r) => max(0, (int) $r['quantity']), $pool));
        if ($qty > $available) {
            $e = new LmrStockError('not enough stock');
            $e->available = $available;
            throw $e;
        }

        $upd = $conn->prepare('UPDATE item_tb SET quantity = quantity - ? WHERE item_id = ? AND quantity >= ?');
        $rec = $conn->prepare('INSERT INTO request_stock_tb (request_id, item_id, quantity) VALUES (?, ?, ?)');
        $left = $qty;
        foreach ($pool as $r) {
            if ($left <= 0) {
                break;
            }
            $take = min($left, max(0, (int) $r['quantity']));
            if ($take <= 0) {
                continue;
            }
            $itemId = (int) $r['item_id'];
            $upd->bind_param('iii', $take, $itemId, $take);
            if (!$upd->execute() || $upd->affected_rows !== 1) {
                throw new RuntimeException('Stock update failed for item #' . $itemId);
            }
            $rec->bind_param('iii', $requestId, $itemId, $take);
            if (!$rec->execute()) {
                throw new RuntimeException($rec->error);
            }
            $left -= $take;
        }
    }

    /*
     * ------------------------------------------------------------------------
     *  lmr_stock_return()  -> ibalik ang lahat ng nabawas ng isang request
     * ------------------------------------------------------------------------
     *  DATA   : $requestId (dapat nasa transaction)
     *  OUTPUT : ilan ang naibalik (int)
     * ------------------------------------------------------------------------
     */
    function lmr_stock_return(mysqli $conn, int $requestId): int
    {
        $st = $conn->prepare('SELECT id, item_id, quantity FROM request_stock_tb WHERE request_id = ? FOR UPDATE');
        $st->bind_param('i', $requestId);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        if (!$rows) {
            return 0;
        }
        $upd = $conn->prepare('UPDATE item_tb SET quantity = quantity + ? WHERE item_id = ?');
        $total = 0;
        foreach ($rows as $r) {
            $q = (int) $r['quantity'];
            $itemId = (int) $r['item_id'];
            $upd->bind_param('ii', $q, $itemId);
            if (!$upd->execute()) {
                throw new RuntimeException($upd->error);
            }
            $total += $q;                   // kahit nabura na ang asset: tapos na ang record
        }
        $del = $conn->prepare('DELETE FROM request_stock_tb WHERE request_id = ?');
        $del->bind_param('i', $requestId);
        if (!$del->execute()) {
            throw new RuntimeException($del->error);
        }
        return $total;
    }

    /*
     * ------------------------------------------------------------------------
     *  lmr_stock_release()  -> ibalik ang BAHAGI ng reserba (para sa Issue)
     * ------------------------------------------------------------------------
     *  ANO ITO : Kapag in-issue ang isang LMR item mula sa Assets, ang reserba
     *            nito ay ibinabalik muna (hanggang $qty), una ang galing sa
     *            $preferItemId, para hindi dalawang beses mabawas.
     *  DATA    : $requestId, $qty, $preferItemId (dapat nasa transaction)
     *  OUTPUT  : [item_id => naibalik] (hal. [90 => 1])
     * ------------------------------------------------------------------------
     */
    function lmr_stock_release(mysqli $conn, int $requestId, int $qty, int $preferItemId = 0): array
    {
        $out = [];
        if ($qty <= 0) {
            return $out;
        }
        $st = $conn->prepare('SELECT id, item_id, quantity FROM request_stock_tb WHERE request_id = ?
                              ORDER BY (item_id = ?) DESC, id FOR UPDATE');
        $st->bind_param('ii', $requestId, $preferItemId);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);

        $addBack = $conn->prepare('UPDATE item_tb SET quantity = quantity + ? WHERE item_id = ?');
        $shrink  = $conn->prepare('UPDATE request_stock_tb SET quantity = quantity - ? WHERE id = ?');
        $drop    = $conn->prepare('DELETE FROM request_stock_tb WHERE id = ?');
        $left = $qty;
        foreach ($rows as $r) {
            if ($left <= 0) {
                break;
            }
            $take   = min($left, (int) $r['quantity']);
            $itemId = (int) $r['item_id'];
            $rowId  = (int) $r['id'];
            $addBack->bind_param('ii', $take, $itemId);
            if (!$addBack->execute()) {
                throw new RuntimeException($addBack->error);
            }
            if ($take >= (int) $r['quantity']) {
                $drop->bind_param('i', $rowId);
                $ok = $drop->execute();
            } else {
                $shrink->bind_param('ii', $take, $rowId);
                $ok = $shrink->execute();
            }
            if (!$ok) {
                throw new RuntimeException($conn->error);
            }
            $out[$itemId] = ($out[$itemId] ?? 0) + $take;
            $left -= $take;
        }
        return $out;
    }

    /* Reserba ng isang request sa isang asset (para sa Issue pop-up) */
    function lmr_reserved_on(mysqli $conn, int $requestId, int $itemId): int
    {
        $st = $conn->prepare('SELECT COALESCE(SUM(quantity), 0) FROM request_stock_tb WHERE request_id = ? AND item_id = ?');
        $st->bind_param('ii', $requestId, $itemId);
        $st->execute();
        return (int) $st->get_result()->fetch_row()[0];
    }

    /*
     * ------------------------------------------------------------------------
     *  lmr_link_issue()  -> i-link ang Issuance sa LMR item
     * ------------------------------------------------------------------------
     *  DATA    : $requestId, $transactionId (dapat nasa transaction)
     *  OUTPUT  : true kapag na-link; false kapag naka-link na sa iba
     * ------------------------------------------------------------------------
     */
    function lmr_link_issue(mysqli $conn, int $requestId, int $transactionId): bool
    {
        $me = (int) ($_SESSION['user_id'] ?? 0);
        $st = $conn->prepare('INSERT IGNORE INTO request_issue_tb (request_id, transaction_id, linked_by) VALUES (?, ?, ?)');
        $st->bind_param('iii', $requestId, $transactionId, $me);
        if (!$st->execute()) {
            throw new RuntimeException($st->error);
        }
        return $st->affected_rows === 1;
    }

    /* Ilan ang kinuha sa stock ng bawat request: [request_id => qty] */
    function lmr_stock_taken(mysqli $conn, array $ids = []): array
    {
        lmr_stock_table($conn);
        $sql = 'SELECT request_id, SUM(quantity) q FROM request_stock_tb';
        $ids = array_values(array_filter(array_map('intval', $ids), static fn($i) => $i > 0));
        if ($ids) {
            $sql .= ' WHERE request_id IN (' . implode(',', $ids) . ')';   // mga int lang
        }
        $out = [];
        $res = $conn->query($sql . ' GROUP BY request_id');
        while ($res && $r = $res->fetch_row()) {
            $out[(int) $r[0]] = (int) $r[1];
        }
        return $out;
    }

    /*
     * ------------------------------------------------------------------------
     *  lmr_asset_stock()  -> stock para sa suggestion ng Item / Description
     * ------------------------------------------------------------------------
     *  DATA   : $names (optional; walang laman = lahat ng item)
     *  OUTPUT : [ 'items' => [ ['id','name','dept' (type),'stock'] ],
     *             'descs' => [ ['id','name' (desc),'dept' (item),'item','stock'] ] ]
     * ------------------------------------------------------------------------
     */
    function lmr_asset_stock(mysqli $conn, array $names = []): array
    {
        $where = "TRIM(i.name) <> ''";
        $names = array_values(array_filter(array_map(static fn($n) => trim((string) $n), $names), 'strlen'));
        if ($names) {
            $where .= ' AND TRIM(i.name) IN (' . implode(',', array_map(static fn($n) => "'" . $conn->real_escape_string($n) . "'", $names)) . ')';
        }

        $items = [];
        $res = $conn->query("SELECT TRIM(i.name) AS name, GROUP_CONCAT(DISTINCT t.type_name ORDER BY t.type_name SEPARATOR ', ') AS types,
                                    SUM(GREATEST(i.quantity, 0)) AS stock
                             FROM item_tb i LEFT JOIN item_type t ON t.type_id = i.type_id
                             WHERE $where GROUP BY TRIM(i.name) ORDER BY TRIM(i.name)");
        while ($res && $r = $res->fetch_assoc()) {
            $items[] = ['id' => count($items) + 1, 'name' => (string) $r['name'], 'dept' => (string) $r['types'], 'stock' => (int) $r['stock']];
        }

        // Bawat description (isang linya, 150 char); pinagsasama ang magkapareho
        $descs = [];
        $res = $conn->query("SELECT TRIM(i.name) AS name, i.description, GREATEST(i.quantity, 0) AS stock
                             FROM item_tb i WHERE $where AND TRIM(COALESCE(i.description, '')) <> ''");
        $byKey = [];
        while ($res && $r = $res->fetch_assoc()) {
            $name = lmr_utf8((string) $r['name']);
            $desc = lmr_desc_norm($r['description']);
            if ($desc === '') {
                continue;
            }
            $k = mb_strtolower($name . '|' . $desc);
            if (!isset($byKey[$k])) {
                $byKey[$k] = ['name' => $desc, 'dept' => $name, 'item' => $name, 'stock' => 0];
            }
            $byKey[$k]['stock'] += (int) $r['stock'];
        }
        $descs = array_values($byKey);
        usort($descs, static fn($a, $b) => [mb_strtolower($a['item']), -$a['stock']] <=> [mb_strtolower($b['item']), -$b['stock']]);
        foreach ($descs as $i => &$d) {
            $d = ['id' => $i + 1] + $d;
        }
        unset($d);

        return ['items' => lmr_utf8($items), 'descs' => $descs];
    }
}
