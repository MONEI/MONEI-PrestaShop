<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Upgrade to 2.4.0 - store agent checkouts and their payment attempts, serve the
 * agent product feed, and accept the PAID_OUT and PENDING_PROCESSING payment statuses.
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

        // The tables already exist, so install.php cannot add the statuses to them.
        // Without them, every save of such a payment throws under strict SQL mode.
        $statuses = 'ENUM("PENDING", "SUCCEEDED", "FAILED", "CANCELED", "REFUNDED", "PARTIALLY_REFUNDED", "AUTHORIZED", "EXPIRED", "UNKNOWN", "PAID_OUT", "PENDING_PROCESSING") DEFAULT "PENDING"';
        foreach (['monei2_payment', 'monei2_history'] as $table) {
            if (!Db::getInstance()->execute('ALTER TABLE `' . _DB_PREFIX_ . $table . '` MODIFY `status` ' . $statuses)) {
                Monei::logError('[MONEI] Upgrade to 2.4.0 could not add the PAID_OUT and PENDING_PROCESSING statuses to ' . $table);

                return false;
            }
        }

        // ⚠️ Hook::registerHook() deletes the module's module_shop row on every shop
        // in its list that is inactive or hidden from the employee running the
        // upgrade, which turns MONEI off there (upgrade-2.2.0.php). Keep the rows as
        // they are now and put back any that it removes.
        $db = Db::getInstance();
        $moduleShops = $db->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'module_shop` WHERE `id_module` = ' . (int) $module->id,
            true,
            false
        );
        if (!is_array($moduleShops)) {
            Monei::logError('[MONEI] Upgrade to 2.4.0 could not read the module shops');

            return false;
        }

        // Every shop, not Shop::getShops(): an inactive shop also serves the feed once it is back.
        $shopIds = array_map('intval', Shop::getCompleteListOfShopsID());
        $missingOn = static function () use ($module, $shopIds) {
            return array_values(array_filter($shopIds, static function ($idShop) use ($module) {
                return !Hook::isModuleRegisteredOnHook($module, 'actionDispatcherBefore', $idShop);
            }));
        };

        $missing = $missingOn();
        if ($missing) {
            // registerHook() answers false for a hook already attached; the check below decides.
            $module->registerHook('actionDispatcherBefore', $missing);
        }
        foreach ($moduleShops as $row) {
            if (!$db->insert('module_shop', $row, false, false, Db::INSERT_IGNORE)) {
                Monei::logError('[MONEI] Upgrade to 2.4.0 could not put back MONEI on shop ' . (int) $row['id_shop']);

                return false;
            }
        }
        if ($missingOn()) {
            Monei::logError('[MONEI] Upgrade to 2.4.0 could not register hook actionDispatcherBefore');

            return false;
        }

        Monei::logDebug('[MONEI] Upgrade to 2.4.0 completed successfully');

        return true;
    } catch (Exception $e) {
        Monei::logError('[MONEI] Upgrade to 2.4.0 failed: ' . $e->getMessage());

        return false;
    }
}
