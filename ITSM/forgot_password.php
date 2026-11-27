<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

include 'includes/db.php';

// Mailer helper: iisang SMTP setup para sa lahat ng email (shared/helpers/mailer.php)
require_once __DIR__ . '/shared/helpers/mailer.php';

$message = "";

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

        $resetLink = "http://115.88.1.63/koppel-itsm/ITSM/reset_password.php?token=" . $token;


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

            $message = "<div class='alert alert-success'>
                        Reset link sent to your email.
                        </div>";

            log_activity('password_reset_request', 'auth', 'requested a password reset link',
                ['email' => $email], 'success', ['id' => $user['user_id'], 'name' => $user['fullname']]);

        } catch (Exception $e) {

            $message = "<div class='alert alert-danger'>
                        Email could not be sent.
                        </div>";

            log_activity('password_reset_request', 'auth', 'requested a password reset link, but the email could not be sent',
                ['email' => $email], 'error', ['id' => $user['user_id'], 'name' => $user['fullname']]);
        }

    } else {

        $message = "<div class='alert alert-danger'>
                    Email not found.
                    </div>";

        log_activity('password_reset_request', 'auth', 'requested a password reset for unknown email "' . $email . '"',
            ['email' => $email], 'warning', ['id' => null, 'name' => null]);
    }
}
?>

<!DOCTYPE html>
<html>
<head>

<link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">

</head>

<body class="bg-light">

<div class="container mt-5">

<div class="card p-4">

<h4>Forgot Password</h4>

<?= $message ?>

<form method="POST">

<input type="email" name="email" class="form-control mb-3" placeholder="Enter your email" required>

<button class="btn btn-primary">Send Reset Link</button>

</form>

</div>

</div>

</body>
</html>
