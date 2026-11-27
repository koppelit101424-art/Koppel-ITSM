<?php
/*
 * ============================================================================
 *  CREDENTIALS - AJAX (password, export, import)
 * ============================================================================
 *  ANO ITO : Mga endpoint ng Credentials page. Ang password ay HINDI na
 *            nakasulat sa HTML ng page; dito lang ito kinukuha kapag
 *            pinindot ang 👁 (show) o ⧉ (copy), at itinatala sa User Logs
 *            (pangalan ng system lang, hindi ang password).
 *
 *  GAMIT   : (nakarehistro sa $ajax_endpoints ng admin/index.php)
 *            GET  index.php?ajax=credential_secret&id=5&purpose=view|copy
 *            GET  index.php?ajax=export_credentials[&ids=1,2,3]
 *                 (walang ids = lahat; may ids = ang naka-filter lang)
 *            POST index.php?ajax=import_credentials  (multipart: excel=<.csv>)
 *            GET  index.php?ajax=credential_get&id=5      (Details pop-up)
 *            POST index.php?ajax=credential_save           (Add / Edit pop-up;
 *                 cred_id (wala = bago), system, category, description,
 *                 username, password, recovery_email, url_link, remarks)
 *            POST index.php?ajax=credential_delete  id=5   (admin lang)
 *
 *  DATA    : credential_tb, user_tb
 *
 *  OUTPUT  : credential_secret  -> JSON { success, b64 } (base64 ng eksaktong
 *                                  bytes ng password, para walang masirang
 *                                  letra; binubuo ulit ng JS)
 *            export_credentials -> CSV file (download)
 *            import_credentials -> JSON { success, message }
 *            credential_get     -> JSON { success, cred: {...walang password} }
 *            credential_save    -> JSON { success, message, id, row: "<tr>" }
 *                                  (422: errors { field: mensahe })
 *            credential_delete  -> JSON { success, message, id }
 * ============================================================================
 */
if (!isset($conn)) {
    include __DIR__ . '/../../../includes/db.php';
}
require_once __DIR__ . '/credential_data.php';
require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // perm_require() (Enforce switch ng Credentials)
mysqli_report(MYSQLI_REPORT_OFF);

$json = static function (int $code, array $data) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

$hasCat = cred_schema($conn);
$action = (string) ($_GET['ajax'] ?? '');

// ============================================================================
//  PASSWORD (show / copy)
// ============================================================================
if ($action === 'credential_secret') {
    perm_require($conn, 'creds.reveal');
    $id      = (int) ($_GET['id'] ?? 0);
    $purpose = ($_GET['purpose'] ?? '') === 'copy' ? 'copy' : 'view';
    $st = $conn->prepare('SELECT `system`, password FROM credential_tb WHERE cred_id = ?');
    if (!$st || $id <= 0) $json(400, ['success' => false, 'message' => 'Invalid request.']);
    $st->bind_param('i', $id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$row) $json(404, ['success' => false, 'message' => 'This credential no longer exists.']);

    if (function_exists('log_activity')) {
        log_activity($purpose === 'copy' ? 'copy' : 'view', 'credentials',
            ($purpose === 'copy' ? 'copied' : 'viewed') . ' the password of "' . trim((string) $row['system']) . '"',
            ['cred_id' => $id]);
    }
    $json(200, ['success' => true, 'b64' => base64_encode((string) $row['password'])]);
}

// ============================================================================
//  EXPORT CSV (lahat, o ang naka-filter)
// ============================================================================
if ($action === 'export_credentials') {
    perm_require($conn, 'creds.export');
    $ids = array_values(array_filter(array_map('intval', explode(',', (string) ($_GET['ids'] ?? '')))));
    $sql = cred_select_sql() . ($ids ? ' WHERE c.cred_id IN (' . implode(',', $ids) . ')' : '') . ' ORDER BY c.`system`, c.cred_id';   // mga int lang
    $res = $conn->query($sql);
    if (!$res) {
        if (function_exists('log_system')) log_system('error', 'export_credentials', 'Export failed: ' . $conn->error, [], 'inventory');
        $json(500, ['success' => false, 'message' => 'Could not export. Please try again.']);
    }
    if (function_exists('log_activity')) {
        log_activity('export', 'credentials', 'exported ' . $res->num_rows . ' credential(s) to CSV', ['filtered' => (bool) $ids]);
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="credentials_' . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");   // BOM: tamang letra sa Excel
    // Ayos ng column: kapareho ng dati (para gumana pa rin ang Import), + Category sa dulo
    fputcsv($out, ['ID', 'System', 'Description', 'Username', 'Password', 'Recovery Email', 'URL', 'Date', 'Updated By', 'Category']);
    while ($r = $res->fetch_assoc()) {
        fputcsv($out, [
            $r['cred_id'], $r['system'], $r['description'], $r['username'], $r['password'],
            $r['recovery_email'], trim((string) $r['url_link']),
            ($t = strtotime((string) $r['date_updated'])) ? date('m-d-Y', $t) : '',
            $r['updater_name'] ?? '', $r['category'] ?? '',
        ]);
    }
    fclose($out);
    exit;
}

// ============================================================================
//  IMPORT CSV (kaparehong ayos ng Export)
// ============================================================================
if ($action === 'import_credentials') {
    perm_require($conn, 'creds.import');
    $f = $_FILES['excel'] ?? null;
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        $json(422, ['success' => false, 'message' => 'Choose a CSV file to import.']);
    }
    if (strtolower(pathinfo((string) $f['name'], PATHINFO_EXTENSION)) !== 'csv') {
        $json(422, ['success' => false, 'message' => 'Only .csv files can be imported. In Excel, use File › Save As › CSV.']);
    }
    $handle = fopen($f['tmp_name'], 'r');
    if (!$handle) $json(500, ['success' => false, 'message' => 'Could not read the file.']);

    $cats = cred_categories();
    $me   = (int) ($_SESSION['user_id'] ?? 0);
    $st   = $conn->prepare($hasCat
        ? 'INSERT INTO credential_tb (`system`, description, username, password, recovery_email, url_link, category, date_created, date_updated, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), ?)'
        : 'INSERT INTO credential_tb (`system`, description, username, password, recovery_email, url_link, date_created, date_updated, updated_by) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW(), ?)');
    if (!$st) $json(500, ['success' => false, 'message' => 'Could not import right now.']);

    fgetcsv($handle);   // header
    $inserted = 0;
    $skipped  = 0;
    while (($row = fgetcsv($handle)) !== false) {
        [$system, $desc, $user, $pass, $rec, $url] = array_map(static fn($v) => trim((string) $v), array_slice(array_pad($row, 7, ''), 1, 6));
        if ($system === '') { $skipped++; continue; }
        $cat = trim((string) ($row[9] ?? ''));
        if (!isset($cats[$cat])) $cat = cred_guess_category($system, $desc);
        if ($hasCat) $st->bind_param('sssssssi', $system, $desc, $user, $pass, $rec, $url, $cat, $me);
        else         $st->bind_param('ssssssi', $system, $desc, $user, $pass, $rec, $url, $me);
        $st->execute() ? $inserted++ : $skipped++;
    }
    fclose($handle);
    $st->close();

    if (function_exists('log_activity')) {
        log_activity('import', 'credentials', 'imported ' . $inserted . ' credential(s) from CSV', ['skipped' => $skipped]);
    }
    $json(200, ['success' => true, 'message' => 'Imported ' . $inserted . ' credential' . ($inserted === 1 ? '' : 's')
        . ($skipped ? ' (' . $skipped . ' row' . ($skipped === 1 ? '' : 's') . ' skipped)' : '') . '.']);
}

$isAdmin = ($_SESSION['user_type'] ?? '') === 'admin';

/* Isang credential (para sa pop-up); walang password */
$loadCred = static function (int $id) use ($conn): ?array {
    $st = $conn->prepare(cred_select_sql() . ' WHERE c.cred_id = ?');
    if (!$st) return null;
    $st->bind_param('i', $id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc() ?: null;
    $st->close();
    return $row;
};

// ============================================================================
//  DETAILS (pop-up)
// ============================================================================
if ($action === 'credential_get') {
    perm_require($conn, 'creds.view');
    $r = $loadCred((int) ($_GET['id'] ?? 0));
    if (!$r) $json(404, ['success' => false, 'message' => 'This credential no longer exists.']);
    [$catName, $catIcon, $catTone] = cred_category_info(trim((string) ($r['category'] ?? '')));
    [$href, $linkText] = cred_link((string) $r['url_link']);
    $fmt = static fn($v) => ($t = strtotime((string) $v)) ? date('M j, Y g:i A', $t) : '';
    $json(200, ['success' => true, 'can_edit' => perm_allowed($conn, 'creds.edit', $isAdmin), 'cred' => [
        'id'             => (int) $r['cred_id'],
        'system'         => trim((string) $r['system']),
        'category'       => trim((string) ($r['category'] ?? '')),
        'category_label' => $catName, 'category_icon' => $catIcon, 'category_tone' => $catTone,
        'description'    => trim((string) $r['description']),
        'username'       => trim((string) $r['username']),
        'has_password'   => (string) $r['password'] !== '',
        'recovery_email' => trim((string) $r['recovery_email']),
        'url_link'       => trim((string) $r['url_link']),
        'link_href'      => $href,
        'link_text'      => $linkText,
        'remarks'        => trim((string) ($r['remarks'] ?? '')),
        'updated'        => $fmt($r['date_updated']),
        'created'        => $fmt($r['date_created']),
        'updated_by'     => trim((string) ($r['updater_name'] ?? '')) ?: 'Unknown',
    ]]);
}

// ============================================================================
//  SAVE (Add / Edit pop-up)
// ============================================================================
if ($action === 'credential_save') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') $json(405, ['success' => false, 'message' => 'Invalid request.']);
    $id = (int) ($_POST['cred_id'] ?? 0);
    // Edit: admin lang (dati) o ayon sa permission kapag naka-ON; Add: lahat (dati)
    if ($id > 0) perm_require($conn, 'creds.edit', $isAdmin);
    else         perm_require($conn, 'creds.create');

    $in = static fn(string $k) => trim((string) ($_POST[$k] ?? ''));
    $f = [
        'system' => $in('system'), 'description' => $in('description'), 'username' => $in('username'),
        'password' => (string) ($_POST['password'] ?? ''),            // eksakto (walang trim)
        'recovery_email' => $in('recovery_email'), 'url_link' => $in('url_link'),
        'remarks' => $in('remarks'), 'category' => $in('category'),
    ];
    $errors = [];
    if ($f['system'] === '')            $errors['system']   = 'Enter the system name.';
    elseif (mb_strlen($f['system']) > 150) $errors['system'] = 'Use 150 characters or fewer.';
    if ($f['username'] === '')          $errors['username'] = 'Enter the username.';
    elseif (mb_strlen($f['username']) > 150) $errors['username'] = 'Use 150 characters or fewer.';
    if ($f['password'] === '')          $errors['password'] = 'Enter the password.';
    elseif (strlen($f['password']) > 255) $errors['password'] = 'The password is too long.';
    if (mb_strlen($f['description']) > 255)    $errors['description']    = 'Use 255 characters or fewer.';
    if (mb_strlen($f['recovery_email']) > 150) $errors['recovery_email'] = 'Use 150 characters or fewer.';
    if (mb_strlen($f['remarks']) > 255)        $errors['remarks']        = 'Use 255 characters or fewer.';
    if ($f['category'] !== '' && !isset(cred_categories()[$f['category']])) $f['category'] = '';
    if ($errors) $json(422, ['success' => false, 'message' => 'Please check the highlighted fields.', 'errors' => $errors]);

    $me = (int) ($_SESSION['user_id'] ?? 0);
    if ($id > 0) {
        if (!$loadCred($id)) $json(404, ['success' => false, 'message' => 'This credential no longer exists.']);
        $st = $conn->prepare('UPDATE credential_tb SET `system`=?, description=?, username=?, password=?, recovery_email=?, url_link=?, remarks=?, date_updated=NOW(), updated_by=? WHERE cred_id=?');
        $ok = $st && $st->bind_param('sssssssii', $f['system'], $f['description'], $f['username'], $f['password'], $f['recovery_email'], $f['url_link'], $f['remarks'], $me, $id) && $st->execute();
    } else {
        $st = $conn->prepare('INSERT INTO credential_tb (`system`, description, username, password, recovery_email, url_link, remarks, date_created, date_updated, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), ?)');
        $ok = $st && $st->bind_param('sssssssi', $f['system'], $f['description'], $f['username'], $f['password'], $f['recovery_email'], $f['url_link'], $f['remarks'], $me) && $st->execute();
        if ($ok) $id = (int) $st->insert_id;
    }
    if (!$ok) {
        if (function_exists('log_system')) log_system('error', 'credential_save', 'Saving failed: ' . ($st ? $st->error : $conn->error), ['cred_id' => $id], 'inventory');
        $json(500, ['success' => false, 'message' => 'Could not save. Please try again.']);
    }
    $st->close();
    if ($hasCat) {
        $st = $conn->prepare('UPDATE credential_tb SET category = ? WHERE cred_id = ?');
        if ($st) { $st->bind_param('si', $f['category'], $id); $st->execute(); $st->close(); }
    }
    $isNew = !isset($_POST['cred_id']) || (int) $_POST['cred_id'] <= 0;
    if (function_exists('log_activity')) {
        log_activity($isNew ? 'add' : 'edit', 'credentials', ($isNew ? 'added' : 'updated') . ' the credential "' . $f['system'] . '"', ['cred_id' => $id]);
    }
    $row = $loadCred($id);
    $json(200, ['success' => true, 'id' => $id, 'is_new' => $isNew,
        'message' => 'Credential "' . $f['system'] . '" ' . ($isNew ? 'added.' : 'updated.'),
        'row' => $row ? cred_row_html($row, $isAdmin || perm_is_enforced($conn, 'creds.edit') || perm_is_enforced($conn, 'creds.delete')) : '']);
}

// ============================================================================
//  DELETE (admin lang)
// ============================================================================
if ($action === 'credential_delete') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') $json(405, ['success' => false, 'message' => 'Invalid request.']);
    perm_require($conn, 'creds.delete', $isAdmin);
    $id = (int) ($_POST['id'] ?? 0);
    $r  = $loadCred($id);
    if (!$r) $json(404, ['success' => false, 'message' => 'This credential no longer exists.']);
    $st = $conn->prepare('DELETE FROM credential_tb WHERE cred_id = ?');
    $ok = $st && $st->bind_param('i', $id) && $st->execute();
    if (!$ok) {
        if (function_exists('log_system')) log_system('error', 'credential_delete', 'Delete failed: ' . ($st ? $st->error : $conn->error), ['cred_id' => $id], 'inventory');
        $json(500, ['success' => false, 'message' => 'Could not delete. Please try again.']);
    }
    if (function_exists('log_activity')) {
        log_activity('delete', 'credentials', 'deleted the credential "' . trim((string) $r['system']) . '"', ['cred_id' => $id]);
    }
    $json(200, ['success' => true, 'id' => $id, 'message' => 'Credential "' . trim((string) $r['system']) . '" deleted.']);
}

$json(400, ['success' => false, 'message' => 'Invalid request.']);
