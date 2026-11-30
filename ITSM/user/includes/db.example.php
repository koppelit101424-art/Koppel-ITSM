<?php
/*
 * ============================================================================
 *  DATABASE CONFIG (TEMPLATE)
 * ============================================================================
 *  ANO ITO : Template ng database connection. Ang totoong "db.php" ay
 *            naka-.gitignore dahil may password.
 *
 *  GAMIT   : Dalawang paraan sa bawat server:
 *
 *            A. MAS LIGTAS (password sa labas ng web folder)
 *               1. cp db.example.php db.php, tapos palitan ang CHANGE_ME
 *               2. sudo bash scripts/secure_credentials.sh
 *                  -> ililipat nito ang laman sa
 *                     /var/www/koppel-itsm-config/<env>/db.php
 *                     at gagawing maikling "loader" ang db.php dito.
 *
 *            B. SIMPLE (password dito mismo)
 *               cp db.example.php db.php, tapos palitan ang CHANGE_ME
 *
 *  DATA    : Manual na nilalagay ng admin ng server. Gumamit ng database
 *            user na para lang sa app (huwag "root").
 *
 *  OUTPUT  : $conn  (mysqli connection na ginagamit ng lahat ng page)
 * ============================================================================
 */
    // Database connection
    // $host = "CHANGE_ME";
    // $user = "CHANGE_ME";
    // $pass = "CHANGE_ME";
    // $db   = "CHANGE_ME";


    $host = "CHANGE_ME";
    $user = "CHANGE_ME";
    $pass = "CHANGE_ME";
    $db   = "CHANGE_ME";

    // Logger (user logs + system logs). Kasama rito para abot din ang mga
    // file na db.php lang ang kasama. Tingnan: shared/helpers/logger.php
    require_once __DIR__ . '/../../shared/helpers/logger.php';

    $conn = new mysqli($host, $user, $pass, $db);

    if ($conn->connect_error) {
        die("Connection failed: " . $conn->connect_error);
    }
?>
