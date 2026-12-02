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

    $mail->Subject = "$ticket_number {$subject} (" . ucfirst($priority) . ")";
    // Itsura: shared/helpers/email_layout.php
    require_once __DIR__ . '/../../../shared/helpers/email_layout.php';
    itsm_email_apply($mail, [
        'preheader' => "We received your ticket $ticket_number. The IT team will get back to you soon.",
        'eyebrow'   => 'Ticket submitted',
        'title'     => (string) $ticket_number,
        'subtitle'  => (string) $subject,
        'status'    => ['to' => 'Open', 'tone' => 'blue'],
        'greeting'  => 'Hello ' . $user['fullname'] . ',',
        'intro'     => ['Your IT support ticket has been received and logged. The IT team will review your concern and get back to you as soon as possible.'],
        'rows'      => [
            ['Submitted', date('M j, Y g:i A')],
            ['Priority', ucfirst((string) $priority)],
            ['Category', ucfirst((string) $category)],
            ['Requested by', $user['fullname']],
            ['Department', $user['department'] ?? ''],
            ['Company', $user['company'] ?? ''],
        ],
        'note'      => ['label' => 'Description', 'text' => (string) $issue],
        'button'    => ['label' => 'Open ITSM', 'url' => itsm_email_link('login')],
        'outro'     => ['Please keep this ticket number for reference.'],
    ]);

    $mail->send();

} catch (Exception $e) {
    // optional: log error instead of stopping system
}
?>