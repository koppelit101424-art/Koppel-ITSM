<?php
/*
 * ============================================================================
 *  DESKTOP MODALS
 * ============================================================================
 *  ANO ITO : Lahat ng pop-up ng Desktops page:
 *              #desktopDetailsModal -> detalye; may ‹ › para sa naunang /
 *                                      susunod na row
 *              #desktopFormModal    -> Add Desktop / Edit Desktop (iisang form)
 *              #desktopAssignModal  -> Assign / Reassign / Remove user
 *                                      (isa o maraming desktop)
 *              #dskQrModal          -> QR ng isang desktop: Print (kapareho ng
 *                                      print sa new tab), Open in new tab, Download
 *              #dskQrProblemModal   -> lalabas lang kapag may pumalya sa
 *                                      Generate QR (kapag ayos, toast lang)
 *              #desktopContextMenu  -> right-click: Edit, Re/assign
 *
 *  GAMIT   : <?php include __DIR__ . '/includes/desktop_modal.php'; ?>
 *            (kailangan ang $conn). Ang galaw ay nasa assets/js/desktops.js.
 *
 *  DATA    : desktop_area_tb (pagpipilian ng Area),
 *            user_tb na aktibo (pagpipilian ng user)
 *
 *  OUTPUT  : HTML lang ng mga modal.
 * ============================================================================
 */
$dskE     = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
// ASSET LEDGER: History at naka-link na parts sa Details (asset_ledger.php)
require_once __DIR__ . '/asset_ledger.php';
$dskAssetOn = asset_ready($conn);
$dskAreas = $conn->query('SELECT desktop_area_id, area FROM desktop_area_tb ORDER BY area');
$dskUsers = $conn->query('SELECT user_id, fullname, position, department FROM user_tb WHERE is_active = 1 ORDER BY fullname');
?>

<!-- ======================================================================
     DESKTOP DETAILS
     ====================================================================== -->
<div class="modal fade" id="desktopDetailsModal" tabindex="-1" aria-labelledby="dskDetailsTitle" aria-hidden="true">

  <!-- ‹ › nasa labas ng .modal-dialog para naka-fixed sa screen -->
  <button type="button" id="dskPrevBtn" class="dsk-nav-btn dsk-nav-prev" title="Previous (←)" aria-label="Previous desktop">
    <i class="bi bi-chevron-left"></i>
  </button>
  <button type="button" id="dskNextBtn" class="dsk-nav-btn dsk-nav-next" title="Next (→)" aria-label="Next desktop">
    <i class="bi bi-chevron-right"></i>
  </button>

  <div class="modal-dialog modal-dialog-centered modal-lg">
    <div class="modal-content border-0 shadow-lg">

      <div class="modal-header dsk-modal-head">
        <div class="d-flex align-items-center gap-3 min-w-0">
          <img id="dskDQr" class="dsk-d-qr" src="" alt="QR code" role="button" title="View QR">
          <div class="min-w-0">
            <h5 class="modal-title mb-0 text-truncate" id="dskDetailsTitle">—</h5>
            <div class="small text-white-50" id="dskDArea">—</div>
          </div>
        </div>
        <span id="dskNavCounter" class="dsk-nav-counter ms-auto me-3"></span>
        <button type="button" class="btn-close btn-close-white m-0" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body p-4">

        <!-- User -->
        <div class="dsk-d-user mb-4">
          <div class="dsk-d-avatar"><i class="bi bi-person"></i></div>
          <div class="min-w-0 flex-grow-1">
            <div class="fw-semibold" id="dskDUser">—</div>
            <div class="small text-muted" id="dskDUserMeta">—</div>
          </div>
          <button type="button" class="btn btn-sm btn-outline-primary" data-dsk-action="assign" data-perm="desktops.assign">
            <i class="bi bi-person-gear me-1"></i>Re/assign
          </button>
        </div>

        <!-- Bawat category ay naka-card (kagaya ng dating Desktop Details) -->
        <div class="row g-3">
          <div class="col-md-6">
            <div class="detail-card dsk-card p-3 rounded-3 bg-light-subtle h-100">
              <h6 class="dsk-card-head"><i class="bi bi-cpu me-2"></i>Hardware Info</h6>
              <div class="dsk-field"><label>CPU</label>              <p data-f="cpu"></p></div>
              <div class="dsk-field"><label>RAM</label>              <p data-f="ram"></p></div>
              <div class="dsk-field"><label>Storage / Serial</label> <p data-f="rom"></p></div>
              <div class="dsk-field"><label>Motherboard</label>      <p data-f="motherboard"></p></div>
            </div>
          </div>
          <div class="col-md-6">
            <div class="detail-card dsk-card p-3 rounded-3 bg-light-subtle h-100">
              <h6 class="dsk-card-head"><i class="bi bi-hdd-network me-2"></i>System &amp; Network</h6>
              <div class="dsk-field"><label>Monitor</label>     <p data-f="monitor"></p></div>
              <div class="dsk-field"><label>IP Address</label>  <p data-f="ip"></p></div>
              <div class="dsk-field"><label>MAC Address</label> <p data-f="mac"></p></div>
              <div class="dsk-field"><label>Windows Key</label> <p data-f="windows-key"></p></div>
            </div>
          </div>
          <div class="col-md-6">
            <div class="detail-card dsk-card p-3 rounded-3 bg-light-subtle h-100">
              <h6 class="dsk-card-head"><i class="bi bi-keyboard me-2"></i>Peripherals</h6>
              <div class="dsk-field"><label>Keyboard</label> <p data-f="keyboard"></p></div>
              <div class="dsk-field"><label>Mouse</label>    <p data-f="mouse"></p></div>
              <div class="dsk-field"><label>AVR</label>      <p data-f="avr"></p></div>
            </div>
          </div>
          <div class="col-md-6">
            <div class="detail-card dsk-card p-3 rounded-3 bg-light-subtle h-100">
              <h6 class="dsk-card-head"><i class="bi bi-shield-check me-2"></i>Security &amp; Tagging</h6>
              <div class="dsk-field"><label>Antivirus</label>  <p data-f="antivirus"></p></div>
              <div class="dsk-field"><label>Tag Number</label> <p data-f="tag"></p></div>
              <div class="dsk-field"><label>Area</label>       <p data-f="area"></p></div>
            </div>
          </div>
          <div class="col-12">
            <div class="detail-card dsk-card p-3 rounded-3 bg-light-subtle">
              <h6 class="dsk-card-head"><i class="bi bi-card-text me-2"></i>Remarks</h6>
              <p class="mb-0" data-f="remarks" style="white-space: pre-wrap;"></p>
            </div>
          </div>
          <?php if (!empty($dskAssetOn)): ?>
          <!-- PARTS NA NAKA-LINK (item_tb.parent_desktop_id) + HISTORY (asset_tools.js: assetDesktopFill) -->
          <div class="col-md-6">
            <div class="detail-card dsk-card p-3 rounded-3 bg-light-subtle h-100">
              <h6 class="dsk-card-head"><i class="bi bi-cpu me-2"></i>Linked parts (from Assets)</h6>
              <div id="dskAssetParts" class="small"></div>
            </div>
          </div>
          <div class="col-md-6">
            <div class="detail-card dsk-card p-3 rounded-3 bg-light-subtle h-100">
              <h6 class="dsk-card-head"><i class="bi bi-clock-history me-2"></i>History</h6>
              <div id="dskAssetHistory" class="ah-scroll"></div>
            </div>
          </div>
          <?php endif; ?>
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
        <button type="button" class="btn btn-primary" data-dsk-action="edit" data-perm="desktops.edit">
          <i class="bi bi-pencil-square me-1"></i>Edit
        </button>
      </div>
    </div>
  </div>
</div>

<!-- ======================================================================
     ADD / EDIT DESKTOP
     ====================================================================== -->
<div class="modal fade" id="desktopFormModal" tabindex="-1" aria-labelledby="dskFormTitle" aria-hidden="true" data-bs-backdrop="static">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl">
    <form class="modal-content border-0 shadow-lg" id="desktopForm" novalidate>
      <input type="hidden" name="desktop_id" value="">

      <div class="modal-header dsk-modal-head">
        <h5 class="modal-title" id="dskFormTitle"><i class="bi bi-pc-display me-2"></i>Add Desktop</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body p-4">
        <div class="alert alert-danger py-2 small d-none" id="dskFormError" role="alert"></div>

        <h6 class="dsk-d-head"><i class="bi bi-person-badge me-2"></i>Identity</h6>
        <div class="row g-3 mb-4">
          <div class="col-md-4">
            <label class="form-label" for="dskFComputer">PC Name <span class="text-danger">*</span></label>
            <input type="text" class="form-control" id="dskFComputer" name="computer_name" maxlength="255" required>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="dskFArea">Area <span class="text-danger">*</span></label>
            <!-- Area: puwedeng i-type; may suggestion list (lumalabas agad kahit
                 wala pang laman). Tanggap lang kapag nasa listahan. -->
            <div class="dsk-combo">
              <input type="text" class="form-control" id="dskFArea" autocomplete="off" required
                     placeholder="Type or choose an area"
                     role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="dskFAreaList">
              <input type="hidden" name="desktop_area_id" value="">
              <ul class="dsk-combo-list" id="dskFAreaList" role="listbox">
                <?php while ($dskAreas && $a = $dskAreas->fetch_assoc()): ?>
                  <li role="option" data-id="<?= (int) $a['desktop_area_id'] ?>"><?= $dskE($a['area']) ?></li>
                <?php endwhile; ?>
                <li class="dsk-combo-empty" aria-disabled="true">No matching area</li>
              </ul>
              <div class="invalid-feedback">Choose an area from the list.</div>
            </div>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="dskFTag">Tag Number</label>
            <input type="text" class="form-control" id="dskFTag" name="tag_number" maxlength="255">
          </div>
        </div>

        <h6 class="dsk-d-head"><i class="bi bi-cpu me-2"></i>Hardware</h6>
        <div class="row g-3 mb-4">
          <div class="col-md-4">
            <label class="form-label" for="dskFCpu">CPU <span class="text-danger">*</span></label>
            <input type="text" class="form-control" id="dskFCpu" name="cpu" maxlength="255" required>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="dskFRam">RAM <span class="text-danger">*</span></label>
            <input type="text" class="form-control" id="dskFRam" name="ram" maxlength="255" required>
          </div>
          <div class="col-md-4">
            <label class="form-label" for="dskFMobo">Motherboard</label>
            <input type="text" class="form-control" id="dskFMobo" name="motherboard" maxlength="255">
          </div>
          <div class="col-md-6">
            <label class="form-label" for="dskFRom">Storage w/ Serial</label>
            <input type="text" class="form-control" id="dskFRom" name="rom_w_serial" maxlength="255">
          </div>
          <div class="col-md-6">
            <label class="form-label" for="dskFMonitor">Monitor w/ Serial</label>
            <input type="text" class="form-control" id="dskFMonitor" name="monitor_w_serial" maxlength="255">
          </div>
        </div>

        <h6 class="dsk-d-head"><i class="bi bi-keyboard me-2"></i>Peripherals</h6>
        <div class="row g-3 mb-4">
          <div class="col-md-4">
            <label class="form-label" for="dskFKeyboard">Keyboard</label>
            <input type="text" class="form-control" id="dskFKeyboard" name="keyboard" maxlength="255">
          </div>
          <div class="col-md-4">
            <label class="form-label" for="dskFMouse">Mouse</label>
            <input type="text" class="form-control" id="dskFMouse" name="mouse" maxlength="255">
          </div>
          <div class="col-md-4">
            <label class="form-label" for="dskFAvr">AVR</label>
            <input type="text" class="form-control" id="dskFAvr" name="avr" maxlength="255">
          </div>
        </div>

        <h6 class="dsk-d-head"><i class="bi bi-hdd-network me-2"></i>Network &amp; Software</h6>
        <div class="row g-3 mb-4">
          <div class="col-md-3">
            <label class="form-label" for="dskFIp">IP Address</label>
            <input type="text" class="form-control" id="dskFIp" name="ip_address" maxlength="15" placeholder="192.168.0.10">
          </div>
          <div class="col-md-3">
            <label class="form-label" for="dskFMac">MAC Address</label>
            <input type="text" class="form-control" id="dskFMac" name="mac_address" maxlength="17" placeholder="AA:BB:CC:DD:EE:FF">
          </div>
          <div class="col-md-4">
            <label class="form-label" for="dskFWinKey">Windows Key</label>
            <input type="text" class="form-control" id="dskFWinKey" name="windows_key" maxlength="255">
          </div>
          <div class="col-md-2">
            <label class="form-label" for="dskFAv">Antivirus</label>
            <select class="form-select" id="dskFAv" name="antivirus">
              <option value="YES">YES</option>
              <option value="NO">NO</option>
              <option value="NONE">NONE</option>
            </select>
          </div>
        </div>

        <h6 class="dsk-d-head"><i class="bi bi-card-text me-2"></i>Remarks</h6>
        <textarea class="form-control" name="remarks" rows="3" placeholder="Defects, notes, etc."></textarea>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="dskFormSave">
          <span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span>
          <span class="dsk-save-label">Save Desktop</span>
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ======================================================================
     ASSIGN / REASSIGN USER
     ====================================================================== -->
<div class="modal fade" id="desktopAssignModal" tabindex="-1" aria-labelledby="dskAssignTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content border-0 shadow-lg">

      <div class="modal-header dsk-modal-head">
        <h5 class="modal-title" id="dskAssignTitle"><i class="bi bi-person-gear me-2"></i>Re/assign User</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body p-4">
        <div class="alert alert-danger py-2 small d-none" id="dskAssignError" role="alert"></div>

        <div class="small text-muted mb-1" id="dskAssignSummary">—</div>
        <ul class="dsk-assign-list mb-4" id="dskAssignList"></ul>

        <label class="form-label" for="dskAssignUser">Assign to</label>
        <select class="form-select" id="dskAssignUser">
          <option value=""></option>
          <?php while ($dskUsers && $u = $dskUsers->fetch_assoc()): ?>
            <option value="<?= (int) $u['user_id'] ?>"
                    data-meta="<?= $dskE(trim(($u['position'] ?? '') . ' · ' . ($u['department'] ?? ''), ' ·')) ?>">
              <?= $dskE($u['fullname']) ?>
            </option>
          <?php endwhile; ?>
        </select>
      </div>

      <div class="modal-footer justify-content-between">
        <button type="button" class="btn btn-outline-danger" id="dskUnassignBtn">
          <i class="bi bi-person-x me-1"></i>Remove user
        </button>
        <div class="d-flex gap-2">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="button" class="btn btn-primary" id="dskAssignBtn" disabled>
            <span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span>
            Assign
          </button>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- ======================================================================
     RIGHT-CLICK MENU
     ====================================================================== -->
<!-- ===== QR NG ISANG DESKTOP ===== -->
<div class="modal fade" id="dskQrModal" tabindex="-1" aria-labelledby="dskQrTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-sm">
    <div class="modal-content border-0 shadow-lg">

      <div class="modal-header dsk-modal-head">
        <h5 class="modal-title text-truncate" id="dskQrTitle"><i class="fas fa-qrcode me-2"></i>QR Code</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body text-center p-4">
        <img id="dskQrImg" class="dsk-qr-full" src="" alt="QR code">
        <div class="small text-muted mt-2" id="dskQrSub"></div>
      </div>

      <div class="modal-footer justify-content-center gap-1">
        <a id="dskQrOpen" href="#" target="_blank" class="btn btn-sm btn-outline-secondary" title="Open in new tab">
          <i class="bi bi-box-arrow-up-right me-1"></i>New tab
        </a>
        <a id="dskQrDownload" href="#" download class="btn btn-sm btn-outline-secondary" title="Download PNG">
          <i class="bi bi-download me-1"></i>Download
        </a>
        <button type="button" id="dskQrPrint" class="btn btn-sm btn-primary">
          <i class="bi bi-printer me-1"></i>Print
        </button>
      </div>

    </div>
  </div>
</div>

<!-- ===== GENERATE QR: may problema ===== -->
<div class="modal fade" id="dskQrProblemModal" tabindex="-1" aria-labelledby="dskQrProblemTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
    <div class="modal-content border-0 shadow-lg">

      <div class="modal-header dsk-modal-head">
        <h5 class="modal-title" id="dskQrProblemTitle"><i class="bi bi-exclamation-triangle me-2"></i>Generate QR: some problems</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body p-4">
        <p class="mb-2 fw-semibold" id="dskQrProblemSummary"></p>
        <ul class="small text-danger mb-3 ps-3" id="dskQrProblemList"></ul>
        <p class="small text-muted mb-0">Items that worked were saved. Fix the problem, then click Generate QR again to retry the rest.</p>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-primary" data-bs-dismiss="modal">OK</button>
      </div>

    </div>
  </div>
</div>

<div id="desktopContextMenu" class="dsk-context-menu" role="menu">
  <button type="button" role="menuitem" data-ctx="view"><i class="bi bi-eye me-2"></i>View details</button>
  <button type="button" role="menuitem" data-ctx="edit" data-perm="desktops.edit"><i class="bi bi-pencil-square me-2"></i>Edit</button>
  <button type="button" role="menuitem" data-ctx="assign" data-perm="desktops.assign"><i class="bi bi-person-gear me-2"></i>Re/assign user</button>
</div>
