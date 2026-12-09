<?php
/*
 * ============================================================================
 *  SETTINGS HELPERS
 * ============================================================================
 *  ANO ITO : Iisang pinagkukunan ng data ng Settings page at ng AJAX save:
 *              st_schema()  -> gumagawa ng business_hours / holidays /
 *                              working_days kung wala pa (ligtas ulitin)
 *              st_load()    -> lahat ng kasalukuyang setting
 *              st_minutes_label() -> "1 d 3 h" mula sa minuto
 *              st_save_sla()      -> save ng SLA targets + working days + business hours
 *              st_add_holiday() / st_delete_holiday()
 *            (ginagamit ng Settings page)
 *  GAMIT   : require_once __DIR__ . '/settings/settings_helpers.php';
 *            (admin/settings.php at admin/settings/settings_api.php)
 *  DATA    : system_settings, sla_settings, business_hours, working_days,
 *            holidays, item_type
 *  OUTPUT  : Mga array (walang HTML)
 * ============================================================================
 */

const ST_DAYS = ['monday' => 'Mon', 'tuesday' => 'Tue', 'wednesday' => 'Wed', 'thursday' => 'Thu',
                 'friday' => 'Fri', 'saturday' => 'Sat', 'sunday' => 'Sun'];

// Default ng mga system setting (kapag wala pa sa system_settings)
const ST_DEFAULTS = [
    'low_stock_threshold'  => '5',
    'auto_archive_days'    => '365',
    'default_item_type'    => '',
    'borrow_limit'         => '5',
    'require_approval'     => '0',
    'ticket_confirm_mode'  => 'always',   // Resolved / Not resolved ng customer: always | ask | off
    'ticket_not_resolved'  => 'close',    // "Not resolved": close (Close lang) | reopen (balik sa In progress)
    'ticket_visibility'    => 'assigned', // assigned (Triage = lahat; may assignee = siya lang) | all
    'ticket_assign_mode'   => 'claim',    // claim (nasa Triage, kahit sino ang kukuha) | round_robin (kusang naka-assign)
    'ticket_archive_days'  => 30,         // walang galaw nang ganito katagal -> Archived tab ng tickets
    'pcinv_enabled'        => 0,          // PC Inventory: scan ng network at ulat ng agent
    'pcinv_scan_ranges'    => '',         // mga range na ise-scan (hal. 10.0.0.0/24) ; '' = ARP cache lang
    'pcinv_offline_mins'   => 10,         // offline kapag ganito katagal nang walang nakita
    'pcinv_auto_enroll'    => 1,          // 1.3.19: kusang kumokonekta ang Koppel PC Monitor (walang token)
    'pcinv_enroll_nets'    => '',         // office network: approved agad ('' = private ranges + /16 ng server)
    'ticket_rr_staff'      => '',         // kasali sa round robin: "444,446" ('' = lahat ng aktibong IT staff)
    'email_borrow_subject' => 'Borrow Request Approved',
    'email_borrow_body'    => 'Your request for [ITEM] has been approved. Please collect it by [DATE].',
    'email_return_subject' => 'Item Return Reminder',
    'email_return_body'    => 'This is a reminder to return [ITEM] by [DUE_DATE]. Late returns may incur penalties.',
];

function st_schema(mysqli $conn) {
    static $done = false;
    if ($done) return;
    $done = true;
    $conn->query("CREATE TABLE IF NOT EXISTS business_hours (
        id INT PRIMARY KEY DEFAULT 1,
        start_time TIME NOT NULL DEFAULT '07:30:00',
        end_time TIME NOT NULL DEFAULT '18:00:00')");
    $conn->query("INSERT IGNORE INTO business_hours (id, start_time, end_time) VALUES (1, '07:30:00', '18:00:00')");
    $conn->query("CREATE TABLE IF NOT EXISTS holidays (
        id INT AUTO_INCREMENT PRIMARY KEY,
        holiday_date DATE NOT NULL UNIQUE,
        description VARCHAR(255) NULL)");
    $conn->query("CREATE TABLE IF NOT EXISTS working_days (
        id INT PRIMARY KEY DEFAULT 1,
        monday TINYINT(1) DEFAULT 1, tuesday TINYINT(1) DEFAULT 1, wednesday TINYINT(1) DEFAULT 1,
        thursday TINYINT(1) DEFAULT 1, friday TINYINT(1) DEFAULT 1, saturday TINYINT(1) DEFAULT 0,
        sunday TINYINT(1) DEFAULT 0)");
    $conn->query("INSERT IGNORE INTO working_days (id, monday, tuesday, wednesday, thursday, friday, saturday, sunday)
                  VALUES (1, 1, 1, 1, 1, 1, 0, 0)");
}

function st_holidays(mysqli $conn) {
    $out = [];
    $res = $conn->query('SELECT id, holiday_date, description FROM holidays ORDER BY holiday_date ASC');
    while ($r = $res->fetch_assoc()) {
        $ts = strtotime($r['holiday_date']);
        $out[] = [
            'id'    => (int) $r['id'],
            'date'  => $r['holiday_date'],
            'label' => $ts ? date('D, M d, Y', $ts) : $r['holiday_date'],
            'desc'  => (string) $r['description'],
        ];
    }
    return $out;
}

function st_load(mysqli $conn) {
    st_schema($conn);
    $settings = ST_DEFAULTS;
    $res = $conn->query('SELECT setting_key, setting_value FROM system_settings');
    while ($r = $res->fetch_assoc()) $settings[$r['setting_key']] = $r['setting_value'];

    $sla = $conn->query("SELECT priority, response_minutes, resolution_minutes FROM sla_settings
                         ORDER BY FIELD(priority, 'highest', 'high', 'medium', 'low', 'lowest')")->fetch_all(MYSQLI_ASSOC);
    $hours = $conn->query('SELECT start_time, end_time FROM business_hours WHERE id = 1')->fetch_assoc()
          ?: ['start_time' => '07:30:00', 'end_time' => '18:00:00'];
    $days  = $conn->query('SELECT * FROM working_days WHERE id = 1')->fetch_assoc() ?: [];
    $types = $conn->query('SELECT type_id, type_name FROM item_type ORDER BY type_name')->fetch_all(MYSQLI_ASSOC);

    return [
        'settings' => $settings,
        'sla'      => $sla,
        'hours'    => ['start' => substr($hours['start_time'], 0, 5), 'end' => substr($hours['end_time'], 0, 5)],
        'days'     => array_map(fn($k) => (int) ($days[$k] ?? 0), array_combine(array_keys(ST_DAYS), array_keys(ST_DAYS))),
        'holidays' => st_holidays($conn),
        'types'    => $types,
    ];
}

// 1500 -> "1 d 1 h" (24 oras na araw; label lang)
function st_minutes_label(int $m) {
    if ($m <= 0) return '0 min';
    $d = intdiv($m, 1440); $h = intdiv($m % 1440, 60); $n = $m % 60;
    return trim(($d ? "$d d " : '') . ($h ? "$h h " : '') . ($n ? "$n min" : ''));
}

/*
 * Save ng SLA targets + business calendar. $in = { sla: {priority: {response, resolution}},
 * days: {monday: 1, ...}, start: "07:30", end: "18:00" }
 * OUTPUT: [] kapag ok, o ['field' => 'error', ...]
 */
function st_save_sla(mysqli $conn, array $in) {
    st_schema($conn);
    $int = fn($v) => is_numeric($v) && (int) $v == $v ? (int) $v : null;
    $e = [];
    $rows = [];
    $known = array_column($conn->query('SELECT priority FROM sla_settings')->fetch_all(MYSQLI_ASSOC), 'priority');
    foreach ((array) ($in['sla'] ?? []) as $p => $v) {
        if (!in_array($p, $known, true)) continue;
        $r = $int($v['response'] ?? null);
        $s = $int($v['resolution'] ?? null);
        if ($r === null || $r < 1 || $r > 525600) { $e["sla_{$p}_response"] = 'Enter 1 or more minutes.'; continue; }
        if ($s === null || $s < 1 || $s > 525600) { $e["sla_{$p}_resolution"] = 'Enter 1 or more minutes.'; continue; }
        if ($s < $r) $e["sla_{$p}_resolution"] = 'Must be at least the response target.';
        $rows[$p] = [$r, $s];
    }
    $start = (string) ($in['start'] ?? '');
    $end   = (string) ($in['end'] ?? '');
    $okT   = fn($t) => (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t);
    if (!$okT($start)) $e['start'] = 'Enter a valid time.';
    if (!$okT($end))   $e['end']   = 'Enter a valid time.';
    elseif ($okT($start) && $end <= $start) $e['end'] = 'Must be later than the start time.';
    $days = [];
    foreach (array_keys(ST_DAYS) as $d) $days[$d] = !empty($in['days'][$d]) ? 1 : 0;
    if (!array_sum($days)) $e['days'] = 'Choose at least one working day.';
    if ($e) return $e;

    $conn->begin_transaction();
    $st = $conn->prepare('UPDATE sla_settings SET response_minutes = ?, resolution_minutes = ? WHERE priority = ?');
    foreach ($rows as $p => [$r, $s]) { $st->bind_param('iis', $r, $s, $p); $st->execute(); }
    $st->close();
    $st = $conn->prepare('UPDATE business_hours SET start_time = ?, end_time = ? WHERE id = 1');
    $st->bind_param('ss', $start, $end);
    $st->execute();
    $st->close();
    $st = $conn->prepare('UPDATE working_days SET monday = ?, tuesday = ?, wednesday = ?, thursday = ?, friday = ?, saturday = ?, sunday = ? WHERE id = 1');
    $st->bind_param('iiiiiii', $days['monday'], $days['tuesday'], $days['wednesday'], $days['thursday'], $days['friday'], $days['saturday'], $days['sunday']);
    $st->execute();
    $st->close();
    $conn->commit();
    return [];
}

// Dagdag na holiday. OUTPUT: [0, []] kapag ok; [422 | 409, ['field' => 'error']] kapag hindi
function st_add_holiday(mysqli $conn, array $in) {
    st_schema($conn);
    $date = (string) ($in['date'] ?? '');
    $desc = trim((string) ($in['desc'] ?? ''));
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    $e = [];
    if (!$d || $d->format('Y-m-d') !== $date) $e['holiday_date'] = 'Choose a date.';
    if ($desc === '') $e['holiday_desc'] = 'Enter a name for the holiday.';
    elseif (mb_strlen($desc) > 255) $e['holiday_desc'] = 'Too long (max 255 characters).';
    if ($e) return [422, $e];
    $st = $conn->prepare('INSERT IGNORE INTO holidays (holiday_date, description) VALUES (?, ?)');
    $st->bind_param('ss', $date, $desc);
    $st->execute();
    $added = $st->affected_rows > 0;
    $st->close();
    return $added ? [0, []] : [409, ['holiday_date' => 'Already in the list.']];
}

function st_delete_holiday(mysqli $conn, int $id) {
    $st = $conn->prepare('DELETE FROM holidays WHERE id = ?');
    $st->bind_param('i', $id);
    $st->execute();
    $st->close();
}
