<?php
/*
 * ============================================================================
 *  NOTIFICATION BELL (shared: admin + user header)
 * ============================================================================
 *  ANO ITO : Bell sa kaliwa ng pangalan (upper right) + dropdown ng
 *            notifications ng naka-login na user (hal. bagong announcement).
 *            Pulang bilang = hindi pa nababasa. May bagong dumating ->
 *            ring ng bell, badge sa sidebar, at bilang sa title ng tab (walang
 *            toast); agad itong dumarating (realtime hub), may reserbang
 *            pag-check kada minuto.
 *  GAMIT   : <?php include __DIR__ . '/../shared/notifications/bell.php'; ?>
 *            (admin/header.php at user/header.php, bago ang pangalan ng user)
 *  DATA    : GET/POST index.php?ajax=notifications (shared/notifications/api.php)
 *            Realtime: topic "notify" (shared/helpers/realtime.php)
 *            CSS: assets/css/notif_bell.css ; JS: assets/js/notif_bell.js
 *  OUTPUT  : HTML ng bell at dropdown (pinupunan ng JS)
 * ============================================================================
 */
require_once __DIR__ . '/../helpers/live.php';
$nbUid = (int) ($_SESSION['user_id'] ?? 0);
$nbRt  = $nbUid ? rt_sub_url(live_topics(), rt_token($nbUid, live_topics())) : '';
?>
<link rel="stylesheet" href="../assets/css/notif_bell.css">
<div class="dropdown nb-wrap" id="nbWrap" data-uid="<?= $nbUid ?>" data-rt="<?= htmlspecialchars($nbRt, ENT_QUOTES) ?>">
    <button type="button" class="nb-bell" id="nbBell" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="Notifications">
        <i class="bi bi-bell-fill"></i>
        <span class="nb-count d-none" id="nbCount">0</span>
    </button>
    <div class="dropdown-menu dropdown-menu-end nb-menu shadow" aria-labelledby="nbBell">
        <div class="nb-head">
            <b>Notifications</b>
            <button type="button" class="nb-readall" id="nbReadAll" disabled>Mark all as read</button>
        </div>
        <ul class="nb-list" id="nbList" aria-live="polite">
            <li class="nb-empty">Loading…</li>
        </ul>
    </div>
</div>
<script src="../assets/js/live_tables.js" defer></script>
<script src="../assets/js/notif_bell.js" defer></script>
