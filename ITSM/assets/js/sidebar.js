/*
 * ============================================================================
 *  SIDEBAR - galaw (admin + user)
 * ============================================================================
 *  ANO ITO : - Tooltip ng link kapag collapsed ang sidebar (nasa <body>, kaya
 *              hindi napuputol ng sidebar); galing sa data-title / text
 *            - ▾ ng grupo: aria-expanded (pag-ikot ng arrow) at Enter / Space
 *              sa keyboard. Ang pagbukas mismo ng submenu ay nasa index.php.
 *  GAMIT   : <script src="../assets/js/sidebar.js"></script>  (sa sidebar.php)
 *  DATA    : #sidebar
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    const sb = document.getElementById('sidebar');
    if (!sb) return;

    /* ---------- Tooltip (collapsed) ---------- */
    const tip = document.createElement('div');
    tip.className = 'sb-tip';
    tip.setAttribute('role', 'tooltip');
    document.body.appendChild(tip);
    function show(a) {
        if (!sb.classList.contains('collapsed') || window.innerWidth <= 768) return;
        const t = a.dataset.title || (a.querySelector('.menu-text') || {}).textContent || '';
        if (!t.trim()) return;
        tip.textContent = t.trim();
        const r = a.getBoundingClientRect();
        tip.style.left = (r.right + 10) + 'px';
        tip.style.top = (r.top + r.height / 2 - tip.offsetHeight / 2) + 'px';
        tip.classList.add('show');
    }
    const hide = () => tip.classList.remove('show');
    sb.addEventListener('mouseover', e => { const a = e.target.closest('a'); if (a) show(a); });
    sb.addEventListener('mouseout', e => { const a = e.target.closest('a'); if (a && !a.contains(e.relatedTarget)) hide(); });
    sb.addEventListener('focusin', e => { const a = e.target.closest('a'); if (a) show(a); });
    sb.addEventListener('focusout', hide);
    sb.addEventListener('scroll', hide, true);

    /* ---------- FEEDBACK: tandaan kung saang page galing (feedback.js) ---------- */
    document.addEventListener('click', e => {
        const a = e.target.closest && e.target.closest('a[href*="page=feedback"]');
        const p = new URLSearchParams(location.search).get('page') || '';
        if (a && p && !p.startsWith('feedback')) { try { sessionStorage.setItem('fbFrom', JSON.stringify({ page: p, title: (sb.querySelector('a.active[data-title]') || {}).dataset?.title || p })); } catch (_) {} }
    }, true);

    /* ---------- ▾ ng grupo ---------- */
    const sync = () => sb.querySelectorAll('.dropdown-btn').forEach(b => {
        const m = b.nextElementSibling;
        b.setAttribute('aria-expanded', m && m.classList.contains('show') ? 'true' : 'false');
    });
    sb.addEventListener('click', e => { if (e.target.closest('.dropdown-btn')) setTimeout(sync, 0); });
    sb.addEventListener('keydown', e => {
        const b = e.target.closest('.dropdown-btn');
        if (b && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); b.click(); }
    });
    sync();
})();
