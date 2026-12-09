<?php
/*
 * ============================================================================
 *  SLA BODY (piraso ng SLA page)
 * ============================================================================
 *  ANO ITO : Laman ng SLA page na nagbabago ayon sa petsa: KPI cards,
 *            leaderboard at bawat priority. Ginagamit ng page mismo (unang
 *            bukas) at ng AJAX (palit ng petsa, walang reload).
 *  GAMIT   : $start = 'YYYY-MM-DD'; $end = 'YYYY-MM-DD';
 *            include __DIR__ . '/sla_body.php';
 *            (admin/ticket/sla.php at includes/sla_data.php)
 *  DATA    : sla_engine.php (sla_tickets, sla_summary, sla_targets)
 *  OUTPUT  : HTML lang
 * ============================================================================
 */
require_once __DIR__ . '/sla_engine.php';

$rows    = sla_tickets($conn, $start, $end);
$sum     = sla_summary($conn, $rows, $start, $end);
$targets = sla_targets($conn);
$team    = $sum['team'];
$h       = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$tone    = fn($p) => $p === null ? 'none' : ($p >= 90 ? 'good' : ($p >= 75 ? 'warn' : 'bad'));
$fmtPct  = fn($p) => $p === null ? '—' : rtrim(rtrim(number_format($p, 1), '0'), '.') . '%';
$pColor  = ['highest' => '#8b0a17', 'high' => '#dc2626', 'medium' => '#f59e0b', 'low' => '#2563eb', 'lowest' => '#93c5fd'];
$initials = function ($n) { $o = ''; foreach (array_slice(preg_split('/\s+/', trim((string) $n)), 0, 2) as $p) $o .= mb_strtoupper(mb_substr($p, 0, 1)); return $o ?: '?'; };
$utf = fn($v) => mb_check_encoding((string) $v, 'UTF-8') ? (string) $v : mb_convert_encoding((string) $v, 'UTF-8', 'ISO-8859-1');

// Ring gauge (SVG)
$ring = function ($pct, $tone) {
    $r = 30; $c = 2 * M_PI * $r; $v = $pct === null ? 0 : max(0, min(100, $pct));
    return '<svg class="sla-ring sla-t-' . $tone . '" viewBox="0 0 72 72" aria-hidden="true"><circle cx="36" cy="36" r="' . $r . '" class="sla-ring-bg"/>'
         . '<circle cx="36" cy="36" r="' . $r . '" class="sla-ring-fg" stroke-dasharray="' . round($c * $v / 100, 2) . ' ' . round($c, 2) . '"/></svg>';
};
$stars = function ($avg) {
    $o = '';
    for ($i = 1; $i <= 5; $i++) $o .= $avg >= $i - .25 ? '<i class="fa-solid fa-star"></i>' : ($avg >= $i - .75 ? '<i class="fa-solid fa-star-half-stroke"></i>' : '<i class="fa-regular fa-star"></i>');
    return $o;
};
?>
<!-- ===== KPI ===== -->
<div class="sla-kpis">
    <?php foreach ([
        ['First response', $team['response_pct'], $team['response_met'], 'fa-reply', 'Avg ' . sla_dur($team['avg_resp'])],
        ['Resolution',     $team['resolution_pct'], $team['resolution_met'], 'fa-flag-checkered', 'Avg ' . sla_dur($team['avg_res'])],
        ['Overall SLA met', $team['met_pct'], $team['met'], 'fa-circle-check', 'Response and resolution on time'],
    ] as [$label, $pct, $met, $icon, $foot]): $t = $tone($pct); ?>
    <div class="sla-kpi">
        <div class="sla-kpi-ring">
            <?= $ring($pct, $t) ?>
            <span class="sla-ring-val sla-t-<?= $t ?>"><?= $fmtPct($pct) ?></span>
        </div>
        <div class="min-w-0">
            <div class="sla-kpi-label"><i class="fa-solid <?= $icon ?> me-1"></i><?= $h($label) ?></div>
            <div class="sla-kpi-big"><?= (int) $met ?><small> / <?= (int) $team['total'] ?> on time</small></div>
            <div class="sla-kpi-foot"><?= $h($foot) ?></div>
        </div>
    </div>
    <?php endforeach; ?>

    <div class="sla-kpi sla-kpi-csat">
        <div class="min-w-0 flex-grow-1">
            <div class="sla-kpi-label"><i class="fa-solid fa-face-smile me-1"></i>Customer satisfaction</div>
            <?php if ($sum['csat']['n']): ?>
            <div class="sla-kpi-big"><?= number_format($sum['csat']['avg'], 1) ?><small> / 5</small> <span class="sla-stars"><?= $stars($sum['csat']['avg']) ?></span></div>
            <!-- CSAT = 4-5 stars, DSAT = 1-2 stars (bahagi ng lahat ng rating). PRIVATE ang rating bawat ticket. -->
            <div class="sla-sat">
                <span class="sla-sat-chip is-csat" title="Satisfied: 4 or 5 stars"><b><?= number_format($sum['csat']['csat'], 0) ?>%</b> CSAT</span>
                <span class="sla-sat-chip is-dsat" title="Dissatisfied: 1 or 2 stars"><b><?= number_format($sum['csat']['dsat'], 0) ?>%</b> DSAT</span>
            </div>
            <div class="sla-dist">
                <?php $max = max($sum['csat']['dist']) ?: 1; for ($i = 5; $i >= 1; $i--): $n = $sum['csat']['dist'][$i]; ?>
                <div class="sla-dist-row" title="<?= $n ?> rating<?= $n === 1 ? '' : 's' ?>"><span><?= $i ?>★</span><span class="sla-dist-bar"><span style="width:<?= round($n / $max * 100) ?>%"></span></span><b><?= $n ?></b></div>
                <?php endfor; ?>
            </div>
            <?php else: ?>
            <div class="sla-kpi-big text-muted">—</div>
            <div class="sla-kpi-foot">No ratings in this period yet.</div>
            <?php endif; ?>
        </div>
    </div>

    <div class="sla-kpi sla-kpi-stack">
        <div><span class="sla-kpi-label"><i class="fa-solid fa-check-double me-1"></i>Resolved</span><b><?= (int) $team['total'] ?></b></div>
        <div><span class="sla-kpi-label"><i class="fa-solid fa-inbox me-1"></i>Open now</span><b><?= (int) $sum['open'] ?></b></div>
        <div><span class="sla-kpi-label"><i class="fa-solid fa-star me-1"></i>Ratings</span><b><?= (int) $sum['csat']['n'] ?></b></div>
    </div>
</div>

<?php if (!$team['total']): ?>
<div class="sla-card sla-empty">
    <i class="fa-regular fa-calendar-xmark"></i>
    <b>No resolved or closed tickets in this period.</b>
    <span>Try a wider date range.</span>
</div>
<?php endif; ?>

<div class="sla-grid">
    <!-- ===== LEADERBOARD ===== -->
    <section class="sla-card">
        <div class="sla-card-head">
            <div><h5><i class="fa-solid fa-trophy me-2"></i>IT staff leaderboard</h5><p>Ranked by SLA met. Click a number to see the tickets.</p></div>
        </div>
        <div class="table-responsive">
            <table class="table sla-table mb-0">
                <thead>
                    <tr>
                        <th>#</th><th>IT staff</th><th class="text-center">Open</th><th class="text-center">Resolved</th>
                        <th class="text-center">Met</th><th class="text-center">Failed</th><th style="min-width:150px">SLA met</th>
                        <th class="text-center">Avg resolution</th><th title="Satisfied (4-5 stars) and dissatisfied (1-2 stars) share of ratings">CSAT / DSAT</th>
                    </tr>
                </thead>
                <tbody>
                <?php $rank = 0; foreach ($sum['board'] as $a): $rank++; $t = $tone($a['pct']); $name = $utf($a['name']); ?>
                    <tr>
                        <td><?php if ($a['total'] && $rank <= 3): ?><span class="sla-medal sla-medal-<?= $rank ?>"><?= $rank ?></span><?php else: ?><span class="sla-rank"><?= $rank ?></span><?php endif; ?></td>
                        <td>
                            <div class="sla-person">
                                <span class="tk-avatar"><?= $h($initials($name)) ?></span>
                                <span class="text-truncate"><?= $h($name) ?></span>
                            </div>
                        </td>
                        <td class="text-center"><span class="sla-num<?= $a['open'] ? ' is-open' : '' ?>"><?= (int) $a['open'] ?></span></td>
                        <td class="text-center fw-semibold"><?= (int) $a['total'] ?></td>
                        <td class="text-center">
                            <?php if ($a['met']): ?><button type="button" class="sla-chip is-met" data-sla-detail data-admin="<?= (int) $a['id'] ?>" data-type="met" data-name="<?= $h($name) ?>"><?= (int) $a['met'] ?></button>
                            <?php else: ?><span class="text-muted">0</span><?php endif; ?>
                        </td>
                        <td class="text-center">
                            <?php if ($a['failed']): ?><button type="button" class="sla-chip is-failed" data-sla-detail data-admin="<?= (int) $a['id'] ?>" data-type="not_met" data-name="<?= $h($name) ?>"><?= (int) $a['failed'] ?></button>
                            <?php else: ?><span class="text-muted">0</span><?php endif; ?>
                        </td>
                        <td>
                            <div class="sla-bar-wrap">
                                <span class="sla-bar sla-t-<?= $t ?>"><span style="width:<?= (float) ($a['pct'] ?? 0) ?>%"></span></span>
                                <b class="sla-t-<?= $t ?>"><?= $fmtPct($a['pct']) ?></b>
                            </div>
                        </td>
                        <td class="text-center text-nowrap"><?= $h(sla_dur($a['avg_res'])) ?></td>
                        <td class="text-nowrap">
                            <?php if ($a['csat'] !== null): ?>
                            <span class="sla-sat-chip sm is-csat" title="Satisfied: 4 or 5 stars"><?= number_format($a['csat_pct'], 0) ?>%</span>
                            <span class="sla-sat-chip sm is-dsat" title="Dissatisfied: 1 or 2 stars"><?= number_format($a['dsat_pct'], 0) ?>%</span>
                            <small class="text-muted" title="Average stars (number of ratings)"><?= number_format($a['csat'], 1) ?>★ (<?= (int) $a['csat_n'] ?>)</small>
                            <?php else: ?><small class="text-muted">Not rated</small><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$sum['board']): ?><tr><td colspan="9" class="text-center text-muted py-4">No data for this period.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- ===== BAWAT PRIORITY ===== -->
    <section class="sla-card">
        <div class="sla-card-head">
            <div><h5><i class="fa-solid fa-layer-group me-2"></i>By priority</h5><p>Business time vs. target (pending time not counted).</p></div>
        </div>
        <div class="sla-prios">
            <?php foreach (SLA_PRIORITIES as $p): if (!isset($targets[$p]) && !$sum['priority'][$p]['total']) continue; $v = $sum['priority'][$p]; ?>
            <div class="sla-prio">
                <div class="sla-prio-head">
                    <span class="sla-pill" style="--p: <?= $pColor[$p] ?>"><span></span><?= ucfirst($p) ?></span>
                    <small class="ms-auto text-muted"><?= (int) $v['total'] ?> ticket<?= $v['total'] === 1 ? '' : 's' ?></small>
                </div>
                <?php foreach ([['Response', 'response_pct', 'avg_resp', 'response'], ['Resolution', 'resolution_pct', 'avg_res', 'resolution']] as [$lbl, $pk, $ak, $tk]): $pv = $v[$pk]; $t = $tone($pv); ?>
                <div class="sla-prio-row">
                    <span class="sla-prio-lbl"><?= $lbl ?></span>
                    <span class="sla-bar sla-t-<?= $t ?>"><span style="width:<?= (float) ($pv ?? 0) ?>%"></span></span>
                    <b class="sla-t-<?= $t ?>"><?= $fmtPct($pv) ?></b>
                </div>
                <div class="sla-prio-meta">avg <?= $h(sla_dur($v[$ak])) ?> · target <?= $h(sla_dur($targets[$p][$tk] ?? null)) ?></div>
                <?php endforeach; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <div class="sla-legend">
            <span><i class="sla-dot sla-t-good"></i>90% and up</span>
            <span><i class="sla-dot sla-t-warn"></i>75–89%</span>
            <span><i class="sla-dot sla-t-bad"></i>below 75%</span>
        </div>
    </section>
</div>
