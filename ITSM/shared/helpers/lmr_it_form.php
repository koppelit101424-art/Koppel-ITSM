<?php
/*
 * ============================================================================
 *  IT LMR FORM SA LOOB NG PURCHASING PRINT (tuloy-tuloy na form)
 * ============================================================================
 *  ANO ITO : Kapag galing sa IT LMR ang Purchasing LMR (Purchase button sa
 *            IT LMR > Active), HINDI bagong form ang pinipirmahan ng
 *            Purchasing. Ang mismong IT LMR form (may pirma na ng
 *            Pre-approver at IT Supervisor) ang ipi-print, at idinadagdag
 *            lang ang pirma ng Approver / Canvassed by / Canvassed approved
 *            by sa APPROVED BY, CANVASSED BY at CANVASSED APPROVED BY.
 *
 *            Kapareho ng admin/ticket/print/print_request.php ang markup
 *            (production template). Naka-scope sa .itf ang CSS para hindi
 *            magulo ang ibang form sa iisang print.
 *            KAPAG BINAGO ANG IT PRINT TEMPLATE, BAGUHIN DIN DITO.
 *
 *  GAMIT   : shared/purchasing/print_request.php
 *              echo lmr_it_form_css();                         (sa <head>, isang beses)
 *              echo lmr_it_form_html($conn, $itNo, $itBox, $paSig, $map);
 *  DATA    : request_tb (items), la_print_overlay (pirma ng IT),
 *            $paSig = pa_print_overlay(...) (pirma ng Purchasing)
 *  OUTPUT  : HTML ng isang form ('' kapag walang ganitong IT LMR)
 * ============================================================================
 */
require_once __DIR__ . '/lmr_approval.php';
require_once __DIR__ . '/lmr_old_unit.php';

if (!function_exists('lmr_it_form_html')) {

function lmr_it_form_css(): string
{
    // Mga value ng IT print na iba sa Purchasing print (font, lapad ng column)
    return '<style>
      .itf { font-size: 8px; }
      .itf.lmr-form { padding: 0; }
      .itf .row { margin-right: calc(-.5 * var(--bs-gutter-x)); }
      .itf th.desc { width: 25%; }
      .itf th.remarks { width: 18%; }
      .itf th.empty { width: 25%; }
      .itf td.prepared_by { vertical-align: middle; }
    </style>';
}

function lmr_it_form_html(mysqli $conn, string $itNo, bool $itBox, array $paSig): string
{
    $st = $conn->prepare('SELECT * FROM request_tb WHERE lmr_no = ? ORDER BY request_id ASC');
    $st->bind_param('s', $itNo);
    $st->execute();
    $items = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    if (!$items) return '';

    $h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $first = $items[0];
    $created = !empty($first['date_created']) && $first['date_created'] !== '0000-00-00' ? date('F j, Y', strtotime($first['date_created'])) : '';
    $boxText = $itBox ? lmr_print_box($conn, $itNo) : [];
    $la = la_print_overlay($conn, $itNo, false);                       // pirma ng IT (hindi nagagalaw dito)
    $itBlocks = substr($la['close'], 0, -strlen('</div>'));
    $dIt = $la['date'];
    $dPa = $paSig['date'];
    $date = static fn(string $d) => $d !== '' ? ':' . $h($d) : '';

    ob_start();
    ?>
  <div class="lmr-form itf" data-it-lmr="<?= $h($itNo) ?>">
    <div class="container"></div>
    <div class="row">
        <div class="col-4">
          <img src="../asset/img/Koppel.jpg" alt="" width="100px">
          <p>Koppel, Inc</p>
        </div>
        <div class="col-4">
          <h5>LOCAL MATERIALS REQUISITION</h5>
        </div>
    </div>
    <div class="row">
      <div class="col-8">
        <p class="caps">REQUISITIONING DEPT: &emsp;&emsp; <u><?= $h($first['department']) ?></u></p>
      <p class="caps">REQUESTOR: &emsp;&emsp; &emsp;<u><?= $h($first['requestor']) ?></u></p>
      </div>
      <div class="col-4">
        <p class="caps">LMR NO: &emsp;&emsp;<u><?= $h($first['lmr_no']) ?></u></p>
        <p class="caps">DATE: &emsp;&emsp;&emsp;<u><?= $h($created) ?></u></p>
        <p>P.0. NO: &emsp;&emsp;   ____________________________</p>
      </div>
    </div>

    <table>
      <thead>
        <tr>
          <th class="no">ITEM NO</th>
          <th class="model">ITEM</th>
          <th class="desc">DESCRIPTION</th>
          <th class="qty">QTY</th>
          <th class="oum">UoM</th>
          <th class="price">PRICE</th>
          <th class="date">DATE NEEDED</th>
          <th class="remarks">REMARKS</th>
          <?php if ($itBox): ?><th class="" ></th><?php endif; ?>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($items as $index => $item): ?>
        <tr>
          <td><?= $index + 1 ?></td>
    <td style="white-space: pre-wrap; "><?= $h($item['item']) ?></td>
    <td style="white-space: pre-wrap; text-align: left; padding-left: 5px;"><?= $h($item['description']) ?></td>
    <td style="white-space: pre-wrap;"><?= $h($item['quantity']) ?></td>
    <td style="white-space: pre-wrap;"><?= $h($item['UoM']) ?></td>
    <td style="white-space: pre-wrap;"></td>
    <td style="white-space: pre-wrap;"><?= $h($item['date_needed']) ?></td>
    <td style="white-space: pre-wrap; text-align: left; padding-left: 5px;"><?= $h($item['remarks']) ?></td>
    <?php if ($itBox): ?><td style="border: none; white-space: pre-wrap; text-align: left; padding-left: 5px;"><?= $h($boxText[(int) $item['request_id']] ?? '') ?></td><?php endif; ?>
        </tr>
        <?php endforeach; ?>
        <?php for ($i = 2; $i <= 17; $i++): ?>
        <tr>
          <td></td>
          <td></td><td></td><td></td><td></td><td></td><td></td><td></td>
        </tr>
        <?php endfor; ?>
      </tbody>
    </table>
    <?= $paSig['open'] ?>
    <table style="border-top: none;">
      <tr class="f">
            <td colspan="2">PREPARED BY: </td>
            <td >CHECKED BY: </td>
            <td> RECOMMENDED BY:</td>
            <td> NOTED BY:</td>
            <td> APPROVED BY:</td>
            <td> CANVASSED BY:</td>
            <td class="canvassed"> CANVASSED APPROVED BY:</td>
            <td class="distribution"> DISTRIBUTION</td>
        </tr>
        <tr>
            <td colspan="2" class="prepared_by"></td>
            <td class="checked_by"></td>
            <td class="recom_by"></td>
            <td class="noted_by"></td>
            <td class="approved_by"></td>
            <td class="distribution"></td>
            <td class="distribution"></td>
            <td class="distributions">Original Copy (Purchasing Dept.) <br> Duplicate Copy (Requititioning Dept) </td>
        </tr>
        <tr class="l">
            <td colspan="2"> Date:<?= $h($dIt('pre') ?: $created) ?></td>
            <td>  Date<?= $date($dIt('sup')) ?></td>
            <td>  Date<?= $date($dPa('recommend')) ?></td>
            <td>  Date<?= $date($dPa('noted')) ?></td>
            <td class="distribution">  Date<?= $date($dPa('approve')) ?></td>
            <td class="distribution">  Date<?= $date($dPa('canvass')) ?></td>
            <td class="distribution">  Date<?= $date($dPa('canvass_ok')) ?></td>
            <td class="distribution"></td>
        </tr>
    </table>
    <?= $itBlocks . $paSig['close'] /* pirma ng IT + pirma ng Purchasing, iisang lugar */ ?>
  </div>
    <?php
    return (string) ob_get_clean();
}

}
