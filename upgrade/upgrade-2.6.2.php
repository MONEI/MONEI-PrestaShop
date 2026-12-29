<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Upgrade to 2.6.2 - give a pending payment an order state that is not paid.
 *
 * The default was "Processing in progress", which PrestaShop counts as paid, so an
 * unpaid Multibanco order looked ready to ship. A shop that uses another state keeps it.
 */
function upgrade_module_2_6_2($module)
{
    try {
        $db = Db::getInstance();
        $table = '`' . _DB_PREFIX_ . 'configuration`';
        // Each scope has its own row, so only the rows with the old default change.
        $where = ' WHERE `name` = \'MONEI_STATUS_PENDING\' AND `value` = \''
            . (int) Configuration::getGlobalValue('PS_OS_PREPARATION') . '\'';

        if (!$db->getValue('SELECT COUNT(*) FROM ' . $table . $where, false)) {
            return true;
        }

        $stateId = $module->getAwaitingPaymentStateId();
        if (!$stateId || !$db->execute('UPDATE ' . $table . ' SET `value` = \'' . $stateId . '\', `date_upd` = NOW()' . $where)) {
            Monei::logError('[MONEI] Upgrade to 2.6.2 could not change the state for a pending payment');

            return false;
        }
        Configuration::resetStaticCache();

        Monei::logDebug('[MONEI] Upgrade to 2.6.2 completed successfully');

        return true;
    } catch (Exception $e) {
        Monei::logError('[MONEI] Upgrade to 2.6.2 failed: ' . $e->getMessage());

        return false;
    }
}
