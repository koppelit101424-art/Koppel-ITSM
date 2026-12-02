<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// Mailer helper: iisang SMTP setup para sa lahat ng email (shared/helpers/mailer.php)
require_once __DIR__ . '/../../../shared/helpers/mailer.php';

if (!isset($conn, $lmr_no, $user_id, $validItems)) {
    return;
}

/* =========================================
   GET USER DETAILS
========================================= */
$stmt = $conn->prepare("
    SELECT fullname, email, department, company
    FROM user_tb
    WHERE user_id = ?
");
$stmt->bind_param("i", $user_id);
$stmt->execute();

$user = $stmt->get_result()->fetch_assoc();

if (!$user) {
    return;
}

$fullname   = $user['fullname'];
$userEmail  = $user['email'];
$department = $user['department'];
$company    = $user['company'];

/* =========================================
   EMAIL (itsura: shared/helpers/email_layout.php; ine-escape doon ang text)
========================================= */
require_once __DIR__ . '/../../../shared/helpers/email_layout.php';
$emailOpts = [
    'preheader' => "Your IT LMR $lmr_no was submitted and is pending for processing.",
    'eyebrow'   => 'LMR submitted',
    'title'     => (string) $lmr_no,
    'status'    => ['to' => 'Pending'],
    'greeting'  => 'Hello ' . $fullname . ',',
    'intro'     => ['Your material request was submitted successfully. It is now pending for processing.'],
    'rows'      => [
        ['Submitted', date('M j, Y g:i A')],
        ['Requestor', $fullname],
        ['Department', $department],
        ['Company', $company],
    ],
    'table'     => [
        'label' => count($validItems) . ' item' . (count($validItems) === 1 ? '' : 's'),
        'head'  => ['Item', 'Description', 'Qty', 'Needed'],
        'rows'  => array_map(static fn($it) => [(string) ($it['item'] ?? ''), (string) ($it['desc'] ?? ''), trim(($it['qty'] ?? '') . ' ' . ($it['uom'] ?? '')), (string) ($it['date_needed'] ?? '')], $validItems),
    ],
    'button'    => ['label' => 'Open ITSM', 'url' => itsm_email_link('login')],
    'outro'     => ['Regards,' . "\n" . 'IT Support Team'],
];

/* =========================================
   SEND EMAIL
========================================= */
try {

    // SMTP login at "From" ay galing sa shared/config/mail.php
    $mail = itsm_mailer();



    // REQUESTOR
    $mail->addAddress($userEmail, $fullname);

    // IT GROUP
    $mail->addCC('itticketing@koppel.ph','itsupervisor@koppel.ph');

    $mail->Subject = "LMR Request Submitted - {$lmr_no}";
    itsm_email_apply($mail, $emailOpts);

    $mail->send();

} catch (Exception $e) {

    error_log("LMR Email Error: " . $e->getMessage());

}
?>