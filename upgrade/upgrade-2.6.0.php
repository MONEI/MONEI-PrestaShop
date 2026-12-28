<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Upgrade to 2.6.0 - store the payment methods of each API key.
 */
function upgrade_module_2_6_0($module)
{
    try {
        // The one definition of every table; each statement is CREATE TABLE IF NOT
        // EXISTS, so the existing tables are left alone. It answers false on failure.
        if ((include dirname(__FILE__) . '/../sql/install.php') === false) {
            Monei::logError('[MONEI] Upgrade to 2.6.0 could not create the payment methods table');

            return false;
        }

        Monei::logDebug('[MONEI] Upgrade to 2.6.0 completed successfully');

        return true;
    } catch (Exception $e) {
        Monei::logError('[MONEI] Upgrade to 2.6.0 failed: ' . $e->getMessage());

        return false;
    }
}
