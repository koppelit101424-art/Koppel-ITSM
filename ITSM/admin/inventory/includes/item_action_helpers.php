<?php
/*
 * ============================================================================
 *  ITEM ACTION HELPERS
 * ============================================================================
 *  ANO ITO : Mga function na pinagsasaluhan ng AJAX endpoints ng Edit, Borrow
 *            at Issue (at ng get_item na nagbibigay ng laman ng form).
 *
 *  GAMIT   : require_once __DIR__ . '/../includes/item_action_helpers.php';
 *
 *            item_action_require_admin();           // admin lang
 *            item_action_respond(['success' => true, ...]);
 *            item_action_db_strict(true);           // SQL error = exception
 *            $html = item_action_row_html($conn, $itemId);
 *
 *  DATA    : $_SESSION['user_type'], $conn (includes/db.php)
 *
 *  OUTPUT  : JSON na sagot (laging may "success" at "message"), at ang
 *            bagong <tr> ng item mula sa inventory_row.php.
 * ============================================================================
 */

require_once __DIR__ . '/inventory_row.php';

if (!function_exists('item_action_respond')) {

    /*
     * ------------------------------------------------------------------------
     *  item_action_respond()
     * ------------------------------------------------------------------------
     *  ANO ITO : Ipadala ang JSON at huminto. Tinatapon muna ang anumang
     *            ligaw na output (hal. warning) para malinis na JSON lang.
     *  DATA    : $data   - laman ng sagot
     *            $status - HTTP status (200, 403, 404, 409, 422, 500)
     *  OUTPUT  : JSON + HTTP status; exit
     * ------------------------------------------------------------------------
     */
    function item_action_respond(array $data, int $status = 200): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        item_action_db_strict(false);
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    /* Admin lang ang pwedeng mag-edit / borrow / issue (kapareho ng right-click menu). */
    function item_action_require_admin(): void
    {
        if (($_SESSION['user_type'] ?? '') !== 'admin') {
            item_action_respond(['success' => false, 'message' => 'Only admins can do this.'], 403);
        }
    }

    /*
     * ------------------------------------------------------------------------
     *  item_action_db_strict()
     * ------------------------------------------------------------------------
     *  ANO ITO : true  = bawat pumalyang query ay magta-throw (para gumana ang
     *                    rollback ng transaction)
     *            false = balik sa normal ng system (warning lang; ito ang
     *                    inaasahan ng logger at ng ibang page)
     * ------------------------------------------------------------------------
     */
    function item_action_db_strict(bool $on): void
    {
        mysqli_report($on ? (MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT) : MYSQLI_REPORT_ERROR);
    }

    /* Isang item (item_tb lang), o null kapag wala. */
    function item_action_find(mysqli $conn, int $itemId): ?array
    {
        $stmt = $conn->prepare('SELECT * FROM item_tb WHERE item_id = ?');
        $stmt->bind_param('i', $itemId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }

    /* Bagong <tr> ng item, gamit ang parehong query ng table (o '' kapag wala). */
    function item_action_row_html(mysqli $conn, int $itemId): string
    {
        $stmt = $conn->prepare(inventory_base_sql() . ' AND i.item_id = ?');
        $stmt->bind_param('i', $itemId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ? inventory_row_html($row) : '';
    }

    /* "2026-11-13" na totoong petsa? */
    function item_action_valid_date(string $date): bool
    {
        $d = DateTime::createFromFormat('Y-m-d', $date);
        return $d && $d->format('Y-m-d') === $date;
    }

    /* POST value bilang trimmed string ('' kapag wala o hindi string). */
    function item_action_post(string $key): string
    {
        return is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
    }
}
