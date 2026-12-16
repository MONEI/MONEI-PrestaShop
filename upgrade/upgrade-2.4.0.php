<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Upgrade to 2.4.0 - store agent checkouts and their payment attempts, and serve
 * the agent product feed.
 *
 * ⚠️ `registerHook()` in `install()` runs only on a fresh install: without this
 * script an upgrading shop serves no feed.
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

        // Checked on every shop, as upgrade-2.1.0.php does: registerHook() answers
        // false for a hook that is already attached, so judge the outcome.
        foreach (Shop::getShops(true, null, true) as $idShop) {
            if (Hook::isModuleRegisteredOnHook($module, 'actionDispatcherBefore', (int) $idShop)) {
                continue;
            }
            $module->registerHook('actionDispatcherBefore', [(int) $idShop]);
            if (!Hook::isModuleRegisteredOnHook($module, 'actionDispatcherBefore', (int) $idShop)) {
                Monei::logError('[MONEI] Upgrade to 2.4.0 could not register hook actionDispatcherBefore');

                return false;
            }
        }

        Monei::logDebug('[MONEI] Upgrade to 2.4.0 completed successfully');

        return true;
    } catch (Exception $e) {
        Monei::logError('[MONEI] Upgrade to 2.4.0 failed: ' . $e->getMessage());

        return false;
    }
}
