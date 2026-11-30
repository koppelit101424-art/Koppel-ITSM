<?php
/*
 * ============================================================================
 *  CHANGE LOGS MODAL
 * ============================================================================
 *  ANO ITO : Pop-up (Bootstrap modal) ng mga pagbabago sa system, dalawang
 *            column:
 *              kaliwa - listahan ng versions (pinakabago sa itaas)
 *              kanan  - laman ng napiling version
 *            Tuwing bubuksan, ang PINAKABAGONG version ang nakabukas.
 *
 *  GAMIT   : <?php $clPortal = 'user'; include __DIR__ . '/../shared/changelog_modal.php'; ?>   (admin/header.php, user/header.php)
 *            Binubuksan ng icon button sa header:
 *              data-bs-toggle="modal" data-bs-target="#changelogModal"
 *
 *  DATA    : Mga file na changelog-vX.XX.txt sa ITSM/shared/changelogs/,
 *            binabasa ng shared/helpers/changelog.php. Kusang nade-detect
 *            ang bagong file (tingnan ang README.txt sa folder na iyon).
 *
 *  OUTPUT  : HTML ng #changelogModal + maliit na JavaScript. Lahat ng text
 *            ay dumadaan sa htmlspecialchars.
 * ============================================================================
 */
require_once __DIR__ . '/helpers/changelog.php';
$clPortal  = ($clPortal ?? 'admin') === 'user' ? 'user' : 'admin';
$clName    = $clPortal === 'user' ? "What's New" : 'Change Logs';
$changelog = changelog_load($clPortal);     // pinakabago muna; users: para sa kanila lang

$clE = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
// Petsa: may oras kapag may oras sa file (o galing sa oras ng pag-save)
$clDate = static fn(array $e, string $d, string $dt) => changelog_date($e, $d, $dt);
?>
<style>
/* ------------------------------------------------------------------------
   CHANGE LOGS - icon button sa header at itsura ng modal
   ------------------------------------------------------------------------ */
.changelog-btn { background: transparent; border: 0; padding: .35rem .5rem; line-height: 1; font-size: 1.15rem; border-radius: .4rem; }
.changelog-btn i { color: #64748b; transition: color .15s; }
.changelog-btn:hover i, .changelog-btn:focus-visible i { color: #1E3A8A; }
.changelog-btn:focus-visible { outline: 2px solid #1E3A8A; outline-offset: 1px; }

#changelogModal .cl-head { background: #1E3A8A; color: #fff; padding: .9rem 1.25rem; } #changelogModal .cl-head .modal-title { font-weight: 600; font-size: 1.05rem; }
#changelogModal .modal-content { overflow: hidden; }
#changelogModal .modal-body    { padding: 0; }
.cl-layout { display: flex; height: min(65vh, 560px); }

/* Kaliwa: listahan ng versions */
.cl-side { flex: 0 0 240px; overflow-y: auto; background: #f8fafc; border-right: 1px solid #e5e7eb; padding: .5rem; }
.cl-ver {
    display: block; width: 100%; text-align: left; border: 0; background: transparent;
    padding: .55rem .7rem; border-radius: .5rem; margin-bottom: .15rem;
}
.cl-ver:hover { background: #eef2ff; }
.cl-ver.active { background: #1E3A8A; color: #fff; }
.cl-ver:focus-visible { outline: 2px solid #1E3A8A; outline-offset: 1px; }
.cl-ver-no    { font-weight: 600; font-size: .875rem; }
.cl-ver-latest { font-size: .65rem; font-weight: 600; padding: 0 .4rem; border-radius: 999px; background: #dcfce7; color: #166534; margin-left: .35rem; vertical-align: middle; }
.cl-ver-title { display: block; font-size: .78rem; color: #475569; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.cl-ver-date  { display: block; font-size: .7rem; color: #94a3b8; }
.cl-ver.active .cl-ver-title, .cl-ver.active .cl-ver-date { color: rgba(255, 255, 255, .8); }

/* Kanan: laman ng napiling version */
.cl-main { flex: 1 1 auto; min-width: 0; overflow-y: auto; padding: 1.25rem 1.5rem; }
.cl-pane { display: none; }
.cl-pane.active { display: block; }
.cl-pane h5 { font-weight: 700; color: #1f2937; margin: 0 0 .15rem; }
.cl-pane-meta { font-size: .8rem; color: #64748b; margin-bottom: 1rem; }
/* Major / Minor update */
.cl-upd       { display: inline-block; font-size: .65rem; font-weight: 600; padding: 0 .4rem; border-radius: 999px; margin-left: .35rem; vertical-align: middle; }
.cl-upd-major { background: #fee2e2; color: #991b1b; }
.cl-upd-minor { background: #e0e7ff; color: #3730a3; }
.cl-pane ul { padding-left: 1.2rem; font-size: .9rem; color: #374151; margin: .4rem 0 1rem; }
.cl-pane li { margin-bottom: .45rem; }
.cl-badge { display: inline-flex; align-items: center; gap: .3rem; padding: .1rem .5rem; border-radius: 999px; font-size: .7rem; font-weight: 600; }
.cl-new      { background: #dcfce7; color: #166534; }
.cl-improved { background: #e0f2fe; color: #075985; }
.cl-fixed    { background: #fef3c7; color: #92400e; }
.cl-security { background: #ede9fe; color: #5b21b6; }
.cl-removed  { background: #fee2e2; color: #991b1b; }
.cl-other    { background: #f1f5f9; color: #475569; }
.cl-badge    { text-transform: capitalize; }
.cl-empty    { color: #94a3b8; padding: 2rem; text-align: center; width: 100%; }

/* Maliit na screen: listahan sa itaas, laman sa ibaba */
@media (max-width: 767.98px) {
    .cl-layout { flex-direction: column; height: 75vh; }
    .cl-side { flex: 0 0 auto; max-height: 35%; border-right: 0; border-bottom: 1px solid #e5e7eb; }
}
</style>

<div class="modal fade" id="changelogModal" tabindex="-1" aria-labelledby="changelogTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-centered">
    <div class="modal-content border-0 shadow-lg">
      <div class="modal-header cl-head">
        <h5 class="modal-title" id="changelogTitle"><i class="fas fa-clock-rotate-left me-2"></i><?= $clE($clName) ?></h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>

      <div class="modal-body">
        <div class="cl-layout">

          <!-- KALIWA: versions (pinakabago sa itaas) -->
          <div class="cl-side" role="tablist" aria-label="Versions">
            <?php foreach ($changelog as $i => $entry): ?>
              <button type="button" class="cl-ver<?= $i === 0 ? ' active' : '' ?>" role="tab"
                      data-cl="<?= $i ?>" aria-selected="<?= $i === 0 ? 'true' : 'false' ?>">
                <span class="cl-ver-no"><?= $clE($entry['version']) ?></span><?php if ($i === 0): ?><span class="cl-ver-latest">Latest</span><?php endif; ?><?php if ($entry['update'] !== ''): ?><span class="cl-upd cl-upd-<?= strtolower($entry['update']) ?>"><?= $clE($entry['update']) ?></span><?php endif; ?>
                <span class="cl-ver-title"><?= $clE($entry['title']) ?></span>
                <span class="cl-ver-date"><?= $clE($clDate($entry, 'M j, Y', 'M j, Y g:i A')) ?></span>
              </button>
            <?php endforeach; ?>
          </div>

          <!-- KANAN: laman ng napiling version -->
          <div class="cl-main">
            <?php if (!$changelog): ?>
              <div class="cl-empty"><?= $clPortal === 'user' ? 'Nothing new yet.' : 'No change logs yet. Add a changelog-vX.XX.txt file in shared/changelogs/.' ?></div>
            <?php endif; ?>
            <?php foreach ($changelog as $i => $entry): ?>
              <div class="cl-pane<?= $i === 0 ? ' active' : '' ?>" role="tabpanel" data-cl="<?= $i ?>">
                <h5><?= $clE($entry['title']) ?></h5>
                <div class="cl-pane-meta"><?= $clE($entry['version']) ?> &middot; <?= $clE($clDate($entry, 'F j, Y', 'F j, Y g:i A')) ?><?php if ($entry['update'] !== ''): ?> &middot; <span class="cl-upd cl-upd-<?= strtolower($entry['update']) ?> ms-0"><?= $clE($entry['update']) ?> update</span><?php endif; ?></div>
                <?php foreach ($entry['sections'] as $section): ?>
                  <?php [$class, $icon] = changelog_badge($section['label']); ?>
                  <span class="cl-badge <?= $class ?>"><i class="fas <?= $icon ?>"></i><?= $clE($section['label']) ?></span>
                  <ul>
                    <?php foreach ($section['items'] as $item): ?>
                      <li><?= $clE($item) ?></li>
                    <?php endforeach; ?>
                  </ul>
                <?php endforeach; ?>
              </div>
            <?php endforeach; ?>
          </div>

        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<script>
/*
 * ----------------------------------------------------------------------------
 *  CHANGE LOGS - pagpili ng version
 * ----------------------------------------------------------------------------
 *  ANO ITO : Click sa version (kaliwa) = ipakita ang laman nito (kanan).
 *            Tuwing bubuksan ang modal, ang pinakabago (una sa listahan) ang
 *            pinipili at bumabalik sa itaas ang scroll.
 * ----------------------------------------------------------------------------
 */
(function () {
    const modal = document.getElementById('changelogModal');
    if (!modal) return;

    function show(index) {
        modal.querySelectorAll('.cl-ver').forEach(btn => {
            const on = btn.dataset.cl === String(index);
            btn.classList.toggle('active', on);
            btn.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        modal.querySelectorAll('.cl-pane').forEach(pane =>
            pane.classList.toggle('active', pane.dataset.cl === String(index)));
        modal.querySelector('.cl-main').scrollTop = 0;
    }

    modal.querySelector('.cl-side').addEventListener('click', function (e) {
        const btn = e.target.closest('.cl-ver');
        if (btn) show(btn.dataset.cl);
    });

    // Tuwing bubuksan: pinakabago ang nakabukas
    modal.addEventListener('show.bs.modal', function () {
        show(0);
        modal.querySelector('.cl-side').scrollTop = 0;
    });
})();
</script>
