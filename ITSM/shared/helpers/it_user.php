<?php
/*
 * ============================================================================
 *  IT USER - IT department ba ang naka-login
 * ============================================================================
 *  ANO ITO : Ginagamit ng print forms: ang "IT reco" box (huling column) ay
 *            naka-print lang para sa IT.
 *  GAMIT   : itsm_is_it_user($conn, $userId)
 *  DATA    : user_tb.department (hal. Information Technology, I.T Department,
 *            Information Technology & Purchasing)
 *  OUTPUT  : bool
 * ============================================================================
 */
if (!function_exists('itsm_is_it_user')) {
    function itsm_is_it_user(mysqli $conn, int $userId): bool
    {
        $st = $conn->prepare('SELECT department FROM user_tb WHERE user_id = ?');
        if (!$st) return false;
        $st->bind_param('i', $userId);
        $st->execute();
        $d = (string) ($st->get_result()->fetch_row()[0] ?? '');
        $st->close();
        return (bool) preg_match('/\binformation technology\b|\bI\.?T\b/i', $d);
    }
}
