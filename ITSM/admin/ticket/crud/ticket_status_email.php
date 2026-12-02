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

    $mail->Subject = "[UPDATE] on {$ticket_number} - {$subject} (". ucfirst($priority).")";

    // Itsura: shared/helpers/email_layout.php (lahat ng text ay ine-escape doon)
    require_once __DIR__ . '/../../../shared/helpers/email_layout.php';
    $tid = (int) ($ticket_id ?? 0);
    $o = [
        'title'    => (string) $ticket_number,
        'subtitle' => (string) $subject,
        'greeting' => 'Hello ' . $fullname . ',',
        'rows'     => [['Priority', ucfirst((string) $priority)]],
        'button'   => ['label' => 'View ticket', 'url' => itsm_email_link('ITSM/user/index.php?page=ticket/view' . ($tid ? '&ticket_id=' . $tid : ''))],
        'outro'    => ['Regards,' . "\n" . 'IT Support Team'],
    ];
    if ($email_type === 'comment') {
        $o += ['eyebrow' => 'New comment', 'preheader' => 'IT Support commented on your ticket ' . $ticket_number . '.',
               'intro' => ['IT Support commented on your ticket.'], 'note' => ['label' => 'Comment', 'text' => (string) $email_comment]];
    } else {
        $fieldLabel = ucfirst(str_replace('_', ' ', (string) $field));
        if ($field === 'assigned_to') {
            $o += ['eyebrow' => 'Ticket assigned', 'preheader' => "Your ticket $ticket_number is assigned to $new_value.",
                   'intro' => ['Your ticket is now assigned to ' . $new_value . '.']];
            array_unshift($o['rows'], ['Assigned to', (string) $new_value]);
        } else {
            $o += ['eyebrow' => $fieldLabel . ' updated', 'preheader' => "$fieldLabel of $ticket_number: $new_value",
                   'intro' => ['The ' . strtolower($fieldLabel) . ' of your ticket was changed.']];
            if ($field === 'status') $o['status'] = ['from' => (string) $old_value, 'to' => (string) $new_value];
            else array_unshift($o['rows'], [$fieldLabel, trim((string) $old_value) !== '' ? $old_value . '  →  ' . $new_value : (string) $new_value]);
        }
        // Komento na para sa user (public lang)
        if (!empty($comment) && isset($is_public) && (int) $is_public === 1) $o['note'] = ['label' => 'Comment', 'text' => (string) $comment];
    }
    itsm_email_apply($mail, $o);

    $mail->send();

} catch (Exception $e) {
    error_log("Mail Error: " . $e->getMessage());
}