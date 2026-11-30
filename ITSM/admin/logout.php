<?php
include "../includes/auth.php";


// I-log muna bago burahin ang session (para kilala pa kung sino)
log_activity('logout', 'auth', 'logged out of the Admin portal');

// Ihinto ang "View as" (Permissions) kung meron
if (!isset($conn)) { include __DIR__ . '/../includes/db.php'; }
require_once __DIR__ . '/../shared/helpers/permissions.php';
perm_view_as_set($conn, null);

// Clear all session variables
$_SESSION = [];

// Destroy session
session_destroy();

// Redirect to login page
header("Location: index.php?page=login");
exit;
?>
