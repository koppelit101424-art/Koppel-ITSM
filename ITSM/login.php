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
 *            Ang backend ang pumipili ng portal ayon sa user_type (itsm_portal_of).
 *            Lahat ng hakbang ay POST sa iisang /login (laging sa live na
 *            production ang router), may hidden na "step" at token.
 *  GAMIT   : /login      ?msg=timeout | signed_out | reset
 *  DATA    : POST step (id | idcode | choose | method | password | code), t (token),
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

itsm_slot_boot();          // X-ITSM-Slot header (walang session pa rito)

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

/* Tapos na: gumawa ng session sa tamang portal (pareho ng dati) */
function login_finish(array $acct, string $ident, string $method): void
{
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
    log_activity('login', 'auth', 'logged in to the ' . ucfirst($portal) . ' portal' . ($method === 'code' ? ' with an email code' : ''),
        ['username' => $ident, 'method' => $method], 'success');
    itsm_slot_boot();
    header('Cache-Control: no-store');
    header('Location: ' . itsm_after_login($portal), true, 303);
    exit;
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
                $ok = $wantCode ? [] : array_column(array_filter($rows, static fn($r) => password_verify($password, (string) $r['password'])), 'user_id');
                if (count($rows) === 1) {
                    $u = $rows[0];
                    if ($ok) login_finish(lf_user($conn, (int) $u['user_id']), $username, 'password');
                    if ($wantCode) {
                        $t = lf_new($conn, $username, [(int) $u['user_id']], [], 'code');
                        $ch = lf_get($conn, $t); $acct = lf_user($conn, (int) $u['user_id']);
                        $step = 'sendcode';
                    } else {
                        $error = lf_email_ok($u['email']) ? 'That password is not correct. Try again, or use Email me a code.' : 'That password is not correct. Try again.';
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
                elseif ($step === 'choose') {
                    if (in_array((int) $acct['user_id'], $okBefore, true)) { lf_end($conn, $t); login_finish($acct, $username, 'password'); }
                    if ($ch['want'] === 'code' && lf_email_ok($acct['email'])) {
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
                    if ($str('method') === 'code' && lf_email_ok($acct['email'])) {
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
                } elseif ($step === 'password') {
                    $view = 'password';
                    if ($str('password') === '') $error = 'Enter your password.';
                    elseif (password_verify($str('password'), (string) $acct['password'])) { lf_end($conn, $t); login_finish($acct, $username, 'password'); }
                    else {
                        $n = (int) $ch['pass_tries'] + 1;
                        login_fail_log($username, $acct, 'Invalid credentials.');
                        if ($n >= LF_PASS_TRIES) { lf_end($conn, $t); $t = ''; $view = 'id'; $error = 'Too many wrong passwords. Start again, or use Forgot password.'; }
                        else { lf_set($conn, $t, ['pass_tries' => $n]); $error = 'That password is not correct. Try again.'; }
                    }
                } elseif ($step === 'code') {
                    $view = 'code';
                    $msg = lf_check_code($conn, $t, $ch, preg_replace('/\D/', '', $str('code')));
                    if ($msg === '') { lf_end($conn, $t); login_finish($acct, $username, 'code'); }
                    $error = $msg;
                    login_fail_log($username, $acct, 'Wrong or expired email code.');
                } else $view = 'method';
            }
        }
    }
}

$notes = [
    'timeout'    => ['You were signed out because you were inactive. Sign in to continue.', 'info'],
    'signed_out' => ['You are signed out.', 'info'],
    'reset'      => ['Your password was changed. Sign in with the new one.', 'ok'],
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
    if ($error !== '') auth_note($error);
    elseif ($info !== '') auth_note($info, 'info');
    elseif ($note && $view === 'id') auth_note($note[0], $note[1]);
};

auth_page_start('Sign in');

if ($view === 'choose'): ?>
<h1>Choose your account</h1>
<p class="au-text">These accounts use the Employee ID or email you entered.</p>
<?php $notes_out(); ?>
<form method="post" action="<?= itsm_url('login') ?>" class="au-accts">
    <?= $hidden('choose') ?>
    <?php foreach ($accts as $u): ?>
    <button type="submit" name="uid" value="<?= (int) $u['user_id'] ?>" class="au-card au-acct"><?= $person($u) ?><span class="au-chev" aria-hidden="true">›</span></button>
    <?php endforeach; ?>
</form>
<p class="au-help"><?= $notYou ?></p>

<?php elseif ($view === 'method'): $hasMail = lf_email_ok($acct['email']); ?>
<h1>Choose a way to sign in</h1>
<?php $notes_out(); ?>
<div class="au-card au-me"><?= $person($acct) ?></div>
<form method="post" action="<?= itsm_url('login') ?>" id="auForm" data-busy="Please wait">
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

<?php elseif ($view === 'password'): ?>
<h1>Enter your password</h1>
<?php $notes_out(); ?>
<div class="au-card au-me"><?= $person($acct, false) ?></div>
<form method="post" action="<?= itsm_url('login') ?>" id="auForm" data-busy="Signing in">
    <?= $hidden('password') ?>
    <input type="text" name="username" value="<?= auth_h($username) ?>" autocomplete="username" hidden>
    <?php auth_password('password', 'Password', 'current-password', '<a href="' . itsm_url('forgot-password') . '">Forgot password?</a>', $error !== ''); ?>
    <button type="submit" class="au-btn">Sign in</button>
    <div class="au-alt"><button type="submit" name="go" value="ways" class="au-btn2" formnovalidate>Use another way</button></div>
</form>

<?php elseif ($view === 'code'): ?>
<h1>Enter the code</h1>
<?php $notes_out(); ?>
<div class="au-card au-me"><?= $person($acct, false) ?></div>
<form method="post" action="<?= itsm_url('login') ?>" id="auForm" data-busy="Signing in">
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
<form method="post" action="<?= itsm_url('login') ?>" id="auForm" data-busy="Signing in">
    <input type="hidden" name="step" value="id">
    <div class="au-field">
        <label for="username">Employee ID or email</label>
        <input type="text" id="username" name="username" value="<?= auth_h($username) ?>" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="150" required <?= $error !== '' ? 'aria-invalid="true" aria-describedby="auNote"' : '' ?> <?= $username === '' ? 'autofocus' : '' ?>>
    </div>
    <?php auth_password('password', 'Password', 'current-password', '<a href="' . itsm_url('forgot-password') . '">Forgot password?</a>', $error !== ''); ?>
    <button type="submit" class="au-btn">Sign in</button>
    <div class="au-alt"><button type="submit" name="go" value="idcode" class="au-btn2" formnovalidate>Email me a code instead</button></div>
</form>
<p class="au-help">No account, or no email on your account? Contact IT.</p>
<?php endif;
auth_page_end();
