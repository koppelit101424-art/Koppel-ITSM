<?php
/*
 * ============================================================================
 *  PURCHASING LMR - TABLE HELPERS (shared: user + admin)
 * ============================================================================
 *  ANO ITO : Iisang lugar ng:
 *              purch_viewer()       -> sino ang naka-login at ano ang puwede
 *              purch_fetch_rows()   -> mga item na puwede niyang makita
 *              purch_group_rows()   -> pinagsama ayon sa LMR
 *              purch_lmr_row_html() -> <tr> ng table: ISANG row bawat LMR
 *                                      (data-items = JSON ng bawat item)
 *              purch_item_data()    -> detalye ng isang item
 *            Ginagamit ng page (lmr_list.php) at ng AJAX na kumukuha ng
 *            bagong rows pagka-save (rows.php), kaya iisa ang patakaran at
 *            itsura ng row.
 *
 *  GAMIT   : require_once __DIR__ . '/purch_table.php';
 *            $viewer = purch_viewer($conn);
 *            foreach (purch_group_rows(purch_fetch_rows($conn, $viewer)) as $items) echo purch_lmr_row_html($items, $viewer);
 *
 *  DATA    : purch_request_tb, user_tb (gumawa at purchaser),
 *            request_category_tb; shared/config/purchasing.php
 *
 *  OUTPUT  : Mga function lang (walang output kapag in-include).
 * ============================================================================
 */
require_once __DIR__ . '/../config/purchasing.php';
require_once __DIR__ . '/lmr_schema.php';          // isang row bawat LMR (purch_lmr_tb)
require_once __DIR__ . '/lmr_number.php';          // purch_lmr_labels(): XXXXX habang hindi pa approved
require_once __DIR__ . '/../helpers/permissions.php';   // Permissions (Enforce switch ng Purchasing LMR)

if (!function_exists('purch_pkey')) {
    /*
     * ------------------------------------------------------------------------
     *  PERMISSIONS NG PURCHASING LMR
     * ------------------------------------------------------------------------
     *  ANO ITO : purch_pkey('purch.update') -> key ng portal na ito:
     *              user portal  -> purch.*  (module "Purchasing LMR", User Portal)
     *              admin portal -> apurch.* (module "Purchasing LMR", Admin Portal)
     *                              '' kapag walang katumbas (lumang patakaran)
     *            purch_can($conn, 'purch.update', $legacy) -> bool
     *              OFF ang module = $legacy (gaya ng dati); ON = permission
     *            purch_need_msg($key) -> mensahe kapag bawal
     * ------------------------------------------------------------------------
     */
    function purch_pkey(string $key): string
    {
        if (!(defined('ITSM_PORTAL') && ITSM_PORTAL === 'admin')) return $key;
        $map = ['purch.view_own' => 'apurch.view', 'purch.view_dept' => 'apurch.view', 'purch.view_group' => 'apurch.view', 'purch.view_all' => 'apurch.view',
                'purch.update' => 'apurch.update', 'purch.assign_self' => 'apurch.update', 'purch.bulk_update' => 'apurch.update',
                'purch.attach_po' => 'apurch.update', 'purch.export' => 'apurch.export'];
        return $map[$key] ?? '';
    }
    function purch_can(mysqli $conn, string $key, bool $legacy = true): bool
    {
        $k = purch_pkey($key);
        return $k === '' ? $legacy : perm_allowed($conn, $k, $legacy);
    }
    function purch_enforced(mysqli $conn): bool
    {
        return perm_is_enforced($conn, purch_pkey('purch.view_own'));
    }
    function purch_need_msg(string $key): string
    {
        $k = purch_pkey($key);
        return $k === '' ? "You don't have permission to do this." : perm_denied_message($k);
    }
    /* data-perm para sa HTML (walang laman kapag walang katumbas sa portal na ito) */
    function purch_perm_attr(string $key, string $mode = ''): string
    {
        $k = purch_pkey($key);
        return $k === '' ? '' : ' ' . perm_attr($k, $mode);
    }
    /* Harang sa AJAX (403 JSON) */
    function purch_need(mysqli $conn, string $key, bool $legacy = true): void
    {
        $k = purch_pkey($key);
        if ($k !== '') perm_require($conn, $k, $legacy);
    }
}

if (!function_exists('purch_viewer')) {

    /*
     * ------------------------------------------------------------------------
     *  purch_viewer()  -> sino ang naka-login at ano ang puwede
     * ------------------------------------------------------------------------
     *  OUTPUT  : [
     *              user_id, department, company,
     *              is_admin_portal,
     *              is_purchasing  -> Purchasing dept O user_type admin
     *                                (may edit controls, bulk, CSV; walang Print)
     *              has_tools      -> Purchasing dept O (admin portal at admin)
     *                                (buong filters: company, department, ...)
     *            ]
     *            (Magkaiba ang dalawa: ang admin sa user portal ay may
     *             edit controls pero simpleng filters lang - gaya ng dati.)
     * ------------------------------------------------------------------------
     */
    function purch_viewer(mysqli $conn): array
    {
        $uid = (int) ($_SESSION['user_id'] ?? 0);
        $st  = $conn->prepare('SELECT department, company FROM user_tb WHERE user_id = ?');
        $st->bind_param('i', $uid);
        $st->execute();
        $u = $st->get_result()->fetch_assoc() ?: [];
        $st->close();

        $dept     = trim((string) ($u['department'] ?? ''));
        $isAdmin  = strcasecmp(trim((string) ($_SESSION['user_type'] ?? '')), 'admin') === 0;
        $isPurchDept = purch_is_purchasing_dept($dept);
        $adminPortal = defined('ITSM_PORTAL') && ITSM_PORTAL === 'admin';

        $isPurch = $isPurchDept || $isAdmin;
        $v = [
            'user_id'         => $uid,
            'department'      => $dept,
            'company'         => trim((string) ($u['company'] ?? '')),
            'is_admin_portal' => $adminPortal,
            'is_purchasing'   => $isPurch,
            'has_tools'       => $isPurchDept || ($adminPortal && $isAdmin),
            'can_delete'      => $adminPortal && $isAdmin,                     // Delete: admin lang (delete_lmr.php)
            // Saklaw ng makikita: all | group | dept | own | none (dati: admin portal = lahat)
            'scope'           => $isPurch ? ($adminPortal ? 'all' : 'group') : 'dept',
            'enforced'        => false,
        ];

        // PERMISSIONS: kapag naka-ON ang Purchasing LMR, ang mga checkbox ang sinusunod
        if (purch_enforced($conn)) {
            $v['enforced'] = true;
            if ($adminPortal) {
                $v['scope'] = purch_can($conn, 'purch.view_group') ? 'all' : 'none';
            } else {
                $v['scope'] = purch_can($conn, 'purch.view_group') ? 'group'
                            : (purch_can($conn, 'purch.view_dept') ? 'dept'
                            : (purch_can($conn, 'purch.view_own') ? 'own' : 'none'));
            }
            $upd = purch_can($conn, 'purch.update', $isPurch);
            $v['is_purchasing'] = $upd;                         // Update Request panel, purchasers
            $v['has_tools']     = $upd || purch_can($conn, 'purch.settings', $v['has_tools']);
        }
        // View all companies (Permissions): gumagana kahit OFF ang module
        if (!$adminPortal && $v['scope'] !== 'all') {
            $all = $v['enforced'] ? purch_can($conn, 'purch.view_all', false) : itsm_can($conn, 'purch.view_all');
            if ($all) $v['scope'] = 'all';
        }
        // Mga kakayahan (OFF = gaya ng dati)
        $v['can_create']    = purch_can($conn, 'purch.create');
        $v['can_lmr_no']    = purch_can($conn, 'purch.edit_lmr_no');
        $v['can_edit_own']  = purch_can($conn, 'purch.edit_own');
        $v['can_cancel_own'] = purch_can($conn, 'purch.cancel_own');
        $v['can_update']    = purch_can($conn, 'purch.update', $isPurch);
        $v['can_bulk']      = purch_can($conn, 'purch.bulk_update', $isPurch);
        $v['can_attach']    = purch_can($conn, 'purch.attach');
        $v['can_attach_po'] = purch_can($conn, 'purch.attach_po', $isPurch);
        $v['can_comment']   = purch_can($conn, 'purch.comment');
        $v['can_goods']     = purch_can($conn, 'purch.goods');
        $v['can_print']     = purch_can($conn, 'purch.print');
        $v['can_archive']   = $isPurch && purch_can($conn, 'purch.update', $isPurch);   // manual Archive / Unarchive
        $v['can_export']    = purch_can($conn, 'purch.export');
        $v['can_settings']  = purch_can($conn, 'purch.settings', $isPurch);
        // PURCHASING LMR APPROVAL: staff = naka-assign lang; Pending = Approver lang (admin: lahat)
        require_once __DIR__ . '/purch_approval.php';
        $v['is_admin'] = $isAdmin;
        $v['pa']       = pa_view($conn, $uid, $isAdmin, $isPurchDept);
        return $v;
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_fetch_rows()  -> mga request na puwedeng makita
     * ------------------------------------------------------------------------
     *  ANO ITO : Kaparehong patakaran ng dati:
     *              admin portal       -> lahat
     *              may View all companies -> lahat (kahit user portal)
     *              Purchasing / admin -> mga company sa parehong grupo
     *                                    (company ng GUMAWA ng request)
     *              iba                -> sariling department lang
     *            May JOIN na sa gumawa at purchaser (walang query bawat row).
     *  DATA    : $ids    - (optional) ilang request_id lang (pagka-save)
     *            $lmrNos - (optional) lahat ng item ng mga LMR No. na ito
     *  OUTPUT  : array ng rows (assoc); may lmr_id, lmr_requestor at
     *            lmr_created_by kapag handa ang purch_lmr_tb
     * ------------------------------------------------------------------------
     */
    function purch_fetch_rows(mysqli $conn, array $viewer, array $ids = [], array $lmrNos = []): array
    {
        $where  = [];
        $types  = '';
        $params = [];

        // Saklaw (purch_viewer): all | group | dept | own | none
        $scope = $viewer['scope'] ?? ($viewer['is_purchasing'] ? ($viewer['is_admin_portal'] ? 'all' : 'group') : 'dept');
        $hdr   = purch_lmr_schema($conn);
        require_once __DIR__ . '/purch_approval.php';            // pa_view_sql(), pa_it_col()
        if ($hdr) pa_schema($conn);                              // purch_approval_tb (huling pirma)
        $pa    = $hdr ? ($viewer['pa'] ?? ['on' => false]) : ['on' => false];   // approval (purch_approval.php)
        $paMore = $pa['on'] && ($pa['approve'] || $pa['sign'] || !empty($pa['heads']) || !empty($pa['asked_me']));   // Approver / dept head: may makikita kahit walang saklaw
        if ($pa['on'] && $pa['staff'] && $scope !== 'none') $scope = 'all';    // Purchasing staff: lahat ng naka-assign sa kanya (kahit ibang company)
        if ($scope === 'none' && !$paMore) {
            return [];                                           // walang permission na makakita
        }
        if ($scope === 'none') {
            $where[] = '0';
        } elseif ($scope === 'group') {
            $companies = purch_company_group($viewer['company']);
            if (!$companies) {
                return [];                                       // walang grupo: walang makikita
            }
            // Company ng gumawa O ng requestor (kapag ginawa para sa iba)
            $in = implode(',', array_fill(0, count($companies), '?'));
            $where[] = "(LOWER(TRIM(u.company)) IN ($in) OR LOWER(TRIM(ru.company)) IN ($in))";
            $types  .= str_repeat('s', count($companies) * 2);
            array_push($params, ...$companies, ...$companies);
        } elseif ($scope === 'dept') {
            $where[] = '(TRIM(r.department) = TRIM(?) OR r.created_by = ?)';        // kasama ang siya ang gumawa para sa ibang department
            $types  .= 'si';
            array_push($params, $viewer['department'], (int) $viewer['user_id']);
        } elseif ($scope === 'own') {
            $where[] = '(r.created_by = ? OR r.user_id = ?)';                       // siya ang gumawa, o siya ang requestor
            $types  .= 'ii';
            array_push($params, (int) $viewer['user_id'], (int) $viewer['user_id']);
        }
        if ($pa['on']) {                                         // saklaw + approval -> iisang kondisyon
            [$paSql, $paT, $paP] = pa_view_sql($conn, $pa, (int) $viewer['user_id'], $where ? implode(' AND ', $where) : '1');
            $where  = [$paSql];
            $types .= $paT;
            array_push($params, ...$paP);
        }

        $ids = array_values(array_filter(array_map('intval', $ids), static fn($i) => $i > 0));
        if ($ids) {
            $where[] = 'r.request_id IN (' . implode(',', $ids) . ')';     // mga int lang
        }
        $lmrNos = array_values(array_unique(array_filter(array_map('trim', array_map('strval', $lmrNos)))));
        if ($lmrNos) {
            $where[] = 'TRIM(r.lmr_no) IN (' . implode(',', array_fill(0, count($lmrNos), '?')) . ')';
            $types  .= str_repeat('s', count($lmrNos));
            array_push($params, ...$lmrNos);
        }
        // Isang row bawat LMR: requester ng LMR (kapag handa ang structure) -> $hdr (itaas)

        $sql = "SELECT r.request_id, r.user_id, r.lmr_no, r.department, r.item, r.category_id,
                       rc.category_name, r.description, r.quantity, r.UoM, r.date_needed, r.remarks,
                       r.date_created, r.status, r.order_status, r.priority, r.po_no, r.created_by,
                       r.purchaser_id,
                       " . ($hdr ? 'r.lmr_id, h.requestor AS lmr_requestor, h.created_by AS lmr_created_by,' : 'NULL AS lmr_id, NULL AS lmr_requestor, NULL AS lmr_created_by,') . "
                       " . ($hdr && purch_lmr_has_project($conn) ? 'h.project_customer,' : 'NULL AS project_customer,') . "
                       " . ($hdr && purch_lmr_has_prepared($conn) ? 'h.prepared_by,' : 'NULL AS prepared_by,') . "
                       " . ($hdr && purch_lmr_has_ref($conn) ? 'h.ref_no,' : 'NULL AS ref_no,') . "
                       " . ($hdr ? 'h.department AS lmr_department,' : 'NULL AS lmr_department,') . "
                       " . ($hdr && pa_it_col($conn) ? 'h.it_lmr_no,' : 'NULL AS it_lmr_no,') . "
                       u.fullname  AS requestor_name,
                       COALESCE(ru.company, u.company) AS company,
                       pu.fullname AS purchaser_fullname,
                       r.date_updated, f.final_at, f.rejected_at, f.cancelled_at,
                       " . ($hdr && purch_archive_col($conn) ? 'h.archived_at,' : 'NULL AS archived_at,') . "
                       " . ($hdr ? pa_awaiting_sql($conn) . ' AS appr_wait,' : '0 AS appr_wait,') . "
                       -- Huling galaw (Archived / Active): history (status, purchaser, order, PO no., comment,
                       -- bulk, cancel, bura ng item), attachment, PO attachment, pirma ng LMR
                       GREATEST(r.date_created, COALESCE(hl.last_at, r.date_created), COALESCE(al.last_at, r.date_created),
                                COALESCE(pl.last_at, r.date_created)"
             . ($hdr ? ', COALESCE(sl.last_at, r.date_created)' : '') . ") AS last_at
                FROM purch_request_tb r
                LEFT JOIN user_tb u              ON u.user_id = r.created_by
                LEFT JOIN user_tb ru             ON ru.user_id = r.user_id          -- requestor
                LEFT JOIN user_tb pu             ON pu.user_id = r.purchaser_id
                LEFT JOIN request_category_tb rc ON rc.category_id = r.category_id
                LEFT JOIN (SELECT s.request_id,                                      -- huling naging Final PO / Rejected / Cancelled
                                  MAX(CASE WHEN s.st = 'final po approved' THEN s.date_created END) AS final_at,
                                  MAX(CASE WHEN s.st = 'rejected'          THEN s.date_created END) AS rejected_at,
                                  MAX(CASE WHEN s.st = 'cancelled'         THEN s.date_created END) AS cancelled_at
                             FROM (SELECT request_id, date_created, LOWER(JSON_VALUE(changes_json, '$.status.new')) AS st
                                     FROM purch_request_history_tb) s
                            WHERE s.st IN ('final po approved', 'rejected', 'cancelled')
                            GROUP BY s.request_id) f ON f.request_id = r.request_id
                LEFT JOIN (SELECT request_id, MAX(date_created) AS last_at FROM purch_request_history_tb GROUP BY request_id) hl ON hl.request_id = r.request_id
                LEFT JOIN (SELECT request_id, MAX(date_uploaded) AS last_at FROM purch_request_attachments GROUP BY request_id) al ON al.request_id = r.request_id
                LEFT JOIN (SELECT request_id, MAX(date_uploaded) AS last_at FROM po_attachment GROUP BY request_id) pl ON pl.request_id = r.request_id"
             . ($hdr ? ' LEFT JOIN purch_lmr_tb h ON h.lmr_id = r.lmr_id'
                     . ' LEFT JOIN (SELECT lmr_id, MAX(signed_at) AS last_at FROM purch_approval_tb GROUP BY lmr_id) sl ON sl.lmr_id = r.lmr_id' : '')
             . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
             . ' ORDER BY r.date_created ASC, r.request_id ASC';

        $st = $conn->prepare($sql);
        if ($types !== '') {
            $st->bind_param($types, ...$params);
        }
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        // Ipapakitang LMR No.: REQ-… -> KOP-SVC-2612-XXXXX (hindi pa approved)
        $labels = purch_lmr_labels($conn, array_column($rows, 'lmr_no'));
        foreach ($rows as &$r) $r['lmr_label'] = $labels[trim((string) $r['lmr_no'])] ?? trim((string) $r['lmr_no']);
        unset($r);
        return $rows;
    }

    /*
     * Ilang araw na (Lunes-Biyernes lang), simula KINABUKASAN ng pagkagawa.
     * $until = petsa kung kailan huminto (hal. naging Final PO Approved; kasama
     * ang araw na iyon); null = hanggang ngayon
     */
    function purch_working_days(?string $created, ?string $until = null): int
    {
        if (!$created || strpos($created, '0000') === 0) {
            return 0;
        }
        $check = new DateTime(date('Y-m-d', strtotime($created)));
        $check->modify('+1 day');
        $today = $until ? new DateTime(date('Y-m-d', strtotime($until)) . ' 23:59:59') : new DateTime();
        $days  = 0;
        while ($check < $today) {
            if ((int) $check->format('N') <= 5) {
                $days++;
            }
            $check->modify('+1 day');
        }
        return $days;
    }

    /*
     * Days Elapsed ng BUONG LMR (mula sa purch_item_data ng bawat item):
     *   may item na tumatakbo pa  -> pinakamatagal sa mga iyon, tuloy ang bilang
     *   Final PO na lahat          -> pinakamatagal, HUMINTO na (berde)
     *   Rejected / Cancelled lahat -> pinakamatagal, HUMINTO na (abo)
     * Hindi kasama ang Rejected / Cancelled kapag may iba pang item.
     */
    function purch_lmr_days(array $data): array
    {
        $live = array_filter($data, static fn($d) => !in_array($d['status'], ['rejected', 'cancelled'], true)) ?: $data;
        $open = array_filter($live, static fn($d) => $d['days_end'] === '');
        return ['days' => (int) max(array_column($open ?: $live, 'days')), 'end' => $open ? '' : reset($live)['days_end']];
    }

    /* "2026-11-20 08:15:00" -> "11-20-2026" (blangko kapag wala) */
    function purch_date(?string $d): string
    {
        if (!$d || strpos($d, '0000') === 0) {
            return '';
        }
        $t = strtotime($d);
        return $t ? date('m-d-Y', $t) : '';
    }

    /* Ayusin ang text na hindi valid na UTF-8 (para hindi pumalya ang json_encode) */
    function purch_utf8($v)
    {
        if (is_array($v)) {
            return array_map('purch_utf8', $v);
        }
        if (is_string($v) && $v !== '' && !mb_check_encoding($v, 'UTF-8')) {
            return mb_convert_encoding($v, 'UTF-8', 'Windows-1252');
        }
        return $v;
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_item_data()  -> lahat ng detalye ng ISANG item (para sa JS)
     * ------------------------------------------------------------------------
     *  OUTPUT : array (nagiging JSON sa data-items ng LMR row); ginagamit ng
     *           Details view, Update, Bulk, filter at CSV
     * ------------------------------------------------------------------------
     */
    function purch_item_data(array $row, array $viewer): array
    {
        $row = purch_utf8($row);
        $status   = strtolower(trim((string) $row['status']));
        $order    = strtolower(trim((string) ($row['order_status'] ?? ''))) ?: 'n/a';
        $priority = strtolower(trim((string) ($row['priority'] ?? '')));
        $pid      = (int) $row['purchaser_id'];
        $iso      = static fn($d) => ($d && strpos($d, '0000') !== 0) ? date('Y-m-d', strtotime($d)) : '';
        $mine     = (int) $row['created_by'] === $viewer['user_id'];
        $finalAt  = trim((string) ($row['final_at'] ?? ''));
        $updated  = trim((string) ($row['date_updated'] ?? ''));                     // kapag walang history
        $doneAt   = [
            'final po approved' => $finalAt ?: $updated,
            'closed'            => $finalAt,
            'rejected'          => trim((string) ($row['rejected_at'] ?? '')) ?: $updated,
            'cancelled'         => trim((string) ($row['cancelled_at'] ?? '')) ?: $updated,
        ][$status] ?? '';
        $doneAt   = $doneAt !== '' ? $doneAt : null;
        $own      = $mine || (int) $row['user_id'] === $viewer['user_id'];          // gumawa o requestor

        return [
            'id'             => (int) $row['request_id'],
            'lmr_no'         => trim((string) $row['lmr_no']),                        // susi (REQ-… habang hindi pa approved)
            'lmr_label'      => (string) ($row['lmr_label'] ?? trim((string) $row['lmr_no'])),   // ipinapakita (…-XXXXX)
            'no_pending'     => (string) ($row['lmr_label'] ?? '') !== '' && $row['lmr_label'] !== trim((string) $row['lmr_no']),   // wala pang LMR No. (hindi pa approved)
            'lmr_id'         => (int) ($row['lmr_id'] ?? 0),
            'ref'            => (string) ($row['ref_no'] ?? ''),                       // REQ-… (bago ma-approve)
            'po'             => (string) ($row['po_no'] ?? ''),
            'company'        => (string) ($row['company'] ?? ''),
            'department'     => (string) $row['department'],
            // Kapag ginawa para sa iba (may prepared_by): ang pangalang nakasulat sa LMR; kung hindi, ang gumawa
            'requestor'      => (trim((string) ($row['prepared_by'] ?? '')) !== '' ? trim((string) ($row['lmr_requestor'] ?? '')) : (string) ($row['requestor_name'] ?? '')) ?: 'Unknown',
            // Pangalan sa print form: naka-save sa LMR; kung wala, ang gumawa (kapareho ng print_request.php)
            'form_requestor' => trim((string) ($row['lmr_requestor'] ?? '')) ?: trim((string) ($row['requestor_name'] ?? '')),
            'prepared'       => trim((string) ($row['prepared_by'] ?? '')) ?: (trim((string) ($row['lmr_requestor'] ?? '')) ?: trim((string) ($row['requestor_name'] ?? ''))),
            'project'        => trim((string) ($row['project_customer'] ?? '')),      // Project / Customer ng LMR
            'item'           => (string) $row['item'],
            'category_id'    => (int) ($row['category_id'] ?? 0),
            'category'       => (string) ($row['category_name'] ?? ''),
            'description'    => (string) ($row['description'] ?? ''),
            'quantity'       => (string) $row['quantity'],
            'uom'            => (string) $row['UoM'],
            'remarks'        => (string) ($row['remarks'] ?? ''),
            'status'         => $status,
            'status_label'   => purch_label($status),
            'status_tone'    => purch_tone('status', $status),
            'order_status'   => $order,
            'order_label'    => purch_label($order),
            'order_tone'     => purch_tone('order', $order),
            'priority'       => $priority,
            'priority_label' => purch_label($priority),
            'priority_tone'  => purch_tone('priority', $priority),
            'purchaser_id'   => $pid,
            'purchaser'      => $pid === 1 ? 'Unassigned' : ((string) ($row['purchaser_fullname'] ?? '') ?: 'Unknown'),
            'created'        => purch_date($row['date_created']),
            'created_iso'    => $iso($row['date_created']),
            'created_raw'    => (string) $row['date_created'],
            'last_iso'       => $iso($row['last_at'] ?? '') ?: $iso($row['date_created']),   // huling galaw (Archived tab)
            'needed'         => purch_date($row['date_needed']),
            'needed_iso'     => $iso($row['date_needed']),
            // Humihinto sa araw na naging Final PO Approved (kasama ang Closed na dumaan dito), Rejected o Cancelled
            // days_end: 'done' = Final PO (berde) | 'ended' = Rejected / Cancelled (abo) | '' = tuloy ang bilang
            'days'           => purch_working_days($row['date_created'], $doneAt),
            'days_end'       => $doneAt === null ? '' : (in_array($status, ['rejected', 'cancelled'], true) ? 'ended' : 'done'),
            // Edit LMR (edit_lmr.php): ang gumawa o ang requestor, Pending, user at admin portal.
            // Ang buong LMR ay puwede lang kapag LAHAT ng item ay can_edit (purch_lmr.js).
            'can_edit'       => $own && $status === 'pending' && !empty($viewer['can_edit_own'])
                                && (int) ($row['lmr_id'] ?? 0) > 0 && trim((string) ($row['it_lmr_no'] ?? '')) === '',
            // Bakit hindi puwedeng i-edit (menu); '' = puwede
            'edit_why'       => !$own ? 'Only the creator or the requestor can edit'
                              : ($status !== 'pending' ? 'Only Pending can be edited'
                              : (empty($viewer['can_edit_own']) ? 'You have no permission to edit'
                              : ((int) ($row['lmr_id'] ?? 0) <= 0 ? 'This older LMR cannot be edited'
                              : (trim((string) ($row['it_lmr_no'] ?? '')) !== '' ? 'Made from IT LMR ' . trim((string) $row['it_lmr_no']) . ' (its form is the signed one)' : '')))),
            // Cancel: ang requestor o ang gumawa, habang Pending (cancel_lmr.php)
            'can_cancel'     => $viewer['can_cancel_own'] && $status === 'pending' && $own,
            // Bakit hindi puwedeng i-cancel (menu); '' = puwede
            'cancel_why'     => $status === 'cancelled' ? 'Already cancelled'
                              : (!$own ? 'Only the requestor can cancel'
                              : ($status !== 'pending' ? 'Only Pending can be cancelled'
                              : (!$viewer['can_cancel_own'] ? 'You have no permission to cancel' : ''))),
            // Update Request: hindi puwede kapag wala sa mapipiling status (hal. Closed)
            'can_update'     => $viewer['is_purchasing'] && in_array($status, purch_selectable_statuses(), true),
            // Print: sinumang may permission, kasama ang Purchasing (dati: nakatago sa Purchasing)
            'can_print'      => !$viewer['is_purchasing'] || $viewer['can_print'],
            // Hinihintay pa ang pirma ng Approver (kahit umusad na ang status): Pending tab, walang LMR No.
            'appr_wait'      => !empty($row['appr_wait']),
            // Manual na Archive (right-click > Archive); hanggang i-Unarchive
            'archived'       => !empty($row['archived_at']),
            'can_archive'    => !empty($viewer['can_archive']) && (int) ($row['lmr_id'] ?? 0) > 0,
            // Ask for signature: may humiling na pumirma ako (For My Signature tab) / puwede akong humiling
            'ask_me'         => (bool) array_filter($viewer['pa']['asked'][(int) ($row['lmr_id'] ?? 0)] ?? [], static fn($u) => in_array((int) $viewer['user_id'], $u, true)),
            'can_ask'        => (int) ($row['lmr_id'] ?? 0) > 0 && ($viewer['is_purchasing'] || $own),
        ];
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_group_rows()  -> pagsamahin ang mga item ayon sa LMR
     * ------------------------------------------------------------------------
     *  OUTPUT : [ 'KOP-SVC-2611-00012' => [item row, item row, ...], ... ]
     *           (susi: LMR No.; nakaayos ang mga item ayon sa request_id)
     * ------------------------------------------------------------------------
     */
    function purch_group_rows(array $rows): array
    {
        $groups = [];
        foreach ($rows as $r) {
            $groups[trim((string) $r['lmr_no'])][] = $r;
        }
        foreach ($groups as &$g) {
            usort($g, static fn($a, $b) => (int) $a['request_id'] <=> (int) $b['request_id']);
        }
        unset($g);
        return $groups;
    }

    /*
     * ------------------------------------------------------------------------
     *  purch_lmr_row_html()  -> <tr> ng table: ISANG row bawat LMR
     * ------------------------------------------------------------------------
     *  DATA   : $items - mga item row ng iisang LMR (purch_fetch_rows)
     *  OUTPUT : <tr data-lmr="LMR No." data-items='[JSON ng bawat item]'>
     *           Ayos ng column (tugma sa COLUMNS ng purch_lmr.js; X = Expand):
     *             [check] LMR (▸ kapag maraming item), Requester, Department X,
     *             Item(s), Category X, Description X, Qty X, PO X, Assigned to,
     *             Urgency (pinakamataas), Status (buod), Order Status X,
     *             Created X, Days, Needed (pinakamaaga), [⋮]
     *           Kapag magkakaiba ang mga item: "2 statuses", "+2 more", atbp.
     * ------------------------------------------------------------------------
     */
    function purch_lmr_row_html(array $items, array $viewer): string
    {
        $h     = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $data  = array_map(static fn($r) => purch_item_data($r, $viewer), $items);
        $first = $data[0];
        $n     = count($data);
        $lmr   = $first['lmr_no'];
        $dash  = '<span class="text-muted">—</span>';
        $pill  = static fn($tone, $label, $extra = '') => '<span class="lmr-status lmr-tone-' . $h($tone) . '"' . $extra . '>' . $h($label) . '</span>';
        $sub   = static fn($v) => trim((string) $v) !== '' ? '<div class="lmr-sub">' . $h($v) . '</div>' : '';
        $uniq  = static fn($k) => array_values(array_unique(array_filter(array_column($data, $k), static fn($v) => trim((string) $v) !== '' && $v !== 'n/a')));

        // Requester: KASALUKUYANG pangalan ng gumawa ng LMR (unang item; kapareho
        // ng may-ari sa purch_lmr_tb). Hindi ang lumang text na naka-save, para
        // hindi magbago ang pangalan sa table at sa search.
        $requestor = $first['requestor'];
        $statuses  = $uniq('status');
        $ranks     = array_flip(purch_statuses());
        usort($statuses, static fn($a, $b) => ($ranks[$a] ?? 99) <=> ($ranks[$b] ?? 99));
        $least     = $statuses[0] ?? $first['status'];                                   // pinakamaagang yugto
        $leastItem = current(array_filter($data, static fn($d) => $d['status'] === $least)) ?: $first;
        $prank     = ['urgent' => 1, 'high' => 2, 'medium' => 3];
        $prios     = $uniq('priority');
        usort($prios, static fn($a, $b) => ($prank[$a] ?? 9) <=> ($prank[$b] ?? 9));
        $topPrio   = $prios[0] ?? '';
        $topPrioItem = current(array_filter($data, static fn($d) => $d['priority'] === $topPrio)) ?: $first;
        $pos       = $uniq('po');
        $purchasers = $uniq('purchaser');
        $cats      = $uniq('category');
        $orders    = array_values(array_unique(array_filter(array_column($data, 'order_label'), static fn($v) => $v !== 'N/A')));
        $needed    = array_filter(array_column($data, 'needed_iso'));
        sort($needed);
        $neededIso = $needed[0] ?? '';
        $neededLbl = $neededIso ? date('m-d-Y', strtotime($neededIso)) : '';
        ['days' => $days, 'end' => $daysEnd] = purch_lmr_days($data);

        // Buod ng status (tooltip): "2 × Canvassing, 1 × Final PO Approved"
        $stCount = array_count_values(array_column($data, 'status_label'));
        $stTitle = implode(', ', array_map(static fn($k, $v) => $v . ' × ' . $k, array_keys($stCount), $stCount));

        $json   = $h(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $search = $h(($first['lmr_label'] !== $lmr ? $lmr . ' ' : '') . implode(' ', array_map(static fn($d) => $d['item'] . ' ' . $d['po'] . ' ' . $d['category'] . ' ' . $d['description'] . ' ' . $d['purchaser'], $data)));

        // PURCHASING LMR APPROVAL: Approve / Sign button kapag siya ang hinihintay na pumirma
        $pa     = $viewer['pa'] ?? [];
        $paLmr  = (int) ($items[0]['lmr_id'] ?? 0);
        $paCtx  = pa_ctx_row($items, $pa) + ['awaiting' => (bool) array_filter($data, static fn($d) => $d['appr_wait'])];
        $paOpen = ($paLmr && !empty($pa['active']))                                   // mga hakbang na bukas (bago ma-approve: ilan sabay)
                ? pa_open_of(array_column($data, 'status'), $pa['have'][$paLmr] ?? [], $pa['lists'], $paCtx) : [];
        $paWait = in_array('approve', $paOpen, true) ? 'approve' : ($paOpen[0] ?? '');   // ang hinihintay (Approver lang ang required)
        $paNext = pa_my_stage($paOpen, (int) $viewer['user_id'], $paCtx, $pa['lists']);   // siya ang pipirma
        $paBtn  = $paNext === '' ? '' : '<button type="button" class="pa-row-btn' . ($paNext === 'approve' ? ' is-approve' : '') . '" data-pa-open data-lmr-id="' . $paLmr . '" data-stage="' . $paNext . '"'
                . ' title="' . $h(pa_stages()[$paNext]['label'] . ': review and sign') . '"><i class="bi ' . ($paNext === 'approve' ? 'bi-check2-circle' : 'bi-pen') . '"></i>' . $h(pa_stages()[$paNext]['verb']) . '</button>';

        // ✓ + buong pangalan ng pumirma (kapareho ng IT LMR); nasa title ang hakbang at petsa
        $paDone = '';
        foreach (['prepared' => 'Prepared', 'checked' => 'Checked', 'approve' => 'Approved', 'canvass' => 'Canvassed', 'canvass_ok' => 'Canvass approved'] as $k => $w) {
            $a = $paLmr ? ($pa['have'][$paLmr][$k] ?? null) : null;
            if (!is_array($a)) continue;
            $paDone .= '<div class="lmr-sub la-done" title="' . $h($w . ' by ' . $a['name'] . ' · ' . date('M j, Y g:i A', strtotime($a['at']))) . '">'
                     . '<i class="bi ' . ($k === 'approve' ? 'bi-patch-check' : 'bi-check2-circle') . '"></i> ' . $h($a['name']) . '</div>';
        }

        $html = '<tr data-lmr="' . $h($lmr) . '" data-request-id="' . $first['id'] . '" data-items="' . $json . '"' . ($paNext !== '' ? ' data-pa-stage="' . $paNext . '"' : '') . '>';
        if ($viewer['is_purchasing']) {
            $html .= '<td class="inv-check-cell"><input type="checkbox" class="form-check-input purch-lmr-check" aria-label="Select all ' . $n . ' item(s) of ' . $h($lmr) . '"></td>';
        }
        $html .= '<td data-order="' . $first['id'] . '"><div class="purch-lmr-cell">'
              .    ($n > 1 ? '<button type="button" class="purch-expand" aria-expanded="false" aria-label="Show the ' . $n . ' items of ' . $h($lmr) . '" title="Show items"><i class="bi bi-chevron-right"></i></button>' : '<span class="purch-expand-gap"></span>')
              // Hindi pa approved: pulang LMR No. (hindi pa opisyal ang numero)
              .    '<div class="min-w-0"><span class="lmr-no' . ($first['no_pending'] ? ' is-pending" title="' . (array_diff($statuses, ['rejected', 'cancelled']) ? 'Not approved yet' : 'Not approved') . '. The LMR number is given once it is approved.' : '') . '">' . $h($first['lmr_label']) . '</span>'
              .    ($n > 1 ? '<div class="lmr-sub purch-item-count">' . $n . ' items</div>' : ($first['po'] !== '' ? '<div class="lmr-sub">PO ' . $h($first['po']) . '</div>' : ''))
              .    '<span class="d-none">' . $search . '</span></div></div></td>'
            . '<td>' . $h($requestor) . $sub($first['department']) . '</td>'
            . '<td class="inv-xcol">' . ($first['department'] !== '' ? $h($first['department']) : $dash) . '</td>'
            . '<td><span class="fw-medium">' . $h($first['item']) . '</span>'
            .     ($n > 1 ? '<div class="lmr-sub purch-more">+ ' . ($n - 1) . ' more item' . ($n - 1 === 1 ? '' : 's') . '</div>' : $sub($first['category'])) . '</td>'
            . '<td class="inv-xcol">' . ($cats ? $h(implode(', ', $cats)) : $dash) . '</td>'
            . '<td class="inv-xcol"><span class="lmr-desc" title="' . $h($first['description']) . '">' . ($n > 1 ? $h($n . ' items') : ($first['description'] !== '' ? $h($first['description']) : $dash)) . '</span></td>'
            . '<td class="inv-xcol text-end" data-order="' . ($n > 1 ? $n * 100000 : (float) $first['quantity']) . '">' . ($n > 1 ? $n . ' items' : $h($first['quantity']) . ' ' . $h($first['uom'])) . '</td>'
            . '<td class="inv-xcol">' . ($pos ? $h(implode(', ', $pos)) : $dash) . '</td>'
            . '<td>' . (count($purchasers) === 1 && $purchasers[0] === 'Unassigned' ? '<span class="purch-unassigned">Unassigned</span>'
                      : ($purchasers ? $h($purchasers[0]) . (count($purchasers) > 1 ? '<div class="lmr-sub">+ ' . (count($purchasers) - 1) . ' more</div>' : '') : $dash)) . '</td>'
            . '<td data-order="' . ($prank[$topPrio] ?? 9) . '">' . ($topPrio !== '' ? $pill($topPrioItem['priority_tone'], $topPrioItem['priority_label']) : $dash) . '</td>'
            // Walang "Waiting: …" badge (masikip): nasa title (hover) na lang ng status
            . '<td data-order="' . ($ranks[$least] ?? 99) . '"' . (($stHover = trim(($n > 1 ? $stTitle : '') . (in_array($paWait, ['prepared', 'checked', 'approve'], true) ? ($n > 1 ? ' · ' : '') . 'Waiting: ' . pa_stages()[$paWait]['label'] : ''))) !== '' ? ' title="' . $h($stHover) . '"' : '') . '>'
            .     $pill($leastItem['status_tone'], $leastItem['status_label'])
            .     $paDone
            .     (count($statuses) > 1 ? '<div class="lmr-sub purch-mixed"><i class="bi bi-layers me-1"></i>' . count($statuses) . ' statuses</div>'
                    : ($first['order_status'] !== 'n/a' && $n === 1 ? '<div class="lmr-sub purch-order-sub">' . $h($first['order_label']) . '</div>' : '')) . '</td>'
            . '<td class="inv-xcol">' . ($orders ? $h(implode(', ', $orders)) : $dash) . '</td>'
            . '<td class="inv-xcol" data-order="' . $h($first['created_raw']) . '">' . $h($first['created']) . '</td>'
            . '<td data-order="' . $days . '"><span class="purch-days' . ($daysEnd !== '' ? ' is-' . $daysEnd : ($days > 15 ? ' is-late' : '')) . '" title="' . (['done' => 'Working days from creation to Final PO Approved (Mon–Fri). No longer counting.', 'ended' => 'Working days until it was rejected or cancelled (Mon–Fri). No longer counting.'][$daysEnd] ?? 'Working days since the request was created (Mon–Fri)') . '">' . $days . ' day' . ($days === 1 ? '' : 's') . '</span></td>'
            . '<td data-order="' . $h($neededIso) . '">' . $h($neededLbl) . '</td>'
            // Wala nang ⋮: lahat ng action ay nasa right-click menu (purch_lmr.js) at sa pag-click ng row (View details)
            . '<td class="lmr-actions-cell">' . $paBtn . '</td>'
            . '</tr>';
        return $html;
    }
}

if (!function_exists('purch_archive_col')) {
    /*
     * May purch_lmr_tb.archived_at na ba (manual na Archive). $create = gawin kapag wala
     * (additive: ADD COLUMN lang). Huwag gawin sa loob ng transaction (implicit commit ang ALTER).
     */
    function purch_archive_col(mysqli $conn, bool $create = false): bool
    {
        static $has = null;
        if ($has === null || ($create && !$has)) {
            $r = $conn->query("SHOW COLUMNS FROM purch_lmr_tb LIKE 'archived_at'");
            $has = $r && $r->num_rows > 0;
            if (!$has && $create) {
                $has = (bool) $conn->query('ALTER TABLE purch_lmr_tb ADD COLUMN IF NOT EXISTS archived_at DATETIME NULL DEFAULT NULL, ADD COLUMN IF NOT EXISTS archived_by INT NULL DEFAULT NULL');
            }
        }
        return $has;
    }
}

if (!function_exists('purch_tab_of')) {
    /* Ilang araw na WALANG GALAW bago mapunta sa Archived (hindi pa Closed) */
    function purch_archive_days(): int
    {
        return 30;
    }

    /*
     * Tab ng isang LMR sa Purchasing LMR table (kapareho ng bucket() sa assets/js/purch_tabs.js).
     *   Pending  -> may item na Pending, O hindi pa approved (appr_wait; puwede nang umusad ang status)
     *   Rejected -> lahat ng item ay Rejected / Cancelled
     *   Closed   -> tapos na (status o order status "closed"; ang iba ay Rejected / Cancelled lang)
     *   Archived -> naka-Archive (manual, right-click hanggang Unarchive), O
     *               hindi pa tapos at 30 araw (purch_archive_days) nang walang galaw
     *               (huling update, history, attachment o pirma ng KAHIT ANONG item)
     *   Active   -> ang iba (may galaw sa loob ng 30 araw; 'ongoing' ang susi)
     * DATA  : mga item ng LMR (status, order_status, last_iso o created_iso)
     * OUTPUT: pending | ongoing | rejected | closed | archived
     */
    function purch_tab_of(array $items): string
    {
        $sts = array_unique(array_map(static function ($r) {
            $s = strtolower(trim((string) ($r['status'] ?? '')));
            return strtolower(trim((string) ($r['order_status'] ?? ''))) === 'closed' ? 'closed' : $s;
        }, $items));
        if (!array_diff($sts, ['rejected', 'cancelled', 'closed'])) return in_array('closed', $sts, true) ? 'closed' : 'rejected';
        // Manual na Archive: Archived hanggang i-Unarchive (hindi para sa tapos na: Closed / Rejected)
        $manual = (bool) array_filter($items, static fn($r) => !empty($r['archived']) || !empty($r['archived_at']));
        if ($manual) return 'archived';
        // Hindi pa approved (kahit umusad na ang status, hal. Canvassing): Pending pa rin
        if (in_array('pending', $sts, true) || array_filter($items, static fn($r) => !empty($r['appr_wait']))) return 'pending';
        $dates = array_filter(array_map(static fn($r) => substr((string) ($r['last_iso'] ?? $r['created_iso'] ?? $r['date_created'] ?? ''), 0, 10), $items));
        $last = $dates ? max($dates) : '';
        $age = $last !== '' && ($t = strtotime($last)) ? (int) floor((strtotime('today') - $t) / 86400) : 0;
        return $age >= purch_archive_days() ? 'archived' : 'ongoing';
    }
}
