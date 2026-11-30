/*
 * ============================================================================
 *  ANNOUNCEMENTS - galaw (admin + user)
 * ============================================================================
 *  ANO ITO : Galaw ng shared/announcements/page.php:
 *              - search at category chips (sa browser lang)
 *              - 5 post bawat frame; ang mga luma ay nakatago (Newer / Older sa ibaba)
 *              - "Read more" kapag mahaba ang text (may sariling scroll kapag napakahaba)
 *              - comments: 2 pinakabago; "View previous" = 10 pa, sa sariling scroll frame
 *              - lightbox ng mga larawan (‹ ›, ← →, Esc)
 *              - LAHAT: Acknowledge (parang Like) at Comments (parang Facebook):
 *                Enter = send, Shift+Enter = bagong linya, Delete ng sariling comment
 *              - LAHAT: hover card ng @mention (info ng tao / grupo); click sa tao =
 *                profile (admin: User Profile pop-up; user: maliit na profile card)
 *              - LAHAT: pagboto sa Poll (parang Discord): pili -> Vote, Show results,
 *                Remove vote; admin: End poll
 *              - ADMIN: formatting toolbar sa Message (bold, italic, list, quote,
 *                link, highlight, heading ...), @mentions (dropdown), at Poll sa composer
 *              - ADMIN: New / Edit pop-up (AJAX, may files: dagdag, tanggal,
 *                drag & drop), Pin / Unpin, Delete (may confirm);
 *                pagka-save, pinapalitan ang feed nang walang reload
 *  GAMIT   : <script src="../assets/js/announcements.js"></script>  (window.AN_CFG)
 *  DATA    : data-an (JSON) ng bawat card ; ?ajax=announcement_api ;
 *            ?ajax=announcement_feedback (Acknowledge + comments)
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    const page = document.querySelector('.an-page');
    if (!page) return;
    const cfg = window.AN_CFG || {};
    const $ = id => document.getElementById(id);
    const feed = $('anFeed');
    const toast = (m, t) => window.showToast ? showToast(m, t) : alert(m);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const cardData = card => { try { return JSON.parse(card.dataset.an); } catch (_) { return null; } };

    /* ---------- SEARCH + CATEGORY ---------- */
    /*
     * FRAME: 5 post lang ang kita (naka-pin muna, tapos pinakabago). Ang iba ay
     * nakatago; Newer / Older ang lilipat at ang listahan lang ang gumagalaw.
     */
    const PER = 5;
    let pageNo = 0, matches = [];
    const pager = $('anPager');
    function showPage() {
        const pages = Math.max(1, Math.ceil(matches.length / PER));
        pageNo = Math.min(Math.max(0, pageNo), pages - 1);
        const from = pageNo * PER, vis = new Set(matches.slice(from, from + PER));
        feed.querySelectorAll('.an-card').forEach(c => c.classList.toggle('d-none', !vis.has(c)));
        vis.forEach(c => setupReadMore(c, true));
        watchNew();
        pager.classList.toggle('d-none', pages < 2);
        $('anPageInfo').textContent = (from + 1) + '–' + Math.min(from + PER, matches.length) + ' of ' + matches.length;
        $('anNewer').disabled = pageNo === 0;
        $('anOlder').disabled = pageNo === pages - 1;
        markPager();
    }
    /*
     * "NEW": nawawala kapag NAKITA na ng user ang post (2 segundo sa screen habang
     * nakabukas ang tab, o may pinindot sa post). Naka-save sa server, kaya wala na
     * rin sa ibang device. Hindi nito binabasa ang notification.
     */
    const NEW_MS = 2000;
    const seenWait = new Map(), seenSent = new Set();
    let seenQ = [], seenT = 0;
    function markSeen(card) {
        const id = card.dataset.anId;
        if (seenSent.has(id) || !card.querySelector('.an-new')) return;
        seenSent.add(id);
        seenQ.push(id);
        clearTimeout(seenT);
        seenT = setTimeout(() => {
            const ids = seenQ; seenQ = [];
            feedback('seen', { ids }).then(() => ids.forEach(hideNew))
                .catch(() => ids.forEach(x => seenSent.delete(x)));        // susubok ulit sa susunod na makita
        }, 300);
    }
    function hideNew(id) {
        const b = feed.querySelector('.an-card[data-an-id="' + id + '"] .an-new');
        if (b) { b.classList.add('is-off'); setTimeout(() => b.remove(), 400); }
    }
    const seenIO = !window.IntersectionObserver ? null : new IntersectionObserver(list => list.forEach(x => {
        const c = x.target;
        clearTimeout(seenWait.get(c));
        seenWait.delete(c);
        // Kalahati ng post, o kalahati ng screen kapag mahaba ang post
        if (x.isIntersecting && (x.intersectionRatio >= .5 || x.intersectionRect.height >= innerHeight * .5))
            seenWait.set(c, setTimeout(() => { seenWait.delete(c); if (!document.hidden && c.isConnected) markSeen(c); }, NEW_MS));
    }), { threshold: [0, .1, .25, .5, .75, 1] });
    function watchNew() {
        if (!seenIO) return;
        seenIO.disconnect();
        seenWait.forEach(clearTimeout);
        seenWait.clear();
        matches.forEach(c => {
            if (c.classList.contains('d-none')) return;
            if (seenSent.has(c.dataset.anId)) hideNew(c.dataset.anId);      // nakita na, pero pinalitan ang feed
            else if (c.querySelector('.an-new')) seenIO.observe(c);
        });
    }
    document.addEventListener('visibilitychange', () => { if (!document.hidden) watchNew(); });
    feed.addEventListener('click', e => { const c = e.target.closest('.an-card'); if (c) markSeen(c); });

    /* Pulang tuldok kapag may hindi pa nababasa sa ibang frame (notif_bell.js) */
    function markPager() {
        const from = pageNo * PER, un = list => list.some(c => c.classList.contains('nb-new'));
        $('anNewer').classList.toggle('has-new', un(matches.slice(0, from)));
        $('anOlder').classList.toggle('has-new', un(matches.slice(from + PER)));
    }
    document.addEventListener('itsm:nbmarked', markPager);
    function goPage(n) {
        pageNo = n;
        showPage();
        window.scrollTo({ top: Math.max(0, feed.getBoundingClientRect().top + window.scrollY - 90), behavior: 'instant' });
    }
    $('anNewer').addEventListener('click', () => goPage(pageNo - 1));
    $('anOlder').addEventListener('click', () => goPage(pageNo + 1));
    /* Ipakita ang frame ng isang post (notification, bagong save); null kapag wala */
    function reveal(id) {
        const c = feed.querySelector('.an-card[data-an-id="' + CSS.escape(String(id)) + '"]');
        if (!c) return null;
        if (!matches.includes(c)) {                              // natatago ng search / category: alisin
            search.value = ''; cat = '';
            page.querySelectorAll('[data-an-cat]').forEach(x => x.classList.toggle('active', x.dataset.anCat === ''));
            applyFilter();
        }
        pageNo = Math.floor(matches.indexOf(c) / PER);
        showPage();
        return c;
    }

    let cat = '';
    const search = $('anSearch');
    function applyFilter() {
        const q = (search.value || '').trim().toLowerCase();
        const words = q.split(/\s+/).filter(Boolean);
        matches = [];
        feed.querySelectorAll('.an-card').forEach(c => {
            const ok = (!cat || c.dataset.cat === cat) && words.every(w => c.dataset.search.includes(w));
            if (ok) matches.push(c);
        });
        const none = feed.querySelector('.an-nomatch');
        if (none) none.classList.toggle('d-none', matches.length > 0);
        showPage();
    }
    search.addEventListener('input', () => { pageNo = 0; applyFilter(); });
    page.querySelectorAll('[data-an-cat]').forEach(b => b.addEventListener('click', () => {
        cat = cat === b.dataset.anCat ? '' : b.dataset.anCat;
        page.querySelectorAll('[data-an-cat]').forEach(x => x.classList.toggle('active', x.dataset.anCat === cat));
        pageNo = 0;
        applyFilter();
    }));
    function recountChips() {
        const n = {}; let all = 0;
        feed.querySelectorAll('.an-card').forEach(c => { n[c.dataset.cat] = (n[c.dataset.cat] || 0) + 1; all++; });
        page.querySelectorAll('[data-an-cat]').forEach(b => {
            const v = b.dataset.anCat ? (n[b.dataset.anCat] || 0) : all;
            b.querySelector('span').textContent = v;
            if (b.dataset.anCat) b.classList.toggle('is-zero', !v);
        });
    }

    /* ---------- READ MORE ---------- */
    function setupReadMore(root, once) {
        root.querySelectorAll('[data-an-body]').forEach(body => {
            if (!body.offsetParent || (once && body.dataset.rm)) return;         // nakatago (ibang frame): susukatin pag lumabas
            body.dataset.rm = '1';
            body.classList.remove('is-open');
            const btn = body.nextElementSibling;
            if (!btn || !btn.matches('[data-an-readmore]')) return;
            body.classList.add('is-clamped');
            const long = body.scrollHeight > body.clientHeight + 8;
            if (!long) { body.classList.remove('is-clamped'); btn.classList.add('d-none'); return; }
            btn.classList.remove('d-none');
            btn.innerHTML = 'Read more <i class="fa-solid fa-chevron-down"></i>';
        });
    }
    feed.addEventListener('click', e => {
        const b = e.target.closest('[data-an-readmore]');
        if (!b) return;
        const body = b.previousElementSibling;
        const open = body.classList.toggle('is-clamped') === false;
        body.classList.toggle('is-open', open);
        body.scrollTop = 0;
        b.innerHTML = open ? 'Show less <i class="fa-solid fa-chevron-up"></i>' : 'Read more <i class="fa-solid fa-chevron-down"></i>';
    });
    applyFilter();
    window.addEventListener('resize', () => { clearTimeout(window._anRm); window._anRm = setTimeout(() => { feed.querySelectorAll('[data-rm]').forEach(b => { delete b.dataset.rm; }); showPage(); }, 200); });

    /* ---------- LIGHTBOX ---------- */
    const lbEl = $('anLightbox');
    const lb = lbEl && window.bootstrap ? bootstrap.Modal.getOrCreateInstance(lbEl) : null;
    let shots = [], at = 0;
    function showShot() {
        const s = shots[at];
        $('anLbImg').src = s.url; $('anLbImg').alt = s.name;
        $('anLbName').textContent = s.name;
        $('anLbCount').textContent = shots.length > 1 ? `${at + 1} / ${shots.length}` : '';
        lbEl.classList.toggle('single', shots.length < 2);
    }
    feed.addEventListener('click', e => {
        const s = e.target.closest('[data-an-img]');
        if (!s || !lb) return;
        const d = cardData(s.closest('.an-card'));
        shots = (d.files || []).filter(f => f.kind === 'image' && f.url);
        at = +s.dataset.anImg;
        showShot();
        lb.show();
    });
    if (lbEl) {
        $('anLbPrev').addEventListener('click', () => { at = (at - 1 + shots.length) % shots.length; showShot(); });
        $('anLbNext').addEventListener('click', () => { at = (at + 1) % shots.length; showShot(); });
        lbEl.addEventListener('keydown', e => {
            if (e.key === 'ArrowLeft') $('anLbPrev').click();
            if (e.key === 'ArrowRight') $('anLbNext').click();
        });
    }

    /*
     * ====================================================================
     *  ACKNOWLEDGE + COMMENTS (lahat ng user)
     * ====================================================================
     *  ANO ITO : Galaw ng ibaba ng card (an_social_html sa PHP).
     *  GAMIT   : Kusa. Mga button: data-an-social-act="ack|focus|more|delete"
     *  DATA    : POST ?ajax=announcement_feedback&action=ack|comment|delete_comment
     *  OUTPUT  : Pinapalitan ang .an-social ng card ng bagong HTML mula sa server.
     * ====================================================================
     */
    function feedback(action, fields) {
        const fd = new FormData();
        Object.keys(fields).forEach(k => [].concat(fields[k]).forEach(v => fd.append(Array.isArray(fields[k]) ? k + '[]' : k, v)));
        return fetch('?ajax=announcement_feedback&action=' + action, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: fd })
            .then(async r => {
                let d; try { d = JSON.parse(await r.text()); } catch (_) { throw new Error(r.redirected ? 'Your session has expired. Please log in again.' : 'Unexpected server response.'); }
                if (!r.ok || !d.success) throw new Error(d.message || 'Something went wrong.');
                return d;
            });
    }
    function setSocial(card, html, focusBox) {
        const old = card.querySelector('[data-an-social]');
        if (!old || !html) return;
        const tmp = document.createElement('div');
        tmp.innerHTML = html;
        const fresh = tmp.firstElementChild;
        const list = old.querySelector('.an-com-list'), top = list ? list.scrollTop : 0;
        if (card.dataset.comOpen) showComments(fresh, +card.dataset.comOpen);
        old.replaceWith(fresh);
        const nu = fresh.querySelector('.an-com-list');
        if (nu) nu.scrollTop = focusBox ? nu.scrollHeight : top;      // bagong comment: sa dulo; iba: manatili
        if (focusBox) fresh.querySelector('.an-com-form textarea').focus();
    }
    /* Ipakita ang $n pinakabagong comment (nasa sariling scroll frame) */
    function showComments(social, n) {
        const all = [...social.querySelectorAll('.an-com')], more = social.querySelector('.an-com-more');
        all.forEach((c, i) => c.classList.toggle('d-none', i < all.length - n));
        const left = Math.max(0, all.length - n);
        if (more) { more.classList.toggle('d-none', !left); more.textContent = 'View previous comments (' + left + ')'; }
    }
    function growBox(t) { t.style.height = 'auto'; t.style.height = Math.min(t.scrollHeight, 160) + 'px'; }

    feed.addEventListener('click', e => {
        const b = e.target.closest('[data-an-social-act]');
        if (!b) return;
        const card = b.closest('.an-card');
        const id = card && card.dataset.anId;
        if (!id) return;
        const act = b.dataset.anSocialAct;

        if (act === 'focus') {
            const t = card.querySelector('.an-com-form textarea');
            t.focus();
            t.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
        if (act === 'more') {
            const social = card.querySelector('[data-an-social]'), list = social.querySelector('.an-com-list'), h = list.scrollHeight;
            const n = social.querySelectorAll('.an-com:not(.d-none)').length + 10;
            card.dataset.comOpen = n;
            showComments(social, n);
            list.scrollTop += list.scrollHeight - h;             // manatili sa binabasang comment
        }
        if (act === 'ack') {
            if (b.disabled) return;
            const on = !b.classList.contains('is-on');
            // Agad na makita (optimistic), tapos palitan ng sagot ng server
            b.disabled = true;
            b.classList.toggle('is-on', on);
            b.setAttribute('aria-pressed', on);
            b.innerHTML = on ? '<i class="fa-solid fa-circle-check"></i><span>Acknowledged</span>' : '<i class="fa-regular fa-circle-check"></i><span>Acknowledge</span>';
            if (on) { b.classList.add('is-pop'); setTimeout(() => b.classList.remove('is-pop'), 400); }
            feedback('ack', { id, on: on ? 1 : 0, _t: Date.now() })   // _t: para hindi harangin ng submit guard ang mabilis na on/off/on
                .then(d => setSocial(card, d.html))
                .catch(err => {
                    b.classList.toggle('is-on', !on);
                    b.setAttribute('aria-pressed', !on);
                    b.innerHTML = !on ? '<i class="fa-solid fa-circle-check"></i><span>Acknowledged</span>' : '<i class="fa-regular fa-circle-check"></i><span>Acknowledge</span>';
                    toast(err.message, 'danger');
                })
                .finally(() => { b.disabled = false; });
        }
        if (act === 'delete') {
            const row = b.closest('[data-com-id]');
            if (!row) return;
            itsmConfirm({ title: 'Delete this comment?', message: 'This cannot be undone.', confirmText: 'Delete', variant: 'danger' }).then(ok => {
                if (!ok) return;
                row.classList.add('is-busy');
                feedback('delete_comment', { comment_id: row.dataset.comId })
                    .then(d => { setSocial(card, d.html); toast(d.message, 'success'); })
                    .catch(err => { row.classList.remove('is-busy'); toast(err.message, 'danger'); });
            });
        }
    });

    // Kahon ng comment: lumalaki habang nagsusulat; Enter = send
    feed.addEventListener('input', e => {
        const t = e.target.closest('.an-com-form textarea');
        if (!t) return;
        growBox(t);
        t.form.querySelector('.an-com-send').disabled = !t.value.trim();
    });
    feed.addEventListener('keydown', e => {
        const t = e.target.closest('.an-com-form textarea');
        if (!t || e.key !== 'Enter' || e.shiftKey || e.isComposing) return;
        e.preventDefault();
        t.form.requestSubmit();
    });
    feed.addEventListener('submit', e => {
        const form = e.target.closest('[data-an-com-form]');
        if (!form) return;
        e.preventDefault();
        const t = form.querySelector('textarea');
        const send = form.querySelector('.an-com-send');
        const text = t.value.trim();
        if (!text || form.dataset.busy) return;
        if (text.length > 2000) { toast('Comment is too long (max 2,000 characters).', 'danger'); return; }
        const card = form.closest('.an-card');
        form.dataset.busy = '1';
        t.readOnly = true; send.disabled = true;
        feedback('comment', { id: card.dataset.anId, body: text })
            .then(d => { card.dataset.comOpen = Math.max(+card.dataset.comOpen || 0, 2) + 1; setSocial(card, d.html, true); })
            .catch(err => { t.readOnly = false; send.disabled = false; delete form.dataset.busy; toast(err.message, 'danger'); });
    });


    /*
     * ====================================================================
     *  @MENTION: HOVER CARD + PROFILE (lahat ng user)
     * ====================================================================
     *  ANO ITO : Hover / focus sa @mention ng card -> maliit na card:
     *              tao   : avatar, pangalan, position, department · company, area,
     *                      email, "View profile"
     *              grupo : icon, @pangalan, uri at ilang tao
     *            Click (o Enter) sa tao = profile:
     *              admin : User Profile pop-up (assets/js/user_profile.js)
     *              user  : maliit na profile card (pop-up dito)
     *  GAMIT   : Kusa. Info ay nasa data-* ng <span class="an-mention"> (an_body_html sa PHP)
     *  DATA    : data-type, data-value, data-name, data-pos, data-dept, data-company,
     *            data-area, data-email, data-count
     *  OUTPUT  : #anHoverCard, #anMiniProfile
     * ====================================================================
     */
    const AV = ['#1E3A8A', '#0f766e', '#7c3aed', '#be123c', '#b45309', '#0369a1', '#4d7c0f', '#a21caf'];
    const CRC = (() => { const t = []; for (let n = 0; n < 256; n++) { let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1; t[n] = c >>> 0; } return t; })();
    function avColor(name) {                 // kapareho ng an_avatar() sa PHP (crc32)
        const b = new TextEncoder().encode(String(name || '').trim().toLowerCase());
        let c = 0xFFFFFFFF;
        for (let i = 0; i < b.length; i++) c = CRC[(c ^ b[i]) & 0xFF] ^ (c >>> 8);
        return AV[((c ^ 0xFFFFFFFF) >>> 0) % AV.length];
    }
    function initialsOf(name) { return String(name || '').trim().split(/\s+/).slice(0, 2).map(w => w[0] || '').join('').toUpperCase() || '?'; }
    function avatarHtml(name, size) { return `<span class="an-avatar ${size || 'sm'}" style="--av:${avColor(name)}">${esc(initialsOf(name))}</span>`; }
    const G_TYPE = { everyone: ['Everyone', 'fa-users'], position: ['Position', 'fa-id-badge'], department: ['Department', 'fa-sitemap'], company: ['Company', 'fa-building'], area: ['Area', 'fa-location-dot'] };

    const hc = document.createElement('div');
    hc.className = 'an-hc d-none';
    hc.id = 'anHoverCard';
    hc.setAttribute('role', 'tooltip');
    document.body.appendChild(hc);
    let hcFor = null, hcT = 0;
    function hcHtml(m) {
        const d = m.dataset;
        if (d.type === 'user') {
            if (!d.name) return `<div class="an-hc-gone"><i class="fa-solid fa-user-slash"></i>This user is no longer active.</div>`;
            const line2 = [d.dept, d.company].filter(Boolean).join(' · ');
            return `<div class="an-hc-top">${avatarHtml(d.name, 'lg')}<div class="min-w-0"><b>${esc(d.name)}</b>${d.pos ? `<span>${esc(d.pos)}</span>` : ''}</div></div>
                <ul class="an-hc-rows">
                    ${line2 ? `<li><i class="fa-solid fa-sitemap"></i>${esc(line2)}</li>` : ''}
                    ${d.area ? `<li><i class="fa-solid fa-location-dot"></i>${esc(d.area)}</li>` : ''}
                    ${d.email ? `<li><i class="fa-regular fa-envelope"></i>${esc(d.email)}</li>` : ''}
                </ul>
                <button type="button" class="an-hc-btn" data-hc-profile>View profile</button>`;
        }
        const g = G_TYPE[d.type] || ['Group', 'fa-users'];
        const n = +d.count || 0;
        return `<div class="an-hc-top"><span class="an-hc-ico"><i class="fa-solid ${g[1]}"></i></span><div class="min-w-0"><b>${esc(m.textContent)}</b>
                <span>${g[0]}${n ? ' · ' + n + (n === 1 ? ' person' : ' people') : ''}</span></div></div>
                <div class="an-hc-note">${d.type === 'everyone' ? 'Everyone in the system is mentioned.' : `Everyone in this ${g[0].toLowerCase()} is mentioned.`}</div>`;
    }
    function showHc(m) {
        clearTimeout(hcT);
        if (hcFor === m && !hc.classList.contains('d-none')) return;
        hcFor = m;
        hc.innerHTML = hcHtml(m);
        hc.classList.remove('d-none');
        const r = m.getBoundingClientRect();
        const w = hc.offsetWidth, hgt = hc.offsetHeight;
        let top = r.bottom + 8, left = r.left + r.width / 2 - w / 2;
        if (top + hgt > window.innerHeight - 8) top = r.top - hgt - 8;          // walang lugar sa baba: sa taas
        left = Math.max(8, Math.min(left, window.innerWidth - w - 8));
        hc.style.top = top + 'px'; hc.style.left = left + 'px';
    }
    function hideHc(now) {
        clearTimeout(hcT);
        const go = () => { hc.classList.add('d-none'); hcFor = null; };
        if (now) go(); else hcT = setTimeout(go, 180);
    }
    const feedMention = t => { const m = t.closest && t.closest('.an-mention'); return m && feed.contains(m) ? m : null; };
    feed.addEventListener('mouseover', e => { const m = feedMention(e.target); if (m) { clearTimeout(hcT); hcT = setTimeout(() => showHc(m), 250); } });
    feed.addEventListener('mouseout', e => { const m = feedMention(e.target); if (m && !m.contains(e.relatedTarget)) hideHc(); });
    feed.addEventListener('focusin', e => { const m = feedMention(e.target); if (m) showHc(m); });
    feed.addEventListener('focusout', e => { if (feedMention(e.target)) hideHc(); });
    hc.addEventListener('mouseenter', () => clearTimeout(hcT));
    hc.addEventListener('mouseleave', () => hideHc());
    hc.addEventListener('click', e => { if (e.target.closest('[data-hc-profile]') && hcFor) openProfile(hcFor); });
    window.addEventListener('scroll', () => hideHc(true), true);

    // Maliit na profile card (user portal, o kapag walang user_profile.js)
    let mini = null;
    function miniProfile(d) {
        if (!mini) {
            const el = document.createElement('div');
            el.className = 'modal fade an-mini';
            el.id = 'anMiniProfile';
            el.tabIndex = -1;
            el.setAttribute('aria-label', 'Profile');
            el.innerHTML = '<div class="modal-dialog modal-dialog-centered modal-sm"><div class="modal-content"></div></div>';
            document.body.appendChild(el);
            mini = { el, modal: bootstrap.Modal.getOrCreateInstance(el) };
        }
        const rows = [['fa-id-badge', 'Position', d.pos], ['fa-sitemap', 'Department', d.dept], ['fa-building', 'Company', d.company],
                      ['fa-location-dot', 'Area', d.area], ['fa-regular fa-envelope', 'Email', d.email]].filter(r => r[2]);
        mini.el.querySelector('.modal-content').innerHTML = `
            <button type="button" class="btn-close an-mini-x" data-bs-dismiss="modal" aria-label="Close"></button>
            <div class="an-mini-cover"></div>
            <div class="an-mini-body">
                ${avatarHtml(d.name, 'xl')}
                <h5>${esc(d.name)}</h5>
                ${d.pos ? `<div class="an-mini-pos">${esc(d.pos)}</div>` : ''}
                <ul class="an-mini-rows">${rows.map(r => `<li><i class="${r[0].includes(' ') ? r[0] : 'fa-solid ' + r[0]}"></i><span><small>${r[1]}</small>${r[1] === 'Email' ? `<a href="mailto:${esc(r[2])}">${esc(r[2])}</a>` : esc(r[2])}</span></li>`).join('')}</ul>
            </div>`;
        mini.modal.show();
    }
    function openProfile(m) {
        const d = m.dataset;
        if (d.type !== 'user' || !d.name) return;
        hideHc(true);
        if (cfg.portal === 'admin' && window.itsmUserProfile && typeof itsmUserProfile.open === 'function') itsmUserProfile.open(+d.value);
        else miniProfile(d);
    }
    feed.addEventListener('click', e => { const m = feedMention(e.target); if (m) { e.preventDefault(); openProfile(m); } });
    feed.addEventListener('keydown', e => { const m = feedMention(e.target); if (m && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); openProfile(m); } });


    /*
     * ====================================================================
     *  POLL - pagboto (lahat ng user)
     * ====================================================================
     *  ANO ITO : Pili ng sagot (isa o marami), Vote, Show results / Back to vote,
     *            Remove vote, End poll (admin).
     *  GAMIT   : Kusa. Mga button: data-opt-id, data-poll-act="vote|toggle|unvote|end"
     *  DATA    : POST ?ajax=announcement_feedback&action=vote|unvote|end_poll
     *  OUTPUT  : Pinapalitan ang [data-an-poll] ng bagong HTML mula sa server.
     * ====================================================================
     */
    function setPoll(poll, html) {
        if (!html) return;
        const tmp = document.createElement('div');
        tmp.innerHTML = html;
        poll.replaceWith(tmp.firstElementChild);
    }
    feed.addEventListener('click', e => {
        const opt = e.target.closest('.an-poll-opt');
        const act = e.target.closest('[data-poll-act]');
        const poll = (opt || act) && (opt || act).closest('[data-an-poll]');
        if (!poll) return;
        if (opt) {
            if (poll.classList.contains('is-results')) return;          // resulta ang nakikita: walang pili
            const multi = poll.dataset.multi === '1';
            const on = !opt.classList.contains('is-picked');
            if (!multi) poll.querySelectorAll('.an-poll-opt.is-picked').forEach(o => { o.classList.remove('is-picked'); o.setAttribute('aria-pressed', 'false'); });
            opt.classList.toggle('is-picked', multi ? on : true);
            opt.setAttribute('aria-pressed', opt.classList.contains('is-picked'));
            const v = poll.querySelector('[data-poll-act="vote"]');
            if (v) v.disabled = !poll.querySelector('.an-poll-opt.is-picked');
            return;
        }
        if (act.classList.contains('perm-locked') || act.disabled) return;
        const a = act.dataset.pollAct;
        if (a === 'toggle') {
            const r = poll.classList.toggle('is-results');
            act.textContent = r ? 'Back to vote' : 'Show results';
            return;
        }
        if (a === 'end' && !act.dataset.sure) {
            itsmConfirm({ title: 'End this poll now?', message: 'No one can vote after this.', confirmText: 'End poll', variant: 'warning' }).then(ok => { if (ok) { act.dataset.sure = '1'; act.click(); delete act.dataset.sure; } });
            return;
        }
        const fields = { poll_id: poll.dataset.pollId, _t: Date.now() };
        if (a === 'vote') fields.options = [...poll.querySelectorAll('.an-poll-opt.is-picked')].map(o => o.dataset.optId);
        act.disabled = true;
        feedback(a === 'end' ? 'end_poll' : a, fields)
            .then(d => { setPoll(poll, d.html); if (a !== 'vote') toast(d.message, 'success'); })
            .catch(err => { act.disabled = false; toast(err.message, 'danger'); });
    });

    // Bagong feed galing sa iba (live_tables.js)
    window.AN_LIVE = { set(html) { feed.innerHTML = html; recountChips(); applyFilter(); }, reveal };

    if (!cfg.canManage) return;

    /* ======================= ADMIN ======================= */
    function api(action, body) {
        return fetch('?ajax=announcement_api&action=' + action, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body })
            .then(async r => {
                let d; try { d = JSON.parse(await r.text()); } catch (_) { throw new Error(r.redirected ? 'Your session has expired. Please log in again.' : 'Unexpected server response.'); }
                if (!r.ok || !d.success) { const e = new Error(d.message || 'Something went wrong.'); e.data = d; throw e; }
                return d;
            });
    }
    function setFeed(html, focusId) {
        feed.innerHTML = html;
        recountChips();
        applyFilter();
        if (focusId) {
            const c = reveal(focusId);
            if (c) { c.scrollIntoView({ behavior: 'smooth', block: 'center' }); c.classList.add('is-flash'); setTimeout(() => c.classList.remove('is-flash'), 1800); }
        }
    }

    /* ---------- COMPOSER ---------- */
    const mEl = $('anComposer');
    const modal = bootstrap.Modal.getOrCreateInstance(mEl);
    const form = $('anForm');
    const F = name => form.elements[name];          // (form.id / form.title ay katangian ng form mismo)
    const fileIn = $('anFFiles'), drop = $('anDrop'), list = $('anCFiles');
    const EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'zip'];
    let existing = [], removed = new Set(), added = [], busy = false;
    const ICON = { pdf: 'fa-file-pdf', word: 'fa-file-word', excel: 'fa-file-excel', powerpoint: 'fa-file-powerpoint', zip: 'fa-file-zipper', image: 'fa-file-image' };
    const kindOf = n => { const x = n.split('.').pop().toLowerCase(); return ['jpg', 'jpeg', 'png', 'gif', 'webp'].includes(x) ? 'image' : x === 'pdf' ? 'pdf' : ['doc', 'docx'].includes(x) ? 'word' : ['xls', 'xlsx', 'csv'].includes(x) ? 'excel' : ['ppt', 'pptx'].includes(x) ? 'powerpoint' : x === 'zip' ? 'zip' : 'file'; };
    const fmt = b => b < 1048576 ? Math.max(1, Math.round(b / 1024)) + ' KB' : (b / 1048576).toFixed(1) + ' MB';

    function renderFiles() {
        const keep = existing.filter(f => !removed.has(f.id));
        list.innerHTML = keep.map(f => `<li class="an-cf">${f.kind === 'image' && f.url ? `<img src="${esc(f.url)}" alt="">` : `<i class="fa-regular ${ICON[f.kind] || 'fa-file'}"></i>`}
                <span class="an-cf-name" title="${esc(f.name)}">${esc(f.name)}</span><button type="button" class="an-cf-x" data-rm-old="${f.id}" aria-label="Remove ${esc(f.name)}"><i class="fa-solid fa-xmark"></i></button></li>`).join('')
            + added.map((a, i) => `<li class="an-cf is-new">${a.preview ? `<img src="${a.preview}" alt="">` : `<i class="fa-regular ${ICON[kindOf(a.file.name)] || 'fa-file'}"></i>`}
                <span class="an-cf-name" title="${esc(a.file.name)}">${esc(a.file.name)}<small>${fmt(a.file.size)}</small></span><button type="button" class="an-cf-x" data-rm-new="${i}" aria-label="Remove ${esc(a.file.name)}"><i class="fa-solid fa-xmark"></i></button></li>`).join('');
        drop.classList.toggle('d-none', keep.length + added.length >= 10);
    }
    function addFiles(files) {
        clearErr('files');
        for (const f of files) {
            const ext = (f.name.split('.').pop() || '').toLowerCase();
            if (existing.filter(x => !removed.has(x.id)).length + added.length >= 10) { setErr('files', 'You can attach up to 10 files.'); break; }
            if (!EXT.includes(ext)) { setErr('files', `"${f.name}" is not an allowed file type.`); continue; }
            if (f.size > 10485760) { setErr('files', `"${f.name}" is larger than 10 MB.`); continue; }
            added.push({ file: f, preview: f.type.startsWith('image/') ? URL.createObjectURL(f) : '' });
        }
        renderFiles();
    }
    fileIn.addEventListener('change', () => { addFiles(fileIn.files); fileIn.value = ''; });
    drop.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); fileIn.click(); } });
    ['dragenter', 'dragover'].forEach(t => drop.addEventListener(t, e => { e.preventDefault(); drop.classList.add('is-over'); }));
    ['dragleave', 'drop'].forEach(t => drop.addEventListener(t, e => { e.preventDefault(); drop.classList.remove('is-over'); }));
    drop.addEventListener('drop', e => addFiles(e.dataTransfer.files));
    list.addEventListener('click', e => {
        const o = e.target.closest('[data-rm-old]'), n = e.target.closest('[data-rm-new]');
        if (o) removed.add(+o.dataset.rmOld);
        if (n) { const a = added.splice(+n.dataset.rmNew, 1)[0]; if (a && a.preview) URL.revokeObjectURL(a.preview); }
        if (o || n) renderFiles();
    });
    /*
     * ====================================================================
     *  EDITOR NG MESSAGE (formatting toolbar)
     * ====================================================================
     *  ANO ITO : contenteditable na may toolbar: Normal / Heading / Subheading,
     *            Bold, Italic, Underline, Strikethrough, Highlight, Bulleted /
     *            Numbered list, Quote, Link, Divider, Clear formatting, Undo / Redo.
     *            Ctrl+B / I / U / K. Ang i-paste ay nililinis (formatting na
     *            pinapayagan lang). Sa server, nililinis ulit (an_clean_html).
     *  GAMIT   : Kusa sa composer. Laman: body.innerHTML -> FormData "body"
     *  DATA    : #anTb (toolbar), #anFBody (editor)
     *  OUTPUT  : HTML ng message
     * ====================================================================
     */
    const body = $('anFBody'), tb = $('anTb');
    try { document.execCommand('defaultParagraphSeparator', false, 'p'); } catch (_) {}
    const plainLen = () => body.innerText.replace(/\s+$/, '').length;
    const isEmpty = () => !body.innerText.trim() && !body.querySelector('hr');
    function countUp() {
        $('anFCount').textContent = plainLen().toLocaleString();
        body.classList.toggle('is-empty', isEmpty());
    }
    body.addEventListener('input', () => { countUp(); clearErr('body'); });
    function inEditor(node) { return node && (node === body || body.contains(node)); }
    function closestIn(node, sel) {
        const el = node && (node.nodeType === 1 ? node : node.parentElement);
        const c = el && el.closest(sel);
        return c && body.contains(c) ? c : null;
    }
    function toolbarState() {
        const sel = document.getSelection();
        if (!sel.rangeCount || !inEditor(sel.anchorNode)) return;
        ['bold', 'italic', 'underline', 'strikeThrough', 'insertUnorderedList', 'insertOrderedList'].forEach(c => {
            let on = false; try { on = document.queryCommandState(c); } catch (_) {}
            const b = tb.querySelector(`[data-rte="${c}"]`); if (b) { b.classList.toggle('active', on); b.setAttribute('aria-pressed', on); }
        });
        tb.querySelector('[data-rte="mark"]').classList.toggle('active', !!closestIn(sel.anchorNode, 'mark'));
        tb.querySelector('[data-rte="quote"]').classList.toggle('active', !!closestIn(sel.anchorNode, 'blockquote'));
        const h = closestIn(sel.anchorNode, 'h3,h4');
        tb.querySelector('[data-rte="block"]').value = h ? h.tagName.toLowerCase() : 'p';
    }
    document.addEventListener('selectionchange', toolbarState);
    function unwrap(el) { const p = el.parentNode; while (el.firstChild) p.insertBefore(el.firstChild, el); p.removeChild(el); }
    function toggleMark() {
        const sel = document.getSelection();
        if (!sel.rangeCount) return;
        const m = closestIn(sel.anchorNode, 'mark');
        if (m) { unwrap(m); return; }
        const r = sel.getRangeAt(0);
        if (r.collapsed) return;
        const mark = document.createElement('mark');
        mark.appendChild(r.extractContents());
        mark.querySelectorAll('mark').forEach(unwrap);
        r.insertNode(mark);
        sel.removeAllRanges();
        const nr = document.createRange(); nr.selectNodeContents(mark); sel.addRange(nr);
    }
    function addLink() {
        const sel = document.getSelection();
        const cur = closestIn(sel.anchorNode, 'a');
        let url = prompt('Link address (https://…)', cur ? cur.getAttribute('href') : 'https://');
        if (url === null) return;
        url = url.trim();
        if (!url || url === 'https://') { if (cur) unwrap(cur); return; }
        if (!/^(https?:\/\/|mailto:)/i.test(url)) url = (/^[^@\s]+@[^@\s]+$/.test(url) ? 'mailto:' : 'https://') + url;
        if (cur) { cur.setAttribute('href', url); return; }
        if (sel.isCollapsed) document.execCommand('insertHTML', false, `<a href="${esc(url)}">${esc(url)}</a>&nbsp;`);
        else document.execCommand('createLink', false, url);
    }
    function rteCmd(c, v) {
        body.focus();
        if (c === 'block') document.execCommand('formatBlock', false, '<' + v + '>');
        else if (c === 'quote') document.execCommand('formatBlock', false, closestIn(document.getSelection().anchorNode, 'blockquote') ? '<p>' : '<blockquote>');
        else if (c === 'mark') toggleMark();
        else if (c === 'link') addLink();
        else if (c === 'clear') {
            document.execCommand('removeFormat');
            document.execCommand('unlink');
            const sel = document.getSelection(); const m = closestIn(sel.anchorNode, 'mark'); if (m) unwrap(m);
            document.execCommand('formatBlock', false, '<p>');
        }
        else document.execCommand(c, false, null);
        countUp(); toolbarState();
    }
    tb.addEventListener('mousedown', e => { if (e.target.closest('button')) e.preventDefault(); });   // huwag mawala ang selection
    tb.addEventListener('click', e => { const b = e.target.closest('button[data-rte]'); if (b) rteCmd(b.dataset.rte); });
    tb.querySelector('[data-rte="block"]').addEventListener('change', e => rteCmd('block', e.target.value));
    body.addEventListener('keydown', e => {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); rteCmd('link'); }
    });
    // Paste: pinapayagang formatting lang (parehong listahan ng server)
    const KEEP = { P: 'p', DIV: 'p', BR: 'br', STRONG: 'strong', B: 'strong', EM: 'em', I: 'em', U: 'u', S: 's', STRIKE: 's', DEL: 's', MARK: 'mark',
                   H1: 'h3', H2: 'h3', H3: 'h3', H4: 'h4', H5: 'h4', H6: 'h4', UL: 'ul', OL: 'ol', LI: 'li', BLOCKQUOTE: 'blockquote', A: 'a', HR: 'hr' };
    const DROP = /^(SCRIPT|STYLE|IFRAME|OBJECT|EMBED|HEAD|TITLE|META|LINK|SVG|MATH|TEMPLATE|NOSCRIPT|FORM|INPUT|BUTTON|SELECT|TEXTAREA|IMG|VIDEO|AUDIO|CANVAS)$/;
    function cleanNode(n) {
        let out = '';
        n.childNodes.forEach(c => {
            if (c.nodeType === 3) { out += esc(c.nodeValue); return; }
            if (c.nodeType !== 1 || DROP.test(c.tagName)) return;
            const t = KEEP[c.tagName];
            if (!t) { out += cleanNode(c); return; }
            if (t === 'br' || t === 'hr') { out += `<${t}>`; return; }
            if (t === 'a') { const h = c.getAttribute('href') || ''; out += /^(https?:|mailto:)/i.test(h) ? `<a href="${esc(h)}">${cleanNode(c)}</a>` : cleanNode(c); return; }
            out += `<${t}>${cleanNode(c)}</${t}>`;
        });
        return out;
    }
    body.addEventListener('paste', e => {
        const cd = e.clipboardData; if (!cd) return;
        e.preventDefault();
        const html = cd.getData('text/html');
        if (html) {
            const doc = new DOMParser().parseFromString(html, 'text/html');
            document.execCommand('insertHTML', false, cleanNode(doc.body));
        } else {
            const t = cd.getData('text/plain');
            document.execCommand('insertHTML', false, esc(t).split(/\r?\n\r?\n/).map(p => `<p>${p.replace(/\r?\n/g, '<br>')}</p>`).join(''));
        }
        countUp();
    });
    body.addEventListener('drop', e => { if (e.dataTransfer && e.dataTransfer.files.length) e.preventDefault(); });   // larawan: sa "Images & files"

    /*
     * ====================================================================
     *  @MENTIONS SA EDITOR
     * ====================================================================
     *  ANO ITO : Pag-type ng "@" -> dropdown na tumutugma sa sinusulat:
     *              @everyone, @me, tao (pangalan o email), position,
     *              department, company, area. ↑ ↓ pili, Enter / Tab = lagay, Esc = sara.
     *            Bubukas lang kapag ang "@" ay simula ng salita (may space o
     *            simula ng linya bago nito), kaya ang email na "juan@koppel.com"
     *            ay hindi napagkakamalang mention. Ang "@something" na hindi
     *            pinili sa dropdown ay text lang (hindi mention).
     *  GAMIT   : Kusa sa editor ng composer.
     *  DATA    : GET ?ajax=announcement_api&action=mentions (isang beses lang kinukuha)
     *            window.AN_CFG.me (para sa @me)
     *  OUTPUT  : <span class="an-mention" data-type data-value contenteditable="false">@Pangalan</span>
     * ====================================================================
     */
    const mPop = document.createElement('div');
    mPop.className = 'an-mention-pop d-none';
    mPop.setAttribute('role', 'listbox');
    body.closest('.modal-body').appendChild(mPop);
    const M_TYPE = { everyone: ['Everyone', 'fa-users'], me: ['You', 'fa-user-check'], user: ['Person', 'fa-user'], position: ['Position', 'fa-id-badge'],
                     department: ['Department', 'fa-sitemap'], company: ['Company', 'fa-building'], area: ['Area', 'fa-location-dot'] };
    let mDir = null, mDirP = null, mItems = [], mAt = 0, mCtx = null;
    function loadDir() {
        if (mDirP) return mDirP;
        mDirP = fetch('?ajax=announcement_api&action=mentions', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(r => r.json()).then(d => { if (!d.success) throw new Error(d.message); mDir = d; return d; })
            .catch(err => { mDirP = null; throw err; });
        return mDirP;
    }
    const norm = t => String(t || '').toLowerCase().replace(/ /g, ' ');
    function score(label, q, extra) {
        const l = norm(label);
        if (!q) return 3;
        if (l.startsWith(q)) return 0;
        if (l.split(/[\s\/\-.(]+/).some(w => w.startsWith(q))) return 1;
        if (l.includes(q)) return 2;
        if (extra && norm(extra).startsWith(q)) return 1;      // email
        if (extra && norm(extra).includes(q)) return 2;
        return -1;
    }
    function findItems(q) {
        q = norm(q).trim();
        const out = [];
        const add = (it, sc) => { if (sc >= 0) out.push(Object.assign(it, { sc })); };
        add({ type: 'everyone', value: 'everyone', label: 'everyone', sub: 'Everyone in the system' }, score('everyone', q));
        if (cfg.me && cfg.me.id) add({ type: 'me', value: String(cfg.me.id), label: 'me', sub: 'You · ' + cfg.me.name }, score('me', q));
        if (mDir) {
            if (q) mDir.users.forEach(u => add({ type: 'user', value: String(u.id), label: u.name, sub: [u.email, u.sub].filter(Boolean).join(' · ') }, score(u.name, q, u.email)));
            if (q) mDir.groups.forEach(g => add({ type: g.type, value: g.value, label: g.value, sub: M_TYPE[g.type][0] + ' · ' + g.count + (g.count === 1 ? ' person' : ' people') }, score(g.value, q)));
        }
        out.sort((a, b) => a.sc - b.sc || (a.type === 'user') - (b.type === 'user') || a.label.localeCompare(b.label));
        return out.slice(0, 8);
    }
    // Ang "@salita" bago ang cursor (null kapag wala)
    function mentionQuery() {
        const sel = document.getSelection();
        if (!sel.rangeCount || !sel.isCollapsed) return null;
        const node = sel.anchorNode;
        if (!node || node.nodeType !== 3 || !inEditor(node) || closestIn(node, '.an-mention, a')) return null;
        const before = node.data.slice(0, sel.anchorOffset);
        const m = before.match(/(^|[\s (\[{"'“‘])@([^\s @<>][^\n<>]{0,39}|)$/);
        if (!m) return null;
        const q = m[2];
        if ((q.match(/[\s ]/g) || []).length > 3 || /[\s ]{2}$/.test(q)) return null;   // hanggang 4 salita
        return { node, end: sel.anchorOffset, start: sel.anchorOffset - q.length - 1, q };
    }
    function closeMention() { mPop.classList.add('d-none'); mCtx = null; mItems = []; }
    function renderMention() {
        if (!mItems.length) {
            mPop.innerHTML = mCtx && mCtx.q ? '<div class="an-mp-empty">No match. It will stay as plain text.</div>' : '';
            if (!mPop.innerHTML) { mPop.classList.add('d-none'); return; }
        } else {
            mPop.innerHTML = mItems.map((it, i) => `<button type="button" class="an-mp-item${i === mAt ? ' active' : ''}" data-mi="${i}" role="option" aria-selected="${i === mAt}">
                ${it.type === 'user' || it.type === 'me' ? avatarHtml(it.type === 'me' ? cfg.me.name : it.label) : `<span class="an-mp-ico"><i class="fa-solid ${M_TYPE[it.type][1]}"></i></span>`}
                <span class="an-mp-txt"><b>${esc(it.type === 'user' ? it.label : '@' + it.label)}</b><small>${esc(it.sub)}</small></span>
                <span class="an-mp-type">${M_TYPE[it.type][0]}</span></button>`).join('');
        }
        // pwesto: sa ilalim ng cursor
        const r = document.createRange();
        r.setStart(mCtx.node, mCtx.start); r.setEnd(mCtx.node, mCtx.start + 1);
        const rc = r.getBoundingClientRect(), box = mPop.parentElement, bc = box.getBoundingClientRect();
        mPop.classList.remove('d-none');
        const left = Math.max(8, Math.min(rc.left - bc.left, box.clientWidth - mPop.offsetWidth - 8));
        mPop.style.left = left + 'px';
        mPop.style.top = (rc.bottom - bc.top + box.scrollTop + 6) + 'px';
        const act = mPop.querySelector('.active'); if (act) act.scrollIntoView({ block: 'nearest' });
    }
    function updateMention() {
        const ctx = mentionQuery();
        if (!ctx) { closeMention(); return; }
        mCtx = ctx;
        const show = () => { if (mCtx !== ctx) return; mItems = findItems(ctx.q); mAt = 0; renderMention(); };
        if (!mDir && ctx.q) loadDir().then(show).catch(() => show()); else show();
    }
    function pickMention(it) {
        if (!mCtx) return;
        const { node, start, end } = mCtx;
        const type = it.type === 'me' ? 'user' : it.type;
        const label = type === 'user' ? '@' + (it.type === 'me' ? cfg.me.name : it.label) : '@' + it.label;
        const span = document.createElement('span');
        span.className = 'an-mention';
        span.dataset.type = type;
        span.dataset.value = it.value;
        span.contentEditable = 'false';
        span.textContent = label;
        const r = document.createRange();
        r.setStart(node, start); r.setEnd(node, end);
        r.deleteContents();
        r.insertNode(span);
        const sp = document.createTextNode(' ');
        span.after(sp);
        const sel = document.getSelection();
        const c = document.createRange(); c.setStart(sp, 1); c.collapse(true);
        sel.removeAllRanges(); sel.addRange(c);
        closeMention();
        countUp();
        body.focus();
    }
    body.addEventListener('input', updateMention);
    body.addEventListener('click', updateMention);
    body.addEventListener('keydown', e => {
        if (mPop.classList.contains('d-none') || !mItems.length) { if (e.key === 'Escape' && mCtx) { e.preventDefault(); e.stopPropagation(); closeMention(); } return; }
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            mAt = (mAt + (e.key === 'ArrowDown' ? 1 : -1) + mItems.length) % mItems.length;
            renderMention();
        } else if (e.key === 'Enter' || e.key === 'Tab') {
            e.preventDefault();
            pickMention(mItems[mAt]);
        } else if (e.key === 'Escape') {
            e.preventDefault(); e.stopPropagation();     // huwag isara ang pop-up
            closeMention();
        }
    }, true);
    body.addEventListener('blur', () => setTimeout(() => { if (!mPop.contains(document.activeElement)) closeMention(); }, 150));
    mPop.addEventListener('mousedown', e => e.preventDefault());       // huwag mawala ang cursor
    mPop.addEventListener('click', e => { const b = e.target.closest('[data-mi]'); if (b) pickMention(mItems[+b.dataset.mi]); });
    body.closest('.modal-body').addEventListener('scroll', closeMention);

    /*
     * ====================================================================
     *  POLL SA COMPOSER (parang Discord)
     * ====================================================================
     *  ANO ITO : "Add a poll" -> tanong, 2-10 sagot (may emoji picker), tagal,
     *            "Allow multiple answers". May boto na: naka-lock (pwede lang tanggalin).
     *  GAMIT   : Kusa. pollFields(fd) -> idinadagdag ang poll_* sa FormData
     *  DATA    : #anPollBox, #anPollAns, #anEmojiPop
     *  OUTPUT  : poll_on, poll_question, poll_answers[], poll_emojis[], poll_hours, poll_multi, poll_remove
     * ====================================================================
     */
    const pollBox = $('anPollBox'), pollAdd = $('anPollAdd'), pollAns = $('anPollAns'), emojiPop = $('anEmojiPop');
    const EMOJI = ['👍', '👎', '✅', '❌', '❤️', '😀', '😂', '😮', '😢', '🎉', '🔥', '⭐', '💡', '📅', '🕒', '📌', '💻', '🖥️', '🖨️', '📱', '🔒', '🛠️', '📶', '☕', '🍕', '🏆', '🚀', '🙋', '🤔', '👌', '1️⃣', '2️⃣', '3️⃣', '4️⃣', '5️⃣'];
    let pollState = { on: false, locked: false, had: false };
    function answerRow(label, emoji) {
        const li = document.createElement('li');
        li.className = 'an-pc-ans';
        li.innerHTML = `<button type="button" class="an-pc-emoji" data-emoji="${esc(emoji || '')}" aria-label="Pick emoji" title="Pick emoji">${emoji ? esc(emoji) : '<i class="fa-regular fa-face-smile"></i>'}</button>
            <input type="text" class="form-control" maxlength="55" placeholder="Type your answer" value="${esc(label || '')}" aria-label="Answer">
            <button type="button" class="an-cf-x" data-ans-del aria-label="Remove answer"><i class="fa-solid fa-xmark"></i></button>`;
        return li;
    }
    function refreshAnswers() {
        const n = pollAns.children.length;
        $('anPollMore').classList.toggle('d-none', n >= 10);
        pollAns.querySelectorAll('[data-ans-del]').forEach(b => { b.disabled = n <= 2; });
    }
    function setPollUi(on) {
        pollState.on = on;
        pollBox.classList.toggle('d-none', !on);
        pollAdd.classList.toggle('d-none', on);
        $('anPollLock').classList.toggle('d-none', !(on && pollState.locked));
        $('anPollEdit').classList.toggle('an-pc-disabled', on && pollState.locked);
        $('anPollEdit').querySelectorAll('input, select, button').forEach(x => { x.disabled = on && pollState.locked; });
        if (on && !pollState.locked) refreshAnswers();
    }
    function fillPoll(p) {
        pollAns.innerHTML = '';
        const opts = p && p.options && p.options.length ? p.options : [{}, {}];
        opts.forEach(o => pollAns.appendChild(answerRow(o.label, o.emoji)));
        $('anPollQ').value = p ? p.question : '';
        $('anPollMulti').checked = !!(p && p.multi);
        $('anPollHours').value = '24';
        pollState = { on: !!p, locked: !!(p && p.votes > 0), had: p === undefined ? pollState.had : !!p };
        setPollUi(!!p);
    }
    pollAdd.addEventListener('click', () => { if (!pollAns.children.length) fillPoll(undefined); pollState.locked = false; setPollUi(true); $('anPollQ').focus(); });
    $('anPollDel').addEventListener('click', () => {
        const go = () => { fillPoll(undefined); clearErr('poll'); };      // undefined: tandaan na may dating poll (para matanggal pag-save)
        if (!pollState.locked) { go(); return; }
        itsmConfirm({ title: 'Remove this poll?', message: 'Its votes will be deleted when you save.', confirmText: 'Remove', variant: 'danger' }).then(ok => { if (ok) go(); });
    });
    $('anPollMore').addEventListener('click', () => { if (pollAns.children.length < 10) { pollAns.appendChild(answerRow()); refreshAnswers(); pollAns.lastElementChild.querySelector('input').focus(); } });
    pollAns.addEventListener('click', e => {
        const d = e.target.closest('[data-ans-del]');
        if (d && pollAns.children.length > 2) { d.closest('li').remove(); refreshAnswers(); }
        const em = e.target.closest('.an-pc-emoji');
        if (em) openEmoji(em);
    });
    pollAns.addEventListener('keydown', e => {
        if (e.key !== 'Enter' || !e.target.matches('input')) return;
        e.preventDefault();
        const li = e.target.closest('li');
        if (!li.nextElementSibling && pollAns.children.length < 10) $('anPollMore').click();
        else if (li.nextElementSibling) li.nextElementSibling.querySelector('input').focus();
    });
    $('anPollQ').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); const i = pollAns.querySelector('input'); if (i) i.focus(); } });
    let emojiFor = null;
    emojiPop.innerHTML = '<button type="button" class="an-ep-none" data-pick="">No emoji</button>' + EMOJI.map(x => `<button type="button" data-pick="${x}">${x}</button>`).join('');
    function openEmoji(btn) {
        emojiFor = btn;
        const box = btn.closest('.modal-body');
        const r = btn.getBoundingClientRect(), b = box.getBoundingClientRect();
        emojiPop.style.top = (r.bottom - b.top + box.scrollTop + 4) + 'px';
        emojiPop.style.left = (r.left - b.left) + 'px';
        emojiPop.classList.remove('d-none');
    }
    emojiPop.addEventListener('click', e => {
        const b = e.target.closest('[data-pick]');
        if (!b || !emojiFor) return;
        const v = b.dataset.pick;
        emojiFor.dataset.emoji = v;
        emojiFor.innerHTML = v ? esc(v) : '<i class="fa-regular fa-face-smile"></i>';
        emojiPop.classList.add('d-none');
        emojiFor.nextElementSibling.focus();
    });
    document.addEventListener('mousedown', e => { if (!emojiPop.classList.contains('d-none') && !e.target.closest('#anEmojiPop, .an-pc-emoji')) emojiPop.classList.add('d-none'); });
    function pollFields(fd) {
        if (!pollState.on) { if (pollState.had) fd.append('poll_remove', 1); return; }
        fd.append('poll_on', 1);
        if (pollState.locked) return;
        fd.append('poll_question', $('anPollQ').value.trim());
        pollAns.querySelectorAll('li').forEach(li => {
            fd.append('poll_answers[]', li.querySelector('input').value.trim());
            fd.append('poll_emojis[]', li.querySelector('.an-pc-emoji').dataset.emoji || '');
        });
        fd.append('poll_hours', $('anPollHours').value);
        if ($('anPollMulti').checked) fd.append('poll_multi', 1);
    }
    function pollError() {
        if (!pollState.on || pollState.locked) return '';
        if (!$('anPollQ').value.trim()) return 'Please enter the poll question.';
        if ([...pollAns.querySelectorAll('input')].filter(i => i.value.trim()).length < 2) return 'Add at least 2 answers.';
        return '';
    }

    function setErr(f, m) { const b = form.querySelector(`[data-field="${f}"]`); if (!b) return; b.classList.add('is-invalid'); const e = b.querySelector('.an-err'); if (e) e.textContent = m; }
    function clearErr(f) { const b = form.querySelector(`[data-field="${f}"]`); if (b) b.classList.remove('is-invalid'); }
    form.addEventListener('input', e => { const b = e.target.closest('[data-field]'); if (b) b.classList.remove('is-invalid'); });

    function openComposer(d) {
        form.reset();
        form.querySelectorAll('.is-invalid').forEach(x => x.classList.remove('is-invalid'));
        added.forEach(a => a.preview && URL.revokeObjectURL(a.preview));
        existing = d ? (d.files || []) : []; removed = new Set(); added = [];
        F('id').value = d ? d.id : 0;
        F('title').value = d ? d.title : '';
        body.innerHTML = d ? d.body : '';
        body.querySelectorAll('.an-mention').forEach(m => {
            m.contentEditable = 'false';
            m.className = 'an-mention';
            ['title', 'tabindex', 'role', 'aria-label'].forEach(x => m.removeAttribute(x));
        });
        closeMention();
        fillPoll(d && d.poll);
        emojiPop.classList.add('d-none');
        F('note').value = d ? d.note : '';
        (form.querySelector(`input[name="category"][value="${d ? d.category : 'general'}"]`) || {}).checked = true;
        F('pinned').checked = !!(d && d.pinned);
        countUp();
        $('anCTitle').textContent = d ? 'Edit announcement' : 'New announcement';
        $('anSave').querySelector('span').textContent = d ? 'Save changes' : 'Post';
        renderFiles();
        modal.show();
    }
    mEl.addEventListener('shown.bs.modal', () => F('title').focus());
    mEl.addEventListener('hide.bs.modal', e => { if (busy) e.preventDefault(); });

    form.addEventListener('submit', e => {
        e.preventDefault();
        if (busy) return;
        let bad = false;
        if (!F('title').value.trim()) { setErr('title', 'Please enter a title.'); bad = true; }
        const pe = pollError();
        if (pe) { setErr('poll', pe); bad = true; }
        if (isEmpty() && !pollState.on) { setErr('body', 'Please write the announcement or add a poll.'); bad = true; }
        if (plainLen() > 10000) { setErr('body', 'Too long (max 10,000 characters).'); bad = true; }
        if (bad) { const f = form.querySelector('.is-invalid input:not([disabled]), .is-invalid .an-rte'); if (f) f.focus(); return; }
        const fd = new FormData(form);
        fd.delete('files');
        fd.set('body', isEmpty() ? '' : body.innerHTML);
        pollFields(fd);
        removed.forEach(id => fd.append('remove[]', id));
        added.forEach(a => fd.append('files[]', a.file, a.file.name));
        busy = true;
        const btn = $('anSave');
        window.itsmBusy ? itsmBusy(btn, true) : (btn.disabled = true);
        api('save', fd)
            .then(d => { busy = false; modal.hide(); setFeed(d.html, d.id); toast(d.message, 'success'); })
            .catch(err => {
                busy = false;
                const es = err.data && err.data.errors;
                if (es) Object.keys(es).forEach(k => setErr(k, es[k]));
                toast(err.message, 'danger');
            })
            .finally(() => { window.itsmBusy ? itsmBusy(btn, false) : (btn.disabled = false); });
    });

    /* ---------- MGA ACTION ---------- */
    document.addEventListener('click', e => {
        const b = e.target.closest('[data-an-act]');
        if (!b || b.classList.contains('perm-locked')) return;
        const act = b.dataset.anAct;
        if (act === 'new') { openComposer(null); return; }
        const card = b.closest('.an-card');
        const d = card && cardData(card);
        if (!d) return;
        if (act === 'edit') openComposer(d);
        if (act === 'pin') {
            const fd = new FormData(); fd.append('id', d.id); fd.append('pinned', d.pinned ? 0 : 1);
            api('pin', fd).then(r => { setFeed(r.html, d.id); toast(r.message, 'success'); }).catch(err => toast(err.message, 'danger'));
        }
        if (act === 'delete') {
            itsmConfirm({ title: 'Delete this announcement?', message: d.title, note: 'Its images and files are also removed. This cannot be undone.', confirmText: 'Delete', variant: 'danger' }).then(ok => {
                if (!ok) return;
                const fd = new FormData(); fd.append('id', d.id);
                api('delete', fd).then(r => { setFeed(r.html); toast(r.message, 'success'); }).catch(err => toast(err.message, 'danger'));
            });
        }
    });
})();
