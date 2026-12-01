<?php
/*
 * ============================================================================
 *  REQUEST TYPE (iisang listahan ng Issuance at IT LMR)
 * ============================================================================
 *  ANO ITO : defective   = Defective Return : ibabalik lang ang sirang unit
 *            replacement = Replacement      : papalitan ang dating unit
 *            new         = New Request      : unang issue, walang dating unit
 *
 *  GAMIT   : request_types()             -> [key => label]
 *            request_type_label('new')   -> "New Request" ('' kapag wala)
 *
 *  DATA    : issuance_tb.reason, transaction_tb.reason, request_tb.request_type
 *  OUTPUT  : Tingnan sa bawat function.
 * ============================================================================
 */
if (!function_exists('request_types')) {
    function request_types(): array
    {
        return ['defective' => 'Defective Return', 'replacement' => 'Replacement', 'new' => 'New Request'];
    }

    function request_type_label(?string $key): string
    {
        return request_types()[(string) $key] ?? '';
    }
}
