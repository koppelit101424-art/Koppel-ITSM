<?php
/*
 * ============================================================================
 *  IT LMR APPROVAL (Pre-approve + IT Supervisor, may signature)
 * ============================================================================
 *  ANO ITO : Dalawang hakbang ng approval ng isang IT LMR (buong LMR No.,
 *            hindi bawat item), parehong may e-signature:
 *              1. pre  -> Pre-approver  (lugar ng "PREPARED BY" sa form)
 *              2. sup  -> IT Supervisor (lugar ng "CHECKED BY" sa form)
 *            Pagka-sign ng IT Supervisor: status = Proceed Request.
 *            Ang signature ay KINOKOPYA sa oras ng approval (uploads/signatures/lmr/),
 *            kaya hindi nawawala kahit burahin ng user ang signature niya.
 *
 *              la_schema()            -> mga table (ligtas ulitin)
 *              la_stages()            -> pre / sup (label, lugar sa form)
 *              la_approvers()         -> user_id ng bawat stage
 *              la_set_approver()      -> idagdag / alisin sa listahan
 *              la_can()               -> puwede bang mag-sign ang user sa stage
 *              la_for_lmrs()          -> approval ng mga LMR No.
 *              la_sign()              -> mag-approve + kopya ng signature
 *              la_map() / la_map_save()  -> lugar ng signature sa form (drag & drop)
 *              la_print_overlay()     -> signature over printed name sa print-out
 *  GAMIT   : require_once .../shared/helpers/lmr_approval.php
 *            (admin ?ajax=lmr_approval, lmr_helpers.php, print_request.php)
 *  DATA    : lmr_approval_tb, lmr_approver_tb, lmr_approval_setting_tb,
 *            user_signatures (shared/helpers/signature.php)
 *  OUTPUT  : Mga array / string / bool
 * ============================================================================
 */
require_once __DIR__ . '/signature.php';

function la_stages(): array
{
    return [
        'pre' => ['label' => 'Pre-approver',  'short' => 'Pre-approve', 'box' => 'PREPARED BY', 'cell' => 'prepared_by'],
        'sup' => ['label' => 'IT Supervisor', 'short' => 'Sign',        'box' => 'CHECKED BY',  'cell' => 'checked_by'],
    ];
}

function la_schema(mysqli $conn): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $conn->query("CREATE TABLE IF NOT EXISTS lmr_approval_tb (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        lmr_no      VARCHAR(50)  NOT NULL,
        stage       VARCHAR(10)  NOT NULL,
        user_id     INT          NOT NULL,
        signer_name VARCHAR(150) NOT NULL,
        sig_file    VARCHAR(120) NOT NULL,
        signed_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_lmr_stage (lmr_no, stage)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    sig_name_cols($conn, 'lmr_approval_tb');          // show_name + print_name (Signature over printed name)
    $conn->query("CREATE TABLE IF NOT EXISTS lmr_approver_tb (
        user_id  INT         NOT NULL,
        stage    VARCHAR(10) NOT NULL,
        added_by INT         NULL,
        added_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, stage)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $conn->query("CREATE TABLE IF NOT EXISTS lmr_approval_setting_tb (
        k          VARCHAR(40) PRIMARY KEY,
        v          TEXT        NOT NULL,
        updated_by INT         NULL,
        updated_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
}

/* ---------- MGA APPROVER ---------- */

/* OUTPUT: ['pre' => [user_id, ...], 'sup' => [...]] (aktibong user lang) */
function la_approvers(mysqli $conn): array
{
    la_schema($conn);
    $out = ['pre' => [], 'sup' => []];
    $res = $conn->query('SELECT a.user_id, a.stage FROM lmr_approver_tb a JOIN user_tb u ON u.user_id = a.user_id WHERE u.is_active = 1');
    while ($res && $r = $res->fetch_assoc()) {
        if (isset($out[$r['stage']])) $out[$r['stage']][] = (int) $r['user_id'];
    }
    return $out;
}

function la_set_approver(mysqli $conn, string $stage, int $uid, bool $on, int $by): bool
{
    la_schema($conn);
    if (!isset(la_stages()[$stage]) || $uid <= 0) return false;
    if ($on) {
        $st = $conn->prepare('INSERT IGNORE INTO lmr_approver_tb (user_id, stage, added_by) VALUES (?, ?, ?)');
        $st->bind_param('isi', $uid, $stage, $by);
    } else {
        $st = $conn->prepare('DELETE FROM lmr_approver_tb WHERE user_id = ? AND stage = ?');
        $st->bind_param('is', $uid, $stage);
    }
    return $st->execute();
}

/* Puwede bang mag-sign ang user sa stage? (kasama sa listahan + aktibo) */
function la_can(mysqli $conn, int $uid, string $stage): bool
{
    static $cache = null;
    if ($cache === null) $cache = la_approvers($conn);
    return in_array($uid, $cache[$stage] ?? [], true);
}

/* ---------- APPROVAL NG MGA LMR ---------- */

/* OUTPUT: [lmr_no => ['pre' => [user_id, name, at, file], 'sup' => ...]] */
function la_for_lmrs(mysqli $conn, array $lmrNos = []): array
{
    la_schema($conn);
    $sql = 'SELECT lmr_no, stage, user_id, signer_name, sig_file, signed_at' . (sig_name_cols($conn, 'lmr_approval_tb') ? ', show_name, print_name' : '') . ' FROM lmr_approval_tb';
    if ($lmrNos) {
        $sql .= ' WHERE lmr_no IN (' . implode(',', array_map(static fn($n) => "'" . $conn->real_escape_string((string) $n) . "'", array_unique($lmrNos))) . ')';
    }
    $out = [];
    $res = $conn->query($sql);
    while ($res && $r = $res->fetch_assoc()) {
        $out[$r['lmr_no']][$r['stage']] = [
            'user_id' => (int) $r['user_id'],
            'name'    => (string) $r['signer_name'],
            'print'   => sig_shown_name($r),                 // sa ilalim ng pirma sa form ('' = pirma lang)
            'at'      => (string) $r['signed_at'],
            'file'    => (string) $r['sig_file'],
        ];
    }
    return $out;
}

function la_sig_dir(): string { return defined('LA_SIG_DIR') ? LA_SIG_DIR : dirname(__DIR__, 2) . '/uploads/signatures/lmr/'; }   // LA_SIG_DIR: para sa CLI test lang

/*
 * Mag-approve ng isang stage ng LMR (buong LMR No.).
 * DATA  : lmr_no, stage (pre|sup), uid, sig_id (signature ng user),
 *         $opt = ['show_name' => 1|0, 'print_name' => '...'] (Signature over printed name; default buong pangalan)
 * OUTPUT: ['ok' => true, 'ids' => [request_id...], 'status_changed' => bool] o ['ok' => false, 'error' => '...']
 */
function la_sign(mysqli $conn, string $lmrNo, string $stage, int $uid, int $sigId, array $opt = []): array
{
    la_schema($conn);
    $stages = la_stages();
    if (!isset($stages[$stage])) return ['ok' => false, 'error' => 'Unknown approval step.'];
    if (!la_can($conn, $uid, $stage)) return ['ok' => false, 'error' => 'You are not in the ' . $stages[$stage]['label'] . ' list. Ask an admin to add you in IT LMR settings.'];

    $st = $conn->prepare('SELECT request_id, status, item FROM request_tb WHERE lmr_no = ?');
    $st->bind_param('s', $lmrNo);
    $st->execute();
    $items = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    if (!$items) return ['ok' => false, 'error' => 'This LMR no longer exists.'];
    $pending = array_filter($items, static fn($r) => strtolower(trim((string) $r['status'])) === 'pending');
    if (!$pending) return ['ok' => false, 'error' => 'This LMR is no longer pending, so it does not need approval.'];

    $have = la_for_lmrs($conn, [$lmrNo])[$lmrNo] ?? [];
    if (isset($have[$stage])) return ['ok' => false, 'error' => 'Already signed by ' . $have[$stage]['name'] . '.'];
    if ($stage === 'sup' && !isset($have['pre'])) return ['ok' => false, 'error' => 'This LMR must be pre-approved first.'];

    $src = sig_image_path($conn, $uid, $sigId);
    if (!$src) return ['ok' => false, 'error' => 'Choose one of your signatures. You can add one in My Signature.'];

    // Kopya ng signature (hindi apektado kapag binura ng user ang orihinal)
    $dir = la_sig_dir();
    if (!is_dir($dir) && @mkdir($dir, 0775, true)) @chmod($dir, 02775);
    $name = 'lmr_' . $stage . '_' . bin2hex(random_bytes(8)) . '.png';
    if (!@copy($src, $dir . $name)) return ['ok' => false, 'error' => 'Could not save the signature. Please try again.'];
    @chmod($dir . $name, 0644);

    $u = $conn->query('SELECT fullname FROM user_tb WHERE user_id = ' . (int) $uid)->fetch_assoc();
    $signer = trim((string) ($u['fullname'] ?? ''));
    [$showName, $printName] = sig_print_name($opt['show_name'] ?? 1, $opt['print_name'] ?? '', $signer);
    $cols = sig_name_cols($conn, 'lmr_approval_tb');                 // bago ang transaction (DDL)

    $conn->begin_transaction();
    try {
        if ($cols) {
            $ins = $conn->prepare('INSERT INTO lmr_approval_tb (lmr_no, stage, user_id, signer_name, sig_file, show_name, print_name) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $ins->bind_param('ssissis', $lmrNo, $stage, $uid, $signer, $name, $showName, $printName);
        } else {
            $ins = $conn->prepare('INSERT INTO lmr_approval_tb (lmr_no, stage, user_id, signer_name, sig_file) VALUES (?, ?, ?, ?, ?)');
            $ins->bind_param('ssiss', $lmrNo, $stage, $uid, $signer, $name);
        }
        if (!$ins->execute()) {
            throw new RuntimeException($conn->errno === 1062 ? 'dup' : $ins->error);
        }
        $log = $conn->prepare('INSERT INTO request_logs (request_id, changed_by, old_status, new_status, comment) VALUES (?, ?, ?, ?, ?)');
        $changed = false;
        foreach ($pending as $r) {
            $id  = (int) $r['request_id'];
            $old = (string) $r['status'];
            if ($stage === 'sup') {
                $new = 'Proceed Request';
                $up = $conn->prepare("UPDATE request_tb SET status = ?, approved_date = NOW() WHERE request_id = ?");
                $up->bind_param('si', $new, $id);
                if (!$up->execute()) throw new RuntimeException($up->error);
                $note = 'Approved and signed by the IT Supervisor';
                $changed = true;
            } else {
                $new  = $old;
                $note = 'Pre-approved and signed';
            }
            $log->bind_param('iisss', $id, $uid, $old, $new, $note);
            if (!$log->execute()) throw new RuntimeException($log->error);
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        @unlink($dir . $name);
        if ($e->getMessage() === 'dup') return ['ok' => false, 'error' => 'Someone already signed this step. The list was refreshed.', 'refresh' => true];
        return ['ok' => false, 'error' => 'Could not save the approval. Nothing was changed. Please try again.'];
    }
    return ['ok' => true, 'ids' => array_map(static fn($r) => (int) $r['request_id'], $items), 'status_changed' => $changed, 'signer' => $signer];
}

/*
 * I-reject ang LMR (buong LMR No.) ng approver ng kasalukuyang hakbang.
 * DATA  : lmr_no, uid, reason (kailangan)
 * OUTPUT: ['ok' => true, 'ids' => [...], 'stock' => [...]] o ['ok' => false, 'error' => '...']
 * Status = Rejected; ibinabalik sa Assets ang nabawas na stock (lmr_stock_return), gaya ng Change status.
 */
function la_reject(mysqli $conn, string $lmrNo, int $uid, string $reason): array
{
    la_schema($conn);
    $reason = trim($reason);
    if ($reason === '') return ['ok' => false, 'error' => 'Write the reason for rejecting.'];
    if (mb_strlen($reason) > 500) return ['ok' => false, 'error' => 'The reason is too long (max 500 characters).'];

    $st = $conn->prepare('SELECT request_id, status, item FROM request_tb WHERE lmr_no = ?');
    $st->bind_param('s', $lmrNo);
    $st->execute();
    $items = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    if (!$items) return ['ok' => false, 'error' => 'This LMR no longer exists.'];
    $pending = array_filter($items, static fn($r) => strtolower(trim((string) $r['status'])) === 'pending');
    if (!$pending) return ['ok' => false, 'error' => 'This LMR is no longer pending.'];

    $have  = la_for_lmrs($conn, [$lmrNo])[$lmrNo] ?? [];
    $stage = !isset($have['pre']) ? 'pre' : 'sup';
    if (!la_can($conn, $uid, $stage)) {
        return ['ok' => false, 'error' => 'Only a ' . la_stages()[$stage]['label'] . ' can reject this LMR now.'];
    }

    $label = 'Rejected';
    $note  = 'Rejected by the ' . la_stages()[$stage]['label'] . ': ' . $reason;
    $stock = [];
    $conn->begin_transaction();
    try {
        $up  = $conn->prepare('UPDATE request_tb SET status = ? WHERE request_id = ?');
        $log = $conn->prepare('INSERT INTO request_logs (request_id, changed_by, old_status, new_status, comment) VALUES (?, ?, ?, ?, ?)');
        foreach ($pending as $r) {
            $id  = (int) $r['request_id'];
            $old = (string) $r['status'];
            $up->bind_param('si', $label, $id);
            if (!$up->execute()) throw new RuntimeException($up->error);
            if (function_exists('lmr_stock_return')) {
                $back = lmr_stock_return($conn, $id);
                if ($back) $stock[] = $back . ' × ' . $r['item'];
            }
            $log->bind_param('iisss', $id, $uid, $old, $label, $note);
            if (!$log->execute()) throw new RuntimeException($log->error);
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        return ['ok' => false, 'error' => 'Could not reject the LMR. Nothing was changed. Please try again.'];
    }
    return ['ok' => true, 'ids' => array_map(static fn($r) => (int) $r['request_id'], $items), 'stage' => $stage, 'stock' => $stock];
}

/* ---------- LUGAR NG SIGNATURE SA FORM (drag & drop) ----------
   Porsiyento ng kahon ng footer table (PREPARED BY ... DISTRIBUTION):
   x/y = kaliwa/itaas ng block, w = lapad ng block. Puwedeng lumabas sa kahon. */
function la_map_default(): array
{
    return [
        'pre' => ['x' => 1.2,  'y' => 30, 'w' => 10],
        'sup' => ['x' => 13.4, 'y' => 30, 'w' => 8.4],
    ];
}

function la_map(mysqli $conn): array
{
    la_schema($conn);
    $map = la_map_default();
    $res = $conn->query("SELECT v FROM lmr_approval_setting_tb WHERE k = 'sig_map'");
    $saved = $res && ($r = $res->fetch_row()) ? json_decode((string) $r[0], true) : null;
    if (is_array($saved)) {
        foreach ($map as $k => $d) {
            foreach (['x', 'y', 'w'] as $c) {
                if (isset($saved[$k][$c]) && is_numeric($saved[$k][$c])) $map[$k][$c] = (float) $saved[$k][$c];
            }
        }
    }
    return $map;
}

function la_map_save(mysqli $conn, array $in, int $by): array
{
    la_schema($conn);
    $map = la_map_default();
    foreach ($map as $k => $d) {
        foreach (['x' => [-20, 110], 'y' => [-400, 300], 'w' => [4, 40]] as $c => [$lo, $hi]) {
            if (!isset($in[$k][$c]) || !is_numeric($in[$k][$c])) return ['ok' => false, 'error' => 'Invalid position.'];
            $map[$k][$c] = round(max($lo, min($hi, (float) $in[$k][$c])), 2);
        }
    }
    $v = json_encode($map);
    $st = $conn->prepare("INSERT INTO lmr_approval_setting_tb (k, v, updated_by) VALUES ('sig_map', ?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v), updated_by = VALUES(updated_by)");
    $st->bind_param('si', $v, $by);
    return $st->execute() ? ['ok' => true, 'map' => $map] : ['ok' => false, 'error' => 'Could not save.'];
}

/*
 * ---------- AGE + ARCHIVE (IT LMR settings) ----------
 * la_archive_days($conn)          -> ilang araw bago mapunta sa Closed / Archive (default 30)
 * la_archive_days_save($conn, n)  -> 1 hanggang 365
 */
function la_archive_days(mysqli $conn): int
{
    static $cache = null;
    if ($cache !== null) return $cache;
    la_schema($conn);
    $res = $conn->query("SELECT v FROM lmr_approval_setting_tb WHERE k = 'archive_days'");
    $v = $res && ($r = $res->fetch_row()) ? (int) $r[0] : 0;
    return $cache = ($v >= 1 && $v <= 365) ? $v : 30;
}

function la_archive_days_save(mysqli $conn, $in, int $by): array
{
    if (!is_numeric($in) || (int) $in != $in) return ['ok' => false, 'error' => 'Enter a whole number of days.'];
    $n = (int) $in;
    if ($n < 1 || $n > 365) return ['ok' => false, 'error' => 'Days must be from 1 to 365.'];
    la_schema($conn);
    $v = (string) $n;
    $st = $conn->prepare("INSERT INTO lmr_approval_setting_tb (k, v, updated_by) VALUES ('archive_days', ?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v), updated_by = VALUES(updated_by)");
    $st->bind_param('si', $v, $by);
    return $st->execute() ? ['ok' => true, 'days' => $n] : ['ok' => false, 'error' => 'Could not save.'];
}

/*
 * ---------- PRINT-OUT: signature over printed name ----------
 * GAMIT : $sig = la_print_overlay($conn, $lmr_no, $mapMode);
 *         $sig['signed']['pre'] -> may pirma na (blangko ang lumang pangalan sa cell)
 *         echo $sig['css'];   sa <head>
 *         echo $sig['open'];  bago ang footer table ; echo $sig['close'] pagkatapos
 *         echo $sig['js'];    bago ang </body> (naghihintay sa image bago mag-print)
 * Map mode (?map=1, IT LMR settings): may sample na block at nadadrag (iframe).
 */
function la_print_overlay(mysqli $conn, string $lmrNo, bool $mapMode = false): array
{
    $h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $map = la_map($conn);
    $have = la_for_lmrs($conn, [$lmrNo])[$lmrNo] ?? [];
    $blocks = '';
    $signed = [];
    foreach (la_stages() as $k => $s) {
        $a = $have[$k] ?? null;
        $img = '';
        if ($a) {
            $f = la_sig_dir() . basename($a['file']);
            if (is_file($f)) $img = 'data:image/png;base64,' . base64_encode((string) file_get_contents($f));
            $signed[$k] = $a;
        }
        if (!$a && !$mapMode) continue;
        $name = $a ? ($a['print'] ?? $a['name']) : '';  // pangalan sa ilalim ng pirma ('' = pirma lang); wala pang pirma: walang text
        $m = $map[$k];
        $blocks .= '<div class="la-sig' . ($mapMode ? ' la-drag' : '') . '" data-stage="' . $k . '" style="left:' . $m['x'] . '%;top:' . $m['y'] . '%;width:' . $m['w'] . '%">'
                 . ($img !== '' ? '<img src="' . $img . '" alt="">' : '<span class="la-sig-ph">' . ($mapMode ? 'Signature' : '') . '</span>')
                 . '<span class="la-sig-name">' . $h($name) . '</span>'
                 . ($mapMode ? '<span class="la-sig-tag">' . $h($s['label']) . '</span><span class="la-sig-rz" title="Drag to resize"></span>' : '')
                 . '</div>';
    }
    $css = '<style>
      .la-wrap { position: relative; }
      .la-sig { position: absolute; display: flex; flex-direction: column; align-items: center; justify-content: flex-end; pointer-events: none; }
      .la-sig img { display: block; width: 100%; height: auto; max-height: 48px; object-fit: contain; margin-bottom: -10px; }
      .la-sig-ph { display: block; height: 30px; }
      .la-sig-name { display: block; width: 100%; text-align: center; font-size: 8px; line-height: 1.15; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
      .la-drag { pointer-events: auto; cursor: grab; outline: 1.5px dashed #003DA5; outline-offset: 2px; background: rgba(0,61,165,.06); border-radius: 2px; user-select: none; touch-action: none; }
      .la-drag.is-on { cursor: grabbing; outline-style: solid; background: rgba(0,61,165,.12); z-index: 5; }
      .la-drag .la-sig-ph { width: 100%; height: 30px; display: grid; place-items: center; color: #003DA5; font: italic 10px "Brush Script MT", cursive; }
      .la-sig-tag { position: absolute; top: -15px; left: -2px; padding: 0 4px; border-radius: 3px; background: #003DA5; color: #fff; font: 600 8px/13px Arial, sans-serif; white-space: nowrap; }
      .la-sig-rz { position: absolute; right: -6px; bottom: -6px; width: 10px; height: 10px; border-radius: 50%; background: #003DA5; border: 2px solid #fff; cursor: ew-resize; }
    </style>';
    $js = $mapMode
        ? '<script src="' . $h(la_asset_url('assets/js/lmr_sig_map.js')) . '"></script>'
        : (!empty($_GET['view']) ? ''                                  // ?view=1: tingin lang (live form viewer), walang auto print
        : '<script>(function(){var imgs=[].slice.call(document.querySelectorAll(".la-sig img"));'
        . 'var go=function(){window.print();};'
        . 'window.onload=function(){var n=imgs.length;if(!n)return go();imgs.forEach(function(i){if(i.complete){if(--n===0)go();}else{i.onload=i.onerror=function(){if(--n===0)go();};}});};})();</script>');
    return [
        'signed' => $signed,
        'css'    => $css,
        'open'   => '<div class="la-wrap" id="laWrap">',
        'close'  => $blocks . '</div>',
        'js'     => $js,
        'date'   => static fn(string $k) => isset($signed[$k]) ? date('F j, Y', strtotime($signed[$k]['at'])) : '',
    ];
}

/* URL ng asset mula sa print page (laging admin/index.php o user/index.php ang base) */
function la_asset_url(string $path): string
{
    return '../' . $path;
}
