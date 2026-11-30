<?php
/*
 * ============================================================================
 *  CONFIG PATH HELPER
 * ============================================================================
 *  ANO ITO : Hinahanap ang mga file na may password (database, email) sa
 *            isang folder na NASA LABAS ng web folder, para hindi sila
 *            maabot ng browser kahit magkamali ang server config.
 *
 *            Folder ng credentials:
 *              /var/www/koppel-itsm-config/staging/      (staging)
 *              /var/www/koppel-itsm-config/production/   (production)
 *
 *  GAMIT   : require_once __DIR__ . '/<path>/shared/helpers/config_path.php';
 *
 *            $file = itsm_config_file('mail.php');
 *            if ($file !== null) { $config = require $file; }
 *
 *  DATA    : Ang environment ay hinuhulaan mula sa path ng project: kapag
 *            may "staging" sa path, staging; kung wala, production.
 *            (Parehong paraan ng includes/auth.php.)
 *
 *  OUTPUT  : Buong path ng file kapag nandoon ito, o null kapag wala.
 *
 *  PAANO ILIPAT ANG CREDENTIALS : sudo bash scripts/secure_credentials.sh
 * ============================================================================
 */

if (!function_exists('itsm_config_dir')) {

    /**
     * Folder ng credentials para sa environment na ito.
     *
     * @return string  hal. "/var/www/koppel-itsm-config/staging"
     */
    function itsm_config_dir(): string
    {
        // Pang-test lang: kapag may environment variable na ITSM_CONFIG_DIR,
        // iyon ang gagamitin (hal. sa command line). Sa Apache, wala ito.
        $override = getenv('ITSM_CONFIG_DIR');
        if (is_string($override) && $override !== '') {
            return rtrim($override, '/');
        }

        $env = (strpos(__DIR__, 'staging') !== false) ? 'staging' : 'production';

        return '/var/www/koppel-itsm-config/' . $env;
    }

    /**
     * Hanapin ang isang credentials file sa labas ng web folder.
     *
     * @param  string $name  Pangalan ng file, hal. "db.php" o "mail.php".
     * @return string|null   Buong path kapag nababasa ang file, null kapag wala.
     */
    function itsm_config_file(string $name): ?string
    {
        $file = itsm_config_dir() . '/' . basename($name);

        return is_readable($file) ? $file : null;
    }

    /**
     * Pangharang: huwag hayaang sumulat ang staging sa production database.
     *
     * Tinatawag ng includes/db.php pagkatapos kumonekta. Kapag staging ang
     * environment pero ang napiling database ay ang production
     * ("inventory_db"), hihinto agad ang request.
     *
     * @param  mysqli $conn  Ang bagong connection.
     * @return void
     */
    function itsm_guard_db_environment(mysqli $conn): void
    {
        if (basename(itsm_config_dir()) !== 'staging') {
            return;
        }

        $result = $conn->query('SELECT DATABASE()');
        $dbName = $result ? (string) $result->fetch_row()[0] : '';

        if ($dbName === 'inventory_db') {
            http_response_code(500);
            die('Staging is connected to the PRODUCTION database (inventory_db). '
              . 'Update /var/www/koppel-itsm-config/staging/db.php to use inventory_db_staging.');
        }
    }
}

/*
 * ----------------------------------------------------------------------------
 *  LOGGER
 * ----------------------------------------------------------------------------
 *  ANO ITO : Isinasama rito ang logger para abot din nito ang mga file na
 *            db.php lang ang kasama at walang auth.php (hal. forgot_password,
 *            reset_password, mga direktang tinatawag na script).
 *  OUTPUT  : log_activity(), log_system() at kusang log ng bawat request.
 * ----------------------------------------------------------------------------
 */
require_once __DIR__ . '/logger.php';
