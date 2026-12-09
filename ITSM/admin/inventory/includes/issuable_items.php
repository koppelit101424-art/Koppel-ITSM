<?php
/*
 * ============================================================================
 *  ISSUABLE ITEMS (para sa Issue / Borrow Items pop-up)
 * ============================================================================
 *  ANO ITO : 1. Mga item na puwedeng ibigay: may stock (qty > 0), o 0 ang
 *               stock pero may reserba para sa isang IT LMR (ibibigay sa
 *               LMR na iyon, gaya ng dating isahang Issue).
 *            2. Kapag may user_id: ang mga bukas niyang IT LMR (Pending,
 *               may natitira pang ibibigay) at ang reserba ng bawat LMR sa
 *               bawat item.
 *
 *  GAMIT   : GET index.php?ajax=issuable_items              -> items lang
 *            GET index.php?ajax=issuable_items&user_id=5    -> items + IT LMR ng user
 *
 *  DATA    : item_tb (+ item_group_tb kapag naka-migrate), request_stock_tb,
 *            request_tb (lmr_helpers.php)
 *
 *  OUTPUT  : JSON { success, items: [ {item_id, code, name, group, brand, model,
 *                   serial, qty, reserved, type} ],
 *                   lmr: [ {id, lmr_no, item, description, remaining, status} ],
 *                   reserved: { "<request_id>": { "<item_id>": qty } } }
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/../../ticket/includes/lmr_helpers.php';
require_once __DIR__ . '/item_groups.php';

if (!isset($_SESSION['user_id'])) {                      // (auth.php ang nagla-login check)
    lmr_json(['success' => false, 'message' => 'Your session has expired. Please log in again.'], 401);
}
lmr_stock_table($conn);

$grp = item_groups_ready($conn);
// ASSET LEDGER: hindi kasama ang Archived at may status (Repair / Missing / Retired / Disposed)
require_once __DIR__ . '/asset_ledger.php';
$assetOn    = asset_ready($conn);
$assetWhere = $assetOn ? " AND IFNULL(i.is_archived, 0) = 0 AND i.lifecycle IS NULL AND i.condition_id <> 4" : '';
// Huling may hawak (hal. "Lester Delesmo (returned 11-20-2026)"): kusang ipinapakita sa Issue pop-up
$assetPrev  = $assetOn ? ", (SELECT CONCAT(m.user_label, ' (returned ', DATE_FORMAT(m.happened_at, '%m-%d-%Y'), ')') FROM asset_move_tb m
                            WHERE m.item_id = i.item_id AND m.action = 'returned' AND m.user_label IS NOT NULL
                            ORDER BY m.happened_at DESC, m.move_id DESC LIMIT 1) prev_holder" : ", NULL prev_holder";
$sql = 'SELECT i.item_id, i.item_code, i.name, i.brand, i.model, i.serial_number, i.quantity, t.type_name,
               COALESCE(r.reserved, 0) reserved' . ($grp ? ', g.group_name' : ", NULL group_name") . $assetPrev . '
          FROM item_tb i
          LEFT JOIN item_type t ON t.type_id = i.type_id
          LEFT JOIN (SELECT item_id, SUM(quantity) reserved FROM request_stock_tb GROUP BY item_id) r ON r.item_id = i.item_id'
     . ($grp ? ' LEFT JOIN item_group_tb g ON g.group_id = i.group_id' : '') . '
         WHERE (i.quantity > 0 OR COALESCE(r.reserved, 0) > 0)' . $assetWhere . '
         ORDER BY i.name, i.brand, i.model, i.item_id';
$items = [];
foreach ($conn->query($sql)->fetch_all(MYSQLI_ASSOC) as $r) {
    $r = lmr_utf8($r);
    $items[] = [
        'item_id'  => (int) $r['item_id'],
        'code'     => (string) $r['item_code'],
        'name'     => (string) $r['name'],
        'group'    => (string) ($r['group_name'] ?? ''),
        'brand'    => (string) $r['brand'],
        'model'    => (string) $r['model'],
        'serial'   => (string) $r['serial_number'],
        'qty'      => (int) $r['quantity'],
        'reserved' => (int) $r['reserved'],
        'type'     => (string) $r['type_name'],
        'prev'     => (string) ($r['prev_holder'] ?? ''),
    ];
}

$lmr = [];
$reserved = [];
$userId = (int) ($_GET['user_id'] ?? 0);
if ($userId > 0) {
    $st = $conn->prepare("SELECT request_id FROM request_tb WHERE user_id = ? AND LOWER(TRIM(status)) = 'pending'");
    $st->bind_param('i', $userId);
    $st->execute();
    $ids = array_map(static fn($r) => (int) $r[0], $st->get_result()->fetch_all());
    foreach ($ids ? lmr_rows($conn, $ids) : [] as $r) {
        $r = lmr_utf8($r);
        $remaining = (int) $r['quantity'] - (int) $r['issued_qty'];
        if ($remaining <= 0 || lmr_is_consumable($conn, $r['item'])) continue;   // pareho ng get_lmr_open_items
        $lmr[] = [
            'id'          => (int) $r['request_id'],
            'lmr_no'      => (string) $r['lmr_no'],
            'item'        => (string) $r['item'],
            'description' => (string) $r['description'],
            'quantity'    => (int) $r['quantity'],
            'remaining'   => $remaining,
            'status'      => lmr_status_label($r['status']),
        ];
    }
    if ($lmr) {
        $list = implode(',', array_map(static fn($x) => (int) $x['id'], $lmr));
        foreach ($conn->query("SELECT request_id, item_id, SUM(quantity) q FROM request_stock_tb WHERE request_id IN ($list) GROUP BY request_id, item_id") as $r) {
            $reserved[(string) $r['request_id']][(string) $r['item_id']] = (int) $r['q'];
        }
    }
}

lmr_json(['success' => true, 'items' => $items, 'lmr' => $lmr, 'reserved' => (object) $reserved]);
