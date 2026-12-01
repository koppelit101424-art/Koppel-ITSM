<?php
include "../includes/auth.php";


// I-log muna bago burahin ang session (para kilala pa kung sino)
log_activity('logout', 'auth', 'logged out of the Admin portal');

// Ihinto ang "View as" (Permissions) kung meron
if (!isset($conn)) { include __DIR__ . '/../includes/db.php'; }
require_once __DIR__ . '/../shared/helpers/permissions.php';
perm_view_as_set($conn, null);

// Isang login = isang log out: burahin ang session ng dalawang portal
$_SESSION = [];
session_destroy();
itsm_session_kill('admin');
itsm_session_kill('user');

header('Location: ' . itsm_url('login') . '?msg=signed_out');
exit;
