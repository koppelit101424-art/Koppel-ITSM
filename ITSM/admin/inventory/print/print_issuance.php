<?php
/*
 * ============================================================================
 *  PRINT ISSUANCE (slip ng isang issuance na may isa o maraming item)
 * ============================================================================
 *  ANO ITO : Ang "ISSUANCE FORM" (o "BORROW FORM") ng buong issuance: lahat
 *            ng item sa iisang form, may Issuance No., at isang hanay ng
 *            pirma. Parehong itsura ng print_transaction.php (isang item).
 *
 *  GAMIT   : ?page=inventory/print/print_issuance&id=<issuance_id>
 *              &returned=1 -> RETURNED ASSET FORM (mga naibalik lang)
 *              &tx=12,13   -> ang mga item (transaction) na ito lang
 *            (button sa row ng issuance sa Issuance page; nasa $print_pages
 *             ng admin/index.php kaya walang sidebar / header)
 *
 *  DATA    : issuance_tb, transaction_tb (issuance_id), item_tb,
 *            laptop_pc_specs, user_tb
 *  OUTPUT  : HTML na kusang nagpi-print
 * ============================================================================
 */
include __DIR__ . '/../../../includes/auth.php';
include __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/../../../shared/helpers/permissions.php';
if (!perm_allowed($conn, 'tx.print', true)) {
    http_response_code(403);
    echo '<link rel="stylesheet" href="../assets/vendor/bootstrap/css/bootstrap.min.css"><link rel="stylesheet" href="../assets/vendor/bootstrap-icons/bootstrap-icons.min.css"><link rel="stylesheet" href="../assets/css/perm_gate.css">'
       . perm_page_lock('tx.print', 'this print-out');
    exit;
}
require_once __DIR__ . '/../includes/issuance_helpers.php';
$id = (int) ($_GET['id'] ?? 0);
$hdr = issuance_ready($conn) && $id > 0 ? issuance_get($conn, $id) : null;
if (!$hdr) {
    die('Issuance not found.');
}

$st = $conn->prepare('SELECT t.transaction_id, t.action, t.quantity, t.action_date, t.date_returned, t.remarks,
                             i.name AS item_name, i.item_code, i.brand, i.model, i.serial_number, i.description,
                             s.cpu, s.ram, s.rom, s.motherboard, s.os, s.`key`, s.antivirus, s.comp_name
                        FROM transaction_tb t
                        JOIN item_tb i ON i.item_id = t.item_id
                        LEFT JOIN laptop_pc_specs s ON s.item_id = i.item_id
                       WHERE t.issuance_id = ?
                       ORDER BY t.transaction_id');
$st->bind_param('i', $id);
$st->execute();
$lines = [];
foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $l) $lines[$l['transaction_id']] ??= $l;   // isang beses bawat linya

// Returned: mga naibalik lang (Returned Asset Form). tx: piling item lang.
$returnedMode = ($_GET['returned'] ?? '') === '1';
$only = array_filter(array_map('intval', explode(',', (string) ($_GET['tx'] ?? ''))));
if ($only) $lines = array_intersect_key($lines, array_flip($only));
if ($returnedMode) $lines = array_filter($lines, static fn($l) => $l['action'] === 'returned');
if (!$lines) die($returnedMode ? 'No returned items in this issuance yet.' : 'No items to print.');

$u = $conn->prepare('SELECT fullname, emp_id, department, position, area, company FROM user_tb WHERE user_id = ?');
$u->bind_param('i', $hdr['user_id']);
$u->execute();
$user = $u->get_result()->fetch_assoc() ?: [];

$e = static fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES);
$isBorrow = $hdr['action'] === 'borrowed';
$logo = [
    'KOPPEL INC.' => '../assets/img/Koppel.jpg', 'HEEC' => '../assets/img/HEEC.jpg',
    'HIMC' => '../assets/img/HIMC.png', 'HI-AIRE' => '../assets/img/HIAIRE.png',
][strtoupper(trim((string) ($user['company'] ?? '')))] ?? '../assets/img/Koppel.jpg';
$specKeys = ['cpu' => 'CPU', 'ram' => 'RAM', 'rom' => 'ROM', 'motherboard' => 'Motherboard', 'os' => 'Operating System',
             'key' => 'OS Key', 'antivirus' => 'Antivirus', 'comp_name' => 'Computer Name'];
?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><title><?= $e($hdr['issuance_no']) ?></title>
<style>
body { margin: 0; padding-bottom: 50px; font-size: 10px; font-family: Arial, Helvetica, sans-serif; }
.header { text-align: center; }
.header p { font-size: 10px; color: #555; margin: 0; }
.box { width: 100%; border-collapse: collapse; margin: 14px auto; border: 2px solid #000; }
.box td { border: 2px solid #000; text-align: left; padding: 6px; font-size: 10px; }
.items { width: 100%; border-collapse: collapse; text-align: center; border: 2px solid #000; font-size: 10px; }
.items th { border-bottom: 1px solid #000; padding: 6px; }
.items td { padding: 5px 6px; }
.items tr.line td { border-top: 1px dashed #999; }
.items .specs td { text-align: left; color: #333; padding-top: 0; }
pre { margin: 0; font-family: inherit; white-space: pre-wrap; }
footer.sticky-footer { position: fixed; bottom: 0; left: 0; right: 0; width: 100%; background: #fff; padding: 7px 0; }
footer.sticky-footer table { width: 100%; text-align: center; font-size: 10px; border-collapse: collapse; border: 2px solid #000; }
footer.sticky-footer td { padding: 10px; }
@media print { body { padding-bottom: 0; } }
</style></head>
<body onload="window.print()">
<div class="header">
    <img src="<?= $e($logo) ?>" height="80" style="margin-bottom:5px;" alt="">
    <p>Hyatt Centre Ortigas Ave., Brgy. Wack Wack, Mandaluyong City, Metro Manila</p>
    <hr style="border:none;border-top:2px dashed black;">
    <h1><strong><?= $returnedMode ? 'RETURNED ASSET FORM' : ($isBorrow ? 'BORROW FORM' : 'ISSUANCE FORM') ?></strong></h1>
    <hr style="border:none;border-top:2px dashed black;">
</div>

<table class="box">
<tr><td style="width:50%"><strong>Name: <?= $e($user['fullname'] ?? $hdr['fullname']) ?></strong></td>
    <td style="width:50%"><strong>Position: <?= $e($user['position'] ?? '') ?></strong></td></tr>
<tr><td><strong>Employee No.: <?= $e($user['emp_id'] ?? '') ?></strong></td>
    <td><strong>Area: <?= $e($user['area'] ?? '') ?></strong></td></tr>
<tr><td><strong><?= $isBorrow ? 'Borrow' : 'Issuance' ?> No.: <?= $e($hdr['issuance_no']) ?></strong></td>
    <td><strong>Date <?= $isBorrow ? 'Borrowed' : 'Issued' ?>: <?= $e(date('m-d-Y', strtotime($hdr['action_date']))) ?></strong></td></tr>
</table>

<table class="items">
<tr><th>No</th><th>Item Code</th><th>Unit Type</th><th>Brand</th><th>Model</th><th>Serial</th><th>Qty</th><th><?= $returnedMode ? 'Date Returned' : 'Status' ?></th></tr>
<?php $n = 0; foreach ($lines as $l): $n++;
    $isPc = (bool) preg_match('/laptop|system unit|tablet/i', (string) $l['item_name']);
    $specs = [];
    foreach ($specKeys as $k => $label) if (trim((string) ($l[$k] ?? '')) !== '') $specs[] = '<strong>' . $label . ':</strong> ' . $e($l[$k]);
    $returned = !in_array((string) $l['date_returned'], ['', '0000-00-00', '0000-00-00 00:00:00'], true) && $l['action'] === 'returned';
?>
<tr class="line">
    <td><?= $n ?></td><td><?= $e($l['item_code']) ?></td><td><?= $e($l['item_name']) ?></td><td><?= $e($l['brand']) ?></td>
    <td><?= $e($l['model']) ?></td><td><?= $e($l['serial_number']) ?></td><td><?= (int) $l['quantity'] ?></td>
    <td><?= $returnedMode ? $e(date('m-d-Y', strtotime($l['date_returned']))) : ($returned ? 'Returned ' . $e(date('m-d-Y', strtotime($l['date_returned']))) : ($isBorrow ? 'Borrowed' : 'Issued')) ?></td>
</tr>
<?php if ($isPc && $specs): ?>
<tr class="specs"><td></td><td colspan="7"><?= implode(' &nbsp;·&nbsp; ', $specs) ?></td></tr>
<?php endif; ?>
<?php if (trim((string) $l['description']) !== ''): ?>
<tr class="specs"><td></td><td colspan="7"><strong>Description:</strong> <?= nl2br($e($l['description'])) ?></td></tr>
<?php endif; ?>
<?php endforeach; ?>
<tr><td colspan="8" style="text-align:right;border-top:1px solid #000;"><strong>Total: <?= count($lines) ?> item<?= count($lines) === 1 ? '' : 's' ?>, <?= array_sum(array_column($lines, 'quantity')) ?> unit(s)</strong></td></tr>
</table>
<br>
<?php
// Returned: remarks ng pagbalik (natatangi), hindi ang remarks ng issuance
$rem = $returnedMode
    ? (trim((string) ($hdr['return_remarks'] ?? '')) !== ''
        ? $hdr['return_remarks']                                    // iisang remarks bawat pagbalik (Return Items)
        : implode("\n", array_unique(array_filter(array_map(static fn($l) => trim((string) ($l['remarks'] ?? '')), $lines)))))   // luma / isahang Return
    : issuance_reason_text($hdr['reason'] ?? '', $hdr['remarks']);      // reason, saka additional info
?>
<p><strong><?= $returnedMode ? 'Reason / Remarks' : 'Reason of ' . ($isBorrow ? 'Borrowing' : 'Issuance') . ' / Remarks' ?>:</strong><br><pre><?= $e($rem) ?></pre></p>

<footer class="sticky-footer">
<table><tr>
<td>Prepared by:<br><br><br><strong>IT Staff/Assistant</strong></td>
<td>Checked by:<br><br><br><strong>IT Supervisor</strong></td>
<td>Noted by:<br><br><br><strong>HR Department</strong></td>
<td>Noted by:<br><br><br><strong>IT Director</strong></td>
<td><?= $returnedMode ? 'Returned by' : 'Received by' ?>:<br><br><strong><?= $e($user['fullname'] ?? '') ?><br><?= $e($user['position'] ?? '') ?></strong></td>
</tr></table>
</footer>
</body></html>
