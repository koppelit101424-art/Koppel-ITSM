<?php
/*
 * ============================================================================
 *  AUDIT INSTALL  (command line lang)
 * ============================================================================
 *  ANO ITO : Install / update / tanggal ng audit triggers
 *            (shared/helpers/audit_triggers.php).
 *  GAMIT   : php shared/helpers/audit_install.php            -> install / update
 *            php shared/helpers/audit_install.php --status   -> ilan ang naka-install
 *            php shared/helpers/audit_install.php --remove   -> tanggalin lahat
 *  DATA    : includes/db.php (database ng environment na ito)
 *  OUTPUT  : Text sa terminal
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/audit_triggers.php';
mysqli_report(MYSQLI_REPORT_OFF);

$db  = $conn->query('SELECT DATABASE()')->fetch_row()[0];
$arg = $argv[1] ?? '';
if ($arg === '--status') {
    echo "Database: $db\nAudit triggers installed: " . count(audit_installed($conn)) . "\n";
    exit(0);
}
if ($arg === '--remove') {
    echo "Database: $db\nRemoved " . audit_uninstall($conn) . " audit trigger(s).\n";
    exit(0);
}
// Logs: TEXT na description (para hindi maputol ang detalyadong log)
require_once __DIR__ . '/logger.php';
if ($ldb = itsm_log_db()) { itsm_log_upgrade($ldb); }
$r = audit_install($conn);
echo "Database: $db\nTables: {$r['tables']}\nTriggers created: {$r['ok']}\n";
foreach ($r['failed'] as $name => $err) echo "FAILED $name: $err\n";
exit($r['failed'] ? 1 : 0);
