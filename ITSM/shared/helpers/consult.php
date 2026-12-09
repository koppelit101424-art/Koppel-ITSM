<?php
/*
 * ============================================================================
 *  SYSTEM CONSULTATIONS - DATA + CONSULTATION MODE (read-only na pag-ikot)
 * ============================================================================
 *  ANO ITO : Talaan ng mga konsultasyon tungkol sa system (Admin > Administration
 *            > System Consultations), at ang CONSULTATION MODE:
 *              - nakakaikot sa buong Admin portal, nakakapindot at nakakapag-type,
 *                pero WALANG nase-save (harang dito sa server, gaya ng "View as")
 *              - puwedeng gumuhit ng kahon (right-click + drag) at mag-comment
 *                sa bahaging iyon ng page (assets/js/consult_mode.js)
 *            Admin portal lang (hiwalay ang session ng User portal).
 *
 *  GAMIT   : require_once .../shared/helpers/consult.php;
 *            consult_schema($conn)        -> gawa ng tables (additive; HUWAG sa loob ng transaction)
 *            consult_active()             -> ['id','code','title','started'] o null
 *            itsm_consult_boot()          -> tinatawag sa includes/auth.php (harang sa pag-save)
 *            consult_next_code($conn)     -> 'CONS-2026-0001'
 *
 *  DATA    : consult_tb (mga konsultasyon), consult_note_tb (kahon + comment bawat page)
 *            $_SESSION['consult']
 *  OUTPUT  : Mga function lang.
 * ============================================================================
 */

if (!function_exists('consult_schema')) {

    function consult_schema(mysqli $conn): bool
    {
        static $ok = null;
        if ($ok !== null) return $ok;
        $conn->query("CREATE TABLE IF NOT EXISTS consult_tb (
            consult_id     INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            code           VARCHAR(20)  NOT NULL,
            title          VARCHAR(150) NOT NULL,
            consult_type   VARCHAR(30)  NOT NULL DEFAULT 'review',
            consult_date   DATE         NOT NULL,
            time_start     TIME         NULL,
            time_end       TIME         NULL,
            system_version VARCHAR(30)  NOT NULL DEFAULT '',
            environment    VARCHAR(30)  NOT NULL DEFAULT 'staging',
            facilitator_id INT          NULL,
            attendees      TEXT         NULL,              -- JSON: [{id, name}] (id 0 = taga-labas)
            agenda         TEXT         NULL,
            summary        TEXT         NULL,
            action_items   TEXT         NULL,
            status         VARCHAR(12)  NOT NULL DEFAULT 'scheduled',   -- scheduled | ongoing | completed | cancelled
            created_by     INT          NULL,
            created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at     DATETIME     NULL,
            UNIQUE KEY uq_code (code),
            KEY idx_date (consult_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        $conn->query("CREATE TABLE IF NOT EXISTS consult_note_tb (
            note_id     INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            consult_id  INT UNSIGNED NOT NULL,
            page_key    VARCHAR(120) NOT NULL,              -- ?page= (hal. ticket/purch_lmr)
            page_title  VARCHAR(150) NOT NULL DEFAULT '',
            url         VARCHAR(500) NOT NULL DEFAULT '',
            context     VARCHAR(150) NOT NULL DEFAULT '',   -- hal. pamagat ng bukas na pop-up
            box_x       INT          NOT NULL,              -- px mula sa kaliwa ng .content
            box_y       INT          NOT NULL,              -- px mula sa itaas ng .content
            box_w       INT          NOT NULL,
            box_h       INT          NOT NULL,
            view_w      INT          NOT NULL DEFAULT 0,    -- lapad ng .content noon (para sa lapad ngayon)
            comment     TEXT         NOT NULL,
            tag         VARCHAR(20)  NOT NULL DEFAULT 'note', -- note | issue | idea | question
            status      VARCHAR(10)  NOT NULL DEFAULT 'open', -- open | resolved
            created_by  INT          NULL,
            created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at  DATETIME     NULL,
            KEY idx_consult (consult_id),
            KEY idx_page (consult_id, page_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        $r = $conn->query("SHOW TABLES LIKE 'consult_note_tb'");
        $ok = ($r && $r->num_rows > 0);
        // Kahon sa loob ng pop-up: 'modal:<id o pamagat>' ('' = page). Additive.
        if ($ok && !$conn->query("SHOW COLUMNS FROM consult_note_tb LIKE 'anchor'")->num_rows) {
            $conn->query("ALTER TABLE consult_note_tb ADD COLUMN anchor VARCHAR(120) NOT NULL DEFAULT '' AFTER context");
        }
        // Nakadikit sa mismong element (assets/js/mark_anchor.js): JSON {sel, dx, dy, w, h, aw, st, mt}. Additive.
        if ($ok && !$conn->query("SHOW COLUMNS FROM consult_note_tb LIKE 'target'")->num_rows) {
            $conn->query("ALTER TABLE consult_note_tb ADD COLUMN target TEXT NULL AFTER anchor");
        }
        return $ok;
    }

    /*
     * Target ng kahon (mark_anchor.js capture): sinusuri at nililinis bago i-save.
     * OUTPUT: JSON string o null
     */
    function consult_clean_target(string $raw): ?string
    {
        $t = json_decode($raw, true);
        if (!is_array($t) || !is_string($t['sel'] ?? null) || $t['sel'] === '' || mb_strlen($t['sel']) > 1500) return null;
        $st = [];
        foreach (is_array($t['st'] ?? null) ? array_slice($t['st'], 0, 15, true) : [] as $k => $v) {
            if (is_string($k) && is_scalar($v) && strlen($k) <= 40) $st[$k] = mb_substr((string) $v, 0, 120);
        }
        $n = static fn($k) => max(-50000, min(50000, (int) round((float) ($t[$k] ?? 0))));
        $out = ['v' => 1, 'sel' => $t['sel'], 'dx' => $n('dx'), 'dy' => $n('dy'), 'w' => max(8, $n('w')), 'h' => max(8, $n('h')), 'aw' => max(0, $n('aw')),
                'st' => (object) $st, 'mt' => mb_substr((string) ($t['mt'] ?? ''), 0, 140)];
        // Row ng target (laman nito), para sumunod sa row kahit nag-search / filter / lumipat ng tab
        if (is_string($t['rk'] ?? null) && $t['rk'] !== '' && preg_match('/^[a-z][a-z0-9-]{0,19}$/', (string) ($t['rt'] ?? ''))) {
            $out['rt'] = $t['rt'];
            $out['rk'] = mb_substr($t['rk'], 0, 120);
            $out['rs'] = is_string($t['rs'] ?? null) ? mb_substr($t['rs'], 0, 600) : '';
        }
        // Bukas na tab / pinili noong ginawa (mark_anchor.js actives): nakatago kapag iba na
        $ac = [];
        foreach (is_array($t['ac'] ?? null) ? array_slice($t['ac'], 0, 12) : [] as $k) {
            if (is_string($k) && $k !== '') $ac[] = mb_substr($k, 0, 160);
        }
        if ($ac) $out['ac'] = $ac;
        $j = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($j) > 6000 && isset($out['ac'])) { unset($out['ac']); $j = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
        return strlen($j) <= 6000 ? $j : null;
    }

    /* Mga uri / status (label) */
    function consult_types(): array
    {
        return ['review' => 'System review', 'training' => 'Training / walkthrough', 'issue' => 'Issue / bug report',
                'feature' => 'Feature request', 'uat' => 'User acceptance test', 'other' => 'Other'];
    }
    function consult_statuses(): array
    {
        return ['scheduled' => 'Scheduled', 'ongoing' => 'Ongoing', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
    }
    function consult_tags(): array
    {
        return ['note' => 'Note', 'issue' => 'Issue', 'idea' => 'Idea', 'question' => 'Question'];
    }

    /* Susunod na numero: CONS-<taon>-0001 */
    function consult_next_code(mysqli $conn, string $date = ''): string
    {
        $y = preg_match('/^\d{4}/', $date) ? substr($date, 0, 4) : date('Y');
        $like = 'CONS-' . $y . '-%';
        $st = $conn->prepare('SELECT MAX(CAST(SUBSTRING(code, 11) AS UNSIGNED)) FROM consult_tb WHERE code LIKE ?');
        $st->bind_param('s', $like);
        $st->execute();
        $n = (int) ($st->get_result()->fetch_row()[0] ?? 0);
        $st->close();
        return 'CONS-' . $y . '-' . str_pad((string) ($n + 1), 4, '0', STR_PAD_LEFT);
    }

    /* Naka-consultation mode ba (admin portal) */
    function consult_active(): ?array
    {
        $c = $_SESSION['consult'] ?? null;
        return is_array($c) && !empty($c['id']) ? $c : null;
    }

    /*
     * ------------------------------------------------------------------------
     *  itsm_consult_boot()  -> HARANG sa pag-save habang naka-consultation mode
     * ------------------------------------------------------------------------
     *  Kapareho ng "View as" (shared/helpers/impersonate.php): anumang hindi GET
     *  (maliban sa consult_* at mga pang-basa) at GET na pang-bura = harang.
     *  Logout = lumabas muna sa consultation mode.
     * ------------------------------------------------------------------------
     */
    function itsm_consult_boot(): void
    {
        $c = consult_active();
        if (!$c) return;
        if (!empty($_SESSION['imp'])) { unset($_SESSION['consult']); return; }     // "View as": hindi sabay
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $ajax = is_string($_GET['ajax'] ?? null) ? $_GET['ajax'] : '';
        $page = is_string($_GET['page'] ?? null) ? $_GET['page'] : '';
        $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        if ($script === 'logout.php') { unset($_SESSION['consult']); return; }      // logout: tuloy, labas na sa mode
        $name = strtolower(basename($ajax !== '' ? $ajax : ($page !== '' ? $page : $script)));
        $readOk = strpos($ajax, 'consult_') === 0
               || in_array($ajax, ['keepalive', 'ui_log', 'user_profile', 'perm_pov_options', 'notifications'], true)   // notifications: "nabasa na" lang
               || preg_match('/^(fetch|get|check|search|load|list|count|preview)_/', $ajax);
        $writes = ($method !== 'GET' && !$readOk)
               || ($method === 'GET' && preg_match('/(^|_)(delete|remove)(_|$)/', $name));
        if (!$writes) return;
        $msg = 'Consultation mode is on: changes are not saved. Exit consultation mode to save.';
        if ($ajax !== '' || stripos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'json') !== false || !empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'status' => 'error', 'message' => $msg, 'error' => $msg, 'consult_block' => true, 'read_only' => true]);
        } else {
            header('Location: index.php?' . http_build_query(['page' => $page !== '' ? $page : null, 'msg' => $msg, 'msg_type' => 'warning']));
        }
        exit;
    }
}
