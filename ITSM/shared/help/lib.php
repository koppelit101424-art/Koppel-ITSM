<?php
/*
 * ============================================================================
 *  HELP CENTER - LIBRARY (knowledge base, paghahanap, AI settings)
 * ============================================================================
 *  ANO ITO : Iisang pinagkukunan ng Help Center (admin + user):
 *              help_schema()    -> gumagawa ng kb_article_tb at unang laman (isang beses)
 *              help_audiences() -> alin ang makikita ng portal na ito
 *              help_search()    -> hanapin ang tugmang article (English / Taglish; walang AI)
 *              help_ai_cfg()    -> settings ng AI (naka-OFF sa simula)
 *              help_ai_ready()  -> puwede bang tawagin ang AI ngayon (memory, model, pila)
 *              help_ai_chat()   -> tawag sa Ollama (lokal; walang lumalabas na data)
 *
 *  AUDIENCE: users = lahat | it = admin portal lang | ai = kaalaman ng AI tungkol sa
 *            ITSM (hindi ipinapakita sa listahan; binabasa ng AI sa dalawang portal,
 *            kaya WALANG dapat na sikreto rito)
 *  GAMIT   : require_once __DIR__ . '/lib.php';
 *  DATA    : kb_article_tb, system_settings (help_ai_*)
 *  OUTPUT  : Tingnan sa bawat function.
 * ============================================================================
 */
require_once __DIR__ . '/ai_server.php';
if (!function_exists('help_schema')) {

    function help_schema(mysqli $conn): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        $r = $conn->query("SHOW TABLES LIKE 'kb_article_tb'");
        if ($r && $r->num_rows) return;
        $conn->query("CREATE TABLE IF NOT EXISTS `kb_article_tb` (
                `article_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `audience`   VARCHAR(10)  NOT NULL DEFAULT 'users',
                `category`   VARCHAR(60)  NOT NULL DEFAULT 'General',
                `title`      VARCHAR(160) NOT NULL,
                `body`       TEXT         NOT NULL,
                `keywords`   VARCHAR(500) NOT NULL DEFAULT '',
                `tour`       VARCHAR(40)  NOT NULL DEFAULT '',
                `is_active`  TINYINT(1)   NOT NULL DEFAULT 1,
                `views`      INT UNSIGNED NOT NULL DEFAULT 0,
                `vote_up`    INT UNSIGNED NOT NULL DEFAULT 0,
                `vote_down`  INT UNSIGNED NOT NULL DEFAULT 0,
                `updated_by` INT          NULL,
                `created_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`article_id`), KEY `idx_audience` (`audience`, `is_active`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        $n = $conn->query('SELECT COUNT(*) FROM kb_article_tb');
        if (!$n || (int) $n->fetch_row()[0] > 0) return;
        $st = $conn->prepare('INSERT INTO kb_article_tb (audience, category, title, body, keywords, tour) VALUES (?, ?, ?, ?, ?, ?)');
        foreach (require __DIR__ . '/seed.php' as $a) {
            $st->bind_param('ssssss', ...$a);
            $st->execute();
        }
    }

    function help_portal(): string { return defined('ITSM_PORTAL') && ITSM_PORTAL === 'admin' ? 'admin' : 'user'; }

    /* Mga audience na mababasa sa portal na ito ($forAi: kasama ang kaalaman ng AI) */
    function help_audiences(bool $forAi = false): array
    {
        $a = help_portal() === 'admin' ? ['users', 'it'] : ['users'];
        if ($forAi) $a[] = 'ai';
        return $a;
    }

    /* Admin (sa DATABASE) at nasa admin portal: puwedeng mag-edit at mag-set ng AI */
    function help_can_manage(mysqli $conn): bool
    {
        $me = (int) ($_SESSION['user_id'] ?? 0);
        if (help_portal() !== 'admin' || $me <= 0) return false;
        $st = $conn->prepare("SELECT 1 FROM user_tb WHERE user_id = ? AND is_active = 1 AND LOWER(TRIM(user_type)) = 'admin'");
        $st->bind_param('i', $me);
        $st->execute();
        return (bool) $st->get_result()->num_rows;
    }

    /* Mga article ng portal (o ng $audiences) */
    function help_articles(mysqli $conn, ?array $audiences = null, bool $all = false): array
    {
        help_schema($conn);
        $aud = $audiences ?? help_audiences();
        $in  = "'" . implode("','", array_map([$conn, 'real_escape_string'], $aud)) . "'";
        $r = $conn->query("SELECT * FROM kb_article_tb WHERE audience IN ($in)" . ($all ? '' : ' AND is_active = 1') . ' ORDER BY category, title');
        return $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
    }

    /* Mga salitang mahalaga sa tanong (tinatanggal ang "paano", "how to"...) at kasingkahulugan */
    function help_words(string $q): array
    {
        static $stop = null, $syn = null;
        $stop = $stop ?? array_flip(explode(' ', 'a an the to of in on for is are do does i my me how can what where when why please with and or it this that you need want '
            . 'paano pano papano ano saan kailan bakit po opo mag ng sa ang yung iyong ko mo ako ba na nang mga si ni kung para gusto kailangan pwede puwede dito doon naman lang pag kapag may meron un yun ung'));
        $syn  = $syn ?? ['gumawa' => 'create', 'gawa' => 'create', 'gagawa' => 'create', 'magrequest' => 'create', 'add' => 'create', 'new' => 'create', 'submit' => 'create', 'file' => 'create', 'dagdag' => 'create', 'magdagdag' => 'create',
                 'kanselahin' => 'cancel', 'ikansela' => 'cancel', 'icancel' => 'cancel', 'magcancel' => 'cancel', 'burahin' => 'delete', 'tanggalin' => 'delete', 'alisin' => 'delete',
                 'iprint' => 'print', 'magprint' => 'print', 'palitan' => 'change', 'baguhin' => 'change', 'ayusin' => 'change', 'update' => 'change', 'edit' => 'change',
                 'sira' => 'broken', 'problema' => 'problem', 'issue' => 'problem', 'nakalimutan' => 'forgot', 'bilhin' => 'purchasing', 'bumili' => 'purchasing', 'purchase' => 'purchasing', 'request' => 'lmr',
                 'gamit' => 'assets', 'asset' => 'assets', 'inventory' => 'assets', 'item' => 'assets', 'bell' => 'notification', 'notif' => 'notification', 'balita' => 'announcement'];
        $out = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(str_replace('-', '', $q))) as $w) {
            if ($w === '' || isset($stop[$w])) continue;
            $out[$w] = true;
            if (isset($syn[$w])) $out[$syn[$w]] = true;
        }
        return array_keys($out);
    }

    /*
     * help_search() -> pinakatugmang article (walang AI; laging gumagana)
     * OUTPUT : [article + 'score'], pinakamataas muna
     */
    function help_search(mysqli $conn, string $q, int $limit = 5, bool $forAi = false): array
    {
        $words = help_words($q);
        if (!$words) return [];
        $out = [];
        foreach (help_articles($conn, help_audiences($forAi)) as $a) {
            $title = mb_strtolower($a['title']);
            $keys  = mb_strtolower($a['keywords'] . ' ' . $a['category']);
            $body  = mb_strtolower($a['body']);
            $s = 0; $hit = 0;
            foreach ($words as $w) {
                $re = '/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . (mb_strlen($w) > 3 ? '' : '(?![\p{L}\p{N}])') . '/u';
                $p = (preg_match($re, $title) ? 6 : 0) + (preg_match($re, $keys) ? 4 : 0) + (preg_match($re, $body) ? 1 : 0);
                if ($p) $hit++;
                $s += $p;
            }
            $s += 3 * $hit / count($words);                     // mas marami sa tanong ang tugma
            if ($s >= 5) $out[] = $a + ['score' => round($s, 2)];
        }
        usort($out, static fn($x, $y) => $y['score'] <=> $x['score']);
        return array_slice($out, 0, $limit);
    }

    /* ======================================================================
     *  AI (Ollama, lokal)
     * ====================================================================== */
    function help_ai_defaults(): array
    {
        return [
            'enabled'  => '0',                        // NAKA-OFF hanggang i-ON ng admin
            'insights' => '0',                        // AI na opinyon sa metrics
            'url'      => 'http://127.0.0.1:11434',
            'model'    => 'qwen3.5:2b',
            'device'   => 'cpu',                      // cpu | nvidia:GPU-... | amd:GPU-... (ai_server.php)
            'mem_limit'=> '4400',                     // MB na hangganan ng Ollama (0 = walang limit; kailangan ng restart)
            'threads'  => '4',                        // hindi lahat ng CPU: may production sa parehong server
            'ctx'      => '2048',
            'max'      => '220',                      // haba ng sagot (tokens)
            'timeout'  => '90',
            'keep'     => '2m',                       // gaano katagal nasa memory pagkatapos
            'min_mem'  => '4500',                     // MB na dapat libre bago mag-load ng model (model 2.7 GB + allowance ng production)
        ];
    }
    function help_ai_cfg(mysqli $conn): array
    {
        $cfg = help_ai_defaults();
        $r = $conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'help\\_ai\\_%'");
        while ($r && $x = $r->fetch_assoc()) {
            $k = substr($x['setting_key'], 8);
            if (isset($cfg[$k])) $cfg[$k] = $x['setting_value'];
        }
        return $cfg;
    }
    /* Lokal / private network lang ang puwedeng URL (walang data na lalabas sa internet) */
    function help_ai_url_ok(string $url): bool
    {
        $p = parse_url($url);
        if (!$p || !in_array($p['scheme'] ?? '', ['http', 'https'], true) || isset($p['user'])) return false;
        $h = strtolower($p['host'] ?? '');
        if ($h === 'localhost') return true;
        return filter_var($h, FILTER_VALIDATE_IP) && !filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }
    function help_ai_http(array $cfg, string $path, ?array $body, int $timeout, bool $tick = false): array
    {
        if (!help_ai_url_ok($cfg['url'])) return ['error' => 'The AI address is not allowed.'];
        if (!function_exists('curl_init')) return ['error' => 'PHP cURL is not installed.'];
        $ch = curl_init(rtrim($cfg['url'], '/') . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => $timeout, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '']);
        if ($body !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
        // Habang nag-iisip ang AI: magpadala ng space bawat 10s para hindi putulin ng Apache (60s).
        // Ligtas sa JSON ang space sa unahan.
        if ($tick && PHP_SAPI !== 'cli') {
            $last = time();
            curl_setopt_array($ch, [CURLOPT_NOPROGRESS => false, CURLOPT_PROGRESSFUNCTION => static function () use (&$last) {
                if (time() - $last >= 10) { $last = time(); echo ' '; flush(); }
                return 0;
            }]);
        }
        $res = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($res === false) return ['error' => $err ?: 'No response'];
        $d = json_decode($res, true);
        if ($code !== 200) return ['error' => 'HTTP ' . $code . (is_array($d) && !empty($d['error']) ? ': ' . $d['error'] : '')];
        return is_array($d) ? $d : ['error' => 'Unexpected response'];
    }
    function help_mem_free_mb(): int
    {
        return preg_match('/MemAvailable:\s+(\d+)/', (string) @file_get_contents('/proc/meminfo'), $m) ? (int) ($m[1] / 1024) : 0;
    }
    /* Estado (hindi nagpapatakbo ng model: listahan lang ng naka-install at naka-load) */
    function help_ai_status(array $cfg): array
    {
        $tags = help_ai_http($cfg, '/api/tags', null, 4);
        $models = array_column($tags['models'] ?? [], 'name');
        $ps = isset($tags['error']) ? [] : help_ai_http($cfg, '/api/ps', null, 4);
        return ['online' => !isset($tags['error']), 'error' => $tags['error'] ?? '', 'models' => $models,
                'installed' => in_array($cfg['model'], $models, true) || in_array($cfg['model'] . ':latest', $models, true),
                'loaded' => in_array($cfg['model'], array_column($ps['models'] ?? [], 'name'), true), 'mem' => help_mem_free_mb(), 'need' => (int) $cfg['min_mem'],
                'devices' => help_ai_devices(), 'cpus' => help_ai_cpus(), 'ram' => help_ai_ram_mb(), 'server' => help_ai_server($cfg)];
    }
    /* '' = puwede; kung hindi, ang dahilan (para sa user) */
    function help_ai_block(array $cfg): string
    {
        if ($cfg['enabled'] !== '1') return 'off';
        $s = help_ai_status($cfg);
        if (!$s['online'])    return 'The AI service is not running.';
        if (!$s['installed']) return 'The AI model is not installed yet.';
        if (!$s['loaded'] && $s['mem'] < (int) $cfg['min_mem']) return 'The server is busy right now (low memory).';
        return '';
    }
    /* OUTPUT : ['text' => sagot] o ['error' => dahilan]. Isa lang ang sabay na tumatakbo. */
    function help_ai_chat(mysqli $conn, array $cfg, string $system, string $user): array
    {
        if (($why = help_ai_block($cfg)) !== '') return ['error' => $why];
        $opt = ['num_thread' => (int) $cfg['threads'], 'num_ctx' => (int) $cfg['ctx'], 'num_predict' => (int) $cfg['max'], 'temperature' => 0.2];
        // CPU ang pinili, o nawala ang GPU: huwag gumamit ng GPU. Kung GPU: bahala ang Ollama sa bilang ng layers.
        if ($cfg['device'] === 'cpu' || (help_ai_local($cfg) && !help_ai_device_ok($cfg['device']))) $opt['num_gpu'] = 0;
        $lock = $conn->query("SELECT GET_LOCK('itsm_help_ai', 0)");
        if (!$lock || (int) $lock->fetch_row()[0] !== 1) return ['error' => 'The assistant is answering someone else. Please try again in a minute.'];
        session_write_close();                                  // huwag harangan ang ibang request ng user
        @set_time_limit((int) $cfg['timeout'] + 20);
        $d = help_ai_http($cfg, '/api/chat', [
            'model' => $cfg['model'], 'stream' => false, 'think' => false, 'keep_alive' => $cfg['keep'],
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
            'options' => $opt,
        ], (int) $cfg['timeout'], true);
        $conn->query("DO RELEASE_LOCK('itsm_help_ai')");
        if (isset($d['error'])) return ['error' => 'The assistant could not answer (' . $d['error'] . ').'];
        // Ang ilang model ay naglalabas pa rin ng "pag-iisip": huwag ipakita
        $t = trim((string) preg_replace('/<think>.*?(<\/think>|$)/s', '', (string) ($d['message']['content'] ?? '')));
        return $t !== '' ? ['text' => $t] : ['error' => 'The assistant gave no answer.'];
    }
}
