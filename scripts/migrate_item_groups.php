<?php
/*
 * ============================================================================
 *  MIGRATION: ITEM GROUPS  (Keyboard -> maraming variant / unit)
 * ============================================================================
 *  ANO ITO : Nagdadagdag ng "group" sa inventory, WALANG binubura:
 *              1. Bagong table na item_group_tb (hal. "Keyboard", Peripherals)
 *              2. Bagong column na item_tb.group_id (NULL = mag-isang item)
 *              3. Ang mga item na pareho ang Type at Item name (2 o higit pa)
 *                 ay pinagsasama sa iisang group. Hindi binabago ang name,
 *                 brand, model, serial, qty o anumang dating value.
 *
 *  GAMIT   : php scripts/migrate_item_groups.php --dry-run   -> tingnan muna
 *            php scripts/migrate_item_groups.php             -> gawin na
 *            (Puwedeng ulitin: hindi nagdodoble ng group o column.)
 *
 *  DATA    : ITSM/includes/db.php (staging lang ang DB ng staging folder)
 *            item_tb, item_type
 *
 *  OUTPUT  : Listahan ng mga group at ang resulta ng verification
 *            (bilang ng items, kabuuang qty at checksum: dapat pareho).
 *            Kapag hindi pareho -> ROLLBACK ng data at error.
 *
 *  ROLLBACK: Tingnan ang ~/itsm_backups/rollback_item_groups.sql
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$dry = in_array('--dry-run', $argv, true);
chdir(__DIR__ . '/../ITSM/admin');
require __DIR__ . '/../ITSM/includes/db.php';
$conn->set_charset('utf8mb4');

function q(mysqli $c, string $sql) {
    $r = $c->query($sql);
    if ($r === false) { fwrite(STDERR, "SQL ERROR: {$c->error}\n$sql\n"); exit(1); }
    return $r;
}
function one(mysqli $c, string $sql) { return q($c, $sql)->fetch_row()[0] ?? null; }

// Pirma ng data na HINDI dapat magbago
function snapshot(mysqli $c): array {
    return [
        'items'    => (int) one($c, 'SELECT COUNT(*) FROM item_tb'),
        'qty'      => (int) one($c, 'SELECT IFNULL(SUM(quantity),0) FROM item_tb'),
        'tx'       => (int) one($c, 'SELECT COUNT(*) FROM transaction_tb'),
        'qr'       => (int) one($c, 'SELECT COUNT(*) FROM qr_tb'),
        'specs'    => (int) one($c, 'SELECT COUNT(*) FROM laptop_pc_specs'),
        'checksum' => one($c, "SELECT MD5(GROUP_CONCAT(CONCAT_WS('|',item_id,item_code,name,brand,model,IFNULL(serial_number,''),
                         IFNULL(description,''),quantity,IFNULL(date_received,''),type_id,condition_id) ORDER BY item_id SEPARATOR '#')) FROM item_tb"),
    ];
}

q($conn, 'SET SESSION group_concat_max_len = 16777216');
$db = one($conn, 'SELECT DATABASE()');
echo "Database: $db" . ($dry ? "  (DRY RUN - walang babaguhin)" : '') . "\n";
if (stripos($db, 'staging') === false && !in_array('--allow-non-staging', $argv, true)) {
    fwrite(STDERR, "Hindi staging DB. Ihinto. (--allow-non-staging kung sigurado)\n");
    exit(1);
}
$before = snapshot($conn);

// ---------------------------------------------------------------------------
//  Mga mabubuong group (pareho ang type at name, 2 o higit pa)
// ---------------------------------------------------------------------------
$hasCol = (int) one($conn, "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                            AND TABLE_NAME = 'item_tb' AND COLUMN_NAME = 'group_id'");
$where = $hasCol ? 'WHERE group_id IS NULL' : '';
$plan = q($conn, "SELECT type_id, LOWER(TRIM(name)) k, COUNT(*) n,
                         SUBSTRING_INDEX(GROUP_CONCAT(TRIM(name) ORDER BY item_id), ',', 1) first_name
                  FROM item_tb $where GROUP BY type_id, LOWER(TRIM(name)) HAVING n >= 2 ORDER BY n DESC")->fetch_all(MYSQLI_ASSOC);

$types = [];
foreach (q($conn, 'SELECT type_id, type_name FROM item_type')->fetch_all(MYSQLI_ASSOC) as $t) $types[$t['type_id']] = $t['type_name'];

// Pinakamadalas na baybay ng pangalan (hal. "Laptop" kaysa "laptop ")
$spell = function (int $type, string $key) use ($conn): string {
    $s = $conn->prepare('SELECT TRIM(name) v, COUNT(*) n FROM item_tb WHERE type_id = ? AND LOWER(TRIM(name)) = ?
                         GROUP BY TRIM(name) ORDER BY n DESC, v ASC LIMIT 1');
    $s->bind_param('is', $type, $key);
    $s->execute();
    return (string) $s->get_result()->fetch_row()[0];
};

echo "\nMga group na gagawin (Type / Item / ilang unit):\n";
$units = 0;
foreach ($plan as $p) {
    printf("  %-12s %-28s %3d\n", $types[$p['type_id']] ?? ('type ' . $p['type_id']), $spell((int) $p['type_id'], $p['k']), $p['n']);
    $units += $p['n'];
}
$single = (int) one($conn, 'SELECT COUNT(*) FROM item_tb') - $units - ($hasCol ? (int) one($conn, 'SELECT COUNT(*) FROM item_tb WHERE group_id IS NOT NULL') : 0);
echo "  => " . count($plan) . " group, $units unit; $single item ang mananatiling mag-isa (walang group)\n";

// Parehong pangalan sa magkaibang Type (hindi pinagsasama; para sa user)
$cross = q($conn, "SELECT LOWER(TRIM(i.name)) k, GROUP_CONCAT(DISTINCT t.type_name ORDER BY t.type_name SEPARATOR ', ') ts, COUNT(*) n
                   FROM item_tb i LEFT JOIN item_type t ON t.type_id = i.type_id
                   GROUP BY LOWER(TRIM(i.name)) HAVING COUNT(DISTINCT i.type_id) > 1")->fetch_all(MYSQLI_ASSOC);
if ($cross) {
    echo "\nPAALALA - parehong item sa magkaibang Type (hiwalay na group; ikaw ang magpapasya kung pagsasamahin):\n";
    foreach ($cross as $c) printf("  %-28s %s (%d)\n", $c['k'], $c['ts'], $c['n']);
}

if ($dry) { echo "\nDRY RUN lang. Walang binago.\n"; exit(0); }

// ---------------------------------------------------------------------------
//  1. SCHEMA (DDL: kusang naka-commit sa MariaDB; idempotent)
// ---------------------------------------------------------------------------
q($conn, "CREATE TABLE IF NOT EXISTS item_group_tb (
            group_id    INT(11) NOT NULL AUTO_INCREMENT,
            group_name  VARCHAR(100) NOT NULL,
            type_id     INT(11) UNSIGNED NOT NULL,
            description TEXT DEFAULT NULL,
            created_by  INT(11) DEFAULT NULL,
            created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (group_id),
            UNIQUE KEY uq_group_type_name (type_id, group_name),
            KEY idx_group_name (group_name)
          ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
          COMMENT='Uri ng item na may maraming unit/variant (hal. Keyboard). item_tb.group_id'");
if (!$hasCol) {
    q($conn, 'ALTER TABLE item_tb ADD COLUMN group_id INT(11) DEFAULT NULL AFTER type_id, ADD KEY idx_item_group (group_id)');
}
$hasFk = (int) one($conn, "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE()
                           AND TABLE_NAME = 'item_tb' AND CONSTRAINT_NAME = 'fk_item_group'");
if (!$hasFk) {
    q($conn, 'ALTER TABLE item_tb ADD CONSTRAINT fk_item_group FOREIGN KEY (group_id)
              REFERENCES item_group_tb (group_id) ON DELETE SET NULL ON UPDATE CASCADE');
}
echo "\nSchema: OK (item_group_tb, item_tb.group_id, fk_item_group)\n";

// ---------------------------------------------------------------------------
//  2. DATA (transaction; verification bago COMMIT)
// ---------------------------------------------------------------------------
$conn->begin_transaction();
try {
    $ins = $conn->prepare('INSERT INTO item_group_tb (group_name, type_id) VALUES (?, ?)
                           ON DUPLICATE KEY UPDATE group_id = LAST_INSERT_ID(group_id)');
    $upd = $conn->prepare('UPDATE item_tb SET group_id = ?, updated_at = updated_at
                           WHERE type_id = ? AND LOWER(TRIM(name)) = ? AND group_id IS NULL');
    $made = 0; $moved = 0;
    foreach ($plan as $p) {
        $type = (int) $p['type_id'];
        $name = $spell($type, $p['k']);
        $ins->bind_param('si', $name, $type);
        $ins->execute();
        $gid = (int) $conn->insert_id;
        if ($ins->affected_rows === 1) $made++;
        $upd->bind_param('iis', $gid, $type, $p['k']);
        $upd->execute();
        $moved += $upd->affected_rows;
    }

    $after = snapshot($conn);
    $bad = array_filter(array_keys($before), fn($k) => $before[$k] !== $after[$k]);
    if ($bad) throw new RuntimeException('Nagbago ang data: ' . implode(', ', $bad));

    $orphan = (int) one($conn, 'SELECT COUNT(*) FROM item_tb i LEFT JOIN item_group_tb g ON g.group_id = i.group_id
                                WHERE i.group_id IS NOT NULL AND g.group_id IS NULL');
    $mismatch = (int) one($conn, 'SELECT COUNT(*) FROM item_tb i JOIN item_group_tb g ON g.group_id = i.group_id
                                  WHERE i.type_id <> g.type_id OR LOWER(TRIM(i.name)) <> LOWER(g.group_name)');
    if ($orphan || $mismatch) throw new RuntimeException("May mali sa group links (orphan=$orphan, mismatch=$mismatch)");

    $conn->commit();
    echo "Data: $made bagong group, $moved item ang na-link.\n";
} catch (Throwable $e) {
    $conn->rollback();
    fwrite(STDERR, "ROLLBACK: " . $e->getMessage() . "\n");
    exit(1);
}

$final = snapshot($conn);
echo "\nVERIFICATION (bago -> pagkatapos):\n";
foreach ($before as $k => $v) printf("  %-9s %s -> %s %s\n", $k, $v, $final[$k], $v === $final[$k] ? 'OK' : 'MALI');
printf("  groups    %d, grouped items %d, standalone %d\n",
    one($conn, 'SELECT COUNT(*) FROM item_group_tb'),
    one($conn, 'SELECT COUNT(*) FROM item_tb WHERE group_id IS NOT NULL'),
    one($conn, 'SELECT COUNT(*) FROM item_tb WHERE group_id IS NULL'));
