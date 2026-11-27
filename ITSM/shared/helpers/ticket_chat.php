<?php
/*
 * ============================================================================
 *  TICKET CHAT HELPERS (reply at files ng conversation)
 * ============================================================================
 *  ANO ITO : Pinaghahatiang code ng user at admin para sa Conversation:
 *              tc_schema($conn)                 -> gumagawa ng column / table kapag wala pa
 *              tc_files_for($conn, [msg ids])   -> [message_id => [files...]]
 *              tc_replies_for($conn, [reply ids]) -> [message_id => {id, name, text, files}]
 *              tc_save_uploads($conn, $tid, $mid, $_FILES['files']) -> mga na-save na file
 *              tc_check_uploads($_FILES['files']) -> listahan ng error (bago mag-save)
 *
 *  GAMIT   : require_once __DIR__ . '/../../shared/helpers/ticket_chat.php';  (ayusin ang path)
 *
 *  DATA    : ticket_messages.reply_to  (INT NULL; mensaheng sinagot)
 *            ticket_messages.pinned_at / pinned_by (naka-pin na mensahe)
 *            ticket_messages.kind ('pin' = notice sa gitna ng thread; NULL = mensahe)
 *            ticket_message_files      (bawat file ng isang mensahe)
 *            Files: ITSM/uploads/ticket_chat/<ticket>_<random>.<ext>
 *
 *  OUTPUT  : Mga array; walang HTML. Ang text ay hindi escaped dito.
 * ============================================================================
 */

const TC_MAX_FILES = 10;
const TC_MAX_SIZE  = 10 * 1024 * 1024;            // 10 MB bawat file
const TC_IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
const TC_ALLOWED   = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx',
                      'ppt', 'pptx', 'txt', 'csv', 'zip'];

// Isang beses kada request: idagdag ang reply_to at ang files table kung wala pa
function tc_schema(mysqli $conn) {
    static $done = false;
    if ($done) return;
    $done = true;
    if (!$conn->query("SHOW COLUMNS FROM ticket_messages LIKE 'reply_to'")->num_rows) {
        $conn->query('ALTER TABLE ticket_messages ADD COLUMN reply_to INT NULL DEFAULT NULL AFTER message');
    }
    // Pinned messages (parang Messenger / Discord)
    if (!$conn->query("SHOW COLUMNS FROM ticket_messages LIKE 'pinned_at'")->num_rows) {
        $conn->query('ALTER TABLE ticket_messages ADD COLUMN pinned_at DATETIME NULL DEFAULT NULL, ADD COLUMN pinned_by INT NULL DEFAULT NULL');
    }
    // System notice sa thread (hal. 'pin' = "X pinned a message"); NULL = normal na mensahe
    if (!$conn->query("SHOW COLUMNS FROM ticket_messages LIKE 'kind'")->num_rows) {
        $conn->query('ALTER TABLE ticket_messages ADD COLUMN kind VARCHAR(16) NULL DEFAULT NULL');
    }
    $conn->query("
        CREATE TABLE IF NOT EXISTS ticket_message_files (
            file_id     INT AUTO_INCREMENT PRIMARY KEY,
            message_id  INT NOT NULL,
            ticket_id   INT NOT NULL,
            file_name   VARCHAR(255) NOT NULL,
            file_path   VARCHAR(255) NOT NULL,
            mime        VARCHAR(100) NOT NULL DEFAULT '',
            size        INT NOT NULL DEFAULT 0,
            created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_message (message_id),
            KEY idx_ticket (ticket_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
    ");
}

function tc_file_kind($name) {
    $ext = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));
    if (in_array($ext, TC_IMAGE_EXT, true)) return 'image';
    if ($ext === 'pdf') return 'pdf';
    if (in_array($ext, ['doc', 'docx'], true)) return 'word';
    if (in_array($ext, ['xls', 'xlsx', 'csv'], true)) return 'excel';
    if (in_array($ext, ['ppt', 'pptx'], true)) return 'powerpoint';
    if ($ext === 'zip') return 'zip';
    return 'file';
}

// [message_id => [ {name, url, kind, size}, ... ]]   ($prefix = path mula sa page papunta sa ITSM/)
function tc_files_for(mysqli $conn, array $ids, $prefix = '../') {
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) return [];
    $in = implode(',', $ids);                    // puro int, ligtas
    $res = $conn->query("SELECT file_id, message_id, file_name, file_path, size FROM ticket_message_files WHERE message_id IN ($in) ORDER BY file_id");
    $out = [];
    while ($f = $res->fetch_assoc()) {
        $out[(int) $f['message_id']][] = [
            'id'   => (int) $f['file_id'],
            'name' => (string) $f['file_name'],
            'url'  => $prefix . ltrim((string) $f['file_path'], '/'),
            'kind' => tc_file_kind($f['file_name']),
            'size' => (int) $f['size'],
        ];
    }
    return $out;
}

// Maikling impormasyon ng mga mensaheng sinagot: [message_id => {id, sender_id, name, text, files}]
function tc_replies_for(mysqli $conn, array $ids) {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return [];
    $in = implode(',', $ids);
    $res = $conn->query("
        SELECT m.message_id, m.sender_id, m.message, u.fullname,
               (SELECT COUNT(*) FROM ticket_message_files f WHERE f.message_id = m.message_id) AS files
        FROM ticket_messages m LEFT JOIN user_tb u ON u.user_id = m.sender_id
        WHERE m.message_id IN ($in)
    ");
    $out = [];
    while ($r = $res->fetch_assoc()) {
        $text = trim(preg_replace('/\s+/', ' ', (string) $r['message']));
        $out[(int) $r['message_id']] = [
            'id'        => (int) $r['message_id'],
            'sender_id' => (int) $r['sender_id'],
            'name'      => (string) ($r['fullname'] ?: 'IT Support'),
            'text'      => mb_strlen($text) > 120 ? mb_substr($text, 0, 120) . '…' : $text,
            'files'     => (int) $r['files'],
        ];
    }
    return $out;
}

// Ayusin ang $_FILES['files'] bilang listahan ng {name, tmp, size, error}
function tc_upload_list($files) {
    $list = [];
    if (empty($files['name']) || !is_array($files['name'])) return $list;
    foreach ($files['name'] as $i => $name) {
        if ($files['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
        $list[] = ['name' => (string) $name, 'tmp' => $files['tmp_name'][$i], 'size' => (int) $files['size'][$i], 'error' => $files['error'][$i]];
    }
    return $list;
}

// Mga error bago mag-save ([] kapag ok lahat)
function tc_check_uploads($files) {
    $list = tc_upload_list($files);
    if (count($list) > TC_MAX_FILES) return ['You can send up to ' . TC_MAX_FILES . ' files at a time.'];
    $errors = [];
    foreach ($list as $f) {
        $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
        if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp'])) {
            $errors[] = '"' . $f['name'] . '" could not be uploaded. It may be too large.';
        } elseif (!in_array($ext, TC_ALLOWED, true)) {
            $errors[] = '"' . $f['name'] . '" is not an allowed file type.';
        } elseif ($f['size'] > TC_MAX_SIZE) {
            $errors[] = '"' . $f['name'] . '" is larger than 10 MB.';
        } elseif (in_array($ext, TC_IMAGE_EXT, true) && @getimagesize($f['tmp']) === false) {
            $errors[] = '"' . $f['name'] . '" is not a valid image.';
        }
    }
    return $errors;
}

// I-save ang mga file ng mensahe. Ibinabalik ang mga path na na-save (para mabura kapag pumalya).
function tc_save_uploads(mysqli $conn, int $ticket_id, int $message_id, $files) {
    $list = tc_upload_list($files);
    if (!$list) return [];
    $dir = __DIR__ . '/../../uploads/ticket_chat/';
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : null;
    $st = $conn->prepare('INSERT INTO ticket_message_files (message_id, ticket_id, file_name, file_path, mime, size) VALUES (?, ?, ?, ?, ?, ?)');
    $saved = [];
    foreach ($list as $f) {
        $ext  = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
        $new  = $ticket_id . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (!move_uploaded_file($f['tmp'], $dir . $new)) {
            foreach ($saved as $p) @unlink($p);       // walang maiiwang kalahati
            throw new RuntimeException('Could not save "' . $f['name'] . '". Please try again.');
        }
        $saved[] = $dir . $new;
        $name = mb_substr(basename($f['name']), 0, 200);
        $path = 'uploads/ticket_chat/' . $new;
        $mime = $finfo ? (string) finfo_file($finfo, $dir . $new) : '';
        $size = $f['size'];
        $st->bind_param('iisssi', $message_id, $ticket_id, $name, $path, $mime, $size);
        $st->execute();
    }
    $st->close();
    return $saved;
}
