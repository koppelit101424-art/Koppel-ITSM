/*
 * ============================================================================
 *  PAGE BOOT - walang "pangit muna" pagka-reload
 * ============================================================================
 *  ANO ITO : 1. Itinatago ang laman ng page (html.page-loading) hanggang
 *               handa na ang lahat: CSS, DataTables at iba pang script na
 *               tumatakbo sa DOMContentLoaded / $(document).ready, at fonts.
 *            2. itsmBoot.sidebar(): inilalapat agad ang naka-save na estado
 *               ng sidebar (open / collapsed) bago pa makita ang page, para
 *               hindi ito gumalaw pagka-reload.
 *
 *  GAMIT   : Sa <head> (hindi defer / async), kasama ng page_boot.css:
 *              <link rel="stylesheet" href="../assets/css/page_boot.css">
 *              <script src="../assets/js/page_boot.js"></script>
 *            Pagkatapos mismo ng sidebar:
 *              <script>itsmBoot.sidebar();</script>
 *
 *  DATA    : localStorage "sidebarState" ('open' | 'collapsed'); kinokopya
 *            rin sa cookie para tama na agad ang gawa ng server.
 *  OUTPUT  : Walang class na "page-loading" kapag handa (max 3 segundo,
 *            kahit may pumalyang script, para hindi maiwang blangko).
 * ============================================================================
 */
(function () {
    var root = document.documentElement;
    root.classList.add('page-loading');

    var shown = false;
    function show() {
        if (shown) return;
        shown = true;
        root.classList.remove('page-loading');
        root.classList.add('page-ready');
    }

    // Kapag tapos na ang DOMContentLoaded at $(document).ready ng page
    // (hal. DataTables), at handa na ang fonts (icons, Inter)
    document.addEventListener('DOMContentLoaded', function () {
        var afterReady = function () {
            setTimeout(function () {
                var fonts = document.fonts && document.fonts.ready;
                if (!fonts) { show(); return; }
                Promise.race([fonts, new Promise(function (r) { setTimeout(r, 800); })]).then(show, show);
            }, 0);
        };
        if (window.jQuery) window.jQuery(afterReady); else afterReady();
    });
    window.addEventListener('load', show);
    window.addEventListener('beforeprint', show);        // window.print() habang naglo-load
    setTimeout(show, 3000);                              // huwag maiwang blangko

    /*
     * Alin ang page ng URL: /admin/assets -> 'inventory/all_assets'; ?page=x -> 'x'
     * Listahan: window.ITSM_ROUTES (shared/helpers/portal.php)
     */
    window.itsmPageOf = function (href) {
        try {
            var u = new URL(href || location.href, location.href);
            return u.searchParams.get('page') || (window.ITSM_ROUTES || {})[u.pathname.split('/').pop()] || '';
        } catch (e) { return ''; }
    };
    /* Kabaligtaran: 'inventory/all_assets' -> 'assets' (o ?page= kung walang maikli) */
    window.itsmHref = function (page) {
        var r = window.ITSM_ROUTES || {}, k;
        for (k in r) if (r[k] === page) return k;
        return 'index.php?page=' + page;
    };

    window.itsmBoot = {
        show: show,

        /* Estado ng sidebar bago pa makita ang page */
        sidebar: function () {
            var sb = document.getElementById('sidebar');
            if (!sb) return;
            var state = 'collapsed';
            try { state = localStorage.getItem('sidebarState') === 'open' ? 'open' : 'collapsed'; } catch (e) {}
            sb.classList.toggle('open', state === 'open');
            sb.classList.toggle('collapsed', state !== 'open');
            document.cookie = 'sidebarState=' + state + '; path=/; max-age=31536000; SameSite=Lax';
        }
    };
})();
