<?php
/**
 * Creates ETBIS compliance tables. Each table is scoped with id_shop and id_shop_group.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

$sql = [];

$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'ebsis_config_snapshot` (
    `id_ebsis_config_snapshot` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `id_shop` INT UNSIGNED NOT NULL,
    `id_shop_group` INT UNSIGNED NOT NULL,
    `store_key` VARCHAR(64) NOT NULL,
    `payload` LONGTEXT NOT NULL,
    `captured_at` DATETIME NOT NULL,
    PRIMARY KEY (`id_ebsis_config_snapshot`),
    KEY `idx_ebsis_snapshot_shop` (`id_shop`, `id_shop_group`),
    KEY `idx_ebsis_snapshot_store` (`store_key`, `captured_at`)
) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;';

$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'ebsis_change_event` (
    `id_ebsis_change_event` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `id_shop` INT UNSIGNED NOT NULL,
    `id_shop_group` INT UNSIGNED NOT NULL,
    `store_key` VARCHAR(64) NOT NULL,
    `field_name` VARCHAR(64) NOT NULL,
    `old_value` TEXT NULL,
    `new_value` TEXT NULL,
    `detected_at` DATETIME NOT NULL,
    `deadline_at` DATETIME NOT NULL,
    `acknowledged` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id_ebsis_change_event`),
    KEY `idx_ebsis_change_shop` (`id_shop`, `id_shop_group`),
    KEY `idx_ebsis_change_deadline` (`deadline_at`, `acknowledged`)
) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;';

$sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'ebsis_report_archive` (
    `id_ebsis_report_archive` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `id_shop` INT UNSIGNED NOT NULL,
    `id_shop_group` INT UNSIGNED NOT NULL,
    `store_key` VARCHAR(64) NOT NULL,
    `role` VARCHAR(32) NOT NULL,
    `period_start` DATE NOT NULL,
    `period_end` DATE NOT NULL,
    `consolidated` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    `csv_content` LONGTEXT NOT NULL,
    `created_at` DATETIME NOT NULL,
    PRIMARY KEY (`id_ebsis_report_archive`),
    KEY `idx_ebsis_report_shop` (`id_shop`, `id_shop_group`),
    KEY `idx_ebsis_report_period` (`role`, `period_start`, `period_end`)
) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;';

foreach ($sql as $query) {
    if (!Db::getInstance()->execute($query)) {
        return false;
    }
}

return true;
