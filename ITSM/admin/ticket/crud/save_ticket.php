<?php
/*
 * ============================================================================
 *  SAVE TICKET - ADMIN (AJAX)
 * ============================================================================
 *  ANO ITO : Sine-save ang "Create Ticket" pop-up ng admin (All / Assigned
 *            Tickets). Pumapalit sa lumang buong page na ticket/crud/add_ticket.php.
 *              - ang REQUESTOR ay pinili ng IT (user_id); ang pangalan, email,
 *                company at department ay galing sa user_tb (hindi sa browser)
 *              - laging "waiting for support" at naka-Triage ang bagong ticket
 *              - ticket number = TICKET-<ticket_id na 5 digit> (galing sa insert_id)
 *              - hanggang 3 attachment (JPG, PNG, PDF, DOC, DOCX; 10 MB bawat isa)
 *            Pagka-save: realtime signal (listahan ng admin + My Tickets ng user),
 *            saka email sa requestor (cc IT) PAGKATAPOS sumagot sa browser.
 *
 *  GAMIT   : POST admin/index.php?ajax=save_ticket  (multipart/form-data)
 *              user_id            = requestor (user_tb.user_id, active)
 *              ticket_category    = incident | service | change | material
 *              subject_id, subject_details_id
 *              priority           = highest | high | medium | low | lowest
 *              impact             = Individual | Department | Organization
 *              issue              = description
 *              attachments[]      = (optional) mga file
 *
 *  DATA    : ticket_tb, ticket_subject, subject_details, ticket_attachments,
 *            user_tb; files sa ITSM/uploads/tickets/
 *
 *  OUTPUT  : JSON { success, message, ticket_id, ticket_number, errors: {field: msg} }
 * ============================================================================
 */
include_once __DIR__ . '/../../../includes/auth.php';
include_once __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/../../../shared/helpers/permissions.php';

function ticket_json(array $data, int $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (empty($_SESSION['user_id'])) {
    ticket_json(['success' => false, 'message' => 'Your session has expired. Please log in again.'], 401);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ticket_json(['success' => false, 'message' => 'Invalid request.'], 405);
}
perm_require($conn, 'atickets.create', true);

$errors = [];

/* ============================
   REQUESTOR (pinili ng IT)
   ============================ */
$requester_id = (int) ($_POST['user_id'] ?? 0);
$user = null;
if ($requester_id > 0) {
    $st = $conn->prepare('SELECT fullname, email, company, department FROM user_tb WHERE user_id = ? AND COALESCE(is_active, 1) = 1');
    $st->bind_param('i', $requester_id);
    $st->execute();
    $user = $st->get_result()->fetch_assoc();
    $st->close();
}
if (!$user) $errors['user_id'] = 'Choose who this ticket is for.';

/* ============================
   VALIDATION
   ============================ */
$categories = ['incident', 'service', 'change', 'material'];
$priorities = ['highest', 'high', 'medium', 'low', 'lowest'];
$impacts    = ['Individual', 'Department', 'Organization'];

$category   = strtolower(trim((string) ($_POST['ticket_category'] ?? '')));
$subject_id = (int) ($_POST['subject_id'] ?? 0);
$detail_id  = (int) ($_POST['subject_details_id'] ?? 0);
$priority   = strtolower(trim((string) ($_POST['priority'] ?? '')));
$impact     = trim((string) ($_POST['impact'] ?? ''));
$issue      = trim((string) ($_POST['issue'] ?? ''));

if (!in_array($category, $categories, true)) $errors['ticket_category'] = 'Choose the type of request.';
if (!in_array($priority, $priorities, true)) $errors['priority']        = 'Choose a priority.';
if (!in_array($impact, $impacts, true))      $errors['impact']          = 'Choose the impact.';
if ($issue === '')                           $errors['issue']           = 'Please enter a description.';
elseif (mb_strlen($issue) > 5000)            $errors['issue']           = 'Description is too long (max 5,000 characters).';

// Subject
$subject = '';
if ($subject_id > 0) {
    $st = $conn->prepare('SELECT subject FROM ticket_subject WHERE subject_id = ?');
    $st->bind_param('i', $subject_id);
    $st->execute();
    $subject = (string) ($st->get_result()->fetch_assoc()['subject'] ?? '');
    $st->close();
}
if ($subject === '') $errors['subject_id'] = 'Choose what the ticket is about.';

// Detalye: dapat kabilang sa napiling subject (kung may detalye ang subject)
$subject_details = '';
if ($subject !== '') {
    $st = $conn->prepare('SELECT subject_details_id, name FROM subject_details WHERE subject_id = ?');
    $st->bind_param('i', $subject_id);
    $st->execute();
    $details = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    foreach ($details as $d) {
        if ((int) $d['subject_details_id'] === $detail_id) $subject_details = (string) $d['name'];
    }
    if ($details && $subject_details === '') $errors['subject_details_id'] = 'Choose the option that best fits the request.';
}

// Attachments (sinusuri bago mag-save para walang kalahating ticket)
$allowed_ext = ['jpg', 'jpeg', 'png', 'pdf', 'doc', 'docx'];
$max_size    = 10 * 1024 * 1024;
$uploads     = [];
if (!empty($_FILES['attachments']['name']) && is_array($_FILES['attachments']['name'])) {
    $f = $_FILES['attachments'];
    foreach ($f['name'] as $i => $name) {
        if ($f['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
        $ext = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));
        if ($f['error'][$i] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'][$i])) {
            $errors['attachments'] = '"' . $name . '" could not be uploaded. It may be too large.';
        } elseif (!in_array($ext, $allowed_ext, true)) {
            $errors['attachments'] = '"' . $name . '" is not allowed. Use JPG, PNG, PDF, DOC or DOCX.';
        } elseif ($f['size'][$i] > $max_size) {
            $errors['attachments'] = '"' . $name . '" is larger than 10 MB.';
        } else {
            $uploads[] = ['name' => mb_substr(basename((string) $name), 0, 200), 'tmp' => $f['tmp_name'][$i], 'ext' => $ext];
        }
    }
    if (count($uploads) > 3) $errors['attachments'] = 'You can attach up to 3 files only.';
}

if ($errors) {
    ticket_json(['success' => false, 'message' => 'Please check the highlighted fields.', 'errors' => $errors], 422);
}

/* ============================
   SAVE
   ============================ */
$status      = 'waiting for support';
$assigned_to = 1;                         // Triage (gaya ng dati)
$urgency     = 'None';
$upload_dir  = __DIR__ . '/../../../uploads/tickets/';
$db_dir      = 'uploads/tickets/';
$moved       = [];

try {
    $conn->begin_transaction();

    $st = $conn->prepare('
        INSERT INTO ticket_tb (user_id, fullname, email, company, department,
                               priority, urgency, impact, ticket_category,
                               subject, subject_details, issue, status, assigned_to)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ');
    $st->bind_param('issssssssssssi',
        $requester_id, $user['fullname'], $user['email'], $user['company'], $user['department'],
        $priority, $urgency, $impact, $category, $subject, $subject_details, $issue, $status, $assigned_to);
    $st->execute();
    $ticket_id = (int) $st->insert_id;
    $st->close();

    $ticket_number = 'TICKET-' . str_pad((string) $ticket_id, 5, '0', STR_PAD_LEFT);
    $st = $conn->prepare('UPDATE ticket_tb SET ticket_number = ? WHERE ticket_id = ?');
    $st->bind_param('si', $ticket_number, $ticket_id);
    $st->execute();
    $st->close();

    if ($uploads) {
        if (!is_dir($upload_dir)) mkdir($upload_dir, 0775, true);
        $st = $conn->prepare('INSERT INTO ticket_attachments (ticket_id, file_name, file_path) VALUES (?, ?, ?)');
        foreach ($uploads as $u) {
            $new_name = $ticket_id . '_' . bin2hex(random_bytes(6)) . '.' . $u['ext'];
            if (!move_uploaded_file($u['tmp'], $upload_dir . $new_name)) {
                throw new RuntimeException('Could not save "' . $u['name'] . '". Please try again.');
            }
            $moved[] = $upload_dir . $new_name;
            $path = $db_dir . $new_name;
            $st->bind_param('iss', $ticket_id, $u['name'], $path);
            $st->execute();
        }
        $st->close();
    }

    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    foreach ($moved as $m) @unlink($m);
    $msg = $e instanceof RuntimeException ? $e->getMessage() : 'Could not create the ticket. Please try again.';
    ticket_json(['success' => false, 'message' => $msg], 500);
}

/* Settings > Tickets: Round robin -> kusang naka-assign (ticket_flow.php); Claiming -> nasa Triage */
require_once __DIR__ . '/../../../shared/helpers/ticket_flow.php';
tf_auto_assign($conn, (int) $ticket_id);

/* ============================
   REALTIME, SAGOT SA BROWSER, SAKA EMAIL
   ============================ */
require_once __DIR__ . '/../../../shared/helpers/ticket_view.php';
tv_notify($ticket_id, 'new', $conn);       // listahan ng admin + My Tickets ng requestor

$response = json_encode([
    'success'       => true,
    'message'       => "Ticket $ticket_number created for " . (mb_check_encoding((string) $user['fullname'], 'UTF-8')
                         ? $user['fullname'] : mb_convert_encoding((string) $user['fullname'], 'UTF-8', 'ISO-8859-1')) . '.',
    'ticket_id'     => $ticket_id,
    'ticket_number' => $ticket_number,
], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

header('Content-Type: application/json; charset=utf-8');
echo $response;
if (function_exists('fastcgi_finish_request')) {
    session_write_close();
    fastcgi_finish_request();
}

// Kaparehong email ng end user (escaped): $user, $ticket_number, $subject, $priority, $category, $issue
include __DIR__ . '/../../../user/ticket/includes/ticket_email.php';
exit;
