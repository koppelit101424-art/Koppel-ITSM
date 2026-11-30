<?php
/*
 * ============================================================================
 *  GENERATE MISSING QR
 * ============================================================================
 *  ANO ITO : Gumagawa ng QR PNG para sa:
 *              1) items na wala pang row sa qr_tb  -> gagawa ng PNG + row
 *              2) items na may row sa qr_tb pero nawawala ang PNG file
 *                 (hal. bagong kopya ng DB sa staging) -> PNG lang, gamit
 *                 ang naka-save na qr_value para kapareho ng production
 *
 *  GAMIT   : buksan sa browser o patakbuhin sa CLI:
 *              php ITSM/admin/inventory/includes/generate_missing_qr.php
 *
 *  DATA    : item_tb, qr_tb, folder ../qrcodes/ (dapat writable ng Apache)
 *
 *  OUTPUT  : text summary ng ilang QR ang nagawa / pumalya
 * ============================================================================
 */
include __DIR__ . '/../../../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module): bawal tingnan -> lock, walang data
require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
if (!perm_allowed($conn, 'assets.qr', true)) {
    echo perm_page_lock('assets.qr', 'this page');
    return;
}
include __DIR__ . '/../../../phpqrcode/qrlib.php';

// Folder na lalagyan ng QR images
$inventoryDir = __DIR__ . '/..';
$qrFolder     = $inventoryDir . '/qrcodes/';
if (!is_dir($qrFolder)) {
    mkdir($qrFolder, 0775, true);
}

if (!is_writable($qrFolder)) {
    die("❌ Hindi ma-sulatan ang $qrFolder (check permission / SELinux context).");
}

$created     = 0;   // bagong row + PNG
$regenerated = 0;   // PNG lang (may row na)
$failed      = 0;

// ===== 1) Items na WALA pang QR row =====
$result = $conn->query("
    SELECT i.item_id
    FROM item_tb i
    LEFT JOIN qr_tb q ON i.item_id = q.item_id
    WHERE q.item_id IS NULL
");
if (!$result) {
    die("Query error: " . $conn->error);
}

$insert = $conn->prepare("
    INSERT INTO qr_tb (item_id, qr_code_path, qr_value, created_at)
    VALUES (?, ?, ?, NOW())
");

while ($row = $result->fetch_assoc()) {
    $item_id    = (int) $row['item_id'];
    $qrValue    = "http://115.88.1.63/koppel-itsm/ITSM/admin/item_view.php?id=" . $item_id;
    $qrCodePath = "qrcodes/item_" . $item_id . ".png";
    $filePath   = $inventoryDir . '/' . $qrCodePath;

    QRcode::png($qrValue, $filePath, QR_ECLEVEL_L, 5);
    if (!file_exists($filePath)) {
        $failed++;
        continue;
    }

    $insert->bind_param("iss", $item_id, $qrCodePath, $qrValue);
    $insert->execute();
    $created++;
}

// ===== 2) May QR row pero NAWAWALA ang PNG file =====
$result = $conn->query("SELECT item_id, qr_code_path, qr_value FROM qr_tb");
if (!$result) {
    die("Query error: " . $conn->error);
}

while ($row = $result->fetch_assoc()) {
    $qrCodePath = $row['qr_code_path'];
    $qrValue    = $row['qr_value'];

    // Path dapat nasa loob ng qrcodes/ lang
    if ($qrCodePath === '' || $qrValue === '' || strpos($qrCodePath, '..') !== false
        || strpos($qrCodePath, 'qrcodes/') !== 0) {
        continue;
    }

    $filePath = $inventoryDir . '/' . $qrCodePath;
    if (file_exists($filePath)) {
        continue;
    }

    $dir = dirname($filePath);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }

    QRcode::png($qrValue, $filePath, QR_ECLEVEL_L, 5);
    file_exists($filePath) ? $regenerated++ : $failed++;
}

echo "✅ Bagong QR: $created | Na-regenerate na PNG: $regenerated | Pumalya: $failed";
