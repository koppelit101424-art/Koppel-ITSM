<?php
/*
 * ============================================================================
 *  PURCHASING LMR - CREATE LMR (lumang page -> pop-up na)
 * ============================================================================
 *  ANO ITO : Pop-up na ang "Create LMR" sa Purchasing LMR page
 *            (shared/purchasing/lmr_list.php #purchCreateModal; save:
 *            shared/purchasing/create_request.php). Ang lumang link /
 *            bookmark ay dinadala roon, at kusang bubukas ang pop-up.
 *
 *  GAMIT   : Tinatawag ng placeholder:
 *              user/ticket/includes/add_purch_request.php
 *              admin/ticket/includes/add_purch_request.php
 *            (?page=ticket/includes/add_purch_request)
 *
 *  DATA    : Wala.
 *
 *  OUTPUT  : Redirect sa ?page=ticket/purch_lmr&create=1
 * ============================================================================
 */

if (!defined('ITSM_PORTAL') || !isset($conn)) {
    http_response_code(403);
    exit('Forbidden.');
}
?>
<script>location.replace('?page=ticket/purch_lmr&create=1');</script>
