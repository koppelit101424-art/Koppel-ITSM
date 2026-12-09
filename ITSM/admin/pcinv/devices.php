<?php
/*
 * ============================================================================
 *  PC INVENTORY (admin)
 * ============================================================================
 *  ANO ITO : Listahan ng mga PC / device sa network (hostname, IP, MAC, user,
 *            specs), galing sa agent at scan. May Scan now, Connect RDP,
 *            credential vault at link sa Asset ledger.
 *  GAMIT   : admin/index.php?page=pcinv/devices
 *  DATA    : admin/pcinv/pcinv_api.php (ajax=pcinv_*) ; shared/helpers/pcinv.php
 *  OUTPUT  : HTML ng page. JS: assets/js/pcinv.js ; CSS: assets/css/pcinv.css
 * ============================================================================
 */
require_once __DIR__ . '/../../shared/helpers/permissions.php';
if (!perm_allowed($conn, 'apcinv.view', true)) { echo perm_page_lock('apcinv.view', 'the PC inventory'); return; }
require_once __DIR__ . '/../../shared/helpers/pcinv.php';
$enabled = pcinv_enabled($conn);
$h = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="../assets/css/pcinv.css?v=<?= @filemtime(__DIR__ . '/../../assets/css/pcinv.css') ?>">

<div class="pci-page">
    <div class="pci-head">
        <span class="pci-head-ico"><i class="fa-solid fa-display"></i></span>
        <div class="min-w-0">
            <h4 class="pci-title">PC Inventory</h4>
            <div class="pci-sub">Devices seen on the network &mdash; from the agent and from scans. Link them to your assets, connect by RDP, and keep passwords in the vault.</div>
        </div>
        <?php if (perm_allowed($conn, 'apcinv.scan', true)): ?>
            <button type="button" class="pci-btn pci-btn-primary" id="pciScan"<?= $enabled ? '' : ' disabled title="Turn on PC Inventory in Settings"' ?>><i class="fa-solid fa-radar"></i> Scan now</button>
        <?php endif; ?>
    </div>

    <?php if (!$enabled): ?>
        <div class="pci-note"><i class="fa-solid fa-circle-info"></i> PC Inventory is <b>off</b>. Turn it on in <a href="?page=settings#pcinv">Settings &rsaquo; PC Inventory</a> to enable scanning and agent reports.</div>
    <?php endif; ?>

    <div class="pci-cards">
        <div class="pci-card"><span class="pci-card-n" data-ov="total">0</span><span class="pci-card-l">Devices</span></div>
        <div class="pci-card is-on"><span class="pci-card-n" data-ov="online">0</span><span class="pci-card-l">Online</span></div>
        <div class="pci-card is-off"><span class="pci-card-n" data-ov="offline">0</span><span class="pci-card-l">Offline</span></div>
    </div>

    <div class="pci-toolbar">
        <div class="pci-search"><i class="fa-solid fa-magnifying-glass"></i><input type="search" id="pciSearch" placeholder="Search hostname, IP, MAC, user…" autocomplete="off"></div>
        <div class="pci-filters" id="pciFilters" role="group" aria-label="Filter">
            <button type="button" class="pci-filter active" data-f="all">All</button>
            <button type="button" class="pci-filter" data-f="online">Online</button>
            <button type="button" class="pci-filter" data-f="offline">Offline</button>
            <button type="button" class="pci-filter" data-f="unlinked">Not linked</button>
        </div>
    </div>

    <div class="pci-table-wrap">
        <table class="pci-table" id="pciTable">
            <thead><tr>
                <th>Device</th><th>IP address</th><th>MAC</th><th>User</th><th>Health</th><th>Type</th><th>Asset</th><th>Last seen</th><th class="pci-act-col"></th>
            </tr></thead>
            <tbody id="pciRows"><tr><td colspan="9" class="pci-empty">Loading…</td></tr></tbody>
        </table>
    </div>
</div>

<?php include __DIR__ . '/device_modal.php'; ?>
<script>window.PCINV = { me: <?= (int) ($_SESSION['user_id'] ?? 0) ?> };</script>
<script src="../assets/js/pcinv.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/pcinv.js') ?>"></script>
