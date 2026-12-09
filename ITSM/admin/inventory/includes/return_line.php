<?php
/*
 * ============================================================================
 *  RETURN LINE (pagbalik ng isang item; ginagamit ng isa o maramihang Return)
 * ============================================================================
 *  ANO ITO : Iisang tuntunin ng Return para sa:
 *              - crud/return_item.php  (isang item)
 *              - crud/return_items.php (ilang item ng isang issuance)
 *            Buong balik  -> action "returned", date_returned, remarks
 *            Bahagya lang -> hinahati ang record: ang orihinal = naiwan sa
 *                            user; bagong "returned" na row (kasama ang
 *                            issuance_id at ang link sa IT LMR)
 *            Laging: stock ng item + ibinalik na quantity.
 *
 *  GAMIT   : require_once __DIR__ . '/return_line.php';
 *            $old = return_line_check($conn, $id, $qty);   // walang sinusulat
 *            $r   = return_line_write($conn, $old, $qty, $date, $remarks);  // sa loob ng transaction
 *
 *  DATA    : transaction_tb, item_tb.quantity, request_issue_tb
 *  OUTPUT  : return_line_check -> transaction (trans_find) o throw ReturnLineError
 *            return_line_write -> ['partial' => bool, 'new_id' => int, 'item_id' => int, 'left' => int]
 * ============================================================================
 */
require_once __DIR__ . '/trans_row.php';
require_once __DIR__ . '/issuance_helpers.php';

if (!function_exists('return_line_check')) {

    class ReturnLineError extends RuntimeException {}

    function return_line_check(mysqli $conn, int $id, int $qty): array
    {
        $old = $id > 0 ? trans_find($conn, $id) : null;
        if (!$old) {
            throw new ReturnLineError('Transaction not found. It may have been deleted.', 404);
        }
        if (trans_is_returned($old) || $old['action'] === 'returned') {
            throw new ReturnLineError(($old['item_name'] ?? 'This item') . ' was already returned.', 409);
        }
        $max = (int) $old['quantity'];
        if ($qty < 1 || $qty > $max) {
            throw new ReturnLineError("Quantity Returned for " . ($old['item_name'] ?? 'the item') . " must be from 1 to {$max}.", 422);
        }
        return $old;
    }

    function return_line_write(mysqli $conn, array $old, int $qty, string $date, string $remarks, string $historyNote = ''): array
    {
        // ASSET HISTORY (asset_ledger.php): remarks ng pagbalik, kahit nasa issuance ito naka-save
        $histNote = trim($historyNote !== '' ? $historyNote : $remarks);
        $conn->query('SET @asset_note = ' . ($histNote === '' ? 'NULL' : "'" . $conn->real_escape_string(mb_substr($histNote, 0, 2000)) . "'"));
        $id      = (int) $old['transaction_id'];
        $max     = (int) $old['quantity'];
        $itemId  = (int) $old['item_id'];
        $partial = $qty < $max;                 // may naiwan pa sa user
        $newId   = 0;

        if ($partial) {
            // Orihinal = ang naiwan sa user; bagong row = ang naibalik
            $left = $max - $qty;
            // date_returned ay may "ON UPDATE CURRENT_TIMESTAMP": itakda nang tahasan
            // (asset history: ang "returned" na row sa ibaba ang itatala; tahimik ang bawas dito)
            $conn->query('SET @asset_quiet = 1');
            $stmt = $conn->prepare('UPDATE transaction_tb SET quantity = ?, date_returned = date_returned, action_date = action_date WHERE transaction_id = ?');
            $stmt->bind_param('ii', $left, $id);
            $stmt->execute();
            $stmt->close();
            $conn->query('SET @asset_quiet = NULL');

            // (kasama ang issuance_id: nananatili sa parehong issuance ang naibalik na bahagi)
            $stmt = issuance_ready($conn)
                ? $conn->prepare("INSERT INTO transaction_tb (issuance_id, item_id, user_id, action, quantity, remarks, action_date, date_returned)
                                    SELECT issuance_id, item_id, user_id, 'returned', ?, ?, action_date, ? FROM transaction_tb WHERE transaction_id = ?")
                : $conn->prepare("INSERT INTO transaction_tb (item_id, user_id, action, quantity, remarks, action_date, date_returned)
                                    SELECT item_id, user_id, 'returned', ?, ?, action_date, ? FROM transaction_tb WHERE transaction_id = ?");
            $stmt->bind_param('issi', $qty, $remarks, $date, $id);
            $stmt->execute();
            $newId = (int) $stmt->insert_id;
            $stmt->close();

            // Naka-link sa IT LMR: i-link din ang naibalik na bahagi
            $stmt = $conn->prepare('INSERT INTO request_issue_tb (request_id, transaction_id, linked_by)
                                    SELECT request_id, ?, linked_by FROM request_issue_tb WHERE transaction_id = ?');
            $stmt->bind_param('ii', $newId, $id);
            $stmt->execute();
            $stmt->close();
        } else {
            $stmt = $conn->prepare("UPDATE transaction_tb SET action = 'returned', quantity = ?, date_returned = ?, remarks = ? WHERE transaction_id = ?");
            $stmt->bind_param('issi', $qty, $date, $remarks, $id);
            $stmt->execute();
            $stmt->close();
        }

        $stmt = $conn->prepare('UPDATE item_tb SET quantity = quantity + ? WHERE item_id = ?');
        $stmt->bind_param('ii', $qty, $itemId);
        $stmt->execute();
        $stmt->close();
        $conn->query('SET @asset_note = NULL');

        return ['partial' => $partial, 'new_id' => $newId, 'item_id' => $itemId, 'left' => $max - $qty];
    }
}
