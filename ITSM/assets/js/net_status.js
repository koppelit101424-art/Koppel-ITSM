/*
 * ============================================================================
 *  CONNECTION STATUS BAR  (No internet / Reconnecting / Connected)
 * ============================================================================
 *  ANO ITO : Bar sa itaas-gitna ng screen na nagsasabi ng estado ng
 *            koneksyon ng user sa server:
 *              - "Checking connection..."  (dilaw)  - may duda, tinitingnan pa
 *              - "No internet connection"  (pula)   - wala talagang koneksyon
 *              - "Reconnecting..."         (dilaw)  - bumabalik na, tinitiyak pa
 *              - "Connected"               (berde)  - ok na, kusang nawawala
 *              - "Slow connection"         (dilaw)  - mabagal sumagot ang server
 *            Hindi agad-agad: 3 sunod na palyang check bago sabihing wala.
 *            Ang "offline" ng browser ay tinitiyak muna sa server (puwedeng
 *            walang internet pero abot pa ang server, o nag-iba lang ng Wi-Fi).
 *            Sumagot ng 5xx ang server = "server problem", hindi internet.
 *            Habang WALANG koneksyon, natatakpan ang buong website at hindi
 *            ito mapipindot / ma-type-an (para walang data na mawala o
 *            ma-submit nang kalahati). Bumabalik lang kapag 2 sunod na
 *            matagumpay ang check (stable na).
 *
 *  GAMIT   : <link rel="stylesheet" href="../assets/css/net_status.css">
 *            <script src="../assets/js/net_status.js"></script>
 *            (sa <head> ng admin/index.php at user/index.php, BAGO ang
 *            form_guard.js)
 *
 *            itsmNet.isOnline()  -> true / false
 *            itsmNet.check()     -> i-check agad (hal. pagkatapos pumalya
 *                                   ang isang fetch)
 *
 *  DATA    : ../ping.php (walang session; 204 lang), mga event na
 *            online / offline / visibilitychange ng browser.
 *
 *  OUTPUT  : Walang return. Ipinapakita / itinatago ang #itsmNetBar at
 *            #itsmNetBlock; nagpapadala ng event na "itsm:net" sa window
 *            (detail = { state }).
 * ============================================================================
 */
(function () {
    const PING_URL       = '../ping.php';
    const nativeFetch    = window.fetch.bind(window);   // hindi dumadaan sa form_guard.js

    const HEARTBEAT      = 20000;  // check kada 20s habang ok ang koneksyon
    const PROBE_TIMEOUT  = 8000;   // ilang ms bago ituring na palya ang isang check
    const SLOW_MS        = 3000;   // mas mabagal dito = "Slow connection"
    const RETRY_MIN      = 2000;   // unang retry habang offline
    const RETRY_MAX      = 8000;   // pinakamatagal na pagitan ng retry
    const FAIL_NEEDED    = 3;      // ilang sunod na palya bago sabihing walang koneksyon
    const STABLE_NEEDED  = 2;      // ilang sunod na ok bago ituring na stable

    let state     = 'online';      // online | checking | offline | reconnecting
    let okStreak  = 0;
    let failCount = 0;
    let lastStatus = 0;            // HTTP status ng huling palya (0 = walang sagot)
    let timer     = null;
    let probing   = false;
    let retryIn   = RETRY_MIN;
    let countdown = null;
    let hideTimer = null;
    let slowShown = false;

    let bar, block, textEl, iconEl, retryBtn;

    // ---------------------------------------------------------------------
    //  UI (ginagawa isang beses lang)
    // ---------------------------------------------------------------------
    function build() {
        if (bar) return;

        block = document.createElement('div');
        block.id = 'itsmNetBlock';
        block.setAttribute('aria-hidden', 'true');

        bar = document.createElement('div');
        bar.id = 'itsmNetBar';
        bar.setAttribute('role', 'status');
        bar.setAttribute('aria-live', 'assertive');
        bar.innerHTML =
            '<span class="itsm-net-icon"><i class="fas fa-wifi"></i></span>' +
            '<span class="itsm-net-text"></span>' +
            '<button type="button" class="itsm-net-retry">Retry now</button>';

        textEl   = bar.querySelector('.itsm-net-text');
        iconEl   = bar.querySelector('.itsm-net-icon');
        retryBtn = bar.querySelector('.itsm-net-retry');
        retryBtn.addEventListener('click', () => { retryIn = RETRY_MIN; schedule(0); });

        document.body.append(block, bar);
    }

    /*
     * ---------------------------------------------------------------------
     *  render()
     * ---------------------------------------------------------------------
     *  DATA   : kind - offline | checking | reconnecting | online | slow | hide
     *           text - mensahe
     *  OUTPUT : Itsura ng bar at kung natatakpan ang page.
     * ---------------------------------------------------------------------
     */
    const ICONS = {
        offline:      '<i class="fas fa-plug-circle-xmark"></i>',
        checking:     '<span class="spinner-border spinner-border-sm"></span>',
        reconnecting: '<span class="spinner-border spinner-border-sm"></span>',
        online:       '<i class="fas fa-circle-check"></i>',
        slow:         '<i class="fas fa-gauge-simple-high"></i>'
    };

    function render(kind, text) {
        if (!document.body) return;
        build();
        clearTimeout(hideTimer);

        if (kind === 'hide') {
            bar.classList.remove('show');
            setBlocked(false);
            return;
        }

        bar.dataset.kind = kind;
        iconEl.innerHTML = ICONS[kind] || '';
        textEl.textContent = text;
        retryBtn.hidden = kind !== 'offline';
        bar.classList.add('show');

        // Natatakpan ang page kapag walang (stable na) koneksyon
        setBlocked(kind === 'offline' || kind === 'checking' || kind === 'reconnecting');

        if (kind === 'online') hideTimer = setTimeout(() => render('hide'), 2500);
        if (kind === 'slow')   hideTimer = setTimeout(() => render('hide'), 6000);
    }

    /*
     * Takpan / buksan ang page. "inert" = hindi mapipindot, ma-fo-focus o
     * ma-type-an ang lahat ng nasa loob (kasama ang Enter sa form).
     */
    function setBlocked(on) {
        build();
        block.classList.toggle('show', on);
        document.documentElement.classList.toggle('itsm-net-blocked', on);

        Array.from(document.body.children).forEach(el => {
            if (el === bar || el === block || el.id === 'itsmToastStack' || el.tagName === 'SCRIPT') return;
            if (on) {
                if (!el.inert) { el.inert = true; el.dataset.itsmNetInert = '1'; }
            } else if (el.dataset.itsmNetInert) {
                el.inert = false;
                delete el.dataset.itsmNetInert;
            }
        });
        if (on && document.activeElement && document.activeElement !== document.body) {
            document.activeElement.blur();
        }
    }

    function setState(next) {
        if (state === next) return;
        state = next;
        window.dispatchEvent(new CustomEvent('itsm:net', { detail: { state } }));
    }

    // ---------------------------------------------------------------------
    //  PROBE: isang check sa ../ping.php
    //  May cookie (ITSM_SLOT / ITSM_PREVIEW) para sa TAMANG production mapunta;
    //  kung wala, sa live napupunta at baka wala roon ang ping.php (404).
    //  Sumagot ang server (kahit 404) = may koneksyon; 5xx o walang sagot = palya.
    // ---------------------------------------------------------------------
    function probe() {
        const ctrl = new AbortController();
        const kill = setTimeout(() => ctrl.abort(), PROBE_TIMEOUT);
        const started = performance.now(), t0 = Date.now(), wasHidden = document.hidden;
        // Natulog ang computer / tab habang naghihintay: hindi ito tunay na palya
        const stale = () => wasHidden || document.hidden || Date.now() - t0 > PROBE_TIMEOUT + 2000;

        return nativeFetch(PING_URL + '?t=' + Date.now(), {
            cache: 'no-store', credentials: 'same-origin', signal: ctrl.signal
        })
            .then(res => ({ ok: res.status < 500, status: res.status, ms: performance.now() - started }))
            .catch(() => ({ ok: false, status: 0, stale: stale(), ms: performance.now() - started }))
            .finally(() => clearTimeout(kill));
    }

    function schedule(ms) {
        clearTimeout(timer);
        clearInterval(countdown);
        timer = setTimeout(run, ms);

        // Offline: ipakita ang bilang ng segundo bago ang susunod na try
        if (state === 'offline' && ms > 0) {
            let left = Math.ceil(ms / 1000);
            const tick = () => render('offline', (lastStatus ? 'The server has a problem (' + lastStatus + ').' : 'No internet connection.') + ' Retrying in ' + left + 's…');
            tick();
            countdown = setInterval(() => { left--; if (left > 0) tick(); else clearInterval(countdown); }, 1000);
        }
    }

    /*
     * ---------------------------------------------------------------------
     *  run()  -> isang ikot ng pag-check, tapos i-schedule ang susunod
     * ---------------------------------------------------------------------
     */
    async function run() {
        if (probing) return;
        if (document.hidden && state === 'online') { schedule(HEARTBEAT); return; }

        if (state === 'offline') { clearInterval(countdown); render('reconnecting', 'Reconnecting…'); }

        probing = true;
        const r = await probe();
        probing = false;

        if (r.ok) {
            failCount = 0;
            okStreak++;

            if (state === 'online') {
                // Ok pero mabagal: babala lang, hindi tinatakpan ang page
                if (r.ms > SLOW_MS && !slowShown) {
                    slowShown = true;
                    render('slow', 'Slow connection. Actions may take longer than usual.');
                } else if (r.ms <= SLOW_MS) {
                    slowShown = false;
                }
                schedule(HEARTBEAT);
                return;
            }

            // Isang palya lang pala kanina (hindi naging offline): balik agad, tahimik
            if (state === 'checking') {
                setState('online');
                render('hide');
                schedule(HEARTBEAT);
                return;
            }

            if (okStreak >= STABLE_NEEDED) {
                setState('online');
                retryIn = RETRY_MIN;
                render('online', 'Connected. You can continue working.');
                schedule(HEARTBEAT);
            } else {
                setState('reconnecting');
                render('reconnecting', 'Reconnecting… making sure the connection is stable');
                schedule(1500);
            }
            return;
        }

        if (r.stale) { schedule(document.hidden ? HEARTBEAT : 500); return; }

        // Palya: 1 = tahimik na ulitin ; 2 = "Connecting…" ; 3 = wala nga
        okStreak = 0;
        failCount++;
        lastStatus = r.status;
        if ((state === 'online' || state === 'checking') && failCount < FAIL_NEEDED) {
            if (failCount === FAIL_NEEDED - 1) {
                setState('checking');
                render('checking', 'Connecting… checking your connection');
            }
            schedule(failCount * 1000);
            return;
        }
        goOffline();
    }

    function goOffline() {
        okStreak = 0;
        setState('offline');
        const wait = retryIn;
        retryIn = Math.min(RETRY_MAX, Math.round(retryIn * 1.6));
        schedule(wait);
    }

    // ---------------------------------------------------------------------
    //  EVENTS NG BROWSER
    // ---------------------------------------------------------------------
    window.addEventListener('offline', () => schedule(0));       // tiyakin muna sa server
    window.addEventListener('online',  () => {
        retryIn = RETRY_MIN;
        if (state !== 'online') { render('reconnecting', 'Reconnecting…'); setState('reconnecting'); }
        schedule(300);
    });
    document.addEventListener('visibilitychange', () => { if (!document.hidden) schedule(200); });

    // Kapag binuksan ang page habang offline na
    document.addEventListener('DOMContentLoaded', () => {
        build();
        schedule(navigator.onLine === false ? 0 : HEARTBEAT);
    });

    window.itsmNet = {
        isOnline: () => state === 'online',
        state:    () => state,
        check:    () => { if (!probing) schedule(0); }
    };
})();
