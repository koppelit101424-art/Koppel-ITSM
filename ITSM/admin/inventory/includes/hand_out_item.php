<?php
/*
 * ============================================================================
 *  HAND OUT ITEM  (Borrow / Issue)
 * ============================================================================
 *  ANO ITO : Ang pag-save ng Borrow at Issue. Iisa ang proseso nila;
 *            "action" lang ang pinagkaiba sa transaction_tb.
 *
 *            Hinati sa dalawang hakbang para magamit din ng maramihang
 *            issue (crud/issue_items.php), kaya iisa ang tuntunin ng IT LMR,
 *            stock at reserba:
 *              hand_out_user_check()  -> aktibong user (kahit walang IT LMR)
 *              hand_out_line_check()  -> isang linya: item, qty, IT LMR (walang sinusulat)
 *              hand_out_line_write()  -> isang linya: bawas stock + record +
 *                                        link sa LMR (sa loob ng transaction)
 *
 *  GAMIT   : require_once __DIR__ . '/../includes/hand_out_item.php';
 *            hand_out_item($conn, 'borrowed');   // crud/borrow_item.php
 *            hand_out_item($conn, 'issued');     // crud/issue_item.php
 *
 *  DATA    : $_POST: item_id, user_id, quantity, remarks (additional info),
 *                    reason (Issue lang, REQUIRED; issuance_reason.php),
 *                    action_date (YYYY-MM-DD; Issue lang, optional sa Borrow),
 *                    lmr_request_id (Issue lang, OPTIONAL): IT LMR item na
 *                    pinagbibigyan. Naka-link ang issuance sa LMR
 *                    (request_issue_tb) at ang reserba ng LMR sa stock ay
 *                    ibinabalik muna, kaya isang beses lang nababawas.
 *                    lmr_status (Issue lang, kasama ng lmr_request_id): bagong
 *                    status ng LMR (default: proceed request). Pending /
 *                    Proceed Request / On Stock / Closed lang. Naka-record sa
 *                    request_logs (history ng LMR).
 *            Tables: item_tb (bawas stock), transaction_tb (bagong record),
 *                    user_tb (aktibong user lang; may IT LMR man o wala)
 *
 *  OUTPUT  : JSON (laging nag-e-exit)
 *              success -> { success: true, message, item_id, quantity_left, row_html }
 *              error   -> { success: false, message }  (403/404/409/422/500)
 *
 *  KALIGTASAN : Iisang transaction ang bawas ng stock at ang record. Ang
 *               bawas ay "quantity = quantity - N WHERE quantity >= N", kaya
 *               hindi magiging negatibo ang stock kahit dalawang beses
 *               ma-submit o sabay ang dalawang admin.
 * ============================================================================
 */

require_once __DIR__ . '/item_action_helpers.php';
require_once __DIR__ . '/../../ticket/includes/lmr_helpers.php';   // IT LMR link at reserba
require_once __DIR__ . '/asset_ledger.php';                           // status ng asset (In Repair, Missing ...)

if (!function_exists('hand_out_item')) {

    /* Error ng isang linya na may HTTP status (hal. 409 kulang ang stock) */
    class HandOutError extends RuntimeException {}

    /*
     * ------------------------------------------------------------------------
     *  hand_out_user_check()
     * ------------------------------------------------------------------------
     *  DATA   : $userId, $isIssue
     *  OUTPUT : ['user' => [...]|null, 'error' => '' | mensahe]
     * ------------------------------------------------------------------------
     */
    function hand_out_user_check(mysqli $conn, int $userId, bool $isIssue): array
    {
        $stmt = $conn->prepare('SELECT user_id, fullname FROM user_tb WHERE user_id = ? AND is_active = 1');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$user) {
            return ['user' => null, 'error' => 'Please select an active user.'];
        }
        // Kahit sinong aktibong user (optional na ang IT LMR)
        return ['user' => $user, 'error' => ''];
    }

    /*
     * ------------------------------------------------------------------------
     *  hand_out_line_check()  - isang linya, WALANG sinusulat
     * ------------------------------------------------------------------------
     *  DATA   : $line = ['item_id', 'quantity' (string), 'lmr_request_id', 'lmr_status']
     *  OUTPUT : ['item', 'quantity', 'lmr' (o null), 'lmr_id', 'lmr_key', 'reserved_here']
     *           o throw HandOutError(mensahe, http status)
     *           (lmr_rows() ay puwedeng gumawa ng table: tawagin BAGO ang transaction)
     * ------------------------------------------------------------------------
     */
    function hand_out_line_check(mysqli $conn, bool $isIssue, array $line): array
    {
        $itemId = (int) ($line['item_id'] ?? 0);
        $qtyRaw = trim((string) ($line['quantity'] ?? ''));
        $lmrId  = $isIssue ? (int) ($line['lmr_request_id'] ?? 0) : 0;
        $lmrKey = lmr_status_key($line['lmr_status'] ?? 'proceed request');

        $item = $itemId > 0 ? item_action_find($conn, $itemId) : null;
        if (!$item) {
            throw new HandOutError('Item not found. It may have been deleted.', 404);
        }
        if (!preg_match('/^[1-9]\d*$/', $qtyRaw)) {
            throw new HandOutError('Quantity must be at least 1.', 422);
        }
        $quantity = (int) $qtyRaw;

        // IT LMR (optional sa Issue): kapag may napili, dapat Pending pa ang request.
        // Walang LMR = libreng stock lang (ang naka-reserve sa LMR ay wala na sa quantity).
        $lmr = null;
        $reservedHere = 0;
        if ($lmrId > 0) {
            $lmr = lmr_rows($conn, [$lmrId])[0] ?? null;         // (gumagawa rin ng mga table kung wala pa)
            if (!$lmr) {
                throw new HandOutError('The selected IT LMR no longer exists. Please choose again.', 404);
            }
            if (lmr_status_key($lmr['status']) !== 'pending') {          // Pending lang ang puwedeng i-link
                throw new HandOutError('IT LMR ' . $lmr['lmr_no'] . ' is ' . lmr_status_label($lmr['status']) . '. Choose a pending request.', 422);
            }
            // Ang reserba ng LMR na ito sa item na ito ay magagamit sa issue
            $reservedHere = min($quantity, lmr_reserved_on($conn, $lmrId, $itemId));

            // Bagong status ng LMR (walang Rejected / Canceled dito: ibinabalik nila ang stock)
            $allowed = array_diff_key(lmr_statuses(), ['rejected' => 1, 'canceled' => 1]);
            if (!isset($allowed[$lmrKey])) {
                throw new HandOutError('Please choose a valid IT LMR status.', 422);
            }
        }

        // ASSET LEDGER (asset_ledger.php): bawal ibigay ang naka-Archive o may status
        // na In Repair / Missing / Retired / Disposed (palitan muna ang status)
        if ((int) ($item['is_archived'] ?? 0) === 1) {
            throw new HandOutError($item['item_code'] . ' (' . $item['name'] . ') is in the Archive. Restore it first.', 422);
        }
        $life = (string) ($item['lifecycle'] ?? '');
        if ($life !== '' || (int) ($item['condition_id'] ?? 0) === 4) {
            $lifeLabel = $life !== '' && function_exists('asset_state_label') ? asset_state_label($life) : 'Disposed';
            throw new HandOutError($item['item_code'] . ' (' . $item['name'] . ') is marked ' . $lifeLabel
                . '. Change its status to Normal first.', 422);
        }

        if ($quantity > (int) $item['quantity'] + $reservedHere) {
            $avail = (int) $item['quantity'] + $reservedHere;
            throw new HandOutError("Not enough stock. Only {$avail} left.", 409);
        }

        return ['item' => $item, 'quantity' => $quantity, 'lmr' => $lmr, 'lmr_id' => $lmrId,
                'lmr_key' => $lmrKey, 'reserved_here' => $reservedHere];
    }

    /*
     * ------------------------------------------------------------------------
     *  hand_out_line_write()  - isang linya, SA LOOB ng transaction ng tumawag
     * ------------------------------------------------------------------------
     *  DATA   : $chk     - sagot ng hand_out_line_check()
     *           $action  - 'issued' | 'borrowed'
     *           $userId, $remarks, $actionDate ('Y-m-d H:i:s')
     *           $issuanceId - issuance_tb (null = walang header / luma)
     *           $lmrDone - [request_id => true] mga LMR na nabago na ang
     *                      status sa batch na ito (isang beses lang bawat LMR)
     *           $refNo   - "Issuance #12" / "ISS-2026-00012" para sa history ng LMR
     *  OUTPUT : ['transaction_id', 'released' => [item_id => qty], 'status_changed' => bool]
     *           o throw HandOutError (hal. naubos ang stock habang bukas ang form)
     * ------------------------------------------------------------------------
     */
    function hand_out_line_write(mysqli $conn, array $chk, string $action, int $userId, string $remarks,
                                 string $actionDate, ?int $issuanceId, array &$lmrDone, string $refNo = '', string $reason = ''): array
    {
        $item     = $chk['item'];
        $itemId   = (int) $item['item_id'];
        $quantity = (int) $chk['quantity'];
        $lmr      = $chk['lmr'];
        $lmrId    = (int) $chk['lmr_id'];
        $lmrKey   = $chk['lmr_key'];
        $notReturned = '0000-00-00 00:00:00';      // kapareho ng dating tala ng "hindi pa naibabalik"

        // IT LMR: ibalik muna ang reserba (hanggang sa dami ng issue)
        $released = $lmr ? lmr_stock_release($conn, $lmrId, $quantity, $itemId) : [];

        $stmt = $conn->prepare('UPDATE item_tb SET quantity = quantity - ? WHERE item_id = ? AND quantity >= ?');
        $stmt->bind_param('iii', $quantity, $itemId, $quantity);
        $stmt->execute();
        $updated = $stmt->affected_rows;
        $stmt->close();
        if ($updated !== 1) {
            // Naubos ang stock (ibang admin, o parehong item sa ibang linya)
            $fresh = item_action_find($conn, $itemId);
            throw new HandOutError('Not enough stock for ' . $item['item_code'] . ' (' . $item['name'] . '). Only '
                . (int) ($fresh['quantity'] ?? 0) . ' left.', 409);
        }

        if ($issuanceId) {
            $stmt = $conn->prepare(
                'INSERT INTO transaction_tb (issuance_id, item_id, user_id, action, quantity, remarks, action_date, date_returned)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->bind_param('iiisisss', $issuanceId, $itemId, $userId, $action, $quantity, $remarks, $actionDate, $notReturned);
        } else {
            $stmt = $conn->prepare(
                'INSERT INTO transaction_tb (item_id, user_id, action, quantity, remarks, action_date, date_returned)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->bind_param('iisisss', $itemId, $userId, $action, $quantity, $remarks, $actionDate, $notReturned);
        }
        $stmt->execute();
        $transactionId = (int) $stmt->insert_id;
        $stmt->close();
        if ($reason !== '' && issuance_reason_ready($conn)) {        // walang issuance header: nasa record mismo
            $stmt = $conn->prepare('UPDATE transaction_tb SET reason = ?, date_returned = date_returned WHERE transaction_id = ?');
            $stmt->bind_param('si', $reason, $transactionId);
            $stmt->execute();
            $stmt->close();
        }

        $changed = false;
        if ($lmr) {
            lmr_link_issue($conn, $lmrId, $transactionId);

            // Status ng LMR (isang beses bawat LMR sa batch; may tala sa history)
            if (empty($lmrDone[$lmrId]) && lmr_status_key($lmr['status']) !== $lmrKey) {
                $newLabel = lmr_statuses()[$lmrKey]['label'];
                $stmt = $conn->prepare("UPDATE request_tb
                    SET status = ?, closed_date = IF(? = 'closed' AND closed_date IS NULL, NOW(), closed_date)
                    WHERE request_id = ?");
                $stmt->bind_param('ssi', $newLabel, $lmrKey, $lmrId);
                $stmt->execute();
                $stmt->close();

                $me      = (int) ($_SESSION['user_id'] ?? 0);
                $old     = (string) $lmr['status'];
                $comment = "Issued {$quantity} × {$item['name']} from Assets (" . ($refNo !== '' ? $refNo : "Issuance #{$transactionId}") . ')';
                $stmt = $conn->prepare('INSERT INTO request_logs (request_id, changed_by, old_status, new_status, comment) VALUES (?, ?, ?, ?, ?)');
                $stmt->bind_param('iisss', $lmrId, $me, $old, $newLabel, $comment);
                $stmt->execute();
                $stmt->close();
                $changed = true;
            }
            $lmrDone[$lmrId] = true;
        }

        return ['transaction_id' => $transactionId, 'released' => $released, 'status_changed' => $changed];
    }

    function hand_out_item(mysqli $conn, string $action): void
    {
        ob_start();
        item_action_require_admin();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            item_action_respond(['success' => false, 'message' => 'Invalid request.'], 405);
        }

        $isIssue = $action === 'issued';
        $verb    = $isIssue ? 'issued' : 'borrowed';

        /* ---------- 1. BASAHIN AT I-CHECK ANG FORM ---------- */
        $itemId  = (int) ($_POST['item_id'] ?? 0);
        $userId  = (int) ($_POST['user_id'] ?? 0);
        $qtyRaw  = item_action_post('quantity');
        $remarks = item_action_post('remarks');
        $date    = item_action_post('action_date');
        $reason  = $isIssue ? issuance_reason_post() : '';
        issuance_reason_ready($conn);                 // bago ang transaction (ALTER = kusang commit)

        if (!$itemId || !item_action_find($conn, $itemId)) {
            item_action_respond(['success' => false, 'message' => 'Item not found. It may have been deleted.'], 404);
        }

        $uc = hand_out_user_check($conn, $userId, $isIssue);
        $user = $uc['user'];
        $errors = $uc['error'] !== '' ? [$uc['error']] : [];
        if (!preg_match('/^[1-9]\d*$/', $qtyRaw)) {
            $errors[] = 'Quantity must be at least 1.';
        }
        if ($isIssue && $reason === '') {
            $errors[] = 'Please choose the reason of issuance.';
        }
        if ($isIssue && !item_action_valid_date($date)) {
            $errors[] = 'Date Issued is not a valid date.';
        }
        if (!$isIssue && $date !== '' && !item_action_valid_date($date)) {
            $errors[] = 'Date is not a valid date.';
        }
        if ($errors) {
            item_action_respond(['success' => false, 'message' => implode(' ', $errors)], 422);
        }

        try {
            $chk = hand_out_line_check($conn, $isIssue, [
                'item_id'        => $itemId,
                'quantity'       => $qtyRaw,
                'lmr_request_id' => $_POST['lmr_request_id'] ?? 0,
                'lmr_status'     => $_POST['lmr_status'] ?? 'proceed request',
            ]);
        } catch (HandOutError $e) {
            item_action_respond(['success' => false, 'message' => $e->getMessage()], $e->getCode() ?: 422);
        }
        $item     = $chk['item'];
        $quantity = $chk['quantity'];
        $lmr      = $chk['lmr'];
        $lmrId    = $chk['lmr_id'];
        $lmrKey   = $chk['lmr_key'];

        // Petsa: ang pinili + kasalukuyang oras (Manila). Walang pinili = ngayon.
        $now        = new DateTime('now', new DateTimeZone('Asia/Manila'));
        $actionDate = ($date !== '' ? $date : $now->format('Y-m-d')) . ' ' . $now->format('H:i:s');

        /* ---------- 2. I-SAVE (bawas stock + record, iisang transaction) ---------- */
        item_action_db_strict(true);
        $lmrDone = [];
        try {
            $conn->begin_transaction();
            $w = hand_out_line_write($conn, $chk, $action, $userId, $remarks, $actionDate, null, $lmrDone, '', $reason);
            $conn->commit();
        } catch (HandOutError $e) {
            $conn->rollback();
            item_action_db_strict(false);
            $fresh = item_action_find($conn, $itemId);
            item_action_respond(['success' => false, 'message' => 'Not enough stock. Only ' . (int) ($fresh['quantity'] ?? 0) . ' left.'], 409);
        } catch (Throwable $e) {
            $conn->rollback();
            item_action_db_strict(false);
            log_system('error', 'sql_error', ucfirst($verb) . ' item failed: ' . $e->getMessage(),
                ['item_id' => $itemId, 'user_id' => $userId], 'database');
            item_action_respond(['success' => false, 'message' => 'Could not save. Please try again.'], 500);
        }
        item_action_db_strict(false);
        $transactionId    = $w['transaction_id'];
        $released         = $w['released'];
        $lmrStatusChanged = $w['status_changed'];

        /* ---------- 3. LOG AT SAGOT ---------- */
        $left = (int) $item['quantity'] + ($released[$itemId] ?? 0) - $quantity;
        $lmrLabel = $lmr ? lmr_statuses()[$lmrKey]['label'] : '';
        $lmrNote  = $lmr ? ' for IT LMR ' . $lmr['lmr_no'] . ' (' . $lmr['item'] . ')'
                         . ($lmrStatusChanged ? '; status set to "' . $lmrLabel . '"' : '') : '';
        log_activity($isIssue ? 'issue' : 'borrow', 'inventory',
            "{$verb} {$quantity} × " . itsm_log_label($item['name'], $itemId) . ' to ' . itsm_log_label($user['fullname'], $userId) . $lmrNote,
            [
                'item_id'        => $itemId,
                'item_code'      => $item['item_code'],
                'user_id'        => $userId,
                'quantity'       => $quantity,
                'stock_left'     => $left,
                'transaction_id' => $transactionId,
                'reason'         => issuance_reason_label($reason),
                'remarks'        => $remarks,
                'lmr_request_id' => $lmr ? $lmrId : null,
                'lmr_released'   => $released ?? [],
                'lmr_status'     => $lmrStatusChanged ? $lmrLabel : null,
            ], 'success');

        item_action_respond([
            'success'       => true,
            'message'       => "Item {$verb} to {$user['fullname']}!" . ($lmr ? ' Linked to IT LMR ' . $lmr['lmr_no']
                               . ($lmrStatusChanged ? " (now {$lmrLabel})" : '') . '.' : ''),
            'item_id'       => $itemId,
            'quantity_left' => $left,
            'row_html'      => item_action_row_html($conn, $itemId),
        ]);
    }
}
