<?php
/*
 * ============================================================================
 *  PURCHASING LMR - EXPORT NG STATUS HISTORY (shared: user + admin)
 * ============================================================================
 *  ANO ITO : Gumagawa ng CSV ng status history ng isang LMR (kailan pumasok sa
 *            bawat status at gaano katagal).
 *
 *  GAMIT   : Hindi direktang binubuksan. Tinatawag ng placeholder:
 *              user/ticket/export_purch_activity.php?request_id=<id>
 *              admin/ticket/export_purch_activity.php?request_id=<id>
 *
 *  DATA    : $_GET['request_id'] -> purch_request_tb, purch_request_history_tb,
 *            user_tb, request_category_tb
 *
 *  OUTPUT  : CSV file na dina-download ng browser (hindi HTML).
 * ============================================================================
 */

// Bawal buksan nang direkta: dapat dumaan sa placeholder ng user/ o admin/
// (sila ang nagpapatakbo ng login check at database connection).
if (!defined('ITSM_PORTAL') || !isset($conn)) {
    http_response_code(403);
    exit('Forbidden.');
}

require_once __DIR__ . '/../config/purchasing.php';
require_once __DIR__ . '/purch_table.php';
// PERMISSIONS: Export (kapag naka-ON ang Purchasing LMR)
if (!purch_can($conn, 'purch.export')) {
    http_response_code(403);
    echo perm_page_lock(purch_pkey('purch.export'), 'this export');
    exit;
}

/*
|--------------------------------------------------------------------------
| GET REQUEST ID
|--------------------------------------------------------------------------
*/

$request_id = (int)($_GET['request_id'] ?? 0);

if ($request_id <= 0) {
    die('Invalid request ID.');
}
// Saklaw ng user: LMR lang na nakikita niya sa listahan
if (!purch_fetch_rows($conn, purch_viewer($conn), [$request_id])) {
    http_response_code(404);
    die('Request not found, or you do not have access to it.');
}

/*
|--------------------------------------------------------------------------
| GET REQUEST INFORMATION
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare("
    SELECT
        r.request_id,
        r.requestor AS requestor_name,
        r.department,
        r.lmr_no,
        r.item,
        r.description,
        r.quantity,
        r.date_created,
        r.po_no,
        r.category_id,
        r.order_status,
        r.priority,
        r.date_needed,
        r.remarks,
        COALESCE(ru.company, cu.company) AS company,
        u.fullname AS fullname,
        u.department AS user_department,
        c.category_name
    FROM purch_request_tb r
    LEFT JOIN user_tb u
        ON r.requestor = u.user_id
    LEFT JOIN user_tb ru ON ru.user_id = r.user_id
    LEFT JOIN user_tb cu ON cu.user_id = r.created_by
    LEFT JOIN request_category_tb c
        ON r.category_id = c.category_id
    WHERE r.request_id = ?
    LIMIT 1
");

if (!$stmt) {
    die('Request query failed: ' . $conn->error);
}

$stmt->bind_param("i", $request_id);
$stmt->execute();

$result = $stmt->get_result();
$request = $result->fetch_assoc();

$stmt->close();

if (!$request) {
    die('Request not found.');
}

/*
|--------------------------------------------------------------------------
| BASIC REQUEST DETAILS
|--------------------------------------------------------------------------
*/

$lmr_no = trim($request['lmr_no'] ?? '');
require_once __DIR__ . '/lmr_number.php';
$lmr_no = purch_lmr_label($conn, $lmr_no);              // hindi pa approved: CMPNY-DEPT-YYMM-XXXXX (hindi REQ-…)
$creationDate = $request['date_created'] ?? '';

$requestorName = trim($request['requestor_name'] ?? '');

$department = trim($request['user_department'] ?? '');

if ($department === '') {
    $department = trim($request['department'] ?? '');
}

$categoryName = trim($request['category_name'] ?? '');
$poNumber = trim((string)($request['po_no'] ?? ''));
$quantity = $request['quantity'] ?? '';

$currentOrderStatus = strtolower(
    trim((string)($request['order_status'] ?? ''))
);

/*
|--------------------------------------------------------------------------
| WORKING DAYS CALCULATOR
|--------------------------------------------------------------------------
| Excludes the starting date.
| Counts Monday through Friday only.
*/

function calculateWorkingDays($startDate, $endDate)
{
    if (empty($startDate) || empty($endDate)) {
        return '';
    }

    $startTimestamp = strtotime($startDate);
    $endTimestamp = strtotime($endDate);

    if ($startTimestamp === false || $endTimestamp === false) {
        return '';
    }

    $start = new DateTime(date('Y-m-d', $startTimestamp));
    $end = new DateTime(date('Y-m-d', $endTimestamp));

    if ($end <= $start) {
        return 0;
    }

    $current = clone $start;
    $current->modify('+1 day');

    $workingDays = 0;

    while ($current <= $end) {
        if ((int)$current->format('N') <= 5) {
            $workingDays++;
        }

        $current->modify('+1 day');
    }

    return $workingDays;
}

/*
|--------------------------------------------------------------------------
| FORMAT DATE
|--------------------------------------------------------------------------
*/

function formatExportDate($date, $format = 'm-d-Y H:i')
{
    if (empty($date)) {
        return '';
    }

    $timestamp = strtotime($date);

    if ($timestamp === false) {
        return '';
    }

    return date($format, $timestamp);
}

/*
|--------------------------------------------------------------------------
| FORMAT WORKING DAYS
|--------------------------------------------------------------------------
*/

function formatWorkingDays($days)
{
    if ($days === '' || $days === null) {
        return '';
    }

    return $days . ' working day' . ($days != 1 ? 's' : '');
}

/*
|--------------------------------------------------------------------------
| INITIALIZE EXPORT DATA
|--------------------------------------------------------------------------
*/

$exportData = [];

$exportData[$request_id] = [
    'request_id' => $request_id,
    'requestor' => $requestorName,
    'purchaser' => [],
    'department' => $department,
    'lmr_no' => $lmr_no,
    'category' => $categoryName,
    'creation_date' => $creationDate,
    'item_code' => '',
    'item' => $request['item'] ?? '',
    'description' => $request['description'] ?? '',
    'qty' => $quantity,
    'po_number' => $poNumber,
    'order_statuses' => [],
    'statuses' => [],
    'status_events' => []
];

/*
|--------------------------------------------------------------------------
| GET ACTIVITY HISTORY
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare("
    SELECT
        h.history_id,
        h.request_id,
        h.changed_by,
        h.comment,
        h.changes_json,
        h.date_created,
        u.fullname AS purchaser_name
    FROM purch_request_history_tb h
    LEFT JOIN user_tb u
        ON h.changed_by = u.user_id
    WHERE h.request_id = ?
    ORDER BY
        h.date_created ASC,
        h.history_id ASC
");

if (!$stmt) {
    die('Activity query failed: ' . $conn->error);
}

$stmt->bind_param("i", $request_id);
$stmt->execute();

$result = $stmt->get_result();

/*
|--------------------------------------------------------------------------
| PROCESS ACTIVITY HISTORY
|--------------------------------------------------------------------------
*/

while ($row = $result->fetch_assoc()) {

    $requestId = (int)$row['request_id'];

    if (!isset($exportData[$requestId])) {
        continue;
    }

    /*
    |--------------------------------------------------------------------------
    | PURCHASER
    |--------------------------------------------------------------------------
    */

    $purchaser = trim($row['purchaser_name'] ?? '');

    if ($purchaser === '') {
        $purchaser = 'Unknown User';
    }

    if (!in_array(
        $purchaser,
        $exportData[$requestId]['purchaser'],
        true
    )) {
        $exportData[$requestId]['purchaser'][] = $purchaser;
    }

    /*
    |--------------------------------------------------------------------------
    | DECODE CHANGES JSON
    |--------------------------------------------------------------------------
    */

    if (empty($row['changes_json'])) {
        continue;
    }

    $changes = json_decode($row['changes_json'], true);

    if (!is_array($changes)) {
        continue;
    }

    $statusDate = $row['date_created'];

    /*
    |--------------------------------------------------------------------------
    | REGULAR STATUS CHANGES
    |--------------------------------------------------------------------------
    */

    if (isset($changes['status'])) {

        $statusChange = $changes['status'];

        $newStatus = is_array($statusChange)
            ? ($statusChange['new'] ?? '')
            : $statusChange;

        $newStatus = strtolower(trim((string)$newStatus));

        // Listahan mula sa shared/config/purchasing.php (iisang source)
        $statusColumns = purch_statuses();

        if (
            $newStatus === 'pending' &&
            empty($exportData[$requestId]['pending_date'])
        ) {
            $exportData[$requestId]['pending_date'] = $statusDate;
        }

        if (in_array($newStatus, $statusColumns, true)) {

            if (!isset(
                $exportData[$requestId]['statuses'][$newStatus]
            )) {
                $exportData[$requestId]['statuses'][$newStatus] = [];
            }

            $exportData[$requestId]['statuses'][$newStatus][] = [
                'date' => $statusDate,
                'purchaser' => $purchaser
            ];

            $exportData[$requestId]['status_events'][] = [
                'status' => $newStatus,
                'date' => $statusDate,
                'history_id' => (int)$row['history_id'],
                'purchaser' => $purchaser
            ];
        }
    }

    /*
    |--------------------------------------------------------------------------
    | ORDER STATUS CHANGES
    |--------------------------------------------------------------------------
    */

    if (isset($changes['order_status'])) {

        $orderStatusChange = $changes['order_status'];

        $newOrderStatus = is_array($orderStatusChange)
            ? ($orderStatusChange['new'] ?? '')
            : $orderStatusChange;

        $newOrderStatus = strtolower(
            trim((string)$newOrderStatus)
        );

        // Listahan mula sa shared/config/purchasing.php (iisang source)
        $orderStatusColumns = array_values(array_diff(purch_order_statuses(), ['n/a']));

        if (in_array($newOrderStatus, $orderStatusColumns, true)) {

            if (!isset(
                $exportData[$requestId]['order_statuses'][$newOrderStatus]
            )) {
                $exportData[$requestId]['order_statuses'][$newOrderStatus] = [];
            }

            $exportData[$requestId]['order_statuses'][$newOrderStatus][] = [
                'date' => $statusDate,
                'purchaser' => $purchaser
            ];
        }
    }
}

$stmt->close();

/*
|--------------------------------------------------------------------------
| PREPARE CREATION DATE AND STATUS EVENTS
|--------------------------------------------------------------------------
*/

foreach ($exportData as &$data) {

    if (!empty($data['pending_date'])) {
        $data['creation_date'] = $data['pending_date'];
    } else {
        $data['pending_date'] = $data['creation_date'];
    }

    /*
    |--------------------------------------------------------------------------
    | SORT REGULAR STATUS EVENTS CHRONOLOGICALLY
    |--------------------------------------------------------------------------
    */

    usort(
        $data['status_events'],
        function ($a, $b) {
            $comparison = strcmp($a['date'], $b['date']);

            if ($comparison !== 0) {
                return $comparison;
            }

            return $a['history_id'] <=> $b['history_id'];
        }
    );

    /*
    |--------------------------------------------------------------------------
    | ENSURE PENDING COLUMN MATCHES DATE CREATED
    |--------------------------------------------------------------------------
    */

    $data['statuses']['pending'] = [
        [
            'date' => $data['creation_date'],
            'purchaser' => ''
        ]
    ];

    /*
    |--------------------------------------------------------------------------
    | FIND FIRST FINAL PO APPROVED DATE
    |--------------------------------------------------------------------------
    */

    $finalPoApprovedDate = null;

    foreach ($data['status_events'] as $event) {

        if (
            $event['status'] === 'final po approved' &&
            $finalPoApprovedDate === null
        ) {
            $finalPoApprovedDate = $event['date'];
        }
    }

    /*
    |--------------------------------------------------------------------------
    | FIND FIRST CLOSED DATE
    |--------------------------------------------------------------------------
    | Check BOTH regular Status and Order Status history.
    | Use whichever applicable Closed event occurred first.
    |--------------------------------------------------------------------------
    */

    $closedDates = [];

    // Closed events from regular Status history.
    foreach (($data['statuses']['closed'] ?? []) as $event) {

        if (!empty($event['date'])) {
            $closedDates[] = $event['date'];
        }
    }

    // Closed events from Order Status history.
    foreach (($data['order_statuses']['closed'] ?? []) as $event) {

        if (!empty($event['date'])) {
            $closedDates[] = $event['date'];
        }
    }

    $closedDate = null;

    if (!empty($closedDates)) {

        usort($closedDates, function ($a, $b) {
            return strtotime($a) <=> strtotime($b);
        });

        $closedDate = $closedDates[0];
    }

    /*
    |--------------------------------------------------------------------------
    | CALCULATE COMPLETION TIMES
    |--------------------------------------------------------------------------
    |
    | 1. Creation to Final PO Approved
    | 2. Final PO Approved to Closed
    | 3. Creation to Closed
    |
    | Uses working days, Monday through Friday.
    | Excludes the starting date.
    |--------------------------------------------------------------------------
    */

    $data['creation_to_po_approved'] =
        $finalPoApprovedDate !== null
            ? calculateWorkingDays(
                $data['creation_date'],
                $finalPoApprovedDate
            )
            : '';

    $data['po_approved_to_closed'] =
        (
            $finalPoApprovedDate !== null &&
            $closedDate !== null
        )
            ? calculateWorkingDays(
                $finalPoApprovedDate,
                $closedDate
            )
            : '';

    $data['creation_to_closed'] =
        $closedDate !== null
            ? calculateWorkingDays(
                $data['creation_date'],
                $closedDate
            )
            : '';
}

unset($data);

/*
|--------------------------------------------------------------------------
| CSV FILENAME
|--------------------------------------------------------------------------
*/

$safeLmr = preg_replace(
    '/[^A-Za-z0-9_-]/',
    '_',
    $lmr_no
);

$filename =
    'Purchasing_Status_History_' .
    $safeLmr .
    '_' .
    date('Y-m-d_H-i-s') .
    '.csv';

/*
|--------------------------------------------------------------------------
| CSV HEADERS
|--------------------------------------------------------------------------
*/

header('Content-Type: text/csv; charset=UTF-8');

header(
    'Content-Disposition: attachment; filename="' .
    $filename .
    '"'
);

header('Pragma: no-cache');
header('Expires: 0');

/*
|--------------------------------------------------------------------------
| OPEN CSV OUTPUT
|--------------------------------------------------------------------------
*/

$output = fopen('php://output', 'w');

/*
|--------------------------------------------------------------------------
| UTF-8 BOM FOR EXCEL
|--------------------------------------------------------------------------
*/

fprintf(
    $output,
    chr(0xEF) . chr(0xBB) . chr(0xBF)
);

/*
|--------------------------------------------------------------------------
| REPORT TITLE
|--------------------------------------------------------------------------
*/

fputcsv($output, ['PURCHASING REQUEST STATUS HISTORY']);
fputcsv($output, ['LMR#', $lmr_no]);
fputcsv($output, ['Generated Date', date('Y-m-d H:i:s')]);
fputcsv($output, []);

/*
|--------------------------------------------------------------------------
| EXPORT COLUMN HEADERS
|--------------------------------------------------------------------------
*/

$headers = [
    'Request ID',
    'Requestor',
    'Purchaser',
    'Company',
    'Department',
    'LMR#',
    'Category',
    'Date Created',
    'Item Code/item code',
    'Description',
    'Qty',
    'Urgency',
    'Date Needed',
    'Remarks',
    'Pending',
    'LMR Approved',
    'Checking Requirements',
    'Canvassing',
    'Negotiation',
    'Draft PO Under Discussion',
    'Draft PO Approved',
    'Final PO Approved',
    'PO Number',
    'Order Acknowledged',
    'Goods Received',
    'Payment Processing',
    'Payment Issued',
    'Closed',
    'Closed',
    'Creation to Final PO Approved',
    'Final PO Approved to Closed',
    'Creation to Closed'
];

fputcsv($output, $headers);

/*
|--------------------------------------------------------------------------
| REGULAR STATUS COLUMNS IN EXPORT ORDER
|--------------------------------------------------------------------------
*/

$exportStatusKeys = [
    'pending',
    'lmr approved',
    'checking requirements',
    'canvassing',
    'negotiation',
    'draft po under discussion',
    'draft po approved',
    'final po approved'
];

/*
|--------------------------------------------------------------------------
| ORDER STATUS COLUMNS IN EXPORT ORDER
|--------------------------------------------------------------------------
| Excludes N/A.
|--------------------------------------------------------------------------
*/

$orderStatusKeys = [
    'order acknowledged',
    'goods received',
    'payment processing',
    'payment issued',
    'closed'
];

/*
|--------------------------------------------------------------------------
| WRITE EXPORT DATA
|--------------------------------------------------------------------------
*/

foreach ($exportData as $data) {

    /*
    |--------------------------------------------------------------------------
    | BASIC INFORMATION
    |--------------------------------------------------------------------------
    */

    $rowData = [
        $data['request_id'],
        $data['requestor'],
        implode(' / ', $data['purchaser']),
        trim((string) ($request['company'] ?? '')),
        $data['department'],
        $data['lmr_no'],
        $data['category'],
        formatExportDate($data['creation_date'], 'm-d-Y'),
        $data['item_code'] !== ''
            ? $data['item_code']
            : $data['item'],
        $data['description'],
        $data['qty'],
        purch_label((string) ($request['priority'] ?? '')),
        formatExportDate($request['date_needed'] ?? '', 'm-d-Y'),
        trim((string) ($request['remarks'] ?? ''))
    ];

    /*
    |--------------------------------------------------------------------------
    | REGULAR STATUS DATE COLUMNS
    |--------------------------------------------------------------------------
    */

    foreach ($exportStatusKeys as $statusKey) {

        $occurrences = $data['statuses'][$statusKey] ?? [];
        $dates = [];

        foreach ($occurrences as $event) {

            $formattedDate = formatExportDate($event['date']);

            if ($formattedDate !== '') {
                $dates[] = $formattedDate;
            }
        }

        $rowData[] = implode("\n", $dates);
    }

    /*
    |--------------------------------------------------------------------------
    | PO NUMBER
    |--------------------------------------------------------------------------
    */

    $rowData[] = $data['po_number'];

    /*
    |--------------------------------------------------------------------------
    | ORDER STATUS DATE COLUMNS
    |--------------------------------------------------------------------------
    */

    foreach ($orderStatusKeys as $orderStatusKey) {

        $orderDates = [];

        $occurrences =
            $data['order_statuses'][$orderStatusKey] ?? [];

        foreach ($occurrences as $event) {

            $formattedDate = formatExportDate($event['date']);

            if ($formattedDate !== '') {
                $orderDates[] = $formattedDate;
            }
        }

        $rowData[] = implode("\n", $orderDates);
    }

    /*
    |--------------------------------------------------------------------------
    | REGULAR STATUS CLOSED DATE COLUMN
    |--------------------------------------------------------------------------
    | This is separate from the Order Status Closed column.
    |--------------------------------------------------------------------------
    */

    $closedOccurrences = $data['statuses']['closed'] ?? [];
    $closedStatusDates = [];

    foreach ($closedOccurrences as $event) {

        $formattedDate = formatExportDate($event['date']);

        if ($formattedDate !== '') {
            $closedStatusDates[] = $formattedDate;
        }
    }

    $rowData[] = implode("\n", $closedStatusDates);

    /*
    |--------------------------------------------------------------------------
    | COMPLETION TIME COLUMNS
    |--------------------------------------------------------------------------
    */

    $rowData[] = formatWorkingDays(
        $data['creation_to_po_approved']
    );

    $rowData[] = formatWorkingDays(
        $data['po_approved_to_closed']
    );

    $rowData[] = formatWorkingDays(
        $data['creation_to_closed']
    );

    /*
    |--------------------------------------------------------------------------
    | WRITE CSV ROW
    |--------------------------------------------------------------------------
    */

    fputcsv($output, $rowData);
}

/*
|--------------------------------------------------------------------------
| CLOSE OUTPUT AND DATABASE
|--------------------------------------------------------------------------
*/

fclose($output);

$conn->close();

exit;