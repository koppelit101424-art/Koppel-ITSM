<?php
/*
 * ============================================================================
 *  ADMIN PORTAL ROUTER
 * ============================================================================
 *  ANO ITO : Nag-iisang pasukan ng admin portal. Dito dumadaan ang lahat ng
 *            page at AJAX request ng admin / agent / manager.
 *
 *  GAMIT   : index.php?page=<pangalan>   -> buong page (may sidebar/header)
 *            index.php?ajax=<pangalan>   -> data lang (walang HTML ng page)
 *
 *  DATA    : $_GET['page'], $_GET['ajax']. Login: ../includes/auth.php
 *
 *  OUTPUT  : HTML ng page, o ang sagot ng AJAX endpoint.
 *
 *  PAANO MAGDAGDAG NG AJAX : idagdag sa $ajax_endpoints sa ibaba.
 *  PAANO MAGDAGDAG NG PAGE : idagdag sa switch($page) sa ibaba.
 * ============================================================================
 */

// Maiikling URL (/admin/tickets) at redirect ng mga lumang ?page= link
require_once __DIR__ . '/../shared/deploy/slot.php';
require_once __DIR__ . '/../shared/helpers/portal.php';
itsm_route_boot('admin');

$page = $_GET['page'] ?? 'dashboard';

include "../includes/auth.php";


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
 *  GAMIT   : fetch('?ajax=get_ticket&ticket_id=5')
 *
 *  DATA    : pangalan sa URL  =>  file na tatakbo
 *
 *  OUTPUT  : Kung ano ang i-echo ng file (HTML na piraso o JSON), tapos
 *            exit agad. Kapag hindi kilala ang pangalan, tuloy sa page.
 * ============================================================================
 */
$ajax_endpoints = [
    // Tickets
    'get_ticket'            => 'ticket/includes/get_ticket.php',            // laman ng View Ticket pop-up
    'ticket_delta'          => 'ticket/includes/ticket_delta.php',          // mga bago mula sa cursor (realtime sync)
    'search_messages'       => 'ticket/includes/search_messages.php',       // search sa conversation
    'pin_message'           => 'ticket/includes/pin_message.php',           // pin / unpin ng mensahe
    'get_messages'          => 'ticket/includes/get_messages.php',          // page ng chat (previous / newer)
    'ticket_row'            => 'ticket/includes/ticket_row.php',            // isang row ng listahan (realtime)
    'send_message'          => 'ticket/includes/send_message.php',          // magpadala ng mensahe
    'save_ticket'           => 'ticket/crud/save_ticket.php',               // AJAX Create Ticket (pop-up)
    'settings_api'          => 'settings/settings_api.php',                 // AJAX save ng Settings page
    'signature_api'         => 'signature/signature_api.php',               // My Signatures (list, save, preset, QR, image)
    'profile_api'           => '../shared/profile/profile_api.php',         // My profile: pangalan, Employee ID, email
    'announcement_api'      => 'announcement/announcement_api.php',         // Announcements: save, pin, delete, feed
    'announcement_feedback' => '../shared/announcements/feedback_api.php',  // Announcements: Acknowledge + comments
    'about'                 => '../shared/about/api.php',                    // About ITSM: contributors
    'feedback'              => '../shared/feedback/api.php',                 // Issues (feedback ng users) + GitHub
    'help'                  => '../shared/help/api.php',                     // Help Center: tanong, articles, AI, insights
    'get_welcome'           => '../shared/welcome/api.php',                  // Welcome / Quick view pop-up
    'notifications'         => '../shared/notifications/api.php',            // bell: listahan + basa na
    'fetch_subject_details' => 'ticket/includes/fetch_subject_details.php', // options ng napiling subject
    'update_status_lmr'     => 'ticket/includes/update_status_lmr.php',     // status ng IT LMR (isa o marami)
    'lmr_approval'          => 'ticket/includes/lmr_approval_api.php',      // IT LMR: Approve (Pre-approver / IT Supervisor) + Settings
    'save_request'          => 'ticket/crud/save_request.php',              // AJAX Create / Edit IT LMR (pop-up)
    'delete_requests'       => 'ticket/crud/delete_requests.php',           // AJAX Delete IT LMR (isa o marami)
    'get_lmr_details'       => 'ticket/includes/get_lmr_details.php',       // Details pop-up ng IT LMR (history + recommendations)
    'add_lmr_recommendation'=> 'ticket/includes/add_lmr_recommendation.php', // comment box ng Recommendations (Details pop-up)
    'get_lmr_open_items'    => 'ticket/includes/get_lmr_open_items.php',    // kusang LMR link (link status) sa Issue pop-up ng Assets
    'get_lmr_units'         => 'ticket/includes/get_lmr_units.php',         // mga asset ng requestor (Date Purchased sa Create / Edit LMR)
    'lmr_issuance'          => 'ticket/includes/lmr_issuance.php',          // Link / Unlink ng Issuance sa IT LMR item
    'export_tickets'        => 'ticket/includes/export_tickets.php',        // CSV ng All / Assigned Tickets
    'sla_ticket_logs'       => 'ticket/includes/sla_ticket_logs.php',       // detalye ng SLA bawat admin
    'sla_data'              => 'ticket/includes/sla_data.php',              // laman ng SLA page sa bagong petsa (AJAX)

    // Inventory
    'get_desktop_details'   => 'inventory/includes/get_desktop_details.php', // detalye ng isang desktop
    'save_desktop'          => 'inventory/crud/save_desktop.php',            // AJAX Add / Edit Desktop
    'assign_desktops'       => 'inventory/crud/assign_desktops.php',         // AJAX assign / reassign / unassign (isa o marami)
    'generate_desktop_qr'   => 'inventory/includes/generate_desktop_qr.php', // AJAX Generate QR ng desktops (toast / problem pop-up)
    'get_models'            => 'inventory/includes/get_models.php',          // models ng napiling brand
    'save_item'             => 'inventory/crud/add_item.php',                // AJAX save ng Add New Item
    'save_items'            => 'inventory/crud/add_items_bulk.php',          // AJAX save ng Add Item (isa o maraming unit / group)
    'check_serials'         => 'inventory/includes/check_serials.php',      // alin sa mga serial ang nasa database na (Add Item)
    'delete_items'          => 'inventory/crud/bulk_delete_items.php',       // bulk delete (admin lang)
    'get_item'              => 'inventory/includes/get_item.php',            // laman ng Edit/Borrow/Issue pop-up
    'update_item'           => 'inventory/crud/edit_item.php',               // AJAX save ng Edit Item
    'borrow_item'           => 'inventory/crud/borrow_item.php',             // AJAX save ng Borrow
    'issue_item'            => 'inventory/crud/issue_item.php',              // AJAX save ng Issue
    'issue_items'           => 'inventory/crud/issue_items.php',             // AJAX Issue / Borrow ng maraming item (isang issuance)
    'return_items'          => 'inventory/crud/return_items.php',            // AJAX Return ng ilang item ng isang issuance
    'update_issuance'       => 'inventory/crud/edit_issuance.php',           // AJAX Edit ng buong issuance (hindi bawat item)
    'issuable_items'        => 'inventory/includes/issuable_items.php',      // items na puwedeng ibigay + IT LMR ng user (Issue Items pop-up)
    'update_transaction'    => 'inventory/crud/edit_transaction.php',        // AJAX save ng Edit Transaction (Issuance)
    'return_transaction'    => 'inventory/crud/return_item.php',             // AJAX save ng Return Item (Issuance)
    // Asset history / status / audit / data check (inventory/includes/asset_api.php)
    'asset_history'         => 'inventory/includes/asset_api.php',           // History (item / desktop / user)
    'asset_options'         => 'inventory/includes/asset_api.php',           // pagpipilian: locations, desktops, status
    'asset_update'          => 'inventory/includes/asset_api.php',           // Change status / Move location / Install in desktop
    'asset_restore'         => 'inventory/includes/asset_api.php',           // Archive -> Restore
    'asset_desktop_parts'   => 'inventory/includes/asset_api.php',           // parts ng desktop + posibleng tugma
    'asset_type_mode'       => 'inventory/includes/asset_api.php',           // tracking ng item type (asset / consumable)
    'asset_audit_list'      => 'inventory/includes/asset_api.php',           // Audit: listahan
    'asset_audit_start'     => 'inventory/includes/asset_api.php',           // Audit: simulan
    'asset_audit_get'       => 'inventory/includes/asset_api.php',           // Audit: found / not found
    'asset_audit_scan'      => 'inventory/includes/asset_api.php',           // Audit: isang scan
    'asset_audit_undo'      => 'inventory/includes/asset_api.php',           // Audit: alisin ang scan
    'asset_audit_finish'    => 'inventory/includes/asset_api.php',           // Audit: tapusin (+ Mark missing)
    'asset_check'           => 'inventory/includes/asset_api.php',           // Data check
    'credential_secret'     => 'inventory/includes/credential_api.php',      // password ng credential (show / copy; nilo-log)
    'export_credentials'    => 'inventory/includes/credential_api.php',      // CSV ng credentials (lahat o naka-filter)
    'import_credentials'    => 'inventory/includes/credential_api.php',      // import ng CSV ng credentials
    'credential_get'        => 'inventory/includes/credential_api.php',      // Details pop-up ng credential
    'credential_save'       => 'inventory/includes/credential_api.php',      // AJAX Add / Edit Credential (pop-up)
    'credential_delete'     => 'inventory/includes/credential_api.php',      // AJAX Delete Credential (admin)

    // Organization
    'user_profile'          => 'organization/includes/user_profile_data.php',  // laman ng user profile pop-up (admin lang)
    'user_get'              => 'organization/includes/user_api.php',           // Users: detalye (pop-up)
    'user_check_empid'      => 'organization/includes/user_api.php',           // Users: may gumagamit na ba ng Emp ID
    'user_save'             => 'organization/includes/user_api.php',           // Users: Add / Edit (pop-up)
    'user_password'         => 'organization/includes/user_api.php',           // Users: Change password (pop-up)
    'user_status'           => 'organization/includes/user_api.php',           // Users: Enable / Disable
    'user_delete'           => 'organization/includes/user_api.php',           // Users: Delete (kapag walang history)
    'user_bulk'             => 'organization/includes/user_api.php',           // Users: Enable / Disable / Delete ng mga napili
    'integ_settings'        => 'organization/includes/user_integration_api.php',  // Users > Integrations: kalagayan ng AD / Database
    'integ_settings_save'   => 'organization/includes/user_integration_api.php',  // Users > Integrations: AD sign-in / DB check ON-OFF
    'integ_test'            => 'organization/includes/user_integration_api.php',  // Users > Integrations: Test connection (AD / Database)
    'integ_check'           => 'organization/includes/user_integration_api.php',  // Users > Integrations: "Check" sa Add / Edit user (subok lang)

    // Permissions (admin lang; organization/includes/permissions_api.php)
    'perm_subjects'         => 'organization/includes/permissions_api.php',  // listahan ng department / position / user
    'perm_rules'            => 'organization/includes/permissions_api.php',  // mga setting ng isang subject
    'perm_save'             => 'organization/includes/permissions_api.php',  // i-save ang mga setting ng subject
    'perm_presets'          => 'organization/includes/permissions_api.php',  // built-in + naka-save na preset
    'perm_preset_save'      => 'organization/includes/permissions_api.php',  // Save as preset
    'perm_preset_delete'    => 'organization/includes/permissions_api.php',  // burahin ang preset
    'perm_check'            => 'organization/includes/permissions_api.php',  // Check access (resulta + dahilan)
    'perm_subject_add'      => 'organization/includes/permissions_api.php',  // magdagdag ng department / position
    'perm_impact'           => 'organization/includes/permissions_api.php',  // ilang user ang maaapektuhan bago i-ON
    'perm_enforce'          => 'organization/includes/permissions_api.php',  // Enforce switch bawat module
    'perm_impact_portal'    => 'organization/includes/permissions_api.php',  // Enforce all: alin ang walang pinapayagan
    'perm_enforce_portal'   => 'organization/includes/permissions_api.php',  // Enforce all bawat portal (User / Admin)
    'perm_subject_remove'   => 'organization/includes/permissions_api.php',  // alisin ang idinagdag (0 user lang)
    'perm_order_save'       => 'organization/includes/permissions_api.php',  // hierarchy ng positions (drag & drop)
    'perm_subject_users'    => 'organization/includes/permissions_api.php',  // mga user ng position / department (modal)
    'perm_subject_rename'   => 'organization/includes/permissions_api.php',  // palitan ang pangalan (pati sa account ng users)
    'perm_subject_delete'   => 'organization/includes/permissions_api.php',  // burahin (blangko sa account ng users)
    'perm_group_save'       => 'organization/includes/permissions_api.php',  // groups ng positions
    'netmon_list'           => 'netmon/netmon_api.php',                // Network Monitor
    'netmon_get'            => 'netmon/netmon_api.php',                // Network Monitor
    'netmon_chart'          => 'netmon/netmon_api.php',                // Network Monitor
    'netmon_events'         => 'netmon/netmon_api.php',                // Network Monitor
    'netmon_save'           => 'netmon/netmon_api.php',                // Network Monitor
    'netmon_clone'          => 'netmon/netmon_api.php',                // Network Monitor
    'netmon_delete'         => 'netmon/netmon_api.php',                // Network Monitor
    'netmon_pause'          => 'netmon/netmon_api.php',                // Network Monitor
    'netmon_maint'          => 'netmon/netmon_api.php',                // Network Monitor
    'netmon_check'          => 'netmon/netmon_api.php',                // Network Monitor
    'netmon_manual'         => 'netmon/netmon_api.php',                // Network Monitor (Manual type)
    'netmon_push_token'     => 'netmon/netmon_api.php',                // Network Monitor (Push URL)
    'netmon_export'         => 'netmon/netmon_api.php',                // Network Monitor (backup file)
    'netmon_import'         => 'netmon/netmon_api.php',                // Network Monitor (backup file)
    'netmon_secret'         => 'netmon/netmon_api.php',                // Network Monitor
    'pcinv_list'            => 'pcinv/pcinv_api.php',                 // PC Inventory
    'pcinv_get'             => 'pcinv/pcinv_api.php',                 // PC Inventory
    'pcinv_scan'            => 'pcinv/pcinv_api.php',                 // PC Inventory (Scan now)
    'pcinv_save'            => 'pcinv/pcinv_api.php',                 // PC Inventory (edit)
    'pcinv_delete'          => 'pcinv/pcinv_api.php',                 // PC Inventory
    'pcinv_link'            => 'pcinv/pcinv_api.php',                 // PC Inventory (link asset)
    'pcinv_rdp'             => 'pcinv/pcinv_api.php',                 // PC Inventory (Connect RDP -> .rdp)
    'pcinv_cred'            => 'pcinv/pcinv_api.php',                 // PC Inventory (credential vault)
    'consult_list'          => 'consult/consult_api.php',             // System Consultations
    'consult_get'           => 'consult/consult_api.php',             // System Consultations
    'consult_meta'          => 'consult/consult_api.php',             // System Consultations
    'consult_save'          => 'consult/consult_api.php',             // System Consultations
    'consult_status'        => 'consult/consult_api.php',             // System Consultations
    'consult_delete'        => 'consult/consult_api.php',             // System Consultations
    'consult_start'         => 'consult/consult_api.php',             // System Consultations
    'consult_exit'          => 'consult/consult_api.php',             // System Consultations
    'consult_notes'         => 'consult/consult_api.php',             // System Consultations
    'consult_note_save'     => 'consult/consult_api.php',             // System Consultations
    'consult_note_status'   => 'consult/consult_api.php',             // System Consultations
    'consult_note_delete'   => 'consult/consult_api.php',             // System Consultations
    'perm_user_roles'       => 'organization/includes/permissions_api.php',  // dagdag na roles ng user
    'perm_preview'          => 'organization/includes/permissions_api.php',  // resulta ng role combo (View as)
    'perm_view_as'          => 'organization/includes/permissions_api.php',  // simulan ang "View as"
    'perm_pov_start'        => 'organization/includes/permissions_api.php',  // View as USER: tunay na POV (read-only)
    'perm_view_as_exit'     => '../shared/permissions/view_as_exit.php',     // ihinto ang "View as" (walang check)
    'perm_pov_options'      => '../shared/permissions/view_as_switch.php',   // menu ng "Viewing as" bar (lipat)
    'perm_pov_switch'       => '../shared/permissions/view_as_switch.php',   // lumipat ng ginagaya habang naka-POV
    'ui_log'                => '../shared/logs/ui_log.php',                  // bawat click / input / validation -> Logs

    // Logs
    'fetch_logs'            => 'activity_logs/fetch_logs.php',                        // rows ng Logs page (admin lang)
    'fetch_db_audit'        => 'activity_logs/fetch_db_audit.php',                    // Logs > Database (MySQL audit log)
];

// Control Panel: sa staging lang (wala ang files nito sa production)
if (strpos(__DIR__, 'staging') !== false) { $ajax_endpoints['deploy'] = '../shared/deploy/api.php'; $ajax_endpoints['changelog'] = '../shared/changelog_api.php'; }

$ajax = $_GET['ajax'] ?? '';

if (isset($ajax_endpoints[$ajax])) {
    include $ajax_endpoints[$ajax];
    exit;
}


/*
 * ============================================================================
 *  POST ACTIONS NA DUMADAAN SA ?page= (walang HTML ng page sa sagot)
 * ============================================================================
 *  ANO ITO : Mga AJAX/POST na action na tinatawag gamit ang ?page=. Dati,
 *            kasama sa sagot ang buong <head> ng page bago ang JSON, kaya
 *            nabibigo ang res.json() ng JavaScript (hal. pagpalit ng status ng
 *            ticket). Ngayon, tumatakbo sila rito, bago ang HTML.
 *  GAMIT   : POST ?page=ticket/includes/update_ticket_field   (atbp. sa ibaba)
 *  DATA    : ang mismong file ng action
 *  OUTPUT  : JSON lang (o 403 JSON kapag walang permission)
 * ============================================================================
 */
$post_action_pages = [
    "ticket/includes/update_ticket_field",   // status / field ng ticket
    "ticket/includes/reassign_ticket",       // reassign ng ticket
    "ticket/includes/update_status",         // status ng IT LMR (request_tb)
];
if (in_array($page, $post_action_pages, true) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    include $page . ".php";
    exit;
}

/* LUMANG USERS FORMS -> pop-up na sa Users page (redirect bago ang HTML) */
if (in_array($page, ['organization/crud/add_user', 'organization/crud/edit_user', 'organization/crud/change_password', 'organization/crud/delete_user'], true)) {
    include $page . '.php';
    exit;
}

/* PRINT PAGES (NO SIDEBAR / HEADER) */
$print_pages = [
    "inventory/print/print_transaction",
    "inventory/print/print_transactions",
    "inventory/print/print_returned",
    "ticket/print/print_request",
    "inventory/print/print_issuance"     // slip ng isang issuance (maraming item)
];

if (in_array($page, $print_pages)) {
    include $page . ".php";
    exit;
}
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
<?= itsm_routes_script('admin') ?>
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
<!-- Confirm pop-up (Bootstrap) na may warning icon: itsmConfirm({...}) -->
<script src="../assets/js/confirm_modal.js"></script>
<?php
/*
 * PERMISSIONS: listahan ng BAWAL sa user na ito (mga module na naka-ON lang),
 * para i-gray out / itago ng perm_gate.js ang mga button, input at view.
 * Code: shared/helpers/permissions.php, assets/js/perm_gate.js
 */
require_once __DIR__ . '/../shared/helpers/permissions.php';
if (!isset($conn)) { include __DIR__ . '/../includes/db.php'; }
echo perm_boot_script($conn);
?>
<link rel="stylesheet" href="../assets/css/perm_gate.css">
<script src="../assets/js/perm_gate.js"></script>
<!-- Kahon + comment sa page: Consultation mode at "Mark on the page" ng feedback / issue -->
<link rel="stylesheet" href="../assets/css/consult_mode.css">
<script src="../assets/js/mark_anchor.js?v=<?= @filemtime(__DIR__ . '/../assets/js/mark_anchor.js') ?>" defer></script>   <!-- kahon na nakadikit sa mismong element (bago ang feedback_mark / consult_mode) -->
<script src="../assets/js/feedback_mark.js?v=<?= @filemtime(__DIR__ . '/../assets/js/feedback_mark.js') ?>" defer></script>
<?php if (function_exists('consult_active') && ($consultOn = consult_active())): /* CONSULTATION MODE: bar + kahon + comment (walang nase-save) */ ?>
<script>window.ITSM_CONSULT = <?= json_encode(['id' => (int) $consultOn['id'], 'code' => (string) $consultOn['code'], 'title' => (string) $consultOn['title']], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;</script>
<?php endif; ?>
<?php if (($_SESSION['user_type'] ?? '') === 'admin'): /* laging naka-load: itsmConsult.start() / stop() nang walang reload */ ?>
<script src="../assets/js/consult_mode.js?v=<?= @filemtime(__DIR__ . '/../assets/js/consult_mode.js') ?>" defer></script>
<?php endif; ?>
<?php if (($_SESSION['user_type'] ?? '') === 'admin'): ?>
<!-- User profile pop-up: click sa pangalan ng user = itsmUserProfile.open(id) -->
<link rel="stylesheet" href="../assets/css/user_profile.css">
<script src="../assets/js/user_profile.js" defer></script>
<?php endif; ?>
<?php
/*
 * FLOATING LIVE LOGS: maliit na box sa kanang ibaba (parang chat box) para sa
 * mga puwedeng tumingin ng Logs. Binubuksan sa Logs page (Float button).
 * Code: assets/js/logs_float.js, assets/css/logs_float.css
 */
if (perm_allowed($conn, 'logs.view', (($_SESSION['user_type'] ?? '') === 'admin'))): ?>
<link rel="stylesheet" href="../assets/css/logs_float.css">
<!-- Realtime logs: long polling, iisang koneksyon para sa lahat ng tab -->
<script src="../assets/js/logs_live.js" defer></script>
<script src="../assets/js/logs_float.js" defer></script>
<?php endif; ?>
<!-- UI TRACKER: bawat click, input (pagkatapos mag-edit), dropdown, search,
     validation at mensahe -> Logs (assets/js/ui_tracker.js) -->
<script src="../assets/js/ui_tracker.js" defer></script>
<?php endif; ?>
<!-- Status ng koneksyon: assets/js/net_status.js (dapat bago ang form_guard.js) -->
<script src="../assets/js/net_status.js"></script>
<!-- Walang dobleng submit, loading bar, busy na button, alert() -> toast -->
<script src="../assets/js/form_guard.js"></script>
</head>

<body>
<?php if($page != "login"): ?>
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
                    case "deploy":   // Control Panel: sa staging lang; sa iba, Dashboard
                        include strpos(__DIR__, 'staging') !== false ? "deploy/control_panel.php" : "dashboard.php";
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
                    // Inventory pages
                    case "inventory/all_assets":
                        include "inventory/all_assets.php";
                        break;
                    case "inventory/includes/generate_missing_qr":
                        include "inventory/includes/generate_missing_qr.php";
                        break;
                    case "inventory/transactions":
                        include "inventory/transactions.php";
                        break;
                    case "inventory/desktops":
                        include "inventory/desktops.php";
                        break;
                    case "inventory/credentials":
                        include "inventory/credentials.php";
                        break;
                    case 'inventory/asset_audit':             // Audit & Check (asset_ledger.php)
                        include 'inventory/asset_audit.php';
                        break;
                    case 'inventory/asset_listing':
                        include 'inventory/asset_listing.php';
                        break;

                    // Crud
                    case "inventory/crud/add_item":
                        include "inventory/crud/add_item.php";
                        break;
                    case "inventory/crud/copy_item":
                        include "inventory/crud/copy_item.php";
                        break;

                    // Lumang Add / Edit / Assign Desktop pages: pop-up na sa
                    // Desktops page (desktops.js ang nagbubukas ng pop-up)
                    case "inventory/crud/add_desktop":
                        echo "<script>location.replace('?page=inventory/desktops&add_desktop=1');</script>";
                        break;
                    case "inventory/crud/edit_desktop":
                        echo "<script>location.replace('?page=inventory/desktops&edit_desktop=" . (int) ($_GET['id'] ?? 0) . "');</script>";
                        break;
                    case "inventory/includes/assign_desktop":
                        echo "<script>location.replace('?page=inventory/desktops&assign_desktop=" . (int) ($_GET['id'] ?? 0) . "');</script>";
                        break;

                    case "inventory/crud/edit_item":
                        include "inventory/crud/edit_item.php";
                        break;

                    case "inventory/crud/delete_item":
                        include "inventory/crud/delete_item.php";
                        break;

                    case "inventory/crud/borrow_item":
                        include "inventory/crud/borrow_item.php";
                        break;


                    case "inventory/crud/issue_item":
                        include "inventory/crud/issue_item.php";
                        break;

                    case 'inventory/crud/return_item':
                        include 'inventory/crud/return_item.php';
                        break;

                    case 'process_return':   // luma: Return ay pop-up na sa Issuance
                        echo "<script>location.replace('?page=inventory/transactions');</script>";
                        break;

                    case 'inventory/crud/edit_transaction':
                        include 'inventory/crud/edit_transaction.php';
                        break;

                    // luma: Add / Edit / Delete Credential ay pop-up na sa Credentials page
                    case "inventory/crud/add_credential":
                        $credTo = !empty($_GET['cred_id']) ? '&edit_cred=' . (int) $_GET['cred_id'] : '&add_cred=1';
                        echo "<script>location.replace('?page=inventory/credentials{$credTo}');</script>";
                        break;
                    case "inventory/crud/delete_credential":
                        echo "<script>location.replace('?page=inventory/credentials');</script>";
                        break;
                    case "organization/crud/change_password":
                        include "organization/crud/change_password.php";
                        break;
                        
                    case "organization/crud/add_user":
                        include "organization/crud/add_user.php";
                        break;

                    case "organization/crud/edit_user":
                        include "organization/crud/edit_user.php";
                        break;

                    case "organization/crud/delete_user":
                        include "organization/crud/delete_user.php";
                        break;
                    case "organization/includes/user_assets":
                        include "organization/includes/user_assets.php";
                        break;
                    // Lumang delete link (GET): naka-AJAX na ang delete (?ajax=announcement_api)
                    case "announcement/crud/delete_announcement":
                        echo "<script>location.replace('?page=announcement/announcements');</script>";
                        break;
                        
                        
                    // Print
                    case 'inventory/print/print_transaction':
                        include 'inventory/print/print_transaction.php';
                        break;

                    case 'inventory/print/print_transactions':
                        include 'inventory/print/print_transactions.php';
                        break;

                    case 'inventory/print/print_issuance':
                        include 'inventory/print/print_issuance.php';
                        break;

                    case 'inventory/print/print_returned':
                        include 'inventory/print/print_returned.php';
                        break;
                    case 'ticket/print/print_request':
                        include 'ticket/print/print_request.php';
                        break;

                    // Tickets
                    case "ticket/all_tickets":
                        include "ticket/all_tickets.php";
                        break;

                    case "ticket/assigned_tickets":
                        include "ticket/assigned_tickets.php";
                        break;
                    
                    case "ticket/requests":
                        include "ticket/requests.php";
                        break;
                   case "ticket/purch_lmr":
                        include "ticket/purch_lmr.php";
                        break;
                    case "ticket/sla":
                        include "ticket/sla.php";
                        break;
                    
                    // Lumang SLA Settings page: nasa Settings page na (SLA & business hours)
                    case "ticket/sla_settings":
                        echo "<script>location.replace('?page=settings#sla');</script>";
                        break;
                    // Lumang link ng detalye: pop-up na sa SLA page (?ajax=sla_ticket_logs)
                    case "sla_ticket_logs":
                        echo "<script>location.replace('?page=ticket/sla');</script>";
                        break;


                    case "ticket/view_ticket":   // lumang link: listahan + bukas ang View Ticket pop-up
                        $_GET['open'] = (int) ($_GET['ticket_id'] ?? 0);
                        require_once __DIR__ . '/../shared/helpers/permissions.php';
                        include perm_allowed($conn, 'atickets.view_all', true) ? "ticket/all_tickets.php" : "ticket/assigned_tickets.php";
                        break;
                    case "ticket/view_request":
                        include "ticket/view_request.php";
                        break;
                   case "ticket/includes/add_purch_request":   // Create LMR ng Purchasing (shared/purchasing/add_request.php)
                        include "ticket/includes/add_purch_request.php";
                        break;

                   case "ticket/view_purch_request":
                        include "ticket/view_purch_request.php";
                        break;
                   case "ticket/preview_purch_attachment":
                        include "ticket/preview_purch_attachment.php";
                        break;
                    case "ticket/crud/save_recommendation":
                        include "ticket/crud/save_recommendation.php";
                        break;
                    case "ticket/crud/delete_recommendation":
                        include "ticket/crud/delete_recommendation.php";
                        break;
                    case "ticket/includes/update_ticket_field":
                        include "ticket/includes/update_ticket_field.php";
                        break;
                    case "ticket/includes/update_ticket_status":
                        include "ticket/includes/update_ticket_status.php";
                        break;
                    case "ticket/includes/update_status":
                        include "ticket/includes/update_status.php";
                        break;      // dati walang break: tumutuloy sa LMR Category page
                    // Dating "LMR Category" page: nasa Purchasing LMR > Settings >
                    // Request Categories na. Lumang link / bookmark -> doon dalhin.
                    case "ticket/lmr_category":
                    case "ticket/crud/add_request_category":
                    case "ticket/crud/edit_request_category":
                        echo "<script>location.replace('?page=ticket/purch_lmr&settings=categories');</script>";
                        break;
                    case "ticket/includes/reassign_ticket":
                        include "ticket/includes/reassign_ticket.php";
                        break;



                    // Lumang Create Ticket page: pop-up na sa All Tickets (ticket_form_modal.php)
                    case "ticket/crud/add_ticket":
                        $_GET['create'] = in_array($_GET['type'] ?? '', ['incident', 'service', 'change', 'material'], true) ? $_GET['type'] : 'incident';
                        $tlScope = 'all';
                        include "ticket/all_tickets.php";
                        break;

                    // Lumang Create / Edit / Delete LMR pages: pop-up na sa
                    // IT LMR page (assets/js/lmr_requests.js ang nagbubukas)
                    case "ticket/crud/add_request":
                        echo "<script>location.replace('?page=ticket/requests&create=1&ticket_id=" . (int) ($_GET['ticket_id'] ?? 0) . "');</script>";
                        break;
                    case "ticket/crud/edit_request":
                        echo "<script>location.replace('?page=ticket/requests&edit=" . (int) ($_GET['id'] ?? 0) . "');</script>";
                        break;
                    case "ticket/crud/delete_request":
                        echo "<script>location.replace('?page=ticket/requests');</script>";
                        break;
                    // Organization

                    case "organization/company":
                        include "organization/company.php";
                        break;

                    case "organization/departments":
                        include "organization/departments.php";
                        break;

                    case "organization/users":
                        include "organization/users.php";
                        break;


                    case "../forgot_password":
                        include "../forgot_password.php";
                        break;

                    case "../reset_password":
                        include "../reset_password.php";
                        break;

                    case "settings":
                    include "settings.php";
                    break;

                    case "signature":
                    include "signature/signature.php";
                    break;

                    case "profile":                            // My profile (shared)
                    include "../shared/profile/profile_page.php";
                    break;

                    // Permissions: sino ang puwedeng gumawa ng ano (admin lang; hindi pa enforced)
                    case "organization/permissions":
                    include "organization/permissions.php";
                    break;

                    // Logs: user logs + system logs (admin lang)
                    // System Consultations: talaan + Consultation mode (admin lang)
                    case "consultations":
                    include "consult/consultations.php";
                    break;

                    // Network Monitor: uptime ng internet ng branches at ng mga server (admin lang)
                    case "netmon/board":
                    include "netmon/board.php";
                    break;

                    case "netmon/incidents":
                    include "netmon/incidents.php";
                    break;

                    // PC Inventory: scan ng network + agent report + RDP (admin lang)
                    case "pcinv/devices":
                    include "pcinv/devices.php";
                    break;

                    case "logs":
                    include "activity_logs/logs.php";
                    break;

                    default:
                    include "dashboard.php";
                    break;
                }
            ?>
        </div>
<?php if($page != "login"): ?>
</div>
<?php endif; ?>
<!-- <script>
    document.addEventListener("DOMContentLoaded", function(){

        const sidebar = document.getElementById("sidebar");

        // Apply saved state immediately on page load
        const savedState = localStorage.getItem("sidebarState") || "collapsed";
        sidebar.classList.add(savedState);   // add "collapsed" or "open"
        sidebar.classList.remove(savedState === "collapsed" ? "open" : "collapsed");

        // Toggle sidebar
        window.toggleSidebar = function(){
            sidebar.classList.toggle("collapsed");

            if(sidebar.classList.contains("collapsed")){
                sidebar.classList.remove("open");
                localStorage.setItem("sidebarState","collapsed");
            } else {
                sidebar.classList.add("open");
                localStorage.setItem("sidebarState","open");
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
</script> -->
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
                e.stopPropagation(); // ✅ prevent bubbling
                this.classList.toggle("open");
                let submenu = this.nextElementSibling;

                // ✅ find only siblings inside same parent
                let parent = this.parentElement;

                parent.querySelectorAll(":scope > .submenu").forEach(menu => {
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


</body>
</html>