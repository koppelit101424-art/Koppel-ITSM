<?php
/*
 * ============================================================================
 *  SLA DATA (AJAX)
 * ============================================================================
 *  ANO ITO : Bagong laman ng SLA page kapag pinalitan ang petsa, para hindi
 *            na nire-reload ang buong page.
 *  GAMIT   : GET ?ajax=sla_data&start=YYYY-MM-DD&end=YYYY-MM-DD
 *  DATA    : sla_engine.php (sla_range), sla_body.php (HTML ng laman)
 *  OUTPUT  : JSON { success, html, start, end, active, label }
 * ============================================================================
 */
include __DIR__ . '/../../../includes/auth.php';
include __DIR__ . '/../../../includes/db.php';
require_once __DIR__ . '/../../../shared/helpers/permissions.php';   // Permissions (Enforce switch)
perm_require($conn, 'sla.view', true);
require_once __DIR__ . '/sla_engine.php';

$R = sla_range($_GET);
$start = $R['start'];
$end   = $R['end'];
ob_start();
include __DIR__ . '/sla_body.php';
$html = ob_get_clean();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(['success' => true, 'html' => $html, 'start' => $start, 'end' => $end, 'active' => $R['active'], 'label' => $R['label']],
                 JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
