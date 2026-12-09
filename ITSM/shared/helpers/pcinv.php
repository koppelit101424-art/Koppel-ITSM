<?php
/*
 * ============================================================================
 *  PC INVENTORY  (shared/helpers/pcinv.php)
 * ============================================================================
 *  ANO ITO : Listahan ng mga PC / device sa network. Dalawang pinagkukunan:
 *              1) AGENT  - maliit na script sa bawat PC (hostname, naka-login
 *                 na user, specs, IP, MAC). Pinaka-tiyak. (Koppel PC Monitor app: agent/KoppelPCMonitor-Setup.exe)
 *              2) SCAN   - mula sa server mismo (ARP cache: ip neigh / arp -n;
 *                 opsyonal na nmap). Para mahuli ang walang agent (printer, phone).
 *            Nakadugtong sa Asset ledger (item_id) at puwedeng isabit sa
 *            Network Monitor para sa up/down. May "Connect RDP" (direct, sariling
 *            AD login) at credential vault (naka-encrypt, HINDI galing sa scan).
 *
 *  GAMIT   : require_once .../shared/helpers/pcinv.php;
 *              pcinv_schema($conn)                         -> gawa ng tables (additive)
 *              pcinv_upsert_agent($conn, $data)            -> ulat ng agent (+ cpu/ram/disks/internet)
 *              pcinv_agent_commands($conn, $id, $data)    -> utos pabalik sa agent (rename)
 *              pcinv_upsert_scan($conn, $rows)             -> galing sa ARP / nmap
 *              pcinv_token($conn) / pcinv_token_set()      -> enrolment token ng agent
 *              pcinv_arp_scan()                            -> [[ip, mac], ...] (walang install)
 *              pcinv_mark_offline($conn)                   -> offline kapag tagal nang walang ulat
 *
 *  DATA    : pcinv_device_tb, pcinv_cred_tb, pcinv_rdp_log_tb ; system_settings
 *            (pcinv_*). Encryption: ginagamit ang netmon key (.realtime).
 *  OUTPUT  : tingnan bawat function.
 * ============================================================================
 */

require_once __DIR__ . '/netmon.php';   // netmon_encrypt / netmon_decrypt / netmon_key (shared app key)

if (!function_exists('pcinv_schema')) {

    /* ---------------------------------------------------------------- SCHEMA */
    function pcinv_schema(mysqli $conn): bool
    {
        static $ok = null;
        if ($ok !== null) return $ok;
        $conn->query("CREATE TABLE IF NOT EXISTS pcinv_device_tb (
            pc_id        INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            mac          VARCHAR(17)  NOT NULL DEFAULT '',          -- AA:BB:CC:DD:EE:FF ('' kung di alam)
            hostname     VARCHAR(255) NOT NULL DEFAULT '',
            ip           VARCHAR(45)  NOT NULL DEFAULT '',
            vendor       VARCHAR(120) NOT NULL DEFAULT '',          -- galing sa OUI o sa agent
            dtype        VARCHAR(16)  NOT NULL DEFAULT 'pc',        -- pc|laptop|printer|phone|server|other
            os           VARCHAR(255) NOT NULL DEFAULT '',
            logged_user  VARCHAR(150) NOT NULL DEFAULT '',          -- naka-login nang huling ulat (agent)
            domain       VARCHAR(120) NOT NULL DEFAULT '',
            cpu          VARCHAR(255) NOT NULL DEFAULT '',
            ram          VARCHAR(80)  NOT NULL DEFAULT '',
            disk         VARCHAR(120) NOT NULL DEFAULT '',
            serial       VARCHAR(150) NOT NULL DEFAULT '',
            model        VARCHAR(150) NOT NULL DEFAULT '',
            manufacturer VARCHAR(120) NOT NULL DEFAULT '',
            item_id      INT          NULL,                         -- link sa Asset ledger (items / laptop_pc_specs)
            source       VARCHAR(12)  NOT NULL DEFAULT 'scan',      -- agent|scan|arp|manual
            agent_ver    VARCHAR(30)  NOT NULL DEFAULT '',
            rdp_port     INT          NOT NULL DEFAULT 3389,
            rdp_enabled  TINYINT(1)   NOT NULL DEFAULT 1,
            online       TINYINT(1)   NOT NULL DEFAULT 0,
            first_seen   DATETIME     NOT NULL,
            last_seen    DATETIME     NOT NULL,                      -- anumang nakita (scan o agent)
            last_report  DATETIME     NULL,                          -- huling ulat ng agent
            notes        VARCHAR(500) NOT NULL DEFAULT '',
            KEY idx_mac (mac),
            KEY idx_host (hostname),
            KEY idx_ip (ip),
            KEY idx_item (item_id),
            KEY idx_online (online)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

        $conn->query("CREATE TABLE IF NOT EXISTS pcinv_cred_tb (
            cred_id    INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            pc_id      INT UNSIGNED NOT NULL,
            label      VARCHAR(100) NOT NULL DEFAULT '',            -- hal. Local admin, BIOS
            username   VARCHAR(200) NOT NULL DEFAULT '',
            secret_enc TEXT         NULL,                           -- 'v1:' + base64(iv|tag|ct) (netmon key)
            note       VARCHAR(500) NOT NULL DEFAULT '',
            created_by INT          NULL,
            created_at DATETIME     NOT NULL,
            updated_at DATETIME     NULL,
            KEY idx_pc (pc_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

        $conn->query("CREATE TABLE IF NOT EXISTS pcinv_rdp_log_tb (
            log_id     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            pc_id      INT UNSIGNED NOT NULL,
            user_id    INT          NULL,                           -- sino ang nag-connect
            target_ip  VARCHAR(45)  NOT NULL DEFAULT '',
            created_at DATETIME     NOT NULL,
            KEY idx_pc (pc_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

        // v1.3.12: paalam kay user bago mag-remote (Koppel pop-up na may pangalan ng IT; parang AnyDesk)
        $conn->query("CREATE TABLE IF NOT EXISTS pcinv_remote_req_tb (
            req_id      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            req_key     CHAR(32)     NOT NULL,                      -- random; hawak ng page ng IT at ng agent
            pc_id       INT UNSIGNED NOT NULL,
            user_id     INT          NULL,                           -- IT na nagre-request
            by_name     VARCHAR(150) NOT NULL DEFAULT '',            -- ipinapakita kay user
            by_title    VARCHAR(150) NOT NULL DEFAULT '',
            status      VARCHAR(10)  NOT NULL DEFAULT 'pending',     -- pending|shown|allowed|denied|expired|failed|cancelled
            msg         VARCHAR(255) NOT NULL DEFAULT '',
            created_at  DATETIME     NOT NULL,
            answered_at DATETIME     NULL,
            UNIQUE KEY uq_key (req_key),
            KEY idx_pc (pc_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

        // v1.3 (Koppel PC Monitor 1.3): resources, internet, display name, rename (additive).
        // Isang beses lang (kapag wala pa ang huling column) - iwas metadata lock sa bawat ulat.
        $has = $conn->query("SHOW COLUMNS FROM pcinv_device_tb LIKE 'rename_at'");
        if ($has && $has->num_rows === 0) $conn->query("ALTER TABLE pcinv_device_tb
            ADD COLUMN IF NOT EXISTS display_name VARCHAR(150) NOT NULL DEFAULT '' AFTER hostname,
            ADD COLUMN IF NOT EXISTS cpu_pct      TINYINT UNSIGNED NULL,
            ADD COLUMN IF NOT EXISTS ram_total_mb INT UNSIGNED NULL,
            ADD COLUMN IF NOT EXISTS ram_used_mb  INT UNSIGNED NULL,
            ADD COLUMN IF NOT EXISTS disks_json   TEXT NULL,
            ADD COLUMN IF NOT EXISTS internet     TINYINT(1) NULL,
            ADD COLUMN IF NOT EXISTS internet_ms  INT UNSIGNED NULL,
            ADD COLUMN IF NOT EXISTS metrics_at   DATETIME NULL,
            ADD COLUMN IF NOT EXISTS rename_to    VARCHAR(15) NOT NULL DEFAULT '',
            ADD COLUMN IF NOT EXISTS rename_state VARCHAR(16) NOT NULL DEFAULT '',
            ADD COLUMN IF NOT EXISTS rename_msg   VARCHAR(255) NOT NULL DEFAULT '',
            ADD COLUMN IF NOT EXISTS rename_at    DATETIME NULL");

        // v1.3.2 (Koppel PC Monitor 1.3.2): GPU, temperatura, Remote Desktop, USB history (additive).
        // Sariling gate (hw_json) - ang lumang gate (rename_at) ay umiiral na sa staging.
        $has = $conn->query("SHOW COLUMNS FROM pcinv_device_tb LIKE 'hw_json'");
        if ($has && $has->num_rows === 0) {
            $conn->query("ALTER TABLE pcinv_device_tb
                ADD COLUMN IF NOT EXISTS gpu_pct   TINYINT UNSIGNED NULL,
                ADD COLUMN IF NOT EXISTS rdp_state VARCHAR(12) NOT NULL DEFAULT '',
                ADD COLUMN IF NOT EXISTS hw_json   TEXT NULL");
            $conn->query("CREATE TABLE IF NOT EXISTS pcinv_usb_tb (
                usb_id   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                pc_id    INT UNSIGNED NOT NULL,
                drive    VARCHAR(8)   NOT NULL DEFAULT '',
                label    VARCHAR(60)  NOT NULL DEFAULT '',
                model    VARCHAR(80)  NOT NULL DEFAULT '',
                size     BIGINT UNSIGNED NOT NULL DEFAULT 0,
                user     VARCHAR(150) NOT NULL DEFAULT '',             -- naka-login noong isinaksak
                seen_at  DATETIME     NOT NULL,
                KEY idx_pc (pc_id, seen_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        }

        // v1.3.3: remote control (shadow) - estado + session ng user; "Use for remote" na credential (additive)
        $has = $conn->query("SHOW COLUMNS FROM pcinv_device_tb LIKE 'support_state'");
        if ($has && $has->num_rows === 0) {
            $conn->query("ALTER TABLE pcinv_device_tb
                ADD COLUMN IF NOT EXISTS support_state VARCHAR(12) NOT NULL DEFAULT '',
                ADD COLUMN IF NOT EXISTS session_id    SMALLINT NULL");
        }
        // v1.3.4: local admin ng PC (iniulat ng agent) -> username ng RDP / Remote control (additive)
        $has = $conn->query("SHOW COLUMNS FROM pcinv_device_tb LIKE 'local_admin'");
        if ($has && $has->num_rows === 0) {
            $conn->query("ALTER TABLE pcinv_device_tb
                ADD COLUMN IF NOT EXISTS local_admin      VARCHAR(64) NOT NULL DEFAULT '',
                ADD COLUMN IF NOT EXISTS local_admins_json TEXT NULL");
        }
        // Live status: gaano kadalas nag-uulat ang PC (minuto) -> batayan ng offline (additive)
        $has = $conn->query("SHOW COLUMNS FROM pcinv_device_tb LIKE 'report_mins'");
        if ($has && $has->num_rows === 0) {
            $conn->query("ALTER TABLE pcinv_device_tb ADD COLUMN IF NOT EXISTS report_mins TINYINT UNSIGNED NULL");
        }
        // v1.3.15: domain account / group sa Administrators ng PC (hal. KOPPEL\Domain Admins) (additive)
        $has = $conn->query("SHOW COLUMNS FROM pcinv_device_tb LIKE 'domain_admins_json'");
        if ($has && $has->num_rows === 0) {
            $conn->query("ALTER TABLE pcinv_device_tb ADD COLUMN IF NOT EXISTS domain_admins_json TEXT NULL");
        }
        // v1.3.19: auto-enroll - sariling key bawat PC (hash lang ang naka-save), walang token sa install (additive)
        $has = $conn->query("SHOW COLUMNS FROM pcinv_device_tb LIKE 'agent_key'");
        if ($has && $has->num_rows === 0) {
            $conn->query("ALTER TABLE pcinv_device_tb
                ADD COLUMN IF NOT EXISTS agent_key    CHAR(64)    NULL,                    -- sha256 ng key ng PC
                ADD COLUMN IF NOT EXISTS enroll_state VARCHAR(10) NOT NULL DEFAULT '',     -- '' (token) | approved | pending
                ADD COLUMN IF NOT EXISTS enroll_ip    VARCHAR(45) NOT NULL DEFAULT '',
                ADD COLUMN IF NOT EXISTS enrolled_at  DATETIME    NULL,
                ADD INDEX IF NOT EXISTS idx_agent_key (agent_key)");
        }
        $has = $conn->query("SHOW COLUMNS FROM pcinv_cred_tb LIKE 'use_remote'");
        if ($has && $has->num_rows === 0) {
            $conn->query("ALTER TABLE pcinv_cred_tb ADD COLUMN IF NOT EXISTS use_remote TINYINT(1) NOT NULL DEFAULT 0");
        }

        $r = $conn->query("SHOW TABLES LIKE 'pcinv_device_tb'");
        $ok = ($r && $r->num_rows > 0);
        return $ok;
    }

    /* ---------------------------------------------------------------- SETTINGS */
    function pcinv_setting(mysqli $conn, string $key, string $default): string
    {
        static $cache = null;
        if ($cache === null) {
            $cache = [];
            $res = @$conn->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'pcinv\\_%'");
            foreach ($res ? $res->fetch_all() : [] as [$k, $v]) $cache[$k] = (string) $v;
        }
        return $cache[$key] ?? $default;
    }
    function pcinv_enabled(mysqli $conn): bool { return pcinv_setting($conn, 'pcinv_enabled', '0') === '1'; }
    function pcinv_offline_mins(mysqli $conn): int { $m = (int) pcinv_setting($conn, 'pcinv_offline_mins', '10'); return $m >= 1 && $m <= 1440 ? $m : 10; }
    function pcinv_scan_ranges(mysqli $conn): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', pcinv_setting($conn, 'pcinv_scan_ranges', '')))));
    }

    /* Enrolment token ng agent: naka-encrypt (para maipakita sa admin at maikabit sa GPO) */
    function pcinv_token(mysqli $conn): string
    {
        $enc = pcinv_setting($conn, 'pcinv_agent_token', '');
        if ($enc === '') return '';
        return (string) (netmon_decrypt($enc) ?? '');
    }
    function pcinv_token_set(mysqli $conn, string $plain): bool
    {
        $enc = netmon_encrypt($plain);
        if ($enc === null) return false;                           // walang key
        $st = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('pcinv_agent_token', ?)
                              ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $st->bind_param('s', $enc);
        $ok = $st->execute();
        $st->close();
        return $ok;
    }

    /* ---------------------------------------------------------------- RENAME */
    /* Pangalan ng Windows computer (NetBIOS): 1-15, letra/numero/gitling, hindi puro numero */
    function pcinv_valid_pcname(string $n): bool
    {
        return (bool) preg_match('/^(?![0-9]+$)(?!-)[A-Za-z0-9-]{1,15}(?<!-)$/', $n);
    }

    /*
     * Pagkatapos ng ulat: i-update ang estado ng rename at ibalik ang utos para sa agent.
     *   rename_state: pending (naghihintay sa agent) | restart (napalitan, kailangang i-restart)
     *                 | done (bagong pangalan na) | failed (tingnan ang rename_msg)
     * OUTPUT: ['rename' => 'NEWNAME'] o []
     */
    function pcinv_agent_commands(mysqli $conn, int $id, array $d): array
    {
        $st = $conn->prepare("SELECT hostname, rename_to, rename_state FROM pcinv_device_tb WHERE pc_id = ? LIMIT 1");
        $st->bind_param('i', $id); $st->execute();
        $row = $st->get_result()->fetch_assoc(); $st->close();
        if (!$row || $row['rename_to'] === '') return [];
        $to = $row['rename_to']; $state = $row['rename_state'];

        $set = static function (string $state, string $msg) use ($conn, $id): void {
            $st = $conn->prepare("UPDATE pcinv_device_tb SET rename_state = ?, rename_msg = ?, rename_at = NOW() WHERE pc_id = ?");
            $st->bind_param('ssi', $state, $msg, $id); $st->execute(); $st->close();
        };

        if (strcasecmp((string) $row['hostname'], $to) === 0) {
            if ($state !== 'done') $set('done', 'Renamed');
            return [];
        }
        $res = $d['rename_result'] ?? null;
        if (is_array($res) && strcasecmp((string) ($res['to'] ?? ''), $to) === 0) {
            $ok  = !empty($res['ok']);
            $msg = mb_substr(trim((string) ($res['msg'] ?? '')), 0, 255);
            $set($ok ? 'restart' : 'failed', $ok ? ($msg !== '' ? $msg : 'Renamed - restart the PC to finish') : ($msg !== '' ? $msg : 'Rename failed'));
            return [];
        }
        return $state === 'pending' ? ['rename' => $to] : [];
    }

    /* ---------------------------------------------------------------- NORMALIZE */
    function pcinv_norm_mac(string $mac): string
    {
        $h = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $mac));
        if (strlen($h) !== 12) return '';
        return implode(':', str_split($h, 2));
    }

    /* ---------------------------------------------------------------- UPSERT */
    /*
     * Hanapin ang device: MAC muna (pinaka-stable), tapos hostname, tapos IP.
     * OUTPUT: pc_id o 0.
     */
    function pcinv_find(mysqli $conn, string $mac, string $hostname, string $ip): int
    {
        if ($mac !== '') {
            $st = $conn->prepare("SELECT pc_id FROM pcinv_device_tb WHERE mac = ? LIMIT 1");
            $st->bind_param('s', $mac); $st->execute();
            $id = (int) ($st->get_result()->fetch_row()[0] ?? 0); $st->close();
            if ($id) return $id;
        }
        if ($hostname !== '') {
            $st = $conn->prepare("SELECT pc_id FROM pcinv_device_tb WHERE mac = '' AND hostname = ? LIMIT 1");
            $st->bind_param('s', $hostname); $st->execute();
            $id = (int) ($st->get_result()->fetch_row()[0] ?? 0); $st->close();
            if ($id) return $id;
        }
        if ($ip !== '') {
            $st = $conn->prepare("SELECT pc_id FROM pcinv_device_tb WHERE mac = '' AND hostname = '' AND ip = ? LIMIT 1");
            $st->bind_param('s', $ip); $st->execute();
            $id = (int) ($st->get_result()->fetch_row()[0] ?? 0); $st->close();
            if ($id) return $id;
        }
        return 0;
    }

    /*
     * Ulat ng agent. $d: mac, hostname, ip, os, user, domain, cpu, ram, disk,
     * serial, model, manufacturer, dtype, agent_ver. OUTPUT: pc_id o 0 (error).
     */
    /**
     * USB / flash drive history: itala kapag may removable drive na wala sa huling ulat.
     * Tinatawag BAGO i-update ang disks_json (kailangan ang dating listahan).
     */
    function pcinv_usb_seen(mysqli $conn, int $id, array $disks, string $user): void
    {
        $now = array_values(array_filter($disks, static fn($k) => !empty($k['removable'])));
        if (!$now) return;
        $prev = [];
        $st = $conn->prepare("SELECT disks_json FROM pcinv_device_tb WHERE pc_id = ?");
        $st->bind_param('i', $id); $st->execute();
        $row = $st->get_result()->fetch_row(); $st->close();
        foreach (json_decode((string) ($row[0] ?? ''), true) ?: [] as $k)
            if (!empty($k['removable'])) $prev[] = ($k['drive'] ?? '') . '|' . ($k['label'] ?? '') . '|' . round((float) ($k['size'] ?? 0));
        $ins = $conn->prepare("INSERT INTO pcinv_usb_tb (pc_id, drive, label, model, size, user, seen_at) VALUES (?, ?, ?, ?, ?, ?, NOW())");
        if (!$ins) return;
        foreach ($now as $k) {
            if (in_array($k['drive'] . '|' . $k['label'] . '|' . round((float) $k['size']), $prev, true)) continue;
            $size = (int) $k['size'];
            $ins->bind_param('isssis', $id, $k['drive'], $k['label'], $k['model'], $size, $user);
            $ins->execute();
        }
        $ins->close();
    }

    function pcinv_upsert_agent(mysqli $conn, array $d, int $forceId = 0): int
    {
        pcinv_schema($conn);
        $mac  = pcinv_norm_mac((string) ($d['mac'] ?? ''));
        $host = trim((string) ($d['hostname'] ?? ''));
        $ip   = trim((string) ($d['ip'] ?? ''));
        if ($mac === '' && $host === '') return 0;                 // kulang ang pagkakakilanlan
        $now  = date('Y-m-d H:i:s');
        // 1.3.19: may key ang PC -> ang device ng key (hindi hinahanap sa MAC; hindi maaagaw ng iba)
        $id   = $forceId > 0 ? $forceId : pcinv_find($conn, $mac, $host, $ip);

        $f = static fn($k, $max = 255) => mb_substr(trim((string) ($d[$k] ?? '')), 0, $max);
        $dtype = in_array($d['dtype'] ?? '', ['pc', 'laptop', 'printer', 'phone', 'server', 'other'], true) ? $d['dtype'] : 'pc';
        $cols = [
            'mac' => $mac, 'hostname' => $host, 'ip' => $ip, 'os' => $f('os'),
            'logged_user' => $f('user', 150), 'domain' => $f('domain', 120), 'cpu' => $f('cpu'),
            'ram' => $f('ram', 80), 'disk' => $f('disk', 120), 'serial' => $f('serial', 150),
            'model' => $f('model', 150), 'manufacturer' => $f('manufacturer', 120),
            'vendor' => $f('manufacturer', 120), 'dtype' => $dtype, 'agent_ver' => $f('agent_ver', 30),
        ];
        // Resources (Koppel PC Monitor 1.3+). Hindi kasama sa lumang agent -> hindi ginagalaw.
        $metrics = [];
        if (array_key_exists('cpu_pct', $d) || array_key_exists('disks', $d)) {
            $num = static fn($k, $max) => isset($d[$k]) && is_numeric($d[$k]) ? max(0, min($max, (int) round((float) $d[$k]))) : null;
            $int = static fn($v, $min, $max) => is_numeric($v) && $v >= $min && $v <= $max ? (int) round((float) $v) : null;
            $disks = [];
            foreach (is_array($d['disks'] ?? null) ? array_slice($d['disks'], 0, 26) : [] as $k) {
                if (!is_array($k)) continue;
                $disks[] = [
                    'drive' => mb_substr((string) ($k['drive'] ?? ''), 0, 8), 'label' => mb_substr((string) ($k['label'] ?? ''), 0, 60),
                    'fs' => mb_substr((string) ($k['fs'] ?? ''), 0, 12),
                    'size' => max(0, (float) ($k['size'] ?? 0)), 'free' => max(0, (float) ($k['free'] ?? 0)), 'avail' => max(0, (float) ($k['avail'] ?? 0)),
                    'media' => in_array($k['media'] ?? '', ['SSD', 'HDD', 'SCM'], true) ? $k['media'] : '',
                    'bus' => mb_substr(preg_replace('/[^A-Za-z]/', '', (string) ($k['bus'] ?? '')), 0, 8),
                    'model' => mb_substr((string) ($k['model'] ?? ''), 0, 80),
                    'removable' => !empty($k['removable']),
                    'health' => in_array($k['health'] ?? '', ['Healthy', 'Warning', 'Unhealthy'], true) ? $k['health'] : '',
                    'temp' => $int($k['temp'] ?? null, 1, 120), 'temp_max' => $int($k['temp_max'] ?? null, 1, 150),
                    'wear' => $int($k['wear'] ?? null, 0, 100),
                ];
            }
            $gpus = [];
            foreach (is_array($d['gpus'] ?? null) ? array_slice($d['gpus'], 0, 6) : [] as $g) {
                if (!is_array($g) || trim((string) ($g['name'] ?? '')) === '') continue;
                $gpus[] = [
                    'name' => mb_substr(trim((string) $g['name']), 0, 120), 'driver' => mb_substr((string) ($g['driver'] ?? ''), 0, 40),
                    'vram_mb' => $int($g['vram_mb'] ?? null, 0, 1048576), 'temp' => $int($g['temp'] ?? null, 1, 130), 'pct' => $int($g['pct'] ?? null, 0, 100),
                ];
            }
            $metrics = [
                'cpu_pct' => $num('cpu_pct', 100), 'ram_total_mb' => $num('ram_total_mb', 16777215), 'ram_used_mb' => $num('ram_used_mb', 16777215),
                'disks_json' => json_encode($disks), 'internet' => isset($d['internet']) ? (!empty($d['internet']) ? 1 : 0) : null,
                'internet_ms' => $num('internet_ms', 600000), 'metrics_at' => $now,
            ];
            if (isset($d['interval']) && is_numeric($d['interval'])) $metrics['report_mins'] = max(1, min(60, (int) $d['interval']));   // 1.3.9+
            if (array_key_exists('gpus', $d) || array_key_exists('rdp', $d)) {   // 1.3.2+
                $metrics['gpu_pct'] = $num('gpu_pct', 100);
                $metrics['rdp_state'] = in_array($d['rdp'] ?? '', ['on', 'off', 'policy_on', 'policy_off', 'home'], true) ? $d['rdp'] : '';
                $metrics['hw_json'] = json_encode(['gpus' => $gpus, 'board_temp' => $int($d['board_temp'] ?? null, 1, 120)]);
            }
            if (array_key_exists('support', $d)) {   // 1.3.3+
                $metrics['support_state'] = in_array($d['support'] ?? '', ['ready', 'partial', 'off', 'home'], true) ? $d['support'] : '';
                $metrics['session_id'] = $int($d['session_id'] ?? null, 1, 65535);
            }
            if (array_key_exists('local_admins', $d)) {   // 1.3.4+: local admins ng PC (pangalan lang, walang password)
                $adm = [];
                foreach (is_array($d['local_admins']) ? array_slice($d['local_admins'], 0, 20) : [] as $a) {
                    $n = is_array($a) ? preg_replace('/[^\p{L}\p{N}_.\- ]/u', '', (string) ($a['name'] ?? '')) : '';
                    if ($n === '') continue;
                    $adm[] = ['name' => mb_substr($n, 0, 64), 'enabled' => !empty($a['enabled']), 'builtin' => !empty($a['builtin']), 'signed_in' => !empty($a['signed_in'])];
                }
                // Una = pinaka-angkop (inayos na ng agent); hindi ang naka-login na user, hindi naka-disable
                // Kung ang naka-login lang ang admin ng PC (hal. "koppel"), iyon na ang gagamitin
                $pick = '';
                foreach ($adm as $a) { if ($a['enabled'] && !$a['signed_in']) { $pick = $a['name']; break; } }
                if ($pick === '') foreach ($adm as $a) { if ($a['enabled']) { $pick = $a['name']; break; } }
                $metrics['local_admin'] = $pick;
                $metrics['local_admins_json'] = json_encode($adm);
            }
            if (array_key_exists('domain_admins', $d)) {   // 1.3.15: hal. KOPPEL\Domain Admins (pangalan lang)
                $dom = [];
                foreach (is_array($d['domain_admins']) ? array_slice($d['domain_admins'], 0, 20) : [] as $a) {
                    $n = is_array($a) ? preg_replace('/[^\p{L}\p{N}_.\-\\\\ $]/u', '', (string) ($a['name'] ?? '')) : '';
                    if ($n === '' || strpos($n, '\\') === false) continue;
                    $dom[] = ['name' => mb_substr($n, 0, 120), 'group' => !empty($a['group'])];
                }
                $metrics['domain_admins_json'] = json_encode($dom);
            }
        }
        if ($id && isset($disks)) pcinv_usb_seen($conn, $id, $disks, $f('user', 150));
        if ($id) {
            // Huwag burahin ang value gamit ang blangko (bahagyang ulat); i-set lang ang may laman
            $set = ['source = \'agent\'', 'online = 1', 'last_seen = ?', 'last_report = ?'];
            $types = 'ss'; $vals = [$now, $now];
            foreach ($cols as $k => $v) {
                if ($v === '' && !in_array($k, ['logged_user', 'ip'], true)) continue;  // user/ip puwedeng mag-reset
                $set[] = "$k = ?"; $types .= 's'; $vals[] = $v;
            }
            foreach ($metrics as $k => $v) { $set[] = "$k = ?"; $types .= 's'; $vals[] = $v === null ? null : (string) $v; }
            $types .= 'i'; $vals[] = $id;
            $st = $conn->prepare('UPDATE pcinv_device_tb SET ' . implode(', ', $set) . ' WHERE pc_id = ?');
            $st->bind_param($types, ...$vals);
            $st->execute(); $st->close();
            return $id;
        }
        $st = $conn->prepare("INSERT INTO pcinv_device_tb
            (mac, hostname, ip, vendor, dtype, os, logged_user, domain, cpu, ram, disk, serial, model, manufacturer, source, agent_ver, online, first_seen, last_seen, last_report)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,'agent',?,1,?,?,?)");
        $st->bind_param('ssssssssssssssssss',
            $cols['mac'], $cols['hostname'], $cols['ip'], $cols['vendor'], $cols['dtype'], $cols['os'],
            $cols['logged_user'], $cols['domain'], $cols['cpu'], $cols['ram'], $cols['disk'], $cols['serial'],
            $cols['model'], $cols['manufacturer'], $cols['agent_ver'], $now, $now, $now);
        $st->execute();
        $id = (int) $st->insert_id;
        $st->close();
        if ($id && isset($disks)) pcinv_usb_seen($conn, $id, $disks, $f('user', 150));
        if ($id && $metrics) {
            $set = []; $types = ''; $vals = [];
            foreach ($metrics as $k => $v) { $set[] = "$k = ?"; $types .= 's'; $vals[] = $v === null ? null : (string) $v; }
            $types .= 'i'; $vals[] = $id;
            $st = $conn->prepare('UPDATE pcinv_device_tb SET ' . implode(', ', $set) . ' WHERE pc_id = ?');
            $st->bind_param($types, ...$vals);
            $st->execute(); $st->close();
        }
        return $id;
    }

    /*
     * Galing sa scan (ARP / nmap). $rows: [['ip'=>, 'mac'=>, 'hostname'=>?, 'vendor'=>?], ...]
     * Hindi binubura ang datos ng agent; dinadagdagan lang ang IP/last_seen/online.
     * OUTPUT: bilang ng na-upsert.
     */
    function pcinv_upsert_scan(mysqli $conn, array $rows): int
    {
        pcinv_schema($conn);
        $now = date('Y-m-d H:i:s');
        $n = 0;
        foreach ($rows as $r) {
            $mac  = pcinv_norm_mac((string) ($r['mac'] ?? ''));
            $ip   = trim((string) ($r['ip'] ?? ''));
            $host = trim((string) ($r['hostname'] ?? ''));
            if ($mac === '' && $ip === '') continue;
            $id = pcinv_find($conn, $mac, $host, $ip);
            if ($id) {
                // Panatilihin ang hostname ng agent; palitan lang kung blangko
                // May Koppel PC Monitor: ang ulat NITO lang ang batayan ng online (ang ARP cache
                // ng server ay naglalaman pa ng PC kahit ilang minuto na itong patay)
                $st = $conn->prepare("UPDATE pcinv_device_tb SET ip = IF(source = 'agent', ip, ?),
                    online = IF(source = 'agent', online, 1), last_seen = IF(source = 'agent', last_seen, ?),
                    mac = IF(mac = '', ?, mac),
                    hostname = IF(hostname = '', ?, hostname),
                    vendor = IF(vendor = '', ?, vendor)
                    WHERE pc_id = ?");
                $ven = mb_substr((string) ($r['vendor'] ?? ''), 0, 120);
                $st->bind_param('sssssi', $ip, $now, $mac, $host, $ven, $id);
                $st->execute(); $st->close();
            } else {
                $ven = mb_substr((string) ($r['vendor'] ?? ''), 0, 120);
                $st = $conn->prepare("INSERT INTO pcinv_device_tb
                    (mac, hostname, ip, vendor, source, online, first_seen, last_seen)
                    VALUES (?,?,?,?,'scan',1,?,?)");
                $st->bind_param('ssssss', $mac, $host, $ip, $ven, $now, $now);
                $st->execute(); $st->close();
            }
            $n++;
        }
        return $n;
    }

    /* Offline kapag tagal nang walang nakita (last_seen) */
    function pcinv_mark_offline(mysqli $conn): int
    {
        pcinv_schema($conn);
        $mins = pcinv_offline_mins($conn);
        // May agent: offline kapag lumampas sa 2 ulat na hindi dumating (min. 3 minuto)
        $conn->query("UPDATE pcinv_device_tb SET online = 0 WHERE online = 1 AND source = 'agent'
            AND (last_report IS NULL OR last_report < (NOW() - INTERVAL GREATEST(3, IFNULL(report_mins, 1) * 2 + 1) MINUTE))");
        $n = $conn->affected_rows;
        // Scan lang (printer, phone...): ayon sa Settings
        $conn->query("UPDATE pcinv_device_tb SET online = 0 WHERE online = 1 AND source <> 'agent' AND last_seen < (NOW() - INTERVAL $mins MINUTE)");
        return $n + $conn->affected_rows;
    }

    /**
     * Naka-AD ba ang PC? (ayon sa iniulat na domain; ang workgroup ay "X (workgroup)")
     * OUTPUT: FQDN ng domain (hal. koppel.local) o ''.
     */
    function pcinv_ad_domain(string $domain): string
    {
        $d = strtolower(trim($domain));
        if ($d === '' || strpos($d, '(workgroup)') !== false || $d === 'workgroup') return '';
        return preg_match('/^[a-z0-9][a-z0-9.-]{0,250}$/', $d) ? $d : '';
    }

    /* ---------------------------------------------------------------- AUTO-ENROLL (1.3.19)
     *  Walang token sa install: ang PC ay nagpaparehistro (enroll) at binibigyan ng SARILING key.
     *  Office network (Settings > PC Inventory) = approved agad; iba = pending (Approve sa PC Inventory).
     *  Hash (sha256) lang ng key ang nasa database.
     */
    function pcinv_auto_enroll(mysqli $conn): bool { return pcinv_setting($conn, 'pcinv_auto_enroll', '1') === '1'; }

    /** Office network: naka-set sa Settings, o default = private ranges + /16 ng server mismo. */
    function pcinv_enroll_nets(mysqli $conn): array
    {
        $set = array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', pcinv_setting($conn, 'pcinv_enroll_nets', '')))));
        if ($set) return $set;
        $nets = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '127.0.0.0/8'];
        $srv = (string) ($_SERVER['SERVER_ADDR'] ?? '');
        if (filter_var($srv, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) { $o = explode('.', $srv); $nets[] = "$o[0].$o[1].0.0/16"; }
        return $nets;
    }
    function pcinv_ip_in(string $ip, string $cidr): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return false;
        if (preg_match('~^(\d{1,3}(?:\.\d{1,3}){3})-(\d{1,3})$~', $cidr, $m)) {          // 192.168.1.1-254
            $base = ip2long($m[1]); $end = ($base & ~255) | (int) $m[2]; $x = ip2long($ip);
            return $x >= $base && $x <= $end;
        }
        [$net, $bits] = array_pad(explode('/', $cidr, 2), 2, '32');
        $n = ip2long($net); $b = (int) $bits;
        if ($n === false || $b < 0 || $b > 32) return false;
        $mask = $b === 0 ? 0 : (~0 << (32 - $b)) & 0xFFFFFFFF;
        return (ip2long($ip) & $mask) === ($n & $mask);
    }
    function pcinv_office_ip(mysqli $conn, string $ip): bool
    {
        foreach (pcinv_enroll_nets($conn) as $c) if (pcinv_ip_in($ip, $c)) return true;
        return false;
    }

    /** PC ayon sa key. OUTPUT: ['pc_id' => .., 'enroll_state' => ..] o null. */
    function pcinv_key_device(mysqli $conn, string $key): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $key)) return null;
        $h = hash('sha256', $key);
        $st = $conn->prepare("SELECT pc_id, enroll_state FROM pcinv_device_tb WHERE agent_key = ? LIMIT 1");
        if (!$st) return null;                                     // wala pa ang column
        $st->bind_param('s', $h); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        return $r ?: null;
    }

    /**
     * Pagpaparehistro ng PC (walang token). $d = buong ulat ng agent.
     * OUTPUT: ['ok' => bool, 'code' => http, 'key' => .., 'state' => approved|pending, 'id' => pc_id, 'msg' => ..]
     */
    function pcinv_enroll(mysqli $conn, array $d, string $ip): array
    {
        pcinv_schema($conn);
        if (!pcinv_auto_enroll($conn)) return ['ok' => false, 'code' => 401, 'msg' => 'Automatic connection is turned off in Koppel ITSM - add a token'];
        // Limit: hanggang 30 bagong pagpaparehistro bawat IP kada oras (iwas pagbaha ng pekeng PC)
        $st = $conn->prepare("SELECT COUNT(*) FROM pcinv_device_tb WHERE enroll_ip = ? AND enrolled_at > (NOW() - INTERVAL 1 HOUR)");
        $st->bind_param('s', $ip); $st->execute();
        $n = (int) $st->get_result()->fetch_row()[0]; $st->close();
        if ($n >= 30) return ['ok' => false, 'code' => 429, 'msg' => 'Too many new PCs from this address - try again later'];
        $id = pcinv_upsert_agent($conn, $d);
        if (!$id) return ['ok' => false, 'code' => 422, 'msg' => 'Need at least a MAC or hostname'];
        $key = bin2hex(random_bytes(32));
        $h = hash('sha256', $key);
        $state = pcinv_office_ip($conn, $ip) ? 'approved' : 'pending';
        $st = $conn->prepare("UPDATE pcinv_device_tb SET agent_key = ?, enroll_state = ?, enroll_ip = ?, enrolled_at = NOW() WHERE pc_id = ?");
        $st->bind_param('sssi', $h, $state, $ip, $id); $st->execute(); $st->close();
        if ($state === 'pending') $conn->query("UPDATE pcinv_device_tb SET online = 0 WHERE pc_id = " . (int) $id);
        return ['ok' => true, 'code' => 200, 'key' => $key, 'state' => $state, 'id' => $id];
    }

    /* ---------------------------------------------------------------- REMOTE: PAALAM KAY USER (1.3.12)
     *  1. IT: Connect RDP -> pcinv_ask_create() -> 'pending'
     *  2. Agent ng PC (poll kada ~4 s habang may naka-login) -> pcinv_ask_agent(poll) -> 'shown'
     *     -> Koppel pop-up: "<pangalan> (<posisyon>) ... Allow / Deny"
     *  3. Agent -> pcinv_ask_agent(answer) -> allowed | denied | expired | failed
     *  4. Page ng IT (pcinv_rdp&mode=status) -> kapag allowed, saka lang ibibigay ang koppel-rdp:// link
     *  Pagka-Allow, ang agent mismo ang nagbubukas ng shadow nang walang Windows Yes/No (ilang minuto lang).
     */
    if (!defined('PCINV_ASK_SECS')) define('PCINV_ASK_SECS', 60);     // oras ni user para sumagot

    /** Kaya ba ng Koppel PC Monitor ng PC na ito ang Koppel pop-up? */
    function pcinv_ask_supported(string $ver): bool
    {
        return preg_match('/^\d+\.\d+\.\d+/', $ver) === 1 && version_compare($ver, '1.3.12', '>=');
    }

    /** Lumang request na walang sagot -> expired. */
    function pcinv_ask_expire(mysqli $conn): void
    {
        $lim = PCINV_ASK_SECS + 20;   // + oras ng pagdating sa PC
        $conn->query("UPDATE pcinv_remote_req_tb SET status = 'expired', answered_at = NOW()
            WHERE status IN ('pending','shown') AND created_at < (NOW() - INTERVAL $lim SECOND)");
    }

    /** Bagong request (kinakansela ang luma sa parehong PC). OUTPUT: req_key */
    function pcinv_ask_create(mysqli $conn, int $pc, int $uid): string
    {
        $conn->query("UPDATE pcinv_remote_req_tb SET status = 'cancelled', answered_at = NOW() WHERE pc_id = $pc AND status IN ('pending','shown')");
        $name = ''; $title = '';
        $st = $conn->prepare("SELECT fullname, position FROM user_tb WHERE user_id = ? LIMIT 1");
        if ($st) {
            $st->bind_param('i', $uid); $st->execute();
            $u = $st->get_result()->fetch_assoc() ?: []; $st->close();
            $name = trim((string) ($u['fullname'] ?? '')); $title = trim((string) ($u['position'] ?? ''));
        }
        if (preg_match('~^(n/?a|none|-+|\.+)$~i', $title)) $title = '';
        if ($name === '') $name = trim((string) ($_SESSION['fullname'] ?? '')) ?: 'IT Support';
        $name = mb_substr($name, 0, 150); $title = mb_substr($title, 0, 150);
        $key = bin2hex(random_bytes(16));
        $st = $conn->prepare("INSERT INTO pcinv_remote_req_tb (req_key, pc_id, user_id, by_name, by_title, status, created_at) VALUES (?, ?, ?, ?, ?, 'pending', NOW())");
        $st->bind_param('siiss', $key, $pc, $uid, $name, $title); $st->execute(); $st->close();
        return $key;
    }

    /** Request ayon sa key (para sa page ng IT). */
    function pcinv_ask_get(mysqli $conn, string $key): ?array
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $key)) return null;
        pcinv_ask_expire($conn);
        $st = $conn->prepare("SELECT *, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age FROM pcinv_remote_req_tb WHERE req_key = ? LIMIT 1");
        $st->bind_param('s', $key); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        return $r ?: null;
    }

    /**
     * Galing sa agent (pcinv_agent.php):
     *   { poll: true, ask_mac, ask_host }                    -> { ask: { key, by, title, secs } } o {}
     *   { answer: key, result: allow|deny|timeout|failed, msg, ask_mac, ask_host }
     * Ang PC ay kinikilala sa mac/hostname (gaya ng ulat); sariling request lang ang nakikita.
     * Magaan: walang schema check (tinatawag kada ilang segundo).
     */
    function pcinv_ask_agent(mysqli $conn, array $d, int $forcePc = 0): array
    {
        // ask_mac / ask_host (hindi mac / hostname): sa lumang server, tinatanggihan ito (422) sa halip na
        // ituring na ulat na walang laman (na bubura sa IP / user ng PC).
        $pc = $forcePc > 0 ? $forcePc : pcinv_find($conn, pcinv_norm_mac((string) ($d['ask_mac'] ?? '')), trim((string) ($d['ask_host'] ?? '')), '');
        if (!$pc) return [];
        if (!empty($d['answer'])) {
            $key = (string) $d['answer'];
            $map = ['allow' => 'allowed', 'deny' => 'denied', 'timeout' => 'expired', 'failed' => 'failed'];
            $status = $map[(string) ($d['result'] ?? '')] ?? '';
            if ($status === '' || !preg_match('/^[0-9a-f]{32}$/', $key)) return [];
            $msg = mb_substr(trim((string) ($d['msg'] ?? '')), 0, 255);
            $st = $conn->prepare("UPDATE pcinv_remote_req_tb SET status = ?, msg = ?, answered_at = NOW()
                WHERE req_key = ? AND pc_id = ? AND status IN ('pending','shown')");
            if (!$st) return [];
            $st->bind_param('sssi', $status, $msg, $key, $pc); $st->execute();
            $ok = $st->affected_rows > 0; $st->close();
            return ['saved' => $ok];
        }
        $lim = PCINV_ASK_SECS + 20;
        $st = $conn->prepare("SELECT req_key, by_name, by_title, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age
            FROM pcinv_remote_req_tb WHERE pc_id = ? AND status = 'pending' AND created_at >= (NOW() - INTERVAL $lim SECOND)
            ORDER BY req_id DESC LIMIT 1");
        if (!$st) return [];                                   // wala pa ang table (lumang schema)
        $st->bind_param('i', $pc); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r) return [];
        $st = $conn->prepare("UPDATE pcinv_remote_req_tb SET status = 'shown' WHERE req_key = ? AND status = 'pending'");
        $st->bind_param('s', $r['req_key']); $st->execute(); $st->close();
        return ['ask' => ['key' => $r['req_key'], 'by' => $r['by_name'], 'title' => $r['by_title'], 'secs' => PCINV_ASK_SECS]];
    }

    /* ---------------------------------------------------------------- ARP SCAN (walang install) */
    /*
     * Binabasa ang ARP cache ng server (mga device na nakausap na nito).
     * OUTPUT: [['ip'=>, 'mac'=>], ...]  (mga valid na MAC lang)
     */
    function pcinv_arp_scan(): array
    {
        $out = [];
        $seen = [];
        $cmds = ['ip -4 neigh show 2>/dev/null', 'arp -an 2>/dev/null'];
        foreach ($cmds as $cmd) {
            $txt = @shell_exec($cmd);
            if (!is_string($txt) || $txt === '') continue;
            foreach (preg_split('/\r?\n/', $txt) as $line) {
                if (!preg_match('/(\d{1,3}(?:\.\d{1,3}){3}).*?((?:[0-9a-f]{2}:){5}[0-9a-f]{2})/i', $line, $m)) continue;
                $ip = $m[1]; $mac = pcinv_norm_mac($m[2]);
                if ($mac === '' || $mac === '00:00:00:00:00:00' || isset($seen[$mac])) continue;
                $seen[$mac] = true;
                $out[] = ['ip' => $ip, 'mac' => $mac, 'hostname' => pcinv_rdns($ip)];
            }
            if ($out) break;   // sapat na ang unang gumana
        }
        return $out;
    }

    /* Hostname mula sa IP (reverse DNS; tahimik kung wala) */
    function pcinv_rdns(string $ip): string
    {
        $h = @gethostbyaddr($ip);
        if (!is_string($h) || $h === '' || $h === $ip) return '';
        return mb_substr(explode('.', $h)[0], 0, 255);
    }
}
