<?php
/*
 * ============================================================================
 *  EMAIL LAYOUT (iisang itsura ng lahat ng email ng ITSM)
 * ============================================================================
 *  ANO ITO : Template ng email: logo ng Koppel, maliit na label (eyebrow),
 *            pamagat, bati, paliwanag, status pill (dati -> ngayon), listahan
 *            ng detalye, kahon ng mensahe, table ng mga item, button, footer.
 *            Table-based at inline ang style para pareho sa Outlook, Gmail at
 *            phone. Naka-embed (cid) ang logo para lumabas kahit nasa labas ng
 *            opisina ang tumatanggap. Lahat ng text ay ine-escape dito.
 *
 *  GAMIT   : require_once __DIR__ . '/email_layout.php';
 *            itsm_email_apply($mail, [
 *                'eyebrow' => 'Ticket submitted', 'tone' => 'blue',
 *                'title'   => 'IT-2612-0042', 'subtitle' => 'Printer not working',
 *                'greeting'=> 'Hello Juan,', 'intro' => ['We received your ticket.'],
 *                'status'  => ['from' => 'Pending', 'to' => 'In progress', 'tone' => 'green'],
 *                'rows'    => [['Priority', 'High'], ['Category', 'Hardware']],
 *                'note'    => ['label' => 'Description', 'text' => '...'],
 *                'table'   => ['head' => ['Item', 'Qty'], 'rows' => [['Mouse', '2']]],
 *                'button'  => ['label' => 'Open ticket', 'url' => 'https://...'],
 *                'outro'   => ['Keep this number for reference.'],
 *            ]);
 *            Opsyonal: 'preheader' (preview sa inbox), 'html' (ligtas na HTML,
 *            hal. laman ng announcement), 'note_html', 'code' (sign-in code).
 *
 *  DATA    : assets/img/Koppel.png (logo)
 *  OUTPUT  : itsm_email_html() / itsm_email_text() -> string ;
 *            itsm_email_apply() -> inilalagay sa PHPMailer (Body, AltBody, logo)
 * ============================================================================
 */
if (!function_exists('itsm_email_html')) {

    /* Kulay ayon sa tono (pill, eyebrow, button) */
    function itsm_email_tone(string $t): array
    {
        return [
            'blue'  => ['#003DA5', '#E8EFFC'],
            'green' => ['#146C43', '#E6F4EC'],
            'amber' => ['#8A4B00', '#FEF3C7'],
            'red'   => ['#B42318', '#FDECEA'],
            'slate' => ['#334155', '#EEF1F6'],
            'purple'=> ['#5B21B6', '#EDE9FE'],
        ][$t] ?? ['#003DA5', '#E8EFFC'];
    }
    function itsm_email_e($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    /* Text na may bagong linya -> <br> (escaped) */
    function itsm_email_p($v): string { return nl2br(itsm_email_e(trim((string) $v)), false); }
    /* Status -> tono (para sa purchasing / ticket status) */
    function itsm_email_status_tone(string $s): string
    {
        $s = strtolower(trim($s));
        if (preg_match('/reject|cancel|declin|fail/', $s)) return 'red';
        if (preg_match('/closed|done|resolved|complete|final|approved|received|issued|paid/', $s)) return 'green';
        if (preg_match('/pending|wait|hold|review|draft|negotiat|canvass|check/', $s)) return 'amber';
        return 'blue';
    }

    function itsm_email_html(array $o): string
    {
        $e = 'itsm_email_e';
        [$ink, $soft] = itsm_email_tone((string) ($o['tone'] ?? 'blue'));
        $font = "font-family:'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";
        $staging = strpos(__DIR__, 'staging') !== false;
        $logo = !empty($o['_cid']) ? 'cid:itsm-logo' : '';
        $pill = static function (string $label, string $tone) use ($e, $font): string {
            [$c, $b] = itsm_email_tone($tone);
            return '<span style="' . $font . 'display:inline-block;padding:4px 12px;border-radius:999px;background:' . $b . ';color:' . $c . ';font-size:13px;font-weight:600;line-height:20px;">' . $e($label) . '</span>';
        };

        $h = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
           . '<meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light"><title>' . $e($o['title'] ?? 'Koppel ITSM') . '</title></head>'
           . '<body style="margin:0;padding:0;background:#F1F5F9;">';
        // Preview text sa inbox (nakatago)
        if (!empty($o['preheader'])) $h .= '<div style="display:none;max-height:0;overflow:hidden;opacity:0;">' . $e($o['preheader']) . str_repeat('&#8203;&nbsp;', 40) . '</div>';
        $h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#F1F5F9;"><tr><td align="center" style="padding:28px 12px;">'
            . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#FFFFFF;border:1px solid #E2E8F0;border-radius:14px;overflow:hidden;">';

        // HEADER: guhit na asul + logo
        $h .= '<tr><td style="height:5px;background:#003DA5;font-size:0;line-height:0;">&nbsp;</td></tr>'
            . '<tr><td style="padding:22px 32px 18px;border-bottom:1px solid #EEF1F6;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr>'
            . '<td style="vertical-align:middle;">' . ($logo !== '' ? '<img src="' . $logo . '" width="104" height="31" alt="Koppel" style="display:block;border:0;width:104px;height:31px;">' : '<span style="' . $font . 'font-size:20px;font-weight:800;color:#003DA5;">Koppel</span>') . '</td>'
            . '<td align="right" style="vertical-align:middle;' . $font . 'font-size:12px;color:#64748B;letter-spacing:.3px;">IT System Management'
            . ($staging ? '<br><span style="display:inline-block;margin-top:4px;padding:1px 8px;border-radius:999px;background:#FFE9B8;color:#5C3B00;font-size:11px;font-weight:700;">STAGING</span>' : '') . '</td>'
            . '</tr></table></td></tr>';

        // KATAWAN
        $h .= '<tr><td style="padding:28px 32px 8px;' . $font . 'color:#101B33;">';
        if (!empty($o['eyebrow'])) $h .= '<div style="font-size:12px;font-weight:700;letter-spacing:1px;text-transform:uppercase;color:' . $ink . ';margin:0 0 8px;">' . $e($o['eyebrow']) . '</div>';
        if (!empty($o['title'])) $h .= '<h1 style="margin:0;font-size:24px;line-height:31px;font-weight:700;color:#101B33;">' . $e($o['title']) . '</h1>';
        if (!empty($o['subtitle'])) $h .= '<div style="margin:6px 0 0;font-size:16px;line-height:23px;color:#334155;">' . $e($o['subtitle']) . '</div>';

        // Status: pill, o "dati -> ngayon"
        if (!empty($o['status'])) {
            $s = $o['status'];
            $h .= '<div style="margin:16px 0 0;">';
            if (!empty($s['from'])) $h .= $pill((string) $s['from'], itsm_email_status_tone((string) $s['from'])) . '<span style="' . $font . 'display:inline-block;padding:0 8px;color:#94A3B8;font-size:15px;">&rarr;</span>';
            $h .= $pill((string) ($s['to'] ?? ''), (string) ($s['tone'] ?? itsm_email_status_tone((string) ($s['to'] ?? ''))));
            $h .= '</div>';
        }

        if (!empty($o['greeting'])) $h .= '<p style="margin:22px 0 0;font-size:15px;line-height:24px;">' . $e($o['greeting']) . '</p>';
        foreach ((array) ($o['intro'] ?? []) as $p) if (trim((string) $p) !== '') $h .= '<p style="margin:12px 0 0;font-size:15px;line-height:24px;color:#334155;">' . itsm_email_p($p) . '</p>';

        // Sign-in code (malaki, madaling kopyahin)
        if (!empty($o['code'])) $h .= '<div style="margin:22px 0 0;padding:18px;border-radius:12px;background:#F5F8FE;border:1px solid #DCE6F7;text-align:center;font-size:34px;font-weight:700;letter-spacing:10px;color:#003DA5;font-family:Consolas,Menlo,monospace;">' . $e($o['code']) . '</div>';

        // Ligtas na HTML (hal. laman ng announcement; nalinis na ng tumawag)
        if (!empty($o['html'])) $h .= '<div style="margin:18px 0 0;font-size:15px;line-height:24px;color:#1F2937;">' . $o['html'] . '</div>';

        // Detalye: label / value
        $rows = array_values(array_filter((array) ($o['rows'] ?? []), static fn($r) => is_array($r) && trim((string) ($r[1] ?? '')) !== ''));
        if ($rows) {
            $h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:22px 0 0;background:#F8FAFC;border:1px solid #E2E8F0;border-radius:12px;">';
            foreach ($rows as $i => $r) {
                $line = $i ? 'border-top:1px solid #E9EDF3;' : '';
                $h .= '<tr><td style="' . $line . 'padding:11px 16px;width:38%;vertical-align:top;' . $font . 'font-size:13px;line-height:20px;color:#64748B;">' . $e($r[0]) . '</td>'
                    . '<td style="' . $line . 'padding:11px 16px;vertical-align:top;' . $font . 'font-size:14px;line-height:20px;color:#101B33;font-weight:600;">' . itsm_email_p($r[1]) . '</td></tr>';
            }
            $h .= '</table>';
        }

        // Kahon ng mensahe (description, comment, remarks)
        foreach (isset($o['note']['text']) || isset($o['note']['html']) ? [$o['note']] : (array) ($o['notes'] ?? []) as $n) {
            $body = isset($n['html']) ? (string) $n['html'] : itsm_email_p($n['text'] ?? '');
            if (trim(strip_tags($body)) === '') continue;
            $h .= '<div style="margin:18px 0 0;padding:14px 16px;border-left:4px solid ' . $ink . ';background:' . $soft . ';border-radius:0 10px 10px 0;">'
                . (!empty($n['label']) ? '<div style="font-size:12px;font-weight:700;letter-spacing:.6px;text-transform:uppercase;color:' . $ink . ';margin:0 0 6px;">' . $e($n['label']) . '</div>' : '')
                . '<div style="font-size:14px;line-height:22px;color:#1F2937;">' . $body . '</div></div>';
        }

        // Table (hal. mga item ng LMR, mga pagbabago)
        if (!empty($o['table']['rows'])) {
            $t = $o['table'];
            if (!empty($t['label'])) $h .= '<div style="margin:22px 0 8px;font-size:13px;font-weight:700;color:#101B33;">' . $e($t['label']) . '</div>';
            $h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="' . (empty($t['label']) ? 'margin:22px 0 0;' : '') . 'border:1px solid #E2E8F0;border-radius:10px;border-collapse:separate;">';
            if (!empty($t['head'])) {
                $h .= '<tr>';
                foreach ($t['head'] as $c) $h .= '<td style="padding:9px 12px;background:#F1F5F9;' . $font . 'font-size:12px;font-weight:700;color:#475569;text-transform:uppercase;letter-spacing:.4px;">' . $e($c) . '</td>';
                $h .= '</tr>';
            }
            foreach ($t['rows'] as $r) {
                $h .= '<tr>';
                foreach ((array) $r as $c) $h .= '<td style="padding:10px 12px;border-top:1px solid #E9EDF3;vertical-align:top;' . $font . 'font-size:14px;line-height:20px;color:#101B33;">' . itsm_email_p($c) . '</td>';
                $h .= '</tr>';
            }
            $h .= '</table>';
        }

        // Button
        if (!empty($o['button']['url'])) {
            $h .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:26px 0 0;"><tr><td style="border-radius:999px;background:#003DA5;">'
                . '<a href="' . $e($o['button']['url']) . '" target="_blank" style="display:inline-block;padding:12px 26px;' . $font . 'font-size:15px;font-weight:600;color:#FFFFFF;text-decoration:none;border-radius:999px;">' . $e($o['button']['label'] ?? 'Open ITSM') . '</a>'
                . '</td></tr></table>';
        }
        foreach ((array) ($o['outro'] ?? []) as $p) if (trim((string) $p) !== '') $h .= '<p style="margin:18px 0 0;font-size:14px;line-height:22px;color:#64748B;">' . itsm_email_p($p) . '</p>';
        $h .= '<div style="height:24px;line-height:24px;font-size:0;">&nbsp;</div></td></tr>';

        // FOOTER
        $h .= '<tr><td style="padding:18px 32px 22px;background:#F8FAFC;border-top:1px solid #EEF1F6;' . $font . 'font-size:12px;line-height:19px;color:#64748B;">'
            . '<strong style="color:#334155;">Koppel IT System Management</strong><br>'
            . $e($o['footer'] ?? 'This email was sent automatically by Koppel ITSM. For help, contact the IT Department.')
            . '</td></tr>';
        $h .= '</table></td></tr></table></body></html>';
        return $h;
    }

    /* Plain text na bersyon (AltBody) */
    function itsm_email_text(array $o): string
    {
        $L = [];
        foreach (['eyebrow', 'title', 'subtitle'] as $k) if (!empty($o[$k])) $L[] = trim((string) $o[$k]);
        if (!empty($o['status'])) $L[] = 'Status: ' . (!empty($o['status']['from']) ? $o['status']['from'] . ' -> ' : '') . ($o['status']['to'] ?? '');
        $L[] = '';
        if (!empty($o['greeting'])) $L[] = $o['greeting'];
        foreach ((array) ($o['intro'] ?? []) as $p) $L[] = trim((string) $p);
        if (!empty($o['code'])) { $L[] = ''; $L[] = 'Code: ' . $o['code']; }
        if (!empty($o['html'])) { $L[] = ''; $L[] = trim(html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</li>'], "\n", (string) $o['html'])), ENT_QUOTES, 'UTF-8')); }
        foreach ((array) ($o['rows'] ?? []) as $r) if (is_array($r) && trim((string) ($r[1] ?? '')) !== '') $L[] = $r[0] . ': ' . $r[1];
        foreach (isset($o['note']['text']) || isset($o['note']['html']) ? [$o['note']] : (array) ($o['notes'] ?? []) as $n) {
            $t = isset($n['html']) ? html_entity_decode(strip_tags((string) $n['html']), ENT_QUOTES, 'UTF-8') : (string) ($n['text'] ?? '');
            if (trim($t) !== '') { $L[] = ''; $L[] = ($n['label'] ?? 'Message') . ':'; $L[] = trim($t); }
        }
        if (!empty($o['table']['rows'])) {
            $L[] = ''; if (!empty($o['table']['label'])) $L[] = $o['table']['label'] . ':';
            foreach ($o['table']['rows'] as $r) $L[] = '- ' . implode(' | ', array_map('strval', (array) $r));
        }
        if (!empty($o['button']['url'])) { $L[] = ''; $L[] = ($o['button']['label'] ?? 'Open ITSM') . ': ' . $o['button']['url']; }
        foreach ((array) ($o['outro'] ?? []) as $p) { $L[] = ''; $L[] = trim((string) $p); }
        $L[] = ''; $L[] = '-- Koppel IT System Management';
        return trim(implode("\n", $L));
    }

    /* Ilagay sa PHPMailer: HTML, plain text at naka-embed na logo */
    function itsm_email_apply($mail, array $o): void
    {
        $logo = dirname(__DIR__, 2) . '/assets/img/Koppel.png';
        if (is_file($logo)) { $mail->addEmbeddedImage($logo, 'itsm-logo', 'koppel.png', 'base64', 'image/png'); $o['_cid'] = 1; }
        $mail->isHTML(true);
        $mail->CharSet = 'UTF-8';
        $mail->Body    = itsm_email_html($o);
        $mail->AltBody = itsm_email_text($o);
    }

    /* Link sa system (para sa button). $path hal. 'admin/ticket' ; '' = home */
    function itsm_email_link(string $path = ''): string
    {
        if (!function_exists('itsm_full_url')) @include_once __DIR__ . '/portal.php';
        return function_exists('itsm_full_url') ? itsm_full_url($path) : '';
    }
}
