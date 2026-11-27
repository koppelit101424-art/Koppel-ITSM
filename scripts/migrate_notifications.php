<?php
/*
 * ============================================================================
 *  MIGRATION: NOTIFICATIONS (bell sa itaas)
 * ============================================================================
 *  ANO ITO : Bagong table na notification_tb: isang row bawat tatanggap
 *            (hal. bagong announcement -> bawat aktibong user). Walang
 *            binabagong dating table.
 *
 *  GAMIT   : php scripts/migrate_notifications.php --dry-run
 *            php scripts/migrate_notifications.php
 *            (Puwedeng ulitin. Ibang DB na walang "staging": --allow-non-staging)
 *
 *  DATA    : ITSM/includes/db.php
 *  OUTPUT  : Resulta sa screen
 *  ROLLBACK: DROP TABLE notification_tb;
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$dry = in_array('--dry-run', $argv, true);
chdir(__DIR__ . '/../ITSM/admin');
require __DIR__ . '/../ITSM/includes/db.php';
$db = $conn->query('SELECT DATABASE()')->fetch_row()[0];
echo "Database: $db" . ($dry ? '  (DRY RUN)' : '') . "\n";
if (stripos($db, 'staging') === false && !in_array('--allow-non-staging', $argv, true)) {
    fwrite(STDERR, "Hindi staging DB. Ihinto. (--allow-non-staging kung sigurado)\n");
    exit(1);
}
$has = (int) $conn->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notification_tb'")->fetch_row()[0];
echo 'notification_tb: ' . ($has ? 'mayroon na' : 'gagawin') . "\n";
if ($dry || $has) { echo $dry ? "DRY RUN lang.\n" : "Walang gagawin.\n"; exit(0); }
$ok = $conn->query("CREATE TABLE notification_tb (
        notif_id   INT(11) NOT NULL AUTO_INCREMENT,
        user_id    INT(11) NOT NULL                COMMENT 'tatanggap',
        type       VARCHAR(30) NOT NULL            COMMENT 'hal. announcement',
        ref_id     INT(11) NOT NULL DEFAULT 0      COMMENT 'hal. announcement_id',
        actor_id   INT(11) DEFAULT NULL            COMMENT 'sino ang gumawa',
        title      VARCHAR(255) NOT NULL,
        body       VARCHAR(255) DEFAULT NULL,
        is_read    TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        read_at    DATETIME DEFAULT NULL,
        PRIMARY KEY (notif_id),
        UNIQUE KEY uq_notif_ref (user_id, type, ref_id),
        KEY idx_notif_user (user_id, is_read, notif_id),
        KEY idx_notif_ref (type, ref_id)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
      COMMENT='Notifications ng bell (isang row bawat tatanggap)'");
echo $ok ? "Tapos: notification_tb ginawa.\n" : "MALI: {$conn->error}\n";
exit($ok ? 0 : 1);
