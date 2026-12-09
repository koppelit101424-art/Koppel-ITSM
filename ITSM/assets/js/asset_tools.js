/*
 * ============================================================================
 *  ASSET TOOLS  (History timeline, Change status / location, Restore)
 * ============================================================================
 *  ANO ITO : Iisang JS para sa bagong asset management (asset_ledger.php):
 *
 *            1. AssetHistory.load(el, kind, id)
 *               Timeline ng item / desktop / user sa loob ng el.
 *               Kusa rin sa bawat <div data-asset-history="user" data-id="12">.
 *            2. openAssetStatus([item_id, ...])
 *               Pop-up na Change status / location / desktop (asset_modals.php)
 *            3. assetRestore([item_id, ...])   (Archive -> balik sa listahan)
 *            4. Item Details pop-up: status, may hawak, location, History
 *               (tinatawag ng fillItemModal sa inv_js.php: window.assetDetailsFill)
 *            5. Right-click menu: "Change status / location", "History",
 *               "Restore" (Archive view)
 *
 *  GAMIT   : <script src="../assets/js/asset_tools.js"></script>
 *            Kailangan: bootstrap, showToast (toast.js). Optional: jQuery.
 *
 *  DATA    : GET  ?ajax=asset_history&kind=item|desktop|user&id=N
 *            GET  ?ajax=asset_options
 *            POST ?ajax=asset_update, ?ajax=asset_restore
 *
 *  OUTPUT  : Pagka-save: event "inventory:item-updated" { itemId, rowHtml }
 *            (pinapalitan ng inventory_table.js ang row)
 * ============================================================================
 */
(function () {
    'use strict';

    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const toast = (m, t) => (window.showToast ? window.showToast(m, t) : alert(m));

    async function getJson(url, opts) {
        const res = await fetch(url, Object.assign({ credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } }, opts || {}));
        const text = await res.text();
        let data;
        try { data = JSON.parse(text); }
        catch (_) { throw new Error(res.redirected ? 'Your session has expired. Please log in again.' : 'Server error. Please try again.'); }
        if (!res.ok && data && data.message && !data.choices && !data.skipped) throw new Error(data.message);
        return data;
    }
    const post = (url, body) => getJson(url, { method: 'POST', body });

    // =========================================================================
    //  1. HISTORY TIMELINE
    // =========================================================================
    const ICON_TONE = {
        issued: 'blue', borrowed: 'amber', returned: 'green', received: 'green', desktop_assigned: 'blue', desktop_unassigned: 'gray',
        lifecycle: 'red', location: 'indigo', installed: 'indigo', removed: 'gray', archived: 'gray', restored: 'green',
        deleted: 'red', tx_deleted: 'red', audit_found: 'green', audit_missing: 'red', condition: 'amber'
    };

    function renderHistory(el, rows, kind, previous) {
        if (!rows.length) {
            el.innerHTML = '<div class="ah-empty"><i class="bi bi-clock-history"></i>No history yet.</div>';
            return;
        }
        const LIMIT = 8;
        const li = r => {
            const tone = ICON_TONE[r.action] || 'gray';
            const item = (kind === 'user' && r.item)
                ? `<div class="ah-item">${r.item_id ? '<i class="bi bi-box-seam"></i>' : '<i class="bi bi-pc-display"></i>'}${esc(r.item)}</div>` : '';
            return `<li class="ah-row">
                <span class="ah-dot ah-${tone}"><i class="bi bi-${esc(r.icon)}"></i></span>
                <div class="ah-body">
                    <div class="ah-title">${esc(r.title)}</div>
                    ${item}
                    ${r.detail ? `<div class="ah-detail">${esc(r.detail)}</div>` : ''}
                    ${r.note ? `<div class="ah-note">${esc(r.note)}</div>` : ''}
                    <div class="ah-meta">${esc(r.date)}${r.by ? ' · by ' + esc(r.by) : ''}${r.source === 'backfill' ? ' · from old records' : ''}</div>
                </div>
            </li>`;
        };
        const prev = previous ? `<div class="ah-prev"><i class="bi bi-person-badge"></i>Previous holder: <b>${esc(previous.name)}</b> (returned ${esc(previous.date)})</div>` : '';
        el.innerHTML = prev + '<ul class="ah-list">' + rows.slice(0, LIMIT).map(li).join('') + '</ul>'
            + (rows.length > LIMIT ? `<button type="button" class="btn btn-sm btn-link ah-more">Show all ${rows.length}</button>` : '');
        const more = el.querySelector('.ah-more');
        if (more) more.addEventListener('click', () => {
            el.querySelector('.ah-list').innerHTML = rows.map(li).join('');
            more.remove();
        });
    }

    let histSeq = 0;
    async function loadHistory(el, kind, id) {
        if (!el || !id) return;
        const seq = ++histSeq;
        el.dataset.seq = seq;
        el.innerHTML = '<div class="ah-empty"><span class="spinner-border spinner-border-sm me-2"></span>Loading history…</div>';
        try {
            const d = await getJson(`?ajax=asset_history&kind=${encodeURIComponent(kind)}&id=${encodeURIComponent(id)}`);
            if (String(el.dataset.seq) !== String(seq)) return;             // may mas bagong load (‹ ›)
            if (!d.success) throw new Error(d.message || 'Could not load history.');
            renderHistory(el, d.rows || [], kind, d.previous || null);
        } catch (e) {
            if (String(el.dataset.seq) === String(seq)) el.innerHTML = `<div class="ah-empty text-danger">${esc(e.message)}</div>`;
        }
    }
    window.AssetHistory = { load: loadHistory, render: renderHistory };

    const autoLoad = () => document.querySelectorAll('[data-asset-history]:not([data-seq])')
        .forEach(el => loadHistory(el, el.dataset.assetHistory, el.dataset.id));
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', autoLoad); else autoLoad();

    // =========================================================================
    //  2. CHANGE STATUS / LOCATION / DESKTOP
    // =========================================================================
    let options = null;
    async function loadOptions() {
        if (options) return options;
        const d = await getJson('?ajax=asset_options');
        if (!d.success) throw new Error(d.message || 'Could not load options.');
        options = d;
        return d;
    }
    const rowOf = id => {
        const t = window.inventoryTable;
        let found = null;
        if (window.invUnits) window.invUnits({}).forEach(tr => { if (String(tr.dataset.itemId) === String(id)) found = tr; });
        if (!found && t) t.rows().nodes().toArray().forEach(tr => { if (String(tr.dataset.itemId) === String(id)) found = tr; });
        return found;
    };

    let asmIds = [];
    window.openAssetStatus = async function (ids, focus) {
        asmIds = (ids || []).map(Number).filter(Boolean);
        if (!asmIds.length) return;
        const modalEl = document.getElementById('assetStatusModal');
        if (!modalEl) return;
        let opt;
        try { opt = await loadOptions(); } catch (e) { toast(e.message, 'danger'); return; }

        const one = asmIds.length === 1 ? rowOf(asmIds[0]) : null;
        const d = one ? one.dataset : {};
        const KEEP = '<option value="__keep">— Keep as is —</option>';
        const cur = (txt) => txt ? ` (current: ${txt})` : '';

        document.getElementById('asmSub').textContent = one
            ? [d.code, d.name, [d.brand, d.model].filter(Boolean).join(' ')].filter(Boolean).join(' · ')
            : asmIds.length + ' selected items';

        const lifeSel = document.getElementById('asmLife');
        lifeSel.innerHTML = KEEP + Object.entries(opt.lifecycles).map(([k, v]) => `<option value="${esc(k)}">${esc(v)}</option>`).join('');
        const locSel = document.getElementById('asmLoc');
        locSel.innerHTML = KEEP + '<option value="">No location</option>'
            + opt.locations.map(l => `<option value="${l.id}">${esc(l.name)}</option>`).join('');
        const deskSel = document.getElementById('asmDesk');
        const byArea = {};
        opt.desktops.forEach(x => { (byArea[x.area || 'No area'] = byArea[x.area || 'No area'] || []).push(x); });
        deskSel.innerHTML = KEEP + '<option value="">Not in a desktop</option>'
            + Object.keys(byArea).sort().map(a => `<optgroup label="${esc(a)}">`
                + byArea[a].map(x => `<option value="${x.id}">${esc(x.label || ('Desktop #' + x.id))}${x.users ? ' — ' + esc(x.users) : ''}</option>`).join('')
                + '</optgroup>').join('');
        [lifeSel, locSel, deskSel].forEach(s => { s.value = '__keep'; });
        if (one) {
            lifeSel.options[0].textContent = '— Keep as is' + cur(({ repair: 'In Repair', missing: 'Missing', retired: 'Retired', disposed: 'Disposed' })[d.lifecycle] || 'Normal') + ' —';
            locSel.options[0].textContent = '— Keep as is' + cur(d.location || 'none') + ' —';
            deskSel.options[0].textContent = '— Keep as is' + cur(d.desktop || 'none') + ' —';
        }
        document.getElementById('asmNote').value = '';
        document.getElementById('asmSkipped').classList.add('d-none');
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
        const target = { location: locSel, desktop: deskSel }[focus] || lifeSel;
        modalEl.addEventListener('shown.bs.modal', () => target.focus(), { once: true });
    };

    function applyRows(rows) {
        Object.entries(rows || {}).forEach(([id, html]) => {
            document.dispatchEvent(new CustomEvent('inventory:item-updated', { detail: { itemId: id, rowHtml: html } }));
        });
    }

    document.addEventListener('submit', async function (e) {
        if (e.target.id !== 'asmForm') return;
        e.preventDefault();
        const life = document.getElementById('asmLife').value;
        const loc = document.getElementById('asmLoc').value;
        const desk = document.getElementById('asmDesk').value;
        if (life === '__keep' && loc === '__keep' && desk === '__keep') { toast('Nothing to change. Pick a status, location or desktop.', 'warning'); return; }
        const body = new URLSearchParams();
        asmIds.forEach(id => body.append('item_ids[]', id));
        if (life !== '__keep') { body.append('set_lifecycle', '1'); body.append('lifecycle', life); }
        if (loc !== '__keep') { body.append('set_location', '1'); body.append('location_id', loc); }
        if (desk !== '__keep') { body.append('set_desktop', '1'); body.append('desktop_id', desk); }
        body.append('note', document.getElementById('asmNote').value);
        const btn = document.getElementById('asmSave');
        btn.disabled = true;
        try {
            const d = await post('?ajax=asset_update', body);
            applyRows(d.rows);
            const sk = d.skipped || [];
            if (sk.length) {
                const box = document.getElementById('asmSkipped');
                box.innerHTML = '<b>Not changed:</b><ul class="mb-0 ps-3">' + sk.map(s => `<li>${esc(s.label)} — ${esc(s.reason)}</li>`).join('') + '</ul>';
                box.classList.remove('d-none');
                if (d.updated && d.updated.length) toast(d.message, 'warning');
                return;                                       // naiiwang bukas para mabasa
            }
            toast(d.message || 'Saved.', 'success');
            bootstrap.Modal.getOrCreateInstance(document.getElementById('assetStatusModal')).hide();
            document.dispatchEvent(new CustomEvent('asset:updated', { detail: { ids: d.updated || [] } }));
        } catch (err) {
            toast(err.message, 'danger');
        } finally {
            btn.disabled = false;
        }
    });

    // =========================================================================
    //  3. RESTORE (Archive view)
    // =========================================================================
    window.assetRestore = async function (ids) {
        const body = new URLSearchParams();
        (ids || []).forEach(id => body.append('item_ids[]', id));
        try {
            const d = await post('?ajax=asset_restore', body);
            if (!d.success) throw new Error(d.message || 'Nothing restored.');
            if (window.invRemoveUnits) window.invRemoveUnits((d.restored || []).map(String));
            document.dispatchEvent(new CustomEvent('inventory:items-deleted', { detail: { ids: d.restored || [] } }));
            toast(d.message, 'success');
        } catch (e) { toast(e.message, 'danger'); }
    };

    // =========================================================================
    //  4. ITEM DETAILS POP-UP (inv_modal.php): status + History
    // =========================================================================
    const STATE_LABEL = { stock: 'In Stock', deployed: 'Deployed', borrowed: 'Borrowed', installed: 'Installed', consumed: 'Consumed',
                          repair: 'In Repair', missing: 'Missing', retired: 'Retired', disposed: 'Disposed', unknown: 'No record', archived: 'Archived' };
    let detailsItemId = null;
    window.assetDetailsFill = function (tr) {
        const box = document.getElementById('modalAssetStatus');
        if (!box || !tr) return;
        const d = tr.dataset;
        detailsItemId = d.itemId;
        const st = d.state || '';
        const holder = d.holder ? `${esc(d.holder)}${+d.holderN > 1 ? ' +' + (d.holderN - 1) + ' more' : ''}${d.holderSince ? ' <span class="text-muted">since ' + esc(d.holderSince) + '</span>' : ''}` : '<span class="text-muted">—</span>';
        const tracking = d.tracking === 'consumable' ? 'Consumable' : (+d.qty > 1 ? 'Bulk stock' : 'Single unit');
        box.innerHTML = `
            <div class="asd-grid">
                <div><label>Status</label><span class="inv-pill inv-pill-${esc(st)}">${esc(STATE_LABEL[st] || d.status || '—')}</span></div>
                <div><label>With</label><span>${['deployed', 'borrowed'].includes(st) || +d.holderN > 0 ? holder : '<span class="text-muted">—</span>'}</span></div>
                <div><label>Location</label><span>${d.location ? esc(d.location) : '<span class="text-muted">—</span>'}</span></div>
                <div><label>${d.desktop ? 'Installed in' : 'Tracking'}</label><span>${d.desktop ? esc(d.desktop) : esc(tracking)}</span></div>
            </div>`;
        const btn = document.getElementById('modalAssetStatusBtn');
        if (btn) btn.hidden = st === 'archived';
        loadHistory(document.getElementById('modalAssetHistory'), 'item', d.itemId);
    };
    document.addEventListener('click', function (e) {
        if (e.target.closest('#modalAssetStatusBtn') && detailsItemId) {
            bootstrap.Modal.getOrCreateInstance(document.getElementById('itemDetailsModal')).hide();
            window.openAssetStatus([detailsItemId]);
        }
    });
    // Pagka-save habang bukas ang Details: i-refresh ang History
    document.addEventListener('asset:updated', function (e) {
        if (detailsItemId && (e.detail.ids || []).map(String).includes(String(detailsItemId))) {
            const tr = rowOf(detailsItemId);
            if (tr) window.assetDetailsFill(tr);
        }
    });

    // =========================================================================
    //  4b. DESKTOP DETAILS (desktop_modal.php): naka-link na parts + History
    //      Ang "Possible match" ay serial ng item na nakasulat sa specs ng
    //      desktop; HINDI kusang ili-link (pipindutin ang Link).
    // =========================================================================
    let deskId = null;
    window.assetDesktopFill = async function (id) {
        deskId = id;
        loadHistory(document.getElementById('dskAssetHistory'), 'desktop', id);
        const box = document.getElementById('dskAssetParts');
        if (!box) return;
        box.innerHTML = '<span class="text-muted">Loading…</span>';
        try {
            const d = await getJson('?ajax=asset_desktop_parts&desktop_id=' + encodeURIComponent(id));
            if (String(deskId) !== String(id)) return;
            const linked = (d.linked || []).map(r => `<li class="d-flex align-items-center gap-2 py-1">
                    <i class="bi bi-check2-circle text-success"></i><span class="flex-grow-1">${esc(r.label)}</span>
                    <button type="button" class="btn btn-sm btn-link p-0 text-danger" data-asset-unlink="${r.item_id}" data-perm="assets.status">Remove</button></li>`).join('');
            const sugg = (d.suggest || []).map(r => `<li class="d-flex align-items-center gap-2 py-1">
                    <i class="bi bi-question-circle text-warning"></i><span class="flex-grow-1">${esc(r.label)}</span>
                    ${+r.can_link ? `<button type="button" class="btn btn-sm btn-outline-primary py-0" data-asset-link="${r.item_id}" data-perm="assets.status">Link</button>`
                                  : '<span class="text-muted" title="Issued or not a single unit in stock">—</span>'}</li>`).join('');
            box.innerHTML = (linked ? '<ul class="list-unstyled mb-2">' + linked + '</ul>' : '<div class="text-muted mb-2">No parts linked yet. Use “Status / location…” on the Assets page, or Link below.</div>')
                + (sugg ? '<div class="fw-semibold mt-2">Possible matches (serial found in the specs)</div><ul class="list-unstyled mb-0">' + sugg + '</ul>' : '');
        } catch (e) { box.innerHTML = `<span class="text-danger">${esc(e.message)}</span>`; }
    };
    document.addEventListener('click', async function (e) {
        const b = e.target.closest('[data-asset-link], [data-asset-unlink]');
        if (!b || !deskId) return;
        const link = b.hasAttribute('data-asset-link');
        const body = new URLSearchParams();
        body.append('item_ids[]', link ? b.dataset.assetLink : b.dataset.assetUnlink);
        body.append('set_desktop', '1');
        body.append('desktop_id', link ? deskId : '');
        body.append('note', link ? 'Linked from desktop details' : 'Removed from desktop details');
        b.disabled = true;
        try {
            const d = await post('?ajax=asset_update', body);
            if (!d.success) throw new Error((d.skipped && d.skipped[0] && d.skipped[0].reason) || d.message);
            toast(link ? 'Part linked to this desktop.' : 'Part removed from this desktop (back in stock).', 'success');
            window.assetDesktopFill(deskId);
        } catch (err) { toast(err.message, 'danger'); b.disabled = false; }
    });

    // =========================================================================
    //  5. RIGHT-CLICK MENU (context_menu.php)
    // =========================================================================
    let menuRow = null;
    document.addEventListener('contextmenu', function (e) {
        const tr = e.target.closest('#inventoryTable tbody tr');
        if (!tr || !tr.dataset.itemId) return;
        menuRow = tr;
        // pagkatapos ng handler ng inv_js.php (na nagpapakita ng Issue / Borrow ayon sa qty)
        setTimeout(function () {
            const st = tr.dataset.state || '';
            const archived = st === 'archived';
            const blocked = archived || ['repair', 'missing', 'retired', 'disposed'].includes(st);
            const toggle = (id, show) => { const a = document.getElementById(id); if (a) a.style.display = show ? '' : 'none'; };
            toggle('assetStatusLink', !archived);
            toggle('assetRestoreLink', archived);
            toggle('editLink', !archived);
            toggle('copyLink', !archived);
            if (blocked) { toggle('borrowLink', false); toggle('issueLink', false); }
            const del = document.getElementById('deleteLink');
            if (del && window.INV_ASSET_ON) del.innerHTML = archived
                ? '<i class="fas fa-trash text-danger me-1"></i> Delete permanently'
                : '<i class="fas fa-box-archive text-danger me-1"></i> Archive';
        }, 0);
    }, true);
    // capture (true): ang #contextMenu ay may stopPropagation (inv_js.php), kaya
    // hindi aabot sa document ang click kapag bubble; kung hindi ito mauuna,
    // ang href="#" ay umaakyat lang sa itaas ng page
    document.addEventListener('click', function (e) {
        const a = e.target.closest('#assetStatusLink, #assetHistoryLink, #assetRestoreLink');
        if (!a) return;
        e.preventDefault();
        if (!menuRow) return;
        const menu = document.getElementById('contextMenu');
        if (menu) menu.style.display = 'none';
        if (a.id === 'assetStatusLink') window.openAssetStatus([menuRow.dataset.itemId]);
        else if (a.id === 'assetRestoreLink') window.assetRestore([menuRow.dataset.itemId]);
        else menuRow.click();                               // Details pop-up (may History)
    }, true);
})();
