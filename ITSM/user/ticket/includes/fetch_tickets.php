<?php
/*
 * ============================================================================
 *  FETCH TICKETS (AJAX)
 * ============================================================================
 *  ANO ITO : Nagbibigay ng rows ng "My Tickets". Ito ang NAG-IISANG lugar
 *            kung saan nakasulat ang itsura ng isang ticket row.
 *
 *  GAMIT   : fetch('?ajax=fetch_tickets')   (tingnan ang loadTickets() sa
 *            ticket/all_tickets.php)
 *
 *  DATA    : ticket_tb (tickets ng naka-login: $_SESSION['user_id']),
 *            user_tb (pangalan ng naka-assign na admin),
 *            ticket_ratings (CSAT rating)
 *
 *  OUTPUT  : HTML: isang <tr class="ticket-row" data-ticket-id="..."
 *            data-group="open|resolved|closed|canceled|archived"> bawat ticket,
 *            pinakabago muna. 9 na <td> (dapat tugma sa <thead> ng
 *            all_tickets.php): Ticket, Subject, Category, Impact, Priority,
 *            Assigned To, Status, Created, CSAT.
 *            Walang laman kapag walang ticket.
 * ============================================================================
 */
include 'includes/auth.php';
include 'includes/db.php';

// PERMISSIONS (kapag naka-ON ang module)
require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
perm_require($conn, 'tickets.view_own');
require_once __DIR__ . '/../../../shared/helpers/ticket_view.php';
tf_sweep($conn);   // automatic na status bago ipakita (fallback ng cron; ticket_flow.php)

$user_id = (int) $_SESSION['user_id'];

$stmt = $conn->prepare("
    SELECT t.ticket_id, t.ticket_number, t.ticket_category, t.impact, t.priority,
           t.subject, t.status, t.date_created,
           u.fullname AS assigned_admin,
           r.rating,
           " . tf_last_act_sql('t') . " AS last_act,
           CASE WHEN LOWER(t.status) IN ('resolved', 'closed') THEN " . tf_reopen_sql('t') . " ELSE NULL END AS reopen_reason
    FROM ticket_tb t
    LEFT JOIN user_tb u ON t.assigned_to = u.user_id AND u.user_type = 'admin'
    LEFT JOIN ticket_ratings r ON t.ticket_id = r.ticket_id
    WHERE t.user_id = ?
    ORDER BY t.ticket_id DESC
");
$stmt->bind_param('i', $user_id);
$stmt->execute();
$tickets = $stmt->get_result();

$h = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$archCut = time() - tf_archive_days($conn) * 86400;   // Archived: walang galaw nang N araw (Settings > Tickets)

// Uri ng request -> icon at kulay (kapareho ng tiles sa itaas ng page)
$cats = [
    'incident' => ['fa-triangle-exclamation', 'tk-c-incident', 'Incident'],
    'service'  => ['fa-screwdriver-wrench',   'tk-c-service',  'Service'],
    'change'   => ['fa-arrows-rotate',        'tk-c-change',   'Change'],
    'material' => ['fa-cart-shopping',        'tk-c-material', 'Material'],
];

// Status -> kulay (lmr_table.css tones) at grupo para sa chips
$tones = [
    'waiting for support'  => 'blue',  'in progress' => 'blue', 'escalated' => 'blue', 'reopened' => 'blue',
    'waiting for customer' => 'amber', 'pending'     => 'amber',
    'resolved' => 'green', 'closed' => 'slate', 'canceled' => 'gray',
];

while ($t = $tickets->fetch_assoc()):
    $status   = strtolower(trim((string) $t['status']));
    $tone     = $tones[$status] ?? 'blue';
    $group    = strtotime((string) $t['last_act']) < $archCut ? 'archived'
              : (in_array($status, ['resolved', 'closed', 'canceled'], true) ? $status : 'open');
    $catKey   = strtolower((string) $t['ticket_category']);
    $cat      = $cats[$catKey] ?? ['fa-ticket', '', ucfirst($catKey)];
    $prio     = strtolower((string) ($t['priority'] ?: 'medium'));
    $ts       = strtotime((string) $t['date_created']);
    $admin    = trim((string) $t['assigned_admin']);
    $initials = '';
    foreach (array_slice(preg_split('/\s+/', $admin), 0, 2) as $part) $initials .= mb_strtoupper(mb_substr($part, 0, 1));
    $rating   = (int) $t['rating'];
?>
<tr class="ticket-row" data-ticket-id="<?= (int) $t['ticket_id'] ?>" data-group="<?= $group ?>">
    <td data-order="<?= (int) $t['ticket_id'] ?>"><span class="tk-no"><?= $h($t['ticket_number']) ?></span></td>
    <td><span class="tk-subject" title="<?= $h($t['subject']) ?>"><?= $h($t['subject']) ?></span></td>
    <td><span class="tk-cat <?= $cat[1] ?>"><i class="fa-solid <?= $cat[0] ?>"></i><?= $h($cat[2]) ?></span></td>
    <td class="inv-xcol"><?= $t['impact'] !== '' ? $h(ucfirst($t['impact'])) : '<span class="text-muted">—</span>' ?></td>
    <td data-order="<?= ['highest' => 5, 'high' => 4, 'medium' => 3, 'low' => 2, 'lowest' => 1][$prio] ?? 0 ?>">
        <span class="tk-prio tk-p-<?= $h($prio) ?>"><?= $h(ucfirst($prio)) ?></span>
    </td>
    <td>
        <?php if ($admin !== ''): ?>
            <span class="tk-who"><span class="tk-avatar"><?= $h($initials) ?></span><?= $h($admin) ?></span>
        <?php else: ?>
            <span class="tk-who is-none"><span class="tk-avatar"><i class="fa-solid fa-user"></i></span>Unassigned</span>
        <?php endif; ?>
    </td>
    <td data-order="<?= $h($status) ?>"><span class="lmr-status lmr-tone-<?= $tone ?>"><?= $h(ucfirst($status)) ?></span><?php if (!empty($t['reopen_reason'])): ?>
        <span class="tk-reopen-tag" title="Waiting for IT Support to review your reopen request"><i class="fa-solid fa-rotate-left"></i> Reopen requested</span><?php endif; ?></td>
    <td data-order="<?= $ts ? date('Y-m-d H:i:s', $ts) : '' ?>">
        <span class="tk-date"><?= $ts ? date('M d, Y', $ts) : '—' ?><span class="tk-time"><?= $ts ? date('h:i A', $ts) : '' ?></span></span>
    </td>
    <td class="inv-xcol" data-order="<?= $rating ?>">
        <?php if ($rating > 0): ?>
            <span class="tk-stars" title="<?= $rating ?> of 5"><?php for ($i = 1; $i <= 5; $i++): ?><i class="fa-solid fa-star<?= $i > $rating ? ' off' : '' ?>"></i><?php endfor; ?></span>
        <?php else: ?>
            <span class="tk-unrated">Not rated</span>
        <?php endif; ?>
    </td>
</tr>
<?php endwhile; ?>
