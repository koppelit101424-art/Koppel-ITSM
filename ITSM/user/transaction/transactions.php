<?php
/*
 * ============================================================================
 *  ISSUED ASSET (END USER)
 * ============================================================================
 *  ANO ITO : Page ng end user kung saan nakikita ang mga gamit na naka-issue
 *            o hiniram niya (at mga naibalik na), pati ang desktop na
 *            naka-assign sa kanya.
 *  GAMIT   : user/index.php?page=transaction/transactions
 *            (kailangan ang permission na "mytx.view")
 *  DATA    : transaction_tb + item_tb   (mga gamit, ayon sa user_id)
 *            user_desktop_tb + desktop_tb (naka-assign na desktop)
 *  OUTPUT  : HTML partial (walang <html>/<head>; isinasama ng index.php).
 *            Style: assets/css/issued_assets.css
 * ============================================================================
 */
include 'includes/auth.php';
include 'includes/db.php';

// PERMISSIONS (kapag naka-ON ang module): bawal tingnan -> lock, walang data
require_once __DIR__ . '/../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
if (!perm_allowed($conn, 'mytx.view')) {
    echo perm_page_lock('mytx.view', 'your issued items');
    return;
}

$user_id = (int) $_SESSION['user_id'];

/* ============================
   MGA GAMIT NA NA-ISSUE / HINIRAM
   ============================ */
$stmt = $conn->prepare("
    SELECT t.transaction_id, t.action, t.quantity, t.action_date, t.date_returned, t.remarks,
           i.item_code, i.name, i.brand, i.model, i.serial_number
    FROM transaction_tb t
    INNER JOIN item_tb i ON t.item_id = i.item_id
    WHERE t.user_id = ?
    ORDER BY t.action_date DESC
");
$stmt->bind_param('i', $user_id);
$stmt->execute();
$items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

/* ============================
   DESKTOP NA NAKA-ASSIGN SA USER
   ============================ */
$stmt = $conn->prepare("
    SELECT d.desktop_id, d.cpu, d.ram, d.rom_w_serial, d.motherboard, d.monitor_w_serial,
           d.avr, d.mouse, d.keyboard, d.ip_address, d.mac_address, d.computer_name,
           d.windows_key, d.antivirus, d.tag_number, d.remarks, d.date_created,
           ud.date_created AS assigned_date
    FROM user_desktop_tb ud
    INNER JOIN desktop_tb d ON ud.desktop_id = d.desktop_id
    WHERE ud.user_id = ?
");
$stmt->bind_param('i', $user_id);
$stmt->execute();
$desktops = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

/* ============================
   HELPERS (para sa page na ito lang)
   ============================ */
// May totoong petsa ba? (NULL, '' at 0000-00-00 = wala)
function ia_has_date($v) {
    return !empty($v) && strpos($v, '0000-00-00') !== 0;
}

function ia_date($v) {
    return ia_has_date($v) ? date('M d, Y', strtotime($v)) : '';
}

// Status ayon sa date_returned (hindi sa action): returned / borrowed / issued
function ia_status($row) {
    if (ia_has_date($row['date_returned'])) return 'returned';
    return $row['action'] === 'borrowed' ? 'borrowed' : 'issued';
}

// Icon ayon sa pangalan ng gamit (fallback: kahon)
function ia_icon($name) {
    $map = [
        'charger' => 'fa-plug', 'battery' => 'fa-battery-half', 'laptop' => 'fa-laptop',
        'tablet' => 'fa-tablet-screen-button', 'ink' => 'fa-droplet', 'printer' => 'fa-print',
        'scanner' => 'fa-print', 'ssd' => 'fa-hard-drive', 'flash' => 'fa-hard-drive',
        'monitor' => 'fa-desktop', 'keyboard' => 'fa-keyboard', 'mouse' => 'fa-computer-mouse',
        'phone' => 'fa-mobile-screen', 'ram' => 'fa-memory', 'avr' => 'fa-car-battery',
        'ups' => 'fa-car-battery', 'psu' => 'fa-bolt', 'hdmi' => 'fa-ethernet', 'lan' => 'fa-ethernet',
        'rj45' => 'fa-ethernet', 'router' => 'fa-wifi', 'wifi' => 'fa-wifi', 'switch' => 'fa-network-wired',
        'earphone' => 'fa-headphones', 'headset' => 'fa-headset', 'biometric' => 'fa-fingerprint',
        'pc' => 'fa-computer', 'system unit' => 'fa-computer', 'solder' => 'fa-screwdriver-wrench',
    ];
    foreach ($map as $key => $icon) {
        if (stripos($name, $key) !== false) return $icon;
    }
    return 'fa-box';
}

function ia_e($v) {
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
}

// Isang linya ng spec (may copy / reveal kung kailangan)
function ia_spec($label, $value, $opts = []) {
    $value = trim((string) ($value ?? ''));
    $mono  = !empty($opts['mono']) ? ' ia-mono' : '';
    echo '<div class="ia-spec"><dt>' . ia_e($label) . '</dt><dd>';
    if ($value === '' || $value === '-') {
        echo '<span class="ia-none">—</span>';
    } elseif (!empty($opts['secret'])) {
        echo '<span class="ia-mono" data-ia-secret="' . ia_e($value) . '">•••••-•••••-•••••</span>'
           . '<button type="button" class="ia-icon-btn" data-ia-reveal title="Show / hide" aria-label="Show or hide ' . ia_e($label) . '"><i class="fa-solid fa-eye"></i></button>'
           . '<button type="button" class="ia-icon-btn" data-ia-copy="' . ia_e($value) . '" title="Copy" aria-label="Copy ' . ia_e($label) . '"><i class="fa-regular fa-copy"></i></button>';
    } else {
        echo '<span class="' . trim($mono) . '">' . ia_e($value) . '</span>';
        if (!empty($opts['copy'])) {
            echo '<button type="button" class="ia-icon-btn" data-ia-copy="' . ia_e($value) . '" title="Copy" aria-label="Copy ' . ia_e($label) . '"><i class="fa-regular fa-copy"></i></button>';
        }
    }
    echo '</dd></div>';
}

/* ============================
   BILANG (para sa stat strip at pills)
   ============================ */
$counts = ['issued' => 0, 'borrowed' => 0, 'returned' => 0];
foreach ($items as &$row) {
    $row['_status'] = ia_status($row);
    $counts[$row['_status']]++;
}
unset($row);

// Hawak pa muna (pinakabago), saka ang naibalik
usort($items, function ($a, $b) {
    $ra = $a['_status'] === 'returned';
    $rb = $b['_status'] === 'returned';
    if ($ra !== $rb) return $ra ? 1 : -1;
    return strcmp((string) $b['action_date'], (string) $a['action_date']);
});

$status_label = ['issued' => 'In use', 'borrowed' => 'Borrowed', 'returned' => 'Returned'];
$active_count = $counts['issued'] + $counts['borrowed'];
?>
<link rel="stylesheet" href="../assets/css/issued_assets.css">

<div class="ia-page">

    <!-- PAGE HEAD -->
    <div class="ia-head">
        <div>
            <h1 class="ia-title">My Assets</h1>
            <p class="ia-sub">Company equipment issued or lent to you, and the desktop assigned to you.</p>
        </div>
    </div>

    <!-- STAT STRIP -->
    <div class="ia-stats">
        <div class="ia-stat">
            <div class="ia-stat-icon ia-tone-issued"><i class="fa-solid fa-box-open"></i></div>
            <div><div class="ia-stat-num"><?= $counts['issued'] ?></div><div class="ia-stat-label">In use</div></div>
        </div>
        <div class="ia-stat">
            <div class="ia-stat-icon ia-tone-borrowed"><i class="fa-solid fa-hand-holding"></i></div>
            <div><div class="ia-stat-num"><?= $counts['borrowed'] ?></div><div class="ia-stat-label">Borrowed</div></div>
        </div>
        <div class="ia-stat">
            <div class="ia-stat-icon ia-tone-returned"><i class="fa-solid fa-rotate-left"></i></div>
            <div><div class="ia-stat-num"><?= $counts['returned'] ?></div><div class="ia-stat-label">Returned</div></div>
        </div>
        <div class="ia-stat">
            <div class="ia-stat-icon ia-tone-desktop"><i class="fa-solid fa-desktop"></i></div>
            <div><div class="ia-stat-num"><?= count($desktops) ?></div><div class="ia-stat-label">Assigned desktop</div></div>
        </div>
    </div>

    <!-- ============================
         MGA GAMIT
         ============================ -->
    <section class="ia-panel" aria-labelledby="iaItemsTitle">
        <div class="ia-panel-head">
            <h2 class="ia-panel-title" id="iaItemsTitle"><i class="fa-solid fa-boxes-stacked"></i> Issued &amp; Borrowed Items</h2>
            <?php if ($items): ?>
            <div class="ia-tools">
                <div class="ia-pills" role="group" aria-label="Filter by status">
                    <button type="button" class="ia-pill active" data-ia-filter="active">With me <span class="ia-pill-count"><?= $active_count ?></span></button>
                    <button type="button" class="ia-pill" data-ia-filter="returned">Returned <span class="ia-pill-count"><?= $counts['returned'] ?></span></button>
                    <button type="button" class="ia-pill" data-ia-filter="all">All <span class="ia-pill-count"><?= count($items) ?></span></button>
                </div>
                <div class="ia-search">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="search" class="form-control form-control-sm" id="iaSearch" placeholder="Search name, code, serial…" aria-label="Search items">
                </div>
            </div>
            <?php endif; ?>
        </div>

        <?php if ($items): ?>
            <ul class="ia-list" id="iaList">
                <?php foreach ($items as $row):
                    $st = $row['_status'];
                    $brand_model = trim(($row['brand'] ?? '') . ' ' . ($row['model'] ?? ''));
                    $search = strtolower(implode(' ', [$row['name'], $row['item_code'], $brand_model, $row['serial_number'], $row['remarks']]));
                ?>
                <li class="ia-item<?= $st === 'returned' ? ' is-returned' : '' ?>" data-status="<?= $st ?>" data-search="<?= ia_e($search) ?>">
                    <div class="ia-item-icon"><i class="fa-solid <?= ia_icon($row['name']) ?>"></i></div>
                    <div>
                        <div class="ia-item-name">
                            <?= ia_e($row['name']) ?>
                            <?php if (!empty($row['item_code'])): ?><span class="ia-code"><?= ia_e($row['item_code']) ?></span><?php endif; ?>
                        </div>
                        <div class="ia-meta">
                            <?php if ($brand_model !== ''): ?><span><i class="fa-solid fa-tag"></i><?= ia_e($brand_model) ?></span><?php endif; ?>
                            <?php if (!empty($row['serial_number'])): ?><span><i class="fa-solid fa-barcode"></i><span class="ia-mono"><?= ia_e($row['serial_number']) ?></span></span><?php endif; ?>
                            <span><i class="fa-solid fa-layer-group"></i><span class="ia-k">Qty</span> <?= (int) $row['quantity'] ?></span>
                        </div>
                        <?php if (trim((string) $row['remarks']) !== '' && $row['remarks'] !== '-'): ?>
                            <div class="ia-remarks"><i class="fa-regular fa-comment"></i><?= ia_e($row['remarks']) ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="ia-side">
                        <span class="ia-status <?= $st ?>"><?= $status_label[$st] ?></span>
                        <div class="ia-date">
                            <?= $st === 'borrowed' ? 'Borrowed' : 'Issued' ?> <?= ia_e(ia_date($row['action_date'])) ?>
                            <?php if ($st === 'returned'): ?><br>Returned <?= ia_e(ia_date($row['date_returned'])) ?><?php endif; ?>
                        </div>
                    </div>
                </li>
                <?php endforeach; ?>
            </ul>
            <div class="ia-empty" id="iaNoMatch" hidden>
                <i class="fa-solid fa-filter-circle-xmark"></i>
                <p>No items match this filter.</p>
            </div>
        <?php else: ?>
            <div class="ia-empty">
                <i class="fa-solid fa-box-open"></i>
                <p>No items have been issued to you yet.</p>
            </div>
        <?php endif; ?>
    </section>

    <!-- ============================
         NAKA-ASSIGN NA DESKTOP
         ============================ -->
    <section class="ia-panel" aria-labelledby="iaDeskTitle">
        <div class="ia-panel-head">
            <h2 class="ia-panel-title" id="iaDeskTitle"><i class="fa-solid fa-desktop"></i> Assigned Desktop</h2>
        </div>

        <?php if ($desktops): ?>
            <?php foreach ($desktops as $d): ?>
            <div class="ia-dsk">
                <div class="ia-dsk-head">
                    <img src="../assets/img/desktop.png" class="ia-dsk-img" alt="">
                    <div>
                        <h3 class="ia-dsk-name">
                            <?= trim((string) $d['computer_name']) !== '' ? ia_e($d['computer_name']) : 'Desktop' ?>
                            <?php if (trim((string) $d['computer_name']) !== ''): ?>
                                <button type="button" class="ia-icon-btn" data-ia-copy="<?= ia_e($d['computer_name']) ?>" title="Copy" aria-label="Copy computer name"><i class="fa-regular fa-copy"></i></button>
                            <?php endif; ?>
                        </h3>
                        <div class="ia-dsk-chips">
                            <?php if (!empty($d['tag_number'])): ?><span class="ia-chip"><i class="fa-solid fa-tag"></i>Tag <?= ia_e($d['tag_number']) ?></span><?php endif; ?>
                            <?php if (ia_has_date($d['date_created'])): ?><span class="ia-chip"><i class="fa-regular fa-calendar"></i>Issued <?= ia_e(ia_date($d['date_created'])) ?></span><?php endif; ?>
                            <?php if (!empty($d['ip_address'])): ?><span class="ia-chip"><i class="fa-solid fa-network-wired"></i><?= ia_e($d['ip_address']) ?></span><?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="ia-specs">
                    <dl class="ia-spec-group mb-0">
                        <div class="ia-spec-title"><i class="fa-solid fa-microchip"></i> Hardware</div>
                        <?php
                        ia_spec('CPU', $d['cpu']);
                        ia_spec('RAM', $d['ram']);
                        ia_spec('Storage', $d['rom_w_serial']);
                        ia_spec('Motherboard', $d['motherboard']);
                        ?>
                    </dl>
                    <dl class="ia-spec-group mb-0">
                        <div class="ia-spec-title"><i class="fa-solid fa-network-wired"></i> Network &amp; Software</div>
                        <?php
                        ia_spec('IP Address', $d['ip_address'], ['mono' => true, 'copy' => true]);
                        ia_spec('MAC Address', $d['mac_address'], ['mono' => true, 'copy' => true]);
                        ia_spec('Windows Key', $d['windows_key'], ['secret' => true]);
                        ia_spec('Antivirus', $d['antivirus']);
                        ?>
                    </dl>
                    <dl class="ia-spec-group mb-0">
                        <div class="ia-spec-title"><i class="fa-solid fa-keyboard"></i> Peripherals</div>
                        <?php
                        ia_spec('Monitor', $d['monitor_w_serial']);
                        ia_spec('Keyboard', $d['keyboard']);
                        ia_spec('Mouse', $d['mouse']);
                        ia_spec('AVR', $d['avr']);
                        ?>
                    </dl>
                </div>

                <?php if (trim((string) $d['remarks']) !== '' && $d['remarks'] !== '-'): ?>
                    <div class="ia-dsk-remarks"><i class="fa-regular fa-comment"></i><?= ia_e($d['remarks']) ?></div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="ia-empty">
                <i class="fa-solid fa-desktop"></i>
                <p>No desktop is assigned to you.</p>
            </div>
        <?php endif; ?>
    </section>
</div>

<script>
/*
 * ====================================================================
 *  ISSUED ASSET - filter, search, copy, reveal
 * ====================================================================
 *  ANO ITO : Filter pills (With me / Returned / All), search sa listahan,
 *            copy button (IP, MAC, computer name, key) at show/hide ng
 *            Windows key.
 *  GAMIT   : Kusang tumatakbo sa page na ito.
 *  DATA    : data-status, data-search, data-ia-copy, data-ia-secret
 *  OUTPUT  : Itinatago/ipinapakita ang .ia-item; toast kapag na-copy.
 * ====================================================================
 */
(function () {
    var page = document.querySelector('.ia-page');
    if (!page) return;

    var list = document.getElementById('iaList');
    var search = document.getElementById('iaSearch');
    var noMatch = document.getElementById('iaNoMatch');
    var filter = 'active';

    function apply() {
        if (!list) return;
        var q = (search && search.value || '').trim().toLowerCase();
        var shown = 0;
        list.querySelectorAll('.ia-item').forEach(function (li) {
            var st = li.dataset.status;
            var okStatus = filter === 'all' || (filter === 'returned' ? st === 'returned' : st !== 'returned');
            var ok = okStatus && (!q || li.dataset.search.indexOf(q) !== -1);
            li.hidden = !ok;
            if (ok) shown++;
        });
        if (noMatch) noMatch.hidden = shown > 0;
    }

    page.querySelectorAll('[data-ia-filter]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            page.querySelectorAll('[data-ia-filter]').forEach(function (b) { b.classList.remove('active'); });
            btn.classList.add('active');
            filter = btn.dataset.iaFilter;
            apply();
        });
    });
    if (search) search.addEventListener('input', apply);

    // Kung walang hawak, ipakita agad ang lahat
    <?php if ($items && $active_count === 0): ?>
    var allBtn = page.querySelector('[data-ia-filter="all"]');
    if (allBtn) allBtn.click();
    <?php endif; ?>
    apply();

    function copyText(text) {
        if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(text);
        return new Promise(function (resolve, reject) {
            var ta = document.createElement('textarea');
            ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0';
            document.body.appendChild(ta); ta.select();
            try { document.execCommand('copy') ? resolve() : reject(); } catch (e) { reject(e); }
            ta.remove();
        });
    }

    page.addEventListener('click', function (e) {
        var c = e.target.closest('[data-ia-copy]');
        if (c) {
            copyText(c.dataset.iaCopy).then(function () {
                if (window.showToast) showToast('Copied to clipboard.', 'success');
            }).catch(function () {
                if (window.showToast) showToast('Could not copy.', 'danger');
            });
            return;
        }
        var r = e.target.closest('[data-ia-reveal]');
        if (r) {
            var span = r.parentElement.querySelector('[data-ia-secret]');
            var shown = r.dataset.shown === '1';
            span.textContent = shown ? '•••••-•••••-•••••' : span.dataset.iaSecret;
            r.dataset.shown = shown ? '0' : '1';
            r.querySelector('i').className = shown ? 'fa-solid fa-eye' : 'fa-solid fa-eye-slash';
        }
    });
})();
</script>
