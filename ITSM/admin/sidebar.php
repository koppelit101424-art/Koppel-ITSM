<?php
/*
 * ============================================================================
 *  SIDEBAR (admin)
 * ============================================================================
 *  ANO ITO : Pangunahing navigation ng admin portal. Naka-grupo ayon sa gawain:
 *              Overview        -> Dashboard, Announcements
 *              Service desk    -> Tickets ▾ (All, Assigned, SLA), IT LMR, Purchasing LMR
 *              Assets          -> Inventory ▾ (Assets, Desktops, Issuance), Credentials
 *              Administration  -> Organization ▾ (Company, Departments, Users),
 *                                 Permissions, Logs, Settings
 *              Account         -> Help Center, My signatures
 *            Open (may text) o collapsed (icon lang + tooltip); naaalala
 *            (page_boot.js). Tinatago ng perm_gate.js ang bawal na link at ang
 *            grupong wala nang laman.
 *  GAMIT   : include "sidebar.php";  (admin/index.php)
 *  DATA    : $page, $_SESSION (user_type, fullname)
 *  OUTPUT  : HTML. Itsura: assets/css/main.css + assets/css/sidebar.css ;
 *            galaw: assets/js/sidebar.js (tooltip, ▾)
 * ============================================================================
 */
$inventory_pages    = ['inventory/all_assets', 'inventory/asset_listing', 'inventory/desktops', 'inventory/transactions'];
$tickets_pages      = ['ticket/all_tickets', 'ticket/assigned_tickets', 'ticket/sla', 'ticket/sla_settings'];
$organization_pages = ['organization/company', 'organization/departments', 'organization/users'];
$isAdminUser = ($_SESSION['user_type'] ?? '') === 'admin';

// Estado ng sidebar mula sa cookie (galing sa assets/js/page_boot.js); default: collapsed
$sidebar_collapsed = $sidebar_collapsed ?? (($_COOKIE['sidebarState'] ?? 'collapsed') !== 'open');

// Isang link ng menu
$navLink = function (string $href, string $icon, string $label, bool $active, string $perm = '', string $extra = '') {
    return '<a class="' . ($active ? 'active' : '') . '" href="' . $href . '"' . ($perm !== '' ? ' data-perm="' . $perm . '"' : '') . $extra
         . ' data-title="' . htmlspecialchars($label, ENT_QUOTES) . '"' . ($active ? ' aria-current="page"' : '') . '>'
         . '<i class="' . $icon . '"></i><span class="menu-text">' . htmlspecialchars($label) . '</span></a>';
};
// Grupong may ▾
$navGroup = function (string $icon, string $label, bool $open, string $inner) {
    return '<div class="menu-group">'
         . '<a class="dropdown-btn' . ($open ? ' active' : '') . '" role="button" tabindex="0" aria-expanded="' . ($open ? 'true' : 'false') . '" data-title="' . htmlspecialchars($label, ENT_QUOTES) . '">'
         . '<i class="' . $icon . '"></i><span class="menu-text">' . htmlspecialchars($label) . '</span><i class="bi bi-chevron-down ms-auto dropdown-arrow"></i></a>'
         . '<div class="submenu' . ($open ? ' show' : '') . '">' . $inner . '</div></div>';
};
?>
<link rel="stylesheet" href="../assets/css/sidebar.css">
<nav class="sidebar <?= $sidebar_collapsed ? 'collapsed' : 'open' ?>" id="sidebar" aria-label="Main navigation">

    <!-- HEADER -->
    <div class="sidebar-header">
        <span class="sb-mark" aria-hidden="true">IT</span>
        <span class="sb-brand logo-full">
            <b>ITSM</b>
            <small>IT System Management</small>
        </span>
    </div>

    <div class="sb-scroll">
        <!-- OVERVIEW -->
        <div class="menu-group-title">Overview</div>
        <?= $navLink('?page=dashboard', 'bi bi-grid-1x2', 'Dashboard', $page == 'dashboard', 'dashboard.view') ?>
        <?= $navLink('?page=announcement/announcements', 'bi bi-megaphone', 'Announcements', $page == 'announcement/announcements', 'aannounce.view', ' data-nb="announce"') ?>

        <!-- SERVICE DESK -->
        <div class="menu-group-title">Service desk</div>
        <?= $navGroup('bi bi-ticket-perforated', 'Tickets', in_array($page, $tickets_pages),
                $navLink('?page=ticket/all_tickets', 'bi bi-inbox', 'All Tickets', $page == 'ticket/all_tickets', 'atickets.view_all', ' data-nb="ticket"')
              . $navLink('?page=ticket/assigned_tickets', 'bi bi-person-check', 'Assigned Tickets', $page == 'ticket/assigned_tickets', 'atickets.view_assigned')
              . $navLink('?page=ticket/sla', 'bi bi-stopwatch', 'SLA', $page == 'ticket/sla', 'sla.view')) ?>
        <?= $navLink('?page=ticket/requests', 'bi bi-file-earmark-text', 'IT LMR', $page == 'ticket/requests', 'aitlmr.view', ' data-nb="it_lmr"') ?>
        <?= $navLink('?page=ticket/purch_lmr', 'bi bi-cart3', 'Purchasing LMR', $page == 'ticket/purch_lmr', 'apurch.view', ' data-nb="purch"') ?>

        <?= $navLink('?page=feedback', 'bi bi-bug', 'Issues', $page == 'feedback', 'afeedback.view', ' data-nb="feedback"') ?>

        <!-- ASSETS -->
        <div class="menu-group-title">Assets</div>
        <?= $navGroup('bi bi-box-seam', 'Inventory', in_array($page, $inventory_pages),
                // Assets: naka-highlight din sa lumang ?page=inventory/asset_listing
                $navLink('?page=inventory/all_assets', 'bi bi-hdd-stack', 'Assets', $page == 'inventory/all_assets' || $page == 'inventory/asset_listing', 'assets.view', ' data-nb="asset"')
              . $navLink('?page=inventory/desktops', 'bi bi-pc-display', 'Desktops', $page == 'inventory/desktops', 'desktops.view')
              . $navLink('?page=inventory/transactions', 'bi bi-receipt', 'Issuance', $page == 'inventory/transactions', 'tx.view', ' data-nb="issued"')) ?>
        <?= $navLink('?page=inventory/credentials', 'bi bi-key', 'Credentials', $page == 'inventory/credentials', 'creds.view') ?>

        <!-- ADMINISTRATION -->
        <div class="menu-group-title">Administration</div>
        <?= $navGroup('bi bi-diagram-3', 'Organization', in_array($page, $organization_pages),
                $navLink('?page=organization/company', 'bi bi-building', 'Company', $page == 'organization/company', 'org.company')
              . $navLink('?page=organization/departments', 'bi bi-buildings', 'Departments', $page == 'organization/departments', 'org.departments')
              . $navLink('?page=organization/users', 'bi bi-people', 'Users', $page == 'organization/users', 'users.view')) ?>
        <?php if ($isAdminUser): ?>
            <?php /* Permissions: kung sino ang puwedeng gumawa ng ano (perm_rule_tb) */ ?>
            <?= $navLink('?page=organization/permissions', 'bi bi-shield-check', 'Permissions', $page == 'organization/permissions', 'perms.manage') ?>
            <?php /* Logs: User Logs + System Logs (activity_logs) */ ?>
            <?= $navLink('?page=logs', 'bi bi-journal-text', 'Logs', $page == 'logs', 'logs.view') ?>
            <?= $navLink('?page=settings', 'bi bi-gear', 'Settings', $page == 'settings', 'settings.manage') ?>
            <?php /* Control Panel: PR, kopya ng database, release (sa staging lang) */ ?>
            <?= strpos(__DIR__, 'staging') !== false ? $navLink('?page=deploy', 'bi bi-rocket-takeoff', 'Control Panel', $page == 'deploy', 'deploy.view') : '' ?>
        <?php endif; ?>

        <!-- ACCOUNT -->
        <div class="menu-group-title">Account</div>
        <?= $navLink('?page=help/center', 'bi bi-question-circle', 'Help Center', $page == 'help/center') ?>
        <?= $navLink('?page=signature', 'bi bi-pen', 'My Signatures', $page == 'signature') ?>
        <?= $navLink('?page=about', 'bi bi-info-circle', 'About ITSM', $page == 'about') ?>
    </div>

    <!-- FOOTER -->
    <div class="sidebar-footer">
        <a class="sb-logout" href="logout.php" data-title="Log out"><i class="bi bi-box-arrow-right"></i><span class="menu-text">Log out</span></a>
        <div class="sb-credit">Developed by <strong class="footer-text">Aljon Cardeno</strong></div>
    </div>
</nav>
<script src="../assets/js/sidebar.js"></script>

<script>
$(document).on('click', function(e) {
    if ($(e.target).closest('#sidebar').length) return;
    $('#contextMenu').hide();
});
</script>
