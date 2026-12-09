<?php
/*
 * ============================================================================
 *  MY SIGNATURES (admin)
 * ============================================================================
 *  ANO ITO : Page ng e-signature ng naka-login na user:
 *              1. Saved signatures: 3 slot; naka-blur (censored) ang preview
 *                 hanggang i-click ang "mata"; may PRESET (default) na signature
 *              2. Add a signature:
 *                   - kaliwa: pumirma rito (mouse / touchpad / stylus)
 *                   - kanan : QR para pumirma sa phone; realtime ang pagdating
 *  GAMIT   : admin/index.php?page=signature
 *  DATA    : ?ajax=signature_api (admin/signature/signature_api.php)
 *            Realtime: topic "sig.<user_id>" (../rt/sub) -> opened / saved
 *  OUTPUT  : HTML ng page. CSS: assets/css/signature.css
 *            JS: assets/js/signature_pad.js + assets/js/signature_page.js
 * ============================================================================
 */
// User portal (user/index.php) ang tumawag: naka-login na at may $conn na
if (!defined('ITSM_PORTAL') || ITSM_PORTAL === 'admin') {
    include_once __DIR__ . '/../../includes/auth.php';
    include_once __DIR__ . '/../../includes/db.php';
}
require_once __DIR__ . '/../../shared/helpers/signature.php';
require_once __DIR__ . '/../../shared/helpers/realtime.php';

$sgUid   = (int) $_SESSION['user_id'];
$sgItems = sig_list($conn, $sgUid);
$sgTopic = 'sig.' . $sgUid;
$sgRt    = rt_sub_url([$sgTopic], rt_token($sgUid, [$sgTopic], 3600));
?>
<link rel="stylesheet" href="../assets/css/signature.css">

<div class="sg-page">
    <!-- ===== HEADER ===== -->
    <div class="sg-top">
        <span class="sg-top-icon"><i class="fa-solid fa-signature"></i></span>
        <div class="min-w-0">
            <h4 class="sg-title">My signatures</h4>
            <div class="sg-sub">Save up to <?= SIG_MAX ?> signatures. Your <b>preset</b> is used automatically when you sign documents.</div>
        </div>
        <span class="sg-usage" id="sgUsage"><span class="sg-usage-bar"><span id="sgUsageFill"></span></span><span id="sgUsageText"></span></span>
    </div>

    <!-- ===== 1. SAVED SIGNATURES (3 slot) ===== -->
    <section class="sg-card">
        <div class="sg-card-head">
            <div>
                <h5>Saved signatures</h5>
                <p><i class="fa-solid fa-shield-halved me-1"></i>Previews are hidden for privacy. Click <i class="fa-regular fa-eye"></i> to show one for 10 seconds.</p>
            </div>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="sgRevealAll"><i class="fa-regular fa-eye me-1"></i><span>Show all</span></button>
        </div>
        <div class="sg-slots" id="sgSlots" aria-live="polite"></div>
    </section>

    <!-- ===== 2. ADD A SIGNATURE ===== -->
    <section class="sg-card" id="sgAdd">
        <div class="sg-card-head">
            <div>
                <h5>Add a signature</h5>
                <p>Sign on this screen, or scan the QR code to sign on your phone.</p>
            </div>
        </div>

        <div class="sg-full d-none" id="sgFull">
            <i class="fa-solid fa-box-archive"></i>
            <div><b>All <?= SIG_MAX ?> slots are used.</b><br>Delete a signature above to add a new one.</div>
        </div>

        <div class="sg-add" id="sgAddBody">
            <!-- KALIWA: PAD -->
            <div class="sg-draw">
                <div class="sg-toolbar">
                    <div class="sg-colors" role="radiogroup" aria-label="Ink color">
                        <button type="button" class="sg-color active" data-color="#0f172a" style="--c:#0f172a" title="Black" aria-label="Black ink"></button>
                        <button type="button" class="sg-color" data-color="#1E3A8A" style="--c:#1E3A8A" title="Navy" aria-label="Navy ink"></button>
                        <button type="button" class="sg-color" data-color="#2563eb" style="--c:#2563eb" title="Blue" aria-label="Blue ink"></button>
                        <button type="button" class="sg-color" data-color="#dc2626" style="--c:#dc2626" title="Red" aria-label="Red ink"></button>
                        <!-- Custom na kulay (color picker): nagiging kulay ng napili ang bilog -->
                        <label class="sg-color sg-color-custom" title="Custom color" aria-label="Custom ink color">
                            <input type="color" id="sgColorPick" value="#7c3aed">
                        </label>
                    </div>
                    <span class="sg-tool-sep"></span>
                    <div class="sg-sizes" role="radiogroup" aria-label="Pen size">
                        <button type="button" class="sg-size" data-w="1.6" title="Fine"><span style="--d:4px"></span></button>
                        <button type="button" class="sg-size active" data-w="2.4" title="Medium"><span style="--d:6px"></span></button>
                        <button type="button" class="sg-size" data-w="3.4" title="Bold"><span style="--d:9px"></span></button>
                    </div>
                    <div class="ms-auto d-flex gap-1">
                        <button type="button" class="sg-tool" id="sgUndo" disabled title="Undo (Ctrl + Z)"><i class="fa-solid fa-rotate-left"></i><span>Undo</span></button>
                        <button type="button" class="sg-tool" id="sgClear" disabled title="Clear"><i class="fa-solid fa-eraser"></i><span>Clear</span></button>
                    </div>
                </div>
                <div class="sg-pad">
                    <canvas id="sgCanvas" aria-label="Signature area"></canvas>
                    <div class="sg-pad-hint" id="sgHint"><i class="fa-solid fa-pen-nib"></i>Sign here</div>
                    <div class="sg-pad-line"><span>✕</span></div>
                </div>
                <div class="sg-draw-foot">
                    <small class="text-muted"><i class="fa-solid fa-circle-info me-1"></i>Use your mouse, touchpad or a stylus. The image is trimmed and saved with a transparent background.</small>
                    <button type="button" class="btn btn-primary px-4" id="sgSave" disabled><i class="fa-solid fa-floppy-disk me-1"></i>Save signature</button>
                </div>
            </div>

            <div class="sg-or"><span>or</span></div>

            <!-- KANAN: PHONE / QR -->
            <div class="sg-phone" id="sgPhone" data-state="idle">
                <div class="sg-phone-title"><i class="fa-solid fa-mobile-screen-button me-2"></i>Sign on your phone</div>

                <div class="sg-qr">
                    <div class="sg-qr-img" id="sgQrImg"></div>
                    <div class="sg-qr-cover" id="sgQrCover">
                        <i class="fa-solid fa-qrcode"></i>
                        <button type="button" class="btn btn-primary btn-sm" id="sgQrShow"><i class="fa-solid fa-qrcode me-1"></i>Show QR code</button>
                    </div>
                </div>

                <div class="sg-status" id="sgStatus" aria-live="polite">
                    <span class="sg-status-dot"></span><span class="sg-status-text">Works on any phone camera, no app needed.</span>
                </div>

                <ol class="sg-steps">
                    <li>Open your phone camera and scan the code.</li>
                    <li>Sign with your finger, then tap <b>Save</b>.</li>
                    <li>It appears here right away.</li>
                </ol>

                <div class="sg-phone-foot">
                    <span class="sg-timer" id="sgTimer"><i class="fa-regular fa-clock me-1"></i><span>10:00</span></span>
                    <button type="button" class="btn btn-sm btn-link" id="sgCopy" disabled><i class="fa-regular fa-copy me-1"></i>Copy link</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="sgQrNew" disabled><i class="fa-solid fa-rotate me-1"></i>New code</button>
                </div>
            </div>
        </div>
    </section>
</div>

<script>
window.SIGNATURES = {
    items: <?= json_encode($sgItems) ?>,
    max: <?= SIG_MAX ?>,
    realtime: <?= json_encode($sgRt) ?>
};
</script>
<script src="../assets/js/signature_pad.js"></script>
<script src="../assets/js/signature_page.js"></script>
