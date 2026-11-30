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

<!-- WHAT'S NEW: mga pagbabagong para sa users (shared/changelog_modal.php) -->
<button type="button" class="changelog-btn" data-bs-toggle="modal" data-bs-target="#changelogModal" title="What's New" aria-label="What's New">
<i class="fas fa-clock-rotate-left"></i>
</button>

<!-- NOTIFICATION BELL (shared/notifications/bell.php) -->
<?php include __DIR__ . '/../shared/notifications/bell.php'; ?>

<!-- USER DROPDOWN -->
<div class="dropdown">

<button class="btn user-dropdown d-flex align-items-center gap-2" data-bs-toggle="dropdown">

<div class="avatar-circle">
<?= htmlspecialchars($initials, ENT_QUOTES, 'UTF-8') ?>
</div>

<span class="user-name">
<?= htmlspecialchars($fullname, ENT_QUOTES, 'UTF-8') ?>
</span>

</button>

</div>
</div>
</div>


<?php $clPortal = 'user'; include __DIR__ . '/../shared/changelog_modal.php'; ?>

<!-- Drawer overlay -->
<!-- <div class="sidebar-overlay"></div> -->