<!--
  ============================================================================
   ITEM DETAILS MODAL (may Previous / Next na arrow)
  ============================================================================
   ANO ITO : Pop-up ng detalye ng item kapag na-click ang row sa inventory
             table. May ‹ sa kaliwa at › sa kanan para lumipat sa naunang /
             susunod na item nang hindi isinasara ang modal.
   GAMIT   : include __DIR__ . '/includes/inv_modal.php';  (kasama ng inv_js.php)
             Click ng arrow, o ArrowLeft / ArrowRight sa keyboard.
   DATA    : Pinupuno ng fillItemModal() sa inv_js.php mula sa data-* ng <tr>.
   OUTPUT  : Modal #itemDetailsModal, buttons #itemPrevBtn / #itemNextBtn,
             counter #itemNavCounter ("12 / 299").
  ============================================================================
-->
<style>
  /* Fixed sa screen (hindi sa modal), kaya hindi gumagalaw kahit magbago
     ang taas ng modal kada item. 400px = kalahati ng modal-lg (800px). */
  #itemDetailsModal .item-nav-btn {
    position: fixed; top: 50%; transform: translateY(-50%); z-index: 1060;
    width: 44px; height: 44px; border-radius: 50%; border: 0;
    background: #fff; color: #1E3A8A; box-shadow: 0 2px 10px rgba(0,0,0,.25);
    display: flex; align-items: center; justify-content: center; font-size: 1.1rem;
  }
  #itemDetailsModal .item-nav-btn:hover:not(:disabled) { background: #1E3A8A; color: #fff; }
  #itemDetailsModal .item-nav-btn:disabled { opacity: .35; cursor: not-allowed; }
  #itemDetailsModal .item-nav-prev { left:  calc(50% - 400px - 60px); }
  #itemDetailsModal .item-nav-next { right: calc(50% - 400px - 60px); }
  /* Maliit na screen: walang espasyo sa gilid ng modal, kaya sa gilid ng screen */
  @media (max-width: 991.98px) {
    #itemDetailsModal .item-nav-prev { left: 6px; }
    #itemDetailsModal .item-nav-next { right: 6px; }
    #itemDetailsModal .item-nav-btn  { width: 36px; height: 36px; opacity: .9; }
  }
  #itemDetailsModal .item-nav-counter { font-size: .85rem; opacity: .85; }
</style>

<div class="modal fade modal-lg" id="itemDetailsModal" tabindex="-1" aria-hidden="true">

  <!-- PREVIOUS / NEXT ARROWS (labas ng .modal-dialog para fixed sa screen;
       ang .modal-dialog ay may transform habang nag-a-animate) -->
  <button type="button" id="itemPrevBtn" class="item-nav-btn item-nav-prev" title="Previous item (←)" aria-label="Previous item">
    <i class="fas fa-chevron-left"></i>
  </button>
  <button type="button" id="itemNextBtn" class="item-nav-btn item-nav-next" title="Next item (→)" aria-label="Next item">
    <i class="fas fa-chevron-right"></i>
  </button>

  <div class="modal-dialog modal-dialog-centered" >
    <div class="modal-content border-0 shadow-lg">

      <div class="modal-header bg-gradient-primary text-white py-3 px-4">
        <h5 class="modal-title fw-bold">
          <i class="fas fa-info-circle me-2"></i>Item Details
        </h5>
        <span id="itemNavCounter" class="item-nav-counter ms-auto me-3"></span>
        <button type="button" class="btn-close btn-close-white m-0" data-bs-dismiss="modal"></button>
      </div>

      <div class="modal-body p-4">
        <div class="row g-4">

          <!-- LEFT -->
          <div class="col-md-4">
              <!-- QR CODE -->
            <div class="detail-card p-3 rounded-3 bg-light-subtle">
              <h6 class="text-primary fw-bold border-bottom pb-2 mb-3">
                <i class="fa-solid fa-qrcode"></i> QR Code
              </h6>

              <img id="modalQrImage" src="" alt="QR Code" class="mb-4"
                  style="max-width:200px; display:none; border:1px solid #ddd; padding:2px;">

              <p id="modalQrEmpty" class="text-muted mb-0">No QR available</p>
            </div>
          </div>

          <div class="col-md-4">
            <div class="detail-card p-3 rounded-3 bg-light-subtle">
              <h6 class="text-primary fw-bold border-bottom pb-2 mb-3">
                <i class="fas fa-tag me-2"></i>Basic Information
              </h6>

              <div class="mb-2">
                <label class="text-muted small">Code</label>
                <p id="modalItemCode" class="fw-semibold mb-0">—</p>
              </div>

              <div class="mb-2">
                <label class="text-muted small">Item Name</label>
                <p id="modalItemName" class="fw-semibold mb-0">—</p>
              </div>

              <div class="mb-2">
                <label class="text-muted small">Brand</label>
                <p id="modalItemBrand" class="fw-semibold mb-0">—</p>
              </div>

              <div class="mb-2">
                <label class="text-muted small">Model</label>
                <p id="modalItemModel" class="fw-semibold mb-0">—</p>
              </div>
            </div>
          </div>

          <!-- RIGHT -->
          <div class="col-md-4">
            <div class="detail-card p-3 rounded-3 bg-light-subtle">
              <h6 class="text-primary fw-bold border-bottom pb-2 mb-3">
                <i class="fas fa-cube me-2"></i>Inventory Details
              </h6>

              <div class="mb-2">
                <label class="text-muted small">Serial</label>
                <p id="modalItemSerial" class="fw-semibold mb-0">—</p>
              </div>

              <div class="mb-2">
                <label class="text-muted small">Quantity</label>
                <p id="modalItemQty" class="fw-semibold mb-0">—</p>
              </div>

              <div class="mb-2">
                <label class="text-muted small">Received</label>
                <p id="modalItemReceived" class="fw-semibold mb-0">—</p>
              </div>

              <div class="mb-2">
                <label class="text-muted small">Date Purchased</label>
                <p id="modalItemPurchased" class="fw-semibold mb-0">—</p>
              </div>

              <div class="mb-2">
                <label class="text-muted small">Type</label>
                <p id="modalItemType" class="fw-semibold mb-0">—</p>
              </div>
            </div>
          </div>



          <?php if (!empty($assetOn)): ?>
          <!-- STATUS / MAY HAWAK / LOCATION + HISTORY (assets/js/asset_tools.js: assetDetailsFill) -->
          <div class="col-12">
            <div class="detail-card p-3 rounded-3 bg-light-subtle">
              <h6 class="text-primary fw-bold border-bottom pb-2 mb-3 d-flex justify-content-between align-items-center">
                <span><i class="bi bi-geo-alt me-2"></i>Status &amp; Whereabouts</span>
                <button type="button" class="btn btn-sm btn-outline-primary" id="modalAssetStatusBtn" data-perm="assets.status">
                  <i class="bi bi-flag me-1"></i>Change status / location
                </button>
              </h6>
              <div id="modalAssetStatus"></div>
            </div>
          </div>
          <?php endif; ?>

          <!-- LAPTOP / SYSTEM UNIT SPECS -->
          <div class="col-12" id="pcSpecsSection" style="display:none;">
            <div class="detail-card p-3 rounded-3 bg-light-subtle">
              <h6 class="text-primary fw-bold border-bottom pb-2 mb-3">
                <i class="fas fa-desktop me-2"></i>Laptop / PC Specs
              </h6>

              <div class="row">

                <div class="col-md-3">
                  <label class="text-muted small">CPU</label>
                  <p id="modalCpu">—</p>
                </div>

                <div class="col-md-3">
                  <label class="text-muted small">RAM</label>
                  <p id="modalRam">—</p>
                </div>

                <div class="col-md-3">
                  <label class="text-muted small">ROM</label>
                  <p id="modalRom">—</p>
                </div>

                <div class="col-md-3">
                  <label class="text-muted small">Motherboard</label>
                  <p id="modalMotherboard">—</p>
                </div>

                <div class="col-md-3">
                  <label class="text-muted small">OS</label>
                  <p id="modalOs">—</p>
                </div>

                <div class="col-md-3">
                  <label class="text-muted small">OS Key</label>
                  <p id="modalKey">—</p>
                </div>

                <div class="col-md-3">
                  <label class="text-muted small">Antivirus</label>
                  <p id="modalAntivirus">—</p>
                </div>

                <div class="col-md-3">
                  <label class="text-muted small">Computer Name</label>
                  <p id="modalCompName">—</p>
                </div>

              </div>
            </div>
          </div>
          <!-- DESCRIPTION -->
          <div class="col-12 mt-2">
            <div class="detail-card p-3 rounded-3 bg-light-subtle">
              <h6 class="text-primary mb-3 fw-bold border-bottom pb-2 d-flex justify-content-between align-items-center">
                  <span>
                      <i class="fas fa-align-left me-2"></i>Description
                  </span>

                  <!-- <span id="modalItemStatus">—</span> -->
              </h6>
              <p class="mb-0" id="modalItemDesc" style="white-space: pre-wrap; line-height: 1.6;">—</p>
                <div class="mt-3">
              </div>
            </div>
          </div>
          <?php if (!empty($assetOn)): ?>
          <!-- HISTORY (asset_move_tb): sino ang humawak, kailan, saan -->
          <div class="col-12">
            <div class="detail-card p-3 rounded-3 bg-light-subtle">
              <h6 class="text-primary fw-bold border-bottom pb-2 mb-3"><i class="bi bi-clock-history me-2"></i>History</h6>
              <div id="modalAssetHistory" class="ah-scroll"></div>
            </div>
          </div>
          <?php endif; ?>
        </div>
      </div>

      <div class="modal-footer bg-light">
        <button class="btn btn-outline-secondary" data-bs-dismiss="modal">
          Close
        </button>
      </div>

    </div>
  </div>
</div>