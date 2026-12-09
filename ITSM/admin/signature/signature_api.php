<?php
/*
 * ============================================================================
 *  SIGNATURE API (AJAX)
 * ============================================================================
 *  ANO ITO : Para sa "My Signatures" page. Sariling signature lang ng
 *            naka-login ang nakikita / nababago.
 *  GAMIT   : admin/index.php?ajax=signature_api&action=...
 *              GET  list                 -> { success, items, max }
 *              GET  image&id=5           -> PNG (sariling signature lang)
 *              POST save    {image}      -> data URL na PNG (iginuhit sa page)
 *              POST delete  {id}
 *              POST preset  {id}         -> gawing preset (default) na signature
 *              POST rename  {id, label}  -> pangalan / identifier (blangko = "Signature N")
 *              POST qr                   -> bagong QR para mag-sign sa phone
 *                                           { qr_svg, url, expires_in }
 *  DATA    : shared/helpers/signature.php
 *  OUTPUT  : JSON (maliban sa image)
 * ============================================================================
 */
// User portal (user/index.php) ang tumawag: naka-login na at may $conn na
if (!defined('ITSM_PORTAL') || ITSM_PORTAL === 'admin') {
    include_once __DIR__ . '/../../includes/auth.php';
    include_once __DIR__ . '/../../includes/db.php';
}
require_once __DIR__ . '/../../shared/helpers/signature.php';
require_once __DIR__ . '/../../shared/helpers/realtime.php';

function sg_json(array $d, int $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}

$uid = (int) ($_SESSION['user_id'] ?? 0);
if (!$uid) sg_json(['success' => false, 'message' => 'Your session has expired. Please log in again.'], 401);
sig_schema($conn);
$action = (string) ($_GET['action'] ?? '');
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$in = $isPost ? (json_decode(file_get_contents('php://input'), true) ?: $_POST) : [];
$ok = fn($msg) => sg_json(['success' => true, 'message' => $msg, 'items' => sig_list($conn, $uid), 'max' => SIG_MAX]);

if ($action === 'list') $ok('');

if ($action === 'image') {
    $file = sig_image_path($conn, $uid, (int) ($_GET['id'] ?? 0));
    if (!$file) { http_response_code(404); exit; }
    header('Content-Type: image/png');
    header('Content-Length: ' . filesize($file));
    header('Cache-Control: private, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    readfile($file);
    exit;
}

if (!$isPost) sg_json(['success' => false, 'message' => 'Invalid request.'], 405);

if ($action === 'save') {
    $r = sig_save_png($conn, $uid, (string) ($in['image'] ?? ''), 'draw');
    if (!$r['ok']) sg_json(['success' => false, 'message' => $r['error']], 422);
    $ok('Signature saved.');
}
if ($action === 'delete') {
    if (!sig_delete($conn, $uid, (int) ($in['id'] ?? 0))) sg_json(['success' => false, 'message' => 'Signature not found.'], 404);
    $ok('Signature deleted.');
}
if ($action === 'preset') {
    if (!sig_set_preset($conn, $uid, (int) ($in['id'] ?? 0))) sg_json(['success' => false, 'message' => 'Signature not found.'], 404);
    $ok('Preset signature updated.');
}
if ($action === 'rename') {
    if ($err = sig_rename($conn, $uid, (int) ($in['id'] ?? 0), (string) ($in['label'] ?? ''))) sg_json(['success' => false, 'message' => $err], 422);
    $ok('Signature renamed.');
}
if ($action === 'qr') {
    if (sig_count($conn, $uid) >= SIG_MAX) sg_json(['success' => false, 'message' => 'You already have ' . SIG_MAX . ' signatures. Delete one first.'], 422);
    $t   = sig_token_new($conn, $uid);
    $url = sig_mobile_url($t['token']);
    sg_json(['success' => true, 'url' => $url, 'qr_svg' => sig_qr_svg($url), 'expires_in' => SIG_QR_TTL]);
}

sg_json(['success' => false, 'message' => 'Unknown action.'], 400);
