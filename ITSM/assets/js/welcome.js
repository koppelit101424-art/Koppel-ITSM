/*
 * ============================================================================
 *  WELCOME / QUICK VIEW (Bootstrap modal)
 * ============================================================================
 *  ANO ITO : Pagkatapos mag-login: bati + mga kailangang gawin + announcements.
 *            Pindutin ang row = pupunta sa page; Close = mananatili.
 *            Bukas ulit kahit kailan: pangalan (kanang-itaas) > Quick view.
 *  GAMIT   : <script src="../assets/js/welcome.js" data-auto="1" data-uid="5"> (shared/user_menu.php)
 *  DATA    : GET index.php?ajax=get_welcome ; localStorage itsmWelcomeOff<uid>
 *  OUTPUT  : Modal. Hindi kusang bubukas kapag pinili ng user na huwag, o kapag
 *            may binubuksan nang record ang link (hal. /user/tickets?open=5).
 * ============================================================================
 */
(function () {
    'use strict';
    if (window.__itsmWelcome) return;
    window.__itsmWelcome = true;
    var me = document.currentScript, KEY = 'itsmWelcomeOff' + me.dataset.uid, el = null, busy = false, goTo = '';

    function off() { try { return localStorage.getItem(KEY) === '1'; } catch (e) { return false; } }
    function setOff(v) { try { v ? localStorage.setItem(KEY, '1') : localStorage.removeItem(KEY); } catch (e) {} }
    function node(tag, cls, text) { var n = document.createElement(tag); if (cls) n.className = cls; if (text) n.textContent = text; return n; }
    function row(o) {
        var a = node('a', 'wl-row');
        a.href = o.href;
        a.appendChild(node('span', 'wl-ico wl-' + (o.tone || 'blue'))).appendChild(node('i', 'bi ' + o.icon)).setAttribute('aria-hidden', 'true');
        var t = a.appendChild(node('span', 'wl-text'));
        var b = t.appendChild(node('b', '', o.title));
        if (o.isNew) b.appendChild(node('span', 'badge wl-new', 'New'));
        if (o.sub) t.appendChild(node('small', '', o.sub));
        a.appendChild(node('i', 'bi bi-chevron-right wl-go')).setAttribute('aria-hidden', 'true');
        return a;
    }
    function greeting() { var h = new Date().getHours(); return h < 12 ? 'Good morning' : h < 18 ? 'Good afternoon' : 'Good evening'; }

    function build() {
        if (el && el.isConnected) return el;
        el = node('div', 'modal fade wl');
        el.id = 'itsmWelcome';
        el.tabIndex = -1;
        el.setAttribute('aria-labelledby', 'wlTitle');
        el.setAttribute('aria-hidden', 'true');
        el.innerHTML = '<div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">'
            + '<div class="modal-header"><div class="min-w-0"><h2 class="modal-title" id="wlTitle"></h2><p class="wl-date"></p></div>'
            + '<button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>'
            + '<div class="modal-body"></div>'
            + '<div class="modal-footer"><label class="wl-off form-check"><input type="checkbox" class="form-check-input"><span class="form-check-label">Don\'t show after I sign in</span></label>'
            + '<button type="button" class="btn btn-primary px-4" data-bs-dismiss="modal">Close</button></div></div></div>';
        document.body.appendChild(el);
        el.querySelector('input').addEventListener('change', function () { setOff(this.checked); });
        el.addEventListener('click', function (e) {
            var a = e.target.closest('a.wl-row');
            if (!a || e.button || e.ctrlKey || e.metaKey || e.shiftKey) return;
            e.preventDefault();
            goTo = a.href;
            bootstrap.Modal.getInstance(el).hide();
        });
        el.addEventListener('hidden.bs.modal', function () {
            var u = goTo;
            goTo = '';
            if (u) { if (window.itsmNav) itsmNav.go(u); else location.href = u; }
        });
        return el;
    }

    function fill(d) {
        build();
        el.querySelector('#wlTitle').textContent = greeting() + (d.name ? ', ' + d.name : '');
        el.querySelector('.wl-date').textContent = 'Welcome to Koppel ITSM. Today is ' + new Date().toLocaleDateString('en-PH', { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' }) + '.';
        el.querySelector('input').checked = off();
        var body = el.querySelector('.modal-body');
        body.textContent = '';
        if (d.todo.length) {
            body.appendChild(node('h3', 'wl-h', 'Needs your attention'));
            d.todo.forEach(function (o) { body.appendChild(row(o)); });
        } else {
            var ok = body.appendChild(node('div', 'wl-clear'));
            ok.appendChild(node('i', 'bi bi-check-circle')).setAttribute('aria-hidden', 'true');
            ok.appendChild(node('span', '', 'You are all caught up. Nothing needs your attention right now.'));
        }
        if (d.news.length) {
            body.appendChild(node('h3', 'wl-h', 'Latest announcements'));
            d.news.forEach(function (n) {
                body.appendChild(row({ icon: 'bi-megaphone', tone: 'plain', title: n.title, isNew: n.isNew, href: n.href,
                    sub: new Date(n.ts * 1000).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' }) }));
            });
        }
    }

    function show(auto) {
        if (busy) return;
        busy = true;
        fetch('index.php?ajax=get_welcome', { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } })
            .then(function (r) { if (!r.ok || r.redirected) throw new Error(); return r.json(); })
            .then(function (d) {
                if (!d.success) throw new Error();
                if (auto && document.querySelector('.modal.show, .driver-active')) return;      // may ibang bukas: huwag makisabay
                fill(d);
                bootstrap.Modal.getOrCreateInstance(el).show();
            })
            .catch(function () { if (!auto && window.showToast) showToast('Quick view could not be opened. Please try again.', 'warning'); })
            .then(function () { busy = false; });
    }

    document.addEventListener('click', function (e) { if (e.target.closest && e.target.closest('[data-quick-view]')) show(false); });
    if (me.dataset.auto === '1' && !location.search && !off()) {
        var start = function () { setTimeout(function () { show(true); }, 250); };
        if (document.readyState === 'complete') start(); else window.addEventListener('load', start);
    }
})();
