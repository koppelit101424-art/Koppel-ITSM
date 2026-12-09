<?php
/*
 * ============================================================================
 *  LIVE (realtime na table + notifications ng bawat module)
 * ============================================================================
 *  ANO ITO : Tinatawag sa DULO ng bawat request (logger.php) na may listahan ng
 *            mga row na nabago sa database (audit triggers). Mula roon:
 *              1. Signal sa realtime hub: "may bago sa IT LMR / Purchasing /
 *                 Assets / Issuance / Desktops / Announcements" -> ang bukas na
 *                 page ang kukuha ng data (may sariling permission check)
 *              2. Notification (bell + badge sa sidebar) ng tamang tao
 *            Dahil sa table mismo nakabatay, abot nito ang LAHAT ng endpoint;
 *            walang kailangang idagdag sa bawat save.
 *
 *  GAMIT   : live_dispatch($db, $rows, $actorId)   (logger.php -> itsm_log_shutdown)
 *            live_topics()                          (bell.php: topics ng browser)
 *
 *  DATA    : $rows = [['tbl' => 'request_tb', 'pk' => '12', 'op' => 'I'|'U'|'D',
 *                      'data' => bagong row (I/D) o ['col' => [dati, bago]] (U)]]
 *  OUTPUT  : Walang return. Hindi nagta-throw.
 *
 *  SINO ANG NAAABISUHAN
 *    IT LMR          bago -> IT na nakakakita ng IT LMR ; status / recommendation -> requestor
 *    Purchasing LMR  bago -> Purchasing at admin ; status / order / cancel -> requestor, gumawa, purchaser
 *    Inventory       bagong item -> IT na nakakakita ng Assets ; na-issue / naibalik -> ang user
 *    Announcements   announcement_api.php (notif_announcement_new)
 * ============================================================================
 */
if (!function_exists('live_dispatch')) {
    require_once __DIR__ . '/realtime.php';
    require_once __DIR__ . '/notifications.php';

    /* Topics na sinusubaybayan ng bawat bukas na browser */
    function live_topics(): array
    {
        return ['notify', 'live'];
    }

    /* table => module */
    function live_module(string $table): string
    {
        static $map = [
            'request_tb' => 'it_lmr', 'request_recommendations' => 'it_lmr', 'request_stock_tb' => 'it_lmr', 'request_issue_tb' => 'it_lmr',
            'purch_request_tb' => 'purch', 'purch_lmr_tb' => 'purch', 'purch_request_attachments' => 'purch', 'po_attachment' => 'purch',
            'item_tb' => 'assets', 'item_group_tb' => 'assets', 'qr_tb' => 'assets', 'laptop_pc_specs' => 'assets',
            'transaction_tb' => 'issuance', 'issuance_tb' => 'issuance',
            'desktop_tb' => 'desktops', 'user_desktop_tb' => 'desktops',
            'announcement_tb' => 'announce',
        ];
        return $map[$table] ?? '';
    }

    function live_dispatch(mysqli $db, array $rows, int $actorId): void
    {
        try {
            $mods = [];
            foreach ($rows as $r) {
                $m = live_module($r['tbl']);
                if ($m === '') continue;
                $mods[$m] = $mods[$m] ?? [];
                // Purchasing: alin-aling item (para iyon lang ang kukunin ng table)
                if ($r['tbl'] === 'purch_request_tb' && count($mods[$m]) < 300) $mods[$m][(int) $r['pk']] = true;
            }
            foreach ($mods as $m => $ids) {
                if (!rt_publish('live', 'live', ['m' => $m, 'ids' => array_keys($ids)])) break;       // patay ang hub: huwag nang ulitin
            }
            if ($mods && notif_ready($db)) {
                // Parehong charset ng app ($conn): iyon ang babasa ng notification. Ang audit
                // rows ay binasa sa utf8mb4, kaya ibinabalik sa bytes na alam ng app.
                $cs = (string) ($db->query('SELECT @@character_set_server')->fetch_row()[0] ?? 'utf8mb4');
                if ($cs !== 'utf8mb4') {
                    $fix = static function ($v) use (&$fix, $cs) {
                        if (is_array($v)) return array_map($fix, $v);
                        if (!is_string($v) || $v === '' || $cs !== 'latin1') return $v;
                        $b = @mb_convert_encoding($v, 'Windows-1252', 'UTF-8');
                        return mb_check_encoding($b, 'UTF-8') ? $b : $v;
                    };
                    foreach ($rows as $i => $r) $rows[$i]['data'] = $fix($r['data']);
                    $db->set_charset($cs);
                }
                try { live_notify($db, $rows, $actorId); }
                finally { if ($cs !== 'utf8mb4') $db->set_charset('utf8mb4'); }
            }
        } catch (Throwable $e) {
            error_log('live_dispatch: ' . $e->getMessage());
        }
    }

    /* ---------------------------------------------------------------------- */

    function live_q(mysqli $db, string $sql): array
    {
        $r = $db->query($sql);
        return $r instanceof mysqli_result ? $r->fetch_all(MYSQLI_ASSOC) : [];
    }
    function live_name(mysqli $db, int $id): string
    {
        if ($id <= 0) return 'Someone';
        $n = trim((string) (live_q($db, "SELECT fullname FROM user_tb WHERE user_id = $id")[0]['fullname'] ?? ''));
        return $n !== '' ? $n : 'Someone';
    }
    /* Bagong halaga ng isang column sa U (null kapag hindi nabago) */
    function live_new(array $r, string $col): ?string
    {
        if ($r['op'] !== 'U' || !isset($r['data'][$col]) || !is_array($r['data'][$col])) return null;
        return trim((string) ($r['data'][$col][1] ?? ''));
    }
    function live_list(array $names, int $max = 3): string
    {
        $names = array_values(array_unique(array_filter(array_map('trim', $names))));
        return implode(', ', array_slice($names, 0, $max)) . (count($names) > $max ? ' +' . (count($names) - $max) . ' more' : '');
    }
    function live_items(int $n): string { return $n === 1 ? '1 item' : $n . ' items'; }

    /* IT staff (admin / agent / manager) na may permission na $key (naka-OFF ang module = lahat ng staff) */
    function live_staff(mysqli $db, string $key): array
    {
        require_once __DIR__ . '/permissions.php';
        $ids = array_map('intval', array_column(live_q($db, "SELECT user_id FROM user_tb WHERE is_active = 1 AND user_type IN ('admin', 'agent', 'manager')"), 'user_id'));
        if (!in_array(perm_module_of($key), perm_enforced_real($db), true)) return $ids;
        return array_values(array_filter($ids, static fn($u) => itsm_can($db, $key, $u)));
    }

    /* Purchasing na humahawak ng LMR ng company na ito, at ang mga admin na nakakakita */
    function live_purch_staff(mysqli $db, string $company): array
    {
        require_once __DIR__ . '/permissions.php';
        require_once __DIR__ . '/../config/purchasing.php';
        $out = live_staff($db, 'apurch.view');
        $enforced = in_array(perm_module_of('purch.view_group'), perm_enforced_real($db), true);
        $sql = 'SELECT user_id, company FROM user_tb WHERE is_active = 1 AND (' . purch_staff_sql()
             . ($enforced ? " OR user_id IN (SELECT CAST(scope_key AS UNSIGNED) FROM perm_rule_tb WHERE scope = 'user' AND effect = 1 AND perm_key IN ('purch.update', 'purch.view_group', 'purch.view_all'))" : '') . ')';
        $company = strtolower(trim($company));
        foreach (live_q($db, $sql) as $u) {
            $id = (int) $u['user_id'];
            if (itsm_can($db, 'purch.view_all', $id)) { $out[] = $id; continue; }       // lahat ng company
            if ($enforced && !itsm_can($db, 'purch.view_group', $id)) continue;
            $group = purch_company_group(trim((string) $u['company']));
            if ($company === '' || in_array($company, array_map('strtolower', $group), true)) $out[] = $id;
        }
        return array_values(array_unique($out));
    }

    /* ---------------------------------------------------------------------- */

    function live_notify(mysqli $db, array $rows, int $me): void
    {
        $by = [];
        foreach ($rows as $r) $by[$r['tbl']][$r['op']][] = $r;
        $who = live_name($db, $me);

        /* ---------- IT LMR ---------- */
        $new = [];
        foreach ($by['request_tb']['I'] ?? [] as $r) $new[trim((string) ($r['data']['lmr_no'] ?? ''))][] = $r;
        foreach ($new as $no => $list) {
            $d = $list[0]['data'];
            $ref = (int) $list[0]['pk'];
            $title = $no . ' · ' . live_list(array_map(static fn($r) => (string) ($r['data']['item'] ?? ''), $list));
            $owner = (int) ($d['user_id'] ?? 0);
            notif_push($db, array_diff(live_staff($db, 'aitlmr.view'), [$owner]), 'it_lmr_new', $ref, $me, $title,
                (trim((string) ($d['requestor'] ?? '')) ?: $who) . ' submitted a new IT LMR');
            if ($owner && $owner !== $me) notif_push($db, [$owner], 'it_lmr_activity', $ref, $me, $title, $who . ' created an IT LMR for you');
        }
        $upd = [];
        foreach ($by['request_tb']['U'] ?? [] as $r) if (($s = live_new($r, 'status')) !== null) $upd[(int) $r['pk']] = $s;
        if ($upd) {
            $grp = [];
            foreach (live_q($db, 'SELECT request_id, lmr_no, item, user_id, created_by FROM request_tb WHERE request_id IN (' . implode(',', array_keys($upd)) . ')') as $x) {
                $grp[$x['lmr_no'] . '|' . strtolower($upd[(int) $x['request_id']])][] = $x;
            }
            foreach ($grp as $k => $list) {
                $x = $list[0];
                notif_push($db, [(int) $x['user_id'], (int) $x['created_by']], 'it_lmr_activity', (int) $x['request_id'], $me,
                    $x['lmr_no'] . ' · ' . live_list(array_column($list, 'item')), $who . ' changed the status to ' . ucwords($upd[(int) $x['request_id']]));
            }
        }
        foreach ($by['request_recommendations']['I'] ?? [] as $r) {
            $id = (int) ($r['data']['request_id'] ?? 0);
            $x = live_q($db, "SELECT lmr_no, item, user_id, created_by FROM request_tb WHERE request_id = $id")[0] ?? null;
            if ($x) notif_push($db, [(int) $x['user_id'], (int) $x['created_by']], 'it_lmr_activity', $id, $me, $x['lmr_no'] . ' · ' . $x['item'], $who . ' added a recommendation');
        }

        /* ---------- PURCHASING LMR ---------- */
        $new = [];
        foreach ($by['purch_request_tb']['I'] ?? [] as $r) $new[trim((string) ($r['data']['lmr_no'] ?? ''))][] = $r;
        foreach ($new as $no => $list) {
            $d = $list[0]['data'];
            $ref = (int) $list[0]['pk'];
            $owner = (int) ($d['user_id'] ?? 0);
            require_once __DIR__ . '/../purchasing/lmr_number.php';            // REQ-… -> CMPNY-DEPT-YYMM-XXXXX
            $title = purch_lmr_label($db, (string) $no) . ' · ' . live_list(array_map(static fn($r) => (string) ($r['data']['item'] ?? ''), $list));
            $co = (string) (live_q($db, "SELECT company FROM user_tb WHERE user_id = $owner")[0]['company'] ?? '');
            $to = array_merge(live_purch_staff($db, $co), array_filter(array_map(static fn($r) => (int) ($r['data']['purchaser_id'] ?? 0), $list), static fn($p) => $p > 1));
            // Purchasing LMR approval: staff = naka-assign lang ang nakikita; Pending = Approver lang (admin: lahat)
            require_once __DIR__ . '/../purchasing/purch_approval.php';
            $admins = array_map('intval', array_column(live_q($db, "SELECT user_id FROM user_tb WHERE is_active = 1 AND LOWER(TRIM(user_type)) = 'admin'"), 'user_id'));
            $buyers = array_filter(array_map(static fn($r) => (int) ($r['data']['purchaser_id'] ?? 0), $list), static fn($p) => $p > 1);
            $to = array_values(array_intersect($to, $admins));
            $to = pa_active($db) ? array_merge($to, pa_approvers($db)['approve']) : array_merge($to, $buyers);
            notif_push($db, array_diff($to, [$owner]), 'purch_new', $ref, $me, $title,
                (trim((string) ($d['requestor'] ?? '')) ?: $who) . ' submitted a new Purchasing LMR');
            if ($owner && $owner !== $me) notif_push($db, [$owner], 'purch_activity', $ref, $me, $title, $who . ' created a Purchasing LMR for you');
        }
        $upd = [];
        foreach ($by['purch_request_tb']['U'] ?? [] as $r) {
            foreach (['order_status', 'status', 'purchaser_id'] as $c) {
                $v = live_new($r, $c);
                if ($v === null || ($c === 'order_status' && in_array(strtolower($v), ['', 'n/a'], true))) continue;
                $upd[(int) $r['pk']] = [$c, $v];
                break;
            }
        }
        if ($upd) {
            require_once __DIR__ . '/../config/purchasing.php';
            $grp = [];
            foreach (live_q($db, 'SELECT request_id, lmr_no, item, user_id, created_by, purchaser_id FROM purch_request_tb WHERE request_id IN (' . implode(',', array_keys($upd)) . ')') as $x) {
                [$c, $v] = $upd[(int) $x['request_id']];
                $grp[$x['lmr_no'] . '|' . $c . '|' . strtolower($v)][] = $x;
            }
            foreach ($grp as $list) {
                $x = $list[0];
                [$c, $v] = $upd[(int) $x['request_id']];
                require_once __DIR__ . '/../purchasing/lmr_number.php';
                $title = purch_lmr_label($db, (string) $x['lmr_no']) . ' · ' . live_list(array_column($list, 'item'));
                $to = [(int) $x['user_id'], (int) $x['created_by']];
                $buyers = array_filter(array_map('intval', array_column($list, 'purchaser_id')), static fn($p) => $p > 1);
                if ($c === 'purchaser_id') {
                    if ((int) $v > 1) notif_push($db, [(int) $v], 'purch_activity', (int) $x['request_id'], $me, $title, $who . ' assigned this LMR to you');
                    continue;
                }
                $body = strtolower($v) === 'cancelled' ? $who . ' cancelled this LMR'
                      : $who . ($c === 'status' ? ' changed the status to ' : ' changed the order status to ') . purch_label($v);
                notif_push($db, array_merge($to, $buyers), 'purch_activity', (int) $x['request_id'], $me, $title, $body);
            }
        }

        /* ---------- INVENTORY ---------- */
        $add = $by['item_tb']['I'] ?? [];
        if ($add) {
            $names = array_map(static fn($r) => (string) ($r['data']['name'] ?? ''), $add);
            notif_push($db, live_staff($db, 'assets.view'), 'asset_new', (int) $add[0]['pk'], $me,
                live_list($names) . (count($add) > 1 ? ' (' . live_items(count($add)) . ')' : ''), $who . ' added to Assets');
        }
        $hand = [];
        foreach ($by['transaction_tb']['I'] ?? [] as $r) {
            $a = strtolower(trim((string) ($r['data']['action'] ?? '')));
            if (in_array($a, ['issued', 'borrowed'], true)) $hand[(int) ($r['data']['user_id'] ?? 0)][$a][] = $r;
        }
        foreach ($hand as $uid => $acts) foreach ($acts as $a => $list) {
            if ($uid <= 0) continue;
            $ids = implode(',', array_map(static fn($r) => (int) ($r['data']['item_id'] ?? 0), $list)) ?: '0';
            $names = array_column(live_q($db, "SELECT name FROM item_tb WHERE item_id IN ($ids)"), 'name');
            notif_push($db, [$uid], 'asset_issued', (int) $list[0]['pk'], $me, live_list($names) ?: live_items(count($list)),
                $who . ($a === 'issued' ? ' issued to you' : ' lent to you'));
        }
        $back = [];
        foreach ($by['transaction_tb']['U'] ?? [] as $r) if (strtolower((string) live_new($r, 'action')) === 'returned') $back[] = (int) $r['pk'];
        if ($back) {
            $grp = [];
            foreach (live_q($db, 'SELECT t.transaction_id, t.user_id, i.name FROM transaction_tb t LEFT JOIN item_tb i ON i.item_id = t.item_id WHERE t.transaction_id IN (' . implode(',', $back) . ')') as $x) $grp[(int) $x['user_id']][] = $x;
            foreach ($grp as $uid => $list) {
                if ($uid > 0) notif_push($db, [$uid], 'asset_issued', (int) $list[0]['transaction_id'], $me, live_list(array_column($list, 'name')), $who . ' recorded the return of');
            }
        }
    }
}
