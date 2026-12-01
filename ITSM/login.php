<?php
/*
 * ============================================================================
 *  LOGIN (iisa para sa lahat: admin, agent, manager, user)
 * ============================================================================
 *  ANO ITO : Nag-iisang login page. Ang backend ang pumipili ng portal ayon sa
 *            user_type ng account (itsm_portal_of).
 *  GAMIT   : /login      ?msg=timeout | signed_out | reset
 *  DATA    : POST username (email o Employee ID), password ; user_tb
 *  OUTPUT  : Form, o redirect sa page na pinanggalingan / home ng portal.
 * ============================================================================
 */
require_once __DIR__ . '/shared/helpers/logger.php';
require_once __DIR__ . '/shared/deploy/slot.php';
require_once __DIR__ . '/shared/helpers/portal.php';
require_once __DIR__ . '/shared/auth/layout.php';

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

/*
 * Hanapin ang account ayon sa email O Employee ID, tapos sa password. Maraming
 * account ang may parehong email / ID (hal. it@..., N/A), kaya hindi puwedeng
 * "una na lang": ang tumamang password ang nagsasabi kung kanino.
 *   - aktibo muna bago ang naka-disable
 *   - lampas 10 ang may parehong ID (hal. N/A): mga admin lang ang sinusuri
 * OUTPUT: [account | null, tama ba ang password, 'email' | 'emp' | '' kapag may kapareho]
 */
function login_find(mysqli $conn, string $id, string $password): array
{
    $st = $conn->prepare("SELECT user_id, fullname, user_type, department, password, is_active FROM user_tb
                          WHERE email = ? OR emp_id = ? ORDER BY is_active DESC, (user_type IN ('admin', 'agent', 'manager')) DESC, user_id LIMIT 11");
    $st->bind_param('ss', $id, $id);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    $shared = count($rows) > 1 ? (strpos($id, '@') !== false ? 'email' : 'emp') : '';
    $try = count($rows) > 10 ? array_filter($rows, static fn($r) => itsm_portal_of($r['user_type']) === 'admin') : $rows;
    $ok = array_values(array_filter($try, static fn($r) => password_verify($password, (string) $r['password'])));
    $live = array_values(array_filter($ok, static fn($r) => (int) $r['is_active'] === 1));
    if (count($live) === 1) return [$live[0], true, ''];
    if (count($live) > 1) return [null, false, $shared];                    // parehong password pa: hindi alam kung kanino
    if ($ok) return [$ok[0], true, ''];                                     // naka-disable
    return [count($rows) === 1 ? $rows[0] : null, false, $shared];
}

$error = '';
$username = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    if ($username === '' || $password === '') {
        $error = 'Enter your Employee ID or email, and your password.';
    } else {
        include __DIR__ . '/includes/db.php';
        [$acct, $good, $shared] = login_find($conn, $username, $password);

        if ($good && (int) $acct['is_active'] === 1) {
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
            log_activity('login', 'auth', 'logged in to the ' . ucfirst($portal) . ' portal', ['username' => $username], 'success');
            itsm_slot_boot();
            header('Cache-Control: no-store');
            header('Location: ' . itsm_after_login($portal), true, 303);
            exit;
        }

        if ($good)        $error = 'This account is disabled. Contact IT to turn it back on.';
        elseif ($shared === 'emp')   $error = 'The password does not match, or more than one account uses this Employee ID. Try your email instead.';
        elseif ($shared === 'email') $error = 'The password does not match, or more than one account uses this email. Try your Employee ID instead.';
        else              $error = 'That ID or email and password do not match. Check them and try again.';

        // Hindi sine-save ang password; kilalang account = may pangalan sa log
        $why = $good ? 'This account has been disabled.' : ($shared !== '' ? 'Shared ID or email.' : ($acct ? 'Invalid credentials.' : 'User not found.'));
        $known = $acct !== null;
        log_activity('login_failed', 'auth', 'failed to log in' . ($known ? '' : ' as "' . $username . '"') . ': ' . $why,
            ['username' => $username], 'warning',
            $known ? ['id' => $acct['user_id'], 'name' => $acct['fullname']] : ['id' => null, 'name' => null]);
    }
}

$notes = [
    'timeout'    => ['You were signed out because you were inactive. Sign in to continue.', 'info'],
    'signed_out' => ['You are signed out.', 'info'],
    'reset'      => ['Your password was changed. Sign in with the new one.', 'ok'],
];
$note = $notes[is_string($_GET['msg'] ?? null) ? $_GET['msg'] : ''] ?? null;

auth_page_start('Sign in');
?>
<h1>Sign in</h1>
<?php if ($error !== '') auth_note($error); elseif ($note) auth_note($note[0], $note[1]); ?>
<form method="post" action="<?= itsm_url('login') ?>" id="auForm" data-busy="Signing in">
    <div class="au-field">
        <label for="username">Employee ID or email</label>
        <input type="text" id="username" name="username" value="<?= auth_h($username) ?>" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="150" required <?= $error !== '' ? 'aria-invalid="true" aria-describedby="auNote"' : '' ?> <?= $username === '' ? 'autofocus' : '' ?>>
    </div>
    <?php auth_password('password', 'Password', 'current-password', '<a href="' . itsm_url('forgot-password') . '">Forgot password?</a>', $error !== ''); ?>
    <button type="submit" class="au-btn">Sign in</button>
</form>
<p class="au-help">No account, or no email on your account? Contact IT.</p>
<?php
auth_page_end();
