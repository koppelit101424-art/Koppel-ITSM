<?php
/*
 * ============================================================================
 *  DEPLOY - SCHEMA BOOT (command line lang)
 * ============================================================================
 *  ANO ITO : Pinapatakbo ang mga "gumawa ng table kung wala" na function ng app
 *            (kasama ang backfill at seed nila) sa isang database, para handa na
 *            ang structure bago may gumamit.
 *  GAMIT   : ITSM_CONFIG_DIR=<folder> php scripts/deploy/schema_boot.php <database>
 *  DATA    : ITSM/includes/db.php ; dapat tugma ang <database> sa config
 *  OUTPUT  : Listahan ng natapos. Exit 1 kapag may pumalya.
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$app = dirname(__DIR__, 2) . '/ITSM';
chdir($app . '/admin');
require $app . '/includes/db.php';
$db = $conn->query('SELECT DATABASE()')->fetch_row()[0];
if ($db !== ($argv[1] ?? '')) { fwrite(STDERR, "Expected database {$argv[1]}, connected to $db.\n"); exit(1); }
$bad = 0;
foreach ([
    ['shared/helpers/permissions.php', 'perm_schema'], ['shared/help/lib.php', 'help_schema'], ['shared/helpers/ticket_chat.php', 'tc_schema'],
    ['shared/helpers/signature.php', 'sig_schema'], ['shared/helpers/announcements.php', 'an_schema'], ['shared/about/lib.php', 'ab_schema'],
    ['shared/feedback/lib.php', 'fb_schema'], ['shared/purchasing/lmr_schema.php', 'purch_lmr_schema'], ['admin/inventory/includes/credential_data.php', 'cred_schema'], ['shared/auth/login_flow.php', 'login_schema'], ['shared/helpers/integrations.php', 'integ_schema'], ['shared/helpers/lmr_approval.php', 'la_schema'], ['shared/purchasing/purch_approval.php', 'pa_schema'], ['admin/inventory/includes/asset_ledger.php', 'asset_schema'], ['shared/profile/profile_lib.php', 'pf_schema'],
] as [$f, $fn]) {
    try {
        if (!is_file("$app/$f")) continue;
        if ($fn === 'perm_schema') require_once "$app/shared/config/permissions.php";
        if ($fn === 'purch_lmr_schema') require_once "$app/shared/config/purchasing.php";
        require_once "$app/$f";
        $fn($conn);
        echo "ok $fn\n";
    } catch (Throwable $e) { fwrite(STDERR, "FAILED $fn: {$e->getMessage()}\n"); $bad = 1; }
}
exit($bad);
