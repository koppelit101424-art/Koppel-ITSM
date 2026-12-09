<?php
/*
 * ============================================================================
 *  SUBMIT GUARD (server-side na harang sa dobleng submit)
 * ============================================================================
 *  ANO ITO : Hinaharang ang EKSAKTONG parehong POST (parehong page/ajax at
 *            parehong laman) na pumasok ulit sa loob ng ilang segundo mula
 *            sa iisang session. Hal. na-double-click ang Save, o na-retry
 *            ng mabagal na internet ang request. Ito ang huling harang;
 *            ang una ay ang assets/js/form_guard.js sa browser.
 *
 *  GAMIT   : require_once '../shared/helpers/submit_guard.php';
 *            itsm_submit_guard();   // sa router, PAGKATAPOS ng auth.php
 *                                   // at BAGO ang kahit anong HTML
 *
 *  DATA    : $_GET['page'] / $_GET['ajax'], $_POST, $_FILES (pangalan at
 *            laki lang). Naka-save sa $_SESSION['_itsm_submit_guard'].
 *            Ligtas sa sabay na request: naka-lock ang PHP session, kaya
 *            nakikita ng ikalawang request ang tatak ng una.
 *
 *            Kapag pumalya ang unang request (HTTP 4xx/5xx), binubura ang
 *            tatak nito para makasubok ulit agad ang user.
 *
 *  OUTPUT  : Walang ginagawa kapag OK. Kapag doble:
 *              AJAX   -> HTTP 429 + JSON { success:false, message }
 *              Form   -> HTTP 303 pabalik sa page na may
 *                        ?msg=...&msg_type=warning (lalabas bilang toast)
 * ============================================================================
 */

if (!function_exists('itsm_submit_guard')) {

    function itsm_submit_guard(int $window_seconds = 3): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            return;
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        $page = (string) ($_GET['page'] ?? '');
        $ajax = (string) ($_GET['ajax'] ?? '');

        // Hindi binabantayan: login, at mga "basa lang" na AJAX (fetch_/get_)
        // asset_audit_scan: puwedeng ulitin (ang pangalawang scan ay "Already scanned" lang)
        if ($page === 'login' || $ajax === 'keepalive' || $ajax === 'asset_audit_scan' || preg_match('/^(fetch|get)_/', $ajax)) {
            return;
        }

        // Tatak ng request: saan + ano ang laman (files: pangalan at laki lang)
        $files = [];
        foreach ($_FILES as $field => $f) {
            $files[$field] = [$f['name'] ?? '', $f['size'] ?? 0];
        }
        $key = hash('sha256', serialize([$page, $ajax, $_POST, $files]));

        $now  = time();
        $seen = $_SESSION['_itsm_submit_guard'] ?? [];

        // Linisin ang mga luma
        foreach ($seen as $k => $t) {
            if ($now - $t > $window_seconds) {
                unset($seen[$k]);
            }
        }

        if (isset($seen[$key])) {
            $message = 'The same data was sent a moment ago. Please check whether it was saved before trying again.';

            $is_ajax = $ajax !== ''
                || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
                || stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false;

            if ($is_ajax) {
                while (ob_get_level() > 0) {
                    ob_end_clean();
                }
                http_response_code(429);
                header('Content-Type: application/json; charset=utf-8');
                header('Retry-After: ' . $window_seconds);
                echo json_encode(['success' => false, 'duplicate' => true, 'message' => $message, 'error' => $message]);
                exit;
            }

            // Native form: bumalik sa parehong page (GET) na may toast
            $query = $_GET;
            $query['msg'] = $message;
            $query['msg_type'] = 'warning';
            header('Location: ?' . http_build_query($query), true, 303);
            exit;
        }

        $seen[$key] = $now;
        $_SESSION['_itsm_submit_guard'] = $seen;

        // Pumalya ang request (4xx / 5xx): burahin ang tatak para makasubok
        // ulit agad ang user (hal. may mali sa form, inayos, tapos Save ulit).
        // Tumatakbo ito bago maisulat ang session, kaya nai-save ang pagbura.
        register_shutdown_function(static function () use ($key) {
            if (http_response_code() >= 400 && isset($_SESSION['_itsm_submit_guard'][$key])) {
                unset($_SESSION['_itsm_submit_guard'][$key]);
            }
        });
    }
}
