<?php
$fullname = $_SESSION['fullname'] ?? 'John Doe';

$nameParts = explode(" ", $fullname);

$initials = strtoupper(
    substr($nameParts[0],0,1) .
    (isset($nameParts[1]) ? substr($nameParts[1],0,1) : '')
);
?>

<div class="header d-flex align-items-center">



<button class="btn btn-light me-3" onclick="toggleSidebar()">
<i class="bi bi-list"></i>
</button>


<!-- LOGO -->
<img src="../assets/img/Koppel.png" class="sidebar-logo" alt="Koppel Inc">

<div class="ms-auto d-flex align-items-center gap-2">

<!--
  ============================================================================
   CHANGE LOGS BUTTON
  ============================================================================
   ANO ITO : Icon (walang text) sa kaliwa ng notification bell. Binubuksan ang
             Change Logs pop-up (#changelogModal).
   DATA    : shared/changelog_modal.php  <-  shared/changelogs/changelog-vX.XX.txt
  ============================================================================
-->
<button type="button" class="changelog-btn" data-bs-toggle="modal" data-bs-target="#changelogModal"
        title="Change Logs" aria-label="Change Logs">
<i class="fas fa-clock-rotate-left"></i>
</button>

<!-- NOTIFICATION BELL (shared/notifications/bell.php) -->
<?php include __DIR__ . '/../shared/notifications/bell.php'; ?>

<!-- USER MENU: pangalan -> Log out (shared/user_menu.php) -->
<?php include __DIR__ . '/../shared/user_menu.php'; ?>



</div>
</div>

<?php include __DIR__ . '/../shared/changelog_modal.php'; ?>


<!-- Drawer overlay -->
<div class="sidebar-overlay"></div>