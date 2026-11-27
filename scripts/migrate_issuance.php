<?php
/*
 * ============================================================================
 *  MIGRATION: ISSUANCE (maraming item sa iisang issue / borrow)
 * ============================================================================
 *  ANO ITO : Nagdadagdag ng "issuance" (header) para sa isang pagbibigay ng
 *            items sa user, WALANG binubura o binabago na dating record:
 *              1. Bagong table na issuance_tb (Issuance No., user, petsa,
 *                 remarks, sino ang gumawa)
 *              2. Bagong column na transaction_tb.issuance_id
 *              3. issuance_tb.remarks / return_remarks: IISANG remarks bawat
 *                 issuance (at bawat pagbalik), hindi kinokopya sa bawat item
 *                 (NULL = dating record / isang item lang)
 *            Ang bawat item ay transaction_tb row pa rin (gaya ng dati), kaya
 *            gumagana pa rin ang Return, Edit, Print, IT LMR at User Assets.
 *            Walang hinuhulaang lumang record (hindi pinagsasama ang dati).
 *
 *  GAMIT   : php scripts/migrate_issuance.php --dry-run
 *            php scripts/migrate_issuance.php
 *            (Puwedeng ulitin. Ibang DB na walang "staging" sa pangalan:
 *             --allow-non-staging)
 *
 *  DATA    : ITSM/includes/db.php; transaction_tb
 *  OUTPUT  : Resulta + verification (bilang at checksum ng transaction_tb).
 *  ROLLBACK: ~/itsm_backups/rollback_issuance.sql
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$dry = in_array('--dry-run', $argv, true);
chdir(__DIR__ . '/../ITSM/admin');
require __DIR__ . '/../ITSM/includes/db.php';
if (($i = array_search('--db', $argv, true)) !== false && !empty($argv[$i + 1])) $conn->select_db($argv[$i + 1]);   // hal. test copy
$conn->set_charset('utf8mb4');

function q(mysqli $c, string $sql) {
    $r = $c->query($sql);
    if ($r === false) { fwrite(STDERR, "SQL ERROR: {$c->error}\n$sql\n"); exit(1); }
    return $r;
}
function one(mysqli $c, string $sql) { return q($c, $sql)->fetch_row()[0] ?? null; }
function snap(mysqli $c): array {
    return [
        'tx'     => (int) one($c, 'SELECT COUNT(*) FROM transaction_tb'),
        'tx_sum' => one($c, "SELECT MD5(GROUP_CONCAT(CONCAT_WS('|',transaction_id,item_id,user_id,action,quantity,action_date,date_returned,IFNULL(remarks,''))
                              ORDER BY transaction_id SEPARATOR '#')) FROM transaction_tb"),
    ];
}

q($conn, 'SET SESSION group_concat_max_len = 16777216');
$db = one($conn, 'SELECT DATABASE()');
echo "Database: $db" . ($dry ? '  (DRY RUN)' : '') . "\n";
if (stripos($db, 'staging') === false && !in_array('--allow-non-staging', $argv, true)) {
    fwrite(STDERR, "Hindi staging DB. Ihinto. (--allow-non-staging kung sigurado)\n");
    exit(1);
}
$before = snap($conn);
$hasTable = (int) one($conn, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'issuance_tb'");
$hasCol   = (int) one($conn, "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'transaction_tb' AND COLUMN_NAME = 'issuance_id'");
echo "issuance_tb: " . ($hasTable ? 'mayroon na' : 'gagawin') . "; transaction_tb.issuance_id: " . ($hasCol ? 'mayroon na' : 'idadagdag') . "\n";
echo "transaction_tb: {$before['tx']} record (hindi gagalawin; NULL ang issuance_id ng mga dati)\n";
$hasRet0 = $hasTable ? (int) one($conn, "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'issuance_tb' AND COLUMN_NAME = 'return_remarks'") : 0;
echo "issuance_tb.return_remarks: " . ($hasRet0 ? 'mayroon na' : 'idadagdag') . "\n";
if ($dry) { echo "DRY RUN lang. Walang binago.\n"; exit(0); }

q($conn, "CREATE TABLE IF NOT EXISTS issuance_tb (
            issuance_id INT(11) NOT NULL AUTO_INCREMENT,
            issuance_no VARCHAR(30) DEFAULT NULL,
            user_id     INT(11) NOT NULL,
            action      ENUM('issued','borrowed') NOT NULL,
            action_date DATETIME NOT NULL,
            remarks     TEXT DEFAULT NULL,
            created_by  INT(11) DEFAULT NULL,
            created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (issuance_id),
            UNIQUE KEY uq_issuance_no (issuance_no),
            KEY idx_issuance_user (user_id)
          ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
          COMMENT='Isang pagbibigay ng isa o maraming item sa user. Mga item: transaction_tb.issuance_id'");
if (!$hasCol) {
    // date_returned / action_date: ON UPDATE ang date_returned, pero ALTER ADD COLUMN ay hindi nag-a-update ng rows
    q($conn, 'ALTER TABLE transaction_tb ADD COLUMN issuance_id INT(11) DEFAULT NULL AFTER transaction_id, ADD KEY idx_tx_issuance (issuance_id)');
}
// Remarks ng pagbalik (Return Items): iisa bawat pagbalik, nasa issuance (hindi sa bawat item)
$hasRet = (int) one($conn, "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'issuance_tb' AND COLUMN_NAME = 'return_remarks'");
if (!$hasRet) {
    q($conn, 'ALTER TABLE issuance_tb ADD COLUMN return_remarks TEXT DEFAULT NULL AFTER remarks');
}
$hasFk = (int) one($conn, "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE()
                           AND TABLE_NAME = 'transaction_tb' AND CONSTRAINT_NAME = 'fk_tx_issuance'");
if (!$hasFk) {
    q($conn, 'ALTER TABLE transaction_tb ADD CONSTRAINT fk_tx_issuance FOREIGN KEY (issuance_id)
              REFERENCES issuance_tb (issuance_id) ON DELETE SET NULL ON UPDATE CASCADE');
}

$after = snap($conn);
echo "\nVERIFICATION (bago -> pagkatapos):\n";
$ok = true;
foreach ($before as $k => $v) { $same = $v === $after[$k]; $ok = $ok && $same; printf("  %-7s %s -> %s %s\n", $k, $v, $after[$k], $same ? 'OK' : 'MALI'); }
echo $ok ? "Tapos: OK\n" : "MAY MALI - tingnan ang backup\n";
exit($ok ? 0 : 1);
