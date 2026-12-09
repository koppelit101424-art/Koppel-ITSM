<?php
/*
 * ============================================================================
 *  PERMISSIONS PAGE  (Admin > Administration > Permissions)
 * ============================================================================
 *  ANO ITO : Dito sine-set kung sino ang puwedeng gumawa ng ano.
 *              Setup        -> pumili ng Department, Position o User (kaliwa),
 *                              tapos i-tick ang mga action (kanan).
 *                              Department: ✓ = allow
 *                              Position / User: 3-state na checkbox
 *                                blank = sundan ang nasa ilalim (inherit)
 *                                ✓     = allow,   ✕ = deny
 *                              Presets: i-apply o i-save ang kasalukuyan
 *                              + Add: bagong department / position (kahit
 *                                wala pang user); Remove kapag wala pang user
 *              Check access -> pumili ng user: makikita ang resulta ng bawat
 *                              action at KUNG BAKIT (galing saan)
 *              Positions    -> may hierarchy (drag & drop ng ⋮⋮, parang
 *                              roles sa Discord). Ang user ay may position
 *                              sa account + dagdag na roles; kapag
 *                              magkasalungat, ang mas mataas ang nasusunod.
 *              View as      -> tingnan ang system na parang may ibang
 *                              role(s) / department / user (preview)
 *              @default     -> nasa pinakaitaas: para sa LAHAT ng user (parang
 *                              @everyone ng Discord); dito bumabagsak ang walang setting
 *              Right-click  -> Rename (pati sa account ng users), Delete (may
 *                              listahan ng apektadong users), Show users,
 *                              Groups ng positions (checkbox sa tabi ng ⋮⋮;
 *                              pag-aayos lang: ang nasa group ay mas mataas)
 *            Pagkakasunod (pinakamalapit ang nasusunod):
 *              User -> Positions (group muna, taas pababa) -> Department -> @default -> Not allowed
 *
 *  GAMIT   : index.php?page=organization/permissions   (admin lang)
 *
 *  DATA    : AJAX perm_* (organization/includes/permissions_api.php)
 *            Catalog: shared/config/permissions.php
 *
 *  OUTPUT  : HTML ng page. Galaw: assets/js/permissions.js,
 *            itsura: assets/css/permissions.css
 * ============================================================================
 */
include __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../shared/helpers/permissions.php';
// Dati: admin lang. Kapag naka-ON ang System: "Manage permissions" (laging puwede ang admin)
if (!perm_allowed($conn, 'perms.manage', (($_SESSION['user_type'] ?? '') === 'admin'))) {
    echo perm_is_enforced($conn, 'perms.manage') ? perm_page_lock('perms.manage', 'this page')
        : '<div class="alert alert-danger m-3" data-no-toast>Only admins can manage permissions.</div>';
    return;
}
perm_schema($conn);

// Catalog para sa JS: [{portal, label, icon, modules: [{id, label, icon, actions: [{key, label, type, hint}]}]}]
$catalog = [];
foreach (perm_catalog() as $pid => $p) {
    $mods = [];
    foreach ($p['modules'] as $mid => $m) {
        $acts = [];
        foreach ($m['actions'] as $k => [$label, $type, $hint]) {
            $acts[] = ['key' => $k, 'label' => $label, 'type' => $type, 'hint' => $hint];
        }
        $mods[] = ['id' => $mid, 'label' => $m['label'], 'icon' => $m['icon'], 'actions' => $acts];
    }
    $catalog[] = ['id' => $pid, 'label' => $p['label'], 'icon' => $p['icon'], 'modules' => $mods];
}
$totalActions = count(perm_keys());
?>
<link rel="stylesheet" href="../assets/css/permissions.css">

<div class="card shadow-sm rounded-3 mb-4 perm-page">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2 bg-white border-bottom-0 pt-3">
        <div>
            <h5 class="mb-0 text-primary fw-semibold">Permissions</h5>
            <small class="text-muted">Choose who can do what. <?= $totalActions ?> actions across the User and Admin portals.</small>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
        <button type="button" class="btn btn-sm btn-outline-primary perm-viewas-btn" id="permViewAsTop" title="See the system the way a role sees it">
            <i class="bi bi-eye me-1"></i>View as...
        </button>
        <div class="btn-group perm-tabs" role="tablist" aria-label="Permissions view">
            <button type="button" class="btn btn-sm perm-tab active" data-tab="setup" role="tab" aria-selected="true">
                <i class="bi bi-ui-checks-grid me-1"></i>Setup
            </button>
            <button type="button" class="btn btn-sm perm-tab" data-tab="check" role="tab" aria-selected="false">
                <i class="bi bi-person-check me-1"></i>Check access
            </button>
        </div>
        </div>
    </div>

    <div class="card-body pt-2">

        <!-- PAALALA + PAANO GUMAGANA -->
        <div class="perm-banner perm-banner-short">
            <i class="bi bi-info-circle"></i>
            <div>
                <span class="perm-enf-pill">Enforce</span> ON = only ticked people can use it.
                <span id="permEnfSummary"></span>
                <span class="perm-order d-inline-flex ms-1">
                    Closest wins:
                    <span class="perm-lvl perm-lvl-user"><i class="bi bi-person"></i>User</span><i class="bi bi-chevron-right"></i>
                    <span class="perm-lvl perm-lvl-position"><i class="bi bi-person-vcard"></i>Positions</span><i class="bi bi-chevron-right"></i>
                    <span class="perm-lvl perm-lvl-department"><i class="bi bi-building"></i>Department</span><i class="bi bi-chevron-right"></i>
                    <span class="perm-lvl perm-lvl-default"><i class="bi bi-globe2"></i>@default</span>
                </span>
            </div>
        </div>

        <!-- ================= SETUP ================= -->
        <div class="perm-pane" data-pane="setup">
            <div class="perm-layout">

                <!-- KALIWA: sino -->
                <aside class="perm-side">
                    <!-- @default: para sa lahat ng user (parang @everyone ng Discord) -->
                    <button type="button" class="perm-default-btn" id="permDefaultBtn" title="What everyone can do when nothing is set for their user, position or department">
                        <span class="perm-default-ico"><i class="bi bi-globe2"></i></span>
                        <span class="perm-subject-txt"><span class="perm-subject-title">@default</span><span class="perm-subject-sub">Everyone · used when nothing else is set</span></span>
                        <span class="perm-subject-badges" id="permDefaultBadge"></span>
                    </button>
                    <div class="perm-scope-tabs" role="tablist" aria-label="Set permissions for">
                        <button type="button" class="perm-scope active" data-scope="department"><i class="bi bi-building"></i>Departments</button>
                        <button type="button" class="perm-scope" data-scope="position"><i class="bi bi-person-vcard"></i>Positions</button>
                        <button type="button" class="perm-scope" data-scope="user"><i class="bi bi-person"></i>Users</button>
                    </div>
                    <div class="perm-side-search">
                        <i class="bi bi-search"></i>
                        <input type="search" class="form-control form-control-sm" id="permSubjectSearch" placeholder="Search departments..." autocomplete="off">
                        <!-- + Add: department / position (wala sa Users) -->
                        <button type="button" class="btn btn-sm btn-primary perm-add-btn" id="permAddBtn" title="Add a department" aria-label="Add a department">
                            <i class="bi bi-plus-lg"></i><span class="perm-add-txt">Add</span>
                        </button>
                    </div>
                    <div class="perm-side-filter">
                        <div class="form-check form-switch m-0">
                            <input class="form-check-input" type="checkbox" id="permOnlySet">
                            <label class="form-check-label" for="permOnlySet">With settings only</label>
                        </div>
                        <span class="perm-side-count" id="permSubjectCount"></span>
                    </div>
                    <!-- Positions lang: paliwanag ng hierarchy (drag ⋮⋮) -->
                    <div class="perm-rank-hint d-none" id="permRankHint">
                        <i class="bi bi-arrows-move"></i>
                        <span id="permRankHintTxt">Drag <b>⋮⋮</b> to set the order. Higher positions win when a user's roles disagree.</span>
                    </div>
                    <div class="perm-subjects" id="permSubjects" role="listbox" aria-label="Subjects"></div>
                </aside>

                <!-- KANAN: ano -->
                <section class="perm-main" id="permMain">
                    <div class="perm-empty" id="permEmpty">
                        <i class="bi bi-hand-index"></i>
                        <h6>Pick a department, position or user</h6>
                        <p>Then tick what they are allowed to do. Use a preset to fill the boxes quickly.</p>
                    </div>

                    <div class="d-none" id="permEditor">
                        <div class="perm-subject-head">
                            <span class="perm-subject-ico" id="permSubjectIco"><i class="bi bi-building"></i></span>
                            <div class="min-w-0 flex-grow-1">
                                <div class="perm-subject-name" id="permSubjectName"></div>
                                <div class="perm-subject-meta" id="permSubjectMeta"></div>
                            </div>
                            <div class="perm-summary" id="permSummary"></div>
                        </div>

                        <!-- ROLES NG USER (position sa account + dagdag na roles) -->
                        <div class="perm-roles d-none" id="permRoles">
                            <div class="perm-roles-label"><i class="bi bi-person-badge me-1"></i>Roles <small>highest first</small></div>
                            <div class="perm-roles-list" id="permRolesList"></div>
                            <div class="dropdown">
                                <button type="button" class="btn btn-sm btn-outline-secondary perm-role-add" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" id="permRoleAddBtn">
                                    <i class="bi bi-plus-lg me-1"></i>Add role
                                </button>
                                <div class="dropdown-menu shadow-sm perm-role-menu p-2">
                                    <input type="search" class="form-control form-control-sm mb-2" id="permRoleFind" placeholder="Find a position..." autocomplete="off">
                                    <div class="perm-role-opts" id="permRoleOpts"></div>
                                </div>
                            </div>
                        </div>

                        <div class="perm-toolbar">
                            <div class="perm-find">
                                <i class="bi bi-search"></i>
                                <input type="search" class="form-control form-control-sm" id="permFind" placeholder="Find an action..." autocomplete="off">
                            </div>
                            <div class="dropdown">
                                <button type="button" class="btn btn-sm btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" id="permPresetBtn">
                                    <i class="bi bi-magic me-1"></i>Apply preset
                                </button>
                                <ul class="dropdown-menu shadow-sm perm-preset-menu" id="permPresetMenu"></ul>
                            </div>
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="permSavePresetBtn" title="Save the current ticks as a reusable preset">
                                <i class="bi bi-bookmark-plus me-1"></i>Save as preset
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-primary" id="permViewAsBtn" title="See the system the way this one sees it">
                                <i class="bi bi-eye me-1"></i>View as
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-danger d-none" id="permRemoveBtn" title="Remove this name from Permissions (only for names added here with no users)">
                                <i class="bi bi-trash me-1"></i>Remove
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-danger" id="permClearBtn" title="Remove every setting of this subject">
                                <i class="bi bi-eraser me-1"></i>Clear all
                            </button>
                        </div>

                        <div class="perm-legend" id="permLegend"></div>

                        <div id="permMatrix" class="perm-matrix"></div>
                    </div>
                </section>
            </div>

            <!-- SAVE BAR (lumalabas kapag may binago) -->
            <div class="perm-savebar" id="permSavebar" role="region" aria-label="Unsaved changes">
                <span id="permDirtyText">Unsaved changes</span>
                <button type="button" class="btn btn-sm btn-light" id="permDiscardBtn">Discard</button>
                <button type="button" class="btn btn-sm btn-warning fw-semibold" id="permSaveBtn">
                    <span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span>Save changes
                </button>
            </div>
        </div>

        <!-- ================= CHECK ACCESS ================= -->
        <div class="perm-pane d-none" data-pane="check">
            <div class="perm-check-top">
                <div class="perm-find perm-check-find">
                    <i class="bi bi-search"></i>
                    <input type="search" class="form-control" id="permCheckSearch" placeholder="Type a user's name, position or department..." autocomplete="off">
                    <div class="perm-check-results d-none" id="permCheckResults" role="listbox"></div>
                </div>
                <div class="form-check form-switch m-0">
                    <input class="form-check-input" type="checkbox" id="permCheckAllowedOnly">
                    <label class="form-check-label" for="permCheckAllowedOnly">Allowed only</label>
                </div>
            </div>
            <div id="permCheckBody">
                <div class="perm-empty">
                    <i class="bi bi-person-check"></i>
                    <h6>Check what a user can do</h6>
                    <p>Search a user to see every action, whether it is allowed, and which setting decided it.</p>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- SAVE AS PRESET -->
<div class="modal fade" id="permPresetModal" tabindex="-1" aria-labelledby="permPresetTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content border-0 shadow-lg" id="permPresetForm" novalidate>
            <div class="modal-header perm-modal-head">
                <h5 class="modal-title" id="permPresetTitle"><i class="bi bi-bookmark-plus me-2"></i>Save as preset</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted small mb-3" id="permPresetInfo"></p>
                <label class="form-label" for="permPresetName">Preset name <span class="text-danger">*</span></label>
                <input type="text" class="form-control mb-1" id="permPresetName" maxlength="80" required placeholder="e.g., Warehouse staff">
                <div class="invalid-feedback" id="permPresetNameErr"></div>
                <div class="form-text mb-3">Using an existing name of your own presets replaces it.</div>
                <label class="form-label" for="permPresetDesc">Description</label>
                <input type="text" class="form-control" id="permPresetDesc" maxlength="255" placeholder="Who is this for?">
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save preset</button>
            </div>
        </form>
    </div>
</div>

<!--
  ============================================================================
   ADD DEPARTMENT / POSITION
  ============================================================================
   ANO ITO : Pangalan ng bagong department o position para ma-setup ang
             permission kahit wala pang user. Kapag may user na may parehong
             pangalan (hindi mahalaga ang laki ng letra), kusang tatama ito.
   DATA    : POST ajax=perm_subject_add (scope, name)
   OUTPUT  : bubukas ang bagong subject sa kanan
  ============================================================================
-->
<div class="modal fade" id="permAddModal" tabindex="-1" aria-labelledby="permAddTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content border-0 shadow-lg" id="permAddForm" novalidate autocomplete="off">
            <div class="modal-header perm-modal-head">
                <h5 class="modal-title" id="permAddTitle"><i class="bi bi-plus-lg me-2"></i>Add department</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <label class="form-label" for="permAddName" id="permAddLabel">Department name <span class="text-danger">*</span></label>
                <input type="text" class="form-control" id="permAddName" maxlength="100" required list="permAddList">
                <datalist id="permAddList"></datalist>
                <div class="invalid-feedback" id="permAddErr"></div>
                <div class="perm-add-similar d-none" id="permAddSimilar"></div>
                <div class="form-text mt-2">
                    Use the same name written on the user accounts. Users with this name get these permissions automatically,
                    even if they are added later.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="permAddSave">
                    <span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span>Add
                </button>
            </div>
        </form>
    </div>
</div>


<!--
  ============================================================================
   VIEW AS = POV (tunay na tingin ng user; read-only)
  ============================================================================
   ANO ITO : Pumili ng kahit alin sa tatlo, o pagsamahin:
               User        -> eksaktong siya (data, sidebar, permissions)
               Position(s) -> papalit sa positions (hierarchy ang priority)
               Department(s) -> papalit sa departments
             Walang user = "kunwaring user" na may ganoong positions /
             departments, sa portal na pipiliin. Pagkakasunod: User ->
             Positions (taas pababa) -> Departments.
   DATA    : GET ajax=perm_preview (resulta), POST ajax=perm_pov_start
   OUTPUT  : bubukas ang portal bilang sila, may "Viewing as ... · Exit"
  ============================================================================
-->
<div class="modal fade" id="permViewAsModal" tabindex="-1" aria-labelledby="permViewAsTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header perm-modal-head">
                <h5 class="modal-title" id="permViewAsTitle"><i class="bi bi-eye me-2"></i>View as</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-lg-7">
                        <!-- USER (opsyonal) -->
                        <label class="form-label mb-1" for="permVaUserFind">User <small class="text-muted">(optional)</small></label>
                        <div class="perm-find perm-check-find mb-1" id="permVaUserBox">
                            <i class="bi bi-search"></i>
                            <input type="search" class="form-control form-control-sm" id="permVaUserFind" placeholder="Search a user..." autocomplete="off">
                            <div class="perm-check-results d-none" id="permVaUserResults" role="listbox"></div>
                        </div>
                        <div class="perm-va-picked d-none" id="permVaUserPicked"></div>

                        <div class="row g-2 mt-2">
                            <div class="col-md-6">
                                <label class="form-label mb-1">Positions <small class="text-muted">(optional · highest first)</small></label>
                                <input type="search" class="form-control form-control-sm mb-1" id="permVaFind" placeholder="Find a position..." autocomplete="off">
                                <div class="perm-va-list" id="permVaRoles"></div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label mb-1">Departments <small class="text-muted">(optional)</small></label>
                                <input type="search" class="form-control form-control-sm mb-1" id="permVaDeptFind" placeholder="Find a department..." autocomplete="off">
                                <div class="perm-va-list" id="permVaDepts"></div>
                            </div>
                        </div>
                        <!-- PORTAL (kapag walang user) -->
                        <div class="perm-va-portal mt-2" id="permVaPortalBox">
                            <span class="form-label mb-0 me-2">Portal</span>
                            <div class="btn-group btn-group-sm" role="group" aria-label="Portal">
                                <input type="radio" class="btn-check" name="permVaPortal" id="permVaPortalUser" value="user" checked>
                                <label class="btn btn-outline-primary" for="permVaPortalUser">User portal</label>
                                <input type="radio" class="btn-check" name="permVaPortal" id="permVaPortalAdmin" value="admin">
                                <label class="btn btn-outline-primary" for="permVaPortalAdmin">Admin portal</label>
                            </div>
                        </div>
                    </div>
                    <div class="col-lg-5">
                        <div class="perm-va-summary" id="permVaSummary"></div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary me-auto" id="permVaClear">Clear</button>
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="permVaStart" disabled>
                    <span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span><i class="bi bi-eye me-1"></i>Start viewing
                </button>
            </div>
        </div>
    </div>
</div>

<!-- RIGHT-CLICK MENU (position / department / group) -->
<div class="perm-cmenu" id="permCtxMenu" role="menu" hidden></div>

<!-- PANGALAN: rename ng position / department, bagong group, rename ng group -->
<div class="modal fade" id="permNameModal" tabindex="-1" aria-labelledby="permNameTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content border-0 shadow-lg" id="permNameForm" novalidate autocomplete="off">
            <div class="modal-header perm-modal-head">
                <h5 class="modal-title" id="permNameTitle"><i class="bi bi-pencil me-2"></i>Rename</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <label class="form-label" for="permNameInput" id="permNameLabel">Name <span class="text-danger">*</span></label>
                <input type="text" class="form-control" id="permNameInput" maxlength="100" required>
                <div class="invalid-feedback" id="permNameErr"></div>
                <div class="form-text mt-2" id="permNameHelp"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="permNameSave">
                    <span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span>Save
                </button>
            </div>
        </form>
    </div>
</div>

<!-- MGA USER NG ISANG POSITION / DEPARTMENT -->
<div class="modal fade" id="permUsersModal" tabindex="-1" aria-labelledby="permUsersTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header perm-modal-head">
                <h5 class="modal-title" id="permUsersTitle"><i class="bi bi-people me-2"></i>Users</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="perm-find mb-2">
                    <i class="bi bi-search"></i>
                    <input type="search" class="form-control form-control-sm" id="permUsersFind" placeholder="Search name, ID, position or department..." autocomplete="off">
                </div>
                <div id="permUsersList" class="perm-users-list"></div>
            </div>
            <div class="modal-footer"><small class="text-muted me-auto" id="permUsersCount"></small>
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script>window.PERM_ENFORCED = <?= json_encode(perm_enforced_real($conn)) ?>;</script>
<script>window.PERM_CATALOG = <?= json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script src="../assets/js/permissions.js"></script>
