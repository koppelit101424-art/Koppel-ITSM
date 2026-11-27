<?php
/*
 * ============================================================================
 *  MIGRATION: TICKET READ STATE ("NEW" / "UPDATED" sa ticket list)
 * ============================================================================
 *  ANO ITO : 1. Bagong table na ticket_read_tb: kailan huling binuksan ng
 *               bawat staff ang bawat ticket.
 *            2. system_settings 'ticket_read_since': ang mga ticket na mas
 *               luma rito ay itinuturing nang nabasa (hindi biglang "NEW" ang
 *               lahat ng dating ticket). Walang backfill / walang binabagong data.
 *  GAMIT   : php scripts/migrate_ticket_read.php [--dry-run] [--allow-non-staging]
 *  ROLLBACK: DROP TABLE ticket_read_tb; DELETE FROM system_settings WHERE setting_key='ticket_read_since';
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$dry = in_array('--dry-run', $argv, true);
chdir(__DIR__ . '/../ITSM/admin');
require __DIR__ . '/../ITSM/includes/db.php';
$db = $conn->query('SELECT DATABASE()')->fetch_row()[0];
echo "Database: $db" . ($dry ? '  (DRY RUN)' : '') . "\n";
if (stripos($db, 'staging') === false && !in_array('--allow-non-staging', $argv, true)) { fwrite(STDERR, "Hindi staging DB.\n"); exit(1); }
$has = (int) $conn->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ticket_read_tb'")->fetch_row()[0];
$since = $conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'ticket_read_since'")->fetch_row()[0] ?? null;
echo 'ticket_read_tb: ' . ($has ? 'mayroon na' : 'gagawin') . '; ticket_read_since: ' . ($since ?: 'itatakda ngayon') . "\n";
if ($dry) { echo "DRY RUN lang.\n"; exit(0); }
if (!$has) {
    $conn->query("CREATE TABLE ticket_read_tb (
        user_id   INT(11) NOT NULL,
        ticket_id INT(11) NOT NULL,
        seen_at   DATETIME NOT NULL,
        PRIMARY KEY (user_id, ticket_id),
        KEY idx_tr_ticket (ticket_id)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
      COMMENT='Kailan huling binuksan ng user ang ticket (NEW / UPDATED sa listahan)'") or die("MALI: {$conn->error}\n");
}
if (!$since) {
    $cols = array_column($conn->query('SHOW COLUMNS FROM system_settings')->fetch_all(MYSQLI_ASSOC), 'Field');
    $st = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('ticket_read_since', NOW())");
    $st->execute() or die("MALI: {$conn->error}\n");
}
echo "Tapos.\n";
