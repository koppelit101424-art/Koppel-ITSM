<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

date_default_timezone_set('Asia/Manila');
// Mailer helper: iisang SMTP setup para sa lahat ng email (shared/helpers/mailer.php)
require_once __DIR__ . '/../../../shared/helpers/mailer.php';

if (!isset($ticketId, $ticketMessage, $senderId, $senderRole, $conn)) {
    error_log("ticket_message_email.php missing required variables");
    return;
}

// GET TICKET INFO
$stmt = $conn->prepare("
    SELECT t.ticket_id, t.ticket_number, t.subject, t.priority, t.ticket_category, u.fullname, u.email
    FROM ticket_tb t
    JOIN user_tb u ON t.user_id = u.user_id
    WHERE t.ticket_id = ?
");
$stmt->bind_param("i", $ticketId);
$stmt->execute();
$ticket = $stmt->get_result()->fetch_assoc();
if (!$ticket) {
    error_log("ticket_message_email.php: Ticket not found for ID {$ticketId}");
    return;
}

$id     = $ticket['ticket_id'];
$userEmail     = $ticket['email'];
$fullname      = $ticket['fullname'];
$ticketNumber  = $ticket['ticket_number'];
$subject       = $ticket['subject'];
$priority      = ucfirst($ticket['priority']);

// BUILD EMAIL BODY
$safeMessage = nl2br(htmlspecialchars((string) $ticketMessage, ENT_QUOTES, 'UTF-8'));   // walang HTML na makakapasok sa email
if ($senderRole === 'admin') {
    $updateMessage = "Admin commented on the ticket:<br><br><b>{$safeMessage}</b>";
} else {
    $updateMessage = "User commented on the ticket:<br><br><b>{$safeMessage}</b>";
}

$emailBody = "
Hello " . htmlspecialchars((string) $fullname, ENT_QUOTES, 'UTF-8') . ",<br><br>
{$updateMessage}<br><br>

<a href='http://115.88.1.63/koppel-itsm/ITSM/user/index.php?page=ticket/view&ticket_id=$id'><button>Click here to reply</button> </a> <br><br>

Regards,<br>
IT Support Team
";

// SEND EMAIL
try {
    // SMTP login at "From" ay galing sa shared/config/mail.php
    $mail = itsm_mailer();

    $mail->addAddress($userEmail, $fullname);
    // $mail->addCC('itticketing@koppel.ph');

    $mail->isHTML(true);
    $mail->Subject = "[UPDATE] Ticket {$ticketNumber} - {$subject} ({$priority})";
    $mail->Body    = $emailBody;

    $mail->send();
} catch (Exception $e) {
    error_log("Mail Error (ticket_message_email.php): " . $e->getMessage());
}