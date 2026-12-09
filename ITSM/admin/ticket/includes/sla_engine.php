<?php
/*
 * ============================================================================
 *  SLA ENGINE
 * ============================================================================
 *  ANO ITO : Iisang computation ng SLA para sa SLA page at sa detalye nito
 *            (dati, magkakaibang kopya sa sla.php at sla_ticket_logs.php na
 *            magkaiba pa ang patakaran, kaya hindi nagtutugma ang bilang).
 *
 *            Patakaran (pareho ng dating leaderboard):
 *              - Business time lang ang binibilang: working days + business hours
 *                galing sa SLA Settings, at hindi kasama ang holidays
 *              - Huminto ang orasan habang "pending" ang status
 *              - First response = unang palit mula "waiting for support" papunta
 *                in progress / pending / escalated / waiting for customer / canceled
 *              - Resolution    = unang palit papunta "resolved"
 *              - Met SLA       = pasok ang response AT ang resolution
 *              - Kasama: ticket na resolved / closed na ginawa sa loob ng petsa
 *
 *  GAMIT   : require_once __DIR__ . '/sla_engine.php';
 *            $R    = sla_range($_GET);   // ['start', 'end', 'active', 'presets', 'label']
 *            $cal  = sla_calendar($conn);
 *            $rows = sla_tickets($conn, '2026-11-01', '2026-11-30', $adminId = null, $withLogs = false);
 *            $sum  = sla_summary($conn, $rows, '2026-11-01', '2026-11-30');
 *
 *  DATA    : ticket_tb, ticket_logs, ticket_ratings, user_tb, sla_settings,
 *            business_hours, working_days, holidays
 *  OUTPUT  : Mga array (walang HTML)
 * ============================================================================
 */

const SLA_PRIORITIES = ['highest', 'high', 'medium', 'low', 'lowest'];
const SLA_RESPONSE_TO = ['in progress', 'pending', 'escalated', 'waiting for customer', 'canceled'];

/* ---------- Kalendaryo ng negosyo ---------- */
function sla_calendar(mysqli $conn) {
    static $cal = null;
    if ($cal) return $cal;
    $toSec = fn($t) => (int) substr($t, 0, 2) * 3600 + (int) substr($t, 3, 2) * 60;
    $bh = @$conn->query('SELECT start_time, end_time FROM business_hours WHERE id = 1');
    $bh = $bh ? $bh->fetch_assoc() : null;
    $wd = @$conn->query('SELECT * FROM working_days WHERE id = 1');
    $wd = $wd ? $wd->fetch_assoc() : null;
    $names = [1 => 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
    $days = [];
    foreach ($names as $n => $k) $days[$n] = $wd ? !empty($wd[$k]) : $n <= 5;
    $hol = [];
    $res = @$conn->query('SELECT holiday_date FROM holidays');
    if ($res) while ($r = $res->fetch_row()) $hol[$r[0]] = true;
    return $cal = [
        'start'    => $toSec($bh['start_time'] ?? '07:30:00'),
        'end'      => $toSec($bh['end_time'] ?? '18:00:00'),
        'days'     => $days,
        'holidays' => $hol,
    ];
}

function sla_targets(mysqli $conn) {
    $out = [];
    foreach ($conn->query('SELECT priority, response_minutes, resolution_minutes FROM sla_settings') as $r) {
        $out[strtolower($r['priority'])] = ['response' => (int) $r['response_minutes'], 'resolution' => (int) $r['resolution_minutes']];
    }
    return $out;
}

// Business minutes mula $a hanggang $b (unix time)
function sla_business_minutes(array $cal, int $a, int $b) {
    if ($b <= $a) return 0;
    $total = 0;
    $day = strtotime(date('Y-m-d', $a));
    while ($day < $b) {
        $ymd = date('Y-m-d', $day);
        if ($cal['days'][(int) date('N', $day)] && empty($cal['holidays'][$ymd])) {
            $s = max($a, $day + $cal['start']);
            $e = min($b, $day + $cal['end']);
            if ($e > $s) $total += $e - $s;
        }
        $day = strtotime('+1 day', $day);
    }
    return $total / 60;
}

// Business minutes na hindi kasama ang oras na "pending" ang ticket
function sla_effective_minutes(array $cal, array $logs, int $from, int $to) {
    if ($to <= $from) return 0;
    $total = 0;
    $cur = $from;
    foreach ($logs as $l) {
        if ($l['at'] > $to) break;
        if ($l['at'] < $from) continue;
        if ($l['new'] === 'pending' && $cur !== null) { $total += sla_business_minutes($cal, $cur, $l['at']); $cur = null; }
        if ($l['old'] === 'pending') $cur = $l['at'];
    }
    if ($cur !== null) $total += sla_business_minutes($cal, $cur, $to);
    return (int) round($total);
}

/*
 * Mga ticket na sakop (resolved / closed, ginawa sa loob ng petsa) + SLA bawat isa.
 * $adminId: null = lahat; 0 = walang assignee
 * OUTPUT: [ [id, number, priority, subject, details, issue, created, admin_id, admin,
 *            response_min, resolution_min, target_response, target_resolution,
 *            response_met, resolution_met, met, rating, logs?], ... ]
 */
function sla_tickets(mysqli $conn, string $from, string $to, ?int $adminId = null, bool $withLogs = false) {
    $cal = sla_calendar($conn);
    $targets = sla_targets($conn);
    $sql = "SELECT t.ticket_id, t.ticket_number, t.priority, t.subject, t.subject_details, t.issue, t.date_created,
                   t.assigned_to, a.fullname AS admin_name
            FROM ticket_tb t
            LEFT JOIN user_tb a ON a.user_id = t.assigned_to
            WHERE LOWER(t.status) IN ('resolved', 'closed') AND DATE(t.date_created) BETWEEN ? AND ?";
    if ($adminId !== null) $sql .= $adminId > 0 ? ' AND t.assigned_to = ?' : ' AND (t.assigned_to IS NULL OR t.assigned_to = 0)';
    $sql .= ' ORDER BY t.date_created DESC';
    $st = $conn->prepare($sql);
    if ($adminId !== null && $adminId > 0) $st->bind_param('ssi', $from, $to, $adminId);
    else $st->bind_param('ss', $from, $to);
    $st->execute();
    $tickets = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    if (!$tickets) return [];

    // Lahat ng status log sa iisang query (walang query bawat ticket)
    $ids = implode(',', array_map('intval', array_column($tickets, 'ticket_id')));
    $logs = [];
    foreach ($conn->query("SELECT ticket_id, old_value, new_value, created_at FROM ticket_logs
                           WHERE field_name = 'status' AND ticket_id IN ($ids) ORDER BY created_at ASC, log_id ASC") as $l) {
        $logs[(int) $l['ticket_id']][] = ['old' => strtolower(trim((string) $l['old_value'])), 'new' => strtolower(trim((string) $l['new_value'])),
                                          'at' => strtotime($l['created_at']), 'when' => $l['created_at']];
    }

    $out = [];
    foreach ($tickets as $t) {
        $id = (int) $t['ticket_id'];
        $p = strtolower((string) ($t['priority'] ?: 'medium'));
        $tl = $logs[$id] ?? [];
        $created = strtotime($t['date_created']);
        $respAt = $resAt = null;
        foreach ($tl as $l) {
            if ($respAt === null && $l['old'] === 'waiting for support' && in_array($l['new'], SLA_RESPONSE_TO, true)) $respAt = $l['at'];
            if ($resAt === null && $l['new'] === 'resolved') $resAt = $l['at'];
        }
        $tr = $targets[$p]['response'] ?? 240;
        $ts = $targets[$p]['resolution'] ?? 4320;
        $rm = $respAt !== null ? sla_effective_minutes($cal, $tl, $created, $respAt) : null;
        $sm = $resAt !== null ? sla_effective_minutes($cal, $tl, $created, $resAt) : null;
        $row = [
            'id' => $id, 'number' => (string) $t['ticket_number'], 'priority' => $p,
            'subject' => (string) $t['subject'], 'details' => (string) $t['subject_details'], 'issue' => (string) $t['issue'],
            'created' => $t['date_created'], 'admin_id' => (int) $t['assigned_to'],
            'admin' => (string) ($t['admin_name'] ?: 'Unassigned'),
            'response_min' => $rm, 'resolution_min' => $sm, 'target_response' => $tr, 'target_resolution' => $ts,
            'response_met' => $rm !== null && $rm <= $tr, 'resolution_met' => $sm !== null && $sm <= $ts,
            'rating' => null,   // PRIVATE: walang rating bawat ticket; CSAT / DSAT lang sa kabuuan
        ];
        $row['met'] = $row['response_met'] && $row['resolution_met'];
        if ($withLogs) {
            $prev = $created; $steps = [];
            foreach ($tl as $l) {
                $steps[] = ['from' => $l['old'], 'to' => $l['new'], 'when' => $l['when'],
                            'minutes' => sla_effective_minutes($cal, $tl, $prev, $l['at'])];
                $prev = $l['at'];
            }
            $row['logs'] = $steps;
        }
        $out[] = $row;
    }
    return $out;
}

/* ---------- Kabuuan: team, bawat priority, bawat admin, CSAT, open ---------- */
function sla_summary(mysqli $conn, array $rows, string $from, string $to) {
    $pct = fn($a, $b) => $b > 0 ? round($a / $b * 100, 1) : null;
    $avg = fn(array $v) => $v ? (int) round(array_sum($v) / count($v)) : null;

    $team = ['total' => count($rows), 'response_met' => 0, 'resolution_met' => 0, 'met' => 0, 'resp' => [], 'res' => []];
    $prio = [];
    $admins = [];
    foreach (SLA_PRIORITIES as $p) $prio[$p] = ['total' => 0, 'response_met' => 0, 'resolution_met' => 0, 'resp' => [], 'res' => []];
    foreach ($rows as $r) {
        $team['response_met'] += $r['response_met'];
        $team['resolution_met'] += $r['resolution_met'];
        $team['met'] += $r['met'];
        if ($r['response_min'] !== null) $team['resp'][] = $r['response_min'];
        if ($r['resolution_min'] !== null) $team['res'][] = $r['resolution_min'];
        $p = isset($prio[$r['priority']]) ? $r['priority'] : 'medium';
        $prio[$p]['total']++;
        $prio[$p]['response_met'] += $r['response_met'];
        $prio[$p]['resolution_met'] += $r['resolution_met'];
        if ($r['response_min'] !== null) $prio[$p]['resp'][] = $r['response_min'];
        if ($r['resolution_min'] !== null) $prio[$p]['res'][] = $r['resolution_min'];
        $k = $r['admin_id'];
        $admins[$k] = $admins[$k] ?? ['id' => $k, 'name' => $r['admin'], 'total' => 0, 'met' => 0, 'res' => []];
        $admins[$k]['total']++;
        $admins[$k]['met'] += $r['met'];
        if ($r['resolution_min'] !== null) $admins[$k]['res'][] = $r['resolution_min'];
    }

    // Open ngayon (bawat assignee)
    $open = []; $openTotal = 0;
    foreach ($conn->query("SELECT t.assigned_to, a.fullname, COUNT(*) AS n FROM ticket_tb t LEFT JOIN user_tb a ON a.user_id = t.assigned_to
                           WHERE LOWER(t.status) NOT IN ('resolved', 'closed', 'canceled') GROUP BY t.assigned_to, a.fullname") as $r) {
        $k = (int) $r['assigned_to'];
        $open[$k] = (int) $r['n'];
        $openTotal += (int) $r['n'];
        if (!isset($admins[$k]) && $k) $admins[$k] = ['id' => $k, 'name' => (string) ($r['fullname'] ?: 'Unassigned'), 'total' => 0, 'met' => 0, 'res' => []];
    }

    /*
     * CSAT / DSAT (kabuuan lang; PRIVATE ang rating bawat ticket)
     *   CSAT % = 4-5 stars / lahat ng rating    DSAT % = 1-2 stars / lahat
     *   Bago: ticket_csat_tb (bawat resolve / close; petsa ng rating, IT na naka-assign noon)
     *   Luma: ticket_ratings ng mga ticket na walang bagong rating (petsa ng ticket)
     */
    $hasCsat = ($r = $conn->query("SHOW TABLES LIKE 'ticket_csat_tb'")) && $r->num_rows > 0;
    $sql = "SELECT t.assigned_to AS agent, r.rating FROM ticket_ratings r JOIN ticket_tb t ON t.ticket_id = r.ticket_id
            WHERE DATE(t.date_created) BETWEEN ? AND ?"
         . ($hasCsat ? " AND NOT EXISTS (SELECT 1 FROM ticket_csat_tb c2 WHERE c2.ticket_id = r.ticket_id)
            UNION ALL
            SELECT COALESCE(c.agent_id, 0), c.rating FROM ticket_csat_tb c WHERE DATE(c.created_at) BETWEEN ? AND ?" : '');
    $st = $conn->prepare($sql);
    if ($hasCsat) $st->bind_param('ssss', $from, $to, $from, $to); else $st->bind_param('ss', $from, $to);
    $st->execute();
    $csat = []; $csatAll = ['sum' => 0, 'n' => 0, 'good' => 0, 'bad' => 0];
    $dist = array_fill(1, 5, 0);
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $k = (int) $r['agent']; $v = (int) $r['rating'];
        if ($v < 1 || $v > 5) continue;
        $csat[$k] ??= ['sum' => 0, 'n' => 0, 'good' => 0, 'bad' => 0];
        foreach ([&$csat[$k], &$csatAll] as &$c) { $c['sum'] += $v; $c['n']++; if ($v >= 4) $c['good']++; if ($v <= 2) $c['bad']++; }
        unset($c);
        $dist[$v]++;
    }
    $st->close();
    $rate = static fn(array $c) => [
        'avg'  => $c['n'] ? round($c['sum'] / $c['n'], 2) : null, 'n' => $c['n'],
        'csat' => $c['n'] ? round($c['good'] / $c['n'] * 100, 1) : null,
        'dsat' => $c['n'] ? round($c['bad'] / $c['n'] * 100, 1) : null,
    ];

    $board = [];
    foreach ($admins as $k => $a) {
        $board[] = [
            'id' => $k, 'name' => $a['name'], 'open' => $open[$k] ?? 0, 'total' => $a['total'], 'met' => $a['met'],
            'failed' => $a['total'] - $a['met'], 'pct' => $pct($a['met'], $a['total']), 'avg_res' => $avg($a['res']),
            'csat' => isset($csat[$k]) ? $rate($csat[$k])['avg'] : null, 'csat_n' => $csat[$k]['n'] ?? 0,
            'csat_pct' => isset($csat[$k]) ? $rate($csat[$k])['csat'] : null, 'dsat_pct' => isset($csat[$k]) ? $rate($csat[$k])['dsat'] : null,
        ];
    }
    usort($board, fn($x, $y) => [($y['pct'] ?? -1), $y['total']] <=> [($x['pct'] ?? -1), $x['total']]);

    $prioOut = [];
    foreach ($prio as $p => $v) {
        $prioOut[$p] = ['total' => $v['total'], 'response_pct' => $pct($v['response_met'], $v['total']),
                        'resolution_pct' => $pct($v['resolution_met'], $v['total']), 'avg_resp' => $avg($v['resp']), 'avg_res' => $avg($v['res'])];
    }

    return [
        'team' => [
            'total' => $team['total'], 'met' => $team['met'], 'response_met' => $team['response_met'], 'resolution_met' => $team['resolution_met'],
            'response_pct' => $pct($team['response_met'], $team['total']), 'resolution_pct' => $pct($team['resolution_met'], $team['total']),
            'met_pct' => $pct($team['met'], $team['total']), 'avg_resp' => $avg($team['resp']), 'avg_res' => $avg($team['res']),
        ],
        'priority' => $prioOut,
        'board'    => $board,
        'open'     => $openTotal,
        'csat'     => $rate($csatAll) + ['dist' => $dist],   // avg, n, csat %, dsat %, dist
    ];
}

// 1500 -> "1d 1h" (business minutes; label lang)
function sla_dur(?int $m) {
    if ($m === null) return '—';
    if ($m <= 0) return '0m';
    $d = intdiv($m, 1440); $h = intdiv($m % 1440, 60); $n = $m % 60;
    return trim(($d ? "{$d}d " : '') . ($h ? "{$h}h " : '') . ($n && !$d ? "{$n}m" : ''));
}

/*
 * Petsa mula sa request (validated). Mali / wala -> This month.
 * OUTPUT: ['start', 'end', 'active' => preset key | 'custom', 'presets' => [key => [label, start, end]], 'label']
 */
function sla_range(array $get) {
    $ok = function ($d) { $x = DateTime::createFromFormat('!Y-m-d', (string) $d); return $x && $x->format('Y-m-d') === $d ? $d : null; };
    $today = date('Y-m-d');
    $q = (int) ceil(date('n') / 3);
    $presets = [
        'month'   => ['This month',   date('Y-m-01'), $today],
        'last'    => ['Last month',   date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
        '30d'     => ['Last 30 days', date('Y-m-d', strtotime('-29 days')), $today],
        'quarter' => ['This quarter', date('Y-') . str_pad((string) (($q - 1) * 3 + 1), 2, '0', STR_PAD_LEFT) . '-01', $today],
        'year'    => ['This year',    date('Y-01-01'), $today],
    ];
    $start = $ok($get['start'] ?? '') ?? $presets['month'][1];
    $end   = $ok($get['end'] ?? '') ?? $today;
    if ($end < $start) [$start, $end] = [$end, $start];
    $active = 'custom';
    foreach ($presets as $k => $p) if ($p[1] === $start && $p[2] === $end) { $active = $k; break; }
    return ['start' => $start, 'end' => $end, 'active' => $active, 'presets' => $presets,
            'label' => date('M d, Y', strtotime($start)) . ' – ' . date('M d, Y', strtotime($end))];
}
