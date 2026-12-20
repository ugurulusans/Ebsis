<?php
/**
 * PrestaShop upgrade hook for 1.0.1.
 * Idempotent: safe to run more than once. Adds missing columns and indexes only.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * @param Module $module
 */
function upgrade_module_1_0_1($module)
{
    $db = Db::getInstance();
    $prefix = _DB_PREFIX_;

    $ensureColumn = static function (string $table, string $column, string $definition) use ($db, $prefix): bool {
        $full = $prefix . $table;
        $rows = $db->executeS('SHOW COLUMNS FROM `' . bqSQL($full) . '` LIKE \'' . pSQL($column) . '\'');
        if (is_array($rows) && $rows !== []) {
            return true;
        }

        return (bool) $db->execute(
            'ALTER TABLE `' . bqSQL($full) . '` ADD `' . bqSQL($column) . '` ' . $definition
        );
    };

    $ensureIndex = static function (string $table, string $index, string $columns) use ($db, $prefix): bool {
        $full = $prefix . $table;
        $rows = $db->executeS('SHOW INDEX FROM `' . bqSQL($full) . '` WHERE Key_name = \'' . pSQL($index) . '\'');
        if (is_array($rows) && $rows !== []) {
            return true;
        }

        return (bool) $db->execute(
            'ALTER TABLE `' . bqSQL($full) . '` ADD INDEX `' . bqSQL($index) . '` (' . $columns . ')'
        );
    };

    $ok = true;
    $ok = $ensureColumn('ebsis_change_event', 'deadline_at', 'DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP') && $ok;
    $ok = $ensureColumn('ebsis_change_event', 'acknowledged', 'TINYINT(1) UNSIGNED NOT NULL DEFAULT 0') && $ok;
    $ok = $ensureColumn('ebsis_report_archive', 'consolidated', 'TINYINT(1) UNSIGNED NOT NULL DEFAULT 0') && $ok;
    $ok = $ensureIndex('ebsis_config_snapshot', 'idx_ebsis_snapshot_shop', '`id_shop`, `id_shop_group`') && $ok;
    $ok = $ensureIndex('ebsis_change_event', 'idx_ebsis_change_shop', '`id_shop`, `id_shop_group`') && $ok;
    $ok = $ensureIndex('ebsis_report_archive', 'idx_ebsis_report_shop', '`id_shop`, `id_shop_group`') && $ok;

    if ($ok) {
        Configuration::updateValue('EBSIS_SCHEMA_VERSION', '1.0.1');
    }

    return $ok;
}
