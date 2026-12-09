<?php
/*
 * ============================================================================
 *  SYSTEM CONSULTATIONS PAGE  (Admin > Administration > System Consultations)
 * ============================================================================
 *  ANO ITO : Talaan ng mga konsultasyon tungkol sa system: petsa, version ng
 *            system, uri, facilitator, attendees, agenda, buod at mga gagawin.
 *            Bawat konsultasyon ay may CONSULTATION MODE: iikot sa buong Admin
 *            portal nang walang nase-save, at puwedeng mag-kahon at mag-comment
 *            sa anumang bahagi ng page (right-click + drag). Ang mga comment ay
 *            makikita rito (bawat page) at may "Show on page".
 *  GAMIT   : index.php?page=consultations   (admin lang)
 *  DATA    : AJAX consult_* (admin/consult/consult_api.php)
 *  OUTPUT  : HTML. Galaw: assets/js/consultations.js ; itsura: assets/css/consultations.css
 * ============================================================================
 */
if (strcasecmp((string) ($_SESSION['user_type'] ?? ''), 'admin') !== 0) {
    echo '<div class="alert alert-danger m-3">Only admins can use System Consultations.</div>';
    return;
}
include_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../shared/helpers/consult.php';
consult_schema($conn);
$csActive = consult_active();
?>
<link rel="stylesheet" href="../assets/css/inventory_table.css">
<link rel="stylesheet" href="../assets/css/consultations.css">

<div class="cs-page">
    <!-- ===== ITAAS ===== -->
    <div class="cs-hero">
        <div class="cs-hero-txt">
            <h4 class="cs-title"><i class="bi bi-chat-square-text"></i>System Consultations</h4>
            <p>Record each consultation about the system. Use <b>Consultation mode</b> to walk through any page, try things without saving, and box an area to comment on it.</p>
        </div>
        <button type="button" class="btn btn-primary cs-new" id="csNewBtn"><i class="bi bi-plus-lg me-1"></i>New consultation</button>
    </div>

    <?php if ($csActive): ?>
    <div class="cs-live" id="csLive">
        <span class="cs-live-dot" aria-hidden="true"></span>
        <div><b>Consultation mode is on</b> · <?= htmlspecialchars($csActive['code'] . ' · ' . $csActive['title']) ?><small>Nothing you change is saved. Right-click and drag on any page to box an area and comment.</small></div>
        <button type="button" class="btn btn-sm btn-light ms-auto" data-cs-exit><i class="bi bi-box-arrow-left me-1"></i>Exit consultation mode</button>
    </div>
    <?php endif; ?>

    <!-- ===== BUOD ===== -->
    <div class="cs-kpis" id="csKpis">
        <div class="cs-kpi"><span class="cs-kpi-ico is-blue"><i class="bi bi-journal-text"></i></span><div><b data-kpi="total">0</b><small>Consultations</small></div></div>
        <div class="cs-kpi"><span class="cs-kpi-ico is-amber"><i class="bi bi-broadcast"></i></span><div><b data-kpi="ongoing">0</b><small>Ongoing</small></div></div>
        <div class="cs-kpi"><span class="cs-kpi-ico is-red"><i class="bi bi-pin-angle"></i></span><div><b data-kpi="open">0</b><small>Open notes</small></div></div>
        <div class="cs-kpi"><span class="cs-kpi-ico is-green"><i class="bi bi-calendar3"></i></span><div><b data-kpi="month">0</b><small>This month</small></div></div>
    </div>

    <!-- ===== LISTAHAN ===== -->
    <div class="card shadow-sm rounded-3 cs-card">
        <div class="cs-toolbar">
            <div class="cs-search"><i class="bi bi-search"></i><input type="search" class="form-control form-control-sm" id="csSearch" placeholder="Search number, topic, version, people…" autocomplete="off"></div>
            <div class="cs-chips" role="tablist" aria-label="Filter by status">
                <button type="button" class="cs-chip active" data-cs-status="">All <span data-chip-n="">0</span></button>
                <button type="button" class="cs-chip" data-cs-status="scheduled">Scheduled <span data-chip-n="scheduled">0</span></button>
                <button type="button" class="cs-chip" data-cs-status="ongoing">Ongoing <span data-chip-n="ongoing">0</span></button>
                <button type="button" class="cs-chip" data-cs-status="completed">Completed <span data-chip-n="completed">0</span></button>
                <button type="button" class="cs-chip" data-cs-status="cancelled">Cancelled <span data-chip-n="cancelled">0</span></button>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table align-middle inv-table cs-table w-100" id="csTable">
                <thead>
                    <tr>
                        <th><div class="inv-th">#</div></th>
                        <th><div class="inv-th">Date</div></th>
                        <th><div class="inv-th">Topic</div></th>
                        <th><div class="inv-th">System version</div></th>
                        <th><div class="inv-th">Facilitator</div></th>
                        <th><div class="inv-th">Notes</div></th>
                        <th><div class="inv-th">Status</div></th>
                        <th class="text-end no-sort"><div class="inv-th justify-content-end">Actions</div></th>
                    </tr>
                </thead>
                <tbody id="csBody"><tr><td colspan="8" class="cs-empty"><span class="spinner-border spinner-border-sm me-2"></span>Loading…</td></tr></tbody>
            </table>
        </div>
    </div>
</div>

<!--
  ============================================================================
   GAWA / BAGUHIN NG KONSULTASYON
  ============================================================================
-->
<div class="modal fade" id="csFormModal" tabindex="-1" aria-labelledby="csFormTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <form class="modal-content border-0 shadow-lg" id="csForm" novalidate autocomplete="off">
            <div class="modal-header cs-modal-head">
                <h5 class="modal-title" id="csFormTitle"><i class="bi bi-plus-lg me-2"></i>New consultation</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="id" value="">
                <div class="cs-sec"><span>1</span>Details</div>
                <div class="row g-3">
                    <div class="col-md-8">
                        <label class="form-label" for="csTitle">Topic <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="csTitle" name="title" maxlength="150" required placeholder="e.g., Purchasing LMR approval flow review">
                        <div class="invalid-feedback" data-err="title"></div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="csType">Type <span class="text-danger">*</span></label>
                        <select class="form-select" id="csType" name="type"></select>
                        <div class="invalid-feedback" data-err="type"></div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="csDate">Consultation date <span class="text-danger">*</span></label>
                        <input type="date" class="form-control" id="csDate" name="date" required>
                        <div class="invalid-feedback" data-err="date"></div>
                    </div>
                    <div class="col-md-4 col-6">
                        <label class="form-label" for="csStart">Start time</label>
                        <input type="time" class="form-control" id="csStart" name="time_start">
                        <div class="invalid-feedback" data-err="time_start"></div>
                    </div>
                    <div class="col-md-4 col-6">
                        <label class="form-label" for="csEnd">End time</label>
                        <input type="time" class="form-control" id="csEnd" name="time_end">
                        <div class="invalid-feedback" data-err="time_end"></div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="csVersion">System version</label>
                        <input type="text" class="form-control" id="csVersion" name="version" maxlength="30" list="csVersions" placeholder="e.g., v3.00">
                        <datalist id="csVersions"></datalist>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="csEnv">Environment</label>
                        <select class="form-select" id="csEnv" name="environment">
                            <option value="staging">Staging</option>
                            <option value="production-1">Production 1</option>
                            <option value="production-2">Production 2</option>
                            <option value="production">Production</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="csStatus">Status</label>
                        <select class="form-select" id="csStatus" name="status"></select>
                    </div>
                </div>

                <div class="cs-sec mt-4"><span>2</span>People</div>
                <div class="row g-3">
                    <div class="col-md-5">
                        <label class="form-label" for="csFac">Facilitator</label>
                        <select class="form-select" id="csFac" name="facilitator_id"></select>
                    </div>
                    <div class="col-md-7">
                        <label class="form-label" for="csAttFind">Attendees</label>
                        <div class="cs-att" id="csAtt">
                            <div class="cs-att-chips" id="csAttChips"></div>
                            <input type="text" class="cs-att-input" id="csAttFind" placeholder="Search a user, or type a name and press Enter" autocomplete="off" aria-controls="csAttDrop">
                            <div class="cs-att-drop" id="csAttDrop" hidden></div>
                        </div>
                        <div class="form-text">Outside guests: type the name and press Enter.</div>
                    </div>
                </div>

                <div class="cs-sec mt-4"><span>3</span>Agenda and results</div>
                <div class="row g-3">
                    <div class="col-12">
                        <label class="form-label" for="csAgenda">Agenda / purpose</label>
                        <textarea class="form-control" id="csAgenda" name="agenda" rows="3" maxlength="5000" placeholder="What will be checked or discussed?"></textarea>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="csSummary">Summary / outcome</label>
                        <textarea class="form-control" id="csSummary" name="summary" rows="4" maxlength="10000" placeholder="What was agreed or found?"></textarea>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="csActions">Action items</label>
                        <textarea class="form-control" id="csActions" name="action_items" rows="4" maxlength="5000" placeholder="One per line, e.g. Fix the LMR print header — Reynier"></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <span class="me-auto small text-muted" id="csFormCode"></span>
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="csSave"><span class="spinner-border spinner-border-sm me-1 d-none" aria-hidden="true"></span>Save</button>
            </div>
        </form>
    </div>
</div>

<!--
  ============================================================================
   DETALYE NG KONSULTASYON (+ mga note bawat page)
  ============================================================================
-->
<div class="modal fade" id="csViewModal" tabindex="-1" aria-labelledby="csViewTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header cs-modal-head">
                <h5 class="modal-title" id="csViewTitle"><i class="bi bi-chat-square-text me-2"></i>Consultation</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-0" id="csViewBody"></div>
            <div class="modal-footer" id="csViewFoot"></div>
        </div>
    </div>
</div>

<script>window.CS_ACTIVE = <?= json_encode($csActive ? (int) $csActive['id'] : 0) ?>;</script>
<script src="../assets/js/consultations.js"></script>
