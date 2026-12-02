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

// Itsura: shared/helpers/email_layout.php (lahat ng text ay ine-escape doon)
require_once __DIR__ . '/../../../shared/helpers/email_layout.php';
$who = ($senderRole === 'admin') ? 'IT Support' : 'The requester';
$emailOpts = [
    'preheader' => "$who replied on your ticket $ticketNumber.",
    'eyebrow'   => 'New reply',
    'title'     => (string) $ticketNumber,
    'subtitle'  => (string) $subject,
    'greeting'  => 'Hello ' . $fullname . ',',
    'intro'     => [$who . ' sent a message on your ticket. Open the ticket to reply.'],
    'rows'      => [['Priority', (string) $priority]],
    'note'      => ['label' => 'Message', 'text' => (string) $ticketMessage],
    'button'    => ['label' => 'Reply in ITSM', 'url' => itsm_email_link('ITSM/user/index.php?page=ticket/view&ticket_id=' . (int) $id)],
    'outro'     => ['Regards,' . "\n" . 'IT Support Team'],
];

// SEND EMAIL
try {
    // SMTP login at "From" ay galing sa shared/config/mail.php
    $mail = itsm_mailer();

    $mail->addAddress($userEmail, $fullname);
    // $mail->addCC('itticketing@koppel.ph');

    $mail->Subject = "[UPDATE] Ticket {$ticketNumber} - {$subject} ({$priority})";
    itsm_email_apply($mail, $emailOpts);

    $mail->send();
} catch (Exception $e) {
    error_log("Mail Error (ticket_message_email.php): " . $e->getMessage());
}