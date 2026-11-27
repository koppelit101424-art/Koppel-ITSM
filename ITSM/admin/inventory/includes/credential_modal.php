<?php
/*
 * ============================================================================
 *  CREDENTIALS - POP-UP (Details + Add / Edit)
 * ============================================================================
 *  ANO ITO : Iisang Bootstrap modal na may dalawang anyo:
 *              Details   -> click sa row: lahat ng detalye; 👁 / ⧉ ng
 *                           password; ‹ › (o ← →) para sa susunod na row
 *              Add / Edit -> form sa loob din ng pop-up (walang lipat ng page)
 *            Lahat ay AJAX (assets/js/credentials.js).
 *
 *  GAMIT   : include sa creds_table.php. Mga kailangan:
 *              $showAdminActions        -> may Edit / Delete (naka-gray kapag
 *                                          walang permission: data-perm)
 *              cred_categories()        -> pagpipilian ng Category
 *
 *  DATA    : index.php?ajax=credential_get | credential_secret |
 *                           credential_save | credential_delete
 *
 *  OUTPUT  : HTML ng #credModal
 * ============================================================================
 */
?>
<div class="modal fade cred-modal" id="credModal" tabindex="-1" aria-labelledby="credMTitle" aria-hidden="true" data-mode="view">

  <!-- ‹ › nasa labas ng .modal-dialog para naka-fixed sa screen (Details lang) -->
  <button type="button" id="credPrevBtn" class="cred-nav-btn cred-nav-prev" title="Previous (←)" aria-label="Previous credential">
    <i class="bi bi-chevron-left"></i>
  </button>
  <button type="button" id="credNextBtn" class="cred-nav-btn cred-nav-next" title="Next (→)" aria-label="Next credential">
    <i class="bi bi-chevron-right"></i>
  </button>

  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
    <div class="modal-content border-0 shadow-lg">

      <!-- ================= HEADER ================= -->
      <div class="modal-header cred-m-head">
        <div class="d-flex align-items-center gap-3 min-w-0">
          <span class="cred-m-avatar" id="credMAvatar"><i class="bi bi-key"></i></span>
          <div class="min-w-0">
            <h5 class="modal-title mb-0 text-truncate" id="credMTitle">Credential</h5>
            <div class="small cred-m-sub text-truncate" id="credMSub"></div>
          </div>
        </div>
        <span id="credNavCounter" class="cred-nav-counter ms-auto me-3"></span>
        <button type="button" class="btn-close btn-close-white m-0" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <!-- ================= DETAILS ================= -->
      <div class="modal-body p-4 cred-pane cred-pane-view">
        <div class="cred-m-loading text-center text-muted py-5 d-none" id="credMLoading">
          <span class="spinner-border spinner-border-sm me-2"></span>Loading...
        </div>
        <div id="credMView">
          <div class="cred-m-grid">
            <div class="cred-m-field">
              <label>Username</label>
              <div class="cred-m-value"><span class="cred-mono" data-v="username"></span>
                <button type="button" class="cred-ico cred-m-copy" data-copy-field="username" title="Copy username" aria-label="Copy username"><i class="bi bi-copy"></i></button></div>
            </div>
            <div class="cred-m-field">
              <label>Password</label>
              <div class="cred-m-value cred-m-pw"><span class="cred-mono cred-m-pw-value" data-v="password" aria-live="polite">••••••••</span>
                <button type="button" data-perm="creds.reveal" class="cred-ico cred-m-reveal" title="Show password" aria-label="Show password"><i class="bi bi-eye"></i></button>
                <button type="button" data-perm="creds.reveal" class="cred-ico cred-m-copy-pw" title="Copy password" aria-label="Copy password"><i class="bi bi-copy"></i></button></div>
            </div>
            <div class="cred-m-field">
              <label>Link / Host</label>
              <div class="cred-m-value"><span data-v="link"></span>
                <button type="button" class="cred-ico cred-m-copy" data-copy-field="url_link" title="Copy link" aria-label="Copy link"><i class="bi bi-copy"></i></button></div>
            </div>
            <div class="cred-m-field">
              <label>Recovery Email</label>
              <div class="cred-m-value"><span data-v="recovery_email"></span>
                <button type="button" class="cred-ico cred-m-copy" data-copy-field="recovery_email" title="Copy recovery email" aria-label="Copy recovery email"><i class="bi bi-copy"></i></button></div>
            </div>
            <div class="cred-m-field cred-m-wide">
              <label>Description</label>
              <div class="cred-m-value cred-m-text" data-v="description"></div>
            </div>
            <div class="cred-m-field cred-m-wide">
              <label>Remarks</label>
              <div class="cred-m-value cred-m-text" data-v="remarks"></div>
            </div>
          </div>
          <div class="cred-m-meta">
            <span><i class="bi bi-clock-history me-1"></i>Last updated <strong data-v="updated"></strong> by <strong data-v="updated_by"></strong></span>
            <span><i class="bi bi-calendar-plus me-1"></i>Added <span data-v="created"></span></span>
          </div>
        </div>
      </div>

      <!-- ================= ADD / EDIT FORM ================= -->
      <form class="modal-body p-4 cred-pane cred-pane-form" id="credForm" novalidate autocomplete="off">
        <input type="hidden" name="cred_id" value="">
        <div class="row g-3">
          <div class="col-md-7">
            <label class="form-label" for="credFSystem">System name <span class="text-danger">*</span></label>
            <input type="text" class="form-control" id="credFSystem" name="system" maxlength="150" required
                   placeholder="e.g., FIREWALL Cebu, SAP B1 Admin Account">
            <div class="invalid-feedback" data-err="system"></div>
          </div>
          <div class="col-md-5">
            <label class="form-label" for="credFCategory">Category</label>
            <select class="form-select" id="credFCategory" name="category">
              <option value="">Uncategorized</option>
              <?php foreach (cred_categories() as $catName => $catInfo): ?>
                <option value="<?= htmlspecialchars($catName) ?>"><?= htmlspecialchars($catName) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-12">
            <label class="form-label" for="credFDescription">Description</label>
            <input type="text" class="form-control" id="credFDescription" name="description" maxlength="255" placeholder="What is this account for?">
            <div class="invalid-feedback" data-err="description"></div>
          </div>
          <div class="col-md-6">
            <label class="form-label" for="credFUsername">Username <span class="text-danger">*</span></label>
            <input type="text" class="form-control cred-mono-input" id="credFUsername" name="username" maxlength="150" required autocomplete="off">
            <div class="invalid-feedback" data-err="username"></div>
          </div>
          <div class="col-md-6">
            <label class="form-label" for="credFPassword">Password <span class="text-danger">*</span></label>
            <div class="input-group has-validation">
              <input type="password" class="form-control cred-mono-input" id="credFPassword" name="password" maxlength="255" required autocomplete="new-password">
              <button type="button" class="btn btn-outline-secondary" id="credFPwToggle" title="Show password" aria-label="Show password"><i class="bi bi-eye"></i></button>
              <div class="invalid-feedback" data-err="password"></div>
            </div>
          </div>
          <div class="col-md-6">
            <label class="form-label" for="credFUrl">Link / Host</label>
            <input type="text" class="form-control" id="credFUrl" name="url_link" placeholder="https://… or 192.168.1.1">
            <div class="form-text">Links that start with http:// or https:// can be opened from the table.</div>
          </div>
          <div class="col-md-6">
            <label class="form-label" for="credFRecovery">Recovery email</label>
            <input type="text" class="form-control" id="credFRecovery" name="recovery_email" maxlength="150">
            <div class="invalid-feedback" data-err="recovery_email"></div>
          </div>
          <div class="col-12">
            <label class="form-label" for="credFRemarks">Remarks</label>
            <textarea class="form-control" id="credFRemarks" name="remarks" rows="2" maxlength="255" placeholder="e.g., Located at 2nd floor server room."></textarea>
            <div class="invalid-feedback" data-err="remarks"></div>
          </div>
        </div>
      </form>

      <!-- ================= FOOTER ================= -->
      <div class="modal-footer">
        <!-- Details -->
        <?php if ($showAdminActions): ?>
          <button type="button" class="btn btn-outline-danger me-auto cred-only-view" id="credMDelete" data-perm="creds.delete"><i class="bi bi-trash me-1"></i>Delete</button>
        <?php endif; ?>
        <button type="button" class="btn btn-outline-secondary cred-only-view" data-bs-dismiss="modal">Close</button>
        <a href="#" target="_blank" rel="noopener noreferrer" class="btn btn-outline-primary cred-only-view d-none" id="credMOpen"><i class="bi bi-box-arrow-up-right me-1"></i>Open link</a>
        <?php if ($showAdminActions): ?>
          <button type="button" class="btn btn-primary cred-only-view" id="credMEdit" data-perm="creds.edit"><i class="bi bi-pencil-square me-1"></i>Edit</button>
        <?php endif; ?>
        <!-- Add / Edit -->
        <span class="text-muted small me-auto cred-only-form" id="credFHint">* Required</span>
        <button type="button" class="btn btn-outline-secondary cred-only-form" id="credFCancel">Cancel</button>
        <button type="submit" form="credForm" class="btn btn-primary cred-only-form" id="credFSave">
          <span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span>Save
        </button>
      </div>
    </div>
  </div>
</div>
