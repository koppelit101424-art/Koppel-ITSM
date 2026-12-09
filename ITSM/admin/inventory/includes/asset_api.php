<?php
/*
 * ============================================================================
 *  ASSET API (AJAX)  - history, status / location / desktop, audit, data check
 * ============================================================================
 *  ANO ITO : Lahat ng bagong AJAX ng asset management (asset_ledger.php).
 *
 *  GAMIT   : index.php?ajax=<pangalan>   (JSON ang sagot)
 *    GET  asset_history      kind=item|desktop|user, id
 *    GET  asset_options      -> locations, desktops, lifecycles
 *    POST asset_update       item_ids[], set_lifecycle?, lifecycle, set_location?, location_id,
 *                            set_desktop?, desktop_id, note    (Change status / Move / Install)
 *    POST asset_restore      item_ids[]   (Archive -> balik sa listahan)
 *    GET  asset_desktop_parts desktop_id  -> naka-link na parts + posibleng tugma (serial)
 *    POST asset_type_mode    type_id, mode=asset|consumable
 *    GET  asset_audit_list   -> mga audit
 *    POST asset_audit_start  title, location_id, type_id, with_desktops
 *    GET  asset_audit_get    audit_id -> expected + scans
 *    POST asset_audit_scan   audit_id, code, set_location (1/0), pick_item_id?
 *    POST asset_audit_undo   audit_id, scan_id
 *    POST asset_audit_finish audit_id, missing_ids[]  (Mark missing + close)
 *    GET  asset_check        -> resulta ng Data check
 *
 *  DATA    : asset_ledger.php (asset_move_tb, asset_audit_*, item_tb ...)
 *  OUTPUT  : JSON { success, message?, ... }
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/../../../shared/helpers/permissions.php';
require_once __DIR__ . '/asset_ledger.php';
require_once __DIR__ . '/inventory_row.php';

function asset_json(array $data, int $code = 200): void
{
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function asset_ids(string $key = 'item_ids'): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST[$key] ?? [])), static fn($v) => $v > 0)));
    if (count($ids) > 500) asset_json(['success' => false, 'message' => 'Too many items at once (max 500).'], 422);
    return $ids;
}
function asset_post(string $k): string
{
    return is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
}
function asset_need_post(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') asset_json(['success' => false, 'message' => 'Invalid request.'], 405);
}
/* Bagong <tr> ng mga item (para palitan sa table nang walang reload) */
function asset_rows(mysqli $conn, array $ids): array
{
    $out = [];
    foreach ($ids as $id) {
        $st = $conn->prepare(inventory_base_sql() . ' AND i.item_id = ?');
        $st->bind_param('i', $id);
        $st->execute();
        $r = $st->get_result()->fetch_assoc();
        $st->close();
        if ($r) $out[(string) $id] = inventory_row_html($r);
    }
    return $out;
}
function asset_utf8($v)
{
    if (is_array($v)) return array_map('asset_utf8', $v);
    return (is_string($v) && $v !== '' && !mb_check_encoding($v, 'UTF-8')) ? mb_convert_encoding($v, 'UTF-8', 'Windows-1252') : $v;
}

if (!asset_ready($conn)) {
    asset_json(['success' => false, 'message' => 'Asset history is not set up yet. Please contact the system administrator.'], 503);
}
$action = (string) ($_GET['ajax'] ?? '');
$uid    = (int) ($_SESSION['user_id'] ?? 0);

switch ($action) {

    /* ---------------------------------------------------------------- */
    case 'asset_history':
        $kind = (string) ($_GET['kind'] ?? 'item');
        $id   = (int) ($_GET['id'] ?? 0);
        perm_require($conn, $kind === 'desktop' ? 'desktops.view' : 'assets.view', true);
        $rows = asset_history($conn, $kind, $id);
        $extra = [];
        if ($kind === 'item' && $id) $extra['previous'] = asset_previous_holder($conn, $id);
        asset_json(['success' => true, 'rows' => asset_utf8($rows)] + $extra);

    /* ---------------------------------------------------------------- */
    case 'asset_options':
        perm_require($conn, 'assets.view', true);
        $locs = $conn->query('SELECT desktop_area_id id, area name FROM desktop_area_tb ORDER BY area')->fetch_all(MYSQLI_ASSOC);
        $dsk  = $conn->query('SELECT d.desktop_id id, ' . asset_desktop_label_sql('d') . " label, a.area,
                                     (SELECT GROUP_CONCAT(u.fullname SEPARATOR ', ') FROM user_desktop_tb ud JOIN user_tb u ON u.user_id = ud.user_id WHERE ud.desktop_id = d.desktop_id) users
                              FROM desktop_tb d LEFT JOIN desktop_area_tb a ON a.desktop_area_id = d.desktop_area_id
                              ORDER BY d.tag_number, d.computer_name")->fetch_all(MYSQLI_ASSOC);
        asset_json(['success' => true, 'locations' => asset_utf8($locs), 'desktops' => asset_utf8($dsk), 'lifecycles' => asset_lifecycles()]);

    /* ---------------------------------------------------------------- */
    case 'asset_update':
        asset_need_post();
        perm_require($conn, 'assets.status', true);
        $ids  = asset_ids();
        $note = mb_substr(asset_post('note'), 0, 1000);
        $setLife = asset_post('set_lifecycle') === '1';
        $setLoc  = asset_post('set_location') === '1';
        $setDsk  = asset_post('set_desktop') === '1';
        $life    = asset_post('lifecycle');
        $locId   = (int) asset_post('location_id') ?: null;
        $dskId   = (int) asset_post('desktop_id') ?: null;
        if (!$ids) asset_json(['success' => false, 'message' => 'No items selected.'], 422);
        if (!$setLife && !$setLoc && !$setDsk) asset_json(['success' => false, 'message' => 'Nothing to change.'], 422);
        if ($setLife && !array_key_exists($life, asset_lifecycles())) asset_json(['success' => false, 'message' => 'Choose a valid status.'], 422);
        if ($setLoc && $locId) {
            $c = $conn->query('SELECT 1 FROM desktop_area_tb WHERE desktop_area_id = ' . (int) $locId);
            if (!$c->num_rows) asset_json(['success' => false, 'message' => 'Choose a valid location.'], 422);
        }
        if ($setDsk && $dskId) {
            $c = $conn->query('SELECT 1 FROM desktop_tb WHERE desktop_id = ' . (int) $dskId);
            if (!$c->num_rows) asset_json(['success' => false, 'message' => 'Choose a valid desktop.'], 422);
        }

        $done = [];
        $skipped = [];
        $conn->begin_transaction();
        try {
            asset_ctx($conn, $note);
            foreach ($ids as $id) {
                $st = $conn->prepare('SELECT i.*, ' . asset_tracking_sql() . ' tm,
                                        (SELECT COUNT(*) FROM transaction_tb x WHERE x.item_id = i.item_id AND x.action IN (\'issued\', \'borrowed\')) open_n
                                      FROM item_tb i LEFT JOIN item_type t ON t.type_id = i.type_id WHERE i.item_id = ? FOR UPDATE');
                $st->bind_param('i', $id);
                $st->execute();
                $it = $st->get_result()->fetch_assoc();
                $st->close();
                $label = $it ? trim(($it['item_code'] !== 'N/A' ? $it['item_code'] . ' ' : '') . $it['name']) : "#$id";
                if (!$it || (int) $it['is_archived'] === 1) { $skipped[] = ['id' => $id, 'label' => $label, 'reason' => 'Not found or archived']; continue; }
                $open = (int) $it['open_n'];

                if ($setLife && in_array($life, ['retired', 'disposed'], true) && $open > 0 && $it['tm'] !== 'consumable') {
                    $skipped[] = ['id' => $id, 'label' => $label, 'reason' => 'Still issued to a user. Return it first.'];
                    continue;
                }
                if ($setDsk && $dskId && (int) ($it['parent_desktop_id'] ?? 0) !== $dskId) {
                    // Isang unit lang (qty 1), walang may hawak, hindi consumable
                    if ($it['tm'] === 'consumable' || (int) $it['quantity'] !== 1 || $open > 0) {
                        $skipped[] = ['id' => $id, 'label' => $label,
                                      'reason' => $open > 0 ? 'Still issued to a user. Return it first.' : 'Only a single unit in stock (quantity 1) can be installed.'];
                        continue;
                    }
                }

                $sets = [];
                $types = '';
                $vals = [];
                if ($setLife) { $sets[] = 'lifecycle = ?'; $types .= 's'; $vals[] = $life === '' ? null : $life; }
                if ($setLoc)  { $sets[] = 'location_id = ?'; $types .= 'i'; $vals[] = $locId; }
                if ($setDsk) {
                    $cur = (int) ($it['parent_desktop_id'] ?? 0) ?: null;
                    if ($dskId && $cur !== $dskId) {
                        // Ilagay sa desktop: wala na sa stock
                        $sets[] = 'parent_desktop_id = ?'; $types .= 'i'; $vals[] = $dskId;
                        if ((int) $it['quantity'] === 1 && !$cur) $sets[] = 'quantity = 0';
                    } elseif (!$dskId && $cur) {
                        // Alisin sa desktop: balik sa stock
                        $sets[] = 'parent_desktop_id = NULL';
                        if ((int) $it['quantity'] === 0) $sets[] = 'quantity = 1';
                    }
                }
                if (!$sets) continue;
                $types .= 'i';
                $vals[] = $id;
                $st = $conn->prepare('UPDATE item_tb SET ' . implode(', ', $sets) . ' WHERE item_id = ?');
                $st->bind_param($types, ...$vals);
                $st->execute();
                $st->close();
                $done[] = $id;
            }
            asset_ctx($conn);
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            asset_ctx($conn);
            asset_json(['success' => false, 'message' => 'Could not save. Please try again.'], 500);
        }
        if ($done && function_exists('log_activity')) {
            $what = [];
            if ($setLife) $what[] = 'status to ' . ($life === '' ? 'Normal' : asset_state_label($life));
            if ($setLoc)  $what[] = 'location';
            if ($setDsk)  $what[] = $dskId ? 'installed in desktop #' . $dskId : 'removed from desktop';
            log_activity('update', 'inventory', 'changed ' . implode(', ', $what) . ' of ' . count($done) . ' item(s)',
                ['item_ids' => $done, 'skipped' => $skipped, 'note' => $note], $skipped ? 'warning' : 'success');
        }
        asset_json([
            'success' => (bool) $done,
            'message' => count($done) . ' item(s) updated.' . ($skipped ? ' ' . count($skipped) . ' skipped.' : ''),
            'updated' => $done, 'skipped' => $skipped, 'rows' => asset_rows($conn, $done),
        ], $done ? 200 : 422);

    /* ---------------------------------------------------------------- */
    case 'asset_restore':
        asset_need_post();
        perm_require($conn, 'assets.delete', true);
        $ids = asset_ids();
        if (!$ids) asset_json(['success' => false, 'message' => 'No items selected.'], 422);
        $st = $conn->prepare('UPDATE item_tb SET is_archived = 0, archived_at = NULL, archived_by = NULL WHERE item_id = ? AND is_archived = 1');
        $done = [];
        foreach ($ids as $id) {
            $st->bind_param('i', $id);
            $st->execute();
            if ($st->affected_rows > 0) $done[] = $id;
        }
        if ($done && function_exists('log_activity')) log_activity('update', 'inventory', 'restored ' . count($done) . ' item(s) from the archive', ['item_ids' => $done]);
        asset_json(['success' => (bool) $done, 'message' => count($done) . ' item(s) restored.', 'restored' => $done]);

    /* ---------------------------------------------------------------- */
    case 'asset_desktop_parts':
        perm_require($conn, 'desktops.view', true);
        $d = (int) ($_GET['desktop_id'] ?? 0);
        $L = asset_item_label_sql('i');
        $st = $conn->prepare("SELECT i.item_id, $L label, i.serial_number FROM item_tb i WHERE i.parent_desktop_id = ? AND IFNULL(i.is_archived, 0) = 0 ORDER BY i.name");
        $st->bind_param('i', $d);
        $st->execute();
        $linked = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        // Posibleng tugma: serial ng item na nakasulat sa text ng desktop (hindi kusang ili-link)
        $st = $conn->prepare("SELECT CONCAT_WS(' ', cpu, ram, rom_w_serial, motherboard, monitor_w_serial, avr, mouse, keyboard) txt FROM desktop_tb WHERE desktop_id = ?");
        $st->bind_param('i', $d);
        $st->execute();
        $txt = strtoupper((string) ($st->get_result()->fetch_row()[0] ?? ''));
        $st->close();
        $suggest = [];
        if ($txt !== '') {
            $res = $conn->query("SELECT i.item_id, $L label, i.serial_number, i.quantity, i.parent_desktop_id,
                                        (SELECT COUNT(*) FROM transaction_tb x WHERE x.item_id = i.item_id AND x.action IN ('issued','borrowed')) open_n
                                 FROM item_tb i WHERE IFNULL(i.is_archived, 0) = 0 AND CHAR_LENGTH(TRIM(IFNULL(i.serial_number, ''))) >= 5
                                   AND UPPER(TRIM(i.serial_number)) NOT IN ('N/A', 'NA', 'NONE')
                                   AND IFNULL(i.parent_desktop_id, 0) <> " . $d);
            while ($res && $r = $res->fetch_assoc()) {
                if (strpos($txt, strtoupper(trim($r['serial_number']))) === false) continue;
                $r['can_link'] = ((int) $r['quantity'] === 1 && (int) $r['open_n'] === 0) ? 1 : 0;
                $suggest[] = $r;
            }
        }
        asset_json(['success' => true, 'linked' => asset_utf8($linked), 'suggest' => asset_utf8($suggest)]);

    /* ---------------------------------------------------------------- */
    case 'asset_type_mode':
        asset_need_post();
        perm_require($conn, 'assets.audit', true);
        $tid = (int) asset_post('type_id');
        $mode = asset_post('mode');
        if (!in_array($mode, ['asset', 'consumable'], true) || $tid <= 0) asset_json(['success' => false, 'message' => 'Invalid value.'], 422);
        $st = $conn->prepare('UPDATE item_type SET tracking_mode = ? WHERE type_id = ?');
        $st->bind_param('si', $mode, $tid);
        $st->execute();
        if (function_exists('log_activity')) log_activity('update', 'inventory', "set tracking of item type #$tid to $mode", ['type_id' => $tid, 'mode' => $mode]);
        asset_json(['success' => true, 'message' => 'Saved.']);

    /* ================================================================
     *  PHYSICAL AUDIT
     * ================================================================ */
    case 'asset_audit_list':
        perm_require($conn, 'assets.audit', true);
        $rows = $conn->query("SELECT a.*, l.area, t.type_name, u.fullname created_name,
                                     (SELECT COUNT(*) FROM asset_audit_scan_tb s WHERE s.audit_id = a.audit_id) scans
                              FROM asset_audit_tb a
                              LEFT JOIN desktop_area_tb l ON l.desktop_area_id = a.location_id
                              LEFT JOIN item_type t ON t.type_id = a.type_id
                              LEFT JOIN user_tb u ON u.user_id = a.created_by
                              ORDER BY a.status = 'open' DESC, a.audit_id DESC LIMIT 100")->fetch_all(MYSQLI_ASSOC);
        asset_json(['success' => true, 'rows' => asset_utf8($rows)]);

    case 'asset_audit_start':
        asset_need_post();
        perm_require($conn, 'assets.audit', true);
        $title = mb_substr(asset_post('title'), 0, 150);
        $loc   = (int) asset_post('location_id') ?: null;
        $type  = (int) asset_post('type_id') ?: null;
        $wd    = asset_post('with_desktops') === '1' ? 1 : 0;
        if ($title === '') $title = 'Audit ' . date('m-d-Y');
        $st = $conn->prepare('INSERT INTO asset_audit_tb (title, location_id, type_id, with_desktops, created_by) VALUES (?, ?, ?, ?, ?)');
        $st->bind_param('siiii', $title, $loc, $type, $wd, $uid);
        $st->execute();
        $aid = (int) $st->insert_id;
        if (function_exists('log_activity')) log_activity('create', 'inventory', "started asset audit \"$title\" (#$aid)", ['audit_id' => $aid]);
        asset_json(['success' => true, 'audit_id' => $aid]);

    case 'asset_audit_get':
        perm_require($conn, 'assets.audit', true);
        $aid = (int) ($_GET['audit_id'] ?? 0);
        $a = asset_audit_row($conn, $aid);
        if (!$a) asset_json(['success' => false, 'message' => 'Audit not found.'], 404);
        asset_json(['success' => true, 'audit' => asset_utf8($a)] + asset_audit_lists($conn, $a));

    case 'asset_audit_scan':
        asset_need_post();
        perm_require($conn, 'assets.audit', true);
        $aid = (int) asset_post('audit_id');
        $a = asset_audit_row($conn, $aid);
        if (!$a || $a['status'] !== 'open') asset_json(['success' => false, 'message' => 'This audit is closed.'], 422);
        $code = mb_substr(asset_post('code'), 0, 255);
        $pick = (int) asset_post('pick_item_id');
        $setLoc = asset_post('set_location') === '1' && $a['location_id'];
        if ($code === '' && !$pick) asset_json(['success' => false, 'message' => 'Scan or type a code.'], 422);
        asset_json(asset_audit_scan($conn, $a, $code, $pick, (bool) $setLoc, $uid));

    case 'asset_audit_undo':
        asset_need_post();
        perm_require($conn, 'assets.audit', true);
        $aid = (int) asset_post('audit_id');
        $sid = (int) asset_post('scan_id');
        $st = $conn->prepare("DELETE s FROM asset_audit_scan_tb s JOIN asset_audit_tb a ON a.audit_id = s.audit_id AND a.status = 'open' WHERE s.scan_id = ? AND s.audit_id = ?");
        $st->bind_param('ii', $sid, $aid);
        $st->execute();
        asset_json(['success' => $st->affected_rows > 0, 'message' => $st->affected_rows > 0 ? 'Scan removed.' : 'Could not remove.']);

    case 'asset_audit_finish':
        asset_need_post();
        perm_require($conn, 'assets.audit', true);
        $aid = (int) asset_post('audit_id');
        $a = asset_audit_row($conn, $aid);
        if (!$a || $a['status'] !== 'open') asset_json(['success' => false, 'message' => 'This audit is already closed.'], 422);
        $lists = asset_audit_lists($conn, $a);
        $allowed = array_flip(array_map(static fn($r) => (int) $r['item_id'], $lists['missing']));
        $mark = array_values(array_filter(asset_ids('missing_ids'), static fn($id) => isset($allowed[$id])));
        $note = mb_substr(asset_post('note'), 0, 1000);
        $conn->begin_transaction();
        try {
            if ($mark) {
                asset_ctx($conn, 'Not found in audit "' . $a['title'] . '"' . ($note !== '' ? " — $note" : ''));
                $st = $conn->prepare("UPDATE item_tb SET lifecycle = 'missing' WHERE item_id = ? AND IFNULL(lifecycle, '') <> 'missing'");
                foreach ($mark as $id) { $st->bind_param('i', $id); $st->execute(); }
                asset_ctx($conn);
            }
            $st = $conn->prepare("UPDATE asset_audit_tb SET status = 'closed', closed_by = ?, closed_at = NOW(), note = NULLIF(?, '') WHERE audit_id = ?");
            $st->bind_param('isi', $uid, $note, $aid);
            $st->execute();
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            asset_ctx($conn);
            asset_json(['success' => false, 'message' => 'Could not close the audit. Please try again.'], 500);
        }
        if (function_exists('log_activity')) {
            log_activity('update', 'inventory', 'closed asset audit "' . $a['title'] . "\" (#$aid): " . count($lists['found']) . ' found, '
                . count($lists['missing']) . ' not found, ' . count($mark) . ' marked missing', ['audit_id' => $aid, 'marked_missing' => $mark]);
        }
        asset_json(['success' => true, 'message' => 'Audit closed.' . ($mark ? ' ' . count($mark) . ' item(s) marked as Missing.' : '')]);

    /* ================================================================
     *  DATA CHECK
     * ================================================================ */
    case 'asset_check':
        perm_require($conn, 'assets.audit', true);
        asset_json(['success' => true, 'checks' => asset_utf8(asset_data_checks($conn))]);
}
asset_json(['success' => false, 'message' => 'Unknown action.'], 404);


/* ============================================================================
 *  MGA HELPER NG AUDIT AT DATA CHECK
 * ============================================================================ */

/* Isang audit (o null) */
function asset_audit_row(mysqli $conn, int $aid): ?array
{
    $st = $conn->prepare('SELECT a.*, l.area, t.type_name FROM asset_audit_tb a
                          LEFT JOIN desktop_area_tb l ON l.desktop_area_id = a.location_id
                          LEFT JOIN item_type t ON t.type_id = a.type_id WHERE a.audit_id = ?');
    $st->bind_param('i', $aid);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    return $r ?: null;
}

/*
 *  Inaasahang items ng audit: hindi archived, hindi consumable, hindi
 *  retired / disposed; ayon sa location at type ng audit.
 */
function asset_audit_expected_sql(array $a): string
{
    $w = ["IFNULL(i.is_archived, 0) = 0", asset_tracking_sql() . " <> 'consumable'", asset_state_sql() . " NOT IN ('retired', 'disposed', 'consumed', 'archived')"];
    if ($a['location_id']) $w[] = 'i.location_id = ' . (int) $a['location_id'];
    if ($a['type_id'])     $w[] = 'i.type_id = ' . (int) $a['type_id'];
    return "SELECT i.item_id, i.item_code, i.name, i.brand, i.model, i.serial_number, " . asset_state_sql() . " state,
                   ahu.fullname holder, aloc.area location
            FROM item_tb i LEFT JOIN item_type t ON t.type_id = i.type_id " . asset_base_joins() . '
            WHERE ' . implode(' AND ', $w);
}

/* found / missing / unexpected (+ desktops) ng isang audit */
function asset_audit_lists(mysqli $conn, array $a): array
{
    $aid = (int) $a['audit_id'];
    $expected = [];
    foreach ($conn->query(asset_audit_expected_sql($a) . ' ORDER BY i.name, i.item_code') as $r) $expected[(int) $r['item_id']] = $r;
    $scans = $conn->query("SELECT s.*, i.item_code, i.name, i.brand, i.model, i.serial_number, " . asset_desktop_label_sql('d') . " desktop_label,
                                  u.fullname scanned_name
                           FROM asset_audit_scan_tb s
                           LEFT JOIN item_tb i ON i.item_id = s.item_id
                           LEFT JOIN desktop_tb d ON d.desktop_id = s.desktop_id
                           LEFT JOIN user_tb u ON u.user_id = s.scanned_by
                           WHERE s.audit_id = $aid ORDER BY s.scan_id DESC")->fetch_all(MYSQLI_ASSOC);
    $scannedItem = [];
    $scannedDesk = [];
    foreach ($scans as $s) {
        if ($s['item_id'])    $scannedItem[(int) $s['item_id']] = true;
        if ($s['desktop_id']) $scannedDesk[(int) $s['desktop_id']] = true;
    }
    $missing = array_values(array_filter($expected, static fn($r) => !isset($scannedItem[(int) $r['item_id']])));
    $found   = array_values(array_filter($expected, static fn($r) => isset($scannedItem[(int) $r['item_id']])));

    $deskMissing = [];
    $deskTotal = 0;
    if ((int) $a['with_desktops'] === 1 && !$a['type_id']) {
        $w = $a['location_id'] ? 'WHERE d.desktop_area_id = ' . (int) $a['location_id'] : '';
        foreach ($conn->query('SELECT d.desktop_id, ' . asset_desktop_label_sql('d') . " label FROM desktop_tb d $w ORDER BY d.tag_number") as $r) {
            $deskTotal++;
            if (!isset($scannedDesk[(int) $r['desktop_id']])) $deskMissing[] = $r;
        }
    }
    return [
        'expected_n'   => count($expected) + $deskTotal,
        'found'        => asset_utf8($found),
        'missing'      => asset_utf8($missing),
        'desk_missing' => asset_utf8($deskMissing),
        'scans'        => asset_utf8($scans),
    ];
}

/*
 *  Isang scan. Tinatanggap: URL ng QR (item_view.php?id=N / desktop_view.php?id=N),
 *  Code, Serial No., Tag No. o Computer name. Kapag marami ang tugma, ibinabalik
 *  ang listahan para pumili (choices).
 */
function asset_audit_scan(mysqli $conn, array $a, string $code, int $pick, bool $setLoc, int $uid): array
{
    $aid = (int) $a['audit_id'];
    $itemId = $pick;
    $deskId = 0;
    if (!$itemId) {
        if (preg_match('~item_view\.php\?(?:.*&)?id=(\d+)~i', $code, $m))        $itemId = (int) $m[1];
        elseif (preg_match('~desktop_view\.php\?(?:.*&)?id=(\d+)~i', $code, $m)) $deskId = (int) $m[1];
        else {
            $L = asset_item_label_sql('i');
            $st = $conn->prepare("SELECT i.item_id, $L label, i.is_archived FROM item_tb i
                                  WHERE (i.item_code = ? AND i.item_code NOT IN ('N/A', '')) OR (i.serial_number = ? AND TRIM(IFNULL(i.serial_number, '')) NOT IN ('', 'N/A'))
                                  ORDER BY i.is_archived, i.item_id LIMIT 20");
            $st->bind_param('ss', $code, $code);
            $st->execute();
            $m = $st->get_result()->fetch_all(MYSQLI_ASSOC);
            $st->close();
            if (count($m) > 1) return ['success' => true, 'choices' => asset_utf8($m), 'message' => 'More than one item has this code. Pick the right one.'];
            if (count($m) === 1) $itemId = (int) $m[0]['item_id'];
            else {
                $st = $conn->prepare("SELECT desktop_id FROM desktop_tb WHERE (tag_number = ? OR computer_name = ?) AND ? <> '' LIMIT 2");
                $st->bind_param('sss', $code, $code, $code);
                $st->execute();
                $dm = $st->get_result()->fetch_all();
                $st->close();
                if (count($dm) === 1) $deskId = (int) $dm[0][0];
            }
        }
    }

    if ($deskId) {
        $d = $conn->query('SELECT desktop_id, ' . asset_desktop_label_sql('desktop_tb') . ' label, desktop_area_id FROM desktop_tb WHERE desktop_id = ' . $deskId)->fetch_assoc();
        if (!$d) return ['success' => false, 'message' => 'Desktop not found.'];
        $result = ($a['location_id'] && (int) $d['desktop_area_id'] !== (int) $a['location_id']) ? 'moved' : 'found';
        $st = $conn->prepare('INSERT IGNORE INTO asset_audit_scan_tb (audit_id, desktop_id, result, scanned_by) VALUES (?, ?, ?, ?)');
        $st->bind_param('iisi', $aid, $deskId, $result, $uid);
        $st->execute();
        if ($st->affected_rows === 0) return ['success' => true, 'already' => true, 'message' => 'Already scanned: ' . $d['label']];
        if ($result === 'moved' && $setLoc) {
            asset_ctx($conn, 'Location set during audit "' . $a['title'] . '"');
            $conn->query('UPDATE desktop_tb SET desktop_area_id = ' . (int) $a['location_id'] . ' WHERE desktop_id = ' . $deskId);
            asset_ctx($conn);
            $conn->query("UPDATE asset_audit_scan_tb SET result = 'found', note = 'Area updated' WHERE audit_id = $aid AND desktop_id = $deskId");
            $result = 'found';
            $d['label'] .= ' (area set to ' . $a['area'] . ')';
        }
        asset_audit_log_found($conn, null, $deskId, $d['label'], $a);
        return ['success' => true, 'result' => $result, 'label' => asset_utf8($d['label']), 'kind' => 'desktop',
                'message' => ($result === 'moved' ? 'Found (different area): ' : 'Found: ') . asset_utf8($d['label'])];
    }

    if (!$itemId) return ['success' => false, 'message' => 'No item or desktop matches "' . $code . '".'];
    $st = $conn->prepare('SELECT i.*, ' . asset_item_label_sql('i') . ' label FROM item_tb i WHERE i.item_id = ?');
    $st->bind_param('i', $itemId);
    $st->execute();
    $it = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$it) return ['success' => false, 'message' => 'Item not found.'];

    $exp = $conn->query(asset_audit_expected_sql($a) . ' AND i.item_id = ' . $itemId)->num_rows > 0;
    $result = $exp ? 'found' : (($a['location_id'] && (int) ($it['location_id'] ?? 0) !== (int) $a['location_id']) ? 'moved' : 'unexpected');
    if ((int) $it['is_archived'] === 1) $result = 'unexpected';
    $st = $conn->prepare('INSERT IGNORE INTO asset_audit_scan_tb (audit_id, item_id, result, scanned_by) VALUES (?, ?, ?, ?)');
    $st->bind_param('iisi', $aid, $itemId, $result, $uid);
    $st->execute();
    if ($st->affected_rows === 0) return ['success' => true, 'already' => true, 'message' => 'Already scanned: ' . asset_utf8($it['label'])];
    $st->close();

    $notes = [];
    $sets = [];
    if ($result === 'moved' && $setLoc) { $sets[] = 'location_id = ' . (int) $a['location_id']; $notes[] = 'location set to ' . $a['area']; }
    if (($it['lifecycle'] ?? '') === 'missing') { $sets[] = 'lifecycle = NULL'; $notes[] = 'no longer Missing'; }
    if ($sets) {
        asset_ctx($conn, 'Found in audit "' . $a['title'] . '"');
        $conn->query('UPDATE item_tb SET ' . implode(', ', $sets) . ' WHERE item_id = ' . $itemId);
        asset_ctx($conn);
        if ($result === 'moved' && $setLoc) $conn->query("UPDATE asset_audit_scan_tb SET result = 'found', note = 'Location updated' WHERE audit_id = $aid AND item_id = $itemId");
    }
    asset_audit_log_found($conn, $itemId, null, $it['label'], $a);
    $msg = ['found' => 'Found: ', 'moved' => 'Found, but recorded at another location: ', 'unexpected' => 'Not on this audit list: '][$result] . $it['label'];
    return ['success' => true, 'result' => $result, 'label' => asset_utf8($it['label']), 'kind' => 'item',
            'message' => asset_utf8($msg . ($notes ? ' (' . implode(', ', $notes) . ')' : ''))];
}

/* "Found in audit" sa history (dagdag lang) */
function asset_audit_log_found(mysqli $conn, ?int $itemId, ?int $deskId, string $label, array $a): void
{
    $st = $conn->prepare("INSERT INTO asset_move_tb (item_id, desktop_id, action, to_val, item_label, ref_type, ref_id, req_id, by_user_id, happened_at)
                          VALUES (?, ?, 'audit_found', ?, ?, 'audit', ?, @itsm_req, @itsm_uid, NOW())");
    $title = mb_substr((string) $a['title'], 0, 255);
    $aid = (int) $a['audit_id'];
    $st->bind_param('iissi', $itemId, $deskId, $title, $label, $aid);
    $st->execute();
    $st->close();
}

/*
 *  DATA CHECK: mga record na dapat ayusin.
 *  OUTPUT: [ ['key','level' (error|warn|info),'title','hint','rows' => [ [id, kind, label, detail] ]] ]
 */
function asset_data_checks(mysqli $conn): array
{
    $L = asset_item_label_sql('i');
    $base = 'FROM item_tb i LEFT JOIN item_type t ON t.type_id = i.type_id ' . asset_base_joins() . ' WHERE IFNULL(i.is_archived, 0) = 0';
    $state = asset_state_sql();
    $tm = asset_tracking_sql();
    $hasSerial = "UPPER(REPLACE(TRIM(IFNULL(i.serial_number, '')), '\\\\', '/')) NOT IN ('', 'N/A', 'NA', '-', 'NONE', '0')";
    $rows = static function (string $sql) use ($conn): array {
        $out = [];
        $res = $conn->query($sql);
        while ($res && $r = $res->fetch_assoc()) $out[] = $r;
        return $out;
    };
    $checks = [];
    $add = static function (string $key, string $level, string $title, string $hint, array $rows) use (&$checks): void {
        $checks[] = ['key' => $key, 'level' => $level, 'title' => $title, 'hint' => $hint, 'rows' => $rows];
    };

    $add('unknown', 'error', 'Quantity 0 but no one holds it',
        'There is no issue record and it is not in a desktop. Find it, then mark it Missing, or fix the stock with Edit.',
        $rows("SELECT i.item_id id, 'item' kind, $L label, CONCAT('Last change: ', DATE_FORMAT(i.updated_at, '%m-%d-%Y')) detail $base AND $state = 'unknown' ORDER BY i.name"));

    $add('inactive_holder', 'error', 'Held by a disabled account (resigned / inactive)',
        'Collect these items or reissue them to another user.',
        $rows("SELECT i.item_id id, 'item' kind, $L label, CONCAT(u.fullname, ' · since ', DATE_FORMAT(x.action_date, '%m-%d-%Y')) detail
               FROM transaction_tb x JOIN item_tb i ON i.item_id = x.item_id JOIN user_tb u ON u.user_id = x.user_id
               LEFT JOIN item_type t ON t.type_id = i.type_id
               WHERE x.action IN ('issued', 'borrowed') AND IFNULL(u.is_active, 1) = 0 AND $tm <> 'consumable' AND IFNULL(i.is_archived, 0) = 0
               ORDER BY u.fullname"));

    $add('multi_holder', 'error', 'One serial number, more than one holder',
        'A unit with a serial number can only be with one person. Return the wrong issuance.',
        $rows("SELECT i.item_id id, 'item' kind, $L label, CONCAT(ah.open_n, ' open issuances') detail $base
               AND $hasSerial AND $tm <> 'consumable' AND IFNULL(ah.open_n, 0) > 1"));

    $add('stock_mismatch', 'warn', 'Serial unit is both in stock and issued',
        'Quantity plus issued is more than 1 for a unit with a serial number. Check the stock (Edit) or the issuance.',
        $rows("SELECT i.item_id id, 'item' kind, $L label, CONCAT('In stock ', i.quantity, ' + issued ', IFNULL(ah.open_qty, 0)) detail $base
               AND $hasSerial AND $tm <> 'consumable' AND i.quantity + IFNULL(ah.open_qty, 0) > 1"));

    $add('repair_long', 'warn', 'In repair for more than 30 days',
        'Follow up with the repair shop or mark it Retired / Disposed.',
        $rows("SELECT i.item_id id, 'item' kind, $L label, CONCAT('Since ', DATE_FORMAT(rp.since, '%m-%d-%Y')) detail
               FROM item_tb i LEFT JOIN item_type t ON t.type_id = i.type_id
               JOIN (SELECT item_id, MAX(happened_at) since FROM asset_move_tb WHERE action = 'lifecycle' AND to_val = 'repair' GROUP BY item_id) rp
                 ON rp.item_id = i.item_id
               WHERE IFNULL(i.is_archived, 0) = 0 AND i.lifecycle = 'repair' AND rp.since < NOW() - INTERVAL 30 DAY
               ORDER BY rp.since"));

    $add('missing', 'warn', 'Marked as Missing',
        'Still not found. Scan them in an audit when found, or mark them Disposed.',
        $rows("SELECT i.item_id id, 'item' kind, $L label, IFNULL(ahu.fullname, IFNULL(aloc.area, '')) detail $base AND i.lifecycle = 'missing' ORDER BY i.name"));

    $add('dup_serial', 'warn', 'Same serial number on more than one item',
        'Usually a double entry. Archive the extra record.',
        $rows("SELECT i.item_id id, 'item' kind, $L label, CONCAT('Serial ', i.serial_number) detail $base AND $hasSerial
               AND i.serial_number IN (SELECT serial_number FROM item_tb WHERE IFNULL(is_archived, 0) = 0 GROUP BY serial_number HAVING COUNT(*) > 1)
               ORDER BY i.serial_number"));

    $add('dup_code', 'warn', 'Same item code on more than one item',
        'The code should be unique so a scan finds one item.',
        $rows("SELECT i.item_id id, 'item' kind, $L label, CONCAT('Code ', i.item_code) detail $base AND i.item_code NOT IN ('N/A', '')
               AND i.item_code IN (SELECT item_code FROM item_tb WHERE IFNULL(is_archived, 0) = 0 GROUP BY item_code HAVING COUNT(*) > 1)
               ORDER BY i.item_code"));

    $add('no_code', 'info', 'No item code',
        'Give each item a code so it can be found by scanning or typing.',
        $rows("SELECT i.item_id id, 'item' kind, $L label, '' detail $base AND i.item_code IN ('N/A', '') ORDER BY i.name"));

    $add('no_qr', 'info', 'No QR code yet',
        'Use Generate QR on the Assets page, then print the stickers.',
        $rows("SELECT i.item_id id, 'item' kind, $L label, '' detail $base AND $tm <> 'consumable'
               AND NOT EXISTS (SELECT 1 FROM qr_tb q WHERE q.item_id = i.item_id) ORDER BY i.name"));

    $add('desk_inactive', 'error', 'Desktop assigned to a disabled account',
        'Reassign or unassign these desktops.',
        $rows("SELECT d.desktop_id id, 'desktop' kind, " . asset_desktop_label_sql('d') . " label, u.fullname detail
               FROM user_desktop_tb ud JOIN desktop_tb d ON d.desktop_id = ud.desktop_id JOIN user_tb u ON u.user_id = ud.user_id
               WHERE IFNULL(u.is_active, 1) = 0 ORDER BY u.fullname"));

    $add('desk_unassigned', 'info', 'Desktop with no user',
        'Spare or shared PCs are fine; otherwise assign the user.',
        $rows("SELECT d.desktop_id id, 'desktop' kind, " . asset_desktop_label_sql('d') . " label, IFNULL(a.area, '') detail
               FROM desktop_tb d LEFT JOIN desktop_area_tb a ON a.desktop_area_id = d.desktop_area_id
               WHERE NOT EXISTS (SELECT 1 FROM user_desktop_tb ud WHERE ud.desktop_id = d.desktop_id) ORDER BY d.tag_number"));
    return $checks;
}
