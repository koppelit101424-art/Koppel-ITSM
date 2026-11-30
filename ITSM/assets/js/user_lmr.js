/*
 * ============================================================================
 *  IT LMR - END USER: Create / Edit pop-up
 * ============================================================================
 *  ANO ITO : Galaw ng Create LMR at Edit pop-up sa user portal
 *            (user/ticket/requests.php):
 *              - listahan ng items sa kaliwa, form ng napili sa kanan
 *              - Item: suggestion ng pangalan mula sa Assets (walang stock)
 *              - Remove ng item na may laman = may confirm pop-up
 *              - Edit: lahat ng item ng LMR; ang hindi na Pending ay naka-lock
 *              - Save -> POST ?ajax=save_lmr, tapos reload na may toast
 *
 *  GAMIT   : <script src="../assets/js/itsm_combo.js"></script>
 *            <script src="../assets/js/user_lmr.js"></script>
 *            window.ULMR = { nextLmr, ticketRef, openCreate, openEdit, assetItems }
 *            Mga button: [data-ulmr="create"], [data-ulmr-edit="<request_id>"]
 *
 *  DATA    : data-ulmr (JSON) ng bawat <tr> sa #requestsTable
 *
 *  OUTPUT  : Walang return; pop-up + toast.
 * ============================================================================
 */
(function () {
    const cfg      = window.ULMR || {};
    const modalEl  = document.getElementById('lmrFormModal');
    if (!modalEl) return;
    const modal    = bootstrap.Modal.getOrCreateInstance(modalEl);
    const form     = document.getElementById('lmrForm');
    const itemsBox = document.getElementById('lmrItems');
    const itemList = document.getElementById('lmrItemList');
    const itemTpl  = document.getElementById('lmrItemTemplate');
    const saveBtn  = form.querySelector('.lmr-save-btn');
    const errorsBox = form.querySelector('.lmr-form-errors');
    let busy = false;
    let seq  = 0;

    const toast = (m, t, o) => window.showToast ? showToast(m, t, o) : alert(m);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const panels  = () => Array.from(itemsBox.querySelectorAll('.lmr-item'));
    const fieldOf = (p, f) => p.querySelector('[data-field="' + f + '"]');
    const rowData = tr => { try { return JSON.parse(tr.dataset.ulmr); } catch (_) { return null; } };
    const allRows = () => {
        const t = window.jQuery && jQuery.fn.dataTable && jQuery.fn.dataTable.isDataTable('#requestsTable')
            ? jQuery('#requestsTable').DataTable().rows().nodes().toArray()
            : Array.from(document.querySelectorAll('#requestsTable tbody tr'));
        return t.map(rowData).filter(Boolean);
    };

    /* ---------- Listahan sa kaliwa ---------- */
    function renderList() {
        itemList.innerHTML = '';
        panels().forEach((p, i) => {
            const name = fieldOf(p, 'item').value.trim();
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'lmr-item-tab' + (p.classList.contains('active') ? ' active' : '') + (p.classList.contains('has-error') ? ' has-error' : '');
            btn.setAttribute('role', 'tab');
            btn.setAttribute('aria-selected', p.classList.contains('active'));
            btn.dataset.panel = p.id;
            btn.innerHTML =
                '<span class="lmr-item-tab-no">' + (i + 1) + '</span>' +
                '<span class="lmr-item-tab-body">' +
                  '<span class="lmr-item-tab-name' + (name ? '' : ' is-empty') + '">' + esc(name || 'New item') + '</span>' +
                  '<span class="lmr-item-tab-meta">' + esc((fieldOf(p, 'quantity').value || '—') + ' ' + fieldOf(p, 'uom').value.trim()) +
                    ' · ' + esc(p.dataset.statusLabel || 'Pending') + (p.dataset.locked ? ' · <i class="bi bi-lock"></i>' : '') + '</span>' +
                '</span>' +
                (p.classList.contains('has-error') ? '<i class="bi bi-exclamation-circle-fill text-danger ms-auto"></i>' : '');
            itemList.appendChild(btn);
            p.querySelector('.lmr-item-no').textContent = 'Item #' + (i + 1);
        });
        form.querySelector('.lmr-items-count').textContent = panels().length;
    }

    function showItem(p, focus) {
        if (!p) return;
        panels().forEach(x => x.classList.toggle('active', x === p));
        renderList();
        if (focus && !p.dataset.locked) fieldOf(p, 'item').focus();
    }

    /* ---------- Isang item (d = laman sa Edit) ---------- */
    function addItem(d) {
        const p = itemTpl.content.firstElementChild.cloneNode(true);
        const idx = seq++;
        p.id = 'ulmrItem' + idx;
        p.querySelectorAll('[data-field]').forEach(el => {
            el.name = 'items[' + idx + '][' + el.dataset.field + ']';
            el.id = 'ulmrItem' + idx + '_' + el.dataset.field;
            const lbl = el.closest('[class*="col"]') && el.closest('[class*="col"]').querySelector('.form-label');
            if (lbl) lbl.htmlFor = el.id;
        });
        if (d) {
            const set = (f, v) => { const el = fieldOf(p, f); if (el && v != null) el.value = v; };
            set('request_id', d.id); set('item', d.item); set('description', d.description); set('quantity', d.quantity);
            set('uom', d.uom); set('date_needed', d.date_needed); set('remarks', d.remarks);
            p.dataset.statusLabel = d.status_label || 'Pending';
            p.querySelector('.lmr-item-status').value = d.status_label || 'Pending';
            p.querySelector('.lmr-remove-item').remove();          // dating item: hindi tinatanggal dito
            // Naproseso na (hindi Pending): basa lang; hindi isasama sa save
            if (d.status !== 'pending') {
                p.dataset.locked = '1';
                p.querySelector('.lmr-item-lock').classList.remove('d-none');
                p.querySelectorAll('input, textarea, select').forEach(el => { el.disabled = true; });
            }
        }
        // Item: suggestion ng pangalan (walang stock)
        const combo = p.querySelector('.lmr-item-combo');
        combo.querySelector('.itsm-combo-list').id = 'ulmrSug' + idx;
        fieldOf(p, 'item').setAttribute('aria-controls', 'ulmrSug' + idx);
        if (window.itsmCombo) itsmCombo(combo, { source: cfg.assetItems || [], free: true, emptyText: 'Not in the list — you can still type it' });
        itemsBox.appendChild(p);
        return p;
    }

    form.querySelector('.lmr-add-item').addEventListener('click', () => {
        const prev = panels().find(x => x.classList.contains('active'));
        const p = addItem();
        if (prev && !prev.dataset.locked) fieldOf(p, 'date_needed').value = fieldOf(prev, 'date_needed').value;
        showItem(p, true);
    });
    itemList.addEventListener('click', e => {
        const tab = e.target.closest('.lmr-item-tab');
        if (tab) showItem(document.getElementById(tab.dataset.panel), false);
    });

    /* ---------- Remove (may confirm kapag may laman) ---------- */
    function hasInput(p) {
        const v = f => (fieldOf(p, f).value || '').trim();
        return v('item') || v('description') || v('remarks') || (v('quantity') && v('quantity') !== '1')
            || (v('uom') && v('uom').toLowerCase() !== 'pc');
    }
    function removeItem(p) {
        const i = panels().indexOf(p);
        p.remove();
        showItem(panels()[Math.max(0, i - 1)], false);
    }
    itemsBox.addEventListener('click', e => {
        const btn = e.target.closest('.lmr-remove-item');
        if (!btn || panels().length <= 1) return;
        const p = btn.closest('.lmr-item');
        if (!hasInput(p) || !window.itsmConfirm) { removeItem(p); return; }
        const name = fieldOf(p, 'item').value.trim();
        itsmConfirm({
            title: 'Remove item #' + (panels().indexOf(p) + 1) + '?',
            message: 'This item already has details typed in. Removing it will discard what you entered.',
            items: [(name || 'Unnamed item') + ' (' + fieldOf(p, 'quantity').value + ' ' + fieldOf(p, 'uom').value.trim() + ')'],
            note: 'Nothing is saved until you click Submit.',
            confirmText: 'Remove item', variant: 'danger',
            onConfirm: () => { removeItem(p); }
        });
    });
    itemsBox.addEventListener('input', e => {
        const p = e.target.closest('.lmr-item');
        if (e.target.checkValidity()) e.target.classList.remove('is-invalid');
        if (p && p.classList.contains('has-error') && Array.from(p.querySelectorAll('[required]')).every(x => x.disabled || x.checkValidity())) {
            p.classList.remove('has-error');
        }
        if (e.target.matches('[data-field="item"], [data-field="quantity"], [data-field="uom"]')) renderList();
    });
    itemsBox.addEventListener('itsm:combo-pick', renderList);

    /* ---------- Check bago i-save ---------- */
    function showErrors(list) {
        if (!list || !list.length) { errorsBox.classList.add('d-none'); errorsBox.innerHTML = ''; return; }
        const ul = document.createElement('ul');
        list.forEach(t => { const li = document.createElement('li'); li.textContent = t; ul.appendChild(li); });
        errorsBox.innerHTML = '<div class="fw-semibold mb-1"><i class="fas fa-circle-exclamation me-1"></i>Please fix the following:</div>';
        errorsBox.appendChild(ul);
        errorsBox.classList.remove('d-none');
    }
    function validate() {
        const errs = [];
        let first = null;
        panels().forEach((p, i) => {
            if (p.dataset.locked) return;
            const bad = Array.from(p.querySelectorAll('[required]')).filter(el => !el.checkValidity());
            p.classList.toggle('has-error', bad.length > 0);
            bad.forEach(el => el.classList.add('is-invalid'));
            if (bad.length) {
                const name = fieldOf(p, 'item').value.trim();
                errs.push('Item #' + (i + 1) + (name ? ' (' + name + ')' : '') + ': please complete the required fields.');
                first = first || { p, el: bad[0] };
            }
        });
        if (first) { showItem(first.p, false); first.el.focus(); first.el.reportValidity(); }
        else renderList();
        showErrors(errs);
        return !errs.length;
    }

    /* ---------- Buksan ---------- */
    function open(mode, d) {
        d = d || {};
        form.reset();
        showErrors(null);
        itemsBox.innerHTML = '';
        seq = 0;
        modalEl.dataset.mode = mode;
        form.elements.mode.value = mode;
        form.elements.request_id.value = mode === 'edit' ? d.id : '';
        document.getElementById('lmrFormTitle').innerHTML = mode === 'edit'
            ? '<i class="bi bi-pencil-square me-2"></i>Edit LMR ' + esc(d.lmr_no)
            : '<i class="bi bi-cart-plus me-2"></i>Create LMR';
        document.getElementById('lmrNo').value = mode === 'edit' ? d.lmr_no : (cfg.nextLmr || '') + ' (auto)';
        document.getElementById('lmrTicket').value = d.ticket || '';
        saveBtn.textContent = mode === 'edit' ? 'Save changes' : 'Submit LMR';

        let start = null;
        if (mode === 'edit') {
            const group = allRows().filter(x => x.lmr_no === d.lmr_no && x.mine).sort((a, b) => a.id - b.id);
            (group.length ? group : [d]).forEach(x => { const p = addItem(x); if (x.id === d.id) start = p; });
            // Ticket: hindi na mababago kapag wala nang Pending
            document.getElementById('lmrTicket').readOnly = !group.some(x => x.status === 'pending');
        } else {
            document.getElementById('lmrTicket').readOnly = false;
            start = addItem();
        }
        showItem(start || panels()[0], false);
        modal.show();
    }

    // Para sa Details pop-up (user_lmr_table.js): window.ulmrOpen('edit', data)
    window.ulmrOpen = open;

    modalEl.addEventListener('shown.bs.modal', () => {
        const p = panels().find(x => x.classList.contains('active'));
        if (p && !p.dataset.locked) fieldOf(p, 'item').focus();
    });
    modalEl.addEventListener('hide.bs.modal', e => { if (busy) e.preventDefault(); });

    /* ---------- Save ---------- */
    form.addEventListener('submit', e => {
        e.preventDefault();
        if (busy || !validate()) return;
        busy = true;
        window.itsmBusy && itsmBusy(saveBtn, true);
        fetch('?ajax=save_lmr', { method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(async res => {
                let data;
                try { data = JSON.parse(await res.text()); }
                catch (_) { throw new Error(res.redirected ? 'Your session has expired. Please log in again.' : 'Unexpected server response. Please try again.'); }
                if (!res.ok || !data.success) { const err = new Error(data.message || 'Could not save.'); err.data = data; throw err; }
                return data;
            })
            .then(data => {
                busy = false;
                modal.hide();
                // Toast sa susunod na page, tapos i-reload ang listahan
                toast(data.message, 'success', { persist: true });
                setTimeout(() => window.itsmNav ? itsmNav.go('?page=ticket/requests') : location.replace('?page=ticket/requests'), 300);
            })
            .catch(err => {
                busy = false;
                showErrors(err.data && err.data.errors ? err.data.errors : [err.message]);
                toast(err.message, 'danger');
            })
            .finally(() => { window.itsmBusy && itsmBusy(saveBtn, false); });
    });

    /* ---------- Mga button ----------
       (capture: may onclick="event.stopPropagation()" ang Action cell) */
    document.addEventListener('click', e => {
        if (e.target.closest('[data-ulmr="create"]')) {
            e.preventDefault();
            open('create', { ticket: cfg.ticketRef || '' });
            return;
        }
        const ed = e.target.closest('[data-ulmr-edit]');
        if (ed) {
            e.preventDefault();
            const tr = ed.closest('tr');
            const d = tr ? rowData(tr) : null;
            if (d) open('edit', d);
        }
    }, true);

    // Lumang link: ?create=1 / ?edit=ID
    const start = () => {
        if (cfg.openCreate) open('create', { ticket: cfg.ticketRef || '' });
        else if (cfg.openEdit) {
            const d = allRows().find(x => x.id === cfg.openEdit);
            if (d && d.mine && d.status === 'pending') open('edit', d);
            else toast('That LMR cannot be edited (not yours, or no longer Pending).', 'warning');
        }
        if (cfg.openCreate || cfg.openEdit) {
            const q = new URLSearchParams(location.search);
            ['create', 'edit', 'ticket_id'].forEach(k => q.delete(k));
            history.replaceState(null, '', location.pathname + '?' + q.toString());
        }
    };
    if (document.readyState === 'complete') setTimeout(start, 0);
    else window.addEventListener('load', () => setTimeout(start, 0));
})();
