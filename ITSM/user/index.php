<?php
/*
 * ============================================================================
 *  USER PORTAL ROUTER
 * ============================================================================
 *  ANO ITO : Nag-iisang pasukan ng user portal. Dito dumadaan ang lahat ng
 *            page at AJAX request ng user.
 *
 *  GAMIT   : index.php?page=<pangalan>   -> buong page (may sidebar/header)
 *            index.php?ajax=<pangalan>   -> data lang (walang HTML ng page)
 *
 *  DATA    : $_GET['page'], $_GET['ajax']. Login: includes/auth.php
 *
 *  OUTPUT  : HTML ng page, o ang sagot ng AJAX endpoint.
 *
 *  PAANO MAGDAGDAG NG AJAX : idagdag sa $ajax_endpoints sa ibaba.
 *  PAANO MAGDAGDAG NG PAGE : idagdag sa switch($page) sa ibaba.
 * ============================================================================
 */

// Maiikling URL (/user/tickets) at redirect ng mga lumang ?page= link
require_once __DIR__ . '/../shared/deploy/slot.php';
require_once __DIR__ . '/../shared/helpers/portal.php';
itsm_route_boot('user');

$page = $_GET['page'] ?? 'announcements';

include "includes/auth.php";


/*
 * LUMANG FULL PAGE NG PURCHASING LMR (hal. link sa email) -> bagong view sa
 * Purchasing LMR page. Ang POST (lumang form) ay hindi ginagalaw.
 */
if ($page === 'ticket/view_purch_request' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && (int) ($_GET['request_id'] ?? 0) > 0) {
    header('Location: index.php?page=ticket/purch_lmr&request_id=' . (int) $_GET['request_id']);
    exit;
}


/*
 * SUBMIT GUARD: harang sa EKSAKTONG parehong POST na pumasok ulit sa loob
 * ng 3 segundo (double-click / retry ng mabagal na internet).
 * Nasa itaas ito para walang HTML na lumabas bago ang harang.
 * Code: shared/helpers/submit_guard.php
 */
require_once __DIR__ . '/../shared/helpers/submit_guard.php';
itsm_submit_guard();


/* Estado ng release (release_banner.js): may bagong version ba */
if (($_GET['ajax'] ?? '') === 'release_state') {
    itsm_slot_state_out();
}

/* KEEPALIVE: tinatawag ng JS habang may ginagawa ang user */
if (($_GET['ajax'] ?? '') === 'keepalive') {
    http_response_code(204); // OK, walang laman
    exit;
}


/*
 * ============================================================================
 *  AJAX ENDPOINTS
 * ============================================================================
 *  ANO ITO : Listahan ng mga "?ajax=" na tinatawag ng JavaScript.
 *            Nandito ito SA ITAAS, bago ang kahit anong HTML, para ang
 *            sagot ay ang data lang ng endpoint. (Dati, kasama sa bawat
 *            sagot ang buong <head> ng page.)
 *
 *  GAMIT   : fetch('?ajax=fetch_tickets')
 *
 *  DATA    : pangalan sa URL  =>  file na tatakbo
 *
 *  OUTPUT  : Kung ano ang i-echo ng file (HTML na piraso o JSON), tapos
 *            exit agad. Kapag hindi kilala ang pangalan, tuloy sa page.
 * ============================================================================
 */
$ajax_endpoints = [
    // Ticket list at ticket view
    'fetch_tickets'         => 'ticket/includes/fetch_tickets.php',         // rows ng "My Tickets"
    'get_ticket'            => 'ticket/includes/get_ticket.php',            // laman ng View Ticket pop-up
    'search_messages'       => 'ticket/includes/search_messages.php',       // search sa conversation
    'pin_message'           => 'ticket/includes/pin_message.php',           // pin / unpin ng mensahe
    'get_messages'          => 'ticket/includes/get_messages.php',          // page ng chat (previous / newer)
    'ticket_delta'          => 'ticket/includes/ticket_delta.php',          // mga bago mula sa cursor (realtime sync)
    'send_message'          => 'ticket/includes/send_message.php',          // magpadala ng mensahe
    'rate_ticket'           => 'ticket/crud/rate_ticket.php',               // CSAT rating
    'confirm_ticket'        => 'ticket/crud/confirm_ticket.php',            // Resolved / Not resolved ng customer
    'reopen_ticket'         => 'ticket/crud/reopen_ticket.php',             // Request to reopen (may reason)
    'update_ticket_status'  => 'ticket/includes/update_ticket_status.php',  // isara ang ticket

    // Paggawa ng ticket
    'save_ticket'           => 'ticket/crud/save_ticket.php',               // Create Ticket pop-up (all_tickets.php)
    'ai_ticket'             => 'ticket/includes/ai_ticket.php',             // ticket mula sa chat bot

    // IT LMR (pop-up sa ticket/requests.php)
    'save_lmr'              => 'ticket/crud/save_lmr.php',                  // Create / Edit ng sariling LMR
    'get_lmr_details'       => 'ticket/includes/get_lmr_details.php',       // Details pop-up (history, recommendations, issued)

    // Permissions: ihinto ang "View as" ng admin (kapag naka-login din dito)
    'perm_view_as_exit'     => '../shared/permissions/view_as_exit.php',
    'perm_pov_options'      => '../shared/permissions/view_as_switch.php',
    'perm_pov_switch'       => '../shared/permissions/view_as_switch.php',

    'announcement_feedback' => '../shared/announcements/feedback_api.php',  // Announcements: Acknowledge + comments
    'feedback'              => '../shared/feedback/api.php',                 // Feedback: submit, mga report ko, usapan
    'help'                  => '../shared/help/api.php',                     // Help Center: tanong, articles, AI, insights
    'get_welcome'           => '../shared/welcome/api.php',                  // Welcome / Quick view pop-up
    'notifications'         => '../shared/notifications/api.php',            // bell: listahan + basa na
    'signature_api'         => '../admin/signature/signature_api.php',       // My Signatures (iisang file sa admin)
    'profile_api'           => '../shared/profile/profile_api.php',          // My profile: pangalan, Employee ID, email

    // Logs: bawat click / input / validation (assets/js/ui_tracker.js)
    'ui_log'                => '../shared/logs/ui_log.php',
];

$ajax = $_GET['ajax'] ?? '';

if (isset($ajax_endpoints[$ajax])) {
    include $ajax_endpoints[$ajax];
    exit;
}


/* PRINT PAGES (NO SIDEBAR / HEADER) */
$print_pages = [
    "ticket/includes/print_request",
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ITSM</title>
<link rel="icon" type="image/x-icon" href="../assets/img/Koppel_bip.ico">
<!-- Walang "pangit muna" pagka-reload: nakatago ang laman hanggang handa -->
<link rel="stylesheet" href="../assets/css/page_boot.css">
<?= itsm_routes_script('user') ?>
<script src="../assets/js/page_boot.js"></script>
<link href="../assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
<link href="../assets/vendor/bootstrap-icons/bootstrap-icons.min.css" rel="stylesheet">
<link rel="stylesheet" href="../assets/vendor/fontawesome/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&display=swap" rel="stylesheet">

<!-- DataTables CSS -->
<link rel="stylesheet" href="../assets/vendor/datatables/css/dataTables.bootstrap5.min.css">

<!-- DataTables JS -->
<script src="../assets/vendor/jquery/jquery.min.js"></script>
<script src="../assets/vendor/datatables/js/jquery.dataTables.min.js"></script>
<script src="../assets/vendor/datatables/js/dataTables.bootstrap5.min.js"></script>

<script src="../assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>

<?php if ($page !== 'login'): ?>
<!-- PAGE NAV: lipat ng page nang walang buong reload + progress bar sa itaas.
     Dapat pagkatapos ng jQuery/Bootstrap at bago ang lahat ng iba (form_guard.js) -->
<link rel="stylesheet" href="../assets/css/page_nav.css">
<script src="../assets/js/page_nav.js"></script>
<?php endif; ?>

<link rel="stylesheet" href="../assets/css/main.css">
<link rel="stylesheet" href="../assets/css/mobile_sidebar.css">
<link rel="stylesheet" href="../assets/css/header.css">
<link rel="stylesheet" href="../assets/css/ticket.css">
<link rel="stylesheet" href="../assets/css/modal.css">
<!-- Connection bar (No internet / Reconnecting) + loading + walang dobleng submit -->
<link rel="stylesheet" href="../assets/css/net_status.css">
<!-- GUIDED TOURS (Help Center): driver.js 1.14 (MIT, lokal) + tours.js -->
<link rel="stylesheet" href="../assets/vendor/driverjs/driver.css">
<script src="../assets/vendor/driverjs/driver.js.iife.js" defer></script>
<script src="../assets/js/tours.js" defer></script>
<?php if ($page !== 'login'): ?>
<!-- Toast notifications (kanang-ibaba): showToast(), ?msg= at .alert -> toast -->
<link rel="stylesheet" href="../assets/css/toast.css">
<script src="../assets/js/toast.js"></script>
<?php if (!empty($_SESSION['itsm_dummy_mail'])): /* STAGING: dummy email (shared/helpers/mailer.php) -> toast */ ?>
<script>itsmDummyMail(<?= json_encode($_SESSION['itsm_dummy_mail'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>);</script>
<?php unset($_SESSION['itsm_dummy_mail']); endif; ?>
<?php endif; ?>
<?php if ($page !== 'login'): ?>
<!-- Confirm pop-up (Bootstrap) na may warning icon: itsmConfirm({...}) -->
<script src="../assets/js/confirm_modal.js"></script>
<!-- UI TRACKER: bawat click, input (pagkatapos mag-edit), dropdown, search,
     validation at mensahe -> Logs (assets/js/ui_tracker.js) -->
<script src="../assets/js/ui_tracker.js" defer></script>
<?php
/*
 * PERMISSIONS: listahan ng BAWAL sa user na ito (mga module na naka-ON lang),
 * para i-gray out / itago ng perm_gate.js ang mga button, input at view.
 * Code: shared/helpers/permissions.php, assets/js/perm_gate.js
 */
require_once __DIR__ . '/../shared/helpers/permissions.php';
if (!isset($conn)) { include __DIR__ . '/includes/db.php'; }
echo perm_boot_script($conn);
?>
<link rel="stylesheet" href="../assets/css/perm_gate.css">
<script src="../assets/js/perm_gate.js"></script>
<!-- Feedback: "Mark on the page" (kahon + note habang nagre-report) at "Show on page" -->
<link rel="stylesheet" href="../assets/css/consult_mode.css">
<script src="../assets/js/mark_anchor.js?v=<?= @filemtime(__DIR__ . '/../assets/js/mark_anchor.js') ?>" defer></script>   <!-- kahon na nakadikit sa mismong element (bago ang feedback_mark / consult_mode) -->
<script src="../assets/js/feedback_mark.js?v=<?= @filemtime(__DIR__ . '/../assets/js/feedback_mark.js') ?>" defer></script>
<?php endif; ?>
<!-- Status ng koneksyon: assets/js/net_status.js (dapat bago ang form_guard.js) -->
<script src="../assets/js/net_status.js"></script>
<!-- Walang dobleng submit, loading bar, busy na button, alert() -> toast -->
<script src="../assets/js/form_guard.js"></script>
<link rel="stylesheet" href="../assets/css/chat_bot.css">
</head>

<body>
<?php
$isPrintPage = in_array($page, $print_pages);
?>

<?php if($page != "login" && !$isPrintPage): ?>
    <?php include "sidebar.php"; ?>
<script>itsmBoot.sidebar();</script><!-- estado ng sidebar bago makita ang page -->
    <div class="main">
    <?php include "header.php"; ?>
<?php endif; ?>
        <div class="content">
            <?php
                switch($page){
                    case "feedback":
                        include "feedback/feedback.php";
                        break;
                    case "about":
                        include "about/about.php";
                        break;
                    case "help/center":
                        include "help/center.php";
                        break;
                    case "announcement/announcements":
                        include "announcement/announcements.php";
                        break;
                    // Tickets
                    case "ticket/all_tickets":
                        include "ticket/all_tickets.php";
                        break;
                    case "ticket/view":   // lumang link: My Tickets + bukas ang View Ticket pop-up
                        $_GET['open'] = (int) ($_GET['ticket_id'] ?? 0);
                        include "ticket/all_tickets.php";
                        break;
                    case "ticket/includes/add":   // lumang link: My Tickets + bukas ang Create Ticket pop-up
                        $_GET['create'] = $_GET['type'] ?? 'incident';
                        include "ticket/all_tickets.php";
                        break;
                    case "ticket/requests":
                        include "ticket/requests.php";
                        break;
                    case "ticket/purch_lmr":
                        include "ticket/purch_lmr.php";
                        break;
                    case "signature":                          // My Signatures (iisang file sa admin)
                        include "../admin/signature/signature.php";
                        break;
                    case "profile":                            // My profile (shared)
                        include "../shared/profile/profile_page.php";
                        break;

                   case "ticket/view_request":
                        include "ticket/view_request.php";
                        break;
                   case "ticket/view_purch_request":
                        include "ticket/view_purch_request.php";
                        break;
                   case "ticket/preview_purch_attachment":
                        include "ticket/preview_purch_attachment.php";
                        break;
                   case "ticket/preview_po_attachment":
                        include "ticket/preview_po_attachment.php";
                        break;
                    case "ticket/includes/edit_request":
                        include "ticket/includes/edit_request.php";
                        break;
                  case "ticket/includes/edit_it_request":    // pop-up na: buksan ang IT LMR at ang Edit
                        echo '<script>location.replace("?page=ticket/requests&edit=' . (int) ($_GET['request_id'] ?? 0) . '");</script>';
                        break;
                     case "ticket/includes/update_purch_request":
                        include "ticket/includes/update_purch_request.php";
                        break;
                     case "ticket/includes/update_it_request":
                        include "ticket/includes/update_it_request.php";
                        break;
                    case 'ticket/includes/print_request':
                        include 'ticket/includes/print_request.php';
                        break;
                    case 'ticket/includes/print_purch_request':
                        include 'ticket/includes/print_purch_request.php';
                        break;
                    case "ticket/includes/add_request":        // pop-up na: buksan ang IT LMR at ang Create
                        echo '<script>location.replace("?page=ticket/requests&create=1' . (!empty($_GET['ticket_id']) ? '&ticket_id=' . (int) $_GET['ticket_id'] : '') . '");</script>';
                        break;
                     case "ticket/includes/download_purch_attachments":
                        include "ticket/download_purch_attachments.php";
                        break;                       
                    case "ticket/includes/add_purch_request":
                        include "ticket/includes/add_purch_request.php";
                        break;
                    case "transaction/transactions":
                        include "transaction/transactions.php";
                        break;
                }
            ?>
        </div>
<?php if($page != "login" && !$isPrintPage): ?>
</div>
<?php endif; ?>

<script>
    document.addEventListener("DOMContentLoaded", function(){

        const sidebar = document.getElementById("sidebar");

        // On page load, apply saved state without triggering transitions
        const savedState = localStorage.getItem("sidebarState");
        if(savedState === "open"){
            sidebar.classList.remove("collapsed");
            sidebar.classList.add("open");
        } else {
            sidebar.classList.add("collapsed");
            sidebar.classList.remove("open");
        }

        // Toggle sidebar
        window.toggleSidebar = function(){
            if(sidebar.classList.contains("collapsed")){
                sidebar.classList.remove("collapsed");
                sidebar.classList.add("open");
                localStorage.setItem("sidebarState","open");
            } else {
                sidebar.classList.add("collapsed");
                sidebar.classList.remove("open");
                localStorage.setItem("sidebarState","collapsed");
            }
        }

        // Dropdowns (unchanged)
        document.querySelectorAll(".dropdown-btn").forEach(btn => {
            btn.addEventListener("click", function(e){
                e.preventDefault();

                let submenu = this.nextElementSibling;

                document.querySelectorAll(".submenu").forEach(menu => {
                    if(menu !== submenu){
                        menu.classList.remove("show");
                    }
                });

                submenu.classList.toggle("show");
            });
        });

    });

</script>
<!-- mobile toggle -->
<script>
document.addEventListener("DOMContentLoaded", function() {

    const sidebar = document.getElementById("sidebar");
    const overlay = document.querySelector(".sidebar-overlay");
    const mobileToggleButtons = document.querySelectorAll(".btn-mobile-toggle");

    if (!overlay) return;   // walang drawer overlay sa page na ito

    // Toggle drawer
    mobileToggleButtons.forEach(btn => {
        btn.addEventListener("click", function() {
            sidebar.classList.add("drawer-open");
            overlay.classList.add("active");
        });
    });

    // Close drawer on overlay click
    overlay.addEventListener("click", function() {
        sidebar.classList.remove("drawer-open");
        overlay.classList.remove("active");
    });

});
</script>

<?php if ($page !== 'login'): ?>
<?php /* Bagong release: "Log in again" (Production 1 / 2) */ ?>
<script src="../assets/js/release_banner.js" data-slot="<?= itsm_slot() ?>" defer></script>
<?php endif; ?>
<?php if ($page !== 'login'): ?>
<script>
/* HEARTBEAT: sinasabi sa server na may ginagawa pa ang user */
(function () {
    const PING_EVERY = 5 * 60 * 1000; // max 1 ping kada 5 minuto
    let lastPing = Date.now();
    let active = false;
    let warned = false;

    ['keydown', 'input', 'click', 'scroll', 'mousemove', 'touchstart'].forEach(function (evt) {
        document.addEventListener(evt, function () { active = true; }, { passive: true });
    });

    setInterval(function () {
        if (!active || Date.now() - lastPing < PING_EVERY) return;
        active = false;
        lastPing = Date.now();

        fetch('index.php?ajax=keepalive', { credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) {
                if (r.status !== 204 && !warned) {
                    warned = true;
                    alert('Session Expired. Please log in again.');
                }
            })
            .catch(function () {});
    }, 30 * 1000); // check kada 30 segundo
})();
</script>
<?php endif; ?>


