<?php
/*
 * ============================================================================
 *  USER INTEGRATIONS (v3.00): Active Directory sign-in + Database (DBMS) access
 * ============================================================================
 *  ANO ITO : Bawat user (admin ang nagse-set sa Add / Edit user):
 *              DATABASE: MySQL username at password (galing sa DBA). Ito na ang
 *                        password sa sign-in: sinusubukan ang login sa MySQL.
 *                        Walang ITSM password para sa user na ito.
 *              AD      : AD username at password (sinusubok sa AD gamit ang LDAPS,
 *                        bind bilang ang user mismo; walang service account).
 *                        Sa PC na naka-domain, nakikilala rin ng login page ang
 *                        Windows account (Kerberos) para password na lang ang i-type.
 *                        Walang auto-login.
 *            Password check sa sign-in:
 *              1) may Database account -> MySQL
 *              2) naka-AD -> ITSM password O AD password (ITSM muna; AD gamit ang LDAPS)
 *              3) iba -> ITSM password
 *            Puwedeng mag-type ng AD username (hal. jdelacruz) sa sign-in.
 *
 *            MGA PATAKARAN:
 *              - WALANG password na sine-save (AD, MySQL, o kopya).
 *              - Hindi gumagawa ng MySQL account ang ITSM: ang DBA ang gumagawa.
 *                Sa Add / Edit: sinusubok agad; walang account = hindi mase-save.
 *              - AD: LDAPS lang (636, may certificate check); bawal ang blangkong
 *                password; disabled / locked / expired sa AD = hindi tinatanggap;
 *                3 mali / 15 min = hinto muna (para hindi ma-lock sa AD).
 *              - Windows account (Kerberos) galing lang sa Apache (ITSM/sso/).
 *              - Laging may isang aktibong admin na walang Database at AD
 *                (pang-emergency).
 *
 *  GAMIT   : require_once __DIR__ . '/integrations.php';
 *              integ_form_validate(...) / integ_form_store(...)   (Users: Save)
 *              integ_login_password($conn, $acct, $pw)            (sign-in)
 *              integ_sso_principal() / integ_sso_user()            (ITSM/sso/)
 *              integ_ad_test($conn, $by) / integ_dbms_test($conn, $by)
 *
 *  DATA    : user_tb ; user_integration_tb ; integration_setting_tb ;
 *            /var/www/koppel-itsm-config/<env>/ad.php    (AD hosts, domain, CA; walang password)
 *            /var/www/koppel-itsm-config/<env>/dbms.php  (host / port ng MySQL; optional)
 *
 *  OUTPUT  : Mga function lang.
 * ============================================================================
 */
require_once __DIR__ . '/config_path.php';

const INTEG_AD_FAIL_MAX    = 3;      // maling AD password ...
const INTEG_AD_FAIL_WINDOW = 900;    // ... sa loob ng 15 minuto -> hinto muna

/* ---------------------------------------------------------------- TABLES */
function integ_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $conn->query("CREATE TABLE IF NOT EXISTS user_integration_tb (
        user_id         INT NOT NULL PRIMARY KEY,
        dbms_on         TINYINT(1) NOT NULL DEFAULT 0,
        dbms_user       VARCHAR(80) NOT NULL DEFAULT '',
        dbms_status     VARCHAR(20) NOT NULL DEFAULT 'off',
        dbms_checked_at INT NOT NULL DEFAULT 0,
        ad_on           TINYINT(1) NOT NULL DEFAULT 0,
        ad_user         VARCHAR(150) NOT NULL DEFAULT '',
        ad_status       VARCHAR(20) NOT NULL DEFAULT 'off',
        ad_checked_at   INT NOT NULL DEFAULT 0,
        ad_fail_count   TINYINT NOT NULL DEFAULT 0,
        ad_fail_since   INT NOT NULL DEFAULT 0,
        updated_by      INT NULL,
        updated_at      DATETIME NULL,
        KEY idx_ad_user (ad_user)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $conn->query("CREATE TABLE IF NOT EXISTS integration_setting_tb (
        k          VARCHAR(50) NOT NULL PRIMARY KEY,
        v          TEXT NULL,
        updated_by INT NULL,
        updated_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function integ_setting(mysqli $conn, string $k, string $def = ''): string
{
    integ_schema($conn);
    $st = $conn->prepare('SELECT v FROM integration_setting_tb WHERE k = ?');
    $st->bind_param('s', $k);
    $st->execute();
    $r = $st->get_result()->fetch_row();
    $st->close();
    return $r ? (string) $r[0] : $def;
}
function integ_setting_set(mysqli $conn, string $k, string $v, int $by = 0): void
{
    integ_schema($conn);
    $st = $conn->prepare('INSERT INTO integration_setting_tb (k, v, updated_by, updated_at) VALUES (?, ?, ?, NOW())
                          ON DUPLICATE KEY UPDATE v = VALUES(v), updated_by = VALUES(updated_by), updated_at = NOW()');
    $st->bind_param('ssi', $k, $v, $by);
    $st->execute();
    $st->close();
}

/* Setting ng isang user (default kapag wala pa) */
function integ_user(mysqli $conn, int $uid): array
{
    integ_schema($conn);
    $st = $conn->prepare('SELECT * FROM user_integration_tb WHERE user_id = ?');
    $st->bind_param('i', $uid);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    return $r ?: ['user_id' => $uid, 'dbms_on' => 0, 'dbms_user' => '', 'dbms_status' => 'off', 'dbms_checked_at' => 0,
                  'ad_on' => 0, 'ad_user' => '', 'ad_status' => 'off', 'ad_checked_at' => 0, 'ad_fail_count' => 0, 'ad_fail_since' => 0];
}
function integ_user_set(mysqli $conn, int $uid, array $f, int $by = 0): void
{
    integ_schema($conn);
    $ok = ['dbms_on', 'dbms_user', 'dbms_status', 'dbms_checked_at', 'ad_on', 'ad_user', 'ad_status', 'ad_checked_at', 'ad_fail_count', 'ad_fail_since'];
    $f = array_intersect_key($f, array_flip($ok));
    if (!$f) return;
    $conn->query('INSERT IGNORE INTO user_integration_tb (user_id) VALUES (' . (int) $uid . ')');
    $sets = []; $types = ''; $vals = [];
    foreach ($f as $k => $v) { $sets[] = "$k = ?"; $types .= is_int($v) ? 'i' : 's'; $vals[] = $v; }
    $sets[] = 'updated_by = ?'; $types .= 'i'; $vals[] = $by;
    $types .= 'i'; $vals[] = $uid;
    $st = $conn->prepare('UPDATE user_integration_tb SET ' . implode(', ', $sets) . ', updated_at = NOW() WHERE user_id = ?');
    $st->bind_param($types, ...$vals);
    $st->execute();
    $st->close();
}
/* Para sa UI: walang counters */
function integ_user_public(mysqli $conn, int $uid): array
{
    $ig = integ_user($conn, $uid);
    unset($ig['ad_fail_count'], $ig['ad_fail_since']);
    return $ig;
}

/* ============================================================== ACTIVE DIRECTORY */
/*
 * Ang check ay direktang "bind" sa AD gamit ang username at password ng user
 * mismo (LDAPS). Walang service account at walang paghahanap: kapag tinanggap
 * ng AD, tama ang username at password (at hindi disabled / locked / expired).
 */

/* ad.php (labas ng web folder): hosts, port, domain, ca_file, timeout. null kapag wala o kulang */
function integ_ad_config(): ?array
{
    $f = itsm_config_file('ad.php');
    if (!$f) return null;
    $c = include $f;
    if (!is_array($c) || empty($c['hosts']) || empty($c['domain'])) return null;
    $c['hosts']   = array_values(array_filter((array) $c['hosts'], 'is_string'));
    $c['port']    = (int) ($c['port'] ?? 636);
    $c['domain']  = strtolower(trim((string) $c['domain']));
    $c['timeout'] = max(2, min(15, (int) ($c['timeout'] ?? 5)));
    return $c['hosts'] ? $c : null;
}
function integ_ad_state(mysqli $conn): array
{
    $ldap = function_exists('ldap_connect');
    $cfg  = integ_ad_config();
    $on   = integ_setting($conn, 'ad_enabled') === '1';
    $ok   = (int) integ_setting($conn, 'ad_test_ok', '0');
    return ['ldap' => $ldap, 'config' => $cfg !== null, 'enabled' => $on, 'tested' => $ok > 0, 'tested_at' => $ok,
            'test_msg' => integ_setting($conn, 'ad_test_msg'), 'domain' => $cfg['domain'] ?? '',
            'ready' => $ldap && $cfg !== null && $on && $ok > 0];
}
/* AD password ba ang gamit sa sign-in ng user na ito (walang MySQL) */
function integ_ad_governs(mysqli $conn, int $uid): bool
{
    static $ready = null;
    $ready = $ready ?? integ_ad_state($conn)['ready'];
    return $ready && (int) integ_user($conn, $uid)['ad_on'] === 1;
}
/* AD username: jdelacruz | jdelacruz@koppel.local | KOPPEL\jdelacruz */
function integ_ad_valid_user(string $u): bool
{
    return (bool) preg_match('/^(?:[A-Za-z0-9.-]{1,64}\\\\)?[A-Za-z0-9._-]{1,64}(?:@[A-Za-z0-9.-]{1,120})?$/', $u);
}
/* Iisang anyo para i-save at itugma: KOPPEL\jdelacruz -> jdelacruz ; may @ -> buo (maliliit na titik) */
function integ_ad_norm(string $u): string
{
    $u = strtolower(trim($u));
    return strpos($u, '\\') !== false ? substr($u, strpos($u, '\\') + 1) : $u;
}
/* Pang-bind (UPN): jdelacruz -> jdelacruz@koppel.local */
function integ_ad_upn(string $u, array $c): string
{
    $u = integ_ad_norm($u);
    return strpos($u, '@') !== false ? $u : $u . '@' . $c['domain'];
}
/* LDAPS lang, may certificate check. Walang bind dito. */
function integ_ad_connect(array $c, &$err)
{
    $err = '';
    if (!function_exists('ldap_connect')) { $err = 'The PHP LDAP extension is not installed.'; return null; }
    @ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_DEMAND);
    if (!empty($c['ca_file'])) @ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, (string) $c['ca_file']);
    $l = @ldap_connect(implode(' ', array_map(static fn($h) => 'ldaps://' . $h . ':' . $c['port'], $c['hosts'])));
    if (!$l) { $err = 'The Active Directory address is not valid.'; return null; }
    ldap_set_option($l, LDAP_OPT_PROTOCOL_VERSION, 3);
    ldap_set_option($l, LDAP_OPT_REFERRALS, 0);
    ldap_set_option($l, LDAP_OPT_NETWORK_TIMEOUT, $c['timeout']);
    ldap_set_option($l, LDAP_OPT_TIMELIMIT, $c['timeout']);
    return $l;
}
/*
 * Tama ba ang AD username at password (bind bilang ang user mismo).
 * OUTPUT: ['ok' => bool, 'code' => ok|bad|disabled|locked|expired|down|setup, 'msg' => ...]
 */
function integ_ad_check(string $adUser, string $password): array
{
    $c = integ_ad_config();
    if (!$c || !function_exists('ldap_connect')) return ['ok' => false, 'code' => 'setup', 'msg' => 'The Active Directory check is not set up yet (PHP LDAP and ad.php). See Integrations.'];
    if (!integ_ad_valid_user($adUser)) return ['ok' => false, 'code' => 'bad', 'msg' => 'Enter a valid AD username, for example jdelacruz.'];
    if ($password === '') return ['ok' => false, 'code' => 'bad', 'msg' => 'Enter the AD password.'];            // bawal ang anonymous bind
    $l = integ_ad_connect($c, $err);
    if (!$l) return ['ok' => false, 'code' => 'down', 'msg' => $err];
    $ok = @ldap_bind($l, integ_ad_upn($adUser, $c), $password);
    $no = $ok ? 0 : ldap_errno($l);
    $diag = '';
    if (!$ok) @ldap_get_option($l, LDAP_OPT_DIAGNOSTIC_MESSAGE, $diag);
    @ldap_unbind($l);
    if ($ok) return ['ok' => true, 'code' => 'ok', 'msg' => 'Active Directory accepted this username and password.'];
    if ($no === 49) {                                                       // AD sub-code: data 52e / 525 / 533 / 775 / 532 ...
        if (preg_match('/data (533)/i', (string) $diag)) return ['ok' => false, 'code' => 'disabled', 'msg' => 'This AD account is disabled.'];
        if (preg_match('/data (775)/i', (string) $diag)) return ['ok' => false, 'code' => 'locked', 'msg' => 'This AD account is locked. Ask IT to unlock it.'];
        if (preg_match('/data (532|701|773)/i', (string) $diag)) return ['ok' => false, 'code' => 'expired', 'msg' => 'The AD password has expired or must be changed. Change it on a Windows PC first.'];
        return ['ok' => false, 'code' => 'bad', 'msg' => 'Active Directory did not accept this username and password.'];
    }
    integ_log('ad_unreachable', 'Active Directory check failed: ' . ($no === -1 ? 'cannot reach LDAPS or the certificate is not trusted' : ldap_err2str($no)), 'auth');
    return ['ok' => false, 'code' => 'down', 'msg' => 'Active Directory cannot be reached right now (LDAPS), or its certificate is not trusted. Try again, or contact IT.'];
}

/* Limit ng maling AD password bawat user (sign-in, form): para hindi ma-lock sa AD */
function integ_ad_wait(mysqli $conn, int $uid): int
{
    if ($uid <= 0) return 0;
    $ig = integ_user($conn, $uid);
    $left = INTEG_AD_FAIL_WINDOW - (time() - (int) $ig['ad_fail_since']);
    return (int) $ig['ad_fail_count'] >= INTEG_AD_FAIL_MAX && $left > 0 ? (int) ceil($left / 60) : 0;
}
function integ_ad_failed(mysqli $conn, int $uid): void
{
    if ($uid <= 0) return;
    $ig = integ_user($conn, $uid);
    $now = time();
    $since = $now - (int) $ig['ad_fail_since'] < INTEG_AD_FAIL_WINDOW ? (int) $ig['ad_fail_since'] : $now;
    integ_user_set($conn, $uid, ['ad_fail_count' => $since === $now ? 1 : (int) $ig['ad_fail_count'] + 1, 'ad_fail_since' => $since]);
}
/* AD check na may limit (form). Para sa bagong user (walang id): limit bawat AD username sa session */
function integ_ad_check_limited(mysqli $conn, int $uid, string $adUser, string $password): array
{
    $key = 'adfail_' . md5(integ_ad_norm($adUser));
    $s = &$_SESSION;
    $sess = isset($s[$key]) && time() - (int) $s[$key][1] < INTEG_AD_FAIL_WINDOW ? $s[$key] : [0, time()];
    if (($m = integ_ad_wait($conn, $uid)) || ($uid <= 0 && $sess[0] >= INTEG_AD_FAIL_MAX && ($m = (int) ceil((INTEG_AD_FAIL_WINDOW - (time() - $sess[1])) / 60)))) {
        return ['ok' => false, 'code' => 'throttle', 'msg' => "Too many wrong AD passwords for this account. Wait $m minute" . ($m === 1 ? '' : 's') . ' so the AD account is not locked.'];
    }
    $r = integ_ad_check($adUser, $password);
    if ($r['code'] === 'bad' && $password !== '') { integ_ad_failed($conn, $uid); if ($uid <= 0 && session_status() === PHP_SESSION_ACTIVE) $s[$key] = [$sess[0] + 1, $sess[1]]; }
    return $r;
}
/* Test ng settings: LDAPS at certificate. Pekeng login (inaasahang "invalid credentials") */
function integ_ad_test(mysqli $conn, int $by): array
{
    $c = integ_ad_config();
    if (!function_exists('ldap_connect')) $r = [false, 'The PHP LDAP extension is not installed. Run: sudo dnf install php-ldap, then: sudo systemctl reload php-fpm'];
    elseif (!$c) $r = [false, 'ad.php is missing or incomplete in the config folder.'];
    else {
        $l = integ_ad_connect($c, $err);
        if (!$l) $r = [false, $err];
        else {
            $ok = @ldap_bind($l, 'itsm-probe-' . bin2hex(random_bytes(3)) . '@' . $c['domain'], bin2hex(random_bytes(8)));
            $no = $ok ? 0 : ldap_errno($l);
            @ldap_unbind($l);
            $r = $no === 49 || $ok ? [true, 'Connected to Active Directory with LDAPS (' . implode(', ', $c['hosts']) . '). The certificate is trusted.']
               : [false, $no === -1 ? 'Active Directory cannot be reached on port ' . $c['port'] . ', or its certificate is not trusted (check ca_file).' : 'Active Directory error: ' . ldap_err2str($no) . '.'];
        }
    }
    integ_setting_set($conn, 'ad_test_ok', $r[0] ? (string) time() : '0', $by);
    integ_setting_set($conn, 'ad_test_msg', $r[1], $by);
    if (!$r[0] && integ_setting($conn, 'ad_enabled') === '1') integ_setting_set($conn, 'ad_enabled', '0', $by);   // pumalya: patayin (balik sa ITSM password)
    return ['ok' => $r[0], 'message' => $r[1]];
}

/* ==================================================== AD SINGLE SIGN-ON (Kerberos) */
/*
 * Ang Windows account na naka-login sa PC ng user, galing sa Apache (mod_auth_gssapi)
 * sa ITSM/sso/ lang. Hindi galing sa browser header: hindi puwedeng pekein ng user.
 * Kapag walang Kerberos setup: walang laman (walang epekto).
 * OUTPUT: ['sam' => 'jdelacruz', 'upn' => 'jdelacruz@KOPPEL.LOCAL', 'display' => 'KOPPEL\\jdelacruz'] o null
 */
function integ_sso_principal(): ?array
{
    $auth = strtolower((string) ($_SERVER['AUTH_TYPE'] ?? $_SERVER['REDIRECT_AUTH_TYPE'] ?? ''));
    $p = (string) ($_SERVER['REMOTE_USER'] ?? $_SERVER['REDIRECT_REMOTE_USER'] ?? '');
    if ($p === '' || !in_array($auth, ['gssapi', 'negotiate', 'kerberos'], true)) return null;
    if (!preg_match('/^[A-Za-z0-9._$-]+(@[A-Za-z0-9.-]+)?$|^[A-Za-z0-9.-]+\\\\[A-Za-z0-9._$-]+$/', $p)) return null;
    if (strpos($p, '\\') !== false) { [$dom, $sam] = explode('\\', $p, 2); $upn = $sam . '@' . strtoupper($dom); }
    elseif (strpos($p, '@') !== false) { [$sam, $realm] = explode('@', $p, 2); $upn = $sam . '@' . strtoupper($realm); $dom = explode('.', $realm)[0]; }
    else { $sam = $p; $upn = $p; $dom = ''; }
    return ['sam' => strtolower($sam), 'upn' => strtolower($upn), 'display' => ($dom !== '' ? strtoupper($dom) . '\\' : '') . $sam];
}
/*
 * Host ng Kerberos (SPN HTTP/itsm.koppel.local). Sa ibang host (hal. IP address) laging
 * pumapalya ang Kerberos at nagpapakita ang browser ng sariling "Sign in" prompt, kaya
 * DITO LANG ginagawa ang Windows account detection sa login page.
 */
const INTEG_SSO_HOST = 'itsm.koppel.local';
function integ_sso_host_ok(): bool
{
    $h = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $h = preg_replace('/:\d+$/', '', $h);
    return $h === INTEG_SSO_HOST;
}
function integ_sso_state(mysqli $conn): array
{
    $ok = (int) integ_setting($conn, 'sso_test_ok', '0');
    return ['tested' => $ok > 0, 'tested_at' => $ok, 'test_msg' => integ_setting($conn, 'sso_test_msg'), 'enabled' => integ_setting($conn, 'sso_enabled') === '1'];
}
/* ITSM user na naka-link sa Windows account na ito (AD naka-ON, aktibo). null kapag wala o higit sa isa */
function integ_sso_user(mysqli $conn, array $pr): ?array
{
    integ_schema($conn);
    $st = $conn->prepare("SELECT t.user_id FROM user_integration_tb i JOIN user_tb t ON t.user_id = i.user_id
                          WHERE i.ad_on = 1 AND t.is_active = 1 AND (LOWER(i.ad_user) = ? OR LOWER(i.ad_user) = ?) LIMIT 2");
    $st->bind_param('ss', $pr['sam'], $pr['upn']);
    $st->execute();
    $rows = $st->get_result()->fetch_all();
    $st->close();
    return count($rows) === 1 ? ['user_id' => (int) $rows[0][0]] : null;
}

/* ======================================================================= DBMS */

/* dbms.php (optional): host, port. Default: localhost:3306 (parehong MariaDB server) */
function integ_dbms_config(): array
{
    $f = itsm_config_file('dbms.php');
    $c = $f ? (include $f) : [];
    $c = is_array($c) ? $c : [];
    return ['host' => (string) ($c['host'] ?? 'localhost'), 'port' => (int) ($c['port'] ?? 3306), 'file' => $f !== null];
}
function integ_dbms_state(mysqli $conn): array
{
    $c  = integ_dbms_config();
    $ok = (int) integ_setting($conn, 'dbms_test_ok', '0');
    return ['host' => $c['host'] . ':' . $c['port'], 'file' => $c['file'], 'tested' => $ok > 0, 'tested_at' => $ok, 'test_msg' => integ_setting($conn, 'dbms_test_msg')];
}
/* Ligtas na DB username (galing sa DBA): titik, numero, _ . - @ ; hanggang 80 */
function integ_dbms_valid_name(string $v): bool { return (bool) preg_match('/^[A-Za-z0-9_.@-]{1,80}$/', $v); }

/* Subukang mag-login sa DBMS. OUTPUT: ok | bad | locked | down */
function integ_dbms_try(string $user, string $pw): string
{
    if ($user === '' || $pw === '') return 'bad';
    $c = integ_dbms_config();
    mysqli_report(MYSQLI_REPORT_OFF);
    $m = mysqli_init();
    $m->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
    if (@$m->real_connect($c['host'], $user, $pw, null, $c['port'])) { $m->close(); return 'ok'; }
    $no = mysqli_connect_errno();
    if ($no === 1045 || $no === 1044 || $no === 1698) return 'bad';          // access denied
    if ($no === 3118 || $no === 4151) return 'locked';                       // account locked
    return 'down';                                                           // hindi maabot ang server
}
/*
 * Palitan ang SARILING MySQL password ng user: naka-login bilang siya (lumang password),
 * saka "SET PASSWORD" (kayang gawin ng kahit sinong MySQL account para sa sarili; walang
 * kailangang admin privilege). Hindi sine-save ang password.
 * OUTPUT: ok | bad (mali ang lumang password) | locked | down | failed
 */
function integ_dbms_change_own(string $user, string $oldPw, string $newPw, ?string &$err = null): string
{
    if ($user === '' || $oldPw === '' || $newPw === '') return 'bad';
    $c = integ_dbms_config();
    mysqli_report(MYSQLI_REPORT_OFF);
    $m = mysqli_init();
    $m->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
    if (!@$m->real_connect($c['host'], $user, $oldPw, null, $c['port'])) {
        $no = mysqli_connect_errno();
        if ($no === 1045 || $no === 1044 || $no === 1698) return 'bad';
        if ($no === 3118 || $no === 4151) return 'locked';
        return 'down';
    }
    $m->set_charset('utf8mb4');
    $ok = @$m->query("SET PASSWORD = PASSWORD('" . $m->real_escape_string($newPw) . "')");
    if (!$ok) { $err = $m->errno . ' ' . $m->error; $m->close(); return 'failed'; }
    $m->close();
    return integ_dbms_try($user, $newPw) === 'ok' ? 'ok' : 'failed';        // siguraduhing gumagana na ang bago
}
/* Test: sumasagot ba ang MySQL server (pekeng login; inaasahang "bad") */
function integ_dbms_test(mysqli $conn, int $by): array
{
    $c = integ_dbms_config();
    $probe = integ_dbms_try('itsm_probe_' . bin2hex(random_bytes(3)), 'x');
    $r = $probe === 'down' ? [false, 'The database server ' . $c['host'] . ' cannot be reached.'] : [true, 'The database server ' . $c['host'] . ' answers. Database accounts can be checked.'];
    integ_setting_set($conn, 'dbms_test_ok', $r[0] ? (string) time() : '0', $by);
    integ_setting_set($conn, 'dbms_test_msg', $r[1], $by);
    return ['ok' => $r[0], 'message' => $r[1]];
}

/* ===================================================== USERS: ADD / EDIT (Save) */

/*
 * Suriin ang Database credentials at Active Directory ng form (admin lang).
 * $u     : bagong laman ng user (emp_id, email, user_type, is_active)
 * $itsmPw: ITSM password na na-type (bagong user lang), '' kung wala
 * OUTPUT : [errors(field => msg), data para sa integ_form_store]
 */
function integ_form_validate(mysqli $conn, int $id, bool $isNew, array $u, string $itsmPw, array $p): array
{
    $e = []; $b = static fn($k) => !empty($p[$k]) && $p[$k] !== '0' ? 1 : 0;
    $old = $id > 0 ? integ_user($conn, $id) : integ_user($conn, 0);
    $now = time();
    $d = ['dbms_on' => $b('dbms_on'), 'dbms_user' => trim((string) ($p['dbms_user'] ?? '')),
          'ad_on' => $b('ad_on'), 'ad_user' => integ_ad_norm((string) ($p['ad_user'] ?? ''))];

    // ---------- DATABASE (MySQL username + password mula sa DBA; ito ang password sa sign-in) ----------
    if ($d['dbms_on']) {
        $name = $d['dbms_user'];
        $pw   = (string) ($p['dbms_password'] ?? '');
        $changed = !(int) $old['dbms_on'] || $old['dbms_user'] !== $name;
        if (!integ_dbms_valid_name($name)) $e['dbms_user'] = 'Enter the MySQL username from the DBA (letters, numbers, _ . - @).';
        elseif ($pw === '' && $changed) $e['dbms_password'] = 'Enter the MySQL password from the DBA.';
        elseif ($pw !== '') {
            $r = integ_dbms_try($name, $pw);
            if ($r === 'bad') $e['dbms_password'] = 'MySQL did not accept this username and password. There is no such MySQL account, or the password is wrong.';
            elseif ($r === 'locked') $e['dbms_password'] = 'This MySQL account is locked. Ask the DBA to unlock it.';
            elseif ($r === 'down') $e['dbms_password'] = 'The MySQL server cannot be reached right now. Try again.';
            else { $d['dbms_status'] = 'ok'; $d['dbms_checked_at'] = $now; }
        }
        if (!isset($e['dbms_user'])) {                                           // isang ITSM user lang bawat MySQL account
            $q = $conn->prepare('SELECT user_id FROM user_integration_tb WHERE dbms_on = 1 AND dbms_user = ? AND user_id <> ?');
            $q->bind_param('si', $name, $id); $q->execute();
            if ($q->get_result()->fetch_row()) $e['dbms_user'] = 'Another user already uses this MySQL account.';
            $q->close();
        }
    }

    // ---------- ACTIVE DIRECTORY (AD username + password; sinusubok sa AD) ----------
    if ($d['ad_on']) {
        $pw = (string) ($p['ad_password'] ?? '');
        $changed = !(int) $old['ad_on'] || $old['ad_user'] !== $d['ad_user'];
        if (!integ_ad_valid_user($d['ad_user'])) $e['ad_user'] = 'Enter the AD username, for example jdelacruz.';
        elseif ($pw === '' && $changed) $e['ad_password'] = 'Enter the AD password to check the account.';
        elseif ($pw !== '') {
            $r = integ_ad_check_limited($conn, $id, $d['ad_user'], $pw);
            if (!$r['ok']) $e[$r['code'] === 'setup' ? 'ad_on' : 'ad_password'] = $r['msg'];
            else { $d['ad_status'] = 'ok'; $d['ad_checked_at'] = $now; }
        }
        if (!isset($e['ad_user'])) {                                              // isang ITSM user lang bawat AD account
            $q = $conn->prepare('SELECT user_id FROM user_integration_tb WHERE ad_on = 1 AND ad_user = ? AND user_id <> ?');
            $q->bind_param('si', $d['ad_user'], $id); $q->execute();
            if ($q->get_result()->fetch_row()) $e['ad_user'] = 'Another user already uses this AD account.';
            $q->close();
        }
    }

    // ---------- PANG-EMERGENCY: laging may admin na walang AD at walang DBMS ----------
    if (($d['ad_on'] || $d['dbms_on']) && ($u['user_type'] ?? '') === 'admin' && (int) ($u['is_active'] ?? 1) === 1) {
        $r = $conn->query("SELECT COUNT(*) FROM user_tb t LEFT JOIN user_integration_tb i ON i.user_id = t.user_id
                           WHERE t.is_active = 1 AND t.user_type = 'admin' AND t.user_id <> " . (int) $id . " AND COALESCE(i.ad_on, 0) = 0 AND COALESCE(i.dbms_on, 0) = 0");
        if ($r && (int) $r->fetch_row()[0] === 0) $e[$d['ad_on'] ? 'ad_on' : 'dbms_on'] = 'Keep at least one active admin without Active Directory and database checks, so someone can still sign in if they are down.';
    }
    return [$e, $d];
}
function integ_form_store(mysqli $conn, int $id, array $d, int $by): void
{
    $old = integ_user($conn, $id);
    $f = ['dbms_on' => $d['dbms_on'], 'dbms_user' => $d['dbms_on'] ? $d['dbms_user'] : $old['dbms_user'],
          'ad_on' => $d['ad_on'], 'ad_user' => $d['ad_on'] ? $d['ad_user'] : $old['ad_user']];
    $f['dbms_status'] = !$d['dbms_on'] ? 'off' : ($d['dbms_status'] ?? ($old['dbms_status'] !== 'off' ? $old['dbms_status'] : 'unchecked'));
    $f['ad_status']   = !$d['ad_on'] ? 'off' : ($d['ad_status'] ?? ($old['ad_status'] !== 'off' ? $old['ad_status'] : 'unchecked'));
    if (isset($d['dbms_checked_at'])) $f['dbms_checked_at'] = $d['dbms_checked_at'];
    if (isset($d['ad_checked_at']))   $f['ad_checked_at'] = $d['ad_checked_at'];
    integ_user_set($conn, $id, $f, $by);
}

/* ================================================================= SIGN-IN */

/*
 * Password check sa sign-in (isa lang):
 *   1) may Database account  -> MySQL login (username mula sa DBA + na-type na password)
 *   2) naka-AD                  -> ITSM password, o AD password (LDAPS)
 *   3) iba                      -> ITSM password
 * OUTPUT: ['ok' => bool, 'via' => 'db'|'ad'|'itsm', 'msg' => text kapag hindi ok, 'code' => ...]
 */
function integ_login_password(mysqli $conn, array $acct, string $pw): array
{
    $uid = (int) $acct['user_id'];
    $ig  = integ_user($conn, $uid);
    $now = time();
    if ((int) $ig['dbms_on'] === 1) {
        if ($pw === '') return ['ok' => false, 'via' => 'db', 'code' => 'bad', 'msg' => ''];
        $r = integ_dbms_try((string) $ig['dbms_user'], $pw);
        integ_user_set($conn, $uid, ['dbms_status' => $r, 'dbms_checked_at' => $now]);
        if ($r === 'ok') return ['ok' => true, 'via' => 'db', 'code' => 'ok', 'msg' => ''];
        if ($r === 'down') integ_log('dbms_check_failed', "MySQL could not be reached to check the password of user #$uid.", 'auth');
        return ['ok' => false, 'via' => 'db', 'code' => $r, 'msg' => ['bad' => '', 'locked' => 'Your database account is locked. Contact the database admin.',
                'down' => 'The database cannot be reached right now. Try again, or contact IT.'][$r] ?? ''];
    }
    if (!integ_ad_governs($conn, $uid)) return ['ok' => password_verify($pw, (string) $acct['password']), 'via' => 'itsm', 'msg' => '', 'code' => ''];
    // Naka-AD: puwede ang ITSM password O ang AD password. ITSM muna (lokal lang; hindi binibilang sa AD).
    if ($pw !== '' && password_verify($pw, (string) $acct['password'])) return ['ok' => true, 'via' => 'itsm', 'msg' => '', 'code' => 'ok'];
    if ($m = integ_ad_wait($conn, $uid)) return ['ok' => false, 'via' => 'ad', 'code' => 'throttle', 'msg' => "Too many wrong passwords. Wait $m minute" . ($m === 1 ? '' : 's') . ', so your Active Directory account is not locked.'];
    $r = integ_ad_check((string) $ig['ad_user'], $pw);
    if ($r['ok']) {
        if ((int) $ig['ad_fail_count'] || $ig['ad_status'] !== 'ok') integ_user_set($conn, $uid, ['ad_fail_count' => 0, 'ad_fail_since' => 0, 'ad_status' => 'ok', 'ad_checked_at' => $now]);
        return ['ok' => true, 'via' => 'ad', 'msg' => '', 'code' => 'ok'];
    }
    if ($r['code'] === 'bad') { integ_ad_failed($conn, $uid); $r['msg'] = 'That password is not correct. Use your AD (Windows) password or your ITSM password.'; }
    elseif ($r['code'] === 'setup') $r['msg'] = 'Active Directory sign-in is not available right now. Contact IT.';
    return ['ok' => false, 'via' => 'ad', 'msg' => $r['msg'], 'code' => $r['code']];
}

function integ_log(string $action, string $msg, string $module): void
{
    if (function_exists('log_system')) log_system('error', $action, $msg, [], $module, true);
}
