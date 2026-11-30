<?php
/*
 * ============================================================================
 *  REALTIME HELPERS (para sa scripts/realtime_hub.php)
 * ============================================================================
 *  ANO ITO : Ang PHP app ay nagtutulak ng signal sa realtime hub kapag may
 *            nagbago, at nagbibigay ng token sa browser para makapag-subscribe.
 *              rt_publish('ticket.5', 'sync', ['k' => 'msg'])   -> true/false
 *              rt_token($user_id, ['ticket.5'])                 -> string
 *              rt_sub_url(['ticket.5'], $token)                 -> '../rt/sub?...'
 *              rt_enabled()                                     -> may config ba
 *
 *  GAMIT   : require_once __DIR__ . '/../../shared/helpers/realtime.php';  (ayusin ang path)
 *            Tawagin ang rt_publish() PAGKATAPOS ma-save sa DB.
 *            Hindi nag-e-error kapag patay ang hub (false lang; ang browser ay
 *            nagsi-sync pa rin pagbalik ng koneksyon).
 *
 *  DATA    : <repo>/.realtime/config.php  ['port', 'key']
 *
 *  OUTPUT  : Tingnan sa itaas.
 * ============================================================================
 */

function rt_config() {
    static $cfg = null;
    if ($cfg === null) {
        $file = dirname(__DIR__, 3) . '/.realtime/config.php';
        $c = is_readable($file) ? @include $file : null;
        $cfg = is_array($c) && !empty($c['key']) && !empty($c['port']) ? $c : false;
    }
    return $cfg;
}

function rt_enabled() { return rt_config() !== false; }

function rt_b64url($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

// Token para sa browser: kung sino (u), anong topics (t), hanggang kailan (e)
function rt_token(int $user_id, array $topics, int $ttl = 43200) {
    $cfg = rt_config();
    if (!$cfg) return '';
    $payload = rt_b64url(json_encode(['u' => $user_id, 't' => array_values($topics), 'e' => time() + $ttl]));
    return $payload . '.' . rt_b64url(hash_hmac('sha256', $payload, $cfg['key'], true));
}

// URL na ginagamit ng EventSource (relative sa user/ o admin/ na page)
function rt_sub_url(array $topics, string $token) {
    if ($token === '') return '';
    return '../rt/sub?topics=' . rawurlencode(implode(',', $topics)) . '&token=' . rawurlencode($token);
}

// Signal sa hub (mabilis; 0.5s na timeout; hindi naghihintay ng matagal)
function rt_publish(string $topic, string $event = 'sync', array $data = []) {
    $cfg = rt_config();
    if (!$cfg) return false;
    $body = json_encode(['topic' => $topic, 'event' => $event, 'data' => $data ?: new stdClass()], JSON_UNESCAPED_UNICODE);
    $fp = @fsockopen('127.0.0.1', (int) $cfg['port'], $errno, $errstr, 0.5);
    if (!$fp) return false;
    stream_set_timeout($fp, 1);
    fwrite($fp, "POST /pub HTTP/1.1\r\nHost: 127.0.0.1\r\nX-Hub-Key: {$cfg['key']}\r\n" .
                "Content-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
    $status = fgets($fp);
    fclose($fp);
    return is_string($status) && strpos($status, ' 204') !== false;
}
