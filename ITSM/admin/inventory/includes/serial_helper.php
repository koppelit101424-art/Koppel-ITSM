<?php
/*
 * ============================================================================
 *  SERIAL NUMBER HELPER
 * ============================================================================
 *  ANO ITO : Iisang tuntunin para sa serial number ng item:
 *              - blank, "none", "n/a", "na", "null", "-" ... = walang serial
 *                -> laging "N/A" ang nase-save sa DB
 *              - "N/A" ay HINDI sinusuri kung doble (marami ang walang serial)
 *
 *  GAMIT   : require_once __DIR__ . '/../includes/serial_helper.php';
 *              $serial = item_normalize_serial($_POST['serial_number'] ?? '');
 *              if (item_has_serial($serial)) { ...duplicate check... }
 *
 *  DATA    : text na tinype ng user
 *
 *  OUTPUT  : item_normalize_serial() -> "N/A" o ang serial na naka-UPPERCASE
 *            item_has_serial()       -> true kapag totoong serial (hindi N/A)
 * ============================================================================
 */

if (!defined('ITEM_NO_SERIAL')) {
    define('ITEM_NO_SERIAL', 'N/A');
}

if (!function_exists('item_normalize_serial')) {

    function item_normalize_serial($value): string
    {
        $serial = strtoupper(trim((string) $value));

        // Mga paraan ng pagsabing "walang serial"
        $none = ['', 'N/A', 'NA', 'N.A', 'N.A.', 'N / A', 'NONE', 'NULL', 'NIL', '-', '--', '---', 'NO SERIAL'];

        return in_array($serial, $none, true) ? ITEM_NO_SERIAL : $serial;
    }

    function item_has_serial(string $serial): bool
    {
        return item_normalize_serial($serial) !== ITEM_NO_SERIAL;
    }
}
