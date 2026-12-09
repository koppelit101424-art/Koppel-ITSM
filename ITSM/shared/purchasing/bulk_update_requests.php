<?php
/*
 * ============================================================================
 *  PURCHASING LMR - BULK UPDATE NG MARAMING REQUEST (shared: user + admin)
 * ============================================================================
 *  ANO ITO : AJAX endpoint ng "Bulk Update": sabay-sabay na binabago ang status,
 *            urgency, purchaser, category, order status o PO number ng mga piniling
 *            request. Para lang sa Purchasing department at admin.
 *
 *  GAMIT   : Tinatawag ng JavaScript sa lmr_list.php (POST), sa pamamagitan ng:
 *              user/ticket/includes/bulk_update_requests.php
 *              admin/ticket/includes/bulk_update_requests.php
 *
 *  DATA    : $_POST: request_ids[], status, priority, purchaser_id, category_id,
 *            order_status, po_no.  Sino ang nag-update: $_SESSION['user_id'].
 *            Mga valid na value: shared/config/purchasing.php
 *
 *  OUTPUT  : JSON: { "success": true|false, "message": "..." }
 *            401 kapag hindi naka-login. Nag-a-update ng purch_request_tb at
 *            nagdadagdag sa purch_request_history_tb.
 * ============================================================================
 */

// Bawal buksan nang direkta: dapat dumaan sa placeholder ng user/ o admin/
// (sila ang nagpapatakbo ng login check at database connection).
if (!defined('ITSM_PORTAL') || !isset($conn)) {
    http_response_code(403);
    exit('Forbidden.');
}

// Paalala: naka-ob_start() na sa placeholder bago pa ang login check,
// kaya malinis na JSON lang ang lalabas (tingnan ang returnJson sa ibaba).

require_once __DIR__ . '/../config/purchasing.php';
require_once __DIR__ . '/lmr_number.php';      // LMR series number pagka-approve
require_once __DIR__ . '/status_email.php';
require_once __DIR__ . '/purch_table.php';     // purch_can() (Permissions)
require_once __DIR__ . '/purch_approval.php';  // pa_gate(): Pending -> kailangan ng pirma ng Approver

header('Content-Type: application/json; charset=utf-8');


// =====================================================
// JSON RESPONSE
// =====================================================

function returnJson(
    $response,
    $statusCode = 200
) {

    if (ob_get_length()) {
        ob_clean();
    }


    http_response_code(
        $statusCode
    );


    echo json_encode(
        $response,
        JSON_UNESCAPED_UNICODE
    );


    exit;
}


try {

    // PERMISSIONS: kapag naka-ON ang Purchasing LMR, tsine-check agad (bago ang validation)
    if (purch_enforced($conn) && !purch_can($conn, 'purch.bulk_update')) {
        throw new Exception(purch_need_msg('purch.bulk_update'));
    }

    // =====================================================
    // LOGIN
    // =====================================================

    if (!isset($_SESSION['user_id'])) {

        returnJson([
            'success' =>
                false,

            'message' =>
                'Unauthorized.'
        ], 401);
    }


    $userId =
        (int)$_SESSION['user_id'];


    // =====================================================
    // CHECK USER
    // =====================================================

    $userQuery =
        $conn->prepare("
            SELECT department
            FROM user_tb
            WHERE user_id = ?
            LIMIT 1
        ");


    if (!$userQuery) {

        throw new Exception(
            'User query failed: ' .
            $conn->error
        );
    }


    $userQuery->bind_param(
        "i",
        $userId
    );


    $userQuery->execute();


    $user =
        $userQuery
            ->get_result()
            ->fetch_assoc();


    $userQuery->close();


    if (!$user) {

        throw new Exception(
            'User account not found.'
        );
    }


    $department =
        trim(
            $user['department'] ?? ''
        );


    $isPurchasing =
        purch_is_purchasing_dept($department);


    $isAdmin =
        isset($_SESSION['user_type']) &&
        strcasecmp(
            trim(
                $_SESSION['user_type']
            ),
            'admin'
        ) === 0;


    // Purchasing / admin (dati) o "Bulk update" kapag naka-ON ang Permissions
    if (!purch_can($conn, 'purch.bulk_update', $isPurchasing || $isAdmin)) {
        throw new Exception(
            purch_need_msg('purch.bulk_update')
        );
    }


    // =====================================================
    // POST DATA
    // =====================================================

    $requestIds =
        $_POST['request_ids'] ?? [];


    $status =
        strtolower(
            trim(
                $_POST['status'] ?? ''
            )
        );


    $priority =
        strtolower(
            trim(
                $_POST['priority'] ?? ''
            )
        );


    $purchaserId =
        trim(
            $_POST['purchaser_id'] ?? ''
        );


    $categoryId =
        trim(
            $_POST['category_id'] ?? ''
        );


    $orderStatus =
        strtolower(
            trim(
                $_POST['order_status'] ?? ''
            )
        );


    $poNo =
        trim(
            $_POST['po_no'] ?? ''
        );


    $comment =
        trim(
            $_POST['comment'] ?? ''
        );


    // =====================================================
    // COMMENT
    // =====================================================

    if (mb_strlen($comment) > 1000) {

        throw new Exception(
            'Comment cannot exceed 1000 characters.'
        );
    }


    // =====================================================
    // REQUEST IDS
    // =====================================================

    if (
        !is_array($requestIds) ||
        count($requestIds) === 0
    ) {

        throw new Exception(
            'No requests were selected.'
        );
    }


    $requestIds =
        array_map(
            'intval',
            $requestIds
        );


    $requestIds =
        array_values(
            array_filter(
                $requestIds,
                function ($id) {
                    return $id > 0;
                }
            )
        );


    $requestIds =
        array_values(
            array_unique(
                $requestIds
            )
        );


    if (count($requestIds) === 0) {

        throw new Exception(
            'Invalid request IDs.'
        );
    }

    // Dapat nakikita niya lahat (Purchasing staff: naka-assign lang; Pending: Approver)
    if (count(purch_fetch_rows($conn, purch_viewer($conn), $requestIds)) !== count($requestIds)) {
        throw new Exception('Some of the selected requests were not found, or you do not have access to them.');
    }


    // =====================================================
    // ALLOWED STATUS
    // =====================================================

    // Listahan mula sa shared/config/purchasing.php (iisang source)
    $allowedStatuses = array_values(array_diff(purch_statuses(), ['cancelled']));   // requestor lang ang nagka-cancel


    if (
        $status !== '' &&
        !in_array(
            $status,
            $allowedStatuses,
            true
        )
    ) {

        throw new Exception(
            'Invalid status.'
        );
    }

    // Pending -> ibang status: kailangan muna ng pirma ng Approver (Purchasing LMR approval)
    if (($status !== '' || $orderStatus !== '') && ($gate = pa_gate($conn, $requestIds, $status, $orderStatus)) !== '') {
        throw new Exception($gate);
    }


    // =====================================================
    // ALLOWED PRIORITY
    // =====================================================

    // Listahan mula sa shared/config/purchasing.php (iisang source)
    $allowedPriorities = purch_priorities();


    if (
        $priority !== '' &&
        !in_array(
            $priority,
            $allowedPriorities,
            true
        )
    ) {

        throw new Exception(
            'Invalid priority.'
        );
    }


    // =====================================================
    // CATEGORY
    // =====================================================

    if ($categoryId !== '') {

        if (!ctype_digit($categoryId)) {

            throw new Exception(
                'Invalid category.'
            );
        }


        $categoryId =
            (int)$categoryId;


        $categoryCheck =
            $conn->prepare("
                SELECT category_id
                FROM request_category_tb
                WHERE category_id = ?
                LIMIT 1
            ");


        if (!$categoryCheck) {

            throw new Exception(
                'Category validation failed: ' .
                $conn->error
            );
        }


        $categoryCheck->bind_param(
            "i",
            $categoryId
        );


        $categoryCheck->execute();


        $categoryResult =
            $categoryCheck->get_result();


        if (
            $categoryResult->num_rows === 0
        ) {

            $categoryCheck->close();

            throw new Exception(
                'Selected category is invalid.'
            );
        }


        $categoryCheck->close();
    }


    // =====================================================
    // PURCHASER
    // =====================================================

    if ($purchaserId !== '') {

        if (!ctype_digit($purchaserId)) {

            throw new Exception(
                'Invalid purchaser.'
            );
        }


        $purchaserId =
            (int)$purchaserId;


        if ($purchaserId > 1) {

            $purchaserCheck =
                $conn->prepare("
                    SELECT user_id
                    FROM user_tb
                    WHERE user_id = ?
                      AND " . purch_staff_sql() . "
                    LIMIT 1
                ");


            if (!$purchaserCheck) {

                throw new Exception(
                    'Purchaser validation failed: ' .
                    $conn->error
                );
            }


            $purchaserCheck->bind_param(
                "i",
                $purchaserId
            );


            $purchaserCheck->execute();


            $purchaserResult =
                $purchaserCheck->get_result();


            if (
                $purchaserResult->num_rows === 0
            ) {

                $purchaserCheck->close();

                throw new Exception(
                    'Selected purchaser is not valid.'
                );
            }


            $purchaserCheck->close();
        }
    }


    // =====================================================
    // ORDER STATUS
    // =====================================================

    // Listahan mula sa shared/config/purchasing.php (iisang source)
    $allowedOrderStatuses = purch_order_statuses();


    if (
        $orderStatus !== '' &&
        !in_array(
            $orderStatus,
            $allowedOrderStatuses,
            true
        )
    ) {

        throw new Exception(
            'Invalid order status.'
        );
    }


    // =====================================================
    // FINAL PO APPROVED
    // =====================================================

    if ($status === 'final po approved') {

        if ($poNo === '') {

            throw new Exception(
                'PO Number is required when Status is Final PO Approved.'
            );
        }


        if ($orderStatus === '') {

            $orderStatus =
                'n/a';
        }
    }


    // =====================================================
    // STATUS AWAY FROM FINAL PO
    // =====================================================

    if (
        $status !== '' &&
        $status !== 'final po approved'
    ) {

        $poNo =
            null;

        $orderStatus =
            'n/a';
    }


    // =====================================================
    // NOTHING TO UPDATE
    // =====================================================

    if (
        $status === '' &&
        $priority === '' &&
        $purchaserId === '' &&
        $categoryId === '' &&
        $orderStatus === '' &&
        $poNo === '' &&
        $comment === ''
    ) {

        throw new Exception(
            'No changes or comment were provided.'
        );
    }


    // =====================================================
    // PLACEHOLDERS
    // =====================================================

    $placeholders =
        implode(
            ',',
            array_fill(
                0,
                count($requestIds),
                '?'
            )
        );


    // =====================================================
    // GET CURRENT REQUESTS
    // =====================================================

    $currentRequests = [];


    /*
     * IMPORTANT:
     *
     * user_id is assumed to be the requestor.
     *
     * Change user_id to requestor_id if that is
     * the actual column in your table.
     */

    $selectSql = "
        SELECT
            request_id,
            user_id,
            status,
            purchaser_id,
            priority,
            category_id,
            order_status,
            po_no
        FROM purch_request_tb
        WHERE request_id IN ($placeholders)
    ";


    $selectTypes =
        '';


    $selectValues =
        [];


    foreach ($requestIds as $id) {

        $selectTypes .=
            'i';

        $selectValues[] =
            $id;
    }


    $selectStmt =
        $conn->prepare(
            $selectSql
        );


    if (!$selectStmt) {

        throw new Exception(
            'Failed to prepare request lookup: ' .
            $conn->error
        );
    }


    $selectStmt->bind_param(
        $selectTypes,
        ...$selectValues
    );


    $selectStmt->execute();


    $selectResult =
        $selectStmt->get_result();


    while (
        $row =
            $selectResult->fetch_assoc()
    ) {

        $currentRequests[
            (int)$row['request_id']
        ] =
            $row;
    }


    $selectStmt->close();


    if (
        count($currentRequests) !==
        count($requestIds)
    ) {

        throw new Exception(
            'One or more selected requests could not be found.'
        );
    }

    // Kinansela ng requestor: hindi na nababago
    foreach ($currentRequests as $cr) {
        if (strtolower(trim((string) $cr['status'])) === 'cancelled') {
            throw new Exception('Request #' . (int) $cr['request_id'] . ' was cancelled by the requestor. Unselect it and try again.');
        }
    }


    // =====================================================
    // PURCHASER NAMES
    // =====================================================

    $purchaserNames = [];


    $purchaserQuery =
        $conn->query("
            SELECT
                user_id,
                fullname
            FROM user_tb
        ");


    if ($purchaserQuery) {

        while (
            $row =
                $purchaserQuery->fetch_assoc()
        ) {

            $purchaserNames[
                (int)$row['user_id']
            ] =
                $row['fullname'];
        }
    }


    // =====================================================
    // CATEGORY NAMES
    // =====================================================

    $categoryNames = [];


    $categoryQuery =
        $conn->query("
            SELECT
                category_id,
                category_name
            FROM request_category_tb
        ");


    if ($categoryQuery) {

        while (
            $row =
                $categoryQuery->fetch_assoc()
        ) {

            $categoryNames[
                (int)$row['category_id']
            ] =
                $row['category_name'];
        }
    }


    // =====================================================
    // TRANSACTION
    // =====================================================

    if (!purch_number_lock($conn)) {
        throw new Exception('The system is busy assigning another LMR number. Please try again.');
    }
    $conn->begin_transaction();


    try {

        // =================================================
        // BUILD UPDATE
        // =================================================

        $fields =
            [];

        $types =
            '';

        $values =
            [];


        // STATUS

        if ($status !== '') {

            $fields[] =
                'status = ?';

            $types .=
                's';

            $values[] =
                $status;
        }


        // PRIORITY

        if ($priority !== '') {

            $fields[] =
                'priority = ?';

            $types .=
                's';

            $values[] =
                $priority;
        }


        // PURCHASER

        if ($purchaserId !== '') {

            $fields[] =
                'purchaser_id = ?';

            $types .=
                'i';

            $values[] =
                $purchaserId;
        }


        // CATEGORY

        if ($categoryId !== '') {

            $fields[] =
                'category_id = ?';

            $types .=
                'i';

            $values[] =
                $categoryId;
        }


        // ORDER STATUS

        if ($orderStatus !== '') {

            $fields[] =
                'order_status = ?';

            $types .=
                's';

            $values[] =
                $orderStatus;
        }


        // PO NUMBER

        if (
            $poNo !== '' &&
            $poNo !== null
        ) {

            $fields[] =
                'po_no = ?';

            $types .=
                's';

            $values[] =
                $poNo;
        }


        // CLEAR PO

        if (
            $status !== '' &&
            $status !== 'final po approved'
        ) {

            $fields[] =
                'po_no = NULL';
        }


        // =================================================
        // UPDATE
        // =================================================

        $affectedRows =
            0;


        if (count($fields) > 0) {

            $updateTypes =
                $types;

            $updateValues =
                $values;


            foreach ($requestIds as $id) {

                $updateTypes .=
                    'i';

                $updateValues[] =
                    $id;
            }


            $sql = "
                UPDATE purch_request_tb
                SET " .
                implode(
                    ', ',
                    $fields
                ) .
                "
                WHERE request_id IN ($placeholders)
            ";


            $stmt =
                $conn->prepare($sql);


            if (!$stmt) {

                throw new Exception(
                    'Failed to prepare update: ' .
                    $conn->error
                );
            }


            $stmt->bind_param(
                $updateTypes,
                ...$updateValues
            );


            if (!$stmt->execute()) {

                $error =
                    $stmt->error;


                $stmt->close();


                throw new Exception(
                    'Database update failed: ' .
                    $error
                );
            }


            $affectedRows =
                $stmt->affected_rows;


            $stmt->close();
        }


        // =================================================
        // HISTORY
        // =================================================

        $history =
            $conn->prepare("
                INSERT INTO purch_request_history_tb
                (
                    request_id,
                    changed_by,
                    comment,
                    changes_json
                )
                VALUES (?, ?, ?, ?)
            ");


        if (!$history) {

            throw new Exception(
                'History prepare failed: ' .
                $conn->error
            );
        }


        foreach ($requestIds as $requestId) {

            $old =
                $currentRequests[
                    $requestId
                ];


            $changes =
                [];


            // ---------------------------------------------
            // STATUS
            // ---------------------------------------------

            if ($status !== '') {

                $oldStatus =
                    strtolower(
                        trim(
                            $old['status'] ?? ''
                        )
                    );


                if (
                    $oldStatus !==
                    $status
                ) {

                    $changes['status'] = [
                        'old' =>
                            $old['status'],

                        'new' =>
                            $status
                    ];
                }
            }


            // ---------------------------------------------
            // PRIORITY
            // ---------------------------------------------

            if ($priority !== '') {

                $oldPriority =
                    strtolower(
                        trim(
                            $old['priority'] ?? ''
                        )
                    );


                if (
                    $oldPriority !==
                    $priority
                ) {

                    $changes['priority'] = [
                        'old' =>
                            $old['priority'],

                        'new' =>
                            $priority
                    ];
                }
            }


            // ---------------------------------------------
            // PURCHASER
            // ---------------------------------------------

            if ($purchaserId !== '') {

                $oldPurchaserId =
                    (int)$old['purchaser_id'];


                if (
                    $oldPurchaserId !==
                    $purchaserId
                ) {

                    $oldPurchaserName =
                        'Unassigned';


                    $newPurchaserName =
                        'Unassigned';


                    if ($oldPurchaserId > 1) {

                        $oldPurchaserName =
                            $purchaserNames[
                                $oldPurchaserId
                            ] ??
                            'Unassigned';
                    }


                    if ($purchaserId > 1) {

                        $newPurchaserName =
                            $purchaserNames[
                                $purchaserId
                            ] ??
                            'Unassigned';
                    }


                    $changes['purchaser'] = [
                        'old' =>
                            $oldPurchaserName,

                        'new' =>
                            $newPurchaserName
                    ];
                }
            }


            // ---------------------------------------------
            // CATEGORY
            // ---------------------------------------------

            if ($categoryId !== '') {

                $oldCategoryId =
                    (int)$old['category_id'];


                if (
                    $oldCategoryId !==
                    $categoryId
                ) {

                    $oldCategoryName =
                        'N/A';


                    $newCategoryName =
                        'N/A';


                    if ($oldCategoryId > 0) {

                        $oldCategoryName =
                            $categoryNames[
                                $oldCategoryId
                            ] ??
                            'N/A';
                    }


                    if ($categoryId > 0) {

                        $newCategoryName =
                            $categoryNames[
                                $categoryId
                            ] ??
                            'N/A';
                    }


                    $changes['category'] = [
                        'old' =>
                            $oldCategoryName,

                        'new' =>
                            $newCategoryName
                    ];
                }
            }


            // ---------------------------------------------
            // ORDER STATUS
            // ---------------------------------------------

            if ($orderStatus !== '') {

                $oldOrderStatus =
                    strtolower(
                        trim(
                            $old['order_status'] ?? ''
                        )
                    );


                if (
                    $oldOrderStatus !==
                    $orderStatus
                ) {

                    $changes['order_status'] = [
                        'old' =>
                            $old['order_status'],

                        'new' =>
                            $orderStatus
                    ];
                }
            }


            // ---------------------------------------------
            // PO NUMBER
            // ---------------------------------------------

            if (
                $status !== '' &&
                $status !== 'final po approved'
            ) {

                $oldPO =
                    trim(
                        $old['po_no'] ?? ''
                    );


                if ($oldPO !== '') {

                    $changes['po_no'] = [
                        'old' =>
                            $oldPO,

                        'new' =>
                            ''
                    ];
                }

            } elseif ($poNo !== '') {

                $oldPO =
                    trim(
                        $old['po_no'] ?? ''
                    );


                if ($oldPO !== $poNo) {

                    $changes['po_no'] = [
                        'old' =>
                            $oldPO,

                        'new' =>
                            $poNo
                    ];
                }
            }


            // ---------------------------------------------
            // SAVE HISTORY
            // ---------------------------------------------

            $changesJson =
                json_encode(
                    $changes,
                    JSON_UNESCAPED_UNICODE
                );


            if ($changesJson === false) {

                throw new Exception(
                    'Failed to encode change history.'
                );
            }


            $history->bind_param(
                "iiss",
                $requestId,
                $userId,
                $comment,
                $changesJson
            );


            if (!$history->execute()) {

                throw new Exception(
                    'Failed to save history for request ' .
                    $requestId .
                    ': ' .
                    $history->error
                );
            }
        }


        $history->close();


        // =================================================
        // COMMIT
        // =================================================

        $newNo = purch_assign_numbers($conn, array_map('intval', $requestIds), (int) ($_SESSION['user_id'] ?? 0));   // REQ-… -> opisyal na LMR No.
        $conn->commit();
        purch_number_unlock($conn);

    } catch (Throwable $e) {

        $conn->rollback();
        purch_number_unlock($conn);

        throw $e;
    }


    // =====================================================
// EMAIL NOTIFICATIONS
// =====================================================

$emailSentCount =
    0;


$emailFailedCount =
    0;


// =====================================================
// STATUS NOTIFICATIONS
// =====================================================
//
// These values belong to:
// purch_request_tb.status
//
// pending
// rejected
// =====================================================

$statusNotificationStatuses = [
    'pending',
    'lmr approved',
     'final po approved',
    'rejected'
];


// =====================================================
// ORDER STATUS NOTIFICATIONS
// =====================================================
//
// These values belong to:
// purch_request_tb.order_status
//
// goods received
// closed
// =====================================================

$orderStatusNotificationStatuses = [
    'goods received',
    'closed'
];


// =====================================================
// PROCESS EACH REQUEST
// =====================================================

foreach ($requestIds as $requestId) {

    $old =
        $currentRequests[
            $requestId
        ];


    // =================================================
    // OLD VALUES
    // =================================================

    $oldStatus =
        strtolower(
            trim(
                $old['status'] ?? ''
            )
        );


    $oldOrderStatus =
        strtolower(
            trim(
                $old['order_status'] ?? ''
            )
        );


    // =================================================
    // NEW VALUES
    // =================================================

    $newStatus =
        $status;


    $newOrderStatus =
        $orderStatus;


    // =================================================
    // DETERMINE NOTIFICATION
    // =================================================

    $shouldSendEmail =
        false;


    $emailNotificationStatus =
        '';


    // =================================================
    // STATUS NOTIFICATION
    // =================================================
    //
    // pending
    // rejected
    // =================================================

    if (
        $status !== '' &&
        $oldStatus !== $newStatus &&
        in_array(
            $newStatus,
            $statusNotificationStatuses,
            true
        )
    ) {

        $shouldSendEmail =
            true;


        $emailNotificationStatus =
            $newStatus;
    }


    // =================================================
    // ORDER STATUS NOTIFICATION
    // =================================================
    //
    // goods received
    // closed
    // =================================================

    if (
        $orderStatus !== '' &&
        $oldOrderStatus !== $newOrderStatus &&
        in_array(
            $newOrderStatus,
            $orderStatusNotificationStatuses,
            true
        )
    ) {

        $shouldSendEmail =
            true;


        $emailNotificationStatus =
            $newOrderStatus;
    }


    // =================================================
    // NO EMAIL REQUIRED
    // =================================================

    if (!$shouldSendEmail) {

        continue;
    }


    // =================================================
    // REQUESTOR
    // =================================================

    $requestorId =
        (int)(
            $old['user_id'] ?? 0
        );


    if ($requestorId <= 0) {

        error_log(
            "Purchasing Email: Request #{$requestId} " .
            "has no valid requestor ID."
        );


        $emailFailedCount++;

        continue;
    }


    // =================================================
    // BUILD EMAIL CHANGES
    // =================================================

    $emailChanges =
        [];


    // =================================================
    // STATUS
    // =================================================

    if (
        $status !== '' &&
        $oldStatus !== $newStatus
    ) {

        $emailChanges['status'] = [
            'old' =>
                $old['status'],

            'new' =>
                $newStatus
        ];
    }


    // =================================================
    // PRIORITY
    // =================================================

    if ($priority !== '') {

        $oldPriority =
            strtolower(
                trim(
                    $old['priority'] ?? ''
                )
            );


        if (
            $oldPriority !==
            $priority
        ) {

            $emailChanges['priority'] = [
                'old' =>
                    $old['priority'],

                'new' =>
                    $priority
            ];
        }
    }


    // =================================================
    // PURCHASER
    // =================================================

    if ($purchaserId !== '') {

        $oldPurchaserId =
            (int)$old['purchaser_id'];


        if (
            $oldPurchaserId !==
            $purchaserId
        ) {

            $oldPurchaserName =
                'Unassigned';


            $newPurchaserName =
                'Unassigned';


            if ($oldPurchaserId > 1) {

                $oldPurchaserName =
                    $purchaserNames[
                        $oldPurchaserId
                    ] ??
                    'Unassigned';
            }


            if ($purchaserId > 1) {

                $newPurchaserName =
                    $purchaserNames[
                        $purchaserId
                    ] ??
                    'Unassigned';
            }


            $emailChanges['purchaser'] = [
                'old' =>
                    $oldPurchaserName,

                'new' =>
                    $newPurchaserName
            ];
        }
    }


    // =================================================
    // CATEGORY
    // =================================================

    if ($categoryId !== '') {

        $oldCategoryId =
            (int)$old['category_id'];


        if (
            $oldCategoryId !==
            $categoryId
        ) {

            $oldCategoryName =
                'N/A';


            $newCategoryName =
                'N/A';


            if ($oldCategoryId > 0) {

                $oldCategoryName =
                    $categoryNames[
                        $oldCategoryId
                    ] ??
                    'N/A';
            }


            if ($categoryId > 0) {

                $newCategoryName =
                    $categoryNames[
                        $categoryId
                    ] ??
                    'N/A';
            }


            $emailChanges['category'] = [
                'old' =>
                    $oldCategoryName,

                'new' =>
                    $newCategoryName
            ];
        }
    }


    // =================================================
    // ORDER STATUS
    // =================================================

    if (
        $orderStatus !== '' &&
        $oldOrderStatus !== $newOrderStatus
    ) {

        $emailChanges['order_status'] = [
            'old' =>
                $old['order_status'],

            'new' =>
                $newOrderStatus
        ];
    }


    // =================================================
    // PO NUMBER
    // =================================================

    if (
        $status !== '' &&
        $status !== 'final po approved'
    ) {

        $oldPO =
            trim(
                $old['po_no'] ?? ''
            );


        if ($oldPO !== '') {

            $emailChanges['po_no'] = [
                'old' =>
                    $oldPO,

                'new' =>
                    ''
            ];
        }

    } elseif ($poNo !== '') {

        $oldPO =
            trim(
                $old['po_no'] ?? ''
            );


        if ($oldPO !== $poNo) {

            $emailChanges['po_no'] = [
                'old' =>
                    $oldPO,

                'new' =>
                    $poNo
            ];
        }
    }


    // =================================================
    // SEND EMAIL
    // =================================================

    $sent =
        sendPurchRequestStatusEmail(
            $conn,
            $requestId,
            $requestorId,
            $emailNotificationStatus,
            $emailChanges,
            $comment,
            $purchaserId
        );


    if ($sent) {

        $emailSentCount++;

    } else {

        $emailFailedCount++;
    }
}


    // =====================================================
    // RESPONSE
    // =====================================================

    $message =
        count($requestIds) .
        ' request(s) updated successfully.';


    if (
        $comment !== '' &&
        $affectedRows === 0
    ) {

        $message =
            count($requestIds) .
            ' request(s) comment saved successfully.';

    } elseif ($comment !== '') {

        $message =
            count($requestIds) .
            ' request(s) updated and comment saved successfully.';
    }


    returnJson([

        'success' =>
            true,

        'message' =>
            $message,

        'affected_rows' =>
            $affectedRows,

        'comment_saved' =>
            $comment !== '',

        'emails_sent' =>
            $emailSentCount,

        'emails_failed' =>
            $emailFailedCount

    ]);


} catch (Throwable $e) {

    returnJson([

        'success' =>
            false,

        'message' =>
            $e->getMessage()

    ], 400);
}
