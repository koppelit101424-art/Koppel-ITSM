<?php
/*
 * ============================================================================
 *  PURCHASING LMR - PRINT FORM (shared: user + admin)
 * ============================================================================
 *  ANO ITO : "Local Materials Requisition" ng lahat ng item sa iisang LMR No.
 *            OPISYAL NA FORM NG KUMPANYA: kapareho ng print form ng production.
 *            Huwag baguhin ang layout / itsura. Ang nadagdag lang:
 *              IT reco box (bakanteng huling column): IT users lang;
 *              Requestor Name, Project/Customer (linya kapag blangko), at
 *              pangalan sa PREPARED BY, at company ng requestor sa heading
 *              (Koppel, Inc kapag blangko).
 *
 *  GAMIT   : Hindi direktang binubuksan. Tinatawag ng placeholder:
 *              user/ticket/includes/print_purch_request.php?lmr_no=<LMR#>
 *              admin/ticket/includes/print_purch_request.php?lmr_no=<LMR#>
 *              ...?ids=12,34,56  (maraming LMR sa iisang print)
 *
 *  DATA    : $_GET['lmr_no'] o $_GET['ids'] -> purch_fetch_rows() (mga item na nakikita lang
 *            ng user), purch_lmr_tb (requestor, project_customer, prepared_by)
 *
 *  OUTPUT  : HTML na kusang nagpi-print (walang sidebar / header).
 * ============================================================================
 */

// Bawal buksan nang direkta: dapat dumaan sa placeholder ng user/ o admin/
// (sila ang nagpapatakbo ng login check at database connection).
if (!defined('ITSM_PORTAL') || !isset($conn)) {
    http_response_code(403);
    exit('Forbidden.');
}
require_once __DIR__ . '/purch_table.php';

// Papunta sa ITSM/assets: iba ang lalim kapag index.php o ticket/includes/*.php ang URL
$assets = basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) === 'index.php' ? '../assets/' : '../../../assets/';

// PERMISSIONS: Print (kapag naka-ON ang Purchasing LMR)
if (!purch_can($conn, 'purch.print')) {
    http_response_code(403);
    echo '<link rel="stylesheet" href="' . $assets . 'vendor/bootstrap-icons/bootstrap-icons.min.css"><link rel="stylesheet" href="' . $assets . 'css/perm_gate.css">'
       . perm_page_lock(purch_pkey('purch.print') ?: 'purch.print', 'this print-out');
    exit;
}

/*
 * ALIN ANG IPI-PRINT (iisang file, bawat LMR sa sariling page):
 *   ?lmr_no=<LMR#>       isang LMR
 *   ?ids=12,34,56        maraming LMR (isang request_id bawat LMR; max 50 LMR)
 * Buong LMR ang naka-print; ang mga hindi nakikita ng user ay hindi kasama.
 */
const PURCH_PRINT_MAX = 50;
$viewer = purch_viewer($conn);
// IT reco box (huling column): IT users lang
require_once __DIR__ . '/../helpers/it_user.php';
$itBox = itsm_is_it_user($conn, (int) $viewer['user_id']);
$lmrNo  = trim((string) ($_GET['lmr_no'] ?? ''));
$nos    = $lmrNo !== '' ? [$lmrNo] : [];
if (!$nos) {
    $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string) ($_GET['ids'] ?? ''))), static fn($n) => $n > 0)));
    if (!$ids) {
        die('LMR No is required.');
    }
    $noOf = array_column(purch_fetch_rows($conn, $viewer, $ids), 'lmr_no', 'request_id');
    foreach ($ids as $n) {                                     // ayos: gaya ng pagkakasunod sa listahan
        if (isset($noOf[$n])) $nos[] = trim((string) $noOf[$n]);
    }
    $nos = array_values(array_unique($nos));
}
if (count($nos) > PURCH_PRINT_MAX) {
    http_response_code(422);
    die('You can print up to ' . PURCH_PRINT_MAX . ' LMRs at a time.');
}
$groups = $nos ? purch_group_rows(purch_utf8(purch_fetch_rows($conn, $viewer, [], $nos))) : [];
$forms  = [];
foreach ($nos as $no) {
    if (!empty($groups[$no])) $forms[$no] = $groups[$no];
}
if (!$forms) {
    http_response_code(404);
    die('This LMR was not found, or you do not have access to it.');
}

$e           = static fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$isCancelled = static fn($it) => strtolower(trim((string) $it['status'])) === 'cancelled';
// Pirma (signature over printed name): Approver / Canvassed by / Canvassed approved by.
// ?map=1 = drag & drop ng lugar ng pirma (Purchasing LMR settings; admin lang, isang LMR)
require_once __DIR__ . '/purch_approval.php';
require_once __DIR__ . '/../helpers/lmr_it_form.php';   // galing sa IT LMR: ang IT LMR form mismo ang pinipirmahan (tuloy-tuloy)
$paMap = !empty($_GET['map']) && strcasecmp((string) ($_SESSION['user_type'] ?? ''), 'admin') === 0;
if ($paMap) $forms = array_slice($forms, 0, 1, true);
$title       = count($forms) === 1 ? (string) ($forms[array_key_first($forms)][0]['lmr_label'] ?? array_key_first($forms)) : count($forms) . ' LMRs';
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
      <link href="<?= $assets ?>vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
  <title><?= $e($title) ?> - Local Materials Requisition</title>
  <?= pa_print_css() ?>
  <?= lmr_it_form_css() /* IT LMR form (galing sa IT LMR ang Purchasing LMR) */ ?>
  <style>
    body { 
        font-family: 'Times New Roman', Times, serif; 
        font-size: 10px; /* smaller font */
  
    }
    .container{
      padding-top: 55px;
    }
    table { 
      border: 0.1px solid black;
      font-weight: 100;
      width: 100%; 
      text-align: center;
      align-items: center;
    }
    th{
      text-align: center;
    }
    th, td {
      border: 0.1px solid black;
    }
    td{
      height: 20px;
    }
    h5{
      font-size: small;
      font-weight: bold;
    }
    th.no { width: 5%; }
    th.model { width: 7%; }
    th.desc { width: 30%; }
    th.qty { width: 7%; }
    th.oum { width: 7%; }
    th.price { width: 7%; }
    th.date { width: 7%; }
    th.remarks { width: 20%; }
    th.empty { width: 20%; border: none;}

    p{
      margin-left:23px;
    }

    td.prepared_by{width: 11.2%; height: 65px; vertical-align: bottom;}
    td.checked_by, td.recom_by, td.noted_by, td.approved_by{width: 9.5%;}
    td.distribution{border-right: none; width: 12%;}
    td.distributions{border-right: none; width: 15.5%;}
    td.canvassed{width: 2%;}
    .f{
      align-items: center;
      text-align: center;
    }
    .l{
      text-align: left;
    }
    .caps{
      text-transform: uppercase;
    }
    table td {
    white-space: pre-wrap;
}
    /* Maraming LMR sa iisang print: bawat isa sa bagong page */
    .lmr-form + .lmr-form { break-before: page; }
    /* Landscape; ang laki ng papel ay nasa print dialog pa rin (A4, Letter o Legal) */
    @page { size: landscape; margin: 10mm; }
    .lmr-form { padding: 0 1px; }
    .lmr-form .row { margin-right: 0; }              /* huwag lumampas sa kanan (napuputol ang guhit) */
    tr, .lmr-sign { break-inside: avoid; }
  </style>
</head>
<body>
<?php $paN = 0; foreach ($forms as $lmrNo => $items):
$first     = $items[0];
// Galing sa IT LMR: IT LMR form (may pirma na ng IT) + pirma ng Purchasing; walang bagong form
$itNo      = pa_it_source($conn, (int) ($first['lmr_id'] ?? 0));
// Pirma ng LMR na ito; sa IT LMR form: walang Prepared / Checked ng Purchasing (pirma na ng IT ang nandoon)
$paSig     = pa_print_overlay($conn, (int) ($first['lmr_id'] ?? 0), $paMap, $paN++, $itNo !== '' ? ['prepared', 'checked'] : []);
$itHtml    = $itNo !== '' ? lmr_it_form_html($conn, $itNo, $itBox, $paSig) : '';
if ($itHtml !== '') { echo $itHtml; continue; }
$requestor = trim((string) ($first['lmr_requestor'] ?? '')) ?: trim((string) ($first['requestor_name'] ?? ''));
$prepared  = trim((string) ($first['prepared_by'] ?? '')) ?: $requestor;      // gumawa ng LMR (kapag iba sa requestor)
$project   = trim((string) ($first['project_customer'] ?? ''));
$created   = !empty($first['date_created']) && strpos((string) $first['date_created'], '0000') !== 0
    ? date('F j, Y', strtotime((string) $first['date_created'])) : '';
$allCancelled = !array_filter($items, static fn($it) => !$isCancelled($it));      // buong LMR ay cancelled
// Heading: company ng requestor (HEEC / HIMC / HI-AIRE); blangko, Koppel o "Others" -> "Koppel, Inc"
$company   = trim((string) ($first['company'] ?? ''));
$coKey     = strtolower(rtrim($company, '.'));
$heading   = ($company === '' || $coKey === 'others' || strpos($coKey, 'koppel') === 0) ? 'Koppel, Inc' : $company;
?>
  <div class="lmr-form">
    <div class="container"></div>
    <div class="row">
        <div class="col-4">
          <p><?= $e($heading) ?></p>
        </div>
        <div class="col-4">
          <h5>LOCAL MATERIALS REQUISITION</h5>
        </div>
    </div>
    <div class="row">
      <div class="col-8">
        <p class="caps">REQUISITIONING DEPT: &emsp;&emsp; <u><?= $e($first['department']) ?></u></p>
        <p class="caps">REQUESTOR NAME: &emsp;&emsp; &emsp;<u><?= $e($requestor) ?></u></p>
        <p class="caps">PROJECT/CUSTOMER: &emsp;&emsp; &emsp;<?= $project !== '' ? '<u>' . $e($project) . '</u>' : '____________________________' ?></p>
      </div>
      <div class="col-4">
        <p class="caps">LMR NO: &emsp;&emsp;<u><?= $e($first['lmr_label'] ?? $lmrNo) ?></u><?= $allCancelled ? ' (CANCELLED)' : '' ?></p>
        <p class="caps">DATE: &emsp;&emsp;&emsp;<u><?= $e($created) ?></u></p>
        <p>P.O. NO: &emsp;&emsp;   ____________________________</p>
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
          <th class="date">DATE NEEDED</th>
          <th class="remarks">REMARKS</th>
          <?php if ($itBox): ?><th class="" ></th><?php endif; ?>
        </tr>
      </thead>
      <tbody class="lmr-rows">
      <?php foreach ($items as $index => $item): ?>
        <tr>
          <td><?= $index + 1 ?></td>
        <td style="white-space: pre-wrap; "><?= $e($item['item']) ?><?= !$allCancelled && $isCancelled($item) ? ' (CANCELLED)' : '' ?></td>
        <td style="white-space: pre-wrap; text-align: left; padding-left: 5px;"><?= $e($item['description']) ?></td>
        <td style="white-space: pre-wrap;"><?= $e($item['quantity']) ?></td>
        <td style="white-space: pre-wrap;"><?= $e($item['UoM']) ?></td>
        <td style="white-space: pre-wrap;"><?= $e($item['date_needed']) ?></td>
        <td style="white-space: pre-wrap; text-align: left; padding-left: 5px;"><?= $e($item['remarks']) ?></td>

        </tr>
        <?php endforeach; ?>
        <!-- Mga bakanteng row: idinadagdag ng script sa ibaba (sakto sa isang page) -->
      </tbody>
        
    </table>
    <?= $paSig['open'] ?>
    <table class="lmr-sign" style="border-top: none;">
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
          <td colspan="2" class="prepared_by"><?php /* blangko: pirma + pangalan ng gumawa (Prepared by, pa_print_overlay) */ ?></td>
          
          <td class="checked_by"></td>
          <td class="recom_by"></td>
            <td class="noted_by"></td>
            <td class="approved_by"></td>
            <td class="distribution"></td>
            <td class="distribution"></td>
            <td class="distributions">Original Copy (Purchasing Dept.) <br> Duplicate Copy (Requisitioning Dept) </td>
        </tr>      
        <tr class="l">
            <td colspan="2"> Date:<?= $e($paSig['date']('prepared') ?: $created) ?></td>
            <td>  Date<?= ($d = $paSig['date']('checked')) !== '' ? ':' . $e($d) : '' ?></td>
            <td>  Date<?= ($d = $paSig['date']('recommend')) !== '' ? ':' . $e($d) : '' ?></td>
            <td>  Date<?= ($d = $paSig['date']('noted')) !== '' ? ':' . $e($d) : '' ?></td>
            <td class="distribution">  Date<?= ($d = $paSig['date']('approve')) !== '' ? ':' . $e($d) : '' ?></td>
            <td class="distribution">  Date<?= ($d = $paSig['date']('canvass')) !== '' ? ':' . $e($d) : '' ?></td>
            <td class="distribution">  Date<?= ($d = $paSig['date']('canvass_ok')) !== '' ? ':' . $e($d) : '' ?></td>
        </tr>
    </table>
    <?= $paSig['close'] ?>

  </div>
<?php endforeach; ?>

<script>
  /*
   * BAKANTENG ROW: sakto sa isang page.
   * Sinusukat ang form sa pinakamaliit na bahaging magkapareho ng A4 at Letter
   * (landscape, 10mm margin): 259mm x 190mm, kaya kasya sa alinman sa dalawa.
   * Kapag lampas na ang mga item: walang bakanteng row; tuloy sa susunod na
   * page at umuulit ang header (kapareho ng production).
   */
  (function () {
    var PAGE_W = 259, PAGE_H = 190, SAFE = 3;                 // mm (SAFE: palugit sa pagkakaiba ng browser)
    var mm = 96 / 25.4;
    function blankRow() {
      var tr = document.createElement('tr');
      for (var i = 0; i < 7; i++) tr.appendChild(document.createElement('td'));
      return tr;
    }
    var waiting = false;
    function fill() {
      var later = false;
      Array.prototype.forEach.call(document.querySelectorAll('.lmr-form'), function (form) {
        var body = form.querySelector('.lmr-rows');
        if (!body || form.dataset.filled) return;             // IT LMR form: may sarili nang bakanteng row
        var room = (PAGE_H - SAFE) * mm;
        form.style.width = PAGE_W + 'mm';
        // Walang layout (hal. nakatagong iframe ng live na form): laging 0 ang taas, kaya
        // walang katapusang loop (crash ng tab). Hintayin munang lumabas (resize).
        if (!form.offsetHeight) { form.style.width = ''; later = true; return; }
        var guard = 0;
        while (form.offsetHeight <= room && guard++ < 60) body.appendChild(blankRow());
        if (body.lastElementChild && !body.lastElementChild.textContent.trim()) body.lastElementChild.remove();   // ang lumampas
        form.style.width = '';
        form.dataset.filled = '1';
      });
      if (later && !waiting) { waiting = true; window.addEventListener('resize', function again() { if (document.body.offsetHeight) { window.removeEventListener('resize', again); waiting = false; fill(); } }); }
    }
    fill();
  })();

</script>
<?= pa_print_js($paMap, $assets) /* auto print kapag loaded na ang mga pirma (walang print sa map mode) */ ?>
</body>
</html>
<?php $conn->close(); ?>
