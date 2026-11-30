<?php
/*
 * ============================================================================
 *  MIGRATION: PERMISSIONS AYON SA PRODUCTION (v1)
 * ============================================================================
 *  ANO ITO : Naglalagay ng panimulang permission ng bawat department /
 *            position / user na KAPAREHO ng access nila sa production v1, para
 *            walang mawalan ng access kapag naka-Enforce na ang mga module.
 *
 *            Sa production v1, ganito ang access (walang ibang basehan):
 *              1. DEPARTMENT  -> lahat ng department: tickets, IT LMR,
 *                                Purchasing LMR ng sariling department,
 *                                announcements, issued assets
 *              2. DEPARTMENT na Purchasing -> dagdag: buong company group,
 *                                update, assign, bulk, PO attachment, export
 *              3. USER TYPE admin -> buong Admin Portal. Nilalagay sa POSITION
 *                                niya (IT Manager, IT Staff, ...). Ang may
 *                                position na N/A: sa USER mismo.
 *                 Corporate Secretary sa Purchasing: dagdag na lahat ng company
 *              4. Walang department (N/A) -> sa USER mismo (hindi binabasa
 *                                ng Permissions ang group na N/A)
 *            Hindi nilalagyan ang ibang positions: sa v1, hindi position ang
 *            basehan, at mas malakas ang position kaysa department.
 *
 *            WALANG binubura o pinapalitan. Ang department / position / user
 *            na MAY rules na sa kaparehong portal ay nilalaktawan (sinet na
 *            iyon ng admin). Hindi ginagalaw ang mga Enforce switch.
 *
 *  GAMIT   : php scripts/migrate_permissions.php            (dry run lang)
 *            php scripts/migrate_permissions.php --apply    (isulat)
 *            php scripts/migrate_permissions.php --check    (suriin bawat user)
 *              --fill               dagdagan din ang group na may rules na
 *                                   (kulang lang; hindi pinapalitan ang ✕)
 *              --db NAME            ibang database (hal. test copy)
 *              --allow-non-staging  kailangan sa production
 *            Puwedeng ulitin.
 *
 *  DATA    : ITSM/includes/db.php; user_tb; shared/config/permissions.php
 *  OUTPUT  : Listahan ng ilalagay + pagsusuri: production access vs bago.
 *  ROLLBACK: Nagsusulat ang --apply ng ~/itsm_backups/rollback_permissions_*.sql
 *            (mga rule lang na nadagdag nito ang binubura).
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$apply = in_array('--apply', $argv, true);
$check = in_array('--check', $argv, true);
$fill  = in_array('--fill', $argv, true);
chdir(__DIR__ . '/../ITSM/admin');
require __DIR__ . '/../ITSM/includes/db.php';
if (($i = array_search('--db', $argv, true)) !== false && !empty($argv[$i + 1])) $conn->select_db($argv[$i + 1]);
$conn->set_charset('utf8mb4');
require_once __DIR__ . '/../ITSM/shared/config/permissions.php';
require_once __DIR__ . '/../ITSM/shared/config/purchasing.php';
require_once __DIR__ . '/../ITSM/shared/helpers/permissions.php';

function q(mysqli $c, string $sql) {
    $r = $c->query($sql);
    if ($r === false) { fwrite(STDERR, "SQL ERROR: {$c->error}\n$sql\n"); exit(1); }
    return $r;
}

$db = q($conn, 'SELECT DATABASE()')->fetch_row()[0];
echo "Database: $db" . ($apply ? '' : '  (walang isusulat)') . "\n";
if ($apply && stripos($db, 'staging') === false && !in_array('--allow-non-staging', $argv, true)) {
    fwrite(STDERR, "Hindi staging DB. Ihinto. (--allow-non-staging kung sigurado)\n");
    exit(1);
}
$hasTables = (int) q($conn, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'perm_rule_tb'")->fetch_row()[0];
if (!$hasTables) {
    if (!$apply) echo "Wala pang perm tables: gagawin ng --apply.\n";
    if ($check) exit("Wala pang masusuri.\n");
}
if ($apply && !perm_schema($conn)) { fwrite(STDERR, "Hindi magawa ang perm tables.\n"); exit(1); }

/* ---------------------------------------------------------------------------
 *  ACCESS SA PRODUCTION
 *  (shared/config/permissions.php ang listahan ng key)
 * ------------------------------------------------------------------------- */
$keysOf = static function (string $portal): array {
    $out = [];
    foreach (perm_catalog()[$portal]['modules'] as $m) $out = array_merge($out, array_keys($m['actions']));
    return $out;
};
$USER_KEYS  = $keysOf('user');
$ADMIN_KEYS = array_values(array_filter($keysOf('admin'), static fn($k) => strncmp($k, 'deploy.', 7) !== 0));   // Control Panel: wala sa production v1

// Lahat ng user ng User Portal. Nae-edit din ng lahat ang LMR No. sa production
// (add_purch_request.php), kaya kasama ang purch.edit_lmr_no.
$BASE  = array_merge(perm_builtin_presets()['requester'][2], ['purch.view_dept', 'purch.edit_lmr_no']);
// Purchasing. HINDI kasama: purch.view_all at purch.settings (wala sa production)
$PURCH = array_values(array_unique(array_merge($BASE, perm_builtin_presets()['purchasing'][2])));
foreach (array_merge($PURCH, $ADMIN_KEYS) as $k) if (perm_module_of($k) === '') { fwrite(STDERR, "Walang ganitong key: $k\n"); exit(1); }

/* ---------------------------------------------------------------------------
 *  SINO ANG LALAGYAN
 * ------------------------------------------------------------------------- */
$users = q($conn, 'SELECT user_id, fullname, TRIM(IFNULL(position,\'\')) p, TRIM(IFNULL(department,\'\')) d,
                          LOWER(TRIM(user_type)) t, is_active a FROM user_tb ORDER BY user_id')->fetch_all(MYSQLI_ASSOC);
$want = [];      // "scope|key" => [scope, pangalan, label, keys, ilang active user]
$put  = static function (string $scope, string $key, string $label, array $keys, bool $active) use (&$want) {
    $id = $scope . '|' . mb_strtolower($key);
    if (!isset($want[$id])) $want[$id] = ['scope' => $scope, 'key' => $key, 'label' => $label, 'keys' => [], 'n' => 0];
    $want[$id]['keys'] = array_values(array_unique(array_merge($want[$id]['keys'], $keys)));
    if ($active) $want[$id]['n']++;
};
foreach ($users as $u) {
    $on = (int) $u['a'] === 1;
    // Kasama ang department ng inactive (para hindi ma-lock out kapag ibinalik)
    $ukeys = purch_is_purchasing_dept($u['d']) ? $PURCH : $BASE;
    if (!perm_is_blank_group($u['d']))  $put('department', $u['d'], $u['d'], $ukeys, $on);
    elseif ($on)                        $put('user', (string) $u['user_id'], 'User: ' . $u['fullname'], $BASE, true);
    // Corporate Secretary sa Purchasing: lahat ng company (GitHub 64bb430). Position, kaya dala rin sa production
    if ($on && purch_is_purchasing_dept($u['d']) && stripos($u['p'], 'Corporate Secretary') === 0) $put('position', $u['p'], $u['p'], ['purch.view_all'], true);
    // Admin Portal
    if ($on && $u['t'] === 'admin') {
        if (!perm_is_blank_group($u['p'])) $put('position', $u['p'], $u['p'], $ADMIN_KEYS, true);
        else                               $put('user', (string) $u['user_id'], 'User: ' . $u['fullname'], $ADMIN_KEYS, true);
    } elseif ($on && $u['t'] !== 'user') {
        echo "PANSIN: {$u['fullname']} ay user type '{$u['t']}': i-set nang mano-mano (admin lang ang alam ng script).\n";
    }
}

/* Mga rule na mayroon na */
$have = [];
if ($hasTables || $apply) {
    foreach (q($conn, 'SELECT scope, LOWER(TRIM(scope_key)) k, perm_key, effect FROM perm_rule_tb')->fetch_all(MYSQLI_ASSOC) as $r)
        $have[$r['scope'] . '|' . $r['k']][$r['perm_key']] = (int) $r['effect'];
}

/* ---------------------------------------------------------------------------
 *  ILALAGAY
 * ------------------------------------------------------------------------- */
$add = [];
$portalOf = array_fill_keys($USER_KEYS, 'user') + array_fill_keys($ADMIN_KEYS, 'admin');
uasort($want, static fn($a, $b) => [$a['scope'], mb_strtolower($a['label'])] <=> [$b['scope'], mb_strtolower($b['label'])]);
if (!$check) {
    printf("\n%-11s %-46s %7s %7s\n", 'SCOPE', 'PANGALAN', 'ACTIVE', 'DAGDAG');
    foreach ($want as $id => $w) {
        $old = $have[$id] ?? [];
        $set = [];                                             // portal na may rules na
        foreach ($old as $k => $e) $set[$portalOf[$k] ?? ''] = true;
        $new = array_values(array_filter($w['keys'], static fn($k) => !isset($old[$k]) && ($fill || empty($set[$portalOf[$k]]))));
        foreach ($new as $k) $add[] = [$w['scope'], $w['key'], $k];
        $note = $new ? '' : ($old ? '  (may rules na, hindi ginalaw)' : '');
        printf("%-11s %-46s %7d %7d%s\n", $w['scope'], mb_strimwidth($w['label'], 0, 46, '…'), $w['n'], count($new), $note);
    }
    echo "\nKabuuan: " . count($add) . " na bagong rule sa " . count($want) . " na group / user.\n";
}

if ($apply && $add) {
    $undo = '';
    $conn->begin_transaction();
    $st = $conn->prepare('INSERT IGNORE INTO perm_rule_tb (scope, scope_key, perm_key, effect, updated_by) VALUES (?, ?, ?, 1, NULL)');
    $n = 0;
    foreach ($add as [$s, $k, $p]) {
        if (!$st->bind_param('sss', $s, $k, $p) || !$st->execute()) { $conn->rollback(); fwrite(STDERR, "SQL ERROR: {$st->error}\n"); exit(1); }
        if ($st->affected_rows === 1) { $n++; $undo .= "DELETE FROM perm_rule_tb WHERE rule_id = {$st->insert_id} AND updated_by IS NULL;\n"; }
    }
    $dir = (getenv('HOME') ?: '/home/administrator') . '/itsm_backups';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $f = $dir . '/rollback_permissions_' . $db . '_' . date('Ymd_His') . '.sql';
    if ($undo !== '' && file_put_contents($f, $undo) === false) { $conn->rollback(); fwrite(STDERR, "Hindi maisulat ang rollback file: walang binago.\n"); exit(1); }
    @chmod($f, 0600);
    $conn->commit();
    echo "Naisulat: $n rule. Rollback: $f\n";
}

/* ---------------------------------------------------------------------------
 *  PAGSUSURI: production access vs permission (bawat active user)
 * ------------------------------------------------------------------------- */
if ($apply || $check) {
    $bad = 0; $more = [];
    $live = array_values(array_filter($users, static fn($u) => (int) $u['a'] === 1));
    foreach ($live as $u) {
        $isAdmin = $u['t'] === 'admin';
        // Admin portal at User portal ay magkahiwalay na login sa production
        $sec     = purch_is_purchasing_dept($u['d']) && stripos($u['p'], 'Corporate Secretary') === 0 ? ['purch.view_all'] : [];
        $expect  = $isAdmin ? $ADMIN_KEYS : (purch_is_purchasing_dept($u['d']) ? array_merge($PURCH, $sec) : $BASE);
        $scopeK  = $isAdmin ? $ADMIN_KEYS : $USER_KEYS;
        $eff     = perm_effective($conn, (int) $u['user_id'])['perms'];
        $can     = array_values(array_filter($scopeK, static fn($k) => !empty($eff[$k]['allow'])));
        if ($lost = array_diff($expect, $can)) {
            $bad++;
            echo "KULANG : {$u['fullname']} ({$u['p']} / {$u['d']}): " . implode(', ', array_map(static fn($k) => "$k [" . ($eff[$k]['from'] ?? 'wala') . ']', $lost)) . "\n";
        }
        if ($x = array_diff($can, $expect)) $more[] = "SOBRA  : {$u['fullname']} ({$u['p']} / {$u['d']}): " . implode(', ', array_map(static fn($k) => "$k [" . $eff[$k]['from'] . ']', $x));
    }
    echo $more ? implode("\n", $more) . "\n" : '';
    echo "\nSinuri: " . count($live) . " active user. May kulang: $bad. May sobra (sinet ng admin dati): " . count($more) . ".\n";
    $off = array_values(array_diff(perm_all_modules(), perm_enforced_real($conn, true)));
    echo 'Naka-Enforce: ' . (implode(', ', perm_enforced_real($conn)) ?: 'wala') . "\nHindi naka-Enforce (dating patakaran): " . implode(', ', $off) . "\n";
    if ($check && $bad) exit(2);
}
if (!$apply && !$check) echo "DRY RUN lang. Walang binago. (--apply para isulat)\n";
