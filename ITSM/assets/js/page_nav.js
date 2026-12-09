/*
 * ============================================================================
 *  PAGE NAV - lipat ng page nang WALANG buong reload
 * ============================================================================
 *  ANO ITO : Kapag pinindot ang link ng ibang page (sidebar o loob ng page),
 *            hindi na nire-reload ang buong browser page. Ganito ang galaw:
 *              1. Lalabas ang manipis na progress bar sa itaas (header).
 *              2. Kukunin sa server ang bagong page (fetch, buong HTML pa rin
 *                 kaya walang binago sa PHP).
 *              3. Lilinisin ang lumang page: mga timer, realtime (EventSource),
 *                 listener sa document / window, DataTables, Chart, pop-up.
 *              4. Papalitan LANG ang laman ng .content; ang sidebar, header,
 *                 notification bell at iba pa ay hindi gagalaw.
 *              5. Patatakbuhin ulit ang mga script ng bagong page.
 *            Teknik: "PJAX" / fetch-and-swap (kagaya ng Turbo Drive at
 *            htmx hx-boost), pero ginawa rito para sa mga script ng ITSM.
 *
 *  GAMIT   : Sa <head> ng admin/index.php at user/index.php, PAGKATAPOS ng jQuery + Bootstrap
 *            at BAGO ang form_guard.js:
 *              <link rel="stylesheet" href="../assets/css/page_nav.css">
 *              <script src="../assets/js/page_nav.js"></script>
 *
 *            Huwag i-AJAX ang isang link / form:  data-no-nav
 *            Lumipat gamit ang JS:                itsmNav.go('?page=dashboard')
 *            I-refresh ang page nang walang reload: itsmNav.reload()
 *            Sariling Back/Forward ng page:       itsmNav.ownHistory()
 *            Linisin ang sariling bagay pag-alis: itsmNav.onLeave(fn)
 *            Pagkatapos mapalitan ang page:       document 'itsm:navload'
 *
 *  DATA    : Mga link na ?page= sa parehong portal (admin o user).
 *            Hindi sakop: ?ajax=, print, login, crud/ (lumang form page),
 *            target="_blank", download, POST form, Ctrl/Shift + click.
 *
 *  OUTPUT  : Walang return. Kapag may pumalya (walang internet, nag-expire
 *            ang session, error ng script ng page) -> normal na reload na
 *            lang ng page na iyon, kaya hindi maiiwang sira ang page.
 * ============================================================================
 */
(function () {
    'use strict';
    if (window.itsmNav || !window.fetch || !window.DOMParser || !history.pushState || !window.Promise) return;

    var NS = '.itsmpage';                       // namespace ng jQuery event ng page
    var SKIP_PAGE = /^(login$|\.\.\/)|(^|\/)(print|crud)\/|preview_|export|generate_/;
    var HARD_KEY = 'itsmNavHard3' + (/\/user\//.test(location.pathname) ? 'U' : '');              // mga page na laging buong reload (2: naayos na ang Dashboard, kalimutan ang lumang listahan)
    var _setTimeout = window.setTimeout.bind(window);
    var _setInterval = window.setInterval.bind(window);
    var _clearTimeout = window.clearTimeout.bind(window);

    // =====================================================================
    //  1. REGISTRY: lahat ng iniwan ng page (lilinisin pag-alis)
    // =====================================================================
    function newReg() {
        return { timers: [], intervals: [], sources: [], listeners: [], bodyNodes: [], leave: [] };
    }
    var reg = newReg();
    var depth = 0;          // > 0 = tumatakbo ang code ng page (ready / DOMContentLoaded)
    var jqDepth = 0;        // > 0 = nasa loob ng jQuery .on (huwag bilangin ang loob nito)
    var swapping = false;   // tumatakbo ang script ng bagong page (pagkatapos ng swap)
    var queue = [];         // DOMContentLoaded / ready na hinihintay habang swapping

    function contentEl() { return document.querySelector('.content'); }

    /*
     * Code ba ng page ang tumatakbo ngayon?
     *  - script na nasa loob ng .content (kasabay ng pag-load), o
     *  - ready / DOMContentLoaded na inirehistro ng ganoong script
     */
    function isPage() {
        if (depth > 0) return true;
        var cs = document.currentScript;
        return !!(cs && cs.closest && cs.closest('.content'));
    }

    /*
     * Galing ba sa script ng SHELL (toast.js, form_guard.js, logs_float.js...)
     * ang tawag, kahit page ang nag-utos? Hal. showToast() sa init ng page:
     * ang timer / lalagyan ng toast ay sa shell, hindi dapat linisin.
     * Tinitingnan ang stack: unang file na hindi page_nav / library.
     */
    var shellCache = {}, shellCount = -1;
    function shellFiles() {
        if (document.scripts.length !== shellCount) {
            shellCount = document.scripts.length;
            shellCache = {};
            Array.prototype.forEach.call(document.scripts, function (s) {
                if (s.src && !s.closest('.content')) shellCache[s.src.split(/[?#]/)[0]] = 1;
            });
        }
        return shellCache;
    }
    function calledByShell() {
        var st = (new Error()).stack || '';
        var re = /(https?:\/\/[^\s)'"@]+?):\d+:\d+/g, m;
        while ((m = re.exec(st))) {
            var f = m[1].split(/[?#]/)[0];
            if (/\/page_nav\.js$/.test(f)) continue;
            if (f.indexOf(location.origin + '/') !== 0 || /\/vendor\/|\.min\.js$/.test(f)) continue;  // library: tingnan ang tumawag
            return !!shellFiles()[f];
        }
        return false;
    }
    function isPageCall() { return isPage() && !calledByShell(); }

    function runAsPage(fn, ctx, args) {
        depth++;
        try { return fn.apply(ctx, args); } finally { depth--; }
    }

    // ---- Timers ----------------------------------------------------------
    // Timer ng page: ang callback ay tumatakbo rin "bilang page", kaya ang
    // paulit-ulit na setTimeout (poll -> setTimeout(poll)) ay nalilinis din.
    function pageTimer(orig, list) {
        return function (fn) {
            if (!isPageCall()) return orig.apply(null, arguments);
            var args = Array.prototype.slice.call(arguments);
            if (typeof fn === 'function') args[0] = function () { return runAsPage(fn, this, arguments); };
            var id = orig.apply(null, args);
            reg[list].push(id);
            return id;
        };
    }
    window.setTimeout = pageTimer(_setTimeout, 'timers');
    window.setInterval = pageTimer(_setInterval, 'intervals');

    // ---- Realtime (EventSource): page lang ang gumagamit, kaya lahat ----
    if (window.EventSource) {
        var _ES = window.EventSource;
        var ES = function (url, cfg) {
            var es = cfg === undefined ? new _ES(url) : new _ES(url, cfg);
            // Page lang ang isinasara pag-alis; ang sa shell (hal. notification bell) ay tuloy
            if (!calledByShell()) { es.__itsmPage = true; reg.sources.push(es); }
            return es;
        };
        ES.prototype = _ES.prototype;
        ES.CONNECTING = 0; ES.OPEN = 1; ES.CLOSED = 2;
        window.EventSource = ES;

        // onerror / onmessage / onopen: tumatakbo "bilang page", kaya ang
        // reconnect na setTimeout(connect, 15000) ay nalilinis din pag-alis
        ['onerror', 'onmessage', 'onopen'].forEach(function (p) {
            var d = Object.getOwnPropertyDescriptor(_ES.prototype, p);
            if (!d || !d.set || !d.configurable) return;
            Object.defineProperty(_ES.prototype, p, {
                configurable: true, enumerable: d.enumerable,
                get: function () { return this['__itsm_' + p] || null; },
                set: function (fn) {
                    this['__itsm_' + p] = fn;
                    d.set.call(this, typeof fn === 'function' && this.__itsmPage ? function (e) { return runAsPage(fn, this, [e]); } : fn);
                }
            });
        });
    }
    var esWrapped = window.WeakMap ? new WeakMap() : null;   // listener ng EventSource -> wrapper

    // ---- Listener sa document / window / <html> / <body> ----------------
    function isGlobal(t) {
        return t === document || t === window || t === document.documentElement || t === document.body;
    }
    var _add = EventTarget.prototype.addEventListener;
    var _remove = EventTarget.prototype.removeEventListener;
    EventTarget.prototype.removeEventListener = function (type, fn, opts) {
        var w = fn && esWrapped && esWrapped.get(fn);
        if (w && _ES && this instanceof _ES) _remove.call(this, type, w, opts);
        return _remove.call(this, type, fn, opts);
    };
    EventTarget.prototype.addEventListener = function (type, fn, opts) {
        // es.addEventListener('message', fn): tumatakbo rin "bilang page"
        if (_ES && esWrapped && typeof fn === 'function' && this instanceof _ES && this.__itsmPage) {
            var w = esWrapped.get(fn);
            if (!w) { w = function (e) { return runAsPage(fn, this, [e]); }; esWrapped.set(fn, w); }
            return _add.call(this, type, w, opts);
        }
        if (fn && !jqDepth && isGlobal(this) && isPageCall()) {
            var lateDcl = type === 'DOMContentLoaded' && document.readyState !== 'loading';
            var lateLoad = type === 'load' && this === window && document.readyState === 'complete';
            if (lateDcl || lateLoad) {                  // tapos na ang event: patakbuhin na lang
                later(fn, this, type);
                return;
            }
            if (type === 'DOMContentLoaded' || (type === 'load' && this === window)) {
                var orig = fn;
                fn = function (e) { return runAsPage(typeof orig === 'function' ? orig : orig.handleEvent, typeof orig === 'function' ? this : orig, [e]); };
            }
            reg.listeners.push([this, type, fn, opts]);
        }
        return _add.call(this, type, fn, opts);
    };

    function later(fn, ctx, type) {
        var call = function () {
            var f = typeof fn === 'function' ? fn : fn.handleEvent;
            runAsPage(f, typeof fn === 'function' ? ctx : fn, [new Event(type)]);
        };
        if (swapping) queue.push(call);
        else _setTimeout(call, 0);
    }

    // ---- Elemento na idinikit ng page sa <body> (bulk bar, pop-up atbp.) --
    ['appendChild', 'insertBefore'].forEach(function (m) {
        var o = Node.prototype[m];
        Node.prototype[m] = function (node) {
            if (this === document.body && node && isPageCall()) reg.bodyNodes.push(node);
            return o.apply(this, arguments);
        };
    });
    ['append', 'prepend'].forEach(function (m) {
        var o = Element.prototype[m];
        if (!o) return;
        Element.prototype[m] = function () {
            if (this === document.body && isPageCall()) {
                for (var i = 0; i < arguments.length; i++) if (arguments[i] && arguments[i].nodeType) reg.bodyNodes.push(arguments[i]);
            }
            return o.apply(this, arguments);
        };
    });

    // ---- jQuery: $(document).on(...) ng page -> may namespace .itsmpage --
    // Lahat ng jQuery na na-load (may page na nagla-load ulit ng jQuery,
    // hal. dashboard.php), kaya naka-patch din ang bago.
    var jqs = [];
    var addNs = function (types) {
        return String(types).split(/\s+/).filter(Boolean).map(function (t) { return t + NS; }).join(' ');
    };
    function patchJq(jQ) {
        if (!jQ || !jQ.fn || jQ.fn.__itsmNav) return;
        jQ.fn.__itsmNav = 1;
        jqs.push(jQ);
        ['on', 'one'].forEach(function (m) {
            var orig = jQ.fn[m];
            jQ.fn[m] = function (types) {
                var args = Array.prototype.slice.call(arguments);
                if (Array.prototype.some.call(this, isGlobal) && isPageCall()) {
                    if (typeof types === 'string') {
                        // $(window).on('load', fn) habang tapos na ang load
                        if (/^load(\.|$)/.test(types) && this[0] === window && document.readyState === 'complete') {
                            var h = args[args.length - 1];
                            if (typeof h === 'function') { later(h, window, 'load'); return this; }
                        }
                        args[0] = addNs(types);
                    } else if (types && typeof types === 'object') {
                        var o = {};
                        for (var k in types) if (Object.prototype.hasOwnProperty.call(types, k)) o[addNs(k)] = types[k];
                        args[0] = o;
                    }
                }
                jqDepth++;
                try { return orig.apply(this, args); } finally { jqDepth--; }
            };
        });

        // $(fn) / $(document).ready(fn) ng page
        var origReady = jQ.fn.ready;
        jQ.fn.ready = function (fn) {
            if (typeof fn !== 'function' || !isPage()) return origReady.call(this, fn);
            if (swapping) { queue.push(function () { runAsPage(fn, document, [jQ]); }); return this; }
            return origReady.call(this, function () { return runAsPage(fn, this, arguments); });
        };
    }
    patchJq(window.jQuery);
    try {
        var curJq = window.jQuery;
        Object.defineProperty(window, 'jQuery', {
            configurable: true,
            get: function () { return curJq; },
            set: function (v) { curJq = v; patchJq(v); }
        });
    } catch (e) {}

    // =====================================================================
    //  2. PAGLILINIS NG LUMANG PAGE
    // =====================================================================
    function teardown(content) {
        ownHistory = false;
        var r = reg;
        reg = newReg();

        r.leave.forEach(function (fn) { try { fn(); } catch (e) { console.error(e); } });

        // Pop-up na bukas (Bootstrap)
        if (window.bootstrap && bootstrap.Modal) {
            document.querySelectorAll('.modal.show').forEach(function (m) {
                if (!content.contains(m) && r.bodyNodes.indexOf(m) < 0) return;
                try { var inst = bootstrap.Modal.getInstance(m); if (inst) inst.hide(); } catch (e) {}
            });
        }

        // DataTables at Chart.js ng page
        var $ = window.jQuery;
        if ($ && $.fn.dataTable && $.fn.dataTable.tables) {
            $.fn.dataTable.tables().forEach(function (t) {
                if (content.contains(t)) { try { $(t).DataTable().destroy(); } catch (e) {} }
            });
        }
        if (window.Chart && Chart.instances) {
            Object.keys(Chart.instances).forEach(function (k) {
                var c = Chart.instances[k];
                if (c && c.canvas && content.contains(c.canvas)) { try { c.destroy(); } catch (e) {} }
            });
        }

        r.timers.forEach(_clearTimeout);
        r.intervals.forEach(function (id) { clearInterval(id); });
        r.sources.forEach(function (es) { try { es.close(); } catch (e) {} });
        r.listeners.forEach(function (l) { try { l[0].removeEventListener(l[1], l[2], l[3]); } catch (e) {} });
        jqs.forEach(function (j) { try { j([document, window, document.documentElement, document.body]).off(NS); } catch (e) {} });

        r.bodyNodes.forEach(function (n) { if (n.parentNode) n.parentNode.removeChild(n); });
        document.querySelectorAll('body > .modal-backdrop, body > .offcanvas-backdrop, body > .tooltip, body > .popover, body > .select2-container, body > .dropdown-menu.show')
            .forEach(function (n) { n.remove(); });
        if (!document.querySelector('.modal.show')) {
            document.body.classList.remove('modal-open');
            document.body.style.removeProperty('overflow');
            document.body.style.removeProperty('padding-right');
        }

        // Laman: jQuery .empty() para malinis din ang data / event ng mga elemento
        if ($) $(content).empty(); else content.innerHTML = '';
    }

    // =====================================================================
    //  3. PROGRESS BAR (manipis na guhit sa itaas)
    // =====================================================================
    var bar = {
        el: null, val: 0, timer: null,
        start: function () {
            if (!this.el) {
                this.el = document.createElement('div');
                this.el.id = 'itsmNavBar';
                this.el.setAttribute('aria-hidden', 'true');
                document.body.appendChild(this.el);
            }
            clearInterval(this.timer);
            this.el.classList.remove('done');
            this.el.classList.add('show');
            this.set(0.08);
            var self = this;
            this.timer = _setInterval(function () {      // dahan-dahang umuusad habang naghihintay
                self.set(self.val + (0.9 - self.val) * 0.08);
            }, 250);
            document.documentElement.classList.add('itsm-nav-busy');
        },
        set: function (v) {
            this.val = Math.min(1, Math.max(this.val, v));
            if (this.el) this.el.style.transform = 'scaleX(' + this.val + ')';
        },
        done: function () {
            clearInterval(this.timer);
            document.documentElement.classList.remove('itsm-nav-busy');
            if (!this.el) return;
            this.set(1);
            var el = this.el, self = this;
            el.classList.add('done');
            _setTimeout(function () {
                if (!el.classList.contains('done')) return;   // may bagong lipat na
                el.classList.remove('show', 'done');
                self.val = 0;
                el.style.transform = 'scaleX(0)';
            }, 350);
        }
    };

    // =====================================================================
    //  4. ALIN ANG PUWEDENG I-AJAX
    // =====================================================================
    function portalDir(path) { return path.replace(/[^\/]*$/, ''); }
    function pageOf(href) {
        return itsmPageOf(href);
    }
    function hardPages() {
        // { page: oras }: 10 minuto lang, para hindi habang-buhay na nagre-reload dahil sa isang error
        try {
            var o = JSON.parse(sessionStorage.getItem(HARD_KEY) || '{}');
            return Object.keys(o).filter(function (k) { return Date.now() - o[k] < 600000; });
        } catch (e) { return []; }
    }
    function addHard(p) {
        try {
            var o = JSON.parse(sessionStorage.getItem(HARD_KEY) || '{}');
            o[p] = Date.now();
            sessionStorage.setItem(HARD_KEY, JSON.stringify(o));
        } catch (e) {}
    }

    /* URL na puwedeng i-swap, o null kung buong reload dapat */
    function navigable(href) {
        var u;
        try { u = new URL(href, location.href); } catch (e) { return null; }
        if (u.origin !== location.origin || !/^https?:$/.test(u.protocol)) return null;
        if (portalDir(u.pathname) !== portalDir(location.pathname)) return null;
        var file = u.pathname.split('/').pop();
        if (file && file !== 'index.php' && !(window.ITSM_ROUTES || {})[file]) return null;
        if (u.searchParams.has('ajax')) return null;
        var p = itsmPageOf(u.href);
        if (SKIP_PAGE.test(p)) return null;
        if (hardPages().indexOf(p || 'dashboard') >= 0) return null;
        // #hash lang sa parehong page: hayaan ang browser
        if (u.hash && u.pathname === location.pathname && u.search === location.search) return null;
        return u.href;
    }

    // =====================================================================
    //  5. PAGPALIT NG PAGE
    // =====================================================================
    var ctrl = null;        // AbortController ng kasalukuyang lipat
    var navId = 0;
    var shellSrcs = null;   // script ng shell (head, sidebar, header): hindi na uulitin
    var seenLibs = {};      // vendor / CDN library na na-load na: isang beses lang

    function hard(url) { location.href = url; }

    function isLib(u) {
        return u.origin !== location.origin || /\/vendor\//.test(u.pathname) || /\.min\.js$/.test(u.pathname);
    }

    function initSrcs() {
        if (shellSrcs) return;
        shellSrcs = {};
        Array.prototype.forEach.call(document.scripts, function (s) {
            if (!s.src) return;
            if (!s.closest('.content')) shellSrcs[s.src] = 1;
            seenLibs[s.src] = 1;
        });
    }

    /* Sidebar: active na link + bukas na grupo, gaya ng gawa ng server */
    function syncSidebar(doc) {
        var cur = document.getElementById('sidebar');
        var nu = doc.getElementById('sidebar');
        if (!cur || !nu) return;
        var active = {};
        nu.querySelectorAll('a.active[href]').forEach(function (a) { active[a.getAttribute('href')] = 1; });
        cur.querySelectorAll('a[href]').forEach(function (a) {
            var on = !!active[a.getAttribute('href')];
            a.classList.toggle('active', on);
            if (on) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current');
        });
        var nuGroups = nu.querySelectorAll('.menu-group');
        cur.querySelectorAll('.menu-group').forEach(function (g, i) {
            var nb = nuGroups[i] && nuGroups[i].querySelector('.dropdown-btn');
            var cb = g.querySelector('.dropdown-btn');
            var sub = g.querySelector('.submenu');
            if (!nb || !cb || !sub) return;
            var open = nb.classList.contains('active');
            cb.classList.toggle('active', open);
            if (open) { sub.classList.add('show'); cb.setAttribute('aria-expanded', 'true'); }
        });
        // Mobile drawer at tooltip: isara
        cur.classList.remove('drawer-open', 'active');
        var ov = document.querySelector('.sidebar-overlay');
        if (ov) ov.classList.remove('active');
        var tip = document.querySelector('.sb-tip.show');
        if (tip) tip.classList.remove('show');
    }

    /* Hintayin ang CSS ng bagong laman (max 1.5s) para walang "pangit muna" */
    function waitStyles(root) {
        var links = Array.prototype.filter.call(root.querySelectorAll('link[rel="stylesheet"]'), function (l) { return !l.sheet; });
        if (!links.length) return Promise.resolve();
        return Promise.race([
            Promise.all(links.map(function (l) { return new Promise(function (r) { l.addEventListener('load', r); l.addEventListener('error', r); }); })),
            new Promise(function (r) { _setTimeout(r, 1500); })
        ]);
    }

    /* Error ng script habang pinapatakbo ang bagong page */
    var runErrors = 0, lastErr = null, errNotes = [];
    // Itala sa Logs ang error (para makita kung BAKIT nag-reload ang page)
    function noteErr(msg, where) { if (errNotes.length < 5) errNotes.push(String(msg || 'error').slice(0, 240) + (where ? ' @ ' + String(where).slice(-120) : '')); }
    function sendErrs(page) {
        if (!errNotes.length) return;
        try {
            var body = 'events=' + encodeURIComponent(JSON.stringify(errNotes.map(function (m) {
                return { t: 'js_error', to: m, page: page, key: page, url: location.pathname + location.search, at: new Date().toTimeString().slice(0, 8) };
            })));
            var x = new XMLHttpRequest();
            x.open('POST', 'index.php?ajax=ui_log', false);            // sabay, bago ang reload
            x.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
            x.send(body);
        } catch (e) { /* walang magagawa */ }
        errNotes = [];
    }
    _add.call(window, 'error', function (e) {
        if (!swapping || !e || e.target !== window) return;
        lastErr = e;
        if (/already been declared|redeclar/i.test(e.message || '')) { e.preventDefault(); return; }
        // Hindi sira ng page: abiso ng browser (Chrome), extension, ibang site
        if (/ResizeObserver loop/i.test(e.message || '') || String(e.filename || '').indexOf(location.origin) !== 0) return;
        runErrors++;
        noteErr(e.message, (e.filename || '') + ':' + (e.lineno || 0));
    }, true);

    /* Patakbuhin ang mga script ng bagong laman, sunod-sunod */
    function runScripts(root) {
        var list = Array.prototype.slice.call(root.querySelectorAll('script'));
        var i = 0;
        return new Promise(function (resolve) {
            (function next() {
                if (i >= list.length) { resolve(); return; }
                var old = list[i++];
                var type = (old.getAttribute('type') || '').trim().toLowerCase();
                if (type && !/^(text|application)\/(x-)?(java|ecma)script$|^module$/.test(type)) { next(); return; }

                var s = document.createElement('script');
                Array.prototype.forEach.call(old.attributes, function (a) { s.setAttribute(a.name, a.value); });

                if (old.hasAttribute('src')) {
                    var u = new URL(old.getAttribute('src'), location.href);
                    if (shellSrcs[u.href] || (isLib(u) && seenLibs[u.href])) { next(); return; }   // huwag ulitin
                    seenLibs[u.href] = 1;
                    s.async = false;
                    var done = false, t = 0;
                    var fin = function () { if (done) return; done = true; _clearTimeout(t); next(); };
                    t = _setTimeout(fin, 15000);                       // huwag maipit sa mabagal na CDN
                    s.onload = s.onerror = fin;
                    old.parentNode.replaceChild(s, old);
                    return;
                }

                // Inline: kapag "already declared" ang const / let (pangalawang
                // bisita), ulitin sa loob ng { } para sariling scope ang mga ito.
                lastErr = null;
                s.text = old.text;
                old.parentNode.replaceChild(s, old);
                if (lastErr && /already been declared|redeclar/i.test(lastErr.message || '') && type !== 'module') {
                    // bagong element (ang cloneNode ay "already started" na, hindi tatakbo)
                    var s2 = document.createElement('script');
                    Array.prototype.forEach.call(old.attributes, function (a) { s2.setAttribute(a.name, a.value); });
                    s2.text = '{\n' + old.text + '\n}';
                    s.parentNode.replaceChild(s2, s);
                }
                next();
            })();
        });
    }

    /*
     * ---------------------------------------------------------------------
     *  go()
     * ---------------------------------------------------------------------
     *  DATA   : url  - buong URL ng page
     *           opt  - { push: true = bagong history entry, scroll: y }
     *  OUTPUT : Promise (tapos kapag napalitan na ang page)
     * ---------------------------------------------------------------------
     */
    var ownHistory = false; // sariling Back / Forward ng page (hal. Purchasing LMR): walang reload
    var pending = null;     // lipat na pinindot habang tumatakbo pa ang script ng page

    function go(url, opt) {
        opt = opt || {};
        if (swapping) { pending = [url, opt]; return Promise.resolve(); }
        var content = contentEl();
        if (!content || !document.getElementById('sidebar')) { hard(url); return Promise.resolve(); }
        // Totoong offline lang (pulang bar na ang nagsasabi); ang "checking" /
        // "reconnecting" ay hindi hinaharangan: ang fetch mismo ang susubok.
        if (window.itsmNet && window.itsmNet.state && window.itsmNet.state() === 'offline') return Promise.resolve();
        initSrcs();
        if (ctrl) ctrl.abort();
        ctrl = window.AbortController ? new AbortController() : null;
        var my = ++navId;
        bar.start();

        var gotResponse = false;    // false = hindi naabot ang server (network error)
        return fetch(url, {
            credentials: 'same-origin',
            headers: { 'X-ITSM-Nav': '1', 'Accept': 'text/html' },
            signal: ctrl ? ctrl.signal : undefined
        }).then(function (res) {
            gotResponse = true;
            var ct = res.headers.get('content-type') || '';
            var finalUrl = res.url || url;
            // Nag-expire ang session / iba ang sagot: normal na pagbukas na lang
            if (!res.ok || ct.indexOf('text/html') < 0 || !navigable(finalUrl)) { hard(url); throw 'hard'; }
            return res.text().then(function (html) { return { html: html, url: finalUrl }; });
        }).then(function (r) {
            if (my !== navId) throw 'stale';
            var doc = new DOMParser().parseFromString(r.html, 'text/html');
            var nuContent = doc.querySelector('.content');
            if (!nuContent || !doc.getElementById('sidebar')) { hard(url); throw 'hard'; }
            bar.set(0.7);

            // History (bago patakbuhin ang script, para tama ang location.search)
            var hash = new URL(url, location.href).hash;
            var shown = r.url.replace(/#.*$/, '') + hash;
            if (opt.push) {
                saveScroll();
                history.pushState({ itsmNav: 1 }, '', shown);
            } else if (shown !== location.href) {
                history.replaceState(Object.assign({}, history.state || {}, { itsmNav: 1 }), '', shown);
            }
            current = pageOf(location.href);
            currentKey = stripHash(location.href);
            if ('scrollRestoration' in history) history.scrollRestoration = 'manual';

            teardown(content);
            document.title = doc.title || document.title;
            syncSidebar(doc);

            content.classList.add('itsm-nav-swap');                 // nakatago habang inaayos
            content.innerHTML = nuContent.innerHTML;
            content.className = (nuContent.className || 'content') + ' itsm-nav-swap';

            // Pop-up na inilipat ng lumang page sa <body> na may kaparehong id
            // sa bagong laman: alisin ang luma (para getElementById = bago)
            Array.prototype.forEach.call(document.body.children, function (n) {
                if (n.id && n !== content && !n.contains(content) && n.id !== 'sidebar' && content.querySelector('[id="' + n.id.replace(/"/g, '\\"') + '"]')) n.remove();
            });

            return waitStyles(content).then(function () {
                swapping = true;
                runErrors = 0; errNotes = [];
                queue = [];
                return runScripts(content);
            }).then(function () {
                // DOMContentLoaded at $(document).ready ng page, sunod-sunod
                // (ulit-ulitin: may ready na nagrerehistro pa ng isa pang ready)
                for (var guard = 0; queue.length && guard < 20; guard++) {
                    var q = queue; queue = [];
                    q.forEach(function (fn) {
                        try { fn(); } catch (e) { runErrors++; console.error(e); noteErr(e && e.message, e && e.stack ? String(e.stack).split('\n')[1] : ''); }
                    });
                }
                swapping = false;

                if (runErrors) {
                    // May sira sa page kapag walang reload: buksan nang normal,
                    // at tandaan para diretso nang normal sa susunod.
                    var p = current || 'dashboard';
                    addHard(p);
                    console.warn('[page_nav] Script error sa "' + p + '" pagkatapos ng swap; normal na reload na lang.');
                    sendErrs(p);
                    location.reload();
                    throw 'hard';
                }

                content.classList.remove('itsm-nav-swap');
                content.classList.remove('itsm-nav-in');
                void content.offsetWidth;                             // ulitin ang fade-in
                content.classList.add('itsm-nav-in');

                if (hash && document.getElementById(hash.slice(1))) document.getElementById(hash.slice(1)).scrollIntoView();
                else window.scrollTo(0, opt.scroll || 0);

                try { document.dispatchEvent(new CustomEvent('itsm:navload', { detail: { url: location.href, page: current } })); } catch (e) {}
                bar.done();
                flushPending();
            });
        }).catch(function (err) {
            swapping = false;
            flushPending();
            if (err === 'hard' || err === 'stale' || (err && err.name === 'AbortError')) return;
            bar.done();
            // Network error (walang sagot ang server): manatili sa page, ipa-check
            // ang koneksyon. Hindi buong reload (magiging error page ng browser).
            if (!gotResponse && err instanceof TypeError) {
                if (window.itsmNet && window.itsmNet.check) window.itsmNet.check();
                if (window.showToast) showToast('Could not open the page. Please try again.', 'warning');
                return;
            }
            console.error('[page_nav]', err);
            hard(url);
        });
    }

    function flushPending() {
        if (!pending) return;
        var p = pending; pending = null;
        go(p[0], p[1]);
    }

    function saveScroll() {
        try { history.replaceState(Object.assign({}, history.state || {}, { itsmNav: 1, scroll: window.scrollY }), ''); } catch (e) {}
    }

    // =====================================================================
    //  6. MGA CLICK, FORM (GET) AT BACK / FORWARD
    // =====================================================================
    // Sa window (bubble): huli sa lahat, kaya nirerespeto ang preventDefault
    // ng page (confirm(), pop-up atbp.)
    _add.call(window, 'click', function (e) {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        var a = e.target.closest && e.target.closest('a[href]');
        if (!a || a.closest('[data-no-nav]') || a.hasAttribute('download') || a.hasAttribute('data-bs-toggle')) return;
        if (!a.closest('#sidebar, .content, .header')) return;
        if (a.target && a.target !== '_self') return;
        if ((a.getAttribute('href') || '').charAt(0) === '#') return;
        var url = navigable(a.href);
        if (!url) return;
        e.preventDefault();
        go(url, { push: true });
    });

    _add.call(window, 'submit', function (e) {
        var f = e.target;
        if (e.defaultPrevented || !(f instanceof HTMLFormElement) || !f.closest('.content') || f.closest('[data-no-nav]')) return;
        if ((f.getAttribute('method') || 'get').toLowerCase() !== 'get') return;
        if (f.target && f.target !== '_self') return;
        var u;
        try {
            u = new URL(f.getAttribute('action') || location.href, location.href);
            var fd = e.submitter ? new FormData(f, e.submitter) : new FormData(f);
            u.search = new URLSearchParams(fd).toString();
        } catch (er) { return; }
        var url = navigable(u.href);
        if (!url) return;
        e.preventDefault();
        go(url, { push: true });
    });

    // Back / Forward: kapag ibang page (iba ang ?page=) -> swap ulit.
    // Ang sariling history ng page (hal. petsa ng SLA) ay hinahayaan.
    var current = pageOf(location.href);
    var stripHash = function (h) { return String(h).replace(/#.*$/, ''); };
    var currentKey = stripHash(location.href);
    _add.call(window, 'popstate', function (e) {
        var st = e.state || {};
        if (stripHash(location.href) === currentKey) return;                  // #hash lang ang nagbago
        if (pageOf(location.href) === current && (ownHistory || !st.itsmNav)) { currentKey = stripHash(location.href); return; }   // page ang bahala
        if (!navigable(location.href)) { location.reload(); return; }
        go(location.href, { push: false, scroll: st.scroll || 0 });
    });

    window.itsmNav = {
        go: function (url) { var u = navigable(url); return u ? go(u, { push: true }) : (hard(url), Promise.resolve()); },
        reload: function () { return go(location.href, { push: false, scroll: window.scrollY }); },
        ownHistory: function () { ownHistory = true; },                       // hanggang umalis sa page
        onLeave: function (fn) { if (typeof fn === 'function') reg.leave.push(fn); }
    };
})();
