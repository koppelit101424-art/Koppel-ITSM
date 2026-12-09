<?php
/*
 * ============================================================================
 *  FEEDBACK - DATA AT MGA LISTAHAN (shared: user + admin)
 * ============================================================================
 *  ANO ITO : Mga problema, suggestion at tanong ng users tungkol sa ITSM mismo.
 *            Dalawang "wika" sa iisang data:
 *              user  -> simpleng salita ("Something isn't working", "Received")
 *              admin -> dev terms (Bug, Severity, Triaged, GitHub issue)
 *  GAMIT   : require_once __DIR__ . '/lib.php';  fb_schema($conn);
 *  DATA    : feedback_tb, feedback_file_tb, feedback_msg_tb (kusang ginagawa)
 *            Files: ITSM/uploads/feedback/ (sa ?ajax=feedback&file=ID lang binubuksan)
 *  OUTPUT  : Mga function lang.
 * ============================================================================
 */
require_once __DIR__ . '/../helpers/permissions.php';
require_once __DIR__ . '/../helpers/notifications.php';

if (!function_exists('fb_schema')) {

    define('FB_MAX_FILES', 5);
    define('FB_MAX_SIZE', 10 * 1024 * 1024);
    define('FB_EXT', ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf']);

    function fb_schema(mysqli $conn): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        $r = $conn->query("SHOW TABLES LIKE 'feedback_msg_tb'");
        if ($r && $r->num_rows) return;
        $end = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci';
        $conn->query("CREATE TABLE IF NOT EXISTS feedback_tb (
            feedback_id  INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id      INT NOT NULL,
            type         VARCHAR(20) NOT NULL,
            title        VARCHAR(150) NOT NULL,
            details      TEXT NOT NULL,
            expected     TEXT NULL,
            impact       VARCHAR(20) NOT NULL DEFAULT '',
            area         VARCHAR(60) NOT NULL DEFAULT '',
            context_json TEXT NULL,
            status       VARCHAR(20) NOT NULL DEFAULT 'new',
            severity     VARCHAR(20) NOT NULL DEFAULT '',
            priority     VARCHAR(5)  NOT NULL DEFAULT '',
            assigned_to  INT NULL,
            duplicate_of INT UNSIGNED NULL,
            gh_number    INT UNSIGNED NULL,
            gh_state     VARCHAR(20) NOT NULL DEFAULT '',
            gh_checked   DATETIME NULL,
            created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_user (user_id), KEY idx_status (status)
        )$end");
        $conn->query("CREATE TABLE IF NOT EXISTS feedback_file_tb (
            file_id     INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            feedback_id INT UNSIGNED NOT NULL,
            file_name   VARCHAR(200) NOT NULL,
            file_path   VARCHAR(200) NOT NULL,
            mime        VARCHAR(80)  NOT NULL DEFAULT '',
            KEY idx_fb (feedback_id)
        )$end");
        $conn->query("CREATE TABLE IF NOT EXISTS feedback_msg_tb (
            msg_id      INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            feedback_id INT UNSIGNED NOT NULL,
            user_id     INT NOT NULL,
            kind        VARCHAR(10) NOT NULL,
            body        TEXT NOT NULL,
            created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_fb (feedback_id)
        )$end");      // kind: reply (kita ng user) | note (dev lang) | event (kita ng user) | log (dev lang)
    }

    /* key => [salita ng user, paliwanag, icon, dev term, label sa GitHub] */
    function fb_types(): array
    {
        return [
            'bug'         => ["Something isn't working", 'An error, a button that does nothing, wrong information', 'fa-triangle-exclamation', 'Bug', 'bug'],
            'enhancement' => ['I have an idea', 'A suggestion to make the system better', 'fa-lightbulb', 'Enhancement', 'enhancement'],
            'ux'          => ['Something is confusing', 'Hard to find, hard to use or unclear', 'fa-compass', 'UX', 'enhancement'],
            'question'    => ['I have a question', 'Ask how something in the system works', 'fa-circle-question', 'Question', 'question'],
        ];
    }
    /* key => [salita ng user, dev severity] */
    function fb_impacts(): array
    {
        return ['blocked' => ["I can't continue my work", 'critical'], 'slowed' => ['I can work, but it slows me down', 'major'], 'small' => ["It's a small thing", 'minor']];
    }
    /* key => [salita ng user, dev term, kulay] */
    function fb_statuses(): array
    {
        return [
            'new'         => ['Received', 'New', 'blue'],
            'triaged'     => ['Being checked', 'Triaged', 'amber'],
            'in_progress' => ['In progress', 'In progress', 'purple'],
            'in_review'   => ['Being tested', 'In review', 'purple'],
            'resolved'    => ['Done', 'Resolved', 'green'],
            'wont_fix'    => ['Not planned', "Won't fix", 'slate'],
            'duplicate'   => ['Already reported', 'Duplicate', 'slate'],
        ];
    }
    function fb_closed(): array { return ['resolved', 'wont_fix', 'duplicate']; }
    function fb_severities(): array { return ['critical' => ['Critical', 'red'], 'major' => ['Major', 'orange'], 'minor' => ['Minor', 'blue'], 'trivial' => ['Trivial', 'slate']]; }
    function fb_priorities(): array { return ['P0', 'P1', 'P2', 'P3']; }
    function fb_areas(string $portal): array
    {
        $a = ['Log in and account', 'Announcements', 'Tickets', 'IT LMR', 'Purchasing LMR', 'Issued Assets', 'Help Center', 'Notifications'];
        if ($portal === 'admin') array_push($a, 'Dashboard', 'Inventory', 'Credentials', 'Organization', 'Permissions', 'Logs', 'Settings');
        $a[] = 'Other / not sure';
        return $a;
    }
    function fb_ref(int $id): string { return 'FB-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT); }

    /* ---------- ACCESS ---------- */
    function fb_is_admin(): bool { return defined('ITSM_PORTAL') && ITSM_PORTAL === 'admin'; }
    function fb_can(mysqli $conn, string $key): bool
    {
        if (!fb_is_admin()) return false;
        return perm_allowed($conn, $key, strcasecmp((string) ($_SESSION['user_type'] ?? ''), 'admin') === 0);
    }
    /* Mga tatanggap ng abiso kapag may bagong feedback: admin na puwedeng tumingin */
    function fb_staff(mysqli $conn): array
    {
        $r = $conn->query("SELECT user_id FROM user_tb WHERE is_active = 1 AND user_type = 'admin'");
        $ids = $r ? array_map('intval', array_column($r->fetch_all(MYSQLI_ASSOC), 'user_id')) : [];
        if (!perm_is_enforced($conn, 'afeedback.view')) return $ids;
        return array_values(array_filter($ids, static fn($u) => itsm_can($conn, 'afeedback.view', $u)));
    }

    /* ---------- PAGBASA ---------- */
    function fb_rows(mysqli $conn, string $where = '1', int $limit = 1000): array
    {
        $r = $conn->query("SELECT f.*, u.fullname, u.department, u.company, a.fullname AS assignee,
                                  (SELECT COUNT(*) FROM feedback_file_tb x WHERE x.feedback_id = f.feedback_id) AS files,
                                  (SELECT COUNT(*) FROM feedback_msg_tb m WHERE m.feedback_id = f.feedback_id AND m.kind = 'reply') AS replies,
                                  (SELECT m.body LIKE 'Confirmed%' FROM feedback_msg_tb m WHERE m.feedback_id = f.feedback_id AND m.kind = 'event' ORDER BY m.msg_id DESC LIMIT 1) AS confirmed
                             FROM feedback_tb f
                             LEFT JOIN user_tb u ON u.user_id = f.user_id
                             LEFT JOIN user_tb a ON a.user_id = f.assigned_to
                            WHERE $where ORDER BY f.feedback_id DESC LIMIT $limit");
        return $r ? fb_utf8($r->fetch_all(MYSQLI_ASSOC)) : [];
    }
    function fb_utf8($v)
    {
        if (is_array($v)) return array_map('fb_utf8', $v);
        return is_string($v) && !mb_check_encoding($v, 'UTF-8') ? mb_convert_encoding($v, 'UTF-8', 'ISO-8859-1') : $v;
    }
    function fb_when($v): string { return ($t = strtotime((string) $v)) ? date('M j, Y g:i A', $t) : ''; }
    /*
     * MARKA SA PAGE ("Mark on the page"): kahon + comment na iginuhit ng nag-report
     * habang umiikot sa system (assets/js/feedback_mark.js). Additive na table.
     */
    function fb_mark_schema(mysqli $conn): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        $r = $conn->query("SHOW TABLES LIKE 'feedback_mark_tb'");
        if ($r && $r->num_rows) {
            // Marka sa loob ng pop-up: 'modal:<id o pamagat>' ('' = page). Additive.
            if (!$conn->query("SHOW COLUMNS FROM feedback_mark_tb LIKE 'anchor'")->num_rows) {
                $conn->query("ALTER TABLE feedback_mark_tb ADD COLUMN anchor VARCHAR(120) NOT NULL DEFAULT '' AFTER context");
            }
            // Nakadikit sa mismong element (assets/js/mark_anchor.js). Additive.
            if (!$conn->query("SHOW COLUMNS FROM feedback_mark_tb LIKE 'target'")->num_rows) {
                $conn->query("ALTER TABLE feedback_mark_tb ADD COLUMN target TEXT NULL AFTER anchor");
            }
            return;
        }
        $conn->query("CREATE TABLE IF NOT EXISTS feedback_mark_tb (
            mark_id     INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            feedback_id INT UNSIGNED NOT NULL,
            portal      VARCHAR(10)  NOT NULL DEFAULT 'user',
            page_key    VARCHAR(120) NOT NULL DEFAULT '',
            page_title  VARCHAR(150) NOT NULL DEFAULT '',
            url         VARCHAR(500) NOT NULL DEFAULT '',
            context     VARCHAR(150) NOT NULL DEFAULT '',
            anchor      VARCHAR(120) NOT NULL DEFAULT '',
            target      TEXT NULL,
            box_x INT NOT NULL, box_y INT NOT NULL, box_w INT NOT NULL, box_h INT NOT NULL,
            view_w      INT NOT NULL DEFAULT 0,
            comment     VARCHAR(1000) NOT NULL DEFAULT '',
            KEY idx_fb (feedback_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    }
    /* Mga marka ng isang report (para sa detalye: "Show on page") */
    function fb_marks(mysqli $conn, int $id): array
    {
        fb_mark_schema($conn);
        $out = [];
        foreach ($conn->query("SELECT * FROM feedback_mark_tb WHERE feedback_id = $id ORDER BY mark_id")->fetch_all(MYSQLI_ASSOC) as $i => $m) {
            $out[] = ['id' => (int) $m['mark_id'], 'no' => $i + 1, 'portal' => (string) $m['portal'], 'page_key' => (string) $m['page_key'],
                      'page_title' => fb_utf8($m['page_title']), 'url' => (string) $m['url'], 'context' => fb_utf8($m['context']),
                      'comment' => fb_utf8($m['comment'])];
        }
        return $out;
    }

    function fb_files(mysqli $conn, int $id): array
    {
        $out = [];
        foreach ($conn->query("SELECT file_id, file_name, mime FROM feedback_file_tb WHERE feedback_id = $id ORDER BY file_id")->fetch_all(MYSQLI_ASSOC) as $f) {
            $out[] = ['id' => (int) $f['file_id'], 'name' => fb_utf8($f['file_name']), 'image' => strpos($f['mime'], 'image/') === 0, 'url' => 'index.php?ajax=feedback&file=' . (int) $f['file_id']];
        }
        return $out;
    }
    function fb_messages(mysqli $conn, int $id, bool $dev): array
    {
        $kinds = $dev ? "'reply','note','event','log'" : "'reply','event'";
        $me  = (int) ($_SESSION['user_id'] ?? 0);
        $own = (int) ($conn->query("SELECT user_id FROM feedback_tb WHERE feedback_id = $id")->fetch_row()[0] ?? 0);
        $out = [];
        foreach ($conn->query("SELECT m.*, u.fullname FROM feedback_msg_tb m LEFT JOIN user_tb u ON u.user_id = m.user_id
                                WHERE m.feedback_id = $id AND m.kind IN ($kinds) ORDER BY m.msg_id")->fetch_all(MYSQLI_ASSOC) as $m) {
            $m = fb_utf8($m);
            $out[] = ['id' => (int) $m['msg_id'], 'kind' => $m['kind'], 'body' => $m['body'], 'when' => fb_when($m['created_at']),
                      'who' => (int) $m['user_id'] === $me ? 'You' : ($dev || (int) $m['user_id'] === $own ? (string) $m['fullname'] : 'IT team'),
                      'mine' => (int) $m['user_id'] === $me, 'reporter' => (int) $m['user_id'] === $own];
        }
        return $out;
    }
    function fb_message(mysqli $conn, int $id, int $by, string $kind, string $body): void
    {
        $s = $conn->prepare('INSERT INTO feedback_msg_tb (feedback_id, user_id, kind, body) VALUES (?, ?, ?, ?)');
        if (!$s || !$s->bind_param('iiss', $id, $by, $kind, $body) || !$s->execute()) throw new RuntimeException($conn->error);
        $s->close();
    }

    /* Para sa user: simpleng salita lang, walang dev na detalye */
    function fb_for_user(array $r): array
    {
        $st = fb_statuses()[$r['status']] ?? fb_statuses()['new'];
        $ty = fb_types()[$r['type']] ?? fb_types()['question'];
        return ['id' => (int) $r['feedback_id'], 'ref' => fb_ref((int) $r['feedback_id']), 'title' => $r['title'], 'type' => $r['type'], 'type_label' => $ty[0], 'icon' => $ty[2],
                'status' => $r['status'], 'status_label' => $st[0], 'tone' => $st[2], 'area' => $r['area'], 'created' => fb_when($r['created_at']),
                'replies' => (int) $r['replies'], 'files' => (int) $r['files'], 'confirmed' => !empty($r['confirmed']), 'closed' => in_array($r['status'], fb_closed(), true)];
    }
    /* Para sa admin / dev */
    function fb_for_admin(array $r): array
    {
        return ['id' => (int) $r['feedback_id'], 'ref' => fb_ref((int) $r['feedback_id']), 'title' => $r['title'], 'type' => $r['type'], 'type_label' => fb_types()[$r['type']][3] ?? $r['type'],
                'status' => $r['status'], 'status_label' => fb_statuses()[$r['status']][1] ?? $r['status'], 'tone' => fb_statuses()[$r['status']][2] ?? 'slate',
                'severity' => $r['severity'], 'priority' => $r['priority'], 'area' => $r['area'], 'assigned_to' => (int) $r['assigned_to'], 'assignee' => (string) $r['assignee'],
                'reporter' => (string) $r['fullname'], 'department' => (string) $r['department'], 'company' => (string) $r['company'], 'files' => (int) $r['files'], 'replies' => (int) $r['replies'],
                'duplicate_of' => (int) $r['duplicate_of'], 'gh_number' => (int) $r['gh_number'], 'gh_state' => $r['gh_state'],
                'created' => fb_when($r['created_at']), 'created_ts' => (int) strtotime((string) $r['created_at']), 'closed' => in_array($r['status'], fb_closed(), true)];
    }
}
