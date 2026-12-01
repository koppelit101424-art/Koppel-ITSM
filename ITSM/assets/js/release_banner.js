/*
 * ============================================================================
 *  RELEASE BANNER
 * ============================================================================
 *  ANO ITO : Kapag may bagong release at nasa lumang version pa ang user, may
 *            paalala sa itaas: tapusin ang ginagawa, tapos mag-login ulit.
 *            Kapag sarado na ang lumang version, ang susunod na tawag ay
 *            mapupunta na sa bago at hihingi ng login.
 *  GAMIT   : <script src="../assets/js/release_banner.js" data-slot="1">  (0 = hindi ginagamit)
 *  DATA    : ?ajax=release_state
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    const me = document.currentScript, slot = me ? +me.dataset.slot : 0;
    if (!slot || window.itsmReleaseBanner) return;
    window.itsmReleaseBanner = true;
    function show() {
        if (document.getElementById('itsmRelease')) return;
        const b = document.createElement('div');
        b.id = 'itsmRelease';
        b.setAttribute('role', 'status');
        b.style.cssText = 'position:fixed;left:50%;bottom:1.25rem;transform:translateX(-50%);z-index:1080;display:flex;align-items:center;gap:.9rem;max-width:calc(100vw - 2rem);padding:.7rem .8rem .7rem 1.1rem;border-radius:.8rem;background:#1E3A8A;color:#fff;font-size:.88rem;box-shadow:0 12px 32px rgba(15,23,42,.28)';
        b.innerHTML = '<span><b>A new version is ready.</b> Finish what you are doing, then log in again.</span><a class="btn btn-sm btn-light" style="white-space:nowrap" data-no-nav href="logout.php">Log in again</a>';
        document.body.appendChild(b);
    }
    /* Admin na sumisilip sa hindi live na production (Control Panel > Open) */
    function preview() {
        if (document.getElementById('itsmPreview')) return;
        const b = document.createElement('div');
        b.id = 'itsmPreview';
        b.setAttribute('role', 'status');
        b.style.cssText = 'position:fixed;left:50%;bottom:1.25rem;transform:translateX(-50%);z-index:1080;display:flex;align-items:center;gap:.9rem;max-width:calc(100vw - 2rem);padding:.6rem .7rem .6rem 1rem;border-radius:.8rem;background:#92400e;color:#fff;font-size:.86rem;box-shadow:0 12px 32px rgba(15,23,42,.28)';
        b.innerHTML = '<span><b>Production ' + slot + ' preview.</b> Only you see this version. The data is real.</span><button type="button" class="btn btn-sm btn-light" style="white-space:nowrap">Exit preview</button>';
        b.querySelector('button').addEventListener('click', () => { document.cookie = 'ITSM_PREVIEW=; path=/Koppel-ITSM; max-age=0; SameSite=Lax'; location.href = '/Koppel-ITSM/ITSM/user/index.php?page=login'; });
        document.body.appendChild(b);
    }
    async function check() {
        try {
            const r = await fetch('index.php?ajax=release_state', { credentials: 'same-origin', cache: 'no-store' });
            const j = r.ok && /json/.test(r.headers.get('content-type') || '') ? await r.json() : null;
            if (j && j.slot === slot && j.state === 'preview') { preview(); return; }
            if (!j || j.slot !== slot || j.state !== 'live') show();
        } catch (e) { /* walang internet: susunod na lang */ }
    }
    setInterval(check, 60000);
    check();
})();
