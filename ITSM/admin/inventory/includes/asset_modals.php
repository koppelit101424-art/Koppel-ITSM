<?php
/*
 * ============================================================================
 *  ASSET MODALS  (Change status / location / desktop)
 * ============================================================================
 *  ANO ITO : Iisang pop-up para sa isa o maraming item:
 *              Status    -> Normal | In Repair | Missing | Retired | Disposed
 *              Location  -> Koppel, HIMC, Canlubang Warehouse, ...
 *              Desktop   -> ikabit sa isang PC (part) o alisin
 *              Note      -> dahilan; kasama sa History
 *            Ang "Keep as is" ay hindi gagalawin ang field na iyon.
 *
 *  GAMIT   : <?php include __DIR__ . '/includes/asset_modals.php'; ?>
 *            window.openAssetStatus([item_id, ...])   (assets/js/asset_tools.js)
 *
 *  DATA    : Pagpipilian: GET ?ajax=asset_options (kapag binuksan)
 *            Save: POST ?ajax=asset_update
 *  OUTPUT  : HTML ng modal #assetStatusModal
 * ============================================================================
 */
?>
<div class="modal fade" id="assetStatusModal" tabindex="-1" aria-labelledby="asmTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content border-0 shadow-lg" id="asmForm" novalidate>
      <div class="modal-header bg-gradient-primary text-white">
        <div class="min-w-0">
          <h5 class="modal-title fw-bold mb-0" id="asmTitle"><i class="bi bi-flag me-2"></i>Change status / location</h5>
          <div class="small text-white-50 text-truncate" id="asmSub">—</div>
        </div>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label fw-semibold" for="asmLife">Status</label>
          <select class="form-select" id="asmLife" name="lifecycle"></select>
          <div class="form-text" id="asmLifeHint">In Repair / Missing / Retired / Disposed items cannot be issued until set back to Normal.</div>
        </div>

        <div class="mb-3">
          <label class="form-label fw-semibold" for="asmLoc">Location</label>
          <select class="form-select" id="asmLoc" name="location_id"></select>
          <div class="form-text">Where the item is kept (storage / site). Who holds it comes from the Issuance.</div>
        </div>

        <div class="mb-3">
          <label class="form-label fw-semibold" for="asmDesk">Installed in desktop</label>
          <select class="form-select" id="asmDesk" name="desktop_id"></select>
          <div class="form-text">For parts (RAM, SSD, monitor ...). Only a single unit in stock can be installed; it leaves the stock while installed.</div>
        </div>

        <div class="mb-1">
          <label class="form-label fw-semibold" for="asmNote">Note <span class="text-muted fw-normal">(shown in History)</span></label>
          <textarea class="form-control" id="asmNote" name="note" rows="2" maxlength="1000"
                    placeholder="e.g. Sent to Acer service center, ref #1234"></textarea>
        </div>
        <div class="alert alert-warning small mt-3 mb-0 d-none" id="asmSkipped"></div>
      </div>

      <div class="modal-footer bg-light">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="asmSave"><i class="bi bi-check2 me-1"></i>Save</button>
      </div>
    </form>
  </div>
</div>
