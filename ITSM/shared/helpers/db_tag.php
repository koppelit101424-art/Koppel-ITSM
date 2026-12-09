<?php
/*
 * ============================================================================
 *  DB TAG - pangalan ng ITSM user sa bawat query (para sa MySQL logs)
 * ============================================================================
 *  ANO ITO : Iisang MySQL account ang gamit ng ITSM (config db.php), kaya sa
 *            MySQL logs ay iisang user lang ang makikita. Dito, bawat query ay
 *            may tatak sa unahan kung SINONG ITSM user ang gumawa:
 *
 *              / *ITSM u=628 n=Reynier_Apurillo p=admin r=8f3a1c2b* / SELECT ...
 *
 *              u   = user_id ng naka-login (0 = wala pa / sign-in page)
 *              n   = pangalan (ASCII, _ sa halip na space)
 *              by  = (kapag "View as") ang admin na tunay na gumagamit
 *              p   = portal (admin | user | cli)
 *              r   = request id (pareho sa activity logs: itsm_log_req_id)
 *
 *            Lumalabas ito sa MariaDB audit log (server_audit) o general log,
 *            kapag naka-on ang mga iyon sa server (DBA ang nag-o-on).
 *
 *            Kapag SARILING MySQL account ng user ang connection (shared/helpers/
 *            db_user.php), ang pagbabago ng structure (CREATE / ALTER / DROP /
 *            RENAME / TRUNCATE, at pagbasa ng triggers) ay sa app account ng
 *            ITSM tumatakbo ($sys), dahil walang ganoong privilege ang users.
 *
 *  GAMIT   : Hindi direkta: shared/helpers/db_user.php -> itsm_db_connect()
 *            (tinatawag ng includes/db.php at user/includes/db.php).
 *            Pareho pa rin ang $conn->query() / $conn->prepare() sa buong code.
 *
 *  DATA    : $_SESSION (user_id, fullname, imp), ITSM_PORTAL
 *  OUTPUT  : ItsmDb (anak ng mysqli; parehong gamit)
 * ============================================================================
 */
if (!class_exists('ItsmDb', false)) {

    class ItsmDb extends mysqli
    {
        /* App account (para sa structure) kapag user account ang connection na ito; null = app account na ito */
        private $sys = null;

        public function itsm_set_sys(mysqli $sys): void { $this->sys = $sys; }
        public function itsm_is_user(): bool { return $this->sys !== null; }
        public function itsm_app(): mysqli { return $this->sys ?? $this; }      // app account (hal. basa ng audit log)

        /* Pagbabago ng structure / triggers -> sa app account (ItsmDb din iyon: siya ang magtatatak, kaya walang tatak dito) */
        private function itsm_via_sys($q): bool
        {
            return $this->sys !== null && is_string($q) && preg_match(
                '~^\s*(?:(?:/\*.*?\*/|--[^\n]*\n|\#[^\n]*\n)\s*)*(?:CREATE|ALTER|DROP|RENAME|TRUNCATE)\b|information_schema\s*\.\s*`?triggers\b|\bSHOW\s+(?:CREATE\s+)?TRIGGERS?\b~is', $q) === 1;
        }

        /* Tatak ngayon (nagbabago kapag nag-iba ang naka-login sa loob ng request) */
        public static function tag(): string
        {
            static $key = null, $tag = '';
            $s   = isset($_SESSION) && is_array($_SESSION) ? $_SESSION : [];
            $uid = (int) ($s['user_id'] ?? 0);
            $by  = (int) ($s['imp']['by'] ?? 0);
            $k   = $uid . '|' . $by . '|' . (string) ($s['fullname'] ?? '');
            if ($k === $key) return $tag;
            $key = $k;

            $name = (string) ($s['fullname'] ?? '');
            // ñ -> n, é -> e ... (ASCII lang sa log; latin1 ang connection)
            $name = strtr($name, ['ñ' => 'n', 'Ñ' => 'N', 'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u',
                                  'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U']);
            if ($name !== '' && class_exists('Transliterator')) $name = (string) (transliterator_transliterate('Any-Latin; Latin-ASCII', $name) ?: $name);
            $name = substr(trim((string) preg_replace('/_+/', '_', preg_replace('/[^A-Za-z0-9.,\'-]+/', '_', $name)), '_'), 0, 60);
            $portal = PHP_SAPI === 'cli' ? 'cli' : (defined('ITSM_PORTAL') ? (string) ITSM_PORTAL : '-');
            $req = function_exists('itsm_log_req_id') ? substr(preg_replace('/[^A-Za-z0-9]/', '', itsm_log_req_id()), 0, 16) : '';

            $t = 'ITSM u=' . $uid . ($name !== '' ? ' n=' . $name : '') . ($by ? ' by=' . $by : '')
               . ' p=' . preg_replace('/[^a-z]/', '', $portal) . ($req !== '' ? ' r=' . $req : '');
            if (PHP_SAPI === 'cli') $t .= ' s=' . preg_replace('/[^A-Za-z0-9_.-]/', '', basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')));
            $tag = '/*' . str_replace('*/', '', $t) . '*/ ';
            return $tag;
        }

        #[\ReturnTypeWillChange]
        public function query($query, $result_mode = MYSQLI_STORE_RESULT)
        {
            if ($this->itsm_via_sys($query)) return $this->sys->query($query, $result_mode);
            return parent::query(self::tag() . $query, $result_mode);
        }

        #[\ReturnTypeWillChange]
        public function prepare($query)
        {
            if ($this->itsm_via_sys($query)) return $this->sys->prepare($query);
            return parent::prepare(self::tag() . $query);
        }

        #[\ReturnTypeWillChange]
        public function real_query($query)
        {
            if ($this->itsm_via_sys($query)) return $this->sys->real_query($query);
            return parent::real_query(self::tag() . $query);
        }

        #[\ReturnTypeWillChange]
        public function multi_query($query)
        {
            if ($this->itsm_via_sys($query)) return $this->sys->multi_query($query);
            return parent::multi_query(self::tag() . $query);
        }
    }

    /*
     * Palitan ang connection ng config ng ItsmDb (parehong host/user/DB).
     * Kapag hindi maka-connect ulit: ibalik ang dati (walang tatak, pero gumagana ang system).
     */
    function itsm_db_tagged($conn, $host = null, $user = null, $pass = null, $db = null)
    {
        if ($conn instanceof ItsmDb || !($conn instanceof mysqli) || $conn->connect_errno || $host === null || $user === null) return $conn;
        $mode = (new mysqli_driver())->report_mode;
        mysqli_report(MYSQLI_REPORT_OFF);
        $charset = $conn->character_set_name();
        $nu = @new ItsmDb($host, $user, (string) $pass, (string) $db);
        mysqli_report($mode);
        if ($nu->connect_errno) return $conn;
        if ($charset && $nu->character_set_name() !== $charset) $nu->set_charset($charset);
        $conn->close();
        return $nu;
    }
}
