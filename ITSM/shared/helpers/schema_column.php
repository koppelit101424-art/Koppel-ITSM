<?php
/*
 * ============================================================================
 *  SCHEMA COLUMN - dagdag na column (isang beses lang)
 * ============================================================================
 *  ANO ITO : Idinadagdag ang isang column kapag wala pa. Dagdag lang at NULL
 *            ang default, kaya gumagana pa rin ang lumang code (iisang
 *            database ang Production 1 at 2). Walang binubura o binabago.
 *
 *  GAMIT   : itsm_column($conn, 'item_tb', 'date_purchased', 'DATE NULL DEFAULT NULL')
 *            MAHALAGA: tawagin BAGO ang begin_transaction() (ang ALTER ay
 *            kusang nagko-commit).
 *
 *  DATA    : SHOW COLUMNS / ALTER TABLE
 *  OUTPUT  : true = magagamit ang column; false = wala (hal. walang ALTER
 *            na karapatan; nakatala sa System Logs)
 * ============================================================================
 */
if (!function_exists('itsm_column')) {
    function itsm_column(mysqli $conn, string $table, string $column, string $definition): bool
    {
        static $done = [];
        $key = "$table.$column";
        if (isset($done[$key])) return $done[$key];

        $has = static function () use ($conn, $table, $column): bool {
            $r = $conn->query("SHOW COLUMNS FROM `$table` LIKE '" . $conn->real_escape_string($column) . "'");
            return $r && $r->num_rows > 0;
        };
        if (!$has()) {
            try {
                $conn->query("ALTER TABLE `$table` ADD COLUMN IF NOT EXISTS `$column` $definition");
            } catch (Throwable $e) {
                // itatala sa ibaba
            }
            if (!$has()) {
                if (function_exists('log_system')) {
                    log_system('error', 'schema_missing', "Could not add column $key: " . $conn->error, [], 'database');
                }
                return $done[$key] = false;
            }
        }
        return $done[$key] = true;
    }
}
