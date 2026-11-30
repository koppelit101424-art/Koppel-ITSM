<?php
/*
 * ============================================================================
 *  PING (connection check)
 * ============================================================================
 *  ANO ITO : Pinakamagaan na sagot ng server. Ginagamit ng
 *            assets/js/net_status.js para malaman kung may koneksyon pa
 *            sa server (No internet / Reconnecting / Connected).
 *            WALANG session / login / database: hindi nito ina-update ang
 *            "last activity" ng user at mabilis itong sumagot.
 *
 *  GAMIT   : GET ../ping.php?t=<timestamp>   (mula sa admin/ o user/)
 *
 *  DATA    : Wala.
 *
 *  OUTPUT  : HTTP 204 (walang laman), hindi naka-cache.
 * ============================================================================
 */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
http_response_code(204);
