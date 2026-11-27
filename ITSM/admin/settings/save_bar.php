<?php
/*
 * ============================================================================
 *  SAVE BAR (piraso ng Settings card)
 * ============================================================================
 *  ANO ITO : Footer ng bawat card: "Unsaved changes" + Discard + Save.
 *            Naka-disable ang Save hangga't walang binago.
 *  GAMIT   : include __DIR__ . '/settings/save_bar.php';  (sa loob ng <form class="st-card">)
 *  DATA    : Wala
 *  OUTPUT  : HTML lang. Galaw: assets/js/settings.js
 * ============================================================================
 */
?>
<div class="st-foot">
    <span class="st-dirty"><i class="fa-solid fa-circle-exclamation me-1"></i>You have unsaved changes</span>
    <span class="st-saved"><i class="fa-solid fa-circle-check me-1"></i>All changes saved</span>
    <button type="button" class="btn btn-outline-secondary btn-sm" data-st-discard disabled>Discard</button>
    <button type="submit" class="btn btn-primary btn-sm px-3" data-st-save disabled><i class="fa-solid fa-floppy-disk me-1"></i>Save changes</button>
</div>
