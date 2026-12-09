<?php
/*
 * ============================================================================
 *  MY PROFILE - API (shared, admin at user portal)
 * ============================================================================
 *  ANO ITO : Pag-edit ng SARILING profile (laging $_SESSION['user_id'];
 *            walang user_id na tinatanggap mula sa request):
 *              save_info      POST fullname, emp_id        -> diretso save (may check)
 *              email_send     POST email                   -> code sa BAGONG email
 *              email_confirm  POST code                    -> save ng bagong email
 *              email_cancel   POST                         -> itigil ang pagpalit
 *              password       POST current_password, new_password, confirm_password
 *                                                          -> palit ng sariling password (ITSM o MySQL)
 *            Lahat ng POST ay may csrf (window.PROFILE.csrf).
 *  GAMIT   : ?ajax=profile_api&action=...   (admin/index.php at user/index.php)
 *  DATA    : user_tb, profile_email_tb (shared/profile/profile_lib.php)
 *  OUTPUT  : JSON { success, message, errors?, user?, pending? }
 * ============================================================================
 */
// User portal (user/index.php) ang tumawag: naka-login na at may $conn na
if (!defined('ITSM_PORTAL') || ITSM_PORTAL === 'admin') {
    include_once __DIR__ . '/../../includes/auth.php';
    include_once __DIR__ . '/../../includes/db.php';
}
require_once __DIR__ . '/profile_lib.php';
require_once __DIR__ . '/../helpers/logger.php';

function pf_json(array $d, int $code = 200): void
{
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(itsm_utf8_deep($d), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$uid = (int) ($_SESSION['user_id'] ?? 0);
if (!$uid) pf_json(['success' => false, 'message' => 'Your session has expired. Please log in again.'], 401);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') pf_json(['success' => false, 'message' => 'Invalid request.'], 405);
if (empty($_SESSION['pf_csrf']) || !hash_equals((string) $_SESSION['pf_csrf'], (string) ($_POST['csrf'] ?? ''))) {
    pf_json(['success' => false, 'message' => 'This page is out of date. Please reload it.'], 403);
}
if (!empty($_SESSION['imp'])) pf_json(['success' => false, 'message' => 'You are viewing as another user. Nothing can be changed.'], 403);

pf_schema($conn);                                              // DDL bago ang anumang transaction
$action = (string) ($_GET['action'] ?? '');
$in = static fn(string $k, int $max) => mb_substr(preg_replace('/\s+/u', ' ', trim((string) ($_POST[$k] ?? ''))), 0, $max);
$me = static function () use ($conn, $uid): array {
    $st = $conn->prepare('SELECT user_id, emp_id, fullname, email, is_active FROM user_tb WHERE user_id = ?');
    $st->bind_param('i', $uid);
    $st->execute();
    $u = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$u || (int) $u['is_active'] !== 1) pf_json(['success' => false, 'message' => 'Your account is not active.'], 403);
    return itsm_utf8_deep($u);
};
$pending = static function () use ($conn, $uid): ?array {
    $r = $conn->query('SELECT new_email, code_hash, expires_at, sent_at FROM profile_email_tb WHERE user_id = ' . $uid);
    $p = $r ? $r->fetch_assoc() : null;
    if (!$p || (int) $p['expires_at'] < time() || (string) ($p['code_hash'] ?? '') === '') return null;
    return ['email' => (string) $p['new_email'], 'expires_in' => (int) $p['expires_at'] - time(),
            'resend_in' => max(0, PF_RESEND - (time() - (int) $p['sent_at']))];
};
$mask = static function (string $e): string {
    if (strpos($e, '@') === false) return $e;
    [$a, $d] = explode('@', $e, 2);
    return mb_substr($a, 0, 2) . str_repeat('•', max(1, mb_strlen($a) - 2)) . '@' . $d;
};

// ============================================================================
//  FULL NAME + EMPLOYEE ID
// ============================================================================
if ($action === 'save_info') {
    $u = $me();
    $f = ['fullname' => $in('fullname', 150), 'emp_id' => $in('emp_id', 50)];
    $oldEmp = trim((string) $u['emp_id']);
    $empChanged = $f['emp_id'] !== $oldEmp;
    $err = [];
    if ($f['fullname'] === '') $err['fullname'] = 'Enter your full name.';
    elseif (!preg_match('/\p{L}/u', $f['fullname'])) $err['fullname'] = 'Enter your real name.';
    if ($empChanged) {
        $why = pf_emp_locked($conn, $uid);
        if ($why !== '') $err['emp_id'] = $why;
        elseif ($f['emp_id'] === '' || pf_emp_placeholder($f['emp_id'])) $err['emp_id'] = 'Enter your real Employee ID.';
        else {
            // Parehong patakaran ng Users > Edit (lahat ng account, aktibo man o hindi)
            $st = $conn->prepare('SELECT 1 FROM user_tb WHERE TRIM(emp_id) = ? AND user_id <> ? LIMIT 1');
            $empDb = itsm_db_text($conn, $f['emp_id']);
            $st->bind_param('si', $empDb, $uid);
            $st->execute();
            if ($st->get_result()->fetch_row()) $err['emp_id'] = 'This Employee ID is already used by another account. Ask IT if it is yours.';
            $st->close();
        }
    }
    if ($err) pf_json(['success' => false, 'message' => 'Please check the highlighted fields.', 'errors' => $err], 422);

    $changes = [];
    if ($f['fullname'] !== trim((string) $u['fullname'])) $changes['fullname'] = [trim((string) $u['fullname']), $f['fullname']];
    if ($empChanged) $changes['emp_id'] = [$oldEmp, $f['emp_id']];
    if (!$changes) pf_json(['success' => true, 'message' => 'Nothing changed.', 'unchanged' => true]);

    // date_hired: ON UPDATE CURRENT_TIMESTAMP ang column -> laging "date_hired = date_hired" para hindi mapalitan
    $name = itsm_db_text($conn, $f['fullname']);
    $emp  = $empChanged ? itsm_db_text($conn, $f['emp_id']) : (string) $u['emp_id'];      // hindi binago = iwan kung ano talaga
    $st = $conn->prepare('UPDATE user_tb SET fullname = ?, emp_id = ?, date_hired = date_hired WHERE user_id = ?');
    $st->bind_param('ssi', $name, $emp, $uid);
    $st->execute();
    $st->close();
    $_SESSION['fullname'] = $f['fullname'];                    // header / initials

    $what = implode(' and ', array_map(static fn($k) => $k === 'fullname' ? 'full name' : 'Employee ID', array_keys($changes)));
    if (function_exists('log_activity')) {
        log_activity('profile_update', 'profile', 'Changed own ' . $what . ' on My profile', ['changes' => $changes, 'user_id' => $uid]);
    }
    pf_json(['success' => true, 'message' => 'Your ' . $what . (count($changes) > 1 ? ' were' : ' was') . ' saved.',
             'user' => ['fullname' => $f['fullname'], 'emp_id' => $empChanged ? $f['emp_id'] : $oldEmp]]);
}

// ============================================================================
//  EMAIL: code sa bagong email
// ============================================================================
if ($action === 'email_send') {
    $u = $me();
    $email = mb_strtolower($in('email', 150));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        pf_json(['success' => false, 'message' => 'Enter a valid email address (e.g., name@koppel.ph).', 'errors' => ['email' => 'Enter a valid email address (e.g., name@koppel.ph).']], 422);
    }
    if ($email === mb_strtolower(trim((string) $u['email']))) {
        pf_json(['success' => false, 'message' => 'This is already your email.', 'errors' => ['email' => 'This is already your email.']], 422);
    }
    $now = time();
    $r = $conn->query('SELECT sent_at, hour_start, hour_count FROM profile_email_tb WHERE user_id = ' . $uid);
    $old = $r ? $r->fetch_assoc() : null;
    if ($old && $now - (int) $old['sent_at'] < PF_RESEND) {
        $s = PF_RESEND - ($now - (int) $old['sent_at']);
        pf_json(['success' => false, 'message' => "Wait $s seconds before sending a new code."], 422);   // 422: iisang toast (ang 429 ay may sariling toast sa form_guard.js)
    }
    $hourStart = $old && $now - (int) $old['hour_start'] < 3600 ? (int) $old['hour_start'] : $now;
    $hourCount = $old && $hourStart === (int) $old['hour_start'] ? (int) $old['hour_count'] : 0;
    if ($hourCount >= PF_SEND_HOUR) pf_json(['success' => false, 'message' => 'Too many codes were sent. Try again in an hour.'], 422);   // 422: iisang toast (ang 429 ay may sariling toast sa form_guard.js)

    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    try {
        require_once __DIR__ . '/../helpers/mailer.php';
        require_once __DIR__ . '/../helpers/email_layout.php';
        $m = itsm_mailer('Koppel ITSM');
        $m->Timeout = 15;
        $m->addAddress($email, (string) $u['fullname']);
        $m->Subject = 'Confirm your new email for Koppel ITSM';              // walang code sa subject (naka-log ang subject)
        itsm_email_apply($m, [
            'preheader' => 'Use this code to confirm your new email. It expires in 10 minutes.',
            'eyebrow'   => 'Email change',
            'title'     => 'Confirm your new email',
            'greeting'  => 'Hello ' . $u['fullname'] . ',',
            'intro'     => ['Enter this code on your ITSM profile page to use this email for your account.'],
            'code'      => $code,
            'outro'     => ['The code expires in 10 minutes and works once.', 'If you did not ask for this, you can ignore this email. Nothing changes.'],
        ]);
        if (!$m->send()) throw new RuntimeException('not sent');
    } catch (Throwable $e) {
        if (function_exists('log_system')) log_system('error', 'profile_email_code_failed', 'Email-change code was not sent to ' . $email . ': ' . $e->getMessage(), ['user_id' => $uid], 'email');
        pf_json(['success' => false, 'message' => 'We could not send the code right now. Check the email address, or try again later.'], 422);
    }
    $hash = pf_code_hash($uid, $email, $code);
    $exp = $now + PF_CODE_TTL;
    $hourCount++;
    $st = $conn->prepare('INSERT INTO profile_email_tb (user_id, new_email, code_hash, expires_at, tries, sent_at, hour_start, hour_count)
                          VALUES (?, ?, ?, ?, 0, ?, ?, ?)
                          ON DUPLICATE KEY UPDATE new_email = VALUES(new_email), code_hash = VALUES(code_hash), expires_at = VALUES(expires_at),
                                                  tries = 0, sent_at = VALUES(sent_at), hour_start = VALUES(hour_start), hour_count = VALUES(hour_count)');
    $st->bind_param('issiiii', $uid, $email, $hash, $exp, $now, $hourStart, $hourCount);
    $st->execute();
    $st->close();
    $out = ['success' => true, 'message' => 'We sent a 6-digit code to ' . $email . '.', 'pending' => $pending()];
    // STAGING lang (dummy email, walang totoong padala): ipakita ang code para ma-test. Hindi kailanman sa production.
    if (function_exists('itsm_mail_is_dummy') && itsm_mail_is_dummy()) $out['staging_code'] = $code;
    pf_json($out);
}

if ($action === 'email_confirm') {
    $u = $me();
    $code = preg_replace('/\D/', '', (string) ($_POST['code'] ?? ''));
    $r = $conn->query('SELECT new_email, code_hash, expires_at, tries FROM profile_email_tb WHERE user_id = ' . $uid);
    $p = $r ? $r->fetch_assoc() : null;
    if (!$p || (string) $p['code_hash'] === '') pf_json(['success' => false, 'message' => 'Send a code first.'], 422);
    if ((int) $p['expires_at'] < time()) pf_json(['success' => false, 'message' => 'This code has expired. Send a new code.', 'errors' => ['code' => 'This code has expired. Send a new code.']], 422);
    if ((int) $p['tries'] >= PF_CODE_TRIES) pf_json(['success' => false, 'message' => 'Too many wrong codes. Send a new code.', 'errors' => ['code' => 'Too many wrong codes. Send a new code.']], 422);
    if (strlen($code) !== 6 || !hash_equals((string) $p['code_hash'], pf_code_hash($uid, (string) $p['new_email'], $code))) {
        $conn->query('UPDATE profile_email_tb SET tries = tries + 1 WHERE user_id = ' . $uid);
        $left = PF_CODE_TRIES - (int) $p['tries'] - 1;
        $msg = $left > 0 ? 'That code is not correct. Check the email and try again.' : 'Too many wrong codes. Send a new code.';
        pf_json(['success' => false, 'message' => $msg, 'errors' => ['code' => $msg]], 422);
    }
    // Tama: isang beses lang magagamit (alisin muna ang code, saka i-save; naiiwan ang bilang ng padala)
    $st = $conn->prepare("UPDATE profile_email_tb SET code_hash = '', expires_at = 0 WHERE user_id = ? AND code_hash = ?");
    $st->bind_param('is', $uid, $p['code_hash']);
    $st->execute();
    $used = $st->affected_rows === 1;
    $st->close();
    if (!$used) pf_json(['success' => false, 'message' => 'This code was already used. Send a new code.'], 409);

    $oldEmail = trim((string) $u['email']);
    $new = (string) $p['new_email'];
    $newDb = itsm_db_text($conn, $new);
    $st = $conn->prepare('UPDATE user_tb SET email = ?, date_hired = date_hired WHERE user_id = ?');
    $st->bind_param('si', $newDb, $uid);
    $st->execute();
    $st->close();
    if (function_exists('log_activity')) {
        log_activity('profile_email', 'profile', 'Changed own email on My profile (confirmed with a code)', ['changes' => ['email' => [$oldEmail, $new]], 'user_id' => $uid]);
    }
    // Abiso sa LUMANG email (kung meron): para malaman kung hindi siya ang nagpalit
    if ($oldEmail !== '' && filter_var($oldEmail, FILTER_VALIDATE_EMAIL)) {
        try {
            require_once __DIR__ . '/../helpers/mailer.php';
            require_once __DIR__ . '/../helpers/email_layout.php';
            $m = itsm_mailer('Koppel ITSM');
            $m->Timeout = 10;
            $m->addAddress($oldEmail, (string) $u['fullname']);
            $m->Subject = 'Your Koppel ITSM email was changed';
            itsm_email_apply($m, [
                'preheader' => 'The email on your ITSM account was changed.',
                'eyebrow'   => 'Account notice',
                'title'     => 'Your email was changed',
                'greeting'  => 'Hello ' . $u['fullname'] . ',',
                'intro'     => ['The email on your ITSM account was changed to ' . $mask($new) . '. Sign-in codes now go there.'],
                'outro'     => ['If you did not do this, contact IT right away.'],
            ]);
            $m->send();
        } catch (Throwable $e) {
            if (function_exists('log_system')) log_system('warning', 'profile_email_notice_failed', 'Email-change notice was not sent to the old email: ' . $e->getMessage(), ['user_id' => $uid], 'email');
        }
    }
    pf_json(['success' => true, 'message' => 'Your email is now ' . $new . '.', 'user' => ['email' => $new]]);
}

if ($action === 'email_cancel') {
    // Hindi binubura ang row: nananatili ang bilang ng padala ngayong oras (hindi malulusutan ang limit)
    $conn->query("UPDATE profile_email_tb SET expires_at = 0, code_hash = '' WHERE user_id = " . $uid);
    pf_json(['success' => true, 'message' => 'Email change cancelled.']);
}

// ============================================================================
//  PALIT PASSWORD (sarili)
//    - May Database (MySQL) account       -> MySQL password mismo ang napapalitan
//    - Iba pa (kasama ang naka-AD)        -> ITSM password (user_tb.password)
//      Naka-AD: tinatanggap ng sign-in ang ITSM password O ang AD password
//      (integ_login_password), kaya puwedeng palitan dito; hindi nagagalaw ang AD.
//  Maling current password: 5 bawat 15 minuto (session), saka hihinto.
// ============================================================================
if ($action === 'password') {
    require_once __DIR__ . '/../helpers/integrations.php';
    require_once __DIR__ . '/../auth/login_flow.php';
    $u = $me();
    $ig = integ_user($conn, $uid);
    $isDb = (int) $ig['dbms_on'] === 1;
    $isAd = !$isDb && integ_ad_governs($conn, $uid);
    $fail = $_SESSION['pf_pw_fail'] ?? ['n' => 0, 't' => time()];
    if (time() - (int) $fail['t'] > 900) $fail = ['n' => 0, 't' => time()];
    if ((int) $fail['n'] >= 5) {
        $m = (int) ceil((900 - (time() - (int) $fail['t'])) / 60);
        pf_json(['success' => false, 'message' => "Too many wrong passwords. Try again in $m minute" . ($m === 1 ? '' : 's') . '.'], 422);
    }
    $cur = (string) ($_POST['current_password'] ?? '');
    $new = (string) ($_POST['new_password'] ?? '');
    $cf  = (string) ($_POST['confirm_password'] ?? '');
    $err = [];
    if ($cur === '') $err['current_password'] = 'Enter your current password.';
    if (strlen($new) < LF_PW_MIN) $err['new_password'] = 'Use at least ' . LF_PW_MIN . ' characters.';
    elseif (strlen($new) > 128) $err['new_password'] = 'Use 128 characters or fewer.';
    elseif ($new !== $cf) $err['confirm_password'] = 'The two new passwords do not match.';
    elseif ($cur !== '' && hash_equals($cur, $new)) $err['new_password'] = 'Choose a password that is different from your current one.';
    if ($err) pf_json(['success' => false, 'message' => 'Please check the highlighted fields.', 'errors' => $err], 422);

    $wrong = static function (string $msg) use (&$fail): void {
        $fail['n'] = (int) $fail['n'] + 1;
        $_SESSION['pf_pw_fail'] = $fail;
        $left = 5 - (int) $fail['n'];
        if ($left <= 0) $msg = 'Too many wrong passwords. Try again in 15 minutes.';
        pf_json(['success' => false, 'message' => $msg, 'errors' => ['current_password' => $msg . ($left > 0 && $left <= 2 ? " $left tr" . ($left === 1 ? 'y' : 'ies') . ' left.' : '')]], 422);
    };
    if ($isDb) {
        $why = '';
        $r = integ_dbms_change_own((string) $ig['dbms_user'], $cur, $new, $why);
        if ($r === 'bad') $wrong('Your current MySQL password is not correct.');
        if ($r === 'locked') pf_json(['success' => false, 'message' => 'Your database account is locked. Contact the database admin.'], 422);
        if ($r === 'down') pf_json(['success' => false, 'message' => 'The database cannot be reached right now. Try again, or contact IT.'], 422);
        if ($r !== 'ok') {
            if (function_exists('log_system')) log_system('error', 'dbms_password_change_failed', "MySQL did not change the password of user #$uid: $why", [], 'auth');
            $msg = 'MySQL did not accept the new password' . (stripos($why, 'policy') !== false || stripos($why, 'password') !== false ? ' (' . preg_replace('/^\d+\s*/', '', $why) . ')' : '') . '. Try a stronger password, or contact IT.';
            pf_json(['success' => false, 'message' => $msg, 'errors' => ['new_password' => $msg]], 422);
        }
        integ_user_set($conn, $uid, ['dbms_status' => 'ok', 'dbms_checked_at' => time()]);
        // Ang connection ng mga susunod na request: bagong password na (shared/helpers/db_user.php)
        if (function_exists('itsm_dbu_store') && (int) (itsm_dbu_src()['dbu']['uid'] ?? 0) === $uid) itsm_dbu_store($uid, (string) $ig['dbms_user'], $new);
        $what = 'MySQL password';
    } else {
        $st = $conn->prepare('SELECT password FROM user_tb WHERE user_id = ?');
        $st->bind_param('i', $uid);
        $st->execute();
        $hashNow = (string) ($st->get_result()->fetch_row()[0] ?? '');
        $st->close();
        if (!password_verify($cur, $hashNow)) $wrong('Your current password is not correct.');
        $hash = password_hash($new, PASSWORD_DEFAULT);
        // date_hired = date_hired: ON UPDATE CURRENT_TIMESTAMP ang column
        $st = $conn->prepare('UPDATE user_tb SET password = ?, reset_token = NULL, reset_token_expiry = NULL, date_hired = date_hired WHERE user_id = ?');
        $st->bind_param('si', $hash, $uid);
        $ok = $st->execute();
        $st->close();
        if (!$ok) pf_json(['success' => false, 'message' => 'Your new password could not be saved. Try again.'], 500);
        $what = $isAd ? 'ITSM password' : 'password';
    }
    unset($_SESSION['pf_pw_fail']);
    lf_pw_done($conn, $uid);                                   // kung hinihingi ng IT ang bagong password: tapos na
    if (function_exists('log_activity')) log_activity('password_change', 'profile', 'Changed own ' . $what . ' on My profile', ['user_id' => $uid]);
    // Abiso sa email: para malaman kung hindi siya ang nagpalit
    $email = trim((string) $u['email']);
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        try {
            require_once __DIR__ . '/../helpers/mailer.php';
            require_once __DIR__ . '/../helpers/email_layout.php';
            $m = itsm_mailer('Koppel ITSM');
            $m->Timeout = 10;
            $m->addAddress($email, (string) $u['fullname']);
            $m->Subject = 'Your Koppel ITSM password was changed';
            itsm_email_apply($m, [
                'preheader' => 'The ' . $what . ' of your ITSM account was changed.',
                'eyebrow'   => 'Account notice',
                'title'     => 'Your password was changed',
                'greeting'  => 'Hello ' . $u['fullname'] . ',',
                'intro'     => ['Your ' . $what . ' was changed from your ITSM profile on ' . date('M d, Y g:i A') . '.'],
                'outro'     => ['If you did not do this, contact IT right away.'],
            ]);
            $m->send();
        } catch (Throwable $e) {
            if (function_exists('log_system')) log_system('warning', 'profile_password_notice_failed', 'Password-change notice was not sent: ' . $e->getMessage(), ['user_id' => $uid], 'email');
        }
    }
    pf_json(['success' => true, 'message' => 'Your ' . $what . ' was changed. Use the new one the next time you sign in.'
                                           . ($isAd ? ' Your Windows (AD) password still works too.' : '')]);
}

pf_json(['success' => false, 'message' => 'Unknown action.'], 400);
