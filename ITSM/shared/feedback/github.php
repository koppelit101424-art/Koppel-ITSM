<?php
/*
 * ============================================================================
 *  FEEDBACK - GITHUB (admin / dev lang)
 * ============================================================================
 *  ANO ITO : Ginagawang GitHub issue ang isang feedback. HINDI kusa: dev ang
 *            magre-review at magpapadala, dahil puwedeng PUBLIC ang repository.
 *            - Nililinis ang text: pangalan ng users, email, telepono, IP at
 *              internal na link ay tinatanggal; walang attachment na ipinapadala
 *            - Pinapawalang-bisa ang @mention, #numero at HTML
 *  GAMIT   : fb_gh_config(), fb_gh_info(), fb_gh_draft(), fb_gh_create(), fb_gh_issue()
 *  DATA    : <config>/github.php  (labas ng web folder; scripts/github_setup.sh)
 *              return ['repo' => 'owner/name', 'token' => '...'];
 *            Walang token = gumagana pa rin: bubuksan ang GitHub na may nakasulat na.
 *  OUTPUT  : Mga function lang. Hindi kailanman inilalabas ang token.
 * ============================================================================
 */
require_once __DIR__ . '/../helpers/config_path.php';
require_once __DIR__ . '/lib.php';

if (!function_exists('fb_gh_config')) {

    define('FB_GH_REPO', 'koppelit101424-art/Koppel-ITSM');

    function fb_gh_config(): array
    {
        static $c = null;
        if ($c !== null) return $c;
        $f = itsm_config_dir() . '/github.php';
        $v = is_readable($f) ? include $f : [];
        $v = is_array($v) ? $v : [];
        $repo = (string) ($v['repo'] ?? FB_GH_REPO);
        if (!preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~', $repo)) $repo = FB_GH_REPO;
        $api = (string) ($v['api'] ?? 'https://api.github.com');
        // GitHub lang (o localhost para sa test): hindi puwedeng ipadala ang token sa iba
        if (!preg_match('~^(https://api\.github\.com|http://127\.0\.0\.1:\d{2,5})$~', $api)) $api = 'https://api.github.com';
        return $c = ['repo' => $repo, 'token' => trim((string) ($v['token'] ?? '')), 'api' => $api];
    }
    /* OUTPUT : [http code, array, mensahe ng error] */
    function fb_gh_call(string $method, string $path, ?array $body = null): array
    {
        $c = fb_gh_config();
        if ($c['token'] === '') return [0, [], 'GitHub is not connected.'];
        if (!function_exists('curl_init')) return [0, [], 'PHP cURL is not installed.'];
        $ch = curl_init($c['api'] . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28', 'User-Agent: itsm-feedback', 'Content-Type: application/json', 'Authorization: Bearer ' . $c['token']]]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $res  = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($res === false) return [0, [], 'GitHub could not be reached. Please try again.'];
        $d = json_decode((string) $res, true);
        $d = is_array($d) ? $d : [];
        if ($code >= 200 && $code < 300) return [$code, $d, ''];
        $why = [401 => 'The GitHub token is not valid or has expired.', 403 => 'GitHub refused the request. Check the token permission (Issues: Read and write) or try again later.',
                404 => 'The repository or issue was not found, or the token has no access to it.', 410 => 'Issues are turned off in this repository.', 422 => 'GitHub did not accept the issue.', 429 => 'Too many requests to GitHub. Try again later.'];
        return [$code, $d, $why[$code] ?? 'GitHub returned an error (' . $code . ').'];
    }
    /* Estado: nakakonekta ba, at PUBLIC ba ang repository (hindi alam = ituring na public) */
    function fb_gh_info(): array
    {
        $c   = fb_gh_config();
        $out = ['repo' => $c['repo'], 'url' => 'https://github.com/' . $c['repo'], 'connected' => false, 'public' => true, 'error' => ''];
        if ($c['token'] === '') return $out;
        [$code, $d, $err] = fb_gh_call('GET', '/repos/' . $c['repo']);
        $out['connected'] = $code === 200;
        $out['error']     = $err;
        $out['public']    = !($code === 200 && !empty($d['private']));
        return $out;
    }

    /* Tanggalin ang personal at internal na detalye + pawalang-bisa ang GitHub markup */
    function fb_gh_clean(mysqli $conn, string $t): string
    {
        $t = str_replace(["\r\n", "\r"], "\n", $t);
        $t = preg_replace('~[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}~', '[email removed]', $t);
        $t = preg_replace('~\b(?:https?://)?(?:\d{1,3}\.){3}\d{1,3}(?::\d+)?(?:/\S*)?~', '[internal address removed]', $t);
        $t = preg_replace('~\bhttps?://[^\s/]*(?:koppel|localhost|\.local)[^\s]*~i', '[internal link removed]', $t);
        $t = preg_replace('~(?<!\d)(?:\+?63|0)9\d{2}[\s-]?\d{3}[\s-]?\d{4}(?!\d)~', '[phone removed]', $t);
        $t = preg_replace('~\b(password|passwd|pwd|pass|token|api[ _-]?key)\b(\s*(?:is|ay|:|=)\s*)\S+~i', '$1$2[removed]', $t);
        static $names = null;
        if ($names === null) {
            $names = [];
            $r = $conn->query("SELECT DISTINCT TRIM(fullname) n FROM user_tb WHERE CHAR_LENGTH(TRIM(fullname)) >= 6");
            foreach ($r ? fb_utf8($r->fetch_all(MYSQLI_ASSOC)) : [] as $x) {
                if (preg_match('/[\s,]/', $x['n'])) $names[] = $x['n'];          // buong pangalan lang ("Triage" atbp. ay hindi tao)
                if (strpos($x['n'], ',') !== false) { [$l, $f] = array_map('trim', explode(',', $x['n'], 2)); if ($l !== '' && $f !== '') { $names[] = "$f $l"; $names[] = "$l $f"; } }
            }
            usort($names, static fn($a, $b) => strlen($b) <=> strlen($a));
        }
        foreach ($names as $n) {
            if (mb_stripos($t, $n) !== false) $t = preg_replace('~(?<![\p{L}\d])' . preg_quote($n, '~') . '(?![\p{L}\d])~iu', '[name removed]', $t) ?? $t;
        }
        $t = preg_replace('/@(?=[A-Za-z0-9_-])/', "@\u{200B}", $t);          // walang napi-ping na GitHub user
        $t = preg_replace('/#(?=\d)/', "#\u{200B}", $t);                       // walang maling link sa ibang issue
        $t = preg_replace('/<(?=[A-Za-z!\/])/', '&lt;', $t);
        return trim(mb_substr($t, 0, 12000));
    }
    /* Panimulang laman ng issue (puwedeng i-edit ng dev bago ipadala) */
    function fb_gh_draft(mysqli $conn, array $r): array
    {
        $ctx = json_decode((string) $r['context_json'], true) ?: [];
        $q   = static fn($v) => trim((string) $v) === '' ? '_Not provided._' : trim((string) $v);
        $sev = fb_severities()[$r['severity']][0] ?? '';
        $b   = "### Description\n" . $q($r['details']) . "\n\n";
        if (trim((string) $r['expected']) !== '') $b .= "### Expected behavior\n" . $q($r['expected']) . "\n\n";
        $b  .= "### Classification\n- Type: " . (fb_types()[$r['type']][3] ?? $r['type']) . "\n- Severity: " . ($sev ?: 'Not set') . "\n- Priority: " . ($r['priority'] ?: 'Not set') . "\n- Component: " . ($r['area'] ?: 'Not set') . "\n\n";
        $b  .= "### Environment\n- App: " . (basename(itsm_config_dir()) === 'staging' ? 'staging' : 'production') . ' / ' . ($ctx['portal'] ?? 'user') . " portal\n- Page: " . ($ctx['page'] ?? 'Unknown') . "\n- Browser: " . ($ctx['browser'] ?? 'Unknown') . "\n- OS: " . ($ctx['os'] ?? 'Unknown') . "\n- Viewport: " . ($ctx['viewport'] ?? 'Unknown');
        $ref = fb_ref((int) $r['feedback_id']);
        return ['title' => fb_gh_clean($conn, $r['title']), 'body' => fb_gh_clean($conn, $b) . "\n\n---\nITSM reference: " . $ref . ((int) $r['files'] ? ' (attachments are kept in ITSM)' : ''),
                'label' => fb_types()[$r['type']][4] ?? ''];
    }
    /* OUTPUT : [numero, estado, error]. Hinahanap muna ang may parehong reference para hindi madoble. */
    function fb_gh_create(int $id, string $title, string $body, string $label): array
    {
        $c   = fb_gh_config();
        $ref = fb_ref($id);
        if (strpos($body, $ref) === false) $body .= "\n\n---\nITSM reference: " . $ref;
        $tag = "<!-- itsm:" . basename(itsm_config_dir()) . ':' . $ref . ' -->';        // pang-tugma (staging at production ay iisang repo)
        [$code, $d, $err] = fb_gh_call('GET', '/repos/' . $c['repo'] . '/issues?state=all&per_page=50&sort=created&direction=desc');
        if ($code !== 200) return [0, '', $err];
        foreach ($d as $x) if (is_array($x) && strpos((string) ($x['body'] ?? ''), $tag) !== false) return [(int) $x['number'], (string) $x['state'], ''];
        [$code, $d, $err] = fb_gh_call('POST', '/repos/' . $c['repo'] . '/issues', ['title' => $title, 'body' => $body . "\n" . $tag, 'labels' => $label !== '' ? [$label] : []]);
        return $code === 201 ? [(int) $d['number'], (string) ($d['state'] ?? 'open'), ''] : [0, '', $err];
    }
    function fb_gh_issue(int $no): array
    {
        [$code, $d, $err] = fb_gh_call('GET', '/repos/' . fb_gh_config()['repo'] . '/issues/' . $no);
        if ($code !== 200) return ['', $err];
        if (isset($d['pull_request'])) return ['', 'That number is a pull request, not an issue.'];
        return [(string) ($d['state'] ?? ''), ''];
    }
    function fb_gh_set_state(int $no, string $state): string
    {
        return fb_gh_call('PATCH', '/repos/' . fb_gh_config()['repo'] . '/issues/' . $no, ['state' => $state])[2];
    }
}
