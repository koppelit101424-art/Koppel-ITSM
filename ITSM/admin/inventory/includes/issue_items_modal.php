<?php
/*
 * ============================================================================
 *  ISSUE / BORROW ITEMS MODAL (maraming item sa iisang issuance)
 * ============================================================================
 *  ANO ITO : Pop-up para magbigay ng isa o maraming item sa isang user:
 *              [Issue | Borrow]  Issue To: ____  Date: ____  IT LMR status: ____
 *              Scan / search:  [ code, serial, item, brand... ]  (Enter = idagdag)
 *              #  Item (code · brand model · serial)   Stock  Qty  IT LMR    ✕
 *              Reason of Issuance (Issue lang)  Remarks (additional info)
 *            Issue: kahit sinong aktibong user. Ang IT LMR ng linya ay OPTIONAL
 *            (kusang napipili ang tugma kapag mayroon); walang IT LMR ang user =
 *            naka-disable ang IT LMR at ang "Set IT LMR status". Borrow: walang LMR.
 *            Lahat o wala ang pag-save (crud/issue_items.php).
 *
 *  GAMIT   : <?php include __DIR__ . '/includes/issue_items_modal.php'; ?>
 *            window.openIssueItems('issue' | 'borrow', [itemId, ...])
 *            (right-click Issue / Borrow sa Assets, "Issue selected" sa bulk bar,
 *             "New Issuance" sa Issuance page)
 *
 *  DATA    : GET  ?ajax=issuable_items[&user_id]  (items + IT LMR ng user)
 *            POST ?ajax=issue_items
 *            Users: issuance_user_list() (issuance_helpers.php)
 *
 *  OUTPUT  : Toast. Sa Assets: "inventory:item-updated" bawat item (bagong
 *            stock). Sa Issuance page: refresh ng table (itsmNav.reload).
 *            Event "inventory:issued" { issuance, lines }.
 * ============================================================================
 */
require_once __DIR__ . '/issuance_helpers.php';
require_once __DIR__ . '/../../ticket/includes/lmr_helpers.php';
$iiUsers    = issuance_user_list($conn);
$iiStatuses = array_diff_key(lmr_statuses(), ['rejected' => 1, 'canceled' => 1]);
$iiE = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
?>
<link rel="stylesheet" href="../assets/css/itsm_combo.css">
<script src="../assets/js/itsm_combo.js"></script>
<style>
#issueItemsModal .modal-content { border-radius: .75rem; overflow: hidden; }
#iiForm                       { display: flex; flex-direction: column; flex: 1 1 auto; min-height: 0; }
#issueItemsModal .modal-header, #issueItemsModal .modal-footer { flex-shrink: 0; }
#issueItemsModal .modal-body  { flex: 1 1 auto; min-height: 0; overflow-y: auto; }
#issueItemsModal .section-title { font-size: .75rem; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; color: #1E3A8A; margin-bottom: .6rem; }
#issueItemsModal .form-label  { font-size: .8125rem; font-weight: 500; margin-bottom: .25rem; }
#issueItemsModal .form-control, #issueItemsModal .form-select { font-size: .875rem; }
#issueItemsModal .req::after  { content: " *"; color: #dc3545; }
#issueItemsModal .ii-mode     { display: inline-flex; background: #f1f5f9; border-radius: .6rem; padding: .2rem; gap: .2rem; }
#issueItemsModal .ii-mode input { position: absolute; opacity: 0; pointer-events: none; }
#issueItemsModal .ii-mode label { margin: 0; padding: .4rem .9rem; border-radius: .45rem; font-size: .8125rem; font-weight: 500; color: #475569; cursor: pointer; }
#issueItemsModal .ii-mode input:checked + label { background: #fff; color: #1E3A8A; box-shadow: 0 1px 2px rgba(15,23,42,.12); }
#issueItemsModal .ii-mode input:focus-visible + label { outline: 2px solid #3b82f6; }

/* Scan / search */
#issueItemsModal .ii-find     { position: relative; }
#issueItemsModal .ii-find .bi-upc-scan { position: absolute; left: .75rem; top: 50%; transform: translateY(-50%); color: #64748b; }
#issueItemsModal .ii-find input { padding-left: 2.2rem; }
#issueItemsModal .ii-results  { position: absolute; z-index: 20; left: 0; right: 0; top: calc(100% + 4px); max-height: 280px; overflow-y: auto;
                                background: #fff; border: 1px solid #e2e8f0; border-radius: .6rem; box-shadow: 0 10px 25px rgba(15,23,42,.12); padding: .25rem; }
#issueItemsModal .ii-res      { display: flex; align-items: center; gap: .6rem; width: 100%; border: 0; background: none; text-align: left; padding: .45rem .6rem; border-radius: .45rem; font-size: .8125rem; }
#issueItemsModal .ii-res:hover, #issueItemsModal .ii-res.active { background: #eef2ff; }
#issueItemsModal .ii-res .ii-code { font-family: monospace; color: #1E3A8A; min-width: 6.5rem; }
#issueItemsModal .ii-res .ii-sub  { color: #64748b; }
#issueItemsModal .ii-res .ii-stock { margin-left: auto; white-space: nowrap; color: #475569; }
#issueItemsModal .ii-res[disabled] { opacity: .5; }

/* Lines */
#issueItemsModal .ii-lines-wrap { border: 1px solid #e2e8f0; border-radius: .6rem; overflow: auto; max-height: 360px; }
#issueItemsModal .ii-lines    { width: 100%; margin: 0; font-size: .8125rem; }
#issueItemsModal .ii-lines thead th { position: sticky; top: 0; z-index: 1; background: #f8fafc; font-size: .72rem; text-transform: uppercase; letter-spacing: .03em; color: #475569; padding: .45rem .5rem; border-bottom: 1px solid #e2e8f0; white-space: nowrap; }
#issueItemsModal .ii-lines td { padding: .4rem .5rem; vertical-align: middle; border-bottom: 1px solid #f1f5f9; }
#issueItemsModal .ii-lines td.ii-n { width: 2rem; color: #94a3b8; text-align: center; }
#issueItemsModal .ii-item-name { font-weight: 600; color: #0f172a; }
#issueItemsModal .ii-item-sub  { color: #64748b; font-size: .75rem; }
#issueItemsModal .ii-item-sub code { color: #1E3A8A; }
#issueItemsModal .ii-qty       { width: 5rem; }
#issueItemsModal .ii-lmr       { min-width: 13rem; }
#issueItemsModal .ii-del       { border: 0; background: none; color: #64748b; padding: .2rem .4rem; border-radius: .35rem; }
#issueItemsModal .ii-del:hover { background: #fee2e2; color: #dc2626; }
#issueItemsModal tr.ii-bad td  { background: #fef2f2; }
#issueItemsModal .ii-empty     { padding: 1.5rem; text-align: center; color: #94a3b8; font-size: .875rem; }
#issueItemsModal .ii-msg       { display: block; color: #dc2626; font-size: .72rem; }
</style>

<div class="modal fade" id="issueItemsModal" tabindex="-1" aria-labelledby="iiTitle" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content border-0 shadow-lg">
      <form id="iiForm" autocomplete="off" novalidate>
        <div class="modal-header bg-gradient-primary text-white py-3 px-4">
          <h5 class="modal-title fw-bold" id="iiTitle"><i class="fas fa-file-signature me-2"></i><span>Issue Items</span></h5>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>

        <div class="modal-body px-4 py-3">
          <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <div class="ii-mode" role="radiogroup" aria-label="Issue or borrow">
              <input type="radio" name="action" id="iiModeIssue" value="issued" checked>
              <label for="iiModeIssue"><i class="fas fa-file-signature me-1"></i> Issue</label>
              <input type="radio" name="action" id="iiModeBorrow" value="borrowed">
              <label for="iiModeBorrow"><i class="fas fa-hand-holding me-1"></i> Borrow</label>
            </div>
            <div class="small text-muted" id="iiModeHelp"></div>
          </div>

          <!-- 1. KANINO AT KAILAN -->
          <div class="row g-3 mb-3">
            <div class="col-md-5">
              <label class="form-label req" for="iiUser" id="iiUserLabel">Issue To</label>
              <div class="itsm-combo" id="iiUserCombo">
                <input type="text" id="iiUser" class="form-control" role="combobox" autocomplete="off"
                       aria-autocomplete="list" aria-expanded="false" aria-controls="iiUserList" placeholder="Type a name or department…">
                <input type="hidden" id="iiUserId" name="user_id">
                <ul class="itsm-combo-list" id="iiUserList" role="listbox"></ul>
              </div>
            </div>
            <div class="col-md-3">
              <label class="form-label req" for="iiDate" id="iiDateLabel">Date Issued</label>
              <input type="date" id="iiDate" name="action_date" class="form-control" required>
            </div>
            <div class="col-md-4 ii-issue-only">
              <label class="form-label" for="iiLmrStatus">Set IT LMR status to</label>
              <select id="iiLmrStatus" name="lmr_status" class="form-select">
                <?php foreach ($iiStatuses as $k => $st): ?>
                  <option value="<?= $iiE($k) ?>"<?= $k === 'proceed request' ? ' selected' : '' ?>><?= $iiE($st['label']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>

          <!-- 2. MGA ITEM -->
          <div class="section-title d-flex justify-content-between align-items-center">
            <span><i class="fas fa-boxes-stacked me-1"></i> Items</span>
            <span class="text-muted fw-normal" style="text-transform:none;letter-spacing:0" id="iiCount"></span>
          </div>
          <div class="ii-find mb-2">
            <i class="bi bi-upc-scan" aria-hidden="true"></i>
            <input type="text" id="iiFind" class="form-control" placeholder="Scan or type a code, serial, item or brand — Enter to add"
                   role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="iiResults">
            <div class="ii-results d-none" id="iiResults" role="listbox"></div>
          </div>
          <div class="ii-lines-wrap mb-3">
            <table class="ii-lines table table-sm align-middle" id="iiLines">
              <thead>
                <tr><th>#</th><th>Item</th><th class="text-end">Stock</th><th>Qty</th><th class="ii-issue-only">IT LMR</th><th><span class="visually-hidden">Remove</span></th></tr>
              </thead>
              <tbody></tbody>
            </table>
            <div class="ii-empty" id="iiEmpty">No items yet. Scan or search above to add items.</div>
          </div>

          <div class="ii-issue-only mb-3"><?= issuance_reason_fields('iiReason', true) ?></div>
          <label class="form-label" for="iiRemarks">Remarks <span class="text-muted small">(additional info)</span></label>
          <textarea id="iiRemarks" name="remarks" class="form-control" rows="2" placeholder="Optional. One remark for the whole issuance (shown on the slip)"></textarea>
        </div>

        <div class="modal-footer px-4">
          <span class="me-auto small text-danger" id="iiFooterNote"></span>
          <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-primary" id="iiSave" disabled>
            <i class="fas fa-file-signature me-1"></i> <span id="iiSaveLabel">Issue</span>
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
(function () {
    const modalEl = document.getElementById('issueItemsModal');
    if (!modalEl) return;
    const $ = id => document.getElementById(id);
    const form = $('iiForm'), tbody = $('iiLines').tBodies[0];
    const USERS = <?= json_encode($iiUsers, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const NONE_RE = /^(N\/?A|N\.A\.?|NONE|NULL|NIL|-{1,3}|NO SERIAL)$/i;
    const hasSerial = s => !!(s = String(s || '').trim()) && !NONE_RE.test(s);
    const toast = (m, t) => window.showToast ? window.showToast(m, t) : alert(m);
    const plural = (n, w) => n + ' ' + w + (n === 1 ? '' : 's');
    const today = () => { const d = new Date(); return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10); };

    let ITEMS = [], byId = {}, LMR = [], RES = {}, loadSeq = 0;
    const mode = () => form.elements.action.value === 'borrowed' ? 'borrow' : 'issue';

    async function getJson(url) {
        const res = await fetch(url, { credentials: 'same-origin' });
        const text = await res.text();
        try { return JSON.parse(text); } catch (_) { throw new Error(res.redirected ? 'Session expired. Please log in again.' : 'Server error. Please try again.'); }
    }

    /* Items (at IT LMR ng user kapag may napili) */
    function load(userId) {
        const my = ++loadSeq;
        return getJson('?ajax=issuable_items' + (userId ? '&user_id=' + encodeURIComponent(userId) : '')).then(d => {
            if (my !== loadSeq) return;
            if (!d.success) throw new Error(d.message || 'Could not load items.');
            ITEMS = d.items || []; byId = {}; ITEMS.forEach(i => { byId[i.item_id] = i; });
            LMR = d.lmr || []; RES = d.reserved || {};
            rows().forEach(tr => { const it = byId[tr.dataset.itemId]; if (it) tr._item = it; fillLmr(tr, true); });
            refresh();
        });
    }

    // =====================================================================
    //  USER
    // =====================================================================
    const userCombo = itsmCombo($('iiUserCombo'), {
        source: [], exact: true, stack: true, emptyText: 'No matching user',
        onChange: it => { $('iiUser').classList.remove('is-invalid'); load(it ? it.id : '').catch(e => toast(e.message, 'danger')); }
    });
    function setUsers() {
        const keep = $('iiUserId').value;
        // Lahat ng aktibong user; sa Issue, nakalagay sa ilalim ng pangalan ang IT LMR nila (kung mayroon)
        const list = USERS.map(u => ({ id: u.id, name: u.name, dept: [u.dept, mode() === 'issue' && u.lmr ? 'IT LMR: ' + u.lmr : ''].filter(Boolean).join(' · ') }));
        userCombo.setSource(list);
        if (keep && list.some(u => String(u.id) === keep)) userCombo.set(+keep); else userCombo.clear();
    }

    // =====================================================================
    //  SCAN / SEARCH
    // =====================================================================
    const find = $('iiFind'), results = $('iiResults');
    let hits = [], active = -1;
    function avail(it, lmrId) {
        const r = lmrId && RES[lmrId] ? (RES[lmrId][it.item_id] || 0) : 0;
        return it.qty + r;
    }
    function usedQty(itemId, except) {
        return rows().filter(tr => tr !== except && tr.dataset.itemId === String(itemId)).reduce((n, tr) => n + (+tr.querySelector('.ii-qty').value || 0), 0);
    }
    function search(q) {
        q = q.trim().toLowerCase();
        if (!q) return [];
        const words = q.split(/\s+/);
        const exact = ITEMS.filter(i => i.code.toLowerCase() === q || (hasSerial(i.serial) && i.serial.toLowerCase() === q));
        if (exact.length) return exact;
        return ITEMS.filter(i => {
            const hay = [i.code, i.serial, i.name, i.group, i.brand, i.model, i.type].join(' ').toLowerCase();
            return words.every(w => hay.includes(w));
        }).slice(0, 30);
    }
    function showResults() {
        hits = search(find.value);
        active = hits.length ? 0 : -1;
        if (!find.value.trim()) { results.classList.add('d-none'); find.setAttribute('aria-expanded', 'false'); return; }
        results.innerHTML = hits.length ? hits.map((i, k) => {
            const left = i.qty - usedQty(i.item_id);
            const res  = i.reserved ? ` <span class="text-success">+${i.reserved} reserved</span>` : '';
            return `<button type="button" class="ii-res${k === 0 ? ' active' : ''}" data-k="${k}" role="option">
                <span class="ii-code">${esc(i.code)}</span>
                <span><b>${esc(i.name)}</b> <span class="ii-sub">${esc([i.brand, i.model].filter(Boolean).join(' '))}${hasSerial(i.serial) ? ' · SN ' + esc(i.serial) : ''}</span></span>
                <span class="ii-stock">${left > 0 ? left + ' in stock' : 'none left'}${res}</span></button>`;
        }).join('') : '<div class="ii-empty py-2">No item in stock matches.</div>';
        results.classList.remove('d-none');
        find.setAttribute('aria-expanded', 'true');
    }
    function pickHit(k) {
        const it = hits[k];
        if (!it) return;
        addLine(it);
        find.value = '';
        results.classList.add('d-none');
        find.focus();
    }
    find.addEventListener('input', showResults);
    find.addEventListener('focus', () => find.value && showResults());
    find.addEventListener('blur', () => setTimeout(() => results.classList.add('d-none'), 150));
    find.addEventListener('keydown', e => {
        if (e.key === 'Enter') { e.preventDefault(); if (hits.length) pickHit(active < 0 ? 0 : active); else if (find.value.trim()) toast('No item in stock matches "' + find.value.trim() + '".', 'warning'); return; }
        if (!hits.length) return;
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            active = (active + (e.key === 'ArrowDown' ? 1 : -1) + hits.length) % hits.length;
            results.querySelectorAll('.ii-res').forEach((b, k) => b.classList.toggle('active', k === active));
            results.querySelector('.ii-res.active')?.scrollIntoView({ block: 'nearest' });
        } else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); results.classList.add('d-none'); }
    });
    results.addEventListener('mousedown', e => { const b = e.target.closest('.ii-res'); if (b) { e.preventDefault(); pickHit(+b.dataset.k); } });

    // =====================================================================
    //  LINES
    // =====================================================================
    const rows = () => Array.from(tbody.rows);

    function addLine(it, qty) {
        const serial = hasSerial(it.serial);
        const same = rows().find(tr => tr.dataset.itemId === String(it.item_id));
        if (same) {
            if (serial) { toast(it.code + ' is already in the list.', 'warning'); return; }
            const q = same.querySelector('.ii-qty'); q.value = (+q.value || 0) + 1; refresh(); q.focus();
            return;
        }
        const tr = document.createElement('tr');
        tr.dataset.itemId = it.item_id;
        tr._item = it;
        tr.innerHTML = `
            <td class="ii-n"></td>
            <td><div class="ii-item-name">${esc(it.name)}${it.group && it.group.toLowerCase() !== it.name.toLowerCase() ? ' <span class="badge text-bg-light">' + esc(it.group) + '</span>' : ''}</div>
                <div class="ii-item-sub"><code>${esc(it.code)}</code> · ${esc([it.brand, it.model].filter(Boolean).join(' ') || '—')}${serial ? ' · SN ' + esc(it.serial) : ''}</div>
                ${it.prev ? `<div class="ii-item-sub text-muted"><i class="bi bi-clock-history me-1"></i>Last with ${esc(it.prev)}</div>` : ''}
                <span class="ii-msg"></span></td>
            <td class="text-end ii-stock"></td>
            <td><input type="number" class="form-control form-control-sm ii-qty" min="1" value="${qty || 1}" aria-label="Quantity"${serial ? ' readonly' : ''}></td>
            <td class="ii-issue-only"><select class="form-select form-select-sm ii-lmr" aria-label="IT LMR"></select></td>
            <td class="text-end"><button type="button" class="ii-del" title="Remove" aria-label="Remove"><i class="bi bi-x-lg"></i></button></td>`;
        tbody.appendChild(tr);
        fillLmr(tr, false);
        refresh();
    }

    /*
     * IT LMR ng linya: tugmang item muna (pangalan ng item o group), lalo na
     * kung may reserba sa item na ito, at hindi pa nagamit sa ibang linya.
     */
    function fillLmr(tr, keep) {
        const sel = tr.querySelector('.ii-lmr');
        if (!sel) return;
        const it = tr._item || {};
        const prev = keep ? sel.value : '';
        const names = [it.name, it.group].filter(Boolean).map(s => s.trim().toLowerCase());
        const score = l => (names.includes(String(l.item).trim().toLowerCase()) ? 2 : 0) + (RES[l.id] && RES[l.id][it.item_id] ? 1 : 0);
        const list = LMR.slice().sort((a, b) => score(b) - score(a) || a.id - b.id);
        // Optional: walang IT LMR ang user -> naka-disable
        sel.disabled = !LMR.length;
        sel.innerHTML = '<option value="">' + (LMR.length ? 'No IT LMR (optional)' : ($('iiUserId').value ? 'No IT LMR' : 'Choose the user first')) + '</option>'
            + list.map(l => `<option value="${l.id}">${esc(l.lmr_no)} · ${esc(l.item)}${l.description ? ' (' + esc(l.description) + ')' : ''} — ${l.remaining} to issue${score(l) >= 2 ? ' ✓' : ''}</option>`).join('');
        if (prev && list.some(l => String(l.id) === prev)) { sel.value = prev; return; }
        // kusang pili: pinakamagandang tugma na hindi pa ginagamit ng ibang linya
        const usedBy = {};
        rows().forEach(r => { if (r !== tr) { const v = r.querySelector('.ii-lmr')?.value; if (v) usedBy[v] = (usedBy[v] || 0) + 1; } });
        const best = list.find(l => score(l) >= 2 && (usedBy[l.id] || 0) < l.remaining) || (list.length === 1 ? list[0] : null);
        sel.value = best ? String(best.id) : '';
    }

    function refresh() {
        const issue = mode() === 'issue';
        let bad = 0, units = 0;
        rows().forEach((tr, k) => {
            tr.cells[0].textContent = k + 1;
            const it = tr._item || {};
            const lmrId = issue ? tr.querySelector('.ii-lmr').value : '';
            const cap = avail(it, lmrId) - usedQty(it.item_id, tr);
            const q = tr.querySelector('.ii-qty');
            q.max = Math.max(cap, 1);
            const n = +q.value || 0;
            units += n;
            tr.querySelector('.ii-stock').innerHTML = esc(it.qty) + (lmrId && RES[lmrId] && RES[lmrId][it.item_id] ? ` <span class="text-success small">+${RES[lmrId][it.item_id]}</span>` : '');
            let msg = '';
            if (n < 1) msg = 'Quantity must be at least 1.';
            else if (n > cap) msg = cap > 0 ? 'Only ' + cap + ' left.' : 'No stock left' + (it.reserved && issue ? ' (reserved for an IT LMR — choose it)' : '') + '.';
            tr.querySelector('.ii-msg').textContent = msg;
            tr.classList.toggle('ii-bad', !!msg);
            q.classList.toggle('is-invalid', n < 1 || n > cap);
            if (msg) bad++;
        });
        const n = rows().length;
        $('iiEmpty').classList.toggle('d-none', n > 0);
        $('iiCount').textContent = n ? plural(n, 'item') + ' · ' + plural(units, 'unit') : '';
        const word = issue ? 'Issue' : 'Borrow';
        $('iiSaveLabel').textContent = n ? `${word} ${plural(n, 'item')}` : word;
        const noReason = issue && !form.querySelector('input[name="reason"]:checked');
        $('iiSave').disabled = !n || bad > 0 || !$('iiUserId').value || noReason;
        // "Set IT LMR status to": para lang kapag may IT LMR na naka-link sa kahit isang linya
        const anyLmr = issue && rows().some(tr => tr.querySelector('.ii-lmr').value);
        $('iiLmrStatus').disabled = !anyLmr;
        $('iiLmrStatus').title = anyLmr ? '' : (LMR.length ? 'Choose an IT LMR on an item first' : 'This user has no pending IT LMR');
        $('iiFooterNote').textContent = !$('iiUserId').value && n ? 'Choose who receives the items.' : (bad ? 'Check the highlighted items.' : (n && noReason ? 'Choose the reason of issuance.' : ''));
    }
    tbody.addEventListener('input', refresh);
    tbody.addEventListener('change', refresh);
    tbody.addEventListener('click', e => { if (e.target.closest('.ii-del')) { e.target.closest('tr').remove(); refresh(); } });
    tbody.addEventListener('keydown', e => { if (e.key === 'Enter' && e.target.matches('input')) { e.preventDefault(); find.focus(); } });

    // =====================================================================
    //  ISSUE / BORROW
    // =====================================================================
    function setMode(m) {
        const issue = m === 'issue';
        form.elements.action.value = issue ? 'issued' : 'borrowed';
        $('iiTitle').querySelector('span').textContent = issue ? 'Issue Items' : 'Borrow Items';
        $('iiTitle').querySelector('i').className = 'fas ' + (issue ? 'fa-file-signature' : 'fa-hand-holding') + ' me-2';
        $('iiSave').querySelector('i').className = 'fas ' + (issue ? 'fa-file-signature' : 'fa-hand-holding') + ' me-1';
        $('iiUserLabel').textContent = issue ? 'Issue To' : 'Borrowed By';
        $('iiDateLabel').textContent = issue ? 'Date Issued' : 'Date Borrowed';
        $('iiModeHelp').textContent = issue
            ? 'Any active user. Linking an item to the user\'s pending IT LMR is optional.'
            : 'Any active user; no IT LMR needed. Items are expected back.';
        modalEl.querySelectorAll('.ii-issue-only').forEach(x => x.classList.toggle('d-none', !issue));
        // Reason: Issue lang (naka-disable = hindi ipinapadala at hindi required)
        form.querySelectorAll('input[name="reason"]').forEach(r => { r.disabled = !issue; });
        setUsers();
        if (!$('iiUserId').value) { LMR = []; RES = {}; rows().forEach(tr => fillLmr(tr, false)); }
        refresh();
    }
    form.querySelectorAll('input[name="reason"]').forEach(r => r.addEventListener('change', refresh));
    form.querySelectorAll('input[name="action"]').forEach(r => r.addEventListener('change', () => setMode(r.value === 'borrowed' ? 'borrow' : 'issue')));

    /*
     * window.openIssueItems(mode, itemIds)
     *   mode    - 'issue' | 'borrow'
     *   itemIds - mga item_id na idadagdag agad (hal. napili sa Assets)
     */
    window.openIssueItems = function (m, itemIds) {
        form.reset();
        tbody.innerHTML = '';
        $('iiUserId').value = '';
        userCombo.clear();
        $('iiDate').value = today();
        LMR = []; RES = {};
        setMode(m === 'borrow' ? 'borrow' : 'issue');
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
        load('').then(() => {
            const skipped = [];
            (itemIds || []).forEach(id => {
                const it = byId[id];
                if (it) addLine(it); else skipped.push(id);
            });
            if (skipped.length) toast(plural(skipped.length, 'selected item') + ' skipped: no stock left.', 'warning');
            refresh();
        }).catch(e => toast(e.message, 'danger'));
    };
    modalEl.addEventListener('shown.bs.modal', () => $('iiUser').focus());

    // =====================================================================
    //  SAVE: POST ?ajax=issue_items
    // =====================================================================
    form.addEventListener('submit', async e => {
        e.preventDefault();
        refresh();
        if (!$('iiUserId').value) { $('iiUser').classList.add('is-invalid'); $('iiUser').focus(); return; }
        if ($('iiSave').disabled) return;
        const fd = new FormData(form);
        const issue = mode() === 'issue';
        rows().forEach((tr, k) => {
            fd.append(`lines[${k}][item_id]`, tr.dataset.itemId);
            fd.append(`lines[${k}][quantity]`, tr.querySelector('.ii-qty').value);
            if (issue) fd.append(`lines[${k}][lmr_request_id]`, tr.querySelector('.ii-lmr').value);
        });
        if (!issue) fd.delete('lmr_status');
        const btn = $('iiSave'); const icon = btn.querySelector('i'); const oldIcon = icon.className;
        btn.disabled = true; icon.className = 'spinner-border spinner-border-sm me-1';
        try {
            const res = await fetch('?ajax=issue_items', { method: 'POST', body: fd, credentials: 'same-origin' });
            const text = await res.text();
            let d; try { d = JSON.parse(text); } catch (_) { throw new Error(res.redirected ? 'Session expired. Please log in again.' : 'Server error. Please check the Issuance list.'); }
            if (!d.success) {
                if (Number.isInteger(d.line) && rows()[d.line]) { rows()[d.line].classList.add('ii-bad'); rows()[d.line].querySelector('.ii-msg').textContent = d.message.replace(/^Line \d+: /, ''); }
                toast(d.message || 'Could not save.', 'danger');
                return;
            }
            toast(d.message, 'success');
            bootstrap.Modal.getOrCreateInstance(modalEl).hide();
            document.dispatchEvent(new CustomEvent('inventory:issued', { detail: d }));
            // Assets: bagong stock ng bawat item; Issuance page: buuin ulit ang listahan
            if (document.getElementById('transactionTable')) {
                if (window.itsmNav) window.itsmNav.reload(); else setTimeout(() => location.reload(), 600);
            } else {
                (d.lines || []).forEach(l => {
                    const detail = { itemId: l.item_id, rowHtml: l.item_row_html, handled: false };
                    document.dispatchEvent(new CustomEvent('inventory:item-updated', { detail }));
                });
            }
        } catch (err) {
            toast(err.message, 'danger');
        } finally {
            icon.className = oldIcon;
            refresh();
        }
    });
})();
</script>
