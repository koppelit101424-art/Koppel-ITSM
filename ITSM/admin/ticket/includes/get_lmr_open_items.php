<?php
/*
 * ============================================================================
 *  GET LMR OPEN ITEMS (AJAX, basa lang) - para sa Issue pop-up ng Assets
 * ============================================================================
 *  ANO ITO : Mga IT LMR item ng isang user na Pending pa (hindi consumable,
 *            at may kulang pang ma-issue), para mapili sa
 *            "For IT LMR" ng Issue pop-up. Nauuna ang tugma sa item na
 *            ini-issue (parehong pangalan / description).
 *
 *  GAMIT   : GET ?ajax=get_lmr_open_items&user_id=12&item_id=90
 *            GET ?ajax=get_lmr_open_items&item_id=90   -> reserba lang
 *
 *  DATA    : request_tb, request_stock_tb (reserba), request_issue_tb
 *
 *  OUTPUT  : JSON { success, reserved_total, items: [{ id, lmr_no, item,
 *            description, quantity, issued, remaining, reserved_here,
 *            status, created, match (2 = parehong item+description,
 *            1 = parehong item, 0 = iba), suggested }] }
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/lmr_helpers.php';

if (empty($_SESSION['user_id'])) {
    lmr_json(['success' => false, 'message' => 'Your session has expired. Please log in again.'], 401);
}
lmr_stock_table($conn);

$userId = (int) ($_GET['user_id'] ?? 0);
$itemId = (int) ($_GET['item_id'] ?? 0);

// Ang asset na ini-issue
$asset = null;
if ($itemId > 0) {
    $st = $conn->prepare('SELECT name, description FROM item_tb WHERE item_id = ?');
    $st->bind_param('i', $itemId);
    $st->execute();
    $asset = $st->get_result()->fetch_assoc();
}

// Kabuuang reserba ng mga LMR sa asset na ito
$reservedTotal = 0;
if ($itemId > 0) {
    $st = $conn->prepare('SELECT COALESCE(SUM(quantity), 0) FROM request_stock_tb WHERE item_id = ?');
    $st->bind_param('i', $itemId);
    $st->execute();
    $reservedTotal = (int) $st->get_result()->fetch_row()[0];
}

$items = [];
if ($userId > 0) {
    $st = $conn->prepare('SELECT request_id FROM request_tb WHERE user_id = ?
                          AND LOWER(TRIM(status)) = \'pending\'');    // Pending lang
    $st->bind_param('i', $userId);
    $st->execute();
    $ids = array_map(static fn($r) => (int) $r[0], $st->get_result()->fetch_all());

    $aName = $asset ? mb_strtolower(trim(lmr_utf8((string) $asset['name']))) : '';
    $aDesc = $asset ? mb_strtolower(lmr_desc_norm($asset['description'])) : '';

    foreach ($ids ? lmr_rows($conn, $ids) : [] as $r) {
        $r = lmr_utf8($r);
        $remaining = (int) $r['quantity'] - (int) $r['issued_qty'];
        if ($remaining <= 0) {
            continue;                                   // buo nang na-issue
        }
        if (lmr_is_consumable($conn, $r['item'])) {
            continue;                                   // consumable (hal. ink): hindi dito ini-issue
        }
        $name  = mb_strtolower(trim((string) $r['item']));
        $match = 0;
        if ($aName !== '' && $name === $aName) {
            $match = mb_strtolower(lmr_desc_norm($r['description'])) === $aDesc ? 2 : 1;
        }
        $items[] = [
            'id'            => (int) $r['request_id'],
            'lmr_no'        => (string) $r['lmr_no'],
            'item'          => (string) $r['item'],
            'description'   => (string) $r['description'],
            'quantity'      => (int) $r['quantity'],
            'issued'        => (int) $r['issued_qty'],
            'remaining'     => $remaining,
            'reserved_here' => $itemId > 0 ? lmr_reserved_on($conn, (int) $r['request_id'], $itemId) : 0,
            'status'        => lmr_status_label($r['status']),
            'created'       => lmr_date($r['date_created']),
            'match'         => $match,
        ];
    }
    // Tugma muna (item+desc, item), tapos may reserba, tapos pinakaluma
    usort($items, static fn($a, $b) => [$b['match'], $b['reserved_here'], $a['id']] <=> [$a['match'], $a['reserved_here'], $b['id']]);
}

// Imungkahi lang kapag malinaw: tugma ang pangalan, at ito lang ang pinakamahusay
$suggested = 0;
if ($items && $items[0]['match'] > 0
    && (count($items) === 1 || [$items[0]['match'], $items[0]['reserved_here']] !== [$items[1]['match'], $items[1]['reserved_here']])) {
    $suggested = $items[0]['id'];
}

lmr_json([
    'success'        => true,
    'reserved_total' => $reservedTotal,
    'suggested'      => $suggested,
    'items'          => $items,
]);
