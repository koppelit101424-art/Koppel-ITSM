<?php
/*
 * ============================================================================
 *  PURCHASING LMR - ATTACHMENTS TAB NG DETAILS POP-UP (shared: user + admin)
 * ============================================================================
 *  ANO ITO : AJAX endpoint ng "Attachments" tab (kapareho ng full page,
 *            view_request.php):
 *              GET  -> lahat ng attachment at PO attachment ng buong LMR
 *              POST -> mag-upload:
 *                        kind=attachment -> kahit sinong nakakakita ng request
 *                        kind=po         -> Purchasing / admin lang
 *            Patakaran (kapareho ng full page): max 10 file bawat upload,
 *            10 MB kabuuan, mga uri sa ibaba. Kung ano lang ang nakikita ng
 *            user sa table (purch_fetch_rows), iyon lang ang ibinabalik.
 *
 *  GAMIT   : Tinatawag ng assets/js/purch_lmr.js, sa pamamagitan ng:
 *              user/ticket/includes/lmr_attachments.php
 *              admin/ticket/includes/lmr_attachments.php
 *            GET  ?id=<request_id>
 *            POST multipart: id, kind (attachment | po), files[]
 *
 *  DATA    : purch_request_attachments  -> ITSM/user/uploads/purchasing/
 *            po_attachment              -> ITSM/user/uploads/po/
 *            Preview: ticket/preview_purch_attachment.php,
 *                     ticket/preview_po_attachment.php
 *
 *  OUTPUT  : JSON { success, message, can_add_po, attachments: [...], po: [...] }
 * ============================================================================
 */

// Bawal buksan nang direkta: dapat dumaan sa placeholder ng user/ o admin/
if (!defined('ITSM_PORTAL') || !isset($conn)) {
    http_response_code(403);
    exit('Forbidden.');
}

mysqli_report(MYSQLI_REPORT_OFF);
require_once __DIR__ . '/purch_table.php';     // purch_viewer(), purch_fetch_rows(), purch_utf8()

header('Content-Type: application/json; charset=utf-8');

$reply = static function (int $code, array $data) {
    http_response_code($code);
    echo json_encode(purch_utf8($data), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

const PURCH_ATT_MAX_FILES = 10;
const PURCH_ATT_MAX_TOTAL = 10 * 1024 * 1024;
const PURCH_ATT_TYPES     = ['jpg', 'jpeg', 'png', 'pdf', 'doc', 'docx', 'csv', 'xls', 'xlsx', 'xlsm', 'xlsb', 'xlt', 'xltx', 'xltm', 'ods'];
$KINDS = [
    'attachment' => ['table' => 'purch_request_attachments', 'dir' => 'purchasing', 'prefix' => 'lmr_', 'preview' => 'ticket/preview_purch_attachment.php'],
    'po'         => ['table' => 'po_attachment',             'dir' => 'po',         'prefix' => 'po_',  'preview' => 'ticket/preview_po_attachment.php'],
];
$uploadRoot = dirname(__DIR__, 2) . '/user/uploads/';

$viewer = purch_viewer($conn);
$id     = (int) ($_REQUEST['id'] ?? 0);
if (!$viewer['user_id'] || $id <= 0) {
    $reply(400, ['success' => false, 'message' => 'Invalid request.']);
}
$self = purch_fetch_rows($conn, $viewer, [$id]);
if (!$self) {
    $reply(404, ['success' => false, 'message' => 'This request was not found, or you do not have access to it.']);
}
$lmrNo = (string) $self[0]['lmr_no'];

/* Lahat ng item ng LMR na nakikita ng user: request_id => item */
$listItems = static function () use ($conn, $viewer, $lmrNo): array {
    $st = $conn->prepare('SELECT request_id FROM purch_request_tb WHERE lmr_no = ?');
    $st->bind_param('s', $lmrNo);
    $st->execute();
    $ids = array_map('intval', array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), 'request_id'));
    $st->close();
    $out = [];
    foreach (purch_fetch_rows($conn, $viewer, $ids) as $r) {
        $out[(int) $r['request_id']] = (string) $r['item'];
    }
    ksort($out);
    return $out;
};

/* Mga attachment ng isang uri (pinakabago muna) */
$listFiles = static function (string $kind, array $items) use ($conn, $KINDS, $uploadRoot): array {
    if (!$items) return [];
    $k   = $KINDS[$kind];
    $in  = implode(',', array_map('intval', array_keys($items)));       // mga int lang
    $res = $conn->query("SELECT attachment_id, request_id, file_name, file_path, date_uploaded
                         FROM {$k['table']} WHERE request_id IN ($in)
                         ORDER BY date_uploaded DESC, attachment_id DESC");
    $nums = array_flip(array_keys($items));                              // request_id -> index (#1, #2, ...)
    $out  = [];
    while ($res && $a = $res->fetch_assoc()) {
        $path = $uploadRoot . $k['dir'] . '/' . basename((string) $a['file_path']);
        $t    = strtotime((string) $a['date_uploaded']);
        $out[] = [
            'id'         => (int) $a['attachment_id'],
            'request_id' => (int) $a['request_id'],
            'item'       => $items[(int) $a['request_id']] ?? '',
            'item_no'    => ($nums[(int) $a['request_id']] ?? 0) + 1,
            'name'       => (string) $a['file_name'],
            'ext'        => strtolower(pathinfo((string) $a['file_name'], PATHINFO_EXTENSION)),
            'size'       => is_file($path) ? filesize($path) : null,           // null = nawawala ang file
            'uploaded'   => $t ? date('M j, Y g:i A', $t) : '',
            'url'        => $k['preview'] . '?attachment_id=' . (int) $a['attachment_id'],
        ];
    }
    return $out;
};

/*
 * LIVE na form (hindi file), may mini preview + viewer (lmr_form_viewer.js):
 *   galing sa IT LMR -> ang IT LMR form (may Download PDF)
 *   bagong LMR (pa_live_form_from) -> ang Purchasing LMR form na may lahat ng pirma at laman (Print)
 */
$liveForm = static function () use ($conn, $self, $lmrNo): ?array {
    if (!purch_can($conn, 'purch.print')) return null;                  // walang Print: walang form
    require_once __DIR__ . '/purch_approval.php';
    $lmrId = (int) ($self[0]['lmr_id'] ?? 0);
    $itNo = pa_it_source($conn, $lmrId);
    $q = rawurlencode(trim($lmrNo));
    if ($itNo === '') {
        if ($lmrId <= 0 || $lmrId < pa_live_form_from($conn)) return null;   // lumang LMR: walang dagdag na card
        return ['it_lmr_no' => '', 'title' => 'LMR form · ' . purch_lmr_label($conn, trim($lmrNo)),
                'view'  => 'ticket/includes/print_purch_request.php?lmr_no=' . $q . '&view=1',
                'print' => 'ticket/includes/print_purch_request.php?lmr_no=' . $q,
                'pdf'   => '', 'pdf_name' => ''];                           // walang PDF: Print / Save as PDF ng browser
    }
    return ['it_lmr_no' => $itNo, 'title' => 'LMR form (from IT LMR ' . $itNo . ')',
            'view'  => 'ticket/includes/print_purch_request.php?lmr_no=' . $q . '&view=1',
            'print' => 'ticket/includes/print_purch_request.php?lmr_no=' . $q,
            'pdf'   => 'ticket/includes/lmr_form.php?id=' . (int) $self[0]['request_id'],
            'pdf_name' => preg_replace('/[^A-Za-z0-9._-]/', '_', purch_lmr_label($conn, trim($lmrNo))) . '_LMR_form.pdf'];
};

$listAll = static function (string $msg = '') use ($listItems, $listFiles, $viewer, $liveForm): array {
    $items = $listItems();
    return ['success' => true, 'message' => $msg, 'can_add_po' => (bool) ($viewer['is_purchasing'] || $viewer['can_attach_po']),
            'form' => $liveForm(),
            'item_count' => count($items),
            'attachments' => $listFiles('attachment', $items), 'po' => $listFiles('po', $items),
            'limits' => ['files' => PURCH_ATT_MAX_FILES, 'total_bytes' => PURCH_ATT_MAX_TOTAL, 'types' => PURCH_ATT_TYPES]];
};

// ============================================================================
//  GET
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $reply(200, $listAll());
}

// ============================================================================
//  POST: upload
// ============================================================================
if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $reply(413, ['success' => false, 'message' => 'The files are too large. The total must not exceed 10 MB.']);
}
$kind = (string) ($_POST['kind'] ?? '');
if (!isset($KINDS[$kind])) {
    $reply(400, ['success' => false, 'message' => 'Invalid request.']);
}
if ($kind === 'po' && !$viewer['can_attach_po']) {
    $reply(403, ['success' => false, 'message' => !empty($viewer['enforced']) ? purch_need_msg('purch.attach_po') : 'Only Purchasing can upload PO attachments.']);
}
if ($kind === 'attachment') {
    purch_need($conn, 'purch.attach');                                   // Permissions: Add attachments
}

// Lahat ng file ay chine-check muna bago mag-save
$files = [];
$total = 0;
foreach ((array) ($_FILES['files']['name'] ?? []) as $i => $name) {
    $err = $_FILES['files']['error'][$i];
    if ($err === UPLOAD_ERR_NO_FILE || $name === '') continue;
    $name = basename((string) $name);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) $reply(422, ['success' => false, 'message' => '"' . $name . '" is too large.']);
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($_FILES['files']['tmp_name'][$i])) $reply(422, ['success' => false, 'message' => 'Upload failed for "' . $name . '". Please try again.']);
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($ext, PURCH_ATT_TYPES, true)) $reply(422, ['success' => false, 'message' => '"' . $name . '" is not an allowed file type.']);
    $total += (int) $_FILES['files']['size'][$i];
    $files[] = ['name' => $name, 'ext' => $ext, 'tmp' => $_FILES['files']['tmp_name'][$i]];
}
if (!$files)                              $reply(422, ['success' => false, 'message' => 'Choose at least one file.']);
if (count($files) > PURCH_ATT_MAX_FILES)  $reply(422, ['success' => false, 'message' => 'You can add a maximum of ' . PURCH_ATT_MAX_FILES . ' files at a time.']);
if ($total > PURCH_ATT_MAX_TOTAL)         $reply(422, ['success' => false, 'message' => 'The total size of the files must not exceed 10 MB.']);

$k   = $KINDS[$kind];
$dir = $uploadRoot . $k['dir'] . '/';
if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
    $reply(500, ['success' => false, 'message' => 'Unable to save files right now. Please try again later.']);
}

$moved = [];
$conn->begin_transaction();
try {
    $st = $conn->prepare("INSERT INTO {$k['table']} (request_id, file_name, file_path) VALUES (?, ?, ?)");
    if (!$st) throw new RuntimeException($conn->error);
    foreach ($files as $i => $f) {
        $newName = uniqid($k['prefix'], true) . '_' . $i . '.' . $f['ext'];
        if (!move_uploaded_file($f['tmp'], $dir . $newName)) throw new RuntimeException('Could not move ' . $f['name']);
        $moved[] = $dir . $newName;
        $dbPath  = 'uploads/' . $k['dir'] . '/' . $newName;
        $st->bind_param('iss', $id, $f['name'], $dbPath);
        if (!$st->execute()) throw new RuntimeException($st->error);
    }
    $st->close();
    if (!$conn->commit()) throw new RuntimeException($conn->error);
} catch (Throwable $e) {
    $conn->rollback();
    foreach ($moved as $p) { @unlink($p); }
    if (function_exists('log_system')) {
        log_system('error', 'purch_upload_' . $kind, 'Upload failed: ' . $e->getMessage(), ['request_id' => $id], 'purchasing');
    }
    $reply(500, ['success' => false, 'message' => 'Could not upload the files. Nothing was saved. Please try again.']);
}

$label = $kind === 'po' ? 'PO attachment' : 'attachment';
if (function_exists('log_activity')) {
    log_activity('upload', 'purchasing', 'added ' . count($files) . ' ' . $label . '(s) to LMR ' . $lmrNo,
                 ['request_id' => $id, 'files' => array_column($files, 'name')]);
}
$reply(200, $listAll(count($files) . ' ' . $label . (count($files) === 1 ? '' : 's') . ' added.'));
