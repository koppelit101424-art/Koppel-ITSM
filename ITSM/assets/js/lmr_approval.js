/*
 * ============================================================================
 *  IT LMR - APPROVE / SIGN + SETTINGS
 * ============================================================================
 *  ANO ITO : 1. Approve (Pre-approver) / Sign (IT Supervisor): pop-up na may
 *               buod ng LMR, piliin ang signature, silip sa form, tapos AJAX.
 *               Ang buong LMR No. ang ina-approve (lahat ng item nito).
 *            2. Settings (admin):
 *                 Approvers  -> hanap na may checkbox sa kaliwa ng pangalan;
 *                               save agad bawat pindot
 *                 Signature placement -> drag & drop sa mismong form (iframe,
 *                               assets/js/lmr_sig_map.js), tapos Save
 *  GAMIT   : ticket/requests.php (pagkatapos ng lmr_requests.js)
 *  DATA    : ?ajax=lmr_approval (state, rows, approve, set_approver, save_map)
 *            window.lmrTable, window.lmrUpsertRows, window.LMR (sigPage, sampleLmr)
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    'use strict';
    const API = '?ajax=lmr_approval';
    const cfg = window.LMR || {};
    const toast = (msg, type) => (window.showToast ? showToast(msg, type) : console.log(msg));
    const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const $id = id => document.getElementById(id);

    function call(action, body) {
        const opt = body
            ? { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' } }
            : { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } };
        return fetch(API + '&action=' + action, opt).then(async r => {
            let d;
            try { d = JSON.parse(await r.text()); } catch (_) { throw new Error('Your session may have expired. Please reload the page.'); }
            if (!r.ok || d.success === false) { const e = new Error(d.message || 'Something went wrong. Please try again.'); e.data = d; throw e; }
            return d;
        });
    }
    const form = obj => { const f = new FormData(); Object.keys(obj).forEach(k => f.append(k, obj[k])); return f; };
    const upsert = rows => { if (rows && rows.length && window.lmrUpsertRows) window.lmrUpsertRows(rows); };

    // =====================================================================
    //  1. DETAILS: APPROVE / SIGN o REJECT (iisang pop-up)
    // =====================================================================
    const aModal = $id('laApproveModal');
    if (aModal) {
        const bsA = bootstrap.Modal.getOrCreateInstance(aModal);
        const fEl = $id('laApproveForm'), btn = $id('laApproveBtn'), err = $id('laApproveErr');
        const rejBtn = $id('laRejectBtn'), cancelBtn = $id('laCancelBtn'), rTxt = $id('laRejReason');
        let cur = null, sigId = 0, mode = 'sign';                    // mode: sign | reject

        const rowsOf = lmr => (window.lmrTable ? window.lmrTable.rows().nodes().toArray() : []).filter(tr => tr.dataset.lmrNo === lmr);
        const dataOf = tr => { try { return JSON.parse(tr.dataset.request); } catch (_) { return {}; } };
        const signLabel = () => cur && cur.stage === 'sup' ? '<i class="bi bi-pen me-1"></i>Sign and approve' : '<i class="bi bi-check2 me-1"></i>Approve';
        const showErr = m => { err.textContent = m; err.classList.remove('d-none'); };

        // Signature over printed name: switch + pangalan (default buong pangalan), silip sa "On the form"
        const nm = (() => {
            const sw = $id('laShowName'), inp = $id('laPrintName'), fld = $id('laNameField'), rst = $id('laNameReset'), out = $id('laPaperName');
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
            $id('laSigs').querySelectorAll('.la-sig-opt').forEach(o => {
                const on = +o.dataset.id === id;
                o.classList.toggle('active', on);
                o.setAttribute('aria-checked', String(on));
                o.tabIndex = on ? 0 : -1;
            });
            const img = $id('laPaperImg');
            img.src = url || '';
            img.hidden = !url;
            if (mode === 'sign') btn.disabled = !id;
        }

        // Palit: pirma (Approve / Sign) <-> Reject (may reason)
        function setMode(m) {
            mode = m;
            const rej = m === 'reject';
            $id('laSignPart').hidden = rej;
            $id('laRejPart').hidden = !rej;
            rejBtn.hidden = rej;
            cancelBtn.innerHTML = rej ? '<i class="bi bi-arrow-left me-1"></i>Back' : 'Cancel';
            if (rej) cancelBtn.removeAttribute('data-bs-dismiss'); else cancelBtn.setAttribute('data-bs-dismiss', 'modal');
            btn.className = 'btn px-4 ' + (rej ? 'btn-danger' : 'btn-primary');
            btn.innerHTML = rej ? '<i class="bi bi-x-lg me-1"></i>Reject LMR' : signLabel();
            btn.disabled = rej ? false : !sigId;
            err.classList.add('d-none');
            rTxt.classList.remove('is-invalid');
            if (rej) setTimeout(() => rTxt.focus(), 50);
        }
        rejBtn.addEventListener('click', () => setMode('reject'));
        cancelBtn.addEventListener('click', () => { if (mode === 'reject') setMode('sign'); });
        rTxt.addEventListener('input', () => rTxt.classList.remove('is-invalid'));

        function open(tr) {
            const lmr = tr.dataset.lmrNo, stage = tr.dataset.approval;
            if (!stage) return;
            cur = { lmr, stage };
            const items = rowsOf(lmr).map(dataOf);
            const d0 = items[0] || {};
            const sup = stage === 'sup';
            $id('laApproveTitle').textContent = lmr;
            aModal.querySelectorAll('[data-la-step]').forEach(s => {
                s.classList.toggle('done', sup && s.dataset.laStep === 'pre');
                s.classList.toggle('now', s.dataset.laStep === stage);
            });
            $id('laSum').innerHTML =
                `<div class="la-sum-top"><span class="la-sum-lmr">${esc(lmr)}</span><span>${esc(d0.requestor || '')}${d0.department ? ' · ' + esc(d0.department) : ''}</span></div>` +
                `<ul class="la-sum-items">${items.map(d => `<li><span>${esc(d.item)}${d.description ? `<small>${esc(d.description)}</small>` : ''}</span><b>${esc(d.quantity)} ${esc(d.uom || '')}</b></li>`).join('')}</ul>` +
                (d0.date_needed ? `<div class="la-sum-need">Needed ${esc(d0.date_needed)}${d0.remarks ? ' · ' + esc(d0.remarks) : ''}</div>` : '');
            const pre = tr.querySelector('.la-done');
            $id('laPrevSign').classList.toggle('d-none', !(sup && pre));
            $id('laPrevSign').innerHTML = sup && pre ? '<i class="bi bi-check2-circle"></i>' + esc(pre.dataset.text || pre.textContent.trim()) : '';
            $id('laPaperBox').textContent = sup ? 'CHECKED BY:' : 'PREPARED BY:';
            rTxt.value = '';
            nm.reset();
            $id('laSigs').innerHTML = '<div class="la-sigs-load"><span class="spinner-border spinner-border-sm"></span>Loading your signatures…</div>';
            $id('laNoSig').classList.add('d-none');
            $id('laAddSig').href = cfg.sigPage || '#';
            sigId = 0;
            setMode('sign');
            pickSig(0, '');
            bsA.show();

            call('state').then(st => {
                if (!cur || cur.lmr !== lmr) return;
                const sigs = st.sigs || [];
                $id('laNoSig').classList.toggle('d-none', !!sigs.length);
                $id('laSigs').innerHTML = sigs.map(s =>
                    `<button type="button" class="la-sig-opt" role="radio" aria-checked="false" data-id="${s.id}" data-url="${esc(s.url)}" title="${esc(s.label || 'Signature')}">` +
                    `<img src="${esc(s.url)}" alt="${esc(s.label || 'Signature')}"><span>${esc(s.label || 'Signature')}${s.preset ? ' <em>Default</em>' : ''}</span></button>`).join('');
                if (sigs.length) pickSig(sigs[0].id, sigs[0].url);
            }).catch(e => { $id('laSigs').innerHTML = ''; showErr(e.message); });
        }

        document.addEventListener('click', e => {
            const b = e.target.closest('.la-btn');
            if (b) { e.preventDefault(); e.stopPropagation(); open(b.closest('tr')); return; }
            const o = e.target.closest('.la-sig-opt');
            if (o) pickSig(+o.dataset.id, o.dataset.url);
        });
        $id('laSigs').addEventListener('keydown', e => {
            const opts = [...$id('laSigs').querySelectorAll('.la-sig-opt')];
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
            if (cur && mode === 'sign' && aModal.classList.contains('show') && !sigId) {
                const tr = rowsOf(cur.lmr)[0];
                if (tr) { cur = null; open(tr); }
            }
        });

        fEl.addEventListener('submit', e => {
            e.preventDefault();
            if (!cur || btn.disabled) return;
            let req;
            if (mode === 'reject') {
                const reason = rTxt.value.trim();
                if (!reason) { rTxt.classList.add('is-invalid'); showErr('Write the reason for rejecting.'); rTxt.focus(); return; }
                req = call('reject', form({ lmr_no: cur.lmr, reason }));
            } else {
                if (!sigId) return;
                req = call('approve', form(Object.assign({ lmr_no: cur.lmr, stage: cur.stage, sig_id: sigId }, nm.data())));
            }
            const label = btn.innerHTML;
            btn.disabled = rejBtn.disabled = cancelBtn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>' + (mode === 'reject' ? 'Rejecting…' : 'Signing…');
            err.classList.add('d-none');
            req.then(d => { bsA.hide(); upsert(d.rows); toast(d.message, 'success'); })
               .catch(ex => { showErr(ex.message); if (ex.data && ex.data.rows) upsert(ex.data.rows); })
               .finally(() => {
                   btn.innerHTML = label;
                   rejBtn.disabled = cancelBtn.disabled = false;
                   btn.disabled = mode === 'sign' ? !sigId : false;
               });
        });
        aModal.addEventListener('hidden.bs.modal', () => { cur = null; setMode('sign'); });
    }

    // =====================================================================
    //  2. SETTINGS (admin)
    // =====================================================================
    const sModal = $id('laSettingsModal'), sBtn = $id('laSettingsBtn');
    if (!sModal || !sBtn) return;
    const bsS = bootstrap.Modal.getOrCreateInstance(sModal);
    let st = null, changed = false;
    const userById = id => (st.users || []).find(u => u.id === id);
    const initials = n => String(n || '').split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase();

    // ---------- Approvers ----------
    function personHtml(u, on, tag) {
        return `<${tag} class="la-person${on ? ' on' : ''}" data-id="${u.id}"${tag === 'button' ? ` type="button" role="option" aria-selected="${on}"` : ''}>` +
            `<span class="la-check" aria-hidden="true"><i class="bi bi-check-lg"></i></span>` +
            `<span class="la-av">${esc(initials(u.name))}</span>` +
            `<span class="la-pn"><b>${esc(u.name)}</b><small>${esc([u.pos, u.dept].filter(Boolean).join(' · '))}</small></span></${tag}>`;
    }
    function renderChosen(stage) {
        const box = sModal.querySelector(`[data-la-chosen="${stage}"]`);
        const ids = st.approvers[stage] || [];
        sModal.querySelector(`[data-la-count="${stage}"]`).textContent = ids.length;
        box.innerHTML = ids.length
            ? ids.map(userById).filter(Boolean).sort((a, b) => a.name.localeCompare(b.name))
                  .map(u => personHtml(u, true, 'button').replace('role="option" ', '')).join('')
            : '<div class="la-empty"><i class="bi bi-person-plus"></i>No one yet. Search above to add.</div>';
    }
    function renderDrop(stage) {
        const list = sModal.querySelector(`[data-la-list="${stage}"]`);
        const inp = list.querySelector('.la-pick-input'), drop = list.querySelector('.la-drop');
        const q = inp.value.trim().toLowerCase();
        const ids = st.approvers[stage] || [];
        const hits = (st.users || []).filter(u => !q || (u.name + ' ' + u.dept + ' ' + u.pos).toLowerCase().includes(q)).slice(0, 60);
        drop.innerHTML = hits.length ? hits.map(u => personHtml(u, ids.includes(u.id), 'button')).join('') : '<div class="la-empty">No user matches “' + esc(inp.value) + '”.</div>';
        drop.hidden = false;
        inp.setAttribute('aria-expanded', 'true');
    }
    function closeDrops(except) {
        sModal.querySelectorAll('.la-drop').forEach(d => {
            if (d === except) return;
            d.hidden = true;
            const i = d.parentNode.querySelector('.la-pick-input');
            if (i) i.setAttribute('aria-expanded', 'false');
        });
    }
    function toggle(stage, id, el) {
        const ids = st.approvers[stage];
        const on = !ids.includes(id);
        // optimistic: ipakita agad
        st.approvers[stage] = on ? ids.concat(id) : ids.filter(x => x !== id);
        renderChosen(stage);
        const drop = sModal.querySelector(`[data-la-list="${stage}"] .la-drop`);
        if (!drop.hidden) {
            const b = drop.querySelector(`.la-person[data-id="${id}"]`);
            if (b) { b.classList.toggle('on', on); b.setAttribute('aria-selected', String(on)); }
        }
        call('set_approver', form({ stage, user_id: id, on: on ? 1 : 0 }))
            .then(d => { st.approvers = d.approvers; changed = true; renderChosen(stage); toast(d.message, 'success'); })
            .catch(e => {
                st.approvers[stage] = on ? st.approvers[stage].filter(x => x !== id) : st.approvers[stage].concat(id);
                renderChosen(stage);
                if (!drop.hidden) renderDrop(stage);
                toast(e.message, 'danger');
            });
    }
    sModal.addEventListener('click', e => {
        const p = e.target.closest('.la-person');
        const list = e.target.closest('[data-la-list]');
        if (p && list) { toggle(list.dataset.laList, +p.dataset.id, p); return; }
        if (!e.target.closest('.la-pick')) closeDrops();
    });
    sModal.querySelectorAll('.la-pick-input').forEach(inp => {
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
                if (drop.hidden) renderDrop(stage);
                i = e.key === 'ArrowDown' ? Math.min(opts.length - 1, i + 1) : Math.max(0, i - 1);
                opts.forEach((o, k) => o.classList.toggle('kb', k === i));
                if (opts[i]) opts[i].scrollIntoView({ block: 'nearest' });
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if (opts[i]) toggle(stage, +opts[i].dataset.id, opts[i]);
            }
        });
    });

    // ---------- Tabs ng settings ----------
    const frame = $id('laMapFrame'), saveMap = $id('laMapSave');
    let mapDirty = false;
    function showPane(k) {
        sModal.querySelectorAll('[data-la-set]').forEach(b => { b.classList.toggle('active', b.dataset.laSet === k); b.setAttribute('aria-selected', String(b.dataset.laSet === k)); });
        sModal.querySelectorAll('[data-la-pane]').forEach(p => { p.hidden = p.dataset.laPane !== k; });
        if (k === 'map' && !frame.getAttribute('src')) {
            if (!cfg.sampleLmr) { $id('laMapLoad').innerHTML = 'Create at least one IT LMR first. The form is shown with a sample LMR.'; return; }
            $id('laMapLoad').hidden = false;
            frame.src = '?page=ticket/print/print_request&map=1&lmr_no=' + encodeURIComponent(cfg.sampleLmr);
        }
    }
    sModal.querySelectorAll('[data-la-set]').forEach(b => b.addEventListener('click', () => showPane(b.dataset.laSet)));

    // ---------- Signature placement ----------
    const setDirty = on => { mapDirty = on; saveMap.disabled = !on; };
    frame.addEventListener('load', () => { $id('laMapLoad').hidden = true; setDirty(false); });
    window.addEventListener('message', e => {
        if (e.origin === location.origin && e.source === frame.contentWindow && e.data && e.data.laMap === 'change') setDirty(true);
    });
    $id('laMapReset').addEventListener('click', () => {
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
            .then(d => { st.map = d.map; setDirty(false); toast(d.message, 'success'); })
            .catch(e => { setDirty(true); toast(e.message, 'danger'); })
            .finally(() => { saveMap.innerHTML = label; });
    });

    // ---------- Age & archive ----------
    const archForm = $id('laArchForm'), archIn = $id('laArchDays'), archSave = $id('laArchSave'), archErr = $id('laArchErr');
    const archShowErr = m => { archErr.textContent = m || ''; archErr.classList.toggle('d-none', !m); archIn.classList.toggle('is-invalid', !!m); };
    archIn.addEventListener('input', () => { archShowErr(''); archSave.disabled = archIn.value === '' || +archIn.value === +cfg.archiveDays; });
    archForm.addEventListener('submit', e => {
        e.preventDefault();
        const n = Number(archIn.value);
        if (!Number.isInteger(n) || n < 1 || n > 365) { archShowErr('Enter a whole number from 1 to 365.'); archIn.focus(); return; }
        const label = archSave.innerHTML;
        archSave.disabled = true;
        archSave.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';
        call('save_archive', form({ days: String(n) }))
            .then(d => {
                cfg.archiveDays = d.days;
                if (window.lmrSetArchiveDays) window.lmrSetArchiveDays(d.days);   // lipat agad ng rows sa tamang tab
                if (d.rows && d.rows.length) upsert(d.rows);                       // Pending -> Closed (From Pending)
                toast(d.message, 'success');
                archSave.innerHTML = label;
            })
            .catch(err => { archShowErr(err.message); archSave.disabled = false; archSave.innerHTML = label; });
    });

    // ---------- Buksan / isara ----------
    sBtn.addEventListener('click', () => {
        changed = false;
        showPane('approvers');
        archIn.value = cfg.archiveDays || 30; archSave.disabled = true; archShowErr('');
        ['pre', 'sup'].forEach(k => { sModal.querySelector(`[data-la-chosen="${k}"]`).innerHTML = '<div class="la-empty"><span class="spinner-border spinner-border-sm"></span>Loading…</div>'; });
        bsS.show();
        call('state').then(d => { st = d; renderChosen('pre'); renderChosen('sup'); })
            .catch(e => toast(e.message, 'danger'));
    });
    sModal.addEventListener('hide.bs.modal', e => {
        if (mapDirty && !confirm('You have not saved the signature placement. Close anyway?')) { e.preventDefault(); return; }
    });
    sModal.addEventListener('hidden.bs.modal', () => {
        closeDrops();
        sModal.querySelectorAll('.la-pick-input').forEach(i => { i.value = ''; });
        if (mapDirty) { frame.src = 'about:blank'; frame.removeAttribute('src'); setDirty(false); }   // balik sa naka-save sa susunod
        if (changed) call('rows').then(d => upsert(d.rows)).catch(() => {});  // tamang Approve / Waiting sa rows
    });
})();
