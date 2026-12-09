<?php
/*
 * ============================================================================
 *  SAVE TICKET - END USER (AJAX)
 * ============================================================================
 *  ANO ITO : Sine-save ang "Create Ticket" pop-up ng My Tickets page
 *            (user/ticket/all_tickets.php). Pumapalit sa lumang buong page
 *            na ticket/includes/add.php.
 *              - ang naka-login ang requestor (galing sa user_tb, hindi sa browser)
 *              - laging "waiting for support" ang bagong ticket
 *              - ticket number = TICKET-<ticket_id na 5 digit> (galing sa
 *                insert_id, kaya hindi nadodoble kahit sabay mag-submit)
 *              - hanggang 3 attachment (JPG, PNG, PDF, DOC, DOCX; 10 MB bawat isa)
 *            Pagka-save: email sa user (cc IT) gaya ng dati (ticket_email.php),
 *            ipinapadala PAGKATAPOS sumagot sa browser para mabilis.
 *
 *  GAMIT   : POST index.php?ajax=save_ticket  (multipart/form-data)
 *              ticket_category    = incident | service | change
 *              subject_id         = ticket_subject.subject_id
 *              subject_details_id = subject_details.subject_details_id
 *              priority           = high | medium | low | lowest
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
include_once __DIR__ . '/../../includes/auth.php';
include_once __DIR__ . '/../../includes/db.php';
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
perm_require($conn, 'tickets.create');

$user_id = (int) $_SESSION['user_id'];
$errors  = [];

/* ============================
   REQUESTOR (ang naka-login)
   ============================ */
$st = $conn->prepare('SELECT fullname, email, company, department FROM user_tb WHERE user_id = ?');
$st->bind_param('i', $user_id);
$st->execute();
$user = $st->get_result()->fetch_assoc();
$st->close();
if (!$user) {
    ticket_json(['success' => false, 'message' => 'Your account was not found. Please log in again.'], 401);
}

/* ============================
   VALIDATION
   ============================ */
$categories = ['incident', 'service', 'change'];
$priorities = ['high', 'medium', 'low', 'lowest'];
$impacts    = ['Individual', 'Department', 'Organization'];

$category   = strtolower(trim((string) ($_POST['ticket_category'] ?? '')));
$subject_id = (int) ($_POST['subject_id'] ?? 0);
$detail_id  = (int) ($_POST['subject_details_id'] ?? 0);
$priority   = strtolower(trim((string) ($_POST['priority'] ?? '')));
$impact     = trim((string) ($_POST['impact'] ?? ''));
$issue      = trim((string) ($_POST['issue'] ?? ''));

if (!in_array($category, $categories, true)) $errors['ticket_category'] = 'Choose the type of request.';
if (!in_array($priority, $priorities, true)) $errors['priority']        = 'Choose a priority.';
if (!in_array($impact, $impacts, true))      $errors['impact']          = 'Choose who is affected.';
if ($issue === '')                           $errors['issue']           = 'Please describe your concern.';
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
if ($subject === '') $errors['subject_id'] = 'Choose what your concern is about.';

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
    if ($details && $subject_details === '') $errors['subject_details_id'] = 'Choose the option that best fits your concern.';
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
$assigned_to = 1;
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
        $user_id, $user['fullname'], $user['email'], $user['company'], $user['department'],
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
    $msg = $e instanceof RuntimeException ? $e->getMessage() : 'Could not submit the ticket. Please try again.';
    ticket_json(['success' => false, 'message' => $msg], 500);
}

/* Settings > Tickets: Round robin -> kusang naka-assign (ticket_flow.php); Claiming -> nasa Triage */
require_once __DIR__ . '/../../../shared/helpers/ticket_flow.php';
tf_auto_assign($conn, (int) $ticket_id);

/* ============================
   SAGOT SA BROWSER, SAKA EMAIL
   ============================ */
$response = json_encode([
    'success'       => true,
    'message'       => "Ticket $ticket_number submitted. We'll email you the updates.",
    'ticket_id'     => $ticket_id,
    'ticket_number' => $ticket_number,
], JSON_UNESCAPED_UNICODE);

require_once __DIR__ . '/../../../shared/helpers/realtime.php';
rt_publish('tickets', 'changed', ['id' => $ticket_id, 'k' => 'new']);    // realtime: listahan ng admin
require_once __DIR__ . '/../../../shared/helpers/ticket_notify.php';
tn_event($conn, (int) $ticket_id, 'new');                                  // bell: staff na may access sa tickets

header('Content-Type: application/json; charset=utf-8');
echo $response;
if (function_exists('fastcgi_finish_request')) {
    session_write_close();
    fastcgi_finish_request();
}

include __DIR__ . '/../includes/ticket_email.php';   // gumagamit ng $user, $ticket_number, $subject, $priority, $category, $issue
exit;
