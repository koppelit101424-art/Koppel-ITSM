<?php
/*
 * ============================================================================
 *  PURCHASING LMR - APPROVERS AT PIRMA (signature over printed name)
 * ============================================================================
 *  ANO ITO : Kapareho ng IT LMR approval, pero para sa Purchasing LMR:
 *              prepared / checked / recommend / noted -> opsyonal, kahit anong ayos, bago ma-approve
 *              approve    -> APPROVED BY            (KAILANGAN; dito lang nagkakaroon ng LMR No.)
 *            ASK FOR SIGNATURE (purch_sig_request_tb): puwedeng hilingin sa isang
 *            tiyak na user na pumirma sa isang hakbang (hal. Canvassed by) kahit
 *            wala siya sa listahan ng Settings. Hindi kasama ang Approved by.
 *              canvass    -> CANVASSED BY           (opsyonal; Canvassing hanggang Draft PO Approved, kahit hindi pa approved)
 *              canvass_ok -> CANVASSED APPROVED BY  (opsyonal; pagkatapos ng Canvassed by kung may listahan)
 *            Naka-key sa purch_lmr_tb.lmr_id (HINDI sa lmr_no: napapalitan
 *            ang REQ-… ng opisyal na numero pagka-approve).
 *            Hiwalay sa IT LMR (la_*), para walang epekto roon.
 *  GAMIT   : require_once __DIR__ . '/purch_approval.php';
 *            pa_active($conn)              -> may Approver na (naka-ON ang approval)
 *            pa_can($conn, $uid, 'approve')
 *            pa_sign($conn, $lmrId, $stage, $uid, $sigId)
 *            pa_reject($conn, $lmrId, $uid, $reason)
 *            pa_gate($conn, $ids, $newStatus) -> '' o mensahe (Pending -> lampas, walang pirma)
 *            pa_print_overlay($conn, $lmrId, $mapMode, $n)
 *  DATA    : purch_approval_tb, purch_approver_tb, purch_approval_setting_tb (bago; dagdag lang),
 *            purch_request_tb, purch_request_history_tb, purch_lmr_tb,
 *            user_signatures (shared/helpers/signature.php), uploads/signatures/purch/
 *  OUTPUT  : Mga function lang.
 * ============================================================================
 */
require_once __DIR__ . '/../helpers/signature.php';
require_once __DIR__ . '/../config/purchasing.php';
require_once __DIR__ . '/lmr_schema.php';

if (!function_exists('pa_stages')) {

function pa_stages(): array
{
    return [
        // Hindi galing sa IT LMR lang: gumawa ng LMR (Prepared by) -> department head (Checked by)
        // Bago ma-approve: LAHAT opsyonal at kahit anong ayos (hindi hinihintay ng Approver)
        'prepared'   => ['label' => 'Prepared by',           'list' => 'Prepared by',            'box' => 'PREPARED BY',           'verb' => 'Sign',    'required' => false],
        'checked'    => ['label' => 'Checked by',            'list' => 'Department heads',       'box' => 'CHECKED BY',            'verb' => 'Sign',    'required' => false],
        'recommend'  => ['label' => 'Recommended by',        'list' => 'Recommended by',         'box' => 'RECOMMENDED BY',        'verb' => 'Sign',    'required' => false],
        'noted'      => ['label' => 'Noted by',              'list' => 'Noted by',               'box' => 'NOTED BY',              'verb' => 'Sign',    'required' => false],
        'approve'    => ['label' => 'Approver',              'list' => 'Approvers',              'box' => 'APPROVED BY',           'verb' => 'Approve', 'required' => true],
        'canvass'    => ['label' => 'Canvassed by',          'list' => 'Canvassed by',           'box' => 'CANVASSED BY',          'verb' => 'Sign',    'required' => false],
        'canvass_ok' => ['label' => 'Canvassed approved by', 'list' => 'Canvassed approved by',  'box' => 'CANVASSED APPROVED BY', 'verb' => 'Sign',    'required' => false],
    ];
}

/* Mga hakbang na may listahan sa Settings (Approvers pane) */
function pa_list_stages(): array
{
    return ['recommend', 'noted', 'approve', 'canvass', 'canvass_ok'];
}

/* Mga hakbang BAGO ma-approve (opsyonal maliban sa approve; kahit anong ayos) */
function pa_pre_stages(): array
{
    return ['prepared', 'checked', 'recommend', 'noted', 'approve'];
}

/* Mga status na puwedeng pirmahan ang Canvassed by / Canvassed approved by */
function pa_canvass_statuses(): array
{
    return ['canvassing', 'negotiation', 'draft po under discussion', 'draft po approved'];
}

function pa_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $conn->query("CREATE TABLE IF NOT EXISTS purch_approver_tb (
        stage    VARCHAR(12) NOT NULL,
        user_id  INT         NOT NULL,
        added_by INT         NULL,
        added_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (stage, user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $conn->query("CREATE TABLE IF NOT EXISTS purch_approval_tb (
        id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        lmr_id      INT UNSIGNED NOT NULL,
        stage       VARCHAR(12)  NOT NULL,
        user_id     INT          NOT NULL,
        signer_name VARCHAR(150) NOT NULL,
        sig_file    VARCHAR(100) NOT NULL,
        signed_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_lmr_stage (lmr_id, stage),
        KEY idx_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $conn->query("CREATE TABLE IF NOT EXISTS purch_approval_setting_tb (
        k          VARCHAR(40) PRIMARY KEY,
        v          TEXT        NOT NULL,
        updated_by INT         NULL,
        updated_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    // Department head (Checked by) bawat department; dept_key = maliit na titik, walang sobrang space
    $conn->query("CREATE TABLE IF NOT EXISTS purch_dept_head_tb (
        dept_key   VARCHAR(150) NOT NULL,
        department VARCHAR(150) NOT NULL,
        user_id    INT          NOT NULL,
        added_by   INT          NULL,
        added_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (dept_key, user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    // Purchasing LMR na galing sa IT LMR (Purchase button): iisang form ang pinipirmahan
    // (SHOW muna: walang DDL kapag nandiyan na, dahil ang ALTER ay kusang nagko-commit ng transaction)
    if ($conn->query("SHOW TABLES LIKE 'purch_lmr_tb'")->num_rows && !$conn->query("SHOW COLUMNS FROM purch_lmr_tb LIKE 'it_lmr_no'")->num_rows) {
        $conn->query("ALTER TABLE purch_lmr_tb ADD COLUMN IF NOT EXISTS it_lmr_no VARCHAR(50) NULL DEFAULT NULL");
    }
    // LMR No. na tinype sa Create habang naka-ON ang approval: ibinibigay lang pagka-approve (purch_assign_numbers)
    if ($conn->query("SHOW TABLES LIKE 'purch_lmr_tb'")->num_rows && !$conn->query("SHOW COLUMNS FROM purch_lmr_tb LIKE 'wanted_no'")->num_rows) {
        $conn->query("ALTER TABLE purch_lmr_tb ADD COLUMN IF NOT EXISTS wanted_no VARCHAR(50) NULL DEFAULT NULL");
    }
    // Ask for signature: hiling na pumirma ang isang tiyak na user sa isang hakbang (status: pending | signed | cancelled)
    $conn->query("CREATE TABLE IF NOT EXISTS purch_sig_request_tb (
        id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        lmr_id         INT UNSIGNED NOT NULL,
        stage          VARCHAR(12)  NOT NULL,
        requested_user INT          NOT NULL,
        requested_by   INT          NOT NULL,
        note           VARCHAR(300) NOT NULL DEFAULT '',
        status         VARCHAR(10)  NOT NULL DEFAULT 'pending',
        created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        done_at        DATETIME     NULL,
        KEY idx_user (requested_user, status),
        KEY idx_lmr (lmr_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    sig_name_cols($conn, 'purch_approval_tb');        // show_name + print_name (Signature over printed name)
}

/*
 * LIVE NA LMR FORM sa Attachments ng LAHAT ng bagong Purchasing LMR (simula 2026-12-06).
 * Itinatala minsan ang unang lmr_id na kasama (live_form_from = pinakamataas noon + 1),
 * kaya ang mga LMR bago nito ay walang dagdag na card (maliban sa galing sa IT LMR).
 */
function pa_live_form_from(mysqli $conn): int
{
    static $v = null;
    if ($v !== null) return $v;
    pa_schema($conn);
    $r = $conn->query("SELECT v FROM purch_approval_setting_tb WHERE k = 'live_form_from'");
    if ($r && ($row = $r->fetch_row())) return $v = (int) $row[0];
    $next = (int) $conn->query('SELECT COALESCE(MAX(lmr_id), 0) + 1 FROM purch_lmr_tb')->fetch_row()[0];
    $conn->query("INSERT IGNORE INTO purch_approval_setting_tb (k, v) VALUES ('live_form_from', '" . $next . "')");
    $r = $conn->query("SELECT v FROM purch_approval_setting_tb WHERE k = 'live_form_from'");
    return $v = ($r && ($row = $r->fetch_row())) ? (int) $row[0] : $next;
}

/* Mga hakbang na puwedeng hilingin (Ask for signature): lahat maliban sa Approved by */
function pa_askable_stages(): array
{
    return ['prepared', 'checked', 'recommend', 'noted', 'canvass', 'canvass_ok'];
}

/* Mga nakabinbing hiling: [lmr_id => [stage => [user_id...]]] (maliit na table) */
function pa_asked_all(mysqli $conn, bool $fresh = false): array
{
    static $cache = null;
    if ($cache !== null && !$fresh) return $cache;
    pa_schema($conn);
    $cache = [];
    $res = $conn->query("SELECT lmr_id, stage, requested_user FROM purch_sig_request_tb WHERE status = 'pending'");
    while ($res && $r = $res->fetch_row()) $cache[(int) $r[0]][$r[1]][] = (int) $r[2];
    return $cache;
}

/*
 * ---------- HINIHINTAY PA ANG APPROVAL (iisang patakaran sa lahat) ----------
 * Naka-ON ang approval, walang pirma ng Approver, at (may Pending na item O REQ-… pa ang numero),
 * at may item na hindi pa tapos (Rejected / Cancelled / Closed). Puwede nang umusad ang status
 * (Checking requirements ... Final PO Approved) pero nasa Pending tab pa rin at walang LMR No.
 * Ang lumang LMR (may opisyal nang numero, lampas na sa Pending) ay hindi kasama.
 * pa_awaiting_sql(): SQL (r = purch_request_tb, h = purch_lmr_tb) para sa ISANG item;
 *                    gamitin sa EXISTS ng buong LMR kung kailangan.
 */
function pa_awaiting_sql(mysqli $conn, string $r = 'r', string $h = 'h'): string
{
    if (!pa_active($conn)) return '0';
    pa_schema($conn);
    $ref = purch_lmr_has_ref($conn) ? "($h.ref_no IS NOT NULL AND $h.lmr_no = $h.ref_no)" : '0';
    return "(NOT EXISTS (SELECT 1 FROM purch_approval_tb pa_x WHERE pa_x.lmr_id = $r.lmr_id AND pa_x.stage = 'approve')"
         . " AND (LOWER(TRIM($r.status)) = 'pending' OR $ref)"
         . " AND LOWER(TRIM($r.status)) NOT IN ('rejected', 'cancelled', 'closed'))";
}

/* Hinihintay pa ba ang approval ng LMR na ito */
function pa_awaiting(mysqli $conn, int $lmrId): bool
{
    if ($lmrId <= 0 || !pa_active($conn) || !purch_lmr_schema($conn)) return false;
    $res = $conn->query('SELECT 1 FROM purch_request_tb r JOIN purch_lmr_tb h ON h.lmr_id = r.lmr_id WHERE r.lmr_id = ' . $lmrId . ' AND ' . pa_awaiting_sql($conn) . ' LIMIT 1');
    return $res && $res->num_rows > 0;
}

/*
 * ---------- GALING SA IT LMR? ----------
 * OUTPUT: IT LMR No. (hal. IT-101143) o '' kapag hindi.
 * purch_lmr_tb.it_lmr_no; ang mas luma (bago ang column): "From IT LMR X" sa remarks
 * ng item (inilalagay ng Purchase button), tapos isine-save sa column.
 */
function pa_it_source(mysqli $conn, int $lmrId): string
{
    static $cache = [];
    if ($lmrId <= 0) return '';
    if (isset($cache[$lmrId])) return $cache[$lmrId];
    pa_schema($conn);
    $st = $conn->prepare('SELECT it_lmr_no FROM purch_lmr_tb WHERE lmr_id = ?');
    $st->bind_param('i', $lmrId);
    $st->execute();
    $no = trim((string) ($st->get_result()->fetch_row()[0] ?? ''));
    if ($no === '') {
        $st = $conn->prepare("SELECT remarks FROM purch_request_tb WHERE lmr_id = ? AND remarks LIKE '%From IT LMR %' ORDER BY request_id LIMIT 1");
        $st->bind_param('i', $lmrId);
        $st->execute();
        $rem = (string) ($st->get_result()->fetch_row()[0] ?? '');
        if (preg_match('/From IT LMR (\S+)/', $rem, $m) && pa_it_set($conn, $lmrId, $m[1])) $no = $m[1];
    }
    return $cache[$lmrId] = $no;
}

/* May purch_lmr_tb.it_lmr_no na ba (para sa SELECT) */
function pa_it_col(mysqli $conn): bool
{
    static $has = null;
    if ($has === null) {
        pa_schema($conn);
        $r = $conn->query("SHOW COLUMNS FROM purch_lmr_tb LIKE 'it_lmr_no'");
        $has = $r && $r->num_rows > 0;
    }
    return $has;
}

/* Ikabit ang IT LMR No. sa Purchasing LMR (kapag may ganitong IT LMR). OUTPUT: true kapag naikabit */
function pa_it_set(mysqli $conn, int $lmrId, string $itNo): bool
{
    $itNo = trim($itNo);
    if ($lmrId <= 0 || $itNo === '' || mb_strlen($itNo) > 50) return false;
    pa_schema($conn);
    $st = $conn->prepare('SELECT 1 FROM request_tb WHERE lmr_no = ? LIMIT 1');
    $st->bind_param('s', $itNo);
    $st->execute();
    if (!$st->get_result()->num_rows) return false;
    $st = $conn->prepare('UPDATE purch_lmr_tb SET it_lmr_no = ? WHERE lmr_id = ?');
    $st->bind_param('si', $itNo, $lmrId);
    return $st->execute();
}

/* ---------- MGA APPROVER ---------- */

/* OUTPUT: ['approve' => [user_id...], 'canvass' => [...], 'canvass_ok' => [...]] (aktibong user lang) */
function pa_approvers(mysqli $conn, bool $fresh = false): array
{
    static $cache = null;
    if ($cache !== null && !$fresh) return $cache;
    pa_schema($conn);
    $out = array_fill_keys(array_keys(pa_stages()), []);
    $res = $conn->query('SELECT a.stage, a.user_id FROM purch_approver_tb a JOIN user_tb u ON u.user_id = a.user_id AND u.is_active = 1 ORDER BY u.fullname');
    while ($res && $r = $res->fetch_assoc()) {
        if (isset($out[$r['stage']])) $out[$r['stage']][] = (int) $r['user_id'];
    }
    return $cache = $out;
}

/* May Approver na: naka-ON ang approval (wala = gaya ng dati) */
function pa_active(mysqli $conn): bool
{
    return (bool) pa_approvers($conn)['approve'];
}

function pa_can(mysqli $conn, int $uid, string $stage): bool
{
    return $uid > 0 && in_array($uid, pa_approvers($conn)[$stage] ?? [], true);
}

function pa_set_approver(mysqli $conn, string $stage, int $uid, bool $on, int $by): bool
{
    pa_schema($conn);
    if (!isset(pa_stages()[$stage]) || $uid <= 0) return false;
    if ($on) {
        $st = $conn->prepare('INSERT IGNORE INTO purch_approver_tb (stage, user_id, added_by) VALUES (?, ?, ?)');
        $st->bind_param('sii', $stage, $uid, $by);
    } else {
        $st = $conn->prepare('DELETE FROM purch_approver_tb WHERE stage = ? AND user_id = ?');
        $st->bind_param('si', $stage, $uid);
    }
    $ok = $st->execute();
    pa_approvers($conn, true);
    return $ok;
}

/*
 * ---------- SINO ANG MAKAKAKITA (purch_viewer / purch_fetch_rows) ----------
 *   admin (user_type)        -> walang dagdag na limit (gaya ng dati)
 *   Purchasing staff         -> mga LMR na naka-assign sa kanya (purchaser) + sariling LMR
 *   Pending (kapag may Approver) -> Approver + gumawa/requestor lang
 *   Approver                 -> lahat ng Pending (kahit ibang department)
 *   Canvassed by / ...approved by -> mga LMR na hinihintay ang pirma nila + mga napirmahan na
 * OUTPUT: ['on' => bool, 'staff' => bool, 'hide_pending' => bool, 'approve' => bool, 'sign' => [stage...]]
 */
function pa_view(mysqli $conn, int $uid, bool $isAdmin, bool $isStaff): array
{
    $active = pa_active($conn);
    $lists  = pa_approvers($conn);
    $sign   = [];
    foreach (['recommend', 'noted', 'canvass', 'canvass_ok'] as $k) if ($active && in_array($uid, $lists[$k], true)) $sign[] = $k;
    $approve = $active && in_array($uid, $lists['approve'], true);
    $headsMap = $active ? pa_heads($conn) : [];
    $heads = array_keys(array_filter($headsMap, static fn($ids) => in_array($uid, $ids, true)));   // mga department na siya ang head
    $inactive = [];
    if ($active) {
        $res = $conn->query('SELECT user_id FROM user_tb WHERE is_active = 0');
        while ($res && $r = $res->fetch_row()) $inactive[(int) $r[0]] = true;
    }
    return ['on' => !$isAdmin && $uid > 0,                                 // on = may limit (admin: wala)
            'staff' => $isStaff, 'hide_pending' => $active, 'approve' => $approve, 'sign' => $sign,
            'active' => $active, 'uid' => $uid,
            'heads' => $heads, 'heads_map' => $headsMap, 'inactive' => $inactive,
            'lists' => $lists,
            'asked' => pa_asked_all($conn),                              // Ask for signature (nakabinbin)
            'asked_me' => (bool) array_filter(pa_asked_all($conn), static fn($st) => (bool) array_filter($st, static fn($u) => in_array($uid, $u, true))),
            'have'  => pa_all_signed($conn)];                                // button / "Waiting" / ✓ pumirma sa row
}

/* pa_ctx() mula sa row ng purch_fetch_rows (walang dagdag na query) */
function pa_ctx_row(array $items, array $pa): array
{
    $r = $items[0] ?? [];
    $it = trim((string) ($r['it_lmr_no'] ?? '')) !== '';
    if (!$it) foreach ($items as $x) if (strpos((string) ($x['remarks'] ?? ''), 'From IT LMR ') !== false) { $it = true; break; }
    $creator = (int) ($r['lmr_created_by'] ?? 0);
    if ($creator && isset($pa['inactive'][$creator])) $creator = 0;
    $dept = trim((string) ($r['lmr_department'] ?? '')) ?: trim((string) ($r['department'] ?? ''));
    return ['it' => $it, 'creator' => $creator, 'dept' => $dept, 'heads' => $pa['heads_map'][pa_dept_key($dept)] ?? [],
            'asked' => $pa['asked'][(int) ($r['lmr_id'] ?? 0)] ?? []];
}

/*
 * Dagdag na SQL para sa purch_fetch_rows (r = purch_request_tb, h = purch_lmr_tb)
 * DATA  : $scope = SQL ng dating saklaw ('1' = lahat, '0' = wala)
 * OUTPUT: [sql, types, params]  -> (saklaw AT staff AT pending) O approver O pumipirma
 */
function pa_view_sql(mysqli $conn, array $pa, int $uid, string $scope): array
{
    $mine  = '(r.created_by = ? OR r.user_id = ? OR h.created_by = ?)';
    $types = '';
    $p     = [];
    $and   = [$scope];
    if ($pa['staff']) {                                                    // Purchasing staff: naka-assign lang
        $and[] = '(r.purchaser_id = ? OR ' . $mine . ')';
        $types .= 'iiii';
        array_push($p, $uid, $uid, $uid, $uid);
    }
    $wait = pa_awaiting_sql($conn);                                        // hinihintay pa ang approval (kahit umusad na ang status)
    if ($pa['hide_pending']) {                                             // Pending: Approver lang (at may-ari, at ang naka-assign na purchaser)
        $and[] = "(NOT $wait OR " . $mine . ' OR r.purchaser_id = ?)';
        $types .= 'iiii';
        array_push($p, $uid, $uid, $uid, $uid);
    }
    $or = ['(' . implode(' AND ', $and) . ')'];
    if ($pa['approve'] || array_intersect(['recommend', 'noted'], $pa['sign'])) $or[] = $wait;   // Approver / Recommended / Noted: lahat ng hinihintay
    if (!empty($pa['heads'])) {                                            // department head: Pending ng department niya
        $or[] = "($wait AND LOWER(TRIM(COALESCE(NULLIF(TRIM(h.department), ''), r.department))) IN ("
              . implode(',', array_fill(0, count($pa['heads']), '?')) . '))';
        $types .= str_repeat('s', count($pa['heads']));
        array_push($p, ...$pa['heads']);
    }
    if ($pa['approve'] || $pa['sign'] || !empty($pa['heads'])) {                                   // napirmahan na niya (kahit hindi na Pending)
        pa_schema($conn);
        $or[] = 'r.lmr_id IN (SELECT lmr_id FROM purch_approval_tb WHERE user_id = ?)';
        $types .= 'i';
        $p[] = $uid;
    }
    if (!empty($pa['asked_me'])) {                                         // may humiling na pumirma siya
        $or[] = "r.lmr_id IN (SELECT lmr_id FROM purch_sig_request_tb WHERE requested_user = ? AND status = 'pending')";
        $types .= 'i';
        $p[] = $uid;
    }
    if ($pa['sign']) {
        $lists = pa_approvers($conn);
        $sts = "'" . implode("','", pa_canvass_statuses()) . "'";
        foreach (array_intersect($pa['sign'], ['canvass', 'canvass_ok']) as $k) {   // hinihintay ang pirma niya (canvass)
            // Approved na, O hinihintay pa ang approval (tuloy ang canvass kahit walang LMR No. pa)
            $need = "(EXISTS (SELECT 1 FROM purch_approval_tb x WHERE x.lmr_id = r.lmr_id AND x.stage = 'approve') OR " . pa_awaiting_sql($conn) . ')'
                  . ($k === 'canvass_ok' && $lists['canvass'] ? " AND EXISTS (SELECT 1 FROM purch_approval_tb x WHERE x.lmr_id = r.lmr_id AND x.stage = 'canvass')" : '');
            $or[] = "(LOWER(TRIM(r.status)) IN ($sts) AND $need AND NOT EXISTS (SELECT 1 FROM purch_approval_tb x WHERE x.lmr_id = r.lmr_id AND x.stage = '$k'))";
        }
    }
    return ['(' . implode(' OR ', $or) . ')', $types, $p];
}

/* ---------- MGA PIRMA ---------- */

/* OUTPUT: [lmr_id => [stage => [user_id, name, at, file]]] */
function pa_for_lmrs(mysqli $conn, array $lmrIds): array
{
    pa_schema($conn);
    $lmrIds = array_values(array_unique(array_filter(array_map('intval', $lmrIds))));
    if (!$lmrIds) return [];
    $out = [];
    $res = $conn->query('SELECT lmr_id, stage, user_id, signer_name, sig_file, signed_at' . (sig_name_cols($conn, 'purch_approval_tb') ? ', show_name, print_name' : '')
                        . ' FROM purch_approval_tb WHERE lmr_id IN (' . implode(',', $lmrIds) . ')');
    while ($res && $r = $res->fetch_assoc()) {
        $out[(int) $r['lmr_id']][$r['stage']] = ['user_id' => (int) $r['user_id'], 'name' => (string) $r['signer_name'], 'print' => sig_shown_name($r),
                                                 'at' => (string) $r['signed_at'], 'file' => (string) $r['sig_file']];
    }
    return $out;
}

function pa_sig_dir(): string { return defined('PA_SIG_DIR') ? PA_SIG_DIR : dirname(__DIR__, 2) . '/uploads/signatures/purch/'; }   // PA_SIG_DIR: para sa CLI test lang

/* Lahat ng pirma (maliit na table): [lmr_id => [stage => ['name' => pumirma (account), 'at' => petsa]]] */
function pa_all_signed(mysqli $conn): array
{
    pa_schema($conn);
    $out = [];
    $res = $conn->query('SELECT lmr_id, stage, signer_name, signed_at FROM purch_approval_tb');
    while ($res && $r = $res->fetch_row()) $out[(int) $r[0]][$r[1]] = ['name' => (string) $r[2], 'at' => (string) $r[3]];
    return $out;
}

/* Mga item ng LMR (purch_request_tb) */
function pa_items(mysqli $conn, int $lmrId): array
{
    $st = $conn->prepare('SELECT request_id, lmr_no, user_id, item, status, order_status, purchaser_id FROM purch_request_tb WHERE lmr_id = ? ORDER BY request_id');
    $st->bind_param('i', $lmrId);
    $st->execute();
    return $st->get_result()->fetch_all(MYSQLI_ASSOC);
}

/*
 * Mga hakbang na puwedeng pirmahan NGAYON ng LMR (bago ma-approve: ilan sabay, kahit anong ayos;
 * pagkatapos: canvass, isa-isa). OUTPUT: ['prepared', 'noted', 'approve', ...] o []
 */
function pa_open_stages(mysqli $conn, array $items, array $have, int $lmrId = 0): array
{
    $lmrId = $lmrId ?: (int) ($items[0]['lmr_id'] ?? 0);
    $ctx = pa_ctx($conn, $lmrId) + ['awaiting' => pa_awaiting($conn, $lmrId)];
    return pa_open_of(array_map(static fn($r) => strtolower(trim((string) $r['status'])), $items), $have, pa_approvers($conn), $ctx);
}

/* Unang hakbang na mapipirmahan ni $uid ('' = wala) */
function pa_my_stage(array $open, int $uid, array $ctx, array $lists): string
{
    foreach ($open as $k) if (pa_may($k, $uid, $ctx, $lists)) return $k;
    return '';
}

/* ---------- DEPARTMENT HEAD (Checked by) ---------- */

function pa_dept_key(?string $d): string
{
    return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $d)));
}

/* OUTPUT: [dept_key => [user_id...]] (aktibong user lang) */
function pa_heads(mysqli $conn, bool $fresh = false): array
{
    static $cache = null;
    if ($cache !== null && !$fresh) return $cache;
    pa_schema($conn);
    $out = [];
    $res = $conn->query('SELECT h.dept_key, h.user_id FROM purch_dept_head_tb h JOIN user_tb u ON u.user_id = h.user_id AND u.is_active = 1 ORDER BY u.fullname');
    while ($res && $r = $res->fetch_row()) $out[$r[0]][] = (int) $r[1];
    return $cache = $out;
}

function pa_head_set(mysqli $conn, string $dept, int $uid, bool $on, int $by): bool
{
    pa_schema($conn);
    $key = pa_dept_key($dept);
    $name = trim((string) preg_replace('/\s+/u', ' ', $dept));
    if ($key === '' || $uid <= 0 || mb_strlen($key) > 150) return false;
    if ($on) {
        $st = $conn->prepare('INSERT IGNORE INTO purch_dept_head_tb (dept_key, department, user_id, added_by) VALUES (?, ?, ?, ?)');
        $st->bind_param('ssii', $key, $name, $uid, $by);
    } else {
        $st = $conn->prepare('DELETE FROM purch_dept_head_tb WHERE dept_key = ? AND user_id = ?');
        $st->bind_param('si', $key, $uid);
    }
    $ok = $st->execute();
    pa_heads($conn, true);
    return $ok;
}

/* Lahat ng department (user_tb + mga LMR): [dept_key => pangalan] */
function pa_departments(mysqli $conn): array
{
    $out = [];
    foreach (["SELECT department FROM user_tb WHERE is_active = 1", "SELECT department FROM purch_lmr_tb", "SELECT department FROM purch_dept_head_tb"] as $q) {
        $res = $conn->query($q);
        while ($res && $r = $res->fetch_row()) {
            $k = pa_dept_key($r[0]);
            if ($k !== '' && !isset($out[$k])) $out[$k] = trim((string) preg_replace('/\s+/u', ' ', (string) $r[0]));
        }
    }
    asort($out, SORT_NATURAL | SORT_FLAG_CASE);
    return $out;
}

/*
 * Konteksto ng isang LMR para sa mga hakbang:
 * OUTPUT: ['it' => galing sa IT LMR?, 'creator' => user_id ng gumawa (0 = wala / inactive), 'dept' => pangalan, 'heads' => [user_id...]]
 */
function pa_ctx(mysqli $conn, int $lmrId): array
{
    static $cache = [];
    if ($lmrId <= 0) return ['it' => false, 'creator' => 0, 'dept' => '', 'heads' => []];
    if (isset($cache[$lmrId])) return $cache[$lmrId];
    pa_schema($conn);
    $st = $conn->prepare('SELECT h.created_by, COALESCE(NULLIF(TRIM(h.department), \'\'), r.department) AS dept, u.is_active
                            FROM purch_lmr_tb h
                            LEFT JOIN purch_request_tb r ON r.lmr_id = h.lmr_id
                            LEFT JOIN user_tb u ON u.user_id = h.created_by
                           WHERE h.lmr_id = ? ORDER BY r.request_id LIMIT 1');
    $st->bind_param('i', $lmrId);
    $st->execute();
    $r = $st->get_result()->fetch_assoc() ?: [];
    $dept = trim((string) ($r['dept'] ?? ''));
    return $cache[$lmrId] = [
        'it'      => pa_it_source($conn, $lmrId) !== '',
        'creator' => !empty($r['is_active']) ? (int) $r['created_by'] : 0,
        'dept'    => $dept,
        'heads'   => pa_heads($conn)[pa_dept_key($dept)] ?? [],
        'asked'   => pa_asked_all($conn)[$lmrId] ?? [],
    ];
}

/* Puwede bang pumirma si $uid sa hakbang na ito ng LMR? */
function pa_may(string $stage, int $uid, array $ctx, array $lists): bool
{
    if ($uid <= 0) return false;
    if ($stage !== 'approve' && in_array($uid, $ctx['asked'][$stage] ?? [], true)) return true;   // hiniling na pumirma (Ask for signature)
    if ($stage === 'prepared') return $uid === (int) ($ctx['creator'] ?? 0);
    if ($stage === 'checked')  return in_array($uid, $ctx['heads'] ?? [], true);
    return in_array($uid, $lists[$stage] ?? [], true);
}

/*
 * Kapareho, walang database: $sts = mga status ng item, $lists = pa_approvers(),
 * $ctx = pa_ctx() + ['awaiting' => hinihintay pa ang approval (pa_awaiting / item 'appr_wait')]
 * Bago ma-approve: Prepared by (gumawa), Checked by (dept head), Recommended by, Noted by at
 * Approver: kahit anong ayos, walang hinihintay (Approver lang ang required).
 * Galing sa IT LMR: walang Prepared / Checked ng Purchasing (pirma na ng IT).
 * Pagka-approve: Canvassed by -> Canvassed approved by (Canvassing ... Draft PO Approved).
 */
function pa_open_of(array $sts, array $have, array $lists, array $ctx = []): array
{
    if (!$lists['approve']) return [];                                            // walang Approver = naka-OFF
    // Canvassed by -> Canvassed approved by: tuloy kahit hindi pa approved (walang LMR No. pa),
    // basta nasa Canvassing ... Draft PO Approved
    $canvass = static function (array $open) use ($sts, $have, $lists, $ctx): array {
        if (!array_intersect($sts, pa_canvass_statuses())) return $open;
        $ask = $ctx['asked'] ?? [];
        if (($lists['canvass'] || !empty($ask['canvass'])) && !isset($have['canvass'])) return array_merge($open, ['canvass']);
        if (($lists['canvass_ok'] || !empty($ask['canvass_ok'])) && !isset($have['canvass_ok'])) return array_merge($open, ['canvass_ok']);
        return $open;
    };
    if (!empty($ctx['awaiting']) && !isset($have['approve'])) {
        $open = [];
        $ask = $ctx['asked'] ?? [];
        if (empty($ctx['it'])) {
            if (!isset($have['prepared']) && (!empty($ctx['creator']) || !empty($ask['prepared']))) $open[] = 'prepared';
            if (!isset($have['checked']) && (!empty($ctx['heads']) || !empty($ask['checked']))) $open[] = 'checked';
        }
        foreach (['recommend', 'noted'] as $k) if (($lists[$k] || !empty($ask[$k])) && !isset($have[$k])) $open[] = $k;
        $open[] = 'approve';
        return $canvass($open);
    }
    // Pagka-approve: ang HINILING lang (Ask for signature) na Prepared / Checked / Recommended / Noted
    $ask  = $ctx['asked'] ?? [];
    $open = [];
    foreach (['prepared', 'checked', 'recommend', 'noted'] as $k) {
        if (!empty($ask[$k]) && !isset($have[$k]) && !(in_array($k, ['prepared', 'checked'], true) && !empty($ctx['it']))) $open[] = $k;
    }
    if (!isset($have['approve'])) return $open;                                    // luma (bago ang approval system): walang canvass na pirma
    return $canvass($open);
}

/* Kopya ng signature ng user (hindi apektado kapag binura ang orihinal) */
function pa_copy_sig(mysqli $conn, int $uid, int $sigId, string $stage): ?string
{
    $src = sig_image_path($conn, $uid, $sigId);
    if (!$src) return null;
    $dir = pa_sig_dir();
    if (!is_dir($dir) && @mkdir($dir, 0775, true)) @chmod($dir, 02775);
    $name = 'purch_' . $stage . '_' . bin2hex(random_bytes(8)) . '.png';
    if (!@copy($src, $dir . $name)) return null;
    @chmod($dir . $name, 0644);
    return $name;
}

/*
 * Pirmahan ang isang hakbang ng LMR.
 *   approve    -> lahat ng Pending na item: LMR Approved (+ opisyal na LMR No.), history, email
 *   canvass(…) -> pirma lang (walang palit ng status), may tala sa history
 * OUTPUT: ['ok' => true, 'ids' => [...], 'lmr_no' => bago, 'emails' => [...]] o ['ok' => false, 'error' => '...']
 */
function pa_sign(mysqli $conn, int $lmrId, string $stage, int $uid, int $sigId, array $opt = []): array
{
    pa_schema($conn);
    $stages = pa_stages();
    if (!isset($stages[$stage])) return ['ok' => false, 'error' => 'Unknown approval step.'];
    $ctx = pa_ctx($conn, $lmrId);
    if (!pa_may($stage, $uid, $ctx, pa_approvers($conn))) {
        return ['ok' => false, 'error' => $stage === 'prepared' ? 'Only the person who created this LMR signs Prepared by.'
            : ($stage === 'checked' ? 'Only the department head of ' . ($ctx['dept'] ?: 'this department') . ' signs Checked by.'
            : 'You are not in the ' . $stages[$stage]['list'] . ' list. Ask an admin to add you in Purchasing LMR settings.')];
    }
    $items = pa_items($conn, $lmrId);
    if (!$items) return ['ok' => false, 'error' => 'This LMR no longer exists.'];
    $have = pa_for_lmrs($conn, [$lmrId])[$lmrId] ?? [];
    if (isset($have[$stage])) return ['ok' => false, 'error' => 'Already signed by ' . $have[$stage]['name'] . '.', 'refresh' => true];
    $open = pa_open_stages($conn, $items, $have, $lmrId);
    if (!in_array($stage, $open, true)) {
        return ['ok' => false, 'refresh' => true, 'error' => in_array($stage, pa_pre_stages(), true) ? 'This LMR is already approved, so it does not need this signature.'
            : (!$open ? 'This LMR cannot be signed now. Canvass signatures are for LMRs from Canvassing to Draft PO Approved.' : 'The ' . $stages[$open[0]]['label'] . ' must sign first.')];
    }
    $name = pa_copy_sig($conn, $uid, $sigId, $stage);
    if (!$name) return ['ok' => false, 'error' => 'Choose one of your signatures. You can add one in My Signatures.'];
    $u = $conn->query('SELECT fullname FROM user_tb WHERE user_id = ' . (int) $uid)->fetch_assoc();
    $signer = trim((string) ($u['fullname'] ?? ''));
    [$showName, $printName] = sig_print_name($opt['show_name'] ?? 1, $opt['print_name'] ?? '', $signer);   // Signature over printed name
    $paCols = sig_name_cols($conn, 'purch_approval_tb');            // bago ang transaction (DDL)

    require_once __DIR__ . '/lmr_number.php';
    $done = []; $newNo = []; $moved = [];                                 // moved: Pending -> LMR Approved (para sa email)
    $mode = (new mysqli_driver())->report_mode;
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $locked = false;
    try {
        if ($stage === 'approve') {
            if (!purch_number_lock($conn)) throw new RangeException('The system is busy assigning another LMR number. Please try again.');
            $locked = true;
        }
        $conn->begin_transaction();
        // Lock ng LMR: magkasunod (hindi sabay) ang pirma at ang Edit LMR (edit_lmr.php)
        $conn->query('SELECT lmr_id FROM purch_lmr_tb WHERE lmr_id = ' . (int) $lmrId . ' FOR UPDATE');
        if ($paCols) {
            $ins = $conn->prepare('INSERT INTO purch_approval_tb (lmr_id, stage, user_id, signer_name, sig_file, show_name, print_name) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $ins->bind_param('isissis', $lmrId, $stage, $uid, $signer, $name, $showName, $printName);
        } else {
            $ins = $conn->prepare('INSERT INTO purch_approval_tb (lmr_id, stage, user_id, signer_name, sig_file) VALUES (?, ?, ?, ?, ?)');
            $ins->bind_param('isiss', $lmrId, $stage, $uid, $signer, $name);
        }
        $ins->execute();
        $hi = $conn->prepare('INSERT INTO purch_request_history_tb (request_id, changed_by, comment, changes_json) VALUES (?, ?, ?, ?)');
        $rows = $conn->query('SELECT request_id, user_id, item, status, purchaser_id FROM purch_request_tb WHERE lmr_id = ' . $lmrId . ' ORDER BY request_id FOR UPDATE')->fetch_all(MYSQLI_ASSOC);
        foreach ($rows as $r) {
            $id = (int) $r['request_id'];
            $old = strtolower(trim((string) $r['status']));
            if ($stage === 'approve') {
                if (in_array($old, ['rejected', 'cancelled', 'closed'], true)) continue;
                $ch = [];
                if ($old === 'pending') {                                       // Pending -> LMR Approved
                    $new = 'lmr approved';
                    $up = $conn->prepare('UPDATE purch_request_tb SET status = ? WHERE request_id = ?');
                    $up->bind_param('si', $new, $id);
                    $up->execute();
                    $ch = ['status' => ['old' => $r['status'], 'new' => $new]];
                    $moved[$id] = $r;
                }                                                               // umusad na (hal. Canvassing): pirma lang, walang palit ng status
                $note = 'Approved and signed by ' . $signer;
            } else {
                if (in_array($old, ['rejected', 'cancelled', 'closed'], true)) continue;
                $ch = [];
                $note = 'Signed as ' . $stages[$stage]['label'] . ' by ' . $signer;
            }
            $json = json_encode($ch, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $hi->bind_param('iiss', $id, $uid, $note, $json);
            $hi->execute();
            $done[$id] = $r;
        }
        if (!$done) throw new RangeException('There is nothing to sign on this LMR.');
        if ($stage === 'approve') $newNo = purch_assign_numbers($conn, array_keys($done), $uid);     // REQ-… -> opisyal na LMR No.
        $rq = $conn->prepare("UPDATE purch_sig_request_tb SET status = IF(requested_user = ?, 'signed', 'cancelled'), done_at = NOW() WHERE lmr_id = ? AND stage = ? AND status = 'pending'");
        $rq->bind_param('iis', $uid, $lmrId, $stage);                    // tapos na ang hiling (Ask for signature)
        $rq->execute();
        $conn->commit();
    } catch (RangeException $e) {
        $conn->rollback();
        @unlink(pa_sig_dir() . $name);
        if ($locked) purch_number_unlock($conn);
        mysqli_report($mode);
        return ['ok' => false, 'error' => $e->getMessage()];
    } catch (Throwable $e) {
        $conn->rollback();
        @unlink(pa_sig_dir() . $name);
        if ($locked) purch_number_unlock($conn);
        mysqli_report($mode);
        if ($e instanceof mysqli_sql_exception && $e->getCode() === 1062) return ['ok' => false, 'error' => 'Someone already signed this step. The list was refreshed.', 'refresh' => true];
        if (function_exists('log_system')) log_system('error', 'purch_approval', 'Purchasing approval failed: ' . $e->getMessage(), ['lmr_id' => $lmrId, 'stage' => $stage], 'purchasing');
        return ['ok' => false, 'error' => 'Could not save. Nothing was changed. Please try again.'];
    }
    if ($locked) purch_number_unlock($conn);
    mysqli_report($mode);

    // Email (approve lang; kapareho ng update_lmr.php: isang email bawat requestor + purchaser)
    if ($stage === 'approve' && $moved) pa_mail($conn, $moved, 'lmr approved', 'Approved and signed by ' . $signer);
    // Bell sa mga Approver: may bagong pirma bago ang approval (opsyonal ang mga ito, kaya paalala lang)
    if (in_array($stage, ['prepared', 'checked', 'recommend', 'noted'], true)) {
        require_once __DIR__ . '/../helpers/notifications.php';
        $to = array_values(array_diff(pa_approvers($conn)['approve'], [$uid]));
        if ($to && function_exists('notif_push')) {
            $first = array_key_first($done);
            notif_push($conn, $to, 'purch_activity', (int) $first, $uid, purch_lmr_label($conn, (string) $items[0]['lmr_no']) . ' · ' . trim((string) $items[0]['item']),
                $signer . ' signed ' . $stages[$stage]['label'] . '. It is waiting for your approval.');
        }
    }
    $oldNo = (string) $items[0]['lmr_no'];
    return ['ok' => true, 'ids' => array_map(static fn($r) => (int) $r['request_id'], $items), 'lmr_no' => $newNo[trim($oldNo)] ?? purch_lmr_label($conn, $oldNo), 'ref' => trim($oldNo), 'signer' => $signer];   // lmr_no: ipinapakita (…-XXXXX kapag hindi pa approved)
}

/* I-reject ng Approver ang Pending na LMR (may dahilan; history + email) */
function pa_reject(mysqli $conn, int $lmrId, int $uid, string $reason): array
{
    pa_schema($conn);
    $reason = trim($reason);
    if ($reason === '') return ['ok' => false, 'error' => 'Write the reason for rejecting.'];
    if (mb_strlen($reason) > 1000) return ['ok' => false, 'error' => 'The reason is too long (max 1000 characters).'];
    $items0 = pa_items($conn, $lmrId);
    $open = $items0 ? pa_open_stages($conn, $items0, pa_for_lmrs($conn, [$lmrId])[$lmrId] ?? [], $lmrId) : [];
    if (!in_array('approve', $open, true)) return ['ok' => false, 'error' => 'This LMR is already approved, so it can no longer be rejected here.', 'refresh' => true];
    $ctxR = pa_ctx($conn, $lmrId);
    $nx = in_array('checked', $open, true) ? 'checked' : 'approve';
    $mayRej = pa_can($conn, $uid, 'approve') || pa_may('checked', $uid, $ctxR, pa_approvers($conn));
    if (!$mayRej) return ['ok' => false, 'error' => 'Only an Approver (or the department head, at Checked by) can reject this LMR.'];
    $items = pa_items($conn, $lmrId);
    if (!$items) return ['ok' => false, 'error' => 'This LMR no longer exists.'];
    $done = [];
    $conn->begin_transaction();
    try {
        $rows = $conn->query('SELECT request_id, user_id, item, status, purchaser_id FROM purch_request_tb WHERE lmr_id = ' . $lmrId . ' ORDER BY request_id FOR UPDATE')->fetch_all(MYSQLI_ASSOC);
        $up = $conn->prepare("UPDATE purch_request_tb SET status = 'rejected' WHERE request_id = ?");
        $hi = $conn->prepare('INSERT INTO purch_request_history_tb (request_id, changed_by, comment, changes_json) VALUES (?, ?, ?, ?)');
        $note = (!pa_can($conn, $uid, 'approve') ? 'Rejected by the department head: ' : 'Rejected by the Approver: ') . $reason;
        foreach ($rows as $r) {
            if (in_array(strtolower(trim((string) $r['status'])), ['rejected', 'cancelled', 'closed'], true)) continue;   // hindi pa approved: lahat ng hindi pa tapos
            $id = (int) $r['request_id'];
            $up->bind_param('i', $id);
            if (!$up->execute()) throw new RuntimeException($up->error);
            $json = json_encode(['status' => ['old' => $r['status'], 'new' => 'rejected']], JSON_UNESCAPED_UNICODE);
            $hi->bind_param('iiss', $id, $uid, $note, $json);
            if (!$hi->execute()) throw new RuntimeException($hi->error);
            $done[$id] = $r;
        }
        if (!$done) throw new RangeException('This LMR is no longer pending.');
        $conn->commit();
    } catch (RangeException $e) {
        $conn->rollback();
        return ['ok' => false, 'error' => $e->getMessage(), 'refresh' => true];
    } catch (Throwable $e) {
        $conn->rollback();
        return ['ok' => false, 'error' => 'Could not reject the LMR. Nothing was changed. Please try again.'];
    }
    pa_mail($conn, $done, 'rejected', 'Rejected by the Approver: ' . $reason);
    require_once __DIR__ . '/lmr_number.php';
    return ['ok' => true, 'ids' => array_map(static fn($r) => (int) $r['request_id'], $items), 'lmr_no' => purch_lmr_label($conn, (string) $items[0]['lmr_no']), 'ref' => trim((string) $items[0]['lmr_no'])];
}

/* Email ng palit ng status (sendPurchRequestStatusEmail): isa bawat requestor + purchaser */
function pa_mail(mysqli $conn, array $done, string $status, string $comment): int
{
    require_once __DIR__ . '/status_email.php';
    if (!function_exists('sendPurchRequestStatusEmail')) return 0;
    $groups = [];
    foreach ($done as $id => $r) {
        if ((int) $r['user_id'] <= 0) continue;
        $groups[(int) $r['user_id'] . '|' . (int) $r['purchaser_id']][$id] = $r;
    }
    $sent = 0;
    foreach ($groups as $key => $g) {
        [$req, $pur] = array_map('intval', explode('|', $key));
        $first = reset($g);
        $changes = ['status' => ['old' => $first['status'], 'new' => $status]];
        if (count($g) > 1) $changes = ['items_updated' => ['old' => '-', 'new' => count($g) . ' items: ' . implode(', ', array_map(static fn($r) => trim((string) $r['item']), $g))]] + $changes;
        try {
            if (sendPurchRequestStatusEmail($conn, array_key_first($g), $req, $status, $changes, $comment, $pur)) $sent++;
        } catch (Throwable $e) { /* hindi binabawi ang save */ }
    }
    return $sent;
}

/*
 * HARANG (assign_request / bulk_update_requests / update_lmr):
 * kapag naka-ON ang approval, ang Pending ay hindi puwedeng ilipat sa ibang
 * status (maliban sa Rejected / Cancelled) nang walang pirma ng Approver.
 * DATA  : request_id[], bagong status
 * OUTPUT: '' (ok) o mensahe ng error
 */
/* Mga status na pirma lang ang nagse-set (wala sa Update status dropdown kapag naka-ON) */
function pa_signed_statuses(): array
{
    return ['pending', 'lmr approved'];
}

function pa_gate(mysqli $conn, array $ids, ?string $newStatus, ?string $newOrder = null): string
{
    $new = strtolower(trim((string) $newStatus));
    $ord = strtolower(trim((string) $newOrder));
    if (in_array($new, pa_signed_statuses(), true) && pa_active($conn)) {
        $idList = array_values(array_filter(array_map('intval', $ids)));
        if ($idList && purch_lmr_schema($conn)) {
            $st = $conn->prepare('SELECT COUNT(*) FROM purch_request_tb WHERE request_id IN (' . implode(',', $idList) . ') AND LOWER(TRIM(status)) <> ?');
            $st->bind_param('s', $new);
            $st->execute();
            if ((int) $st->get_result()->fetch_row()[0] > 0) {
                return 'Pending and LMR Approved are set by signatures now. The LMR becomes LMR Approved when the Approver uses Approve.';
            }
        }
    }
    // Hindi pa approved: puwede nang umusad (Checking requirements ... Final PO Approved),
    // pero hindi puwedeng i-Close (status o order status) hangga't walang pirma ng Approver
    if ($new !== 'closed' && $ord !== 'closed') return '';
    if (!pa_active($conn)) return '';
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids || !purch_lmr_schema($conn)) return '';
    pa_schema($conn);
    $res = $conn->query('SELECT DISTINCT r.lmr_no FROM purch_request_tb r JOIN purch_lmr_tb h ON h.lmr_id = r.lmr_id
                         WHERE r.request_id IN (' . implode(',', $ids) . ') AND ' . pa_awaiting_sql($conn));
    $nos = $res ? array_column($res->fetch_all(MYSQLI_ASSOC), 'lmr_no') : [];
    require_once __DIR__ . '/lmr_number.php';
    $nos = array_map(static fn($n) => purch_lmr_label($conn, (string) $n), $nos);      // REQ-… -> CMPNY-DEPT-YYMM-XXXXX
    if (!$nos) return '';
    return (count($nos) === 1 ? $nos[0] . ' is not approved yet. It needs' : count($nos) . ' LMRs are not approved yet. They need') . ' the Approver\'s signature before it can be closed.';
}

/* ---------- LUGAR NG PIRMA SA FORM (drag & drop sa settings) ---------- */

/* % ng footer table (PREPARED BY ... DISTRIBUTION) ng print form */
function pa_map_default(): array
{
    return [
        'prepared'   => ['x' => 1.2,  'y' => 30, 'w' => 10],
        'checked'    => ['x' => 12.9, 'y' => 30, 'w' => 9.3],
        'recommend'  => ['x' => 23.4, 'y' => 30, 'w' => 9.3],
        'noted'      => ['x' => 33.9, 'y' => 30, 'w' => 9.3],
        'approve'    => ['x' => 44.6, 'y' => 30, 'w' => 11],
        'canvass'    => ['x' => 57.7, 'y' => 30, 'w' => 11],
        'canvass_ok' => ['x' => 70.9, 'y' => 30, 'w' => 11],
    ];
}

function pa_map(mysqli $conn): array
{
    pa_schema($conn);
    $map = pa_map_default();
    $res = $conn->query("SELECT v FROM purch_approval_setting_tb WHERE k = 'sig_map'");
    $saved = $res && ($r = $res->fetch_row()) ? json_decode((string) $r[0], true) : null;
    if (is_array($saved)) {
        foreach ($map as $k => $d) foreach (['x', 'y', 'w'] as $c) {
            if (isset($saved[$k][$c]) && is_numeric($saved[$k][$c])) $map[$k][$c] = (float) $saved[$k][$c];
        }
    }
    return $map;
}

function pa_map_save(mysqli $conn, array $in, int $by): array
{
    pa_schema($conn);
    $map = pa_map($conn);                                                  // wala sa form (hal. IT LMR form): dating lugar
    foreach ($map as $k => $d) {
        if (!isset($in[$k])) continue;
        foreach (['x' => [-20, 110], 'y' => [-400, 300], 'w' => [4, 40]] as $c => [$lo, $hi]) {
            if (!isset($in[$k][$c]) || !is_numeric($in[$k][$c])) return ['ok' => false, 'error' => 'Invalid position.'];
            $map[$k][$c] = round(max($lo, min($hi, (float) $in[$k][$c])), 2);
        }
    }
    $v = json_encode($map);
    $st = $conn->prepare("INSERT INTO purch_approval_setting_tb (k, v, updated_by) VALUES ('sig_map', ?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v), updated_by = VALUES(updated_by)");
    $st->bind_param('si', $v, $by);
    return $st->execute() ? ['ok' => true, 'map' => $map] : ['ok' => false, 'error' => 'Could not save.'];
}

/*
 * ---------- PRINT-OUT: signature over printed name ----------
 * GAMIT : echo pa_print_css();                       sa <head> (isang beses)
 *         $o = pa_print_overlay($conn, $lmrId, $mapMode, $n);   bawat form ($n = bilang, para iisa ang id)
 *         echo $o['open'];  bago ang footer table ; echo $o['close'] pagkatapos
 *         $o['date']('approve') -> petsa ng pirma (blangko kapag wala)
 *         echo pa_print_js($mapMode, $assets);       bago ang </body> (naghihintay sa image bago mag-print)
 */
function pa_print_overlay(mysqli $conn, int $lmrId, bool $mapMode = false, int $n = 0, array $skip = []): array
{
    $h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $map = pa_map($conn);
    $have = $lmrId ? (pa_for_lmrs($conn, [$lmrId])[$lmrId] ?? []) : [];
    $blocks = '';
    foreach (pa_stages() as $k => $s) {
        if (in_array($k, $skip, true)) continue;                           // hal. IT LMR form: may Prepared / Checked na ng IT
        $a = $have[$k] ?? null;
        $img = '';
        if ($a) {
            $f = pa_sig_dir() . basename($a['file']);
            if (is_file($f)) $img = 'data:image/png;base64,' . base64_encode((string) file_get_contents($f));
        }
        if (!$a && !$mapMode) continue;
        $m = $map[$k];
        $blocks .= '<div class="la-sig' . ($mapMode ? ' la-drag' : '') . '" data-stage="' . $k . '" style="left:' . $m['x'] . '%;top:' . $m['y'] . '%;width:' . $m['w'] . '%">'
                 . ($img !== '' ? '<img src="' . $img . '" alt="">' : '<span class="la-sig-ph">' . ($mapMode ? 'Signature' : '') . '</span>')
                 . '<span class="la-sig-name">' . $h($a ? ($a['print'] ?? $a['name']) : '') . '</span>'   // '' = pirma lang
                 . ($mapMode ? '<span class="la-sig-tag">' . $h($s['label']) . '</span><span class="la-sig-rz" title="Drag to resize"></span>' : '')
                 . '</div>';
    }
    return [
        'signed' => $have,
        'blocks' => $blocks,
        'open'   => '<div class="la-wrap"' . ($n === 0 ? ' id="laWrap"' : '') . '>',
        'close'  => $blocks . '</div>',
        'date'   => static fn(string $k) => isset($have[$k]) ? date('F j, Y', strtotime($have[$k]['at'])) : '',
    ];
}

/*
 * Pirma ng Purchasing para sa PDF ng IT LMR form (lmr_form_pdf $extra).
 * Kapareho ng lmr_it_form_html(): walang Prepared / Checked (pirma na ng IT ang nandoon).
 * OUTPUT: ['sigs' => [...], 'dates' => [2 => recommend, 3 => noted, 4 => approve, 5 => canvass, 6 => canvass_ok]]
 */
function pa_pdf_extra(mysqli $conn, int $lmrId): array
{
    $map = pa_map($conn);
    $have = $lmrId ? (pa_for_lmrs($conn, [$lmrId])[$lmrId] ?? []) : [];
    $out = ['sigs' => [], 'dates' => []];
    foreach (pa_stages() as $k => $s) {
        if (in_array($k, ['prepared', 'checked'], true) || empty($have[$k])) continue;
        $a = $have[$k];
        $out['sigs'][] = ['file' => pa_sig_dir() . basename((string) $a['file']), 'name' => (string) ($a['print'] ?? $a['name']), 'm' => $map[$k]];
    }
    foreach ([2 => 'recommend', 3 => 'noted', 4 => 'approve', 5 => 'canvass', 6 => 'canvass_ok'] as $c => $k) {
        if (!empty($have[$k]['at'])) $out['dates'][$c] = date('F j, Y', strtotime($have[$k]['at']));
    }
    return $out;
}

function pa_print_css(): string
{
    return '<style>
      .la-wrap { position: relative; }
      .la-sig { position: absolute; display: flex; flex-direction: column; align-items: center; justify-content: flex-end; pointer-events: none; }
      .la-sig img { display: block; width: 100%; height: auto; max-height: 48px; object-fit: contain; margin-bottom: -10px; }
      .la-sig-ph { display: block; height: 30px; }
      .la-sig-name { display: block; width: 100%; text-align: center; font-size: 8px; line-height: 1.15; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
      .la-drag { pointer-events: auto; cursor: grab; outline: 1.5px dashed #003DA5; outline-offset: 2px; background: rgba(0,61,165,.06); border-radius: 2px; user-select: none; touch-action: none; }
      .la-drag.is-on { cursor: grabbing; outline-style: solid; background: rgba(0,61,165,.12); z-index: 5; }
      .la-drag .la-sig-ph { width: 100%; height: 30px; display: grid; place-items: center; color: #003DA5; font: italic 10px "Brush Script MT", cursive; }
      .la-sig-tag { position: absolute; top: -15px; left: -2px; padding: 0 4px; border-radius: 3px; background: #003DA5; color: #fff; font: 600 8px/13px Arial, sans-serif; white-space: nowrap; }
      .la-sig-rz { position: absolute; right: -6px; bottom: -6px; width: 10px; height: 10px; border-radius: 50%; background: #003DA5; border: 2px solid #fff; cursor: ew-resize; }
    </style>';
}

/* Auto-print kapag loaded na ang mga pirma; map mode: drag & drop (lmr_sig_map.js) */
function pa_print_js(bool $mapMode, string $assets): string
{
    if ($mapMode) return '<script src="' . htmlspecialchars($assets, ENT_QUOTES, 'UTF-8') . 'js/lmr_sig_map.js"></script>';
    if (!empty($_GET['view'])) return '';                                   // ?view=1: tingin lang (live form viewer), walang auto print
    return '<script>(function(){var go=function(){window.print();};window.onload=function(){'
         . 'var imgs=[].slice.call(document.querySelectorAll(".la-sig img"));var n=imgs.length;if(!n)return go();'
         . 'imgs.forEach(function(i){if(i.complete){if(--n===0)go();}else{i.onload=i.onerror=function(){if(--n===0)go();};}});};})();</script>';
}

}
