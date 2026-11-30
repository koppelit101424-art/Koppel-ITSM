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
                            COALESCE(SUM(quantity > 0), 0) AS stock,
                            COALESCE(SUM(quantity = 0 AND type_id <> 8), 0) AS inuse,
                            COALESCE(SUM(type_id = 8), 0) AS consumed,
                            COALESCE(SUM(quantity > 0 AND quantity <= $ahLow), 0) AS low
                     FROM item_tb")->fetch_assoc();
$ahTypes = $conn->query('SELECT t.type_id, t.type_name, COUNT(i.item_id) AS n FROM item_type t
                         LEFT JOIN item_tb i ON i.type_id = t.type_id GROUP BY t.type_id, t.type_name ORDER BY n DESC, t.type_name')->fetch_all(MYSQLI_ASSOC);
$ahConds = [];
foreach ($conn->query('SELECT condition_id, condition_name FROM item_condition_tb') as $r) $ahConds[(int) $r['condition_id']] = $r['condition_name'];
$ahTypeNames = array_column($ahTypes, 'type_name', 'type_id');

// URL na may kasalukuyang filter, palit / tanggal ng ilan
$ahUrl = function (array $set = [], array $drop = []) {
    $q = ['page' => 'inventory/all_assets'];
    foreach (['item', 'brand', 'type', 'status', 'condition', 'date_from', 'date_to'] as $k) {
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
$ahStatusNow = (string) ($_GET['status'] ?? '');
$ahTypeNow   = (string) ($_GET['type'] ?? '');

// Mga naka-apply na filter (chips)
$ahChips = [];
if ($filterItem !== '')      $ahChips[] = ['Item',      $filterItem, 'item'];
if ($filterBrand !== '')     $ahChips[] = ['Brand',     $filterBrand, 'brand'];
if ($filterType !== '')      $ahChips[] = ['Type',      $ahTypeNames[(int) $filterType] ?? $filterType, 'type'];
if ($filterStatus !== '')    $ahChips[] = ['Status',    $ahStats[$filterStatus][0] ?? $filterStatus, 'status'];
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

<!-- STAT CARDS (quick filter ayon sa status) -->
<div class="ap-stats" role="group" aria-label="Filter by status">
    <?php foreach ($ahStats as $key => [$label, $n, $icon, $tone, $hint]): $on = $ahStatusNow === (string) $key; ?>
    <a class="ap-stat ap-tone-<?= $tone ?><?= $on ? ' active' : '' ?>" href="<?= $ahH($ahUrl(['status' => $key])) ?>"
       title="<?= $ahH($hint) ?>"<?= $on ? ' aria-current="true"' : '' ?>>
        <span class="ap-stat-ico"><i class="fa-solid <?= $icon ?>"></i></span>
        <span class="min-w-0">
            <span class="ap-stat-n"><?= number_format((int) $n) ?></span>
            <span class="ap-stat-label"><?= $ahH($label) ?></span>
        </span>
        <?php if ($key === 'low' && $n > 0): ?><span class="ap-stat-flag" aria-hidden="true"></span><?php endif; ?>
    </a>
    <?php endforeach; ?>
</div>

<!-- TYPE CHIPS -->
<div class="ap-types" role="group" aria-label="Filter by type">
    <a class="ap-type<?= $ahTypeNow === '' ? ' active' : '' ?>" href="<?= $ahH($ahUrl(['type' => null])) ?>">All types</a>
    <?php foreach ($ahTypes as $t): $on = $ahTypeNow === (string) $t['type_id']; ?>
    <a class="ap-type<?= $on ? ' active' : '' ?>" href="<?= $ahH($ahUrl(['type' => $on ? null : $t['type_id']])) ?>"><?= $ahH($t['type_name']) ?><span><?= (int) $t['n'] ?></span></a>
    <?php endforeach; ?>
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
    <a class="ap-clear" href="?page=inventory/all_assets">Clear all</a>
</div>
<?php endif; ?>
