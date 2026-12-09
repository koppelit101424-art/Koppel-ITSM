<?php
/*
 * ============================================================================
 *  ADD ITEM MODAL (isa o maraming unit)
 * ============================================================================
 *  ANO ITO : Pop-up para magdagdag ng item sa inventory. Dalawang paraan:
 *
 *            SINGLE ITEM    - isang item. Kapag may group na ng ganitong
 *                             item (hal. "Keyboard"), puwedeng isama doon o
 *                             hayaang mag-isa (walang group).
 *            MULTIPLE ITEMS - maraming unit ng iisang uri, bawat isa may
 *                             sariling Brand / Model / Serial / Qty / Notes
 *                             (hal. 5 Keyboard: 3 Logitech K120, 2 A4Tech).
 *                             Lahat ay mapupunta sa iisang group.
 *                             - Enter sa Serial = susunod na row (pang-scanner)
 *                             - "Paste serials" = isang serial bawat linya
 *                             - Doble / gamit nang serial: pula, hindi ma-save
 *
 *  GAMIT   : <?php include __DIR__ . '/includes/add_item_modal.php'; ?>
 *            Buksan: data-bs-toggle="modal" data-bs-target="#addItemModal",
 *            ?add_item=1 sa URL, o ang "+" sa row ng group (event
 *            "inventory:add-to-group" { groupId, name, typeId }).
 *
 *  DATA    : item_type, item_condition_tb, item_group_tb (item_groups.php),
 *            item_tb (suggestions ng Item / Brand / Model)
 *            Save: POST index.php?ajax=save_items (crud/add_items_bulk.php)
 *            Serial check: POST index.php?ajax=check_serials
 *
 *  OUTPUT  : HTML + JS. Pagka-save: toast; ang table ang nagdadagdag ng row
 *            (window.invGroups.addItems o event "inventory:item-added").
 * ============================================================================
 */
require_once __DIR__ . '/item_groups.php';

if (!function_exists('addItemDistinct')) {
    /* Natatanging value ng isang column (walang doble kahit iba ang laki ng letra) */
    function addItemDistinct(mysqli $conn, string $column): array
    {
        if (!in_array($column, ['name', 'brand', 'model'], true)) return [];
        $values = [];
        $result = $conn->query("SELECT DISTINCT TRIM($column) AS v FROM item_tb
                                 WHERE $column IS NOT NULL AND TRIM($column) <> '' ORDER BY v ASC");
        while ($result && $row = $result->fetch_assoc()) {
            $values[strtolower($row['v'])] ??= $row['v'];
        }
        return array_values($values);
    }
}

$addItemNames   = addItemDistinct($conn, 'name');
$addItemBrands  = addItemDistinct($conn, 'brand');
$addItemModels  = addItemDistinct($conn, 'model');
// tracking: consumable | asset (asset_ledger.php: item_type.tracking_mode) para sa tab
// ng Assets (Equipment | Consumables): kusang napipili ang tamang type
$addItemTypes   = $conn->query("SELECT type_id, type_name, "
                . (!empty($assetOn) ? "COALESCE(tracking_mode, IF(type_id = 8, 'consumable', 'asset'))" : "IF(type_id = 8, 'consumable', 'asset')")
                . " AS tracking FROM item_type ORDER BY type_name ASC");
$addItemConds   = $conn->query("SELECT condition_id, condition_name FROM item_condition_tb ORDER BY condition_id ASC");
$addItemGroups  = item_group_list($conn);
$addItemGroupOk = item_groups_ready($conn);

// Mga mag-isang item ayon sa type + pangalan (para sa "isama rin sa group")
$addItemLoose = [];
if ($addItemGroupOk) {
    $r = $conn->query("SELECT type_id, LOWER(TRIM(name)) k, COUNT(*) n FROM item_tb WHERE group_id IS NULL GROUP BY type_id, LOWER(TRIM(name))");
    while ($r && $row = $r->fetch_assoc()) $addItemLoose[$row['type_id'] . '|' . $row['k']] = (int) $row['n'];
}
$aiE = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
?>

<style>
/* ------------------------------------------------------------------------
   ADD ITEM MODAL - itsura (navy na header #1E3A8A, maliliit na section title)
   ------------------------------------------------------------------------ */
/* Scrollable: ang laman (modal-body) ang nag-i-scroll; laging kita ang header at Save */
#addItemModal .modal-content   { border-radius: .75rem; overflow: hidden; }
#addItemForm                   { display: flex; flex-direction: column; flex: 1 1 auto; min-height: 0; }   /* <form> sa pagitan: tuloy ang flex ng Bootstrap */
#addItemModal .modal-header, #addItemModal .modal-footer { flex-shrink: 0; }
#addItemModal .modal-body      { flex: 1 1 auto; min-height: 0; overflow-y: auto; }
#addItemModal .modal-header    { border-top-left-radius: .75rem; border-top-right-radius: .75rem; }
#addItemModal .section-title   { font-size: .75rem; font-weight: 600; letter-spacing: .04em; text-transform: uppercase; color: #1E3A8A; margin-bottom: .75rem; }
#addItemModal .form-label      { font-size: .8125rem; font-weight: 500; margin-bottom: .25rem; }
#addItemModal .form-control, #addItemModal .form-select { font-size: .875rem; }
#addItemModal .req::after      { content: " *"; color: #dc3545; }
#addItemModal .code-banner     { background: #eef2ff; border: 1px dashed #1E3A8A; }
#addItemModal .code-preview    { font-family: monospace; letter-spacing: .08em; font-size: 1.1rem; color: #1E3A8A; }
#addItemModal .ac-menu         { width: 100%; max-height: 220px; overflow-y: auto; font-size: .875rem; }
#addItemModal .ac-menu .dropdown-item.active, #addItemModal .ac-menu .dropdown-item:active { background-color: #1E3A8A; color: #fff; }
#addItemModal .ac-menu mark    { padding: 0; background: #fde68a; color: inherit; }
#addItemModal .ac-menu .dropdown-item.active mark { background: transparent; color: #fff; text-decoration: underline; }
#addItemModal .ac-menu .ac-hint { float: right; font-size: .75rem; opacity: .7; }

/* Single / Multiple */
#addItemModal .ai-mode         { display: inline-flex; background: #f1f5f9; border-radius: .6rem; padding: .2rem; gap: .2rem; }
#addItemModal .ai-mode label   { margin: 0; padding: .4rem .9rem; border-radius: .45rem; font-size: .8125rem; font-weight: 500; color: #475569; cursor: pointer; user-select: none; }
#addItemModal .ai-mode input   { position: absolute; opacity: 0; pointer-events: none; }
#addItemModal .ai-mode input:checked + label { background: #fff; color: #1E3A8A; box-shadow: 0 1px 2px rgba(15,23,42,.12); }
#addItemModal .ai-mode input:focus-visible + label { outline: 2px solid #3b82f6; outline-offset: 1px; }

/* Group na mapupuntahan */
#addItemModal .ai-group        { display: flex; align-items: center; gap: .6rem; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: .6rem; padding: .55rem .8rem; font-size: .8125rem; }
#addItemModal .ai-group i.ai-gi { color: #1E3A8A; }
#addItemModal .ai-group .form-check { margin: 0; }

/* Variants grid (Multiple) */
#addItemModal .ai-grid-wrap    { max-height: 340px; overflow: auto; border: 1px solid #e2e8f0; border-radius: .6rem; }
#addItemModal .ai-grid         { width: 100%; margin: 0; font-size: .8125rem; }
#addItemModal .ai-grid thead th { position: sticky; top: 0; z-index: 1; background: #f8fafc; font-weight: 600; color: #475569; font-size: .75rem; text-transform: uppercase; letter-spacing: .03em; padding: .45rem .4rem; border-bottom: 1px solid #e2e8f0; white-space: nowrap; }
#addItemModal .ai-grid td      { padding: .25rem .3rem; vertical-align: middle; border-bottom: 1px solid #f1f5f9; }
#addItemModal .ai-grid td.ai-n { width: 2rem; text-align: center; color: #94a3b8; font-variant-numeric: tabular-nums; }
#addItemModal .ai-grid .form-control { font-size: .8125rem; padding: .3rem .45rem; }
#addItemModal .ai-grid .ai-qty { width: 4.5rem; }
#addItemModal .ai-grid .ai-act { width: 4.2rem; white-space: nowrap; text-align: right; }
#addItemModal .ai-grid .ai-act button { border: 0; background: none; color: #64748b; padding: .2rem .35rem; border-radius: .35rem; }
#addItemModal .ai-grid .ai-act button:hover { background: #f1f5f9; color: #1E3A8A; }
#addItemModal .ai-grid .ai-act button.ai-del:hover { color: #dc2626; }
#addItemModal .ai-grid tr.ai-bad td { background: #fef2f2; }
#addItemModal .ai-grid .ai-msg { display: block; font-size: .72rem; color: #dc2626; margin-top: .1rem; }
#addItemModal .ai-tools        { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem; margin-top: .6rem; }
#addItemModal .ai-count        { margin-left: auto; font-size: .8125rem; color: #475569; }
#addItemModal .ai-paste        { background: #f8fafc; border: 1px dashed #cbd5e1; border-radius: .6rem; padding: .75rem; margin-top: .6rem; }
#addItemModal .ai-paste textarea { font-family: monospace; font-size: .8125rem; }
</style>

<div class="modal fade" id="addItemModal" tabindex="-1" aria-labelledby="addItemModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content border-0 shadow-lg">

      <form id="addItemForm" method="POST" action="?ajax=save_items" autocomplete="off" novalidate>

        <div class="modal-header bg-gradient-primary text-white py-3 px-4">
          <h5 class="modal-title fw-bold" id="addItemModalTitle"><i class="fas fa-plus-circle me-2"></i>Add Items</h5>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>

        <div class="modal-body px-4 py-3">

          <!-- SINGLE / MULTIPLE -->
          <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <div class="ai-mode" role="radiogroup" aria-label="How many items">
              <input type="radio" name="mode" id="aiModeSingle" value="single" checked>
              <label for="aiModeSingle"><i class="bi bi-box me-1"></i> Single item</label>
              <input type="radio" name="mode" id="aiModeMulti" value="multiple">
              <label for="aiModeMulti"><i class="bi bi-boxes me-1"></i> Multiple items</label>
            </div>
            <div class="small text-muted" id="aiModeHelp">One item with its own serial number.</div>
          </div>

          <!-- ============ 1. ANO ANG ITEM (pareho sa lahat ng unit) ============ -->
          <div class="section-title"><i class="fas fa-tag me-1"></i> Item</div>
          <div class="row g-3 mb-3">
            <div class="col-md-3">
              <label class="form-label req" for="addItemType">Item Type</label>
              <select id="addItemType" name="type_id" class="form-select" required>
                <option value="">Select type</option>
                <?php while ($addItemTypes && $type = $addItemTypes->fetch_assoc()): ?>
                  <option value="<?= (int) $type['type_id'] ?>" data-tracking="<?= $aiE($type['tracking']) ?>"><?= $aiE($type['type_name']) ?></option>
                <?php endwhile; ?>
              </select>
            </div>
            <div class="col-md-4">
              <label class="form-label req" for="addItemName">Item</label>
              <div class="position-relative">
                <input type="text" id="addItemName" name="name" class="form-control" placeholder="e.g. Keyboard" required data-suggest="addItemNamesData" maxlength="100">
              </div>
            </div>
            <div class="col-md-2">
              <label class="form-label req" for="addItemCondition">Condition</label>
              <select id="addItemCondition" name="condition_id" class="form-select" required>
                <?php while ($addItemConds && $cd = $addItemConds->fetch_assoc()): ?>
                  <option value="<?= (int) $cd['condition_id'] ?>"<?= (int) $cd['condition_id'] === 1 ? ' selected' : '' ?>><?= $aiE($cd['condition_name']) ?></option>
                <?php endwhile; ?>
              </select>
            </div>
            <div class="col-md-3">
              <label class="form-label req" for="addItemDate">Date Received</label>
              <input type="date" id="addItemDate" name="date_received" class="form-control" value="<?= date('Y-m-d') ?>" required>
            </div>
            <div class="col-md-3">
              <label class="form-label" for="addItemPurchased">Date Purchased</label>
              <input type="date" id="addItemPurchased" name="date_purchased" class="form-control" max="<?= date('Y-m-d') ?>">
            </div>
          </div>

          <!-- Group na mapupuntahan (lumalabas kapag may Item Type at Item) -->
          <input type="hidden" name="group_mode" id="aiGroupMode" value="none">
          <input type="hidden" name="absorb" id="aiAbsorb" value="0">
          <div class="ai-group mb-4 d-none" id="aiGroupBox" aria-live="polite">
            <i class="bi bi-collection ai-gi"></i>
            <div class="flex-grow-1" id="aiGroupText"></div>
            <div class="form-check form-switch" id="aiGroupSwitchWrap">
              <input class="form-check-input" type="checkbox" id="aiGroupSwitch" role="switch">
              <label class="form-check-label small" for="aiGroupSwitch" id="aiGroupSwitchLabel"></label>
            </div>
          </div>

          <!-- ============ 2a. SINGLE: isang unit ============ -->
          <div id="aiSingle">
            <div class="code-banner d-flex align-items-center justify-content-between rounded-3 px-3 py-2 mb-3">
              <div>
                <div class="small text-muted">Item Code</div>
                <input type="text" id="addItemCode" class="code-preview form-control-plaintext p-0 fw-bold" placeholder="Auto-generated" readonly tabindex="-1">
              </div>
              <i class="fa-solid fa-qrcode fs-3 text-primary opacity-50"></i>
            </div>
            <div class="section-title"><i class="fas fa-barcode me-1"></i> Details</div>
            <div class="row g-3 mb-4">
              <div class="col-md-3">
                <label class="form-label req" for="addItemBrand">Brand</label>
                <div class="position-relative">
                  <input type="text" id="addItemBrand" name="rows[0][brand]" class="form-control" placeholder="e.g. Logitech" required data-suggest="addItemBrandsData">
                </div>
              </div>
              <div class="col-md-3">
                <label class="form-label req" for="addItemModel">Model</label>
                <input type="text" id="addItemModel" name="rows[0][model]" class="form-control" required list="addItemModelList">
              </div>
              <div class="col-md-4">
                <label class="form-label" for="addItemSerial">Serial Number</label>
                <input type="text" id="addItemSerial" name="rows[0][serial]" class="form-control" placeholder="Leave blank if none (saved as N/A)">
                <div id="addItemSerialMsg" class="form-text"></div>
              </div>
              <div class="col-md-2">
                <label class="form-label req" for="addItemQty">Quantity</label>
                <input type="number" id="addItemQty" name="rows[0][qty]" class="form-control" value="1" min="1" required>
              </div>
            </div>
          </div>

          <!-- ============ 2b. MULTIPLE: bawat unit / variant ============ -->
          <div id="aiMulti" class="d-none">
            <div class="section-title d-flex align-items-center justify-content-between">
              <span><i class="fas fa-layer-group me-1"></i> Units / variants</span>
              <span class="text-muted text-none fw-normal small" style="text-transform:none;letter-spacing:0">Tip: scan a serial and press Enter to go to the next row.</span>
            </div>
            <div class="ai-grid-wrap">
              <table class="ai-grid table table-sm align-middle" id="aiGrid">
                <thead>
                  <tr>
                    <th scope="col">#</th>
                    <th scope="col" class="req">Brand</th>
                    <th scope="col" class="req">Model</th>
                    <th scope="col">Serial No.</th>
                    <th scope="col">Qty</th>
                    <th scope="col">Notes</th>
                    <th scope="col" class="ai-act"><span class="visually-hidden">Actions</span></th>
                  </tr>
                </thead>
                <tbody></tbody>
              </table>
            </div>
            <div class="ai-tools">
              <button type="button" class="btn btn-sm btn-outline-primary" data-ai="add"><i class="bi bi-plus-lg me-1"></i>Add row</button>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-ai="add5">+5 rows</button>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-ai="paste"><i class="bi bi-clipboard me-1"></i>Paste serials</button>
              <span class="ai-count" id="aiCount"></span>
            </div>
            <div class="ai-paste d-none" id="aiPaste">
              <div class="row g-2 align-items-end">
                <div class="col-md-6">
                  <label class="form-label" for="aiPasteText">Serial numbers (one per line)</label>
                  <textarea id="aiPasteText" class="form-control" rows="4" placeholder="SN0001&#10;SN0002&#10;SN0003"></textarea>
                </div>
                <div class="col-md-2">
                  <label class="form-label" for="aiPasteBrand">Brand</label>
                  <input type="text" id="aiPasteBrand" class="form-control form-control-sm" list="addItemBrandList">
                </div>
                <div class="col-md-2">
                  <label class="form-label" for="aiPasteModel">Model</label>
                  <input type="text" id="aiPasteModel" class="form-control form-control-sm" list="addItemModelList">
                </div>
                <div class="col-md-2 d-grid gap-1">
                  <button type="button" class="btn btn-sm btn-primary" data-ai="paste-apply">Add rows</button>
                  <button type="button" class="btn btn-sm btn-light" data-ai="paste-close">Cancel</button>
                </div>
              </div>
            </div>
            <div class="mb-4"></div>
          </div>

          <!-- ============ 3. SPECIFICATIONS (Laptop / System Unit / Tablet) ============ -->
          <div id="addItemSpecs" class="d-none">
            <div class="section-title"><i class="fas fa-microchip me-1"></i> Specifications <span class="text-muted fw-normal ai-multi-only d-none" style="text-transform:none;letter-spacing:0">(applies to all units; edit each unit later if needed)</span></div>
            <div class="row g-3 mb-4">
              <div class="col-md-3"><label class="form-label" for="addItemCpu">CPU</label><input type="text" id="addItemCpu" name="cpu" class="form-control"></div>
              <div class="col-md-3"><label class="form-label" for="addItemRam">RAM</label><input type="text" id="addItemRam" name="ram" class="form-control"></div>
              <div class="col-md-3"><label class="form-label" for="addItemRom">Storage (ROM)</label><input type="text" id="addItemRom" name="rom" class="form-control"></div>
              <div class="col-md-3"><label class="form-label" for="addItemBoard">Motherboard</label><input type="text" id="addItemBoard" name="motherboard" class="form-control"></div>
              <div class="col-md-3"><label class="form-label" for="addItemComp">Computer Name</label><input type="text" id="addItemComp" name="comp_name" class="form-control"></div>
              <div class="col-md-3"><label class="form-label" for="addItemOs">Operating System</label><input type="text" id="addItemOs" name="os" class="form-control"></div>
              <div class="col-md-3"><label class="form-label" for="addItemKey">OS Key</label><input type="text" id="addItemKey" name="key" class="form-control"></div>
              <div class="col-md-3"><label class="form-label" for="addItemAv">Antivirus</label><input type="text" id="addItemAv" name="antivirus" class="form-control"></div>
            </div>
          </div>

          <!-- ============ 4. NOTES ============ -->
          <div class="section-title"><i class="fas fa-note-sticky me-1"></i> Description / Notes</div>
          <textarea id="addItemDesc" name="description" class="form-control" rows="2" placeholder="For all units (a row's Notes replaces this for that unit)"></textarea>
        </div>

        <div class="modal-footer px-4">
          <span class="me-auto small text-muted" id="aiFooterNote"></span>
          <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" id="addItemSave" class="btn btn-primary"><i class="fas fa-save me-1"></i> <span id="aiSaveLabel">Save Item</span></button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- Mga suggestion at group (JSON lang, hindi pinapatakbo) -->
<script type="application/json" id="addItemNamesData"><?= json_encode($addItemNames, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script type="application/json" id="addItemBrandsData"><?= json_encode($addItemBrands, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script type="application/json" id="addItemGroupsData"><?= json_encode($addItemGroups, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script type="application/json" id="addItemLooseData"><?= json_encode((object) $addItemLoose, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<datalist id="addItemBrandList"><?php foreach ($addItemBrands as $b): ?><option value="<?= $aiE($b) ?>"><?php endforeach; ?></datalist>
<datalist id="addItemModelList"><?php foreach ($addItemModels as $m): ?><option value="<?= $aiE($m) ?>"><?php endforeach; ?></datalist>

<script>
(function () {
    const form = document.getElementById('addItemForm');
    if (!form) return;
    const $id = id => document.getElementById(id);
    const json = id => { try { return JSON.parse($id(id).textContent || 'null'); } catch (_) { return null; } };

    const GROUPS = json('addItemGroupsData') || [];        // [{group_id, group_name, type_id, type_name, units, in_stock}]
    const LOOSE  = json('addItemLooseData') || {};         // { "typeId|name": count } mga mag-isang item
    const NONE_RE = /^(N\/?A|N\.A\.?|NONE|NULL|NIL|-{1,3}|NO SERIAL)$/i;
    const hasSerial = s => !!(s = String(s || '').trim()) && !NONE_RE.test(s);
    const key = (t, n) => t + '|' + String(n || '').trim().toLowerCase().replace(/\s+/g, ' ');

    /*
     * ========================================================================
     *  AUTOCOMPLETE (Item at Brand)
     * ========================================================================
     *  ANO ITO : "Type o pumili": habang nagta-type, lumalabas ang mga dati
     *            nang value. Sa Item, ang mga group ay may "12 units" sa tabi.
     *  GAMIT   : <input data-suggest="idNgJsonScript"> sa loob ng .position-relative
     *            ↑ ↓ pumili, Enter gamitin, Esc isara.
     * ========================================================================
     */
    function setupAutocomplete(input, hintOf) {
        const data = JSON.parse($id(input.dataset.suggest).textContent || '[]');
        const menu = document.createElement('ul');
        menu.className = 'dropdown-menu ac-menu shadow-sm';
        menu.id = input.id + 'List';
        menu.setAttribute('role', 'listbox');
        input.after(menu);
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-expanded', 'false');
        input.setAttribute('aria-controls', menu.id);
        let items = [], active = -1;

        const close = () => { menu.classList.remove('show'); input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant'); active = -1; };
        function matches(q) {
            q = q.trim().toLowerCase();
            if (!q) return [];
            const starts = [], contains = [];
            data.forEach(v => { const l = v.toLowerCase(); if (l === q) return; (l.startsWith(q) ? starts : l.includes(q) ? contains : []).push(v); });
            return starts.concat(contains).slice(0, 8);
        }
        function render() {
            const q = input.value.trim();
            items = matches(q);
            menu.innerHTML = '';
            if (!items.length) { close(); return; }
            items.forEach((value, i) => {
                const li = document.createElement('li');
                const a = document.createElement('button');
                a.type = 'button'; a.className = 'dropdown-item'; a.id = menu.id + '_' + i; a.setAttribute('role', 'option');
                const at = value.toLowerCase().indexOf(q.toLowerCase());
                a.append(document.createTextNode(value.slice(0, at)));
                const mark = document.createElement('mark'); mark.textContent = value.slice(at, at + q.length);
                a.append(mark, document.createTextNode(value.slice(at + q.length)));
                const hint = hintOf && hintOf(value);
                if (hint) { const h = document.createElement('span'); h.className = 'ac-hint'; h.textContent = hint; a.append(h); }
                a.addEventListener('mousedown', e => { e.preventDefault(); pick(i); });
                li.append(a); menu.append(li);
            });
            active = -1;
            menu.classList.add('show');
            input.setAttribute('aria-expanded', 'true');
        }
        function highlight(i) {
            const opts = menu.querySelectorAll('.dropdown-item');
            opts.forEach(o => o.classList.remove('active'));
            active = i;
            if (opts[i]) { opts[i].classList.add('active'); opts[i].scrollIntoView({ block: 'nearest' }); input.setAttribute('aria-activedescendant', opts[i].id); }
        }
        function pick(i) { input.value = items[i]; close(); input.dispatchEvent(new Event('input', { bubbles: true })); close(); }
        input._addSuggestion = value => {
            value = (value || '').trim();
            if (value && !data.some(v => v.toLowerCase() === value.toLowerCase())) { data.push(value); data.sort((a, b) => a.localeCompare(b)); }
        };
        input.addEventListener('input', render);
        input.addEventListener('focus', render);
        input.addEventListener('blur', () => setTimeout(close, 100));
        input.addEventListener('keydown', e => {
            if (!menu.classList.contains('show')) return;
            if (e.key === 'ArrowDown') { e.preventDefault(); highlight((active + 1) % items.length); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); highlight((active - 1 + items.length) % items.length); }
            else if (e.key === 'Enter' && active >= 0) { e.preventDefault(); pick(active); }
            else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); }
        });
    }

    const nameInput = $id('addItemName'), typeSel = $id('addItemType');
    // Hint sa Item: "12 units" kapag may group ng ganitong pangalan
    setupAutocomplete(nameInput, value => {
        const g = GROUPS.filter(x => x.group_name.toLowerCase() === value.toLowerCase());
        if (!g.length) return '';
        return g.reduce((n, x) => n + x.units, 0) + ' units';
    });
    setupAutocomplete($id('addItemBrand'));

    const modeOf = () => form.elements.mode.value;
    const groupBox = $id('aiGroupBox'), groupText = $id('aiGroupText');
    const groupSwitch = $id('aiGroupSwitch'), groupSwitchWrap = $id('aiGroupSwitchWrap'), groupSwitchLabel = $id('aiGroupSwitchLabel');
    const groupMode = $id('aiGroupMode'), absorb = $id('aiAbsorb');
    let lockedGroup = null;     // galing sa "+" ng row ng group: naka-lock ang Type at Item

    const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const plural = (n, w) => n + ' ' + w + (n === 1 ? '' : 's');

    /*
     * ------------------------------------------------------------------------
     *  GROUP: saan mapupunta ang item / mga unit
     * ------------------------------------------------------------------------
     *  Single   : may group na -> switch "Add to group" (naka-ON)
     *             wala pa, pero may kaparehong mag-isang item -> switch
     *             "Group with N existing" (naka-OFF)
     *             wala -> mag-isa (walang ipinapakita)
     *  Multiple : laging group: dati (idadagdag) o bago; switch para isama
     *             rin ang mga mag-isang item na pareho ang pangalan
     * ------------------------------------------------------------------------
     */
    function syncGroup(fromUser) {
        const t = typeSel.value, n = nameInput.value.trim();
        const multi = modeOf() === 'multiple';
        if (!<?= $addItemGroupOk ? 'true' : 'false' ?> || !t || !n) {
            groupBox.classList.add('d-none');
            groupMode.value = multi ? 'group' : 'none';
            absorb.value = '0';
            return;
        }
        const g = GROUPS.find(x => String(x.type_id) === String(t) && x.group_name.toLowerCase() === n.toLowerCase().replace(/\s+/g, ' '));
        const loose = LOOSE[key(t, n)] || 0;
        const typeName = typeSel.selectedOptions[0] ? typeSel.selectedOptions[0].textContent.trim() : '';
        groupBox.classList.remove('d-none');

        if (g) {
            groupText.innerHTML = multi
                ? `These units will be added to the group <b>${esc(g.group_name)}</b> · ${esc(g.type_name)} (${plural(g.units, 'unit')}).`
                : `A group <b>${esc(g.group_name)}</b> · ${esc(g.type_name)} already has ${plural(g.units, 'unit')}.`;
            if (multi) {
                groupSwitchWrap.classList.toggle('d-none', !loose);
                groupSwitchLabel.textContent = `Also group ${plural(loose, 'existing item')}`;
                if (!fromUser) groupSwitch.checked = true;
                groupMode.value = 'group';
                absorb.value = loose && groupSwitch.checked ? '1' : '0';
            } else {
                groupSwitchWrap.classList.remove('d-none');
                groupSwitchLabel.textContent = 'Add to this group';
                if (!fromUser) groupSwitch.checked = true;
                groupMode.value = groupSwitch.checked ? 'group' : 'none';
                absorb.value = groupSwitch.checked && loose ? '1' : '0';
            }
        } else if (multi) {
            groupText.innerHTML = `A new group <b>${esc(n)}</b> · ${esc(typeName)} will be created for these units.`;
            groupSwitchWrap.classList.toggle('d-none', !loose);
            groupSwitchLabel.textContent = `Also group ${plural(loose, 'existing item')}`;
            if (!fromUser) groupSwitch.checked = true;
            groupMode.value = 'group';
            absorb.value = loose && groupSwitch.checked ? '1' : '0';
        } else if (loose) {
            groupText.innerHTML = `There ${loose === 1 ? 'is' : 'are'} ${plural(loose, 'other')} <b>${esc(n)}</b> listed on ${loose === 1 ? 'its' : 'their'} own.`;
            groupSwitchWrap.classList.remove('d-none');
            groupSwitchLabel.textContent = 'Make a group';
            if (!fromUser) groupSwitch.checked = false;
            groupMode.value = groupSwitch.checked ? 'group' : 'none';
            absorb.value = groupSwitch.checked ? '1' : '0';
        } else {
            groupText.innerHTML = 'This item will be listed on its own (no group).';
            groupSwitchWrap.classList.add('d-none');
            groupMode.value = 'none';
            absorb.value = '0';
        }
    }
    groupSwitch.addEventListener('change', () => syncGroup(true));

    /* Specs: laptop / system unit / tablet */
    const specs = $id('addItemSpecs');
    const toggleSpecs = () => {
        const v = nameInput.value.trim().toLowerCase();
        specs.classList.toggle('d-none', !(v.includes('laptop') || v.includes('system unit') || v.includes('tablet')));
    };

    /* Code preview (Single): 3 letra ng item + huling 4 ng serial + "##" */
    const serialInput = $id('addItemSerial'), codeInput = $id('addItemCode'), serialMsg = $id('addItemSerialMsg');
    function previewCode() {
        const item = nameInput.value.trim(), serial = serialInput.value.trim();
        codeInput.value = item ? item.substring(0, 3).toUpperCase() + (hasSerial(serial) ? serial.slice(-4).toUpperCase() : '0000') + '##' : '';
    }
    nameInput.addEventListener('input', () => { previewCode(); toggleSpecs(); syncGroup(false); });
    typeSel.addEventListener('change', () => syncGroup(false));
    serialInput.addEventListener('input', () => {
        previewCode();
        const s = hasSerial(serialInput.value);
        $id('addItemQty').readOnly = s;
        if (s) $id('addItemQty').value = 1;               // may serial = 1 unit
    });

    // =====================================================================
    //  VARIANTS GRID (Multiple)
    // =====================================================================
    const grid = $id('aiGrid').tBodies[0];
    let rowSeq = 0;

    function addRow(v, focus) {
        v = v || {};
        const i = rowSeq++;
        const tr = document.createElement('tr');
        tr.innerHTML = `
            <td class="ai-n"></td>
            <td><input type="text" class="form-control ai-brand" name="rows[${i}][brand]" list="addItemBrandList" value="${esc(v.brand)}" aria-label="Brand"></td>
            <td><input type="text" class="form-control ai-model" name="rows[${i}][model]" list="addItemModelList" value="${esc(v.model)}" aria-label="Model"></td>
            <td><input type="text" class="form-control ai-serial" name="rows[${i}][serial]" value="${esc(v.serial)}" placeholder="N/A" aria-label="Serial number"><span class="ai-msg"></span></td>
            <td><input type="number" class="form-control ai-qty" name="rows[${i}][qty]" value="${esc(v.qty || 1)}" min="1" aria-label="Quantity"></td>
            <td><input type="text" class="form-control ai-notes" name="rows[${i}][notes]" value="${esc(v.notes)}" aria-label="Notes"></td>
            <td class="ai-act">
              <button type="button" class="ai-dup" title="Duplicate row" aria-label="Duplicate row"><i class="bi bi-copy"></i></button>
              <button type="button" class="ai-del" title="Remove row" aria-label="Remove row"><i class="bi bi-x-lg"></i></button>
            </td>`;
        grid.appendChild(tr);
        syncQty(tr);
        renumber();
        if (focus) tr.querySelector(focus).focus();
        return tr;
    }
    const rows = () => Array.from(grid.rows);
    const valOf = (tr, c) => tr.querySelector(c).value.trim();
    const filled = tr => ['.ai-brand', '.ai-model', '.ai-serial', '.ai-notes'].some(c => valOf(tr, c));

    function renumber() {
        rows().forEach((tr, i) => { tr.cells[0].textContent = i + 1; });
        const used = rows().filter(filled);
        const serials = used.filter(tr => hasSerial(valOf(tr, '.ai-serial'))).length;
        const units = used.reduce((n, tr) => n + (parseInt(valOf(tr, '.ai-qty'), 10) || 0), 0);
        $id('aiCount').textContent = used.length ? `${plural(used.length, 'row')} · ${plural(units, 'unit')} · ${plural(serials, 'serial')}` : '';
        updateSaveLabel();
    }
    function syncQty(tr) {
        const q = tr.querySelector('.ai-qty');
        const s = hasSerial(valOf(tr, '.ai-serial'));
        q.readOnly = s;
        if (s) q.value = 1;
    }
    const lastFilled = () => rows().filter(tr => valOf(tr, '.ai-brand') || valOf(tr, '.ai-model')).pop();

    grid.addEventListener('input', e => {
        const tr = e.target.closest('tr');
        if (e.target.classList.contains('ai-serial')) { syncQty(tr); checkSerials(); }
        renumber();
    });
    grid.addEventListener('click', e => {
        const tr = e.target.closest('tr');
        if (e.target.closest('.ai-del')) {
            tr.remove();
            if (!rows().length) addRow();
            renumber(); checkSerials();
        } else if (e.target.closest('.ai-dup')) {
            const n = addRow({ brand: valOf(tr, '.ai-brand'), model: valOf(tr, '.ai-model'), qty: valOf(tr, '.ai-qty'), notes: valOf(tr, '.ai-notes') }, '.ai-serial');
            tr.after(n); renumber();
        }
    });
    // Enter: sa Serial -> susunod na row (bago kung wala; kopya ng Brand / Model)
    grid.addEventListener('keydown', e => {
        if (e.key !== 'Enter' || !e.target.matches('input')) return;
        e.preventDefault();
        const tr = e.target.closest('tr');
        const col = e.target.classList.contains('ai-serial') ? '.ai-serial' : '.' + e.target.className.match(/ai-\w+/)[0];
        let next = tr.nextElementSibling;
        if (!next) next = addRow({ brand: valOf(tr, '.ai-brand'), model: valOf(tr, '.ai-model') });
        next.querySelector(col).focus();
    });

    form.addEventListener('click', e => {
        const b = e.target.closest('[data-ai]');
        if (!b) return;
        const last = lastFilled();
        switch (b.dataset.ai) {
            case 'add':  addRow({ brand: last ? valOf(last, '.ai-brand') : '', model: last ? valOf(last, '.ai-model') : '' }, '.ai-brand'); break;
            case 'add5': for (let k = 0; k < 5; k++) addRow({ brand: last ? valOf(last, '.ai-brand') : '', model: last ? valOf(last, '.ai-model') : '' }); break;
            case 'paste':
                $id('aiPaste').classList.remove('d-none');
                $id('aiPasteBrand').value = last ? valOf(last, '.ai-brand') : '';
                $id('aiPasteModel').value = last ? valOf(last, '.ai-model') : '';
                $id('aiPasteText').focus();
                break;
            case 'paste-close': $id('aiPaste').classList.add('d-none'); break;
            case 'paste-apply': {
                const list = $id('aiPasteText').value.split(/[\r\n,\t;]+/).map(s => s.trim()).filter(Boolean);
                if (!list.length) { $id('aiPasteText').focus(); return; }
                const brand = $id('aiPasteBrand').value.trim(), model = $id('aiPasteModel').value.trim();
                // Gamitin muna ang mga blangkong row
                const empty = rows().filter(tr => !filled(tr));
                list.forEach(sn => {
                    const tr = empty.shift() || addRow();
                    tr.querySelector('.ai-brand').value ||= brand;
                    tr.querySelector('.ai-model').value ||= model;
                    tr.querySelector('.ai-serial').value = sn;
                    syncQty(tr);
                });
                $id('aiPasteText').value = '';
                $id('aiPaste').classList.add('d-none');
                renumber(); checkSerials();
                break;
            }
        }
    });

    /*
     * ------------------------------------------------------------------------
     *  SERIAL CHECK (Multiple): doble sa listahan, o gamit na sa database
     *  DATA   : POST ?ajax=check_serials  serials[]
     *  OUTPUT : pulang row + mensahe; naka-disable ang Save habang may mali
     * ------------------------------------------------------------------------
     */
    let taken = {}, checkTimer = null, checkSeq = 0;
    function markSerials() {
        const seen = {};
        let bad = 0;
        rows().forEach(tr => {
            const s = valOf(tr, '.ai-serial'), k = s.toLowerCase();
            let msg = '';
            if (hasSerial(s)) {
                if (seen[k]) msg = 'Repeated in row ' + seen[k];
                else if (taken[k]) msg = 'Already used by ' + taken[k];
                seen[k] = seen[k] || tr.cells[0].textContent;
            }
            tr.querySelector('.ai-msg').textContent = msg;
            tr.querySelector('.ai-serial').classList.toggle('is-invalid', !!msg);
            tr.classList.toggle('ai-bad', !!msg);
            if (msg) bad++;
        });
        form.dataset.badSerials = bad;
        updateSaveLabel();
    }
    function checkSerials() {
        markSerials();
        clearTimeout(checkTimer);
        checkTimer = setTimeout(() => {
            const list = rows().map(tr => valOf(tr, '.ai-serial')).filter(hasSerial);
            if (!list.length) { taken = {}; markSerials(); return; }
            const my = ++checkSeq, body = new URLSearchParams();
            list.forEach(s => body.append('serials[]', s));
            fetch('?ajax=check_serials', { method: 'POST', body, credentials: 'same-origin' })
                .then(r => r.json()).then(d => { if (my === checkSeq) { taken = d.taken || {}; markSerials(); } })
                .catch(() => {});
        }, 350);
    }

    /* Serial check (Single) */
    let serialTimer;
    serialInput.addEventListener('input', () => {
        clearTimeout(serialTimer);
        serialTimer = setTimeout(() => {
            const serial = serialInput.value.trim();
            if (!hasSerial(serial)) {
                serialMsg.textContent = serial ? 'No serial number — will be saved as N/A' : '';
                serialMsg.className = 'form-text text-muted';
                serialInput.classList.remove('is-invalid', 'is-valid');
                form.dataset.badSingle = '0'; updateSaveLabel();
                return;
            }
            const body = new URLSearchParams(); body.append('serials[]', serial);
            fetch('?ajax=check_serials', { method: 'POST', body, credentials: 'same-origin' })
                .then(r => r.json()).then(d => {
                    const by = (d.taken || {})[serial.toLowerCase()];
                    serialMsg.textContent = by ? 'Serial number already used by ' + by : 'Serial number available';
                    serialMsg.className = 'form-text ' + (by ? 'text-danger' : 'text-success');
                    serialInput.classList.toggle('is-invalid', !!by);
                    serialInput.classList.toggle('is-valid', !by);
                    form.dataset.badSingle = by ? '1' : '0'; updateSaveLabel();
                }).catch(() => {});
        }, 400);
    });

    // =====================================================================
    //  MODE: Single / Multiple
    // =====================================================================
    const saveBtn = $id('addItemSave'), saveLabel = $id('aiSaveLabel');
    function updateSaveLabel() {
        const multi = modeOf() === 'multiple';
        const n = multi ? rows().filter(filled).length : 1;
        saveLabel.textContent = multi ? (n ? `Save ${plural(n, 'item')}` : 'Save items') : 'Save Item';
        const bad = multi ? +(form.dataset.badSerials || 0) : +(form.dataset.badSingle || 0);
        saveBtn.disabled = !!bad || (multi && !n);
        $id('aiFooterNote').textContent = bad ? 'Fix the highlighted serial numbers first.' : '';
    }
    function setMode(mode) {
        const multi = mode === 'multiple';
        form.elements.mode.value = mode;
        $id('aiSingle').classList.toggle('d-none', multi);
        $id('aiMulti').classList.toggle('d-none', !multi);
        // Ang nakatagong bahagi ay hindi kasama sa save
        $id('aiSingle').querySelectorAll('input').forEach(i => { i.disabled = multi; });
        grid.querySelectorAll('input').forEach(i => { i.disabled = !multi; });
        document.querySelectorAll('#addItemModal .ai-multi-only').forEach(x => x.classList.toggle('d-none', !multi));
        $id('aiModeHelp').textContent = multi
            ? 'Several units of the same item (e.g. 5 keyboards), each with its own brand, model or serial.'
            : 'One item with its own serial number.';
        if (multi && !rows().length) { addRow(); addRow(); addRow(); }
        if (multi) { grid.querySelectorAll('input').forEach(i => { i.disabled = false; }); }
        syncGroup(false);
        updateSaveLabel();
    }
    form.querySelectorAll('input[name="mode"]').forEach(r => r.addEventListener('change', () => setMode(r.value)));

    function lockGroupFields(on) {
        nameInput.readOnly = on;
        typeSel.classList.toggle('iam-locked', on);
    }

    function resetForm() {
        form.reset();
        form.classList.remove('was-validated');
        codeInput.value = '';
        serialMsg.textContent = '';
        serialInput.classList.remove('is-invalid', 'is-valid');
        $id('addItemQty').readOnly = false;
        specs.classList.add('d-none');
        grid.innerHTML = ''; rowSeq = 0; taken = {};
        form.dataset.badSerials = '0'; form.dataset.badSingle = '0';
        $id('aiPaste').classList.add('d-none');
        lockedGroup = null; lockGroupFields(false);
        setMode('single');
    }

    // "+" sa row ng group sa table: Multiple, naka-set na ang Type at Item
    document.addEventListener('inventory:add-to-group', e => {
        const d = e.detail || {};
        resetForm();
        typeSel.value = d.typeId || '';
        nameInput.value = d.name || '';
        lockedGroup = d.groupId || null;
        lockGroupFields(true);
        setMode('multiple');
        toggleSpecs();
        bootstrap.Modal.getOrCreateInstance($id('addItemModal')).show();
    });

    // =====================================================================
    //  SAVE (AJAX): POST ?ajax=save_items
    // =====================================================================
    const modalEl = $id('addItemModal');
    function setSaving(on) {
        saveBtn.disabled = on;
        saveBtn.querySelector('i').className = on ? 'spinner-border spinner-border-sm me-1' : 'fas fa-save me-1';
        if (!on) updateSaveLabel();
    }

    form.addEventListener('submit', e => {
        e.preventDefault();
        const multi = modeOf() === 'multiple';
        syncGroup(true);

        // Mga required ng browser (Single) + sariling check ng grid (Multiple)
        if (!multi && !form.checkValidity()) { form.classList.add('was-validated'); form.reportValidity(); return; }
        if (!typeSel.value || !nameInput.value.trim()) { form.reportValidity(); return; }
        if (multi) {
            let first = null;
            rows().forEach(tr => {
                const need = filled(tr);
                ['.ai-brand', '.ai-model'].forEach(c => {
                    const bad = need && !valOf(tr, c);
                    tr.querySelector(c).classList.toggle('is-invalid', bad);
                    if (bad && !first) first = tr.querySelector(c);
                });
            });
            if (first) { first.focus(); showToast('Brand and Model are required for each row.', 'warning'); return; }
            if (!rows().some(filled)) { showToast('Add at least one item.', 'warning'); return; }
        }

        setSaving(true);
        fetch(form.action, { method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(async res => {
                const text = await res.text();
                let data = null;
                try { data = JSON.parse(text); } catch (_) { /* hindi JSON */ }
                if (!data) {
                    const loggedOut = res.redirected || /page=login|Admin Portal/i.test(text);
                    throw new Error(loggedOut ? 'Session expired. Please log in again.' : 'Server error. The items may not have been saved; please check the list.');
                }
                return data;
            })
            .then(data => {
                if (!data.success) {
                    // Ituro ang row na may mali (rows.2.serial ...)
                    Object.keys(data.errors || {}).forEach(k => {
                        const m = /^rows\.(\d+)\.(\w+)$/.exec(k);
                        if (!m || !multi) return;
                        const tr = rows().filter(filled)[+m[1]];
                        const inp = tr && tr.querySelector('.ai-' + m[2]);
                        if (inp) inp.classList.add('is-invalid');
                    });
                    showToast(data.message || 'Items could not be saved.', 'danger');
                    return;
                }
                showToast(data.message, 'success');
                nameInput._addSuggestion && nameInput._addSuggestion(nameInput.value);
                resetForm();
                bootstrap.Modal.getOrCreateInstance(modalEl).hide();

                // Table: may lumipat na dating item sa group -> buuin ulit (walang buong reload)
                if (data.reload) {
                    if (window.itsmNav) window.itsmNav.reload(); else setTimeout(() => location.reload(), 600);
                } else if (window.invGroups) {
                    window.invGroups.addItems(data);
                } else {
                    (data.items || []).forEach(it => document.dispatchEvent(new CustomEvent('inventory:item-added', { detail: { rowHtml: it.row_html } })));
                    if (data.group && !document.getElementById('inventoryTable')) setTimeout(() => location.reload(), 600);
                }
            })
            .catch(err => showToast(err.message, 'danger'))
            .finally(() => setSaving(false));
    });

    /*
     * TAB NG ASSETS (all_assets.php: window.INV_KIND = equipment | consumables)
     *   Consumables -> consumable types lang; kusang napili (ang una kung ilan)
     *   Equipment   -> walang consumable types
     *   Iba (all / walang tab) -> lahat ng type, gaya ng dati
     *   defaultSelected: para manatili ang napili kahit form.reset() (resetForm)
     */
    function applyKind() {
        const k = window.INV_KIND;
        const opts = Array.from(typeSel.options).filter(o => o.value);
        let first = null;
        opts.forEach(o => {
            const cons = o.dataset.tracking === 'consumable';
            const fit = !k || k === 'all' || (k === 'consumables' ? cons : !cons);
            o.hidden = !fit; o.disabled = !fit;
            o.defaultSelected = false;
            if (fit && !first) first = o;
        });
        if (k === 'consumables' && first) first.defaultSelected = true;
        const cur = typeSel.selectedOptions[0];
        const want = (!cur || !cur.value || cur.disabled) ? ((k === 'consumables' && first) ? first.value : '') : typeSel.value;
        if (want !== typeSel.value) { typeSel.value = want; typeSel.dispatchEvent(new Event('change')); }   // specs, group
    }
    modalEl.addEventListener('show.bs.modal', () => { if (!lockedGroup) applyKind(); });
    modalEl.addEventListener('shown.bs.modal', () => (nameInput.readOnly ? grid.querySelector('.ai-brand') : nameInput)?.focus());
    modalEl.addEventListener('hidden.bs.modal', () => { if (lockedGroup) resetForm(); });

    setMode('single');

    // Kusang buksan kapag may ?add_item=1 sa URL
    if (new URLSearchParams(location.search).get('add_item') === '1') {
        const open = () => bootstrap.Modal.getOrCreateInstance(modalEl).show();
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', open); else open();
    }
})();
</script>
