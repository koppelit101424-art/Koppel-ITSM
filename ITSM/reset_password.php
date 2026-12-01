<?php
require_once __DIR__ . '/shared/helpers/logger.php';
require_once __DIR__ . '/shared/helpers/portal.php';
require_once __DIR__ . '/shared/auth/layout.php';
include 'includes/db.php';

$token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
$message = "";
$success = false;
$showForm = false;
$expiry = 0; // Initialize to avoid undefined variable

// Check if token exists
if ($token) {
    $stmt = $conn->prepare("SELECT user_id, reset_token_expiry FROM user_tb WHERE reset_token = ? LIMIT 1");
    $stmt->bind_param("s", $token);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows === 1) {
        $user = $result->fetch_assoc();
        $expiry = strtotime($user['reset_token_expiry']);

        if ($expiry >= time()) {
            $showForm = true; // Token valid, show form
        } else {
            $message = 'This link has expired. Request a new one below.';
        }
    } else {
        $message = 'This link is not valid or was already used. Request a new one below.';
    }
} else {
    $message = 'Open the link from your email, or request a new one below.';
}

// Handle form submission
if ($_SERVER["REQUEST_METHOD"] == "POST" && $showForm) {
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    if ($password !== $confirm) {
        $message = 'The two passwords do not match. Type them again.';
    } else {
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);

        $stmt = $conn->prepare("
            UPDATE user_tb 
            SET password=?, reset_token=NULL, reset_token_expiry=NULL
            WHERE reset_token=?
        ");
        $stmt->bind_param("ss", $passwordHash, $token);

        if ($stmt->execute()) {
            $message = 'Password reset successful. Redirecting to login...';
            $success = true;
            $showForm = false;

            log_activity('password_reset', 'auth', 'reset their password using an emailed link',
                [], 'success', ['id' => $user['user_id']]);   // pangalan: hinahanap ng logger
            header('Location: ' . itsm_url('login') . '?msg=reset', true, 303);
            exit;
        } else {
            $message = 'The password could not be changed. Try again.';

            log_activity('password_reset', 'auth', 'failed to reset their password', [], 'error', ['id' => $user['user_id']]);
        }
    }
}

auth_page_start('Set a new password');
?>
<h1>Set a new password</h1>
<?php auth_note($message); ?>
<?php if ($showForm): ?>
<form method="post" action="<?= itsm_url('reset-password') ?>?token=<?= auth_h(rawurlencode($token)) ?>" id="auForm" data-busy="Saving">
    <?php auth_password('password', 'New password', 'new-password'); ?>
    <?php auth_password('confirm_password', 'Type it again', 'new-password'); ?>
    <button type="submit" class="au-btn">Save new password</button>
</form>
<?php else: ?>
<p><a href="<?= itsm_url('forgot-password') ?>">Request a new link</a></p>
<?php endif; ?>
<p class="au-help"><a href="<?= itsm_url('login') ?>">Back to sign in</a></p>
<?php
auth_page_end();
