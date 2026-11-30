/*
 * ============================================================================
 *  LMR RECOMMENDATIONS - itsura na parang comments ng Facebook
 * ============================================================================
 *  ANO ITO : Iisang paraan ng pagpapakita ng Recommendations sa kanang panel
 *            ng IT LMR Details pop-up (admin at end user):
 *              (J)  ┌ Juan Dela Cruz ──────────────┐
 *                   │ Use the spare unit in Sucat  │
 *                   └──────────────────────────────┘
 *                     Nov 23, 2026 10:15 AM
 *            Pinakaluma sa itaas, pinakabago sa ibaba (malapit sa comment box).
 *
 *            Kasama rin dito ang dalawang gilid na panel (Status History at
 *            Recommendations): nakatago kapag walang laman, at puwedeng
 *            i-minimize.
 *
 *  GAMIT   : <script src="../assets/js/lmr_recs.js"></script>
 *            lmrRenderRecs(listEl, countEl, recs)
 *            lmrRecsLoading(listEl, countEl)
 *            lmrSidePanel(id, count)  // 0 = itago, null = naglo-load
 *            lmrHistoryPanel(count)   // = lmrSidePanel('lmrDHistPanel', count)
 *
 *  DATA    : recs = [{ when, by, text }] (pinakabago muna, galing sa server)
 *
 *  OUTPUT  : Napunong <ul>, bilang sa header, naka-scroll sa pinakabago.
 * ============================================================================
 */
(function () {
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    // "Juan Dela Cruz" -> "JD"
    const initials = name => String(name || '?').trim().split(/\s+/).filter(Boolean)
        .slice(0, 2).map(w => w.charAt(0).toUpperCase()).join('') || '?';

    // Parehong kulay para sa parehong pangalan
    const COLORS = ['#1E3A8A', '#0f766e', '#7c3aed', '#b45309', '#be123c', '#0369a1', '#4d7c0f', '#9333ea'];
    const colorOf = name => {
        let h = 0;
        for (const ch of String(name || '')) h = (h * 31 + ch.charCodeAt(0)) >>> 0;
        return COLORS[h % COLORS.length];
    };

    /*
     * ------------------------------------------------------------------------
     *  lmrSidePanel(id, count)  -> Status History (kaliwa) / Recommendations (kanan)
     * ------------------------------------------------------------------------
     *  ANO ITO : count = null -> bagong request, naglo-load pa: ibinabalik
     *                            ang naalalang minimize; walang itinatago
     *                            (walang kislap)
     *            count = 0    -> nakatago ang panel at ang button nito sa
     *                            header. Pero kapag may data-can-post (admin,
     *                            Recommendations): nakatago ang panel, at ang
     *                            button ay "Add recommendation" (💬+)
     *            count > 0    -> kita, may bilang
     *            Itinatago / ipinapakita gamit ang icon button sa kanang-itaas
     *            ng Details (o ang — sa header ng panel); naaalala sa browser.
     *  DATA    : localStorage "itsm.lmrSideMin.<id>" ('1' = naka-minimize)
     *  OUTPUT  : class sa <aside>: is-empty / is-min
     * ------------------------------------------------------------------------
     */
    const minKey  = id => 'itsm.lmrSideMin.' + id;
    const readMin = id => { try { return localStorage.getItem(minKey(id)) === '1'; } catch (_) { return false; } };
    const saveMin = (id, on) => { try { localStorage.setItem(minKey(id), on ? '1' : '0'); } catch (_) {} };

    /*
     * ------------------------------------------------------------------------
     *  lmrPlaceNav()  -> ilapit ang ‹ › sa mga panel na nakikita
     * ------------------------------------------------------------------------
     *  ANO ITO : Kapag itinago / ipinakita ang Status History o
     *            Recommendations, lumilipat ang ‹ › sa gilid ng mga panel na
     *            kita pa (hindi naiiwan sa malayo). Sa maliit na screen
     *            (< 1200px), CSS na ang bahala (nasa gilid ng screen).
     *  OUTPUT  : style.left ng #lmrPrevBtn at #lmrNextBtn
     * ------------------------------------------------------------------------
     */
    function placeNav() {
        const modal = document.getElementById('lmrDetailsModal');
        const prev  = document.getElementById('lmrPrevBtn');
        const next  = document.getElementById('lmrNextBtn');
        if (!modal || !prev || !next) return;
        if (window.innerWidth < 1200 || !modal.classList.contains('show')) {
            prev.style.left = prev.style.right = next.style.left = next.style.right = '';
            return;
        }
        const boxes = Array.from(modal.querySelectorAll('.lmr-d-layout > *'))
            .filter(el => el.offsetParent !== null)
            .map(el => el.getBoundingClientRect())
            .filter(r => r.width > 0);
        if (!boxes.length) return;
        const left  = Math.min(...boxes.map(r => r.left));
        const right = Math.max(...boxes.map(r => r.right));
        const size  = prev.offsetWidth || 44;
        const gap   = 14;
        prev.style.right = next.style.right = 'auto';
        prev.style.left = Math.max(6, left - gap - size) + 'px';
        next.style.left = Math.min(window.innerWidth - size - 6, right + gap) + 'px';
    }
    window.lmrPlaceNav = placeNav;
    window.addEventListener('resize', placeNav);
    document.addEventListener('shown.bs.modal', e => { if (e.target.id === 'lmrDetailsModal') placeNav(); });

    // Button sa header ng modal na para sa panel na ito
    const footBtn = panel => document.querySelector('[data-lmr-side-toggle="' + panel.id + '"]');

    function setMin(panel, on) {
        panel.classList.toggle('is-min', on);
        panel.querySelectorAll('.lmr-side-min').forEach(b => b.setAttribute('aria-expanded', String(!on)));
        const fb = footBtn(panel);
        if (fb) { fb.setAttribute('aria-pressed', String(!on)); fb.classList.toggle('active', !on); }
        placeNav();
    }

    window.lmrSidePanel = function (id, count) {
        const panel = document.getElementById(id);
        if (!panel) return;
        const fb = footBtn(panel);
        if (fb && !fb.dataset.label) fb.dataset.label = fb.title;
        const forced = panel.dataset.forced === '1';
        // Laging kita ang button kahit walang laman: admin Recommendations
        // (para makapag-post) at Status History (data-keep-button)
        const keepBtn = !!(panel.dataset.canPost || panel.dataset.keepButton);

        if (count === null) {                                       // bagong request
            panel.dataset.forced = '';
            setMin(panel, readMin(id));
        } else if (count === 0 && keepBtn) {                        // nakatago ang panel, pero kita ang button
            panel.classList.remove('is-empty');
            panel.dataset.forced = '1';
            setMin(panel, true);
        } else {
            panel.classList.toggle('is-empty', count === 0);
            if (forced) { panel.dataset.forced = ''; setMin(panel, false); }   // unang post: bukas na
        }

        const txt = count ? '(' + count + ')' : '';
        panel.querySelectorAll('.lmr-side-count').forEach(el => { el.textContent = txt; });

        // Button sa header: nakatago kapag walang laman, maliban kung keepBtn
        // (admin Recommendations = "Add recommendation"; Status History = laging kita)
        if (fb) {
            const empty = count === 0 && keepBtn;
            fb.classList.toggle('d-none', count === 0 && !empty);
            const label = !empty ? fb.dataset.label + (count ? ' (' + count + ')' : '')
                : (panel.dataset.canPost ? 'Add recommendation' : fb.dataset.label + ' (no changes yet)');
            fb.title = label;
            fb.setAttribute('aria-label', label);
            const plus = fb.querySelector('.lmr-foot-plus');
            if (plus) plus.classList.toggle('d-none', !(empty && panel.dataset.canPost));
            fb.querySelector('.lmr-foot-count').textContent = count ? count : '';
        }
    };
    window.lmrHistoryPanel = count => window.lmrSidePanel('lmrDHistPanel', count);
    // pagkatapos magbago ang is-empty (hal. nawala ang History)
    const _side = window.lmrSidePanel;
    window.lmrSidePanel = function (id, count) { _side(id, count); placeNav(); };

    // Ipakita / itago: button sa footer (data-lmr-side-toggle="<id>") o sa header ng panel
    document.addEventListener('click', e => {
        const btn = e.target.closest('[data-lmr-side-toggle]');
        if (!btn) return;
        const panel = btn.dataset.lmrSideToggle ? document.getElementById(btn.dataset.lmrSideToggle) : btn.closest('.lmr-side');
        if (!panel) return;
        const on = !panel.classList.contains('is-min');
        setMin(panel, on);
        if (panel.dataset.forced !== '1') saveMin(panel.id, on);    // hindi sine-save kapag walang laman
        if (!on) {
            panel.dataset.forced = '';
            const ta = panel.querySelector('textarea');
            if (ta && btn.dataset.lmrSideToggle) setTimeout(() => ta.focus(), 50);
        }
    });

    window.lmrRecsLoading = function (listEl, countEl) {
        if (countEl) countEl.textContent = '';
        lmrSidePanel('lmrDRecPanel', null);
        listEl.innerHTML = '<li class="lmr-tl-empty"><span class="spinner-border spinner-border-sm me-2"></span>Loading…</li>';
    };

    window.lmrRenderRecs = function (listEl, countEl, recs) {
        recs = (recs || []).slice().reverse();          // pinakaluma sa itaas
        lmrSidePanel('lmrDRecPanel', recs.length);           // nakatago kapag walang laman (bilang din)
        if (!recs.length) {
            listEl.innerHTML = '<li class="lmr-tl-empty"><i class="bi bi-chat-dots d-block fs-4 mb-1"></i>No recommendations yet.</li>';
            return;
        }
        listEl.innerHTML = recs.map(r =>
            '<li>' +
                '<div class="lmr-fb-avatar" style="--av:' + colorOf(r.by) + '" title="' + esc(r.by) + '">' + esc(initials(r.by)) + '</div>' +
                '<div class="lmr-fb-main">' +
                    '<div class="lmr-fb-bubble">' +
                        '<div class="lmr-fb-name">' + esc(r.by || 'Unknown') + '</div>' +
                        '<div class="lmr-fb-text">' + esc(r.text) + '</div>' +
                    '</div>' +
                    '<div class="lmr-fb-time">' + esc(r.when) + '</div>' +
                '</div>' +
            '</li>').join('');
        const body = listEl.closest('.lmr-side-body');
        if (body) body.scrollTop = body.scrollHeight;    // ipakita ang pinakabago
    };
})();
