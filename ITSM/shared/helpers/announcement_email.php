<?php
/*
 * ============================================================================
 *  EMAIL NG BAGONG ANNOUNCEMENT
 * ============================================================================
 *  ANO ITO : Nagpapadala ng email sa lahat ng aktibong user na may totoong
 *            email kapag may bagong announcement (hindi kapag edit).
 *              - BCC, 50 bawat email: hindi nakikita ng isa't isa ang address
 *              - ipinapadala PAGKATAPOS sumagot ang server: hindi naghihintay
 *                ang nag-post
 *              - hindi kasama: nag-post, N/A / maling email, at ang pekeng
 *                @staging.invalid ng staging
 *  GAMIT   : $to = ann_email_to($conn, $uid);        // ['admin' => [...], 'user' => [...]]
 *            ann_email_send($to, ['id' => 5, 'title' => '', 'body' => html, 'note' => '', 'category' => 'General',
 *                                 'by' => 'Juan', 'poll' => '', 'files' => 0]);
 *  DATA    : user_tb (is_active = 1) ; mailer.php (SMTP)
 *  OUTPUT  : [naipadala, pumalya] na bilang ng tatanggap. Bawat email ay nasa
 *            System Logs (email_sent / email_failed). Hindi nagta-throw.
 * ============================================================================
 */
require_once __DIR__ . '/mailer.php';

const ANN_EMAIL_BATCH = 50;
/* Laging IP: ang portal.koppel-itsm.local ay hindi nabubuksan sa lahat ng computer */
const ANN_EMAIL_HOST  = 'http://115.88.1.63';

function ann_email_to(mysqli $conn, int $posterId): array
{
    $out  = ['admin' => [], 'user' => []];
    $mine = '';
    $seen = [];
    $r = $conn->query("SELECT user_id, email, user_type FROM user_tb WHERE is_active = 1 AND email LIKE '%@%'
                       ORDER BY (user_type IN ('admin', 'agent', 'manager')) DESC, user_id");
    $rows = $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
    foreach ($rows as $u) if ((int) $u['user_id'] === $posterId) $mine = strtolower(trim((string) $u['email']));
    foreach ($rows as $u) {
        $m = strtolower(trim((string) $u['email']));
        if ($m === $mine || isset($seen[$m]) || !filter_var($m, FILTER_VALIDATE_EMAIL) || preg_match('/\.(invalid|test|example|localhost)$/', $m)) continue;
        $seen[$m] = 1;
        $out[itsm_portal_of($u['user_type'])][] = $m;
    }
    return $out;
}

function ann_email_count(array $to): int { return count($to['admin']) + count($to['user']); }

/* HTML ng email. Ang body ay malinis na (an_clean_html); tinatanggal pa ang mga attribute maliban sa href */
function ann_email_html(array $a, string $link): string
{
    $h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $body = strip_tags((string) $a['body'], '<p><br><strong><em><u><s><mark><h3><h4><ul><ol><li><blockquote><a><hr>');
    $body = preg_replace_callback('~<([a-z0-9]+)(\s[^>]*)?>~i', static function ($m) {
        if (strtolower($m[1]) !== 'a') return '<' . $m[1] . '>';
        return preg_match('~\shref="((?:https?://|mailto:)[^"<>]*)"~i', $m[2] ?? '', $x) ? '<a href="' . $x[1] . '" style="color:#003DA5">' : '<a>';
    }, $body);
    $extra = [];
    if ($a['poll'] !== '') $extra[] = '<b>Poll:</b> ' . $h($a['poll']) . ' Open the announcement to vote.';
    if ($a['files'] > 0)   $extra[] = $a['files'] === 1 ? '1 attached file. Open the announcement to see it.' : $a['files'] . ' attached files. Open the announcement to see them.';
    $p = 'font-family:Arial,Helvetica,sans-serif;';
    return '<!doctype html><html lang="en"><body style="margin:0;padding:24px 12px;background:#eef1f6">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center">'
        . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#ffffff">'
        . '<tr><td style="' . $p . 'padding:20px 28px;background:#003DA5;color:#ffffff"><b style="font-size:20px">Koppel</b><br><span style="font-size:14px">IT System Management</span></td></tr>'
        . '<tr><td style="' . $p . 'padding:28px;color:#101B33;font-size:15px;line-height:1.6">'
        . '<p style="margin:0 0 6px;color:#52607A;font-size:14px">' . $h($a['category']) . ' announcement from ' . $h($a['by']) . '</p>'
        . '<h1 style="margin:0 0 18px;font-size:22px;line-height:1.3;color:#101B33">' . $h($a['title']) . '</h1>'
        . $body
        . ($a['note'] !== '' ? '<p style="margin:18px 0 0;padding:12px 14px;background:#F1F5FC"><b>Note:</b> ' . $h($a['note']) . '</p>' : '')
        . ($extra ? '<p style="margin:18px 0 0">' . implode('<br>', $extra) . '</p>' : '')
        . '<p style="margin:26px 0 0"><a href="' . $h($link) . '" style="display:inline-block;padding:12px 24px;background:#003DA5;color:#ffffff;text-decoration:none;font-weight:bold">Open the announcement</a></p>'
        . '</td></tr><tr><td style="' . $p . 'padding:16px 28px;border-top:1px solid #dde3ee;color:#52607A;font-size:13px">You received this because you have a Koppel ITSM account. Please do not reply to this email.</td></tr>'
        . '</table></td></tr></table></body></html>';
}

function ann_email_send(array $to, array $a): array
{
    $sent = $failed = 0;
    $mail = null;
    $stg  = strpos(__DIR__, 'staging') !== false ? '[Staging] ' : '';
    foreach ($to as $portal => $list) {
        $link = ANN_EMAIL_HOST . itsm_url("$portal/announcements") . '?ann=' . (int) $a['id'];
        foreach (array_chunk($list, ANN_EMAIL_BATCH) as $chunk) {
            try {
                if (!$mail) {
                    $mail = itsm_mailer('Koppel ITSM');
                    $mail->CharSet = 'UTF-8';
                    $mail->Timeout = 30;
                    $mail->SMTPKeepAlive = true;
                    $mail->isHTML(true);
                }
                $mail->clearAllRecipients();
                $mail->addAddress($mail->From, 'Koppel ITSM');                 // nasa "To"; ang mga user ay BCC
                foreach ($chunk as $m) $mail->addBCC($m);
                $mail->Subject = $stg . 'Announcement: ' . preg_replace('/[\r\n]+/', ' ', (string) $a['title']);
                $mail->Body    = ann_email_html($a, $link);
                $mail->AltBody = trim($a['title'] . "\n\n" . html_entity_decode(strip_tags(preg_replace('~</(p|li|h3|h4|blockquote)>|<br>~', "\n", $a['body'])), ENT_QUOTES, 'UTF-8')
                               . ($a['note'] !== '' ? "\nNote: " . $a['note'] : '') . "\n\nOpen the announcement: " . $link);
                $mail->send();
                $sent += count($chunk);
            } catch (Throwable $e) {                                            // nasa System Logs na; tuloy ang ibang batch
                $failed += count($chunk);
                if (!$mail && function_exists('log_system')) log_system('error', 'email_failed', 'Announcement email failed: ' . $e->getMessage(), ['announcement_id' => (int) $a['id']], 'email');
                if ($mail) { try { $mail->smtpClose(); } catch (Throwable $x) {} }
            }
        }
    }
    if ($mail) { try { $mail->smtpClose(); } catch (Throwable $x) {} }
    return [$sent, $failed];
}
