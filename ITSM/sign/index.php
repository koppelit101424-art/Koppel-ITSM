<?php
/*
 * ============================================================================
 *  SIGN ON PHONE (mobile page ng QR)
 * ============================================================================
 *  ANO ITO : Bubukas kapag na-scan ang QR sa "My Signatures" page. Dito
 *            pumipirma ang user gamit ang daliri / stylus sa phone; pagka-save,
 *            lalabas agad sa computer (realtime).
 *            WALANG login dito: ang QR token mismo ang patunay
 *              - random (48 hex), naka-hash sa DB, 10 minuto lang
 *              - isang beses lang magagamit (pagka-save, patay na)
 *  GAMIT   : /ITSM/sign/?t=<token>                (GET  -> page)
 *            /ITSM/sign/?t=<token>&action=save    (POST JSON {image})
 *  DATA    : shared/helpers/signature.php (signature_qr_tokens, user_signatures)
 *            Realtime: topic "sig.<user_id>" -> event opened / saved
 *  OUTPUT  : HTML (page) o JSON (save)
 * ============================================================================
 */
include __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../shared/helpers/signature.php';
require_once __DIR__ . '/../shared/helpers/realtime.php';

header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$token = (string) ($_GET['t'] ?? '');
$tok   = sig_token_check($conn, $token);

/* ---------- SAVE (POST) ---------- */
if (($_GET['action'] ?? '') === 'save') {
    header('Content-Type: application/json; charset=utf-8');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo '{"success":false,"message":"Invalid request."}'; exit; }
    if (!$tok) { http_response_code(410); echo json_encode(['success' => false, 'message' => 'This link has expired or was already used. Scan a new QR code on your computer.']); exit; }
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $uid = (int) $tok['user_id'];
    $r = sig_save_png($conn, $uid, (string) ($in['image'] ?? ''), 'phone');
    if (!$r['ok']) { http_response_code(422); echo json_encode(['success' => false, 'message' => $r['error']]); exit; }
    sig_token_mark($conn, $token, 'used_at');
    rt_publish('sig.' . $uid, 'saved', ['id' => $r['id']]);
    echo json_encode(['success' => true, 'message' => 'Signature saved.']);
    exit;
}

/* ---------- PAGE (GET) ---------- */
$name = '';
if ($tok) {
    $uid = (int) $tok['user_id'];
    $st = $conn->prepare('SELECT fullname FROM user_tb WHERE user_id = ?');
    $st->bind_param('i', $uid);
    $st->execute();
    $name = (string) ($st->get_result()->fetch_row()[0] ?? '');
    $st->close();
    if (!mb_check_encoding($name, 'UTF-8')) $name = mb_convert_encoding($name, 'UTF-8', 'ISO-8859-1');
    if ($tok['opened_at'] === null) sig_token_mark($conn, $token, 'opened_at');
    rt_publish('sig.' . $uid, 'opened', []);
}
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$left = $tok ? max(0, (int) $tok['expires_at'] - time()) : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">
<meta name="theme-color" content="#1E3A8A">
<title>Sign on phone · Koppel ITSM</title>
<link rel="stylesheet" href="../assets/vendor/bootstrap/css/bootstrap.min.css">
<link rel="stylesheet" href="../assets/vendor/fontawesome/css/all.min.css">
<link rel="stylesheet" href="../assets/css/signature.css">
</head>
<body class="sgm">
<?php if (!$tok): ?>
    <main class="sgm-state">
        <span class="sgm-state-ico is-bad"><i class="fa-solid fa-link-slash"></i></span>
        <h1>This link has expired</h1>
        <p>QR links work for 10 minutes and only once. Open <b>My Signatures</b> on your computer and scan a new QR code.</p>
    </main>
<?php else: ?>
    <header class="sgm-head">
        <div class="min-w-0">
            <div class="sgm-brand"><i class="fa-solid fa-signature me-1"></i> Koppel ITSM</div>
            <div class="sgm-who text-truncate">Signing as <b><?= $h($name ?: 'you') ?></b></div>
        </div>
        <span class="sgm-timer" id="sgmTimer" data-left="<?= $left ?>"><i class="fa-regular fa-clock me-1"></i><span>10:00</span></span>
    </header>

    <main class="sgm-main" id="sgmMain">
        <div class="sgm-rotate"><i class="fa-solid fa-mobile-screen-button"></i> Tip: turn your phone sideways for more space.</div>
        <div class="sgm-pad">
            <canvas id="sgmCanvas" aria-label="Signature area"></canvas>
            <div class="sgm-pad-hint" id="sgmHint"><i class="fa-solid fa-pen-nib"></i> Sign here with your finger</div>
            <div class="sgm-pad-line"><span>✕</span></div>
        </div>
        <div class="sgm-colors" role="radiogroup" aria-label="Ink color">
            <button type="button" class="sgm-color active" data-color="#0f172a" style="--c:#0f172a" aria-label="Black"></button>
            <button type="button" class="sgm-color" data-color="#1E3A8A" style="--c:#1E3A8A" aria-label="Navy"></button>
            <button type="button" class="sgm-color" data-color="#2563eb" style="--c:#2563eb" aria-label="Blue"></button>
            <button type="button" class="sgm-color" data-color="#dc2626" style="--c:#dc2626" aria-label="Red"></button>
            <label class="sgm-color sg-color-custom" aria-label="Custom color"><input type="color" id="sgmColorPick" value="#7c3aed"></label>
        </div>
    </main>

    <footer class="sgm-foot" id="sgmFoot">
        <button type="button" class="btn btn-light" id="sgmUndo" disabled><i class="fa-solid fa-rotate-left"></i><span>Undo</span></button>
        <button type="button" class="btn btn-light" id="sgmClear" disabled><i class="fa-solid fa-eraser"></i><span>Clear</span></button>
        <button type="button" class="btn btn-primary flex-grow-1" id="sgmSave" disabled><i class="fa-solid fa-check me-1"></i>Save signature</button>
    </footer>

    <main class="sgm-state d-none" id="sgmDone">
        <span class="sgm-state-ico is-ok"><i class="fa-solid fa-check"></i></span>
        <h1>Signature saved</h1>
        <p>It now appears on your computer. You can close this page.</p>
    </main>

    <script src="../assets/js/signature_pad.js"></script>
    <script>
    /*
     * ANO ITO : Galaw ng mobile signing page: pad, kulay, Undo / Clear,
     *           countdown ng link, at Save (POST ?t=..&action=save).
     */
    (function () {
        const $ = id => document.getElementById(id);
        const pad = SignaturePad($('sgmCanvas'), {
            width: 2.8,
            onChange(empty) {
                $('sgmUndo').disabled = $('sgmClear').disabled = $('sgmSave').disabled = empty;
                $('sgmHint').classList.toggle('d-none', !empty);
            }
        });
        document.querySelectorAll('.sgm-color[data-color]').forEach(b => b.addEventListener('click', () => {
            document.querySelectorAll('.sgm-color').forEach(x => x.classList.toggle('active', x === b));
            pad.setColor(b.dataset.color);
        }));
        // Custom na kulay
        const pick = $('sgmColorPick'), pickBox = pick.closest('.sgm-color');
        const usePick = () => {
            document.querySelectorAll('.sgm-color').forEach(x => x.classList.toggle('active', x === pickBox));
            pickBox.style.setProperty('--c', pick.value); pickBox.classList.add('is-set');
            pad.setColor(pick.value);
        };
        pick.addEventListener('input', usePick);
        pick.addEventListener('change', usePick);
        $('sgmUndo').addEventListener('click', () => pad.undo());
        $('sgmClear').addEventListener('click', () => pad.clear());

        // Countdown ng link
        const timer = $('sgmTimer');
        let left = +timer.dataset.left;
        const tick = () => {
            left = Math.max(0, left - 1);
            timer.querySelector('span').textContent = Math.floor(left / 60) + ':' + String(left % 60).padStart(2, '0');
            timer.classList.toggle('is-low', left <= 60);
            if (!left) { clearInterval(iv); location.reload(); }
        };
        const iv = setInterval(tick, 1000); tick();

        $('sgmSave').addEventListener('click', () => {
            const img = pad.toDataURL();
            if (!img) return;
            const btn = $('sgmSave');
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';
            fetch(location.pathname + location.search + '&action=save', {
                method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ image: img })
            })
                .then(async r => { const d = await r.json().catch(() => ({})); if (!r.ok || !d.success) throw new Error(d.message || 'Could not save. Please try again.'); })
                .then(() => {
                    clearInterval(iv);
                    ['sgmMain', 'sgmFoot'].forEach(id => $(id).classList.add('d-none'));
                    timer.classList.add('d-none');
                    $('sgmDone').classList.remove('d-none');
                })
                .catch(err => {
                    alert(err.message);
                    btn.disabled = false;
                    btn.innerHTML = '<i class="fa-solid fa-check me-1"></i>Save signature';
                });
        });
    })();
    </script>
<?php endif; ?>
</body>
</html>
