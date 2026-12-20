<?php
/**
 * Drops ETBIS compliance tables created by sql/install.php.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

$sql = [
    'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'ebsis_report_archive`',
    'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'ebsis_change_event`',
    'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'ebsis_config_snapshot`',
];

foreach ($sql as $query) {
    if (!Db::getInstance()->execute($query)) {
        return false;
    }
}

return true;
