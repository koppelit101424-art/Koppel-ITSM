<?php
/*
 * ============================================================================
 *  HELP CENTER - OPINYON SA METRICS (admin)
 * ============================================================================
 *  ANO ITO : Mga bilang ng system (tickets, IT LMR, Purchasing, Inventory) at
 *            OPINYON batay sa malinaw na patakaran, kaya gumagana kahit naka-OFF
 *            ang AI. Kapag naka-ON ang AI insights, ang BILANG lang (walang
 *            pangalan o detalye ng user) ang ibinibigay sa lokal na model.
 *  GAMIT   : help_metrics($conn) ; help_opinions($metrics)
 *  DATA    : ticket_tb, ticket_ratings, request_tb, purch_request_tb,
 *            purch_request_history_tb, item_tb, system_settings
 *  OUTPUT  : metrics = [key => [label, value]] ; opinions = [[tone, title, text, link]]
 * ============================================================================
 */
if (!function_exists('help_metrics')) {
    function help_metrics(mysqli $conn): array
    {
        $one = static function (string $sql) use ($conn) {
            $r = $conn->query($sql);
            $v = $r ? ($r->fetch_row()[0] ?? null) : null;
            return $v === null ? null : (float) $v;
        };
        $open = "LOWER(status) NOT IN ('resolved', 'closed', 'canceled')";
        $pr   = "LOWER(TRIM(status))";
        $fin  = "(SELECT h.request_id, MAX(h.date_created) d FROM purch_request_history_tb h
                   WHERE LOWER(JSON_VALUE(h.changes_json, '$.status.new')) = 'final po approved' GROUP BY h.request_id) f";
        $low  = (int) ($one("SELECT setting_value FROM system_settings WHERE setting_key = 'low_stock_threshold'") ?? 5);
        $top  = $conn->query("SELECT subject, COUNT(*) n FROM ticket_tb WHERE date_created >= NOW() - INTERVAL 30 DAY GROUP BY subject ORDER BY n DESC LIMIT 1");
        $top  = $top ? $top->fetch_assoc() : null;
        return [
            'tk_open'    => ['Open tickets', $one("SELECT COUNT(*) FROM ticket_tb WHERE $open")],
            'tk_old'     => ['Open tickets older than 3 days', $one("SELECT COUNT(*) FROM ticket_tb WHERE $open AND date_created < NOW() - INTERVAL 3 DAY")],
            'tk_30'      => ['Tickets in the last 30 days', $one('SELECT COUNT(*) FROM ticket_tb WHERE date_created >= NOW() - INTERVAL 30 DAY')],
            'tk_prev'    => ['Tickets in the 30 days before', $one('SELECT COUNT(*) FROM ticket_tb WHERE date_created >= NOW() - INTERVAL 60 DAY AND date_created < NOW() - INTERVAL 30 DAY')],
            'tk_top'     => ['Most common subject (30 days)', $top ? (string) $top['subject'] : null],
            'tk_top_n'   => ['Tickets with that subject', $top ? (float) $top['n'] : null],
            'tk_rate'    => ['Average rating (90 days)', $one('SELECT ROUND(AVG(rating), 2) FROM ticket_ratings WHERE created_at >= NOW() - INTERVAL 90 DAY')],
            'tk_rate_n'  => ['Ratings (90 days)', $one('SELECT COUNT(*) FROM ticket_ratings WHERE created_at >= NOW() - INTERVAL 90 DAY')],
            'it_pend'    => ['IT LMR items pending', $one("SELECT COUNT(*) FROM request_tb WHERE $pr = 'pending'")],
            'it_old'     => ['IT LMR items pending over 7 days', $one("SELECT COUNT(*) FROM request_tb WHERE $pr = 'pending' AND date_created < CURDATE() - INTERVAL 7 DAY")],
            'pu_live'    => ['Purchasing items in progress', $one("SELECT COUNT(*) FROM purch_request_tb WHERE $pr NOT IN ('final po approved', 'rejected', 'closed', 'cancelled')")],
            'pu_pend7'   => ['Purchasing items pending over 7 days', $one("SELECT COUNT(*) FROM purch_request_tb WHERE $pr = 'pending' AND date_created < CURDATE() - INTERVAL 7 DAY")],
            'pu_late'    => ['Purchasing items past the needed date', $one("SELECT COUNT(*) FROM purch_request_tb WHERE $pr NOT IN ('final po approved', 'rejected', 'closed', 'cancelled') AND date_needed < CURDATE()")],
            'pu_days'    => ['Average days to Final PO (90 days)', $one("SELECT ROUND(AVG(DATEDIFF(f.d, r.date_created)), 1) FROM purch_request_tb r JOIN $fin ON f.request_id = r.request_id WHERE f.d >= NOW() - INTERVAL 90 DAY")],
            'pu_rej'     => ['Rejected share of finished items (%)', $one("SELECT ROUND(100 * SUM($pr = 'rejected') / NULLIF(COUNT(*), 0)) FROM purch_request_tb WHERE $pr IN ('final po approved', 'rejected', 'closed')")],
            'as_all'     => ['Items in Assets', $one('SELECT COUNT(*) FROM item_tb')],
            'as_low'     => ['Items low in stock', $one("SELECT COUNT(*) FROM item_tb WHERE quantity > 0 AND quantity <= $low AND type_id = 8")],
            'as_zero'    => ['Consumables out of stock', $one('SELECT COUNT(*) FROM item_tb WHERE quantity <= 0 AND type_id = 8')],
        ];
    }

    function help_opinions(array $m): array
    {
        $v = static fn($k) => $m[$k][1] ?? null;
        $o = [];
        $add = static function (string $tone, string $title, string $text, string $link) use (&$o) { $o[] = ['tone' => $tone, 'title' => $title, 'text' => $text, 'link' => $link]; };
        $n = static fn($x) => rtrim(rtrim(number_format((float) $x, 1), '0'), '.');

        if ($v('tk_old') > 0) $add($v('tk_old') >= 5 ? 'bad' : 'warn', 'Old open tickets', $n($v('tk_old')) . ' of ' . $n($v('tk_open')) . ' open tickets are older than 3 days. Reassign or close them first; they hurt the SLA the most.', '?page=ticket/all_tickets');
        elseif ($v('tk_open') !== null) $add('good', 'Tickets are under control', 'No open ticket is older than 3 days.', '?page=ticket/all_tickets');
        if ($v('tk_prev') >= 5 && $v('tk_30') !== null) {
            $d = round(100 * ($v('tk_30') - $v('tk_prev')) / $v('tk_prev'));
            if ($d >= 20) $add('warn', 'Ticket volume is rising', $n($v('tk_30')) . ' tickets in 30 days, up ' . $d . '% from the 30 days before.', '?page=dashboard');
            elseif ($d <= -20) $add('good', 'Ticket volume is falling', $n($v('tk_30')) . ' tickets in 30 days, down ' . abs($d) . '% from the 30 days before.', '?page=dashboard');
        }
        if ($v('tk_top') && $v('tk_30') >= 10 && $v('tk_top_n') / $v('tk_30') >= .3) $add('info', 'One subject dominates', '"' . $v('tk_top') . '" is ' . round(100 * $v('tk_top_n') / $v('tk_30')) . '% of the tickets in 30 days. A Help Center article or a permanent fix for it would save the most time.', '?page=help/center');
        if ($v('tk_rate_n') >= 5) {
            if ($v('tk_rate') < 4) $add('warn', 'Ratings need attention', 'Average rating is ' . $n($v('tk_rate')) . ' of 5 from ' . $n($v('tk_rate_n')) . ' ratings. Read the low-rated tickets.', '?page=ticket/all_tickets');
            else $add('good', 'Users are satisfied', 'Average rating is ' . $n($v('tk_rate')) . ' of 5 from ' . $n($v('tk_rate_n')) . ' ratings.', '?page=ticket/all_tickets');
        } elseif ($v('tk_rate_n') !== null) $add('info', 'Too few ratings', 'Only ' . $n($v('tk_rate_n')) . ' ratings in 90 days, so satisfaction cannot be judged yet. Ask users to rate closed tickets.', '?page=ticket/all_tickets');
        if ($v('it_old') > 0) $add($v('it_old') >= 10 ? 'bad' : 'warn', 'IT LMR waiting too long', $n($v('it_old')) . ' of ' . $n($v('it_pend')) . ' pending IT LMR items have waited over 7 days.', '?page=ticket/requests');
        if ($v('pu_pend7') > 0) $add($v('pu_live') && $v('pu_pend7') / $v('pu_live') >= .4 ? 'bad' : 'warn', 'Purchasing backlog at the first step', $n($v('pu_pend7')) . ' of ' . $n($v('pu_live')) . ' items in progress are still Pending after 7 days.' . ($v('pu_live') && $v('pu_pend7') / $v('pu_live') >= .4 ? ' Most of the delay is at the first step.' : ''), '?page=ticket/purch_lmr');
        if ($v('pu_late') > 0) $add('bad', 'Past the needed date', $n($v('pu_late')) . ' Purchasing items are past the date needed. Confirm with the requestors which are still needed.', '?page=ticket/purch_lmr');
        if ($v('pu_days') !== null) $add($v('pu_days') <= 10 ? 'good' : 'info', 'Time to Final PO', 'It takes ' . $n($v('pu_days')) . ' calendar days on average to reach Final PO Approved (last 90 days).', '?page=ticket/purch_lmr');
        if ($v('pu_rej') >= 25) $add('warn', 'Many rejected requests', $n($v('pu_rej')) . '% of finished Purchasing items were rejected. Clearer descriptions and specs may prevent this.', '?page=ticket/purch_lmr');
        if ($v('as_zero') > 0) $add('warn', 'Consumables out of stock', $n($v('as_zero')) . ' consumables are out of stock and ' . $n($v('as_low')) . ' are low. Check if they need an IT LMR.', '?page=inventory/all_assets&status=low');
        $rank = ['bad' => 0, 'warn' => 1, 'info' => 2, 'good' => 3];
        usort($o, static fn($a, $b) => $rank[$a['tone']] <=> $rank[$b['tone']]);
        return $o;
    }
}
