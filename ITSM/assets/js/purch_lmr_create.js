/*
 * ============================================================================
 *  PURCHASING LMR - CREATE LMR POP-UP
 * ============================================================================
 *  ANO ITO : Galaw ng "Create Purchasing LMR" pop-up
 *            (shared/purchasing/lmr_list.php #purchCreateModal):
 *              1. Pagbukas -> datos ng form (GET): sino, categories, preview
 *                 ng LMR No., mga limit
 *                 ✎ sa LMR No. -> babala (itsmConfirm) -> manual na pag-edit
 *                 (✔ gamitin / ✕ cancel; sinusuri ng server habang nagta-type)
 *                 ✎ sa Requestor -> text input na may suggestions ng pangalan at
 *                 department (✔ / ✕), para sa LMR na ginawa para sa iba;
 *                 Prepared by = ang naka-login pa rin
 *              2. Items (gaya ng IT LMR): listahan sa kaliwa (numero,
 *                 pangalan, qty · petsa, ✔ / ⚠), form ng napiling item sa
 *                 kanan; Add / Duplicate / Remove; ↑ ↓ sa listahan; tulong
 *                 sa ilalim ng Category (sino ang default purchaser)
 *              3. Attachments: drag & drop o browse; pahalang na listahan
 *                 ng card na may mini preview (larawan, unang pahina ng PDF,
 *                 unang linya ng CSV, icon ng uri) at info sa ilalim
 *                 (pangalan, uri, laki, sukat); tinatanggihan agad ang
 *                 maling uri / lampas na laki
 *              4. Submit (AJAX, multipart) -> error sa mismong field; kapag
 *                 OK: toast + idinadagdag agad sa table ang mga bagong row
 *              5. Isinara nang may laman -> confirmation (itsmConfirm)
 *
 *  GAMIT   : <script src="../assets/js/purch_lmr_create.js"></script>
 *            pagkatapos ng purch_lmr.js. Kailangan: Bootstrap, toast.js
 *            (showToast), confirm_modal.js (itsmConfirm), window.PURCH_TABLE
 *            ?create=1 sa URL -> kusang bubukas (galing sa lumang page)
 *            &from_it_lmr=IT-101143 -> naka-fill na mula sa IT LMR (Purchase sa Active)
 *              + LIVE na IT LMR form (mini preview + viewer: Download PDF, Print)
 *
 *  DATA    : ticket/includes/create_purch_request.php
 *
 *  OUTPUT  : Walang return. Nagse-save sa server at binabago ang table.
 * ============================================================================
 */
(function () {
    const modalEl = document.getElementById('purchCreateModal');
    if (!modalEl) return;

    const URL_  = 'ticket/includes/create_purch_request.php';
    const el    = id => document.getElementById(id);
    const toast = (msg, type) => window.showToast ? showToast(msg, type) : alert(msg);
    const esc   = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    const UOMS  = ['pc', 'pcs', 'unit', 'set', 'lot', 'box', 'pack', 'roll', 'pair', 'm', 'ft', 'kg', 'L', 'gal', 'ream', 'service'];

    let data   = null;          // galing sa GET
    let fromIt = '';            // IT LMR No. na pagkukunan (Purchase button ng IT LMR)
    let itSource = '';          // naka-fill na mula rito -> from_it_lmr (iisang form ang pipirmahan ng Purchasing)
    let files  = [];            // File[]
    let seq    = 0;             // pang-id ng item card
    let busy   = false;
    let allowClose = false;
    // EDIT MODE (shared/purchasing/edit_lmr.php): parehong pop-up, laman ng Pending na LMR
    const EDIT_URL = 'ticket/includes/edit_purch_lmr.php';
    let editId   = 0;           // request_id ng kahit anong item ng LMR (0 = Create)
    let editSigs = [];          // mga pirmang mabubura kapag may binago
    let editSnap = '';          // laman pagkabukas (para malaman kung may binago)

    const fmtSize = b => b < 1024 ? b + ' B' : b < 1048576 ? (b / 1024).toFixed(0) + ' KB' : (b / 1048576).toFixed(1) + ' MB';
    const initials = n => { const p = String(n || '').replace(/,/g, ' ').trim().split(/\s+/).filter(Boolean);
                            return p.length ? (p[0][0] + (p.length > 1 ? p[p.length - 1][0] : '')).toUpperCase() : '?'; };
    const fmtDate = v => { if (!v) return ''; const d = new Date(v + 'T00:00:00'); return isNaN(d) ? v : d.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' }); };

    // =====================================================================
    //  0. REQUESTOR (✎ -> suggestions -> ✔ / ✕)
    // =====================================================================
    //  req.own = ang naka-login; req.now = gagamitin sa LMR.
    //  id = 0 kapag tinype lang ang pangalan (walang account).
    // ---------------------------------------------------------------------
    const req = { own: null, now: null, editing: false, pick: null };

    function renderReq() {
        const n = req.now, other = n !== req.own;
        el('pcrAvatar').textContent = initials(n.name);
        el('pcrName').textContent = n.name || '—';
        el('pcrDept').textContent = n.department || '—';
        el('pcrCompany').textContent = n.company || '—';      // company ng requestor
        el('pcrReqBadge').classList.toggle('d-none', !other || n.name === req.own.name);
        el('pcrReqReset').classList.toggle('d-none', !other);
    }
    function openReq() {
        if (!req.now) return;
        req.editing = true;
        req.pick = req.now.id ? req.now : null;
        el('pcrReqName').value = req.now.name;
        el('pcrReqDept').value = req.now.department;
        el('pcrReqErr').textContent = '';
        el('pcrReqView').classList.add('d-none');
        el('pcrReqEditor').classList.remove('d-none');
        el('pcrReqName').focus();
        el('pcrReqName').select();
    }
    function closeReq() {
        req.editing = false;
        nameBox.close(); deptBox.close();
        el('pcrReqEditor').classList.add('d-none');
        el('pcrReqView').classList.remove('d-none');
    }
    function saveReq() {
        const name = el('pcrReqName').value.replace(/\s+/g, ' ').trim(), dept = el('pcrReqDept').value.trim();
        const err = msg => { el('pcrReqErr').textContent = msg; };
        if (!name) { err('Enter the requestor name.'); el('pcrReqName').focus(); return; }
        const okDept = (data.departments || []).find(d => d.toLowerCase() === dept.toLowerCase());
        if (!okDept) { err('Choose a department from the list.'); el('pcrReqDept').focus(); return; }
        // Eksaktong pangalan sa suggestions: gamitin ang account niya
        const same = u => u && u.name.toLowerCase() === name.toLowerCase();
        const exact = nameBox.items().filter(same);
        const who = same(req.pick) ? req.pick : same(req.own) ? req.own : exact.length === 1 ? exact[0] : null;
        const next = { id: who ? who.id : 0, name: who ? who.name : name, department: okDept,
                       company: who ? who.company : req.own.company };   // walang account: company ng gumawa
        req.now = next.id === req.own.id && okDept === req.own.department ? req.own : next;
        closeReq();
        renderReq();
        el('pcrReqEdit').focus();
    }

    /*
     * combo() -> text input na may listahan ng suggestions (↑ ↓ Enter Esc, click)
     * DATA   : input, list, find(text) -> Promise<items>, label(item) -> HTML,
     *          pick(item), note(text) -> mensahe kapag walang tugma
     */
    function combo(input, list, find, label, pick, note) {
        let items = [], at = -1, seqNo = 0, timer = 0;
        const show = on => { list.classList.toggle('d-none', !on); input.setAttribute('aria-expanded', on ? 'true' : 'false'); if (!on) { at = -1; input.removeAttribute('aria-activedescendant'); } };
        const close = () => { seqNo++; clearTimeout(timer); show(false); };
        const mark = () => list.querySelectorAll('.pcr-combo-opt').forEach((o, i) => {
            const on = i === at;
            o.classList.toggle('active', on);
            o.setAttribute('aria-selected', on ? 'true' : 'false');
            if (on) { o.scrollIntoView({ block: 'nearest' }); input.setAttribute('aria-activedescendant', o.id); }
        });
        function run() {
            const my = ++seqNo, text = input.value.trim();
            Promise.resolve(find(text)).then(res => {
                if (my !== seqNo || !res) { if (my === seqNo) show(false); return; }
                items = res; at = -1;
                list.innerHTML = items.map((x, i) => `<button type="button" class="pcr-combo-opt" role="option" tabindex="-1" id="${list.id}_${i}" data-i="${i}">${label(x)}</button>`).join('')
                    || `<div class="pcr-combo-note">${esc(note)}</div>`;
                show(true);
            }).catch(() => { if (my === seqNo) show(false); });      // walang suggestions: puwede pa ring i-type
        }
        const choose = i => { const x = items[i]; if (!x) return; pick(x); close(); };
        input.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(run, 200); });
        input.addEventListener('blur', () => setTimeout(close, 150));
        input.addEventListener('keydown', e => {
            const open = !list.classList.contains('d-none');
            if ((e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
                e.preventDefault();
                if (!open) { run(); return; }
                if (items.length) { at = (at + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length; mark(); }
            } else if (e.key === 'Enter') {
                e.preventDefault();                                  // huwag i-submit ang form
                if (open && at >= 0) choose(at); else saveReq();
            } else if (e.key === 'Escape') {
                e.preventDefault(); e.stopPropagation();             // huwag isara ang pop-up
                if (open) close(); else { closeReq(); el('pcrReqEdit').focus(); }
            }
        });
        list.addEventListener('mousedown', e => {                    // bago ang blur
            const o = e.target.closest('[data-i]');
            e.preventDefault();
            if (o) choose(+o.dataset.i);
        });
        return { close, run, items: () => items };
    }
    const nameBox = combo(el('pcrReqName'), el('pcrReqNameList'),
        text => text.length < 2 ? null : fetch(URL_ + '?find_user=' + encodeURIComponent(text), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(r => r.json()).then(r => r.success ? r.users : null),
        u => esc(u.name) + '<small>' + esc([u.department, u.company].filter(Boolean).join(' · ')) + '</small>',
        u => { req.pick = u; el('pcrReqName').value = u.name; if (u.department) el('pcrReqDept').value = u.department; el('pcrReqErr').textContent = ''; },
        'No matching account. You can still use this name.');
    const deptBox = combo(el('pcrReqDept'), el('pcrReqDeptList'),
        text => (data && data.departments || []).filter(d => d.toLowerCase().includes(text.toLowerCase())).slice(0, 50),
        d => esc(d),
        d => { el('pcrReqDept').value = d; el('pcrReqErr').textContent = ''; },
        'No matching department.');
    el('pcrReqDept').addEventListener('focus', () => { el('pcrReqDept').select(); });
    el('pcrReqEdit').addEventListener('click', openReq);
    el('pcrReqSave').addEventListener('click', saveReq);
    el('pcrReqCancel').addEventListener('click', () => { closeReq(); el('pcrReqEdit').focus(); });
    el('pcrReqReset').addEventListener('click', () => { req.now = req.own; renderReq(); el('pcrReqEdit').focus(); });

    // =====================================================================
    //  1. BUKAS: kunin ang datos
    // =====================================================================
    function load() {
        clearFileCards();
        Object.assign(lmr, { auto: '', manual: '', editing: false, check: null });
        closeLmrEditor();
        req.own = req.now = null;
        closeReq();
        data = null; files = []; seq = 0; busy = false; allowClose = false; activeId = null;
        el('pcrItems').innerHTML = '';
        el('pcrLoading').innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Loading…';
        el('pcrLoading').classList.remove('d-none');
        el('pcrBody').classList.add('d-none');
        el('pcrSubmit').disabled = true;
        el('pcrFootInfo').textContent = '';
        el('pcrProject').value = ''; el('pcrProject').classList.remove('is-invalid'); el('pcrProjectErr').textContent = '';
        setModeUi();
        if (editId) { loadEdit(); return; }
        fetch(URL_, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(r => r.json().catch(() => ({ success: false, message: 'Your session may have expired. Please reload the page.' })))
            .then(res => {
                if (!res.success) throw new Error(res.message || 'Could not open the form.');
                data = res;
                const r = res.requester || {};
                req.own = { id: r.id, name: r.name || '', department: r.department || '', company: r.company || '' };
                req.now = req.own;
                renderReq();
                el('pcrPrepared').textContent = r.name || '—';
                lmr.auto = res.lmr_preview || '';
                lmr.series = res.lmr_series || '';
                renderLmr();
                el('pcrFileRules').textContent = 'Up to ' + res.limits.files + ' files · ' + fmtSize(res.limits.total_bytes) + ' total · '
                    + res.limits.types.map(t => t.toUpperCase()).slice(0, 6).join(', ') + '…';
                el('pcrFileRules').title = 'Allowed: ' + res.limits.types.map(t => t.toUpperCase()).join(', ');
                el('pcrFiles').accept = res.limits.types.map(t => '.' + t).join(',');
                renderFiles();
                addItem();
                if (fromIt) prefillFromIt(fromIt);                    // Purchase (IT LMR > Active)
                else setItForm({ auto: true, title: 'LMR form' });    // laging may live na LMR form (Attachments pagkagawa)
                el('pcrLoading').classList.add('d-none');
                el('pcrBody').classList.remove('d-none');
                setTimeout(() => { const f = el('pcrItems').querySelector('[data-f="item"]'); if (f) f.focus(); }, 80);
            })
            .catch(err => { el('pcrLoading').innerHTML = '<i class="bi bi-exclamation-triangle me-2 text-danger"></i>' + esc(err.message); });
    }

    /*
     * ------------------------------------------------------------------------
     *  EDIT MODE
     * ------------------------------------------------------------------------
     *  setModeUi() : pamagat, button, LMR No. (hindi mababago), Attachments
     *                (nakatago: nasa Attachments tab ng Details), babala ng pirma
     *  loadEdit()  : GET edit_purch_lmr.php?id= -> punuin ang form
     *  snapshot()  : laman ng form bilang text (may binago ba)
     * ------------------------------------------------------------------------
     */
    function setModeUi() {
        const ed = !!editId;
        el('pcrTitle').innerHTML = ed ? '<i class="bi bi-pencil-square me-2"></i>Edit Purchasing LMR'
                                      : '<i class="bi bi-cart-plus me-2"></i>Create Purchasing LMR';
        el('pcrSubmit').innerHTML = ed ? '<i class="bi bi-check2 me-1"></i>Save changes' : '<i class="bi bi-send me-1"></i>Submit LMR';
        if (el('pcrSub')) el('pcrSub').textContent = ed ? 'Change the details while the LMR is still Pending. Signatures are removed when you change something.'
                                                       : 'Add one or more items. They share one LMR number.';
        el('pcrLmrEdit').classList.toggle('d-none', ed);
        const att = modalEl.querySelector('.pcr-attach');
        if (att) att.classList.toggle('d-none', ed);
        let warn = el('pcrEditWarn');
        if (!warn) {
            warn = document.createElement('div');
            warn.id = 'pcrEditWarn';
            warn.className = 'alert alert-warning py-2 px-3 small mb-3 d-none';
            warn.setAttribute('role', 'note');
            el('pcrBody').prepend(warn);
        }
        warn.classList.add('d-none');
    }
    function snapshot() {
        const n = req.now || {};
        return JSON.stringify([n.id, n.name, n.department, el('pcrProject').value.trim(),
            cardsAll().map(c => [c.dataset.rid || '', readItem(c)])]);
    }
    function loadEdit() {
        fetch(EDIT_URL + '?id=' + encodeURIComponent(editId), { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } })
            .then(r => r.json().catch(() => ({ success: false, message: 'Your session may have expired. Please reload the page.' })))
            .then(res => {
                if (!res.success) throw new Error(res.message || 'This LMR cannot be edited.');
                data = res;
                const e = res.edit, c = e.creator || {}, r = e.requestor || {};
                req.own = { id: c.id, name: c.name || '', department: c.department || '', company: c.company || '' };
                const same = (r.id ? r.id === c.id : true) && r.name === c.name && r.department === c.department;
                req.now = same ? req.own : { id: r.id || 0, name: r.name || '', department: r.department || '', company: r.company || '' };
                renderReq();
                el('pcrPrepared').textContent = c.name || '—';
                lmr.auto = e.lmr_label || '';
                renderLmr();
                el('pcrLmrHelp').className = 'pcr-lmr-help';
                el('pcrLmrHelp').innerHTML = '<i class="bi bi-lock me-1"></i>The LMR number does not change when you edit.';
                el('pcrProject').value = e.project || '';
                el('pcrItems').innerHTML = '';
                (e.items || []).forEach(it => {
                    const card = addItem({ item: it.item, category_id: it.category_id, quantity: it.quantity, uom: it.uom,
                                           date_needed: it.date_needed, description: it.description, remarks: it.remarks });
                    if (card) card.dataset.rid = it.request_id;
                });
                if (!el('pcrItems').children.length) addItem();
                select(+el('pcrItems').firstElementChild.dataset.id);
                editSigs = e.signatures || [];
                const warn = el('pcrEditWarn');
                if (editSigs.length) {
                    warn.innerHTML = '<i class="bi bi-exclamation-triangle me-1"></i><b>Already signed:</b> '
                        + editSigs.map(s => esc(s.label) + ' – ' + esc(s.name)).join(', ')
                        + '. If you save changes, these signatures are removed and they must sign again.';
                    warn.classList.remove('d-none');
                }
                editSnap = snapshot();
                update();
                el('pcrLoading').classList.add('d-none');
                el('pcrBody').classList.remove('d-none');
            })
            .catch(err => { el('pcrLoading').innerHTML = '<i class="bi bi-exclamation-triangle me-2 text-danger"></i>' + esc(err.message); });
    }
    /* Buksan ang Edit (purch_lmr.js: Edit LMR sa menu at sa Details) */
    window.purchEditLmr = function (id) {
        if (!id) return;
        editId = +id;
        modal.show();
    };

    // =====================================================================
    //  1b. LMR NO.: automatic; ✎ -> babala -> manual (✔ / ✕)
    // =====================================================================
    //  Ang manual na numero ay sinusuri ng server habang nagta-type
    //  (?check_lmr=): bawal kapag ginagamit na; ipinapakita ang series at
    //  ang susunod na automatic na numero. Sinusuri ulit pag-submit.
    // ---------------------------------------------------------------------
    const lmr = { auto: '', manual: '', editing: false, check: null, timer: null, req: 0 };
    const pad5 = n => String(n).padStart(5, '0');

    function renderLmr() {
        const manual = lmr.manual !== '';
        el('pcrLmrNo').textContent = (manual ? lmr.manual : lmr.auto) || 'Given when approved';
        el('pcrLmrBadge').classList.toggle('d-none', !manual);
        el('pcrLmrReset').classList.toggle('d-none', !manual);
        if (!lmr.editing) {
            el('pcrLmrHelp').className = 'pcr-lmr-help';
            el('pcrLmrHelp').innerHTML = manual
                ? '<i class="bi bi-pencil me-1"></i>Manual number. It will be used as typed.'
                : '<i class="bi bi-info-circle me-1"></i>You get a request number (REQ) first. The LMR series number is given when the request becomes LMR Approved.';
        }
    }

    function openLmrEditor() {
        lmr.editing = true;
        el('pcrLmrView').classList.add('d-none');
        el('pcrLmrEditor').classList.remove('d-none');
        el('pcrLmrInput').value = lmr.manual || lmr.auto || (lmr.series ? lmr.series + '-' : '');
        el('pcrLmrInput').classList.remove('is-invalid');
        el('pcrLmrInput').focus();
        el('pcrLmrInput').select();
        checkLmrNow();
    }
    function closeLmrEditor() {
        lmr.editing = false;
        clearTimeout(lmr.timer);
        el('pcrLmrEditor').classList.add('d-none');
        el('pcrLmrView').classList.remove('d-none');
        renderLmr();
    }

    // ✎ -> babala muna (Bootstrap)
    el('pcrLmrEdit').addEventListener('click', () => {
        const opts = {
            title:   'Edit the LMR number?',
            message: 'Typing your own number may put this LMR in a different series, or jump ahead in the current one. '
                   + 'The next automatic number of that series may change for everyone.',
            items:   lmr.auto ? ['Automatic number right now:  ' + lmr.auto] : [],
            note:    'Numbers already used by another LMR are not accepted. You can go back to the automatic number anytime.',
            confirmText: 'Edit LMR No.',
            variant: 'warning'
        };
        (window.itsmConfirm ? itsmConfirm(opts) : Promise.resolve(confirm(opts.title + '\n\n' + opts.message)))
            .then(ok => { if (ok) openLmrEditor(); });
    });
    el('pcrLmrReset').addEventListener('click', () => { lmr.manual = ''; renderLmr(); toast('Back to the automatic LMR number.', 'info'); });

    function setLmrHelp(html, tone) {
        el('pcrLmrHelp').className = 'pcr-lmr-help' + (tone ? ' is-' + tone : '');
        el('pcrLmrHelp').innerHTML = html;
    }

    // Suriin sa server (may maikling hintay habang nagta-type)
    function checkLmrNow() {
        clearTimeout(lmr.timer);
        const v = el('pcrLmrInput').value.trim().toUpperCase();
        lmr.check = null;
        el('pcrLmrSave').disabled = true;
        if (!v) { setLmrHelp('<i class="bi bi-exclamation-circle me-1"></i>Enter an LMR number.', 'err'); return; }
        setLmrHelp('<span class="spinner-border spinner-border-sm me-1"></span>Checking…');
        const id = ++lmr.req;
        lmr.timer = setTimeout(() => {
            fetch(URL_ + '?check_lmr=' + encodeURIComponent(v), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(r => r.json())
                .then(res => {
                    if (id !== lmr.req || !lmr.editing) return;          // may mas bagong tinype
                    const c = res.check || {};
                    lmr.check = c;
                    el('pcrLmrInput').classList.toggle('is-invalid', !!c.error);
                    if (c.error) { setLmrHelp('<i class="bi bi-x-circle me-1"></i>' + esc(c.error), 'err'); return; }
                    el('pcrLmrSave').disabled = false;
                    if (c.is_auto) { setLmrHelp('<i class="bi bi-check-circle me-1"></i>Same as the automatic number.', 'ok'); return; }
                    const autoSeries = lmr.series || lmr.auto.slice(0, lmr.auto.lastIndexOf('-'));
                    const lines = [];
                    lines.push('Series <b>' + esc(c.series) + '</b>' + (c.next ? ' · next automatic: <b>' + esc(c.series + '-' + pad5(c.next)) + '</b>' : ''));
                    if (c.series !== autoSeries) lines.push('Different series from your automatic number (' + esc(autoSeries) + ').');
                    if (c.seq !== null && c.next) {
                        if (c.seq > c.next) lines.push('Jumps ahead: after this, automatic numbers continue from ' + esc(pad5(c.seq + 1)) + '.');
                        else if (c.seq < c.next) lines.push('Uses an unused number below the current one.');
                    }
                    setLmrHelp('<i class="bi bi-exclamation-triangle me-1"></i>' + lines.join('<br>'), 'warn');
                })
                .catch(() => { if (id === lmr.req) setLmrHelp('Could not check the number. Please try again.', 'err'); });
        }, 300);
    }
    el('pcrLmrInput').addEventListener('input', e => {
        const pos = e.target.selectionStart;
        e.target.value = e.target.value.toUpperCase().replace(/\s+/g, '');
        e.target.setSelectionRange(pos, pos);
        checkLmrNow();
    });
    el('pcrLmrInput').addEventListener('keydown', e => {
        if (e.key === 'Enter')  { e.preventDefault(); if (!el('pcrLmrSave').disabled) el('pcrLmrSave').click(); }
        if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); el('pcrLmrCancel').click(); }   // huwag isara ang pop-up
    });
    el('pcrLmrSave').addEventListener('click', () => {
        const c = lmr.check;
        if (!c || c.error) return;
        lmr.manual = c.is_auto ? '' : c.lmr_no;           // kapareho ng automatic = automatic pa rin
        closeLmrEditor();
        el('pcrLmrEdit').focus();
    });
    el('pcrLmrCancel').addEventListener('click', () => { closeLmrEditor(); el('pcrLmrEdit').focus(); });

    // =====================================================================
    //  2. ITEMS (gaya ng IT LMR): listahan sa kaliwa (#pcrItemNav), form
    //     ng NAPILING item lang sa kanan (#pcrItems > .pcr-item.active)
    // =====================================================================
    let activeId = null;

    function categoryOptions() {
        return '<option value="">Choose a category…</option>'
            + (data.categories || []).map(c => `<option value="${c.id}">${esc(c.name)}</option>`).join('');
    }

    function addItem(copy, after) {
        const max = data.limits.items;
        if (el('pcrItems').children.length >= max) { toast('A maximum of ' + max + ' items is allowed per LMR.', 'warning'); return null; }
        const id = ++seq;
        const card = document.createElement('section');
        card.className = 'pcr-item';
        card.dataset.id = id;
        card.id = 'pcrItem' + id;
        card.setAttribute('role', 'tabpanel');
        card.innerHTML = `
            <header class="pcr-item-head">
                <span class="pcr-item-no">Item #<span data-no></span></span>
                <div class="pcr-item-acts">
                    <button type="button" class="pcr-link-btn" data-act="dup" title="Make a copy of this item"><i class="bi bi-copy me-1"></i>Duplicate</button>
                    <button type="button" class="pcr-link-btn is-danger" data-act="remove" title="Remove this item"><i class="bi bi-trash3 me-1"></i>Remove</button>
                </div>
            </header>
            <div class="row g-3">
                <div class="col-md-7">
                    <label class="form-label" for="pcr${id}item">Item <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="pcr${id}item" data-f="item" maxlength="70" placeholder="e.g. Laptop, Printer ink, Safety gloves" autocomplete="off">
                    <div class="invalid-feedback"></div>
                </div>
                <div class="col-md-5">
                    <label class="form-label" for="pcr${id}cat">Category <span class="text-danger">*</span></label>
                    <select class="form-select" id="pcr${id}cat" data-f="category_id">${categoryOptions()}</select>
                    <div class="invalid-feedback"></div>
                    <div class="pcr-help" data-cat-help></div>
                </div>
                <div class="col-6 col-md-3">
                    <label class="form-label" for="pcr${id}qty">Quantity <span class="text-danger">*</span></label>
                    <div class="pcr-stepper">
                        <button type="button" data-act="minus" aria-label="Decrease quantity" tabindex="-1">−</button>
                        <input type="number" class="form-control" id="pcr${id}qty" data-f="quantity" min="1" step="1" value="1" inputmode="numeric">
                        <button type="button" data-act="plus" aria-label="Increase quantity" tabindex="-1">+</button>
                    </div>
                    <div class="invalid-feedback"></div>
                </div>
                <div class="col-6 col-md-3">
                    <label class="form-label" for="pcr${id}uom">Unit <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="pcr${id}uom" data-f="uom" maxlength="50" value="pc" list="pcrUoms" autocomplete="off">
                    <div class="invalid-feedback"></div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="pcr${id}need">Date needed <span class="text-danger">*</span></label>
                    <input type="date" class="form-control" id="pcr${id}need" data-f="date_needed">
                    <div class="invalid-feedback"></div>
                    <div class="pcr-quick" role="group" aria-label="Quick dates">
                        <button type="button" data-days="7">In 1 week</button>
                        <button type="button" data-days="14">In 2 weeks</button>
                        <button type="button" data-days="30">In 1 month</button>
                    </div>
                </div>
                <div class="col-12">
                    <label class="form-label" for="pcr${id}desc">Description <span class="text-danger">*</span></label>
                    <textarea class="form-control" id="pcr${id}desc" data-f="description" rows="3"
                              placeholder="Brand, model, size, specs… anything that helps Purchasing find the right item."></textarea>
                    <div class="invalid-feedback"></div>
                </div>
                <div class="col-12">
                    <label class="form-label" for="pcr${id}rem">Remarks <span class="pcr-optional">optional</span></label>
                    <textarea class="form-control" id="pcr${id}rem" data-f="remarks" rows="2" placeholder="Purpose, preferred supplier, delivery notes…"></textarea>
                </div>
            </div>`;
        if (after) after.after(card); else el('pcrItems').appendChild(card);
        if (copy) {
            Object.keys(copy).forEach(k => { const f = card.querySelector('[data-f="' + k + '"]'); if (f) f.value = copy[k]; });
            catHelp(card);
        }
        select(id);
        return card;
    }

    const cardsAll = () => Array.from(el('pcrItems').children);
    const cardOf   = id => el('pcrItems').querySelector('.pcr-item[data-id="' + id + '"]');

    function readItem(card) {
        const v = {};
        card.querySelectorAll('[data-f]').forEach(f => { v[f.dataset.f] = f.value.trim(); });
        return v;
    }
    const isDone = v => !!(v.item && v.category_id && v.description && +v.quantity > 0 && v.uom && v.date_needed);

    /* Ipakita ang isang item sa kanan */
    function select(id, focus) {
        activeId = id;
        cardsAll().forEach(c => c.classList.toggle('active', +c.dataset.id === +id));
        update();
        if (focus) {
            const c = cardOf(id);
            const f = c && (c.querySelector('.is-invalid') || c.querySelector('[data-f="item"]'));
            if (f) f.focus();
        }
    }

    /* Listahan sa kaliwa + bilang + footer (tinatawag sa bawat pagbabago) */
    function update() {
        const cards = cardsAll();
        cards.forEach((c, i) => {
            c.querySelector('[data-no]').textContent = i + 1;
            c.querySelector('[data-act="remove"]').classList.toggle('d-none', cards.length === 1);
        });
        el('pcrItemCount').textContent = cards.length;
        el('pcrItemNav').innerHTML = cards.map((c, i) => {
            const v = readItem(c);
            const cat = (data.categories || []).find(x => String(x.id) === v.category_id);
            const meta = [v.quantity && v.uom ? v.quantity + ' ' + v.uom : '', v.date_needed ? 'Needed ' + fmtDate(v.date_needed) : '', cat ? cat.name : ''].filter(Boolean).join(' · ');
            const on = +c.dataset.id === +activeId, err = c.classList.contains('has-error'), done = isDone(v);
            c.classList.toggle('is-done', done);
            return `<button type="button" class="lmr-item-tab pcr-tab${on ? ' active' : ''}${err ? ' has-error' : ''}${done ? ' is-done' : ''}"
                        role="tab" aria-selected="${on}" aria-controls="pcrItem${c.dataset.id}" data-tab="${c.dataset.id}" tabindex="${on ? 0 : -1}">
                    <span class="lmr-item-tab-no">${i + 1}</span>
                    <span class="lmr-item-tab-body">
                        <span class="lmr-item-tab-name${v.item ? '' : ' is-empty'}">${esc(v.item || 'New item')}</span>
                        <span class="lmr-item-tab-meta">${esc(meta || 'Not filled in yet')}</span>
                    </span>
                    <i class="bi ${err ? 'bi-exclamation-circle-fill pcr-tab-err' : done ? 'bi-check-circle-fill pcr-tab-ok' : 'bi-circle pcr-tab-todo'}"
                       title="${err ? 'Has errors' : done ? 'Complete' : 'Incomplete'}"></i>
                </button>`;
        }).join('');
        const ready = cards.filter(c => c.classList.contains('is-done')).length;
        el('pcrFootInfo').innerHTML = '<b>' + cards.length + '</b> item' + (cards.length === 1 ? '' : 's')
            + ' · ' + ready + ' complete' + (files.length ? ' · <b>' + files.length + '</b> attachment' + (files.length === 1 ? '' : 's') : '');
        el('pcrSubmit').disabled = busy || cards.length === 0;
    }

    /* "Goes to: <purchaser>" + paliwanag ng category */
    function catHelp(card) {
        const sel = card.querySelector('[data-f="category_id"]');
        const c = (data.categories || []).find(x => String(x.id) === sel.value);
        const help = card.querySelector('[data-cat-help]');
        help.innerHTML = c
            ? (c.purchaser ? '<i class="bi bi-person-check me-1"></i>Goes to <b>' + esc(c.purchaser) + '</b>' : '<span class="text-danger"><i class="bi bi-exclamation-triangle me-1"></i>No purchaser for this category yet</span>')
              + (c.description ? '<span class="pcr-help-desc" title="' + esc(c.description) + '">' + esc(c.description) + '</span>' : '')
            : '';
    }

    // Local na petsa (hindi UTC, para tama kahit umaga sa PH)
    const isoPlus = days => { const d = new Date(); d.setDate(d.getDate() + days);
                              return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };

    // --- Listahan sa kaliwa: click / ↑ ↓ ---
    el('pcrItemNav').addEventListener('click', e => {
        const t = e.target.closest('[data-tab]');
        if (t) select(+t.dataset.tab, true);
    });
    el('pcrItemNav').addEventListener('keydown', e => {
        if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
        e.preventDefault();
        const ids = cardsAll().map(c => +c.dataset.id);
        const i = ids.indexOf(+activeId) + (e.key === 'ArrowDown' ? 1 : -1);
        if (ids[i] === undefined) return;
        select(ids[i]);
        const t = el('pcrItemNav').querySelector('[data-tab="' + ids[i] + '"]');
        if (t) t.focus();
    });

    // --- Form sa kanan ---
    el('pcrItems').addEventListener('click', e => {
        const card = e.target.closest('.pcr-item');
        if (!card) return;
        const quick = e.target.closest('[data-days]');
        if (quick) {
            const f = card.querySelector('[data-f="date_needed"]');
            f.value = isoPlus(+quick.dataset.days);
            clearErr(f); update();
            return;
        }
        const act = e.target.closest('[data-act]');
        if (!act) return;
        switch (act.dataset.act) {
            case 'dup': {
                const copy = addItem(readItem(card), card);
                if (copy) { const f = copy.querySelector('[data-f="item"]'); f.focus(); f.select(); }
                break;
            }
            case 'remove': {
                if (cardsAll().length === 1) return;
                const v = readItem(card);
                const go = () => {
                    const next = card.nextElementSibling || card.previousElementSibling;
                    card.remove();
                    select(next ? +next.dataset.id : null);
                };
                if (v.item || v.description) {
                    window.itsmConfirm
                        ? itsmConfirm({ title: 'Remove this item?', message: 'Item #' + card.querySelector('[data-no]').textContent + ' will be removed from this LMR.',
                                        items: [v.item || 'New item'], confirmText: 'Remove', variant: 'danger' }).then(ok => { if (ok) go(); })
                        : (confirm('Remove this item?') && go());
                } else go();
                break;
            }
            case 'minus':
            case 'plus': {
                const q = card.querySelector('[data-f="quantity"]');
                q.value = Math.max(1, (parseInt(q.value, 10) || 0) + (act.dataset.act === 'plus' ? 1 : -1));
                clearErr(q); update();
                break;
            }
        }
    });
    el('pcrItems').addEventListener('input', e => {
        if (!e.target.dataset.f) return;
        clearErr(e.target);
        update();
    });
    el('pcrItems').addEventListener('change', e => {
        if (e.target.dataset.f === 'category_id') { catHelp(e.target.closest('.pcr-item')); clearErr(e.target); update(); }
    });
    el('pcrAdd').addEventListener('click', () => {
        const last = el('pcrItems').lastElementChild;
        const v = last ? readItem(last) : {};
        // Ginagaya ang Category, Unit at Date ng huling item (madalas pareho)
        const card = addItem({ category_id: v.category_id || '', uom: v.uom || 'pc', date_needed: v.date_needed || '', quantity: '1' });
        if (card) {
            card.querySelector('[data-f="item"]').focus();
            const t = el('pcrItemNav').querySelector('[data-tab="' + card.dataset.id + '"]');
            if (t) t.scrollIntoView({ block: 'nearest' });
        }
    });

    // =====================================================================
    //  3. ATTACHMENTS
    // =====================================================================
    function addFiles(list) {
        const lim = data.limits;
        const errs = [];
        Array.from(list).forEach(f => {
            const ext = (f.name.split('.').pop() || '').toLowerCase();
            if (!lim.types.includes(ext))            { errs.push('"' + f.name + '" is not an allowed file type.'); return; }
            if (files.some(x => x.name === f.name && x.size === f.size)) return;      // doble
            if (files.length >= lim.files)            { errs.push('A maximum of ' + lim.files + ' files is allowed.'); return; }
            if (totalSize() + f.size > lim.total_bytes) { errs.push('"' + f.name + '" would go over the ' + fmtSize(lim.total_bytes) + ' total.'); return; }
            files.push(f);
        });
        el('pcrFileErr').innerHTML = [...new Set(errs)].map(esc).join('<br>');
        renderFiles();
        update();
    }
    const totalSize = () => files.reduce((n, f) => n + f.size, 0);
    /*
     * ---------------------------------------------------------------------
     *  Attachment cards: pahalang na listahan, mini preview + info
     * ---------------------------------------------------------------------
     *  Preview:  JPG/PNG -> larawan          PDF -> unang pahina (PDF viewer
     *            CSV     -> unang mga linya        ng browser)
     *            DOC/XLS -> icon na may kulay ng uri
     *  Isang beses lang ginagawa ang card ng bawat file (hindi nire-reload
     *  ang preview tuwing may idinadagdag / tinatanggal).
     * ---------------------------------------------------------------------
     */
    const FILE_KINDS = {
        pdf:  { kind: 'pdf',   label: 'PDF document',  icon: 'bi-file-earmark-pdf' },
        jpg:  { kind: 'image', label: 'JPG image',     icon: 'bi-file-earmark-image' },
        jpeg: { kind: 'image', label: 'JPEG image',    icon: 'bi-file-earmark-image' },
        png:  { kind: 'image', label: 'PNG image',     icon: 'bi-file-earmark-image' },
        doc:  { kind: 'word',  label: 'Word document', icon: 'bi-file-earmark-word' },
        docx: { kind: 'word',  label: 'Word document', icon: 'bi-file-earmark-word' },
        csv:  { kind: 'csv',   label: 'CSV file',      icon: 'bi-filetype-csv' }
    };
    const kindOf = f => {
        const ext = (f.name.split('.').pop() || '').toLowerCase();
        return Object.assign({ ext, kind: 'sheet', label: 'Spreadsheet', icon: 'bi-file-earmark-spreadsheet' }, FILE_KINDS[ext] || {});
    };
    const cardsByFile = new Map();      // File -> { li, url }

    function makeFileCard(f) {
        const k = kindOf(f);
        const url = URL.createObjectURL(f);                       // para sa Open (larawan / PDF) at Download (lahat)
        const canOpen = k.kind === 'image' || k.kind === 'pdf';
        const li = document.createElement('li');
        li.className = 'pcr-file pcr-kind-' + k.kind;
        li.title = f.name;
        li.innerHTML = `
            <div class="pcr-thumb"${canOpen ? ' role="button" tabindex="0" aria-label="Open ' + esc(f.name) + ' in a new tab"' : ''}>
                ${k.kind === 'image' ? `<img src="${url}" alt="" loading="lazy">`
                : k.kind === 'pdf'   ? `<iframe src="${url}#toolbar=0&navpanes=0&scrollbar=0&view=FitH" title="Preview of ${esc(f.name)}" tabindex="-1" loading="lazy"></iframe>`
                : k.kind === 'csv'   ? '<pre class="pcr-thumb-text">Loading…</pre>'
                : `<div class="pcr-thumb-icon"><i class="bi ${k.icon}"></i><span>${esc(k.ext.toUpperCase())}</span></div>`}
                ${canOpen ? '<span class="pcr-thumb-open"><i class="bi bi-box-arrow-up-right"></i>Open</span>' : ''}
            </div>
            <a class="pcr-file-dl" href="${url}" download="${esc(f.name)}" aria-label="Download ${esc(f.name)}" title="Download"><i class="bi bi-download"></i></a>
            <button type="button" class="pcr-file-rm" data-rm aria-label="Remove ${esc(f.name)}" title="Remove"><i class="bi bi-x-lg"></i></button>
            <div class="pcr-finfo">
                <div class="pcr-fname">${esc(f.name)}</div>
                <div class="pcr-fmeta"><i class="bi ${k.icon}"></i><span>${esc(k.label)}</span></div>
                <div class="pcr-fmeta"><span>${fmtSize(f.size)}</span><span class="pcr-fextra"></span></div>
            </div>`;
        const extra = li.querySelector('.pcr-fextra');
        if (k.kind === 'image') {
            const img = li.querySelector('img');
            img.addEventListener('load', () => { extra.textContent = ' · ' + img.naturalWidth + ' × ' + img.naturalHeight + ' px'; });
        }
        if (k.kind === 'csv') {
            f.slice(0, 2048).text().then(t => {
                const lines = t.split(/\r?\n/).filter(Boolean);
                li.querySelector('.pcr-thumb-text').textContent = lines.slice(0, 8).join('\n') || '(empty file)';
                if (f.size <= 2048) extra.textContent = ' · ' + lines.length + ' line' + (lines.length === 1 ? '' : 's');
            }).catch(() => { li.querySelector('.pcr-thumb-text').textContent = '(cannot preview)'; });
        }
        if (f.lastModified) {
            li.querySelector('.pcr-finfo').insertAdjacentHTML('beforeend',
                '<div class="pcr-fmeta pcr-fdate">Modified ' + esc(new Date(f.lastModified).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' })) + '</div>');
        }
        return { li, url };
    }

    function dropFileCard(f) {
        const c = cardsByFile.get(f);
        if (!c) return;
        if (c.url) URL.revokeObjectURL(c.url);
        c.li.remove();
        cardsByFile.delete(f);
    }

    function renderFiles() {
        const list = el('pcrFileList');
        // Tanggalin ang card ng file na wala na
        [...cardsByFile.keys()].forEach(f => { if (!files.includes(f)) dropFileCard(f); });
        // Idagdag / ayusin ang pagkakasunod
        files.forEach(f => {
            if (!cardsByFile.has(f)) cardsByFile.set(f, makeFileCard(f));
            list.appendChild(cardsByFile.get(f).li);
        });
        const pct = data ? Math.min(100, totalSize() / data.limits.total_bytes * 100) : 0;
        el('pcrMeter').classList.toggle('d-none', !files.length);
        el('pcrFilesEmpty').classList.toggle('d-none', files.length > 0 || !!itForm);
        el('pcrFileStats').textContent = files.length
            ? files.length + ' of ' + data.limits.files + ' files · ' + fmtSize(totalSize()) + ' of ' + fmtSize(data.limits.total_bytes) : '';
        el('pcrMeter').firstElementChild.style.width = pct + '%';
        el('pcrMeter').classList.toggle('is-high', pct > 85);
        scrollArrows();
    }
    function clearFileCards() { [...cardsByFile.keys()].forEach(dropFileCard); setItForm(null); }

    /*
     * Galing sa IT LMR: ang LIVE na IT LMR form (hindi PDF na kopya). Hindi ito
     * file na ina-upload: nakakabit na ang Purchasing LMR sa IT LMR (from_it_lmr),
     * kaya makikita rin ito sa Attachments ng LMR, may pirma ng Purchasing.
     */
    let itForm = null;                  // { li, o }
    function setItForm(o) {
        if (itForm) { itForm.li.remove(); itForm = null; }
        if (o && o.auto) {                                        // bagong LMR: kusang ikakabit pagkagawa (walang preview pa)
            const li = document.createElement('li');
            li.className = 'pcr-file pcr-kind-form pcr-auto-form';
            li.title = 'Attached automatically when you submit';
            li.innerHTML = `
                <div class="pcr-thumb"><div class="pcr-thumb-icon"><i class="bi bi-file-earmark-text"></i><span>LMR FORM</span></div></div>
                <div class="pcr-finfo">
                    <div class="pcr-fname">LMR form</div>
                    <div class="pcr-fmeta"><i class="bi bi-magic"></i><span>Attached automatically</span></div>
                    <div class="pcr-fmeta pcr-fdate">Shows the signatures and details as they are added</div>
                </div>`;
            el('pcrFileList').prepend(li);
            itForm = { li, o };
        } else if (o && window.lmrFormViewer) {
            const li = document.createElement('li');
            li.className = 'pcr-file pcr-kind-form';
            li.title = o.title;
            li.innerHTML = `
                <div class="pcr-thumb" role="button" tabindex="0" data-live-form aria-label="View ${esc(o.title)}">
                    ${lmrFormViewer.thumb(o.view, o.title)}
                    <span class="pcr-thumb-open"><i class="bi bi-arrows-fullscreen"></i>View</span>
                </div>
                ${o.pdf ? `<a class="pcr-file-dl" href="${esc(o.pdf + '&dl=1')}" download="${esc(o.pdfName)}" aria-label="Download ${esc(o.title)} as PDF" title="Download PDF"><i class="bi bi-download"></i></a>` : ''}
                <div class="pcr-finfo">
                    <div class="pcr-fname">${esc(o.title)}</div>
                    <div class="pcr-fmeta"><i class="bi bi-file-earmark-text"></i><span>LMR form · always up to date</span></div>
                    <div class="pcr-fmeta pcr-fdate">Linked automatically, no upload</div>
                </div>`;
            el('pcrFileList').prepend(li);
            itForm = { li, o };
        }
        el('pcrFilesEmpty').classList.toggle('d-none', files.length > 0 || !!itForm);
        scrollArrows();
    }

    // ‹ › kapag umaapaw ang listahan
    function scrollArrows() {
        const l = el('pcrFileList');
        const over = l.scrollWidth > l.clientWidth + 2;
        el('pcrFilePrev').classList.toggle('d-none', !over || l.scrollLeft <= 2);
        el('pcrFileNext').classList.toggle('d-none', !over || l.scrollLeft + l.clientWidth >= l.scrollWidth - 2);
    }
    el('pcrFileList').addEventListener('scroll', scrollArrows, { passive: true });
    window.addEventListener('resize', scrollArrows);
    el('pcrFilePrev').addEventListener('click', () => el('pcrFileList').scrollBy({ left: -360, behavior: 'smooth' }));
    el('pcrFileNext').addEventListener('click', () => el('pcrFileList').scrollBy({ left: 360, behavior: 'smooth' }));
    // Shift + gulong ng mouse (o trackpad): pahalang na scroll
    el('pcrFileList').addEventListener('wheel', e => {
        if (Math.abs(e.deltaY) > Math.abs(e.deltaX) && el('pcrFileList').scrollWidth > el('pcrFileList').clientWidth) {
            el('pcrFileList').scrollLeft += e.deltaY;
            e.preventDefault();
        }
    }, { passive: false });

    el('pcrFiles').addEventListener('change', e => { addFiles(e.target.files); e.target.value = ''; });
    el('pcrFileList').addEventListener('click', e => {
        if (itForm && !itForm.o.auto && e.target.closest('[data-live-form]')) { lmrFormViewer.open(itForm.o); return; }   // live IT LMR form
        const li = e.target.closest('.pcr-file');
        if (!li) return;
        const f = [...cardsByFile.entries()].find(([, c]) => c.li === li);
        if (!f) return;
        if (e.target.closest('[data-rm]')) {
            files.splice(files.indexOf(f[0]), 1);
            el('pcrFileErr').textContent = '';
            renderFiles(); update();
            return;
        }
        if (e.target.closest('.pcr-file-dl')) return;                 // Download: hayaan ang link
        if (e.target.closest('.pcr-thumb') && f[1].url && /^(image|pdf)$/.test(kindOf(f[0]).kind)) window.open(f[1].url, '_blank', 'noopener');
    });
    el('pcrFileList').addEventListener('keydown', e => {
        if ((e.key === 'Enter' || e.key === ' ') && e.target.classList.contains('pcr-thumb')) { e.preventDefault(); e.target.click(); }
    });
    ['dragenter', 'dragover'].forEach(t => el('pcrDrop').addEventListener(t, e => { e.preventDefault(); el('pcrDrop').classList.add('is-over'); }));
    ['dragleave', 'drop'].forEach(t => el('pcrDrop').addEventListener(t, e => { e.preventDefault(); el('pcrDrop').classList.remove('is-over'); }));
    el('pcrDrop').addEventListener('drop', e => { if (e.dataTransfer && e.dataTransfer.files.length) addFiles(e.dataTransfer.files); });

    // =====================================================================
    //  4. SUBMIT
    // =====================================================================
    function setErr(field, msg) {
        field.classList.add('is-invalid');
        const fb = field.closest('[class*="col-"]').querySelector('.invalid-feedback');
        if (fb) fb.textContent = msg;
        const card = field.closest('.pcr-item');
        if (card) card.classList.add('has-error');
    }
    function clearErr(field) {
        field.classList.remove('is-invalid');
        const card = field.closest('.pcr-item');
        if (card && !card.querySelector('.is-invalid')) card.classList.remove('has-error');
    }

    /* Dalhin sa unang item na may error (ipakita sa kanan + i-focus) */
    function gotoFirstError() {
        const card = cardsAll().find(c => c.classList.contains('has-error'));
        if (!card) return false;
        select(+card.dataset.id, true);
        return true;
    }

    /* Pareho ng patakaran ng server (create_request.php) */
    function validate() {
        let first = null;
        el('pcrItems').querySelectorAll('.pcr-item').forEach(card => {
            const v = readItem(card);
            const f = k => card.querySelector('[data-f="' + k + '"]');
            const bad = (k, m) => { setErr(f(k), m); first = first || f(k); };
            if (!v.item) bad('item', 'Item is required.');
            if (!v.category_id) bad('category_id', 'Choose a category.');
            if (!(+v.quantity > 0) || !/^\d+$/.test(v.quantity)) bad('quantity', 'Enter a whole number greater than 0.');
            if (!v.uom) bad('uom', 'Unit is required.');
            if (!v.date_needed) bad('date_needed', 'Choose the date needed.');
            if (!v.description) bad('description', 'Description is required.');
        });
        return first;
    }

    el('pcrForm').addEventListener('submit', e => {
        e.preventDefault();
        if (busy || !data) return;
        if (lmr.editing) {
            toast('Save (✔) or cancel (✕) the LMR number first.', 'warning');
            el('pcrLmrInput').focus();
            return;
        }
        if (req.editing) {
            toast('Save (✔) or cancel (✕) the requestor first.', 'warning');
            el('pcrReqName').focus();
            return;
        }
        if (validate()) {
            gotoFirstError();
            const n = cardsAll().filter(c => c.classList.contains('has-error')).length;
            toast(n > 1 ? n + ' items have missing fields. They are marked in red on the left.' : 'Please complete the highlighted fields.', 'warning');
            return;
        }
        if (editId) { saveEdit(); return; }
        const fd = new FormData();
        const cards = Array.from(el('pcrItems').children);
        cards.forEach((card, i) => {
            const v = readItem(card);
            Object.keys(v).forEach(k => fd.append('items[' + i + '][' + k + ']', v[k]));
        });
        files.forEach(f => fd.append('attachments[]', f, f.name));
        if (lmr.manual) fd.append('lmr_no', lmr.manual);
        if (req.now !== req.own) {                           // ginawa para sa iba
            fd.append('requestor_name', req.now.name);
            if (req.now.id) fd.append('requestor_id', req.now.id);
            fd.append('department', req.now.department);
        }
        fd.append('project_customer', el('pcrProject').value.trim());
        if (itSource) fd.append('from_it_lmr', itSource);
        el('pcrProject').classList.remove('is-invalid'); el('pcrProjectErr').textContent = '';

        busy = true;
        el('pcrSubmit').disabled = true;
        el('pcrSubmit').innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Submitting…';
        fetch(URL_, { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(r => r.json().catch(() => ({ success: false, message: 'Unexpected server response. Please try again.' })))
            .then(res => {
                if (!res.success) {
                    // Error sa mismong field: "items.2.uom" -> item #3, Unit
                    Object.keys(res.errors || {}).forEach(k => {
                        const m = /^items\.(\d+)\.(\w+)$/.exec(k);
                        if (m && cards[+m[1]]) {
                            const f = cards[+m[1]].querySelector('[data-f="' + m[2] + '"]');
                            if (f) setErr(f, res.errors[k]);
                        }
                        if (k === 'attachments') el('pcrFileErr').textContent = res.errors[k];
                        if (k === 'project_customer') { el('pcrProject').classList.add('is-invalid'); el('pcrProjectErr').textContent = res.errors[k]; }
                        if (k === 'lmr_no') { openLmrEditor(); }
                        if (k === 'requestor') { openReq(); el('pcrReqErr').textContent = res.errors[k]; }
                    });
                    gotoFirstError();
                    throw new Error(res.message || 'Could not create the LMR.');
                }
                toast(res.message, 'success');
                busy = false;                                // kung hindi, haharangin ng hide.bs.modal ang pagsara
                allowClose = true;
                modal.hide();
                // Idagdag agad sa table (walang reload)
                if (window.PURCH_TABLE && res.ids && res.ids.length) {
                    window.PURCH_TABLE.refreshRows(res.ids).then(() => {
                        res.ids.forEach(id => {
                            const tr = window.PURCH_TABLE.rowNode(id);
                            if (tr) { tr.classList.add('lmr-row-flash'); setTimeout(() => tr.classList.remove('lmr-row-flash'), 2200); }
                        });
                    }).catch(() => window.itsmNav ? itsmNav.reload() : location.reload());
                } else {
                    if (window.itsmNav) itsmNav.reload(); else location.reload();
                }
            })
            .catch(err => toast(err.message, 'danger'))
            .finally(() => {
                busy = false;
                el('pcrSubmit').innerHTML = '<i class="bi bi-send me-1"></i>Submit LMR';
                update();
            });
    });

    /*
     * SAVE (edit mode): walang binago -> sarado lang. May pirma na -> tanong muna
     * (mabubura ang mga pirma). OK -> palitan ang mga row; may inalis / dinagdag
     * na item -> i-reload ang listahan.
     */
    function saveEdit() {
        if (snapshot() === editSnap) { toast('No changes to save.', 'info'); allowClose = true; modal.hide(); return; }
        const ask = !editSigs.length ? Promise.resolve(true) : (window.itsmConfirm
            ? itsmConfirm({ title: 'Remove the signatures?', variant: 'warning', confirmText: 'Save and remove signatures',
                            message: 'This LMR was already signed. Changing it removes these signatures, and they must sign again:',
                            items: editSigs.map(s => s.label + ' – ' + s.name + ' (' + s.at + ')') })
            : Promise.resolve(confirm('This LMR was already signed. Saving removes the signatures. Continue?')));
        ask.then(ok => {
            if (!ok) return;
            const fd = new FormData();
            fd.append('id', editId);
            const cards = cardsAll();
            cards.forEach((card, i) => {
                fd.append('items[' + i + '][request_id]', card.dataset.rid || '');
                const v = readItem(card);
                Object.keys(v).forEach(k => fd.append('items[' + i + '][' + k + ']', v[k]));
            });
            if (req.now !== req.own) {
                fd.append('requestor_name', req.now.name);
                if (req.now.id) fd.append('requestor_id', req.now.id);
                fd.append('department', req.now.department);
            }
            fd.append('project_customer', el('pcrProject').value.trim());
            el('pcrProject').classList.remove('is-invalid'); el('pcrProjectErr').textContent = '';
            busy = true;
            el('pcrSubmit').disabled = true;
            el('pcrSubmit').innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';
            fetch(EDIT_URL, { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(r => r.json().catch(() => ({ success: false, message: 'Unexpected server response. Please try again.' })))
                .then(res => {
                    if (!res.success) {
                        Object.keys(res.errors || {}).forEach(k => {
                            const m = /^items\.(\d+)\.(\w+)$/.exec(k);
                            if (m && cards[+m[1]]) { const f = cards[+m[1]].querySelector('[data-f="' + m[2] + '"]'); if (f) setErr(f, res.errors[k]); }
                            if (k === 'project_customer') { el('pcrProject').classList.add('is-invalid'); el('pcrProjectErr').textContent = res.errors[k]; }
                            if (k === 'requestor') { openReq(); el('pcrReqErr').textContent = res.errors[k]; }
                        });
                        gotoFirstError();
                        throw new Error(res.message || 'Could not save the changes.');
                    }
                    toast(res.message, res.unchanged ? 'info' : 'success');
                    busy = false;
                    allowClose = true;
                    modal.hide();
                    if (res.unchanged) return;
                    const added = (res.ids || []).some(id => !window.PURCH_TABLE || !window.PURCH_TABLE.rowNode(id));
                    if ((res.removed && res.removed.length) || added || !window.PURCH_TABLE) {
                        if (window.itsmNav) itsmNav.reload(); else location.reload();
                    } else {
                        window.PURCH_TABLE.refreshRows(res.ids).catch(() => window.itsmNav ? itsmNav.reload() : location.reload());
                    }
                })
                .catch(err => toast(err.message, 'danger'))
                .finally(() => { busy = false; el('pcrSubmit').innerHTML = '<i class="bi bi-check2 me-1"></i>Save changes'; update(); });
        });
    }

    // =====================================================================
    //  4b. MULA SA IT LMR (Purchase sa Active tab ng IT LMR)
    // =====================================================================
    //  Kinukuha ang mga item na bibilhin at ang requestor. Ang IT LMR form
    //  ay LIVE (mini preview + viewer na may Download PDF / Print), hindi
    //  PDF na ina-upload. Puwede pang baguhin ang laman bago i-submit.
    // ---------------------------------------------------------------------
    function prefillFromIt(no) {
        fromIt = '';
        const API = '?ajax=lmr_approval&lmr_no=' + encodeURIComponent(no) + '&action=';
        const note = el('pcrFootInfo');
        fetch(API + 'prefill', { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } })
            .then(r => r.json().catch(() => ({ success: false, message: 'Could not read ' + no + '. Please fill in the form.' })))
            .then(res => {
                if (!res.success) throw new Error(res.message || 'Could not read ' + no + '.');
                // Requestor (kung nasa listahan ang department)
                const r = res.requestor || {};
                const dept = (data.departments || []).find(d => d.toLowerCase() === String(r.department || '').toLowerCase());
                if (r.name && dept && !(r.id && r.id === req.own.id && dept === req.own.department)) {
                    req.now = { id: r.id || 0, name: r.name, department: dept, company: r.company || req.own.company };
                    renderReq();
                }
                // Items: palitan ang blankong item
                el('pcrItems').innerHTML = '';
                (res.items || []).forEach(it => {
                    const ok = (data.categories || []).some(c => String(c.id) === String(it.category_id));
                    addItem({ item: it.item, category_id: ok ? it.category_id : '', quantity: it.quantity || 1, uom: it.uom || 'pc',
                              date_needed: it.date_needed || '', description: it.description || '',
                              remarks: [it.remarks || '', 'From IT LMR ' + res.lmr_no].filter(Boolean).join('\n') });   // para matunton
                });
                if (!el('pcrItems').children.length) addItem();
                select(+el('pcrItems').firstElementChild.dataset.id);
                update();
                itSource = res.lmr_no;
                toast('Filled in from IT LMR ' + res.lmr_no + '. Check the details, then submit.', 'info');
                // IT LMR form: LIVE na form (mini preview + viewer), hindi PDF na ina-upload
                const page = '?page=ticket/print/print_request&lmr_no=' + encodeURIComponent(res.lmr_no);
                setItForm({ title: 'IT LMR form ' + res.lmr_no, view: page + '&view=1', print: page,
                            pdf: res.file ? res.file.url : '', pdfName: res.file ? res.file.name : '' });
            })
            .catch(err => { note.textContent = ''; update(); toast(err.message, 'warning'); });
    }

    // =====================================================================
    //  5. BUKAS / SARA (may confirmation kapag may laman)
    // =====================================================================
    function hasContent() {
        if (!data) return false;
        if (editId) return snapshot() !== editSnap;                // edit: may binago ba
        if (files.length || lmr.manual || req.now !== req.own || el('pcrProject').value.trim()) return true;
        return Array.from(el('pcrItems').children).some(c => { const v = readItem(c); return v.item || v.description || v.remarks || v.category_id; });
    }
    modalEl.addEventListener('show.bs.modal', load);
    modalEl.addEventListener('hidden.bs.modal', () => {
        if (allowClose || !hasContent()) { clearFileCards(); files = []; itSource = ''; }
        if (editId) { editId = 0; editSigs = []; editSnap = ''; data = null; }   // susunod na bukas = Create ulit
    });
    modalEl.addEventListener('hide.bs.modal', e => {
        if (busy) { e.preventDefault(); return; }
        if (allowClose || !hasContent()) return;
        e.preventDefault();
        const ask = window.itsmConfirm
            ? itsmConfirm(editId ? { title: 'Discard your changes?', message: 'The changes you made to this LMR will be lost.', confirmText: 'Discard', variant: 'danger' }
                             : { title: 'Discard this LMR?', message: 'The items and attachments you entered will be lost.', confirmText: 'Discard', variant: 'danger' })
            : Promise.resolve(confirm('Discard this LMR?'));
        ask.then(ok => { if (ok) { allowClose = true; modal.hide(); } });
    });

    // Listahan ng karaniwang unit (para sa "Unit" field)
    const dl = document.createElement('datalist');
    dl.id = 'pcrUoms';
    dl.innerHTML = UOMS.map(u => `<option value="${u}"></option>`).join('');
    document.body.appendChild(dl);

    // ?create=1 (galing sa lumang "Create LMR" page): buksan agad
    // &from_it_lmr=IT-101143 (Purchase sa IT LMR > Active): naka-fill na + IT LMR form na may pirma
    const qs = new URLSearchParams(location.search);
    // ?edit=<request_id> (galing sa lumang Edit Request page): buksan ang Edit LMR
    if (/^\d+$/.test(qs.get('edit') || '')) {
        window.purchEditLmr(+qs.get('edit'));
        const u = new URL(location.href);
        u.searchParams.delete('edit');
        history.replaceState(null, '', u);
    }
    if (qs.get('create') === '1') {
        fromIt = (qs.get('from_it_lmr') || '').trim();
        modal.show();
        const u = new URL(location.href);
        u.searchParams.delete('create');
        u.searchParams.delete('from_it_lmr');
        history.replaceState(null, '', u);
    }
})();
