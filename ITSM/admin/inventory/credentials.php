<?php
/*
 * ============================================================================
 *  CREDENTIALS PAGE (Admin > Credentials)
 * ============================================================================
 *  ANO ITO : Pasukan ng page; nasa includes/creds_table.php ang laman.
 *  GAMIT   : index.php?page=inventory/credentials
 *  DATA    : credential_tb
 *  OUTPUT  : HTML ng page (jQuery, DataTables at Bootstrap ay galing na sa
 *            <head> ng admin/index.php, kaya hindi na isinasama ulit dito)
 * ============================================================================
 */
include __DIR__ . '/../../includes/auth.php';
include __DIR__ . '/../../includes/db.php';

include __DIR__ . '/includes/creds_table.php';
