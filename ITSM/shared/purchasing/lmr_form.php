<?php
/*
 * ============================================================================
 *  PURCHASING LMR - PDF NG IT LMR FORM (live, may pirma ng IT at Purchasing)
 * ============================================================================
 *  ANO ITO : Para sa Purchasing LMR na ginawa mula sa IT LMR: ang IT LMR form
 *            mismo (kung ano ang kalagayan NGAYON: pirma ng IT + Approver /
 *            Canvassed ng Purchasing) bilang PDF. Ginagamit ng Download
 *            button ng form viewer (assets/js/lmr_form_viewer.js).
 *  GAMIT   : ticket/includes/lmr_form.php?id=<request_id>[&dl=1]
 *            (placeholder ng user/ o admin/)
 *  DATA    : purch_fetch_rows (saklaw ng user), pa_it_source(), lmr_form_pdf(),
 *            pa_pdf_extra()
 *  OUTPUT  : application/pdf (inline; dl=1 = download), o 403/404 na text
 * ============================================================================
 */

// Bawal buksan nang direkta: dapat dumaan sa placeholder ng user/ o admin/
if (!defined('ITSM_PORTAL') || !isset($conn)) {
    http_response_code(403);
    exit('Forbidden.');
}
require_once __DIR__ . '/purch_table.php';
require_once __DIR__ . '/purch_approval.php';
require_once __DIR__ . '/../helpers/lmr_form_pdf.php';
require_once __DIR__ . '/../helpers/it_user.php';

$fail = static function (int $code, string $msg) {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    exit($msg);
};

if (!purch_can($conn, 'purch.print')) $fail(403, purch_need_msg('purch.print'));
$viewer = purch_viewer($conn);
$id     = (int) ($_GET['id'] ?? 0);
$self   = $id > 0 ? purch_fetch_rows($conn, $viewer, [$id]) : [];
if (!$self) $fail(404, 'This request was not found, or you do not have access to it.');

$lmrId = (int) ($self[0]['lmr_id'] ?? 0);
$itNo  = pa_it_source($conn, $lmrId);
if ($itNo === '') $fail(404, 'This LMR was not made from an IT LMR.');

$pdf = lmr_form_pdf($conn, $itNo, itsm_is_it_user($conn, (int) $viewer['user_id']), pa_pdf_extra($conn, $lmrId));
if ($pdf === null) $fail(404, 'Could not make the form for this LMR.');

$name = preg_replace('/[^A-Za-z0-9._-]/', '_', purch_lmr_label($conn, trim((string) $self[0]['lmr_no']))) . '_LMR_form.pdf';
header('Content-Type: application/pdf');
header('Content-Disposition: ' . (!empty($_GET['dl']) ? 'attachment' : 'inline') . '; filename="' . $name . '"');
header('Content-Length: ' . strlen($pdf));
header('Cache-Control: private, no-store');
echo $pdf;
