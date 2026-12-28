<?php
$sql = [];

$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'monei2_payment` (
    `id_payment` VARCHAR(50) NOT NULL,
    `id_cart` INT(11) NOT NULL,
    `id_order` INT(11) DEFAULT NULL,
    `id_order_monei` VARCHAR(50) DEFAULT NULL,
    `amount` INT(11) NOT NULL,
    `refunded_amount` INT(11) DEFAULT NULL,
    `currency` VARCHAR(3) DEFAULT NULL,
    `authorization_code` VARCHAR(50) DEFAULT NULL,
    `status` ENUM("PENDING", "SUCCEEDED", "FAILED", "CANCELED", "REFUNDED", "PARTIALLY_REFUNDED", "AUTHORIZED", "EXPIRED", "UNKNOWN", "PAID_OUT", "PENDING_PROCESSING") DEFAULT "PENDING",
    `is_captured` TINYINT(1) DEFAULT 0,
    `status_code` VARCHAR(10) DEFAULT NULL,
    `date_add` DATETIME,
    `date_upd` DATETIME,
    PRIMARY KEY (`id_payment`),
    INDEX (`id_cart`),
    INDEX (`id_order`),
    INDEX (`id_order_monei`),
    INDEX (`id_cart`, `id_order_monei`),
    INDEX (`id_order`, `id_order_monei`),
    INDEX (`id_cart`, `id_order`, `id_order_monei`)
) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8;';

$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'monei2_history` (
    `id_history` INT(11) NOT NULL AUTO_INCREMENT,
    `id_payment` VARCHAR(50) NOT NULL,
    `status` ENUM("PENDING", "SUCCEEDED", "FAILED", "CANCELED", "REFUNDED", "PARTIALLY_REFUNDED", "AUTHORIZED", "EXPIRED", "UNKNOWN", "PAID_OUT", "PENDING_PROCESSING") DEFAULT "PENDING",
    `status_code` VARCHAR(4) DEFAULT NULL,
    `response` VARCHAR(4000) DEFAULT NULL,
    `date_add` DATETIME,
    PRIMARY KEY (`id_history`),
    INDEX (`id_payment`),
    INDEX (`status_code`),
    INDEX (`id_payment`, `status_code`)
) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8;';

$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'monei2_customer_card` (
    `id_customer_card` INT(11) NOT NULL AUTO_INCREMENT,
    `id_customer` INT(11) NOT NULL,
    `brand` VARCHAR(50) DEFAULT NULL,
    `country` VARCHAR(4) DEFAULT NULL,
    `last_four` VARCHAR(20) NOT NULL,
    `expiration` BIGINT NOT NULL,
    `tokenized` VARCHAR(255) NOT NULL,
    `date_add` DATETIME DEFAULT NULL,
    PRIMARY KEY (`id_customer_card`),
    INDEX (`id_customer`)
) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8;';

$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'monei2_refund` (
    `id_refund` INT(11) NOT NULL AUTO_INCREMENT,
    `id_payment` VARCHAR(50) NOT NULL,
    `id_history` INT(11) DEFAULT NULL,
    `id_employee` INT(11) DEFAULT NULL,
    `reason` ENUM("duplicated", "fraudulent", "requested_by_customer") DEFAULT "requested_by_customer",
    `amount` INT(11) DEFAULT NULL,
    `date_add` DATETIME DEFAULT NULL,
    PRIMARY KEY (`id_refund`),
    INDEX (`id_payment`),
    INDEX (`id_history`),
    INDEX (`id_employee`)
) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8;';

$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'monei2_order_payment` (
    `id_payment` VARCHAR(50) NOT NULL,
    `id_order` INT(11) NOT NULL,
    `date_add` DATETIME DEFAULT NULL,
    PRIMARY KEY (`id_payment`),
    INDEX (`id_order`)
) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8;';

// PrestaShop customer -> MONEI customer, per MONEI account and mode. Not dropped on
// uninstall: the MONEI customers outlive the module, and only these rows let a
// later erasure reach them.
$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'monei2_customer` (
    `id_monei2_customer` INT(11) NOT NULL AUTO_INCREMENT,
    `id_customer` INT(11) NOT NULL,
    `account_id` VARCHAR(64) NOT NULL,
    `mode` VARCHAR(4) NOT NULL,
    `monei_customer_id` VARCHAR(64) NOT NULL,
    `date_add` DATETIME DEFAULT NULL,
    PRIMARY KEY (`id_monei2_customer`),
    UNIQUE KEY `monei2_customer_link` (`id_customer`, `account_id`, `mode`)
) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8;';

// Agent checkouts and their payment attempts. The ids are ascii_bin: the default
// utf8 collation is case-insensitive, and `ucs_a…` and `ucs_A…` are two checkouts.
$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'monei2_agent_checkout` (
    `checkout_id` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `id_customer` INT(11) NOT NULL,
    `id_quote_cart` INT(11) DEFAULT NULL,
    `id_shop` INT(11) NOT NULL,
    `mode` CHAR(4) NOT NULL,
    `id_cart` INT(11) DEFAULT NULL,
    `order_ref` VARCHAR(16) DEFAULT NULL,
    PRIMARY KEY (`checkout_id`)
) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8;';

$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'monei2_agent_attempt` (
    `checkout_id` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `attempt` BIGINT UNSIGNED NOT NULL,
    `amount` BIGINT UNSIGNED NOT NULL,
    `currency` CHAR(3) NOT NULL,
    `lines_hash` CHAR(64) CHARACTER SET ascii NOT NULL,
    `state` VARCHAR(16) NOT NULL,
    `started_at` BIGINT UNSIGNED NOT NULL,
    `result` TEXT DEFAULT NULL,
    PRIMARY KEY (`checkout_id`, `attempt`)
) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8;';

// The MONEI payment methods of each API key, under the SHA-256 of the key. Times are Unix seconds.
$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'monei2_payment_methods` (
    `key_hash` CHAR(64) CHARACTER SET ascii NOT NULL,
    `list` TEXT DEFAULT NULL,
    `answered_at` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `result` VARCHAR(16) DEFAULT NULL,
    `started_at` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `next_call_at` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`key_hash`)
) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8;';

// Execute SQL queries
foreach ($sql as $query) {
    if (Db::getInstance()->execute($query) === false) {
        return false;
    }
}
