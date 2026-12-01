<?php
/*
 * ============================================================================
 *  ISSUANCE HELPERS (isang issue / borrow na may maraming item)
 * ============================================================================
 *  ANO ITO : Ang "issuance" ay isang pagbibigay ng isa o maraming item sa
 *            isang user (hal. ISS-2026-00012: Laptop + Charger + Mouse).
 *            Header: issuance_tb. Bawat item: transaction_tb row pa rin, may
 *            issuance_id (kaya gumagana pa rin ang Return / Edit / Print /
 *            IT LMR / User Assets bawat item). Ang status ay galing sa mga
 *            item (walang status sa header).
 *
 *  GAMIT   : require_once __DIR__ . '/issuance_helpers.php';
 *            issuance_ready($conn)                 -> naka-migrate na ba
 *            issuance_create($conn, [...])         -> ['id', 'no']  (sa loob ng transaction)
 *            issuance_no_format($id, $action, $date)
 *            issuance_get($conn, $id)              -> header o null
 *
 *  DATA    : issuance_tb, transaction_tb.issuance_id
 *            (ginawa ng scripts/migrate_issuance.php)
 *  OUTPUT  : Tingnan sa bawat function.
 * ============================================================================
 */
require_once __DIR__ . '/issuance_reason.php';

if (!function_exists('issuance_ready')) {

    function issuance_ready(mysqli $conn): bool
    {
        static $ready = null;
        if ($ready === null) {
            $r = $conn->query("SELECT COUNT(*) FROM information_schema.COLUMNS
                               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'transaction_tb' AND COLUMN_NAME = 'issuance_id'");
            $ready = $r && (int) $r->fetch_row()[0] > 0;
        }
        return $ready;
    }

    /* "ISS-2026-00012" (Issue) o "BRW-2026-00012" (Borrow) */
    function issuance_no_format(int $id, string $action, string $date): string
    {
        $year = substr($date, 0, 4) ?: date('Y');
        return ($action === 'borrowed' ? 'BRW' : 'ISS') . '-' . $year . '-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
    }

    /*
     * Bagong header (dapat nasa loob ng transaction ng tumawag).
     * DATA   : ['user_id', 'action', 'action_date', 'remarks', 'reason' (optional)]
     * OUTPUT : ['id' => 12, 'no' => 'ISS-2026-00012']
     */
    function issuance_create(mysqli $conn, array $h): array
    {
        $by = (int) ($_SESSION['user_id'] ?? 0) ?: null;
        $s = $conn->prepare('INSERT INTO issuance_tb (user_id, action, action_date, remarks, created_by) VALUES (?, ?, ?, ?, ?)');
        $s->bind_param('isssi', $h['user_id'], $h['action'], $h['action_date'], $h['remarks'], $by);
        $s->execute();
        $id = (int) $s->insert_id;
        $s->close();
        if (($h['reason'] ?? '') !== '' && issuance_reason_ready($conn)) {
            $s = $conn->prepare('UPDATE issuance_tb SET reason = ? WHERE issuance_id = ?');
            $s->bind_param('si', $h['reason'], $id);
            $s->execute();
            $s->close();
        }
        $no = issuance_no_format($id, $h['action'], $h['action_date']);
        $s = $conn->prepare('UPDATE issuance_tb SET issuance_no = ? WHERE issuance_id = ?');
        $s->bind_param('si', $no, $id);
        $s->execute();
        $s->close();
        return ['id' => $id, 'no' => $no];
    }

    function issuance_get(mysqli $conn, int $id): ?array
    {
        $s = $conn->prepare('SELECT s.*, u.fullname FROM issuance_tb s LEFT JOIN user_tb u ON u.user_id = s.user_id WHERE s.issuance_id = ?');
        $s->bind_param('i', $id);
        $s->execute();
        $row = $s->get_result()->fetch_assoc();
        $s->close();
        return $row ?: null;
    }

    /*
     * Listahan ng user para sa "Issue To" / "Borrowed By" (itsm_combo.js).
     * Parehong tuntunin ng dating pop-up: lmr = mga Pending LMR No ng user na
     * HINDI consumable (Issue: sila lang ang puwedeng piliin).
     * OUTPUT : [ ['id', 'name', 'dept', 'lmr' => 'IT-101131, IT-101125'], ... ]
     */
    function issuance_user_list(mysqli $conn): array
    {
        require_once __DIR__ . '/../../ticket/includes/lmr_helpers.php';
        $pending = [];
        $res = $conn->query("SELECT user_id, lmr_no, item FROM request_tb WHERE LOWER(TRIM(status)) = 'pending' ORDER BY lmr_no");
        while ($res && $r = $res->fetch_assoc()) {
            if (lmr_is_consumable($conn, $r['item'])) continue;
            $pending[(int) $r['user_id']][(string) $r['lmr_no']] = true;
        }
        $out = [];
        $users = $conn->query('SELECT user_id, fullname, department, area FROM user_tb WHERE is_active = 1 ORDER BY fullname ASC');
        while ($users && $u = $users->fetch_assoc()) {
            foreach ($u as $k => $v) {
                if (is_string($v) && $v !== '' && !mb_check_encoding($v, 'UTF-8')) $u[$k] = mb_convert_encoding($v, 'UTF-8', 'Windows-1252');
            }
            $place = '';
            foreach (['department', 'area'] as $k) {
                $v = trim((string) ($u[$k] ?? ''));
                if ($v !== '' && strtoupper($v) !== 'N/A') { $place = $v; break; }
            }
            $out[] = ['id' => (int) $u['user_id'], 'name' => (string) $u['fullname'], 'dept' => $place,
                      'lmr' => implode(', ', array_keys($pending[(int) $u['user_id']] ?? []))];
        }
        return $out;
    }

    /*
     * Remarks ng isang pagbalik (Return Items): isang beses, sa issuance.
     * Idinadagdag sa dulo (may petsa), hal. "[11-27-2026] Kumpleto, walang sira".
     * (dapat nasa transaction ng tumawag; walang gagawin kapag walang laman)
     */
    function issuance_add_return_remarks(mysqli $conn, int $id, string $date, string $remarks): void
    {
        $remarks = trim($remarks);
        if ($remarks === '' || !$id) return;
        $line = '[' . date('m-d-Y', strtotime($date) ?: time()) . '] ' . $remarks;
        $s = $conn->prepare("UPDATE issuance_tb SET return_remarks = IF(IFNULL(return_remarks, '') = '', ?, CONCAT(return_remarks, '\n', ?)) WHERE issuance_id = ?");
        $s->bind_param('ssi', $line, $line, $id);
        $s->execute();
        $s->close();
    }
}
