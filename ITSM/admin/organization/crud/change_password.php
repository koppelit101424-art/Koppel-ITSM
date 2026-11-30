<?php
/*
 * ============================================================================
 *  LUMANG PAGE: change_password  -> pop-up na sa Users page
 * ============================================================================
 *  ANO ITO : Ang form na ito ay nasa pop-up na ng Users page
 *            (admin/organization/users.php + assets/js/users.js).
 *            Ang lumang link ay inililipat doon.
 *  GAMIT   : ?page=organization/crud/change_password[&user_id=ID]
 *  OUTPUT  : Redirect sa ?page=organization/users&pw_user=...
 * ============================================================================
 */
$id   = (int) ($_GET['user_id'] ?? 0);
$q    = 'pw_user=';
$to   = 'page=organization/users' . ($q === '' ? '' : '&' . $q . (substr($q, -1) === '=' ? ($id ?: '') : ''));
if (substr($q, -1) === '=' && !$id) $to = 'page=organization/users';
$base = basename($_SERVER['SCRIPT_NAME'] ?? '') === 'index.php' ? 'index.php' : '../../index.php';
if (!headers_sent()) { header('Location: ' . $base . '?' . $to); exit; }
echo '<script>location.replace(' . json_encode($base . '?' . $to) . ');</script>';
return;
