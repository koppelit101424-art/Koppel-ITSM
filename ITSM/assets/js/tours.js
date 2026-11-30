/*
 * ============================================================================
 *  GUIDED TOURS (driver.js)
 * ============================================================================
 *  ANO ITO : "Ituro mo sa akin": dumidilim ang paligid at naka-highlight ang
 *            kailangang pindutin, hakbang-hakbang, kahit lumipat ng page.
 *              - Hakbang na may click: ang USER ang pipindot; kusang lilipat
 *                sa susunod. Walang isinusubmit ang tour.
 *              - Hinihintay ang pop-up / page bago ituloy
 *              - Walang access o wala ang button: sinasabi at tinatapos
 *
 *  GAMIT   : <script src="../assets/js/tours.js" defer></script> (index.php ng portal)
 *            itsmTour.start('user_it_lmr') ; itsmTour.list('user'|'admin')
 *            Magdagdag: isang entry sa TOURS sa ibaba (susi = field na "Guided tour")
 *
 *  DATA    : sessionStorage itsmTour { key, i } (tuloy pagkalipat ng page)
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    'use strict';
    if (window.itsmTour) return;
    const KEY = 'itsmTour';
    const PORTAL = /\/admin\//.test(location.pathname) ? 'admin' : 'user';
    const row = '#requestsTable tbody tr[data-lmr], #requestsTable tbody tr[data-request-id]';

    /* step: { page, el, title, text, click (user ang pipindot), menu (link sa sidebar), opt (laktawan kung wala) } */
    const TOURS = {
        user_ticket: { portal: 'user', name: 'Create a ticket', steps: [
            { menu: 'ticket/all_tickets', title: 'My Tickets', text: 'Click here to open your tickets.' },
            { page: 'ticket/all_tickets', el: '.tk-types', title: 'Choose a type', text: 'Incident: something is broken. Service: a request for help. Change: a change in a system or hardware.' },
            { page: 'ticket/all_tickets', el: '[data-ticket-type="incident"]', click: true, title: 'Report an Incident', text: 'Click it to open the form.' },
            { el: '#tfIssue', title: 'Describe the problem', text: 'Choose the subject above, then say what happened and since when.' },
            { el: '#tfDrop', title: 'Add a screenshot', text: 'Optional, but it helps IT find the cause faster.' },
            { el: '#tfSubmit', title: 'Submit', text: 'Click Submit ticket when you are done. IT is notified right away.' }
        ] },
        user_it_lmr: { portal: 'user', name: 'Create an IT LMR', steps: [
            { menu: 'ticket/requests', title: 'IT LMR', text: 'Click here to open your IT requests.' },
            { page: 'ticket/requests', el: '[data-ulmr="create"]', click: true, title: 'Create LMR', text: 'Click this button.' },
            { el: '#lmrItems .lmr-item.active [data-field="item"]', title: 'Item', text: 'Type the item you need. Suggestions appear while you type.' },
            { el: '#lmrItems .lmr-item.active [data-field="quantity"]', title: 'Quantity', text: 'How many, and the unit beside it.' },
            { el: '#lmrItems .lmr-item.active [data-field="date_needed"]', title: 'Date needed', text: 'When you need it.' },
            { el: '#lmrFormModal .lmr-add-item', title: 'More items', text: 'Add another item to the same LMR.' },
            { el: '#lmrFormModal .lmr-save-btn', title: 'Submit LMR', text: 'Click it when everything is filled in. The status starts as Pending.' }
        ] },
        user_purch_lmr: { portal: 'any', name: 'Create a Purchasing LMR', steps: [
            { menu: 'ticket/purch_lmr', title: 'Purchasing LMR', text: 'Click here to open Purchasing LMR.' },
            { page: 'ticket/purch_lmr', el: '#purchCreateBtn', click: true, title: 'Create LMR', text: 'Click this button.' },
            { el: '#pcrReqEdit', title: 'Requestor', text: 'Your name is used. Click the pencil only if you are filing for someone else.' },
            { el: '#pcrProject', title: 'Project / Customer', text: 'Optional. It is printed on the form.' },
            { el: '#pcrItems .pcr-item', title: 'Item details', text: 'Fill in the item, category, quantity, unit, date needed and description.' },
            { el: '#pcrAdd', title: 'More items', text: 'All items share one LMR number.' },
            { el: '#pcrDrop', title: 'Attachments', text: 'Add quotations, photos or specs.', opt: true },
            { el: '#pcrSubmit', title: 'Submit LMR', text: 'Click it when you are done. Purchasing is notified.' }
        ] },
        purch_cancel: { portal: 'any', name: 'Cancel a Purchasing LMR', steps: [
            { menu: 'ticket/purch_lmr', title: 'Purchasing LMR', text: 'Click here to open Purchasing LMR.' },
            { page: 'ticket/purch_lmr', el: '#requestsTable tbody tr[data-lmr]', title: 'Right-click your LMR', text: 'Right-click the LMR (or use the three dots at the end of the row), then choose Cancel LMR. It works only while it is Pending and only for the requestor.' },
            { page: 'ticket/purch_lmr', el: '[data-pp-status="cancelled"]', title: 'Cancelled LMRs', text: 'Cancelled LMRs stay here. They are not deleted.' }
        ] },
        notifications: { portal: 'any', name: 'Notifications', steps: [
            { el: '#nbBell', title: 'Notification bell', text: 'The red number shows how many you have not read. Click it to see them.' },
            { el: '#sidebar a[data-nb]', title: 'Badges in the menu', text: 'A red number appears here when something new arrives. It goes down when you open the items marked NEW.' }
        ] },
        it_lmr_status: { portal: 'admin', name: 'Process an IT LMR', steps: [
            { menu: 'ticket/requests', title: 'IT LMR', text: 'Click here to open the requests.' },
            { page: 'ticket/requests', el: '.lp-pipe', title: 'Pipeline', text: 'Click a stage to show only those requests.' },
            { page: 'ticket/requests', el: row, title: 'A request', text: 'Click it for details. Right-click it for Edit, Change status, Print and Delete.' },
            { page: 'ticket/requests', el: '#requestsTable tbody .lmr-row-check', title: 'Many at once', text: 'Tick the boxes to change the status of many requests using the bar at the bottom.', opt: true }
        ] },
        it_add_item: { portal: 'admin', name: 'Add items to Assets', steps: [
            { page: 'inventory/all_assets', go: true, el: '#addItemBtn', click: true, title: 'Add Item', text: 'Click this button.' },
            { el: '#addItemType', title: 'Type', text: 'Choose the type first.' },
            { el: '#addItemName', title: 'Name', text: 'Same kind of item? Use the same name so they are grouped.' },
            { el: '#addItemModal .modal-footer [type="submit"]', title: 'Save', text: 'Everyone who has Assets open sees the new item at once.' }
        ] },
        purch_update: { portal: 'admin', name: 'Update a Purchasing LMR', steps: [
            { menu: 'ticket/purch_lmr', title: 'Purchasing LMR', text: 'Click here to open Purchasing LMR.' },
            { page: 'ticket/purch_lmr', el: '#requestsTable tbody tr[data-lmr] td:nth-child(3)', click: true, title: 'Open an LMR', text: 'Click a row to open it.' },
            { el: '#purchApply', title: 'All items or one item', text: 'Choose whether the change is for every item or only this one.', opt: true },
            { el: '#purchStatus', title: 'Status', text: 'Change the status here. Final PO Approved needs a PO Number.' },
            { el: '#purchSave', title: 'Save', text: 'Click Save Changes. The requestor is notified.', opt: true },
            { el: '#purchNextBtn', title: 'Next LMR', text: 'Go to the next row without returning to the list.' }
        ] },
        it_announce: { portal: 'admin', name: 'Post an announcement', steps: [
            { menu: 'announcement/announcements', title: 'Announcements', text: 'Click here to open Announcements.' },
            { page: 'announcement/announcements', el: '[data-an-act="new"]', click: true, title: 'New announcement', text: 'Click this button.' },
            { el: '#anFTitle', title: 'Title', text: 'Short and clear.' },
            { el: '#anFBody', title: 'Message', text: 'Use the toolbar for lists and links. Type @ to mention people.' },
            { el: '#anForm [type="submit"]', title: 'Post', text: 'All active users get a notification.' }
        ] }
    };

    let d = null, cur = null, stopWait = null;
    const page = () => new URLSearchParams(location.search).get('page') || '';
    const load = () => { try { return JSON.parse(sessionStorage.getItem(KEY)); } catch (_) { return null; } };
    const save = s => { try { s ? sessionStorage.setItem(KEY, JSON.stringify(s)) : sessionStorage.removeItem(KEY); } catch (_) {} };
    const visible = e => !!(e && e.getClientRects().length && getComputedStyle(e).visibility !== 'hidden');
    const find = sel => Array.from(document.querySelectorAll(sel)).find(visible) || null;

    function clear() {
        if (stopWait) { stopWait(); stopWait = null; }
        if (d) { try { d.destroy(); } catch (_) {} d = null; }
    }
    function end() { clear(); cur = null; save(null); }
    function goTo(p) { const u = '?page=' + p; if (window.itsmNav) itsmNav.go(u); else location.href = u; }

    /* Hintayin ang elemento (pop-up / page) hanggang 9 segundo */
    function waitFor(sel, cb, fail, max) {
        let n = 0;
        const t = setInterval(() => {
            const e = find(sel);
            if (e && !e.closest('.modal:not(.show)')) { clearInterval(t); stopWait = null; setTimeout(() => cb(e), 350); }
            else if (++n > (max || 45)) { clearInterval(t); stopWait = null; fail(); }
        }, 200);
        stopWait = () => clearInterval(t);
    }

    function show(el, s) {
        if (!cur) return;
        clear();
        const { steps } = TOURS[cur.key], i = cur.i, last = i === steps.length - 1, isClick = !!(s.click || s.menu);
        el.scrollIntoView({ block: 'center', behavior: 'instant' });
        d = window.driver.js.driver({
            animate: !matchMedia('(prefers-reduced-motion: reduce)').matches, overlayOpacity: .62, stagePadding: 6, stageRadius: 8,
            allowClose: true, popoverClass: 'itsm-tour', disableActiveInteraction: false,
            onDestroyStarted: () => end()
        });
        d.highlight({ element: el, popover: {
            title: s.title,
            description: s.text + (isClick ? '<div class="itsm-tour-do">Click the highlighted button</div>' : '') + '<div class="itsm-tour-n">Step ' + (i + 1) + ' of ' + steps.length + '</div>',
            showButtons: isClick ? ['close'] : (i > 0 && !steps[i - 1].click && !steps[i - 1].menu ? ['previous', 'next', 'close'] : ['next', 'close']),
            nextBtnText: last ? 'Done' : 'Next', prevBtnText: 'Back',
            onNextClick: () => step(i + 1), onPrevClick: () => step(i - 1), onCloseClick: () => end()
        } });
        if (isClick) {
            const on = () => { el.removeEventListener('click', on, true); if (!cur) return; cur.i = i + 1; save(cur); clear(); setTimeout(() => { if (cur && cur.i === i + 1) step(i + 1); }, s.menu ? 900 : 450); };
            el.addEventListener('click', on, true);
        }
    }

    function missing(s) {
        const t = TOURS[cur.key];
        if (s.opt && cur.i < t.steps.length - 1) { step(cur.i + 1); return; }
        clear();
        d = window.driver.js.driver({ overlayOpacity: .62, popoverClass: 'itsm-tour', onDestroyStarted: () => end() });
        d.highlight({ popover: { title: 'This step is not available', description: 'The button may be hidden because you have no access, or the list is empty. Ask IT or create a ticket if you need it.', showButtons: ['close'], onCloseClick: () => end() } });
    }

    function step(i) {
        if (!cur) return;
        const t = TOURS[cur.key];
        if (i >= t.steps.length) { end(); return; }
        cur.i = Math.max(0, i);
        save(cur);
        clear();
        const s = t.steps[cur.i];
        if (s.menu) {
            if (page() === s.menu) { step(cur.i + 1); return; }
            const a = find('#sidebar a[href="?page=' + s.menu + '"]');
            if (a && !a.classList.contains('perm-locked')) show(a, s); else { cur.i++; save(cur); goTo(s.menu); }
            return;
        }
        if (s.page && page() !== s.page) { goTo(s.page); return; }       // itutuloy pagkabukas ng page
        waitFor(s.el, el => show(el, s), () => missing(s), s.opt ? 8 : 45);
    }

    function resume() {
        const s = load();
        if (!s || !TOURS[s.key] || !window.driver) return;
        cur = s;
        step(s.i);
    }

    window.itsmTour = {
        start(key) {
            const t = TOURS[key];
            if (!t || !window.driver) return false;
            if (t.portal !== 'any' && t.portal !== PORTAL) return false;
            document.querySelectorAll('.modal.show').forEach(m => { const x = window.bootstrap && bootstrap.Modal.getInstance(m); if (x) x.hide(); });
            cur = { key, i: 0 };
            setTimeout(() => step(0), 350);
            return true;
        },
        can: key => !!TOURS[key] && (TOURS[key].portal === 'any' || TOURS[key].portal === PORTAL),
        list: () => Object.keys(TOURS).map(k => ({ key: k, name: TOURS[k].name, portal: TOURS[k].portal })),
        steps: key => TOURS[key] ? TOURS[key].steps : [],
        stop: end
    };
    document.addEventListener('itsm:navload', () => { clear(); if (load()) setTimeout(resume, 400); });
    if (load()) { if (document.readyState === 'complete') setTimeout(resume, 600); else window.addEventListener('load', () => setTimeout(resume, 600)); }
})();
