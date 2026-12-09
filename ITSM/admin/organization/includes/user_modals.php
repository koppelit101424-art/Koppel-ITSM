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
          <div class="col-md-6 usr-only-add" id="usrFPwBox">
            <label class="form-label" for="usrFPw">Password</label>
            <div class="input-group has-validation">
              <input type="password" class="form-control" id="usrFPw" name="password" autocomplete="new-password" placeholder="Leave blank to make one">
              <button type="button" class="btn btn-outline-secondary usr-pw-eye" data-for="usrFPw" title="Show password" aria-label="Show password"><i class="bi bi-eye"></i></button>
              <div class="invalid-feedback" data-err="password"></div>
            </div>
          </div>
          <!-- Add lang: sa unang sign-in, pipili ang user ng sariling password (login.php "Set a new password").
               May MySQL: MySQL password ang napapalitan. AD lang (walang MySQL): hindi puwede (sa Windows). -->
          <div class="col-12 usr-only-add" id="usrFMustBox">
            <div class="form-check usr-must-pw">
              <input class="form-check-input" type="checkbox" id="usrFMust" name="must_change_pw" value="1" checked>
              <label class="form-check-label" for="usrFMust">
                <b>Ask for a new password at first sign-in</b>
                <small data-must-hint="itsm">The user signs in with the password above, then chooses their own before they can continue.</small>
                <small data-must-hint="db" class="d-none">The user signs in with their MySQL password, then chooses a new one. Their MySQL password is changed too.</small>
                <small data-must-hint="ad" class="d-none">Not available: this user signs in with their Active Directory password, which is changed in Windows.</small>
              </label>
            </div>
          </div>
        </div>

        <?php if (!empty($isAdmin)): ?>
        <!-- ================= v3.00: DATABASE ACCESS + ACTIVE DIRECTORY (admin lang) =================
             Sinusubok sa Save (user_api.php -> integ_form_validate): mali = hindi mase-save.
             Walang password na sine-save. Galaw: assets/js/users_integrations.js -->
        <input type="hidden" name="integ" value="1">
        <div class="usr-f-section mt-4">Database access</div>
        <div class="usr-integ" id="usrIntegDb">
          <div class="form-check form-switch">
            <input class="form-check-input" type="checkbox" role="switch" id="usrDbOn" name="dbms_on" value="1">
            <label class="form-check-label" for="usrDbOn"><b>Integrate with MySQL</b><small>The user signs in with their MySQL account password. No ITSM password.</small></label>
            <div class="invalid-feedback d-block" data-err="dbms_on"></div>
          </div>
          <div class="usr-integ-body d-none" data-integ-body="db">
            <p class="usr-integ-hint mt-0">Enter the MySQL account from the DBA. The user signs in to ITSM with this MySQL password. It is checked with MySQL automatically when you stop typing; the user cannot be saved without a working MySQL account.</p>
            <div class="row g-2">
              <div class="col-md-5">
                <label class="form-label" for="usrDbUser">MySQL username <span class="text-danger">*</span></label>
                <input type="text" class="form-control" id="usrDbUser" name="dbms_user" maxlength="80" autocomplete="off" spellcheck="false" placeholder="From the DBA">
                <div class="invalid-feedback" data-err="dbms_user"></div>
              </div>
              <div class="col-md-7">
                <label class="form-label" for="usrDbPw">MySQL password <span class="text-danger" data-db-req>*</span></label>
                <div class="input-group has-validation">
                  <input type="password" class="form-control" id="usrDbPw" name="dbms_password" autocomplete="new-password" placeholder="From the DBA">
                  <div class="invalid-feedback" data-err="dbms_password"></div>
                </div>
                <div class="form-text d-none" data-db-keep>Leave blank to keep the current MySQL account.</div>
              </div>
            </div>
            <div class="usr-integ-result" data-integ-result="dbms" role="status"></div>
            <p class="usr-integ-hint mb-0">The password is only used to check the account. ITSM does not save it.</p>
          </div>
        </div>

        <div class="usr-f-section mt-4">Active Directory</div>
        <div class="usr-integ" id="usrIntegAd">
          <div class="form-check form-switch">
            <input class="form-check-input" type="checkbox" role="switch" id="usrAdOn" name="ad_on" value="1">
            <label class="form-check-label" for="usrAdOn"><b>Integrate with Active Directory</b><small>Enter the user's AD username and password. Users without MySQL sign in with their AD password.</small></label>
            <div class="invalid-feedback d-block" data-err="ad_on"></div>
          </div>
          <p class="usr-integ-hint usr-integ-warn d-none" data-ad-off>The Active Directory check is not set up yet. Open <b>Integrations</b> in the toolbar.</p>
          <div class="usr-integ-body d-none" data-integ-body="ad">
            <p class="usr-integ-hint mt-0">It is checked with Active Directory automatically when you stop typing. Let the employee type their own password.</p>
            <div class="row g-2">
              <div class="col-md-5">
                <label class="form-label" for="usrAdUser">AD username <span class="text-danger">*</span></label>
                <input type="text" class="form-control" id="usrAdUser" name="ad_user" maxlength="150" autocomplete="off" spellcheck="false" placeholder="e.g., jdelacruz">
                <div class="invalid-feedback" data-err="ad_user"></div>
              </div>
              <div class="col-md-7">
                <label class="form-label" for="usrAdPw">AD password <span class="text-danger" data-ad-req>*</span></label>
                <input type="password" class="form-control" id="usrAdPw" name="ad_password" autocomplete="new-password" placeholder="The employee's Windows password">
                <div class="invalid-feedback" data-err="ad_password"></div>
                <div class="form-text d-none" data-ad-keep>Leave blank to keep the current AD account.</div>
              </div>
            </div>
            <div class="usr-integ-result" data-integ-result="ad" role="status"></div>
            <p class="usr-integ-hint mb-0">The password is only used to check the account. ITSM does not save it.</p>
          </div>
        </div>
        <?php endif; ?>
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
        <!-- Sa susunod na sign-in, pipili ang user ng sariling password (login.php "Set a new password") -->
        <div class="form-check usr-must-pw mt-3">
          <input class="form-check-input" type="checkbox" id="usrPwMust" name="must_change_pw" value="1" checked>
          <label class="form-check-label" for="usrPwMust">
            <b>Ask for a new password at next sign-in</b>
            <small>The user signs in with this password, then chooses their own. Users with MySQL change their MySQL password there.</small>
          </label>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary" id="usrPwSave"><span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span>Change password</button>
      </div>
    </form>
  </div>
</div>

<?php if (!empty($isAdmin)): ?>
<!-- ================= INTEGRATIONS (admin): Active Directory + Database =================
     Kalagayan, Test, at ON / OFF. Galaw: assets/js/users_integrations.js -->
<div class="modal fade usr-modal" id="usrIntegModal" tabindex="-1" aria-labelledby="usrIntegTitle" aria-hidden="true" data-whoami="<?= htmlspecialchars(itsm_url('ITSM/sso/whoami.php'), ENT_QUOTES, 'UTF-8') ?>">
  <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
    <div class="modal-content border-0 shadow-lg">
      <div class="modal-header usr-m-head">
        <h5 class="modal-title" id="usrIntegTitle"><i class="bi bi-plug me-2"></i>Integrations</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body p-4">
        <section class="usr-ig-card" data-ig="ad">
          <div class="usr-ig-head">
            <div><h6>Active Directory password check</h6><small>Checks the AD username and password in Add and Edit user. Users with AD and without MySQL sign in with their AD password.</small></div>
            <div class="form-check form-switch m-0"><input class="form-check-input" type="checkbox" role="switch" id="usrIgAdOn" aria-label="Active Directory sign-in on or off"></div>
          </div>
          <ul class="usr-ig-checks" data-ig-checks="ad"></ul>
          <div class="usr-ig-acts"><button type="button" class="btn btn-sm btn-outline-primary" data-ig-test="ad"><i class="bi bi-plug me-1"></i>Test connection</button><span class="usr-ig-msg" data-ig-msg="ad"></span></div>
          <details class="usr-ig-setup"><summary>How to set it up</summary><ol>
            <li>Server: <code>sudo dnf install php-ldap</code>, then <code>sudo systemctl reload php-fpm</code> (no one is signed out).</li>
            <li>Copy the CA certificate of each domain controller to the server (<code>/var/lib/samba/private/tls/ca.pem</code> on ad1 and ad2), and join them into <code>/etc/pki/tls/certs/koppel-ad-ca.pem</code>.</li>
            <li>Server: create <code>ad.php</code> in the config folder from the template (<code>ITSM/shared/config/ad.example.php</code>), owner root, group apache, mode 640. It has no password.</li>
            <li>Press <b>Test connection</b>. When it passes, turn on the switch.</li>
          </ol></details>
        </section>

        <section class="usr-ig-card" data-ig="sso">
          <div class="usr-ig-head">
            <div><h6>Windows account detection</h6><small>On domain PCs, the sign-in page recognizes the user's Windows account, so they only type their password. No one is signed in without a password.</small></div>
            <div class="form-check form-switch m-0"><input class="form-check-input" type="checkbox" role="switch" id="usrIgSsoOn" aria-label="Single sign-on on or off"></div>
          </div>
          <ul class="usr-ig-checks" data-ig-checks="sso"></ul>
          <div class="usr-ig-acts"><button type="button" class="btn btn-sm btn-outline-primary" data-ig-test="sso"><i class="bi bi-pc-display me-1"></i>Test from this PC</button><span class="usr-ig-msg" data-ig-msg="sso"></span></div>
          <details class="usr-ig-setup"><summary>How to set it up</summary><ol>
            <li>Join the PCs to the domain. Users sign in to Windows with their domain account.</li>
            <li>Open ITSM by its name, for example <code>http://itsm.koppel.local/Koppel-ITSM/</code>, not the IP address. Kerberos does not work with an IP address.</li>
            <li>AD admin: make a service account with the SPN <code>HTTP/itsm.koppel.local</code> and export a keytab file for the server.</li>
            <li>Server: <code>sudo dnf install mod_auth_gssapi</code>, copy the keytab to <code>/etc/httpd/itsm.keytab</code> (owner apache, mode 600), install <code>itsm_sso.conf</code> (template from IT) in <code>/etc/httpd/conf.d/</code>, then <code>sudo systemctl restart httpd</code>.</li>
            <li>AD admin (Group Policy): add the ITSM name to the browsers' "Local intranet" sites, so Edge and Chrome send the Windows sign-in.</li>
            <li>On a domain PC, press <b>Test from this PC</b>. When it passes, turn on the switch. Users are recognized by the AD username in their ITSM account.</li>
          </ol></details>
        </section>

        <section class="usr-ig-card" data-ig="dbms">
          <div class="usr-ig-head">
            <div><h6>MySQL accounts</h6><small>Users with "Integrate with MySQL" sign in with their MySQL account password. The account must exist in MySQL before the user can be saved.</small></div>
          </div>
          <ul class="usr-ig-checks" data-ig-checks="dbms"></ul>
          <div class="usr-ig-acts"><button type="button" class="btn btn-sm btn-outline-primary" data-ig-test="dbms"><i class="bi bi-plug me-1"></i>Test connection</button><span class="usr-ig-msg" data-ig-msg="dbms"></span></div>
          <details class="usr-ig-setup"><summary>How to set it up</summary><ol>
            <li>DBA: create a MySQL account for the user (not root), allowed from the ITSM server (e.g., <code>'jdelacruz'@'localhost'</code>), and give the username and password to the user.</li>
            <li>Admin: in Add or Edit user, turn on "Integrate with MySQL" and enter the MySQL username and password with the user. ITSM checks it before saving.</li>
            <li>If MySQL is on another server, create <code>dbms.php</code> in the config folder with its host and port (template from IT). Otherwise nothing is needed.</li>
          </ol></details>
        </section>
        <p class="small text-muted mb-0"><i class="bi bi-shield-lock me-1"></i>ITSM never saves AD or MySQL passwords. If Active Directory is down, turn its switch off: those users sign in with the ITSM password again. At least one admin always stays without MySQL and Active Directory.</p>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>
