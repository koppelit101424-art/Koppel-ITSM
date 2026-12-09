<?php
/*
 * ============================================================================
 *  SSO: AUTO SIGN-IN GAMIT ANG WINDOWS ACCOUNT NG PC
 * ============================================================================
 *  ANO ITO : Tinatawag ng login page (auth.js) bago ipakita ang form, kapag
 *            naka-ON ang Windows account detection. PAGKILALA LANG (walang auto-login):
 *              hindi naka-domain ang PC   -> joined: false  (karaniwang login form)
 *              naka-domain, walang ITSM   -> joined: true, ok: false ("Contact IT")
 *              naka-domain, may ITSM user -> joined: true, ok: true, t (token, 2 minuto)
 *            Ang login page (POST step=sso) ang magpapakita ng profile card at ng
 *            AD password; sa AD sinusuri ang password.
 *  GAMIT   : GET ITSM/sso/login.php (fetch na may cookies; Kerberos ng Apache)
 *  DATA    : $_SERVER REMOTE_USER ; user_integration_tb ; login_challenge_tb
 *  OUTPUT  : JSON { ok, joined, t?, display? }
 * ============================================================================
 */
require_once __DIR__ . '/../shared/helpers/logger.php';
require_once __DIR__ . '/../shared/deploy/slot.php';
require_once __DIR__ . '/../shared/helpers/portal.php';
require_once __DIR__ . '/../shared/auth/login_flow.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$out = static function (array $d) { echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; };

include __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../shared/helpers/integrations.php';
if (integ_setting($conn, 'sso_enabled') !== '1') $out(['ok' => false, 'joined' => false]);
$pr = integ_sso_principal();
if (!$pr) $out(['ok' => false, 'joined' => false]);                    // hindi naka-domain / walang Kerberos: karaniwang form
$u = integ_sso_user($conn, $pr);
if (!$u) $out(['ok' => false, 'joined' => true, 'display' => $pr['display']]);   // walang ITSM account: "Contact IT"
$acct = lf_user($conn, $u['user_id']);
login_schema($conn);
$t = lf_new($conn, 'sso:' . $pr['display'], [(int) $acct['user_id']], [], 'sso');
$out(['ok' => true, 'joined' => true, 't' => $t]);
