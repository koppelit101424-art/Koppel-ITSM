<?php
/*
 * ============================================================================
 *  ACTIVE DIRECTORY SETTINGS - TEMPLATE (v3.00)
 * ============================================================================
 *  ANO ITO : Kopya lang ito. Ang totoong file ay nasa LABAS ng web folder:
 *              /var/www/koppel-itsm-config/<staging|production>/ad.php
 *            may-ari: root, group: apache, mode: 640.
 *            WALANG password dito: ang AD username at password ng user mismo
 *            ang sinusubok (LDAPS bind), kaya walang service account.
 *  GAMIT   : sudo cp ITSM/shared/config/ad.example.php /var/www/koppel-itsm-config/staging/ad.php
 *            sudo chown root:apache ... && sudo chmod 640 ...
 *            Users > Integrations > Active Directory > Test connection
 *  DATA    : koppel.local (Samba AD: ad1 at ad2), nakita sa DNS
 *  OUTPUT  : array (binabasa ng shared/helpers/integrations.php)
 * ============================================================================
 */
return [
    'hosts'   => ['ad1.koppel.local', 'ad2.koppel.local'],     // domain controllers (LDAPS lang)
    'port'    => 636,                                          // LDAPS
    'domain'  => 'koppel.local',                               // jdelacruz -> jdelacruz@koppel.local
    'ca_file' => '/etc/pki/tls/certs/koppel-ad-ca.pem',        // CA ng ad1 + ad2 (Samba), pinagsama
    'timeout' => 5,                                            // segundo
];
