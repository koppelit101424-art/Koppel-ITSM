<?php
/*
 * ============================================================================
 *  DATE PURCHASED NG ASSET
 * ============================================================================
 *  ANO ITO : Petsa kung kailan BINILI ang item (iba sa Date Received).
 *            Optional; blangko = walang record. Ginagamit din ng IT LMR print
 *            form (date of purchase ng lumang unit).
 *
 *  GAMIT   : require_once __DIR__ . '/item_purchased.php';
 *            item_purchased_ready($conn)            -> BAGO ang begin_transaction()
 *            item_purchased_valid('2026-11-20')     -> true ('' ay tanggap)
 *            item_purchased_save($conn, 5, '2026-11-20')   ('' = alisin)
 *
 *  DATA    : item_tb.date_purchased (DATE NULL)
 *  OUTPUT  : Tingnan sa bawat function.
 * ============================================================================
 */
require_once __DIR__ . '/../../../shared/helpers/schema_column.php';

if (!function_exists('item_purchased_ready')) {

    function item_purchased_ready(mysqli $conn): bool
    {
        return itsm_column($conn, 'item_tb', 'date_purchased', 'DATE NULL DEFAULT NULL');
    }

    /* Blangko o tamang petsa na hindi lampas sa araw na ito */
    function item_purchased_valid($date): bool
    {
        $date = trim((string) $date);
        if ($date === '') return true;
        $d = DateTime::createFromFormat('Y-m-d', $date);
        return $d && $d->format('Y-m-d') === $date && $date <= date('Y-m-d') && $date >= '1990-01-01';
    }

    function item_purchased_save(mysqli $conn, int $itemId, string $date): void
    {
        if (!item_purchased_ready($conn)) return;
        $s = $conn->prepare("UPDATE item_tb SET date_purchased = NULLIF(?, '') WHERE item_id = ?");
        $s->bind_param('si', $date, $itemId);
        $s->execute();
        $s->close();
    }
}
