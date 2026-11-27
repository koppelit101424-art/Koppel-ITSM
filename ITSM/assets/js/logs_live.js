/*
 * ============================================================================
 *  LOGS LIVE HUB  (realtime na logs; walang polling bawat ilang segundo)
 * ============================================================================
 *  ANO ITO : Isang "long polling" na koneksyon: ang request sa server ay
 *            NAGHIHINTAY hanggang may bagong log (sumasagot agad), o hanggang
 *            ~25s kapag wala (tapos uulit). Kaya:
 *              - agad lumalabas ang bagong log (walang 3-4s na antala)
 *              - kapag tahimik ang system: 1 request lang bawat ~25s
 *            ISANG tab lang bawat browser ang may koneksyon (Web Locks API);
 *            ibinabahagi nito ang bagong log sa ibang tab (BroadcastChannel).
 *            Kapag isinara ang tab na iyon, ibang tab ang kusang papalit.
 *            Lumang browser na walang Web Locks: sariling koneksyon bawat tab.
 *
 *  GAMIT   : const stop = itsmLogsLive.on(function (rows, maxId) { ... });
 *              rows  = bagong log (luma -> bago; WALANG filter)
 *              maxId = pinakamataas na log_id sa database
 *            stop();   // tigil na (kapag wala nang nakikinig, sarado ang koneksyon)
 *            Gamit ng: assets/js/logs.js (Logs page), assets/js/logs_float.js
 *
 *  DATA    : index.php?ajax=fetch_logs&mode=wait&after_id=N
 *            (admin/activity_logs/fetch_logs.php)
 *  OUTPUT  : Tinatawag ang mga listener; walang ibang epekto.
 * ============================================================================
 */
(function () {
    if (window.itsmLogsLive) return;
    const LOCK = 'itsm-logs-live';
    const listeners = new Set();
    const chan = 'BroadcastChannel' in window ? new BroadcastChannel(LOCK) : null;
    let running = false;          // ang tab na ito ang may koneksyon
    let stopLoop = null;          // pang-tapos ng loop (bitaw sa lock)
    let abortWait = null;         // pang-cancel ng naghihintay na lock
    let curCtrl = null;           // kasalukuyang long-poll request (para ma-abort agad sa stop)
    let lastId = 0;
    const seen = new Set();       // iwas doble (sariling loop + broadcast)

    function emit(rows, maxId) {
        const fresh = rows.filter(r => !seen.has(r.log_id));
        fresh.forEach(r => seen.add(r.log_id));
        if (seen.size > 2000) { const keep = [...seen].slice(-1000); seen.clear(); keep.forEach(x => seen.add(x)); }
        lastId = Math.max(lastId, maxId || 0, fresh.length ? fresh[fresh.length - 1].log_id : 0);
        listeners.forEach(fn => { try { fn(fresh, maxId); } catch (e) { console.error(e); } });
    }
    if (chan) chan.onmessage = e => { if (e.data && e.data.type === 'logs') emit(e.data.rows || [], e.data.maxId); };

    /* Ang mismong long polling (tumatakbo lang sa iisang tab) */
    async function loop(isStopped) {
        let fails = 0;
        if (!lastId) {
            try {
                const j = await fetch('index.php?ajax=fetch_logs&mode=poll&after_id=999999999', { credentials: 'same-origin', cache: 'no-store' }).then(r => r.json());
                lastId = j.max_id || 0;
            } catch (e) { /* susubukan sa loob ng loop */ }
        }
        while (!isStopped()) {
            const ctrl = curCtrl = new AbortController();
            const t = setTimeout(() => ctrl.abort(), 40000);          // reserba kung naputol ang koneksyon
            try {
                const r = await fetch('index.php?ajax=fetch_logs&mode=wait&after_id=' + lastId, { credentials: 'same-origin', cache: 'no-store', signal: ctrl.signal });
                if (r.status === 403 || r.status === 401) return;      // wala nang access
                const j = await r.json();
                fails = 0;
                const rows = j.data || [];
                if (rows.length) {
                    emit(rows, j.max_id);
                    if (chan) chan.postMessage({ type: 'logs', rows, maxId: j.max_id });
                } else if (j.max_id) lastId = Math.max(lastId, j.max_id);
            } catch (e) {
                if (isStopped()) break;                                   // sinadyang tinapos (stop)
                fails++;
                await new Promise(res => setTimeout(res, Math.min(30000, 1000 * 2 ** Math.min(fails, 5))));   // offline: dahan-dahang ulit
            } finally { clearTimeout(t); }
        }
    }

    function start() {
        if (running || abortWait) return;
        if (navigator.locks && chan) {
            const ac = new AbortController();
            abortWait = ac;
            navigator.locks.request(LOCK, { signal: ac.signal }, () => new Promise(release => {
                abortWait = null;
                running = true;
                let stopped = false;
                stopLoop = () => { stopped = true; };
                loop(() => stopped || !listeners.size).finally(() => { running = false; stopLoop = null; release(); });
            })).catch(() => { abortWait = null; });                    // na-cancel habang naghihintay
        } else {
            running = true;
            let stopped = false;
            stopLoop = () => { stopped = true; };
            loop(() => stopped || !listeners.size).finally(() => { running = false; stopLoop = null; });
        }
    }
    function stop() {
        if (abortWait) { abortWait.abort(); abortWait = null; }
        if (stopLoop) stopLoop();
        if (curCtrl) { curCtrl.abort(); curCtrl = null; }        // bitaw agad ang koneksyon
    }

    window.itsmLogsLive = {
        on(fn) {
            listeners.add(fn);
            start();
            return () => { listeners.delete(fn); if (!listeners.size) stop(); };
        },
        lastId: () => lastId
    };
})();
