<?php
/*
 * ============================================================================
 *  REASON OF ISSUANCE (Defective Return / Replacement / New Request)
 * ============================================================================
 *  ANO ITO : Ang pinipiling dahilan ng issuance (radio). Ang remarks ay
 *            additional info na lang. Parehong ayos ng remarks:
 *              issuance_tb.reason    -> maraming item (Issue Items, Edit Issuance)
 *              transaction_tb.reason -> isahang record (lumang Issue, Edit Transaction)
 *            Issue lang; ang Borrow ay walang reason (NULL).
 *
 *  GAMIT   : require_once __DIR__ . '/issuance_reason.php';
 *            issuance_reason_ready($conn)             -> BAGO ang begin_transaction()
 *            issuance_reason_fields('iiReason', true) -> HTML ng radio (required)
 *            issuance_reason_post()                   -> 'replacement' | '' (wala / mali)
 *            issuance_reason_text($reason, $remarks)  -> "Replacement" + remarks
 *
 *  DATA    : issuance_tb.reason, transaction_tb.reason ($_POST['reason'])
 *  OUTPUT  : Tingnan sa bawat function.
 * ============================================================================
 */
require_once __DIR__ . '/../../../shared/helpers/schema_column.php';
require_once __DIR__ . '/../../../shared/helpers/request_types.php';

if (!function_exists('issuance_reasons')) {

    function issuance_reasons(): array
    {
        return request_types();
    }

    /* May column na ba ang parehong table (idinadagdag kapag wala pa) */
    function issuance_reason_ready(mysqli $conn): bool
    {
        $t = itsm_column($conn, 'transaction_tb', 'reason', 'VARCHAR(20) NULL DEFAULT NULL');
        $h = !issuance_ready($conn) || itsm_column($conn, 'issuance_tb', 'reason', 'VARCHAR(20) NULL DEFAULT NULL');
        return $t && $h;
    }

    function issuance_reason_label(?string $reason): string
    {
        return issuance_reasons()[(string) $reason] ?? '';
    }

    /* Galing sa form; '' kapag walang pinili o hindi kilala */
    function issuance_reason_post(): string
    {
        $r = trim((string) ($_POST['reason'] ?? ''));
        return isset(issuance_reasons()[$r]) ? $r : '';
    }

    /* Para ipakita / i-print: reason muna, saka ang additional info */
    function issuance_reason_text(?string $reason, ?string $remarks): string
    {
        return implode("\n", array_filter([issuance_reason_label($reason), trim((string) $remarks)], static fn($v) => $v !== ''));
    }

    /* HTML ng mga radio (name="reason"); $id = unahan ng id, dapat natatangi sa page */
    function issuance_reason_fields(string $id, bool $required): string
    {
        $h = '<div class="issuance-reason" id="' . $id . 'Wrap">'
           . '<span class="form-label d-block" id="' . $id . 'Label">Reason of Issuance'
           . ($required ? ' <span class="text-danger">*</span>' : '') . '</span>'
           . '<div class="d-flex flex-wrap gap-3" role="radiogroup" aria-labelledby="' . $id . 'Label">';
        foreach (issuance_reasons() as $k => $label) {
            $h .= '<div class="form-check mb-0">'
                . '<input class="form-check-input" type="radio" name="reason" id="' . $id . '_' . $k . '" value="' . $k . '"' . ($required ? ' required' : '') . '>'
                . '<label class="form-check-label" for="' . $id . '_' . $k . '">' . $label . '</label></div>';
        }
        return $h . '</div></div>';
    }
}
