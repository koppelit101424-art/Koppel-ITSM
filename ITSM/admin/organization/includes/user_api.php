<?php
/*
 * ============================================================================
 *  USERS - AJAX
 * ============================================================================
 *  ANO ITO : Lahat ng ginagawa sa Users page, sa pop-up (walang lipat ng page):
 *              user_get          GET  id                 -> detalye (walang password)
 *              user_check_empid  GET  emp_id, id         -> may gumagamit na ba ng Emp ID
 *              user_save         POST id ('' = bago), emp_id, fullname, position,
 *                                     email, department, company, area, user_type,
 *                                     date_hired, date_resigned, password (bago lang),
 *                                     extra_positions / extra_departments (JSON [..];
 *                                     bagong position ay puwede: idinadagdag sa listahan;
 *                                     para sa permissions lang -> perm_user_role_tb /
 *                                     perm_user_dept_tb)
 *              user_password     POST id, password, confirm
 *              user_status       POST id, active (1 | 0)
 *              user_delete       POST id
 *              user_bulk         POST do (enable | disable | delete), ids[]
 *                                     -> bawat isa; ang hindi puwede ay nilalaktawan
 *                                        at sinasabi kung bakit (skipped)
 *
 *            Patakaran (kapag naka-OFF ang Organization sa Permissions, gaya ng dati):
 *              Tingnan / Add   -> lahat ng nasa Admin portal
 *              Edit / Password / Enable-Disable / Delete -> admin lang
 *            Mga harang:
 *              - Hindi puwedeng i-disable / i-delete ang sariling account, o
 *                tanggalin ang sariling pagka-admin
 *              - Hindi puwedeng mawalan ng aktibong admin
 *              - Delete: bawal kapag may history (issuance, tickets, requests,
 *                desktop) -> i-disable na lang; ang issuance ay kusang mabubura
 *                ng database kapag na-delete ang user (ON DELETE CASCADE)
 *
 *  GAMIT   : Nakarehistro sa $ajax_endpoints ng admin/index.php.
 *            Tinatawag ng assets/js/users.js.
 *
 *  DATA    : user_tb (+ user_data.php), perm_rule_tb / perm_user_role_tb
 *            (nililinis kapag na-delete ang user)
 *
 *  OUTPUT  : JSON { success, message?, errors?: {field: msg}, row?, ... }
 * ============================================================================
 */
if (!isset($conn)) {
    include __DIR__ . '/../../../includes/db.php';
}
require_once __DIR__ . '/../../../shared/helpers/permissions.php';
require_once __DIR__ . '/user_data.php';                     // kasama ang shared/helpers/text_utf8.php
require_once __DIR__ . '/../../../shared/helpers/integrations.php';   // v3.00: Database credentials + Active Directory (admin lang)
mysqli_report(MYSQLI_REPORT_OFF);

$json = static function (int $code, array $data) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(itsm_utf8_deep($data), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);   // ñ / é: hindi "�"
    exit;
};
$action  = (string) ($_GET['ajax'] ?? '');
$me      = (int) ($_SESSION['user_id'] ?? 0);
$isAdmin = ($_SESSION['user_type'] ?? '') === 'admin';
$isPost  = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

perm_require($conn, 'users.view', true);

$load = static function (int $id) use ($conn): ?array {
    $st = $conn->prepare('SELECT user_id, emp_id, fullname, position, email, department, company, area, user_type,
                                 date_hired, date_resigned, created_at, is_active FROM user_tb WHERE user_id = ?');
    $st->bind_param('i', $id);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$r) return null;
    $x = user_extras($conn, $id)[$id] ?? [];                           // dagdag na positions / departments
    $r['extra_pos']  = $x['pos'] ?? [];
    $r['extra_dept'] = $x['dept'] ?? [];
    return itsm_utf8_deep($r);
};
/* Bilang ng aktibong admin (maliban sa isang user) */
$otherAdmins = static function (int $exceptId) use ($conn): int {
    $st = $conn->prepare("SELECT COUNT(*) FROM user_tb WHERE user_type = 'admin' AND is_active = 1 AND user_id <> ?");
    $st->bind_param('i', $exceptId);
    $st->execute();
    $n = (int) $st->get_result()->fetch_row()[0];
    $st->close();
    return $n;
};
// v3.00: ibang aktibong admin na WALANG AD at WALANG database check (pang-emergency kapag down ang AD / DB)
$plainAdmins = static function (int $exceptId) use ($conn): int {
    integ_schema($conn);
    $r = $conn->query("SELECT COUNT(*) FROM user_tb t LEFT JOIN user_integration_tb i ON i.user_id = t.user_id
                       WHERE t.is_active = 1 AND t.user_type = 'admin' AND t.user_id <> " . (int) $exceptId . " AND COALESCE(i.ad_on, 0) = 0 AND COALESCE(i.dbms_on, 0) = 0");
    return $r ? (int) $r->fetch_row()[0] : 1;
};
$isPlainAdmin = static function (array $u) use ($conn): bool {
    $ig = integ_user($conn, (int) $u['user_id']);
    return $u['user_type'] === 'admin' && (int) $u['is_active'] === 1 && !(int) $ig['ad_on'] && !(int) $ig['dbms_on'];
};
$showActions = $isAdmin || perm_is_enforced($conn, 'users.edit') || perm_is_enforced($conn, 'users.delete') || perm_is_enforced($conn, 'users.password');
$label = static fn(array $u) => '"' . trim((string) $u['fullname']) . '"' . ($u['emp_id'] !== '' ? ' (' . $u['emp_id'] . ')' : '');

// ============================================================================
//  DETALYE
// ============================================================================
if ($action === 'user_get') {
    $u = $load((int) ($_GET['id'] ?? 0));
    if (!$u) $json(404, ['success' => false, 'message' => 'This user no longer exists.']);
    $u['date_hired']    = user_ymd($u['date_hired']);
    $u['date_resigned'] = user_ymd($u['date_resigned']);
    $u['created_at']    = user_ymd($u['created_at']);
    $u['type_label']    = user_types()[strtolower((string) $u['user_type'])] ?? $u['user_type'];
    $u['history']       = user_history($conn, (int) $u['user_id']);
    $u['is_me']         = (int) $u['user_id'] === $me;
    $u['extra_positions']   = $u['extra_pos'];
    $u['extra_departments'] = $u['extra_dept'];
    if ($isAdmin) {                                                  // Database / AD (walang password)
        $u['integration'] = integ_user_public($conn, (int) $u['user_id']);
        $u['integ_state'] = ['ad' => integ_ad_state($conn), 'dbms' => integ_dbms_state($conn)];
    }
    $json(200, ['success' => true, 'user' => $u]);
}

// ============================================================================
//  EMP ID: may gumagamit na ba?
// ============================================================================
if ($action === 'user_check_empid') {
    $emp = trim((string) ($_GET['emp_id'] ?? ''));
    $id  = (int) ($_GET['id'] ?? 0);
    if ($emp === '') $json(200, ['success' => true, 'taken' => false]);
    $st = $conn->prepare('SELECT user_id, fullname FROM user_tb WHERE TRIM(emp_id) = ? AND user_id <> ? LIMIT 1');
    $emp = itsm_db_text($conn, $emp);
    $st->bind_param('si', $emp, $id);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    $json(200, ['success' => true, 'taken' => (bool) $r, 'by' => $r ? trim((string) $r['fullname']) : '']);
}

if (!$isPost) $json(405, ['success' => false, 'message' => 'Invalid request.']);
$id = (int) ($_POST['id'] ?? 0);

// ============================================================================
//  ADD / EDIT
// ============================================================================
if ($action === 'user_save') {
    $isNew = $id <= 0;
    perm_require($conn, $isNew ? 'users.create' : 'users.edit', $isNew ? true : $isAdmin);
    $old = $isNew ? null : $load($id);
    if (!$isNew && !$old) $json(404, ['success' => false, 'message' => 'This user no longer exists.']);

    $in = static fn(string $k, int $max) => mb_substr(preg_replace('/\s+/u', ' ', trim((string) ($_POST[$k] ?? ''))), 0, $max);
    $f = [
        'emp_id' => $in('emp_id', 50), 'fullname' => $in('fullname', 150), 'position' => $in('position', 100),
        'email' => $in('email', 150), 'department' => $in('department', 100), 'company' => $in('company', 50),
        'area' => $in('area', 150), 'user_type' => strtolower($in('user_type', 30)),
        'date_hired' => $in('date_hired', 10), 'date_resigned' => $in('date_resigned', 10),
    ];
    $err = [];
    if ($f['emp_id'] === '')   $err['emp_id'] = 'Enter the employee ID.';
    if ($f['fullname'] === '') $err['fullname'] = 'Enter the full name.';
    if ($f['position'] === '') $err['position'] = 'Enter the position.';
    if ($f['department'] === '') $err['department'] = 'Enter the department.';
    if ($f['company'] === '')  $err['company'] = 'Choose the company.';
    if ($f['email'] !== '' && !filter_var($f['email'], FILTER_VALIDATE_EMAIL)) $err['email'] = 'Enter a valid email address (e.g., name@koppel.ph).';
    if (!isset(user_types()[$f['user_type']])) $err['user_type'] = 'Choose a user type.';
    foreach (['date_hired', 'date_resigned'] as $d) {
        if ($f[$d] !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f[$d]) || !strtotime($f[$d]))) $err[$d] = 'Enter a valid date.';
    }
    if ($f['date_hired'] !== '' && $f['date_resigned'] !== '' && $f['date_resigned'] < $f['date_hired']) $err['date_resigned'] = 'The resignation date is before the hire date.';
    if ($f['emp_id'] !== '' && !isset($err['emp_id'])) {
        $st = $conn->prepare('SELECT fullname FROM user_tb WHERE TRIM(emp_id) = ? AND user_id <> ? LIMIT 1');
        $empDb = itsm_db_text($conn, $f['emp_id']);
        $st->bind_param('si', $empDb, $id);
        $st->execute();
        $dup = $st->get_result()->fetch_row();
        $st->close();
        if ($dup) $err['emp_id'] = 'This employee ID is already used by ' . trim((string) itsm_utf8($dup[0])) . '.';
    }
    // Hindi puwedeng tanggalin ang sariling pagka-admin, o mawalan ng admin
    if (!$isNew && $old['user_type'] === 'admin' && $f['user_type'] !== 'admin') {
        if ($id === $me) $err['user_type'] = 'You cannot remove your own admin access.';
        elseif ((int) $old['is_active'] === 1 && $otherAdmins($id) === 0) $err['user_type'] = 'This is the only active admin. Make someone else an admin first.';
        elseif ($isPlainAdmin($old) && $plainAdmins($id) === 0) $err['user_type'] = 'This is the only admin without Active Directory and database checks. Keep one, so someone can still sign in if they are down.';
    }
    // Admin lang ang puwedeng gumawa / mag-angat sa admin
    if ($f['user_type'] === 'admin' && !$isAdmin && ($isNew || $old['user_type'] !== 'admin')) $err['user_type'] = 'Only an admin can give admin access.';
    // Dagdag na positions / departments (permissions lang): kilalang pangalan lang
    $extras = null;
    if (isset($_POST['extra_positions']) || isset($_POST['extra_departments'])) {
        $lists = user_lists($conn);
        $extras = [];
        $newPos = [];
        foreach (['extra_positions' => ['position', $f['position']], 'extra_departments' => ['department', $f['department']]] as $k => [$col, $primary]) {
            $known = [];
            foreach ($lists[$col] as $v) $known[mb_strtolower($v)] = $v;
            $want = json_decode((string) ($_POST[$k] ?? '[]'), true);
            $clean = [];
            $bad = [];
            foreach (is_array($want) ? $want : [] as $v) {
                if (!is_string($v) || trim($v) === '') continue;
                $lk = mb_strtolower(trim($v));
                if ($lk === mb_strtolower(trim($primary))) continue;                 // ang nasa account ay kasama na
                if (isset($known[$lk])) $clean[$lk] = $known[$lk];
                elseif (mb_strlen(trim($v)) <= 100 && !perm_is_blank_name($v)) {
                    $clean[$lk] = preg_replace('/\s+/u', ' ', trim($v));             // bagong position / department (idaragdag sa listahan)
                    $newPos[] = [$col, $clean[$lk]];
                } else $bad[] = trim($v);
            }
            if ($bad) $err[$k] = 'Not found: ' . implode(', ', array_slice($bad, 0, 3)) . '. Pick from the list (or add it first in Administration › Permissions).';
            if (count($clean) > 20) $err[$k] = 'Up to 20 only.';
            $extras[$col] = array_values($clean);
        }
    }
    $pw = (string) ($_POST['password'] ?? '');
    if ($isNew && $pw !== '' && strlen($pw) < 6) $err['password'] = 'Use at least 6 characters, or leave it blank to make one.';
    // v3.00: Database credentials + Active Directory (admin lang). Sinusubok sa DB / AD; mali = hindi mase-save.
    $integ = null;
    if ($isAdmin && isset($_POST['integ']) && !$err) {
        [$ie, $integ] = integ_form_validate($conn, $isNew ? 0 : $id, $isNew,
            ['emp_id' => $f['emp_id'], 'email' => $f['email'], 'user_type' => $f['user_type'], 'is_active' => $isNew ? 1 : (int) $old['is_active']],
            $isNew ? $pw : '', $_POST);
        $err += $ie;
    }
    if ($err) $json(422, ['success' => false, 'message' => 'Please check the highlighted fields.', 'errors' => $err]);

    // Ise-save: kapag latin1 ang koneksyon, ipadala bilang latin1 (para "ñ" at hindi "Ã±")
    $f = array_map(static fn($v) => itsm_db_text($conn, $v), $f);
    $hired    = $f['date_hired'] !== '' ? $f['date_hired'] . ' 00:00:00' : null;
    $resigned = $f['date_resigned'] !== '' ? $f['date_resigned'] : null;
    $madePw = '';
    // v3.00: may Database account -> MySQL password ang gamit sa sign-in; ang ITSM password ay random (hindi magagamit, hindi ipinapakita)
    if ($isNew && $integ !== null && !empty($integ['dbms_on'])) $pw = bin2hex(random_bytes(24));
    if ($isNew) {
        if ($pw === '') {                                              // gumawa ng pansamantalang password
            $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
            for ($i = 0; $i < 10; $i++) $madePw .= $chars[random_int(0, strlen($chars) - 1)];
            $pw = $madePw;
        }
        $hash = password_hash($pw, PASSWORD_DEFAULT);
        $st = $conn->prepare('INSERT INTO user_tb (emp_id, fullname, position, email, department, company, area, user_type, password,
                                                   date_hired, date_resigned, is_active, created_at)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, COALESCE(?, CURRENT_TIMESTAMP), ?, 1, NOW())');
        $st->bind_param('sssssssssss', $f['emp_id'], $f['fullname'], $f['position'], $f['email'], $f['department'], $f['company'],
                        $f['area'], $f['user_type'], $hash, $hired, $resigned);
    } else {
        // date_hired: bagong petsa, o ang dati (ON UPDATE CURRENT_TIMESTAMP ang column)
        $st = $conn->prepare('UPDATE user_tb SET emp_id = ?, fullname = ?, position = ?, email = ?, department = ?, company = ?, area = ?,
                                                 user_type = ?, date_hired = COALESCE(?, date_hired), date_resigned = ? WHERE user_id = ?');
        $st->bind_param('ssssssssssi', $f['emp_id'], $f['fullname'], $f['position'], $f['email'], $f['department'], $f['company'],
                        $f['area'], $f['user_type'], $hired, $resigned, $id);
    }
    if (!$st || !$st->execute()) {
        if (function_exists('log_system')) log_system('error', 'user_save', 'Saving a user failed: ' . ($st ? $st->error : $conn->error), [], 'organization');
        $json(500, ['success' => false, 'message' => 'Could not save the user. Nothing was changed. Please try again.']);
    }
    if ($isNew) $id = (int) $conn->insert_id;
    $st->close();
    if ($integ !== null) integ_form_store($conn, $id, $integ, $me);
    // Add user: "Ask for a new password at first sign-in" (hindi kapag AD lang ang password; sa Windows iyon papalitan)
    $mustPw = false;
    if ($isNew && !empty($_POST['must_change_pw']) && $_POST['must_change_pw'] !== '0') {
        require_once __DIR__ . '/../../../shared/auth/login_flow.php';
        $igNow = integ_user($conn, $id);
        if ((int) $igNow['dbms_on'] === 1 || (int) $igNow['ad_on'] !== 1) { lf_pw_require($conn, $id, $me); $mustPw = true; }
    }
    // I-save ang dagdag na positions / departments (pinapalitan lahat)
    if ($extras !== null && perm_schema($conn)) {
        // Bagong position na dagdag lang (wala pang user na may ganito sa account): ilista sa Permissions
        foreach ($newPos ?? [] as [$npScope, $np]) {
            $npDb = itsm_db_text($conn, $np);
            $x = $conn->prepare('INSERT IGNORE INTO perm_subject_tb (scope, name, created_by) VALUES (?, ?, ?)');
            if ($x) { $x->bind_param('ssi', $npScope, $npDb, $me); $x->execute(); $x->close(); }
        }
        foreach (['position' => ['perm_user_role_tb', 'role_name'], 'department' => ['perm_user_dept_tb', 'dept_name']] as $col => [$tbl, $nameCol]) {
            $d = $conn->prepare("DELETE FROM `$tbl` WHERE user_id = ?");
            if ($d) { $d->bind_param('i', $id); $d->execute(); $d->close(); }
            $ins = $conn->prepare("INSERT INTO `$tbl` (user_id, `$nameCol`, created_by) VALUES (?, ?, ?)");
            foreach ($extras[$col] as $n) {
                $nDb = itsm_db_text($conn, $n);
                if ($ins) { $ins->bind_param('isi', $id, $nDb, $me); $ins->execute(); }
            }
            if ($ins) $ins->close();
        }
    }
    $u = $load($id);
    if (function_exists('log_activity')) {
        log_activity($isNew ? 'add' : 'edit', 'organization', ($isNew ? 'added the user ' : 'updated the user ') . $label($u) . ($madePw !== '' ? ' with a generated password' : '') . ($mustPw ? ' (must set a new password at first sign-in)' : ''), ['user_id' => $id]);
    }
    $json(200, ['success' => true, 'id' => $id, 'is_new' => $isNew, 'row' => user_row_html($u, $showActions),
                'password' => $madePw,                                // isang beses lang ipinapakita
                'must_change_pw' => $mustPw,
                'message' => 'User ' . $label($u) . ($isNew ? ' added.' : ' updated.') . ($mustPw ? ' They will set their own password at first sign-in.' : '')]);
}

// ============================================================================
//  PALIT PASSWORD
// ============================================================================
if ($action === 'user_password') {
    perm_require($conn, 'users.password', $isAdmin);
    $u = $load($id);
    if (!$u) $json(404, ['success' => false, 'message' => 'This user no longer exists.']);
    $pw = (string) ($_POST['password'] ?? '');
    $cf = (string) ($_POST['confirm'] ?? '');
    $err = [];
    if (strlen($pw) < 6) $err['password'] = 'Use at least 6 characters.';
    elseif ($pw !== $cf) $err['confirm'] = 'The two passwords do not match.';
    if ($err) $json(422, ['success' => false, 'message' => 'Please check the highlighted fields.', 'errors' => $err]);
    $hash = password_hash($pw, PASSWORD_DEFAULT);
    $st = $conn->prepare('UPDATE user_tb SET password = ?, reset_token = NULL, reset_token_expiry = NULL, date_hired = date_hired WHERE user_id = ?');
    if (!$st || !$st->bind_param('si', $hash, $id) || !$st->execute()) $json(500, ['success' => false, 'message' => 'Could not change the password. Please try again.']);
    $st->close();
    // "Ask for a new password at next sign-in" (hindi para sa sarili, at hindi kapag AD lang ang password)
    $mustPw = false;
    if (!empty($_POST['must_change_pw']) && $_POST['must_change_pw'] !== '0' && $id !== $me) {
        require_once __DIR__ . '/../../../shared/auth/login_flow.php';
        $igNow = integ_user($conn, $id);
        if ((int) $igNow['dbms_on'] === 1 || (int) $igNow['ad_on'] !== 1) { lf_pw_require($conn, $id, $me); $mustPw = true; }
    }
    if (function_exists('log_activity')) log_activity('edit', 'organization', 'changed the password of the user ' . $label($u) . ($mustPw ? ' (must set a new password at next sign-in)' : ''), ['user_id' => $id]);
    // v3.00: may Database account -> MySQL password ang gamit sa sign-in, hindi ito
    $ig = integ_user($conn, $id);
    $dbNote = (int) $ig['dbms_on'] === 1 ? ' Note: this user signs in with their MySQL password, so this ITSM password is only used if the database account is turned off.' : '';
    $json(200, ['success' => true, 'message' => 'Password of ' . trim((string) $u['fullname']) . ' changed.' . ($mustPw ? ' They will choose their own at next sign-in.' : '') . $dbNote]);
}

// ============================================================================
//  ENABLE / DISABLE
// ============================================================================
if ($action === 'user_status') {
    perm_require($conn, 'users.edit', $isAdmin);
    $u = $load($id);
    if (!$u) $json(404, ['success' => false, 'message' => 'This user no longer exists.']);
    $on = ($_POST['active'] ?? '') === '1' ? 1 : 0;
    if (!$on && $id === $me) $json(409, ['success' => false, 'message' => 'You cannot disable your own account.']);
    if (!$on && $u['user_type'] === 'admin' && $otherAdmins($id) === 0) $json(409, ['success' => false, 'message' => 'This is the only active admin, so it cannot be disabled.']);
    if (!$on && $isPlainAdmin($u) && $plainAdmins($id) === 0) $json(409, ['success' => false, 'message' => 'This is the only admin without Active Directory and database checks, so it cannot be disabled.']);
    $st = $conn->prepare('UPDATE user_tb SET is_active = ?, date_hired = date_hired WHERE user_id = ?');
    if (!$st || !$st->bind_param('ii', $on, $id) || !$st->execute()) $json(500, ['success' => false, 'message' => 'Could not change the status. Please try again.']);
    $st->close();
    $u = $load($id);
    if (function_exists('log_activity')) log_activity('edit', 'organization', ($on ? 'enabled' : 'disabled') . ' the account of the user ' . $label($u), ['user_id' => $id], $on ? 'info' : 'warning');
    $json(200, ['success' => true, 'row' => user_row_html($u, $showActions),
                'message' => trim((string) $u['fullname']) . ($on ? ' can log in again.' : ' can no longer log in.')]);
}

// ============================================================================
//  DELETE
// ============================================================================
if ($action === 'user_delete') {
    perm_require($conn, 'users.delete', $isAdmin);
    $u = $load($id);
    if (!$u) $json(404, ['success' => false, 'message' => 'This user no longer exists.']);
    if ($id === $me) $json(409, ['success' => false, 'message' => 'You cannot delete your own account.']);
    if ($u['user_type'] === 'admin' && (int) $u['is_active'] === 1 && $otherAdmins($id) === 0) $json(409, ['success' => false, 'message' => 'This is the only active admin, so it cannot be deleted.']);
    $hist = user_history($conn, $id);
    if ($hist) {
        $parts = [];
        foreach ($hist as $what => $n) $parts[] = $n . ' ' . $what;
        $json(409, ['success' => false, 'history' => $hist,
                    'message' => trim((string) $u['fullname']) . ' has ' . implode(', ', $parts) . '. Deleting would remove or break that history, so disable the account instead.']);
    }
    $conn->begin_transaction();
    $ok = true;
    $uid = (string) $id;
    foreach (["DELETE FROM perm_rule_tb WHERE scope = 'user' AND scope_key = ?", 'DELETE FROM perm_user_role_tb WHERE user_id = ?', 'DELETE FROM perm_user_dept_tb WHERE user_id = ?'] as $sql) {
        $st = $conn->prepare($sql);
        if ($st) { $st->bind_param('s', $uid); $ok = $ok && $st->execute(); $st->close(); }      // walang table pa = ok lang
    }
    $vk = 'perm_viewas_' . $id;
    $st = $conn->prepare('DELETE FROM system_settings WHERE setting_key = ?');
    if ($st) { $st->bind_param('s', $vk); $st->execute(); $st->close(); }
    $st = $conn->prepare('DELETE FROM user_tb WHERE user_id = ?');
    $ok = $ok && $st && $st->bind_param('i', $id) && $st->execute();
    if (!$ok || !$conn->commit()) {
        $conn->rollback();
        $json(500, ['success' => false, 'message' => 'Could not delete the user. Nothing was changed.']);
    }
    if (function_exists('log_activity')) log_activity('delete', 'organization', 'deleted the user ' . $label($u), ['user_id' => $id], 'warning');
    $json(200, ['success' => true, 'message' => 'User ' . $label($u) . ' deleted.']);
}

// ============================================================================
//  BULK: Enable / Disable / Delete ng mga napili
// ============================================================================
if ($action === 'user_bulk') {
    $do  = (string) ($_POST['do'] ?? '');
    $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])), static fn($x) => $x > 0)));
    if (!in_array($do, ['enable', 'disable', 'delete'], true) || !$ids) $json(400, ['success' => false, 'message' => 'Nothing to do.']);
    if (count($ids) > 500) $json(422, ['success' => false, 'message' => 'Select up to 500 users at a time.']);
    perm_require($conn, $do === 'delete' ? 'users.delete' : 'users.edit', $isAdmin);

    $done = $skipped = $rows = $deleted = [];
    foreach ($ids as $uid) {
        $u = $load($uid);
        if (!$u) continue;
        $name = trim((string) $u['fullname']);
        $active = (int) $u['is_active'] === 1;
        if ($do === 'enable') {
            if ($active) { $done[] = $uid; continue; }
            $st = $conn->prepare('UPDATE user_tb SET is_active = 1, date_hired = date_hired WHERE user_id = ?');
        } elseif ($do === 'disable') {
            if (!$active) { $done[] = $uid; continue; }
            if ($uid === $me) { $skipped[] = ['id' => $uid, 'name' => $name, 'reason' => 'your own account']; continue; }
            if ($u['user_type'] === 'admin' && $otherAdmins($uid) === 0) { $skipped[] = ['id' => $uid, 'name' => $name, 'reason' => 'the only active admin']; continue; }
            if ($isPlainAdmin($u) && $plainAdmins($uid) === 0) { $skipped[] = ['id' => $uid, 'name' => $name, 'reason' => 'the only admin without AD and database checks']; continue; }
            $st = $conn->prepare('UPDATE user_tb SET is_active = 0, date_hired = date_hired WHERE user_id = ?');
        } else {
            if ($uid === $me) { $skipped[] = ['id' => $uid, 'name' => $name, 'reason' => 'your own account']; continue; }
            if ($u['user_type'] === 'admin' && $active && $otherAdmins($uid) === 0) { $skipped[] = ['id' => $uid, 'name' => $name, 'reason' => 'the only active admin']; continue; }
            if ($isPlainAdmin($u) && $plainAdmins($uid) === 0) { $skipped[] = ['id' => $uid, 'name' => $name, 'reason' => 'the only admin without AD and database checks']; continue; }
            $hist = user_history($conn, $uid);
            if ($hist) {
                $parts = [];
                foreach ($hist as $what => $n) $parts[] = $n . ' ' . $what;
                $skipped[] = ['id' => $uid, 'name' => $name, 'reason' => 'has ' . implode(', ', array_slice($parts, 0, 3)) . ' (disable instead)'];
                continue;
            }
            $key = (string) $uid;
            foreach (["DELETE FROM perm_rule_tb WHERE scope = 'user' AND scope_key = ?", 'DELETE FROM perm_user_role_tb WHERE user_id = ?', 'DELETE FROM perm_user_dept_tb WHERE user_id = ?'] as $sql) {
                $x = $conn->prepare($sql);
                if ($x) { $x->bind_param('s', $key); $x->execute(); $x->close(); }
            }
            $st = $conn->prepare('DELETE FROM user_tb WHERE user_id = ?');
        }
        if (!$st || !$st->bind_param('i', $uid) || !$st->execute()) { $skipped[] = ['id' => $uid, 'name' => $name, 'reason' => 'could not be saved']; continue; }
        $st->close();
        $done[] = $uid;
        if ($do === 'delete') { $deleted[] = $uid; continue; }
        $rows[] = user_row_html($load($uid), $showActions);
    }
    $verb = ['enable' => 'enabled', 'disable' => 'disabled', 'delete' => 'deleted'][$do];
    if (function_exists('log_activity') && $done) {
        log_activity($do === 'delete' ? 'delete' : 'edit', 'organization', $verb . ' ' . count($done) . ' user account(s) at once'
            . ($skipped ? '; skipped ' . count($skipped) . ': ' . implode(', ', array_map(static fn($x) => $x['name'] . ' (' . $x['reason'] . ')', array_slice($skipped, 0, 10))) : ''),
            ['user_ids' => $done], $do === 'enable' ? 'info' : 'warning');
    }
    $json(200, ['success' => true, 'done' => $done, 'skipped' => $skipped, 'rows' => $rows, 'deleted' => $deleted,
                'message' => count($done) . ' user(s) ' . $verb . '.' . ($skipped ? ' ' . count($skipped) . ' skipped.' : '')]);
}

$json(400, ['success' => false, 'message' => 'Invalid request.']);
