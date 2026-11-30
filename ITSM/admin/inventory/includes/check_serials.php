<?php
/*
 * ============================================================================
 *  CHECK SERIALS (marami nang sabay)
 * ============================================================================
 *  ANO ITO : Para sa Add Item pop-up (Multiple): alin sa mga na-type /
 *            na-scan na serial ang gamit na ng ibang item.
 *  GAMIT   : POST index.php?ajax=check_serials   serials[]=SN1&serials[]=SN2
 *  DATA    : item_tb.serial_number (hindi case-sensitive); ang walang serial
 *            (blank / N/A / none) ay hindi tinitingnan
 *  OUTPUT  : JSON { taken: { "sn1": "KEY123401", ... } }  (lowercase na susi)
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/serial_helper.php';

while (ob_get_level() > 0) ob_end_clean();
header('Content-Type: application/json; charset=utf-8');

$list = [];
foreach (array_slice((array) ($_POST['serials'] ?? []), 0, 500) as $s) {
    $s = item_normalize_serial((string) $s);
    if (item_has_serial($s)) $list[strtolower($s)] = true;
}
$taken = [];
if ($list) {
    $keys = array_keys($list);
    $ph = implode(',', array_fill(0, count($keys), '?'));
    $st = $conn->prepare("SELECT LOWER(serial_number) s, item_code FROM item_tb WHERE LOWER(serial_number) IN ($ph)");
    $st->bind_param(str_repeat('s', count($keys)), ...$keys);
    $st->execute();
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) $taken[$r['s']] = $r['item_code'];
}
echo json_encode(['taken' => (object) $taken], JSON_UNESCAPED_UNICODE);
