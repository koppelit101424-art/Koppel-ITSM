<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

date_default_timezone_set('Asia/Manila');

// Mailer helper: iisang SMTP setup para sa lahat ng email (shared/helpers/mailer.php)
require_once __DIR__ . '/../../../shared/helpers/mailer.php';

try {
    // SMTP login at "From" ay galing sa shared/config/mail.php
    $mail = itsm_mailer();

    $mail->addAddress($userEmail, $fullname);
    // $mail->addCC('itticketing@koppel.ph');

    $mail->isHTML(true);
    $mail->Subject = "[UPDATE] on {$ticket_number} - {$subject} (". ucfirst($priority).")";

    // MESSAGE
    if ($email_type === 'comment') {

        $updateMessage = "
            Admin commented on the ticket:<br><br>
            {$email_comment}
        ";

    } else {

        $fieldLabel = ucfirst(str_replace("_", " ", $field));
        
        if ($field === 'assigned_to') {

            $updateMessage = "
                Ticket is assigned to <b>{$new_value}</b><br><br>";

        } else {

            $updateMessage = "
                <b>{$fieldLabel}</b> set from {$old_value} to <b>{$new_value}</b><br><br>";
        }


        if ($comment && $is_public === 1 ) {
            $updateMessage .= "{$comment}";
        }else{
            $updateMessage .= "";
        }
    }

    $mail->Body = "
    Hello {$fullname},<br><br>

    {$updateMessage}<br><br>

    Regards,<br>
    IT Support Team
    ";

    $mail->send();

} catch (Exception $e) {
    error_log("Mail Error: " . $e->getMessage());
}