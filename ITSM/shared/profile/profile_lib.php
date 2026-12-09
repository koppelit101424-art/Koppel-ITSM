<?php
/*
 * ============================================================================
 *  MY PROFILE - data at patakaran (shared, admin at user portal)
 * ============================================================================
 *  ANO ITO : Laman ng "My profile" page (shared/profile/profile_page.php) at
 *            mga patakaran ng pag-edit (shared/profile/profile_api.php):
 *              - Full name, Employee ID: diretso save (may check)
 *              - Email: code sa BAGONG email muna bago ma-save
 *  GAMIT   : require_once __DIR__ . '/profile_lib.php';
 *              pf_load($conn, $uid)          -> ['user'=>..., 'history'=>[...], 'desktops'=>[...]]
 *              pf_emp_locked($conn, $uid)    -> '' o dahilan kung bakit hindi mapalitan ang Employee ID
 *              pf_emp_placeholder($v)        -> true kapag "N/A", "-", "none" ...
 *              pf_schema($conn)              -> table ng email code (additive)
 *  DATA    : user_tb, perm_user_role_tb, perm_user_dept_tb, transaction_tb + item_tb,
 *            user_desktop_tb + desktop_tb, user_integration_tb, profile_email_tb
 *  OUTPUT  : Mga function lang
 * ============================================================================
 */
require_once __DIR__ . '/../helpers/text_utf8.php';

const PF_CODE_TTL   = 600;   // 10 minuto
const PF_CODE_TRIES = 5;     // maling code bago kailangang magpadala ulit
const PF_RESEND     = 60;    // segundo bago makapagpadala ulit
const PF_SEND_HOUR  = 5;     // pinakamaraming code bawat oras

if (!function_exists('pf_schema')) {
    /* Table ng email na pinapalitan (isang row bawat user). Additive; tawagin BAGO mag-transaction. */
    function pf_schema(mysqli $conn): void
    {
        static $done = false;
        if ($done) return;
        $conn->query("CREATE TABLE IF NOT EXISTS profile_email_tb (
            user_id     INT          NOT NULL PRIMARY KEY,
            new_email   VARCHAR(150) NOT NULL,
            code_hash   CHAR(64)     NOT NULL,
            expires_at  INT          NOT NULL,
            tries       TINYINT      NOT NULL DEFAULT 0,
            sent_at     INT          NOT NULL,
            hour_start  INT          NOT NULL DEFAULT 0,   -- simula ng bilang ng padala ngayong oras
            hour_count  TINYINT      NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $done = true;
    }

    /* Hash ng code: kasama ang user at ang bagong email (hindi mapapalitan ang email pagkatapos ipadala) */
    function pf_code_hash(int $uid, string $email, string $code): string
    {
        return hash('sha256', $uid . '|' . mb_strtolower(trim($email)) . '|' . $code);
    }

    /* "N/A", "-", "none" ... : hindi totoong Employee ID */
    function pf_emp_placeholder(string $v): bool
    {
        return (bool) preg_match('~^(n/?a|none|null|-+|\.+|0+|tbd|tba)$~i', trim($v));
    }

    /*
     * Bakit hindi mapalitan ang sariling Employee ID ('' = puwede).
     * Naka-Active Directory o Database sign-in: admin lang ang magpapalit (puwedeng ito ang username doon).
     */
    function pf_emp_locked(mysqli $conn, int $uid): string
    {
        $r = @$conn->query('SELECT ad_on, dbms_on FROM user_integration_tb WHERE user_id = ' . $uid);
        $i = $r ? $r->fetch_assoc() : null;
        if ($i && ((int) $i['ad_on'] === 1 || (int) $i['dbms_on'] === 1)) {
            return 'Your account signs in with ' . ((int) $i['ad_on'] === 1 ? 'Active Directory' : 'a database account')
                 . '. Ask IT to change your Employee ID.';
        }
        return '';
    }

    /* Petsa para sa display ('' kapag wala) */
    function pf_date($v, string $format = 'M d, Y'): string
    {
        $v = (string) ($v ?? '');
        if ($v === '' || strpos($v, '0000-00-00') === 0) return '';
        $ts = strtotime($v);
        return $ts ? date($format, $ts) : '';
    }

    /*
     * Lahat ng laman ng profile ng user na ito (siya mismo lang ang tumatawag).
     * Walang Windows key / MAC / IP ng desktop (sariling page ito, hindi pang-IT).
     * OUTPUT: null kapag wala ang user
     */
    function pf_load(mysqli $conn, int $uid): ?array
    {
        $st = $conn->prepare('SELECT user_id, emp_id, fullname, position, email, department, company, area,
                                     user_type, date_hired, date_resigned, is_active
                              FROM user_tb WHERE user_id = ?');
        $st->bind_param('i', $uid);
        $st->execute();
        $u = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$u) return null;

        // Positions / departments: ang nasa account muna, saka ang dagdag (permissions)
        $u['positions']   = trim((string) $u['position']) !== '' ? [trim((string) $u['position'])] : [];
        $u['departments'] = trim((string) $u['department']) !== '' ? [trim((string) $u['department'])] : [];
        foreach (['positions' => 'SELECT TRIM(role_name) FROM perm_user_role_tb WHERE user_id = ? ORDER BY 1',
                  'departments' => 'SELECT TRIM(dept_name) FROM perm_user_dept_tb WHERE user_id = ? ORDER BY 1'] as $k => $sql) {
            $x = @$conn->prepare($sql);
            if (!$x) continue;
            $x->bind_param('i', $uid);
            $x->execute();
            foreach ($x->get_result()->fetch_all() as [$n]) {
                if (!in_array(mb_strtolower((string) $n), array_map('mb_strtolower', $u[$k]), true)) $u[$k][] = (string) $n;
            }
            $x->close();
        }
        $u['is_active']     = (int) $u['is_active'] === 1;
        $u['date_hired']    = pf_date($u['date_hired']);
        $u['date_resigned'] = pf_date($u['date_resigned']);

        // Issued / borrowed
        $history = [];
        $st = $conn->prepare('SELECT t.action, t.quantity, t.action_date, t.date_returned, t.remarks,
                                     i.item_code, i.name, i.brand, i.model, i.serial_number
                              FROM transaction_tb t INNER JOIN item_tb i ON t.item_id = i.item_id
                              WHERE t.user_id = ? ORDER BY t.action_date DESC, t.transaction_id DESC');
        $st->bind_param('i', $uid);
        $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $ret = pf_date($r['date_returned'], 'M d, Y');
            $history[] = ['action' => (string) $r['action'], 'quantity' => (int) $r['quantity'],
                          'date' => pf_date($r['action_date'], 'M d, Y'), 'returned' => $ret,
                          'in_use' => $ret === '' && $r['action'] !== 'returned', 'remarks' => (string) ($r['remarks'] ?? ''),
                          'item_code' => (string) $r['item_code'], 'name' => (string) $r['name'],
                          'brand' => (string) $r['brand'], 'model' => (string) $r['model'], 'serial' => (string) $r['serial_number']];
        }
        $st->close();

        // Naka-assign na desktop
        $desktops = [];
        $st = $conn->prepare('SELECT d.computer_name, d.cpu, d.ram, d.rom_w_serial, d.monitor_w_serial, d.keyboard, d.mouse,
                                     d.tag_number, ud.date_created AS assigned_date, a.area AS area_name
                              FROM user_desktop_tb ud
                              INNER JOIN desktop_tb d     ON ud.desktop_id = d.desktop_id
                              LEFT JOIN desktop_area_tb a ON a.desktop_area_id = d.desktop_area_id
                              WHERE ud.user_id = ? ORDER BY ud.date_created DESC');
        $st->bind_param('i', $uid);
        $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $d) {
            $desktops[] = ['computer' => (string) ($d['computer_name'] ?? ''), 'area' => (string) ($d['area_name'] ?? ''),
                           'assigned' => pf_date($d['assigned_date']), 'cpu' => (string) ($d['cpu'] ?? ''), 'ram' => (string) ($d['ram'] ?? ''),
                           'rom' => (string) ($d['rom_w_serial'] ?? ''), 'monitor' => (string) ($d['monitor_w_serial'] ?? ''),
                           'keyboard' => (string) ($d['keyboard'] ?? ''), 'mouse' => (string) ($d['mouse'] ?? ''), 'tag' => (string) ($d['tag_number'] ?? '')];
        }
        $st->close();

        return itsm_utf8_deep(['user' => $u, 'history' => $history, 'desktops' => $desktops]);
    }
}
