<?php
/*
 * ============================================================================
 *  DEPLOY - GITHUB ACCOUNT NG USER
 * ============================================================================
 *  ANO ITO : Ang bawat admin ay naglo-login gamit ang SARILI niyang GitHub
 *            (device flow: sa github.com mismo, walang password na dumadaan sa
 *            ITSM). Ang account na iyon ang gamit sa lahat ng push, PR at merge.
 *            Walang write access sa repository = walang magagawa sa Control Panel.
 *            Hindi ginagamit ang naka-login na gh / git ng server.
 *  I-ON/OFF: scripts/deploy/worker.sh github on | off   (config.php: github_login)
 *            OFF = lahat ng ITSM admin na may permission; ang naka-login na gh ng
 *            server ang gamit (gaya ng dati)
 *  GAMIT   : ga_gate() bago ang bawat gawain ; ga_poll() sa loop ng worker
 *            job_gh_config / login / cancel / logout / check
 *  DATA    : .deploy/private/ (0700, worker lang): app.json, token-<user>.json, pend-<user>.json
 *            .deploy/accounts.json (para sa web; WALANG token)
 *  OUTPUT  : DeployAuth::$token atbp.
 * ============================================================================
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

final class DeployAuth
{
    public static int $uid = 0;
    public static string $token = '', $login = '', $name = '', $email = '';
    public static function clear(): void { self::$uid = 0; self::$token = self::$login = self::$name = self::$email = ''; }
}
const GA_OPEN      = ['gh_config', 'gh_login', 'gh_cancel', 'gh_logout', 'gh_check'];   // puwede kahit wala pang account
const GA_EMERGENCY = ['transfer', 'rollback', 'unschedule'];                              // puwede kahit hindi maabot ang GitHub

function ga_on(): bool { return dp_conf('github_login') !== false; }
/* OFF: ang naka-login na gh ng server */
function ga_server(): bool
{
    static $t = null, $at = 0;
    if ($t === null || time() - $at > 300) { $at = time(); try { $t = trim(dp_run(['gh', 'auth', 'token', '--hostname', 'github.com'], ['timeout' => 15])[0]); } catch (Throwable $e) { $t = ''; } }
    DeployAuth::clear();
    DeployAuth::$token = $t;
    return $t !== '';
}
function ga_file(string $f): string
{
    $d = dp_dir() . '/private';
    if (!is_dir($d)) { mkdir($d, 0700); chmod($d, 0700); }
    return "$d/$f";
}
function ga_read(string $f): array { clearstatcache(); $j = is_file(ga_file($f)) ? json_decode((string) file_get_contents(ga_file($f)), true) : null; return is_array($j) ? $j : []; }
function ga_write(string $f, ?array $d): void
{
    $p = ga_file($f);
    if ($d === null) { if (is_file($p)) unlink($p); return; }
    $old = umask(077);
    file_put_contents("$p.tmp", json_encode($d));
    rename("$p.tmp", $p);
    umask($old);
}
function ga_client(): string { return (string) (ga_read('app.json')['client_id'] ?? ''); }
/* Nakikita ng web: walang token */
function ga_public(int $uid, ?array $set): void
{
    $f = dp_dir() . '/accounts.json';
    $a = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    $a['app'] = ga_client() !== '';
    $a['client_id'] = ga_client();
    $a['login'] = ga_on();
    if ($uid > 0) { if ($set === null) unset($a['users'][$uid]); else $a['users'][$uid] = $set + ($a['users'][$uid] ?? []); }
    dp_write($f, json_encode($a, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}
function ga_account(int $uid): array { $f = dp_dir() . '/accounts.json'; $a = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : []; return $a['users'][$uid] ?? []; }

/* HTTP: [code (0 = hindi maabot), json]. Token ay nasa header lang, hindi sa command line. */
function ga_http(string $method, string $url, array $body = null, string $token = ''): array
{
    foreach ([1, 2, 3] as $try) {
        $h = ['Accept: ' . (strpos($url, (string) ga_base('api')) === 0 ? 'application/vnd.github+json' : 'application/json'), 'User-Agent: itsm-control-panel', 'X-GitHub-Api-Version: 2022-11-28'];
        if ($token !== '') $h[] = 'Authorization: Bearer ' . $token;
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 25, CURLOPT_FOLLOWLOCATION => false, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4, CURLOPT_CUSTOMREQUEST => $method]);
        if ($body !== null) {
            $isApi = strpos($url, (string) ga_base('api')) === 0;
            $h[] = 'Content-Type: ' . ($isApi ? 'application/json' : 'application/x-www-form-urlencoded');
            curl_setopt($c, CURLOPT_POSTFIELDS, $isApi ? json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : http_build_query($body));
        }
        curl_setopt($c, CURLOPT_HTTPHEADER, $h);
        $r = curl_exec($c); $code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE); $errno = curl_errno($c);
        curl_close($c);
        if ($r !== false && $code > 0 && $code < 500) return [$code, json_decode((string) $r, true) ?: []];
        // Ulitin lang kapag hindi talaga nakarating, o basa lang (iwas doble sa POST)
        if (!in_array($errno, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT], true) && $method !== 'GET') break;
        if ($try < 3) sleep(1);
    }
    return [0, []];
}
function ga_base(string $w): string { return rtrim((string) (dp_conf($w === 'api' ? 'gh_api' : 'gh_web') ?: ($w === 'api' ? 'https://api.github.com' : 'https://github.com')), '/'); }
/* REST ng repository, gamit ang account ng gumagawa */
function ga_repo(string $method, string $path, array $body = null, array $ok = [200, 201, 204]): array
{
    [$code, $j] = ga_http($method, ga_base('api') . '/repos/' . dp_conf('github') . $path, $body, DeployAuth::$token);
    if (in_array($code, $ok, true)) return $j;
    if ($code === 0) throw new DeployFail('GitHub could not be reached. Try again.');
    $m = (string) ($j['message'] ?? '');
    $e = is_array($j['errors'][0] ?? null) ? (string) ($j['errors'][0]['message'] ?? '') : '';
    throw new DeployFail("GitHub did not allow this ($code). " . trim("$m $e"));
}

/* ---------------------------------------------------------------------------
 *  TOKEN AT ACCESS
 * ------------------------------------------------------------------------- */
function ga_token(int $uid): string
{
    $t = ga_read("token-$uid.json");
    if (empty($t['access']) || ($t['client'] ?? '') !== ga_client()) return '';
    if (empty($t['expires']) || (int) $t['expires'] > time() + 600) return $t['access'];
    if (empty($t['refresh'])) return (int) $t['expires'] > time() ? $t['access'] : '';
    [$code, $j] = ga_http('POST', ga_base('web') . '/login/oauth/access_token', ['client_id' => ga_client(), 'grant_type' => 'refresh_token', 'refresh_token' => $t['refresh']]);
    if (!empty($j['access_token'])) { ga_save_token($uid, $j); return $j['access_token']; }
    if ($code !== 0) { ga_write("token-$uid.json", null); return ''; }                  // tinanggihan ng GitHub
    return (int) $t['expires'] > time() ? $t['access'] : '';
}
function ga_save_token(int $uid, array $j): void
{
    ga_write("token-$uid.json", ['client' => ga_client(), 'access' => $j['access_token'], 'refresh' => $j['refresh_token'] ?? '', 'expires' => !empty($j['expires_in']) ? time() + (int) $j['expires_in'] : 0]);
}
/* Suriin ang account sa GitHub. OUTPUT: account (ok, offline, error) */
function ga_verify(int $uid): array
{
    $t = ga_token($uid);
    $a = ga_account($uid);
    if ($t === '') { $x = ['ok' => false, 'connected' => false, 'offline' => false, 'error' => empty($a['login']) ? '' : 'Your GitHub sign-in has ended. Sign in again.']; ga_public($uid, $x); return $x + $a; }
    [$c, $u] = ga_http('GET', ga_base('api') . '/user', null, $t);
    if ($c === 401) { ga_write("token-$uid.json", null); $x = ['ok' => false, 'connected' => false, 'offline' => false, 'error' => 'GitHub no longer accepts this sign-in. Sign in again.']; ga_public($uid, $x); return $x + $a; }
    [$r, $p] = $c === 200 ? ga_http('GET', ga_base('api') . '/repos/' . dp_conf('github'), null, $t) : [0, []];
    if ($c !== 200 || $r === 0) { $x = ['offline' => true]; ga_public($uid, $x); return $x + $a + ['ok' => false, 'error' => '']; }
    $can = !empty($p['permissions']['push']) && empty($p['archived']);
    $x = ['ok' => $can, 'connected' => true, 'offline' => false, 'login' => (string) $u['login'], 'gid' => (int) $u['id'], 'name' => (string) ($u['name'] ?? ''), 'avatar' => (string) ($u['avatar_url'] ?? ''),
          'permission' => $r !== 200 ? 'none' : (!empty($p['permissions']['admin']) ? 'admin' : (!empty($p['permissions']['push']) ? 'write' : 'read')), 'private' => $r === 200 ? !empty($p['private']) : null, 'checked' => time(),
          'error' => $can ? '' : ($r !== 200 ? 'This account cannot open ' . dp_conf('github') . '. Ask the owner to add it as a collaborator, and check that the GitHub App is installed on the repository.'
              : (!empty($p['archived']) ? 'The repository is archived.' : 'This account can only read ' . dp_conf('github') . '. It needs write access.'))];
    if ($can) $x['last_ok'] = time();
    ga_public($uid, $x);
    return $x + $a;
}
/* Gamitin ang account na ito (walang bagong tanong sa GitHub) */
function ga_use(int $uid): bool
{
    DeployAuth::clear();
    $a = ga_account($uid); $t = ga_token($uid);
    if ($t === '' || empty($a['ok'])) return false;
    DeployAuth::$uid = $uid; DeployAuth::$token = $t; DeployAuth::$login = $a['login'];
    DeployAuth::$name = $a['name'] !== '' ? $a['name'] : $a['login'];
    DeployAuth::$email = $a['gid'] . '+' . $a['login'] . '@users.noreply.github.com';      // hindi nailalabas ang totoong email
    return true;
}
/* Harang: walang GitHub account na may write access = walang gawain */
function ga_gate(string $action, int $uid): void
{
    DeployAuth::clear();
    if (!ga_on()) {
        if (in_array($action, GA_OPEN, true)) throw new DeployFail('GitHub sign-in is turned off.');
        if (!ga_server() && in_array($action, ['commit', 'push', 'sync', 'merge', 'preflight', 'release', 'schedule', 'tag'], true)) throw new DeployFail('The server is not signed in to GitHub (gh auth login).');
        return;
    }
    if (in_array($action, GA_OPEN, true)) return;
    if ($uid <= 0) throw new DeployFail('Sign in with GitHub first.');
    $a = ga_verify($uid);
    if (!empty($a['offline'])) {
        if (in_array($action, GA_EMERGENCY, true) && !empty($a['ok']) && time() - (int) ($a['last_ok'] ?? 0) < 86400) { ga_use($uid); return; }
        throw new DeployFail('GitHub could not be reached, so your access could not be checked. Nothing was changed.');
    }
    if (empty($a['ok'])) throw new DeployFail($a['error'] !== '' ? $a['error'] : 'Sign in with GitHub first.');
    if (!ga_use($uid)) throw new DeployFail('Sign in with GitHub first.');
}

/* ---------------------------------------------------------------------------
 *  MGA GAWAIN
 * ------------------------------------------------------------------------- */
function job_gh_config(array $p): array
{
    $id = trim((string) ($p['client_id'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9.]{16,40}$/', $id)) throw new DeployFail('The Client ID is not valid.');
    [$c, $j] = ga_http('POST', ga_base('web') . '/login/device/code', ['client_id' => $id, 'scope' => ga_scope($id)]);
    if ($c === 0) throw new DeployFail('GitHub could not be reached. Try again.');
    if (($j['error'] ?? '') === 'device_flow_disabled') throw new DeployFail('Turn on "Enable Device Flow" in the GitHub App settings, then try again.');
    if (empty($j['device_code'])) throw new DeployFail('GitHub does not know this Client ID.');
    if ($id !== ga_client()) {                                                                 // ibang app: lumang sign-in ay wala nang bisa
        foreach (glob(ga_file('') . '{token,pend}-*.json', GLOB_BRACE) ?: [] as $f) unlink($f);
        $f = dp_dir() . '/accounts.json'; if (is_file($f)) unlink($f);
    }
    ga_write('app.json', ['client_id' => $id]);
    ga_public(0, null);
    return ['message' => 'GitHub is set up. You can sign in now.'];
}
function ga_scope(string $id): string { return strpos($id, 'Iv') === 0 ? 'offline_access' : 'repo'; }   // GitHub App : OAuth App
function job_gh_login(array $p): array
{
    $uid = (int) $p['_by'];
    if ($uid <= 0) throw new DeployFail('Sign in to ITSM again.');
    if (ga_client() === '') throw new DeployFail('GitHub is not set up yet.');
    [$c, $j] = ga_http('POST', ga_base('web') . '/login/device/code', ['client_id' => ga_client(), 'scope' => ga_scope(ga_client())]);
    if ($c === 0) throw new DeployFail('GitHub could not be reached. Try again.');
    if (empty($j['device_code']) || empty($j['user_code'])) throw new DeployFail('GitHub did not start the sign-in: ' . ($j['error_description'] ?? $j['error'] ?? $c));
    $exp = time() + min(900, (int) ($j['expires_in'] ?? 900));
    ga_write("pend-$uid.json", ['device' => $j['device_code'], 'next' => time() + (int) ($j['interval'] ?? 5), 'interval' => max(5, (int) ($j['interval'] ?? 5)), 'expires' => $exp]);
    ga_public($uid, ['pending' => $exp, 'pending_error' => '']);
    $uri = (string) ($j['verification_uri'] ?? '');
    return ['message' => 'Waiting for GitHub.', 'code' => (string) $j['user_code'], 'uri' => preg_match('~^https://github\.com/~', $uri) ? $uri : 'https://github.com/login/device', 'expires' => $exp];
}
function job_gh_cancel(array $p): array { $u = (int) $p['_by']; ga_write("pend-$u.json", null); ga_public($u, ['pending' => 0, 'pending_error' => '']); return ['message' => 'Cancelled.']; }
function job_gh_logout(array $p): array
{
    $u = (int) $p['_by'];
    $s = sched_get();
    if ($s && (int) $s['by'] === $u) throw new DeployFail('You have a scheduled release that uses this account. Cancel the schedule first.');
    ga_write("token-$u.json", null); ga_write("pend-$u.json", null); ga_public($u, null);
    return ['message' => 'Signed out of GitHub.'];
}
function job_gh_check(array $p): array
{
    $a = ga_verify((int) $p['_by']);
    if (!empty($a['offline'])) throw new DeployFail('GitHub could not be reached. Try again.');
    return ['message' => !empty($a['ok']) ? 'Access confirmed.' : ($a['error'] ?: 'Sign in with GitHub first.')];
}
/* Loop ng worker: naghihintay na matapos ng user ang login sa github.com */
function ga_poll(): void
{
    foreach (glob(dp_dir() . '/private/pend-*.json') ?: [] as $f) {
        $uid = (int) substr(basename($f, '.json'), 5);
        $d = ga_read("pend-$uid.json");
        $end = static function (string $err) use ($uid) { ga_write("pend-$uid.json", null); ga_public($uid, ['pending' => 0, 'pending_error' => $err]); };
        if (empty($d['device']) || time() > (int) $d['expires']) { $end('The code expired. Start again.'); continue; }
        if (time() < (int) $d['next']) continue;
        [$c, $j] = ga_http('POST', ga_base('web') . '/login/oauth/access_token', ['client_id' => ga_client(), 'device_code' => $d['device'], 'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code']);
        if (!empty($j['access_token'])) { ga_save_token($uid, $j); $end(''); ga_verify($uid); continue; }
        $e = (string) ($j['error'] ?? '');
        if ($c === 0 || $e === 'authorization_pending' || $e === 'slow_down') {
            if ($e === 'slow_down') $d['interval'] = max((int) $d['interval'] + 5, (int) ($j['interval'] ?? 0));
            $d['next'] = time() + (int) $d['interval'];
            ga_write("pend-$uid.json", $d);
            continue;
        }
        $end($e === 'access_denied' ? 'You cancelled the sign-in on GitHub.' : ($e === 'expired_token' ? 'The code expired. Start again.' : 'GitHub did not finish the sign-in (' . ($e ?: $c) . ').'));
    }
}
