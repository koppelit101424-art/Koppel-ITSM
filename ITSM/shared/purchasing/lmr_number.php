<?php
/*
 * ============================================================================
 *  PURCHASING LMR - SERIES NUMBER PAGKA-APPROVE
 * ============================================================================
 *  ANO ITO : Ang bagong LMR ay may reference lang (REQ-000203). Kapag naging
 *            "LMR Approved" (o mas malayong status) ang kahit isang item, saka
 *            ibinibigay ang opisyal na LMR No. (hal. KOP-SVC-2611-00012) sa
 *            BUONG LMR. Kaya walang dalawang LMR na pareho ang series, at
 *            walang nasasayang na numero sa hindi na-approve.
 *            Ang Rejected / Cancelled na galing sa Pending ay REQ pa rin.
 *
 *  GAMIT   : if (!purch_number_lock($conn)) ...busy...
 *            $conn->begin_transaction();  ...UPDATE status...
 *            $new = purch_assign_numbers($conn, $requestIds, $userId);
 *            $conn->commit();  purch_number_unlock($conn);
 *            (Dapat mauna ang lock sa transaction para makita ang pinakahuling numero.)
 *
 *  DATA    : purch_lmr_tb (lmr_no, ref_no), purch_request_tb, purch_request_history_tb
 *            Prefix: company / department / area ng GUMAWA (lmr_prefix.php)
 *
 *  OUTPUT  : purch_assign_numbers() -> [ 'REQ-000203' => 'KOP-SVC-2611-00012', ... ]
 *            May error = exception (ibabalik ng tumawag ang buong transaction)
 * ============================================================================
 */
require_once __DIR__ . '/../config/purchasing.php';
require_once __DIR__ . '/lmr_prefix.php';
require_once __DIR__ . '/lmr_schema.php';

if (!function_exists('purch_assign_numbers')) {

    function purch_number_lock(mysqli $conn): bool
    {
        purch_lmr_schema($conn);                                // CREATE / ALTER bago ang transaction
        purch_prefix_table($conn);
        $r = $conn->query("SELECT GET_LOCK('itsm_purch_lmr_no', 10)");
        return $r && (int) $r->fetch_row()[0] === 1;
    }
    function purch_number_unlock(mysqli $conn): void
    {
        $conn->query("SELECT RELEASE_LOCK('itsm_purch_lmr_no')");
    }

    /* Reference ng bagong LMR: galing sa lmr_id kaya hindi nauulit */
    function purch_ref_no(int $lmrId): string
    {
        return 'REQ-' . str_pad((string) $lmrId, 6, '0', STR_PAD_LEFT);
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_lmr_labels()  -> ipapakitang LMR No. habang hindi pa approved
     * ------------------------------------------------------------------------
     *  ANO ITO : Ang REQ-000203 ay panloob na susi lang. Sa user, ang prefix na
     *            makukuha nito pagka-approve + XXXXX (hal. KOP-SVC-2612-XXXXX).
     *            Parehong patakaran ng purch_assign_numbers() (company /
     *            department / area ng GUMAWA). Ang YYMM ay ngayong buwan; puwede
     *            pang magbago kapag sa ibang buwan na-approve.
     *  DATA   : mga lmr_no (REQ-… lang ang pinapalitan)
     *  OUTPUT : [ 'REQ-000203' => 'KOP-SVC-2612-XXXXX', ... ]
     * ------------------------------------------------------------------------
     */
    function purch_lmr_labels(mysqli $conn, array $nos): array
    {
        $nos = array_values(array_unique(array_filter(array_map('trim', $nos), static fn($n) => preg_match('/^REQ-\d+$/', $n))));
        if (!$nos || !purch_lmr_has_ref($conn)) return [];
        $in  = "'" . implode("','", array_map([$conn, 'real_escape_string'], $nos)) . "'";
        $res = $conn->query("SELECT h.lmr_no, u.user_id, u.company, u.department, u.area, h.company AS h_company, h.department AS h_department, h.area AS h_area
                               FROM purch_lmr_tb h LEFT JOIN user_tb u ON u.user_id = h.created_by
                              WHERE h.lmr_no IN ($in) AND h.lmr_no = h.ref_no");
        if (!$res) return [];
        $cfg = purch_prefix_config($conn);
        $out = [];
        foreach ($res->fetch_all(MYSQLI_ASSOC) as $l) {
            $own = $l['user_id'] !== null;
            $out[$l['lmr_no']] = purch_lmr_prefix($conn, $own ? $l['company'] : $l['h_company'], $own ? $l['department'] : $l['h_department'], $own ? $l['area'] : $l['h_area'], $cfg) . '-XXXXX';
        }
        return $out;
    }
    /* Isang LMR No. para ipakita (hindi REQ-… : ibinabalik nang buo) */
    function purch_lmr_label(mysqli $conn, string $no): string
    {
        return purch_lmr_labels($conn, [$no])[trim($no)] ?? $no;
    }

    function purch_assign_numbers(mysqli $conn, array $ids, int $by): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids || !purch_lmr_has_ref($conn)) return [];
        $run = static function (string $sql, string $types, ...$v) use ($conn) {
            $st = $conn->prepare($sql);
            if (!$st || !$st->bind_param($types, ...$v) || !$st->execute()) throw new RuntimeException('LMR number: ' . $conn->error);
            return $st;
        };
        // Approved na = lampas sa Pending, at hindi Rejected / Cancelled / Closed.
        // Naka-ON ang approval: DAPAT may pirma ng Approver (puwede nang umusad ang status bago ma-approve,
        // pero ang LMR No. ay sa approval lang ibinibigay).
        require_once __DIR__ . '/purch_approval.php';
        $live = array_diff(purch_statuses(), ['pending', 'rejected', 'closed', 'cancelled']);
        $in   = "'" . implode("','", array_map([$conn, 'real_escape_string'], $live)) . "'";
        $need = pa_active($conn) ? " AND EXISTS (SELECT 1 FROM purch_approval_tb a WHERE a.lmr_id = h.lmr_id AND a.stage = 'approve')" : '';
        $want = $conn->query("SHOW COLUMNS FROM purch_lmr_tb LIKE 'wanted_no'")->num_rows > 0;
        $res  = $conn->query('SELECT DISTINCT h.lmr_id, h.lmr_no, u.company, u.department, u.area, h.company AS h_company, h.department AS h_department, h.area AS h_area, u.user_id'
                             . ($want ? ', h.wanted_no' : ", '' AS wanted_no") . '
                                FROM purch_request_tb r
                                JOIN purch_lmr_tb h ON h.lmr_id = r.lmr_id
                                LEFT JOIN user_tb u ON u.user_id = h.created_by
                               WHERE r.request_id IN (' . implode(',', $ids) . ") AND h.lmr_no = h.ref_no AND LOWER(TRIM(r.status)) IN ($in)$need
                               ORDER BY h.lmr_id");
        if (!$res) throw new RuntimeException('LMR number: ' . $conn->error);
        $new = [];
        foreach ($res->fetch_all(MYSQLI_ASSOC) as $l) {
            $own = $l['user_id'] !== null;
            $no  = '';
            $w   = trim((string) ($l['wanted_no'] ?? ''));                  // tinype sa Create (Change LMR number): kung hindi pa nagamit
            if ($w !== '') {
                $chk = $conn->prepare('SELECT 1 FROM purch_lmr_tb WHERE lmr_no = ? UNION SELECT 1 FROM purch_request_tb WHERE lmr_no = ? LIMIT 1');
                $chk->bind_param('ss', $w, $w);
                $chk->execute();
                if (!$chk->get_result()->num_rows) $no = $w;
            }
            if ($no === '') $no = purch_next_lmr_no($conn, $own ? $l['company'] : $l['h_company'], $own ? $l['department'] : $l['h_department'], $own ? $l['area'] : $l['h_area'])['lmr_no'];
            $run('UPDATE purch_lmr_tb SET lmr_no = ? WHERE lmr_id = ?', 'si', $no, (int) $l['lmr_id']);          // UNIQUE: huling harang sa doble
            $run('UPDATE purch_request_tb SET lmr_no = ? WHERE lmr_id = ?', 'si', $no, (int) $l['lmr_id']);
            $json = json_encode(['lmr_no' => ['old' => $l['lmr_no'], 'new' => $no]]);
            $run("INSERT INTO purch_request_history_tb (request_id, changed_by, comment, changes_json)
                  SELECT request_id, ?, '', ? FROM purch_request_tb WHERE lmr_id = ?", 'isi', $by, $json, (int) $l['lmr_id']);
            $new[$l['lmr_no']] = $no;
        }
        return $new;
    }
}
