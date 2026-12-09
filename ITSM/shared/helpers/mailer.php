<?php
/*
 * ============================================================================
 *  MAILER HELPER
 * ============================================================================
 *  ANO ITO : Iisang lugar kung saan sine-setup ang PHPMailer (SMTP host,
 *            login, "From"). Dati, kinokopya ang setup na ito sa 9 na file.
 *
 *  GAMIT   : require_once __DIR__ . '/<path>/shared/helpers/mailer.php';
 *
 *            $mail = itsm_mailer();              // "From" = IT Support
 *            $mail = itsm_mailer('Koppel ITSM'); // ibang "From" name
 *
 *            $mail->addAddress($email, $name);
 *            $mail->isHTML(true);
 *            $mail->Subject = '...';
 *            $mail->Body    = '...';
 *            $mail->send();
 *
 *  DATA    : Mail settings (host, port, username, password, from). Hinahanap sa:
 *              1. /var/www/koppel-itsm-config/<env>/mail.php  (labas ng web folder)
 *              2. shared/config/mail.php                      (kung wala ang #1)
 *            Library: ITSM/PHPMailer/
 *
 *  OUTPUT  : PHPMailer object na naka-configure na. Recipient, subject at
 *            body na lang ang idadagdag ng tumatawag.
 *            Kapag wala o kulang ang mail.php, magta-throw ito ng
 *            PHPMailer\PHPMailer\Exception (nasasalo ng mga try/catch ng
 *            mga email file, kaya hindi masisira ang page).
 * ============================================================================
 */

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/../../PHPMailer/Exception.php';
require_once __DIR__ . '/../../PHPMailer/PHPMailer.php';
require_once __DIR__ . '/../../PHPMailer/SMTP.php';
require_once __DIR__ . '/config_path.php';

/*
 * ============================================================================
 *  ItsmMailer  (PHPMailer na may log)
 * ============================================================================
 *  ANO ITO : PHPMailer na nagre-record sa SYSTEM LOGS tuwing may email na
 *            naipadala o pumalya. Dahil lahat ng email ay dumadaan sa
 *            itsm_mailer(), abot nito ang lahat ng email ng system.
 *  GAMIT   : Hindi direktang tinatawag; ito ang ibinabalik ng itsm_mailer().
 *  DATA    : Recipient at subject ng email; error ng PHPMailer kapag pumalya.
 *  OUTPUT  : System log na "email_sent" (success) o "email_failed" (error).
 *            Pareho pa rin ang balik / exception ng send(), gaya ng dati.
 * ============================================================================
 */
if (!class_exists('ItsmMailer')) {

    class ItsmMailer extends PHPMailer
    {
        /* true = huwag mag-log dito (hal. announcement: isang buod na log lang) */
        public bool $itsmQuiet = false;

        /* STAGING: walang totoong email (dummy lang) -> listahan para sa toast / note */
        public static array $itsmDummy = [];

        public function send()
        {
            if (itsm_mail_is_dummy()) return $this->itsmDummySend();
            if ($this->itsmQuiet) return parent::send();
            $to = implode(', ', array_column($this->getToAddresses(), 0));

            try {
                $sent = parent::send();
            } catch (\Throwable $e) {
                log_system('error', 'email_failed', 'Email failed: ' . $this->Subject . ' — ' . $e->getMessage(),
                    ['to' => $to, 'subject' => $this->Subject], 'email');
                throw $e;
            }

            if ($sent) {
                log_system('success', 'email_sent', 'Email sent: ' . $this->Subject,
                    ['to' => $to, 'subject' => $this->Subject], 'email');
            } else {
                log_system('error', 'email_failed', 'Email failed: ' . $this->Subject . ' — ' . $this->ErrorInfo,
                    ['to' => $to, 'subject' => $this->Subject], 'email');
            }

            return $sent;
        }

        /*
         * STAGING: hindi ipinapadala ang email (para hindi ma-email ang totoong users).
         * Nire-record sa system log at ipinapakita bilang toast:
         *   AJAX       -> header X-ITSM-Dummy-Mail (assets/js/toast.js)
         *   ibang page -> $_SESSION['itsm_dummy_mail'] (admin/user index.php)
         *   login page -> itsm_dummy_mail_note() (shared/auth/layout.php)
         */
        private function itsmDummySend(): bool
        {
            $to   = implode(', ', array_column($this->getToAddresses(), 0));
            $bcc  = count($this->getBccAddresses());
            $item = ['id' => bin2hex(random_bytes(4)), 'to' => $to . ($bcc ? ' + ' . $bcc . ' BCC' : ''), 'subject' => (string) $this->Subject];
            self::$itsmDummy[] = $item;
            if (function_exists('log_system')) {
                log_system('info', 'email_dummy', 'Staging: email NOT sent (dummy): ' . $this->Subject, ['to' => $item['to'], 'subject' => $this->Subject], 'email');
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION['itsm_dummy_mail'] = array_slice(array_merge($_SESSION['itsm_dummy_mail'] ?? [], [$item]), -10);
            }
            if (!headers_sent()) {
                header('X-ITSM-Dummy-Mail: ' . rawurlencode(json_encode(array_slice(self::$itsmDummy, -5))));
            }
            return true;
        }
    }
}

if (!function_exists('itsm_mail_is_dummy')) {
    /* Staging = dummy email (walang totoong padala). Production = totoong email. */
    function itsm_mail_is_dummy(): bool
    {
        return strpos(__DIR__, 'staging') !== false;
    }
}

if (!function_exists('itsm_mailer')) {

    /**
     * Gumawa ng PHPMailer na naka-setup na ang SMTP at "From".
     *
     * @param  string|null $fromName  Pangalan sa "From". Kapag null, gagamitin
     *                                ang 'from_name' sa mail.php.
     * @return PHPMailer              Handa nang lagyan ng recipient at laman.
     * @throws Exception              Kapag wala o kulang ang mail.php.
     */
    function itsm_mailer(?string $fromName = null): PHPMailer
    {
        // Unahin ang file sa labas ng web folder; kung wala, ang lokal na kopya
        $configFile = itsm_config_file('mail.php')
            ?? __DIR__ . '/../config/mail.php';

        if (!is_file($configFile)) {
            throw new Exception(
                'Mail config not found. Copy shared/config/mail.example.php to mail.php.'
            );
        }

        $config = require $configFile;

        foreach (['host', 'port', 'username', 'password', 'from_email'] as $key) {
            if (empty($config[$key]) || $config[$key] === 'CHANGE_ME') {
                throw new Exception("Mail config is missing: {$key}");
            }
        }

        $mail = new ItsmMailer(true);   // PHPMailer + system log ng bawat send()

        // SMTP login
        $mail->isSMTP();
        $mail->Host       = $config['host'];
        $mail->SMTPAuth   = true;
        $mail->Username   = $config['username'];
        $mail->Password   = $config['password'];
        $mail->SMTPSecure = $config['encryption'] ?? 'tls';
        $mail->Port       = (int) $config['port'];

        // Sender
        $mail->setFrom(
            $config['from_email'],
            $fromName ?? ($config['from_name'] ?? 'IT Support')
        );

        return $mail;
    }
}
