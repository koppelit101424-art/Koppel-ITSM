<?php
/*
 * ============================================================================
 *  LOGGER  (User Logs + System Logs)
 * ============================================================================
 *  ANO ITO : Iisang lugar na nagre-record ng LAHAT ng nangyayari sa system,
 *            sa table na "activity_logs". Dalawang uri:
 *
 *              USER LOGS   - ginawa ng tao: login, logout, add, edit, delete,
 *                            export, print, pagbukas ng page, atbp.
 *              SYSTEM LOGS - galing sa system: PHP error/warning, SQL error,
 *                            fatal error, email na naipadala / pumalya,
 *                            HTTP error, mabagal na request, atbp.
 *
 *  GAMIT   : Kusang gumagana. Kasama na ito sa includes/auth.php,
 *            user/includes/auth.php at shared/helpers/config_path.php, kaya
 *            abot nito ang lahat ng page at AJAX ng admin at user portal.
 *            Bawat request ay KUSANG nilo-log (tingnan: itsm_log_request()).
 *
 *            Kung gusto ng mas malinaw na log sa isang lugar:
 *
 *              log_activity('delete', 'inventory', 'deleted Laptop(5)',
 *                           ['item_id' => 5]);
 *              -> "Juan Cruz(12) deleted Laptop(5)"
 *
 *  AYOS NG USER LOG (lagi): Full name(id) action target(id)
 *            Ang "Full name(id)" ay kusang idinadagdag ng logger sa unahan;
 *            ang isinusulat lang ng tumatawag ay "action target(id)".
 *              log_system('error', 'backup_failed', 'Backup failed: disk full');
 *
 *            Kapag tinawag ang log_activity(), hindi na gagawa ng kusang log
 *            para sa request na iyon (walang doble).
 *
 *  DATA    : $_SESSION (sino), $_SERVER (IP, URL), $_GET / $_POST (ano ang
 *            ipinasa; ang password, token, atbp. ay tinatakpan ng "***").
 *            Database: sariling connection gamit ang includes/db.php.
 *
 *  OUTPUT  : Mga row sa table na activity_logs. Kusang ginagawa ang table
 *            kapag wala pa. Makikita sa Admin > Administration > Logs.
 *            Kapag hindi maabot ang database, sa PHP error log ang bagsak.
 * ============================================================================
 */

if (!function_exists('log_activity')) {

    /* ---------- SETTINGS ---------- */
    define('ITSM_LOG_TABLE', 'activity_logs');
    define('ITSM_LOG_PAGE_VIEWS', true);     // i-log din ang pagbukas ng page ("view")
    define('ITSM_LOG_SLOW_SECONDS', 5);      // request na mas matagal dito = "slow_request"
    define('ITSM_LOG_MAX_PER_REQUEST', 30);  // pinakamaraming system log sa isang request

    /* Estado ng logger para sa request na ito */
    $GLOBALS['ITSM_LOG'] = [
        'queue'   => [],                 // mga log na isusulat sa dulo ng request
        'handled' => false,              // true = may tumawag na ng log_activity()
        'failed'  => false,              // true = may error na nangyari sa request
        'busy'    => false,              // true = kasalukuyang nagsusulat sa database
        'system'  => 0,                  // bilang ng system log sa request na ito
        'start'   => microtime(true),
    ];

    /*
     * ------------------------------------------------------------------------
     *  log_activity()  - USER LOG
     * ------------------------------------------------------------------------
     *  ANO ITO : Mag-record ng ginawa ng user.
     *  GAMIT   : log_activity('issue', 'inventory',
     *                'issued 2 × ' . itsm_log_label('Laptop', 5) . ' to ' . itsm_log_label('Ana Reyes', 31));
     *            -> "Juan Cruz(12) issued 2 × Laptop(5) to Ana Reyes(31)"
     *  DATA    : $action  - login, logout, add, edit, delete, view, export...
     *            $module  - auth, inventory, ticket, purchasing, organization...
     *            $description - "action target(id)" LANG. Ang "Full name(id)"
     *                       ng gumawa ay kusang inilalagay sa unahan.
     *            $details - dagdag na impormasyon (array; nagiging JSON)
     *            $level   - info | success | warning | error
     *            $actor   - ['id' => .., 'name' => ..] kapag HINDI ang naka-login
     *                       ang gumawa (hal. pumalyang login, password reset).
     *                       Kapag walang 'name', hinahanap sa user_tb.
     *  OUTPUT  : Walang return. Isusulat sa dulo ng request.
     * ------------------------------------------------------------------------
     */
    function log_activity(string $action, string $module, string $description, array $details = [], string $level = 'info', ?array $actor = null): void
    {
        $GLOBALS['ITSM_LOG']['handled'] = true;

        if ($actor !== null && !empty($actor['id']) && empty($actor['name'])) {
            $actor['name'] = itsm_log_lookup('user', (int) $actor['id']);
        }
        $who = $actor ?? itsm_log_user();

        // Login / logout: saan at gamit ang ano
        if (in_array($action, ['login', 'logout', 'login_failed', 'session_timeout'], true) && PHP_SAPI !== 'cli') {
            $description = rtrim($description, '. ') . ' (from IP ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown') . ', ' . itsm_log_browser((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')) . ')';
        }

        itsm_log_add('user', $level, $action, $module,
            itsm_log_label($who['name'] ?? null, $who['id'] ?? null, 'Guest') . ' ' . $description, $details, null, $actor);
    }

    /*
     * ------------------------------------------------------------------------
     *  itsm_log_label()
     * ------------------------------------------------------------------------
     *  ANO ITO : Iisang ayos ng pangalan sa logs: "Pangalan(id)".
     *  DATA    : $name, $id; $fallback - gamit kapag walang pangalan
     *  OUTPUT  : "Juan Cruz(12)", "Laptop(5)"; walang id -> "Juan Cruz";
     *            walang pangalan -> "item(5)"; wala pareho -> $fallback
     * ------------------------------------------------------------------------
     */
    function itsm_log_label($name, $id = null, string $fallback = 'unknown'): string
    {
        $name = trim((string) $name);
        $hasId = $id !== null && $id !== '' && $id !== 0 && $id !== '0';
        if ($name === '') {
            $name = $fallback;
        }
        return itsm_log_cut($name, 80) . ($hasId ? '(' . itsm_log_cut((string) $id, 20) . ')' : '');
    }

    /*
     * ------------------------------------------------------------------------
     *  itsm_log_lookup()
     * ------------------------------------------------------------------------
     *  ANO ITO : Hanapin ang pangalan ng isang item o user mula sa id nito.
     *  DATA    : $kind - 'item' (item_tb.name) o 'user' (user_tb.fullname)
     *  OUTPUT  : Pangalan, o null kapag wala (hal. nabura na).
     * ------------------------------------------------------------------------
     */
    function itsm_log_lookup(string $kind, int $id): ?string
    {
        $queries = [
            'item' => 'SELECT name FROM item_tb WHERE item_id = ?',
            'user' => 'SELECT fullname FROM user_tb WHERE user_id = ?',
        ];
        $state = &$GLOBALS['ITSM_LOG'];
        if (!isset($queries[$kind]) || $id <= 0 || $state['busy'] || !($db = itsm_log_db())) {
            return null;
        }

        $state['busy'] = true;                   // huwag i-log ang sariling query ng logger
        $name = null;
        try {
            mysqli_report(MYSQLI_REPORT_OFF);
            if ($stmt = $db->prepare($queries[$kind])) {
                $stmt->bind_param('i', $id);
                if ($stmt->execute() && ($row = $stmt->get_result()->fetch_row())) {
                    $name = (string) $row[0];
                }
                $stmt->close();
            }
        } catch (Throwable $e) {
            $name = null;
        }
        mysqli_report(MYSQLI_REPORT_ERROR);
        $state['busy'] = false;
        return $name;
    }

    /*
     * ------------------------------------------------------------------------
     *  log_system()  - SYSTEM LOG
     * ------------------------------------------------------------------------
     *  ANO ITO : Mag-record ng nangyari sa system (hindi dahil sa pindot ng tao).
     *  GAMIT   : log_system('success', 'email_sent', 'Email sent: Ticket #5');
     *  DATA    : $level - info | success | warning | error;  iba pa: gaya ng
     *            log_activity(). $dedupe = true: ang parehong log sa parehong
     *            araw ay iisang row lang, tumataas ang "occurrences".
     *  OUTPUT  : Walang return. Isusulat sa dulo ng request.
     * ------------------------------------------------------------------------
     */
    function log_system(string $level, string $action, string $description, array $details = [], string $module = 'system', bool $dedupe = false): void
    {
        $state = &$GLOBALS['ITSM_LOG'];
        if ($state['system'] >= ITSM_LOG_MAX_PER_REQUEST) {
            return;
        }
        $state['system']++;

        $key = $dedupe ? md5(date('Y-m-d') . '|' . $action . '|' . $description) : null;
        itsm_log_add('system', $level, $action, $module, $description, $details, $key);
    }

    /*
     * ------------------------------------------------------------------------
     *  itsm_log_add()
     * ------------------------------------------------------------------------
     *  ANO ITO : Idagdag ang isang log sa pila. Dito kinukuha kung SINO
     *            (session) at SAAN (IP, URL) para tama pa rin kahit ma-destroy
     *            ang session pagkatapos (hal. logout).
     *  OUTPUT  : Bagong laman sa $GLOBALS['ITSM_LOG']['queue'].
     * ------------------------------------------------------------------------
     */
    function itsm_log_add(string $type, string $level, string $action, string $module, string $description, array $details = [], ?string $dedupeKey = null, ?array $actor = null): void
    {
        $state = &$GLOBALS['ITSM_LOG'];

        // Parehong log sa loob ng iisang request: dagdagan lang ang bilang
        if ($dedupeKey !== null && isset($state['queue'][$dedupeKey])) {
            $state['queue'][$dedupeKey]['occurrences']++;
            return;
        }

        $user = itsm_log_user();
        if ($actor !== null) {                   // hindi ang naka-login ang gumawa
            $user = [
                'id'   => !empty($actor['id']) ? (int) $actor['id'] : null,
                'name' => !empty($actor['name']) ? itsm_log_cut((string) $actor['name'], 150) : null,
                'type' => $actor['type'] ?? null,
            ];
        }
        $row = [
            'log_type'    => $type === 'system' ? 'system' : 'user',
            'level'       => in_array($level, ['info', 'success', 'warning', 'error'], true) ? $level : 'info',
            'action'      => itsm_log_cut($action, 40),
            'module'      => itsm_log_cut($module, 40),
            'description' => itsm_log_cut($description, 6000),
            'details'     => $details ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) : null,
            'user_id'     => $user['id'],
            'user_name'   => $user['name'],
            'user_type'   => $user['type'],
            'portal'      => defined('ITSM_PORTAL') ? ITSM_PORTAL : null,
            'ip_address'  => itsm_log_cut($_SERVER['REMOTE_ADDR'] ?? '', 45) ?: null,
            'user_agent'  => itsm_log_cut($_SERVER['HTTP_USER_AGENT'] ?? '', 255) ?: null,
            'method'      => PHP_SAPI === 'cli' ? 'CLI' : itsm_log_cut($_SERVER['REQUEST_METHOD'] ?? '', 10),
            'url'         => itsm_log_url(),
            'dedupe_key'  => $dedupeKey,
            'occurrences' => 1,
        ];

        if ($dedupeKey !== null) {
            $state['queue'][$dedupeKey] = $row;
        } else {
            $state['queue'][] = $row;
        }
    }

    /* Sino ang naka-login ngayon (o walang laman kapag wala). */
    function itsm_log_user(): array
    {
        $s = (session_status() === PHP_SESSION_ACTIVE || isset($_SESSION)) ? ($_SESSION ?? []) : [];

        // "View as" na tunay na POV: ang admin pa rin ang nakatala
        if (!empty($s['imp']['by'])) {
            return [
                'id'   => (int) $s['imp']['by'],
                'name' => itsm_log_cut((string) $s['imp']['by_name'] . ' (viewing as ' . ($s['fullname'] ?? 'user') . ')', 150),
                'type' => itsm_log_cut((string) ($s['imp']['by_type'] ?? 'admin'), 30),
            ];
        }

        return [
            'id'   => isset($s['user_id']) ? (int) $s['user_id'] : null,
            'name' => isset($s['fullname']) ? itsm_log_cut((string) $s['fullname'], 150) : null,
            'type' => isset($s['user_type']) ? itsm_log_cut((string) $s['user_type'], 30) : null,
        ];
    }

    /*
     * Putulin ang mahabang text, at siguraduhing tamang UTF-8.
     * Bakit: "latin1" ang connection ng system sa database, kaya ang ibang
     * text (hal. pangalang may "ñ") ay hindi UTF-8 pagdating sa PHP. Kapag
     * hindi inayos, tatanggihan ng database ang log.
     */
    function itsm_log_cut($text, int $max): string
    {
        $text = (string) $text;
        if (function_exists('mb_check_encoding') && !mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        if (function_exists('mb_substr')) {
            return mb_strlen($text, 'UTF-8') > $max ? mb_substr($text, 0, $max - 1, 'UTF-8') . '…' : $text;
        }
        return strlen($text) > $max ? substr($text, 0, $max - 3) . '...' : $text;
    }

    /* true kapag ang pangalan ng field ay sikreto (password, token, atbp.). */
    function itsm_log_is_secret(string $key): bool
    {
        return (bool) preg_match('/pass|pwd|token|secret|otp|csrf|api_?key/i', $key);
    }

    /*
     * ------------------------------------------------------------------------
     *  itsm_log_clean()
     * ------------------------------------------------------------------------
     *  ANO ITO : Linisin ang $_GET / $_POST bago i-save sa log.
     *  OUTPUT  : Array na: sikreto = "***", mahabang value = pinutol,
     *            hanggang 40 field at 2 lalim lang.
     * ------------------------------------------------------------------------
     */
    function itsm_log_clean(array $data, int $depth = 0): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            if (count($clean) >= 40) {
                $clean['…'] = 'more fields not shown';
                break;
            }
            if (itsm_log_is_secret((string) $key)) {
                $clean[$key] = '***';
            } elseif (is_array($value)) {
                $clean[$key] = $depth >= 2 ? '[array]' : itsm_log_clean($value, $depth + 1);
            } else {
                $clean[$key] = itsm_log_cut((string) $value, 200);
            }
        }
        return $clean;
    }

    /* URL ng request na walang sikreto (hal. ?token=*** sa reset password). */
    function itsm_log_url(): ?string
    {
        if (PHP_SAPI === 'cli') {
            return itsm_log_cut(implode(' ', $_SERVER['argv'] ?? []), 500);
        }
        $url = $_SERVER['SCRIPT_NAME'] ?? '';
        if (!empty($_GET)) {
            $url .= '?' . http_build_query(itsm_log_clean($_GET));
        }
        return itsm_log_cut(urldecode($url), 500);
    }

    /* Path ng file na maikli: mula sa "ITSM/" (hindi ang buong path ng server). */
    function itsm_log_path(string $file): string
    {
        $root = dirname(__DIR__, 2) . '/';
        return strpos($file, $root) === 0 ? substr($file, strlen($root)) : $file;
    }

    /*
     * ------------------------------------------------------------------------
     *  itsm_log_db()
     * ------------------------------------------------------------------------
     *  ANO ITO : Sariling database connection ng logger. Hiwalay sa $conn ng
     *            page dahil minsan sarado na iyon o nasa gitna ng transaction.
     *  DATA    : includes/db.php (kaparehong settings ng buong system)
     *  OUTPUT  : mysqli, o null kapag hindi maka-connect.
     * ------------------------------------------------------------------------
     */
    function itsm_log_db(): ?mysqli
    {
        static $db = null, $tried = false;
        if ($tried) {
            return $db;
        }
        $tried = true;

        try {
            $db = (static function () {
                $conn = null;
                require __DIR__ . '/../../includes/db.php';
                return ($conn instanceof mysqli && !$conn->connect_errno) ? $conn : null;
            })();
            if ($db) {
                $db->set_charset('utf8mb4');
            }
        } catch (Throwable $e) {
            $db = null;
        }
        return $db;
    }

    /* Lumang table: VARCHAR(500) ang description -> TEXT (para sa detalyadong log) */
    function itsm_log_upgrade(mysqli $db): void
    {
        $res = @$db->query("SELECT data_type FROM information_schema.columns WHERE table_schema = DATABASE()
                            AND table_name = '" . ITSM_LOG_TABLE . "' AND column_name = 'description'");
        $row = $res ? $res->fetch_row() : null;
        if ($row && strtolower($row[0]) === 'varchar') {
            @$db->query("ALTER TABLE `" . ITSM_LOG_TABLE . "` MODIFY `description` TEXT NOT NULL");
        }
    }

    /* Gawin ang table kapag wala pa (isang beses lang nangyayari). */
    function itsm_log_create_table(mysqli $db): bool
    {
        $ok = (bool) $db->query("
            CREATE TABLE IF NOT EXISTS `" . ITSM_LOG_TABLE . "` (
                `log_id`       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `log_type`     VARCHAR(10)  NOT NULL DEFAULT 'user',
                `level`        VARCHAR(10)  NOT NULL DEFAULT 'info',
                `action`       VARCHAR(40)  NOT NULL DEFAULT '',
                `module`       VARCHAR(40)  NOT NULL DEFAULT '',
                `description`  TEXT         NOT NULL,
                `details`      MEDIUMTEXT   NULL,
                `user_id`      INT          NULL,
                `user_name`    VARCHAR(150) NULL,
                `user_type`    VARCHAR(30)  NULL,
                `portal`       VARCHAR(10)  NULL,
                `ip_address`   VARCHAR(45)  NULL,
                `user_agent`   VARCHAR(255) NULL,
                `method`       VARCHAR(10)  NULL,
                `url`          VARCHAR(500) NULL,
                `dedupe_key`   CHAR(32)     NULL,
                `occurrences`  INT UNSIGNED NOT NULL DEFAULT 1,
                `created_at`   DATETIME     NOT NULL,
                `last_seen_at` DATETIME     NOT NULL,
                PRIMARY KEY (`log_id`),
                UNIQUE KEY `uq_dedupe` (`dedupe_key`),
                KEY `idx_seen` (`last_seen_at`),
                KEY `idx_type_seen` (`log_type`, `last_seen_at`),
                KEY `idx_user` (`user_id`),
                KEY `idx_action` (`action`),
                KEY `idx_module` (`module`),
                KEY `idx_level` (`level`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ");
        itsm_log_upgrade($db);
        return $ok;
    }

    /*
     * ------------------------------------------------------------------------
     *  SIGNAL NG BAGONG LOG (para sa realtime na Logs, walang paulit-ulit na query)
     * ------------------------------------------------------------------------
     *  ANO ITO : Maliit na file na pinapalitan ang laman tuwing may naisulat na
     *            log. Binabantayan ito ng fetch_logs.php?mode=wait (long polling)
     *            kaya agad nalalaman ang bagong log nang hindi tinatanong ang DB.
     *  OUTPUT  : itsm_log_signal_file() -> path;  itsm_log_signal() -> isulat
     * ------------------------------------------------------------------------
     */
    function itsm_log_signal_file(): string
    {
        return rtrim(sys_get_temp_dir(), '/') . '/itsm_logs_' . md5(__DIR__) . '.sig';   // hiwalay ang staging at production
    }
    function itsm_log_signal(): void
    {
        @file_put_contents(itsm_log_signal_file(), (string) microtime(true), LOCK_EX);
    }

    /*
     * ------------------------------------------------------------------------
     *  itsm_log_flush()
     * ------------------------------------------------------------------------
     *  ANO ITO : Isulat sa database ang lahat ng nasa pila. Tinatawag sa dulo
     *            ng bawat request (itsm_log_shutdown()).
     *  OUTPUT  : Mga bagong row sa activity_logs; walang laman na pila.
     *            Hindi nito sinisira ang page kahit pumalya ang pagsulat.
     * ------------------------------------------------------------------------
     */
    function itsm_log_flush(): void
    {
        $state = &$GLOBALS['ITSM_LOG'];
        if (!$state['queue'] || $state['busy']) {
            return;
        }
        $state['busy'] = true;
        $rows = array_values($state['queue']);
        $state['queue'] = [];

        // Siguradong hindi magta-throw ang mysqli dito kahit may page na
        // nag-STRICT (hal. item_action_helpers.php); sinusuri namin ang bawat balik.
        mysqli_report(MYSQLI_REPORT_OFF);

        try {
            $db = itsm_log_db();
            if (!$db) {
                throw new RuntimeException('no database connection');
            }

            $sql = "INSERT INTO `" . ITSM_LOG_TABLE . "`
                        (log_type, level, action, module, description, details,
                         user_id, user_name, user_type, portal, ip_address, user_agent,
                         method, url, dedupe_key, occurrences, created_at, last_seen_at)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW())
                    ON DUPLICATE KEY UPDATE
                        occurrences  = occurrences + VALUES(occurrences),
                        last_seen_at = NOW()";

            $stmt = @$db->prepare($sql);
            if (!$stmt && $db->errno === 1146 && itsm_log_create_table($db)) {   // 1146 = wala pang table
                $stmt = @$db->prepare($sql);
            }
            if (!$stmt) {
                throw new RuntimeException($db->error ?: 'prepare failed');
            }

            foreach ($rows as $r) {
                $stmt->bind_param(
                    'ssssssissssssssi',
                    $r['log_type'], $r['level'], $r['action'], $r['module'], $r['description'], $r['details'],
                    $r['user_id'], $r['user_name'], $r['user_type'], $r['portal'], $r['ip_address'], $r['user_agent'],
                    $r['method'], $r['url'], $r['dedupe_key'], $r['occurrences']
                );
                if (!@$stmt->execute() && $stmt->errno === 1406 && empty($upgraded)) {   // 1406 = masyadong mahaba (lumang table)
                    $upgraded = true;
                    $stmt->close();
                    itsm_log_upgrade($db);
                    $stmt = @$db->prepare($sql);
                    if (!$stmt) throw new RuntimeException($db->error ?: 'prepare failed');
                    $stmt->bind_param(
                        'ssssssissssssssi',
                        $r['log_type'], $r['level'], $r['action'], $r['module'], $r['description'], $r['details'],
                        $r['user_id'], $r['user_name'], $r['user_type'], $r['portal'], $r['ip_address'], $r['user_agent'],
                        $r['method'], $r['url'], $r['dedupe_key'], $r['occurrences']
                    );
                    @$stmt->execute();
                }
            }
            $stmt->close();
            itsm_log_signal();                   // gisingin ang mga naghihintay (live logs)
        } catch (Throwable $e) {
            // Hindi maabot ang database: sa PHP error log na lang
            foreach ($rows as $r) {
                error_log('[ITSM ' . $r['log_type'] . ' log] ' . $r['level'] . ' ' . $r['action'] . ': ' . $r['description']
                    . ' (logger: ' . $e->getMessage() . ')');
            }
        }
        $state['busy'] = false;
    }

    /*
     * ------------------------------------------------------------------------
     *  itsm_log_error_handler()  - PHP at SQL ERRORS
     * ------------------------------------------------------------------------
     *  ANO ITO : Tinatawag ng PHP sa bawat warning / notice / error. Nire-record
     *            bilang SYSTEM LOG. Ang parehong error sa parehong araw ay
     *            iisang row lang (tumataas ang "occurrences").
     *  DATA    : $errno, $message, $file, $line (bigay ng PHP)
     *  OUTPUT  : false = ituloy ang dating ginagawa ng PHP sa error (walang
     *            nagbago sa itsura ng page).
     *            true  = para lang sa SQL error na ang logger ang nagpalabas
     *            (dati ay tahimik lang ang mga ito, kaya tahimik pa rin).
     * ------------------------------------------------------------------------
     */
    function itsm_log_error_handler(int $errno, string $message, string $file = '', int $line = 0): bool
    {
        $state = &$GLOBALS['ITSM_LOG'];

        // Hal. "mysqli::query(): (42S02/1146): Table 'x' doesn't exist"
        $isSql = (bool) preg_match('/^mysqli(_stmt|_result)?(::|_)\w+\(\): \(\w+\/\d+\)/', $message);

        if ($state['busy']) {
            return true;                     // error habang nagsusulat ng log: huwag nang i-log
        }
        if (!(error_reporting() & $errno)) {
            return $isSql;                   // naka-@ o naka-off sa settings
        }

        if ($isSql) {
            [$level, $action, $module] = ['error', 'sql_error', 'database'];
            $state['failed'] = true;
        } elseif ($errno & (E_USER_ERROR | E_RECOVERABLE_ERROR)) {
            [$level, $action, $module] = ['error', 'php_error', 'php'];
            $state['failed'] = true;
        } elseif ($errno & (E_WARNING | E_USER_WARNING | E_CORE_WARNING | E_COMPILE_WARNING)) {
            [$level, $action, $module] = ['warning', 'php_warning', 'php'];
        } else {
            [$level, $action, $module] = ['info', 'php_notice', 'php'];   // notice, deprecated
        }

        $where = itsm_log_path($file) . ':' . $line;
        if ($state['system'] < ITSM_LOG_MAX_PER_REQUEST) {
            $state['system']++;
            itsm_log_add('system', $level, $action, $module, $message . ' — ' . $where, [
                'file' => itsm_log_path($file),
                'line' => $line,
                'page' => itsm_log_target(),
            ], md5(date('Y-m-d') . '|' . $errno . '|' . $where . '|' . $message));
        }

        return $isSql;
    }

    /*
     * ------------------------------------------------------------------------
     *  itsm_log_target()
     * ------------------------------------------------------------------------
     *  ANO ITO : Pangalan ng tinawag sa request na ito.
     *  DATA    : $_GET['page'], $_GET['ajax'] at ang $ajax_endpoints ng router
     *            (para ang ?ajax=save_item ay maging "inventory/crud/add_item").
     *  OUTPUT  : hal. "inventory/crud/delete_item" (?page= o ?ajax=), o
     *            "admin/inventory/crud/check_serial" (direktang file).
     * ------------------------------------------------------------------------
     */
    function itsm_log_target(): string
    {
        if (PHP_SAPI === 'cli') {
            return 'cli/' . basename($_SERVER['argv'][0] ?? 'script', '.php');
        }

        $script = $_SERVER['SCRIPT_NAME'] ?? '';
        if (basename($script) === 'index.php') {
            $ajax  = $_GET['ajax'] ?? '';
            $files = $GLOBALS['ajax_endpoints'] ?? [];
            if (is_string($ajax) && $ajax !== '') {
                $target = isset($files[$ajax]) ? preg_replace('/\.php$/', '', (string) $files[$ajax]) : $ajax;
            } else {
                $page   = $_GET['page'] ?? '';
                $target = (is_string($page) && $page !== '') ? $page
                    : (defined('ITSM_PORTAL') && ITSM_PORTAL === 'user' ? 'announcements' : 'dashboard');
            }
        } else {
            $pos = strpos($script, '/ITSM/');
            $target = preg_replace('/\.php$/', '', $pos !== false ? substr($script, $pos + 6) : ltrim($script, '/'));
        }

        return itsm_log_cut(preg_replace('/[^\w\/.\-]/', '', (string) $target), 100);
    }

    /*
     * ========================================================================
     *  DETALYE NG MGA PAGBABAGO (galing sa audit triggers)
     * ========================================================================
     *  ANO ITO : Bawat add / edit / delete sa database habang tumatakbo ang
     *            request ay naitatala ng triggers (shared/helpers/audit_triggers.php)
     *            sa audit_change_tb, may tatak na @itsm_req. Dito ito binabasa
     *            sa dulo ng request at ginagawang pangungusap:
     *              updated Item Laptop(5): Serial number from "A1" to "B2"
     *              added Credential FIREWALL Cebu(72): Username "admin", ...
     *              deleted Desktop PC-ACCT-01(9) — had: CPU "i5", RAM "8GB"
     *            Walang triggers? Walang rows, kaya gaya ng dati ang log.
     * ======================================================================== */

    /* ID ng request na ito (sine-set ng includes/db.php bilang @itsm_req) */
    function itsm_log_req_id(): string
    {
        $state = &$GLOBALS['ITSM_LOG'];
        if (empty($state['req'])) {
            $state['req'] = bin2hex(random_bytes(12));
        }
        return $state['req'];
    }

    /* Pangalan at "label" column ng bawat table: [Pangalan, column ng pangalan] */
    function itsm_log_tables(): array
    {
        return [
            'item_tb' => ['Item', 'name'], 'credential_tb' => ['Credential', 'system'], 'user_tb' => ['User', 'fullname'],
            'ticket_tb' => ['Ticket', 'ticket_number'], 'ticket_messages' => ['Ticket message', 'ticket_id'],
            'ticket_attachments' => ['Ticket attachment', 'file_name'], 'ticket_ratings' => ['Ticket rating', 'ticket_id'],
            'ticket_subject' => ['Ticket subject', 'subject'], 'subject_details' => ['Subject detail', 'name'],
            'request_tb' => ['IT LMR request', 'item'], 'request_recommendations' => ['IT LMR recommendation', 'request_id'],
            'request_issue_tb' => ['IT LMR issuance link', 'request_id'], 'request_stock_tb' => ['IT LMR stock', 'request_id'],
            'purch_request_tb' => ['Purchase request', 'item'], 'purch_lmr_tb' => ['Purchasing LMR', 'lmr_no'],
            'purch_request_attachments' => ['Purchase request attachment', 'file_name'], 'po_attachment' => ['PO attachment', 'file_name'],
            'purch_lmr_prefix_tb' => ['LMR prefix', 'name'], 'request_category_tb' => ['Purchasing category', 'category_name'],
            'transaction_tb' => ['Issuance', 'item_id'], 'desktop_tb' => ['Desktop', 'computer_name'],
            'desktop_area_tb' => ['Desktop area', 'area'], 'user_desktop_tb' => ['Desktop assignment', 'desktop_id'],
            'qr_tb' => ['Item QR code', 'item_id'], 'qr_desktop_tb' => ['Desktop QR code', 'desktop_id'],
            'laptop_pc_specs' => ['Laptop / PC specs', 'comp_name'], 'announcement_tb' => ['Announcement', 'title'],
            'announcement_attachments' => ['Announcement attachment', 'file_name'], 'item_type' => ['Item type', 'type_name'],
            'item_condition_tb' => ['Item condition', 'condition_name'], 'master_file_deptlist' => ['Department', 'dept_name'],
            'sla_settings' => ['SLA setting', 'priority'], 'holidays' => ['Holiday', 'description'],
            'business_hours' => ['Business hours', null], 'working_days' => ['Working days', null],
            'system_settings' => ['Setting', 'setting_key'], 'perm_rule_tb' => ['Permission', 'perm_key'],
            'perm_preset_tb' => ['Permission preset', 'name'], 'perm_subject_tb' => ['Permission group', 'name'],
            'perm_order_tb' => ['Position rank', 'name'], 'perm_user_role_tb' => ['Assigned position', 'role_name'], 'perm_user_dept_tb' => ['Assigned department', 'dept_name'],
            'user_signatures' => ['Signature', 'user_id'], 'it_tickets' => ['Chat ticket', 'name'],
        ];
    }

    /* Column na tumuturo sa ibang table: [table, id column, pangalan column] */
    function itsm_log_refs(): array
    {
        $user = ['user_tb', 'user_id', 'fullname'];
        return [
            'user_id' => $user, 'created_by' => $user, 'updated_by' => $user, 'assigned_to' => $user, 'purchaser_id' => $user,
            'changed_by' => $user, 'sender_id' => $user, 'recommended_by' => $user, 'linked_by' => $user,
            'item_id' => ['item_tb', 'item_id', 'name'], 'ticket_id' => ['ticket_tb', 'ticket_id', 'ticket_number'],
            'desktop_id' => ['desktop_tb', 'desktop_id', 'computer_name'], 'type_id' => ['item_type', 'type_id', 'type_name'],
            'condition_id' => ['item_condition_tb', 'condition_id', 'condition_name'],
            'category_id' => ['request_category_tb', 'category_id', 'category_name'],
            'desktop_area_id' => ['desktop_area_tb', 'desktop_area_id', 'area'], 'subject_id' => ['ticket_subject', 'subject_id', 'subject'],
            'lmr_id' => ['purch_lmr_tb', 'lmr_id', 'lmr_no'], 'request_id' => null, 'announcement_id' => ['announcement_tb', 'announcement_id', 'title'],
        ];
    }

    /* Pangalan ng isang id (hal. user_id 31 -> "Ana Reyes(31)"); naka-cache */
    function itsm_log_ref_name(string $col, $id, ?string $table = null): ?string
    {
        static $cache = [];
        $refs = itsm_log_refs();
        $ref  = $refs[$col] ?? null;
        // request_id: depende sa table (IT LMR o Purchasing)
        if ($col === 'request_id') {
            $ref = (strpos((string) $table, 'purch') === 0 || $table === 'po_attachment') ? ['purch_request_tb', 'request_id', 'item'] : ['request_tb', 'request_id', 'item'];
        }
        if (!$ref || !is_scalar($id) || !preg_match('/^[1-9]\d*$/', (string) $id)) return null;
        $k = $ref[0] . ':' . $id;
        if (array_key_exists($k, $cache)) return $cache[$k];
        $state = &$GLOBALS['ITSM_LOG'];
        $name = null;
        if (!$state['busy'] || $state['busy'] === 'changes') {
            $db = itsm_log_db();
            if ($db && ($st = @$db->prepare("SELECT `{$ref[2]}` FROM `{$ref[0]}` WHERE `{$ref[1]}` = ?"))) {
                $i = (int) $id;
                $st->bind_param('i', $i);
                if (@$st->execute() && ($r = $st->get_result()->fetch_row())) $name = trim((string) $r[0]);
                $st->close();
            }
        }
        return $cache[$k] = ($name !== null && $name !== '') ? $name : null;
    }

    /* "serial_number" -> "Serial number" (may ilang espesyal) */
    function itsm_log_field(string $col): string
    {
        static $map = [
            'url_link' => 'Link / Host', 'is_active' => 'Active', 'po_no' => 'PO no.', 'lmr_no' => 'LMR no.', 'UoM' => 'Unit',
            'cpu' => 'CPU', 'ram' => 'RAM', 'rom' => 'ROM', 'os' => 'OS', 'avr' => 'AVR', 'ip_address' => 'IP address',
            'mac_address' => 'MAC address', 'rom_w_serial' => 'ROM (serial)', 'monitor_w_serial' => 'Monitor (serial)',
            'perm_key' => 'Action', 'effect' => 'Setting', 'scope_key' => 'Name', 'rank_no' => 'Rank', 'emp_id' => 'Employee ID',
            'user_type' => 'User type', 'comp_name' => 'Computer name', 'setting_value' => 'Value', 'setting_key' => 'Setting',
        ];
        if (isset($map[$col])) return $map[$col];
        $col = preg_replace('/_id$/', '', $col);
        return ucfirst(str_replace('_', ' ', $col));
    }

    /* Value na ipapakita: "Ana Reyes(31)", "Allow", "(blank)", pinutol */
    function itsm_log_value(string $table, string $col, $v, int $max = 120): string
    {
        if ($v === null || $v === '') return '(blank)';
        if (is_array($v) || is_object($v)) $v = json_encode($v, JSON_UNESCAPED_UNICODE);
        $v = (string) $v;
        if (in_array($v, ['(hidden)', '(changed)', '(file data)'], true)) return $v;
        if ($table === 'perm_rule_tb' && $col === 'effect') return $v === '1' ? 'Allow' : 'Deny';
        if ($col === 'is_active') return $v === '1' ? 'Yes' : 'No';
        if (isset(itsm_log_refs()[$col]) || $col === 'request_id') {
            $n = itsm_log_ref_name($col, $v, $table);
            if ($n !== null) return '"' . itsm_log_cut($n, 60) . '(' . $v . ')"';
        }
        return '"' . itsm_log_cut(preg_replace('/\s+/', ' ', $v), $max) . '"';
    }

    /* Column na hindi isinasama sa "added" / "deleted" na listahan */
    function itsm_log_skip_col(string $col): bool
    {
        return (bool) preg_match('/^(created_at|date_created|uploaded_at|date_uploaded|updated_at|date_updated|updated_by|last_seen_at)$/i', $col);
    }

    /* Pangalan ng row: 'Item Laptop(5)' */
    function itsm_log_row_label(string $table, ?string $pk, array $row): string
    {
        $meta  = itsm_log_tables()[$table] ?? [ucfirst(trim(str_replace('_', ' ', preg_replace('/_tb$/', '', $table)))), null];
        [$kind, $col] = $meta;
        if ($col === null) {
            foreach (['name', 'fullname', 'title', 'subject', 'description'] as $c) if (isset($row[$c])) { $col = $c; break; }
        }
        $name = null;
        if ($table === 'perm_rule_tb') {
            $act  = function_exists('perm_keys') ? (perm_keys()[$row['perm_key'] ?? ''] ?? null) : null;
            $name = ucfirst((string) ($row['scope'] ?? '')) . ' "' . ($row['scope_key'] ?? '') . '" › ' . ($act ?? ($row['perm_key'] ?? ''));
            if (($row['scope'] ?? '') === 'user') $name = 'User "' . (itsm_log_ref_name('user_id', $row['scope_key'] ?? '') ?? $row['scope_key'] ?? '') . '" › ' . ($act ?? ($row['perm_key'] ?? ''));
            return $kind . ' ' . $name;
        }
        if ($col !== null && isset($row[$col]) && $row[$col] !== '') {
            $v = (string) $row[$col];
            $name = (isset(itsm_log_refs()[$col]) || $col === 'request_id') ? (itsm_log_ref_name($col, $v, $table) ?? $v) : $v;
        }
        $pkTxt = ($pk !== null && $pk !== '') ? '(' . itsm_log_cut($pk, 40) . ')' : '';
        return $kind . ($name !== null ? ' ' . itsm_log_cut(preg_replace('/\s+/', ' ', $name), 80) : '') . $pkTxt;
    }

    /*
     *  itsm_log_changes()  -> basahin at burahin ang audit rows ng request
     *  OUTPUT : ['lines' => [pangungusap...], 'items' => [structured...],
     *            'ops' => ['I' => n, 'U' => n, 'D' => n]]   (walang laman = walang binago)
     */
    function itsm_log_changes(): array
    {
        $state = &$GLOBALS['ITSM_LOG'];
        $out = ['lines' => [], 'items' => [], 'ops' => ['I' => 0, 'U' => 0, 'D' => 0]];
        if (empty($state['req']) || $state['busy'] || !($db = itsm_log_db())) return $out;
        $state['busy'] = 'changes';
        mysqli_report(MYSQLI_REPORT_OFF);
        $rows = [];
        try {
            $st = @$db->prepare('SELECT change_id, tbl, pk, nk, op, changes FROM audit_change_tb WHERE req_id = ? ORDER BY change_id');
            if ($st) {
                $req = $state['req'];
                $st->bind_param('s', $req);
                if (@$st->execute()) $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
                $st->close();
                if ($rows) {
                    $st = @$db->prepare('DELETE FROM audit_change_tb WHERE req_id = ?');
                    if ($st) { $st->bind_param('s', $req); @$st->execute(); $st->close(); }
                }
                // Paminsan-minsan: linisin ang mga walang request (cron, phpMyAdmin) na > 7 araw
                if (mt_rand(1, 200) === 1) @$db->query('DELETE FROM audit_change_tb WHERE created_at < NOW() - INTERVAL 7 DAY');
            }
        } catch (Throwable $e) {
            $rows = [];
        }

        // Delete + insert ng parehong natural key (hal. "save" na pinapalitan lahat) = edit
        $byKey = [];
        foreach ($rows as $i => $r) {
            $rows[$i]['data'] = json_decode((string) $r['changes'], true) ?: [];
            if ($r['nk'] !== null && $r['nk'] !== '' && $r['op'] !== 'U') $byKey[$r['tbl'] . '|' . $r['nk']][$r['op']][] = $i;
        }
        $merged = [];
        foreach ($byKey as $grp) {
            if (empty($grp['D']) || empty($grp['I'])) continue;
            $d = array_shift($grp['D']);
            $n = array_shift($grp['I']);
            $old = $rows[$d]['data'];
            $new = $rows[$n]['data'];
            $diff = [];
            foreach ($new as $c => $v) {
                if (itsm_log_skip_col($c) || preg_match('/^(rule_id|subject_id|id)$/', $c)) continue;
                if ((string) ($old[$c] ?? '') !== (string) $v) $diff[$c] = [$old[$c] ?? null, $v];
            }
            $merged[$d] = true;
            if ($diff) { $rows[$n]['op'] = 'U'; $rows[$n]['data'] = $diff; $rows[$n]['row'] = $new; }
            else $merged[$n] = true;                          // walang totoong binago
        }

        // Ilang UPDATE sa iisang row (hal. save + category): iisang linya
        $firstU = [];
        foreach ($rows as $i => $r) {
            if (isset($merged[$i]) || $r['op'] !== 'U' || $r['pk'] === null || isset($r['row'])) continue;
            $k = $r['tbl'] . '|' . $r['pk'];
            if (!isset($firstU[$k])) { $firstU[$k] = $i; continue; }
            $f = &$rows[$firstU[$k]]['data'];
            foreach ($r['data'] as $c => $pair) {
                if (isset($f[$c]) && is_array($f[$c]) && is_array($pair)) $f[$c][1] = $pair[1];   // unang dati, huling bago
                else $f[$c] = $pair;
            }
            unset($f);
            $merged[$i] = true;
        }

        // Hilaw na listahan para sa realtime + notifications (shared/helpers/live.php)
        foreach ($rows as $i => $r) {
            if (!isset($merged[$i])) $out['raw'][] = ['tbl' => $r['tbl'], 'pk' => $r['pk'], 'op' => $r['op'], 'data' => $r['data']];
        }

        $perTable = [];
        foreach ($rows as $i => $r) {
            if (isset($merged[$i])) continue;
            $t = $r['tbl'];
            $data = $r['data'];
            $row = $r['row'] ?? ($r['op'] === 'U' ? [] : $data);
            if ($r['op'] === 'U' && !$row) {                   // pangalan ng row: basahin ang kasalukuyang laman
                $meta = itsm_log_tables()[$t] ?? null;
                if ($meta && $meta[1] && $r['pk'] !== null && strpos((string) $r['pk'], '|') === false) {
                    static $pkCols = [];
                    if (!array_key_exists($t, $pkCols)) {
                        $pkCols[$t] = null;
                        $res = @$db->query("SHOW KEYS FROM `$t` WHERE Key_name = 'PRIMARY'");
                        if ($res && ($k = $res->fetch_assoc())) $pkCols[$t] = $k['Column_name'];
                    }
                    $pkCol = $pkCols[$t];
                    if ($pkCol && ($st = @$db->prepare("SELECT `{$meta[1]}` FROM `$t` WHERE `$pkCol` = ?"))) {
                        $pkv = (string) $r['pk'];
                        $st->bind_param('s', $pkv);
                        if (@$st->execute() && ($x = $st->get_result()->fetch_row())) $row[$meta[1]] = $x[0];
                        $st->close();
                    }
                }
            }
            $label = itsm_log_row_label($t, $r['pk'], $row);
            $parts = [];
            $fields = [];
            if ($r['op'] === 'U') {
                foreach ($data as $c => $pair) {
                    if ($pair === '(changed)') { $parts[] = itsm_log_field($c) . ' changed (hidden)'; $fields[] = [$c, '(hidden)', '(hidden)']; continue; }
                    [$o, $nw] = is_array($pair) ? array_pad($pair, 2, null) : [null, $pair];
                    $parts[] = itsm_log_field($c) . ' from ' . itsm_log_value($t, $c, $o) . ' to ' . itsm_log_value($t, $c, $nw);
                    $fields[] = [$c, $o, $nw];
                }
                $line = 'updated ' . $label . ($parts ? ': ' . implode('; ', $parts) : '');
            } else {
                foreach ($data as $c => $v) {
                    if ($v === null || $v === '' || itsm_log_skip_col($c)) continue;
                    if ($r['pk'] !== null && (string) $v === (string) $r['pk'] && preg_match('/(^|_)id$/', $c)) continue;   // ang id mismo
                    $parts[] = itsm_log_field($c) . ' ' . itsm_log_value($t, $c, $v, 80);
                    $fields[] = $r['op'] === 'I' ? [$c, null, $v] : [$c, $v, null];
                }
                $line = ($r['op'] === 'I' ? 'added ' . $label . ($parts ? ': ' : '') : 'deleted ' . $label . ($parts ? ' — had: ' : ''))
                      . implode(', ', $parts);
            }
            $out['ops'][$r['op']]++;
            $perTable[$t . '|' . $r['op']][] = $line;
            $out['items'][] = ['table' => $t, 'id' => $r['pk'], 'op' => ['I' => 'added', 'U' => 'updated', 'D' => 'deleted'][$r['op']],
                               'record' => $label, 'fields' => array_map(static fn($f) => ['field' => itsm_log_field($f[0]), 'from' => $f[1], 'to' => $f[2]], $fields)];
        }
        // Maraming row sa iisang table (hal. bulk): unang 10 + "...at N pa"
        foreach ($perTable as $k => $lines) {
            [$t, $op] = explode('|', $k);
            $shown = array_slice($lines, 0, 10);
            if (count($lines) > 10) {
                $kind = (itsm_log_tables()[$t][0] ?? $t);
                $shown[] = '…and ' . (count($lines) - 10) . ' more ' . $kind . ' record(s) ' . ['I' => 'added', 'U' => 'updated', 'D' => 'deleted'][$op] . ' (see details)';
            }
            array_push($out['lines'], ...$shown);
        }
        if (count($out['items']) > 300) $out['items'] = array_slice($out['items'], 0, 300);
        $state['busy'] = false;
        return $out;
    }

    /* Maikling browser: "Chrome on Windows" */
    function itsm_log_browser(string $ua): string
    {
        if ($ua === '') return 'unknown browser';
        $b = preg_match('/Edg\//', $ua) ? 'Edge' : (preg_match('/OPR\/|Opera/', $ua) ? 'Opera' : (preg_match('/Firefox\//', $ua) ? 'Firefox'
           : (preg_match('/Chrome\//', $ua) ? 'Chrome' : (preg_match('/Safari\//', $ua) ? 'Safari' : 'a browser'))));
        $o = preg_match('/Windows/', $ua) ? 'Windows' : (preg_match('/Android/', $ua) ? 'Android' : (preg_match('/iPhone|iPad/', $ua) ? 'iOS'
           : (preg_match('/Mac OS/', $ua) ? 'macOS' : (preg_match('/Linux/', $ua) ? 'Linux' : 'unknown OS'))));
        return $b . ' on ' . $o;
    }

    /* "inventory/credentials" -> "Inventory › Credentials" */
    function itsm_log_page_name(string $target): string
    {
        $parts = array_values(array_filter(explode('/', $target), static fn($p) => !in_array($p, ['admin', 'user', 'includes', 'crud'], true)));
        return implode(' › ', array_map(static fn($p) => ucfirst(str_replace('_', ' ', $p)), $parts)) ?: 'Home';
    }

    /* Mga AJAX na pagbukas ng detalye: [table, mga pangalan ng id] */
    function itsm_log_view_endpoints(): array
    {
        return [
            'credential_get'      => ['credential_tb', 'cred_id', ['id']],
            'get_item'            => ['item_tb', 'item_id', ['item_id', 'id']],
            'get_lmr_details'     => ['request_tb', 'request_id', ['request_id', 'id']],
            'user_profile'        => ['user_tb', 'user_id', ['user_id', 'id']],
            'get_desktop_details' => ['desktop_tb', 'desktop_id', ['id', 'desktop_id']],
        ];
    }

    /*
     * ------------------------------------------------------------------------
     *  itsm_log_request()  - KUSANG USER LOG NG BAWAT REQUEST
     * ------------------------------------------------------------------------
     *  ANO ITO : Dahil dito, abot ng log ang BUONG system kahit walang
     *            log_activity() ang isang file. Sa dulo ng request, hinuhulaan
     *            nito ang ginawa mula sa pangalan ng page / AJAX / field:
     *
     *              POST  -> add / edit / delete / issue / borrow / return /
     *                       message / submit   (lahat ng POST ay nilo-log,
     *                       maliban sa mga pang-basa: fetch_, get_, check_...)
     *              GET   -> delete, export, print, download, generate, backup
     *                       kapag iyon ang pangalan; kung hindi, "view" ng page.
     *                       Ang AJAX na pang-basa lang ay hindi nilo-log.
     *
     *  DATA    : itsm_log_target(), $_GET, $_POST, $_FILES, HTTP status
     *  OUTPUT  : Isang USER LOG sa pila, o wala kapag may log_activity() na.
     * ------------------------------------------------------------------------
     */
    function itsm_log_request(): void
    {
        $state = &$GLOBALS['ITSM_LOG'];
        if ($state['handled'] || PHP_SAPI === 'cli') {
            return;
        }

        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $target = itsm_log_target();
        $name   = strtolower(basename($target));
        $isAjax = isset($_GET['ajax']) && basename($_SERVER['SCRIPT_NAME'] ?? '') === 'index.php';
        $ch     = $state['changes'] ?? null;               // mga binago sa database (audit triggers)
        $hasCh  = !empty($ch['lines']);
        $ajaxNm = is_string($_GET['ajax'] ?? null) ? $_GET['ajax'] : '';
        $viewEp = itsm_log_view_endpoints()[$ajaxNm] ?? null;   // pagbukas ng detalye (pop-up)
        $byOps  = static fn() => !$ch ? 'edit' : (($ch['ops']['I'] && !$ch['ops']['U'] && !$ch['ops']['D']) ? 'add'
                                 : (($ch['ops']['D'] && !$ch['ops']['U'] && !$ch['ops']['I']) ? 'delete' : 'edit'));

        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)
            || in_array($name, ['keepalive', 'login', 'logout'], true)) {   // login/logout: may sariling log
            return;
        }

        $isRead = (bool) preg_match('/^(fetch|get|check|search|load|list|count|preview)_/', $name);
        $action = null;
        $object = null;

        if ($method === 'GET') {
            if (preg_match('/(^|_)(delete|remove)(_|$)/', $name)) {
                $action = 'delete';
            } elseif (preg_match('/(^|_)(export|download|backup)(_|$)/', $name)) {
                $action = 'export';
            } elseif (preg_match('/(^|_)print(_|$)/', $name)) {
                $action = 'print';
            } elseif (preg_match('/(^|_)generate(_|$)/', $name)) {
                $action = 'generate';
            } elseif ($viewEp) {
                $action = 'view';
            } elseif ($isAjax || $isRead || !ITSM_LOG_PAGE_VIEWS) {
                if (!$hasCh) return;                      // pang-basa lang (walang binago)
                $action = $byOps();
            } else {
                $action = 'view';
            }
        } else {
            if ($isRead || $viewEp) {
                if ($viewEp) $action = 'view';
                elseif (!$hasCh) return;
                else $action = $byOps();
            }
        }
        if ($action === null) {
            // Hanapin ang ginawa: 1) $_POST['action']  2) pangalan ng field
            // (hal. add_announcement, toggle_status_user_id)  3) pangalan ng page
            $hints = [];
            if (isset($_POST['action']) && is_scalar($_POST['action'])) {
                $hints[] = strtolower((string) $_POST['action']);
            }
            foreach (array_keys($_POST) as $key) {
                if (preg_match('/^(add|create|update|edit|delete|remove|toggle|save|submit|approve|reject|assign)_/i', (string) $key)) {
                    $hints[] = strtolower((string) $key);
                    $object  = $object ?? (string) $key;
                }
            }
            $hints[] = $name;

            $words = [
                'delete'  => 'delete|remove',
                'issue'   => 'issue',
                'borrow'  => 'borrow',
                'return'  => 'return',
                'message' => 'message',
                'add'     => 'add|create|new|insert|copy|upload',
                'edit'    => 'edit|update|change|toggle|assign|reassign|status|approve|reject|set|rating',
                'save'    => 'save',
            ];
            foreach ($hints as $hint) {
                foreach ($words as $found => $pattern) {
                    if (preg_match('/(^|_)(' . $pattern . ')(_|$)/', $hint)) {
                        $action = $found;
                        break 2;
                    }
                }
            }
            if ($action === 'save') {
                // "save": edit kapag may id na ipinasa, add kapag wala
                $action = 'add';
                foreach ($_POST as $key => $value) {
                    if (preg_match('/(^|_)id$/i', (string) $key) && is_scalar($value) && $value !== '' && $value !== '0') {
                        $action = 'edit';
                        break;
                    }
                }
            }
            $action = $action ?? 'submit';
        }

        /* Module: unang bahagi ng pangalan (inventory/..., ticket/...) */
        $parts = explode('/', $target);
        if (in_array($parts[0], ['admin', 'user', 'shared'], true) && isset($parts[1])) {
            array_shift($parts);
        }
        $module = count($parts) > 1 ? $parts[0] : $name;
        if (preg_match('/purch|lmr/', $target)) {
            $module = 'purchasing';
        } elseif (preg_match('/password/', $name)) {
            $module = 'auth';
        }

        /* Kinalabasan: error kapag may fatal / SQL error o HTTP 5xx; warning kapag 4xx */
        $status = http_response_code() ?: 200;
        $level  = ($state['failed'] || $status >= 500) ? 'error' : ($status >= 400 ? 'warning' : 'info');

        /* Description: "Full name(id) action target(id)"
           hal. "Juan Cruz(12) deleted Laptop(5)"  o  "Juan Cruz(12) failed to add item" */
        $verbs = [
            'add' => ['added', 'add'], 'edit' => ['updated', 'update'], 'delete' => ['deleted', 'delete'],
            'view' => ['viewed', 'view'], 'export' => ['exported', 'export'], 'print' => ['printed', 'print'],
            'generate' => ['generated', 'generate'], 'issue' => ['issued', 'issue'], 'borrow' => ['borrowed', 'borrow'],
            'return' => ['returned', 'return'], 'message' => ['sent', 'send'], 'submit' => ['submitted', 'submit'],
        ];
        // May binago sa database: ang uri ng ginawa ay galing sa totoong pagbabago
        if ($hasCh && in_array($action, ['submit', 'view', 'edit', 'add', 'delete', 'generate'], true)) {
            $action = $byOps();
        }
        $verb = $level === 'info' ? $verbs[$action][0] : 'failed to ' . $verbs[$action][1];

        $object = strtolower($object ?? $name);
        $object = preg_replace('/^(process|add|create|update|edit|delete|remove|toggle|save|submit|send|view|export|print|generate|approve|reject|assign|borrow|issue|return)_|_(sql|id)$/', '', $object);
        if (in_array($object, ['', 'view', 'add', 'edit', 'update', 'delete', 'save', 'index'], true)) {
            $object = $module;               // hal. "ticket/view" -> "ticket"
        }
        $object = trim(str_replace('_', ' ', $object));

        // Target: "pangalan(id)". Item at user ay hinahanap ang totoong pangalan
        // (hal. "Laptop(5)"); ang iba ay ang uri + id (hal. "ticket(1042)").
        // Walang id (hal. pagbukas ng listahan) -> pangalan lang ("all assets").
        // Ang iba pang ipinasa ay nasa "details".
        $input  = array_merge($_GET, $_POST);
        $targetLabel = $object;
        foreach ($input as $key => $value) {
            $key = (string) $key;
            if (!is_scalar($value) || !preg_match('/^[1-9]\d*$/', (string) $value) || !preg_match('/(^|_)id$/i', $key)) {
                continue;
            }
            if (strcasecmp($key, 'item_id') === 0) {
                $targetLabel = itsm_log_label(itsm_log_lookup('item', (int) $value), $value, 'item');
            } elseif (preg_match('/(^|_)user_id$/i', $key)) {
                $targetLabel = itsm_log_label(itsm_log_lookup('user', (int) $value), $value, 'user');
            } elseif (isset(itsm_log_refs()[strtolower($key)]) || strtolower($key) === 'request_id') {
                $kind = itsm_log_tables()[(itsm_log_refs()[strtolower($key)][0] ?? 'request_tb')][0] ?? $object;
                $targetLabel = $kind . ' ' . itsm_log_label(itsm_log_ref_name(strtolower($key), $value, $target), $value, '');
            } else {
                $targetLabel = itsm_log_label($object, $value);
            }
            break;                               // unang id lang ang target
        }
        $actor = itsm_log_user();
        $who   = itsm_log_label($actor['name'], $actor['id'], 'Guest');

        if ($viewEp && $level === 'info') {
            // "viewed the details of Credential FIREWALL Cebu(12)"
            [$vt, $vpk, $vkeys] = $viewEp;
            $vid = null;
            foreach ($vkeys as $k) if (isset($input[$k]) && is_scalar($input[$k]) && preg_match('/^[1-9]\d*$/', (string) $input[$k])) { $vid = (string) $input[$k]; break; }
            $vrow = [];
            $vcol = itsm_log_tables()[$vt][1] ?? null;
            if ($vid !== null && $vcol && ($db = itsm_log_db()) && ($st = @$db->prepare("SELECT `$vcol` FROM `$vt` WHERE `$vpk` = ?"))) {
                $st->bind_param('s', $vid);
                if (@$st->execute() && ($x = $st->get_result()->fetch_row())) $vrow[$vcol] = $x[0];
                $st->close();
            }
            $description = $who . ' viewed the details of ' . itsm_log_row_label($vt, $vid, $vrow);
        } elseif ($action === 'view' && !$hasCh) {
            // "viewed the "Inventory › Credentials" page (filters: status = open)"
            $extra = [];
            foreach ($_GET as $k => $v) {
                if (in_array($k, ['page', 'ajax', 'v', '_'], true) || !is_scalar($v) || $v === '') continue;
                $extra[] = $k . ' = ' . (itsm_log_is_secret((string) $k) ? '***' : itsm_log_cut((string) $v, 60));
            }
            $description = $who . ' viewed the "' . itsm_log_page_name($target) . '" page'
                         . ($targetLabel !== $object ? ' — ' . $targetLabel : '')
                         . ($extra ? ' (' . implode(', ', array_slice($extra, 0, 8)) . ')' : '');
        } elseif ($hasCh) {
            // Lahat ng binago, isang linya bawat record
            $description = $who . ' ' . implode("\n", $ch['lines']);
        } else {
            $description = $who . ' ' . $verb . ' ' . $targetLabel;
        }

        /* Details: ano ang ipinasa at ano ang kinalabasan */
        $details = ['target' => $target, 'http_status' => $status];
        $get = $_GET;
        unset($get['page'], $get['ajax']);
        if ($get) {
            $details['get'] = itsm_log_clean($get);
        }
        if ($_POST) {
            $details['post'] = itsm_log_clean($_POST);
        }
        if (!empty($_FILES)) {
            foreach ($_FILES as $field => $file) {
                $details['files'][$field] = is_array($file['name'] ?? null)
                    ? array_slice(array_filter($file['name']), 0, 20)
                    : ($file['name'] ?? '');
            }
        }
        foreach (headers_list() as $header) {
            if (stripos($header, 'Location:') === 0) {
                $details['redirect'] = itsm_log_cut(trim(substr($header, 9)), 300);
            }
        }
        $details['duration_ms'] = (int) round((microtime(true) - $state['start']) * 1000);
        if ($hasCh) $details = ['changes' => $ch['items']] + $details;

        itsm_log_add('user', $level, $action, $module, $description, $details);
    }

    /*
     * ------------------------------------------------------------------------
     *  itsm_log_shutdown()
     * ------------------------------------------------------------------------
     *  ANO ITO : Tumatakbo sa dulo ng BAWAT request (kahit nag-exit o
     *            nag-fatal error ang page).
     *  OUTPUT  : 1. SYSTEM LOG ng fatal error / uncaught exception
     *            2. USER LOG ng request (itsm_log_request())
     *            3. SYSTEM LOG ng HTTP error (4xx/5xx) at mabagal na request
     *            4. Pagsulat ng lahat sa database (itsm_log_flush())
     * ------------------------------------------------------------------------
     */
    function itsm_log_shutdown(): void
    {
        $state = &$GLOBALS['ITSM_LOG'];

        try {
            $error = error_get_last();
            if ($error && ($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR))) {
                $state['failed'] = true;
                $where = itsm_log_path($error['file']) . ':' . $error['line'];
                $first = strtok($error['message'], "\n");
                itsm_log_add('system', 'error', 'fatal_error', 'php', $first . ' — ' . $where, [
                    'file'    => itsm_log_path($error['file']),
                    'line'    => $error['line'],
                    'page'    => itsm_log_target(),
                    'message' => itsm_log_cut($error['message'], 4000),
                ], md5(date('Y-m-d') . '|fatal|' . $where . '|' . $first));
            }

            // Mga binago sa database (audit triggers), bago gawin ang user log
            // Hindi kailangan sa keepalive / pang-basang AJAX (walang sinusulat; iwas dagdag na connection)
            $ajaxNm = is_string($_GET['ajax'] ?? null) ? $_GET['ajax'] : '';
            $readOnly = PHP_SAPI === 'cli' || $ajaxNm === 'keepalive' || isset(itsm_log_view_endpoints()[$ajaxNm])
                     || (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && $ajaxNm !== ''
                         && preg_match('/^(fetch|get|check|search|load|list|count|preview)_/', strtolower(basename(itsm_log_target()))));
            try {
                $state['changes'] = $readOnly ? null : itsm_log_changes();
            } finally {
                $state['busy'] = false;
            }
            if (!empty($state['changes']['raw']) && ($liveDb = itsm_log_db())) {      // realtime na table + notifications
                require_once __DIR__ . '/live.php';
                live_dispatch($liveDb, $state['changes']['raw'], (int) (itsm_log_user()['id'] ?? 0));
            }
            itsm_log_request();
            // May sariling log_activity() ang page: idagdag doon ang mga binago
            if ($state['handled'] && !empty($state['changes']['lines'])) {
                foreach (array_reverse(array_keys($state['queue']), true) as $qk) {
                    if (($state['queue'][$qk]['log_type'] ?? '') !== 'user') continue;
                    $q = &$state['queue'][$qk];
                    $q['description'] = itsm_log_cut($q['description'] . "\n" . implode("\n", $state['changes']['lines']), 6000);
                    $d = $q['details'] ? (json_decode($q['details'], true) ?: []) : [];
                    $d = ['changes' => $state['changes']['items']] + $d;
                    $q['details'] = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
                    unset($q);
                    break;
                }
            }

            if (PHP_SAPI !== 'cli') {
                $status  = http_response_code() ?: 200;
                $seconds = microtime(true) - $state['start'];

                if ($status >= 400) {
                    log_system($status >= 500 ? 'error' : 'warning', 'http_error',
                        'HTTP ' . $status . ' — ' . itsm_log_target(), ['http_status' => $status], 'http');
                }
                if ($seconds >= ITSM_LOG_SLOW_SECONDS && empty($state['long_wait'])) {   // long polling: sadyang matagal
                    log_system('warning', 'slow_request',
                        'Slow request (' . number_format($seconds, 1) . 's) — ' . itsm_log_target(),
                        ['seconds' => round($seconds, 2)], 'http');
                }
            }
        } catch (Throwable $e) {
            error_log('[ITSM logger] ' . $e->getMessage());
        }

        itsm_log_flush();
    }

    /*
     * ------------------------------------------------------------------------
     *  SIMULA
     * ------------------------------------------------------------------------
     *  - Lahat ng PHP error ay dadaan sa itsm_log_error_handler().
     *  - MYSQLI_REPORT_ERROR: ang pumalyang query ay nagiging warning para
     *    ma-log bilang "sql_error". Hindi ito nagta-throw at hindi nagbabago
     *    ang takbo ng page (false pa rin ang balik ng query, gaya ng dati).
     *  - Sa dulo ng request: itsm_log_shutdown().
     * ------------------------------------------------------------------------
     */
    set_error_handler('itsm_log_error_handler');
    mysqli_report(MYSQLI_REPORT_ERROR);
    register_shutdown_function('itsm_log_shutdown');
}
