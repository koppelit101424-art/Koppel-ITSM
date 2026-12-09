<?php
/*
 * ============================================================================
 *  LOGIN (iisa para sa lahat: admin, agent, manager, user)
 * ============================================================================
 *  ANO ITO : Nag-iisang login page:
 *              1. Employee ID o email + password (karaniwan), o "Email me a code"
 *              2. Kapag higit sa isang account lang ang tumama: "Choose your
 *                 account" (gaya ng Facebook). Diretso na kapag tama ang
 *                 password para sa napili; kung hindi, "Choose a way to sign in".
 *              3. Code sa email: 6-digit na code
 *              4. Kapag naka-ON ang "Ask for a new password at first sign-in"
 *                 (Add user): "Set a new password" muna bago pumasok. May MySQL:
 *                 MySQL password ang napapalitan (kailangan ang kasalukuyan).
 *            Ang backend ang pumipili ng portal ayon sa user_type (itsm_portal_of).
 *            Lahat ng hakbang ay POST sa iisang /login (laging sa live na
 *            production ang router), may hidden na "step" at token.
 *  GAMIT   : /login      ?msg=timeout | signed_out | reset
 *  DATA    : POST step (id | idcode | choose | method | password | code | newpw), t (token),
 *                 username, uid, method, password, code, go
 *            shared/auth/login_flow.php (user_tb, login_challenge_tb)
 *  OUTPUT  : Form ng hakbang, o redirect sa page na pinanggalingan / home ng portal.
 * ============================================================================
 */
require_once __DIR__ . '/shared/helpers/logger.php';
require_once __DIR__ . '/shared/deploy/slot.php';
require_once __DIR__ . '/shared/helpers/portal.php';
require_once __DIR__ . '/shared/auth/layout.php';
require_once __DIR__ . '/shared/auth/login_flow.php';
require_once __DIR__ . '/shared/helpers/integrations.php';   // v3.00: Active Directory + database access

itsm_slot_boot();          // X-ITSM-Slot header (walang session pa rito)

/* AJAX (auth.js): JSON ang sagot -> { go: url } o { html: laman ng box }. Walang "Confirm Form Resubmission". */
define('LOGIN_AJAX', $_SERVER['REQUEST_METHOD'] === 'POST' && ($_SERVER['HTTP_X_ITSM_AJAX'] ?? '') === '1');
function login_json(array $out): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($out, JSON_UNESCAPED_SLASHES);
    exit;
}

/* Naka-login na: diretso sa portal */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    foreach (['admin', 'user'] as $p) {
        if (itsm_signed_in($p)) {
            header('Cache-Control: no-store');
            header('Location: ' . itsm_after_login($p));
            exit;
        }
    }
}

/* Tama ang password / code pero kailangan munang magpalit ng password (hindi pa gagawa ng session) */
final class LoginNeedsNewPw extends Exception
{
    public array $acct; public string $ident;
    public function __construct(array $acct, string $ident) { parent::__construct('new password'); $this->acct = $acct; $this->ident = $ident; }
}
/* Kailangan bang magpalit muna? (AD ang may-ari ng password -> hindi; sa AD papalitan) */
function login_must_change(mysqli $conn, int $uid): bool
{
    if (!lf_pw_required($conn, $uid)) return false;
    return (int) integ_user($conn, $uid)['dbms_on'] === 1 || !integ_ad_governs($conn, $uid);
}

/* Tapos na: gumawa ng session sa tamang portal (pareho ng dati) */
function login_finish(array $acct, string $ident, string $method): void
{
    global $conn;
    if ($method !== 'newpw' && $conn instanceof mysqli && login_must_change($conn, (int) $acct['user_id'])) throw new LoginNeedsNewPw($acct, $ident);
    $portal = itsm_portal_of($acct['user_type']);
    define('ITSM_PORTAL', $portal);
    itsm_session_start($portal);
    session_regenerate_id(true);
    $_SESSION = [
        'user_id'       => $acct['user_id'],
        'fullname'      => $acct['fullname'],
        'user_type'     => $acct['user_type'],
        'department'    => $acct['department'],
        'LAST_ACTIVITY' => time(),
        'welcome'       => 1,              // Welcome pop-up sa unang page (shared/user_menu.php)
    ];
    // MySQL account: siya mismo ang connection sa mga susunod na request (naka-encrypt; shared/helpers/db_user.php)
    $ig = integ_user($conn, (int) $acct['user_id']);
    if ((int) $ig['dbms_on'] !== 1) $_SESSION['dbu_none'] = 1;
    elseif (itsm_dbu_enabled() && isset($GLOBALS['LOGIN_DBU_PW'])) itsm_dbu_store((int) $acct['user_id'], (string) $ig['dbms_user'], (string) $GLOBALS['LOGIN_DBU_PW']);
    // MySQL account pero walang password dito (hindi dapat mangyari): sa unang page ay sign out (db_user.php)
    unset($GLOBALS['LOGIN_DBU_PW']);
    log_activity('login', 'auth', 'logged in to the ' . ucfirst($portal) . ' portal' . ($method === 'code' ? ' with an email code' : ($method === 'ad' ? ' with Active Directory' : ($method === 'db' ? ' with their database (MySQL) password' : ($method === 'newpw' ? ' after setting a new password' : '')))),
        ['username' => $ident, 'method' => $method], 'success');
    itsm_slot_boot();
    if (LOGIN_AJAX) login_json(['go' => itsm_after_login($portal)]);
    header('Cache-Control: no-store');
    header('Location: ' . itsm_after_login($portal), true, 303);
    exit;
}
/*
 * v3.00: kailangan ba ng mismong password (may Database account, o AD)? Kung oo:
 * walang email code at walang auto-login mula sa "Choose your account".
 */
function login_needs_password(mysqli $conn, int $uid): bool
{
    return (int) integ_user($conn, $uid)['dbms_on'] === 1 || integ_ad_governs($conn, $uid);
}
/* v3.00: isang password check: MySQL (Database account) / AD / ITSM. OUTPUT: ok, via (db|ad|itsm), msg */
function login_check(mysqli $conn, array $acct, string $pw): array
{
    $r = integ_login_password($conn, $acct, $pw);
    if ($r['ok'] && $r['via'] === 'db' && itsm_dbu_enabled()) {
        // Ang MySQL account mismo ang gagamitin sa lahat ng query niya (shared/helpers/db_user.php):
        // kailangang may SELECT / INSERT / UPDATE / DELETE siya sa ITSM database
        $u = (string) integ_user($conn, (int) $acct['user_id'])['dbms_user'];
        $dbName = (string) (($x = $conn->query('SELECT DATABASE()')) ? $x->fetch_row()[0] : '');
        $miss = itsm_dbu_access($u, $pw, $dbName);
        if ($miss) {
            if (function_exists('log_system')) log_system('warning', 'dbu_no_access', "MySQL account $u has no access to $dbName (" . implode(', ', $miss) . '); sign-in stopped.', ['user_id' => (int) $acct['user_id']], 'auth');
            return ['ok' => false, 'via' => 'db', 'code' => 'access',
                    'msg' => 'Your database account (' . $u . ') cannot work in ITSM yet: '
                           . ($miss === ['CONNECT'] ? 'it has no access to the ITSM database' : 'it needs ' . implode(', ', $miss) . ' on the ITSM database')
                           . '. Ask the database admin to grant it, then sign in again.'];
        }
        $GLOBALS['LOGIN_DBU_PW'] = $pw;                                  // para sa login_finish (hindi sine-save nang buo)
    }
    return $r;
}
function login_need_msg(mysqli $conn, int $uid): string
{
    if ((int) integ_user($conn, $uid)['dbms_on'] === 1) return 'Enter the password of your database account.';
    return integ_ad_governs($conn, $uid) ? 'This account signs in with Active Directory. Enter your AD password.' : 'Enter your password.';
}

/* Hindi sine-save ang password o code; kilalang account = may pangalan sa log */
function login_fail_log(string $ident, ?array $acct, string $why): void
{
    log_activity('login_failed', 'auth', 'failed to log in' . ($acct ? '' : ' as "' . $ident . '"') . ': ' . $why,
        ['username' => $ident], 'warning', $acct ? ['id' => $acct['user_id'], 'name' => $acct['fullname']] : ['id' => null, 'name' => null]);
}

/* ---------- ALING HAKBANG ---------- */
$view = 'id';              // id | choose | method | password | code
$error = ''; $info = '';
$username = ''; $t = ''; $ch = null; $acct = null; $accts = []; $okBefore = [];
$str = static fn(string $k): string => is_string($_POST[$k] ?? null) ? (string) $_POST[$k] : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  include __DIR__ . '/includes/db.php';
  login_schema($conn);
  try {
    $step = $str('go') !== '' ? $str('go') : $str('step');
    $t = $str('t');

    if ($step === 'id' || $step === 'idcode') {
        $username = trim($str('username'));
        $password = $str('password');
        $wantCode = $step === 'idcode';
        if ($username === '') $error = 'Enter your Employee ID or email.';
        elseif (!$wantCode && $password === '') $error = 'Enter your password.';
        else {
            $rows = lf_match($conn, $username);
            if (!$rows) {
                $off = lf_has_disabled($conn, $username);
                $error = $off ? 'This account is disabled. Contact IT to turn it back on.' : 'No account uses that Employee ID or email. Check it and try again.';
                login_fail_log($username, null, $off ? 'This account has been disabled.' : 'User not found.');
            } elseif (count($rows) > LF_MAX_LIST) {
                $error = strpos($username, '@') !== false ? 'Many accounts use this email. Contact IT.' : 'Many accounts use this Employee ID. Sign in with your email instead.';
                login_fail_log($username, null, 'Shared ID or email.');
            } else {
                // Aling account ang tumugma ang password (hindi sine-save ang password)
                // (AD / may database check: hindi kasama; kailangang piliin muna ang account, para isang bind lang sa AD)
                $ok = $wantCode ? [] : array_column(array_filter($rows, static fn($r) => !login_needs_password($conn, (int) $r['user_id']) && password_verify($password, (string) $r['password'])), 'user_id');
                if (count($rows) === 1) {
                    $u = $rows[0];
                    $need = login_needs_password($conn, (int) $u['user_id']);
                    if ($wantCode && $need) $error = login_need_msg($conn, (int) $u['user_id']);
                    elseif ($wantCode) {
                        $t = lf_new($conn, $username, [(int) $u['user_id']], [], 'code');
                        $ch = lf_get($conn, $t); $acct = lf_user($conn, (int) $u['user_id']);
                        $step = 'sendcode';
                    } else {
                        $full = lf_user($conn, (int) $u['user_id']);
                        $r = login_check($conn, $full, $password);              // MySQL / AD / ITSM password
                        if ($r['ok']) login_finish($full, $username, $r['via'] === 'itsm' ? 'password' : $r['via']);
                        $error = $r['msg'] !== '' ? $r['msg'] : (lf_email_ok($u['email']) && !$need ? 'That password is not correct. Try again, or use Email me a code.' : 'That password is not correct. Try again.');
                        login_fail_log($username, $u, 'Invalid credentials.');
                    }
                } else {                                                    // higit sa isa: piliin ang account
                    $t = lf_new($conn, $username, array_column($rows, 'user_id'), $ok, $wantCode ? 'code' : '');
                    $ch = lf_get($conn, $t);
                    $view = 'choose'; $accts = $rows;
                }
            }
        }
    }
    if ($step === 'sendcode') {                                          // code agad (iisang account)
        if (!lf_email_ok($acct['email'])) { $view = 'password'; $error = 'This account has no email. Use your password.'; }
        else {
            $msg = lf_send_code($conn, $t, $ch, $acct);
            if ($msg === '') { $view = 'code'; $info = 'We sent a 6-digit code to ' . lf_mask_email($acct['email']) . '. It expires in 10 minutes.'; }
            else { $view = 'id'; $error = $msg; $t = ''; }
        }
    } elseif ($step === 'id' || $step === 'idcode') {
        // tapos na sa itaas
    } else {
        $ch = lf_get($conn, $t);
        if (!$ch) { $error = 'Your sign-in took too long. Start again.'; $t = ''; }
        elseif ($step === 'sso') {
            // v3.00: Windows account ng PC (ITSM/sso/login.php) = PAGKILALA LANG. Password pa rin ang kailangan.
            $acct = $ch['chosen_id'] ? lf_user($conn, (int) $ch['chosen_id']) : null;
            if ($ch['want'] === 'sso' && time() - (int) $ch['created_at'] <= 120 && $ch['ip'] === lf_ip()
                && $acct && (int) $acct['is_active'] === 1 && integ_setting($conn, 'sso_enabled') === '1') {
                $username = $ch['ident'];
                $view = 'sso';                                          // profile card + AD password
            } else {
                lf_end($conn, $t);
                $error = 'Your Windows account could not be used. Sign in with your username and password.';
                $t = '';
            }
        }
        else {
            $username = $ch['ident'];
            if ($step === 'choose') {                                      // napiling account (dapat kasama sa tumama)
                $uid = (int) $str('uid');
                $okBefore = $ch['ok_ids'];
                if (!in_array($uid, $ch['ids'], true)) { $error = 'Choose one of the accounts below.'; $step = 'back'; }
                else { lf_set($conn, $t, ['chosen_id' => $uid, 'pass_ok' => '', 'code_hash' => null, 'code_expires' => 0, 'code_sent_at' => 0, 'pass_tries' => 0]); $ch = lf_get($conn, $t); }
            }
            if ($step === 'back') {                                        // bumalik sa listahan
                if (count($ch['ids']) > 1) {
                    $view = 'choose';
                    foreach ($ch['ids'] as $id) { $u = lf_user($conn, $id); if ($u && (int) $u['is_active'] === 1) $accts[] = $u; }
                } else { $view = 'id'; $t = ''; }
            } else {
                $acct = $ch['chosen_id'] ? lf_user($conn, (int) $ch['chosen_id']) : null;
                if (!$acct || !in_array((int) $acct['user_id'], $ch['ids'], true)) { $error = 'Start again.'; $t = ''; $view = 'id'; }
                elseif ((int) $acct['is_active'] !== 1) { $error = 'This account is disabled. Contact IT to turn it back on.'; lf_end($conn, $t); $t = ''; $view = 'id'; }
                elseif ($ch['want'] === 'newpw') {
                    // ---- BAGONG PASSWORD (token na ito = tama na ang sign-in) ----
                    $view = 'newpw';
                    $uid = (int) $acct['user_id'];
                    $ig = integ_user($conn, $uid);
                    $isDb = (int) $ig['dbms_on'] === 1;
                    $new = $str('new_password'); $cf = $str('confirm_password'); $cur = $str('current_password');
                    if ($step !== 'newpw') { /* ipakita lang ang form */ }
                    elseif (!login_must_change($conn, $uid)) { lf_end($conn, $t); login_finish($acct, $username, 'newpw'); }
                    elseif ($isDb && $cur === '') $error = 'Enter your current MySQL password.';
                    elseif (strlen($new) < LF_PW_MIN) $error = 'Use at least ' . LF_PW_MIN . ' characters for your new password.';
                    elseif ($new !== $cf) $error = 'The two new passwords do not match. Type them again.';
                    elseif ($isDb ? hash_equals($cur, $new) : password_verify($new, (string) $acct['password'])) $error = 'Choose a password that is different from your current one.';
                    elseif ($isDb) {
                        $why = '';
                        $r = integ_dbms_change_own((string) $ig['dbms_user'], $cur, $new, $why);
                        if ($r === 'ok') {
                            integ_user_set($conn, $uid, ['dbms_status' => 'ok', 'dbms_checked_at' => time()]);
                            $GLOBALS['LOGIN_DBU_PW'] = $new;                    // bagong password ang gagamitin sa connection
                            lf_pw_done($conn, $uid);
                            log_activity('password_change', 'auth', 'set a new MySQL password at sign-in (required by IT)', ['username' => $username], 'success', ['id' => $uid, 'name' => $acct['fullname']]);
                            lf_end($conn, $t); login_finish($acct, $username, 'newpw');
                        } elseif ($r === 'bad') {
                            $n = (int) $ch['pass_tries'] + 1;
                            login_fail_log($username, $acct, 'Wrong current MySQL password while setting a new one.');
                            if ($n >= LF_PASS_TRIES) { lf_end($conn, $t); $t = ''; $view = 'id'; $error = 'Too many wrong passwords. Start again.'; }
                            else { lf_set($conn, $t, ['pass_tries' => $n]); $error = 'Your current MySQL password is not correct.'; }
                        } elseif ($r === 'locked') $error = 'Your database account is locked. Contact the database admin.';
                        elseif ($r === 'down') $error = 'The database cannot be reached right now. Try again, or contact IT.';
                        else {
                            if (function_exists('log_system')) log_system('error', 'dbms_password_change_failed', "MySQL did not change the password of user #$uid: $why", [], 'auth');
                            $error = 'MySQL did not accept the new password' . (stripos($why, 'policy') !== false || stripos($why, 'password') !== false ? ' (' . preg_replace('/^\d+\s*/', '', $why) . ')' : '') . '. Try a stronger password, or contact IT.';
                        }
                    } else {
                        $hash = password_hash($new, PASSWORD_DEFAULT);
                        // date_hired = date_hired: ON UPDATE CURRENT_TIMESTAMP ang column
                        $st = $conn->prepare('UPDATE user_tb SET password = ?, reset_token = NULL, reset_token_expiry = NULL, date_hired = date_hired WHERE user_id = ?');
                        $st->bind_param('si', $hash, $uid);
                        if ($st->execute()) {
                            $st->close();
                            lf_pw_done($conn, $uid);
                            log_activity('password_change', 'auth', 'set a new password at sign-in (required by IT)', ['username' => $username], 'success', ['id' => $uid, 'name' => $acct['fullname']]);
                            $acct['password'] = $hash;
                            lf_end($conn, $t); login_finish($acct, $username, 'newpw');
                        }
                        $st->close();
                        $error = 'Your new password could not be saved. Try again.';
                    }
                }
                elseif ($step === 'choose') {
                    if (in_array((int) $acct['user_id'], $okBefore, true)) { lf_end($conn, $t); login_finish($acct, $username, 'password'); }
                    if (login_needs_password($conn, (int) $acct['user_id'])) { $view = 'password'; $info = login_need_msg($conn, (int) $acct['user_id']); }
                    elseif ($ch['want'] === 'code' && lf_email_ok($acct['email'])) {
                        $msg = lf_send_code($conn, $t, $ch, $acct);
                        if ($msg === '') { $view = 'code'; $info = 'We sent a 6-digit code to ' . lf_mask_email($acct['email']) . '. It expires in 10 minutes.'; }
                        else { $view = 'method'; $error = $msg; }
                    } else {
                        $view = 'method';
                        if ($ch['want'] !== 'code') { $error = 'The password you entered is not for this account. Choose how to continue.'; login_fail_log($username, $acct, 'Invalid credentials.'); }
                        else $error = 'This account has no email. Use your password.';
                    }
                }
                elseif ($step === 'ways') $view = 'method';
                elseif ($step === 'method') {
                    if ($str('method') === 'code' && login_needs_password($conn, (int) $acct['user_id'])) { $view = 'password'; $error = login_need_msg($conn, (int) $acct['user_id']); }
                    elseif ($str('method') === 'code' && lf_email_ok($acct['email'])) {
                        $msg = lf_send_code($conn, $t, $ch, $acct);
                        if ($msg === '') { $view = 'code'; $info = 'We sent a 6-digit code to ' . lf_mask_email($acct['email']) . '. It expires in 10 minutes.'; }
                        elseif ($ch['code_hash'] && (int) $ch['code_expires'] > time()) { $view = 'code'; $error = $msg; }  // may code pa na puwedeng gamitin
                        else { $view = 'method'; $error = $msg; }
                    } else $view = 'password';
                } elseif ($step === 'resend') {
                    $msg = lf_send_code($conn, $t, $ch, $acct);
                    $live = $ch['code_hash'] && (int) $ch['code_expires'] > time();        // may code pa na puwedeng gamitin
                    $view = $msg === '' || $live ? 'code' : 'method';
                    if ($msg === '') $info = 'We sent a new code to ' . lf_mask_email($acct['email']) . '. Use the newest code.'; else $error = $msg;
                } elseif ($step === 'password' && $ch['want'] === 'sso') {
                    // v3.00: ang Windows account ng PC ang tumutukoy kung SINO (AD username sa ITSM account);
                    // ang password ay ang MySQL (DBMS) password niya. Walang MySQL: ITSM o AD password.
                    $view = 'sso';
                    $pw = $str('password');
                    if ($pw === '') $error = 'Enter your password.';
                    elseif (($r = login_check($conn, $acct, $pw))['ok']) { lf_end($conn, $t); login_finish($acct, $username, $r['via'] === 'itsm' ? 'password' : $r['via']); }
                    elseif ($r['msg'] !== '' && strpos($r['msg'], 'not correct') === false) {
                        $error = $r['msg'];                                         // naka-lock / hindi maabot ang DB o AD
                        login_fail_log($username, $acct, 'Database or Active Directory not available, or account locked.');
                    } else {
                        $n = (int) $ch['pass_tries'] + 1;
                        login_fail_log($username, $acct, 'Invalid credentials.');
                        if ($n >= LF_PASS_TRIES) { lf_end($conn, $t); $t = ''; $view = 'id'; $error = 'Too many wrong passwords. Start again.'; }
                        else { lf_set($conn, $t, ['pass_tries' => $n]); $error = 'That password is not correct. Try again.'; }
                    }
                } elseif ($step === 'password') {
                    $view = 'password';
                    if ($str('password') === '') $error = 'Enter your password.';
                    elseif (($r = login_check($conn, $acct, $str('password')))['ok']) { lf_end($conn, $t); login_finish($acct, $username, $r['via'] === 'itsm' ? 'password' : $r['via']); }
                    elseif ($r['msg'] !== '' && strpos($r['msg'], 'not correct') === false) {
                        $error = $r['msg'];                                         // naka-lock / hindi maabot ang DB o AD (hindi maling password)
                        login_fail_log($username, $acct, 'Database or Active Directory not available, or account locked.');
                    } else {
                        $n = (int) $ch['pass_tries'] + 1;
                        login_fail_log($username, $acct, 'Invalid credentials.');
                        if ($n >= LF_PASS_TRIES) { lf_end($conn, $t); $t = ''; $view = 'id'; $error = 'Too many wrong passwords. Start again, or use Forgot password.'; }
                        else { lf_set($conn, $t, ['pass_tries' => $n]); $error = $r['msg'] !== '' ? $r['msg'] : 'That password is not correct. Try again.'; }
                    }
                } elseif ($step === 'code') {
                    $view = 'code';
                    $msg = lf_check_code($conn, $t, $ch, preg_replace('/\D/', '', $str('code')));
                    // v3.00: naka-AD / may DB check na (kahit naipadala ang code bago ito na-on): password na
                    if ($msg === '' && login_needs_password($conn, (int) $acct['user_id'])) { $view = 'password'; $msg = login_need_msg($conn, (int) $acct['user_id']); }
                    elseif ($msg === '') { lf_end($conn, $t); login_finish($acct, $username, 'code'); }
                    $error = $msg;
                    if ($view === 'code') login_fail_log($username, $acct, 'Wrong or expired email code.');
                } else $view = 'method';
            }
        }
    }
  } catch (LoginNeedsNewPw $e) {
    // Tama ang sign-in, pero kailangan munang magpalit ng password: bagong token para sa hakbang na ito
    if ($t !== '') lf_end($conn, $t);
    $acct = lf_user($conn, (int) $e->acct['user_id']);
    $username = $e->ident;
    $t = lf_new($conn, $e->ident, [(int) $acct['user_id']], [], 'newpw');
    $ch = lf_get($conn, $t);
    $view = 'newpw'; $error = '';
    $info = 'Your account needs a new password before you continue.';
    log_activity('login_newpw', 'auth', 'signed in correctly but must set a new password first', ['username' => $e->ident], 'info', ['id' => $acct['user_id'], 'name' => $acct['fullname']]);
  }
}

$notes = [
    'timeout'    => ['You were signed out because you were inactive. Sign in to continue.', 'info'],
    'signed_out' => ['You are signed out.', 'info'],
    'reset'      => ['Your password was changed. Sign in with the new one.', 'ok'],
    'dbu'        => ['Your database sign-in ended: the MySQL password was changed or the account is locked. Sign in again.', 'info'],
    'dbu_down'   => ['The database could not be reached, so you were signed out. Sign in again in a moment.', 'info'],
];
$note = $notes[is_string($_GET['msg'] ?? null) ? $_GET['msg'] : ''] ?? null;

/* ---------- MGA BAHAGI NG PAGE ---------- */
$hidden = static fn(string $step) => '<input type="hidden" name="t" value="' . auth_h($GLOBALS['t']) . '"><input type="hidden" name="step" value="' . $step . '">';
$person = static function (array $u, bool $sub = true): string {
    $line = implode(' · ', array_filter([trim((string) $u['department']), trim((string) $u['company'])]));
    return '<span class="au-avatar" aria-hidden="true">' . auth_h(lf_initials((string) $u['fullname'])) . '</span>'
         . '<span class="au-who"><b>' . auth_h($u['fullname']) . '</b>' . ($sub && $line !== '' ? '<small>' . auth_h($line) . '</small>' : '') . '</span>';
};
$notYou = '<a class="au-link" href="' . itsm_url('login') . '">Not you? Use a different ID or email</a>';
$notes_out = static function () use ($error, $info, $note, $view) {
    itsm_dummy_mail_note();                                     // staging: email code na hindi ipinadala
    if ($error !== '') auth_note($error);
    elseif ($info !== '') auth_note($info, 'info');
    elseif ($note && $view === 'id') auth_note($note[0], $note[1]);
};

if (LOGIN_AJAX) ob_start(); else auth_page_start('Sign in');

if ($view === 'choose'): ?>
<h1>Choose your account</h1>
<p class="au-text">These accounts use the Employee ID or email you entered.</p>
<?php $notes_out(); ?>
<form method="post" action="<?= itsm_url('login') ?>" class="au-accts" data-ajax data-busy="Please wait">
    <?= $hidden('choose') ?>
    <?php foreach ($accts as $u): ?>
    <button type="submit" name="uid" value="<?= (int) $u['user_id'] ?>" class="au-card au-acct"><?= $person($u) ?><span class="au-chev" aria-hidden="true">›</span></button>
    <?php endforeach; ?>
</form>
<p class="au-help"><?= $notYou ?></p>

<?php elseif ($view === 'method'): $hasMail = lf_email_ok($acct['email']) && !login_needs_password($conn, (int) $acct['user_id']); ?>
<h1>Choose a way to sign in</h1>
<?php $notes_out(); ?>
<div class="au-card au-me"><?= $person($acct) ?></div>
<form method="post" action="<?= itsm_url('login') ?>" id="auForm" data-ajax data-busy="Please wait">
    <?= $hidden('method') ?>
    <fieldset class="au-ways">
        <legend class="au-sr">Sign-in method</legend>
        <?php if ($hasMail): ?>
        <label class="au-way"><span><b>Get code via email</b><small><?= auth_h(lf_mask_email($acct['email'])) ?></small></span><input type="radio" name="method" value="code"></label>
        <?php endif; ?>
        <label class="au-way"><span><b>Continue with password</b><small>Use your password to continue</small></span><input type="radio" name="method" value="password" checked></label>
    </fieldset>
    <?php if (!$hasMail): ?><p class="au-help au-tight">No email on this account, so only the password can be used. Contact IT to add your email.</p><?php endif; ?>
    <button type="submit" class="au-btn">Continue</button>
    <div class="au-alt">
        <?php if (count($ch['ids'] ?? []) > 1): ?><button type="submit" name="go" value="back" class="au-btn2" formnovalidate>Back</button><?php endif; ?>
        <a class="au-btn2" href="<?= itsm_url('login') ?>">Not you?</a>
    </div>
</form>

<?php elseif ($view === 'sso'): ?>
<!-- v3.00: nakilala ang Windows account ng PC: ITSM profile card + AD password -->
<h1>Welcome back</h1>
<?php $notes_out(); ?>
<div class="au-card au-acct au-sso-card"><?= $person($acct) ?></div>
<p class="au-sso-pc" title="<?= auth_h(substr((string) $username, 4)) ?>">Signed in with Active Directory</p>
<form method="post" action="<?= itsm_url('login') ?>" id="auForm" data-ajax data-busy="Signing in">
    <?= $hidden('password') ?>
    <input type="text" name="username" value="<?= auth_h(substr((string) $username, 4)) ?>" autocomplete="username" hidden>
    <?php auth_password('password', 'Password', 'current-password', '', $error !== ''); ?>
    <button type="submit" class="au-btn">Sign in</button>
    <div class="au-alt"><a class="au-btn2" href="<?= itsm_url('login') ?>?manual=1">Log in with another account</a></div>
</form>

<?php elseif ($view === 'password'): ?>
<h1><?= integ_ad_governs($conn, (int) $acct['user_id']) ? 'Enter your Active Directory password' : 'Enter your password' ?></h1>
<?php $notes_out(); ?>
<div class="au-card au-me"><?= $person($acct, false) ?></div>
<form method="post" action="<?= itsm_url('login') ?>" id="auForm" data-ajax data-busy="Signing in">
    <?= $hidden('password') ?>
    <input type="text" name="username" value="<?= auth_h($username) ?>" autocomplete="username" hidden>
    <?php auth_password('password', 'Password', 'current-password', '<a href="' . itsm_url('forgot-password') . '">Forgot password?</a>', $error !== ''); ?>
    <button type="submit" class="au-btn">Sign in</button>
    <div class="au-alt"><button type="submit" name="go" value="ways" class="au-btn2" formnovalidate>Use another way</button></div>
</form>

<?php elseif ($view === 'newpw'): $npDb = (int) integ_user($conn, (int) $acct['user_id'])['dbms_on'] === 1; ?>
<h1>Set a new password</h1>
<?php $notes_out(); ?>
<div class="au-card au-me"><?= $person($acct, false) ?></div>
<p class="au-text"><?= $npDb ? 'IT asked you to choose your own password. This changes the password of your MySQL (database) account, which you use to sign in here.' : 'IT asked you to choose your own password the first time you sign in.' ?></p>
<form method="post" action="<?= itsm_url('login') ?>" id="auForm" data-ajax data-busy="Saving">
    <?= $hidden('newpw') ?>
    <input type="text" name="username" value="<?= auth_h($username) ?>" autocomplete="username" hidden>
    <?php if ($npDb) auth_password('current_password', 'Current MySQL password', 'current-password', '', $error !== ''); ?>
    <?php auth_password('new_password', 'New password', 'new-password', '', $error !== ''); ?>
    <p class="au-help au-tight">At least <?= LF_PW_MIN ?> characters.</p>
    <?php auth_password('confirm_password', 'Type it again', 'new-password'); ?>
    <button type="submit" class="au-btn">Save and sign in</button>
    <div class="au-alt"><a class="au-btn2" href="<?= itsm_url('login') ?>">Cancel</a></div>
</form>

<?php elseif ($view === 'code'): ?>
<h1>Enter the code</h1>
<?php $notes_out(); ?>
<div class="au-card au-me"><?= $person($acct, false) ?></div>
<form method="post" action="<?= itsm_url('login') ?>" id="auForm" data-ajax data-busy="Signing in">
    <?= $hidden('code') ?>
    <div class="au-field">
        <label for="code">6-digit code</label>
        <input type="text" id="code" name="code" class="au-code" inputmode="numeric" autocomplete="one-time-code" pattern="\d{6}" maxlength="6" required autofocus <?= $error !== '' ? 'aria-invalid="true" aria-describedby="auNote"' : '' ?>>
    </div>
    <button type="submit" class="au-btn">Sign in</button>
    <div class="au-alt">
        <button type="submit" name="go" value="resend" class="au-btn2" formnovalidate>Send a new code</button>
        <button type="submit" name="go" value="ways" class="au-btn2" formnovalidate>Use your password</button>
    </div>
</form>

<?php else: ?>
<h1>Sign in</h1>
<?php $notes_out(); ?>
<?php
/*
 * v3.00: BAGO ANG FORM, alamin kung naka-join sa AD ang PC (Windows account detection).
 *   hindi naka-join           -> karaniwang form (ito)
 *   naka-join, walang ITSM    -> "Contact IT to register a new account" + Log in with another account
 *   naka-join, may ITSM user  -> profile card + AD password (step=sso)
 * ?manual=1 (Log in with another account): diretso sa form, walang detection.
 * Sa IP address o ibang host (hindi itsm.koppel.local): diretso sa form, walang detection
 * (walang "Sign in" prompt ng browser sa PC na hindi naka-AD).
 */
$ssoOn = $_SERVER['REQUEST_METHOD'] !== 'POST' && empty($_GET['manual']) && integ_sso_host_ok() && (function () { include __DIR__ . '/includes/db.php'; return integ_setting($conn, 'sso_enabled') === '1'; })();
if ($ssoOn): ?>
<div class="au-sso" id="auSso" data-sso="<?= auth_h(itsm_url('ITSM/sso/login.php')) ?>">
    <form method="post" action="<?= itsm_url('login') ?>" id="auSsoForm"><input type="hidden" name="step" value="sso"><input type="hidden" name="t" value=""></form>
    <div class="au-card au-sso-card au-sso-wait is-checking" id="auSsoWait" role="status" aria-live="polite">
        <span class="au-avatar" aria-hidden="true"><svg viewBox="0 0 24 24" width="22" height="22" fill="currentColor"><path d="M12 12a4.5 4.5 0 1 0 0-9 4.5 4.5 0 0 0 0 9Zm0 2c-4.2 0-8 2.1-8 5v2h16v-2c0-2.9-3.8-5-8-5Z"/></svg></span>
        <span class="au-who"><b>Checking your Windows account…</b><small>Looking for the account signed in to this computer</small></span>
    </div>
    <div class="au-sso-none" id="auSsoNone" hidden>
        <div class="au-card au-sso-card"><span class="au-avatar" aria-hidden="true">?</span><span class="au-who"><b id="auSsoName"></b><small>No ITSM account yet</small></span></div>
        <p class="au-note is-info" role="status">This computer is signed in to Windows, but this account is not registered in ITSM. Contact IT to register a new account.</p>
        <button type="button" class="au-btn2 au-sso-btn" id="auSsoOther">Log in with another account</button>
    </div>
</div>
<noscript><style>#auSso { display: none; } #auForm, .au-sso-after { display: block !important; }</style></noscript>
<?php endif; ?>
<form method="post" action="<?= itsm_url('login') ?>" id="auForm" data-ajax data-busy="Signing in"<?= !empty($ssoOn) ? ' hidden' : '' ?>>
    <input type="hidden" name="step" value="id">
    <div class="au-field">
        <label for="username">Employee ID or email</label>
        <input type="text" id="username" name="username" value="<?= auth_h($username) ?>" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="150" required <?= $error !== '' ? 'aria-invalid="true" aria-describedby="auNote"' : '' ?> <?= $username === '' ? 'autofocus' : '' ?>>
    </div>
    <?php auth_password('password', 'Password', 'current-password', '<a href="' . itsm_url('forgot-password') . '">Forgot password?</a>', $error !== ''); ?>
    <button type="submit" class="au-btn">Sign in</button>
    <div class="au-alt"><button type="submit" name="go" value="idcode" class="au-btn2" formnovalidate>Email me a code instead</button></div>
</form>
<p class="au-help au-sso-after"<?= !empty($ssoOn) ? ' hidden' : '' ?>>No account, or no email on your account? Contact IT.</p>
<?php endif;
if (LOGIN_AJAX) login_json(['html' => ob_get_clean()]);
auth_page_end();
