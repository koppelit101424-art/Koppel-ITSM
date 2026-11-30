<?php
/*
 * ============================================================================
 *  ABOUT ITSM - DATA (shared: user + admin)
 * ============================================================================
 *  ANO ITO : Listahan ng mga contributor ng ITSM. Admin ang nag-aayos (pop-up).
 *  GAMIT   : require_once __DIR__ . '/lib.php';  ab_list($conn)
 *  DATA    : about_contributor_tb (kusang ginagawa; unang laman = ab_seed())
 *            Portrait: ITSM/uploads/about/ ; GitHub: PUBLIC na profile lang, naka-save
 *            na kopya (hindi tumatawag sa GitHub ang pagbukas ng page)
 *  OUTPUT  : Mga function lang.
 * ============================================================================
 */
require_once __DIR__ . '/../helpers/permissions.php';

if (!function_exists('ab_schema')) {

    /* Mga napapatunayan lang: credit sa sidebar at Git history. Ang iba ay idinadagdag ng admin. */
    function ab_seed(): array
    {
        return [['Aljon Cardeno', 'Developer', 'Development of ITSM'], ['Reynier Apurillo', 'Developer', 'Development of ITSM v2.00']];
    }
    function ab_schema(mysqli $conn): void
    {
        $r = $conn->query("SHOW TABLES LIKE 'about_contributor_tb'");
        if ($r && $r->num_rows) {
            if (!$conn->query("SHOW COLUMNS FROM about_contributor_tb LIKE 'github'")->num_rows) ab_columns($conn);
            return;
        }
        if (!$conn->query("CREATE TABLE IF NOT EXISTS about_contributor_tb (
            contributor_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name           VARCHAR(100) NOT NULL,
            role           VARCHAR(80)  NOT NULL,
            contribution   VARCHAR(300) NOT NULL DEFAULT '',
            sort_order     INT NOT NULL DEFAULT 0,
            updated_by     INT NULL,
            updated_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_name (name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci")) return;
        ab_columns($conn);
        $s = $conn->prepare('INSERT IGNORE INTO about_contributor_tb (name, role, contribution, sort_order) VALUES (?, ?, ?, ?)');
        foreach (ab_seed() as $i => [$n, $ro, $c]) { $o = ($i + 1) * 10; $s->bind_param('sssi', $n, $ro, $c, $o); $s->execute(); }
    }
    /* Portfolio: tungkol sa kanya, skills, GitHub, portrait */
    function ab_columns(mysqli $conn): void
    {
        $conn->query("ALTER TABLE about_contributor_tb ADD COLUMN bio TEXT NULL, ADD COLUMN skills VARCHAR(300) NOT NULL DEFAULT '', ADD COLUMN github VARCHAR(39) NOT NULL DEFAULT '',
                      ADD COLUMN gh_json TEXT NULL, ADD COLUMN photo VARCHAR(80) NOT NULL DEFAULT ''");
    }
    function ab_dir(): string { return dirname(__DIR__, 2) . '/uploads/about/'; }

    /* Larawan -> 640x800 JPG (crop, tamang ikot, walang EXIF). OUTPUT : pangalan ng file, o '' kapag hindi larawan */
    function ab_photo(string $bytes): string
    {
        $info = @getimagesizefromstring($bytes);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] * $info[1] > 40000000) return '';
        $src = @imagecreatefromstring($bytes);
        if (!$src) return '';
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $ex  = @exif_read_data('data://image/jpeg;base64,' . base64_encode($bytes));
            $deg = [3 => 180, 6 => -90, 8 => 90][$ex['Orientation'] ?? 0] ?? 0;
            if ($deg) $src = imagerotate($src, $deg, 0);
        }
        $w = imagesx($src); $h = imagesy($src);
        $cw = min($w, (int) round($h * .8)); $ch = min($h, (int) round($w / .8));
        $dst = imagecreatetruecolor(640, 800);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, (int) (($w - $cw) / 2), (int) (($h - $ch) / 3), 640, 800, $cw, $ch);
        if (!is_dir(ab_dir()) && !@mkdir(ab_dir(), 0775, true)) return '';
        $name = bin2hex(random_bytes(12)) . '.jpg';
        return imagejpeg($dst, ab_dir() . $name, 86) ? $name : '';
    }
    function ab_photo_delete(string $name): void
    {
        if (preg_match('/^[a-f0-9]{24}\.jpg$/', $name)) @unlink(ab_dir() . $name);
    }

    /* ---------- GITHUB (public; GitHub lang ang tinatawag) ---------- */
    function ab_gh_ok(string $u): bool { return (bool) preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,37}[A-Za-z0-9])?$/', $u); }
    function ab_gh_get(string $url, int $max = 3000000): ?string
    {
        for ($i = 0; $i < 2; $i++) {                                     // minsan mabagal ang DNS ng server: isang ulit
            [$code, $body] = ab_gh_try($url, $max);
            if ($code) return $code === 200 ? $body : null;
        }
        return null;
    }
    function ab_gh_try(string $url, int $max): array
    {
        if (!preg_match('~^https://(api\.github\.com|avatars\.githubusercontent\.com)/~', $url) || !function_exists('curl_init')) return [400, ''];
        $ch = curl_init($url);
        $buf = '';
        curl_setopt_array($ch, [CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 12, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => ['User-Agent: itsm-about', 'Accept: application/json, image/*'],
            CURLOPT_WRITEFUNCTION => static function ($c, $d) use (&$buf, $max) { $buf .= $d; return strlen($buf) > $max ? 0 : strlen($d); }]);
        $ok   = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$ok ? $code : 0, $buf];
    }
    /* OUTPUT : [login, name, bio, repos, followers, avatar, top => [[name, desc, lang, url]]] o null */
    function ab_gh_profile(string $u): ?array
    {
        if (!ab_gh_ok($u)) return null;
        $d = json_decode((string) ab_gh_get('https://api.github.com/users/' . $u), true);
        if (!is_array($d) || empty($d['login'])) return null;
        $top = [];
        foreach ((array) json_decode((string) ab_gh_get('https://api.github.com/users/' . $u . '/repos?sort=updated&per_page=50'), true) as $r) {
            if (!is_array($r) || !empty($r['fork']) || !empty($r['archived']) || strpos((string) ($r['html_url'] ?? ''), 'https://github.com/') !== 0) continue;
            $top[] = ['name' => mb_substr((string) $r['name'], 0, 80), 'desc' => mb_substr((string) ($r['description'] ?? ''), 0, 140), 'lang' => mb_substr((string) ($r['language'] ?? ''), 0, 30), 'url' => (string) $r['html_url']];
            if (count($top) === 4) break;
        }
        return ['login' => (string) $d['login'], 'name' => mb_substr((string) ($d['name'] ?? ''), 0, 100), 'bio' => mb_substr((string) ($d['bio'] ?? ''), 0, 200), 'repos' => (int) ($d['public_repos'] ?? 0), 'followers' => (int) ($d['followers'] ?? 0),
                'avatar' => strpos((string) ($d['avatar_url'] ?? ''), 'https://avatars.githubusercontent.com/') === 0 ? $d['avatar_url'] : '', 'top' => $top];
    }

    function ab_list(mysqli $conn): array
    {
        $r = $conn->query('SELECT contributor_id AS id, name, role, contribution, sort_order, bio, skills, github, gh_json, photo FROM about_contributor_tb ORDER BY sort_order, name');
        return array_map(static function ($x) {
            foreach (['name', 'role', 'contribution', 'bio', 'skills'] as $k) if (!mb_check_encoding((string) $x[$k], 'UTF-8')) $x[$k] = mb_convert_encoding($x[$k], 'UTF-8', 'ISO-8859-1');
            $gh = json_decode((string) $x['gh_json'], true);
            unset($x['gh_json']);
            $x['photo'] = $x['photo'] !== '' && is_file(ab_dir() . $x['photo']) ? '../uploads/about/' . $x['photo'] : '';
            return ['id' => (int) $x['id'], 'sort_order' => (int) $x['sort_order'], 'bio' => (string) $x['bio'], 'gh' => is_array($gh) ? $gh : null] + $x;
        }, $r ? $r->fetch_all(MYSQLI_ASSOC) : []);
    }
    function ab_can(mysqli $conn): bool
    {
        return defined('ITSM_PORTAL') && ITSM_PORTAL === 'admin' && perm_allowed($conn, 'settings.manage', strcasecmp((string) ($_SESSION['user_type'] ?? ''), 'admin') === 0);
    }
}
