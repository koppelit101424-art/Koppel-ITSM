<?php
/*
 * ============================================================================
 *  CHECK SERIAL
 * ============================================================================
 *  ANO ITO : Tinitingnan kung may item na sa serial number na tinype.
 *  GAMIT   : POST inventory/crud/check_serial.php   serial=<text>
 *  DATA    : item_tb.serial_number; tuntunin: includes/serial_helper.php
 *  OUTPUT  : "taken" | "available" | "none" (walang serial -> N/A; hindi
 *            sinusuri kung doble)
 * ============================================================================
 */
include __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/../includes/serial_helper.php';

if (isset($_POST['serial'])) {

    $serial = item_normalize_serial($_POST['serial']);

    if (!item_has_serial($serial)) {
        echo "none";
        exit;
    }

    $stmt = $conn->prepare("SELECT item_id FROM item_tb WHERE serial_number = ?");
    $stmt->bind_param("s", $serial);
    $stmt->execute();
    $stmt->store_result();

    echo $stmt->num_rows > 0 ? "taken" : "available";
}
