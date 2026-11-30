<?php
/*
 * ============================================================================
 *  GENERATE DESKTOP QR - AJAX
 * ============================================================================
 *  ANO ITO : Gumagawa ng QR PNG para sa desktops:
 *              1) desktops na wala pang row sa qr_desktop_tb -> PNG + row
 *              2) may row na pero nawawala ang PNG file
 *                 (hal. bagong kopya ng DB sa staging) -> PNG lang, gamit
 *                 ang naka-save na qr_value para kapareho ng production
 *
 *  GAMIT   : "Generate QR" button sa Desktops page (desktops.js)
 *              POST index.php?ajax=generate_desktop_qr
 *
 *  DATA    : desktop_tb, qr_desktop_tb,
 *            folder ../qrcodes/desktop_qrcodes/ (dapat writable ng Apache)
 *
 *  OUTPUT  : JSON
 *              { success, message, created, regenerated, failed,
 *                problems: ["Desktop PC-01 (#5): ...", ...],
 *                rows: { "5": "<tr>..", ... } }   <- bagong row ng may QR na
 *              success = false kapag may pumalya o hindi ma-sulatan ang folder
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module)
require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
perm_require($conn, 'desktops.qr', true);
require_once __DIR__ . '/desktop_row.php';
require_once __DIR__ . '/../../../phpqrcode/qrlib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    desktop_respond(['success' => false, 'message' => 'Invalid request.'], 405);
}

ob_start();

// qr_code_path sa DB ay relative dito (hal. "desktop_qrcodes/desktop_1.png")
$qrBase   = __DIR__ . '/../qrcodes/';
$qrFolder = $qrBase . 'desktop_qrcodes/';

if (!is_dir($qrFolder)) {
    @mkdir($qrFolder, 0775, true);
}
if (!is_writable($qrFolder)) {
    desktop_respond([
        'success'  => false,
        'message'  => 'The QR folder cannot be written to.',
        'problems' => ['Folder inventory/qrcodes/desktop_qrcodes/ is not writable by the web server (check permission / SELinux context).'],
        'created' => 0, 'regenerated' => 0, 'failed' => 0, 'rows' => [],
    ], 500);
}

$created  = 0;    // bagong row + PNG
$regen    = 0;    // PNG lang (may row na)
$problems = [];   // bawat pumalya, may paliwanag
$doneIds  = [];   // desktops na may bagong QR -> ibabalik ang row

$label = static fn(int $id, ?string $name): string
    => 'Desktop ' . (trim((string) $name) !== '' ? trim((string) $name) . " (#{$id})" : "#{$id}");

// ===== 1) Desktops na WALA pang QR row =====
$result = $conn->query('
    SELECT d.desktop_id, d.computer_name
    FROM desktop_tb d
    LEFT JOIN qr_desktop_tb q ON d.desktop_id = q.desktop_id
    WHERE q.desktop_id IS NULL
');
$insert = $conn->prepare('
    INSERT INTO qr_desktop_tb (desktop_id, qr_code_path, qr_value, created_at)
    VALUES (?, ?, ?, NOW())
');
if (!$result || !$insert) {
    desktop_respond(['success' => false, 'message' => 'Database error. Please try again.',
        'problems' => [$conn->error], 'created' => 0, 'regenerated' => 0, 'failed' => 0, 'rows' => []], 500);
}

while ($row = $result->fetch_assoc()) {
    $desktopId  = (int) $row['desktop_id'];
    $qrValue    = 'http://115.88.1.63/koppel-itsm/ITSM/admin/desktop_view.php?id=' . $desktopId;
    $qrCodePath = 'desktop_qrcodes/desktop_' . $desktopId . '.png';
    $filePath   = $qrBase . $qrCodePath;

    QRcode::png($qrValue, $filePath, QR_ECLEVEL_L, 5);
    if (!file_exists($filePath)) {
        $problems[] = $label($desktopId, $row['computer_name']) . ': QR image could not be created.';
        continue;
    }

    $insert->bind_param('iss', $desktopId, $qrCodePath, $qrValue);
    if (!$insert->execute()) {
        $problems[] = $label($desktopId, $row['computer_name']) . ': QR could not be saved to the database.';
        continue;
    }
    $created++;
    $doneIds[] = $desktopId;
}

// ===== 2) May QR row pero NAWAWALA ang PNG file =====
$result = $conn->query('
    SELECT q.desktop_id, q.qr_code_path, q.qr_value, d.computer_name
    FROM qr_desktop_tb q
    LEFT JOIN desktop_tb d ON d.desktop_id = q.desktop_id
');
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $desktopId  = (int) $row['desktop_id'];
        $qrCodePath = (string) $row['qr_code_path'];
        $qrValue    = (string) $row['qr_value'];

        // Path dapat nasa loob ng desktop_qrcodes/ lang
        if ($qrCodePath === '' || $qrValue === '' || strpos($qrCodePath, '..') !== false
            || strpos($qrCodePath, 'desktop_qrcodes/') !== 0) {
            continue;
        }

        $filePath = $qrBase . $qrCodePath;
        if (file_exists($filePath)) {
            continue;
        }

        QRcode::png($qrValue, $filePath, QR_ECLEVEL_L, 5);
        if (file_exists($filePath)) {
            $regen++;
            $doneIds[] = $desktopId;
        } else {
            $problems[] = $label($desktopId, $row['computer_name']) . ': missing QR image could not be re-created.';
        }
    }
} else {
    $problems[] = 'Could not check existing QR images: ' . $conn->error;
}

// ===== Log at sagot =====
$failed = count($problems);
if ($created || $regen || $failed) {
    log_activity('generate_qr', 'inventory', "generated desktop QR: {$created} new, {$regen} re-created, {$failed} failed",
        ['created' => $created, 'regenerated' => $regen, 'problems' => $problems], $failed ? 'warning' : 'success');
}

$rows = [];
foreach (array_unique($doneIds) as $id) {
    $html = desktop_row_html_by_id($conn, $id);
    if ($html !== '') {
        $rows[(string) $id] = $html;
    }
}

if ($created === 0 && $regen === 0 && $failed === 0) {
    $message = 'All desktops already have QR codes.';
} else {
    $parts = [];
    if ($created) { $parts[] = "{$created} new QR code" . ($created > 1 ? 's' : ''); }
    if ($regen)   { $parts[] = "{$regen} missing image" . ($regen > 1 ? 's' : '') . ' re-created'; }
    if ($failed)  { $parts[] = "{$failed} failed"; }
    $message = implode(', ', $parts) . '.';
}

desktop_respond([
    'success'     => $failed === 0,
    'message'     => $message,
    'created'     => $created,
    'regenerated' => $regen,
    'failed'      => $failed,
    'problems'    => $problems,
    'rows'        => $rows,
]);
