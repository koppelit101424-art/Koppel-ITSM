<?php

include 'includes/auth.php';
include 'includes/db.php';

// PERMISSIONS (kapag naka-ON ang Purchasing LMR): "Edit own"
require_once __DIR__ . '/../../../shared/purchasing/purch_table.php';
if (!purch_can($conn, 'purch.edit_own')) {
    http_response_code(403);
    die(htmlspecialchars(purch_need_msg('purch.edit_own')));
}

/*
 * LUMANG SAVE: hindi na ginagamit. Ang Edit LMR ay nasa shared/purchasing/edit_lmr.php
 * (sinusuri ang pirma: binubura at pipirma ulit kapag may binago). Hinaharang
 * dito para walang paraan na mabago ang LMR nang hindi nare-reset ang pirma.
 */
http_response_code(410);
die('This form is no longer used. Open the LMR in Purchasing LMR and use Edit LMR.');

$created_by = (int)$_SESSION['user_id'];

$request_id = isset($_POST['request_id'])
    ? (int)$_POST['request_id']
    : 0;
$lmr_no  = trim($_POST['lmr_no'] ?? '');
$department  = trim($_POST['department'] ?? '');
$item        = trim($_POST['item'] ?? '');
$description = trim($_POST['description'] ?? '');
$quantity    = $_POST['quantity'] ?? 0;
$UoM = trim($_POST['uom'] ?? '');
$date_needed = $_POST['date_needed'] ?? '';
$remarks     = trim($_POST['remarks'] ?? '');


// =====================================================
// VALIDATE REQUEST
// =====================================================

if ($request_id <= 0) {
    die('Invalid request.');
}


// =====================================================
// VERIFY OWNER + PENDING STATUS
// =====================================================

$check = $conn->prepare("
    SELECT request_id, status
    FROM purch_request_tb
    WHERE request_id = ?
      AND created_by = ?
    LIMIT 1
");

$check->bind_param(
    "ii",
    $request_id,
    $created_by
);

$check->execute();

$result = $check->get_result();
$request = $result->fetch_assoc();

$check->close();

if (!$request) {
    die('You are not allowed to edit this request.');
}

if (strcasecmp(trim($request['status']), 'pending') !== 0) {
    die('This request can no longer be edited.');
}


// =====================================================
// UPDATE
// =====================================================

// Hindi na binabago ang LMR No. dito: ang item ay naka-link sa isang LMR
// (purch_lmr_tb); kapag pinalitan, puwedeng mapunta sa LMR ng ibang tao.
$update = $conn->prepare("
    UPDATE purch_request_tb
    SET
        department = ?,
        item = ?,
        description = ?,
        quantity = ?,
        UoM = ?,
        date_needed = ?,
        remarks = ?
    WHERE request_id = ?
      AND created_by = ?
      AND LOWER(TRIM(status)) = 'pending'
");

$update->bind_param(
    "sssisssii",
    $department,
    $item,
    $description,
    $quantity,
    $UoM,
    $date_needed,
    $remarks,
    $request_id,
    $created_by
);

if ($update->execute()) {

    echo '<script>

        window.location.href = "?page=ticket/purch_lmr";
    </script>';

    exit;

} else {

    echo '<script>
        alert("Failed to update the request.");
        window.history.back();
    </script>';

    exit;
}
