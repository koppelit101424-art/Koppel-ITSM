<?php
/*
 * ============================================================================
 *  MAIL CONFIG (TEMPLATE)
 * ============================================================================
 *  ANO ITO : Template ng SMTP settings para sa lahat ng email ng ITSM.
 *            Ito lang ang naka-save sa git. Ang totoong settings (may
 *            password) ay nasa "mail.php" na naka-.gitignore.
 *
 *  GAMIT   : Sa bawat server, kopyahin ito:
 *                cp mail.example.php mail.php
 *            tapos palitan ang mga "CHANGE_ME".
 *
 *  DATA    : Manual na nilalagay ng admin ng server.
 *            Ang password ay Gmail APP PASSWORD (16 characters),
 *            hindi ang normal na Gmail password.
 *
 *  OUTPUT  : Nagre-return ng array. Binabasa ito ng
 *            shared/helpers/mailer.php  ->  itsm_mailer()
 * ============================================================================
 */

return [
    'host'       => 'smtp.gmail.com',   // SMTP server
    'port'       => 587,                // 587 = STARTTLS
    'encryption' => 'tls',              // 'tls' o 'ssl'
    'username'   => 'CHANGE_ME',        // email account na pang-login sa SMTP
    'password'   => 'CHANGE_ME',        // Gmail app password
    'from_email' => 'CHANGE_ME',        // email na lalabas sa "From"
    'from_name'  => 'IT Support',       // pangalan na lalabas sa "From"
];
