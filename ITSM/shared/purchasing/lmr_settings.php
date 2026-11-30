<?php
/*
 * ============================================================================
 *  PURCHASING LMR - SETTINGS NG LMR NUMBER (shared: user + admin)
 * ============================================================================
 *  ANO ITO : AJAX endpoint ng "LMR Settings" pop-up sa Purchasing LMR page:
 *              GET  -> lahat ng company / department / branch at ang
 *                      abbreviation nila, ang "Include company" switch at
 *                      ang default na department abbreviation
 *              POST -> i-save ang mga iyon
 *            Purchasing (o admin) lang ang puwede.
 *
 *  GAMIT   : Tinatawag ng assets/js/purch_lmr.js, sa pamamagitan ng:
 *              user/ticket/includes/lmr_settings.php
 *              admin/ticket/includes/lmr_settings.php
 *            POST (JSON body):
 *              { include_company: true, default_dept: "PURCH",
 *                items: [ { kind: "department", name: "Service", abbr: "SVC" }, ... ] }
 *              (blangkong abbr = burahin)
 *              + "dry_run": true -> walang sine-save; ibinabalik ang mga
 *                binago at ang epekto sa prefix (para sa confirmation)
 *
 *  DATA    : purch_lmr_prefix_tb, system_settings, user_tb
 *            (shared/purchasing/lmr_prefix.php)
 *
 *  OUTPUT  : JSON { success, message, settings }
 * ============================================================================
 */

// Bawal buksan nang direkta: dapat dumaan sa placeholder ng user/ o admin/
if (!defined('ITSM_PORTAL') || !isset($conn)) {
    http_response_code(403);
    exit('Forbidden.');
}

require_once __DIR__ . '/purch_table.php';     // purch_viewer(), purch_utf8()
require_once __DIR__ . '/lmr_prefix.php';

header('Content-Type: application/json; charset=utf-8');

$reply = static function (int $code, array $data) {
    http_response_code($code);
    echo json_encode(purch_utf8($data), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

$viewer = purch_viewer($conn);
if (!$viewer['user_id'] || !$viewer['can_settings']) {   // Purchasing (dati) / Manage settings (Permissions)
    $reply(403, ['success' => false, 'message' => 'Only Purchasing can change the LMR settings.']);
}

// ============================================================================
//  GET -> basahin
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $reply(200, ['success' => true, 'settings' => purch_prefix_settings($conn)]);
}

// ============================================================================
//  POST -> i-validate lahat muna, saka i-save sa iisang transaction
// ============================================================================
$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) {
    $reply(400, ['success' => false, 'message' => 'Invalid request.']);
}

$include = !empty($in['include_company']) ? '1' : '0';
$default = purch_prefix_clean($in['default_dept'] ?? '');
if ($default === null || $default === '') {
    $reply(422, ['success' => false, 'message' => 'Default department prefix must be 1-10 letters or numbers.']);
}

$items = is_array($in['items'] ?? null) ? $in['items'] : [];
if (count($items) > 1000) {
    $reply(422, ['success' => false, 'message' => 'Too many items.']);
}
$save = [];
$bad  = [];
foreach ($items as $it) {
    $kind = (string) ($it['kind'] ?? '');
    $name = trim(preg_replace('/\s+/', ' ', (string) ($it['name'] ?? '')));
    if (!in_array($kind, purch_prefix_kinds(), true) || $name === '' || mb_strlen($name) > 150) {
        continue;
    }
    $abbr = purch_prefix_clean($it['abbr'] ?? '');
    if ($abbr === null) {
        $bad[] = $name;
        continue;
    }
    $save[$kind . '|' . purch_prefix_key($name)] = [$kind, purch_prefix_key($name), $name, $abbr];
}
if ($bad) {
    $reply(422, ['success' => false,
                 'message' => 'Invalid prefix for: ' . implode(', ', array_slice($bad, 0, 5)) . (count($bad) > 5 ? '…' : '')
                            . '. Use letters, numbers or "-" only (max 10).']);
}

purch_prefix_table($conn);
$before = purch_prefix_config($conn);
$me     = (int) $viewer['user_id'];

// ----------------------------------------------------------------------------
//  DRY RUN (para sa confirmation pop-up): ano ang magbabago, WALANG sine-save
// ----------------------------------------------------------------------------
//  Bagong config = luma + mga binago; ikinukumpara ang prefix ng bawat
//  active na user (company + department + branch) sa luma at sa bago.
// ----------------------------------------------------------------------------
if (!empty($in['dry_run'])) {
    $after = $before;
    $after['include_company'] = $include === '1';
    $after['default_dept']    = $default;
    $changes = [];
    if ($before['include_company'] !== $after['include_company']) {
        $changes[] = ['label' => 'Include company prefix', 'from' => $before['include_company'] ? 'ON' : 'OFF', 'to' => $after['include_company'] ? 'ON' : 'OFF'];
    }
    if ($before['default_dept'] !== $default) {
        $changes[] = ['label' => 'Default department prefix', 'from' => $before['default_dept'], 'to' => $default];
    }
    $kindWord = ['department' => 'Department', 'company' => 'Company', 'area' => 'Branch'];
    foreach ($save as [$kind, $key, $name, $abbr]) {
        $old = $before['map'][$kind][$key] ?? '';
        if ($old === $abbr) {
            continue;
        }
        if ($abbr === '') {
            unset($after['map'][$kind][$key]);
        } else {
            $after['map'][$kind][$key] = $abbr;
        }
        $changes[] = ['label' => $name . ' (' . $kindWord[$kind] . ')', 'from' => $old === '' ? 'not set' : $old, 'to' => $abbr === '' ? 'not set' : $abbr];
    }

    $pairs = [];
    foreach (purch_prefix_user_groups($conn) as $g) {
        $pairs[] = [purch_lmr_prefix($conn, $g['company'], $g['department'], $g['area'], $before),
                    purch_lmr_prefix($conn, $g['company'], $g['department'], $g['area'], $after), $g['users']];
    }
    $reply(200, ['success' => true, 'dry_run' => true, 'changes' => $changes, 'impact' => purch_prefix_impact($conn, $pairs)]);
}

// PHP 8.0: hindi nagt-throw ang mysqli kapag pumalya; tahasang i-check
$must = static function ($ok) use ($conn) {
    if ($ok === false) {
        throw new RuntimeException($conn->error ?: 'Database error.');
    }
    return $ok;
};

$conn->begin_transaction();
try {
    $set = $must($conn->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)
                           ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'));
    foreach (['purch_lmr_include_company' => $include, 'purch_lmr_default_dept' => $default] as $k => $v) {
        $set->bind_param('ss', $k, $v);
        $must($set->execute());
    }
    $set->close();

    $up  = $must($conn->prepare('INSERT INTO purch_lmr_prefix_tb (kind, name_key, name, abbr, updated_by) VALUES (?, ?, ?, ?, ?)
                           ON DUPLICATE KEY UPDATE name = VALUES(name), abbr = VALUES(abbr), updated_by = VALUES(updated_by)'));
    $del = $must($conn->prepare('DELETE FROM purch_lmr_prefix_tb WHERE kind = ? AND name_key = ?'));
    $changed = 0;
    foreach ($save as [$kind, $key, $name, $abbr]) {
        $old = $before['map'][$kind][$key] ?? '';
        if ($old === $abbr) {
            continue;                                   // walang binago
        }
        if ($abbr === '') {
            $del->bind_param('ss', $kind, $key);
            $must($del->execute());
        } else {
            $up->bind_param('ssssi', $kind, $key, $name, $abbr, $me);
            $must($up->execute());
        }
        $changed++;
    }
    $up->close();
    $del->close();
    $must($conn->commit());
} catch (Throwable $e) {
    $conn->rollback();
    if (function_exists('log_system')) {
        log_system('error', 'lmr_settings_save', 'Saving LMR settings failed: ' . $e->getMessage(), [], 'purchasing');
    }
    $reply(500, ['success' => false, 'message' => 'Could not save the settings. Please try again.']);
}

if (function_exists('log_activity')) {
    log_activity('update', 'purchasing', 'updated the Purchasing LMR number settings', [
        'include_company' => $include === '1',
        'default_dept'    => $default,
        'abbreviations_changed' => $changed,
    ]);
}

$reply(200, ['success' => true, 'message' => 'LMR settings saved.', 'settings' => purch_prefix_settings($conn)]);
