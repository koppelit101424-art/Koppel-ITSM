<?php
/*
 * ============================================================================
 *  ADMIN TICKET LIST - ISANG ROW
 * ============================================================================
 *  ANO ITO : Iisang template ng row ng admin ticket list, para pareho ang
 *            itsura ng row sa unang load (ticket_list.php) at sa realtime
 *            update (ticket_row.php).
 *              tl_maps()                 -> workflow, kulay / icon ng status, atbp.
 *              tl_row_html($t, $ctx)     -> <tr>...</tr>
 *  GAMIT   : require_once __DIR__ . '/ticket_list_row.php';
 *            $ctx = ['canReassign' => bool, 'canUpdate' => bool]
 *  DATA    : $t = row mula sa query ng ticket_list.php (ticket_tb + requester + assignee)
 *  OUTPUT  : HTML string ng isang <tr>.
 * ============================================================================
 */

function tl_maps() {
    static $m = null;
    if ($m !== null) return $m;
    /* ---------- Workflow ng status (anong puwedeng ilipat) ---------- */
    $statusFlow = [
        'waiting for support'  => ['waiting for customer', 'in progress', 'escalated', 'pending', 'canceled'],
        'pending'              => ['waiting for support', 'in progress', 'canceled', 'resolved', 'closed'],
        'waiting for customer' => ['waiting for support', 'in progress', 'escalated', 'pending', 'canceled', 'resolved', 'closed'],
        'in progress'          => ['waiting for customer', 'escalated', 'pending', 'canceled', 'resolved', 'closed'],
        'escalated'            => ['in progress', 'waiting for customer', 'pending', 'canceled', 'resolved', 'closed'],
        'canceled'             => ['closed', 'reopened'],
        'resolved'             => ['closed', 'reopened'],
        'reopened'             => ['waiting for support', 'waiting for customer', 'in progress', 'escalated', 'pending', 'canceled', 'resolved', 'closed'],
        'closed'               => [],
    ];
    $statusMeta = [   // tone (lmr_table.css) + icon
        'waiting for support'  => ['blue',  'fa-headset'],
        'waiting for customer' => ['amber', 'fa-user-clock'],
        'in progress'          => ['blue',  'fa-spinner'],
        'pending'              => ['amber', 'fa-pause'],
        'escalated'            => ['red',   'fa-arrow-up-right-dots'],
        'reopened'             => ['blue',  'fa-rotate-left'],
        'resolved'             => ['green', 'fa-circle-check'],
        'canceled'             => ['gray',  'fa-ban'],
        'closed'               => ['slate', 'fa-lock'],
    ];
    $statusRank = ['waiting for support' => 1, 'reopened' => 1, 'waiting for customer' => 2, 'in progress' => 3,
                   'pending' => 4, 'escalated' => 5, 'resolved' => 6, 'canceled' => 7, 'closed' => 8];
    $cats = [
        'incident' => ['fa-triangle-exclamation', 'tk-c-incident', 'Incident'],
        'service'  => ['fa-screwdriver-wrench',   'tk-c-service',  'Service'],
        'change'   => ['fa-arrows-rotate',        'tk-c-change',   'Change'],
        'material' => ['fa-cart-shopping',        'tk-c-material', 'Material'],
    ];
    $prioRank = ['highest' => 5, 'high' => 4, 'medium' => 3, 'low' => 2, 'lowest' => 1];
    $initials = function ($name) {
        $out = '';
        foreach (array_slice(preg_split('/\s+/', trim((string) $name)), 0, 2) as $p) $out .= mb_strtoupper(mb_substr($p, 0, 1));
        return $out;
    };
    $m = compact('statusFlow', 'statusMeta', 'statusRank', 'cats', 'prioRank', 'initials');
    return $m;
}

/*
 * SLA ng isang OPEN na ticket ngayon (para sa "Needs attention" ng listahan):
 *   'breach' -> lampas na sa resolution target
 *   'risk'   -> 75% pataas na ng target ang nagamit
 *   'ok'     -> maayos ;  ''  -> hindi open (resolved / closed / canceled)
 * Parehong patakaran ng SLA page (sla_engine.php): business time lang, at hindi
 * bilang ang oras na "pending".
 */
function tl_sla_state(?mysqli $conn, array $t) {
    $status = strtolower((string) $t['status']);
    if (!$conn || in_array($status, ['resolved', 'closed', 'canceled'], true)) return '';
    require_once __DIR__ . '/sla_engine.php';
    static $targets = null;
    if ($targets === null) $targets = sla_targets($conn);
    $p = strtolower((string) ($t['priority'] ?: 'medium'));
    $target = $targets[$p]['resolution'] ?? 4320;
    $id = (int) $t['ticket_id'];
    $logs = [];
    foreach ($conn->query("SELECT old_value, new_value, created_at FROM ticket_logs WHERE field_name = 'status' AND ticket_id = $id ORDER BY created_at, log_id") as $l) {
        $logs[] = ['old' => strtolower(trim((string) $l['old_value'])), 'new' => strtolower(trim((string) $l['new_value'])), 'at' => strtotime($l['created_at'])];
    }
    $used = sla_effective_minutes(sla_calendar($conn), $logs, strtotime($t['date_created']), time());
    return $used > $target ? 'breach' : ($used >= $target * .75 ? 'risk' : 'ok');
}

// SQL ng listahan (iisa para sa page at sa realtime row)
/* Dagdag na column: sagot ng customer (status options), huling galaw (Archived), nakabinbing reopen request */
function tl_confirm_col() {
    require_once __DIR__ . '/../../../shared/helpers/ticket_flow.php';
    return "CASE WHEN LOWER(t.status) IN ('canceled', 'resolved', 'closed') THEN NULL ELSE " . tf_confirm_sql('t') . " END AS customer_confirm,
            " . tf_last_act_sql('t') . " AS last_act,
            CASE WHEN LOWER(t.status) IN ('resolved', 'closed') THEN " . tf_reopen_sql('t') . " ELSE NULL END AS reopen_reason";
}

function tl_select_sql() {
    return "
        SELECT t.ticket_id, t.ticket_number, t.user_id, t.ticket_category, t.impact, t.priority,
               t.subject, t.subject_details, t.issue, t.status, t.assigned_to, t.date_created,
               u.fullname AS requester, u.department,
               a.fullname AS assignee, " . tl_confirm_col() . "
        FROM ticket_tb t
        LEFT JOIN user_tb u ON u.user_id = t.user_id
        LEFT JOIN user_tb a ON a.user_id = t.assigned_to AND a.user_type = 'admin'
    ";
}

require_once __DIR__ . '/../../../shared/helpers/ticket_notify.php';   // tn_state(): NEW / UPDATED

function tl_row_html(array $t, array $ctx) {
    extract(tl_maps());
    $canReassign = !empty($ctx['canReassign']);
    $canUpdate   = !empty($ctx['canUpdate']);
    $h = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
    ob_start();
?>
<?php
                    $status  = strtolower((string) $t['status']);
                    $meta    = $statusMeta[$status] ?? ['blue', 'fa-circle'];
                    $prio    = strtolower((string) ($t['priority'] ?: 'medium'));
                    $cat     = $cats[strtolower((string) $t['ticket_category'])] ?? ['fa-ticket', '', ucfirst((string) $t['ticket_category'])];
                    $ts      = strtotime((string) $t['date_created']);
                    $details = trim((string) $t['subject_details']);
                    $issue   = trim((string) $t['issue']);
                    // Tooltip lang: putulin ang mahabang issue (buong text ay nasa View Ticket)
                    if (mb_strlen($issue) > 280) $issue = rtrim(mb_substr($issue, 0, 280)) . '…';
                    $data    = [
                        'id' => (int) $t['ticket_id'], 'number' => $t['ticket_number'], 'status' => $status,
                        'assigned' => (int) $t['assigned_to'], 'assignee' => (string) $t['assignee'],
                        'requester' => (string) $t['requester'], 'subject' => (string) $t['subject'],
                        'category' => strtolower((string) $t['ticket_category']), 'priority' => $prio,
                        'impact' => strtolower((string) $t['impact']), 'created' => $ts ? date('Y-m-d', $ts) : '',
                        'sla' => tl_sla_state($ctx['conn'] ?? null, $t),
                        // Archived: walang galaw nang N araw (Settings > Tickets); reopen: may request ang customer
                        'archived' => isset($ctx['conn'], $t['last_act']) && strtotime((string) $t['last_act']) < time() - tf_archive_days($ctx['conn']) * 86400,
                        'reopen' => !empty($t['reopen_reason']),
                        'next' => isset($ctx['conn']) ? tf_next_statuses($status, $statusFlow[$status] ?? [], (string) ($t['customer_confirm'] ?? ''), tf_confirm_mode($ctx['conn'])) : null,
                    ];
                ?>
                <?php
                    // NEW / UPDATED para sa user na ito (shared/helpers/ticket_notify.php)
                    $readState = !empty($ctx['me']) && !empty($ctx['conn']) ? tn_state($ctx['conn'], (int) $ctx['me'], (int) $t['ticket_id']) : '';
                ?>
                <tr data-ticket-id="<?= (int) $t['ticket_id'] ?>"<?= $readState ? ' class="tk-unread tk-unread-' . $readState . '" data-read="' . $readState . '"' : '' ?> data-at='<?= json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?>'>
                    <td data-order="<?= (int) $t['ticket_id'] ?>"><span class="tk-no"><?= $h($t['ticket_number']) ?></span><?php if ($readState): ?>
                        <span class="tk-new-badge tk-new-<?= $readState ?>" title="<?= $readState === 'new' ? 'You have not opened this ticket yet' : 'New message or update since you last opened it' ?>"><?= $readState === 'new' ? 'NEW' : 'UPDATED' ?></span><?php endif; ?></td>
                    <td>
                        <button type="button" class="at-person" data-at-profile="<?= (int) $t['user_id'] ?>" title="<?= $h(($t['requester'] ?: '') . (!empty($t['department']) ? ' · ' . $t['department'] : '')) ?>">
                            <span class="tk-avatar"><?= $h($initials($t['requester'])) ?></span>
                            <span class="min-w-0"><span class="at-person-name"><?= $h($t['requester'] ?: '—') ?></span>
                            <?php if (!empty($t['department'])): ?><span class="at-person-sub"><?= $h($t['department']) ?></span><?php endif; ?></span>
                        </button>
                    </td>
                    <td>
                        <span class="at-subject" title="<?= $h($issue) ?>"><?= $h($t['subject']) ?></span>
                        <?php if ($details !== ''): ?><span class="at-subject-sub" title="<?= $h($details) ?>"><?= $h($details) ?></span><?php endif; ?>
                    </td>
                    <td><span class="tk-cat <?= $cat[1] ?>"><i class="fa-solid <?= $cat[0] ?>"></i><?= $h($cat[2]) ?></span></td>
                    <td class="inv-xcol"><?= $t['impact'] !== '' ? $h(ucfirst($t['impact'])) : '<span class="text-muted">—</span>' ?></td>
                    <td data-order="<?= $prioRank[$prio] ?? 0 ?>"><span class="tk-prio tk-p-<?= $h($prio) ?>"><?= $h(ucfirst($prio)) ?></span></td>
                    <td class="at-assign-cell" data-order="<?= $h($t['assignee'] ?: '~') ?>">
                        <button type="button" class="at-chip-btn" data-at-assign <?= $status === 'closed' || !$canReassign ? 'disabled' : '' ?> title="<?= $h(($t['assignee'] ?: 'Unassigned') . ($status === 'closed' ? '' : ' · change assignee')) ?>">
                            <?php if ($t['assignee']): ?>
                                <span class="tk-who"><span class="tk-avatar"><?= $h($initials($t['assignee'])) ?></span><span class="at-name"><?= $h($t['assignee']) ?></span></span>
                            <?php else: ?>
                                <span class="tk-who is-none"><span class="tk-avatar"><i class="fa-solid fa-user-plus"></i></span>Unassigned</span>
                            <?php endif; ?>
                            <?php if ($status !== 'closed' && $canReassign): ?><i class="fa-solid fa-chevron-down at-caret"></i><?php endif; ?>
                        </button>
                    </td>
                    <td class="at-status-cell" data-order="<?= $statusRank[$status] ?? 99 ?>">
                        <button type="button" class="at-chip-btn" data-at-status <?= $status === 'closed' || !$canUpdate ? 'disabled' : '' ?> title="<?= $status === 'closed' ? 'Closed' : 'Change status' ?>">
                            <span class="lmr-status lmr-tone-<?= $meta[0] ?>"><i class="fa-solid <?= $meta[1] ?> me-1"></i><?= $h(ucwords($status)) ?></span>
                            <?php if ($status !== 'closed' && $canUpdate): ?><i class="fa-solid fa-chevron-down at-caret"></i><?php endif; ?>
                        </button>
                    </td>
                    <td data-order="<?= $ts ? date('Y-m-d H:i:s', $ts) : '' ?>">
                        <span class="tk-date"><?= $ts ? date('M d, Y', $ts) : '—' ?><span class="tk-time"><?= $ts ? date('h:i A', $ts) : '' ?></span></span>
                    </td>
                    <td class="at-actions-cell">
                        <div class="dropdown">
                            <button type="button" class="lmr-act-btn" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" aria-label="Actions for <?= $h($t['ticket_number']) ?>" title="Actions"><i class="bi bi-three-dots-vertical"></i></button>
                            <?php /* Laman: pinupunan ng admin_tickets.js kapag binuksan (mas maliit na page) */ ?>
                            <ul class="dropdown-menu dropdown-menu-end shadow-sm" data-uid="<?= (int) $t['user_id'] ?>"></ul>
                        </div>
                    </td>
                </tr>
<?php
    // Liit ng HTML: tanggalin ang indent / bagong linya (parehong itsura; ~600 KB na tipid sa 579 row)
    return preg_replace('/\s*\n\s*/', ' ', ob_get_clean());
}
