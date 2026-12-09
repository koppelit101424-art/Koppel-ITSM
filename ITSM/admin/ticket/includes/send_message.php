<?php
/*
 * ============================================================================
 *  SEND MESSAGE (ADMIN, AJAX) - sagot ng IT sa ticket
 * ============================================================================
 *  ANO ITO : Sine-save ang mensahe ng IT staff sa Conversation (kapareho ng
 *            user portal: puwedeng may reply_to at files). Pagkatapos:
 *            realtime signal sa lahat ng nakabukas ng ticket, saka email sa
 *            requester (crud/ticket_message_email.php).
 *  GAMIT   : POST ?ajax=send_message  (multipart/form-data o JSON)
 *              ticket_id, message, reply_to (optional), files[] (optional, max 10)
 *            (assets/js/ticket_chat.js sa admin View Ticket pop-up)
 *  DATA    : ticket_messages, ticket_message_files (shared/helpers/ticket_chat.php)
 *  OUTPUT  : JSON { success, message: {...} } o { success: false, message }
 * ============================================================================
 */
include __DIR__ . '/../../../includes/auth.php';
include __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/admin_ticket_helpers.php';

perm_require($conn, 'atickets.reply', true);
date_default_timezone_set('Asia/Manila');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    tv_json(['success' => false, 'message' => 'Invalid request.'], 405);
}

$data       = json_decode(file_get_contents('php://input'), true) ?: $_POST;
$ticket_id  = (int) ($data['ticket_id'] ?? 0);
$message    = trim((string) ($data['message'] ?? ''));
$reply_to   = (int) ($data['reply_to'] ?? 0);
$senderId   = (int) $_SESSION['user_id'];
$senderRole = 'admin';
$uploads    = $_FILES['files'] ?? [];
$fileCount  = count(tc_upload_list($uploads));

if ($message === '' && !$fileCount) {
    tv_json(['success' => false, 'message' => 'Please type a message or attach a file.'], 422);
}
if (mb_strlen($message) > 5000) {
    tv_json(['success' => false, 'message' => 'Message is too long (max 5,000 characters).'], 422);
}
if ($errs = tc_check_uploads($uploads)) {
    tv_json(['success' => false, 'message' => $errs[0], 'errors' => $errs], 422);
}

$t = atv_ticket($conn, $ticket_id, $senderId);
if (!$t) {
    tv_json(['success' => false, 'message' => 'Ticket not found.'], 404);
}
// Bawal ang chat: Triage pa (waiting for support), canceled, resolved, closed (shared/helpers/ticket_flow.php)
// Pagkalipas ng 10 minuto na walang sagot ang customer: "waiting for customer" (tf_sweep / cron)
$chat = tf_chat_state((string) $t['status'], $t['assigned_to']);
if (!$chat['ok']) {
    tv_json(['success' => false, 'message' => str_replace('Chat opens once it is assigned to IT staff.', 'Assign it first (Assign to me) to start the chat.', $chat['why'])], 409);
}

tc_schema($conn);
if ($reply_to) {
    $st = $conn->prepare('SELECT 1 FROM ticket_messages WHERE message_id = ? AND ticket_id = ? AND kind IS NULL');
    $st->bind_param('ii', $reply_to, $ticket_id);
    $st->execute();
    if (!$st->get_result()->num_rows) $reply_to = 0;
    $st->close();
}
$replyParam = $reply_to ?: null;

$saved = [];
try {
    $conn->begin_transaction();
    $stmt = $conn->prepare('INSERT INTO ticket_messages (ticket_id, sender_id, sender_role, message, reply_to, created_at) VALUES (?, ?, ?, ?, ?, NOW())');
    $stmt->bind_param('iissi', $ticket_id, $senderId, $senderRole, $message, $replyParam);
    $stmt->execute();
    $newId = (int) $stmt->insert_id;
    $stmt->close();
    $saved = tc_save_uploads($conn, $ticket_id, $newId, $uploads);
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    foreach ($saved as $f) @unlink($f);
    tv_json(['success' => false, 'message' => $e instanceof RuntimeException ? $e->getMessage() : 'Could not send the message. Please try again.'], 500);
}

$rows = array_values(array_filter(tv_messages($conn, $ticket_id, $senderId, $newId - 1), fn($r) => $r['id'] === $newId));
tv_notify($ticket_id, 'msg', $conn);

header('Content-Type: application/json; charset=utf-8');
echo json_encode(['success' => true, 'message' => $rows[0] ?? null], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
if (function_exists('fastcgi_finish_request')) {
    session_write_close();
    fastcgi_finish_request();
}

$ticketId      = $ticket_id;
$ticketMessage = trim($message . ($fileCount ? "\n[" . $fileCount . ' file' . ($fileCount > 1 ? 's' : '') . ' attached]' : ''));
include __DIR__ . '/../crud/ticket_message_email.php';
exit;
