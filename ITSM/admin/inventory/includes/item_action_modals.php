<?php
/*
 * ============================================================================
 *  ITEM ACTION MODALS  (Edit / Borrow / Issue)
 * ============================================================================
 *  ANO ITO : Mga pop-up (Bootstrap modal) para sa Edit, Borrow at Issue ng
 *            isang item. AJAX ang pag-save, kaya walang reload ng page.
 *              #editItemModal  -> Edit Item
 *              #handOutModal   -> Borrow o Issue (iisang form; "mode" lang
 *                                 ang pinagkaiba: title, button, petsa)
 *
 *  GAMIT   : <?php include __DIR__ . '/includes/item_action_modals.php'; ?>
 *            (kailangan ang $conn). Buksan gamit ang JavaScript:
 *              openItemAction('edit',   5);
 *              openItemAction('borrow', 5);
 *              openItemAction('issue',  5);
 *            Kusa ring bumubukas kapag may ?edit_item=5, ?borrow_item=5 o
 *            ?issue_item=5 sa URL (mula sa mga lumang link).
 *
 *  DATA    : Pagbukas: GET  ?ajax=get_item&item_id=   (pinakabagong detalye)
 *            Pag-save: POST ?ajax=update_item | borrow_item | issue_item
 *            Mga pagpipilian: item_type, item_condition_tb, aktibong user_tb
 *
 *  OUTPUT  : Pagka-save: toast, sarado ang modal, at event na
 *            "inventory:item-updated" { itemId, rowHtml } para palitan ng
 *            table ang row (assets/js/inventory_table.js). Kapag walang
 *            table na sumalo (hal. lumang page), nire-reload ang page.
 * ============================================================================
 */

$iamTypes = $conn->query('SELECT type_id, type_name FROM item_type ORDER BY type_name ASC');
$iamConditions = $conn->query('SELECT condition_id, condition_name FROM item_condition_tb ORDER BY condition_id ASC');
$iamUsers = $conn->query("SELECT u.user_id, u.fullname, u.department, u.area
                          FROM user_tb u WHERE u.is_active = 1 ORDER BY u.fullname ASC");
$iamE = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
// Mga group (Edit > Group): ilipat ang item sa group / gawing mag-isa
require_once __DIR__ . '/item_groups.php';
require_once __DIR__ . '/issuance_helpers.php';      // issuance_reason_fields()
$iamGroups = item_group_list($conn);
require_once __DIR__ . '/../../ticket/includes/lmr_helpers.php';
// Mga LMR No ng bawat user (siya ang requestor) na Pending pa at HINDI consumable
// (hal. ink). Sa Issue, sila lang ang lalabas sa "Issue To", kasama ang LMR No.
$iamPendingLmr = [];
$iamLmrRes = $conn->query("SELECT user_id, lmr_no, item FROM request_tb
                           WHERE LOWER(TRIM(status)) = 'pending' ORDER BY lmr_no");
while ($iamLmrRes && $r = $iamLmrRes->fetch_assoc()) {
    if (lmr_is_consumable($conn, $r['item'])) continue;
    $iamPendingLmr[(int) $r['user_id']][(string) $r['lmr_no']] = true;
}
// Status na puwedeng piliin pagka-Issue (walang Rejected / Canceled: ibinabalik nila ang stock)
$iamLmrStatuses = array_diff_key(lmr_statuses(), ['rejected' => 1, 'canceled' => 1]);
// Ikalawang linya sa "Issue To" / "Borrowed By": department (hal. "Sucat Warehouse"), o area kung wala
$iamPlace = static function (array $u): string {
    foreach (['department', 'area'] as $k) {
        $v = trim((string) ($u[$k] ?? ''));
        if ($v !== '' && strtoupper($v) !== 'N/A') return $v;
    }
    return '';
};
// Listahan para sa "Issue To" / "Borrowed By" (assets/js/itsm_combo.js).
// May lumang pangalan na hindi UTF-8 (hal. "ñ"): i-convert para hindi pumalya ang json_encode
$iamUserList = [];
while ($iamUsers && $u = $iamUsers->fetch_assoc()) {
    foreach ($u as $k => $v) {
        if (is_string($v) && $v !== '' && !mb_check_encoding($v, 'UTF-8')) $u[$k] = mb_convert_encoding($v, 'UTF-8', 'Windows-1252');
    }
    $iamUserList[] = ['id' => (int) $u['user_id'], 'name' => (string) $u['fullname'],
                      'dept' => $iamPlace($u), 'lmr' => implode(', ', array_keys($iamPendingLmr[(int) $u['user_id']] ?? []))];
}
?>

<!-- "Issue To" / "Borrowed By": text input na may suggestion dropdown -->
<link rel="stylesheet" href="../assets/css/itsm_combo.css">
<script src="../assets/js/itsm_combo.js"></script>

<style>
/* ------------------------------------------------------------------------
   ITEM ACTION MODALS - itsura (kapareho ng Add Item modal)
   ------------------------------------------------------------------------ */
.iam-modal .modal-content   { border-radius: .75rem; overflow: visible; }
.iam-modal .modal-header    { border-top-left-radius: .75rem; border-top-right-radius: .75rem; }
.iam-modal .section-title   { font-size: .75rem; font-weight: 600; letter-spacing: .04em;
                              text-transform: uppercase; color: #1E3A8A; margin-bottom: .75rem; }
.iam-modal .form-label      { font-size: .8125rem; font-weight: 500; margin-bottom: .25rem; }
.iam-modal .form-control,
.iam-modal .form-select     { font-size: .875rem; }
.iam-modal .req::after      { content: " *"; color: #dc3545; }
.iam-item-card              { background: #eef2ff; border: 1px dashed #1E3A8A; }
.iam-item-code              { font-family: monospace; letter-spacing: .06em; color: #1E3A8A; }
.iam-stock                  { font-size: .8125rem; }
.iam-loading                { min-height: 12rem; }
/* Link status ng IT LMR (Issue lang): click -> IT LMR page, naka-glow ang row */
.iam-lmr-no                 { font-family: monospace; font-weight: 700; letter-spacing: .04em; color: #166534; }
</style>

<!--
  ============================================================================
   EDIT ITEM MODAL
  ============================================================================
-->
<div class="modal fade iam-modal" id="editItemModal" tabindex="-1" aria-labelledby="editItemTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content border-0 shadow-lg">
      <form id="editItemForm" autocomplete="off" novalidate>
        <input type="hidden" name="item_id">

        <div class="modal-header bg-gradient-primary text-white py-3 px-4">
          <h5 class="modal-title fw-bold" id="editItemTitle"><i class="fas fa-edit me-2"></i>Edit Item</h5>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>

        <div class="modal-body px-4 py-3">
          <div class="iam-loading d-flex align-items-center justify-content-center">
            <div class="spinner-border text-primary" role="status"><span class="visually-hidden">Loading...</span></div>
          </div>

          <div class="iam-fields d-none">
            <!-- ============ 1. ITEM DETAILS ============ -->
            <div class="section-title"><i class="fas fa-tag me-1"></i> Item Details</div>
            <div class="row g-3 mb-4">
              <div class="col-md-4">
                <label class="form-label" for="editItemCode">Item Code</label>
                <input type="text" id="editItemCode" name="item_code" class="form-control iam-item-code">
              </div>
              <div class="col-md-4">
                <label class="form-label req" for="editItemType">Item Type</label>
                <select id="editItemType" name="type_id" class="form-select" required>
                  <option value="">Select type</option>
                  <?php while ($iamTypes && $t = $iamTypes->fetch_assoc()): ?>
                    <option value="<?= (int) $t['type_id'] ?>"><?= $iamE($t['type_name']) ?></option>
                  <?php endwhile; ?>
                </select>
              </div>
              <div class="col-md-4">
                <label class="form-label req" for="editItemCondition">Condition</label>
                <select id="editItemCondition" name="condition" class="form-select" required>
                  <option value="">Select condition</option>
                  <?php while ($iamConditions && $c = $iamConditions->fetch_assoc()): ?>
                    <option value="<?= (int) $c['condition_id'] ?>"><?= $iamE($c['condition_name']) ?></option>
                  <?php endwhile; ?>
                </select>
              </div>
              <?php if (item_groups_ready($conn)): ?>
              <!--
                GROUP: kung saang group kasama ang item (hal. Keyboard · 12 units).
                Kapag naka-group, ang Item name at Item Type ay sa group (naka-lock).
                crud/edit_item.php: group_id = '' (mag-isa) | 'new' | <id>
              -->
              <div class="col-12">
                <label class="form-label" for="editItemGroup">Group</label>
                <select id="editItemGroup" name="group_id" class="form-select">
                  <option value="">— No group (single item) —</option>
                  <option value="new">+ New group from this item's name</option>
                  <?php foreach ($iamGroups as $g): ?>
                    <option value="<?= (int) $g['group_id'] ?>" data-name="<?= $iamE($g['group_name']) ?>" data-type="<?= (int) $g['type_id'] ?>">
                      <?= $iamE($g['group_name']) ?> · <?= $iamE($g['type_name']) ?> (<?= (int) $g['units'] ?> unit<?= (int) $g['units'] === 1 ? '' : 's' ?>)
                    </option>
                  <?php endforeach; ?>
                </select>
                <div class="form-text" id="editItemGroupHint"></div>
              </div>
              <?php endif; ?>
              <div class="col-md-4">
                <label class="form-label req" for="editItemName">Item</label>
                <input type="text" id="editItemName" name="name" class="form-control" required>
              </div>
              <div class="col-md-4">
                <label class="form-label req" for="editItemBrand">Brand</label>
                <input type="text" id="editItemBrand" name="brand" class="form-control" required>
              </div>
              <div class="col-md-4">
                <label class="form-label req" for="editItemModel">Model</label>
                <input type="text" id="editItemModel" name="model" class="form-control" required>
              </div>
              <div class="col-md-6">
                <label class="form-label" for="editItemSerial">Serial Number</label>
                <input type="text" id="editItemSerial" name="serial_number" class="form-control" placeholder="Leave blank if none (saved as N/A)">
              </div>
            </div>

            <!-- ============ 2. SPECIFICATIONS (Laptop / System Unit / Tablet, o may dati nang specs) ============ -->
            <div id="editItemSpecs" class="d-none">
              <div class="section-title"><i class="fas fa-microchip me-1"></i> Specifications</div>
              <div class="row g-3 mb-4">
                <div class="col-md-3"><label class="form-label" for="editItemCpu">CPU</label>
                  <input type="text" id="editItemCpu" name="cpu" class="form-control"></div>
                <div class="col-md-3"><label class="form-label" for="editItemRam">RAM</label>
                  <input type="text" id="editItemRam" name="ram" class="form-control"></div>
                <div class="col-md-3"><label class="form-label" for="editItemRom">Storage (ROM)</label>
                  <input type="text" id="editItemRom" name="rom" class="form-control"></div>
                <div class="col-md-3"><label class="form-label" for="editItemBoard">Motherboard</label>
                  <input type="text" id="editItemBoard" name="motherboard" class="form-control"></div>
                <div class="col-md-3"><label class="form-label" for="editItemComp">Computer Name</label>
                  <input type="text" id="editItemComp" name="comp_name" class="form-control"></div>
                <div class="col-md-3"><label class="form-label" for="editItemOs">Operating System</label>
                  <input type="text" id="editItemOs" name="os" class="form-control"></div>
                <div class="col-md-3"><label class="form-label" for="editItemKey">OS Key</label>
                  <input type="text" id="editItemKey" name="key" class="form-control"></div>
                <div class="col-md-3"><label class="form-label" for="editItemAv">Antivirus</label>
                  <input type="text" id="editItemAv" name="antivirus" class="form-control"></div>
              </div>
            </div>

            <!-- ============ 3. RECEIVING ============ -->
            <div class="section-title"><i class="fas fa-boxes-stacked me-1"></i> Receiving</div>
            <div class="row g-3">
              <div class="col-md-4">
                <label class="form-label req" for="editItemQty">Quantity</label>
                <input type="number" id="editItemQty" name="quantity" class="form-control" min="0" step="1" required>
              </div>
              <div class="col-md-4">
                <label class="form-label req" for="editItemDate">Date Received</label>
                <input type="date" id="editItemDate" name="date_received" class="form-control" required>
              </div>
              <div class="col-md-4">
                <label class="form-label" for="editItemPurchased">Date Purchased</label>
                <input type="date" id="editItemPurchased" name="date_purchased" class="form-control" max="<?= date('Y-m-d') ?>">
              </div>
              <div class="col-12">
                <label class="form-label" for="editItemDesc">Description / Notes</label>
                <textarea id="editItemDesc" name="description" class="form-control" rows="3"></textarea>
              </div>
            </div>
          </div>
        </div>

        <div class="modal-footer px-4">
          <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-primary iam-submit" disabled>
            <i class="fas fa-save me-1"></i> Update Item
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<!--
  ============================================================================
   BORROW / ISSUE MODAL  (iisang form; ang "mode" ang nagpapalit ng itsura)
  ============================================================================
-->
<div class="modal fade iam-modal" id="handOutModal" tabindex="-1" aria-labelledby="handOutTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content border-0 shadow-lg">
      <form id="handOutForm" autocomplete="off" novalidate>
        <input type="hidden" name="item_id">

        <div class="modal-header bg-gradient-primary text-white py-3 px-4">
          <h5 class="modal-title fw-bold" id="handOutTitle"><i class="fas fa-file-signature me-2"></i><span>Issue Item</span></h5>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>

        <div class="modal-body px-4 py-3">
          <div class="iam-loading d-flex align-items-center justify-content-center">
            <div class="spinner-border text-primary" role="status"><span class="visually-hidden">Loading...</span></div>
          </div>

          <div class="iam-fields d-none">
            <!-- Aling item (basa lang) -->
            <div class="iam-item-card rounded-3 px-3 py-2 mb-3">
              <div class="d-flex justify-content-between align-items-start gap-2">
                <div>
                  <div class="fw-semibold" id="handOutName">—</div>
                  <div class="small text-muted" id="handOutBrand">—</div>
                </div>
                <div class="text-end">
                  <div class="iam-item-code fw-bold" id="handOutCode">—</div>
                  <div class="iam-stock text-muted">In stock: <strong id="handOutStock">0</strong></div>
                </div>
              </div>
            </div>

            <div class="row g-3">
              <div class="col-12">
                <label class="form-label req" for="handOutUser" id="handOutUserLabel">Issue To</label>
                <!-- Text input; sa click / focus lalabas ang suggestion. Ang
                     na-type ay hinahanap nang eksakto (buong text) sa pangalan,
                     LMR No at department / area. -->
                <div class="itsm-combo" id="handOutUserCombo">
                  <input type="text" id="handOutUser" class="form-control" role="combobox" autocomplete="off"
                         aria-autocomplete="list" aria-expanded="false" aria-controls="handOutUserList"
                         placeholder="Type a name or department…">
                  <input type="hidden" id="handOutUserId" name="user_id">
                  <ul class="itsm-combo-list" id="handOutUserList" role="listbox"></ul>
                </div>
              </div>
              <!-- IT LMR (Issue lang, laging kita): mga Pending na IT LMR ng
                   napiling user; kusang napipili kapag tugma ang item o iisa lang.
                   Sa ilalim: Request Status ng napiling LMR (default: Proceed Request). -->
              <div class="col-12 d-none" id="handOutLmrPickWrap">
                <label class="form-label req" for="handOutLmrPick">IT LMR</label>
                <div class="itsm-combo" id="handOutLmrCombo">
                  <input type="text" id="handOutLmrPick" class="form-control" role="combobox" autocomplete="off"
                         aria-autocomplete="list" aria-expanded="false" aria-controls="handOutLmrList"
                         placeholder="Choose the user first" disabled>
                  <input type="hidden" id="handOutLmr" name="lmr_request_id" value="">
                  <ul class="itsm-combo-list" id="handOutLmrList" role="listbox"></ul>
                </div>
              </div>
              <div class="col-12 d-none" id="handOutLmrStatus">
                <label class="form-label" for="handOutLmrState">
                  Request Status <span class="iam-lmr-no" id="handOutLmrNo"></span>
                </label>
                <select id="handOutLmrState" name="lmr_status" class="form-select" disabled>
                  <?php foreach ($iamLmrStatuses as $k => $st): ?>
                    <option value="<?= $iamE($k) ?>"><?= $iamE($st['label']) ?></option>
                  <?php endforeach; ?>
                </select>
                <div class="form-text" id="handOutLmrInfo"></div>
              </div>
              <div class="col-6">
                <label class="form-label req" for="handOutQty">Quantity</label>
                <input type="number" id="handOutQty" name="quantity" class="form-control" min="1" step="1" value="1" required>
              </div>
              <div class="col-6">
                <label class="form-label req" for="handOutDate" id="handOutDateLabel">Date Issued</label>
                <input type="date" id="handOutDate" name="action_date" class="form-control" required>
              </div>
              <div class="col-12" id="handOutReasonWrap"><?= issuance_reason_fields('handOutReason', true) ?></div>
              <div class="col-12">
                <label class="form-label" for="handOutRemarks">Remarks <span class="text-muted small">(additional info)</span></label>
                <textarea id="handOutRemarks" name="remarks" class="form-control" rows="3"></textarea>
              </div>
            </div>
          </div>
        </div>

        <div class="modal-footer px-4">
          <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-primary iam-submit" disabled>
            <i class="fas fa-file-signature me-1"></i> <span>Issue</span>
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
/*
 * ============================================================================
 *  ITEM ACTION MODALS - JavaScript
 * ============================================================================
 *  ANO ITO : Pagbukas (kunin ang item), pag-check ng form, AJAX save, at
 *            pagpapalit ng row sa table pagkatapos.
 *  GAMIT   : window.openItemAction('edit' | 'borrow' | 'issue', itemId)
 *  OUTPUT  : Toast + event "inventory:item-updated" { itemId, rowHtml, handled }
 * ============================================================================
 */
(function () {
    const MODES = {
        edit:   { modal: 'editItemModal', form: 'editItemForm', url: '?ajax=update_item' },
        borrow: { modal: 'handOutModal',  form: 'handOutForm',  url: '?ajax=borrow_item',
                  title: 'Borrow Item', button: 'Borrow', userLabel: 'Borrowed By', dateLabel: 'Date Borrowed',
                  icon: 'fa-hand-holding' },
        issue:  { modal: 'handOutModal',  form: 'handOutForm',  url: '?ajax=issue_item',
                  title: 'Issue Item',  button: 'Issue',  userLabel: 'Issue To',    dateLabel: 'Date Issued',
                  icon: 'fa-file-signature' }
    };
    let current = null;          // { mode, itemId }
    let busy = false;

    const $ = window.jQuery;
    const el = id => document.getElementById(id);
    const toast = (msg, type) => window.showToast ? showToast(msg, type) : alert(msg);

    /* Petsa ngayon ayon sa oras ng computer ng user (YYYY-MM-DD) */
    function today() {
        const d = new Date();
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }

    /* Ipakita ang spinner (loading) o ang form */
    function setLoading(form, on) {
        form.querySelector('.iam-loading').classList.toggle('d-none', !on);
        form.querySelector('.iam-fields').classList.toggle('d-none', on);
        form.querySelector('.iam-submit').disabled = on;
    }

    /*
     * ------------------------------------------------------------------------
     *  fetchJson()
     * ------------------------------------------------------------------------
     *  DATA   : url, options ng fetch
     *  OUTPUT : Promise ng JSON. Kapag hindi JSON ang bumalik (hal. login page
     *           dahil na-logout), Error na may malinaw na mensahe.
     * ------------------------------------------------------------------------
     */
    async function fetchJson(url, options) {
        const res = await fetch(url, Object.assign({
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }, options || {}));
        const text = await res.text();
        let data = null;
        try { data = JSON.parse(text); } catch (_) { /* hindi JSON */ }
        if (!data) {
            const loggedOut = res.redirected || /page=login|Admin Login/i.test(text);
            throw new Error(loggedOut ? 'Session expired. Please log in again.' : 'Server error. Please try again.');
        }
        return data;
    }

    /* Ipakita ang Specifications kapag laptop / system unit / tablet, o may laman na */
    function toggleEditSpecs() {
        const name = el('editItemName').value.toLowerCase();
        const isPc = ['laptop', 'system unit', 'tablet'].some(w => name.includes(w));
        const hasValue = ['Cpu', 'Ram', 'Rom', 'Board', 'Comp', 'Os', 'Key', 'Av'].some(k => el('editItem' + k).value.trim());
        el('editItemSpecs').classList.toggle('d-none', !(isPc || hasValue));
    }
    el('editItemName').addEventListener('input', toggleEditSpecs);

    /*
     * GROUP: kapag may napiling group, ang Item at Item Type ay sa group
     * (naka-lock); "No group" / "New group" = puwedeng baguhin.
     */
    function syncEditGroup() {
        const sel = el('editItemGroup');
        if (!sel) return;
        const opt = sel.selectedOptions[0];
        const inGroup = !!(opt && opt.dataset.name);
        if (inGroup) {
            el('editItemName').value = opt.dataset.name;
            el('editItemType').value = opt.dataset.type;
            toggleEditSpecs();
        }
        el('editItemName').readOnly = inGroup;
        el('editItemType').classList.toggle('iam-locked', inGroup);
        el('editItemType').setAttribute('aria-readonly', inGroup ? 'true' : 'false');
        el('editItemGroupHint').textContent = inGroup
            ? 'Item name and type follow the group.'
            : (sel.value === 'new' ? 'A new group will be made from the Item name and type below.' : 'This item will be listed on its own.');
    }
    if (el('editItemGroup')) el('editItemGroup').addEventListener('change', syncEditGroup);

    /*
     * ------------------------------------------------------------------------
     *  fillForm()
     * ------------------------------------------------------------------------
     *  DATA   : mode, item at specs mula sa ?ajax=get_item
     *  OUTPUT : Napunong form ng Edit, o ng Borrow/Issue (max = stock)
     * ------------------------------------------------------------------------
     */
    function fillForm(mode, item, specs) {
        const form = el(MODES[mode].form);
        form.elements.item_id.value = item.item_id;

        if (mode === 'edit') {
            el('editItemCode').value      = item.item_code;
            el('editItemType').value      = item.type_id;
            el('editItemCondition').value = item.condition_id;
            el('editItemName').value      = item.name;
            el('editItemBrand').value     = item.brand;
            el('editItemModel').value     = item.model;
            el('editItemSerial').value    = item.serial_number;
            el('editItemQty').value       = item.quantity;
            el('editItemDate').value      = (item.date_received || '').slice(0, 10);
            el('editItemPurchased').value = (item.date_purchased || '').slice(0, 10);
            el('editItemDesc').value      = item.description;
            if (el('editItemGroup')) { el('editItemGroup').value = item.group_id ? String(item.group_id) : ''; syncEditGroup(); }
            const s = specs || {};
            el('editItemCpu').value   = s.cpu || '';
            el('editItemRam').value   = s.ram || '';
            el('editItemRom').value   = s.rom || '';
            el('editItemBoard').value = s.motherboard || '';
            el('editItemComp').value  = s.comp_name || '';
            el('editItemOs').value    = s.os || '';
            el('editItemKey').value   = s.key || '';
            el('editItemAv').value    = s.antivirus || '';
            toggleEditSpecs();
            return;
        }

        el('handOutName').textContent  = item.name;
        el('handOutBrand').textContent = [item.brand, item.model].filter(Boolean).join(' — ') || '—';
        el('handOutCode').textContent  = item.item_code;
        el('handOutStock').textContent = item.quantity;
        el('handOutQty').max   = item.quantity;
        el('handOutQty').value = item.quantity > 0 ? 1 : 0;
        handOutBase = item.quantity;                     // stock bago ang reserba ng LMR
        resetLmr();
        el('handOutRemarks').value = '';
        el('handOutDate').value = today();
        userCombo.clear();
    }

    /*
     * "Issue To": mga user lang na may Pending na IT LMR. Itsura:
     *               Name - IT-000123
     *               Sucat Warehouse        <- department (o area)
     * "Borrowed By": lahat ng aktibong user (walang LMR No).
     */
    const allUsers  = <?= json_encode($iamUserList, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const userCombo = itsmCombo(el('handOutUserCombo'), {
        source:    [],
        exact:     true,                                 // buong na-type na text ang hinahanap
        stack:     true,                                 // department / area sa ilalim ng pangalan
        emptyText: 'No matching user',
        onChange:  it => {
            el('handOutUser').classList.remove('is-invalid');
            loadLmr(it ? it.id : '');
        }
    });
    function setUserOptions(mode) {
        userCombo.setSource(allUsers
            .filter(u => mode !== 'issue' || u.lmr)
            .map(u => ({ id: u.id, name: u.name, dept: u.dept })));
        userCombo.clear();
        el('handOutUser').placeholder = 'Type a name or department…';
    }

    /* Palitan ang itsura ng Borrow/Issue modal ayon sa mode */
    function applyHandOutMode(mode) {
        const m = MODES[mode];
        el('handOutTitle').innerHTML = '<i class="fas ' + m.icon + ' me-2"></i><span></span>';
        el('handOutTitle').querySelector('span').textContent = m.title;
        el('handOutForm').querySelector('.iam-submit span').textContent = m.button;
        el('handOutForm').querySelector('.iam-submit i').className = 'fas ' + m.icon + ' me-1';
        el('handOutUserLabel').textContent = m.userLabel;
        el('handOutDateLabel').textContent = m.dateLabel;
        el('handOutDate').required = mode === 'issue';
        el('handOutLmrStatus').classList.toggle('d-none', mode !== 'issue');   // IT LMR + Request Status: Issue lang
        el('handOutLmrPickWrap').classList.toggle('d-none', mode !== 'issue');
        el('handOutReasonWrap').classList.toggle('d-none', mode !== 'issue');            // Reason: Issue lang
        document.querySelectorAll('#handOutForm input[name="reason"]').forEach(r => { r.disabled = mode !== 'issue'; });
        setUserOptions(mode);
        el('handOutDateLabel').classList.toggle('req', mode === 'issue');
    }

    /*
     * ------------------------------------------------------------------------
     *  openItemAction()
     * ------------------------------------------------------------------------
     *  DATA   : mode - 'edit' | 'borrow' | 'issue';  itemId - item_id
     *  OUTPUT : Bukas na modal na may pinakabagong detalye ng item
     * ------------------------------------------------------------------------
     */
    window.openItemAction = function (mode, itemId) {
        // Issue / Borrow: ang bagong pop-up (maraming item; includes/issue_items_modal.php)
        if ((mode === 'issue' || mode === 'borrow') && window.openIssueItems) {
            window.openIssueItems(mode, [parseInt(itemId, 10)]);
            return;
        }
        const m = MODES[mode];
        itemId = parseInt(itemId, 10);
        if (!m || !itemId) return;

        current = { mode, itemId };
        const form = el(m.form);
        form.reset();
        form.classList.remove('was-validated');
        form.querySelectorAll('.is-invalid').forEach(x => x.classList.remove('is-invalid'));
        if (m.modal === 'handOutModal') applyHandOutMode(mode);

        setLoading(form, true);
        bootstrap.Modal.getOrCreateInstance(el(m.modal)).show();

        fetchJson('?ajax=get_item&item_id=' + itemId)
            .then(data => {
                if (current.itemId !== itemId || current.mode !== mode) return;   // may binuksang iba
                if (!data.success) throw new Error(data.message || 'Item not found.');
                if (mode !== 'edit' && data.item.quantity < 1) {
                    // Issue: puwede pa kung nakareserba sa IT LMR (ibibigay sa LMR na iyon)
                    if (mode !== 'issue') throw new Error('This item has no stock left to ' + mode + '.');
                    return fetchJson('?ajax=get_lmr_open_items&item_id=' + itemId).then(r => {
                        if (!r.success || r.reserved_total < 1) throw new Error('This item has no stock left to issue.');
                        fillForm(mode, data.item, data.specs);
                        setLoading(form, false);
                    });
                }
                fillForm(mode, data.item, data.specs);
                setLoading(form, false);
                if (mode === 'edit') el('editItemName').focus();
            })
            .catch(err => {
                toast(err.message, 'danger');
                // Kapag nagbubukas pa (animation), hindi pinapansin ng Bootstrap ang
                // hide(); isara pagkabukas
                const modalEl = el(m.modal);
                const inst = bootstrap.Modal.getOrCreateInstance(modalEl);
                modalEl.addEventListener('shown.bs.modal', () => inst.hide(), { once: true });
                inst.hide();
            });
    };

    /*
     * ------------------------------------------------------------------------
     *  IT LMR + REQUEST STATUS (Issue lang)
     * ------------------------------------------------------------------------
     *  ANO ITO : Pagpili ng user -> mga bukas niyang IT LMR item.
     *              - tugma ang item (★) o iisa lang -> kusang napipili
     *              - marami at walang malinaw na tugma -> pipiliin sa
     *                "IT LMR" (required: bawal mag-Issue nang walang LMR)
     *            Kapag may napili: lalabas ang Request Status (default:
     *            Proceed Request). Kapag may reserba ang LMR sa item na ito,
     *            kasama iyon sa maibibigay (isang beses lang nababawas).
     *  DATA    : GET ?ajax=get_lmr_open_items&user_id=..&item_id=..
     *  OUTPUT  : hidden #handOutLmr (name="lmr_request_id"),
     *            #handOutLmrState (name="lmr_status"), max ng Quantity
     * ------------------------------------------------------------------------
     */
    let handOutBase = 0;                                 // stock ng item (walang reserba)
    let lmrPick = null;                                  // napiling LMR item (o null)
    let lmrItems = [];                                   // bukas na LMR items ng user
    let lmrReq = 0;

    // IT LMR: text input na may suggestion (LMR No, item, description)
    const lmrCombo = itsmCombo(el('handOutLmrCombo'), {
        source:    [],
        exact:     true,                                 // buong na-type na text ang hinahanap
        stack:     true,                                 // detalye sa ilalim ng LMR No · item
        emptyText: 'No matching IT LMR',
        badge:     it => it.match > 0 ? '<span class="badge text-bg-success ms-1">matches item</span>' : '',
        onChange:  it => {
            el('handOutLmrPick').classList.remove('is-invalid');
            setLmrPick(it ? lmrItems.find(x => String(x.id) === String(it.id)) : null);
        }
    });

    function resetLmr() {
        lmrPick = null;
        lmrItems = [];
        lmrCombo.setSource([]);
        lmrCombo.clear();
        const inp = el('handOutLmrPick');
        inp.placeholder = el('handOutUserId').value ? 'Loading…' : 'Choose the user first';
        inp.disabled = true;
        applyLmrStock();
    }

    function setLmrPick(it) {
        lmrPick = it || null;
        el('handOutLmr').value = lmrPick ? String(lmrPick.id) : '';
        applyLmrStock();
    }

    function applyLmrStock() {
        const extra = lmrPick ? lmrPick.reserved_here : 0;
        el('handOutQty').max = handOutBase + extra;
        if (+el('handOutQty').value < 1 && handOutBase + extra > 0) el('handOutQty').value = 1;
        el('handOutStock').textContent = handOutBase + (extra ? ' (+' + extra + ' reserved for this LMR)' : '');

        // Request Status (laging kita sa Issue). Naka-disable hangga't walang
        // IT LMR. Default: Pending -> Proceed Request; kung lampas na roon
        // (hal. On Stock), iyon pa rin.
        const sel = el('handOutLmrState');
        sel.disabled = !lmrPick;
        el('handOutLmrNo').textContent = lmrPick ? lmrPick.lmr_no : '';
        if (lmrPick) {
            const now = String(lmrPick.status || '').toLowerCase().trim();
            sel.value = now === 'pending' || !sel.querySelector('option[value="' + now + '"]') ? 'proceed request' : now;
            el('handOutLmrInfo').textContent = lmrPick.item + ' · ' + lmrPick.remaining + ' of ' + lmrPick.quantity
                + ' to issue · now: ' + lmrPick.status;
        } else {
            sel.value = 'proceed request';
            el('handOutLmrInfo').textContent = !el('handOutUserId').value
                ? 'Choose the user first.'
                : (lmrItems.length ? 'Choose the IT LMR above.' : 'This user has no pending IT LMR.');
        }
    }

    function loadLmr(userId) {
        if (!current || current.mode !== 'issue') return;
        const req = ++lmrReq;
        resetLmr();
        if (!userId) return;
        fetchJson('?ajax=get_lmr_open_items&user_id=' + encodeURIComponent(userId) + '&item_id=' + current.itemId)
            .then(r => {
                if (req !== lmrReq || !r.success) return;
                lmrItems = r.items || [];
                const pick = lmrItems.find(it => String(it.id) === String(r.suggested))
                          || (lmrItems.length === 1 ? lmrItems[0] : null);

                // Suggestion: Pending na IT LMR ng user (may "matches item" kapag tugma)
                const inp = el('handOutLmrPick');
                if (!lmrItems.length) {
                    inp.placeholder = 'No pending IT LMR';
                    applyLmrStock();
                    return;
                }
                lmrCombo.setSource(lmrItems.map(it => ({
                    id:    it.id,
                    name:  it.lmr_no + ' · ' + it.item,
                    dept:  [it.description, it.remaining + ' to issue'].filter(Boolean).join(' · '),
                    match: it.match
                })));
                inp.placeholder = 'Type an LMR No, item or description…';
                inp.disabled = false;
                if (pick) lmrCombo.set(pick.id);         // kusang napili (tahimik, kaya setLmrPick din)
                setLmrPick(pick);
            })
            .catch(() => {});
    }


    /*
     * ------------------------------------------------------------------------
     *  AJAX SAVE (Edit, Borrow at Issue)
     * ------------------------------------------------------------------------
     *  OUTPUT : success -> toast, sarado ang modal, palit ng row
     *           error   -> pulang toast; bukas pa rin ang modal at ang na-type
     * ------------------------------------------------------------------------
     */
    function onSubmit(e) {
        e.preventDefault();
        const form = e.currentTarget;
        if (busy || !current) return;

        // Check ng browser + ng user (dapat napili mula sa suggestion)
        const userId    = form.querySelector('#handOutUserId');
        const userInput = form.querySelector('#handOutUser');
        if (userInput) userInput.classList.toggle('is-invalid', !userId.value);
        if (!form.checkValidity() || (userId && !userId.value)) {
            form.classList.add('was-validated');
            if (userId && !userId.value) toast('Please choose a user from the list.', 'warning');
            else form.reportValidity();
            return;
        }
        // Issue: required ang IT LMR
        if (current.mode === 'issue' && !el('handOutLmr').value) {
            el('handOutLmrPick').classList.add('is-invalid');
            toast(lmrItems.length ? 'Please choose the IT LMR.' : 'This user has no pending IT LMR to issue to.', 'warning');
            return;
        }

        const mode   = current.mode;
        const btn    = form.querySelector('.iam-submit');
        const label  = btn.innerHTML;
        busy = true;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Saving...';

        fetchJson(MODES[mode].url, { method: 'POST', body: new FormData(form) })
            .then(data => {
                if (!data.success) {
                    toast(data.message || 'Could not save.', 'danger');
                    return;
                }
                toast(data.message, 'success');
                bootstrap.Modal.getOrCreateInstance(el(MODES[mode].modal)).hide();

                // Ang table (inventory_table.js) ang magpapalit ng row
                // Lumipat ng group / naging mag-isa: buuin ulit ang table (walang buong reload)
                if (data.group_changed) {
                    if (window.itsmNav) window.itsmNav.reload(); else setTimeout(() => location.reload(), 600);
                    return;
                }
                const detail = { itemId: data.item_id, rowHtml: data.row_html, handled: false };
                document.dispatchEvent(new CustomEvent('inventory:item-updated', { detail }));
                if (!detail.handled) setTimeout(() => location.reload(), 800);   // lumang page na walang table na sumalo
            })
            .catch(err => toast(err.message, 'danger'))
            .finally(() => {
                busy = false;
                btn.disabled = false;
                btn.innerHTML = label;
            });
    }
    el('editItemForm').addEventListener('submit', onSubmit);
    el('handOutForm').addEventListener('submit', onSubmit);

    /* Kusang buksan mula sa lumang link: ?edit_item=5 | ?borrow_item=5 | ?issue_item=5 */
    document.addEventListener('DOMContentLoaded', function () {
        const params = new URLSearchParams(location.search);
        ['edit', 'borrow', 'issue'].forEach(mode => {
            const id = params.get(mode + '_item');
            if (!id) return;
            params.delete(mode + '_item');
            history.replaceState(null, '', location.pathname + '?' + params.toString());
            window.openItemAction(mode, id);
        });
    });
})();
</script>
