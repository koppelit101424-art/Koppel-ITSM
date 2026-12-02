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
    if ($a['poll'] !== '') $extra[] = 'Poll: ' . $a['poll'] . ' Open the announcement to vote.';
    if ($a['files'] > 0)   $extra[] = $a['files'] === 1 ? '1 attached file. Open the announcement to see it.' : $a['files'] . ' attached files. Open the announcement to see them.';
    // Itsura: shared/helpers/email_layout.php (logo: naka-embed sa ann_email_send)
    require_once __DIR__ . '/email_layout.php';
    $tone = ['important' => 'red', 'event' => 'purple', 'maintenance' => 'amber'][strtolower((string) $a['category'])] ?? 'blue';
    return itsm_email_html([
        '_cid'      => 1,
        'preheader' => ucfirst((string) $a['category']) . ' announcement from ' . $a['by'],
        'eyebrow'   => ucfirst((string) $a['category']) . ' announcement',
        'tone'      => $tone,
        'title'     => (string) $a['title'],
        'subtitle'  => 'Posted by ' . $a['by'],
        'html'      => $body,
        'notes'     => array_values(array_filter([
            $a['note'] !== '' ? ['label' => 'Note', 'text' => (string) $a['note']] : null,
            $extra ? ['label' => 'More in the post', 'text' => implode("\n", $extra)] : null,
        ])),
        'button'    => ['label' => 'Open the announcement', 'url' => $link],
        'footer'    => 'You received this because you have a Koppel ITSM account. Please do not reply to this email.',
    ]);
}

/*
 * Ipadala sa lahat (BCC, naka-batch). Kapag may maling address sa isang batch,
 * naipapadala pa rin sa iba (PHPMailer), kaya ang maling address lang ang
 * binibilang na hindi naipadala. Isang buod na log sa dulo (hindi bawat batch).
 * OUTPUT: [naipadala, hindi naipadala, [maling address, ...]]
 */
function ann_email_send(array $to, array $a): array
{
    $sent = $failed = 0;
    $bad  = [];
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
                    if (property_exists($mail, 'itsmQuiet')) $mail->itsmQuiet = true;   // buod na log lang (sa ibaba)
                    $logo = dirname(__DIR__, 2) . '/assets/img/Koppel.png';                // logo sa header (cid:itsm-logo)
                    if (is_file($logo)) $mail->addEmbeddedImage($logo, 'itsm-logo', 'koppel.png', 'base64', 'image/png');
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
            } catch (Throwable $e) {
                $msg = $e->getMessage();
                // "The following recipients failed: a@x: No such recipient ..." -> naipadala sa iba sa batch
                if (stripos($msg, 'recipients failed') !== false && preg_match_all('/[A-Z0-9._%+\'-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $msg, $mm)) {
                    $miss = array_values(array_intersect(array_map('strtolower', $chunk), array_map('strtolower', $mm[0])));
                    if ($miss && count($miss) < count($chunk)) { $bad = array_merge($bad, $miss); $failed += count($miss); $sent += count($chunk) - count($miss); continue; }
                }
                $failed += count($chunk);                                       // buong batch (hal. walang koneksyon)
                $bad[] = 'batch of ' . count($chunk) . ': ' . mb_substr($msg, 0, 200);
                if ($mail) { try { $mail->smtpClose(); } catch (Throwable $x) {} }
            }
        }
    }
    if ($mail) { try { $mail->smtpClose(); } catch (Throwable $x) {} }
    // Isang buod sa System Logs
    if (function_exists('log_system')) {
        $subj = 'Announcement: ' . preg_replace('/[\r\n]+/', ' ', (string) $a['title']);
        if (!$bad) log_system('success', 'email_sent', "Email sent: $subj (to $sent people)", ['announcement_id' => (int) $a['id'], 'sent' => $sent], 'email');
        else log_system($sent ? 'warning' : 'error', 'email_failed', "Email sent: $subj (to $sent people). Not delivered to $failed: " . implode(', ', array_slice($bad, 0, 30)),
                        ['announcement_id' => (int) $a['id'], 'sent' => $sent, 'failed' => $failed, 'not_delivered' => $bad], 'email');
    }
    return [$sent, $failed, $bad];
}
