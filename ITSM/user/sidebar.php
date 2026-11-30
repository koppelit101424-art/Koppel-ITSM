<?php
/*
 * ============================================================================
 *  SIDEBAR (end user)
 * ============================================================================
 *  ANO ITO : Navigation ng user portal (kapareho ng itsura ng admin):
 *              Overview  -> Announcements
 *              My work   -> Tickets, Issued Assets
 *              Requests  -> IT LMR, Purchasing LMR
 *            Open (may text) o collapsed (icon lang + tooltip); naaalala
 *            (page_boot.js). Tinatago ng perm_gate.js ang bawal na link.
 *  GAMIT   : include "sidebar.php";  (user/index.php)
 *  DATA    : $page
 *  OUTPUT  : HTML. Itsura: assets/css/main.css + assets/css/sidebar.css ;
 *            galaw: assets/js/sidebar.js
 * ============================================================================
 */
// Estado ng sidebar mula sa cookie (galing sa assets/js/page_boot.js); default: collapsed
$sidebar_collapsed = $sidebar_collapsed ?? (($_COOKIE['sidebarState'] ?? 'collapsed') !== 'open');

$navLink = function (string $href, string $icon, string $label, bool $active, string $permAttr = '') {
    return '<a class="' . ($active ? 'active' : '') . '" href="' . $href . '"' . $permAttr
         . ' data-title="' . htmlspecialchars($label, ENT_QUOTES) . '"' . ($active ? ' aria-current="page"' : '') . '>'
         . '<i class="' . $icon . '"></i><span class="menu-text">' . htmlspecialchars($label) . '</span></a>';
};
?>
<link rel="stylesheet" href="../assets/css/sidebar.css">
<nav class="sidebar <?= $sidebar_collapsed ? 'collapsed' : 'open' ?>" id="sidebar" aria-label="Main navigation">

    <!-- HEADER -->
    <div class="sidebar-header">
        <span class="sb-mark" aria-hidden="true">IT</span>
        <span class="sb-brand logo-full">
            <b>ITSM</b>
            <small>IT Service Portal</small>
        </span>
    </div>

    <div class="sb-scroll">
        <div class="menu-group-title">Overview</div>
        <?= $navLink('?page=announcement/announcements', 'bi bi-megaphone', 'Announcements', $page == 'announcement/announcements', ' data-perm="announce.view" data-nb="announce"') ?>

        <div class="menu-group-title">My work</div>
        <?= $navLink('?page=ticket/all_tickets', 'bi bi-ticket-perforated', 'My Tickets', $page == 'ticket/all_tickets', ' data-perm="tickets.view_own" data-nb="ticket"') ?>
        <?= $navLink('?page=transaction/transactions', 'bi bi-laptop', 'Issued Assets', $page == 'transaction/transactions', ' data-perm="mytx.view" data-nb="issued"') ?>

        <div class="menu-group-title">Requests</div>
        <?= $navLink('?page=ticket/requests', 'bi bi-file-earmark-text', 'IT LMR', $page == 'ticket/requests', ' data-perm="itlmr.view_own" data-nb="it_lmr"') ?>
        <?= $navLink('?page=ticket/purch_lmr', 'bi bi-cart3', 'Purchasing LMR', $page == 'ticket/purch_lmr', ' data-perm-any="purch.view_own purch.view_dept purch.view_group purch.view_all" data-nb="purch"') ?>

        <div class="menu-group-title">Support</div>
        <?= $navLink('?page=feedback', 'bi bi-chat-square-text', 'Feedback', $page == 'feedback', ' data-nb="feedback"') ?>
        <?= $navLink('?page=help/center', 'bi bi-question-circle', 'Help Center', $page == 'help/center') ?>
        <?= $navLink('?page=about', 'bi bi-info-circle', 'About ITSM', $page == 'about') ?>
    </div>

    <!-- FOOTER -->
    <div class="sidebar-footer">
        <a class="sb-logout" href="logout.php" data-title="Log out"><i class="bi bi-box-arrow-right"></i><span class="menu-text">Log out</span></a>
        <div class="sb-credit">Developed by <strong class="footer-text">Aljon Cardeno</strong></div>
    </div>
</nav>
<script src="../assets/js/sidebar.js"></script>
