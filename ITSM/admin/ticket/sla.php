<?php
/*
 * ============================================================================
 *  SLA PERFORMANCE (admin)
 * ============================================================================
 *  ANO ITO : Dashboard ng SLA ng IT team sa napiling petsa:
 *              - date range: preset (This month, Last month, Last 30 days,
 *                This quarter, This year) o custom
 *              - KPI: Response SLA, Resolution SLA (ring), Overall SLA met,
 *                CSAT (stars + distribution), Resolved / Open ngayon
 *              - Bawat priority: target, bilang, % response / resolution, average
 *              - Leaderboard ng IT staff: SLA %, met / failed (click = detalye),
 *                average resolution, CSAT, open
 *              - Detalye: pop-up na listahan ng ticket + status timeline (AJAX)
 *              - "SLA settings" button -> Settings page (#sla): targets,
 *                business hours at holidays ay doon lang binabago
 *            Palit ng petsa: AJAX (walang reload); naka-update ang URL at Back.
 *  GAMIT   : admin/index.php?page=ticket/sla&start=2026-11-01&end=2026-11-30
 *  DATA    : includes/sla_engine.php (sla_range), includes/sla_body.php (laman)
 *            Palit ng petsa: ?ajax=sla_data (includes/sla_data.php)
 *            Detalye: ?ajax=sla_ticket_logs (includes/sla_ticket_logs.php)
 *  OUTPUT  : HTML ng page. CSS: assets/css/sla.css ; JS: assets/js/sla.js
 * ============================================================================
 */
include __DIR__ . '/../../includes/auth.php';
include __DIR__ . '/../../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module): bawal tingnan -> lock, walang data
require_once __DIR__ . '/../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
if (!perm_allowed($conn, 'sla.view', true)) {
    echo perm_page_lock('sla.view', 'the SLA report');
    return;
}
require_once __DIR__ . '/includes/sla_engine.php';

/* ---------- PETSA (sla_range sa sla_engine.php) ---------- */
$R          = sla_range($_GET);
[$start, $end, $active, $presets, $rangeLabel] = [$R['start'], $R['end'], $R['active'], $R['presets'], $R['label']];
$today      = date('Y-m-d');
$h          = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$pColor     = ['highest' => '#8b0a17', 'high' => '#dc2626', 'medium' => '#f59e0b', 'low' => '#2563eb', 'lowest' => '#93c5fd'];
?>
<link rel="stylesheet" href="../assets/css/sla.css?v=<?= @filemtime(__DIR__ . '/../../assets/css/sla.css') ?>">

<div class="sla-page">
    <!-- ===== HEADER + PETSA ===== -->
    <div class="sla-top">
        <span class="sla-top-icon"><i class="fa-solid fa-gauge-high"></i></span>
        <div class="min-w-0">
            <h4 class="sla-title">SLA performance</h4>
            <div class="sla-sub"><span id="slaRangeLabel"><?= $h($rangeLabel) ?></span> · resolved &amp; closed tickets created in this period</div>
        </div>
        <!-- SLA settings: nasa Settings page (SLA & business hours) -->
        <a href="?page=settings#sla" class="btn btn-sm btn-outline-secondary ms-auto" data-perm="settings.manage"><i class="fa-solid fa-sliders me-1"></i>SLA settings</a>
    </div>

    <form class="sla-range" method="get" id="slaRange" data-no-guard>
        <input type="hidden" name="page" value="ticket/sla">
        <div class="sla-presets" role="group" aria-label="Date range">
            <?php foreach ($presets as $k => [$label, $s, $e]): ?>
            <a class="sla-preset<?= $active === $k ? ' active' : '' ?>" data-preset="<?= $k ?>" data-start="<?= $s ?>" data-end="<?= $e ?>" href="?page=ticket/sla&start=<?= $s ?>&end=<?= $e ?>"><?= $h($label) ?></a>
            <?php endforeach; ?>
            <span class="sla-preset<?= $active === 'custom' ? ' active' : '' ?>" id="slaCustomChip" data-preset="custom">Custom</span>
        </div>
        <div class="sla-dates">
            <i class="fa-regular fa-calendar"></i>
            <input type="date" name="start" value="<?= $h($start) ?>" max="<?= $today ?>" aria-label="Start date" class="form-control form-control-sm">
            <span>to</span>
            <input type="date" name="end" value="<?= $h($end) ?>" max="<?= $today ?>" aria-label="End date" class="form-control form-control-sm">
            <button type="submit" class="btn btn-sm btn-primary">Apply</button>
        </div>
    </form>

    <!-- ===== LAMAN (napapalitan via AJAX: ?ajax=sla_data) ===== -->
    <div class="sla-body" id="slaBody" aria-live="polite" aria-busy="false">
        <?php include __DIR__ . '/includes/sla_body.php'; ?>
    </div>
</div>

<!-- ===== DETALYE (pop-up) ===== -->
<div class="modal fade" id="slaDetailModal" tabindex="-1" aria-labelledby="slaDetailTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg sla-modal">
            <div class="modal-header sla-modal-head">
                <div class="min-w-0">
                    <h5 class="modal-title text-truncate" id="slaDetailTitle">Tickets</h5>
                    <div class="sla-modal-sub" id="slaDetailSub"></div>
                </div>
                <div class="sla-modal-search ms-auto me-2">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="search" id="slaDetailSearch" placeholder="Search ticket, subject…" autocomplete="off" aria-label="Search tickets">
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body sla-modal-body" id="slaDetailBody"></div>
        </div>
    </div>
</div>

<script>
window.SLA_PAGE = { start: <?= json_encode($start) ?>, end: <?= json_encode($end) ?>, colors: <?= json_encode($pColor) ?> };
</script>
<script src="../assets/js/sla.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/sla.js') ?>"></script>
