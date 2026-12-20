<?php
namespace Ebsis\Woo\Migrations;

final class Migrator
{
    public static function run(): void
    {
        global $wpdb;
        if (get_option('ebsis_schema') === '1') return;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix.'ebsis_snapshots';
        dbDelta("CREATE TABLE $table (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            store_key varchar(128) NOT NULL,
            payload longtext NOT NULL,
            PRIMARY KEY  (id),
            KEY store_key (store_key)
        ) ".$wpdb->get_charset_collate().";");
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table))) === $table) {
            update_option('ebsis_schema','1',false);
        }
    }
}
