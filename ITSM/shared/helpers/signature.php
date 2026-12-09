<?php
/*
 * ============================================================================
 *  SIGNATURE HELPERS
 * ============================================================================
 *  ANO ITO : Lahat ng tungkol sa e-signature ng user (hanggang 3):
 *              sig_schema()        -> dagdag na column / table (ligtas ulitin)
 *              sig_list()          -> mga signature ng user (preset muna)
 *              sig_save_png()      -> sinusuri at sine-save ang PNG (data URL)
 *              sig_delete(), sig_set_preset(), sig_rename() (pangalan / identifier)
 *              sig_image_path()    -> file ng signature KUNG sa user ito
 *              sig_token_new() / sig_token_check() / sig_token_use()
 *                                  -> QR para mag-sign sa phone (10 minuto, isang gamit)
 *              sig_qr_svg()        -> QR bilang inline SVG (phpqrcode)
 *  GAMIT   : require_once __DIR__ . '/../../shared/helpers/signature.php';
 *            (admin/signature/signature_api.php, ITSM/sign/index.php)
 *  DATA    : user_signatures (id, user_id, file_path, label, is_preset, source, created_at)
 *            signature_qr_tokens (token_hash, user_id, expires_at, opened_at, used_at)
 *            Files: ITSM/uploads/signatures/  (harang sa browser; .htaccess)
 *  OUTPUT  : Mga array / string / bool
 * ============================================================================
 */

const SIG_MAX      = 3;
const SIG_QR_TTL   = 600;          // 10 minuto
const SIG_MAX_SIZE = 1048576;      // 1 MB na PNG

function sig_dir() { return dirname(__DIR__, 2) . '/uploads/signatures/'; }

function sig_schema(mysqli $conn) {
    static $done = false;
    if ($done) return;
    $done = true;
    if (!$conn->query("SHOW COLUMNS FROM user_signatures LIKE 'is_preset'")->num_rows) {
        $conn->query("ALTER TABLE user_signatures ADD COLUMN is_preset TINYINT(1) NOT NULL DEFAULT 0,
                      ADD COLUMN source VARCHAR(10) NOT NULL DEFAULT 'draw', ADD KEY idx_user (user_id)");
    }
    // Pangalan ng signature (hal. "Full signature", "Initials"); NULL = "Signature N"
    if (!$conn->query("SHOW COLUMNS FROM user_signatures LIKE 'label'")->num_rows) {
        $conn->query("ALTER TABLE user_signatures ADD COLUMN label VARCHAR(40) NULL DEFAULT NULL AFTER file_path");
    }
    $conn->query("CREATE TABLE IF NOT EXISTS signature_qr_tokens (
        token_hash CHAR(64) PRIMARY KEY,
        user_id    INT NOT NULL,
        expires_at INT NOT NULL,
        opened_at  INT NULL,
        used_at    INT NULL,
        KEY idx_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
}

function sig_count(mysqli $conn, int $uid) {
    $st = $conn->prepare('SELECT COUNT(*) FROM user_signatures WHERE user_id = ?');
    $st->bind_param('i', $uid);
    $st->execute();
    $n = (int) $st->get_result()->fetch_row()[0];
    $st->close();
    return $n;
}

function sig_list(mysqli $conn, int $uid) {
    sig_schema($conn);
    $st = $conn->prepare('SELECT id, label, is_preset, source, created_at FROM user_signatures WHERE user_id = ? ORDER BY is_preset DESC, created_at ASC, id ASC');
    $st->bind_param('i', $uid);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return array_map(function ($r) {
        $ts = strtotime((string) $r['created_at']);
        return [
            'id'     => (int) $r['id'],
            'label'  => (string) ($r['label'] ?? ''),
            'preset' => (bool) $r['is_preset'],
            'source' => $r['source'] === 'phone' ? 'phone' : 'draw',
            'date'   => $ts ? date('M d, Y · h:i A', $ts) : '',
            'url'    => '?ajax=signature_api&action=image&id=' . (int) $r['id'] . '&v=' . ($ts ?: 0),
        ];
    }, $rows);
}

/*
 * Sine-save ang signature mula sa data URL (image/png).
 * Sinusuri: tunay na PNG, laki, at may nakaguhit. Ine-encode ulit gamit ang GD
 * (tinatanggal ang anumang ibang laman ng file).
 * OUTPUT: ['ok' => true, 'id' => n] o ['ok' => false, 'error' => '...']
 */
function sig_save_png(mysqli $conn, int $uid, string $dataUrl, string $source = 'draw') {
    sig_schema($conn);
    if (sig_count($conn, $uid) >= SIG_MAX) return ['ok' => false, 'error' => 'You already have ' . SIG_MAX . ' signatures. Delete one first.'];
    if (strpos($dataUrl, 'data:image/png;base64,') !== 0) return ['ok' => false, 'error' => 'Invalid signature image.'];
    $bin = base64_decode(substr($dataUrl, 22), true);
    if ($bin === false || strlen($bin) < 100) return ['ok' => false, 'error' => 'Invalid signature image.'];
    if (strlen($bin) > SIG_MAX_SIZE) return ['ok' => false, 'error' => 'The signature image is too large.'];
    $info = @getimagesizefromstring($bin);
    if (!$info || $info[2] !== IMAGETYPE_PNG || $info[0] > 3000 || $info[1] > 1500 || $info[0] < 20 || $info[1] < 10) {
        return ['ok' => false, 'error' => 'Invalid signature image.'];
    }
    $img = @imagecreatefromstring($bin);
    if (!$img) return ['ok' => false, 'error' => 'Invalid signature image.'];
    imagealphablending($img, false);
    imagesavealpha($img, true);

    $dir = sig_dir();
    if (!is_dir($dir) && @mkdir($dir, 0775, true)) @chmod($dir, 02775);   // group-writable (gaya ng uploads/)
    $name = 'sig_' . $uid . '_' . bin2hex(random_bytes(8)) . '.png';
    if (!@imagepng($img, $dir . $name, 6)) { imagedestroy($img); return ['ok' => false, 'error' => 'Could not save the signature. Please try again.']; }
    imagedestroy($img);

    $source = $source === 'phone' ? 'phone' : 'draw';
    $preset = sig_count($conn, $uid) === 0 ? 1 : 0;          // unang signature = preset
    $path = 'uploads/signatures/' . $name;
    $st = $conn->prepare('INSERT INTO user_signatures (user_id, file_path, is_preset, source) VALUES (?, ?, ?, ?)');
    $st->bind_param('isis', $uid, $path, $preset, $source);
    $st->execute();
    $id = (int) $st->insert_id;
    $st->close();
    return ['ok' => true, 'id' => $id];
}

// Buong path ng file KUNG sa user ang signature; null kapag hindi
function sig_image_path(mysqli $conn, int $uid, int $id) {
    $st = $conn->prepare('SELECT file_path FROM user_signatures WHERE id = ? AND user_id = ?');
    $st->bind_param('ii', $id, $uid);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$row) return null;
    $p = (string) $row['file_path'];
    // Bago: "uploads/signatures/x.png" ; luma: "../uploads/signatures/x.png"
    $file = dirname(__DIR__, 2) . '/uploads/signatures/' . basename($p);
    return is_file($file) ? $file : null;
}

function sig_delete(mysqli $conn, int $uid, int $id) {
    $file = sig_image_path($conn, $uid, $id);
    $st = $conn->prepare('SELECT is_preset FROM user_signatures WHERE id = ? AND user_id = ?');
    $st->bind_param('ii', $id, $uid);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$row) return false;
    $st = $conn->prepare('DELETE FROM user_signatures WHERE id = ? AND user_id = ?');
    $st->bind_param('ii', $id, $uid);
    $st->execute();
    $st->close();
    if ($file) @unlink($file);
    if ((int) $row['is_preset'] === 1) {                       // ilipat ang preset sa pinakaluma
        $st = $conn->prepare('UPDATE user_signatures SET is_preset = 1 WHERE user_id = ? ORDER BY created_at ASC, id ASC LIMIT 1');
        $st->bind_param('i', $uid);
        $st->execute();
        $st->close();
    }
    return true;
}

function sig_set_preset(mysqli $conn, int $uid, int $id) {
    if (!sig_image_path($conn, $uid, $id)) return false;
    $st = $conn->prepare('UPDATE user_signatures SET is_preset = (id = ?) WHERE user_id = ?');
    $st->bind_param('ii', $id, $uid);
    $st->execute();
    $st->close();
    return true;
}

// Palitan ang pangalan (blangko = balik sa "Signature N"). OUTPUT: '' kapag ok, o error
function sig_rename(mysqli $conn, int $uid, int $id, string $label) {
    sig_schema($conn);
    $label = trim(preg_replace('/\s+/u', ' ', $label));
    if (mb_strlen($label) > 40) return 'Use up to 40 characters.';
    if (!sig_image_path($conn, $uid, $id)) return 'Signature not found.';
    if ($label !== '') {
        $st = $conn->prepare('SELECT 1 FROM user_signatures WHERE user_id = ? AND id <> ? AND LOWER(label) = LOWER(?)');
        $st->bind_param('iis', $uid, $id, $label);
        $st->execute();
        $dup = (bool) $st->get_result()->num_rows;
        $st->close();
        if ($dup) return 'You already have a signature with this name.';
    }
    $val = $label === '' ? null : $label;
    $st = $conn->prepare('UPDATE user_signatures SET label = ? WHERE id = ? AND user_id = ?');
    $st->bind_param('sii', $val, $id, $uid);
    $st->execute();
    $st->close();
    return '';
}

/* ---------- QR PARA SA PHONE ---------- */
function sig_token_new(mysqli $conn, int $uid) {
    sig_schema($conn);
    $now = time();
    $st = $conn->prepare('DELETE FROM signature_qr_tokens WHERE user_id = ? OR expires_at < ?');   // isang aktibong QR lang bawat user
    $st->bind_param('ii', $uid, $now);
    $st->execute();
    $st->close();
    $token = bin2hex(random_bytes(24));
    $hash  = hash('sha256', $token);
    $exp   = $now + SIG_QR_TTL;
    $st = $conn->prepare('INSERT INTO signature_qr_tokens (token_hash, user_id, expires_at) VALUES (?, ?, ?)');
    $st->bind_param('sii', $hash, $uid, $exp);
    $st->execute();
    $st->close();
    return ['token' => $token, 'expires' => $exp];
}

// OUTPUT: ['user_id', 'expires_at', 'opened_at', 'used_at'] o null (mali / expired / nagamit na)
function sig_token_check(mysqli $conn, string $token) {
    if (!preg_match('/^[a-f0-9]{48}$/', $token)) return null;
    sig_schema($conn);
    $hash = hash('sha256', $token);
    $st = $conn->prepare('SELECT user_id, expires_at, opened_at, used_at FROM signature_qr_tokens WHERE token_hash = ?');
    $st->bind_param('s', $hash);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$row || (int) $row['expires_at'] < time() || $row['used_at'] !== null) return null;
    return $row;
}

function sig_token_mark(mysqli $conn, string $token, string $col) {
    $col = $col === 'used_at' ? 'used_at' : 'opened_at';
    $hash = hash('sha256', $token);
    $now = time();
    $st = $conn->prepare("UPDATE signature_qr_tokens SET $col = ? WHERE token_hash = ? AND used_at IS NULL");
    $st->bind_param('is', $now, $hash);
    $st->execute();
    $ok = $st->affected_rows > 0;
    $st->close();
    return $ok;
}

// QR bilang SVG (walang file, walang ibang library)
function sig_qr_svg(string $text) {
    require_once dirname(__DIR__, 2) . '/phpqrcode/qrlib.php';
    $rows = QRcode::text($text, false, QR_ECLEVEL_M, 1, 2);
    $n = count($rows);
    $d = '';
    foreach ($rows as $y => $line) {
        for ($x = 0, $w = strlen($line); $x < $w; $x++) {
            if ($line[$x] === '1') $d .= "M{$x} {$y}h1v1h-1z";
        }
    }
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $n . ' ' . $n . '" shape-rendering="crispEdges" role="img" aria-label="QR code">'
         . '<rect width="100%" height="100%" fill="#fff"/><path fill="#0f172a" d="' . $d . '"/></svg>';
}

// URL ng mobile page (ITSM/sign/) mula sa kasalukuyang request
function sig_mobile_url(string $token) {
    $https  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $itsm   = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/ITSM/admin/index.php'))), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $itsm . '/sign/?t=' . $token;
}

/*
 * ============================================================================
 *  SIGNATURE OVER PRINTED NAME (IT LMR + Purchasing LMR approval)
 * ============================================================================
 *  ANO ITO : Sa Sign pop-up: naka-check = may pangalan sa ilalim ng pirma
 *            (puwedeng palitan; default = buong pangalan), hindi naka-check
 *            = pirma lang.
 *  GAMIT   : sig_name_cols($conn, 'lmr_approval_tb')    -> idagdag ang column (isang beses)
 *            sig_print_name($show, $typed, $fullname)   -> [show (0|1), name]
 *  DATA    : columns show_name TINYINT(1) DEFAULT 1, print_name VARCHAR(150) NULL
 *            (NULL = signer_name). Dagdag lang; hindi nagagalaw ang lumang pirma.
 *  OUTPUT  : bool / array
 * ============================================================================
 */
function sig_name_cols(mysqli $conn, string $table): bool
{
    static $ok = [];
    if (isset($ok[$table])) return $ok[$table];
    if (!preg_match('/^[a-z_]+$/', $table)) return $ok[$table] = false;
    // SHOW muna: walang DDL kapag nandiyan na (ang ALTER ay kusang nagko-commit ng transaction)
    $have = $conn->query("SHOW COLUMNS FROM `$table` LIKE 'print_name'");
    if ($have && $have->num_rows) return $ok[$table] = true;
    return $ok[$table] = (bool) $conn->query("ALTER TABLE `$table` ADD COLUMN IF NOT EXISTS show_name TINYINT(1) NOT NULL DEFAULT 1, ADD COLUMN IF NOT EXISTS print_name VARCHAR(150) NULL DEFAULT NULL");
}

function sig_print_name($show, $typed, string $fullname): array
{
    $show = !($show === false || $show === 0 || $show === '0' || $show === 'false');
    $name = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', (string) preg_replace('/\s+/u', ' ', (string) $typed)));   // tab/newline -> espasyo, saka alisin ang iba pang control char
    if (mb_strlen($name) > 150) $name = mb_substr($name, 0, 150);
    if ($name === '') $name = $fullname;
    return [$show ? 1 : 0, $name];
}

/* Ipapakitang pangalan sa ilalim ng pirma ('' = pirma lang) */
function sig_shown_name(array $row): string
{
    if (isset($row['show_name']) && (int) $row['show_name'] === 0) return '';
    $p = trim((string) ($row['print_name'] ?? ''));
    return $p !== '' ? $p : (string) ($row['signer_name'] ?? '');
}
