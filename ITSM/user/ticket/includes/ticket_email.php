<?php
/*
 * ============================================================================
 *  TICKET EMAIL (bagong ticket)
 * ============================================================================
 *  ANO ITO : Email sa user (cc IT) na natanggap na ang ticket niya.
 *  GAMIT   : include ito pagkatapos ma-save ang ticket (crud/save_ticket.php)
 *  DATA    : $user (fullname, email, company, department), $ticket_number,
 *            $subject, $priority, $category, $issue
 *  OUTPUT  : Walang return; tahimik kapag pumalya ang pagpapadala.
 * ============================================================================
 */
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
date_default_timezone_set('Asia/Manila');

// Mailer helper: iisang SMTP setup para sa lahat ng email (shared/helpers/mailer.php)
require_once __DIR__ . '/../../../shared/helpers/mailer.php';
try {
    // SMTP login at "From" ay galing sa shared/config/mail.php
    $mail = itsm_mailer();

    $mail->addAddress($user['email'], $user['fullname']);
    $mail->addCC('itticketing@koppel.ph');

    $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $mail->isHTML(true);
    $mail->Subject = "$ticket_number {$subject} (" . ucfirst($priority) . ")";

    $mail->Body = "
    Hello {$e($user['fullname'])}, <br><br>

    A new IT support ticket has been submitted and acknowledged.<br><br>

    Ticket #: <strong>{$e($ticket_number)}</strong><br>
    Submitted At: <strong>" . date('m-d-y h:i A') . "</strong><br><br>

    Name: <strong>{$e($user['fullname'])}</strong><br>
    Email: <strong>{$e($user['email'])}</strong><br>
    Department: <strong>{$e($user['department'])}</strong><br>
    Company: <strong>{$e($user['company'])}</strong><br><br>

    Priority: <strong>" . $e(ucfirst($priority)) . "</strong><br>
    Category: <strong>" . $e(ucfirst($category)) . "</strong><br><br>

    Subject: <strong>{$e($subject)}</strong><br>
    Description: <strong>" . nl2br($e($issue)) . "</strong><br><br>

    Your request has been logged and assigned a ticket number.<br>
    The IT team will review your concern and get back to you as soon as possible.<br><br>

    Please keep this ticket number for reference.
    ";

    $mail->send();

} catch (Exception $e) {
    // optional: log error instead of stopping system
}
?>