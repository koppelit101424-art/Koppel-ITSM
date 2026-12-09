<?php
/*
 * ============================================================================
 *  ITSURA NG LOGIN, FORGOT AT RESET PASSWORD (iisang layout)
 * ============================================================================
 *  ANO ITO : Kaliwa: Koppel logo at pangalan ng system. Kanan: ang form.
 *  GAMIT   : auth_page_start('Sign in');  ...form...  auth_page_end();
 *  DATA    : shared/helpers/portal.php (itsm_url)
 *  OUTPUT  : HTML. CSS: assets/css/auth.css ; galaw: assets/js/auth.js
 * ============================================================================
 */
function auth_h($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }

/* Mensahe sa itaas ng form. $kind: error | info | ok */
function auth_note(string $text, string $kind = 'error'): void
{
    if ($text === '') return;
    echo '<p class="au-note is-' . $kind . '" id="auNote" role="' . ($kind === 'error' ? 'alert' : 'status') . '">' . auth_h($text) . '</p>';
}

/* STAGING: may email na hindi ipinadala (dummy, shared/helpers/mailer.php) -> paalala */
function itsm_dummy_mail_note(): void
{
    if (!class_exists('ItsmMailer', false) || !ItsmMailer::$itsmDummy) return;
    foreach (ItsmMailer::$itsmDummy as $m) {
        echo '<p class="au-note is-info" role="status">Staging: dummy email only, nothing was sent. To: ' . auth_h($m['to']) . ($m['subject'] !== '' ? ' · ' . auth_h($m['subject']) : '') . '</p>';
    }
}

/* Password field na may Show / Hide at babala ng Caps Lock */
function auth_password(string $id, string $label, string $autocomplete, string $link = '', bool $bad = false): void
{
    echo '<div class="au-field"><div class="au-row"><label for="' . $id . '">' . auth_h($label) . '</label>' . $link . '</div>'
       . '<div class="au-pass"><input type="password" id="' . $id . '" name="' . $id . '" autocomplete="' . $autocomplete . '" required maxlength="200"'
       . ' aria-describedby="' . $id . 'Caps' . ($bad ? ' auNote' : '') . '"' . ($bad ? ' aria-invalid="true"' : '') . '>'
       . '<button type="button" class="au-show" data-show="' . $id . '" aria-label="Show password" aria-pressed="false">Show</button></div>'
       . '<p class="au-caps" id="' . $id . 'Caps" role="status" hidden>Caps Lock is on</p></div>';
}

function auth_page_start(string $title): void
{
    header('Cache-Control: no-store');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#003DA5">
<title><?= auth_h($title) ?> - Koppel ITSM</title>
<link rel="icon" type="image/x-icon" href="<?= itsm_url('assets/img/Koppel_bip.ico') ?>">
<link rel="preload" href="<?= itsm_url('assets/vendor/hanken-grotesk/hanken_grotesk.woff2') ?>" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= itsm_url('assets/css/auth.css') ?>">
</head>
<body>
<div class="au">
    <aside class="au-brand">
        <div class="au-id">
            <img class="au-logo" src="<?= itsm_url('assets/img/Koppel.png') ?>" alt="Koppel" width="539" height="159">
            <p class="au-name">IT System Management</p>
        </div>
    </aside>
    <main class="au-main">
        <div class="au-box">
    <?php
}

function auth_page_end(): void
{
    ?>
        </div>
        <?php if (strpos(__DIR__, 'staging') !== false): ?><p class="au-foot"><span class="au-stg">Staging</span></p><?php endif; ?>
    </main>
</div>
<script src="<?= itsm_url('assets/js/auth.js') ?>"></script>
</body>
</html>
    <?php
}
