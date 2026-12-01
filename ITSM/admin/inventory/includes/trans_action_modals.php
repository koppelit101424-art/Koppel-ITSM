<?php
/*
 * ============================================================================
 *  ISSUANCE ACTION MODALS (admin lang)
 * ============================================================================
 *  ANO ITO : Mga pop-up ng right-click menu sa Issuance page:
 *              #trnEditModal   -> Edit Transaction (Reason, Remarks, Action, Qty)
 *              #trnReturnModal -> Return Item (Qty, Petsa, Remarks)
 *
 *  GAMIT   : <?php include __DIR__ . '/includes/trans_action_modals.php'; ?>
 *            Ang galaw (AJAX save) ay nasa assets/js/issuance.js.
 *
 *  DATA    : Pinupuno ng JS mula sa data-* ng napiling row.
 *            Save -> ?ajax=update_transaction / ?ajax=return_transaction
 *
 *  OUTPUT  : HTML lang ng mga modal.
 * ============================================================================
 */
require_once __DIR__ . '/issuance_helpers.php';      // issuance_reason_fields()
?>
<!-- ===== EDIT TRANSACTION ===== -->
<div class="modal fade" id="trnEditModal" tabindex="-1" aria-labelledby="trnEditTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content border-0 shadow-lg" id="trnEditForm" novalidate>
      <div class="modal-header trn-modal-head">
        <h5 class="modal-title" id="trnEditTitle"><i class="bi bi-pencil-square me-2"></i>Edit Transaction</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body p-4">
        <div class="alert alert-danger py-2 small d-none" role="alert" data-error></div>
        <input type="hidden" name="transaction_id">

        <div class="trn-modal-info mb-3" data-info></div>

        <div class="row g-3">
          <div class="col-6">
            <label class="form-label" for="trnEditAction">Action <span class="text-danger">*</span></label>
            <select class="form-select" id="trnEditAction" name="action" required>
              <option value="issued">Issued</option>
              <option value="borrowed">Borrowed</option>
              <option value="returned">Returned</option>
            </select>
          </div>
          <div class="col-6">
            <label class="form-label" for="trnEditQty">Quantity <span class="text-danger">*</span></label>
            <input type="number" class="form-control" id="trnEditQty" name="quantity" min="1" step="1" required>
          </div>
          <div class="col-12"><?= issuance_reason_fields('trnEditReason', false) ?></div>
          <div class="col-12">
            <label class="form-label" for="trnEditRemarks">Remarks <span class="text-muted small">(additional info)</span></label>
            <textarea class="form-control" id="trnEditRemarks" name="remarks" rows="3"></textarea>
          </div>
        </div>
        <div class="form-text mt-2">Setting the action to <b>Returned</b> fills in today as the return date (if none yet). Stock is not changed here; use <b>Return</b> for that.</div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" data-save>
          <span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span>Save Changes
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ===== RETURN ITEM ===== -->
<div class="modal fade" id="trnReturnModal" tabindex="-1" aria-labelledby="trnReturnTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content border-0 shadow-lg" id="trnReturnForm" novalidate>
      <div class="modal-header trn-modal-head">
        <h5 class="modal-title" id="trnReturnTitle"><i class="bi bi-arrow-counterclockwise me-2"></i>Return Item</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body p-4">
        <div class="alert alert-danger py-2 small d-none" role="alert" data-error></div>
        <input type="hidden" name="transaction_id">

        <div class="trn-modal-info mb-3" data-info></div>

        <div class="row g-3">
          <div class="col-6">
            <label class="form-label" for="trnRetIssued">Quantity Borrowed / Issued</label>
            <input type="number" class="form-control" id="trnRetIssued" readonly tabindex="-1">
          </div>
          <div class="col-6">
            <label class="form-label" for="trnRetQty">Quantity Returned <span class="text-danger">*</span></label>
            <input type="number" class="form-control" id="trnRetQty" name="quantity_returned" min="1" step="1" required>
          </div>
          <div class="col-6">
            <label class="form-label" for="trnRetDate">Date Returned <span class="text-danger">*</span></label>
            <input type="date" class="form-control" id="trnRetDate" name="date_returned" required>
          </div>
          <div class="col-12">
            <label class="form-label" for="trnRetRemarks">Remarks</label>
            <textarea class="form-control" id="trnRetRemarks" name="remarks" rows="3"></textarea>
          </div>
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" data-save>
          <span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span>Submit Return
        </button>
      </div>
    </form>
  </div>
</div>

<!--
  ============================================================================
   RETURN ITEMS (ilang item ng isang issuance)
  ============================================================================
   ANO ITO : Right-click sa issuance (o sa item nito) -> Return. Lahat ng
             hindi pa naibabalik na item ng issuance, may checkbox at
             "Qty to return" bawat isa. Lahat o wala ang save.
   DATA    : POST index.php?ajax=return_items (crud/return_items.php)
   OUTPUT  : Toast; refresh ng listahan; puwedeng i-print agad ang
             Returned Asset Form ng mga naibalik (print_issuance&returned=1)
  ============================================================================
-->
<div class="modal fade" id="trnReturnManyModal" tabindex="-1" aria-labelledby="trnReturnManyTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
    <form class="modal-content border-0 shadow-lg" id="trnReturnManyForm" novalidate style="overflow:hidden">
      <div class="modal-header trn-modal-head">
        <h5 class="modal-title" id="trnReturnManyTitle"><i class="bi bi-arrow-counterclockwise me-2"></i>Return Items</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body p-4">
        <div class="alert alert-danger py-2 small d-none" role="alert" data-error></div>
        <div class="trn-modal-info mb-3" data-info></div>

        <div class="trn-rm-wrap mb-3">
          <table class="table table-sm align-middle mb-0 trn-rm-table">
            <thead>
              <tr>
                <th style="width:2rem"><input type="checkbox" class="form-check-input" id="trnRmAll" aria-label="Select all items"></th>
                <th>Item</th>
                <th class="text-end">With user</th>
                <th style="width:7rem">Qty to return</th>
              </tr>
            </thead>
            <tbody></tbody>
          </table>
        </div>

        <div class="row g-3">
          <div class="col-md-5">
            <label class="form-label" for="trnRmDate">Date Returned <span class="text-danger">*</span></label>
            <input type="date" class="form-control" id="trnRmDate" name="date_returned" required>
          </div>
          <div class="col-md-7 d-flex align-items-end">
            <div class="form-check mb-2">
              <input class="form-check-input" type="checkbox" id="trnRmPrint" data-perm="tx.print">
              <label class="form-check-label" for="trnRmPrint">Print the Returned Asset Form after saving</label>
            </div>
          </div>
          <div class="col-12">
            <label class="form-label" for="trnRmRemarks">Remarks</label>
            <textarea class="form-control" id="trnRmRemarks" name="remarks" rows="2"></textarea>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <span class="me-auto small text-muted" data-count></span>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" data-save>
          <span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span><span data-label>Return items</span>
        </button>
      </div>
    </form>
  </div>
</div>
<style>
#trnReturnManyModal .trn-rm-wrap { border: 1px solid #e2e8f0; border-radius: .6rem; max-height: 320px; overflow: auto; }
#trnReturnManyModal .trn-rm-table thead th { position: sticky; top: 0; background: #f8fafc; font-size: .72rem; text-transform: uppercase; color: #475569; }
#trnReturnManyModal .trn-rm-table td { font-size: .8125rem; }
#trnReturnManyModal .trn-rm-sub { color: #64748b; font-size: .75rem; }
#trnReturnManyModal tr.trn-rm-off td:not(:first-child) { opacity: .5; }
</style>

<!--
  ============================================================================
   EDIT ISSUANCE (buong issuance, hindi bawat item)
  ============================================================================
   ANO ITO : Right-click sa issuance (o sa item nito) -> Edit Issuance.
             Issue / Borrow, petsa at iisang remarks ng buong form, at ang
             qty ng bawat item na hawak pa ng user (gumagalaw ang stock).
             Ang naibalik na ay nakikita pero hindi na binabago.
   DATA    : POST index.php?ajax=update_issuance (crud/edit_issuance.php)
  ============================================================================
-->
<div class="modal fade" id="trnEditIssModal" tabindex="-1" aria-labelledby="trnEditIssTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
    <form class="modal-content border-0 shadow-lg" id="trnEditIssForm" novalidate style="overflow:hidden">
      <div class="modal-header trn-modal-head">
        <h5 class="modal-title" id="trnEditIssTitle"><i class="bi bi-pencil-square me-2"></i>Edit Issuance</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body p-4">
        <div class="alert alert-danger py-2 small d-none" role="alert" data-error></div>
        <input type="hidden" name="issuance_id">
        <div class="trn-modal-info mb-3" data-info></div>

        <div class="row g-3 mb-3">
          <div class="col-md-6">
            <label class="form-label" for="trnEiAction">Type <span class="text-danger">*</span></label>
            <select class="form-select" id="trnEiAction" name="action" required>
              <option value="issued">Issued</option>
              <option value="borrowed">Borrowed</option>
            </select>
          </div>
          <div class="col-md-6">
            <label class="form-label" for="trnEiDate">Date <span class="text-danger">*</span></label>
            <input type="date" class="form-control" id="trnEiDate" name="action_date" required>
          </div>
          <div class="col-12"><?= issuance_reason_fields('trnEiReason', false) ?></div>
          <div class="col-12">
            <label class="form-label" for="trnEiRemarks">Remarks <span class="text-muted small">(additional info, for the whole issuance)</span></label>
            <textarea class="form-control" id="trnEiRemarks" name="remarks" rows="2"></textarea>
          </div>
        </div>

        <div class="trn-rm-wrap">
          <table class="table table-sm align-middle mb-0 trn-rm-table">
            <thead><tr><th>Item</th><th>Status</th><th style="width:7rem">Qty</th></tr></thead>
            <tbody></tbody>
          </table>
        </div>
        <div class="form-text mt-2">Changing a quantity updates the stock in Assets. To give items back, use <b>Return items</b>.</div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" data-save>
          <span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span>Save Changes
        </button>
      </div>
    </form>
  </div>
</div>
<style>
#trnEditIssModal .trn-rm-wrap { border: 1px solid #e2e8f0; border-radius: .6rem; max-height: 300px; overflow: auto; }
#trnEditIssModal .trn-rm-table thead th { position: sticky; top: 0; background: #f8fafc; font-size: .72rem; text-transform: uppercase; color: #475569; }
#trnEditIssModal .trn-rm-table td { font-size: .8125rem; }
#trnEditIssModal .trn-rm-sub { color: #64748b; font-size: .75rem; }
</style>
