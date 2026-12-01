<?php
/*
 * ============================================================================
 *  CHANGELOG READER
 * ============================================================================
 *  ANO ITO : Binabasa ang mga change log na nakasulat sa mga .txt file sa
 *            folder na ITSM/shared/changelogs/. Kusang nade-detect ang bagong
 *            file: maglagay lang ng file sa folder, lalabas na ito sa
 *            "Change Logs" pop-up (walang code na babaguhin).
 *
 *  GAMIT   : require_once __DIR__ . '/<path>/shared/helpers/changelog.php';
 *            $versions = changelog_load();          // admin: lahat; pinakabago muna
 *            $versions = changelog_load('user');    // user portal: para sa users lang
 *
 *  DATA    : Mga file na ang pangalan ay EKSAKTONG  changelog-vX.XX.txt
 *            (hal. changelog-v1.11.txt). Ang ibang file sa folder ay hindi
 *            pinapansin (README, backup, maling pangalan, atbp.).
 *
 *            Laman ng file:
 *              title: text here
 *              version: v1.11
 *              update: Major                      <- Major o Minor (optional)
 *              date & time: 2026-11-14 09:30      <- optional
 *              improve:                           <- kahit anong text + ":" = badge
 *              - change 1                         <- "- " = bullet
 *
 *              any text here:
 *              - list here                        <- admin lang
 *              - [all] list here                  <- admin at users
 *              - [user] list here                 <- users lang (simpleng salita)
 *              users title: text here             <- title sa user portal (optional)
 *              format: html                       <- galing sa form: may bold, link, atbp.
 *              | [all] <blockquote>...</blockquote>  <- hindi bullet (talata, quote, numbered)
 *
 *            Kapag wala o blangko ang "date & time", ang oras kung kailan
 *            na-save ang file ang ginagamit.
 *
 *  OUTPUT  : array ng versions, pinakabago (pinakamataas na version) muna:
 *              [ 'version' => 'v1.11', 'title' => '...', 'timestamp' => int,
 *                'has_time' => bool, 'update' => 'Major' | 'Minor' | '',
 *                'sections' => [ ['label' => 'improve', 'items' => [
 *                    ['for' => 'admin' | 'all' | 'user', 'kind' => 'li' | 'block',
 *                     'html' => ligtas na HTML] ]] ] ]
 *
 *            Para sa form (changelog_form.php, scripts/deploy/changelog_jobs.php):
 *              changelog_input($post)   -> [entry, errors]
 *              changelog_file_text($e)  -> laman ng .txt
 *              changelog_editor_html($e) -> laman ng editor
 * ============================================================================
 */

require_once __DIR__ . '/rich_html.php';

if (!function_exists('changelog_load')) {

    define('CHANGELOG_TIMEZONE', 'Asia/Manila');      // oras na ginagamit sa pagbasa at pagpapakita

    /* Petsa ng isang version bilang text, sa oras ng Pilipinas */
    function changelog_date(array $entry, string $dateFormat, string $dateTimeFormat): string
    {
        return (new DateTime('@' . $entry['timestamp']))
            ->setTimezone(new DateTimeZone(CHANGELOG_TIMEZONE))
            ->format($entry['has_time'] ? $dateTimeFormat : $dateFormat);
    }

    /* Folder ng mga change log file */
    function changelog_dir(): string
    {
        return dirname(__DIR__) . '/changelogs';
    }

    /*
     * ------------------------------------------------------------------------
     *  changelog_load()
     * ------------------------------------------------------------------------
     *  OUTPUT : Lahat ng tamang file sa folder, naka-parse, pinakabago muna.
     *           Walang folder o walang tamang file -> [].
     * ------------------------------------------------------------------------
     */
    function changelog_load(string $portal = 'admin'): array
    {
        $versions = [];
        foreach ((array) @scandir(changelog_dir()) as $file) {
            // Eksaktong format lang: changelog-v<numero>.<2 digit>.txt
            if (!is_string($file) || !preg_match('/^changelog-v(\d+\.\d{2})\.txt$/', $file, $m)) {
                continue;
            }
            $path = changelog_dir() . '/' . $file;
            if (!is_file($path) || !is_readable($path)) {
                continue;
            }
            $entry = changelog_for(changelog_parse($path, 'v' . $m[1]), $portal);
            if ($entry) $versions[$m[1]] = $entry;
        }

        // Pinakamataas na version muna (1.10 > 1.9)
        uksort($versions, static fn($a, $b) => version_compare($b, $a));
        return array_values($versions);
    }

    /*
     * changelog_for() -> mga linya lang na para sa portal (ayon sa [all] / [user] sa unahan)
     * OUTPUT : version, o null kapag walang para sa users
     */
    function changelog_for(array $entry, string $portal): ?array
    {
        foreach ($entry['sections'] as &$s) {
            $keep = [];
            foreach ($s['items'] as $item) {
                if ($item['for'] === 'all' || $item['for'] === $portal) $keep[] = $item;
            }
            $s['items'] = $keep;
        }
        unset($s);
        $entry['sections'] = array_values(array_filter($entry['sections'], static fn($s) => $s['items']));
        if ($portal === 'user') {
            if (!$entry['sections']) return null;
            if ($entry['user_title'] !== '') $entry['title'] = $entry['user_title'];
        }
        return $entry;
    }

    /*
     * ------------------------------------------------------------------------
     *  changelog_parse()
     * ------------------------------------------------------------------------
     *  DATA   : $path - buong path ng file; $version - galing sa pangalan ng
     *           file (ito ang sinusunod kahit iba ang "version:" sa loob)
     *  OUTPUT : Isang version (tingnan ang OUTPUT sa itaas ng file)
     * ------------------------------------------------------------------------
     */
    function changelog_parse(string $path, string $version): array
    {
        $entry = [
            'version'   => $version,
            'title'     => 'Version ' . ltrim($version, 'v'),
            'user_title' => '',
            'timestamp' => (int) filemtime($path),     // default: kailan na-save ang file
            'has_time'  => true,
            'update'    => '',                         // Major / Minor
            'sections'  => [],
        ];
        $current = null;                               // index ng kasalukuyang section
        $html    = false;                              // format: html (galing sa form)
        $add     = static function (string $text, string $kind) use (&$entry, &$current, &$html) {
            if ($current === null) {                   // walang header sa itaas
                $entry['sections'][] = ['label' => 'changes', 'items' => []];
                $current = count($entry['sections']) - 1;
            }
            $for = 'admin';
            if (preg_match('/^\[(all|user|admin)\]\s*(.+)$/iu', $text, $m)) { $for = strtolower($m[1]); $text = $m[2]; }
            $text = $html ? an_clean_html($text) : htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
            if ($text !== '') $entry['sections'][$current]['items'][] = ['for' => $for, 'kind' => $kind, 'html' => $text];
        };

        $text = (string) file_get_contents($path);
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);   // alisin ang BOM ng Notepad

        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            // Bullet: "- text"
            if (preg_match('/^[-*•]\s*(.+)$/u', $line, $m)) {
                $add($m[1], 'li');
                continue;
            }
            // Hindi bullet (galing sa form): "| <p>text</p>"
            if ($html && preg_match('/^\|\s*(.+)$/u', $line, $m)) {
                $add($m[1], 'block');
                continue;
            }

            // "key: value" o "label:"
            if (!preg_match('/^([^:]+):\s*(.*)$/', $line, $m)) {
                continue;                              // ibang linya: hindi pinapansin
            }
            $key   = strtolower(trim(preg_replace('/\s+/', ' ', $m[1])));
            $value = trim($m[2]);

            if ($current === null && $key === 'title') {
                if ($value !== '') {
                    $entry['title'] = $value;
                }
            } elseif ($current === null && in_array($key, ['users title', 'user title'], true)) {
                $entry['user_title'] = $value;
            } elseif ($current === null && $key === 'format') {
                $html = strtolower($value) === 'html';
            } elseif ($current === null && $key === 'version') {
                // ang pangalan ng file ang sinusunod
            } elseif ($current === null && in_array($key, ['update', 'update type', 'type'], true)) {
                // Major o Minor lang; iba pang sagot = walang badge
                $v = strtolower($value);
                $entry['update'] = str_starts_with($v, 'major') ? 'Major' : (str_starts_with($v, 'minor') ? 'Minor' : '');
            } elseif ($current === null && in_array($key, ['date & time', 'date and time', 'date', 'datetime'], true)) {
                // Oras ng Pilipinas ang isinusulat sa file
                try {
                    $time = $value !== '' ? new DateTime($value, new DateTimeZone(CHANGELOG_TIMEZONE)) : null;
                } catch (Throwable $e) {
                    $time = null;                      // hindi mabasang petsa: oras ng pag-save ang gamit
                }
                if ($time) {
                    $entry['timestamp'] = $time->getTimestamp();
                    $entry['has_time']  = (bool) preg_match('/\d:\d\d/', $value);
                }
            } else {
                // Kahit anong ibang "text:" = bagong section (badge)
                $entry['sections'][] = ['label' => trim($m[1]), 'items' => []];
                $current = count($entry['sections']) - 1;
                if ($value !== '') {                   // "fix: isang linya lang"
                    $add($value, 'li');
                }
            }
        }

        // Alisin ang mga section na walang laman
        $entry['sections'] = array_values(array_filter($entry['sections'], static fn($s) => $s['items']));
        return $entry;
    }

    /*
     * ------------------------------------------------------------------------
     *  changelog_badge()
     * ------------------------------------------------------------------------
     *  DATA   : $label - text ng section (hal. "improve", "Bug fixes")
     *  OUTPUT : [css class, icon] ayon sa salita sa label; iba pa = gray.
     * ------------------------------------------------------------------------
     */
    function changelog_badge(string $label): array
    {
        $l = strtolower($label);
        if (preg_match('/new|add|feature/', $l))        return ['cl-new',      'fa-star'];
        if (preg_match('/improv|enhanc|updat|chang/', $l)) return ['cl-improved', 'fa-arrow-up'];
        if (preg_match('/fix|bug/', $l))                return ['cl-fixed',    'fa-wrench'];
        if (preg_match('/secur/', $l))                  return ['cl-security', 'fa-shield-halved'];
        if (preg_match('/remov|delet/', $l))            return ['cl-removed',  'fa-trash'];
        return ['cl-other', 'fa-tag'];
    }

    /* HTML ng mga item ng isang section (bullet = isang listahan; iba = block) */
    function changelog_items_html(array $items, bool $showFor = false): string
    {
        $out = ''; $open = false;
        $tags = ['all' => 'Everyone', 'user' => 'Users'];
        foreach ($items as $i) {
            $tag = $showFor && isset($tags[$i['for']]) ? '<span class="cl-for cl-for-' . $i['for'] . '">' . $tags[$i['for']] . '</span>' : '';
            if ($i['kind'] === 'li') {
                if (!$open) { $out .= '<ul>'; $open = true; }
                $out .= "<li>$tag{$i['html']}</li>";
                continue;
            }
            if ($open) { $out .= '</ul>'; $open = false; }
            $out .= '<div class="cl-block">' . $tag . $i['html'] . '</div>';
        }
        return $out . ($open ? '</ul>' : '');
    }

    /* Laman ng editor: heading = section, data-for = sino ang makakakita */
    function changelog_editor_html(array $entry): string
    {
        $out = '';
        foreach ($entry['sections'] as $s) {
            $out .= '<h3>' . htmlspecialchars(ucfirst($s['label']), ENT_QUOTES, 'UTF-8') . '</h3>';
            $open = false;
            foreach ($s['items'] as $i) {
                if ($i['kind'] === 'li') {
                    $out .= ($open ? '' : '<ul>') . '<li data-for="' . $i['for'] . '">' . $i['html'] . '</li>';
                    $open = true;
                    continue;
                }
                if ($open) { $out .= '</ul>'; $open = false; }
                $out .= preg_replace('~^<([a-z0-9]+)~', '<$1 data-for="' . $i['for'] . '"', $i['html']);
            }
            if ($open) $out .= '</ul>';
        }
        return $out;
    }

    /*
     * ------------------------------------------------------------------------
     *  changelog_sections()
     * ------------------------------------------------------------------------
     *  ANO ITO : HTML ng editor -> sections. Heading = bagong section; bullet o
     *            talata = item; data-for (o "[all]" sa unahan) = sino ang makakakita.
     *  OUTPUT  : [ ['label' => 'new', 'items' => [...]] ], malinis na ang HTML
     * ------------------------------------------------------------------------
     */
    function changelog_sections(string $body): array
    {
        if (trim($body) === '') return [];
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div>' . $body . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $out = [];
        $line = static fn(string $t) => trim(preg_replace('/\s+/u', ' ', $t));
        $add = static function (string $html, string $kind, string $for) use (&$out, $line) {
            $html = $line(an_clean_html($html));
            $html = preg_replace('~(?:\s*<br>)+(</[a-z0-9]+>)?$~', '$1', $html);
            // "[all] " na itinayp sa unahan = sino ang makakakita
            if (preg_match('~^((?:<(?:p|strong|em|u|s|mark|blockquote)>)*)\[(all|user|admin)\]\s*~i', $html, $m)) {
                $for = strtolower($m[2]);
                $html = $m[1] . substr($html, strlen($m[0]));
            }
            if ($html !== '<hr>' && $line(str_replace("\u{A0}", ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) === '') return;
            if (!$out) $out[] = ['label' => 'changes', 'items' => []];
            $out[count($out) - 1]['items'][] = ['for' => in_array($for, ['all', 'user'], true) ? $for : 'admin', 'kind' => $kind, 'html' => $html];
        };
        $inner = static function (DOMNode $n) use ($doc): string {
            $h = '';
            foreach ($n->childNodes as $c) $h .= $doc->saveHTML($c);
            return $h;
        };
        $head = static function (DOMNode $n) use (&$out, $line) {
            $t = $line(str_replace("\u{A0}", ' ', $n->textContent));
            $t = trim($line(str_replace(':', ' ', $t)), " \t-*•|");
            if ($t !== '') $out[] = ['label' => mb_strtolower(mb_substr($t, 0, 40)), 'items' => []];
        };
        $walk = static function (DOMNode $n, string $for) use (&$walk, $doc, $add, $inner, $head) {
            $loose = '';                                              // text na walang <p>
            $flush = static function () use (&$loose, $add, $for) { if ($loose !== '') $add("<p>$loose</p>", 'block', $for); $loose = ''; };
            foreach ($n->childNodes as $c) {
                $tag = $c instanceof DOMElement ? strtolower($c->nodeName) : '';
                if (!in_array($tag, ['p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'blockquote', 'hr'], true)) { $loose .= $doc->saveHTML($c); continue; }
                $flush();
                $f = $c->getAttribute('data-for') ?: $for;
                if (in_array($tag, ['h1', 'h2', 'h3'], true)) { $head($c); continue; }
                if ($tag === 'ul') {
                    foreach ($c->childNodes as $li) {
                        if (!$li instanceof DOMElement) continue;
                        if (strtolower($li->nodeName) !== 'li') { $walk($li, $f); continue; }
                        $k = $li->childNodes->length === 1 ? strtolower($li->firstChild->nodeName) : '';
                        if (in_array($k, ['h1', 'h2', 'h3'], true)) $head($li);
                        else $add($inner($li), 'li', $li->getAttribute('data-for') ?: $f);
                    }
                    continue;
                }
                $nested = false;
                if ($tag === 'p' || $tag === 'div') foreach ($c->childNodes as $x) $nested = $nested || preg_match('/^(p|div|h[1-6]|ul|ol|blockquote|hr)$/i', $x->nodeName);
                if ($nested) $walk($c, $f); else $add($doc->saveHTML($c), 'block', $f);
            }
            $flush();
        };
        $root = $doc->getElementsByTagName('div')->item(0);
        if ($root) $walk($root, 'admin');
        return array_values(array_filter($out, static fn($s) => $s['items']));
    }

    /*
     * ------------------------------------------------------------------------
     *  changelog_input()
     * ------------------------------------------------------------------------
     *  DATA   : version, title, user_title, update, date (YYYY-MM-DD), time (HH:MM), body
     *  OUTPUT : [entry, [field => error]]
     * ------------------------------------------------------------------------
     */
    function changelog_input(array $in): array
    {
        $g = static fn(string $k) => trim(preg_replace('/\s+/u', ' ', is_string($in[$k] ?? null) ? $in[$k] : '') ?? '');
        $e = [];
        $v = strtolower($g('version'));
        if ($v !== '' && $v[0] !== 'v') $v = "v$v";
        if (!preg_match('/^v\d{1,3}\.\d{2}$/D', $v)) $e['version'] = 'Use a version like v2.01.';
        $title = $g('title'); $users = $g('user_title');
        if ($title === '') $e['title'] = 'Please enter a title.';
        elseif (mb_strlen($title) > 150) $e['title'] = 'Use up to 150 characters.';
        if (mb_strlen($users) > 150) $e['user_title'] = 'Use up to 150 characters.';
        $upd = in_array($g('update'), ['Major', 'Minor'], true) ? $g('update') : '';
        $date = $g('date'); $time = $g('time');
        $d = DateTime::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) $e['date'] = 'Please enter a date.';
        if ($time !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $time)) $e['date'] = 'The time is not valid.';
        $body = is_string($in['body'] ?? null) ? $in['body'] : '';
        $sections = [];
        if (strlen($body) > 120000 || !mb_check_encoding($body, 'UTF-8')) $e['body'] = 'Too long. Please shorten the changes.';
        else {
            $sections = changelog_sections($body);
            if (!$sections) $e['body'] = 'Please write at least one change.';
            // Ang unang section ay hindi puwedeng kapangalan ng mga linya sa itaas ng file
            elseif (in_array($sections[0]['label'], ['title', 'users title', 'user title', 'version', 'format', 'update', 'update type', 'type', 'date & time', 'date and time', 'date', 'datetime'], true)) $e['body'] = 'Use another name for the section "' . $sections[0]['label'] . '".';
        }
        return [['version' => $v, 'title' => $title, 'user_title' => $users, 'update' => $upd, 'date' => trim("$date $time"), 'sections' => $sections], $e];
    }

    /* Laman ng changelog-vX.XX.txt */
    function changelog_file_text(array $e): string
    {
        $t = "title: {$e['title']}\n" . ($e['user_title'] !== '' ? "users title: {$e['user_title']}\n" : '') . "version: {$e['version']}\n"
           . ($e['update'] !== '' ? "update: {$e['update']}\n" : '') . "date & time: {$e['date']}\nformat: html\n";
        foreach ($e['sections'] as $i => $s) {
            $t .= ($i ? "\n" : '') . "{$s['label']}:\n";
            foreach ($s['items'] as $x) $t .= ($x['kind'] === 'li' ? '- ' : '| ') . ($x['for'] !== 'admin' ? "[{$x['for']}] " : '') . "{$x['html']}\n";
        }
        return $t;
    }
}
