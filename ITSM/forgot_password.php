<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/shared/helpers/logger.php';
require_once __DIR__ . '/shared/helpers/portal.php';
require_once __DIR__ . '/shared/auth/layout.php';
include 'includes/db.php';

// Mailer helper: iisang SMTP setup para sa lahat ng email (shared/helpers/mailer.php)
require_once __DIR__ . '/shared/helpers/mailer.php';

$message = "";
$kind = 'error';

if ($_SERVER["REQUEST_METHOD"] == "POST") {

    $email = trim($_POST['email']);

    $stmt = $conn->prepare("SELECT user_id, fullname FROM user_tb WHERE email = ?");
    $stmt->bind_param("s", $email);
    $stmt->execute();

    $result = $stmt->get_result();

    if ($result->num_rows == 1) {

        $user = $result->fetch_assoc();

        $token = bin2hex(random_bytes(32));
        $expiry = date("Y-m-d H:i:s", strtotime("+1 hour"));

        $update = $conn->prepare("
            UPDATE user_tb 
            SET reset_token=?, reset_token_expiry=? 
            WHERE email=?
        ");

        $update->bind_param("sss", $token, $expiry, $email);
        $update->execute();

        $resetLink = itsm_full_url('reset-password') . '?token=' . $token;


        // SEND EMAIL
        try {

            // SMTP login at "From" ay galing sa shared/config/mail.php
            $mail = itsm_mailer('Koppel ITSM');

            $mail->addAddress($email, $user['fullname']);

            $mail->isHTML(true);

            $mail->Subject = 'Password Reset Request';

            $mail->Body = "
                Hello {$user['fullname']},<br><br>
                Click the link below to reset your password:<br><br>
                <a href='$resetLink'>$resetLink</a><br><br>
                This link will expire in 1 hour.<br><br>
                Koppel ITSM
            ";

            $mail->send();

            $message = 'The reset link was sent to your email. It works for 1 hour.';
            $kind = 'ok';

            log_activity('password_reset_request', 'auth', 'requested a password reset link',
                ['email' => $email], 'success', ['id' => $user['user_id'], 'name' => $user['fullname']]);

        } catch (Exception $e) {

            $message = 'The email could not be sent. Try again, or contact IT.';

            log_activity('password_reset_request', 'auth', 'requested a password reset link, but the email could not be sent',
                ['email' => $email], 'error', ['id' => $user['user_id'], 'name' => $user['fullname']]);
        }

    } else {

        $message = 'No account uses this email. Check the spelling, or contact IT.';

        log_activity('password_reset_request', 'auth', 'requested a password reset for unknown email "' . $email . '"',
            ['email' => $email], 'warning', ['id' => null, 'name' => null]);
    }
}

auth_page_start('Forgot password');
?>
<h1>Forgot your password?</h1>
<p class="au-text">Enter the email on your account and we will send a link to set a new password.</p>
<?php auth_note($message, $kind); ?>
<form method="post" action="<?= itsm_url('forgot-password') ?>" id="auForm" data-busy="Sending">
    <div class="au-field">
        <label for="email">Email</label>
        <input type="email" id="email" name="email" value="<?= auth_h($_POST['email'] ?? '') ?>" autocomplete="email" maxlength="150" required>
    </div>
    <button type="submit" class="au-btn">Send reset link</button>
</form>
<p class="au-help"><a href="<?= itsm_url('login') ?>">Back to sign in</a></p>
<?php
auth_page_end();
