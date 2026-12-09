<?php
/*
 * ============================================================================
 *  LOGIN FLOW (v2.10): Employee ID o email -> piliin ang account -> paraan
 * ============================================================================
 *  ANO ITO : Mga hakbang ng login, gaya ng Facebook:
 *              1. Employee ID o email + password (o "Email me a code")
 *              2. Kapag higit sa isang account lang: "Choose your account"
 *                 (diretso na kapag tama ang password para sa napili)
 *              3. "Choose a way to sign in" kapag hindi tumugma ang password
 *              4. Password, o ang 6-digit na code
 *            Nasa database (hindi sa form) kung aling mga account ang tumama
 *            at alin ang napili. Ang form ay may random token lang.
 *  GAMIT   : ITSM/login.php
 *              login_schema($conn)
 *              lf_match($conn, $id)          -> mga account na tumama
 *              lf_new / lf_get / lf_set      -> estado ng login (token)
 *              lf_send_code / lf_check_code  -> code sa email
 *  DATA    : user_tb ; login_challenge_tb (estado, 30 minuto) ;
 *            login_code_sent_tb (ilang code ang naipadala, para sa limit)
 *  OUTPUT  : Mga function lang. Hindi kailanman sine-save ang code o password.
 * ============================================================================
 */
const LF_TTL        = 1800;   // 30 minuto para matapos ang login
const LF_CODE_TTL   = 600;    // 10 minuto ang bisa ng code
const LF_CODE_TRIES = 5;      // maling code bago ito mawalan ng bisa
const LF_PASS_TRIES = 5;      // maling password bago magsimula ulit
const LF_RESEND     = 60;     // segundo bago puwedeng magpadala ulit
const LF_SEND_HOUR  = 5;      // code bawat account bawat oras
const LF_MAX_LIST   = 10;     // lampas dito: huwag ilista (hal. Employee ID na "N/A")

/* Mga table (dagdag lang; tinatawag din ng scripts/deploy/schema_boot.php) */
function login_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $conn->query("CREATE TABLE IF NOT EXISTS login_challenge_tb (
        token_hash   CHAR(64) NOT NULL PRIMARY KEY,
        ident        VARCHAR(150) NOT NULL DEFAULT '',
        user_ids     VARCHAR(200) NOT NULL DEFAULT '',
        chosen_id    INT NULL,
        code_hash    CHAR(64) NULL,
        code_expires INT NULL,
        code_tries   TINYINT NOT NULL DEFAULT 0,
        code_sent_at INT NULL,
        pass_tries   TINYINT NOT NULL DEFAULT 0,
        created_at   INT NOT NULL,
        ip           VARCHAR(45) NOT NULL DEFAULT '',
        KEY idx_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Mga account na tumugma ang password na na-type sa unang page (hindi ang password mismo)
    if (!$conn->query("SHOW COLUMNS FROM login_challenge_tb LIKE 'pass_ok'")->num_rows)
        $conn->query("ALTER TABLE login_challenge_tb ADD COLUMN pass_ok VARCHAR(200) NOT NULL DEFAULT '' AFTER chosen_id, ADD COLUMN want VARCHAR(10) NOT NULL DEFAULT '' AFTER pass_ok");
    // Kailangang magpalit ng password sa susunod na sign-in (Add user: "Ask for a new password at first sign-in")
    $conn->query("CREATE TABLE IF NOT EXISTS user_pw_change_tb (
        user_id INT NOT NULL PRIMARY KEY,
        set_by  INT NULL,
        set_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $conn->query("CREATE TABLE IF NOT EXISTS login_code_sent_tb (
        id      INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        sent_at INT NOT NULL,
        ip      VARCHAR(45) NOT NULL DEFAULT '',
        KEY idx_user_time (user_id, sent_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function lf_ip(): string { return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45); }

/*
 * Mga aktibong account na may ganitong email o Employee ID (hanggang LF_MAX_LIST + 1).
 * v3.00: o AD username (KOPPEL\jdelacruz / jdelacruz / jdelacruz@koppel.local) ng user na naka-AD.
 */
function lf_match(mysqli $conn, string $id): array
{
    $ad = '';
    if (function_exists('integ_ad_norm') && function_exists('integ_schema')) { integ_schema($conn); $ad = integ_ad_norm($id); }
    $sql = "SELECT user_id, emp_id, fullname, user_type, department, company, email, password FROM user_tb
            WHERE (email = ? OR emp_id = ?" . ($ad !== '' ? ' OR user_id IN (SELECT user_id FROM user_integration_tb WHERE ad_on = 1 AND ad_user = ?)' : '') . ")
              AND is_active = 1 ORDER BY fullname, user_id LIMIT " . (LF_MAX_LIST + 1);
    $st = $conn->prepare($sql);
    if ($ad !== '') $st->bind_param('sss', $id, $id, $ad); else $st->bind_param('ss', $id, $id);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return $rows;
}
/* May naka-disable bang account na ganito (para sa tamang mensahe) */
function lf_has_disabled(mysqli $conn, string $id): bool
{
    $st = $conn->prepare('SELECT 1 FROM user_tb WHERE (email = ? OR emp_id = ?) AND is_active = 0 LIMIT 1');
    $st->bind_param('ss', $id, $id);
    $st->execute();
    $ok = (bool) $st->get_result()->fetch_row();
    $st->close();
    return $ok;
}
function lf_user(mysqli $conn, int $uid): ?array
{
    $st = $conn->prepare('SELECT user_id, emp_id, fullname, user_type, department, company, email, password, is_active FROM user_tb WHERE user_id = ?');
    $st->bind_param('i', $uid);
    $st->execute();
    $r = $st->get_result()->fetch_assoc() ?: null;
    $st->close();
    return $r;
}

/* ---------- ESTADO (token sa form, hash sa database) ---------- */
function lf_new(mysqli $conn, string $ident, array $ids, array $passOk = [], string $want = ''): string
{
    login_schema($conn);
    $conn->query('DELETE FROM login_challenge_tb WHERE created_at < ' . (time() - LF_TTL));
    $t = bin2hex(random_bytes(24));
    $h = hash('sha256', $t); $list = implode(',', array_map('intval', $ids)); $now = time(); $ip = lf_ip();
    $chosen = count($ids) === 1 ? (int) $ids[0] : null; $ok = implode(',', array_map('intval', $passOk));
    $st = $conn->prepare('INSERT INTO login_challenge_tb (token_hash, ident, user_ids, chosen_id, pass_ok, want, created_at, ip) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $st->bind_param('sssissis', $h, $ident, $list, $chosen, $ok, $want, $now, $ip);
    $st->execute();
    $st->close();
    return $t;
}
function lf_get(mysqli $conn, string $t): ?array
{
    if (!preg_match('/^[0-9a-f]{48}$/', $t)) return null;
    login_schema($conn);
    $h = hash('sha256', $t); $min = time() - LF_TTL;
    $st = $conn->prepare('SELECT * FROM login_challenge_tb WHERE token_hash = ? AND created_at >= ?');
    $st->bind_param('si', $h, $min);
    $st->execute();
    $r = $st->get_result()->fetch_assoc() ?: null;
    $st->close();
    if ($r) {
        $r['ids'] = array_map('intval', array_filter(explode(',', $r['user_ids'])));
        $r['ok_ids'] = array_map('intval', array_filter(explode(',', (string) ($r['pass_ok'] ?? ''))));
    }
    return $r;
}
function lf_set(mysqli $conn, string $t, array $f): void
{
    $sets = []; $types = ''; $vals = [];
    foreach ($f as $k => $v) {
        if (!in_array($k, ['chosen_id', 'pass_ok', 'code_hash', 'code_expires', 'code_tries', 'code_sent_at', 'pass_tries'], true)) continue;
        $sets[] = "$k = ?"; $types .= is_int($v) ? 'i' : 's'; $vals[] = $v;
    }
    if (!$sets) return;
    $types .= 's'; $vals[] = hash('sha256', $t);
    $st = $conn->prepare('UPDATE login_challenge_tb SET ' . implode(', ', $sets) . ' WHERE token_hash = ?');
    $st->bind_param($types, ...$vals);
    $st->execute();
    $st->close();
}
function lf_end(mysqli $conn, string $t): void
{
    $h = hash('sha256', $t);
    $st = $conn->prepare('DELETE FROM login_challenge_tb WHERE token_hash = ?');
    $st->bind_param('s', $h);
    $st->execute();
    $st->close();
}

/* ---------- BAGONG PASSWORD SA UNANG SIGN-IN ----------
 * lf_pw_required(conn, uid)     -> true kapag kailangang magpalit bago makapasok
 * lf_pw_require(conn, uid, by)  -> i-ON (Add user)
 * lf_pw_done(conn, uid)         -> i-OFF (napalitan na)
 */
const LF_PW_MIN = 8;          // haba ng bagong password na pinili ng user
function lf_pw_required(mysqli $conn, int $uid): bool
{
    login_schema($conn);
    $r = $conn->query('SELECT 1 FROM user_pw_change_tb WHERE user_id = ' . $uid);
    return $r && $r->num_rows > 0;
}
function lf_pw_require(mysqli $conn, int $uid, int $by): void
{
    login_schema($conn);
    $st = $conn->prepare('INSERT INTO user_pw_change_tb (user_id, set_by) VALUES (?, ?) ON DUPLICATE KEY UPDATE set_by = VALUES(set_by), set_at = NOW()');
    $st->bind_param('ii', $uid, $by);
    $st->execute();
    $st->close();
}
function lf_pw_done(mysqli $conn, int $uid): void
{
    login_schema($conn);
    $conn->query('DELETE FROM user_pw_change_tb WHERE user_id = ' . $uid);
}

/* ---------- PARA SA PAGPAPAKITA ---------- */
function lf_email_ok(?string $e): bool { return is_string($e) && filter_var(trim($e), FILTER_VALIDATE_EMAIL) !== false; }
/* ap***@gm***.com */
function lf_mask_email(string $e): string
{
    [$l, $d] = explode('@', trim($e), 2) + ['', ''];
    $dot = strrpos($d, '.');
    $host = $dot === false ? $d : substr($d, 0, $dot); $tld = $dot === false ? '' : substr($d, $dot);
    return mb_substr($l, 0, min(2, max(1, mb_strlen($l) - 1))) . '***@' . mb_substr($host, 0, 2) . '***' . $tld;
}
function lf_initials(string $name): string
{
    $p = preg_split('/\s+/', trim($name)) ?: [];
    $i = mb_substr($p[0] ?? '', 0, 1) . (count($p) > 1 ? mb_substr(end($p), 0, 1) : '');
    return mb_strtoupper($i !== '' ? $i : '?');
}

/* ---------- CODE SA EMAIL ----------
 * OUTPUT: '' kapag naipadala ; kung hindi, ang mensahe para sa user */
function lf_send_code(mysqli $conn, string $t, array $ch, array $u): string
{
    if ((int) $u['is_active'] !== 1) return 'This account is disabled. Contact IT to turn it back on.';
    if (!lf_email_ok($u['email'])) return 'This account has no email. Use your password.';
    $now = time();
    if ($ch['code_sent_at'] && $now - (int) $ch['code_sent_at'] < LF_RESEND) {
        $s = LF_RESEND - ($now - (int) $ch['code_sent_at']);
        return "Wait $s seconds before sending a new code.";
    }
    $uid = (int) $u['user_id']; $hour = $now - 3600;
    $conn->query('DELETE FROM login_code_sent_tb WHERE sent_at < ' . ($now - 86400));
    $st = $conn->prepare('SELECT COUNT(*) FROM login_code_sent_tb WHERE user_id = ? AND sent_at >= ?');
    $st->bind_param('ii', $uid, $hour);
    $st->execute();
    $sent = (int) $st->get_result()->fetch_row()[0];
    $st->close();
    if ($sent >= LF_SEND_HOUR) return 'Too many codes were sent to this account. Use your password, or try again in an hour.';

    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    try {
        require_once __DIR__ . '/../helpers/mailer.php';
        $m = itsm_mailer('Koppel ITSM');
        $m->Timeout = 15;
        $m->addAddress(trim($u['email']), (string) $u['fullname']);
        $m->Subject = 'Your Koppel ITSM sign-in code';           // walang code sa subject (naka-log ang subject)
        require_once __DIR__ . '/../helpers/email_layout.php';   // itsura ng email
        itsm_email_apply($m, [
            'preheader' => 'Use this code to sign in to Koppel ITSM. It expires in 10 minutes.',
            'eyebrow'   => 'Sign-in code',
            'title'     => 'Your sign-in code',
            'greeting'  => 'Hello ' . $u['fullname'] . ',',
            'intro'     => ['Enter this code on the sign-in page to continue.'],
            'code'      => $code,
            'outro'     => ['The code expires in 10 minutes and works once.', 'If you did not try to sign in, you can ignore this email. Your password stays the same.'],
        ]);
        if (!$m->send()) throw new RuntimeException('not sent');
    } catch (Throwable $e) {
        // Itala ang dahilan (walang code sa log)
        if (function_exists('log_system')) log_system('error', 'login_code_failed', 'Sign-in code was not sent to ' . trim((string) $u['email']) . ': ' . $e->getMessage(), ['user_id' => $uid], 'email');
        return 'We could not send the code right now. Use your password, or try again later.';
    }
    $ip = lf_ip();
    $st = $conn->prepare('INSERT INTO login_code_sent_tb (user_id, sent_at, ip) VALUES (?, ?, ?)');
    $st->bind_param('iis', $uid, $now, $ip);
    $st->execute();
    $st->close();
    lf_set($conn, $t, ['code_hash' => hash('sha256', $t . '|' . $code), 'code_expires' => $now + LF_CODE_TTL, 'code_tries' => 0, 'code_sent_at' => $now]);
    return '';
}
/* OUTPUT: '' kapag tama ; kung hindi, ang mensahe */
function lf_check_code(mysqli $conn, string $t, array $ch, string $code): string
{
    if (!$ch['code_hash']) return 'Send a code first.';
    if ((int) $ch['code_expires'] < time()) return 'This code has expired. Send a new code.';
    if ((int) $ch['code_tries'] >= LF_CODE_TRIES) return 'Too many wrong codes. Send a new code.';
    if (!preg_match('/^\d{6}$/', $code) || !hash_equals((string) $ch['code_hash'], hash('sha256', $t . '|' . $code))) {
        $n = (int) $ch['code_tries'] + 1;
        lf_set($conn, $t, ['code_tries' => $n]);
        return $n >= LF_CODE_TRIES ? 'Too many wrong codes. Send a new code.' : 'That code is not correct. Check the email and try again.';
    }
    lf_set($conn, $t, ['code_hash' => null, 'code_expires' => 0]);               // isang beses lang magagamit
    return '';
}
