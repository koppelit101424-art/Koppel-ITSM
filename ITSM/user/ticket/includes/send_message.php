<?php
/*
 * ============================================================================
 *  SEND MESSAGE (AJAX) - mensahe ng user sa sariling ticket
 * ============================================================================
 *  ANO ITO : Sine-save ang mensahe ng user sa Conversation ng View Ticket
 *            pop-up. Sariling ticket lang, at hindi na puwede kapag
 *            bawal ang chat (Triage pa, canceled, resolved, closed; ticket_flow.php). Pagkatapos sumagot, saka nag-e-email sa IT
 *            (ticket_message_email.php) para mabilis ang pag-send.
 *  GAMIT   : POST ?ajax=send_message   (multipart/form-data o JSON)
 *              ticket_id, message, reply_to (optional), files[] (optional, max 10)
 *            (assets/js/ticket_view.js)
 *            Puwedeng walang text basta may file.
 *  DATA    : ticket_tb (ownership), ticket_messages (+ reply_to),
 *            ticket_message_files + uploads/ticket_chat/ (shared/helpers/ticket_chat.php)
 *  OUTPUT  : JSON { success, message: {id, mine, name, text, ...} } o
 *            { success: false, message: "..." }
 * ============================================================================
 */
include_once __DIR__ . '/../../includes/auth.php';
include_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../../shared/helpers/permissions.php';
require_once __DIR__ . '/ticket_view_helpers.php';

perm_require($conn, 'tickets.chat');
date_default_timezone_set('Asia/Manila');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    tv_json(['success' => false, 'message' => 'Invalid request.'], 405);
}

$data      = json_decode(file_get_contents('php://input'), true) ?: $_POST;
$ticket_id = (int) ($data['ticket_id'] ?? 0);
$message   = trim((string) ($data['message'] ?? ''));
$reply_to  = (int) ($data['reply_to'] ?? 0);
$senderId  = (int) $_SESSION['user_id'];
$senderRole = 'user';                         // enum('admin','user'); user portal = laging user
$uploads   = $_FILES['files'] ?? [];
$fileCount = count(tc_upload_list($uploads));

if ($message === '' && !$fileCount) {
    tv_json(['success' => false, 'message' => 'Please type a message or attach a file.'], 422);
}
if (mb_strlen($message) > 5000) {
    tv_json(['success' => false, 'message' => 'Message is too long (max 5,000 characters).'], 422);
}
if ($errs = tc_check_uploads($uploads)) {
    tv_json(['success' => false, 'message' => $errs[0], 'errors' => $errs], 422);
}

$t = tv_own_ticket($conn, $ticket_id, $senderId);
if (!$t) {
    tv_json(['success' => false, 'message' => 'Ticket not found.'], 404);
}
// Bawal ang chat: Triage pa (waiting for support), canceled, resolved, closed (shared/helpers/ticket_flow.php)
$chat = tf_chat_state((string) $t['status'], $t['assigned_to']);
if (!$chat['ok']) {
    tv_json(['success' => false, 'message' => $chat['why']], 409);
}

tc_schema($conn);                             // DDL: bago ang transaction

// Ang sinagot na mensahe ay dapat nasa parehong ticket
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

tf_customer_replied($conn, $ticket_id, $senderId);   // waiting for customer -> in progress
tv_notify($ticket_id, 'msg', $conn);                 // realtime: lahat ng nakabukas ng ticket

// Sagot muna sa browser, saka email
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['success' => true, 'message' => $rows[0] ?? null], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
if (function_exists('fastcgi_finish_request')) {
    session_write_close();
    fastcgi_finish_request();
}

$ticketMessage = trim($message . ($fileCount ? "\n[" . $fileCount . ' file' . ($fileCount > 1 ? 's' : '') . ' attached]' : ''));
$ticketId      = $ticket_id;
include __DIR__ . '/ticket_message_email.php';
exit;
