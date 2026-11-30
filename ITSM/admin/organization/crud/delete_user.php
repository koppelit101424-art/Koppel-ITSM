<?php
/*
 * ============================================================================
 *  LUMANG PAGE: delete_user  -> pop-up na sa Users page
 * ============================================================================
 *  ANO ITO : Ang form na ito ay nasa pop-up na ng Users page
 *            (admin/organization/users.php + assets/js/users.js).
 *            Ang lumang link ay inililipat doon.
 *            WALANG binubura rito (dati ay nagde-delete sa simpleng link);
 *            ang Delete ay nasa ⋮ menu na may confirm.
 *  GAMIT   : ?page=organization/crud/delete_user[&user_id=ID]
 *  OUTPUT  : Redirect sa ?page=organization/users
 * ============================================================================
 */
$id   = (int) ($_GET['user_id'] ?? 0);
$q    = '';
$to   = 'page=organization/users' . ($q === '' ? '' : '&' . $q . (substr($q, -1) === '=' ? ($id ?: '') : ''));
if (substr($q, -1) === '=' && !$id) $to = 'page=organization/users';
$base = basename($_SERVER['SCRIPT_NAME'] ?? '') === 'index.php' ? 'index.php' : '../../index.php';
if (!headers_sent()) { header('Location: ' . $base . '?' . $to); exit; }
echo '<script>location.replace(' . json_encode($base . '?' . $to) . ');</script>';
return;
