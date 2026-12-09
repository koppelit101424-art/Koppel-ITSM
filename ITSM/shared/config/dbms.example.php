<?php
/*
 * ============================================================================
 *  DATABASE ACCESS CHECK - TEMPLATE (v3.00)
 * ============================================================================
 *  ANO ITO : Kopya lang ito. Ang totoong file ay nasa LABAS ng web folder:
 *              /var/www/koppel-itsm-config/<staging|production>/dbms.php
 *            may-ari: root, group: apache, mode: 640. May password ito.
 *            Optional: kapag wala, localhost:3306 at walang monitor account
 *            (ang "Use ITSM credentials" na hindi naka-AD lang ang masusuri).
 *  GAMIT   : sudo cp ITSM/shared/config/dbms.example.php /var/www/koppel-itsm-config/production/dbms.php
 *            sudo nano ... ; sudo chown root:apache ... ; sudo chmod 640 ...
 *            Users > Integrations > Test connection
 *  DATA    : galing sa DBA. Ang monitor account ay read-only, hal.:
 *              CREATE USER 'itsm_monitor'@'localhost' IDENTIFIED BY '...';
 *              GRANT SELECT ON mysql.global_priv TO 'itsm_monitor'@'localhost';
 *  OUTPUT  : array (binabasa ng shared/helpers/integrations.php)
 * ============================================================================
 */
return [
    'host'         => 'localhost',     // database server ng mga user account
    'port'         => 3306,
    'monitor_user' => 'itsm_monitor',  // read-only: SELECT sa mysql.global_priv lang
    'monitor_pass' => 'CHANGE-ME',
];
