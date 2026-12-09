<?php
/*
 * ============================================================================
 *  ASSETS PAGE HEADER
 * ============================================================================
 *  ANO ITO : Itaas ng All Assets page (hindi ang table):
 *              1. Header: icon, title, maikling paliwanag
 *              2. Stat cards (click = quick filter ayon sa status):
 *                 All items · In stock · In use · Consumables · Low stock
 *              3. Type chips (Devices, Peripherals, ...) na may bilang
 *              4. Mga naka-apply na filter bilang chip (× para tanggalin) + Clear all
 *  GAMIT   : include __DIR__ . '/includes/assets_header.php';  (sa all_assets.php,
 *            pagkatapos ng inv_sql.php)
 *  DATA    : item_tb, item_type, item_condition_tb, system_settings.low_stock_threshold
 *            Filter: GET item, brand, type, status (stock|use|consumed|low),
 *                    condition, date_from, date_to  (binabasa ng inv_sql.php)
 *  OUTPUT  : HTML lang. CSS: assets/css/assets_page.css
 * ============================================================================
 */
$ahH = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$ahLow = (int) ($conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'low_stock_threshold'")->fetch_row()[0] ?? 5);
$ahC = $conn->query("SELECT COUNT(*) AS total,
                            COALESCE(SUM(i.quantity > 0), 0) AS stock,
                            COALESCE(SUM(i.quantity = 0 AND i.type_id <> 8), 0) AS inuse,
                            COALESCE(SUM(i.type_id = 8), 0) AS consumed,
                            COALESCE(SUM(i.quantity > 0 AND i.quantity <= $ahLow), 0) AS low
                     FROM item_tb i LEFT JOIN item_type t ON t.type_id = i.type_id
                     WHERE 1=1" . ($kindSql ?? ''))->fetch_assoc();
// ASSET LEDGER (asset_ledger.php): bilang ayon sa bagong status; hindi kasama ang Archived
if (!empty($assetOn)) {
    $ahC = $conn->query("SELECT COUNT(*) AS total,
                                COALESCE(SUM(st = 'stock'), 0) AS stock,
                                COALESCE(SUM(st IN ('deployed', 'borrowed', 'installed')), 0) AS inuse,
                                COALESCE(SUM(tm = 'consumable'), 0) AS consumed,
                                COALESCE(SUM(quantity > 0 AND quantity <= $ahLow), 0) AS low,
                                COALESCE(SUM(st IN ('repair', 'missing', 'unknown')), 0) AS attention,
                                COALESCE(SUM(st = 'consumed'), 0) AS used
                         FROM (SELECT " . asset_state_sql() . " AS st, " . asset_tracking_sql() . " AS tm, i.quantity
                               FROM item_tb i LEFT JOIN item_type t ON t.type_id = i.type_id " . asset_base_joins() . "
                               WHERE IFNULL(i.is_archived, 0) = 0" . ($kindSql ?? '') . ") x")->fetch_assoc();
    $ahArchived = (int) $conn->query('SELECT COUNT(*) FROM item_tb i LEFT JOIN item_type t ON t.type_id = i.type_id
                                      WHERE i.is_archived = 1' . ($kindSql ?? ''))->fetch_row()[0];
}
$ahTypes = $conn->query('SELECT t.type_id, t.type_name, COUNT(i.item_id) AS n FROM item_type t
                         LEFT JOIN item_tb i ON i.type_id = t.type_id' . (!empty($assetOn) ? ' AND IFNULL(i.is_archived, 0) = 0' : '') . ($kindTypeWhere ?? '') . '
                         GROUP BY t.type_id, t.type_name ORDER BY n DESC, t.type_name')->fetch_all(MYSQLI_ASSOC);
$ahConds = [];
foreach ($conn->query('SELECT condition_id, condition_name FROM item_condition_tb') as $r) $ahConds[(int) $r['condition_id']] = $r['condition_name'];
$ahTypeNames = array_column($ahTypes, 'type_name', 'type_id');

// URL na may kasalukuyang filter, palit / tanggal ng ilan
$ahUrl = function (array $set = [], array $drop = []) {
    $q = ['page' => 'inventory/all_assets'];
    foreach (['kind', 'item', 'brand', 'type', 'status', 'condition', 'location', 'date_from', 'date_to'] as $k) {
        if (isset($_GET[$k]) && $_GET[$k] !== '' && !in_array($k, $drop, true)) $q[$k] = $_GET[$k];
    }
    foreach ($set as $k => $v) { if ($v === null || $v === '') unset($q[$k]); else $q[$k] = $v; }
    return '?' . http_build_query($q);
};

$ahStats = [
    ''         => ['All items',   $ahC['total'],    'fa-boxes-stacked',      'navy',  'Everything in the inventory'],
    'stock'    => ['In stock',    $ahC['stock'],    'fa-box-open',           'green', 'Quantity above zero'],
    'use'      => ['In use',      $ahC['inuse'],    'fa-user-check',         'blue',  'Issued / borrowed out'],
    'consumed' => ['Consumables', $ahC['consumed'], 'fa-recycle',            'amber', 'Supplies that get used up'],
    'low'      => ['Low stock',   $ahC['low'],      'fa-triangle-exclamation', 'red', "Quantity 1 to $ahLow"],
];
if (!empty($assetOn)) {
    $ahStats['use'][4]      = 'Deployed, borrowed or installed in a desktop';
    $ahStats['consumable']  = $ahStats['consumed'];
    unset($ahStats['consumed']);
    $ahStats['low'][3]      = 'amber';
    $ahStats['attention']   = ['Needs attention', $ahC['attention'], 'fa-circle-exclamation', 'red', 'In repair, missing, or quantity 0 with no one holding it'];
}
// TAB (inv_sql.php: $filterKind): Equipment -> walang Consumables card;
// Consumables -> In stock, Used up, Low stock lang
$ahKind = $filterKind ?? 'all';
if ($ahKind === 'equipment') {
    unset($ahStats['consumable'], $ahStats['consumed']);
    $ahStats[''][0] = 'All equipment';
    $ahStats[''][4] = 'Everything that is not used up';
} elseif ($ahKind === 'consumables') {
    $ahStats = [
        ''      => ['All consumables', $ahC['total'], 'fa-recycle', 'navy', 'Supplies that get used up: ink, cables, batteries ...'],
        'stock' => ['In stock', $ahC['stock'], 'fa-box-open', 'green', 'Quantity above zero'],
        'consumed' => ['Used up', $ahC['used'] ?? ((int) $ahC['total'] - (int) $ahC['stock']), 'fa-box', 'blue', 'Quantity 0: all given out or used'],
        'low'   => ['Low stock', $ahC['low'], 'fa-triangle-exclamation', 'amber', "Quantity 1 to $ahLow"],
    ];
}
// Bilang ng bawat tab (hindi kasama ang Archived)
$ahTrack = !empty($assetOn) ? asset_tracking_sql() : "IF(i.type_id = 8, 'consumable', 'asset')";
$ahTabN = $conn->query("SELECT COALESCE(SUM($ahTrack <> 'consumable'), 0) AS equipment, COALESCE(SUM($ahTrack = 'consumable'), 0) AS consumables
                        FROM item_tb i LEFT JOIN item_type t ON t.type_id = i.type_id"
                        . (!empty($assetOn) ? ' WHERE IFNULL(i.is_archived, 0) = 0' : ''))->fetch_assoc();
$ahStatusNow = (string) ($_GET['status'] ?? '');
$ahTypeNow   = (string) ($_GET['type'] ?? '');

// Mga naka-apply na filter (chips)
$ahChips = [];
if ($filterItem !== '')      $ahChips[] = ['Item',      $filterItem, 'item'];
if ($filterBrand !== '')     $ahChips[] = ['Brand',     $filterBrand, 'brand'];
if ($filterType !== '')      $ahChips[] = ['Type',      $ahTypeNames[(int) $filterType] ?? $filterType, 'type'];
if ($filterStatus !== '')    $ahChips[] = ['Status',    $ahStats[$filterStatus][0] ?? (!empty($assetOn) ? asset_state_label($filterStatus) : $filterStatus), 'status'];
if (!empty($assetOn) && ($filterLocation ?? '') !== '') {
    $ahLoc = $conn->prepare('SELECT area FROM desktop_area_tb WHERE desktop_area_id = ?');
    $ahLocId = (int) $filterLocation;
    $ahLoc->bind_param('i', $ahLocId);
    $ahLoc->execute();
    $ahChips[] = ['Location', (string) ($ahLoc->get_result()->fetch_row()[0] ?? $filterLocation), 'location'];
}
if ($filterCondition !== '') $ahChips[] = ['Condition', $ahConds[(int) $filterCondition] ?? $filterCondition, 'condition'];
if ($dateFrom !== '' && $dateTo !== '') $ahChips[] = ['Received', date('M d, Y', strtotime($dateFrom)) . ' – ' . date('M d, Y', strtotime($dateTo)), ['date_from', 'date_to']];
?>
<link rel="stylesheet" href="../assets/css/assets_page.css">

<div class="ap-head">
    <span class="ap-head-icon"><i class="fa-solid fa-boxes-stacked"></i></span>
    <div class="min-w-0">
        <h4 class="ap-title">Assets</h4>
        <div class="ap-sub">IT equipment, parts and supplies. Click a card or a type to filter the list.</div>
    </div>
</div>

<?php if ($ahKind !== 'all' || ($_GET['kind'] ?? '') === 'all'): ?>
<!-- TABS: Equipment | Consumables (inv_sql.php: kind) -->
<ul class="nav nav-tabs ap-kind-tabs" role="tablist" aria-label="Equipment or consumables">
    <?php foreach ([
        'equipment'   => ['Equipment',   'fa-desktop',  'Things that are kept and tracked one by one: devices, peripherals, parts ...'],
        'consumables' => ['Consumables', 'fa-recycle',  'Supplies that get used up: ink, cables, batteries ...'],
    ] as $kKey => [$kLabel, $kIcon, $kHint]): $on = $ahKind === $kKey; ?>
    <li class="nav-item" role="presentation">
        <a class="nav-link<?= $on ? ' active' : '' ?>" href="<?= $ahH($ahUrl(['kind' => $kKey], ['status', 'type', 'item', 'brand'])) ?>"
           title="<?= $ahH($kHint) ?>"<?= $on ? ' aria-current="page"' : '' ?>>
            <i class="fa-solid <?= $kIcon ?> me-1"></i><?= $kLabel ?><span class="ap-kind-n"><?= number_format((int) $ahTabN[$kKey]) ?></span>
        </a>
    </li>
    <?php endforeach; ?>
</ul>
<?php endif; ?>

<!-- STAT CARDS (quick filter ayon sa status) -->
<div class="ap-stats<?= count($ahStats) === 6 ? ' ap-stats-6' : (count($ahStats) === 4 ? ' ap-stats-4' : '') ?>" role="group" aria-label="Filter by status">
    <?php foreach ($ahStats as $key => [$label, $n, $icon, $tone, $hint]): $on = $ahStatusNow === (string) $key; ?>
    <a class="ap-stat ap-tone-<?= $tone ?><?= $on ? ' active' : '' ?>" href="<?= $ahH($ahUrl(['status' => $key])) ?>"
       title="<?= $ahH($hint) ?>"<?= $on ? ' aria-current="true"' : '' ?>>
        <span class="ap-stat-ico"><i class="fa-solid <?= $icon ?>"></i></span>
        <span class="min-w-0">
            <span class="ap-stat-n"><?= number_format((int) $n) ?></span>
            <span class="ap-stat-label"><?= $ahH($label) ?></span>
        </span>
        <?php if (($key === 'low' || $key === 'attention') && $n > 0): ?><span class="ap-stat-flag" aria-hidden="true"></span><?php endif; ?>
    </a>
    <?php endforeach; ?>
</div>

<!-- TYPE CHIPS -->
<div class="ap-types" role="group" aria-label="Filter by type">
    <a class="ap-type<?= $ahTypeNow === '' ? ' active' : '' ?>" href="<?= $ahH($ahUrl(['type' => null])) ?>">All types</a>
    <?php foreach ($ahTypes as $t): $on = $ahTypeNow === (string) $t['type_id']; ?>
    <a class="ap-type<?= $on ? ' active' : '' ?>" href="<?= $ahH($ahUrl(['type' => $on ? null : $t['type_id']])) ?>"><?= $ahH($t['type_name']) ?><span><?= (int) $t['n'] ?></span></a>
    <?php endforeach; ?>
    <?php if (!empty($assetOn) && $ahArchived > 0): $on = $ahStatusNow === 'archived'; ?>
    <!-- ARCHIVE: mga "na-delete" (buo pa ang history; puwedeng i-Restore) -->
    <a class="ap-type ap-type-archive ms-auto<?= $on ? ' active' : '' ?>" href="<?= $ahH($ahUrl(['status' => $on ? null : 'archived'])) ?>"
       title="Items removed from the list. Their history is kept and they can be restored."><i class="bi bi-archive me-1"></i>Archive<span><?= $ahArchived ?></span></a>
    <?php endif; ?>
</div>

<?php if ($ahChips): ?>
<!-- NAKA-APPLY NA FILTER -->
<div class="ap-active">
    <span class="ap-active-label"><i class="bi bi-funnel me-1"></i>Filtered by</span>
    <?php foreach ($ahChips as [$k, $v, $param]): ?>
    <a class="ap-chip" href="<?= $ahH($ahUrl([], (array) $param)) ?>" title="Remove this filter">
        <span><?= $ahH($k) ?>:</span> <b><?= $ahH($v) ?></b><i class="fa-solid fa-xmark"></i>
    </a>
    <?php endforeach; ?>
    <a class="ap-clear" href="<?= $ahH('?' . http_build_query(['page' => 'inventory/all_assets', 'kind' => $ahKind])) ?>">Clear all</a>
</div>
<?php endif; ?>
