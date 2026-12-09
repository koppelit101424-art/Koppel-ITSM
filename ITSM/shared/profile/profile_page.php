<?php
/*
 * ============================================================================
 *  MY PROFILE (shared: admin at user portal)
 * ============================================================================
 *  ANO ITO : Sariling profile ng naka-login na user, parang social media:
 *              [cover]  (avatar) Pangalan                 [✎ Edit profile]
 *                       Position chips · Department · Active / User / Company
 *              [ Transactions | In use | Desktops ]
 *              About (Employee ID, Email, Department, ...)  |  Issued / Borrowed | Desktop
 *            Puwedeng palitan: Full name, Employee ID (diretso, may check) at
 *            Email (code sa bagong email muna). Ang iba ay display lang (IT ang nagpapalit).
 *  GAMIT   : /admin/profile at /user/profile (dropdown sa kanang-itaas: "My profile")
 *  DATA    : shared/profile/profile_lib.php (pf_load) ; ?ajax=profile_api
 *  OUTPUT  : HTML. CSS: assets/css/user_profile.css + assets/css/profile_page.css
 *            JS: assets/js/profile_page.js
 * ============================================================================
 */
// User portal (user/index.php) ang tumawag: naka-login na at may $conn na
if (!defined('ITSM_PORTAL') || ITSM_PORTAL === 'admin') {
    include_once __DIR__ . '/../../includes/auth.php';
    include_once __DIR__ . '/../../includes/db.php';
}
require_once __DIR__ . '/profile_lib.php';

$pfUid  = (int) ($_SESSION['user_id'] ?? 0);
$pfData = pf_load($conn, $pfUid);
$pfH    = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$_SESSION['pf_csrf'] = $_SESSION['pf_csrf'] ?? bin2hex(random_bytes(16));

if (!$pfData) {
    echo '<div class="alert alert-warning m-3">Your account could not be found. Please log in again.</div>';
    return;
}
$pfU = $pfData['user'];
$pfHist = $pfData['history'];
$pfDesk = $pfData['desktops'];
$pfInUse = count(array_filter($pfHist, static fn($h) => $h['in_use']));
// Read-only: "View as" o Consultation mode (walang maise-save)
$pfReadOnly = !empty($_SESSION['imp']) || (function_exists('consult_active') && consult_active());
$pfEmpLock  = pf_emp_locked($conn, $pfUid);

// Password & sign-in: alin ang password na ginagamit (ad = Windows, db = MySQL, itsm = ITSM)
require_once __DIR__ . '/../helpers/integrations.php';
require_once __DIR__ . '/../auth/login_flow.php';
$pfIg = integ_user($conn, $pfUid);
$pfSign = (int) $pfIg['dbms_on'] === 1 ? 'db' : (integ_ad_governs($conn, $pfUid) ? 'ad' : 'itsm');
$pfSignTxt = ['db' => 'Database (MySQL) password', 'ad' => 'Windows (AD) or ITSM password', 'itsm' => 'ITSM password'][$pfSign];
$pfPwAsked = lf_pw_required($conn, $pfUid);

// Pending na pagpalit ng email (may code na naipadala)
pf_schema($conn);
$pfPend = null;
$r = $conn->query('SELECT new_email, code_hash, expires_at, sent_at FROM profile_email_tb WHERE user_id = ' . $pfUid);
if ($r && ($row = $r->fetch_assoc()) && (int) $row['expires_at'] > time() && $row['code_hash'] !== '') {
    $pfPend = ['email' => itsm_utf8((string) $row['new_email']), 'expires_in' => (int) $row['expires_at'] - time(),
               'resend_in' => max(0, PF_RESEND - (time() - (int) $row['sent_at']))];
}

$pfInitials = (static function (string $n): string {
    $p = preg_split('/\s+/u', trim(str_replace(',', ' ', $n))) ?: [];
    $p = array_values(array_filter($p));
    $i = mb_substr($p[0] ?? '?', 0, 1) . (count($p) > 1 ? mb_substr(end($p), 0, 1) : '');
    return mb_strtoupper($i);
})((string) $pfU['fullname']);
$pfHue = 0;
foreach (preg_split('//u', (string) $pfU['fullname'], -1, PREG_SPLIT_NO_EMPTY) as $ch) $pfHue = ($pfHue * 31 + mb_ord($ch)) % 360;
$pfVal = static fn($v) => trim((string) $v) !== '' ? $pfH($v) : '<span class="up-muted">—</span>';
$pfChip = static function (string $v, bool $main, string $cls) use ($pfH): string {
    return '<span class="up-pos-chip ' . $cls . ($main ? ' is-main' : ' is-side') . '">' . ($main ? '<i class="bi bi-star-fill"></i>' : '') . $pfH($v) . '</span>';
};
$pfType = ['admin' => 'Administrator', 'agent' => 'Agent', 'manager' => 'Manager'][$pfU['user_type']] ?? 'User';
?>
<link rel="stylesheet" href="../assets/css/user_profile.css">
<link rel="stylesheet" href="../assets/css/profile_page.css">

<div class="pf-page">
    <!-- ===== CARD: cover + pangalan ===== -->
    <section class="pf-card pf-hero">
        <div class="up-cover pf-cover"></div>
        <div class="up-head pf-head">
            <div class="up-avatar pf-avatar" style="--up-hue:<?= (int) $pfHue ?>" aria-hidden="true" data-pf-initials><?= $pfH($pfInitials) ?></div>
            <div class="up-ident">
                <h4 class="up-name" data-pf-name><?= $pfH($pfU['fullname']) ?></h4>
                <div class="up-pos-chips">
                    <?php foreach ($pfU['positions'] as $i => $p) echo $pfChip($p, $i === 0, ''); ?>
                    <?php if (!$pfU['positions']) echo '<span class="up-muted">No position</span>'; ?>
                </div>
                <div class="up-sub"><?= $pfU['departments'] ? $pfH($pfU['departments'][0]) : '' ?></div>
                <div class="up-chips">
                    <span class="up-chip <?= $pfU['is_active'] ? 'up-chip-on' : 'up-chip-off' ?>"><i class="bi bi-circle-fill"></i><?= $pfU['is_active'] ? 'Active' : 'Inactive' ?></span>
                    <span class="up-chip"><i class="bi bi-person-badge"></i><?= $pfH($pfType) ?></span>
                    <?php if (trim((string) $pfU['company']) !== ''): ?><span class="up-chip"><i class="bi bi-building"></i><?= $pfH($pfU['company']) ?></span><?php endif; ?>
                </div>
            </div>
            <?php if (!$pfReadOnly): ?>
            <button type="button" class="btn btn-primary pf-edit-btn" data-pf-open="edit"><i class="bi bi-pencil-square me-1"></i>Edit profile</button>
            <?php endif; ?>
        </div>
        <div class="up-stats pf-stats">
            <div><b><?= count($pfHist) ?></b><span>Transactions</span></div>
            <div><b><?= $pfInUse ?></b><span>In use</span></div>
            <div><b><?= count($pfDesk) ?></b><span>Desktops</span></div>
        </div>
    </section>

    <?php if ($pfReadOnly): ?>
    <div class="alert alert-info pf-ro"><i class="bi bi-eye me-1"></i>Read-only: you are viewing as another user or in consultation mode, so nothing can be changed here.</div>
    <?php endif; ?>

    <div class="pf-grid">
        <!-- ===== KALIWA: About ===== -->
        <aside class="pf-side">
            <section class="pf-card pf-about">
                <div class="pf-card-title">About</div>
                <ul class="pf-list">
                    <li>
                        <i class="bi bi-person"></i>
                        <div><span>Full name</span><b data-pf-name><?= $pfH($pfU['fullname']) ?></b></div>
                        <?php if (!$pfReadOnly): ?><button type="button" class="pf-mini" data-pf-open="edit" data-pf-focus="fullname" title="Edit full name" aria-label="Edit full name"><i class="bi bi-pencil"></i></button><?php endif; ?>
                    </li>
                    <li>
                        <i class="bi bi-person-vcard"></i>
                        <div><span>Employee ID</span><b data-pf-emp><?= $pfVal($pfU['emp_id']) ?></b>
                            <?php if (pf_emp_placeholder((string) $pfU['emp_id']) || trim((string) $pfU['emp_id']) === ''): ?><small class="pf-hint text-warning-emphasis">Please add your real Employee ID.</small><?php endif; ?>
                        </div>
                        <?php if (!$pfReadOnly && $pfEmpLock === ''): ?><button type="button" class="pf-mini" data-pf-open="edit" data-pf-focus="emp_id" title="Edit Employee ID" aria-label="Edit Employee ID"><i class="bi bi-pencil"></i></button><?php endif; ?>
                    </li>
                    <li>
                        <i class="bi bi-envelope"></i>
                        <div><span>Email</span><b data-pf-email><?= $pfVal($pfU['email']) ?></b>
                            <small class="pf-hint <?= $pfPend ? '' : 'd-none' ?>" data-pf-pending-note>Waiting for the code sent to <b data-pf-pending-email><?= $pfPend ? $pfH($pfPend['email']) : '' ?></b>.
                                <?php if (!$pfReadOnly): ?><a href="#" data-pf-open="email">Enter code</a><?php endif; ?></small>
                        </div>
                        <?php if (!$pfReadOnly): ?><button type="button" class="pf-mini" data-pf-open="email" title="Change email" aria-label="Change email"><i class="bi bi-pencil"></i></button><?php endif; ?>
                    </li>
                    <li><i class="bi bi-diagram-3"></i><div><span>Department</span><b class="up-chip-list"><?php foreach ($pfU['departments'] as $i => $d) echo $pfChip($d, $i === 0, 'up-dept-chip'); if (!$pfU['departments']) echo $pfVal(''); ?></b></div></li>
                    <li><i class="bi bi-briefcase"></i><div><span>Position</span><b class="up-chip-list"><?php foreach ($pfU['positions'] as $i => $p) echo $pfChip($p, $i === 0, ''); if (!$pfU['positions']) echo $pfVal(''); ?></b></div></li>
                    <li><i class="bi bi-building"></i><div><span>Company</span><b><?= $pfVal($pfU['company']) ?></b></div></li>
                    <li><i class="bi bi-geo-alt"></i><div><span>Area</span><b><?= $pfVal($pfU['area']) ?></b></div></li>
                    <li><i class="bi bi-calendar-check"></i><div><span>Date hired</span><b><?= $pfVal($pfU['date_hired']) ?></b></div></li>
                    <?php if ($pfU['date_resigned'] !== ''): ?><li><i class="bi bi-calendar-x"></i><div><span>Date resigned</span><b><?= $pfH($pfU['date_resigned']) ?></b></div></li><?php endif; ?>
                </ul>
                <div class="pf-note"><i class="bi bi-info-circle me-1"></i>Department, position, company and area are set by IT. Ask IT if any of these is wrong.</div>
            </section>

            <!-- ===== Password & sign-in ===== -->
            <section class="pf-card pf-about pf-security" id="pfSecurity">
                <div class="pf-card-title">Password &amp; sign-in</div>
                <ul class="pf-list">
                    <li>
                        <i class="bi bi-shield-lock"></i>
                        <div><span>You sign in with</span><b><?= $pfH($pfSignTxt) ?></b>
                            <?php if ($pfSign === 'db'): ?><small class="pf-hint text-muted">Changing it here changes your MySQL password too.</small><?php endif; ?>
                            <?php if ($pfPwAsked && $pfSign !== 'ad'): ?><small class="pf-hint">IT asked you to choose a new password.</small><?php endif; ?>
                        </div>
                    </li>
                    <li>
                        <i class="bi bi-key"></i>
                        <div><span>Password</span><b>••••••••</b>
                            <?php if ($pfSign === 'ad'): ?><small class="pf-hint text-muted">The button changes your ITSM password. To change your Windows password, press Ctrl+Alt+Del &gt; Change a password on your computer.</small><?php endif; ?>
                        </div>
                    </li>
                </ul>
                <?php if (!$pfReadOnly): ?>
                <button type="button" class="btn btn-outline-primary w-100 mt-2 pf-pw-btn" data-pf-open="password"><i class="bi bi-key me-1"></i>Change password</button>
                <?php endif; ?>
            </section>
        </aside>

        <!-- ===== KANAN: feed ===== -->
        <section class="pf-card pf-feed">
            <div class="up-tabs" role="tablist">
                <button type="button" class="up-tab active" role="tab" aria-selected="true" data-pf-tab="history">
                    <i class="bi bi-clock-history me-1"></i>Issued / Borrowed <span class="up-count"><?= count($pfHist) ?></span>
                </button>
                <button type="button" class="up-tab" role="tab" aria-selected="false" data-pf-tab="desktops">
                    <i class="bi bi-pc-display me-1"></i>My desktop <span class="up-count"><?= count($pfDesk) ?></span>
                </button>
            </div>
            <div class="up-pane pf-pane" data-pf-pane="history">
                <?php if (!$pfHist): ?>
                    <div class="up-empty"><i class="bi bi-inbox"></i>No assets have been issued to you.</div>
                <?php endif; ?>
                <?php foreach ($pfHist as $h):
                    $icon = ['issued' => 'bi-box-arrow-up-right', 'borrowed' => 'bi-arrow-left-right', 'returned' => 'bi-arrow-counterclockwise'][$h['action']] ?? 'bi-box';
                    $label = ['issued' => 'Issued', 'borrowed' => 'Borrowed', 'returned' => 'Returned'][$h['action']] ?? ucfirst($h['action']);
                    $bm = implode(' · ', array_filter([trim($h['brand']), trim($h['model'])])); ?>
                <div class="up-post">
                    <div class="up-post-icon up-act-<?= $pfH($h['action']) ?>"><i class="bi <?= $icon ?>"></i></div>
                    <div class="up-post-main">
                        <div class="d-flex justify-content-between align-items-start gap-2">
                            <div>
                                <div class="up-post-title"><?= $pfH($h['name']) ?> <span class="up-code"><?= $pfH($h['item_code']) ?></span></div>
                                <div class="up-post-meta"><?= $pfH($label) ?> · <?= $pfH($h['date']) ?> · Qty <?= (int) $h['quantity'] ?></div>
                            </div>
                            <?= $h['in_use'] ? '<span class="up-pill up-pill-use">In use</span>' : '<span class="up-pill up-pill-ret">Returned' . ($h['returned'] !== '' ? ' ' . $pfH($h['returned']) : '') . '</span>' ?>
                        </div>
                        <div class="up-post-grid">
                            <div><span>Brand / Model</span><?= $pfVal($bm) ?></div>
                            <div><span>Serial No.</span><span class="up-code"><?= $pfVal($h['serial']) ?></span></div>
                        </div>
                        <?php if (trim($h['remarks']) !== ''): ?><div class="up-post-remarks"><i class="bi bi-chat-left-text me-1"></i><?= $pfH($h['remarks']) ?></div><?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="up-pane pf-pane d-none" data-pf-pane="desktops">
                <?php if (!$pfDesk): ?>
                    <div class="up-empty"><i class="bi bi-pc-display"></i>No desktop is assigned to you.</div>
                <?php endif; ?>
                <?php foreach ($pfDesk as $d): ?>
                <div class="up-desk">
                    <div class="up-desk-head">
                        <div class="up-desk-icon"><i class="bi bi-pc-display"></i></div>
                        <div class="min-w-0">
                            <div class="up-desk-title"><?= $pfVal($d['computer']) ?></div>
                            <div class="up-post-meta"><?= $d['area'] !== '' ? $pfH($d['area']) . ' · ' : '' ?>Assigned <?= $pfVal($d['assigned']) ?></div>
                        </div>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <div class="up-desk-sec">Device</div>
                            <div class="up-field"><span>CPU</span><div><?= $pfVal($d['cpu']) ?></div></div>
                            <div class="up-field"><span>RAM</span><div><?= $pfVal($d['ram']) ?></div></div>
                            <div class="up-field"><span>Storage</span><div><?= $pfVal($d['rom']) ?></div></div>
                            <div class="up-field"><span>Tag number</span><div><?= $pfVal($d['tag']) ?></div></div>
                        </div>
                        <div class="col-md-6">
                            <div class="up-desk-sec">Peripherals</div>
                            <div class="up-field"><span>Monitor</span><div><?= $pfVal($d['monitor']) ?></div></div>
                            <div class="up-field"><span>Keyboard</span><div><?= $pfVal($d['keyboard']) ?></div></div>
                            <div class="up-field"><span>Mouse</span><div><?= $pfVal($d['mouse']) ?></div></div>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </section>
    </div>
</div>

<?php if (!$pfReadOnly): ?>
<!-- ===== EDIT PROFILE: Full name + Employee ID ===== -->
<div class="modal fade pf-modal" id="pfEditModal" tabindex="-1" aria-labelledby="pfEditTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" novalidate data-pf-form="info">
            <div class="modal-header">
                <h5 class="modal-title" id="pfEditTitle"><i class="bi bi-pencil-square me-2"></i>Edit profile</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label" for="pfFullname">Full name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="pfFullname" name="fullname" maxlength="150" autocomplete="name" value="<?= $pfH($pfU['fullname']) ?>" required>
                    <div class="invalid-feedback" data-pf-err="fullname"></div>
                    <div class="form-text">Shown on your tickets, LMRs and signatures from now on. Past records keep the old name.</div>
                </div>
                <div class="mb-1">
                    <label class="form-label" for="pfEmpId">Employee ID <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="pfEmpId" name="emp_id" maxlength="50" autocomplete="off" value="<?= $pfH(trim((string) $pfU['emp_id'])) ?>" <?= $pfEmpLock !== '' ? 'readonly' : '' ?>>
                    <div class="invalid-feedback" data-pf-err="emp_id"></div>
                    <div class="form-text"><?= $pfEmpLock !== '' ? $pfH($pfEmpLock) : 'You can also sign in with your Employee ID, so make sure it is correct.' ?></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" data-pf-submit><i class="bi bi-check2 me-1"></i>Save changes</button>
            </div>
        </form>
    </div>
</div>

<!-- ===== CHANGE EMAIL: 1) bagong email -> 2) code ===== -->
<div class="modal fade pf-modal" id="pfEmailModal" tabindex="-1" aria-labelledby="pfEmailTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="pfEmailTitle"><i class="bi bi-envelope me-2"></i>Change email</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form class="modal-body" novalidate data-pf-form="email_send" data-pf-step="1">
                <p class="small text-muted mb-3">Your email is used for sign-in codes and notices. We will send a code to the new email to make sure it is yours.</p>
                <div class="mb-2 small">Current: <b data-pf-email><?= $pfVal($pfU['email']) ?></b></div>
                <label class="form-label" for="pfNewEmail">New email</label>
                <input type="email" class="form-control" id="pfNewEmail" name="email" maxlength="150" autocomplete="email" placeholder="name@koppel.ph">
                <div class="invalid-feedback" data-pf-err="email"></div>
                <div class="d-flex justify-content-end gap-2 mt-3">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" data-pf-submit><i class="bi bi-send me-1"></i>Send code</button>
                </div>
            </form>
            <form class="modal-body d-none" novalidate data-pf-form="email_confirm" data-pf-step="2">
                <p class="small mb-3">We sent a 6-digit code to <b data-pf-pending-email><?= $pfPend ? $pfH($pfPend['email']) : '' ?></b>. Enter it below. It expires in 10 minutes.</p>
                <label class="form-label" for="pfCode">Code</label>
                <input type="text" class="form-control pf-code" id="pfCode" name="code" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" placeholder="••••••">
                <div class="invalid-feedback" data-pf-err="code"></div>
                <div class="d-flex flex-wrap align-items-center gap-2 mt-3">
                    <button type="button" class="btn btn-link btn-sm px-0" data-pf-resend>Send a new code</button>
                    <span class="small text-muted" data-pf-resend-wait></span>
                    <button type="button" class="btn btn-link btn-sm px-0 text-danger ms-2" data-pf-cancel>Use a different email</button>
                    <button type="submit" class="btn btn-primary ms-auto" data-pf-submit><i class="bi bi-check2 me-1"></i>Confirm</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ===== CHANGE PASSWORD ===== -->
<div class="modal fade pf-modal" id="pfPwModal" tabindex="-1" aria-labelledby="pfPwTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" novalidate data-pf-form="password" autocomplete="off">
            <div class="modal-header">
                <h5 class="modal-title" id="pfPwTitle"><i class="bi bi-key me-2"></i>Change password</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <?php if ($pfSign === 'db'): ?>
                <div class="alert alert-info small py-2"><i class="bi bi-database me-1"></i>You sign in with your database account, so this changes your <b>MySQL password</b>.</div>
                <?php elseif ($pfSign === 'ad'): ?>
                <div class="alert alert-info small py-2"><i class="bi bi-windows me-1"></i>This changes your <b>ITSM password</b>. Your Windows (AD) password stays the same, and you can sign in with either one.</div>
                <?php endif; ?>
                <!-- para sa password manager ng browser -->
                <input type="text" name="username" value="<?= $pfH($pfSign === 'db' ? $pfIg['dbms_user'] : trim((string) $pfU['emp_id'])) ?>" autocomplete="username" class="d-none" tabindex="-1" aria-hidden="true">
                <div class="mb-3">
                    <label class="form-label" for="pfPwCur">Current <?= $pfSign === 'db' ? 'MySQL' : ($pfSign === 'ad' ? 'ITSM' : '') ?> password</label>
                    <div class="input-group has-validation">
                        <input type="password" class="form-control" id="pfPwCur" name="current_password" autocomplete="current-password" maxlength="128" required>
                        <button type="button" class="btn btn-outline-secondary" data-pf-eye title="Show password" aria-label="Show password"><i class="bi bi-eye"></i></button>
                        <div class="invalid-feedback" data-pf-err="current_password"></div>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="pfPwNew">New password</label>
                    <div class="input-group has-validation">
                        <input type="password" class="form-control" id="pfPwNew" name="new_password" autocomplete="new-password" minlength="<?= LF_PW_MIN ?>" maxlength="128" required>
                        <button type="button" class="btn btn-outline-secondary" data-pf-eye title="Show password" aria-label="Show password"><i class="bi bi-eye"></i></button>
                        <div class="invalid-feedback" data-pf-err="new_password"></div>
                    </div>
                    <div class="form-text">At least <?= LF_PW_MIN ?> characters. A short sentence is easy to remember and hard to guess.</div>
                </div>
                <div class="mb-1">
                    <label class="form-label" for="pfPwConfirm">Type the new password again</label>
                    <input type="password" class="form-control" id="pfPwConfirm" name="confirm_password" autocomplete="new-password" maxlength="128" required>
                    <div class="invalid-feedback" data-pf-err="confirm_password"></div>
                </div>
                <?php if ($pfSign !== 'db'): ?>
                <div class="form-text mt-2">Forgot your current password? Ask IT to reset it.</div>
                <?php endif; ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" data-pf-submit><i class="bi bi-check2 me-1"></i>Change password</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
window.PROFILE = <?= json_encode(['csrf' => $_SESSION['pf_csrf'], 'pending' => $pfPend, 'readOnly' => $pfReadOnly],
                                 JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
</script>
<script src="../assets/js/profile_page.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/profile_page.js') ?>"></script>
