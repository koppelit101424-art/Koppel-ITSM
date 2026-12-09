<?php
/*
 * ============================================================================
 *  MIGRATION: ASSET LEDGER (history, status, location, archive, audit)
 * ============================================================================
 *  ANO ITO : Inihahanda ang asset management (ITSM/admin/inventory/includes/
 *            asset_ledger.php), WALANG binubura o binabago na dating record:
 *              1. Bagong tables: asset_move_tb (history), asset_audit_tb,
 *                 asset_audit_scan_tb
 *              2. Bagong columns (NULL / 0 ang default):
 *                   item_tb.lifecycle, location_id, parent_desktop_id,
 *                   is_archived, archived_at, archived_by
 *                   item_type.tracking_mode (Consumables = consumable)
 *              3. History ng dating records (backfill, isang beses)
 *              4. Triggers itsm_asset_* (nagtatala ng bawat galaw, kahit
 *                 galing sa lumang code)
 *            Kusa rin itong ginagawa ng app sa unang gamit (asset_ready) at
 *            ng scripts/deploy/schema_boot.php. Ang script na ito ay para
 *            makita muna (--dry-run) at may verification.
 *
 *  GAMIT   : php scripts/migrate_asset_ledger.php --dry-run
 *            php scripts/migrate_asset_ledger.php
 *            (Ibang DB: --db <pangalan>; walang "staging" sa pangalan:
 *             --allow-non-staging)
 *
 *  DATA    : ITSM/includes/db.php
 *  OUTPUT  : Resulta + verification (bilang at checksum ng item_tb at
 *            transaction_tb: dapat HINDI nagbago).
 *  ROLLBACK: ~/itsm_backups/rollback_asset_ledger.sql (isinusulat dito)
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$dry = in_array('--dry-run', $argv, true);
chdir(__DIR__ . '/../ITSM/admin');
require __DIR__ . '/../ITSM/includes/db.php';
if (($i = array_search('--db', $argv, true)) !== false && !empty($argv[$i + 1])) $conn->select_db($argv[$i + 1]);
$conn->set_charset('utf8mb4');
require __DIR__ . '/../ITSM/admin/inventory/includes/asset_ledger.php';

function one(mysqli $c, string $sql) { $r = $c->query($sql); return $r ? ($r->fetch_row()[0] ?? null) : null; }
function snap(mysqli $c): array {
    $c->query('SET SESSION group_concat_max_len = 16777216');
    return [
        'items'  => (int) one($c, 'SELECT COUNT(*) FROM item_tb'),
        'it_sum' => one($c, "SELECT MD5(GROUP_CONCAT(CONCAT_WS('|', item_id, item_code, name, brand, model, IFNULL(serial_number,''), quantity, type_id, condition_id)
                             ORDER BY item_id SEPARATOR '#')) FROM item_tb"),
        'tx'     => (int) one($c, 'SELECT COUNT(*) FROM transaction_tb'),
        'tx_sum' => one($c, "SELECT MD5(GROUP_CONCAT(CONCAT_WS('|', transaction_id, item_id, user_id, action, quantity, action_date, date_returned, IFNULL(remarks,''))
                             ORDER BY transaction_id SEPARATOR '#')) FROM transaction_tb"),
        'ud'     => (int) one($c, 'SELECT COUNT(*) FROM user_desktop_tb'),
    ];
}

$db = one($conn, 'SELECT DATABASE()');
echo "Database: $db" . ($dry ? '  (DRY RUN)' : '') . "\n";
if (stripos($db, 'staging') === false && !in_array('--allow-non-staging', $argv, true)) {
    fwrite(STDERR, "Hindi staging DB. Ihinto. (--allow-non-staging kung sigurado)\n");
    exit(1);
}
$hasTable = (int) one($conn, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'asset_move_tb'");
$back     = $hasTable ? (int) one($conn, "SELECT COUNT(*) FROM asset_move_tb WHERE source = 'backfill'") : 0;
$trig     = (int) one($conn, "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE 'itsm\\_asset\\_%'");
$before = snap($conn);
echo "asset_move_tb: " . ($hasTable ? "mayroon na ($back backfill rows)" : 'gagawin') . "\n";
echo "triggers itsm_asset_*: $trig / " . count(asset_trigger_sql()) . "\n";
echo "item_tb: {$before['items']} | transaction_tb: {$before['tx']} | user_desktop_tb: {$before['ud']} (hindi gagalawin)\n";
if (!$hasTable || !$back) {
    $exp = (int) one($conn, 'SELECT COUNT(*) FROM item_tb') + (int) one($conn, 'SELECT COUNT(*) FROM transaction_tb')
         + (int) one($conn, "SELECT COUNT(*) FROM transaction_tb WHERE action = 'returned'")
         + (int) one($conn, 'SELECT COUNT(*) FROM desktop_tb') + (int) one($conn, 'SELECT COUNT(*) FROM user_desktop_tb');
    echo "backfill: mga $exp history rows ang idadagdag\n";
}
if ($dry) { echo "DRY RUN lang. Walang binago.\n"; exit(0); }

// Rollback SQL (bago gumawa)
$dir = (getenv('HOME') ?: '/tmp') . '/itsm_backups';
@mkdir($dir, 0700, true);
$rb = "-- Rollback ng asset ledger ($db, " . date('c') . ")\n";
foreach (array_keys(asset_trigger_sql()) as $t) $rb .= "DROP TRIGGER IF EXISTS `$t`;\n";
$rb .= "DROP TABLE IF EXISTS asset_audit_scan_tb, asset_audit_tb, asset_move_tb;\n"
     . "ALTER TABLE item_tb DROP COLUMN IF EXISTS lifecycle, DROP COLUMN IF EXISTS location_id, DROP COLUMN IF EXISTS parent_desktop_id,\n"
     . "  DROP COLUMN IF EXISTS is_archived, DROP COLUMN IF EXISTS archived_at, DROP COLUMN IF EXISTS archived_by;\n"
     . "ALTER TABLE item_type DROP COLUMN IF EXISTS tracking_mode;\n"
     . "DELETE FROM system_settings WHERE setting_key = 'asset_schema_v';\n";
file_put_contents("$dir/rollback_asset_ledger.sql", $rb);
@chmod("$dir/rollback_asset_ledger.sql", 0600);

$ok = asset_schema($conn);
$after = snap($conn);
echo "\nasset_schema: " . ($ok ? 'OK' : 'MAY MALI (tingnan ang System Logs)') . "\n";
foreach ($conn->query("SELECT action, COUNT(*) n FROM asset_move_tb GROUP BY action ORDER BY n DESC") as $r) printf("  %-20s %d\n", $r['action'], $r['n']);
echo "triggers: " . one($conn, "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE 'itsm\\_asset\\_%'") . "\n";
echo "\nVERIFICATION (bago -> pagkatapos; dapat pareho):\n";
$same = true;
foreach ($before as $k => $v) { $s = $v === $after[$k]; $same = $same && $s; printf("  %-7s %s -> %s %s\n", $k, $v, $after[$k], $s ? 'OK' : 'MALI'); }
echo "Rollback SQL: $dir/rollback_asset_ledger.sql\n";
echo ($ok && $same) ? "Tapos: OK\n" : "MAY MALI\n";
exit(($ok && $same) ? 0 : 1);
