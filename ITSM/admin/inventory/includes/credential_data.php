<?php
/*
 * ============================================================================
 *  CREDENTIALS - DATA, CATEGORY AT HTML NG ROW
 * ============================================================================
 *  ANO ITO : Mga function ng Credentials page:
 *              cred_schema()     -> nagdadagdag ng `category` column (isang
 *                                   beses) at hinuhulaan ang category ng
 *                                   lumang data (puwedeng palitan sa Edit)
 *              cred_categories() -> listahan ng category (+ icon at kulay)
 *              cred_link()       -> URL na puwedeng i-click (http/https lang)
 *              cred_row_html()   -> <tr> ng table (WALANG password sa HTML;
 *                                   kinukuha lang kapag pinindot ang 👁 / ⧉)
 *
 *  GAMIT   : require_once __DIR__ . '/credential_data.php';
 *            cred_schema($conn);
 *            echo cred_row_html($row, $isAdmin);
 *
 *  DATA    : credential_tb (+ user_tb para sa pangalan ng nag-update)
 *
 *  OUTPUT  : Mga function lang.
 * ============================================================================
 */

if (!function_exists('cred_schema')) {

    /*
     * ------------------------------------------------------------------------
     *  cred_categories()  -> pangalan => [icon, kulay]
     * ------------------------------------------------------------------------
     *  ANO ITO : Ang mga pagpipiliang category (sa form at sa mga chip).
     *            Ang '' ay "Uncategorized".
     * ------------------------------------------------------------------------
     */
    function cred_categories(): array
    {
        return [
            'Firewall'     => ['bi-shield-lock',    'red'],
            'Network'      => ['bi-wifi',           'teal'],
            'Telephony'    => ['bi-telephone',      'cyan'],
            'CCTV / NVR'   => ['bi-camera-video',   'purple'],
            'Printer'      => ['bi-printer',        'slate'],
            'Server'       => ['bi-hdd-stack',      'navy'],
            'SAP'          => ['bi-building',       'blue'],
            'Email'        => ['bi-envelope',       'amber'],
            'Website'      => ['bi-globe2',         'green'],
            'Cloud & Apps' => ['bi-cloud',          'indigo'],
            'Other'        => ['bi-key',            'gray'],
        ];
    }

    /* Category ng isang credential: [pangalan, icon, kulay] */
    function cred_category_info(string $cat): array
    {
        $all = cred_categories();
        return isset($all[$cat]) ? [$cat, $all[$cat][0], $all[$cat][1]] : ['Uncategorized', 'bi-question-circle', 'gray'];
    }

    /*
     * ------------------------------------------------------------------------
     *  cred_guess_category()  -> hula ng category mula sa pangalan
     * ------------------------------------------------------------------------
     *  ANO ITO : Para lang sa LUMANG data (isang beses, pagkadagdag ng
     *            column). Nauuna ang mas tiyak na tuntunin (hal. "EMAIL
     *            Server" = Email, hindi Server). Walang tugma = '' .
     * ------------------------------------------------------------------------
     */
    function cred_guess_category(string $system, string $desc): string
    {
        $t = strtolower($system . ' ' . $desc);
        $rules = [
            'Firewall'     => '/firewall/',
            'CCTV / NVR'   => '/\bnvr\b|cctv|dmss/',
            'Printer'      => '/printer/',
            'SAP'          => '/\bsap\b/',
            'Telephony'    => '/\bpbx\b|yeastar/',
            'Email'        => '/e-?mail|gmail|mxroute|mailer/',
            'Website'      => '/website|wordpress|cpanel|shopify|cloudflare|\bdns\b/',
            'Network'      => '/\bap \d|\bap\b|omada|igate|mrtg|uptime/',
            'Server'       => '/server|\bnas\b|backup|\brdp\b|\bftp\b|active directory/',
            'Cloud & Apps' => '/digital ocean|trend micro|etaprise|jibble|itsm|github|solus|spreadsheet|warranty|c4c/',
        ];
        foreach ($rules as $cat => $re) {
            if (preg_match($re, $t)) {
                return $cat;
            }
        }
        return '';
    }

    /*
     * ------------------------------------------------------------------------
     *  cred_schema()  -> siguraduhing may `category` column
     * ------------------------------------------------------------------------
     *  ANO ITO : Dagdag lang (walang binubura). Ang hula ng category ay
     *            ginagawa NANG ISANG BESES lang, pagkadagdag ng column, para
     *            hindi mapalitan ang category na pinili ng user.
     *  OUTPUT  : true kapag may column (false = wala pang category ang page)
     * ------------------------------------------------------------------------
     */
    function cred_schema(mysqli $conn): bool
    {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        $has = static function () use ($conn): bool {
            $r = $conn->query("SHOW COLUMNS FROM `credential_tb` LIKE 'category'");
            return $r && $r->num_rows > 0;
        };
        if ($has()) {
            return $ok = true;
        }
        if (!$conn->query("ALTER TABLE `credential_tb` ADD COLUMN `category` VARCHAR(50) NOT NULL DEFAULT '' AFTER `system`")) {
            if (function_exists('log_system')) {
                log_system('error', 'cred_schema', 'Could not add credential_tb.category: ' . $conn->error, [], 'inventory', true);
            }
            return $ok = false;
        }
        // Hula para sa lumang data (isang beses lang)
        $res = $conn->query("SELECT cred_id, `system`, description FROM credential_tb WHERE category = ''");
        $st  = $conn->prepare('UPDATE credential_tb SET category = ? WHERE cred_id = ?');
        while ($res && $st && $r = $res->fetch_assoc()) {
            $cat = cred_guess_category((string) $r['system'], (string) $r['description']);
            if ($cat === '') continue;
            $id = (int) $r['cred_id'];
            $st->bind_param('si', $cat, $id);
            $st->execute();
        }
        if ($st) $st->close();
        return $ok = $has();
    }

    /*
     * ------------------------------------------------------------------------
     *  cred_link()  -> [url na puwedeng i-click | null, text na ipapakita]
     * ------------------------------------------------------------------------
     *  ANO ITO : http:// o https:// lang ang nagiging link (walang
     *            "javascript:" at walang hinuhulaang scheme). Ang IP, "gmail.com",
     *            "SAP B1 APPLICATION" at iba pa ay text na puwedeng kopyahin.
     * ------------------------------------------------------------------------
     */
    function cred_link(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '' || strtolower($raw) === 'n/a') {
            return [null, ''];
        }
        if (preg_match('~^https?://~i', $raw) && filter_var($raw, FILTER_VALIDATE_URL)) {
            $host = (string) parse_url($raw, PHP_URL_HOST);
            $port = parse_url($raw, PHP_URL_PORT);
            return [$raw, $host . ($port ? ':' . $port : '')];
        }
        return [null, $raw];
    }

    /* Pinagsamang SQL ng table (pinakabagong pangalan ng nag-update) */
    function cred_select_sql(): string
    {
        return "SELECT c.*, u.fullname AS updater_name
                FROM credential_tb c
                LEFT JOIN user_tb u ON u.user_id = c.updated_by";
    }

    /*
     * ------------------------------------------------------------------------
     *  cred_row_html()  -> isang <tr>
     * ------------------------------------------------------------------------
     *  ANO ITO : Mga column (dapat kapareho ng <thead> sa creds_table.php):
     *              0 ID (nakatago) | 1 System | 2 Category | 3 Username |
     *              4 Password | 5 Link / Host | 6 Recovery Email |
     *              7 Last Updated | 8 ⋮ | 9 search text (nakatago)
 *            inv-xcol (Username, Password, Recovery Email) = Expand lang
     *            data-* ng <tr>: para sa filter ng JS (category, updated_by,
     *            updated (unix), has-link, has-recovery, has-remarks).
     *  OUTPUT  : HTML string
     * ------------------------------------------------------------------------
     */
    function cred_row_html(array $r, bool $isAdmin): string
    {
        $e = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8', false);
        $id      = (int) $r['cred_id'];
        $system  = trim((string) $r['system']);
        $desc    = trim((string) $r['description']);
        $user    = trim((string) $r['username']);
        $rec     = trim((string) $r['recovery_email']);
        $remarks = trim((string) ($r['remarks'] ?? ''));
        [$catName, $catIcon, $catTone] = cred_category_info(trim((string) ($r['category'] ?? '')));
        [$href, $linkText] = cred_link((string) $r['url_link']);
        $ts      = strtotime((string) $r['date_updated']) ?: 0;
        $by      = trim((string) ($r['updater_name'] ?? '')) ?: 'Unknown';
        $hasPw   = (string) $r['password'] !== '';

        $copy = static fn(string $value, string $what) =>
            '<button type="button" class="cred-ico cred-copy-text" data-copy="' . $e($value) . '" data-what="' . $e($what) . '"'
            . ' title="Copy ' . $e(strtolower($what)) . '" aria-label="Copy ' . $e(strtolower($what)) . '"><i class="bi bi-copy"></i></button>';

        $h  = '<tr class="cred-row" data-id="' . $id . '" data-system="' . $e($system) . '"'
            . ' data-category="' . $e($catName) . '" data-by="' . $e($by) . '" data-updated="' . $ts . '"'
            . ' data-has-link="' . ($linkText !== '' ? 1 : 0) . '" data-has-recovery="' . ($rec !== '' ? 1 : 0) . '"'
            . ' data-has-remarks="' . ($remarks !== '' ? 1 : 0) . '"' . ($href ? ' data-href="' . $e($href) . '"' : '') . '>';

        // 0 ID
        $h .= '<td>' . $id . '</td>';

        // 1 System + description (+ remarks icon)
        $h .= '<td data-order="' . $e(strtolower($system)) . '"><div class="cred-sys">'
            . '<span class="cred-avatar cred-tone-' . $catTone . '" aria-hidden="true"><i class="bi ' . $catIcon . '"></i></span>'
            . '<span class="cred-sys-text"><span class="cred-name">' . $e($system) . '</span>'
            . ($desc !== '' && strcasecmp($desc, $system) !== 0 ? '<span class="cred-desc" title="' . $e($desc) . '">' . $e($desc) . '</span>' : '')
            . '</span>'
            . ($remarks !== '' ? '<i class="bi bi-sticky cred-remarks" title="' . $e($remarks) . '" aria-label="Remarks: ' . $e($remarks) . '"></i>' : '')
            . '</div></td>';

        // 2 Category
        $h .= '<td data-order="' . $e($catName === 'Uncategorized' ? 'zzz' : strtolower($catName)) . '">'
            . '<span class="cred-cat cred-tone-' . $catTone . '">' . $e($catName) . '</span></td>';

        // 3 Username
        $h .= '<td class="inv-xcol" data-order="' . $e(strtolower($user)) . '">' . ($user !== ''
            ? '<div class="cred-field"><span class="cred-mono cred-clip" title="' . $e($user) . '">' . $e($user) . '</span>' . $copy($user, 'Username') . '</div>'
            : '<span class="cred-none">—</span>') . '</td>';

        // 4 Password (kinukuha lang sa server kapag pinindot)
        $h .= '<td class="inv-xcol">' . ($hasPw
            ? '<div class="cred-field cred-pw"><span class="cred-mono cred-pw-value" aria-live="polite">••••••••</span>'
              . '<button type="button" data-perm="creds.reveal" class="cred-ico cred-reveal" title="Show password" aria-label="Show password"><i class="bi bi-eye"></i></button>'
              . '<button type="button" data-perm="creds.reveal" class="cred-ico cred-copy-pw" title="Copy password" aria-label="Copy password"><i class="bi bi-copy"></i></button></div>'
            : '<span class="cred-none">—</span>') . '</td>';

        // 5 Link / Host
        $h .= '<td data-order="' . $e(strtolower($linkText)) . '">';
        if ($href) {
            $h .= '<div class="cred-field"><a href="' . $e($href) . '" target="_blank" rel="noopener noreferrer" class="cred-link cred-clip" title="' . $e($href) . '">'
                . '<i class="bi bi-box-arrow-up-right"></i>' . $e($linkText) . '</a>' . $copy($href, 'Link') . '</div>';
        } elseif ($linkText !== '') {
            $h .= '<div class="cred-field"><span class="cred-mono cred-clip cred-host" title="' . $e($linkText) . '">' . $e($linkText) . '</span>' . $copy($linkText, 'Host') . '</div>';
        } else {
            $h .= '<span class="cred-none">—</span>';
        }
        $h .= '</td>';

        // 6 Recovery Email
        $h .= '<td class="inv-xcol" data-order="' . $e(strtolower($rec)) . '">' . ($rec !== ''
            ? '<div class="cred-field"><span class="cred-clip" title="' . $e($rec) . '">' . $e($rec) . '</span>' . $copy($rec, 'Recovery email') . '</div>'
            : '<span class="cred-none">—</span>') . '</td>';

        // 7 Last Updated
        $h .= '<td data-order="' . $ts . '"><span class="cred-date">' . ($ts ? date('M j, Y', $ts) : '—') . '</span>'
            . '<small class="cred-by">' . $e($by) . '</small></td>';

        // 8 Actions
        $h .= '<td class="cred-act-cell"><div class="dropdown">'
            . '<button type="button" class="cred-ico cred-more" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-expanded="false" aria-label="Actions for ' . $e($system) . '" title="Actions"><i class="bi bi-three-dots-vertical"></i></button>'
            . '<ul class="dropdown-menu dropdown-menu-end shadow-sm cred-menu">'
            . '<li><button type="button" class="dropdown-item cred-act-view"><i class="bi bi-card-text me-2"></i>View details</button></li>'
            . ($href ? '<li><a class="dropdown-item" href="' . $e($href) . '" target="_blank" rel="noopener noreferrer"><i class="bi bi-box-arrow-up-right me-2"></i>Open link</a></li>' : '')
            . ($user !== '' ? '<li><button type="button" class="dropdown-item cred-act-copy-user" data-copy="' . $e($user) . '"><i class="bi bi-person me-2"></i>Copy username</button></li>' : '')
            . ($hasPw ? '<li><button type="button" data-perm="creds.reveal" class="dropdown-item cred-act-copy-pw"><i class="bi bi-copy me-2"></i>Copy password</button></li>' : '')
            . ($isAdmin
                ? '<li><hr class="dropdown-divider"></li>'
                  . '<li><button type="button" data-perm="creds.edit" class="dropdown-item cred-act-edit"><i class="bi bi-pencil me-2"></i>Edit</button></li>'
                  . '<li><button type="button" data-perm="creds.delete" class="dropdown-item text-danger cred-act-delete"><i class="bi bi-trash me-2"></i>Delete</button></li>'
                : '')
            . '</ul></div></td>';

        // 9 Search text (nakatago): buong URL, remarks, category
        $h .= '<td>' . $e(trim((string) $r['url_link']) . ' ' . $remarks . ' ' . $catName . ' ' . $desc) . '</td>';

        return $h . '</tr>';
    }
}
