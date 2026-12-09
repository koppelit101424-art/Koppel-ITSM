<?php
/*
 * ============================================================================
 *  NETWORK MONITOR - DATA, SETTINGS, ENCRYPTION, CHECKS
 * ============================================================================
 *  ANO ITO : Lahat ng kailangan ng Network Monitor (Admin > Administration >
 *            Network Monitor): bantay ng uptime ng internet ng mga branch at
 *            ng mga server sa loob ng Koppel, parang Uptime Kuma.
 *              - Uri ng check: ping (ICMP), tcp (port), http (status code),
 *                keyword (may hinahanap na salita sa page)
 *              - Up / Down / Pending (sinusubukan ulit bago i-Down) /
 *                Maintenance, upside-down mode, retries, interval
 *              - Login details (naka-encrypt, AES-256-GCM)
 *
 *  GAMIT   : require_once .../shared/helpers/netmon.php;
 *            netmon_schema($conn)              -> gawa ng tables (additive; HUWAG sa loob ng transaction)
 *            netmon_types() / netmon_status_label($s)
 *            netmon_clean_input($post)         -> [data, errors]  (para sa Add / Edit)
 *            netmon_encrypt($text) / netmon_decrypt($blob)  (null kapag walang key)
 *            netmon_key_ready()                -> may encryption key ba
 *            netmon_service($conn)             -> ['running' => bool, 'last' => 'Y-m-d H:i:s' | null]
 *            NetmonCheck::start($m) / ->poll() -> ginagamit ng scripts/netmon_worker.php
 *
 *  DATA    : netmon_monitor_tb   (mga entry; binabago lang kapag Add / Edit)
 *            netmon_secret_tb    (login details; naka-encrypt ang password)
 *            netmon_state_tb     (huling resulta bawat entry; monitor_id 0 = worker)
 *            netmon_beat_tb      (bawat check; tinatanggal pagkalipas ng NETMON_KEEP_BEATS araw)
 *            netmon_stat_tb      (buod bawat oras 'h' at bawat araw 'd': up, down, ping)
 *            Key: <repo>/.realtime/netmon_key.php (gawa ng: scripts/netmon.sh init)
 *            Lahat ng oras ay galing sa PHP (date()), hindi sa NOW() ng MySQL.
 *
 *  OUTPUT  : Mga function at class lang.
 * ============================================================================
 */

// Iisang oras sa worker at sa page (pareho sa MySQL ng server: Asia/Manila)
if (date_default_timezone_get() === 'UTC') date_default_timezone_set('Asia/Manila');

if (!function_exists('netmon_schema')) {

    define('NETMON_KEEP_BEATS', 30);   // araw ng bawat check (raw)
    define('NETMON_KEEP_HOURS', 90);   // araw ng buod bawat oras (ang bawat araw ay hindi binubura)
    define('NETMON_ST_DOWN', 0);
    define('NETMON_ST_UP', 1);
    define('NETMON_ST_PENDING', 2);
    define('NETMON_ST_MAINT', 3);

    function netmon_schema(mysqli $conn): bool
    {
        static $ok = null;
        if ($ok !== null) return $ok;
        $conn->query("CREATE TABLE IF NOT EXISTS netmon_monitor_tb (
            monitor_id     INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name           VARCHAR(120) NOT NULL,
            mtype          VARCHAR(12)  NOT NULL DEFAULT 'ping',     -- ping | tcp | http | keyword
            host           VARCHAR(255) NOT NULL DEFAULT '',         -- IP o hostname (ping / tcp)
            port           INT          NULL,                        -- tcp
            url            VARCHAR(500) NOT NULL DEFAULT '',         -- http / keyword
            keyword        VARCHAR(200) NOT NULL DEFAULT '',
            keyword_invert TINYINT(1)   NOT NULL DEFAULT 0,          -- Down kapag NANDOON ang salita
            accepted_codes VARCHAR(60)  NOT NULL DEFAULT '200-299',
            ignore_tls     TINYINT(1)   NOT NULL DEFAULT 0,
            interval_s     INT          NOT NULL DEFAULT 60,
            retries        INT          NOT NULL DEFAULT 1,          -- ilang beses susubukan ulit bago Down
            retry_s        INT          NOT NULL DEFAULT 20,
            timeout_s      INT          NOT NULL DEFAULT 5,
            upside_down    TINYINT(1)   NOT NULL DEFAULT 0,          -- Up kapag hindi maabot
            category       VARCHAR(40)  NOT NULL DEFAULT 'Branch',   -- grupo sa board (Branch, Server, ...)
            location       VARCHAR(200) NOT NULL DEFAULT '',
            provider       VARCHAR(120) NOT NULL DEFAULT '',         -- ISP / vendor
            account_no     VARCHAR(120) NOT NULL DEFAULT '',         -- account / circuit no.
            bandwidth      VARCHAR(60)  NOT NULL DEFAULT '',
            contact        VARCHAR(200) NOT NULL DEFAULT '',         -- tao / hotline
            tags           VARCHAR(250) NOT NULL DEFAULT '',         -- comma-separated
            notes          TEXT         NULL,
            notify         TINYINT(1)   NOT NULL DEFAULT 1,          -- notification kapag Down / Up
            maint_until    DATETIME     NULL,                        -- Maintenance hanggang dito
            maint_note     VARCHAR(200) NOT NULL DEFAULT '',
            active         TINYINT(1)   NOT NULL DEFAULT 1,          -- 0 = Paused
            created_by     INT          NULL,
            created_at     DATETIME     NOT NULL,
            updated_by     INT          NULL,
            updated_at     DATETIME     NULL,
            KEY idx_cat (category)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        $conn->query("CREATE TABLE IF NOT EXISTS netmon_secret_tb (
            secret_id   INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            monitor_id  INT UNSIGNED NOT NULL,
            label       VARCHAR(100) NOT NULL DEFAULT '',            -- hal. Router admin, WinBox, Server iLO
            username    VARCHAR(200) NOT NULL DEFAULT '',
            secret_enc  TEXT         NULL,                           -- 'v1:' + base64(iv|tag|ciphertext)
            url         VARCHAR(500) NOT NULL DEFAULT '',
            note        VARCHAR(500) NOT NULL DEFAULT '',
            created_by  INT          NULL,
            created_at  DATETIME     NOT NULL,
            updated_at  DATETIME     NULL,
            KEY idx_mon (monitor_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        $conn->query("CREATE TABLE IF NOT EXISTS netmon_state_tb (
            monitor_id  INT UNSIGNED NOT NULL PRIMARY KEY,           -- 0 = ang worker mismo
            status      TINYINT      NULL,
            ping_ms     FLOAT        NULL,
            msg         VARCHAR(255) NOT NULL DEFAULT '',
            fail_count  INT          NOT NULL DEFAULT 0,
            last_check  DATETIME     NULL,
            next_check  DATETIME     NULL,
            last_change DATETIME     NULL,
            cert_expiry DATETIME     NULL,
            last_start  DATETIME     NULL,                           -- simula ng huling check
            check_req   DATETIME     NULL                            -- 'Check now' mula sa page
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        $conn->query("CREATE TABLE IF NOT EXISTS netmon_beat_tb (
            beat_id     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            monitor_id  INT UNSIGNED NOT NULL,
            status      TINYINT      NOT NULL,
            ping_ms     FLOAT        NULL,
            msg         VARCHAR(255) NOT NULL DEFAULT '',
            important   TINYINT(1)   NOT NULL DEFAULT 0,             -- nagbago ang status (incident)
            beat_at     DATETIME     NOT NULL,
            KEY idx_mon_time (monitor_id, beat_at),
            KEY idx_imp (important, beat_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        $conn->query("CREATE TABLE IF NOT EXISTS netmon_stat_tb (
            monitor_id  INT UNSIGNED NOT NULL,
            period      CHAR(1)      NOT NULL,                       -- h = bawat oras, d = bawat araw
            start_at    DATETIME     NOT NULL,
            up          INT          NOT NULL DEFAULT 0,
            down        INT          NOT NULL DEFAULT 0,
            ping_sum    DOUBLE       NOT NULL DEFAULT 0,
            ping_n      INT          NOT NULL DEFAULT 0,
            ping_min    FLOAT        NULL,
            ping_max    FLOAT        NULL,
            PRIMARY KEY (monitor_id, period, start_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        $r = $conn->query("SHOW TABLES LIKE 'netmon_stat_tb'");
        $ok = ($r && $r->num_rows > 0);
        if ($ok) netmon_schema_v2($conn);
        return $ok;
    }

    /*
     * Dagdag na settings (parang Uptime Kuma), 2026-12-07. Additive lang:
     * ADD COLUMN kapag wala pa. HUWAG sa loob ng transaction.
     */
    function netmon_schema_v2(mysqli $conn): void
    {
        $add = [
            'netmon_monitor_tb' => [
                'parent_id'        => 'INT UNSIGNED NULL AFTER category',                  // Monitor group (type = group)
                'description'      => 'TEXT NULL AFTER notes',                             // Markdown, ipinapakita sa board
                'resend_every'     => 'INT NOT NULL DEFAULT 0 AFTER notify',               // ulit ng notification bawat X Down (0 = hindi)
                'ping_count'       => 'INT NOT NULL DEFAULT 1 AFTER timeout_s',            // Max packets
                'ping_size'        => 'INT NOT NULL DEFAULT 56 AFTER ping_count',          // Packet size (bytes)
                'ping_per_timeout' => 'INT NOT NULL DEFAULT 2 AFTER ping_size',            // Per-ping timeout (s)
                'ping_numeric'     => 'TINYINT(1) NOT NULL DEFAULT 1 AFTER ping_per_timeout',
                'http_method'      => "VARCHAR(8) NOT NULL DEFAULT 'GET' AFTER url",
                'http_body'        => 'TEXT NULL AFTER http_method',
                'http_headers'     => 'TEXT NULL AFTER http_body',                         // JSON {"Header": "value"}
                'max_redirects'    => 'INT NOT NULL DEFAULT 10 AFTER http_headers',
                'auth_user'        => "VARCHAR(200) NOT NULL DEFAULT '' AFTER max_redirects", // HTTP basic / DB / MQTT / Redis
                'auth_pass_enc'    => 'TEXT NULL AFTER auth_user',                         // naka-encrypt (netmon_encrypt)
                'json_path'        => "VARCHAR(200) NOT NULL DEFAULT '' AFTER auth_pass_enc",
                'expect_op'        => "VARCHAR(10) NOT NULL DEFAULT '' AFTER json_path",   // == != contains < > <= >= exists
                'expect_value'     => "VARCHAR(255) NOT NULL DEFAULT '' AFTER expect_op",
                'dns_resolver'     => "VARCHAR(100) NOT NULL DEFAULT '' AFTER expect_value",
                'dns_type'         => "VARCHAR(8) NOT NULL DEFAULT 'A' AFTER dns_resolver",
                'svc_name'         => "VARCHAR(200) NOT NULL DEFAULT '' AFTER dns_type",   // systemd unit / container / MQTT topic
                'db_name'          => "VARCHAR(120) NOT NULL DEFAULT '' AFTER svc_name",
                'db_query'         => 'TEXT NULL AFTER db_name',
                'snmp_community'   => "VARCHAR(120) NOT NULL DEFAULT 'public' AFTER db_query",
                'snmp_oid'         => "VARCHAR(200) NOT NULL DEFAULT '1.3.6.1.2.1.1.3.0' AFTER snmp_community",
                'snmp_version'     => "VARCHAR(3) NOT NULL DEFAULT '2c' AFTER snmp_oid",
                'push_token'       => "VARCHAR(40) NOT NULL DEFAULT '' AFTER snmp_version",
                'manual_status'    => 'TINYINT NOT NULL DEFAULT 1 AFTER push_token',
                'cert_notify'      => 'TINYINT(1) NOT NULL DEFAULT 1 AFTER manual_status', // Certificate expiry notification
                'cert_days'        => 'INT NOT NULL DEFAULT 14 AFTER cert_notify',
                'domain_notify'    => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER cert_days',     // Domain name expiry (RDAP)
                'domain_days'      => 'INT NOT NULL DEFAULT 30 AFTER domain_notify',
            ],
            'netmon_state_tb' => [
                'down_count'      => 'INT NOT NULL DEFAULT 0',          // sunod-sunod na Down (para sa resend)
                'cert_warned'     => 'INT NULL',                        // huling babala ng cert (araw na natitira)
                'domain_expiry'   => 'DATETIME NULL',
                'domain_checked'  => 'DATETIME NULL',
                'domain_msg'      => "VARCHAR(255) NOT NULL DEFAULT ''",
                'domain_warned'   => 'INT NULL',
                'push_at'         => 'DATETIME NULL',                   // huling dating ng Push
                'push_status'     => 'TINYINT NULL',
                'push_msg'        => "VARCHAR(255) NOT NULL DEFAULT ''",
                'push_ping'       => 'FLOAT NULL',
            ],
        ];
        foreach ($add as $t => $cols) {
            $have = [];
            $r = $conn->query("SHOW COLUMNS FROM `$t`");
            while ($r && ($x = $r->fetch_row())) $have[$x[0]] = true;
            foreach ($cols as $c => $def) {
                if (isset($have[$c])) continue;
                if (!$conn->query("ALTER TABLE `$t` ADD COLUMN `$c` $def")) {
                    // AFTER <col> na wala pa (naunang ADD na pumalya): ilagay sa dulo
                    $conn->query("ALTER TABLE `$t` ADD COLUMN `$c` " . preg_replace('/\s+AFTER\s+\w+$/', '', $def));
                }
            }
        }
        $r = $conn->query("SHOW INDEX FROM netmon_monitor_tb WHERE Key_name = 'idx_push'");
        if ($r && !$r->num_rows) $conn->query('ALTER TABLE netmon_monitor_tb ADD INDEX idx_push (push_token)');
    }

    /*
     * Mga uri ng check, naka-grupo (parang Uptime Kuma).
     * OUTPUT: [grupo => [key => label]]
     */
    function netmon_type_groups(): array
    {
        return [
            'General' => [
                'http' => 'HTTP(s)', 'keyword' => 'HTTP(s) - Keyword', 'json' => 'HTTP(s) - Json Query', 'tcp' => 'TCP Port', 'ping' => 'Ping',
                'dns' => 'DNS', 'docker' => 'Docker / Podman Container (this server)', 'service' => 'System Service (this server)', 'websocket' => 'Websocket Upgrade',
            ],
            'Special' => ['group' => 'Group'],
            'Passive' => ['push' => 'Push', 'manual' => 'Manual'],
            'Specific' => ['smtp' => 'SMTP', 'snmp' => 'SNMP', 'mqtt' => 'MQTT', 'redis' => 'Redis', 'sip' => 'SIP Options Ping', 'steam' => 'Steam Game Server'],
            'Database' => ['mysql' => 'MySQL / MariaDB'],
        ];
    }
    function netmon_types(): array
    {
        $out = [];
        foreach (netmon_type_groups() as $g) $out += $g;
        return $out;
    }
    /* Uri na tumatakbo sa hiwalay na proseso (scripts/netmon_probe.php) */
    function netmon_probe_types(): array
    {
        return ['dns', 'docker', 'service', 'websocket', 'smtp', 'snmp', 'mqtt', 'redis', 'sip', 'steam', 'mysql'];
    }
    /* Default na port bawat uri */
    function netmon_default_port(string $t): ?int
    {
        return ['tcp' => null, 'dns' => 53, 'smtp' => 25, 'snmp' => 161, 'mqtt' => 1883, 'redis' => 6379, 'sip' => 5060, 'steam' => 27015, 'mysql' => 3306][$t] ?? null;
    }
    /* Mungkahing grupo (puwedeng iba) */
    function netmon_categories(): array
    {
        return ['Branch', 'Server', 'Network', 'ISP', 'CCTV', 'Other'];
    }
    function netmon_status_label($s): string
    {
        if ($s === null) return 'Waiting';
        return [NETMON_ST_DOWN => 'Down', NETMON_ST_UP => 'Up', NETMON_ST_PENDING => 'Pending', NETMON_ST_MAINT => 'Maintenance'][(int) $s] ?? 'Unknown';
    }

    /* IP o hostname lang (walang space, walang shell character) */
    function netmon_valid_host(string $h): bool
    {
        if ($h === '' || strlen($h) > 253) return false;
        if (filter_var($h, FILTER_VALIDATE_IP)) return true;
        return (bool) preg_match('/^(?=.{1,253}$)([a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?)(\.[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?)*$/i', $h);
    }

    /* "200-299,301" -> tama ba ang ayos */
    function netmon_valid_codes(string $c): bool
    {
        return (bool) preg_match('/^\s*\d{3}(\s*-\s*\d{3})?(\s*,\s*\d{3}(\s*-\s*\d{3})?)*\s*$/', $c);
    }
    function netmon_code_ok(int $code, string $spec): bool
    {
        foreach (explode(',', $spec) as $p) {
            $p = trim($p);
            if (preg_match('/^(\d{3})\s*-\s*(\d{3})$/', $p, $m)) { if ($code >= (int) $m[1] && $code <= (int) $m[2]) return true; }
            elseif ($p !== '' && (int) $p === $code) return true;
        }
        return false;
    }

    /*
     * Ihambing ang nakuha sa inaasahan (JSON query, DNS, SNMP, MQTT, MySQL).
     * OUTPUT: [ok(bool), paliwanag(string)]
     */
    function netmon_expect($got, string $op, string $want): array
    {
        if ($op === '') return [true, ''];
        $g = is_scalar($got) || $got === null ? (string) ($got === true ? 'true' : ($got === false ? 'false' : $got)) : json_encode($got, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $num = is_numeric($g) && is_numeric($want);
        switch ($op) {
            case 'exists':   $ok = $got !== null; break;
            case '==':       $ok = $num ? (float) $g == (float) $want : $g === $want; break;
            case '!=':       $ok = $num ? (float) $g != (float) $want : $g !== $want; break;
            case 'contains': $ok = $want !== '' && mb_stripos($g, $want) !== false; break;
            case '<':        $ok = $num && (float) $g < (float) $want; break;
            case '>':        $ok = $num && (float) $g > (float) $want; break;
            case '<=':       $ok = $num && (float) $g <= (float) $want; break;
            case '>=':       $ok = $num && (float) $g >= (float) $want; break;
            default:         $ok = false;
        }
        $show = mb_strlen($g) > 60 ? mb_substr($g, 0, 60) . '…' : $g;
        return [$ok, $op === 'exists' ? ($ok ? 'value exists' : 'value missing') : '"' . $show . '" ' . ($ok ? '' : 'not ') . $op . ' "' . $want . '"'];
    }

    /* JSON path: data.items[0].status  o  $.data.status */
    function netmon_json_path($data, string $path)
    {
        $path = preg_replace('/^\$\.?/', '', trim($path));
        if ($path === '') return $data;
        foreach (preg_split('/\.(?![^\[]*\])/', $path) as $part) {
            if (!preg_match('/^([^\[\]]*)((?:\[\d+\])*)$/', $part, $m)) return null;
            if ($m[1] !== '') { if (!is_array($data) || !array_key_exists($m[1], $data)) return null; $data = $data[$m[1]]; }
            if ($m[2] !== '' && preg_match_all('/\[(\d+)\]/', $m[2], $ix)) {
                foreach ($ix[1] as $i) { if (!is_array($data) || !array_key_exists((int) $i, $data)) return null; $data = $data[(int) $i]; }
            }
        }
        return $data;
    }

    /*
     * Laman ng Add / Edit form -> [malinis na data, errors{field: mensahe}]
     */
    function netmon_clean_input(array $p): array
    {
        $s = static fn(string $k, int $max) => mb_substr(trim((string) ($p[$k] ?? '')), 0, $max);
        $i = static fn(string $k, int $def, int $min, int $max) => max($min, min($max, (int) (($p[$k] ?? '') === '' ? $def : $p[$k])));
        $b = static fn(string $k) => !empty($p[$k]) && $p[$k] !== '0' ? 1 : 0;
        $t = $s('mtype', 12);
        $d = [
            'name' => $s('name', 120), 'mtype' => $t, 'host' => strtolower($s('host', 255)), 'port' => ($p['port'] ?? '') === '' ? null : (int) $p['port'],
            'url' => $s('url', 500), 'keyword' => $s('keyword', 200), 'keyword_invert' => $b('keyword_invert'),
            'accepted_codes' => $s('accepted_codes', 60) ?: '200-299', 'ignore_tls' => $b('ignore_tls'),
            'interval_s' => $i('interval_s', 60, 20, 86400), 'retries' => $i('retries', 1, 0, 10), 'retry_s' => $i('retry_s', 20, 10, 86400),
            'timeout_s' => $i('timeout_s', 5, 1, 60), 'upside_down' => $b('upside_down'),
            'category' => $s('category', 40) ?: 'Other', 'location' => $s('location', 200), 'provider' => $s('provider', 120),
            'account_no' => $s('account_no', 120), 'bandwidth' => $s('bandwidth', 60), 'contact' => $s('contact', 200),
            'tags' => implode(', ', array_slice(array_unique(array_filter(array_map(static fn($x) => mb_substr(trim($x), 0, 30), explode(',', (string) ($p['tags'] ?? ''))))), 0, 12)),
            'notes' => mb_substr(trim((string) ($p['notes'] ?? '')), 0, 20000), 'notify' => $b('notify'),
            // v2
            'parent_id' => (int) ($p['parent_id'] ?? 0) ?: null,
            'description' => mb_substr(trim((string) ($p['description'] ?? '')), 0, 5000),
            'resend_every' => $i('resend_every', 0, 0, 1000),
            'ping_count' => $i('ping_count', 1, 1, 10), 'ping_size' => $i('ping_size', 56, 16, 1472),
            'ping_per_timeout' => $i('ping_per_timeout', 2, 1, 10), 'ping_numeric' => $b('ping_numeric'),
            'http_method' => in_array(strtoupper($s('http_method', 8)), ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'], true) ? strtoupper($s('http_method', 8)) : 'GET',
            'http_body' => mb_substr((string) ($p['http_body'] ?? ''), 0, 20000), 'http_headers' => trim((string) ($p['http_headers'] ?? '')),
            'max_redirects' => $i('max_redirects', 10, 0, 20), 'auth_user' => $s('auth_user', 200),
            'json_path' => $s('json_path', 200), 'expect_op' => $s('expect_op', 10), 'expect_value' => $s('expect_value', 255),
            'dns_resolver' => $s('dns_resolver', 100), 'dns_type' => strtoupper($s('dns_type', 8)) ?: 'A',
            'svc_name' => $s('svc_name', 200), 'db_name' => $s('db_name', 120), 'db_query' => trim((string) ($p['db_query'] ?? '')),
            'snmp_community' => $s('snmp_community', 120) ?: 'public', 'snmp_oid' => $s('snmp_oid', 200) ?: '1.3.6.1.2.1.1.3.0',
            'snmp_version' => in_array($s('snmp_version', 3), ['1', '2c'], true) ? $s('snmp_version', 3) : '2c',
            'manual_status' => in_array((int) ($p['manual_status'] ?? 1), [0, 1, 3], true) ? (int) ($p['manual_status'] ?? 1) : 1,
            'cert_notify' => $b('cert_notify'), 'cert_days' => $i('cert_days', 14, 1, 365),
            'domain_notify' => $b('domain_notify'), 'domain_days' => $i('domain_days', 30, 1, 365),
        ];
        $e = [];
        if ($d['name'] === '') $e['name'] = 'Enter a display name.';
        if (!isset(netmon_types()[$t])) $e['mtype'] = 'Choose a monitor type.';
        $needHost = ['ping', 'tcp', 'dns', 'smtp', 'snmp', 'mqtt', 'redis', 'sip', 'steam', 'mysql'];
        $needUrl = ['http', 'keyword', 'json', 'websocket'];
        $needPort = ['tcp', 'smtp', 'snmp', 'mqtt', 'redis', 'sip', 'steam', 'mysql'];
        if (in_array($t, $needHost, true)) {
            if (!netmon_valid_host($d['host'])) $e['host'] = $t === 'dns' ? 'Enter the domain name to resolve (e.g. mail.koppel.ph).' : 'Enter an IP address or host name (e.g. 192.168.10.1).';
            $d['url'] = '';
        }
        if (in_array($t, $needPort, true)) {
            if ($d['port'] === null) $d['port'] = netmon_default_port($t);
            if ($d['port'] === null || $d['port'] < 1 || $d['port'] > 65535) $e['port'] = 'Enter a port from 1 to 65535.';
        } elseif ($t === 'dns') {
            $d['port'] = $d['port'] ?: 53;
        } else {
            $d['port'] = null;
        }
        if (in_array($t, $needUrl, true)) {
            $u = parse_url($d['url']);
            $schemes = $t === 'websocket' ? ['ws', 'wss'] : ['http', 'https'];
            if (!$u || !in_array(strtolower($u['scheme'] ?? ''), $schemes, true) || empty($u['host']) || !netmon_valid_host(strtolower(trim($u['host'], '[]')))) {
                $e['url'] = $t === 'websocket' ? 'Enter an address starting with ws:// or wss://' : 'Enter a full address starting with http:// or https://';
            } else {
                $d['host'] = strtolower(trim($u['host'], '[]'));
            }
            if ($t !== 'websocket' && !netmon_valid_codes($d['accepted_codes'])) $e['accepted_codes'] = 'Use codes like 200-299 or 200,301.';
            if ($d['http_headers'] !== '') {
                $h = json_decode($d['http_headers'], true);
                if (!is_array($h)) $e['http_headers'] = 'Headers must be JSON, e.g. {"Authorization": "Bearer …"}';
                else $d['http_headers'] = json_encode(array_slice($h, 0, 30, true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        } else {
            $d['http_method'] = 'GET'; $d['http_body'] = ''; $d['http_headers'] = '';
        }
        if (in_array($t, ['service', 'docker'], true)) {
            if (!preg_match('/^[A-Za-z0-9@._:-]{1,150}$/', $d['svc_name'])) $e['svc_name'] = $t === 'service' ? 'Enter the service name, e.g. httpd or mariadb.' : 'Enter the container name or ID.';
            $d['host'] = 'localhost';
        }
        if (in_array($t, ['group', 'push', 'manual'], true)) $d['host'] = '';
        if ($t === 'keyword' && $d['keyword'] === '') $e['keyword'] = 'Enter the word to look for.';
        if ($t !== 'keyword') { $d['keyword'] = ''; $d['keyword_invert'] = 0; }
        if ($t === 'json' && $d['json_path'] === '') $e['json_path'] = 'Enter the path to read, e.g. status or data.items[0].state';
        $ops = ['', '==', '!=', 'contains', '<', '>', '<=', '>=', 'exists'];
        if (!in_array($d['expect_op'], $ops, true)) $d['expect_op'] = '';
        if ($t === 'json' && $d['expect_op'] === '') $e['expect_op'] = 'Choose how to compare.';
        if ($t === 'dns') {
            if (!in_array($d['dns_type'], ['A', 'AAAA', 'CNAME', 'MX', 'NS', 'TXT', 'PTR', 'SOA', 'SRV', 'CAA'], true)) $e['dns_type'] = 'Choose a record type.';
            if ($d['dns_resolver'] !== '' && !filter_var($d['dns_resolver'], FILTER_VALIDATE_IP)) $e['dns_resolver'] = 'Enter the IP address of the DNS server (or leave blank).';
        }
        if ($t === 'snmp' && !preg_match('/^\.?\d+(\.\d+){1,40}$/', $d['snmp_oid'])) $e['snmp_oid'] = 'Enter a numeric OID, e.g. 1.3.6.1.2.1.1.3.0';
        if ($t === 'mysql' && $d['db_query'] !== '' && !preg_match('/^\s*(SELECT|SHOW)\b/i', $d['db_query'])) $e['db_query'] = 'Only SELECT or SHOW queries are allowed.';
        if ($t === 'mqtt' && $d['svc_name'] !== '' && preg_match('/[#+]/', $d['svc_name'])) $e['svc_name'] = 'Use one exact topic (no # or +).';
        if (!in_array($t, ['json', 'dns', 'snmp', 'mqtt', 'mysql'], true)) { $d['expect_op'] = ''; $d['expect_value'] = ''; }
        if ($t === 'group') $d['parent_id'] = null;   // isang antas lang ng grupo
        if ($d['timeout_s'] >= $d['interval_s']) $d['timeout_s'] = max(1, min(60, $d['interval_s'] - 1));
        if ($t === 'ping') $d['timeout_s'] = max($d['timeout_s'], min(60, $d['ping_per_timeout'] + (int) ceil(($d['ping_count'] - 1) * 0.2)));
        return [$d, $e];
    }

    /* Bagong Push token (para sa URL na tinatawag ng branch / script) */
    function netmon_new_token(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(18)), '+/', 'Az'), '=');
    }

    /* Domain na puwedeng tingnan sa RDAP (hindi IP; huling 2 o 3 bahagi) */
    function netmon_registrable_domain(string $host): ?string
    {
        $host = strtolower(trim($host, '.'));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) || strpos($host, '.') === false) return null;
        $p = explode('.', $host);
        $n = count($p);
        if ($n >= 3 && strlen($p[$n - 1]) === 2 && in_array($p[$n - 2], ['com', 'net', 'org', 'gov', 'edu', 'co', 'ac', 'or', 'ne', 'go', 'mil'], true)) return implode('.', array_slice($p, -3));
        return implode('.', array_slice($p, -2));
    }

    /*
     * Mga column ng netmon_monitor_tb na galing sa form (netmon_clean_input).
     * OUTPUT: [lahat, mga integer]  (ginagamit ng Save at ng Import)
     */
    function netmon_columns(): array
    {
        $cols = ['name', 'mtype', 'host', 'port', 'url', 'keyword', 'keyword_invert', 'accepted_codes', 'ignore_tls', 'interval_s', 'retries', 'retry_s',
                 'timeout_s', 'upside_down', 'category', 'location', 'provider', 'account_no', 'bandwidth', 'contact', 'tags', 'notes', 'notify',
                 'parent_id', 'description', 'resend_every', 'ping_count', 'ping_size', 'ping_per_timeout', 'ping_numeric',
                 'http_method', 'http_body', 'http_headers', 'max_redirects', 'auth_user', 'json_path', 'expect_op', 'expect_value',
                 'dns_resolver', 'dns_type', 'svc_name', 'db_name', 'db_query', 'snmp_community', 'snmp_oid', 'snmp_version',
                 'manual_status', 'cert_notify', 'cert_days', 'domain_notify', 'domain_days'];
        $ints = ['port', 'keyword_invert', 'ignore_tls', 'interval_s', 'retries', 'retry_s', 'timeout_s', 'upside_down', 'notify',
                 'parent_id', 'resend_every', 'ping_count', 'ping_size', 'ping_per_timeout', 'ping_numeric', 'max_redirects', 'manual_status',
                 'cert_notify', 'cert_days', 'domain_notify', 'domain_days', 'active'];
        return [$cols, $ints];
    }

    /*
     * Isulat ang isang entry (bago kapag $id = 0, kung hindi ay UPDATE).
     * DATA  : $d = malinis na data (netmon_clean_input); $extra = iba pang column
     *         (push_token, auth_pass_enc, active) na isasama lang kapag nandito
     * OUTPUT: monitor_id, o null kapag pumalya
     */
    function netmon_write(mysqli $conn, array $d, int $id, int $me, string $now, array $extra = []): ?int
    {
        [$cols, $ints] = netmon_columns();
        $vals = array_map(static fn($c) => $d[$c] ?? null, $cols);
        foreach ($extra as $c => $v) { $cols[] = $c; $vals[] = $v; }
        $types = implode('', array_map(static fn($c) => in_array($c, $ints, true) ? 'i' : 's', $cols));
        if ($id > 0) {
            $st = $conn->prepare('UPDATE netmon_monitor_tb SET ' . implode(', ', array_map(static fn($c) => "`$c` = ?", $cols)) . ', updated_by = ?, updated_at = ? WHERE monitor_id = ?');
            $args = array_merge($vals, [$me, $now, $id]);
            if ($st) $st->bind_param($types . 'isi', ...$args);
        } else {
            $st = $conn->prepare('INSERT INTO netmon_monitor_tb (' . implode(', ', array_map(static fn($c) => "`$c`", $cols)) . ', created_by, created_at) VALUES (' . implode(',', array_fill(0, count($cols) + 2, '?')) . ')');
            $args = array_merge($vals, [$me, $now]);
            if ($st) $st->bind_param($types . 'is', ...$args);
        }
        if (!$st || !$st->execute()) return null;
        $out = $id > 0 ? $id : (int) $conn->insert_id;
        $st->close();
        return $out;
    }

    /*
     * Passwords sa backup file: naka-lock sa passphrase na pinili ng nag-export
     * (PBKDF2-SHA256 + AES-256-GCM). Hindi ginagamit ang key ng server, kaya
     * mabubuksan sa ibang server (staging -> production).
     */
    function netmon_pack_secrets(array $data, string $pass): array
    {
        $salt = random_bytes(16);
        $iv = random_bytes(12);
        $iter = 200000;
        $key = hash_pbkdf2('sha256', $pass, $salt, $iter, 32, true);
        $tag = '';
        $ct = openssl_encrypt(json_encode($data, JSON_UNESCAPED_UNICODE), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'itsm-netmon-export');
        return ['kdf' => 'pbkdf2-sha256', 'iter' => $iter, 'salt' => base64_encode($salt), 'iv' => base64_encode($iv), 'tag' => base64_encode($tag), 'data' => base64_encode((string) $ct)];
    }
    function netmon_unpack_secrets(array $b, string $pass): ?array
    {
        $iter = (int) ($b['iter'] ?? 0);
        if (($b['kdf'] ?? '') !== 'pbkdf2-sha256' || $iter < 10000 || $iter > 2000000) return null;
        $salt = base64_decode((string) ($b['salt'] ?? ''), true);
        $iv = base64_decode((string) ($b['iv'] ?? ''), true);
        $tag = base64_decode((string) ($b['tag'] ?? ''), true);
        $ct = base64_decode((string) ($b['data'] ?? ''), true);
        if ($salt === false || $iv === false || $tag === false || $ct === false) return null;
        $key = hash_pbkdf2('sha256', $pass, $salt, $iter, 32, true);
        $plain = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'itsm-netmon-export');
        if ($plain === false) return null;
        $j = json_decode($plain, true);
        return is_array($j) ? $j : null;
    }

    /* ---------------------------------------------------------------- */
    /*  ENCRYPTION NG LOGIN DETAILS (AES-256-GCM)                        */
    /*  Key: <repo>/.realtime/netmon_key.php  (shared ng Production 1/2) */
    /*  NAWALA ANG KEY = hindi na mababasa ang mga password.             */
    /* ---------------------------------------------------------------- */
    function netmon_key_file(): string
    {
        return dirname(__DIR__, 3) . '/.realtime/netmon_key.php';
    }
    function netmon_key(): ?string
    {
        static $k = false;
        if ($k === false) {
            $k = null;
            $f = netmon_key_file();
            $v = is_readable($f) ? @include $f : null;
            if (is_string($v) && ($raw = base64_decode($v, true)) !== false && strlen($raw) === 32) $k = $raw;
        }
        return $k;
    }
    function netmon_key_ready(): bool { return netmon_key() !== null; }

    function netmon_encrypt(string $plain): ?string
    {
        $k = netmon_key();
        if ($k === null) return null;
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, $iv, $tag, 'netmon', 16);
        return $ct === false ? null : 'v1:' . base64_encode($iv . $tag . $ct);
    }
    function netmon_decrypt(?string $blob): ?string
    {
        $k = netmon_key();
        if ($k === null || !is_string($blob) || strncmp($blob, 'v1:', 3) !== 0) return null;
        $raw = base64_decode(substr($blob, 3), true);
        if ($raw === false || strlen($raw) < 28) return null;
        $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $k, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), 'netmon');
        return $pt === false ? null : $pt;
    }

    /* Buhay ba ang worker (scripts/netmon_worker.php)? Nag-a-update ito bawat ~5 segundo. */
    function netmon_service(mysqli $conn): array
    {
        $r = $conn->query('SELECT last_check, msg FROM netmon_state_tb WHERE monitor_id = 0');
        $row = $r ? $r->fetch_assoc() : null;
        $last = $row['last_check'] ?? null;
        return ['running' => $last !== null && (time() - strtotime($last)) < 30, 'last' => $last, 'info' => (string) ($row['msg'] ?? '')];
    }

    /* Mga user na makakatanggap ng Down / Up notification: aktibong admin */
    function netmon_notify_users(mysqli $conn): array
    {
        $out = [];
        $r = $conn->query("SELECT user_id FROM user_tb WHERE user_type = 'admin' AND (is_active = 1 OR is_active IS NULL)");
        while ($r && ($x = $r->fetch_row())) $out[] = (int) $x[0];
        return $out;
    }
}

/*
 * ============================================================================
 *  NetmonCheck - ISANG CHECK NA HINDI NAGHIHINTAY (para sabay-sabay)
 * ============================================================================
 *  ANO ITO : Sinisimulan ang check at sinisilip kung tapos na, para maraming
 *            entry ang sabay na nasusuri (hindi nagkakapila ang timeout).
 *              ping            -> /usr/bin/ping (packets, size, per-ping timeout)
 *              tcp             -> async socket
 *              http/keyword/json -> curl_multi (method, headers, body, basic auth)
 *              iba pa (netmon_probe_types) -> scripts/netmon_probe.php (hiwalay na proseso)
 *  GAMIT   : $c = NetmonCheck::start($monitorRow);   (CLI / worker lang)
 *            $c->addTo($curlMulti);                    (http)
 *            $res = $c->poll();   // null = hindi pa tapos
 *  DATA    : row ng netmon_monitor_tb (auth_pass_enc ay binubuksan dito)
 *  OUTPUT  : ['ok' => bool, 'ping' => ms|null, 'msg' => string, 'cert' => 'Y-m-d H:i:s'|null]
 * ============================================================================
 */
if (!class_exists('NetmonCheck')) {
    class NetmonCheck
    {
        public array $m;
        public float $t0;
        public float $deadline;
        private string $kind = '';  // ping | probe
        private $proc = null;
        private $pipes = [];
        private string $out = '';
        private $sock = null;     // tcp
        public $ch = null;        // http (curl)
        public string $body = '';
        private ?array $result = null;
        public $multi = null;

        public static function probePath(): string
        {
            return dirname(__DIR__, 3) . '/scripts/netmon_probe.php';
        }

        public static function start(array $m): self
        {
            $c = new self();
            $c->m = $m;
            $c->t0 = microtime(true);
            $to = max(1, min(60, (int) $m['timeout_s']));
            $c->deadline = $c->t0 + $to + 1.5;
            $host = (string) $m['host'];
            $t = (string) $m['mtype'];
            if (in_array($t, netmon_probe_types(), true) || $t === 'rdap') {
                $m['auth_pass'] = netmon_decrypt($m['auth_pass_enc'] ?? null) ?? '';
                unset($m['auth_pass_enc'], $m['notes'], $m['description']);
                $c->kind = 'probe';
                $c->deadline = $c->t0 + $to + 3;
                $c->proc = @proc_open([PHP_BINARY, '-d', 'display_errors=0', self::probePath()], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $c->pipes);
                if (!is_resource($c->proc)) { $c->result = ['ok' => false, 'ping' => null, 'msg' => 'Cannot start the probe']; return $c; }
                fwrite($c->pipes[0], json_encode($m, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                fclose($c->pipes[0]);
                stream_set_blocking($c->pipes[1], false);
                stream_set_blocking($c->pipes[2], false);
                return $c;
            }
            switch ($t) {
                case 'ping':
                    if (!netmon_valid_host($host)) { $c->result = ['ok' => false, 'ping' => null, 'msg' => 'Invalid host']; break; }
                    $n = max(1, min(10, (int) ($m['ping_count'] ?? 1)));
                    $per = max(1, min(10, (int) ($m['ping_per_timeout'] ?? 2)));
                    $cmd = [is_executable('/usr/bin/ping') ? '/usr/bin/ping' : 'ping', '-c', (string) $n, '-W', (string) $per, '-w', (string) $to,
                            '-s', (string) max(16, min(1472, (int) ($m['ping_size'] ?? 56)))];
                    if ($n > 1) array_push($cmd, '-i', '0.2');
                    if (!isset($m['ping_numeric']) || (int) $m['ping_numeric'] === 1) $cmd[] = '-n';
                    $cmd[] = $host;
                    $c->kind = 'ping';
                    $c->deadline = $c->t0 + $to + 1.5;
                    $c->proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $c->pipes);
                    if (!is_resource($c->proc)) { $c->result = ['ok' => false, 'ping' => null, 'msg' => 'Cannot run ping']; break; }
                    stream_set_blocking($c->pipes[1], false);
                    stream_set_blocking($c->pipes[2], false);
                    break;
                case 'tcp':
                    if (!netmon_valid_host($host)) { $c->result = ['ok' => false, 'ping' => null, 'msg' => 'Invalid host']; break; }
                    $target = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? "[$host]" : $host;
                    $c->deadline = $c->t0 + $to;
                    $s = @stream_socket_client("tcp://$target:" . (int) $m['port'], $errno, $errstr, $to, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
                    if (!$s) { $c->result = ['ok' => false, 'ping' => null, 'msg' => $errstr ?: 'Connection failed']; break; }
                    stream_set_blocking($s, false);
                    $c->sock = $s;
                    break;
                case 'http':
                case 'keyword':
                case 'json':
                    $ch = curl_init((string) $m['url']);
                    $proto = CURLPROTO_HTTP | CURLPROTO_HTTPS;
                    $method = strtoupper((string) ($m['http_method'] ?? 'GET')) ?: 'GET';
                    $hdr = ['Accept: */*', 'Cache-Control: no-cache'];
                    foreach ((array) json_decode((string) ($m['http_headers'] ?? ''), true) as $k => $v) {
                        if (is_string($k) && preg_match('/^[A-Za-z0-9-]{1,80}$/', $k) && is_scalar($v)) $hdr[] = $k . ': ' . str_replace(["\r", "\n"], '', (string) $v);
                    }
                    $redir = max(0, min(20, (int) ($m['max_redirects'] ?? 10)));
                    $opts = [
                        CURLOPT_PROTOCOLS => $proto, CURLOPT_REDIR_PROTOCOLS => $proto,
                        CURLOPT_FOLLOWLOCATION => $redir > 0, CURLOPT_MAXREDIRS => $redir,
                        CURLOPT_CONNECTTIMEOUT => $to, CURLOPT_TIMEOUT => $to,
                        CURLOPT_RETURNTRANSFER => false, CURLOPT_HEADER => false,
                        CURLOPT_USERAGENT => 'ITSM-NetworkMonitor/1.0',
                        CURLOPT_SSL_VERIFYPEER => empty($m['ignore_tls']), CURLOPT_SSL_VERIFYHOST => empty($m['ignore_tls']) ? 2 : 0,
                        CURLOPT_CERTINFO => true, CURLOPT_NOSIGNAL => true,
                        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_NOBODY => $method === 'HEAD',
                        CURLOPT_WRITEFUNCTION => function ($ch, $data) use ($c) {
                            if (strlen($c->body) < 1048576) $c->body .= $data;   // 1 MB lang ang binabasa
                            return strlen($data);
                        },
                    ];
                    $body = (string) ($m['http_body'] ?? '');
                    if ($body !== '' && !in_array($method, ['GET', 'HEAD'], true)) {
                        $opts[CURLOPT_POSTFIELDS] = $body;
                        $j = json_decode($body, true);
                        $hasCT = (bool) preg_grep('/^content-type:/i', $hdr);
                        if (!$hasCT) $hdr[] = 'Content-Type: ' . (is_array($j) ? 'application/json' : 'application/x-www-form-urlencoded');
                    }
                    $opts[CURLOPT_HTTPHEADER] = $hdr;
                    if (($m['auth_user'] ?? '') !== '') {
                        $opts[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
                        $opts[CURLOPT_USERPWD] = $m['auth_user'] . ':' . (netmon_decrypt($m['auth_pass_enc'] ?? null) ?? '');
                    }
                    curl_setopt_array($ch, $opts);
                    $c->ch = $ch;
                    break;
                default:
                    $c->result = ['ok' => false, 'ping' => null, 'msg' => 'This type is checked by the worker itself'];
            }
            return $c;
        }

        public function addTo($multi): void
        {
            if ($this->ch && !$this->multi) { curl_multi_add_handle($multi, $this->ch); $this->multi = $multi; }
        }

        /* Tapos na ba? (para sa http: tawagin pagkatapos ma-process ang curl_multi) */
        public function poll(?array $curlDone = null): ?array
        {
            if ($this->result !== null) return $this->finish();
            $now = microtime(true);
            if ($this->proc) {
                $this->out .= (string) stream_get_contents($this->pipes[1]);
                $st = proc_get_status($this->proc);
                if ($st['running'] && $now < $this->deadline) return null;
                if ($st['running']) { proc_terminate($this->proc, 9); $this->result = ['ok' => false, 'ping' => null, 'msg' => 'Timeout']; return $this->finish(); }
                $this->out .= (string) stream_get_contents($this->pipes[1]);
                $err = trim((string) stream_get_contents($this->pipes[2]));
                if ($this->kind === 'probe') {
                    $j = json_decode(trim(substr($this->out, (int) strrpos("\n" . rtrim($this->out), "\n"))), true);
                    $this->result = is_array($j) && isset($j['ok'])
                        ? ['ok' => (bool) $j['ok'], 'ping' => isset($j['ping']) ? round((float) $j['ping'], 2) : null, 'msg' => (string) ($j['msg'] ?? ''), 'cert' => $j['cert'] ?? null, 'expiry' => $j['expiry'] ?? null]
                        : ['ok' => false, 'ping' => null, 'msg' => 'Probe error: ' . mb_substr($err ?: trim($this->out) ?: 'no output', 0, 180)];
                    return $this->finish();
                }
                // ping: "3 packets transmitted, 2 received, 33% packet loss" + "rtt min/avg/max/mdev = a/b/c/d ms"
                $sent = preg_match('/(\d+) packets transmitted, (\d+) (?:packets )?received/', $this->out, $pk) ? (int) $pk[1] : 0;
                $got = $sent ? (int) $pk[2] : 0;
                if ($got > 0) {
                    $avg = preg_match('#= [\d.]+/([\d.]+)/#', $this->out, $mm) ? (float) $mm[1] : (preg_match('/time[=<]([\d.]+)\s*ms/', $this->out, $mm) ? (float) $mm[1] : null);
                    $this->result = ['ok' => true, 'ping' => $avg === null ? null : round($avg, 2),
                                     'msg' => $sent > 1 ? "$got/$sent replies" . ($got < $sent ? ' (' . round(100 - 100 * $got / $sent) . '% loss)' : '') : 'Reply from ' . $this->m['host']];
                } else {
                    $msg = 'No reply (timeout)' . ($sent > 1 ? ", 0/$sent" : '');
                    if (preg_match('/(Destination \w+ Unreachable|unknown host|Name or service not known|Temporary failure in name resolution)/i', $this->out . ' ' . $err, $mm)) $msg = $mm[1];
                    elseif ($err !== '') $msg = mb_substr($err, 0, 200);
                    $this->result = ['ok' => false, 'ping' => null, 'msg' => $msg];
                }
                return $this->finish();
            }
            if ($this->sock) {
                $r = null; $w = [$this->sock]; $e = [$this->sock];
                $n = @stream_select($r, $w, $e, 0, 0);
                if ($n > 0 && $w) {
                    $peer = @stream_socket_get_name($this->sock, true);
                    $this->result = $peer !== false
                        ? ['ok' => true, 'ping' => round(($now - $this->t0) * 1000, 2), 'msg' => 'Port ' . (int) $this->m['port'] . ' is open']
                        : ['ok' => false, 'ping' => null, 'msg' => 'Connection refused'];
                } elseif ($n > 0 && $e) {
                    $this->result = ['ok' => false, 'ping' => null, 'msg' => 'Connection failed'];
                } elseif ($now >= $this->deadline) {
                    $this->result = ['ok' => false, 'ping' => null, 'msg' => 'Timeout (port ' . (int) $this->m['port'] . ')'];
                } else {
                    return null;
                }
                return $this->finish();
            }
            if ($this->ch) {
                if ($curlDone === null) {
                    if ($now < $this->deadline + 2) return null;
                    $this->result = ['ok' => false, 'ping' => null, 'msg' => 'Timeout'];
                    return $this->finish();
                }
                $code = (int) curl_getinfo($this->ch, CURLINFO_RESPONSE_CODE);
                $ms = round((float) curl_getinfo($this->ch, CURLINFO_TOTAL_TIME) * 1000, 2);
                $cert = null;
                foreach ((array) curl_getinfo($this->ch, CURLINFO_CERTINFO) as $ci) {
                    if (!empty($ci['Expire date'])) { $tt = strtotime($ci['Expire date']); if ($tt) { $cert = date('Y-m-d H:i:s', $tt); break; } }
                }
                if ($curlDone['result'] !== CURLE_OK) {
                    $this->result = ['ok' => false, 'ping' => null, 'msg' => mb_substr(curl_error($this->ch) ?: curl_strerror($curlDone['result']), 0, 200), 'cert' => $cert];
                } elseif (!netmon_code_ok($code, (string) $this->m['accepted_codes'])) {
                    $this->result = ['ok' => false, 'ping' => $ms, 'msg' => 'Status code ' . $code, 'cert' => $cert];
                } elseif ($this->m['mtype'] === 'keyword') {
                    $has = mb_stripos($this->body, (string) $this->m['keyword']) !== false;
                    $want = empty($this->m['keyword_invert']);
                    $this->result = $has === $want
                        ? ['ok' => true, 'ping' => $ms, 'msg' => $code . ' · keyword ' . ($want ? 'found' : 'not found'), 'cert' => $cert]
                        : ['ok' => false, 'ping' => $ms, 'msg' => $code . ' · keyword ' . ($want ? 'not found' : 'found'), 'cert' => $cert];
                } elseif ($this->m['mtype'] === 'json') {
                    $data = json_decode($this->body, true);
                    if ($data === null && trim($this->body) !== 'null') {
                        $this->result = ['ok' => false, 'ping' => $ms, 'msg' => $code . ' · the reply is not JSON', 'cert' => $cert];
                    } else {
                        [$ok, $why] = netmon_expect(netmon_json_path($data, (string) $this->m['json_path']), (string) $this->m['expect_op'], (string) $this->m['expect_value']);
                        $this->result = ['ok' => $ok, 'ping' => $ms, 'msg' => $this->m['json_path'] . ': ' . $why, 'cert' => $cert];
                    }
                } else {
                    $this->result = ['ok' => true, 'ping' => $ms, 'msg' => 'Status code ' . $code, 'cert' => $cert];
                }
                return $this->finish();
            }
            $this->result = $this->result ?? ['ok' => false, 'ping' => null, 'msg' => 'Unknown check'];
            return $this->finish();
        }

        private function finish(): array
        {
            if ($this->proc) {
                foreach ($this->pipes as $p) if (is_resource($p)) fclose($p);
                @proc_close($this->proc);
                $this->proc = null;
            }
            if ($this->sock) { @fclose($this->sock); $this->sock = null; }
            if ($this->ch) {
                if ($this->multi) @curl_multi_remove_handle($this->multi, $this->ch);
                curl_close($this->ch);
                $this->ch = null;
            }
            $r = $this->result + ['cert' => null];
            $r['msg'] = mb_substr((string) $r['msg'], 0, 250);
            return $r;
        }
    }
}
