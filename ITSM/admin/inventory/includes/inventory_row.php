<?php
/*
 * ============================================================================
 *  INVENTORY ROW
 * ============================================================================
 *  ANO ITO : Iisang lugar kung saan nakasulat ang query at ang itsura ng
 *            isang row sa "Inventory Management" table. Ginagamit ito ng
 *            page (all_assets.php) at ng AJAX save (crud/add_item.php), kaya
 *            pareho ang row na lumalabas pagka-load at pagka-save.
 *
 *  GAMIT   : require_once __DIR__ . '/inventory_row.php';
 *
 *            $sql = inventory_base_sql() . " AND i.item_id = ?";
 *            echo inventory_row_html($row);
 *
 *  DATA    : item_tb + item_type + laptop_pc_specs + item_condition_tb + qr_tb
 *
 *  OUTPUT  : inventory_base_sql()  -> SELECT na may "WHERE 1=1" sa dulo
 *            inventory_status()    -> ['key' => 'stock', 'label' => 'In Stock']
 *            inventory_row_html()  -> <tr> na may 13 <td> (tugma sa
 *                                     INVENTORY_COLUMNS sa all_assets.php)
 * ============================================================================
 */

if (!function_exists('inventory_base_sql')) {

    /*
     * ------------------------------------------------------------------------
     *  inventory_base_sql()
     * ------------------------------------------------------------------------
     *  ANO ITO : Ang SELECT ng inventory, kasama ang specs, condition at QR.
     *  OUTPUT  : string ng SQL na nagtatapos sa "WHERE 1=1" para madagdagan
     *            ng " AND ..." na filter.
     * ------------------------------------------------------------------------
     */
    function inventory_base_sql(): string
    {
        // ASSET LEDGER (asset_ledger.php): status, may hawak, location, desktop
        global $conn;
        require_once __DIR__ . '/asset_ledger.php';
        $ledger = ($conn instanceof mysqli) && asset_ready($conn);
        return "SELECT
                    i.*,
                    t.type_name,
                    s.cpu, s.ram, s.rom, s.motherboard, s.os, s.`key`, s.antivirus, s.comp_name,
                    c.condition_name,
                    q.qr_code_path" . ($ledger ? asset_select_cols() : '') . "
                FROM item_tb i
                LEFT JOIN item_type t          ON i.type_id = t.type_id
                LEFT JOIN laptop_pc_specs s    ON i.item_id = s.item_id
                LEFT JOIN item_condition_tb c  ON i.condition_id = c.condition_id
                LEFT JOIN qr_tb q              ON i.item_id = q.item_id"
             . ($ledger ? asset_base_joins() : '') . "
                WHERE 1=1";
    }

    /*
     * ------------------------------------------------------------------------
     *  inventory_status()
     * ------------------------------------------------------------------------
     *  ANO ITO : Status ng item, parehong tuntunin ng dati:
     *              may stock (qty > 0)  -> In Stock
     *              type 8 (consumable)  -> Consumed
     *              iba pa               -> In Use
     *  DATA    : $row['quantity'], $row['type_id']
     *  OUTPUT  : ['key' => stock|consumed|use, 'label' => '...']
     * ------------------------------------------------------------------------
     */
    function inventory_status(array $row): array
    {
        // Bagong status (asset_ledger.php): kinuwenta na ng SQL
        if (!empty($row['asset_state'])) {
            return ['key' => (string) $row['asset_state'], 'label' => asset_state_label((string) $row['asset_state'])];
        }
        if ((int) $row['quantity'] > 0) {
            return ['key' => 'stock', 'label' => 'In Stock'];
        }
        if ((int) $row['type_id'] === 8) {
            return ['key' => 'consumed', 'label' => 'Consumed'];
        }
        return ['key' => 'use', 'label' => 'In Use'];
    }

    /*
     * ------------------------------------------------------------------------
     *  inventory_row_html()
     * ------------------------------------------------------------------------
     *  ANO ITO : Gumagawa ng isang <tr> ng inventory table. Lahat ng text ay
     *            dumadaan sa htmlspecialchars (ligtas sa HTML na tina-type).
     *  DATA    : $row - isang row mula sa inventory_base_sql()
     *  OUTPUT  : string ng HTML. Ang data-* sa <tr> ay ginagamit ng details
     *            modal, right-click menu, Print at Export CSV.
     *
     *  Ayos ng <td> (dapat tugma sa INVENTORY_COLUMNS):
     *    0 select | 1 qr C | 2 xqr X | 3 xcode X | 4 item | 5 brand C |
     *    6 xbrand X | 7 xmodel X | 8 xserial X | 9 qty | 10 received |
     *    11 status | 12 xcondition X
     *    (C = Compact lang, class inv-ccol; X = Expand lang, class inv-xcol)
     *    (ang "qr" na cell ay may ID, QR at Code)
     *    (ang "brand" na cell ay may Brand, Model, Serial, Description,
     *     Type at Condition)
     *
     *  Ang "qr" at "brand" na cell ay may laman ng LAHAT ng pagpipilian
     *  (<span class="inv-v inv-v-...">). CSS ang nagpapakita ng napili sa
     *  dropdown ng header, kaya kasama pa rin lahat sa search.
     * ------------------------------------------------------------------------
     */
    function inventory_row_html(array $row): string
    {
        $e = static fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES);

        $status      = inventory_status($row);
        $receivedTs  = strtotime((string) $row['date_received']);
        $receivedIso = $receivedTs ? date('Y-m-d', $receivedTs) : '';
        $receivedTxt = $receivedTs ? date('m-d-Y', $receivedTs) : '';
        $qr          = $row['qr_code_path'] ?? '';
        $serial      = trim((string) $row['serial_number']);

        $attrs = [
            'item-id'     => (int) $row['item_id'],
            'code'        => $row['item_code'],
            'name'        => $row['name'],
            'brand'       => $row['brand'],
            'model'       => $row['model'],
            'serial'      => $row['serial_number'],
            'desc'        => $row['description'],
            'qty'         => (int) $row['quantity'],
            'received'    => $receivedTxt,
            'purchased'   => !empty($row['date_purchased']) ? date('m-d-Y', strtotime((string) $row['date_purchased'])) : '',
            'type'        => $row['type_name'],
            'condition'   => $row['condition_name'] ?? '',
            'status'      => $status['label'],
            'cpu'         => $row['cpu'] ?? '',
            'ram'         => $row['ram'] ?? '',
            'rom'         => $row['rom'] ?? '',
            'motherboard' => $row['motherboard'] ?? '',
            'os'          => $row['os'] ?? '',
            'key'         => $row['key'] ?? '',
            'antivirus'   => $row['antivirus'] ?? '',
            'compname'    => $row['comp_name'] ?? '',
            'qr'          => $qr,
            'group-id'    => (int) ($row['group_id'] ?? 0) ?: '',   // item_groups.php (walang laman = mag-isa)
            // ASSET LEDGER: para sa Details pop-up at Change status
            'state'       => $status['key'],
            'lifecycle'   => $row['lifecycle'] ?? '',
            'holder'      => $row['holder_name'] ?? '',
            'holder-id'   => $row['holder_id'] ?? '',
            'holder-n'    => (int) ($row['open_n'] ?? 0),
            'holder-since'=> !empty($row['holder_since']) ? date('m-d-Y', strtotime((string) $row['holder_since'])) : '',
            'location'    => $row['location_name'] ?? '',
            'location-id' => $row['location_id'] ?? '',
            'desktop'     => $row['parent_desktop_label'] ?? '',
            'desktop-id'  => $row['parent_desktop_id'] ?? '',
            'tracking'    => $row['tracking_mode'] ?? '',
        ];

        $html = '<tr';
        foreach ($attrs as $k => $v) {
            $html .= ' data-' . $k . '="' . $e($v) . '"';
        }
        $html .= ">\n";

        // 0 select: checkbox para sa bulk actions
        $html .= '<td class="inv-check-cell"><input type="checkbox" class="form-check-input inv-row-check"'
               . ' value="' . (int) $row['item_id'] . '" aria-label="Select ' . $e($row['item_code']) . '"></td>' . "\n";

        // 1 qr: ID, QR o Code (pinipili sa header dropdown; ID ang default at sort)
        $html .= '<td class="inv-qr inv-ccol" data-order="' . (int) $row['item_id'] . '">'
               . '<span class="inv-v inv-v-id inv-code">' . (int) $row['item_id'] . '</span>'
               . '<span class="inv-v inv-v-qr">'
               . ($qr !== ''
                    ? '<img src="inventory/' . $e($qr) . '" alt="QR ' . $e($row['item_code']) . '" loading="lazy">'
                    : '<span class="inv-muted">No QR</span>')
               . '</span>'
               . '<span class="inv-v inv-v-code inv-code">' . $e($row['item_code']) . '</span>'
               . "</td>\n";

        // Expand lang (inv-xcol): QR at Code bilang sariling column
        $html .= '<td class="inv-xcol inv-qr">'
               . ($qr !== ''
                    ? '<img src="inventory/' . $e($qr) . '" alt="QR ' . $e($row['item_code']) . '" loading="lazy">'
                    : '<span class="inv-muted">No QR</span>')
               . "</td>\n";
        $html .= '<td class="inv-xcol inv-code">' . $e($row['item_code']) . "</td>\n";

        // item
        $html .= '<td class="inv-item">' . $e($row['name']) . "</td>\n";

        // 3 brand: Brand, Model, Serial Number, Description, Type o Condition
        //          (pinipili sa header dropdown)
        $html .= '<td class="inv-ccol" data-order="' . $e($row['brand']) . '">'
               . '<span class="inv-v inv-v-brand">' . $e($row['brand']) . '</span>'
               . '<span class="inv-v inv-v-model">' . $e($row['model']) . '</span>'
               . '<span class="inv-v inv-v-serial inv-code">'
               . ($serial !== '' ? $e($serial) : '<span class="inv-muted">—</span>')
               . '</span>'
               . '<span class="inv-v inv-v-desc" title="' . $e($row['description']) . '">'
               . ((string) $row['description'] !== '' ? $e($row['description']) : '<span class="inv-muted">—</span>')
               . '</span>'
               . '<span class="inv-v inv-v-type">' . $e($row['type_name']) . '</span>'
               . '<span class="inv-v inv-v-condition">'
               . (($row['condition_name'] ?? '') !== '' ? $e($row['condition_name']) : '<span class="inv-muted">—</span>')
               . '</span>'
               . "</td>\n";

        // Expand lang (inv-xcol): Brand, Model, Serial
        $html .= '<td class="inv-xcol">' . $e($row['brand']) . "</td>\n";
        $html .= '<td class="inv-xcol">' . ((string) $row['model'] !== '' ? $e($row['model']) : '<span class="inv-muted">—</span>') . "</td>\n";
        $html .= '<td class="inv-xcol inv-code">' . ($serial !== '' ? $e($serial) : '<span class="inv-muted">—</span>') . "</td>\n";

        // qty / received
        $html .= '<td class="text-end">' . (int) $row['quantity'] . "</td>\n";
        $html .= '<td data-order="' . $e($receivedIso) . '">' . $e($receivedTxt) . "</td>\n";

        // 6 status
        // (sa ilalim ng pill: sino ang may hawak / nasaang desktop / location)
        $where = '';
        $holderN = (int) ($row['open_n'] ?? 0);
        if (in_array($status['key'], ['deployed', 'borrowed'], true) && ($row['holder_name'] ?? '') !== '') {
            $where = $row['holder_name'] . ($holderN > 1 ? ' +' . ($holderN - 1) : '');
        } elseif ($status['key'] === 'installed') {
            $where = (string) ($row['parent_desktop_label'] ?? '');
        } elseif ($status['key'] === 'stock' && $holderN > 0 && ($row['tracking_mode'] ?? '') !== 'consumable') {
            $where = $holderN . ' out';
        }
        $loc = (string) ($row['location_name'] ?? '');
        $html .= '<td class="inv-st" data-search="' . $e($status['label'] . ' ' . $where . ' ' . $loc) . '"><span class="inv-pill inv-pill-' . $e($status['key']) . '">'
               . $e($status['label']) . '</span>'
               . ($where !== '' || $loc !== ''
                    ? '<span class="inv-st-sub">' . ($where !== '' ? '<span class="inv-st-who"><i class="bi bi-person"></i>' . $e($where) . '</span>' : '')
                      . ($loc !== '' ? '<span class="inv-st-loc"><i class="bi bi-geo-alt"></i>' . $e($loc) . '</span>' : '') . '</span>'
                    : '')
               . "</td>\n";

        // Expand lang (inv-xcol): Condition
        $html .= '<td class="inv-xcol">'
               . (($row['condition_name'] ?? '') !== '' ? $e($row['condition_name']) : '<span class="inv-muted">—</span>')
               . "</td>\n";

        return $html . "</tr>\n";
    }

    /*
     * ------------------------------------------------------------------------
     *  inventory_group_row_html()
     * ------------------------------------------------------------------------
     *  ANO ITO : Ang row ng isang GROUP (hal. "Keyboard · 12 units") sa
     *            Assets table. Pagpindot -> lalabas sa ilalim ang mga unit.
     *            Balangkas lang ito (13 <td>, tugma sa INVENTORY_COLUMNS);
     *            ang buod (bilang, brand, qty, status...) ay pinupunan ng
     *            assets/js/inventory_groups.js mula sa mga unit, para iisa
     *            lang ang paraan ng pagbilang (pagka-load at pagka-save).
     *  DATA    : $g - ['group_id', 'group_name', 'type_name']
     *  OUTPUT  : <tr class="inv-grp-row" data-group-id="..">
     * ------------------------------------------------------------------------
     */
    function inventory_group_row_html(array $g): string
    {
        $e   = static fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES);
        $gid = (int) $g['group_id'];
        $td  = static fn(string $cls = '', string $inner = '') => '<td' . ($cls !== '' ? ' class="' . $cls . '"' : '') . '>' . $inner . "</td>\n";

        return '<tr class="inv-grp-row" data-group-id="' . $gid . '" data-g-name="' . $e($g['group_name']) . '"'
             . ' data-g-type="' . $e($g['type_name'] ?? '') . '" data-g-type-id="' . (int) ($g['type_id'] ?? 0) . '">' . "\n"
             . $td('inv-check-cell', '<input type="checkbox" class="form-check-input inv-grp-check" aria-label="Select all units of ' . $e($g['group_name']) . '">')
             . $td('inv-qr inv-ccol inv-grp-c1')                        // 1  bilang ng unit
             . $td('inv-xcol inv-grp-c2')                               // 2  xqr
             . $td('inv-xcol inv-grp-c3')                               // 3  xcode
             . $td('inv-item inv-grp-item',                             // 4  item (pangalan + toggle)
                   '<button type="button" class="inv-grp-toggle" aria-expanded="false" aria-label="Show units of ' . $e($g['group_name']) . '">'
                 . '<i class="bi bi-chevron-right"></i></button>'
                 . '<span class="inv-grp-name">' . $e($g['group_name']) . '</span>'
                 . '<span class="inv-grp-meta"></span>'
                 . '<button type="button" class="inv-grp-add" data-perm="assets.create" title="Add units to ' . $e($g['group_name']) . '" aria-label="Add units to ' . $e($g['group_name']) . '"><i class="bi bi-plus-lg"></i></button>'
                 . '<span class="inv-grp-index" hidden></span>')
             . $td('inv-ccol inv-grp-c5')                               // 5  brand / model / serial ...
             . $td('inv-xcol inv-grp-c6')                               // 6  xbrand
             . $td('inv-xcol inv-grp-c7')                               // 7  xmodel
             . $td('inv-xcol inv-grp-c8')                               // 8  xserial
             . $td('text-end inv-grp-c9')                               // 9  qty
             . $td('inv-grp-c10')                                       // 10 received
             . $td('inv-st inv-grp-c11')                                // 11 status
             . $td('inv-xcol inv-grp-c12')                              // 12 xcondition
             . "</tr>\n";
    }

    /* Mga unit ng isang group, nakatago hanggang buksan (<template>, hindi kasama sa DataTables) */
    function inventory_group_units_html(int $groupId, string $unitRowsHtml): string
    {
        return '<template class="inv-grp-units" data-group-id="' . $groupId . '">' . $unitRowsHtml . "</template>\n";
    }
}
