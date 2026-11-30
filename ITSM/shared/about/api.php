<?php
/*
 * ============================================================================
 *  ABOUT ITSM - API (AJAX; admin na may Manage settings)
 * ============================================================================
 *  GAMIT   : POST index.php?ajax=about  action=save | delete | users | github
 *  DATA    : lib.php
 *  OUTPUT  : JSON { success, message, items } ; users: { users: [{name, role}] }
 * ============================================================================
 */
if (!isset($conn)) include_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/lib.php';
while (ob_get_level() > 0) ob_end_clean();
$out = static function (array $d, int $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};
$fail = static fn(string $m, int $code = 422, array $errors = []) => $out(['success' => false, 'message' => $m, 'errors' => $errors], $code);
$me = (int) ($_SESSION['user_id'] ?? 0);
if ($me <= 0) $fail('Your session has expired. Please log in again.', 401);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $fail('Invalid request.', 405);
if (!ab_can($conn)) $fail("You don't have permission to do this.", 403);
ab_schema($conn);
$action = (string) ($_POST['action'] ?? '');
$id  = (int) ($_POST['id'] ?? 0);
$txt = static fn(string $k): string => trim(preg_replace('/\s+/u', ' ', (string) ($_POST[$k] ?? '')) ?? '');

if ($action === 'users') {                                             // suggestions ng pangalan (walang email)
    $like = '%' . addcslashes($txt('q'), '%_\\') . '%';
    $s = $conn->prepare("SELECT fullname, position FROM user_tb WHERE is_active = 1 AND fullname LIKE ? ORDER BY fullname LIMIT 8");
    $s->bind_param('s', $like);
    $s->execute();
    $out(['success' => true, 'users' => array_map(static fn($u) => ['name' => trim($u['fullname']), 'role' => trim((string) $u['position'])], $s->get_result()->fetch_all(MYSQLI_ASSOC))]);
}
@set_time_limit(90);
if ($action === 'github') {                                            // silipin ang public profile bago i-save
    session_write_close();                                             // huwag harangan ang ibang request habang naghihintay
    $g = ab_gh_profile($txt('github'));
    if (!$g) $fail('This GitHub username was not found, or GitHub could not be reached.');
    $out(['success' => true, 'gh' => $g]);
}
if ($action === 'save') {
    $name = $txt('name'); $role = $txt('role'); $con = $txt('contribution');
    $bio = mb_substr(trim(str_replace("\r\n", "\n", (string) ($_POST['bio'] ?? ''))), 0, 2001);
    $skills = implode(', ', array_slice(array_unique(array_filter(array_map('trim', explode(',', $txt('skills'))))), 0, 12));
    $github = ltrim(preg_replace('~^(?:https?://)?(?:www\.)?github\.com/~i', '', rtrim($txt('github'), '/')), '@');
    $order = max(0, min(9999, (int) ($_POST['sort_order'] ?? 0)));
    $e = [];
    if ($name === '' || mb_strlen($name) > 100) $e['name'] = 'Enter a name (up to 100 characters).';
    if ($role === '' || mb_strlen($role) > 80)  $e['role'] = 'Enter a role (up to 80 characters).';
    if (mb_strlen($con) > 300)                  $e['contribution'] = 'Contribution is too long (max 300 characters).';
    if (mb_strlen($bio) > 2000)                 $e['bio'] = 'About is too long (max 2,000 characters).';
    if (mb_strlen($skills) > 300)               $e['skills'] = 'Skills are too long (max 300 characters).';
    if ($github !== '' && !ab_gh_ok($github))   $e['github'] = 'Enter a valid GitHub username.';
    $bytes = '';
    if (!empty($_FILES['photo']['name'])) {
        if ($_FILES['photo']['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($_FILES['photo']['tmp_name']) || $_FILES['photo']['size'] > 5242880) $e['photo'] = 'The portrait must be 5 MB or smaller.';
        else $bytes = (string) file_get_contents($_FILES['photo']['tmp_name']);
    }
    if (!$e) {
        $s = $conn->prepare('SELECT 1 FROM about_contributor_tb WHERE name = ? AND contributor_id <> ?');
        $s->bind_param('si', $name, $id);
        $s->execute();
        if ($s->get_result()->num_rows) $e['name'] = 'This contributor is already in the list.';
    }
    if ($e) $fail(reset($e), 422, $e);
    $old = $id ? $conn->query('SELECT photo, github, gh_json FROM about_contributor_tb WHERE contributor_id = ' . $id)->fetch_assoc() : ['photo' => '', 'github' => '', 'gh_json' => null];
    if (!$old) $fail('This contributor was not found.', 404);
    $note = '';
    $gh = $github !== '' ? ab_gh_profile($github) : null;                // sariwang kopya ng public profile
    if (!$gh && $github !== '' && strcasecmp($github, $old['github']) === 0) $gh0 = json_decode((string) $old['gh_json'], true);
    if (empty($_POST['show_repos'])) { if ($gh) $gh['top'] = []; if (!empty($gh0)) { $gh0['top'] = []; $old['gh_json'] = json_encode($gh0, JSON_UNESCAPED_UNICODE); } }
    $ghJson = $gh ? json_encode($gh, JSON_UNESCAPED_UNICODE) : ($github !== '' && strcasecmp($github, $old['github']) === 0 ? $old['gh_json'] : null);
    if ($github !== '' && !$gh) $note = ' GitHub could not be reached, so only the link was saved.';
    $photo = $old['photo'];
    if ($bytes === '' && !empty($_POST['gh_photo']) && $gh && $gh['avatar'] !== '') {
        $bytes = (string) ab_gh_get($gh['avatar'] . (strpos($gh['avatar'], '?') ? '&' : '?') . 's=800');
        if ($bytes === '') $note = ' The GitHub photo could not be downloaded.';
    }
    if ($bytes !== '') {
        $photo = ab_photo($bytes);
        if ($photo === '') $fail('The portrait must be a JPG, PNG or WEBP image.', 422, ['photo' => 'The portrait must be a JPG, PNG or WEBP image.']);
    } elseif (!empty($_POST['no_photo'])) $photo = '';
    if ($id) {
        $s = $conn->prepare('UPDATE about_contributor_tb SET name = ?, role = ?, contribution = ?, sort_order = ?, updated_by = ?, bio = ?, skills = ?, github = ?, gh_json = ?, photo = ? WHERE contributor_id = ?');
        $s->bind_param('sssiisssssi', $name, $role, $con, $order, $me, $bio, $skills, $github, $ghJson, $photo, $id);
    } else {
        if (!$order) $order = 10 + (int) $conn->query('SELECT COALESCE(MAX(sort_order), 0) FROM about_contributor_tb')->fetch_row()[0];
        $s = $conn->prepare('INSERT INTO about_contributor_tb (name, role, contribution, sort_order, updated_by, bio, skills, github, gh_json, photo) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $s->bind_param('sssiisssss', $name, $role, $con, $order, $me, $bio, $skills, $github, $ghJson, $photo);
    }
    if (!$s->execute()) { if ($photo !== $old['photo']) ab_photo_delete($photo); $fail('The contributor could not be saved.', 500); }
    if ($photo !== $old['photo']) ab_photo_delete($old['photo']);
    if (function_exists('log_activity')) log_activity($id ? 'edit' : 'add', 'about', ($id ? 'updated' : 'added') . ' contributor "' . $name . '"');
    $out(['success' => true, 'message' => ($id ? 'Contributor updated.' : 'Contributor added.') . $note, 'items' => ab_list($conn)]);
}
if ($action === 'delete') {
    $s = $conn->prepare('SELECT name, photo FROM about_contributor_tb WHERE contributor_id = ?');
    $s->bind_param('i', $id);
    $s->execute();
    [$name, $pic] = $s->get_result()->fetch_row() ?? [null, ''];
    if ($name === null) $fail('This contributor was not found.', 404);
    $conn->query('DELETE FROM about_contributor_tb WHERE contributor_id = ' . $id);
    ab_photo_delete((string) $pic);
    if (function_exists('log_activity')) log_activity('delete', 'about', 'removed contributor "' . $name . '"', [], 'warning');
    $out(['success' => true, 'message' => 'Contributor removed.', 'items' => ab_list($conn)]);
}
$fail('Invalid request.', 400);
