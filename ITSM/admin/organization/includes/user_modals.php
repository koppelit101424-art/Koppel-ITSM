<?php
/*
 * ============================================================================
 *  USERS - MGA POP-UP (Details, Add / Edit, Change password)
 * ============================================================================
 *  ANO ITO : Lahat ng form ng Users ay pop-up (walang lipat ng page):
 *              #usrDetailModal -> detalye ng user (click sa row)
 *              #usrFormModal   -> Add / Edit (iisang form)
 *              #usrPwModal     -> Change password
 *            Ang Delete at Enable / Disable ay itsmConfirm() (confirm pop-up).
 *
 *  GAMIT   : include sa admin/organization/users.php. Kailangan: $lists
 *            (user_lists()), $showActions, $e
 *
 *  DATA    : index.php?ajax=user_get | user_check_empid | user_save |
 *                           user_password   (includes/user_api.php)
 *
 *  OUTPUT  : HTML ng 3 modal + mga datalist
 * ============================================================================
 */
?>
<?php foreach (['department' => 'usrListDepartment', 'position' => 'usrListPosition', 'area' => 'usrListArea'] as $col => $lid): ?>
<?php
// Position: itago ang mga pangalang department din (hal. "Accounting" na nailagay bilang position)
$deptLower = array_map('mb_strtolower', $lists['department']);
$opts = $col === 'position' ? array_values(array_filter($lists['position'], static fn($v) => !in_array(mb_strtolower($v), $deptLower, true))) : $lists[$col];
?>
<datalist id="<?= $lid ?>"><?php foreach ($opts as $v): ?><option value="<?= $e($v) ?>" data-n="<?= (int) ($lists['counts'][$col][mb_strtolower($v)] ?? 0) ?>"><?php endforeach; ?></datalist>
<?php endforeach; ?>

<!-- ================= DETAILS ================= -->
<div class="modal fade usr-modal" id="usrDetailModal" tabindex="-1" aria-labelledby="usrDName" aria-hidden="true">
  <button type="button" class="up-nav-btn up-nav-prev d-none" data-d-nav="-1" title="Previous user (←)" aria-label="Previous user"><i class="bi bi-chevron-left"></i></button>
  <button type="button" class="up-nav-btn up-nav-next d-none" data-d-nav="1" title="Next user (→)" aria-label="Next user"><i class="bi bi-chevron-right"></i></button>
  <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
    <div class="modal-content border-0 shadow-lg">
      <div class="modal-header usr-m-head">
        <div class="d-flex align-items-center gap-3 min-w-0">
          <span class="usr-avatar usr-avatar-lg" id="usrDAvatar"></span>
          <div class="min-w-0">
            <h5 class="modal-title mb-0 text-truncate" id="usrDName">User</h5>
            <div class="small usr-m-sub text-truncate" id="usrDSub"></div>
          </div>
        </div>
        <button type="button" class="btn-close btn-close-white ms-auto" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body p-4">
        <div class="text-center text-muted py-5 d-none" id="usrDLoading"><span class="spinner-border spinner-border-sm me-2"></span>Loading...</div>
        <div id="usrDBody">
          <div class="usr-d-grid">
            <div><label>Employee ID</label><div data-v="emp_id"></div></div>
            <div><label>Email</label><div data-v="email"></div></div>
            <div><label>Position</label><div data-v="position"></div></div>
            <div><label>Department</label><div data-v="department"></div></div>
            <div><label>Company</label><div data-v="company"></div></div>
            <div><label>Area</label><div data-v="area"></div></div>
            <div><label>User type</label><div data-v="type_label"></div></div>
            <div><label>Status</label><div data-v="status"></div></div>
            <div><label>Date hired</label><div data-v="date_hired"></div></div>
            <div><label>Date resigned</label><div data-v="date_resigned"></div></div>
          </div>
          <div class="usr-d-hist" id="usrDHist"></div>
        </div>
      </div>
      <div class="modal-footer">
        <?php if ($showActions): ?>
          <button type="button" class="btn btn-outline-danger me-auto" id="usrDDelete" data-perm="users.delete"><i class="bi bi-trash me-1"></i>Delete</button>
          <button type="button" class="btn btn-outline-secondary" id="usrDStatus" data-perm="users.edit"></button>
          <button type="button" class="btn btn-outline-secondary" id="usrDPw" data-perm="users.password"><i class="bi bi-key me-1"></i>Change password</button>
        <?php endif; ?>
        <button type="button" class="btn btn-outline-primary d-none" id="usrDProfile"><i class="bi bi-person-circle me-1"></i>View profile</button>
        <?php if ($showActions): ?>
          <button type="button" class="btn btn-primary" id="usrDEdit" data-perm="users.edit"><i class="bi bi-pencil-square me-1"></i>Edit</button>
        <?php else: ?>
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<!-- ================= ADD / EDIT ================= -->
<div class="modal fade usr-modal" id="usrFormModal" tabindex="-1" aria-labelledby="usrFTitle" aria-hidden="true" data-bs-backdrop="static">
  <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
    <form class="modal-content border-0 shadow-lg" id="usrForm" novalidate autocomplete="off" aria-label="User form">
      <div class="modal-header usr-m-head">
        <h5 class="modal-title" id="usrFTitle"><i class="bi bi-person-plus me-2"></i>Add user</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body p-4">
        <input type="hidden" name="id" value="">
        <div class="usr-f-section">Employee</div>
        <div class="row g-3 mb-3">
          <div class="col-md-4">
            <label class="form-label" for="usrFEmp">Employee ID <span class="text-danger">*</span></label>
            <input type="text" class="form-control" id="usrFEmp" name="emp_id" maxlength="50" required>
            <div class="invalid-feedback" data-err="emp_id"></div>
            <div class="form-text usr-empid-msg" id="usrEmpMsg"></div>
          </div>
          <div class="col-md-8">
            <label class="form-label" for="usrFName">Full name <span class="text-danger">*</span></label>
            <input type="text" class="form-control" id="usrFName" name="fullname" maxlength="150" required placeholder="e.g., Dela Cruz, Juan">
            <div class="invalid-feedback" data-err="fullname"></div>
          </div>
          <div class="col-md-6">
            <label class="form-label" for="usrFEmail">Email</label>
            <input type="email" class="form-control" id="usrFEmail" name="email" maxlength="150" placeholder="name@koppel.ph">
            <div class="invalid-feedback" data-err="email"></div>
          </div>
          <div class="col-md-3">
            <label class="form-label" for="usrFHired">Date hired</label>
            <input type="date" class="form-control" id="usrFHired" name="date_hired">
            <div class="invalid-feedback" data-err="date_hired"></div>
          </div>
          <!-- Resigned: naka-tago ang petsa hangga't hindi naka-check -->
          <div class="col-md-3">
            <div class="form-check usr-resign-check">
              <input class="form-check-input" type="checkbox" id="usrFIsResigned">
              <label class="form-check-label" for="usrFIsResigned">Resigned</label>
            </div>
            <div class="usr-resign-date d-none">
              <label class="visually-hidden" for="usrFResigned">Date resigned</label>
              <input type="date" class="form-control" id="usrFResigned" name="date_resigned" aria-label="Date resigned">
              <div class="invalid-feedback" data-err="date_resigned"></div>
            </div>
          </div>
        </div>

        <div class="usr-f-section">Work</div>
        <div class="row g-3 mb-3">
          <!-- POSITION: puwedeng marami. Ang UNA (★ main) ang nasa account; ang iba ay
               dagdag para sa permissions. Click sa chip = gawing main. -->
          <div class="col-md-6">
            <label class="form-label" for="usrFPosIn">Position(s) <span class="text-danger">*</span></label>
            <div class="usr-multi usr-multi-pos" data-multi="positions">
              <div class="usr-multi-chips"></div>
              <input type="text" class="form-control form-control-sm usr-multi-input" id="usrFPosIn" list="usrListPosition" placeholder="Type or pick a position..." autocomplete="off">
            </div>
            <input type="hidden" name="position" id="usrFPos" value="">
            <input type="hidden" name="extra_positions" value="[]">
            <div class="invalid-feedback d-block" data-err="position"></div>
            <div class="invalid-feedback d-block" data-err="extra_positions"></div>
          </div>
          <!-- DEPARTMENT: puwedeng marami. Ang UNA (★ main) ang nasa account; ang iba ay
               dagdag para sa permissions. Click sa chip = gawing main. -->
          <div class="col-md-6">
            <label class="form-label" for="usrFDeptIn">Department(s) <span class="text-danger">*</span></label>
            <div class="usr-multi usr-multi-pos" data-multi="departments">
              <div class="usr-multi-chips"></div>
              <input type="text" class="form-control form-control-sm usr-multi-input" id="usrFDeptIn" list="usrListDepartment" placeholder="Type or pick a department..." autocomplete="off">
            </div>
            <input type="hidden" name="department" id="usrFDept" value="">
            <input type="hidden" name="extra_departments" value="[]">
            <div class="invalid-feedback d-block" data-err="department"></div>
            <div class="invalid-feedback d-block" data-err="extra_departments"></div>
          </div>
          <div class="col-md-6">
            <label class="form-label" for="usrFComp">Company <span class="text-danger">*</span></label>
            <select class="form-select" id="usrFComp" name="company" required>
              <option value="">Choose...</option>
              <?php foreach ($lists['company'] as $c): ?><option value="<?= $e($c) ?>"><?= $e($c) ?></option><?php endforeach; ?>
            </select>
            <div class="invalid-feedback" data-err="company"></div>
          </div>
          <div class="col-md-6">
            <label class="form-label" for="usrFArea">Area</label>
            <input type="text" class="form-control" id="usrFArea" name="area" maxlength="150" list="usrListArea">
            <div class="invalid-feedback" data-err="area"></div>
          </div>
          <!-- DAGDAG (para sa permissions lang; hindi binabago ang position / department sa account) -->
        </div>

        <div class="usr-f-section">Account</div>
        <div class="row g-3">
          <div class="col-md-6">
            <label class="form-label" for="usrFType">User type <span class="text-danger">*</span></label>
            <select class="form-select" id="usrFType" name="user_type" required>
              <?php foreach (user_types() as $k => $t): ?><option value="<?= $e($k) ?>"><?= $e($t) ?></option><?php endforeach; ?>
            </select>
            <div class="invalid-feedback" data-err="user_type"></div>
          </div>
          <div class="col-md-6 usr-only-add">
            <label class="form-label" for="usrFPw">Password</label>
            <div class="input-group has-validation">
              <input type="password" class="form-control" id="usrFPw" name="password" autocomplete="new-password" placeholder="Leave blank to make one">
              <button type="button" class="btn btn-outline-secondary usr-pw-eye" data-for="usrFPw" title="Show password" aria-label="Show password"><i class="bi bi-eye"></i></button>
              <div class="invalid-feedback" data-err="password"></div>
            </div>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <span class="text-muted small me-auto">* Required</span>
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="usrFSave"><span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span>Save</button>
      </div>
    </form>
  </div>
</div>

<!-- ================= CHANGE PASSWORD ================= -->
<div class="modal fade usr-modal" id="usrPwModal" tabindex="-1" aria-labelledby="usrPwTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form class="modal-content border-0 shadow-lg" id="usrPwForm" novalidate autocomplete="off" aria-label="Change password">
      <div class="modal-header usr-m-head">
        <h5 class="modal-title" id="usrPwTitle"><i class="bi bi-key me-2"></i>Change password</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body p-4">
        <input type="hidden" name="id" value="">
        <p class="text-muted small mb-3" id="usrPwFor"></p>
        <label class="form-label" for="usrPwNew">New password <span class="text-danger">*</span></label>
        <div class="input-group has-validation mb-3">
          <input type="password" class="form-control" id="usrPwNew" name="password" autocomplete="new-password" required minlength="6">
          <button type="button" class="btn btn-outline-secondary usr-pw-eye" data-for="usrPwNew" title="Show password" aria-label="Show password"><i class="bi bi-eye"></i></button>
          <button type="button" class="btn btn-outline-secondary" id="usrPwGen" title="Make a random password"><i class="bi bi-shuffle"></i></button>
          <div class="invalid-feedback" data-err="password"></div>
        </div>
        <label class="form-label" for="usrPwConfirm">Confirm password <span class="text-danger">*</span></label>
        <input type="password" class="form-control" id="usrPwConfirm" name="confirm" autocomplete="new-password" required>
        <div class="invalid-feedback" data-err="confirm"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="usrPwSave"><span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span>Change password</button>
      </div>
    </form>
  </div>
</div>
