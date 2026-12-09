<?php
/*
 * ============================================================================
 *  PORTAL - iisang login, sessions, at maiikling URL
 * ============================================================================
 *  ANO ITO : Lahat ng tungkol sa "saang portal ang user na ito":
 *              - itsm_portal_of()      user_type -> 'admin' | 'user'
 *              - itsm_session_start()  session ng portal (hiwalay ang dalawa,
 *                                      kailangan ng "View as")
 *              - itsm_to_login()       ibato sa /login (tatandaan ang page)
 *              - itsm_route_boot()     /admin/assets <-> ?page=inventory/all_assets
 *  GAMIT   : require_once ng includes/auth.php, user/includes/auth.php,
 *            admin/index.php, user/index.php, login.php, logout.php
 *  DATA    : itsm_routes() (listahan ng maiikling URL), session cookies
 *  OUTPUT  : Mga function lang.
 *
 *  BAGONG PAGE : idagdag sa itsm_routes() para magkaroon ng maikling URL.
 *                Kapag wala roon, gumagana pa rin ang ?page=.
 * ============================================================================
 */
if (!function_exists('itsm_portal_of')) {

    /* Kilalang user types ng Admin portal; lahat ng iba ay User portal */
    function itsm_portal_of(?string $userType): string
    {
        return in_array($userType, ['admin', 'agent', 'manager'], true) ? 'admin' : 'user';
    }

    /* Segundo bago ma-logout kapag walang ginagawa (gaya ng dati sa bawat portal) */
    function itsm_portal_timeout(string $portal): int { return $portal === 'admin' ? 19000000 : 3600; }

    /*
     * "/Koppel-ITSM-staging" o "/Koppel-ITSM" (ang Production 1 / 2 ay iisang link)
     */
    function itsm_base(): string
    {
        $s = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
        $p = strpos($s, '/ITSM/');
        return $p === false ? '' : preg_replace('~-[12]$~', '', substr($s, 0, $p));
    }
    function itsm_url(string $path = ''): string { return itsm_base() . '/' . $path; }

    /* Buong link para sa email. Kilalang host lang (ang Host header ay galing sa browser) */
    function itsm_full_url(string $path): string
    {
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if (!in_array($host, ['115.88.1.63', 'portal.koppel-itsm.local', 'itsm.koppel.local'], true)) $host = '115.88.1.63';   // itsm.koppel.local: para sa Windows sign-in (Kerberos)
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . $host . itsm_url($path);
    }

    /* ---------------------------------------------------------------- SESSION */

    /* Pangalan at lalagyan ng session ng portal (kapareho ng dati: walang mala-logout) */
    function itsm_session_setup(string $portal): void
    {
        ini_set('session.gc_maxlifetime', '28800');
        $stg = strpos(__DIR__, 'staging') !== false;
        static $defaultPath = null;
        $defaultPath ??= session_save_path();
        session_save_path($stg && $portal === 'user' ? '/var/lib/php/session/staging' : $defaultPath);
        session_name('ITSM_' . ($stg ? 'STG' : 'PRD') . itsm_slot_suffix() . ($portal === 'admin' ? '_ADMIN' : '_USER'));
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    }
    function itsm_session_start(string $portal): void
    {
        if (session_status() !== PHP_SESSION_NONE) return;
        itsm_session_setup($portal);
        session_start();
    }

    /* Naka-login ba ang session na ito sa portal? */
    function itsm_session_ok(string $portal, array $s): bool
    {
        if (empty($s['user_id'])) return false;
        if (isset($s['LAST_ACTIVITY']) && time() - (int) $s['LAST_ACTIVITY'] > itsm_portal_timeout($portal)) return false;
        return $portal !== 'admin' || itsm_portal_of($s['user_type'] ?? null) === 'admin';
    }

    /* Silip lang (walang binabago): naka-login na ba sa portal? Hindi binibilang ang "View as" lang */
    function itsm_signed_in(string $portal): bool
    {
        itsm_session_setup($portal);
        $id = $_COOKIE[session_name()] ?? '';
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9,-]{16,128}$/', $id)) return false;
        session_id($id);
        @session_start(['read_and_close' => true, 'use_cookies' => 0]);
        $s = $_SESSION ?? [];
        $_SESSION = [];
        session_id('');
        ini_set('session.use_cookies', '1');                       // ang option sa itaas ay naiiwan sa buong request
        if (!empty($s['imp']) && empty($s['imp']['orig'])) return false;
        return itsm_session_ok($portal, $s);
    }

    /* Burahin ang session ng portal (Log out) */
    function itsm_session_kill(string $portal): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        itsm_session_setup($portal);
        $id = $_COOKIE[session_name()] ?? '';
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9,-]{16,128}$/', $id)) return;
        session_id($id);
        @session_start();
        $_SESSION = [];
        session_destroy();
        session_id('');
        setcookie(session_name(), '', ['expires' => 1, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
        setcookie(session_name() . '_DK', '', ['expires' => 1, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);   // susi ng MySQL sign-in (db_user.php)
    }

    /* ------------------------------------------------------------------ LOGIN */

    /*
     * Ibato sa /login. Kapag karaniwang pagbukas ng page (bookmark, link sa email),
     * tinatandaan ito (cookie, 15 minuto) para doon bumalik pagkatapos mag-login.
     */
    function itsm_to_login(string $msg = ''): void
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $dest = $_SERVER['HTTP_SEC_FETCH_DEST'] ?? 'document';
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && $dest === 'document' && !isset($_GET['ajax'])
            && empty($_SERVER['HTTP_X_ITSM_NAV']) && empty($_SERVER['HTTP_X_REQUESTED_WITH']) && itsm_next_portal($uri) !== null) {
            setcookie('ITSM_NEXT', $uri, ['expires' => time() + 900, 'path' => itsm_base() . '/', 'httponly' => true, 'samesite' => 'Lax']);
        }
        header('Cache-Control: no-store');
        header('Location: ' . itsm_url('login') . ($msg !== '' ? '?msg=' . rawurlencode($msg) : ''));
        exit;
    }

    /* Portal ng page na babalikan; null = hindi puwede (ibang site, action, maling anyo) */
    function itsm_next_portal(string $uri): ?string
    {
        if (strlen($uri) > 1000 || preg_match('/[\x00-\x20\x7f\\\\]/', $uri)) return null;
        // Walang slug pero pang-tingin lang (hal. link sa email: ticket/view_purch_request); hindi crud / delete
        if (preg_match('~^' . preg_quote(itsm_base(), '~') . '/(admin|user)/index\.php\?page=[a-z_/]*/(?:view_[a-z_]+|user_assets)(?:&[^#]*)?$~', $uri, $m)) return $m[1];
        if (!preg_match('~^' . preg_quote(itsm_base(), '~') . '/(admin|user)/([a-z0-9-]+)(\?[^#]*)?$~', $uri, $m)) return null;
        return isset(itsm_routes($m[1])[$m[2]]) ? $m[1] : null;
    }

    /* Saan pupunta pagkatapos mag-login */
    function itsm_after_login(string $portal): string
    {
        $next = $_COOKIE['ITSM_NEXT'] ?? '';
        if ($next !== '') setcookie('ITSM_NEXT', '', ['expires' => 1, 'path' => itsm_base() . '/', 'httponly' => true, 'samesite' => 'Lax']);
        return is_string($next) && itsm_next_portal($next) === $portal ? $next : itsm_url($portal . '/' . itsm_home_slug($portal));
    }

    /* ------------------------------------------------------------ MAIIKLING URL */

    function itsm_home_slug(string $portal): string { return $portal === 'admin' ? 'dashboard' : 'announcements'; }

    /* slug => page. Isang salita lang (walang "/") para hindi masira ang ../assets at ?ajax= */
    function itsm_routes(string $portal): array
    {
        return $portal === 'admin' ? [
            'dashboard'        => 'dashboard',
            'announcements'    => 'announcement/announcements',
            'tickets'          => 'ticket/all_tickets',
            'assigned-tickets' => 'ticket/assigned_tickets',
            'ticket'           => 'ticket/view_ticket',
            'sla'              => 'ticket/sla',
            'it-lmr'           => 'ticket/requests',
            'purchasing-lmr'   => 'ticket/purch_lmr',
            'issues'           => 'feedback',
            'assets'           => 'inventory/all_assets',
            'desktops'         => 'inventory/desktops',
            'asset-audit'      => 'inventory/asset_audit',
            'issuance'         => 'inventory/transactions',
            'credentials'      => 'inventory/credentials',
            'company'          => 'organization/company',
            'departments'      => 'organization/departments',
            'users'            => 'organization/users',
            'permissions'      => 'organization/permissions',
            'logs'             => 'logs',
            'network-monitor'  => 'netmon/board',        // Network Monitor (uptime board)
            'network-incidents' => 'netmon/incidents',   // Network Monitor > Incidents
            'settings'         => 'settings',
            'control-panel'    => 'deploy',
            'help'             => 'help/center',
            'signatures'       => 'signature',
            'profile'          => 'profile',            // My profile (dropdown sa kanang-itaas)
            'about'            => 'about',
        ] : [
            'announcements'    => 'announcement/announcements',
            'tickets'          => 'ticket/all_tickets',
            'ticket'           => 'ticket/view',
            'issued-assets'    => 'transaction/transactions',
            'it-lmr'           => 'ticket/requests',
            'purchasing-lmr'   => 'ticket/purch_lmr',
            'feedback'         => 'feedback',
            'help'             => 'help/center',
            'signatures'       => 'signature',          // My Signatures (Purchasing LMR approver)
            'profile'          => 'profile',            // My profile (dropdown sa kanang-itaas)
            'about'            => 'about',
        ];
    }

    /* href ng page sa menu: maikling slug kung meron (relative sa /admin/ o /user/) */
    function itsm_href(string $portal, string $page): string
    {
        $slug = array_search($page, itsm_routes($portal), true);
        return $slug !== false ? $slug : 'index.php?page=' . $page;
    }

    /* Listahan ng slug para sa JavaScript (itsmPageOf sa page_boot.js) */
    function itsm_routes_script(string $portal): string
    {
        return '<script>window.ITSM_ROUTES=' . json_encode(itsm_routes($portal), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ';</script>';
    }

    /*
     * Tinatawag sa pinakaitaas ng admin/index.php at user/index.php.
     *   /admin/assets                -> $_GET['page'] = inventory/all_assets
     *   lumang link (?page=...)      -> redirect sa maikling URL (GET lang, hindi ?ajax=)
     * Ang slug ay galing sa .htaccess (?_r=slug).
     */
    function itsm_route_boot(string $portal): void
    {
        $slug = is_string($_GET['_r'] ?? null) ? $_GET['_r'] : '';
        unset($_GET['_r'], $_REQUEST['_r']);
        if (isset($_GET['page']) && !is_string($_GET['page'])) unset($_GET['page'], $_REQUEST['page']);
        $page   = $_GET['page'] ?? '';
        $routes = itsm_routes($portal);

        // Wala nang login page sa loob ng portal (dati: ?page=login ay lumalampas sa login check)
        if ($page === 'login' || $slug === 'login') {
            header('Location: ' . itsm_url('login') . (($_GET['msg'] ?? '') === 'timeout' ? '?msg=timeout' : ''));
            exit;
        }
        if (isset($_GET['ajax'])) return;
        $get = in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true);

        if ($slug !== '' && $page === '' && isset($routes[$slug])) {        // maikling URL na
            $_GET['page'] = $_REQUEST['page'] = $routes[$slug];
            return;
        }
        if (!$get || isset($_GET['imp'])) return;

        $q = $_GET;
        unset($q['page']);
        $to = $page === '' ? itsm_home_slug($portal) : array_search($page, $routes, true);
        if ($slug !== '' && $page === '') $q = [];                            // hindi kilalang slug -> home
        $old = strpos((string) ($_SERVER['REQUEST_URI'] ?? ''), '/ITSM/') !== false;
        if ($to === false && !$old) return;                                  // walang slug: ?page= pa rin
        if ($to === false) { $to = 'index.php'; $q = ['page' => $page] + $q; }
        $qs = str_replace('%2F', '/', http_build_query($q));
        header('Cache-Control: no-store');
        header('Location: ' . itsm_url("$portal/$to") . ($qs !== '' ? '?' . $qs : ''), true, 302);
        exit;
    }
}
