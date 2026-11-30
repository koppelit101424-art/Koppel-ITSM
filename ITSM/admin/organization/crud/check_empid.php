<?php
/*
 * ============================================================================
 *  LUMANG CHECK NG EMP ID  -> wala na
 * ============================================================================
 *  ANO ITO : Dati ay bukas ito kahit hindi naka-login. Ang check ay nasa
 *            index.php?ajax=user_check_empid na (organization/includes/user_api.php).
 *  OUTPUT  : 404
 * ============================================================================
 */
http_response_code(404);
exit;
