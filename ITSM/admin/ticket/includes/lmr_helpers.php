<?php
/*
 * ============================================================================
 *  IT LMR HELPERS
 * ============================================================================
 *  ANO ITO : Mga pinagsasaluhang function ng IT LMR page (ticket/requests.php)
 *            at ng mga AJAX nito (save_request, update_status_lmr,
 *            delete_requests), para iisa lang ang itsura ng row at ang
 *            listahan ng status.
 *
 *  GAMIT   : require_once __DIR__ . '/lmr_helpers.php';   (mula sa includes/)
 *            lmr_rows($conn)            -> lahat ng request
 *            lmr_rows($conn, [5, 9])    -> mga napiling request lang
 *            lmr_row_html($row)         -> <tr> ng isang request
 *            lmr_status_key('proceed request') -> 'proceed request'
 *            lmr_json([...], 200)       -> JSON na sagot + exit
 *
 *  DATA    : request_tb (+ ticket_tb para sa ticket number)
 *
 *  OUTPUT  : HTML ng <tr>, arrays ng request, o JSON.
 * ============================================================================
 */

require_once __DIR__ . '/../../../shared/config/purchasing.php';   // purch_staff_sql()
require_once __DIR__ . '/../../../shared/helpers/lmr_old_unit.php';   // lumang unit (date of purchase)

if (!function_exists('lmr_statuses')) {

    /*
     * ------------------------------------------------------------------------
     *  lmr_statuses()
     * ------------------------------------------------------------------------
     *  OUTPUT : [ 'pending' => ['label' => 'Pending', 'icon' => ..., 'tone' => ...], ... ]
     *           Ang mga ito ang mapipili sa Change Status / Create / Edit.
     *           tone = kulay ng pill (lmr_table.css)
     * ------------------------------------------------------------------------
     */
    function lmr_statuses(): array
    {
        return [
            'pending'         => ['label' => 'Pending',         'icon' => 'fa-clock',         'tone' => 'amber'],
            'proceed request' => ['label' => 'Proceed Request', 'icon' => 'fa-forward',       'tone' => 'blue'],
            'on stock'        => ['label' => 'On Stock',        'icon' => 'fa-box',           'tone' => 'green'],
            'closed'          => ['label' => 'Closed',          'icon' => 'fa-lock',          'tone' => 'slate'],
            'rejected'        => ['label' => 'Rejected',        'icon' => 'fa-circle-xmark',  'tone' => 'red'],
            'canceled'        => ['label' => 'Canceled',        'icon' => 'fa-ban',           'tone' => 'gray'],
        ];
    }

    /* Lumang status sa database na wala na sa listahan (para sa kulay lang) */
    function lmr_legacy_tone(string $key): string
    {
        $map = ['received' => 'green', 'delivered' => 'green', 'approved' => 'green',
                'requesting item' => 'blue', 'checking request' => 'blue', 'canvassing' => 'blue'];
        return $map[$key] ?? 'gray';
    }

    /* "Proceed Request" / "proceed request " -> "proceed request" */
    function lmr_status_key(?string $status): string
    {
        return strtolower(trim((string) $status));
    }

    /* Para ipakita: "proceed request" -> "Proceed Request" */
    function lmr_status_label(?string $status): string
    {
        $key = lmr_status_key($status);
        $all = lmr_statuses();
        return $all[$key]['label'] ?? ucwords($key);
    }

    /*
     * ------------------------------------------------------------------------
     *  lmr_rows()
     * ------------------------------------------------------------------------
     *  DATA   : $conn, $ids (optional; walang laman = lahat)
     *  OUTPUT : array ng rows mula sa request_tb (+ t_number,
     *           purchaser_name, stock_taken = reserba sa Assets, source,
     *           issued_qty / issued_trns = hawak pa ng user mula sa Assets,
     *           returned_qty = naibalik na sa Assets),
     *           bago-una
     * ------------------------------------------------------------------------
     */
    function lmr_rows(mysqli $conn, array $ids = []): array
    {
        lmr_stock_table($conn);             // kailangan ng JOIN sa ibaba
        $old  = lmr_old_unit_ready($conn);   // lumang unit + date of purchase
        $oldS = $old ? ', r.request_type, r.old_item_id, r.old_date_purchased, oi.item_code, oi.name, oi.brand, oi.model, oi.serial_number, oi.date_purchased' : '';
        $oldJ = $old ? ' LEFT JOIN item_tb oi ON oi.item_id = r.old_item_id' : '';
        $sql = "SELECT r.request_id, r.lmr_no, r.user_id, r.requestor,
                       r.department AS request_department, r.item, r.description,
                       r.quantity, r.UoM, r.date_needed, r.remarks, r.status,
                       r.ticket_id, r.created_by, r.date_created, r.purchaser_id,
                       t.ticket_number AS t_number,
                       p.fullname AS purchaser_name,
                       COALESCE(s.taken, 0) AS stock_taken, r.source,
                       COALESCE(iss.qty, 0) AS issued_qty, iss.trns AS issued_trns,
                       COALESCE(iss.ret, 0) AS returned_qty$oldS
                FROM request_tb r
                LEFT JOIN ticket_tb t ON t.ticket_id = r.ticket_id
                LEFT JOIN user_tb p   ON p.user_id = r.purchaser_id AND r.purchaser_id > 0$oldJ
                LEFT JOIN (SELECT request_id, SUM(quantity) AS taken FROM request_stock_tb GROUP BY request_id) s
                       ON s.request_id = r.request_id
                LEFT JOIN (SELECT ri.request_id,
                                  -- hawak pa ng user (hindi pa naibabalik)
                                  SUM(IF(tx.action = 'issued', tx.quantity, 0)) AS qty,
                                  GROUP_CONCAT(IF(tx.action = 'issued', tx.transaction_id, NULL) ORDER BY tx.transaction_id) AS trns,
                                  -- naibalik na sa Assets
                                  SUM(IF(tx.action = 'returned', tx.quantity, 0)) AS ret
                           FROM request_issue_tb ri JOIN transaction_tb tx ON tx.transaction_id = ri.transaction_id
                           GROUP BY ri.request_id) iss
                       ON iss.request_id = r.request_id";

        $ids = array_values(array_filter(array_map('intval', $ids), static fn($id) => $id > 0));
        if ($ids) {
            $sql .= ' WHERE r.request_id IN (' . implode(',', $ids) . ')';   // mga int lang
        }
        $sql .= ' ORDER BY r.request_id DESC';

        $result = $conn->query($sql);
        return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    }

    /* Label ng isang asset: "LAP123401 · Laptop Dell 3420 · SN ABC" (walang ulit at walang N/A) */
    function lmr_unit_label(array $i): string
    {
        $clean = static fn($v) => ($v = trim((string) $v)) !== '' && strtoupper($v) !== 'N/A' ? $v : '';
        $name  = implode(' ', array_unique(array_filter([$clean($i['name'] ?? ''), $clean($i['brand'] ?? ''), $clean($i['model'] ?? '')])));
        $sn    = $clean($i['serial_number'] ?? '');
        $label = implode(' · ', array_filter([$clean($i['item_code'] ?? ''), $name, $sn !== '' ? 'SN ' . $sn : '']));
        return $label !== '' ? $label : 'Deleted asset';
    }

    /* Petsa para sa table: "2026-11-20" -> "11-20-2026" (blangko kapag wala) */
    function lmr_date(?string $date): string
    {
        if (!$date || strpos($date, '0000-00-00') === 0) {
            return '';
        }
        $ts = strtotime($date);
        return $ts ? date('m-d-Y', $ts) : '';
    }

    /*
     * ------------------------------------------------------------------------
     *  lmr_purchasers()  -> mga pwedeng purchaser
     * ------------------------------------------------------------------------
     *  ANO ITO : Aktibong user ng Purchasing department (kaparehong tuntunin
     *            ng Purchasing LMR, shared/purchasing/assign_request.php).
     *  OUTPUT  : [ ['id' => 109, 'name' => '...', 'dept' => 'Purchasing'], ... ]
     * ------------------------------------------------------------------------
     */
    function lmr_purchasers(mysqli $conn): array
    {
        $out = [];
        $res = $conn->query("SELECT user_id, fullname, department FROM user_tb
                             WHERE " . purch_staff_sql() . " AND is_active = 1
                             ORDER BY fullname");
        while ($res && $u = $res->fetch_assoc()) {
            $out[] = ['id' => (int) $u['user_id'], 'name' => (string) $u['fullname'], 'dept' => (string) $u['department']];
        }
        return lmr_utf8($out);
    }

    /* Valid na purchaser ba? (Purchasing department; puwedeng hindi na aktibo
       kapag siya na ang dating naka-assign) */
    function lmr_is_purchaser(mysqli $conn, int $userId): bool
    {
        $st = $conn->prepare("SELECT 1 FROM user_tb WHERE user_id = ? AND " . purch_staff_sql() . " LIMIT 1");
        $st->bind_param('i', $userId);
        $st->execute();
        return (bool) $st->get_result()->fetch_row();
    }

    /*
     * ------------------------------------------------------------------------
     *  lmr_utf8()  -> ayusin ang text na hindi valid na UTF-8
     * ------------------------------------------------------------------------
     *  ANO ITO : Latin1 ang koneksyon sa database, kaya ang "ñ" (hal.
     *            "Quinquiño") ay dumarating bilang isang byte (Windows-1252).
     *            Kapag hindi inayos, blangko ang json_encode / htmlspecialchars
     *            at hindi mabubuksan ang row (Edit, Details, Print).
     *  DATA    : $row - isang row (array) o isang value
     *  OUTPUT  : Parehong row / value, UTF-8 na ang lahat ng text.
     * ------------------------------------------------------------------------
     */
    function lmr_utf8($v)
    {
        if (is_array($v)) {
            return array_map('lmr_utf8', $v);
        }
        if (is_string($v) && $v !== '' && !mb_check_encoding($v, 'UTF-8')) {
            return mb_convert_encoding($v, 'UTF-8', 'Windows-1252');
        }
        return $v;
    }

    /*
     * ------------------------------------------------------------------------
     *  lmr_source_info()  -> paano ibinibigay ang item
     * ------------------------------------------------------------------------
     *  DATA   : data ng row (issued_qty, issued_trns, stock_taken, source, quantity)
     *  OUTPUT : ['key' => issued|returned|reserved|purchase|unset, 'label', 'title']
     *             issued   -> hawak pa ng user (naka-link na Issuance)
     *             returned -> naibalik na sa Assets (bumalik ang stock)
     *             reserved -> nakareserba sa stock ng Assets
     *             purchase -> bibilhin
     *             unset    -> lumang LMR na walang tala (hindi "For purchase")
     * ------------------------------------------------------------------------
     */
    function lmr_source_info(array $d): array
    {
        $qty = (int) ($d['quantity'] ?? 0);
        if (($d['issued_qty'] ?? 0) > 0) {
            $n = (int) $d['issued_qty'];
            $r = (int) ($d['returned_qty'] ?? 0);
            return ['key' => 'issued', 'label' => 'Issued from Assets' . ($n < $qty ? " ($n of $qty)" : '') . ($r ? ", $r returned" : ''),
                    'title' => 'Issuance #' . implode(', #', $d['issued_trns'] ?? [])];
        }
        if (($d['returned_qty'] ?? 0) > 0) {
            return ['key' => 'returned', 'label' => 'Returned to Assets', 'title' => (int) $d['returned_qty'] . ' returned; stock added back'];
        }
        if (($d['stock_taken'] ?? 0) > 0) {
            return ['key' => 'reserved', 'label' => 'Reserved from Assets', 'title' => (int) $d['stock_taken'] . ' reserved in Assets stock'];
        }
        if (($d['source'] ?? '') === 'purchase') {
            return ['key' => 'purchase', 'label' => 'For purchase', 'title' => 'To be purchased'];
        }
        if (($d['source'] ?? '') === 'stock') {
            return ['key' => 'unset', 'label' => 'From Assets (not reserved)', 'title' => 'Stock was returned (Rejected / Canceled)'];
        }
        return ['key' => 'unset', 'label' => 'Not set', 'title' => 'No record yet. Use "Link issuance" in Details if it was issued from Assets.'];
    }

    /*
     * ------------------------------------------------------------------------
     *  lmr_row_html()
     * ------------------------------------------------------------------------
     *  DATA   : $row - isang row mula sa lmr_rows()
     *  OUTPUT : <tr> para sa #requestsTable. Nasa data-request ang buong
     *           detalye (JSON) na ginagamit ng Edit, Print at CSV.
     *           Ayos ng column (C = may maliit na linya sa Compact,
     *           X = Expand lang; tugma sa COLUMNS ng lmr_requests.js):
     *             [check] LMR, Requestor C, Department X, Ticket X, Item C,
     *             Description X, Qty C, UoM X, Created X, Status, Needed,
     *             Source X, Purchaser X, Remarks X, [⋮]
     * ------------------------------------------------------------------------
     */
    function lmr_row_html(array $row): string
    {
        $row = lmr_utf8($row);
        $h   = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $id  = (int) $row['request_id'];
        $key = lmr_status_key($row['status']);
        $all = lmr_statuses();
        $tone  = $all[$key]['tone'] ?? lmr_legacy_tone($key);
        $label = lmr_status_label($row['status']);

        $neededIso  = ($row['date_needed'] && strpos($row['date_needed'], '0000') !== 0) ? date('Y-m-d', strtotime($row['date_needed'])) : '';
        $createdIso = ($row['date_created'] && strpos($row['date_created'], '0000') !== 0) ? date('Y-m-d', strtotime($row['date_created'])) : '';

        $data = [
            'id'          => $id,
            'lmr_no'      => (string) $row['lmr_no'],
            'user_id'     => (int) $row['user_id'],
            'requestor'   => (string) $row['requestor'],
            'department'  => (string) $row['request_department'],
            'ticket_id'   => (int) $row['ticket_id'],
            'ticket'      => (string) ($row['t_number'] ?? ''),
            'item'        => (string) $row['item'],
            'description' => (string) $row['description'],
            'quantity'    => (int) $row['quantity'],
            'uom'         => (string) $row['UoM'],
            'date_needed' => $neededIso,
            'needed'      => lmr_date($row['date_needed']),
            'created'     => lmr_date($row['date_created']),
            'created_iso' => $createdIso,
            'remarks'     => (string) $row['remarks'],
            'status'      => $key,
            'status_label'=> $label,
            'created_by'  => (int) $row['created_by'],
            'purchaser_id'=> (int) ($row['purchaser_id'] ?? 0),
            'purchaser'   => (string) ($row['purchaser_name'] ?? ''),
            'stock_taken' => (int) ($row['stock_taken'] ?? 0),
            'source'      => (string) ($row['source'] ?? ''),
            'issued_qty'  => (int) ($row['issued_qty'] ?? 0),
            'issued_trns' => array_map('intval', array_filter(explode(',', (string) ($row['issued_trns'] ?? '')))),
            'returned_qty'=> (int) ($row['returned_qty'] ?? 0),
            // Lumang unit (sira / papalitan): petsa ng asset muna, saka ang ini-type ng IT
            'request_type' => (string) ($row['request_type'] ?? ''),
            'request_type_label' => request_type_label($row['request_type'] ?? ''),
            'old_item_id' => (int) ($row['old_item_id'] ?? 0),
            'old_unit'    => !empty($row['old_item_id']) ? lmr_unit_label($row) : '',
            'old_asset_date' => (string) ($row['date_purchased'] ?? ''),
            'old_date'    => (string) ($row['old_date_purchased'] ?? ''),
            'old_purchased' => lmr_date(($row['date_purchased'] ?? '') ?: ($row['old_date_purchased'] ?? '')),
        ];
        $src = lmr_source_info($data);
        $data['source_key']   = $src['key'];
        $data['source_label'] = $src['label'];
        $json = $h(json_encode($data, JSON_UNESCAPED_UNICODE));

        $ticket = $row['t_number']
            ? '<a href="?page=ticket/view_ticket&ticket_id=' . (int) $row['ticket_id'] . '" class="lmr-ticket-link">' . $h($row['t_number']) . '</a>'
            : '<span class="text-muted">—</span>';

        $desc    = $h($row['description']);
        $remarks = trim((string) $row['remarks']);
        $dash    = '<span class="text-muted">—</span>';
        // Maliit na linya sa ilalim (Compact lang; nakatago sa Expand)
        $sub = static fn($v) => trim((string) $v) !== '' ? '<div class="lmr-sub">' . $h($v) . '</div>' : '';

        return '<tr data-request-id="' . $id . '" data-lmr-no="' . $h($row['lmr_no']) . '" data-status="' . $h($key) . '" data-request="' . $json . '">'
            . '<td class="inv-check-cell"><input type="checkbox" class="form-check-input lmr-row-check" value="' . $id . '" aria-label="Select ' . $h($row['lmr_no'] . ' ' . $row['item']) . '"></td>'
            . '<td data-order="' . $id . '"><span class="lmr-no">' . $h($row['lmr_no']) . '</span></td>'
            . '<td>' . $h($row['requestor']) . $sub($row['request_department']) . '</td>'
            . '<td class="inv-xcol">' . ($row['request_department'] !== '' ? $h($row['request_department']) : $dash) . '</td>'
            . '<td class="inv-xcol" data-order="' . (int) $row['ticket_id'] . '">' . $ticket . '</td>'
            . '<td><span class="fw-medium">' . $h($row['item']) . '</span>' . ($desc !== '' ? '<div class="lmr-sub lmr-desc" title="' . $desc . '">' . $desc . '</div>' : '') . '</td>'
            . '<td class="inv-xcol"><span class="lmr-desc" title="' . $desc . '">' . $desc . '</span></td>'
            . '<td class="text-end" data-order="' . (int) $row['quantity'] . '">' . (int) $row['quantity'] . '<span class="lmr-uom-inline"> ' . $h($row['UoM']) . '</span></td>'
            . '<td class="inv-xcol">' . $h($row['UoM']) . '</td>'
            . '<td class="inv-xcol" data-order="' . $createdIso . '">' . lmr_date($row['date_created']) . '</td>'
            . '<td data-order="' . $h($label) . '"><span class="lmr-status lmr-tone-' . $tone . '">' . $h($label) . '</span></td>'
            . '<td data-order="' . $neededIso . '">' . lmr_date($row['date_needed']) . '</td>'
            . '<td class="inv-xcol" data-order="' . $h($src['label']) . '"><span class="lmr-src lmr-src-' . $src['key'] . '" title="' . $h($src['title']) . '">' . $h($src['label']) . '</span></td>'
            . '<td class="inv-xcol">' . (($row['purchaser_name'] ?? '') !== '' ? $h($row['purchaser_name']) : $dash) . '</td>'
            . '<td class="inv-xcol">' . ($remarks !== '' ? '<span class="lmr-desc" title="' . $h($remarks) . '">' . $h($remarks) . '</span>' : $dash) . '</td>'
            . '<td class="lmr-actions-cell">'
            .   '<div class="dropdown">'
            .     '<button type="button" class="lmr-act-btn" data-bs-toggle="dropdown" data-bs-popper-config=\'{"strategy":"fixed"}\' aria-expanded="false" aria-label="Actions for ' . $h($row['lmr_no']) . '" title="Actions"><i class="bi bi-three-dots-vertical"></i></button>'
            .     '<ul class="dropdown-menu dropdown-menu-end shadow-sm">'
            .       '<li><a class="dropdown-item" href="#" data-lmr-action="view"><i class="fas fa-eye me-2 text-secondary"></i>View</a></li>'
            .       '<li><a class="dropdown-item" data-perm="aitlmr.edit" href="#" data-lmr-action="edit"><i class="fas fa-pen me-2 text-primary"></i>Edit</a></li>'
            .       '<li><a class="dropdown-item" data-perm="aitlmr.status" href="#" data-lmr-action="status"><i class="fas fa-arrows-rotate me-2 text-warning"></i>Change status</a></li>'
            .       '<li><a class="dropdown-item" data-perm="aitlmr.print" href="#" data-lmr-action="print"><i class="fas fa-print me-2 text-secondary"></i>Print LMR</a></li>'
            .       '<li><hr class="dropdown-divider"></li>'
            .       '<li><a class="dropdown-item text-danger" data-perm="aitlmr.delete" href="#" data-lmr-action="delete"><i class="fas fa-trash me-2"></i>Delete</a></li>'
            .     '</ul>'
            .   '</div>'
            . '</td>'
            . '</tr>';
    }

    /*
     * ------------------------------------------------------------------------
     *  lmr_json()  -> JSON + HTTP status, tapos hinto
     * ------------------------------------------------------------------------
     */
    function lmr_json(array $data, int $status = 200): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit;
    }

    /*
     * ------------------------------------------------------------------------
     *  lmr_is_consumable()  -> consumable ba ang LMR item?
     * ------------------------------------------------------------------------
     *  ANO ITO : Walang type ang LMR, kaya ikinukumpara ang pangalan ng item
     *            sa mga pangalan ng asset na "Consumables" ang type
     *            (hal. INK, RJ45, Cmos Battery, Maintenance Box).
     *            Buong salita ang tugma, kaya kasama ang "OS-INK0003" at
     *            "Epson 008 Ink", pero hindi ang "Laptop Battery".
     *  GAMIT   : lmr_is_consumable($conn, 'OS-INK0003')   -> true
     *  DATA    : item_tb + item_type (isang beses lang kinukuha bawat request)
     *  OUTPUT  : true / false
     * ------------------------------------------------------------------------
     */
    function lmr_is_consumable(mysqli $conn, ?string $item): bool
    {
        static $re = null;
        if ($re === null) {
            $names = [];
            $res = $conn->query("SELECT DISTINCT LOWER(TRIM(i.name)) FROM item_tb i
                                 JOIN item_type t ON t.type_id = i.type_id
                                 WHERE LOWER(TRIM(t.type_name)) IN ('consumable', 'consumables')");
            while ($res && $n = $res->fetch_row()) {
                if ($n[0] !== '' && $n[0] !== null) $names[] = preg_quote(lmr_utf8($n[0]), '/');
            }
            // walang letra sa magkabilang gilid = buong salita (puwedeng may numero, hal. INK0003)
            $re = $names ? '/(?<![a-z])(' . implode('|', $names) . ')(?![a-z])/iu' : '';
        }
        return $re !== '' && preg_match($re, lmr_utf8((string) $item)) === 1;
    }

    /* Puwede bang burahin ng user na ito ang request? Admin: lahat; iba: sariling gawa lang */
    function lmr_can_delete(array $row): bool
    {
        if (($_SESSION['user_type'] ?? '') === 'admin') {
            return true;
        }
        return (int) $row['created_by'] === (int) ($_SESSION['user_id'] ?? 0);
    }
}

// Stock sa Assets (pagbawas / pagbalik) - kailangan ng lmr_rows() at ng mga endpoint
require_once __DIR__ . '/lmr_stock.php';
