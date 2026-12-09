 <div id="contextMenu" class="custom-menu">
    <a href="#" id="editLink" data-perm="assets.edit">
    <i class="fas fa-edit text-primary me-1"></i> Edit
    </a>

    <a href="#" id="deleteLink" data-perm="assets.delete">
    <i class="fas fa-trash text-danger me-1"></i> Delete
    </a>

    <a href="#" id="borrowLink" data-perm="assets.issue">
    <i class="fas fa-hand-holding text-primary me-1"></i> Borrow
    </a>

    <a href="#" id="issueLink" data-perm="assets.issue">
    <i class="fas fa-file-signature text-primary me-1"></i> Issue
    </a>
    <a href="#" id="copyLink" data-perm="assets.create">
    <i class="fas fa-copy text-success me-1"></i> Copy
    </a>
    <?php if (!empty($assetOn)): /* asset_ledger.php (assets/js/asset_tools.js) */ ?>
    <a href="#" id="assetStatusLink" data-perm="assets.status">
    <i class="bi bi-flag text-warning me-1"></i> Status / location…
    </a>
    <a href="#" id="assetHistoryLink">
    <i class="bi bi-clock-history text-secondary me-1"></i> History
    </a>
    <a href="#" id="assetRestoreLink" data-perm="assets.delete" style="display:none">
    <i class="bi bi-arrow-up-circle text-success me-1"></i> Restore
    </a>
    <?php endif; ?>
</div>