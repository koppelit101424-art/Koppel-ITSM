<?php
/*
 * ============================================================================
 *  IT LMR - LUMANG UNIT (date of purchase) AT IT BOX NG PRINT FORM
 * ============================================================================
 *  ANO ITO : Bawat item ng IT LMR ay puwedeng may "lumang unit" (sira o
 *            papalitan). IT lang ang nag-e-edit nito (admin Create / Edit LMR).
 *              request_type       -> defective | replacement | new (radio)
 *              old_item_id        -> asset ng requestor (item_tb); kusang
 *                                    natutukoy sa form, walang pinipili
 *              old_date_purchased -> ini-type ng IT; ginagamit LANG kapag
 *                                    walang Date Purchased ang asset
 *                                    (inilalagay din sa asset; save_request.php)
 *            IT box (bakanteng huling column ng print form):
 *              Date of purchase: 03-15-2021      (laging naka-print; guhit kapag walang record; N/A kapag New Request)
 *              For purchase | For issuance | Issued   (Source ng LMR item)
 *
 *  GAMIT   : require_once '.../shared/helpers/lmr_old_unit.php';
 *            lmr_old_unit_ready($conn)          -> BAGO ang begin_transaction()
 *            lmr_print_box($conn, 'IT-000123')  -> [request_id => text]
 *
 *  DATA    : request_tb, item_tb.date_purchased, request_issue_tb
 *  OUTPUT  : Tingnan sa bawat function. (Admin at user print ang gumagamit.)
 * ============================================================================
 */
require_once __DIR__ . '/schema_column.php';
require_once __DIR__ . '/request_types.php';

if (!function_exists('lmr_old_unit_ready')) {

    function lmr_old_unit_ready(mysqli $conn): bool
    {
        $a = itsm_column($conn, 'item_tb', 'date_purchased', 'DATE NULL DEFAULT NULL');
        $b = itsm_column($conn, 'request_tb', 'old_item_id', 'INT NULL DEFAULT NULL');
        $c = itsm_column($conn, 'request_tb', 'old_date_purchased', 'DATE NULL DEFAULT NULL');
        $d = itsm_column($conn, 'request_tb', 'request_type', 'VARCHAR(20) NULL DEFAULT NULL');
        return $a && $b && $c && $d;
    }

    /* Text ng IT box bawat item ng isang LMR (hindi pa naka-escape) */
    function lmr_print_box(mysqli $conn, string $lmrNo): array
    {
        $ready = lmr_old_unit_ready($conn);
        $has   = $conn->query("SHOW TABLES LIKE 'request_issue_tb'");
        $issue = $has && $has->num_rows > 0
            ? "EXISTS (SELECT 1 FROM request_issue_tb ri JOIN transaction_tb t ON t.transaction_id = ri.transaction_id
                        WHERE ri.request_id = r.request_id AND t.action = 'issued')"
            : '0';
        $src   = itsm_column($conn, 'request_tb', 'source', 'VARCHAR(10) NULL DEFAULT NULL') ? 'r.source' : 'NULL';
        $st = $conn->prepare("SELECT r.request_id, $src AS source, $issue AS issued, "
            . ($ready ? 'COALESCE(i.date_purchased, r.old_date_purchased)' : 'NULL') . ' AS purchased, ' . ($ready ? 'r.request_type' : 'NULL') . ' AS request_type
              FROM request_tb r ' . ($ready ? 'LEFT JOIN item_tb i ON i.item_id = r.old_item_id ' : '') . 'WHERE r.lmr_no = ?');
        $st->bind_param('s', $lmrNo);
        $st->execute();
        $out = [];
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $line = [];
            // Laging naka-print; walang record = guhit na masusulatan
            $line[] = 'Date of purchase: ' . (!empty($r['purchased']) ? date('m-d-Y', strtotime((string) $r['purchased']))
                : ($r['request_type'] === 'new' ? 'N/A' : '______________'));
            if ($r['issued'])                      $line[] = 'Issued';
            elseif ($r['source'] === 'purchase')   $line[] = 'For purchase';
            elseif ($r['source'] === 'stock')      $line[] = 'For issuance';
            $out[(int) $r['request_id']] = implode("\n", $line);
        }
        $st->close();
        return $out;
    }
}
