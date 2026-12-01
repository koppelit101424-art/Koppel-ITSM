/*
 * ============================================================================
 *  USER MENU - Log out na may confirmation
 * ============================================================================
 *  ANO ITO : Log out sa dropdown ng pangalan -> itsmConfirm (Bootstrap modal)
 *  GAMIT   : <script src="../assets/js/user_menu.js"></script> (shared/user_menu.php)
 *  DATA    : button[data-logout] ; data-view-as="1" = Exit ng "View as" lang
 *  OUTPUT  : Pupunta sa /admin/logout o /user/logout kapag kinumpirma.
 * ============================================================================
 */
(function () {
    'use strict';
    if (window.__itsmUserMenu) return;
    window.__itsmUserMenu = true;
    document.addEventListener('click', function (e) {
        var b = e.target.closest && e.target.closest('[data-logout]');
        if (!b) return;
        var exit = b.dataset.viewAs === '1';
        window.itsmConfirm({
            title: exit ? 'Exit view as?' : 'Log out?',
            message: exit ? 'You will go back to your own account.' : 'You will need to sign in again to use the system.',
            note: exit ? '' : 'Save your work first. Anything not saved will be lost.',
            confirmText: exit ? 'Exit' : 'Log out',
            variant: exit ? 'primary' : 'danger'
        }).then(function (ok) { if (ok) location.href = b.dataset.logout; });
    });
})();
