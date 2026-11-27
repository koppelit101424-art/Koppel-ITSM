<?php
/*
 * ============================================================================
 *  TABLE SKELETON
 * ============================================================================
 *  ANO ITO : Shimmer na "loading" na kahugis ng table (toolbar, header,
 *            10 row, footer). Nakikita habang inihahanda ng DataTables ang
 *            table; tinatanggal ng assets/js/assets_page.js pagka-init.
 *  GAMIT   : <div class="card ap-card" data-table="desktopTable"><div class="card-body">
 *              <?php include __DIR__ . '/includes/table_skeleton.php'; ?>
 *              <div class="table-responsive ap-table-wrap"> ...table... </div>
 *            (All Assets at Desktops)
 *  DATA    : Wala
 *  OUTPUT  : HTML lang. CSS: assets/css/assets_page.css (ap-skel, ap-sk)
 * ============================================================================
 */
?>
<div class="ap-skel" id="apSkel" aria-hidden="true">
    <div class="ap-skel-bar">
        <span class="ap-sk" style="width:38%;height:38px"></span>
        <span class="ap-sk ms-auto" style="width:70px;height:31px"></span>
        <span class="ap-sk" style="width:96px;height:31px"></span>
        <span class="ap-sk" style="width:120px;height:31px"></span>
        <span class="ap-sk" style="width:96px;height:31px"></span>
    </div>
    <div class="ap-skel-head"><?php foreach ([4, 8, 22, 18, 6, 12, 10] as $w): ?><span class="ap-sk" style="width:<?= $w ?>%"></span><?php endforeach; ?></div>
    <?php for ($i = 0; $i < 10; $i++): ?>
    <div class="ap-skel-row">
        <span class="ap-sk" style="width:4%"></span>
        <span class="ap-sk" style="width:8%"></span>
        <span class="ap-sk-item"><span class="ap-sk" style="width:<?= 55 + ($i * 13) % 35 ?>%"></span><span class="ap-sk sm" style="width:<?= 30 + ($i * 7) % 25 ?>%"></span></span>
        <span class="ap-sk" style="width:<?= 10 + ($i * 5) % 9 ?>%"></span>
        <span class="ap-sk" style="width:5%"></span>
        <span class="ap-sk" style="width:11%"></span>
        <span class="ap-sk pill" style="width:9%"></span>
    </div>
    <?php endfor; ?>
    <div class="ap-skel-foot"><span class="ap-sk" style="width:22%"></span><span class="ap-sk ms-auto" style="width:28%"></span></div>
</div>
