<?php
/*
 * ============================================================================
 *  DEPLOY - ALING PRODUCTION ITO (1 o 2)
 * ============================================================================
 *  ANO ITO : Dalawang kopya ng code, iisang link (/Koppel-ITSM/). Ang router ang
 *            pumipili; dito nilalagay ang cookie na ITSM_SLOT para manatili ang
 *            naka-login sa version na pinasukan niya hanggang mag-log out, at
 *            nagtatala kung ilan pa ang gumagamit ng bawat isa.
 *            Sa staging o kapag iisa pa ang production: walang ginagawa.
 *  GAMIT   : auth.php (dalawang portal): itsm_slot_suffix(), itsm_slot_boot()
 *  DATA    : pangalan ng folder (Koppel-ITSM-1 / -2) ; /var/www/koppel-itsm-slots
 *  OUTPUT  : header X-ITSM-Slot ; cookie ; presence file
 * ============================================================================
 */
if (!defined('ITSM_SLOTS_DIR')) define('ITSM_SLOTS_DIR', getenv('ITSM_SLOTS_DIR') ?: '/var/www/koppel-itsm-slots');

if (!function_exists('itsm_slot')) {

    /* 1, 2, o 0 (staging / iisang production) */
    function itsm_slot(): int
    {
        static $s = null;
        if ($s === null) $s = preg_match('~-([12])$~', basename(dirname(__DIR__, 3)), $m) && strpos(__DIR__, 'staging') === false ? (int) $m[1] : 0;
        return $s;
    }
    function itsm_slot_suffix(): string { return itsm_slot() ? (string) itsm_slot() : ''; }

    /* May bago na bang version: 'live' | 'moving' (puwede pang tapusin ang ginagawa) | 'closed'
       'preview' = admin na sumisilip (cookie mula sa Control Panel) */
    function itsm_slot_status(): string
    {
        $s = itsm_slot();
        if (!$s) return 'live';
        clearstatcache();
        $active = is_file(ITSM_SLOTS_DIR . '/active2') ? 2 : 1;
        if ($active === $s) return 'live';
        $p = (string) ($_COOKIE['ITSM_PREVIEW'] ?? '');
        if (preg_match('/^[0-9a-f]{32}$/', $p) && is_file(ITSM_SLOTS_DIR . "/preview-$p")) return 'preview';
        return is_file(ITSM_SLOTS_DIR . "/drain$s") ? 'moving' : 'closed';
    }
    function itsm_slot_boot(): void
    {
        $s = itsm_slot();
        if (!$s || PHP_SAPI === 'cli') return;
        if (!headers_sent()) {
            header("X-ITSM-Slot: $s");
            // Preview ng admin: huwag idikit sa standby
            if (($_COOKIE['ITSM_SLOT'] ?? '') !== (string) $s && in_array(itsm_slot_status(), ['live', 'moving'], true))
                setcookie('ITSM_SLOT', (string) $s, ['path' => '/Koppel-ITSM', 'httponly' => true, 'samesite' => 'Lax']);
        }
        $u = (int) ($_SESSION['user_id'] ?? 0);
        if ($u > 0 && itsm_slot_status() !== 'preview' && time() - (int) ($_SESSION['slot_seen'] ?? 0) > 60) {
            $_SESSION['slot_seen'] = time();
            $f = strtolower(ITSM_PORTAL) . "_$u";
            @touch(ITSM_SLOTS_DIR . "/presence/$s/$f");
            $o = ITSM_SLOTS_DIR . '/presence/' . (3 - $s) . "/$f";                       // lumipat na: huwag nang bilangin sa luma
            if (itsm_slot_status() === 'live' && is_file($o)) @unlink($o);
        }
    }
    /* ?ajax=release_state */
    function itsm_slot_state_out(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['slot' => itsm_slot(), 'state' => itsm_slot_status()]);
        exit;
    }
}
