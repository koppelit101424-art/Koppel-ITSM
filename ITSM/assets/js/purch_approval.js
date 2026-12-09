/*
 * ============================================================================
 *  PURCHASING LMR - APPROVE / SIGN + APPROVAL SETTINGS
 * ============================================================================
 *  ANO ITO : 1. Approve (Approver) / Sign (Prepared by = gumawa, Checked by =
 *               department head, Canvassed by, Canvassed approved by):
 *               pop-up na may buod ng LMR, piliin ang signature, silip sa
 *               form, tapos AJAX. Buong LMR ang ina-approve.
 *               Bukas mula sa button sa row (data-pa-open) o sa ⋮ menu.
 *            2. Settings (admin, nasa Purchasing LMR Settings):
 *                 Approvers -> hanap na may checkbox; save agad bawat pindot
 *                 Department heads -> kaliwa: department ; kanan: mga tao (check = head)
 *                 Signature placement -> drag & drop sa mismong form (iframe,
 *                               assets/js/lmr_sig_map.js), tapos Save
 *  GAMIT   : shared/purchasing/lmr_list.php (pagkatapos ng purch_lmr.js)
 *  DATA    : ticket/includes/purch_approval.php (state, lmr, sign, reject, set_approver, set_head, save_map)
 *            window.PURCH_TABLE.refreshRows(ids) -> palitan ang mga row
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    'use strict';
    const API = 'ticket/includes/purch_approval.php';
    const toast = (msg, type) => (window.showToast ? showToast(msg, type) : console.log(msg));
    const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const $id = id => document.getElementById(id);
    const BOX = { prepared: 'PREPARED BY:', checked: 'CHECKED BY:', recommend: 'RECOMMENDED BY:', noted: 'NOTED BY:', approve: 'APPROVED BY:', canvass: 'CANVASSED BY:', canvass_ok: 'CANVASSED APPROVED BY:' };
    const SHORT = { prepared: 'Prepared', checked: 'Checked', recommend: 'Recommended', noted: 'Noted', approve: 'Approve', canvass: 'Canvassed', canvass_ok: 'Canvass approved' };
    const ALL = ['prepared', 'checked', 'recommend', 'noted', 'approve', 'canvass', 'canvass_ok'];   // lahat ng hakbang
    const ORDER = ['recommend', 'noted', 'approve', 'canvass', 'canvass_ok'];                         // mga listahan sa Settings

    function call(action, body, q) {
        const opt = body
            ? { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' } }
            : { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } };
        return fetch(API + '?action=' + action + (q || ''), opt).then(async r => {
            let d;
            try { d = JSON.parse(await r.text()); } catch (_) { throw new Error('Your session may have expired. Please reload the page.'); }
            if (!r.ok || d.success === false) { const e = new Error(d.message || 'Something went wrong. Please try again.'); e.data = d; throw e; }
            return d;
        });
    }
    const form = obj => { const f = new FormData(); Object.keys(obj).forEach(k => f.append(k, obj[k])); return f; };
    const refresh = ids => (ids && ids.length && window.PURCH_TABLE ? window.PURCH_TABLE.refreshRows(ids).catch(() => {}) : Promise.resolve());

    // =====================================================================
    //  1. APPROVE / SIGN o REJECT (iisang pop-up)
    // =====================================================================
    const aModal = $id('paApproveModal');
    if (aModal) {
        const bsA = bootstrap.Modal.getOrCreateInstance(aModal);
        const fEl = $id('paApproveForm'), btn = $id('paApproveBtn'), err = $id('paApproveErr');
        const rejBtn = $id('paRejectBtn'), cancelBtn = $id('paCancelBtn'), rTxt = $id('paRejReason');
        let cur = null, sigId = 0, mode = 'sign', seq = 0;          // mode: sign | reject

        const signLabel = () => cur && cur.stage === 'approve' ? '<i class="bi bi-check2 me-1"></i>Approve' : '<i class="bi bi-pen me-1"></i>Sign';
        const showErr = m => { err.textContent = m; err.classList.remove('d-none'); };

        // Signature over printed name: switch + pangalan (default buong pangalan), silip sa "On the form"
        const nm = (() => {
            const sw = $id('paShowName'), inp = $id('paPrintName'), fld = $id('paNameField'), rst = $id('paNameReset'), out = $id('paPaperName');
            if (!sw) return { reset() {}, data: () => ({}) };
            const def = inp.dataset.default || '';
            const sync = () => {
                fld.hidden = !sw.checked;
                out.textContent = sw.checked ? (inp.value.trim() || def) : '';
                rst.hidden = inp.value.trim() === def;
            };
            sw.addEventListener('change', () => { sync(); if (sw.checked) inp.focus(); });
            inp.addEventListener('input', sync);
            inp.addEventListener('blur', () => { if (!inp.value.trim()) { inp.value = def; sync(); } });
            rst.addEventListener('click', () => { inp.value = def; sync(); inp.focus(); });
            return {
                reset() { sw.checked = true; inp.value = def; sync(); },
                data: () => ({ show_name: sw.checked ? 1 : 0, print_name: sw.checked ? (inp.value.trim() || def) : '' }),
            };
        })();

        function pickSig(id, url) {
            sigId = id;
            $id('paSigs').querySelectorAll('.la-sig-opt').forEach(o => {
                const on = +o.dataset.id === id;
                o.classList.toggle('active', on);
                o.setAttribute('aria-checked', String(on));
                o.tabIndex = on ? 0 : -1;
            });
            const img = $id('paPaperImg');
            img.src = url || '';
            img.hidden = !url;
            if (mode === 'sign') btn.disabled = !id || !cur || !cur.can;
        }

        function setMode(m) {
            mode = m;
            const rej = m === 'reject';
            $id('paSignPart').hidden = rej;
            $id('paRejPart').hidden = !rej;
            rejBtn.hidden = rej || !cur || !cur.canReject;                     // Approver (o dept head sa Checked by)
            cancelBtn.innerHTML = rej ? '<i class="bi bi-arrow-left me-1"></i>Back' : 'Cancel';
            if (rej) cancelBtn.removeAttribute('data-bs-dismiss'); else cancelBtn.setAttribute('data-bs-dismiss', 'modal');
            btn.className = 'btn px-4 ' + (rej ? 'btn-danger' : 'btn-primary');
            btn.innerHTML = rej ? '<i class="bi bi-x-lg me-1"></i>Reject LMR' : signLabel();
            btn.disabled = rej ? false : (!sigId || !cur || !cur.can);
            err.classList.add('d-none');
            rTxt.classList.remove('is-invalid');
            if (rej) setTimeout(() => rTxt.focus(), 50);
        }
        rejBtn.addEventListener('click', () => setMode('reject'));
        cancelBtn.addEventListener('click', () => { if (mode === 'reject') setMode('sign'); });
        rTxt.addEventListener('input', () => rTxt.classList.remove('is-invalid'));

        // Mga hakbang sa itaas ng pop-up (galing sa API: iba-iba bawat LMR)
        function steps(stage, signed, list) {
            const keys = list ? list.map(x => x.key) : [stage].filter(Boolean);
            $id('paSteps').innerHTML = keys.map((k, i) =>
                (i ? '<span class="la-step-line"></span>' : '') +
                `<span class="la-step${signed[k] ? ' done' : ''}${k === stage && !signed[k] ? ' now' : ''}" data-pa-step="${k}"` +
                `${list && !list[i].required && !signed[k] ? ' title="Optional"' : ''}><b>${i + 1}</b>${esc(SHORT[k] || k)}${list && !list[i].required && !signed[k] && k !== 'canvass' && k !== 'canvass_ok' ? '<small class="pa-opt"> optional</small>' : ''}</span>`).join('');
        }

        function open(lmrId, stage) {
            const my = ++seq;
            cur = { lmrId, stage, can: false, canReject: false };
            $id('paApproveTitle').textContent = stage === 'approve' ? 'Approve LMR' : 'Sign LMR';
            $id('paSum').innerHTML = '<div class="la-sigs-load"><span class="spinner-border spinner-border-sm"></span>Loading…</div>';
            $id('paPrevSign').classList.add('d-none');
            $id('paPaperBox').textContent = BOX[stage] || '';
            $id('paSigs').innerHTML = '<div class="la-sigs-load"><span class="spinner-border spinner-border-sm"></span>Loading your signatures…</div>';
            $id('paNoSig').classList.add('d-none');
            rTxt.value = '';
            nm.reset();
            sigId = 0;
            steps(stage, {});
            setMode('sign');
            pickSig(0, '');
            bsA.show();

            Promise.all([call('lmr', null, '&lmr_id=' + encodeURIComponent(lmrId) + '&stage=' + encodeURIComponent(stage || '')), call('state')]).then(([d, st]) => {
                if (my !== seq) return;
                cur.lmrNo = d.lmr_no;
                cur.stage = d.next || stage;
                cur.can = !!d.can;
                cur.canReject = !!d.can_reject;
                $id('paApproveTitle').textContent = d.lmr_no;
                $id('paPaperBox').textContent = BOX[cur.stage] || '';
                steps(cur.stage, d.signed || {}, d.steps);
                $id('paSum').innerHTML =
                    `<div class="la-sum-top"><span class="la-sum-lmr">${esc(d.lmr_no)}</span><span>${esc(d.requestor)}${d.department ? ' · ' + esc(d.department) : ''}</span></div>` +
                    `<ul class="la-sum-items">${d.items.map(it => `<li><span>${esc(it.item)}${it.description ? `<small>${esc(it.description)}</small>` : ''}</span><b>${esc(it.qty)} ${esc(it.uom)}</b></li>`).join('')}</ul>` +
                    `<div class="la-sum-need">${[d.project ? 'Project: ' + esc(d.project) : '', d.items[0] && d.items[0].needed ? 'Needed ' + esc(d.items[0].needed) : '', d.created ? 'Created ' + esc(d.created) : ''].filter(Boolean).join(' · ')}</div>`;
                if (d.it_lmr_no) $id('paSum').insertAdjacentHTML('beforeend',
                    `<div class="pa-it-src"><i class="bi bi-link-45deg"></i>From IT LMR <b>${esc(d.it_lmr_no)}</b>: you sign the same IT LMR form, next to the IT signatures.</div>`);
                const done = ALL.filter(k => d.signed && d.signed[k]);
                $id('paPrevSign').classList.toggle('d-none', !done.length);
                $id('paPrevSign').innerHTML = done.map(k => `<div><i class="bi bi-check2-circle"></i>${esc((st.stages[k] || {}).label || k)}: <b>${esc(d.signed[k].name)}</b> · ${esc(d.signed[k].at)}</div>`).join('');
                if (!cur.can) showErr(!d.next ? 'This LMR does not need your signature now.'
                    : (d.open || []).includes('approve') ? 'Waiting for an Approver. Other signatures are optional.' : 'You are not in the list for this step.');
                const sigs = st.sigs || [];
                $id('paNoSig').classList.toggle('d-none', !!sigs.length);
                $id('paSigs').innerHTML = sigs.map(s =>
                    `<button type="button" class="la-sig-opt" role="radio" aria-checked="false" data-id="${s.id}" data-url="${esc(s.url)}" title="${esc(s.label || 'Signature')}">` +
                    `<img src="${esc(s.url)}" alt="${esc(s.label || 'Signature')}"><span>${esc(s.label || 'Signature')}${s.preset ? ' <em>Default</em>' : ''}</span></button>`).join('');
                setMode('sign');
                if (sigs.length) { const p = sigs.find(s => s.preset) || sigs[0]; pickSig(p.id, p.url); }
            }).catch(e => { if (my === seq) { $id('paSum').innerHTML = ''; $id('paSigs').innerHTML = ''; showErr(e.message); } });
        }

        document.addEventListener('click', e => {
            const b = e.target.closest('[data-pa-open]');
            if (b) { e.preventDefault(); e.stopPropagation(); open(+b.dataset.lmrId, b.dataset.stage); return; }
            const o = e.target.closest('#paSigs .la-sig-opt');
            if (o) pickSig(+o.dataset.id, o.dataset.url);
        }, true);
        $id('paSigs').addEventListener('keydown', e => {
            const opts = [...$id('paSigs').querySelectorAll('.la-sig-opt')];
            const i = opts.findIndex(o => o.classList.contains('active'));
            const n = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[e.key];
            if (!n || !opts.length) return;
            e.preventDefault();
            const t = opts[(i + n + opts.length) % opts.length];
            pickSig(+t.dataset.id, t.dataset.url);
            t.focus();
        });
        // Bumalik mula sa My Signatures (ibang tab): kunin ulit ang mga signature
        window.addEventListener('focus', () => {
            if (cur && mode === 'sign' && aModal.classList.contains('show') && !sigId) open(cur.lmrId, cur.stage);
        });

        fEl.addEventListener('submit', e => {
            e.preventDefault();
            if (!cur || btn.disabled) return;
            let req;
            if (mode === 'reject') {
                const reason = rTxt.value.trim();
                if (!reason) { rTxt.classList.add('is-invalid'); showErr('Write the reason for rejecting.'); rTxt.focus(); return; }
                req = call('reject', form({ lmr_id: cur.lmrId, reason }));
            } else {
                if (!sigId) return;
                req = call('sign', form(Object.assign({ lmr_id: cur.lmrId, stage: cur.stage, sig_id: sigId }, nm.data())));
            }
            const label = btn.innerHTML;
            btn.disabled = rejBtn.disabled = cancelBtn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>' + (mode === 'reject' ? 'Rejecting…' : 'Signing…');
            err.classList.add('d-none');
            req.then(d => { bsA.hide(); toast(d.message, 'success'); return refresh(d.ids); })
               .catch(ex => { showErr(ex.message); if (ex.data && ex.data.ids) refresh(ex.data.ids); })
               .finally(() => {
                   btn.innerHTML = label;
                   rejBtn.disabled = cancelBtn.disabled = false;
                   btn.disabled = mode === 'sign' ? (!sigId || !cur || !cur.can) : false;
               });
        });
        aModal.addEventListener('hidden.bs.modal', () => { seq++; cur = null; setMode('sign'); });
    }

    // =====================================================================
    //  1b. ASK FOR SIGNATURE (hilingin sa isang tiyak na user; For My Signature tab niya)
    // =====================================================================
    //  window.paAskOpen(lmrId): right-click > Ask for signature (purch_lmr.js)
    // ---------------------------------------------------------------------
    const kModal = $id('paAskModal');
    if (kModal) {
        const bsK = bootstrap.Modal.getOrCreateInstance(kModal);
        const find = $id('paAskFind'), drop = $id('paAskDrop'), sendBtn = $id('paAskSend');
        let ask = null;                                       // { lmrId, data, stage, user }
        const ini = n => String(n || '').split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase();
        const errs = () => { $id('paAskStageErr').textContent = ''; $id('paAskUserErr').textContent = ''; };

        function renderPending() {
            const p = (ask.data.pending || []);
            const box = $id('paAskPending');
            box.classList.toggle('d-none', !p.length);
            box.innerHTML = '<div class="pa-ask-sub"><i class="bi bi-hourglass-split me-1"></i>Waiting for</div>' + p.map(q =>
                `<div class="pa-ask-q"><span class="la-av">${esc(ini(q.who))}</span><span class="pa-ask-qt"><b>${esc(q.who)}</b><small>${esc(q.label)} · asked by ${esc(q.by)} · ${esc(q.at)}${q.note ? ' · “' + esc(q.note) + '”' : ''}</small></span>` +
                (q.can_cancel ? `<button type="button" class="btn btn-sm btn-outline-danger" data-ask-cancel="${q.id}">Cancel</button>` : '') + '</div>').join('');
        }
        function renderStages() {
            $id('paAskStages').innerHTML = ask.data.stages.map(s =>
                `<button type="button" class="pa-ask-stage${ask.stage === s.key ? ' active' : ''}" role="radio" aria-checked="${ask.stage === s.key}" data-ask-stage="${s.key}">` +
                `<b>${esc(s.label)}</b><small>${esc(s.when)}</small>` +
                (s.assigned && s.assigned.length ? `<small class="pa-ask-assigned"><i class="bi bi-person-check me-1"></i>Assigned: ${esc(s.assigned.slice(0, 2).join(', '))}${s.assigned.length > 2 ? ' +' + (s.assigned.length - 2) : ''}</small>` : '') +
                '</button>').join('');
        }
        function renderPicked() {
            const u = ask.user;
            $id('paAskPicked').classList.toggle('d-none', !u);
            $id('paAskPickBox').classList.toggle('d-none', !!u);
            $id('paAskPicked').innerHTML = u ? `<span class="la-av">${esc(ini(u.name))}</span><span class="pa-ask-qt"><b>${esc(u.name)}</b><small>${esc([u.pos, u.dept].filter(Boolean).join(' · '))}</small></span>` +
                '<button type="button" class="btn btn-sm btn-link" data-ask-change>Change</button>' : '';
            sendBtn.disabled = !(ask.stage && u);
        }
        function renderDrop() {
            const q = find.value.trim().toLowerCase();
            const hits = (ask.data.users || []).filter(u => !q || (u.name + ' ' + u.dept + ' ' + u.pos).toLowerCase().includes(q)).slice(0, 50);
            drop.innerHTML = hits.length ? hits.map(u => `<button type="button" class="la-person" role="option" data-ask-user="${u.id}"><span class="la-av">${esc(ini(u.name))}</span>` +
                `<span class="la-pn"><b>${esc(u.name)}</b><small>${esc([u.pos, u.dept].filter(Boolean).join(' · '))}</small></span></button>`).join('')
                : '<div class="la-empty">No user matches.</div>';
            drop.hidden = false;
            find.setAttribute('aria-expanded', 'true');
        }
        function load(lmrId) {
            return call('ask_info', null, '&lmr_id=' + encodeURIComponent(lmrId)).then(d => {
                ask.data = d;
                if (ask.stage && !d.stages.some(s => s.key === ask.stage)) ask.stage = '';
                if (!ask.stage && d.stages.length === 1) ask.stage = d.stages[0].key;
                $id('paAskLmr').innerHTML = '<i class="bi bi-file-earmark-text me-1"></i><b>' + esc(d.lmr_no) + '</b>';
                renderPending();
                const none = !d.can ? 'Only Purchasing or the owner of this LMR can ask for a signature.'
                           : !d.stages.length ? 'There is no signature to ask for now. The open ones are signed, or the LMR is finished. Approved by is for Approvers only.' : '';
                $id('paAskNone').classList.toggle('d-none', !none);
                $id('paAskNone').innerHTML = none ? '<i class="bi bi-info-circle me-1"></i>' + esc(none) : '';
                $id('paAskBody').classList.toggle('d-none', !!none);
                sendBtn.classList.toggle('d-none', !!none);
                renderStages();
                renderPicked();
            });
        }
        window.paAskOpen = lmrId => {
            ask = { lmrId, data: { stages: [], users: [], pending: [] }, stage: '', user: null };
            errs();
            find.value = '';
            drop.hidden = true;
            $id('paAskNote').value = '';
            $id('paAskLmr').innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Loading…';
            $id('paAskPending').classList.add('d-none');
            $id('paAskStages').innerHTML = '';
            renderPicked();
            bsK.show();
            load(lmrId).catch(e => { $id('paAskLmr').textContent = ''; $id('paAskNone').classList.remove('d-none'); $id('paAskNone').textContent = e.message; $id('paAskBody').classList.add('d-none'); sendBtn.classList.add('d-none'); });
        };
        kModal.addEventListener('click', e => {
            const sb = e.target.closest('[data-ask-stage]');
            if (sb) { ask.stage = sb.dataset.askStage; errs(); renderStages(); renderPicked(); return; }
            const ub = e.target.closest('[data-ask-user]');
            if (ub) { ask.user = ask.data.users.find(u => u.id === +ub.dataset.askUser) || null; drop.hidden = true; find.value = ''; errs(); renderPicked(); return; }
            if (e.target.closest('[data-ask-change]')) { ask.user = null; renderPicked(); find.focus(); renderDrop(); return; }
            const cb = e.target.closest('[data-ask-cancel]');
            if (cb) {
                cb.disabled = true;
                call('ask_cancel', form({ id: cb.dataset.askCancel }))
                    .then(d => { toast(d.message, 'success'); refresh(d.ids); return load(ask.lmrId); })
                    .catch(er => { cb.disabled = false; toast(er.message, 'danger'); });
                return;
            }
            if (!e.target.closest('#paAskPickBox')) { drop.hidden = true; find.setAttribute('aria-expanded', 'false'); }
        });
        find.addEventListener('focus', renderDrop);
        find.addEventListener('input', renderDrop);
        find.addEventListener('keydown', e => { if (e.key === 'Escape' && !drop.hidden) { e.stopPropagation(); drop.hidden = true; } });
        $id('paAskForm').addEventListener('submit', e => {
            e.preventDefault();
            errs();
            if (!ask || sendBtn.disabled) {
                if (ask && !ask.stage) $id('paAskStageErr').textContent = 'Choose a signature.';
                if (ask && !ask.user) $id('paAskUserErr').textContent = 'Choose who signs it.';
                return;
            }
            // Naka-assign na ang hakbang na ito sa iba (Settings / department head): kumpirmahin muna
            const stg = ask.data.stages.find(x => x.key === ask.stage) || {};
            const others = (stg.assigned_ids || []).length && !(stg.assigned_ids || []).includes(ask.user.id);
            const go = others
                ? (window.itsmConfirm
                    ? itsmConfirm({ title: stg.label + ' is already assigned', variant: 'warning', confirmText: 'Ask ' + ask.user.name + ' anyway',
                        message: stg.label + ' is already assigned to the ' + stg.assigned_as + ':', items: stg.assigned,
                        }).then(ok => ok)
                    : Promise.resolve(confirm(stg.label + ' is already assigned to ' + stg.assigned.join(', ') + '. Ask ' + ask.user.name + ' anyway?')))
                : Promise.resolve(true);
            go.then(ok => { if (ok) send(); });
        });
        function send() {
            const spin = sendBtn.querySelector('.spinner-border');
            sendBtn.disabled = true; spin.classList.remove('d-none');
            call('ask', form({ lmr_id: ask.lmrId, stage: ask.stage, user_id: ask.user.id, note: $id('paAskNote').value.trim() }))
                .then(d => { toast(d.message, 'success'); refresh(d.ids); bsK.hide(); })
                .catch(er => {
                    const f = (er.data && er.data.errors) || {};
                    if (f.stage) $id('paAskStageErr').textContent = f.stage;
                    if (f.user) $id('paAskUserErr').textContent = f.user;
                    if (!f.stage && !f.user) toast(er.message, 'danger');
                })
                .finally(() => { spin.classList.add('d-none'); sendBtn.disabled = !(ask && ask.stage && ask.user); });
        }
    }

    // =====================================================================
    //  2. SETTINGS (admin): Approvers + Signature placement
    // =====================================================================
    const sModal = $id('purchSettingsModal');
    const apPane = sModal && sModal.querySelector('.ps-pane[data-pane="pa_approvers"]');
    if (!apPane) return;
    let st = null, loading = null;
    const userById = id => (st.users || []).find(u => u.id === id);
    const initials = n => String(n || '').split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase();

    function load(force) {
        if (st && !force) return Promise.resolve(st);
        if (loading) return loading;
        ORDER.forEach(k => { apPane.querySelector(`[data-la-chosen="${k}"]`).innerHTML = '<div class="la-empty"><span class="spinner-border spinner-border-sm"></span>Loading…</div>'; });
        loading = call('state').then(d => { st = d; ORDER.forEach(renderChosen); renderDepts(); return d; })
            .catch(e => { toast(e.message, 'danger'); throw e; })
            .finally(() => { loading = null; });
        return loading;
    }
    function offNote() {
        const off = !(st && st.approvers.approve.length);
        $id('paOff').hidden = !off;
        const w = $id('paNavWarn');
        if (w) w.classList.toggle('d-none', !off);
    }

    // ---------- Approvers ----------
    function personHtml(u, on, tag) {
        return `<${tag} class="la-person${on ? ' on' : ''}" data-id="${u.id}"${tag === 'button' ? ` type="button" role="option" aria-selected="${on}"` : ''}>` +
            `<span class="la-check" aria-hidden="true"><i class="bi bi-check-lg"></i></span>` +
            `<span class="la-av">${esc(initials(u.name))}</span>` +
            `<span class="la-pn"><b>${esc(u.name)}</b><small>${esc([u.pos, u.dept].filter(Boolean).join(' · '))}</small></span></${tag}>`;
    }
    function renderChosen(stage) {
        const box = apPane.querySelector(`[data-la-chosen="${stage}"]`);
        const ids = st.approvers[stage] || [];
        apPane.querySelector(`[data-la-count="${stage}"]`).textContent = ids.length;
        box.innerHTML = ids.length
            ? ids.map(userById).filter(Boolean).sort((a, b) => a.name.localeCompare(b.name))
                  .map(u => personHtml(u, true, 'button').replace('role="option" ', '')).join('')
            : '<div class="la-empty"><i class="bi bi-person-plus"></i>' + (stage === 'approve' ? 'Required. Search above to add an Approver.' : 'Optional. No one yet.') + '</div>';
        offNote();
    }
    function renderDrop(stage) {
        const list = apPane.querySelector(`[data-la-list="${stage}"]`);
        const inp = list.querySelector('.la-pick-input'), drop = list.querySelector('.la-drop');
        const q = inp.value.trim().toLowerCase();
        const ids = st.approvers[stage] || [];
        const hits = (st.users || []).filter(u => !q || (u.name + ' ' + u.dept + ' ' + u.pos).toLowerCase().includes(q)).slice(0, 60);
        drop.innerHTML = hits.length ? hits.map(u => personHtml(u, ids.includes(u.id), 'button')).join('') : '<div class="la-empty">No user matches “' + esc(inp.value) + '”.</div>';
        drop.hidden = false;
        inp.setAttribute('aria-expanded', 'true');
    }
    function closeDrops(except) {
        apPane.querySelectorAll('.la-drop').forEach(d => {
            if (d === except) return;
            d.hidden = true;
            const i = d.parentNode.querySelector('.la-pick-input');
            if (i) i.setAttribute('aria-expanded', 'false');
        });
    }
    function toggle(stage, id) {
        const ids = st.approvers[stage];
        const on = !ids.includes(id);
        const u = userById(id);
        if (!on && stage === 'approve' && ids.length === 1 && !confirm('Remove the last Approver? Approval turns off and Purchasing can move Pending LMRs without a signature.')) return;
        st.approvers[stage] = on ? ids.concat(id) : ids.filter(x => x !== id);   // ipakita agad
        renderChosen(stage);
        const drop = apPane.querySelector(`[data-la-list="${stage}"] .la-drop`);
        const sync = () => {
            if (drop.hidden) return;
            const b = drop.querySelector(`.la-person[data-id="${id}"]`);
            const now = st.approvers[stage].includes(id);
            if (b) { b.classList.toggle('on', now); b.setAttribute('aria-selected', String(now)); }
        };
        sync();
        call('set_approver', form({ stage, user_id: id, on: on ? 1 : 0 }))
            .then(d => { st.approvers = d.approvers; renderChosen(stage); toast((u ? u.name : 'User') + (on ? ' added to ' : ' removed from ') + st.stages[stage].list + '.', 'success'); })
            .catch(e => {
                st.approvers[stage] = on ? st.approvers[stage].filter(x => x !== id) : st.approvers[stage].concat(id);
                renderChosen(stage);
                sync();
                toast(e.message, 'danger');
            });
    }
    apPane.addEventListener('click', e => {
        const p = e.target.closest('.pa-lists .la-person');
        const list = e.target.closest('[data-la-list]');
        if (p && list && st) { toggle(list.dataset.laList, +p.dataset.id); return; }
        if (!e.target.closest('.la-pick')) closeDrops();
    });
    apPane.querySelectorAll('.pa-lists .la-pick-input').forEach(inp => {
        const stage = inp.closest('[data-la-list]').dataset.laList;
        const drop = inp.parentNode.querySelector('.la-drop');
        inp.addEventListener('focus', () => { closeDrops(drop); if (st) renderDrop(stage); });
        inp.addEventListener('input', () => { if (st) renderDrop(stage); });
        inp.addEventListener('keydown', e => {
            const opts = [...drop.querySelectorAll('.la-person')];
            let i = opts.indexOf(drop.querySelector('.la-person.kb'));
            if (e.key === 'Escape') { if (!drop.hidden) { e.preventDefault(); e.stopPropagation(); closeDrops(); } return; }
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                if (drop.hidden && st) renderDrop(stage);
                i = e.key === 'ArrowDown' ? Math.min(opts.length - 1, i + 1) : Math.max(0, i - 1);
                opts.forEach((o, k) => o.classList.toggle('kb', k === i));
                if (opts[i]) opts[i].scrollIntoView({ block: 'nearest' });
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if (opts[i] && st) toggle(stage, +opts[i].dataset.id);
            }
        });
    });
    document.addEventListener('click', e => { if (!e.target.closest('.pa-lists .la-pick')) closeDrops(); });

    // ---------- Department heads (Checked by) ----------
    // Kaliwa: listahan ng department. Kanan: mga tao ng napiling department (check = head, uncheck = tanggal).
    const hFilter = $id('paHeadFilter'), hDepts = $id('paHeadDepts'), hPick = $id('paHeadPick'), hUsers = $id('paHeadUsers');
    const dKey = v => String(v || '').trim().replace(/\s+/g, ' ').toLowerCase();       // kapareho ng pa_dept_key()
    let hSel = '', hShow = 'all';
    const headOf = key => (st.heads || []).find(h => h.key === key);

    function renderDepts() {
        if (!st || !hDepts) return;
        const heads = st.heads || [];
        const none = heads.filter(h => !h.heads.length).length;
        $id('paHdAll').textContent = heads.length;
        $id('paHdNone').textContent = none;
        const nb = $id('paHeadsNone');
        nb.hidden = !none;
        nb.innerHTML = `<i class="bi bi-exclamation-triangle"></i>${none} department${none === 1 ? '' : 's'} with no head`;
        if (!hSel || !headOf(hSel)) hSel = (heads.find(h => !h.heads.length) || heads[0] || {}).key || '';
        const q = hFilter.value.trim().toLowerCase();
        const rows = heads.filter(h => (hShow === 'all' || !h.heads.length) && (!q || h.name.toLowerCase().includes(q)));
        hDepts.innerHTML = rows.length ? rows.map(h => {
            const n = h.heads.length;
            const who = h.heads.map(id => (userById(id) || {}).name).filter(Boolean).join(', ');
            return `<button type="button" class="pa-hd-dept${h.key === hSel ? ' active' : ''}${n ? '' : ' is-none'}" data-hd-key="${esc(h.key)}" role="option" aria-selected="${h.key === hSel}">` +
                `<span class="pa-hd-dname"><b>${esc(h.name)}</b><small>${n ? esc(who) : 'Checked by is skipped'}</small></span>` +
                `<span class="pa-hd-badge">${n ? n + (n === 1 ? ' head' : ' heads') : 'No head'}</span></button>`;
        }).join('') : `<div class="la-empty">${q ? 'No department matches “' + esc(hFilter.value) + '”.' : 'Every department has a head.'}</div>`;
        renderUsers();
    }

    function renderUsers() {
        const h = hSel && headOf(hSel);
        hPick.disabled = !h;
        if (!h) {
            $id('paHeadTitle').textContent = 'Choose a department';
            $id('paHeadSub').textContent = 'Pick a department on the left to see its people.';
            hUsers.innerHTML = '';
            return;
        }
        $id('paHeadTitle').textContent = h.name;
        $id('paHeadSub').textContent = h.heads.length
            ? 'Checked = department head. Uncheck to remove.'
            : 'No head yet: Checked by is skipped for this department. Check someone to set them.';
        const q = hPick.value.trim().toLowerCase();
        const hit = u => !q || (u.name + ' ' + u.dept + ' ' + u.pos).toLowerCase().includes(q);
        const users = (st.users || []).slice().sort((a, b) => a.name.localeCompare(b.name));
        const heads  = users.filter(u => h.heads.includes(u.id) && hit(u));
        const inDept = users.filter(u => !h.heads.includes(u.id) && dKey(u.dept) === h.key && hit(u));
        const others = q ? users.filter(u => !h.heads.includes(u.id) && dKey(u.dept) !== h.key && hit(u)).slice(0, 40) : [];
        const group = (title, list) => list.length ? `<div class="pa-hd-group">${title}<span>${list.length}</span></div>` + list.map(u => personHtml(u, h.heads.includes(u.id), 'button')).join('') : '';
        const top = hUsers.scrollTop;
        hUsers.innerHTML = (group('Department head', heads) + group('In ' + esc(h.name), inDept) + group('Other departments', others)) ||
            `<div class="la-empty">${q ? 'No one matches “' + esc(hPick.value) + '”.' : 'No active user is in this department.'}</div>`;
        if (!q) hUsers.insertAdjacentHTML('beforeend', '<div class="pa-hd-hint"><i class="bi bi-info-circle"></i>The head is from another department? Search their name above.</div>');
        hUsers.scrollTop = top;
    }

    function toggleHead(id) {
        const h = headOf(hSel);
        if (!h) return;
        const on = !h.heads.includes(id), key = h.key, u = userById(id);
        h.heads = on ? h.heads.concat(id) : h.heads.filter(x => x !== id);     // ipakita agad
        renderDepts();
        call('set_head', form({ department: h.name, user_id: id, on: on ? 1 : 0 }))
            .then(d => { st.heads = d.heads; renderDepts(); toast((u ? u.name : 'User') + (on ? ' is now the head of ' : ' is no longer the head of ') + h.name + '.', 'success'); })
            .catch(e => {
                const x = headOf(key);
                if (x) x.heads = on ? x.heads.filter(v => v !== id) : x.heads.concat(id);
                renderDepts();
                toast(e.message, 'danger');
            });
    }

    if (hDepts) {
        hFilter.addEventListener('input', renderDepts);
        hPick.addEventListener('input', renderUsers);
        apPane.querySelectorAll('[data-hd-show]').forEach(t => t.addEventListener('click', () => {
            hShow = t.dataset.hdShow;
            apPane.querySelectorAll('[data-hd-show]').forEach(x => { x.classList.toggle('active', x === t); x.setAttribute('aria-selected', String(x === t)); });
            renderDepts();
        }));
        hDepts.addEventListener('click', e => {
            const d = e.target.closest('[data-hd-key]');
            if (!d || !st) return;
            hSel = d.dataset.hdKey;
            hPick.value = '';
            hUsers.scrollTop = 0;
            renderDepts();
        });
        hDepts.addEventListener('keydown', e => {
            const n = { ArrowDown: 1, ArrowUp: -1 }[e.key];
            if (!n) return;
            const items = [...hDepts.querySelectorAll('[data-hd-key]')];
            const i = items.findIndex(x => x.dataset.hdKey === hSel);
            const t = items[Math.max(0, Math.min(items.length - 1, i + n))];
            if (!t) return;
            e.preventDefault();
            hSel = t.dataset.hdKey;
            hPick.value = '';
            renderDepts();
            const nt = hDepts.querySelector(`[data-hd-key="${CSS.escape(hSel)}"]`);
            if (nt) { nt.focus(); nt.scrollIntoView({ block: 'nearest' }); }
        });
        hUsers.addEventListener('click', e => {
            const p = e.target.closest('.la-person');
            if (p && st) toggleHead(+p.dataset.id);
        });
    }

    // ---------- Signature placement ----------
    const frame = $id('paMapFrame'), saveMap = $id('paMapSave');
    let mapDirty = false;
    const setDirty = on => { mapDirty = on; saveMap.disabled = !on; };
    function openMap() {
        if (frame.getAttribute('src')) return;
        load().then(d => {
            if (!d.sample) { $id('paMapLoad').innerHTML = 'Create at least one Purchasing LMR first. The form is shown with a sample LMR.'; return; }
            $id('paMapLoad').hidden = false;
            frame.src = 'ticket/includes/print_purch_request.php?map=1&lmr_no=' + encodeURIComponent(d.sample);
        }).catch(() => {});
    }
    frame.addEventListener('load', () => { if (frame.getAttribute('src')) { $id('paMapLoad').hidden = true; setDirty(false); } });
    window.addEventListener('message', e => {
        if (e.origin === location.origin && e.source === frame.contentWindow && e.data && e.data.laMap === 'change') setDirty(true);
    });
    $id('paMapReset').addEventListener('click', () => {
        const w = frame.contentWindow;
        if (w && w.laMapSet && st) { w.laMapSet(st.map_default); setDirty(true); }
    });
    saveMap.addEventListener('click', () => {
        const w = frame.contentWindow;
        if (!w || !w.laMapGet) return;
        const label = saveMap.innerHTML;
        saveMap.disabled = true;
        saveMap.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';
        call('save_map', form({ map: JSON.stringify(w.laMapGet()) }))
            .then(d => { st.map = d.map; setDirty(false); toast('Signature placement saved.', 'success'); })
            .catch(e => { setDirty(true); toast(e.message, 'danger'); })
            .finally(() => { saveMap.innerHTML = label; });
    });

    // ---------- Buksan / isara ----------
    sModal.addEventListener('ps:pane', e => {
        if (e.detail === 'pa_approvers') load().catch(() => {});
        if (e.detail === 'pa_map') openMap();
    });
    sModal.addEventListener('show.bs.modal', () => { load(true).catch(() => {}); });
    sModal.addEventListener('hide.bs.modal', e => {
        if (mapDirty && !confirm('You have not saved the signature placement. Close anyway?')) { e.preventDefault(); e.stopImmediatePropagation(); }
    });
    sModal.addEventListener('hidden.bs.modal', () => {
        closeDrops();
        apPane.querySelectorAll('.la-pick-input, #paHeadFilter, #paHeadPick').forEach(i => { i.value = ''; });
        if (mapDirty) { frame.removeAttribute('src'); frame.src = 'about:blank'; frame.removeAttribute('src'); setDirty(false); }
    });
})();
