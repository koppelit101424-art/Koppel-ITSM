<?php
/*
 * ============================================================================
 *  PURCHASING CONFIG
 * ============================================================================
 *  ANO ITO : Iisang listahan ng mga "fixed" na value ng Purchasing LMR:
 *            status, order status, urgency (priority) at company groups.
 *            Dati, naka-type ang mga ito nang paulit-ulit sa maraming file.
 *
 *  GAMIT   : require_once __DIR__ . '/<path>/shared/config/purchasing.php';
 *
 *            purch_statuses()               -> lahat ng valid na status
 *            purch_selectable_statuses()    -> status na pwedeng piliin sa dropdown
 *            purch_order_statuses()         -> lahat ng valid na order status
 *            purch_priorities()             -> urgent / high / medium
 *            purch_label('n/a')             -> "N/A"
 *            purch_options(purch_priorities())  -> <option> tags
 *            purch_company_group('HEEC')    -> ['heec', 'himc', 'hi-aire']
 *            purch_is_affiliate_company('HIMC') -> true
 *            purch_is_purchasing_dept('IT & Purchasing') -> true
 *            purch_staff_sql('department')  -> SQL na kondisyon (Purchasing staff)
 *
 *  DATA    : Naka-define dito mismo (hindi galing sa database). Ang mga value
 *            ay ang eksaktong text na naka-save sa purch_request_tb.status,
 *            .order_status at .priority (lowercase).
 *
 *  PAANO MAGDAGDAG : Para magdagdag ng bagong status o company, dito lang
 *            mag-edit. Kusang susunod ang dropdowns at validation.
 * ============================================================================
 */

if (!function_exists('purch_statuses')) {

    /*
     * ------------------------------------------------------------------------
     *  purch_statuses()
     * ------------------------------------------------------------------------
     *  ANO ITO : Lahat ng valid na value ng purch_request_tb.status,
     *            nakaayos ayon sa takbo ng proseso.
     *  GAMIT   : in_array($status, purch_statuses(), true)  // validation
     *  OUTPUT  : array ng lowercase na string
     * ------------------------------------------------------------------------
     */
    function purch_statuses(): array
    {
        return [
            'pending',
            'lmr approved',       // dito lang nagkakaroon ng LMR series number (lmr_number.php)
            'checking requirements',
            'canvassing',
            'negotiation',
            'draft po under discussion',
            'draft po approved',
            'final po approved',
            'rejected',
            'closed',
            'cancelled',          // kinansela ng requestor habang Pending (cancel_lmr.php)
        ];
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_selectable_statuses()
     * ------------------------------------------------------------------------
     *  ANO ITO : Mga status na ipinapakita sa dropdown. Hindi kasama ang
     *            "closed" dahil nase-set lang iyon sa pamamagitan ng
     *            Order Status, hindi mano-manong pinipili; at ang "cancelled"
     *            dahil ang requestor lang ang nagka-cancel.
     *  GAMIT   : <?= purch_options(purch_selectable_statuses()) ?>
     *  OUTPUT  : array ng lowercase na string
     * ------------------------------------------------------------------------
     */
    /* OPEN: LMR Approved hanggang Draft PO Approved (filter na "Open" sa dashboard) */
    function purch_open_statuses(): array
    {
        $all = purch_statuses();
        return array_slice($all, array_search('lmr approved', $all, true), array_search('draft po approved', $all, true) - array_search('lmr approved', $all, true) + 1);
    }

    function purch_selectable_statuses(): array
    {
        return array_values(array_diff(purch_statuses(), ['closed', 'cancelled']));
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_order_statuses()
     * ------------------------------------------------------------------------
     *  ANO ITO : Lahat ng valid na value ng purch_request_tb.order_status
     *            (ang yugto pagkatapos ng "final po approved").
     *  GAMIT   : in_array($orderStatus, purch_order_statuses(), true)
     *  OUTPUT  : array ng lowercase na string
     * ------------------------------------------------------------------------
     */
    function purch_order_statuses(): array
    {
        return [
            'n/a',
            'order acknowledged',
            'goods received',
            'payment processing',
            'payment issued',
            'closed',
        ];
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_priorities()
     * ------------------------------------------------------------------------
     *  ANO ITO : Mga valid na urgency ng request (purch_request_tb.priority).
     *  GAMIT   : in_array($priority, purch_priorities(), true)
     *  OUTPUT  : array ng lowercase na string
     * ------------------------------------------------------------------------
     */
    function purch_priorities(): array
    {
        return ['urgent', 'high', 'medium'];
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_label()
     * ------------------------------------------------------------------------
     *  ANO ITO : Ginagawang pang-display ang isang value.
     *  GAMIT   : purch_label('draft po approved')
     *  DATA    : Value mula sa mga listahan sa itaas.
     *  OUTPUT  : string, hal. "Draft PO Approved", "N/A", "Urgent"
     * ------------------------------------------------------------------------
     */
    function purch_label(string $value): string
    {
        $label = ucwords(strtolower(trim($value)));

        // Mga salitang dapat naka-capital lahat: "PO" at "N/A"
        return strtr($label, ['Po ' => 'PO ', 'N/a' => 'N/A', 'Lmr ' => 'LMR ']);
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_options()
     * ------------------------------------------------------------------------
     *  ANO ITO : Gumagawa ng <option> tags mula sa isang listahan, para hindi
     *            na i-type isa-isa sa bawat <select>.
     *  GAMIT   : <select id="modalStatus">
     *                <?= purch_options(purch_selectable_statuses()) ?>
     *            </select>
     *  DATA    : $values          - listahan mula sa mga function sa itaas
     *            $capitalizeValue - true kung "Urgent" (hindi "urgent") ang
     *                               kailangang value="" ng option
     *  OUTPUT  : string ng HTML, isang <option> bawat value
     * ------------------------------------------------------------------------
     */
    function purch_options(array $values, bool $capitalizeValue = false): string
    {
        $html = '';

        foreach ($values as $value) {
            $optionValue = $capitalizeValue ? ucfirst($value) : $value;

            $html .= '<option value="' . htmlspecialchars($optionValue, ENT_QUOTES) . '">'
                   . htmlspecialchars(purch_label($value))
                   . "</option>\n";
        }

        return $html;
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_tone()  -> kulay ng status / urgency / order status
     * ------------------------------------------------------------------------
     *  ANO ITO : Kulay ng pill sa table at Details (pareho ng IT LMR:
     *            lmr-tone-<kulay> sa assets/css/lmr_table.css).
     *  GAMIT   : purch_tone('status', 'canvassing')   -> 'blue'
     *            purch_tone('priority', 'urgent')     -> 'red'
     *  OUTPUT  : amber | blue | purple | orange | green | red | slate | gray
     * ------------------------------------------------------------------------
     */
    function purch_tone(string $kind, ?string $value): string
    {
        $value = strtolower(trim((string) $value));
        $map = [
            'status' => [
                'pending'                   => 'amber',
                'lmr approved'              => 'green',
                'checking requirements'     => 'blue',
                'canvassing'                => 'blue',
                'negotiation'               => 'purple',
                'draft po under discussion' => 'purple',
                'draft po approved'         => 'orange',
                'final po approved'         => 'green',
                'rejected'                  => 'red',
                'closed'                    => 'slate',
                'cancelled'                 => 'slate',
            ],
            'priority' => ['urgent' => 'red', 'high' => 'amber', 'medium' => 'blue'],
            'order'    => [
                'order acknowledged' => 'blue',
                'goods received'     => 'purple',
                'payment processing' => 'amber',
                'payment issued'     => 'green',
                'closed'             => 'slate',
            ],
        ];
        return $map[$kind][$value] ?? 'gray';
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_company_groups()
     * ------------------------------------------------------------------------
     *  ANO ITO : Pagkaka-grupo ng mga company. Ang Purchasing ng isang grupo
     *            ay nakakakita lang ng mga request ng mga company sa parehong
     *            grupo.
     *  DATA    : Mga pangalan ng company ayon sa user_tb.company (lowercase).
     *  OUTPUT  : array ng mga grupo; bawat grupo ay array ng company names
     * ------------------------------------------------------------------------
     */
    function purch_company_groups(): array
    {
        return [
            'koppel'     => ['koppel inc.'],
            'affiliates' => ['heec', 'himc', 'hi-aire'],
        ];
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_company_group()
     * ------------------------------------------------------------------------
     *  ANO ITO : Hinahanap kung saang grupo kabilang ang isang company.
     *  GAMIT   : $companies = purch_company_group($currentCompany);
     *  DATA    : $company - galing sa user_tb.company ng naka-login
     *  OUTPUT  : array ng lowercase na company names sa parehong grupo,
     *            o [] kapag wala sa kahit anong grupo (walang makikita)
     * ------------------------------------------------------------------------
     */
    function purch_company_group(string $company): array
    {
        $company = strtolower(trim($company));

        foreach (purch_company_groups() as $companies) {
            if (in_array($company, $companies, true)) {
                return $companies;
            }
        }

        return [];
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_is_affiliate_company()
     * ------------------------------------------------------------------------
     *  ANO ITO : Sinasabi kung affiliate (HEEC / HIMC / HI-AIRE) ang company.
     *            Ginagamit sa LMR number: ang affiliates ay gumagamit ng
     *            pangalan ng company bilang prefix (hal. HEEC-2611-00001).
     *  GAMIT   : if (purch_is_affiliate_company($company)) { ... }
     *  DATA    : $company - galing sa user_tb.company
     *  OUTPUT  : true o false
     * ------------------------------------------------------------------------
     */
    function purch_is_affiliate_company(string $company): bool
    {
        return in_array(
            strtolower(trim($company)),
            purch_company_groups()['affiliates'],
            true
        );
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_is_purchasing_dept()  -> kasama ba sa Purchasing ang department?
     * ------------------------------------------------------------------------
     *  ANO ITO : May user na dalawa ang department, hal.
     *            "Information Technology & Purchasing". Dati eksaktong
     *            "Purchasing" lang ang tinatanggap, kaya hindi sila
     *            maka-"Assign to Me" at wala sa listahan ng purchasers.
     *  GAMIT   : purch_is_purchasing_dept($user['department'])
     *  OUTPUT  : true kapag may salitang "Purchasing" (buong salita, kahit
     *            anong laki ng titik)
     * ------------------------------------------------------------------------
     */
    function purch_is_purchasing_dept(?string $department): bool
    {
        return (bool) preg_match('/\bpurchasing\b/i', (string) $department);
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_staff_sql()  -> SQL na kondisyon ng Purchasing staff
     * ------------------------------------------------------------------------
     *  GAMIT   : "SELECT ... FROM user_tb WHERE " . purch_staff_sql() . " AND is_active = 1"
     *            purch_staff_sql('u.department')  // may alias
     *  DATA    : $column - pangalan ng column (code lang, HINDI galing sa user)
     *  OUTPUT  : hal. "LOWER(department) LIKE '%purchasing%'"
     *            (kapareho ng purch_is_purchasing_dept())
     * ------------------------------------------------------------------------
     */
    function purch_staff_sql(string $column = 'department'): string
    {
        return 'LOWER(' . $column . ") LIKE '%purchasing%'";
    }
}
