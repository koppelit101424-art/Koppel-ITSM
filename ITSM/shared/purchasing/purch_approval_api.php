<?php
/*
 * ============================================================================
 *  PURCHASING LMR APPROVAL API (AJAX, shared: user + admin)
 * ============================================================================
 *  ANO ITO : Approve / Sign ng Purchasing LMR (may signature) at ang Settings
 *            nito (listahan ng approver + lugar ng pirma sa print form).
 *  GAMIT   : ticket/includes/purch_approval.php?action=...   (placeholder ng bawat portal)
 *              GET  state        -> approvers, users (admin), map, mga signature ko, sample LMR
 *              GET  lmr          -> lmr_id: laman ng Approve pop-up (items, pirma, susunod na hakbang)
 *              POST sign         -> lmr_id, stage (prepared|checked|approve|canvass|canvass_ok), sig_id
 *              POST reject       -> lmr_id, reason                       (Approver / dept head sa Checked by)
 *              POST set_approver -> stage, user_id, on (1|0)             (admin)
 *              POST set_head     -> department, user_id, on (1|0)        (admin; Checked by = department head)
 *              POST save_map     -> map (JSON)                           (admin)
 *              GET  ask_info     -> lmr_id: mga hakbang na puwedeng hilingin, mga nakabinbing hiling, users
 *              POST ask          -> lmr_id, stage, user_id, note        (Purchasing o ang may-ari ng LMR)
 *              POST ask_cancel   -> id                                   (ang humiling, Purchasing o admin)
 *  DATA    : shared/purchasing/purch_approval.php, purch_table.php (makikita lang ng user)
 *  OUTPUT  : JSON { success, message?, ... , ids?: [request_id...] }
 * ============================================================================
 */
if (!defined('ITSM_PORTAL') || !isset($conn)) {
    http_response_code(403);
    exit('Forbidden.');
}
require_once __DIR__ . '/purch_table.php';
require_once __DIR__ . '/purch_approval.php';
require_once __DIR__ . '/../helpers/logger.php';

$paJson = static function (array $d, int $code = 200): void {
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

$me = (int) ($_SESSION['user_id'] ?? 0);
if ($me <= 0) $paJson(['success' => false, 'message' => 'Your session has expired. Please log in again.'], 401);
if (!purch_lmr_schema($conn)) $paJson(['success' => false, 'message' => 'Purchasing LMR is not ready yet.'], 503);
pa_schema($conn);

$manage = strcasecmp(trim((string) ($_SESSION['user_type'] ?? '')), 'admin') === 0;   // admin lang ang nag-aayos
$action = (string) ($_GET['action'] ?? $_POST['action'] ?? 'state');
$post   = $_SERVER['REQUEST_METHOD'] === 'POST';
$viewer = purch_viewer($conn);

/* Mga item ng LMR na nakikita ng user (walang makita = walang access) */
$paRows = static function (int $lmrId) use ($conn, $viewer): array {
    if ($lmrId <= 0) return [];
    $st = $conn->prepare('SELECT DISTINCT TRIM(lmr_no) FROM purch_request_tb WHERE lmr_id = ?');
    $st->bind_param('i', $lmrId);
    $st->execute();
    $nos = array_column($st->get_result()->fetch_all(MYSQLI_NUM), 0);
    return $nos ? array_values(array_filter(purch_fetch_rows($conn, $viewer, [], $nos), static fn($r) => (int) $r['lmr_id'] === $lmrId)) : [];
};

/* ---------- STATE (settings at Approve pop-up) ---------- */
if ($action === 'state') {
    $users = [];
    if ($manage) {
        $res = $conn->query('SELECT user_id, fullname, department, position FROM user_tb WHERE is_active = 1 ORDER BY fullname');
        while ($res && $u = $res->fetch_assoc()) {
            $users[] = ['id' => (int) $u['user_id'], 'name' => (string) $u['fullname'], 'dept' => (string) $u['department'], 'pos' => (string) $u['position']];
        }
    }
    // Sample na LMR para sa "Signature placement" (pinakabagong LMR na HINDI galing sa IT LMR, dahil iba ang form noon)
    $sample = $conn->query("SELECT TRIM(r.lmr_no) FROM purch_request_tb r LEFT JOIN purch_lmr_tb h ON h.lmr_id = r.lmr_id
                             WHERE TRIM(r.lmr_no) <> '' AND COALESCE(r.remarks, '') NOT LIKE 'From IT LMR %'"
                          . (pa_it_col($conn) ? " AND COALESCE(h.it_lmr_no, '') = ''" : '') . ' ORDER BY r.request_id DESC LIMIT 1');
    // Department heads (Checked by): bawat department + mga head nito (admin lang ang nakakakita)
    $heads = [];
    if ($manage) {
        $hm = pa_heads($conn, true);
        foreach (pa_departments($conn) as $k => $name) $heads[] = ['key' => $k, 'name' => $name, 'heads' => $hm[$k] ?? []];
    }
    $paJson([
        'success'     => true,
        'manage'      => $manage,
        'stages'      => pa_stages(),
        'approvers'   => pa_approvers($conn),
        'lists'       => pa_list_stages(),
        'heads'       => $heads,
        'users'       => $users,
        'map'         => pa_map($conn),
        'map_default' => pa_map_default(),
        'sample'      => $sample && ($s = $sample->fetch_row()) ? (string) $s[0] : '',
        'mine'        => array_map(static fn($k) => pa_can($conn, $me, $k), array_combine(array_keys(pa_stages()), array_keys(pa_stages()))),
        'sigs'        => sig_list($conn, $me),
    ]);
}

/* ---------- LAMAN NG APPROVE POP-UP ---------- */
if ($action === 'lmr') {
    $lmrId = (int) ($_GET['lmr_id'] ?? 0);
    $rows  = $paRows($lmrId);
    if (!$rows) $paJson(['success' => false, 'message' => 'This LMR was not found, or you do not have access to it.'], 404);
    $have  = pa_for_lmrs($conn, [$lmrId])[$lmrId] ?? [];
    $open  = pa_open_stages($conn, $rows, $have, $lmrId);              // bago ma-approve: ilan sabay, kahit anong ayos
    $ctx   = pa_ctx($conn, $lmrId);
    $lists = pa_approvers($conn);
    $mine  = pa_my_stage($open, $me, $ctx, $lists);                     // ang pipirmahan niya
    $want  = (string) ($_GET['stage'] ?? '');
    if ($want !== '' && in_array($want, $open, true) && pa_may($want, $me, $ctx, $lists)) $mine = $want;   // galing sa button ng row
    $next  = $mine !== '' ? $mine : (in_array('approve', $open, true) ? 'approve' : ($open[0] ?? ''));
    $first = $rows[0];
    // Mga hakbang ng LMR na ito (para sa itaas ng pop-up): IT LMR = walang Prepared / Checked ng Purchasing
    $steps = [];
    foreach (pa_stages() as $k => $s) {
        if (in_array($k, ['prepared', 'checked'], true) && (!empty($ctx['it']) || ($k === 'prepared' ? empty($ctx['creator']) : empty($ctx['heads'])))) continue;
        if (in_array($k, ['recommend', 'noted', 'canvass', 'canvass_ok'], true) && empty($lists[$k]) && empty($ctx['asked'][$k])) continue;
        $steps[] = ['key' => $k, 'label' => $s['label'], 'done' => isset($have[$k]), 'required' => $k === 'approve'];
    }
    $paJson([
        'success'   => true,
        'lmr_id'    => $lmrId,
        'lmr_no'    => (string) ($first['lmr_label'] ?? $first['lmr_no']),    // hindi pa approved: CMPNY-DEPT-YYMM-XXXXX (hindi REQ-…)
        'requestor' => trim((string) ($first['lmr_requestor'] ?? '')) ?: (string) $first['requestor_name'],
        'department'=> (string) $first['department'],
        'company'   => (string) $first['company'],
        'project'   => (string) ($first['project_customer'] ?? ''),
        'created'   => !empty($first['date_created']) ? date('M j, Y', strtotime((string) $first['date_created'])) : '',
        'items'     => array_map(static fn($r) => [
            'item' => (string) $r['item'], 'description' => (string) $r['description'], 'qty' => (string) $r['quantity'],
            'uom' => (string) $r['UoM'], 'needed' => !empty($r['date_needed']) ? date('M j, Y', strtotime((string) $r['date_needed'])) : '',
            'status' => purch_label(strtolower(trim((string) $r['status']))), 'category' => (string) ($r['category_name'] ?? ''),
            'purchaser' => (string) ($r['purchaser_fullname'] ?? ''),
        ], $rows),
        'signed'    => array_map(static fn($a) => ['name' => $a['name'], 'at' => date('M j, Y g:i A', strtotime($a['at']))], $have),
        'it_lmr_no' => pa_it_source($conn, $lmrId),                    // galing sa IT LMR: ang IT LMR form ang pinipirmahan
        'next'      => $next,
        'steps'     => $steps,
        'open'      => $open,
        'can'       => $mine !== '',
        'can_reject'=> in_array('approve', $open, true)
                       && (pa_can($conn, $me, 'approve') || pa_may('checked', $me, $ctx, $lists)),
    ]);
}

/* ---------- ASK FOR SIGNATURE ----------
 * Hilingin sa isang tiyak na user na pumirma sa isang hakbang (kahit wala siya sa Settings).
 * Prepared / Checked / Recommended / Noted: anumang oras. Canvassed by / Canvassed approved by:
 * mapipirmahan kapag nasa Canvassing ... Draft PO Approved (kahit hindi pa approved).
 * Isang nakabinbing hiling bawat hakbang (ang bago ang papalit). Hindi kasama ang Approved by.
 */
$askCtx = static function (int $lmrId) use ($conn, $paRows, $viewer, $me): ?array {
    $rows = $paRows($lmrId);
    if (!$rows) return null;
    $own = false;
    foreach ($rows as $r) if ((int) $r['created_by'] === $me || (int) $r['user_id'] === $me || (int) ($r['lmr_created_by'] ?? 0) === $me) $own = true;
    $have = pa_for_lmrs($conn, [$lmrId])[$lmrId] ?? [];
    $ctx  = pa_ctx($conn, $lmrId);
    $wait = pa_awaiting($conn, $lmrId);
    $sts  = array_map(static fn($r) => strtolower(trim((string) $r['status'])), $rows);
    $done = !array_diff($sts, ['rejected', 'cancelled', 'closed']);
    $stages = [];
    foreach (pa_askable_stages() as $k) {
        if (isset($have[$k]) || $done || !pa_active($conn)) continue;       // naka-OFF ang approval: walang pirmahan
        if (in_array($k, ['prepared', 'checked'], true) && !empty($ctx['it'])) continue;   // IT LMR form: pirma na ng IT
        $pre = in_array($k, pa_pre_stages(), true);
        // Naka-assign na sa Settings (babala bago humiling sa iba)
        $ids = $k === 'prepared' ? array_filter([(int) $ctx['creator']]) : ($k === 'checked' ? $ctx['heads'] : (pa_approvers($conn)[$k] ?? []));
        $names = [];
        if ($ids) {
            $res = $conn->query('SELECT fullname FROM user_tb WHERE user_id IN (' . implode(',', array_map('intval', $ids)) . ') ORDER BY fullname');
            while ($res && $u = $res->fetch_row()) $names[] = (string) $u[0];
        }
        $stages[] = ['key' => $k, 'label' => pa_stages()[$k]['label'], 'assigned' => $names, 'assigned_ids' => array_values(array_map('intval', $ids)),
                     'assigned_as' => $k === 'prepared' ? 'creator of this LMR' : ($k === 'checked' ? 'department head' : pa_stages()[$k]['list'] . ' in Settings'),
                     'when' => $pre ? ($wait ? 'Any time' : 'Any time (LMR is approved)') : 'From Canvassing to Draft PO Approved (even before approval)'];
    }
    return ['rows' => $rows, 'can' => $viewer['is_purchasing'] || $own, 'stages' => $stages];
};
if ($action === 'ask_info') {
    $lmrId = (int) ($_GET['lmr_id'] ?? 0);
    $c = $askCtx($lmrId);
    if (!$c) $paJson(['success' => false, 'message' => 'This LMR was not found, or you do not have access to it.'], 404);
    $users = [];
    $res = $conn->query('SELECT user_id, fullname, department, position FROM user_tb WHERE is_active = 1 ORDER BY fullname');
    while ($res && $u = $res->fetch_assoc()) $users[] = ['id' => (int) $u['user_id'], 'name' => (string) $u['fullname'], 'dept' => (string) $u['department'], 'pos' => (string) $u['position']];
    $pend = [];
    $st = $conn->prepare("SELECT q.id, q.stage, q.note, q.created_at, q.requested_by, u.fullname who, b.fullname byname
                            FROM purch_sig_request_tb q LEFT JOIN user_tb u ON u.user_id = q.requested_user LEFT JOIN user_tb b ON b.user_id = q.requested_by
                           WHERE q.lmr_id = ? AND q.status = 'pending' ORDER BY q.id");
    $st->bind_param('i', $lmrId);
    $st->execute();
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $q) {
        $pend[] = ['id' => (int) $q['id'], 'stage' => $q['stage'], 'label' => pa_stages()[$q['stage']]['label'] ?? $q['stage'], 'who' => (string) $q['who'],
                   'by' => (string) $q['byname'], 'note' => (string) $q['note'], 'at' => date('M j, Y g:i A', strtotime((string) $q['created_at'])),
                   'can_cancel' => $c['can'] || (int) $q['requested_by'] === $me];
    }
    $first = $c['rows'][0];
    $paJson(['success' => true, 'can' => $c['can'], 'stages' => $c['stages'], 'pending' => $pend, 'users' => $users,
             'lmr_no' => (string) ($first['lmr_label'] ?? purch_lmr_label($conn, (string) $first['lmr_no']))]);
}
if ($action === 'ask') {
    if (!$post) $paJson(['success' => false, 'message' => 'Invalid request.'], 405);
    $lmrId = (int) ($_POST['lmr_id'] ?? 0);
    $stage = (string) ($_POST['stage'] ?? '');
    $uid   = (int) ($_POST['user_id'] ?? 0);
    $note  = trim((string) ($_POST['note'] ?? ''));
    $c = $askCtx($lmrId);
    if (!$c) $paJson(['success' => false, 'message' => 'This LMR was not found, or you do not have access to it.'], 404);
    if (!$c['can']) $paJson(['success' => false, 'message' => 'Only Purchasing or the owner of this LMR can ask for a signature.'], 403);
    if (!in_array($stage, array_column($c['stages'], 'key'), true)) $paJson(['success' => false, 'message' => 'This signature cannot be asked for now. It may already be signed.', 'errors' => ['stage' => 'Choose a signature that is still open.']], 422);
    if (mb_strlen($note) > 300) $paJson(['success' => false, 'message' => 'The note must be 300 characters or fewer.', 'errors' => ['note' => 'Use 300 characters or fewer.']], 422);
    $chk = $conn->prepare('SELECT fullname FROM user_tb WHERE user_id = ? AND is_active = 1');
    $chk->bind_param('i', $uid);
    $chk->execute();
    $who = $chk->get_result()->fetch_row()[0] ?? null;
    if ($who === null) $paJson(['success' => false, 'message' => 'Choose an active user.', 'errors' => ['user' => 'Choose an active user.']], 422);
    $conn->begin_transaction();
    $st = $conn->prepare("UPDATE purch_sig_request_tb SET status = 'cancelled', done_at = NOW() WHERE lmr_id = ? AND stage = ? AND status = 'pending'");
    $st->bind_param('is', $lmrId, $stage);                                // isa lang bawat hakbang: ang bago ang papalit
    $ok = $st->execute();
    $st = $conn->prepare('INSERT INTO purch_sig_request_tb (lmr_id, stage, requested_user, requested_by, note) VALUES (?, ?, ?, ?, ?)');
    $st->bind_param('isiis', $lmrId, $stage, $uid, $me, $note);
    $ok = $ok && $st->execute();
    $label = pa_stages()[$stage]['label'];
    $first = $c['rows'][0];
    $lmrNo = (string) ($first['lmr_label'] ?? purch_lmr_label($conn, (string) $first['lmr_no']));
    $me_n  = (string) ($_SESSION['fullname'] ?? 'Someone');
    $hi = $conn->prepare("INSERT INTO purch_request_history_tb (request_id, changed_by, comment, changes_json) VALUES (?, ?, ?, '{}')");
    $hnote = 'Asked ' . $who . ' to sign ' . $label . ($note !== '' ? ': ' . $note : '.');
    $rid = (int) $first['request_id'];
    $hi->bind_param('iis', $rid, $me, $hnote);
    $ok = $ok && $hi->execute();
    if (!$ok || !$conn->commit()) { $conn->rollback(); $paJson(['success' => false, 'message' => 'Could not save. Please try again.'], 500); }
    require_once __DIR__ . '/../helpers/notifications.php';
    if (function_exists('notif_push')) {
        notif_push($conn, [$uid], 'purch_activity', $rid, $me, $lmrNo . ' · ' . trim((string) $first['item']),
            $me_n . ' asked you to sign ' . $label . '. Open Purchasing LMR > For My Signature.');
    }
    if (function_exists('log_activity')) log_activity('update', 'purch_lmr', 'asked ' . $who . ' to sign ' . $label . ' of Purchasing LMR ' . $lmrNo, ['lmr_id' => $lmrId, 'stage' => $stage, 'user_id' => $uid], 'success');
    $paJson(['success' => true, 'ids' => array_map(static fn($r) => (int) $r['request_id'], $c['rows']), 'message' => 'Asked ' . $who . ' to sign ' . $label . '.']);
}
if ($action === 'ask_cancel') {
    if (!$post) $paJson(['success' => false, 'message' => 'Invalid request.'], 405);
    $id = (int) ($_POST['id'] ?? 0);
    $q = $conn->query("SELECT q.lmr_id, q.stage, q.requested_by, u.fullname FROM purch_sig_request_tb q LEFT JOIN user_tb u ON u.user_id = q.requested_user WHERE q.id = $id AND q.status = 'pending'")->fetch_assoc();
    if (!$q) $paJson(['success' => false, 'message' => 'This request was already signed or cancelled.'], 404);
    $c = $askCtx((int) $q['lmr_id']);
    if (!$c) $paJson(['success' => false, 'message' => 'This LMR was not found, or you do not have access to it.'], 404);
    if (!$c['can'] && (int) $q['requested_by'] !== $me && !$manage) $paJson(['success' => false, 'message' => 'Only the person who asked, Purchasing or an admin can cancel this.'], 403);
    $conn->query("UPDATE purch_sig_request_tb SET status = 'cancelled', done_at = NOW() WHERE id = $id");
    $paJson(['success' => true, 'ids' => array_map(static fn($r) => (int) $r['request_id'], $c['rows']),
             'message' => 'Cancelled the request to ' . $q['fullname'] . ' (' . (pa_stages()[$q['stage']]['label'] ?? $q['stage']) . ').']);
}

if (!$post) $paJson(['success' => false, 'message' => 'Invalid request.'], 405);

/* ---------- APPROVE / SIGN ---------- */
if ($action === 'sign') {
    $lmrId = (int) ($_POST['lmr_id'] ?? 0);
    $stage = (string) ($_POST['stage'] ?? '');
    if (!$paRows($lmrId)) $paJson(['success' => false, 'message' => 'This LMR was not found, or you do not have access to it.'], 404);
    $r = pa_sign($conn, $lmrId, $stage, $me, (int) ($_POST['sig_id'] ?? 0), ['show_name' => $_POST['show_name'] ?? '1', 'print_name' => $_POST['print_name'] ?? '']);
    $ids = $r['ids'] ?? array_map(static fn($x) => (int) $x['request_id'], pa_items($conn, $lmrId));
    if (!$r['ok']) $paJson(['success' => false, 'message' => $r['error'], 'ids' => !empty($r['refresh']) ? $ids : []], 422);
    $label = pa_stages()[$stage]['label'] ?? $stage;
    if (function_exists('log_activity')) {
        log_activity('approve', 'purch_lmr', ($stage === 'approve' ? 'approved and signed Purchasing LMR ' : 'signed Purchasing LMR ') . $r['lmr_no'] . ' as ' . $label,
            ['lmr_id' => $lmrId, 'lmr_no' => $r['lmr_no'], 'ref' => $r['ref'] ?? '', 'stage' => $stage], 'success');
    }
    $paJson(['success' => true, 'ids' => $ids, 'lmr_no' => $r['lmr_no'],
             'message' => $stage === 'approve' ? $r['lmr_no'] . ' approved. Status is now LMR Approved.' : 'Signed ' . $r['lmr_no'] . ' as ' . $label . '.']);
}

/* ---------- REJECT (Approver) ---------- */
if ($action === 'reject') {
    $lmrId = (int) ($_POST['lmr_id'] ?? 0);
    if (!$paRows($lmrId)) $paJson(['success' => false, 'message' => 'This LMR was not found, or you do not have access to it.'], 404);
    $r = pa_reject($conn, $lmrId, $me, trim((string) ($_POST['reason'] ?? '')));
    if (!$r['ok']) $paJson(['success' => false, 'message' => $r['error'], 'ids' => !empty($r['refresh']) ? array_map(static fn($x) => (int) $x['request_id'], pa_items($conn, $lmrId)) : []], 422);
    if (function_exists('log_activity')) {
        log_activity('reject', 'purch_lmr', 'rejected Purchasing LMR ' . $r['lmr_no'], ['lmr_id' => $lmrId, 'lmr_no' => $r['lmr_no']], 'success');
    }
    $paJson(['success' => true, 'ids' => $r['ids'], 'message' => $r['lmr_no'] . ' was rejected.']);
}

/* ---------- SETTINGS (admin lang) ---------- */
if (!$manage) $paJson(['success' => false, 'message' => 'Only an admin can change the Purchasing LMR approvers.'], 403);

if ($action === 'set_approver') {
    $stage = (string) ($_POST['stage'] ?? '');
    $uid   = (int) ($_POST['user_id'] ?? 0);
    $on    = !empty($_POST['on']) && $_POST['on'] !== '0';
    if (!in_array($stage, pa_list_stages(), true)) $paJson(['success' => false, 'message' => 'Unknown list.'], 422);
    $chk = $conn->prepare('SELECT fullname FROM user_tb WHERE user_id = ? AND is_active = 1');
    $chk->bind_param('i', $uid);
    $chk->execute();
    $name = $chk->get_result()->fetch_row()[0] ?? null;
    if ($name === null) $paJson(['success' => false, 'message' => 'This user was not found or is inactive.'], 422);
    if (!pa_set_approver($conn, $stage, $uid, $on, $me)) $paJson(['success' => false, 'message' => 'Could not save. Please try again.'], 500);
    if (function_exists('log_activity')) {
        log_activity('update', 'purch_lmr', ($on ? 'added ' : 'removed ') . $name . ($on ? ' to ' : ' from ') . 'the Purchasing LMR ' . pa_stages()[$stage]['list'] . ' list',
            ['stage' => $stage, 'user_id' => $uid, 'on' => $on], 'success');
    }
    $paJson(['success' => true, 'approvers' => pa_approvers($conn, true)]);
}

/* Department head (Checked by) ng isang department */
if ($action === 'set_head') {
    $dept = trim((string) preg_replace('/\s+/u', ' ', (string) ($_POST['department'] ?? '')));
    $uid  = (int) ($_POST['user_id'] ?? 0);
    $on   = !empty($_POST['on']) && $_POST['on'] !== '0';
    if ($dept === '' || mb_strlen($dept) > 150) $paJson(['success' => false, 'message' => 'Choose a department.'], 422);
    $chk = $conn->prepare('SELECT fullname FROM user_tb WHERE user_id = ?' . ($on ? ' AND is_active = 1' : ''));
    $chk->bind_param('i', $uid);
    $chk->execute();
    $name = $chk->get_result()->fetch_row()[0] ?? null;
    if ($name === null) $paJson(['success' => false, 'message' => 'This user was not found or is inactive.'], 422);
    if (!pa_head_set($conn, $dept, $uid, $on, $me)) $paJson(['success' => false, 'message' => 'Could not save. Please try again.'], 500);
    if (function_exists('log_activity')) {
        log_activity('update', 'purch_lmr', ($on ? 'set ' : 'removed ') . $name . ' as' . ' department head (Checked by) of ' . $dept,
            ['department' => $dept, 'user_id' => $uid, 'on' => $on], 'success');
    }
    $hm = pa_heads($conn, true);
    $heads = [];
    foreach (pa_departments($conn) as $k => $n) $heads[] = ['key' => $k, 'name' => $n, 'heads' => $hm[$k] ?? []];
    $paJson(['success' => true, 'heads' => $heads]);
}

if ($action === 'save_map') {
    $in = json_decode((string) ($_POST['map'] ?? ''), true);
    $r  = is_array($in) ? pa_map_save($conn, $in, $me) : ['ok' => false, 'error' => 'Invalid position.'];
    if (!$r['ok']) $paJson(['success' => false, 'message' => $r['error']], 422);
    if (function_exists('log_activity')) log_activity('update', 'purch_lmr', 'changed where signatures go on the Purchasing LMR form', [], 'success');
    $paJson(['success' => true, 'map' => pa_map($conn)]);
}

$paJson(['success' => false, 'message' => 'Unknown action.'], 400);
