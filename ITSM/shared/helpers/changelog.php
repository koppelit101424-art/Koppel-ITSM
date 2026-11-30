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
 *
 *            Kapag wala o blangko ang "date & time", ang oras kung kailan
 *            na-save ang file ang ginagamit.
 *
 *  OUTPUT  : array ng versions, pinakabago (pinakamataas na version) muna:
 *              [ 'version' => 'v1.11', 'title' => '...', 'timestamp' => int,
 *                'has_time' => bool, 'update' => 'Major' | 'Minor' | '',
 *                'sections' => [ ['label' => 'improve', 'items' => ['...']] ] ]
 * ============================================================================
 */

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
     * changelog_for() -> mga linya lang na para sa portal (walang [all] / [user] sa unahan)
     * OUTPUT : version, o null kapag walang para sa users
     */
    function changelog_for(array $entry, string $portal): ?array
    {
        foreach ($entry['sections'] as &$s) {
            $keep = [];
            foreach ($s['items'] as $item) {
                $for = preg_match('/^\[(all|user)\]\s*(.+)$/iu', $item, $m) ? strtolower($m[1]) : 'admin';
                if ($for === 'all' || $for === $portal) $keep[] = $for === 'admin' ? $item : $m[2];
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

        $text = (string) file_get_contents($path);
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);   // alisin ang BOM ng Notepad

        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            // Bullet: "- text"
            if (preg_match('/^[-*•]\s*(.+)$/u', $line, $m)) {
                if ($current === null) {               // bullet na walang header sa itaas
                    $entry['sections'][] = ['label' => 'changes', 'items' => []];
                    $current = count($entry['sections']) - 1;
                }
                $entry['sections'][$current]['items'][] = $m[1];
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
                    $entry['sections'][$current]['items'][] = $value;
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
}
