<?php
/*
 * ============================================================================
 *  ISSUANCE PAGE HEADER
 * ============================================================================
 *  ANO ITO : Itaas ng Issuance Record page (hindi ang table):
 *              1. Header: icon, title, maikling paliwanag
 *              2. Stat cards (click = quick filter):
 *                 All records · Issued · Borrowed · Returned · This month
 *              3. Type chips (Devices, Peripherals, ...) na may bilang
 *              4. Mga naka-apply na filter bilang chip (× para tanggalin) + Clear all
 *  GAMIT   : include __DIR__ . '/includes/issuance_header.php';
 *            (sa transactions.php, pagkatapos basahin ang mga filter)
 *  DATA    : transaction_tb, item_tb, item_type
 *            Filter: GET user, item, brand, type, status, date_from, date_to
 *  OUTPUT  : HTML lang. CSS: assets/css/assets_page.css (ap-*)
 * ============================================================================
 */
$ihH = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$ihC = $conn->query("SELECT COUNT(*) AS total,
                            COALESCE(SUM(action = 'issued'), 0)   AS issued,
                            COALESCE(SUM(action = 'borrowed'), 0) AS borrowed,
                            COALESCE(SUM(action = 'returned'), 0) AS returned,
                            COALESCE(SUM(action_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01')), 0) AS month
                     FROM transaction_tb")->fetch_assoc();
$ihTypes = $conn->query('SELECT ty.type_name, COUNT(t.transaction_id) AS n FROM transaction_tb t
                         JOIN item_tb i ON i.item_id = t.item_id JOIN item_type ty ON ty.type_id = i.type_id
                         GROUP BY ty.type_name ORDER BY n DESC, ty.type_name')->fetch_all(MYSQLI_ASSOC);

$ihMonthFrom = date('Y-m-01');
$ihMonthTo   = date('Y-m-d');
$ihIsMonth   = $dateFrom === $ihMonthFrom && $dateTo === $ihMonthTo && $filterStatus === '';

// URL na may kasalukuyang filter, palit / tanggal ng ilan
$ihUrl = function (array $set = [], array $drop = []) {
    $q = ['page' => 'inventory/transactions'];
    foreach (['user', 'item', 'brand', 'type', 'status', 'date_from', 'date_to'] as $k) {
        if (isset($_GET[$k]) && $_GET[$k] !== '' && !in_array($k, $drop, true)) $q[$k] = $_GET[$k];
    }
    foreach ($set as $k => $v) { if ($v === null || $v === '') unset($q[$k]); else $q[$k] = $v; }
    return '?' . http_build_query($q);
};

$ihStats = [
    ''         => ['All records', $ihC['total'],    'fa-clipboard-list',    'navy',  'Every issue, borrow and return',  ['status' => null],       $filterStatus === '' && !$ihIsMonth],
    'issued'   => ['Issued',      $ihC['issued'],   'fa-hand-holding',      'blue',  'Given to a user',                 ['status' => 'issued'],   $filterStatus === 'issued'],
    'borrowed' => ['Borrowed',    $ihC['borrowed'], 'fa-clock-rotate-left', 'amber', 'Out on loan, not yet returned',   ['status' => 'borrowed'], $filterStatus === 'borrowed'],
    'returned' => ['Returned',    $ihC['returned'], 'fa-rotate-left',       'green', 'Back in the inventory',           ['status' => 'returned'], $filterStatus === 'returned'],
    'month'    => ['This month',  $ihC['month'],    'fa-calendar-day',      'navy',  date('F Y') . ' records',          ['status' => null, 'date_from' => $ihMonthFrom, 'date_to' => $ihMonthTo], $ihIsMonth],
];

// Mga naka-apply na filter (chips)
$ihStatusLbl = ['issued' => 'Issued', 'borrowed' => 'Borrowed', 'returned' => 'Returned'];
$ihChips = [];
if ($filterUser !== '')   $ihChips[] = ['User',   $filterUser, 'user'];
if ($filterItem !== '')   $ihChips[] = ['Item',   $filterItem, 'item'];
if ($filterBrand !== '')  $ihChips[] = ['Brand',  $filterBrand, 'brand'];
if ($filterType !== '')   $ihChips[] = ['Type',   $filterType, 'type'];
if ($filterStatus !== '') $ihChips[] = ['Status', $ihStatusLbl[$filterStatus] ?? $filterStatus, 'status'];
if ($dateFrom !== '' || $dateTo !== '') {
    $f = $dateFrom !== '' ? date('M d, Y', strtotime($dateFrom)) : '…';
    $t = $dateTo !== '' ? date('M d, Y', strtotime($dateTo)) : 'today';
    $ihChips[] = ['Date', "$f – $t", ['date_from', 'date_to']];
}
?>
<link rel="stylesheet" href="../assets/css/assets_page.css">

<div class="ap-head">
    <span class="ap-head-icon"><i class="fa-solid fa-file-signature"></i></span>
    <div class="min-w-0">
        <h4 class="ap-title">Issuance record</h4>
        <div class="ap-sub">Every item issued, borrowed and returned. Click a card or a type to filter the list.</div>
    </div>
</div>

<!-- STAT CARDS (quick filter) -->
<div class="ap-stats" role="group" aria-label="Filter records">
    <?php foreach ($ihStats as $key => [$label, $n, $icon, $tone, $hint, $set, $on]): ?>
    <a class="ap-stat ap-tone-<?= $tone ?><?= $on ? ' active' : '' ?>"
       href="<?= $ihH($key === 'month' ? $ihUrl($set) : ($key === '' ? $ihUrl($set, $ihIsMonth ? ['date_from', 'date_to'] : []) : $ihUrl($set))) ?>"
       title="<?= $ihH($hint) ?>"<?= $on ? ' aria-current="true"' : '' ?>>
        <span class="ap-stat-ico"><i class="fa-solid <?= $icon ?>"></i></span>
        <span class="min-w-0">
            <span class="ap-stat-n"><?= number_format((int) $n) ?></span>
            <span class="ap-stat-label"><?= $ihH($label) ?></span>
        </span>
        <?php if ($key === 'borrowed' && $n > 0): ?><span class="ap-stat-flag ap-flag-amber" aria-hidden="true" title="Items still out on loan"></span><?php endif; ?>
    </a>
    <?php endforeach; ?>
</div>

<!-- TYPE CHIPS -->
<?php if ($ihTypes): ?>
<div class="ap-types" role="group" aria-label="Filter by item type">
    <a class="ap-type<?= $filterType === '' ? ' active' : '' ?>" href="<?= $ihH($ihUrl(['type' => null])) ?>">All types</a>
    <?php foreach ($ihTypes as $t): $on = $filterType === $t['type_name']; ?>
    <a class="ap-type<?= $on ? ' active' : '' ?>" href="<?= $ihH($ihUrl(['type' => $on ? null : $t['type_name']])) ?>"><?= $ihH($t['type_name']) ?><span><?= (int) $t['n'] ?></span></a>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($ihChips): ?>
<!-- NAKA-APPLY NA FILTER -->
<div class="ap-active">
    <span class="ap-active-label"><i class="bi bi-funnel me-1"></i>Filtered by</span>
    <?php foreach ($ihChips as [$k, $v, $param]): ?>
    <a class="ap-chip" href="<?= $ihH($ihUrl([], (array) $param)) ?>" title="Remove this filter">
        <span><?= $ihH($k) ?>:</span> <b><?= $ihH($v) ?></b><i class="fa-solid fa-xmark"></i>
    </a>
    <?php endforeach; ?>
    <a class="ap-clear" href="?page=inventory/transactions">Clear all</a>
</div>
<?php endif; ?>
