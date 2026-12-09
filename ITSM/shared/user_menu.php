<?php
/*
 * ============================================================================
 *  USER MENU (kanang-itaas, sa pangalan ng user)
 * ============================================================================
 *  ANO ITO : Pindutin ang pangalan -> dropdown na may My profile, Change password, Quick view at Log out. May
 *            confirmation pop-up (Bootstrap) bago mag-log out.
 *  GAMIT   : include sa admin/header.php at user/header.php
 *  DATA    : $_SESSION (fullname, user_type, imp) ; $initials ng header
 *  OUTPUT  : HTML. Galaw: assets/js/user_menu.js
 * ============================================================================
 */
$umName = htmlspecialchars((string) ($_SESSION['fullname'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$umType = ['admin' => 'Administrator', 'agent' => 'Agent', 'manager' => 'Manager'][$_SESSION['user_type'] ?? ''] ?? 'User';
$umImp  = !empty($_SESSION['imp']);        // "View as": Exit lang, hindi totoong log out
$umWelcome = !$umImp && !empty($_SESSION['welcome']);      // kakatapos lang mag-login: isang beses lang
unset($_SESSION['welcome']);
?>
<div class="dropdown">
    <button type="button" class="btn user-dropdown d-flex align-items-center gap-2" id="userMenuBtn" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Account menu: <?= $umName ?>">
        <span class="avatar-circle" aria-hidden="true"><?= htmlspecialchars($initials, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
        <span class="user-name"><?= $umName ?></span>
        <i class="bi bi-chevron-down small user-arrow" aria-hidden="true"></i>
    </button>
    <ul class="dropdown-menu dropdown-menu-end shadow user-menu" aria-labelledby="userMenuBtn">
        <li class="px-3 pt-1 pb-2">
            <div class="fw-semibold text-break"><?= $umName ?></div>
            <div class="small text-muted"><?= $umType ?></div>
        </li>
        <li><hr class="dropdown-divider mt-0"></li>
        <li>
            <a class="dropdown-item" href="<?= function_exists('itsm_href') && defined('ITSM_PORTAL') ? htmlspecialchars(itsm_href(ITSM_PORTAL === 'user' ? 'user' : 'admin', 'profile'), ENT_QUOTES) : 'index.php?page=profile' ?>"><i class="bi bi-person-circle me-2" aria-hidden="true"></i>My profile</a>
        </li>
        <li>
            <?php $umPf = function_exists('itsm_href') && defined('ITSM_PORTAL') ? itsm_href(ITSM_PORTAL === 'user' ? 'user' : 'admin', 'profile') : 'index.php?page=profile'; ?>
            <a class="dropdown-item" href="<?= htmlspecialchars($umPf . (strpos($umPf, '?') === false ? '?' : '&') . 'pw=1', ENT_QUOTES) ?>"><i class="bi bi-key me-2" aria-hidden="true"></i>Change password</a>
        </li>
        <li>
            <button type="button" class="dropdown-item" data-quick-view><i class="bi bi-card-checklist me-2" aria-hidden="true"></i>Quick view</button>
        </li>
        <li>
            <button type="button" class="dropdown-item text-danger" data-logout="logout" data-view-as="<?= $umImp ? 1 : 0 ?>">
                <i class="bi bi-box-arrow-right me-2" aria-hidden="true"></i><?= $umImp ? 'Exit view as' : 'Log out' ?>
            </button>
        </li>
    </ul>
</div>
<script src="../assets/js/user_menu.js"></script>
<!-- WELCOME / QUICK VIEW pop-up (shared/welcome/api.php) -->
<link rel="stylesheet" href="../assets/css/welcome.css">
<script src="../assets/js/welcome.js" data-auto="<?= $umWelcome ? 1 : 0 ?>" data-uid="<?= (int) ($_SESSION['user_id'] ?? 0) ?>"></script>
