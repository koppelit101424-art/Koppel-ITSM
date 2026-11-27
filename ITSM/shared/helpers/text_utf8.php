<?php
/*
 * ============================================================================
 *  TEXT / UTF-8 (ñ, é, atbp.)
 * ============================================================================
 *  ANO ITO : "latin1" ang koneksyon ng system sa database, pero UTF-8 ang
 *            laman ng mga table. Kaya ang "ñ" ay dumarating sa PHP bilang
 *            isang byte na hindi UTF-8 (0xF1). Epekto:
 *              htmlspecialchars() -> BLANGKO ang buong text (nawawala ang pangalan)
 *              json_encode()      -> "�" (unknown character)
 *            Dito inaayos:
 *              itsm_utf8($v)       -> tamang UTF-8 para sa HTML / JSON
 *              itsm_utf8_deep($a)  -> pareho, para sa buong array (JSON)
 *              itsm_db_text($conn, $v) -> text na ise-save: kapag latin1 ang
 *                                    koneksyon, ipinapadala bilang latin1 para
 *                                    tama ang pagkaka-save (hindi "Ã±")
 *
 *  GAMIT   : require_once __DIR__ . '/../../shared/helpers/text_utf8.php';
 *            echo htmlspecialchars(itsm_utf8($row['fullname']));
 *
 *  OUTPUT  : Mga function lang.
 * ============================================================================
 */
if (!function_exists('itsm_utf8')) {

    function itsm_utf8($v)
    {
        if (!is_string($v) || $v === '' || mb_check_encoding($v, 'UTF-8')) return $v;
        return mb_convert_encoding($v, 'UTF-8', 'Windows-1252');
    }

    function itsm_utf8_deep($v)
    {
        if (is_array($v)) {
            foreach ($v as $k => $x) $v[$k] = itsm_utf8_deep($x);
            return $v;
        }
        return itsm_utf8($v);
    }

    function itsm_db_text(mysqli $conn, $v)
    {
        if (!is_string($v) || $v === '' || !preg_match('/[\x80-\xFF]/', $v)) return $v;     // ASCII lang: walang gagalawin
        $cs = strtolower((string) $conn->character_set_name());
        if ($cs !== 'latin1' || !mb_check_encoding($v, 'UTF-8')) return $v;
        return mb_convert_encoding($v, 'Windows-1252', 'UTF-8');
    }
}
