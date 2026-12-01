<?php
/*
 * ============================================================================
 *  ISSUANCE ROW
 * ============================================================================
 *  ANO ITO : Query at itsura ng isang row sa "Issuance Record" table
 *            (inventory/transactions.php).
 *
 *  GAMIT   : require_once __DIR__ . '/trans_row.php';
 *              $sql = trans_base_sql() . ' AND ...';
 *              echo trans_row_html($row);
 *
 *  DATA    : transaction_tb + user_tb + item_tb + item_type + laptop_pc_specs
 *
 *  OUTPUT  : trans_base_sql()  -> SELECT na nagtatapos sa "WHERE 1=1"
 *            trans_status()    -> ['key' => 'issued', 'label' => 'Issued']
 *            trans_row_html()  -> <tr> na may 15 <td> (tugma sa
 *                                 COLUMNS sa assets/js/issuance.js)
 *            trans_row_html_by_id(), trans_find(), trans_is_returned()
 *
 *  Ayos ng <td>  (C = Compact lang, X = Expand lang, wala = parehong mode):
 *     select (checkbox) | id | user | item | switch C (Code/Brand/Model/Serial)
 *     code X | brand X | model X | serial X
 *     qty | date | returned/status C | returned X | status X
 *     extra (nakatago; type + remarks, para sa search)
 * ============================================================================
 */

require_once __DIR__ . '/issuance_helpers.php';      // reason ng issuance

if (!function_exists('trans_base_sql')) {

    function trans_base_sql(): string
    {
        return "SELECT
                    t.*,
                    u.user_id, u.fullname,
                    i.name AS item_name, i.brand, i.model, i.serial_number, i.item_code, i.date_received,
                    ty.type_name,
                    s.cpu, s.ram, s.rom, s.os
                FROM transaction_tb t
                LEFT JOIN user_tb u          ON t.user_id = u.user_id
                LEFT JOIN item_tb i          ON t.item_id = i.item_id
                LEFT JOIN item_type ty       ON i.type_id = ty.type_id
                LEFT JOIN laptop_pc_specs s  ON i.item_id = s.item_id
                WHERE 1=1";
    }

    /** Status ng transaction: issued | borrowed | returned */
    function trans_status(array $row): array
    {
        $labels = ['issued' => 'Issued', 'borrowed' => 'Borrowed', 'returned' => 'Returned'];
        $key = strtolower((string) ($row['action'] ?? ''));
        return ['key' => $key, 'label' => $labels[$key] ?? ucfirst($key)];
    }

    function trans_row_html(array $row): string
    {
        $e = static fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES);
        $dash = '<span class="inv-muted">—</span>';
        $orDash = static fn($v) => trim((string) ($v ?? '')) !== '' ? $e($v) : $dash;

        $status = trans_status($row);

        $dateTs   = strtotime((string) $row['action_date']);
        $dateIso  = $dateTs ? date('Y-m-d H:i:s', $dateTs) : '';
        $dateTxt  = $dateTs ? date('m-d-Y', $dateTs) : '';

        $retRaw   = (string) ($row['date_returned'] ?? '');
        $retTs    = ($retRaw === '' || $retRaw === '0000-00-00 00:00:00') ? false : strtotime($retRaw);
        $retIso   = $retTs ? date('Y-m-d H:i:s', $retTs) : '';
        $retTxt   = $retTs ? date('m-d-Y', $retTs) : 'Not Returned';

        $recvTs   = !empty($row['date_received']) ? strtotime((string) $row['date_received']) : false;

        // data-* (gamit ng details modal, right-click, Print at Export CSV)
        $attrs = [
            'transaction'    => (int) $row['transaction_id'],
            'user-id'        => (int) ($row['user_id'] ?? 0),
            'item-id'        => (int) ($row['item_id'] ?? 0),          // link ng Item sa Details -> Assets
            'user'           => $row['fullname'] ?? '',
            'item'           => $row['item_name'] ?? '',
            'item_code'      => $row['item_code'] ?? '',
            'brand'          => $row['brand'] ?? '',
            'model'          => $row['model'] ?? '',
            'serial_number'  => $row['serial_number'] ?? '',
            'type'           => $row['type_name'] ?? '',
            'qty'            => (int) $row['quantity'],
            'date'           => $dateTxt,
            'returned-label' => $retTxt,
            'returned'       => $retTs ? '1' : '0',
            'remarks'        => $row['remarks'] ?? '',
            'status'         => $status['key'],
            'cpu'            => $row['cpu'] ?? '',
            'ram'            => $row['ram'] ?? '',
            'rom'            => $row['rom'] ?? '',
            'os'             => $row['os'] ?? '',
            'received'       => $recvTs ? date('m-d-Y', $recvTs) : '',
            // Issuance (issuance_helpers.php): kasama sa isang pagbibigay ng maraming item
            'issuance-id'    => (int) ($row['issuance_id'] ?? 0) ?: '',
            'issuance_no'    => $row['issuance_no'] ?? '',
            // Remarks na IPINAPAKITA (details, Print, CSV): sariling remarks ng item, o ang
            // iisang remarks ng issuance (form). Ang data-remarks ay ang sa item lang (Edit).
            'remarks-view'   => trans_remarks_view($row),
            // Header ng issuance (Edit Issuance pop-up)
            'issuance_remarks' => $row['issuance_remarks'] ?? '',
            'reason'           => $row['reason'] ?? '',                // Edit Transaction (radio)
            'issuance_reason'  => $row['issuance_reason'] ?? '',       // Edit Issuance (radio)
            'reason-view'      => issuance_reason_label(trans_reason($row)),
            'issuance_action'  => $row['issuance_action'] ?? '',
            'issuance_date'    => $row['issuance_date'] ?? '',
        ];

        $html = '<tr';
        foreach ($attrs as $k => $v) {
            $html .= ' data-' . $k . '="' . $e($v) . '"';
        }
        if (trans_remarks_view($row) !== '') {
            $html .= ' title="' . $e(trans_remarks_view($row)) . '"';      // remarks kapag itinapat ang mouse
        }
        $html .= ">\n";

        $pill = '<span class="inv-pill inv-pill-' . $e($status['key']) . '">' . $e($status['label']) . '</span>';

        // select: checkbox para sa bulk actions
        $html .= '<td class="inv-check-cell"><input type="checkbox" class="form-check-input trn-row-check" value="'
               . (int) $row['transaction_id'] . '" aria-label="Select transaction ' . (int) $row['transaction_id'] . '"></td>' . "\n";

        // id | user | item
        $html .= '<td class="inv-code" data-order="' . (int) $row['transaction_id'] . '">' . (int) $row['transaction_id']
               . (!empty($row['issuance_no']) ? '<div class="trn-sub trn-iss-no">' . $e($row['issuance_no']) . '</div>' : '') . "</td>\n";
        $html .= '<td>' . (!empty($row['user_id'])
                    ? '<a href="index.php?page=organization/includes/user_assets&user_id=' . (int) $row['user_id']
                      . '" class="trn-user dt-stop">' . $e($row['fullname']) . '</a>'
                    : $dash) . "</td>\n";
        $html .= '<td class="inv-item">' . $orDash($row['item_name'] ?? '') . "</td>\n";

        // 3 switch (Compact): Code | Brand | Model | Serial
        $html .= '<td class="inv-ccol" data-order="' . $e($row['item_code'] ?? '') . '">'
               . '<span class="inv-v inv-v-code inv-code">' . $orDash($row['item_code'] ?? '') . '</span>'
               . '<span class="inv-v inv-v-brand">' . $orDash($row['brand'] ?? '') . '</span>'
               . '<span class="inv-v inv-v-model">' . $orDash($row['model'] ?? '') . '</span>'
               . '<span class="inv-v inv-v-serial inv-code">' . $orDash($row['serial_number'] ?? '') . '</span>'
               . "</td>\n";

        // 4-7 (Expand): Code, Brand, Model, Serial
        $html .= '<td class="inv-xcol inv-code">' . $orDash($row['item_code'] ?? '') . "</td>\n";
        $html .= '<td class="inv-xcol">' . $orDash($row['brand'] ?? '') . "</td>\n";
        $html .= '<td class="inv-xcol">' . $orDash($row['model'] ?? '') . "</td>\n";
        $html .= '<td class="inv-xcol inv-code">' . $orDash($row['serial_number'] ?? '') . "</td>\n";

        // 8 qty | 9 date
        $html .= '<td class="text-end">' . (int) $row['quantity'] . "</td>\n";
        $html .= '<td data-order="' . $e($dateIso) . '">' . $e($dateTxt) . "</td>\n";

        // 10 returned/status (Compact): pill + petsa ng balik sa ilalim
        $html .= '<td class="inv-ccol" data-order="' . $e($status['key']) . '">' . $pill
               . '<div class="trn-sub">' . ($retTs ? 'Returned ' . $e($retTxt) : 'Not returned') . '</div>'
               . "</td>\n";

        // 11 returned | 12 status (Expand)
        $html .= '<td class="inv-xcol" data-order="' . $e($retIso) . '">'
               . ($retTs ? $e($retTxt) : '<span class="inv-muted">Not Returned</span>') . "</td>\n";
        $html .= '<td class="inv-xcol">' . $pill . "</td>\n";

        // 13 extra (nakatago): para mahanap sa search ang type at remarks
        $html .= '<td>' . $e(trim(($row['type_name'] ?? '') . ' ' . trans_remarks_view($row))) . "</td>\n";

        return $html . "</tr>\n";
    }

    /* Reason ng isang item: ang sarili nito, o ang sa issuance */
    function trans_reason(array $row): string
    {
        return (string) (($row['reason'] ?? '') ?: ($row['issuance_reason'] ?? ''));
    }

    /*
     * (May reason? Nauuna ito, saka ang remarks.)
     * Remarks na ipinapakita ng isang item: ang sarili nito; kung wala at kasama
     * sa isang issuance, ang iisang remarks ng issuance (at ng pagbalik, kapag
     * naibalik na).
     */
    function trans_remarks_view(array $row): string
    {
        $own = trim((string) ($row['remarks'] ?? ''));
        if ($own !== '' || empty($row['issuance_no'])) return issuance_reason_text(trans_reason($row), $own);
        $iss = issuance_reason_text(trans_reason($row), $row['issuance_remarks'] ?? '');
        $ret = ($row['action'] ?? '') === 'returned' ? trim((string) ($row['issuance_return_remarks'] ?? '')) : '';
        return trim($iss . ($iss !== '' && $ret !== '' ? "\n" : '') . ($ret !== '' ? 'Return: ' . $ret : ''));
    }

    /** Kunin ulit ang isang transaction at ibalik ang <tr> nito ('' kapag wala) */
    function trans_row_html_by_id(mysqli $conn, int $transactionId): string
    {
        $stmt = $conn->prepare(trans_base_sql() . ' AND t.transaction_id = ?');
        $stmt->bind_param('i', $transactionId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ? trans_row_html($row) : '';
    }

    /** Hanapin ang transaction (kasama ang item) o null */
    function trans_find(mysqli $conn, int $transactionId): ?array
    {
        $stmt = $conn->prepare(
            'SELECT t.*, i.name AS item_name, i.item_code
               FROM transaction_tb t LEFT JOIN item_tb i ON i.item_id = t.item_id
              WHERE t.transaction_id = ?'
        );
        $stmt->bind_param('i', $transactionId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    /** May petsa ng balik na ba? */
    function trans_is_returned(array $row): bool
    {
        $d = (string) ($row['date_returned'] ?? '');
        return !($d === '' || $d === '0000-00-00' || $d === '0000-00-00 00:00:00');
    }

    /*
     * ------------------------------------------------------------------------
     *  trans_issuance_row_html()
     * ------------------------------------------------------------------------
     *  ANO ITO : Row ng isang ISSUANCE na may 2 o higit pang item, hal.
     *              ▸ ISS-2026-00012  Juan Cruz  3 items: Laptop, Charger, Mouse
     *            Pagpindot -> lalabas sa ilalim ang bawat item (mga row ng
     *            trans_row_html, nasa <template>). May "Print slip" button.
     *  DATA    : $hdr  - issuance_tb row (+ fullname)
     *            $rows - mga transaction row nito (galing sa trans_base_sql)
     *  OUTPUT  : <tr class="trn-grp-row" data-issuance-id> na may 15 <td>
     * ------------------------------------------------------------------------
     */
    function trans_issuance_row_html(array $hdr, array $rows): string
    {
        $e = static fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES);
        $dash = '<span class="inv-muted">—</span>';
        $iid = (int) $hdr['issuance_id'];
        $no  = (string) $hdr['issuance_no'];
        $qty = 0; $maxId = 0; $count = []; $names = []; $search = [$no, issuance_reason_text($hdr['reason'] ?? '', $hdr['remarks'] ?? '')];
        $codes = []; $brands = []; $models = []; $serials = [];
        foreach ($rows as $r) {
            $qty += (int) $r['quantity'];
            $maxId = max($maxId, (int) $r['transaction_id']);
            $k = trans_status($r)['key'];
            $count[$k] = ($count[$k] ?? 0) + 1;
            $names[strtolower((string) $r['item_name'])] ??= (string) $r['item_name'];
            foreach (['item_code' => &$codes, 'brand' => &$brands, 'model' => &$models, 'serial_number' => &$serials] as $f => &$list) {
                $v = trim((string) ($r[$f] ?? ''));
                if ($v !== '' && strtoupper($v) !== 'N/A') $list[strtolower($v)] ??= $v;
            }
            unset($list);
            $search[] = implode(' ', [$r['item_name'] ?? '', $r['item_code'] ?? '', $r['brand'] ?? '', $r['model'] ?? '', $r['serial_number'] ?? '', $r['type_name'] ?? '']);
        }
        $short = static fn(array $l, int $max = 2) => $l ? implode(', ', array_slice(array_values($l), 0, $max)) . (count($l) > $max ? ' +' . (count($l) - $max) : '') : '';
        $n     = count($rows);
        $hRem  = issuance_reason_text($hdr['reason'] ?? '', $hdr['remarks'] ?? '');
        $rRem  = trim((string) ($hdr['return_remarks'] ?? ''));
        $search[] = $rRem;
        $ts    = strtotime((string) $hdr['action_date']);
        $label = ['issued' => 'issued', 'borrowed' => 'borrowed', 'returned' => 'returned'];
        $pills = '';
        foreach (['issued', 'borrowed', 'returned'] as $k) {
            if (!empty($count[$k])) $pills .= '<span class="inv-pill inv-pill-' . $k . '">' . $count[$k] . ' ' . $label[$k] . '</span> ';
        }
        $open  = ($count['issued'] ?? 0) + ($count['borrowed'] ?? 0);
        $retTx = $open ? $open . ' not returned' : 'All returned';
        $print = '<a class="trn-grp-print dt-stop" href="?page=inventory/print/print_issuance&id=' . $iid . '" target="_blank" rel="noopener"'
               . ' data-perm="tx.print" title="Print slip of ' . $e($no) . '" aria-label="Print slip of ' . $e($no) . '"><i class="bi bi-printer"></i></a>';

        $td = static fn(string $cls, string $inner, string $order = '') => '<td' . ($cls !== '' ? ' class="' . $cls . '"' : '')
            . ($order !== '' ? ' data-order="' . $order . '"' : '') . '>' . $inner . "</td>\n";
        return '<tr class="trn-grp-row inv-grp-row" data-issuance-id="' . $iid . '" data-issuance_no="' . $e($no) . '" data-user="' . $e($hdr['fullname'] ?? '') . '"'
             . ($hRem !== '' || $rRem !== '' ? ' title="' . $e(trim($hRem . ($rRem !== '' ? "\nReturn: " . $rRem : ''))) . '"' : '')
             . ' data-item_code="' . $e($short($codes, 1)) . '" data-brand="' . $e($short($brands)) . '" data-model="' . $e($short($models)) . '" data-serial_number="' . $e($short($serials, 1)) . '">' . "\n"
             . $td('inv-check-cell', '<input type="checkbox" class="form-check-input trn-grp-check" aria-label="Select all items of ' . $e($no) . '">')
             . $td('inv-code', '<span class="trn-grp-no">' . $e($no) . '</span>', (string) $maxId)
             . $td('', !empty($hdr['user_id']) ? '<a href="index.php?page=organization/includes/user_assets&user_id=' . (int) $hdr['user_id'] . '" class="trn-user dt-stop">' . $e($hdr['fullname']) . '</a>' : $dash)
             . $td('inv-item trn-grp-item',
                   '<button type="button" class="inv-grp-toggle" aria-expanded="false" aria-label="Show the ' . $n . ' items of ' . $e($no) . '"><i class="bi bi-chevron-right"></i></button>'
                 . '<span class="inv-grp-badge">' . $n . '</span> <span class="trn-grp-names">' . $e($short($names, 3)) . '</span>' . $print
                 . ($hRem !== '' ? '<div class="trn-sub trn-grp-remarks" title="' . $e($hRem) . '"><i class="bi bi-chat-left-text me-1"></i>' . $e(str_replace("\n", ' · ', $hRem)) . '</div>' : ''))
             . $td('inv-ccol', '<span class="inv-v inv-v-code inv-code">' . ($e($short($codes, 1)) ?: $dash) . '</span>'
                 . '<span class="inv-v inv-v-brand">' . ($e($short($brands)) ?: $dash) . '</span>'
                 . '<span class="inv-v inv-v-model">' . ($e($short($models)) ?: $dash) . '</span>'
                 . '<span class="inv-v inv-v-serial inv-code">' . ($e($short($serials, 1)) ?: $dash) . '</span>', $e($short($codes, 1)))
             . $td('inv-xcol inv-code', $e($short($codes, 1)) ?: $dash)
             . $td('inv-xcol', $e($short($brands)) ?: $dash)
             . $td('inv-xcol', $e($short($models)) ?: $dash)
             . $td('inv-xcol inv-code', $e($short($serials, 1)) ?: $dash)
             . $td('text-end', (string) $qty)
             . $td('', $ts ? $e(date('m-d-Y', $ts)) : '', $ts ? $e(date('Y-m-d H:i:s', $ts)) : '')
             . $td('inv-ccol', '<span class="inv-grp-status">' . $pills . '</span><div class="trn-sub">' . $e($retTx) . '</div>', $open ? 'issued' : 'returned')
             . $td('inv-xcol', $e($retTx))
             . $td('inv-xcol', '<span class="inv-grp-status">' . $pills . '</span>')
             . $td('', $e(implode(' ', $search)))
             . "</tr>\n";
    }

    /* Mga item ng issuance, nakatago hanggang buksan (hindi kasama sa DataTables) */
    function trans_issuance_lines_html(int $issuanceId, string $rowsHtml): string
    {
        return '<template class="trn-grp-lines" data-issuance-id="' . $issuanceId . '">' . $rowsHtml . "</template>\n";
    }
}
