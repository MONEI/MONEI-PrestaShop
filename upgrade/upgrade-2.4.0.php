<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Upgrade to 2.4.0 - store agent checkouts and their payment attempts.
 */
function upgrade_module_2_4_0($module)
{
    try {
        // The one definition of every table; each statement is CREATE TABLE IF NOT
        // EXISTS, so the existing tables are left alone. It answers false on failure.
        if ((include dirname(__FILE__) . '/../sql/install.php') === false) {
            Monei::logError('[MONEI] Upgrade to 2.4.0 could not create the agent tables');

            return false;
        }

        Monei::logDebug('[MONEI] Upgrade to 2.4.0 completed successfully');

        return true;
    } catch (Exception $e) {
        Monei::logError('[MONEI] Upgrade to 2.4.0 failed: ' . $e->getMessage());

        return false;
    }
}
