<?php
/*
 * ============================================================================
 *  SETTINGS (admin)
 * ============================================================================
 *  ANO ITO : Iisang page ng mga setting ng system, standard na layout ng
 *            settings (parang GitHub / Stripe):
 *              [kaliwa: listahan ng section]  [kanan: card ng napiling section]
 *            Bawat card: "row" na may label + paliwanag sa kaliwa at control
 *            sa kanan. May "Unsaved changes" bar; AJAX ang save (walang reload).
 *              1. Inventory & borrowing   2. Email templates
 *              3. SLA & business hours    4. Holidays   5. Backup
 *            May search sa header: suggestion dropdown ng lahat ng setting;
 *            pagpili -> lipat sa section, scroll at highlight ng setting.
 *  GAMIT   : admin/index.php?page=settings   (#inventory, #email, #sla, #holidays, #backup)
 *  DATA    : settings/settings_helpers.php -> st_load()
 *            Save: ?ajax=settings_api  (settings/settings_api.php)
 *  OUTPUT  : HTML ng page. CSS: assets/css/settings.css ; JS: assets/js/settings.js
 * ============================================================================
 */
include __DIR__ . '/../includes/auth.php';
include __DIR__ . '/../includes/db.php';
// PERMISSIONS (kapag naka-ON ang module): bawal tingnan -> lock, walang data
require_once __DIR__ . '/../shared/helpers/permissions.php';   // Permissions (Enforce switch)
if (!perm_allowed($conn, 'settings.manage', (($_SESSION['user_type'] ?? '') === 'admin'))) {
    echo perm_page_lock('settings.manage', 'the settings');
    return;
}
require_once __DIR__ . '/settings/settings_helpers.php';

$S  = st_load($conn);
$v  = $S['settings'];
$h  = fn($x) => htmlspecialchars((string) ($x ?? ''), ENT_QUOTES, 'UTF-8');
$pColor = ['highest' => '#8b0a17', 'high' => '#dc2626', 'medium' => '#f59e0b', 'low' => '#2563eb', 'lowest' => '#93c5fd'];
$workMin = (strtotime($S['hours']['end']) - strtotime($S['hours']['start'])) / 60;

$nav = [
    'inventory' => ['fa-boxes-stacked', 'Inventory & borrowing', 'Stock alerts, archiving, limits'],
    'email'     => ['fa-envelope-open-text', 'Email templates', 'Borrow and return emails'],
    'sla'       => ['fa-stopwatch', 'SLA & business hours', 'Targets, working days, hours'],
    'holidays'  => ['fa-calendar-xmark', 'Holidays', 'Days excluded from SLA'],
    'backup'    => ['fa-database', 'Backup', 'Download a database copy'],
];
?>
<link rel="stylesheet" href="../assets/css/settings.css">

<div class="st-page">
    <!-- ===== HEADER ===== -->
    <div class="st-top">
        <span class="st-top-icon"><i class="fa-solid fa-gear"></i></span>
        <div>
            <h4 class="st-title">Settings</h4>
            <div class="st-sub">Manage how the system behaves for inventory, emails and ticket SLAs.</div>
        </div>
        <!-- SEARCH NG SETTINGS (may suggestion dropdown; assets/js/settings.js) -->
        <div class="st-search" id="stSearch">
            <i class="fa-solid fa-magnifying-glass st-search-ico" aria-hidden="true"></i>
            <input type="search" id="stSearchInput" placeholder="Search settings…" autocomplete="off"
                   role="combobox" aria-expanded="false" aria-controls="stSearchList" aria-autocomplete="list" aria-label="Search settings">
            <kbd class="st-search-kbd" title="Press / to search">/</kbd>
            <ul class="st-search-list" id="stSearchList" role="listbox" hidden></ul>
        </div>
    </div>

    <div class="st-layout">
        <!-- ===== KALIWA: MGA SECTION ===== -->
        <nav class="st-nav" aria-label="Settings sections">
            <?php foreach ($nav as $k => [$icon, $label, $desc]): ?>
            <a href="#<?= $k ?>" class="st-nav-item" data-st-nav="<?= $k ?>">
                <span class="st-nav-ico"><i class="fa-solid <?= $icon ?>"></i></span>
                <span class="min-w-0">
                    <span class="st-nav-label"><?= $h($label) ?></span>
                    <span class="st-nav-desc"><?= $h($desc) ?></span>
                </span>
                <span class="st-nav-dot" title="Unsaved changes"></span>
            </a>
            <?php endforeach; ?>
        </nav>

        <!-- ===== KANAN: CONTENT ===== -->
        <div class="st-main">

            <!-- 1. INVENTORY & BORROWING -->
            <form class="st-card" data-st-section="inventory" data-action="save_general" novalidate data-no-guard>
                <div class="st-card-head">
                    <h5>Inventory &amp; borrowing</h5>
                    <p>Defaults used by the inventory and the borrow / return flow.</p>
                </div>
                <div class="st-row">
                    <div class="st-row-text">
                        <label for="stLow">Low stock threshold</label>
                        <small>Items at or below this quantity show a low stock alert.</small>
                    </div>
                    <div class="st-row-ctl" data-field="low_stock_threshold">
                        <div class="st-input-unit"><input type="number" class="form-control" id="stLow" name="low_stock_threshold" min="0" value="<?= $h($v['low_stock_threshold']) ?>"><span>pcs</span></div>
                        <div class="st-err"></div>
                    </div>
                </div>
                <div class="st-row">
                    <div class="st-row-text">
                        <label for="stArch">Auto-archive inactive items</label>
                        <small>Items with no transaction for this many days are archived.</small>
                    </div>
                    <div class="st-row-ctl" data-field="auto_archive_days">
                        <div class="st-input-unit"><input type="number" class="form-control" id="stArch" name="auto_archive_days" min="30" value="<?= $h($v['auto_archive_days']) ?>"><span>days</span></div>
                        <div class="st-err"></div>
                    </div>
                </div>
                <div class="st-row">
                    <div class="st-row-text">
                        <label for="stType">Default item type</label>
                        <small>Pre-selected when adding a new item.</small>
                    </div>
                    <div class="st-row-ctl" data-field="default_item_type">
                        <select class="form-select" id="stType" name="default_item_type">
                            <option value="">Choose a type…</option>
                            <?php foreach ($S['types'] as $t): ?>
                            <option value="<?= (int) $t['type_id'] ?>"<?= (string) $v['default_item_type'] === (string) $t['type_id'] ? ' selected' : '' ?>><?= $h($t['type_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="st-err"></div>
                    </div>
                </div>
                <div class="st-row">
                    <div class="st-row-text">
                        <label for="stLimit">Max items per user</label>
                        <small>How many items one user can borrow at the same time.</small>
                    </div>
                    <div class="st-row-ctl" data-field="borrow_limit">
                        <div class="st-input-unit"><input type="number" class="form-control" id="stLimit" name="borrow_limit" min="1" value="<?= $h($v['borrow_limit']) ?>"><span>items</span></div>
                        <div class="st-err"></div>
                    </div>
                </div>
                <div class="st-row">
                    <div class="st-row-text">
                        <label for="stApproval">Require approval for borrowing</label>
                        <small>New borrow requests wait for an admin to approve them.</small>
                    </div>
                    <div class="st-row-ctl st-row-ctl-end">
                        <div class="form-check form-switch st-switch m-0">
                            <input class="form-check-input" type="checkbox" role="switch" id="stApproval" name="require_approval" value="1"<?= !empty($v['require_approval']) ? ' checked' : '' ?>>
                        </div>
                    </div>
                </div>
                <?php include __DIR__ . '/settings/save_bar.php'; ?>
            </form>

            <!-- 2. EMAIL TEMPLATES -->
            <form class="st-card" data-st-section="email" data-action="save_email" novalidate data-no-guard hidden>
                <div class="st-card-head">
                    <h5>Email templates</h5>
                    <p>Text of the emails sent to users. Click a placeholder to insert it where the cursor is.</p>
                </div>
                <?php foreach ([
                    'borrow' => ['Borrow approved', 'Sent when a borrow request is approved.', '[ITEM] [DATE]'],
                    'return' => ['Return reminder', 'Sent to remind a user to return an item.', '[ITEM] [DUE_DATE]'],
                ] as $k => [$title, $desc, $tags]): ?>
                <div class="st-block">
                    <div class="st-block-head">
                        <span class="st-block-ico"><i class="fa-regular fa-envelope"></i></span>
                        <div><b><?= $h($title) ?></b><small><?= $h($desc) ?></small></div>
                    </div>
                    <div class="st-field" data-field="email_<?= $k ?>_subject">
                        <label class="form-label" for="st_<?= $k ?>_subject">Subject</label>
                        <input type="text" class="form-control" id="st_<?= $k ?>_subject" name="email_<?= $k ?>_subject" maxlength="200" value="<?= $h($v["email_{$k}_subject"]) ?>">
                        <div class="st-err"></div>
                    </div>
                    <div class="st-field" data-field="email_<?= $k ?>_body">
                        <div class="d-flex align-items-end justify-content-between gap-2 flex-wrap">
                            <label class="form-label mb-1" for="st_<?= $k ?>_body">Message</label>
                            <div class="st-tags">
                                <?php foreach (explode(' ', $tags) as $tag): ?>
                                <button type="button" class="st-tag" data-st-insert="<?= $h($tag) ?>" data-target="st_<?= $k ?>_body"><?= $h($tag) ?></button>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <textarea class="form-control" id="st_<?= $k ?>_body" name="email_<?= $k ?>_body" rows="4" maxlength="5000"><?= $h($v["email_{$k}_body"]) ?></textarea>
                        <div class="st-err"></div>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php include __DIR__ . '/settings/save_bar.php'; ?>
            </form>

            <!-- 3. SLA & BUSINESS HOURS -->
            <form class="st-card" data-st-section="sla" data-st-keywords="response resolution target priority minutes" data-action="save_sla" novalidate data-no-guard hidden>
                <div class="st-card-head">
                    <h5>SLA &amp; business hours</h5>
                    <p>Targets per priority. The SLA clock only runs during working days and business hours.
                       <a href="?page=ticket/sla" class="st-link">View SLA report <i class="fa-solid fa-arrow-right"></i></a></p>
                </div>

                <div class="st-sub-head">SLA targets</div>
                <div class="st-sla">
                    <div class="st-sla-head">
                        <span>Priority</span><span>First response</span><span>Resolution</span>
                    </div>
                    <?php foreach ($S['sla'] as $r): $p = $r['priority']; ?>
                    <div class="st-sla-row" data-priority="<?= $h($p) ?>">
                        <span class="st-prio" style="--p: <?= $pColor[$p] ?? '#94a3b8' ?>"><span class="st-prio-dot"></span><?= $h(ucfirst($p)) ?></span>
                        <div data-field="sla_<?= $h($p) ?>_response">
                            <div class="st-input-unit"><input type="number" class="form-control" min="1" name="sla[<?= $h($p) ?>][response]" value="<?= (int) $r['response_minutes'] ?>" data-st-min aria-label="<?= $h(ucfirst($p)) ?> response minutes"><span>min</span></div>
                            <small class="st-min-hint"><?= $h(st_minutes_label((int) $r['response_minutes'])) ?></small>
                            <div class="st-err"></div>
                        </div>
                        <div data-field="sla_<?= $h($p) ?>_resolution">
                            <div class="st-input-unit"><input type="number" class="form-control" min="1" name="sla[<?= $h($p) ?>][resolution]" value="<?= (int) $r['resolution_minutes'] ?>" data-st-min aria-label="<?= $h(ucfirst($p)) ?> resolution minutes"><span>min</span></div>
                            <small class="st-min-hint"><?= $h(st_minutes_label((int) $r['resolution_minutes'])) ?></small>
                            <div class="st-err"></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <div class="st-sub-head">Business calendar</div>
                <div class="st-row">
                    <div class="st-row-text">
                        <label>Working days</label>
                        <small>Days when the SLA clock is running.</small>
                    </div>
                    <div class="st-row-ctl" data-field="days">
                        <div class="st-days" role="group" aria-label="Working days">
                            <?php foreach (ST_DAYS as $k => $short): ?>
                            <label class="st-day" title="<?= ucfirst($k) ?>">
                                <input type="checkbox" name="days[<?= $k ?>]" value="1"<?= $S['days'][$k] ? ' checked' : '' ?>><span><?= $short ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <div class="st-err"></div>
                    </div>
                </div>
                <div class="st-row">
                    <div class="st-row-text">
                        <label for="stStart">Business hours</label>
                        <small id="stHoursHint"><?= $workMin > 0 ? $h(st_minutes_label((int) $workMin)) . ' per working day' : 'Set the start and end time.' ?></small>
                    </div>
                    <div class="st-row-ctl">
                        <div class="st-hours">
                            <div data-field="start"><input type="time" class="form-control" id="stStart" name="start" value="<?= $h($S['hours']['start']) ?>" aria-label="Start time"><div class="st-err"></div></div>
                            <span class="st-hours-to">to</span>
                            <div data-field="end"><input type="time" class="form-control" id="stEnd" name="end" value="<?= $h($S['hours']['end']) ?>" aria-label="End time"><div class="st-err"></div></div>
                        </div>
                    </div>
                </div>
                <?php include __DIR__ . '/settings/save_bar.php'; ?>
            </form>

            <!-- 4. HOLIDAYS -->
            <div class="st-card" data-st-section="holidays" data-st-keywords="holiday date exclude calendar day off" hidden>
                <div class="st-card-head">
                    <h5>Holidays</h5>
                    <p>The SLA clock does not run on these dates. Changes are saved right away.</p>
                </div>
                <form class="st-hol-add" id="stHolForm" novalidate data-no-guard>
                    <div data-field="holiday_date"><label class="form-label" for="stHolDate">Date</label>
                        <input type="date" class="form-control" id="stHolDate" name="date"><div class="st-err"></div></div>
                    <div data-field="holiday_desc" class="flex-grow-1"><label class="form-label" for="stHolDesc">Name</label>
                        <input type="text" class="form-control" id="stHolDesc" name="desc" maxlength="255" placeholder="e.g. Christmas Day"><div class="st-err"></div></div>
                    <button type="submit" class="btn btn-primary st-hol-btn" id="stHolAdd"><i class="fa-solid fa-plus me-1"></i>Add</button>
                </form>
                <div class="st-hol-tools">
                    <div class="st-seg" role="group" aria-label="Show holidays">
                        <button type="button" class="active" data-hol-filter="upcoming">Upcoming <span id="stHolUp">0</span></button>
                        <button type="button" data-hol-filter="past">Past <span id="stHolPast">0</span></button>
                        <button type="button" data-hol-filter="all">All <span id="stHolAll">0</span></button>
                    </div>
                </div>
                <ul class="st-hol-list" id="stHolList" aria-live="polite"></ul>
            </div>

            <!-- 5. BACKUP -->
            <div class="st-card" data-st-section="backup" data-st-keywords="backup database download sql export" hidden>
                <div class="st-card-head">
                    <h5>Backup</h5>
                    <p>Keep a copy of the data in a safe place.</p>
                </div>
                <div class="st-row">
                    <div class="st-row-text">
                        <label>Download database backup</label>
                        <small>A full <code>.sql</code> file of all tables. It contains user data, so store it securely.</small>
                    </div>
                    <div class="st-row-ctl st-row-ctl-end">
                        <a href="settings/backup.php" class="btn btn-outline-primary" id="stBackup"><i class="fa-solid fa-download me-1"></i>Download backup</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
window.SETTINGS = {
    holidays: <?= json_encode($S['holidays'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    today: <?= json_encode(date('Y-m-d')) ?>
};
</script>
<script src="../assets/js/settings.js"></script>
