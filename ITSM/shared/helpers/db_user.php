<?php
/*
 * ============================================================================
 *  DB USER - sariling MySQL account ng user ang gumagawa ng mga query niya
 * ============================================================================
 *  ANO ITO : Kapag may Database (MySQL) account ang user (Users > Edit >
 *            Database account), ang LAHAT ng query niya ay tumatakbo bilang
 *            siya sa MySQL, kaya siya ang lumalabas sa MySQL logs.
 *              - Sa sign-in: tama ang MySQL password + may access sa ITSM DB
 *                -> naka-encrypt ang password sa session; ang susi ay nasa
 *                   cookie ng browser (hindi magagamit ang isa kung wala ang isa)
 *              - Bawat request: connect bilang siya (includes/db.php)
 *              - Hindi maka-connect (napalitan ang password sa labas, naka-lock)
 *                -> sign out; HINDI babalik sa app account (para tapat ang logs)
 *              - Walang MySQL account -> app account ng ITSM (config db.php)
 *              - "View as": ang tunay na admin ang MySQL user
 *            Structure (CREATE / ALTER / triggers): app account pa rin
 *            (tingnan ang shared/helpers/db_tag.php).
 *
 *            NAKA-ON LANG kapag tapos na ang scripts/db_accounts_setup.sh setup
 *            (may db_admin.php sa config folder = hindi na root ang web).
 *            Bago iyon: gaya ng dati (app/root account para sa lahat, may tatak).
 *
 *  GAMIT   : includes/db.php, user/includes/db.php:
 *              $conn = itsm_db_connect($conn, $host, $user, $pass, $db);
 *            login.php (sign-in):   itsm_dbu_access($u, $pw)  -> kulang na privilege
 *                                   itsm_dbu_store($uid, $u, $pw)
 *            Palit ng MySQL password: itsm_dbu_store() ulit (bagong password)
 *
 *  DATA    : $_SESSION['dbu'] = ['uid', 'u', 'c'] (c = AES-256-GCM),
 *            $_SESSION['dbu_none'] = 1 (walang MySQL account; hindi na tinitingnan)
 *            cookie <session name>_DK = susi (HttpOnly)
 *            user_integration_tb (dbms_on), config dbms.php (host/port)
 *  OUTPUT  : ItsmDb (shared/helpers/db_tag.php)
 * ============================================================================
 */
require_once __DIR__ . '/db_tag.php';

/* Mga privilege na kailangan ng user sa ITSM database */
const ITSM_DBU_PRIVS = ['SELECT', 'INSERT', 'UPDATE', 'DELETE'];

if (!function_exists('itsm_db_connect')) {

    /* Naka-on ba? (may db_admin.php = tapos na ang db_accounts_setup.sh; hindi ito mabasa ng web, nakikita lang) */
    function itsm_dbu_enabled(): bool
    {
        static $on = null;
        if ($on === null) $on = function_exists('itsm_config_dir') && file_exists(itsm_config_dir() . '/db_admin.php');
        return $on;
    }

    /* Saan nakatago ang MySQL login ng TUNAY na tao ("View as": ang admin) */
    function &itsm_dbu_src(): array
    {
        if (!empty($_SESSION['imp']) && is_array($_SESSION['imp']['orig'] ?? null)) return $_SESSION['imp']['orig'];
        return $_SESSION;
    }

    function itsm_dbu_cookie(): string
    {
        return preg_replace('/[^A-Za-z0-9_]/', '', session_name()) . '_DK';
    }

    /* Host / port ng MySQL accounts (config dbms.php; default: localhost:3306) */
    function itsm_dbu_server(): array
    {
        if (function_exists('integ_dbms_config')) { $c = integ_dbms_config(); return [$c['host'], (int) $c['port']]; }
        $f = function_exists('itsm_config_file') ? itsm_config_file('dbms.php') : null;
        $c = $f ? (include $f) : [];
        $c = is_array($c) ? $c : [];
        return [(string) ($c['host'] ?? 'localhost'), (int) ($c['port'] ?? 3306)];
    }

    /* Connect bilang ang user. OUTPUT: [ItsmDb|null, 'ok'|'bad'|'locked'|'down'] */
    function itsm_dbu_open(string $u, string $pw, string $db)
    {
        [$host, $port] = itsm_dbu_server();
        $mode = (new mysqli_driver())->report_mode;
        mysqli_report(MYSQLI_REPORT_OFF);
        $c = new ItsmDb();                                    // walang argumento = init lang (parang mysqli_init)
        $c->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
        $ok = @$c->real_connect($host, $u, $pw, $db, $port);
        $no = mysqli_connect_errno();
        mysqli_report($mode);
        if ($ok) return [$c, 'ok'];
        return [null, in_array($no, [1045, 1044, 1698, 1049], true) ? 'bad' : (in_array($no, [3118, 4151], true) ? 'locked' : 'down')];
    }

    /*
     * May sapat bang access ang MySQL account na ito sa ITSM database?
     * OUTPUT: [] = ok, o listahan ng kulang (hal. ['DELETE']), o ['CONNECT'] kapag hindi maka-connect sa DB
     */
    function itsm_dbu_access(string $u, string $pw, string $db): array
    {
        [$host, $port] = itsm_dbu_server();
        $mode = (new mysqli_driver())->report_mode;
        mysqli_report(MYSQLI_REPORT_OFF);
        $m = mysqli_init();
        $m->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
        $ok = @$m->real_connect($host, $u, $pw, $db, $port);
        mysqli_report($mode);
        if (!$ok) return ['CONNECT'];
        $have = [];
        $r = $m->query('SHOW GRANTS FOR CURRENT_USER()');
        while ($r && ($g = $r->fetch_row())) {
            // GRANT SELECT, INSERT ON `inventory\_db`.* TO ...   |   GRANT ALL PRIVILEGES ON *.* TO ...
            if (!preg_match('/^GRANT (.+?) ON (\S+) TO /i', (string) $g[0], $x)) continue;
            $on = $x[2];
            if ($on !== '*.*') {
                if (!preg_match('/^`?((?:[^`]|``)+)`?\.\*$/', $on, $d)) continue;            // table-level: hindi sapat
                if (!itsm_dbu_like(str_replace('``', '`', $d[1]), $db)) continue;
            }
            foreach (array_map('trim', explode(',', strtoupper($x[1]))) as $p) $have[$p === 'ALL PRIVILEGES' || $p === 'ALL' ? 'ALL' : $p] = true;
        }
        $m->close();
        if (isset($have['ALL'])) return [];
        return array_values(array_filter(ITSM_DBU_PRIVS, static fn($p) => !isset($have[$p])));
    }

    /* Pattern ng database sa GRANT (LIKE: _ = isang titik, % = kahit ano, \_ \% = mismong titik) */
    function itsm_dbu_like(string $pat, string $db): bool
    {
        $re = '';
        for ($i = 0, $n = strlen($pat); $i < $n; $i++) {
            $ch = $pat[$i];
            if ($ch === '\\' && $i + 1 < $n) { $re .= preg_quote($pat[++$i], '/'); continue; }
            $re .= $ch === '_' ? '.' : ($ch === '%' ? '.*' : preg_quote($ch, '/'));
        }
        return preg_match('/^' . $re . '$/i', $db) === 1;
    }

    /* Susi mula sa cookie (32 bytes) o false */
    function itsm_dbu_key()
    {
        $v = $_COOKIE[itsm_dbu_cookie()] ?? null;
        if (!is_string($v) || !preg_match('/^[A-Za-z0-9_-]{43}$/', $v)) return false;
        $k = base64_decode(strtr($v, '-_', '+/') . '=', true);
        return is_string($k) && strlen($k) === 32 ? $k : false;
    }

    /* I-save (naka-encrypt) ang MySQL login ng naka-sign-in. Tawagin habang bukas ang session. */
    function itsm_dbu_store(int $uid, string $u, string $pw): void
    {
        $name = itsm_dbu_cookie();
        $key = itsm_dbu_key();
        if ($key === false) {
            $key = random_bytes(32);
            $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
            setcookie($name, rtrim(strtr(base64_encode($key), '+/', '-_'), '='), ['expires' => 0, 'path' => '/', 'httponly' => true, 'secure' => $secure, 'samesite' => 'Lax']);
            $_COOKIE[$name] = rtrim(strtr(base64_encode($key), '+/', '-_'), '=');
        }
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($pw, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $uid . '|' . $u);
        $src = &itsm_dbu_src();
        $src['dbu'] = ['uid' => $uid, 'u' => $u, 'c' => base64_encode($iv . $tag . $ct)];
        unset($src['dbu_none']);
    }

    /* MySQL login ng tunay na tao. OUTPUT: null = wala; false = meron pero hindi mabuksan; [u, pw] */
    function itsm_dbu_creds()
    {
        $src = itsm_dbu_src();
        $d = $src['dbu'] ?? null;
        if (!is_array($d) || empty($d['u'])) return null;
        $key = itsm_dbu_key();
        $raw = base64_decode((string) ($d['c'] ?? ''), true);
        if ($key === false || !is_string($raw) || strlen($raw) < 29) return false;
        $pw = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), (int) $d['uid'] . '|' . $d['u']);
        return is_string($pw) ? [(string) $d['u'], $pw] : false;
    }

    /* Tapos na ang database sign-in: alisin ang session, saka sa login (o 401 sa AJAX). Hindi bumabalik. */
    function itsm_dbu_kick(string $why): void
    {
        $GLOBALS['itsm_dbu_kicking'] = true;                 // ang logger (sariling connection) ay app account na
        if (function_exists('log_system')) log_system('warning', 'dbu_signout', 'Signed out: the database (MySQL) account could not be used (' . $why . ').', [], 'auth');
        $name = itsm_dbu_cookie();
        if (session_status() !== PHP_SESSION_ACTIVE && session_id() !== '') @session_start();
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
        setcookie($name, '', ['expires' => 1, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
        $msg = $why === 'down' ? 'The database cannot be reached right now. Sign in again in a moment.'
                               : 'Your database sign-in ended (the MySQL password was changed, or the account is locked). Sign in again.';
        $ajax = isset($_GET['ajax']) || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
              || stripos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'json') !== false || !empty($_SERVER['HTTP_X_ITSM_NAV']);
        if ($ajax || !function_exists('itsm_to_login')) {
            while (ob_get_level() > 0) ob_end_clean();
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode(['success' => false, 'message' => $msg, 'login' => true]);
            exit;
        }
        itsm_to_login($why === 'down' ? 'dbu_down' : 'dbu');
    }

    /*
     * Ang connection ng request na ito.
     *   $conn ... $db  = galing sa config db.php (app account ng ITSM)
     * OUTPUT: ItsmDb bilang ang user (may MySQL account), o ItsmDb bilang app account
     */
    function itsm_db_connect($conn, $host = null, $user = null, $pass = null, $db = null)
    {
        if (!($conn instanceof mysqli) || $conn instanceof ItsmDb || $conn->connect_errno || $host === null || $user === null) return $conn;
        $charset = $conn->character_set_name();

        if (!empty($GLOBALS['itsm_dbu_kicking']) || !itsm_dbu_enabled()) return itsm_db_tagged($conn, $host, $user, $pass, $db);
        // Naka-login ba (at sino ang tunay na tao)? (nababasa pa ang $_SESSION kahit naisara na)
        $src = isset($_SESSION) && is_array($_SESSION) ? itsm_dbu_src() : [];
        $uid = (int) ($src['user_id'] ?? 0);
        if (PHP_SAPI !== 'cli' && $uid > 0 && empty($src['dbu']) && empty($src['dbu_none'])) {
            // Lumang session (bago ito): tingnan minsan kung may MySQL account siya
            $on = 0;
            $r = @$conn->query('SELECT dbms_on FROM user_integration_tb WHERE user_id = ' . $uid);
            if ($r && ($row = $r->fetch_row())) $on = (int) $row[0];
            if ($on === 1) itsm_dbu_kick('no_login');
            $s = &itsm_dbu_src();
            $s['dbu_none'] = 1;
        }
        if (PHP_SAPI !== 'cli' && $uid > 0 && !empty($src['dbu'])) {
            $cr = itsm_dbu_creds();
            if ($cr === false) itsm_dbu_kick('key');
            [$c, $why] = itsm_dbu_open($cr[0], $cr[1], (string) $db);
            if (!$c) itsm_dbu_kick($why);
            if ($charset && $c->character_set_name() !== $charset) $c->set_charset($charset);
            $sys = itsm_db_tagged($conn, $host, $user, $pass, $db);               // app account: structure lang
            $c->itsm_set_sys($sys);
            return $c;
        }
        return itsm_db_tagged($conn, $host, $user, $pass, $db);
    }
}
